<?php

declare(strict_types=1);

namespace Pam\Crawl\Browser;

/** Joins vertical PNG chunks of a very tall page into one PNG (needs ext-gd). */
final class ScreenshotStitcher
{
    public static function available(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagepng');
    }

    /** @param list<string> $chunks PNG bytes, top to bottom */
    public static function stitch(array $chunks): ?string
    {
        if ($chunks === [] || !self::available()) {
            return null;
        }
        if (count($chunks) === 1) {
            return $chunks[0];
        }
        $images = [];
        $width = 0;
        $height = 0;
        foreach ($chunks as $png) {
            $image = @imagecreatefromstring($png);
            if ($image === false) {
                return null;
            }
            $images[] = $image;
            $width = max($width, imagesx($image));
            $height += imagesy($image);
        }
        if ($width * $height > 200_000_000) {
            return null; // would not fit in memory sensibly
        }
        $canvas = imagecreatetruecolor($width, $height);
        if ($canvas === false) {
            return null;
        }
        $y = 0;
        foreach ($images as $image) {
            imagecopy($canvas, $image, 0, $y, 0, 0, imagesx($image), imagesy($image));
            $y += imagesy($image);
        }
        unset($images);
        ob_start();
        imagepng($canvas, null, 6);
        $png = ob_get_clean();

        return is_string($png) && $png !== '' ? $png : null;
    }
}
