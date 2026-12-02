<?php

declare(strict_types=1);

if (!function_exists('anpr_read')) {
    /**
     * Read the number plate in an image.
     *
     *   $res = anpr_read($_FILES['image']);   // or image bytes, a file path, base64 / data URL
     *   if ($res['success']) echo $res['plate'];
     *
     * Returns ['success' => true, 'plate', 'confidence', 'box', 'plates', 'timeMs']
     *      or ['success' => false, 'error' => NO_PLATE|UNREADABLE|BAD_INPUT|LOAD_FAILED|MODEL_ERROR, 'message', 'plates', 'timeMs'].
     */
    function anpr_read(mixed $input): array
    {
        return Anpr\Anpr::read($input);
    }
}
