<?php

declare(strict_types=1);

namespace Anpr;

use OnnxRuntime\ElementType;
use OnnxRuntime\InferenceSession;
use OnnxRuntime\OrtValue;

/**
 * Number plate detection + reading with two small ONNX models. Same models and logic as anpr.py
 * (Python) and anpr-core.js (browser).
 *
 *   $reader = new PlateReader();
 *   foreach ($reader->read(file_get_contents('car.jpg')) as $plate) {
 *       echo $plate['status'] === 'ok' ? $plate['text'] : 'unreadable', "\n";
 *   }
 *
 * Step 1: the detector finds ONLY number plates (stickers, logos and other text are ignored).
 * Step 2: the OCR model reads the characters inside each plate box.
 * Step 3: Indian-format check + 0/O, 1/I, 8/B fixes by character position.
 * Step 4: status "ok" only for confident, valid plate numbers; otherwise "unreadable" with text null.
 */
final class PlateReader
{
    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ_';
    private const PAD_CHAR = '_';
    private const SLOTS = 10;
    private const OCR_W = 128;
    private const OCR_H = 64;
    private const DET_SIZE = 640;

    private const INDIA_NORMAL = '/^[A-Z]{2}[0-9]{1,2}[A-Z]{0,3}[0-9]{4}$/';
    private const INDIA_BH = '/^[0-9]{2}BH[0-9]{4}[A-Z]{1,2}$/';

    private const CROP_PADDINGS = [0.0, 0.08];
    private const PLATE_ONLY_ASPECT = 2.5; // no plate found + image this wide => whole image is a plate crop
    // Trusted ("ok") only if the OCR is sure about the whole plate AND every character
    private const MIN_OCR_SCORE = 0.9;
    private const MIN_CHAR_SCORE = 0.6;
    private const MIN_CHARS = 4;
    private const MIN_PLATE_W = 24; // px: smaller boxes can't hold a readable plate (false detections)
    private const MIN_PLATE_H = 8;
    private const MAX_SIDE = 1600; // big photos are scaled down first: faster and much less memory

    private InferenceSession $det;
    private InferenceSession $ocr;
    private string $detInput;
    private string $detOutput;

    /**
     * @param string|null $modelsDir    folder with plate_detector.onnx + plate_ocr.onnx (default: the package's models/)
     * @param float       $detThreshold lower = finds more faint plates (and more false ones)
     * @param int|null    $threads      CPU threads per inference (null = all cores). Use 1-2 on a busy web server.
     */
    public function __construct(?string $modelsDir = null, private float $detThreshold = 0.4, ?int $threads = null)
    {
        $dir = rtrim($modelsDir ?? dirname(__DIR__) . '/models', '/\\');
        foreach (['plate_detector.onnx', 'plate_ocr.onnx'] as $file) {
            if (!is_file("$dir/$file")) {
                throw new \RuntimeException("Model not found: $dir/$file");
            }
        }
        $options = $threads ? ['intraOpNumThreads' => $threads, 'interOpNumThreads' => 1] : [];
        $this->det = new InferenceSession("$dir/plate_detector.onnx", ...$options);
        $this->ocr = new InferenceSession("$dir/plate_ocr.onnx", ...$options);
        $this->detInput = $this->det->inputs()[0]['name'];
        $this->detOutput = $this->det->outputs()[0]['name'];
    }

    /**
     * Full pipeline. $image: encoded image bytes (JPEG/PNG/WebP/GIF/BMP) or a GdImage.
     * Returns plates, best first: [status, text, raw_text, confidence, detector_score, ocr_score,
     * min_char_score, valid_format, box => [x1, y1, x2, y2]] with boxes in the original image's pixels.
     *
     * @throws \InvalidArgumentException when the image can't be decoded
     */
    public function read(string|\GdImage $image): array
    {
        $img = is_string($image) ? self::decode($image) : $image;
        $w0 = imagesx($img);
        $h0 = imagesy($img);
        $scale = min(1.0, self::MAX_SIDE / max($w0, $h0));
        if ($scale < 1.0) {
            $img = self::resize($img, 0, 0, $w0, $h0, (int) round($w0 * $scale), (int) round($h0 * $scale));
        }
        $w = imagesx($img);
        $h = imagesy($img);

        $boxes = $this->detect($img, $w, $h);
        if (!$boxes && $w / $h >= self::PLATE_ONLY_ASPECT) {
            $boxes = [[0, 0, $w, $h, 1.0]]; // image is already a cropped plate
        }
        $plates = $this->readBoxes($img, $w, $h, $boxes);
        if ($scale < 1.0) {
            foreach ($plates as &$p) {
                $p['box'] = array_map(fn ($v) => (int) round($v / $scale), $p['box']);
            }
            unset($p);
        }
        return $plates;
    }

    /** Decode image bytes into a true-colour GdImage, applying the JPEG EXIF rotation (phone photos). */
    public static function decode(string $bytes): \GdImage
    {
        $img = $bytes === '' ? false : @imagecreatefromstring($bytes);
        if ($img === false) {
            throw new \InvalidArgumentException('Could not read the image (not a JPEG/PNG/WebP/GIF/BMP file?)');
        }
        if (!imageistruecolor($img)) {
            imagepalettetotruecolor($img);
        }
        if (str_starts_with($bytes, "\xFF\xD8") && function_exists('exif_read_data')) {
            $stream = fopen('php://memory', 'r+b');
            fwrite($stream, $bytes);
            rewind($stream);
            $exif = @exif_read_data($stream);
            fclose($stream);
            $angle = [3 => 180, 6 => 270, 8 => 90][$exif['Orientation'] ?? 1] ?? 0; // imagerotate turns anticlockwise
            if ($angle) {
                $img = imagerotate($img, $angle, 0) ?: $img;
            }
        }
        return $img;
    }

    /** @return list<array{0:int,1:int,2:int,3:int,4:float}> plate boxes (x1, y1, x2, y2, score) */
    private function detect(\GdImage $img, int $w, int $h): array
    {
        $s = self::DET_SIZE;
        $r = min($s / $h, $s / $w);
        $nw = (int) round($w * $r);
        $nh = (int) round($h * $r);
        $dw = ($s - $nw) / 2;
        $dh = ($s - $nh) / 2;
        $top = (int) round($dh - 0.1);
        $left = (int) round($dw - 0.1);

        // Letterbox: gray (114) canvas with the resized photo in the middle
        $canvas = imagecreatetruecolor($s, $s);
        imagefilledrectangle($canvas, 0, 0, $s - 1, $s - 1, imagecolorallocate($canvas, 114, 114, 114));
        imagecopyresampled($canvas, $img, $left, $top, 0, 0, $nw, $nh, $w, $h);

        // RGB planes scaled to 0..1, written straight into onnxruntime's tensor memory one row at a time
        $tensor = OrtValue::fromShapeAndType([1, 3, $s, $s], ElementType::Float);
        $data = $tensor->dataPtr();
        $area = $s * $s;
        for ($y = 0; $y < $s; $y++) {
            $rs = $gs = $bs = [];
            for ($x = 0; $x < $s; $x++) {
                $c = imagecolorat($canvas, $x, $y);
                $rs[] = (($c >> 16) & 0xFF) / 255;
                $gs[] = (($c >> 8) & 0xFF) / 255;
                $bs[] = ($c & 0xFF) / 255;
            }
            foreach ([$rs, $gs, $bs] as $plane => $values) {
                $dst = $data + ($plane * $area + $y * $s);
                \FFI::memcpy($dst, pack('g*', ...$values), $s * 4);
            }
        }

        $rows = $this->det->runWithOrtValues([$this->detOutput], [$this->detInput => $tensor])[0]->toObject();
        $boxes = [];
        foreach ($rows as [, $bx1, $by1, $bx2, $by2, , $score]) { // rows: [batch, x1, y1, x2, y2, class, score]
            if ($score < $this->detThreshold) {
                continue;
            }
            $x1 = self::clip(($bx1 - $dw) / $r, $w);
            $x2 = self::clip(($bx2 - $dw) / $r, $w);
            $y1 = self::clip(($by1 - $dh) / $r, $h);
            $y2 = self::clip(($by2 - $dh) / $r, $h);
            if ($x2 - $x1 >= self::MIN_PLATE_W && $y2 - $y1 >= self::MIN_PLATE_H) {
                $boxes[] = [$x1, $y1, $x2, $y2, (float) $score];
            }
        }
        return $boxes;
    }

    private function readBoxes(\GdImage $img, int $w, int $h, array $boxes): array
    {
        // Read each plate twice: tight crop + crop with a small margin (catches cut-off edge characters)
        $crops = [];
        foreach ($boxes as [$x1, $y1, $x2, $y2]) {
            foreach (self::CROP_PADDINGS as $pad) {
                $px = (int) (($x2 - $x1) * $pad);
                $py = (int) (($y2 - $y1) * $pad);
                $crops[] = [max(0, $x1 - $px), max(0, $y1 - $py), min($w, $x2 + $px), min($h, $y2 + $py)];
            }
        }
        $readings = $this->recognize($img, $crops);
        $n = count(self::CROP_PADDINGS);

        $plates = [];
        foreach ($boxes as $i => [$x1, $y1, $x2, $y2, $detScore]) {
            $candidates = [];
            foreach (array_slice($readings, $i * $n, $n) as [$raw, $charConfs, $slotProbs]) {
                $decoded = self::decodeIndian($slotProbs);
                [$text, $confs] = $decoded ?? [$raw, $charConfs];
                $candidates[] = [
                    'valid' => $decoded !== null,
                    'conf' => $confs ? array_sum($confs) / count($confs) : 0.0,
                    'text' => $text,
                    'raw' => $raw,
                    'minChar' => $confs ? min($confs) : 0.0,
                ];
            }
            // Prefer a valid Indian format, then the higher confidence
            usort($candidates, fn ($a, $b) => [$b['valid'], $b['conf']] <=> [$a['valid'], $a['conf']]);
            $best = $candidates[0];
            $trusted = $best['valid'] && $best['conf'] >= self::MIN_OCR_SCORE
                && $best['minChar'] >= self::MIN_CHAR_SCORE && strlen($best['text']) >= self::MIN_CHARS;
            $plates[] = [
                'status' => $trusted ? 'ok' : 'unreadable',
                'text' => $trusted ? $best['text'] : null,
                'raw_text' => $best['raw'],
                'confidence' => round($detScore * $best['conf'], 4),
                'detector_score' => round($detScore, 4),
                'ocr_score' => round($best['conf'], 4),
                'min_char_score' => round($best['minChar'], 4),
                'valid_format' => $best['valid'],
                'box' => [$x1, $y1, $x2, $y2],
            ];
        }
        usort($plates, fn ($a, $b) => [$b['status'] === 'ok', $b['confidence']] <=> [$a['status'] === 'ok', $a['confidence']]);
        return $plates;
    }

    /** @return list<array{0:string,1:list<float>,2:list<list<float>>}> per crop: text, char confidences, slot probabilities (pad slots dropped) */
    private function recognize(\GdImage $img, array $crops): array
    {
        if (!$crops) {
            return [];
        }
        $per = self::OCR_W * self::OCR_H * 3;
        $tensor = OrtValue::fromShapeAndType([count($crops), self::OCR_H, self::OCR_W, 3], ElementType::UInt8);
        $data = $tensor->dataPtr();
        foreach ($crops as $n => [$x1, $y1, $x2, $y2]) {
            // RGB plate crop stretched to 128x64, uint8, channels last
            $crop = self::resize($img, $x1, $y1, $x2 - $x1, $y2 - $y1, self::OCR_W, self::OCR_H);
            $bytes = [];
            for ($y = 0; $y < self::OCR_H; $y++) {
                for ($x = 0; $x < self::OCR_W; $x++) {
                    $c = imagecolorat($crop, $x, $y);
                    $bytes[] = ($c >> 16) & 0xFF;
                    $bytes[] = ($c >> 8) & 0xFF;
                    $bytes[] = $c & 0xFF;
                }
            }
            $dst = $data + $n * $per;
            \FFI::memcpy($dst, pack('C*', ...$bytes), $per);
        }

        $probs = $this->ocr->runWithOrtValues(['plate'], ['input' => $tensor])[0]->toObject();
        $results = [];
        foreach ($crops as $n => $_) {
            $text = '';
            $confs = $slotProbs = [];
            for ($s = 0; $s < self::SLOTS; $s++) {
                $p = $probs[$n][$s];
                $k = array_keys($p, max($p))[0];
                if (self::ALPHABET[$k] !== self::PAD_CHAR) {
                    $text .= self::ALPHABET[$k];
                    $confs[] = $p[$k];
                    $slotProbs[] = $p;
                }
            }
            $results[] = [$text, $confs, $slotProbs];
        }
        return $results;
    }

    public static function isIndianPlate(string $text): bool
    {
        return (bool) (preg_match(self::INDIA_NORMAL, $text) || preg_match(self::INDIA_BH, $text));
    }

    /**
     * Constrained decoding: for each Indian layout, take the most probable letter in letter slots and
     * digit in digit slots, using the OCR's own probabilities. Returns [text, charConfs] or null.
     */
    public static function decodeIndian(array $slotProbs): ?array
    {
        $best = null;
        foreach (self::indianLayouts(count($slotProbs)) as $layout) {
            $text = '';
            $confs = [];
            $score = 1.0;
            foreach ($slotProbs as $i => $p) {
                // indexes 0-9 are digits, 10-35 letters (36 is the pad character)
                [$from, $to] = $layout[$i] === 'D' ? [0, 9] : [10, 35];
                $k = $from;
                for ($j = $from + 1; $j <= $to; $j++) {
                    if ($p[$j] > $p[$k]) {
                        $k = $j;
                    }
                }
                $text .= self::ALPHABET[$k];
                $confs[] = $p[$k];
                $score *= $p[$k];
            }
            if (self::isIndianPlate($text) && ($best === null || $score > $best[0])) {
                $best = [$score, $text, $confs];
            }
        }
        return $best ? [$best[1], $best[2]] : null;
    }

    /** All Indian plate layouts of length n: "L" = letter slot, "D" = digit slot */
    private static function indianLayouts(int $n): array
    {
        $layouts = [];
        foreach ([2, 1] as $district) { // 2 state letters + 1-2 district digits + 0-3 series letters + 4 digits
            $series = $n - 2 - $district - 4;
            if ($series >= 0 && $series <= 3) {
                $layouts[] = 'LL' . str_repeat('D', $district) . str_repeat('L', $series) . 'DDDD';
            }
        }
        if ($n === 9 || $n === 10) { // Bharat series: YY BH NNNN X(X)
            $layouts[] = 'DDLLDDDD' . str_repeat('L', $n - 8);
        }
        return $layouts;
    }

    private static function resize(\GdImage $img, int $sx, int $sy, int $sw, int $sh, int $w, int $h): \GdImage
    {
        $out = imagecreatetruecolor($w, $h);
        imagecopyresampled($out, $img, 0, 0, $sx, $sy, $w, $h, $sw, $sh);
        return $out;
    }

    private static function clip(float $v, int $max): int
    {
        return (int) min($max, max(0, floor($v)));
    }
}
