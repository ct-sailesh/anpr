<?php

declare(strict_types=1);

namespace Anpr;

/**
 * One-call API with the same response as the JavaScript SDK's ANPR.read():
 *
 *   $res = Anpr\Anpr::read($_FILES['image']);      // or bytes, a file path, base64 / data URL
 *   if ($res['success']) echo $res['plate'];        // "MH12AB1234"
 *   else echo $res['error'], ': ', $res['message']; // NO_PLATE | UNREADABLE | BAD_INPUT | LOAD_FAILED | MODEL_ERROR
 *
 * The models load on the first read and are reused for later reads in the same request (or the same
 * long-running worker, e.g. a CLI job or a queue consumer). Under Apache each request loads them again.
 */
final class Anpr
{
    public const VERSION = '1.0.0';

    private static ?PlateReader $reader = null;
    private static array $config = ['modelsDir' => null, 'detThreshold' => 0.4, 'threads' => null, 'allowUrls' => false, 'maxBytes' => 15_000_000];

    /**
     * Optional, before the first read:
     *   modelsDir    folder with the .onnx files (default: the package's models/)
     *   detThreshold lower = finds more faint plates (default 0.4)
     *   threads      CPU threads per inference (default: all cores; use 1-2 on a busy web server)
     *   allowUrls    also accept http(s) image URLs (default false: the server would fetch any URL it's given)
     *   maxBytes     largest image accepted (default 15 MB)
     */
    public static function configure(array $options): void
    {
        self::$config = array_merge(self::$config, $options);
        self::$reader = null;
    }

    /** The shared PlateReader (models load on first use). */
    public static function reader(): PlateReader
    {
        return self::$reader ??= new PlateReader(self::$config['modelsDir'], (float) self::$config['detThreshold'], self::$config['threads']);
    }

    /**
     * @param mixed $input image bytes, a file path, an uploaded-file array ($_FILES['image']),
     *                     base64 / data URL, a GdImage, or an http(s) URL when allowUrls is on
     */
    public static function read(mixed $input): array
    {
        $t0 = hrtime(true);
        $ms = fn () => (int) round((hrtime(true) - $t0) / 1e6);
        try {
            $image = self::load($input);
            try {
                $reader = self::reader();
            } catch (\Throwable $e) {
                return self::fail('LOAD_FAILED', 'Could not load the plate models: ' . $e->getMessage(), [], $ms());
            }
            try {
                $plates = $reader->read($image);
            } catch (\InvalidArgumentException $e) {
                return self::fail('BAD_INPUT', $e->getMessage(), [], $ms());
            } catch (\Throwable $e) {
                return self::fail('MODEL_ERROR', 'Plate model failed to run: ' . $e->getMessage(), [], $ms());
            }
        } catch (\InvalidArgumentException $e) {
            return self::fail('BAD_INPUT', $e->getMessage(), [], $ms());
        }

        foreach ($plates as $p) {
            if ($p['status'] === 'ok') {
                return ['success' => true, 'plate' => $p['text'], 'confidence' => $p['confidence'], 'box' => $p['box'], 'plates' => $plates, 'timeMs' => $ms()];
            }
        }
        return $plates
            ? self::fail('UNREADABLE', "Plate found but the number can't be read (hidden, blurry, or no number). Try a clearer photo.", $plates, $ms())
            : self::fail('NO_PLATE', 'No number plate found in the image.', $plates, $ms());
    }

    /** Turn any supported input into image bytes (or a GdImage). */
    private static function load(mixed $input): string|\GdImage
    {
        if ($input instanceof \GdImage) {
            return $input;
        }
        if (is_array($input)) { // $_FILES entry
            if (($input['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($input['tmp_name'] ?? '')) {
                throw new \InvalidArgumentException('No image uploaded (upload error ' . ($input['error'] ?? 'none') . ')');
            }
            return self::limit((string) file_get_contents($input['tmp_name']));
        }
        if (!is_string($input) || $input === '') {
            throw new \InvalidArgumentException('No image given');
        }
        if (preg_match('#^https?://#i', $input)) {
            if (!self::$config['allowUrls']) {
                throw new \InvalidArgumentException('Image URLs are turned off (Anpr::configure([\'allowUrls\' => true]))');
            }
            $context = stream_context_create(['http' => ['timeout' => 10, 'follow_location' => 1, 'max_redirects' => 3]]);
            $bytes = @file_get_contents($input, false, $context, 0, self::$config['maxBytes'] + 1);
            if ($bytes === false) {
                throw new \InvalidArgumentException("Could not download the image: $input");
            }
            return self::limit($bytes);
        }
        if (str_starts_with($input, 'data:')) {
            $input = substr($input, strpos($input, ',') + 1);
        } elseif (strlen($input) < 4096 && !str_contains($input, "\0") && is_file($input)) {
            return self::limit((string) file_get_contents($input));
        }
        // Raw image bytes start with a known signature; anything else is treated as base64
        if (preg_match('/^(\xFF\xD8|\x89PNG|GIF8|RIFF|BM)/', $input)) {
            return self::limit($input);
        }
        $bytes = base64_decode(strtr(preg_replace('/\s+/', '', $input), '-_', '+/'), true);
        if ($bytes === false) {
            throw new \InvalidArgumentException('Unrecognised image (expected bytes, a file path, base64 or a data URL)');
        }
        return self::limit($bytes);
    }

    private static function limit(string $bytes): string
    {
        if (strlen($bytes) > self::$config['maxBytes']) {
            throw new \InvalidArgumentException('Image is too large (max ' . round(self::$config['maxBytes'] / 1e6) . ' MB)');
        }
        return $bytes;
    }

    private static function fail(string $error, string $message, array $plates, int $timeMs): array
    {
        return ['success' => false, 'error' => $error, 'message' => $message, 'plates' => $plates, 'timeMs' => $timeMs];
    }
}
