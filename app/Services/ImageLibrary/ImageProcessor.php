<?php

namespace App\Services\ImageLibrary;

use GdImage;

/**
 * Reads a picture's bytes and answers the questions the library needs: what is it, is it safe to decode, how big is it
 * really, which other picture is it a copy of, and a smaller copy of it.
 *
 * WHY PLAIN GD
 * Every real image job in this repo (DiagramRenderer, StudyDeckImages, the PDF renderers) uses GD directly, and the
 * server has it with WebP support, so the library adds no dependency. SVG is deliberately NOT handled here: an SVG can
 * carry script, so it needs a sanitiser before it can be accepted (see config/image_library.php).
 *
 * THE DECODE IS THE DANGEROUS PART
 * A 40-megapixel PNG is ~160 MB once decoded. Dimensions are read from the header first (no decode) and anything over
 * the megapixel cap is refused before imagecreatefromstring is called.
 *
 * NEAR-DUPLICATES
 * A SHA-256 only catches byte-identical files. The same diagram saved at another size or quality has a different hash
 * but almost the same 64-bit difference hash (dHash): shrink to 9x8 greyscale, set a bit for each pixel brighter than
 * its right-hand neighbour. Two pictures within a few bits of each other are copies.
 */
final class ImageProcessor
{
    /** Popcount of one nibble, so two hashes can be compared without 64-bit integer overflow. */
    private const NIBBLE_BITS = [0, 1, 1, 2, 1, 2, 2, 3, 1, 2, 2, 3, 2, 3, 3, 4];

    /**
     * @return array{width:int,height:int,mime:string,format:string,has_alpha:bool,sha256:string,phash64:string}|null
     *         null when the bytes are not a JPEG / PNG / WebP, are corrupt, or are too large to decode safely
     */
    public static function inspect(string $bytes, int $maxMegapixels = 50): ?array
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false) {
            return null;
        }

        [$width, $height, $type] = $info;
        $format = match ($type) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_WEBP => 'webp',
            default => null,
        };
        if ($format === null || $width < 1 || $height < 1 || ($width * $height) > $maxMegapixels * 1_000_000) {
            return null;
        }

        $image = self::decode($bytes);
        if ($image === null) {
            return null;
        }

        // The size people see, not the size stored: a phone photo taken sideways is 4000x3000 on disk and 3000x4000 on screen.
        if ($format === 'jpg' && in_array(self::exifOrientation($bytes), [5, 6, 7, 8], true)) {
            [$width, $height] = [$height, $width];
        }

        return [
            'width' => $width,
            'height' => $height,
            'mime' => $info['mime'],
            'format' => $format,
            'has_alpha' => self::hasAlpha($bytes, $format),
            'sha256' => hash('sha256', $bytes),
            'phash64' => self::dHash($image),
        ];
    }

    /**
     * A WebP copy whose longest edge is $maxEdge, or null when the original is already that small (it IS that size).
     *
     * @return array{bytes:string,mime:string,format:string,width:int,height:int}|null
     */
    public static function rendition(string $bytes, int $maxEdge, int $quality = 82): ?array
    {
        $info = @getimagesizefromstring($bytes);
        $source = $info === false ? null : self::decode($bytes);
        if ($info === false || $source === null) {
            return null;
        }

        $source = self::oriented($source, $bytes);
        [$width, $height] = [imagesx($source), imagesy($source)];
        if (max($width, $height) <= $maxEdge) {
            return null;
        }

        $scale = $maxEdge / max($width, $height);
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $target = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        ob_start();
        imagewebp($target, null, $quality);
        $out = (string) ob_get_clean();

        return ['bytes' => $out, 'mime' => 'image/webp', 'format' => 'webp', 'width' => $newWidth, 'height' => $newHeight];
    }

    /** How many of the 64 bits differ between two hashes from inspect(): 0 = same picture, <= ~8 = a near-duplicate. */
    public static function hamming(string $a, string $b): int
    {
        if (strlen($a) !== 16 || strlen($b) !== 16 || !ctype_xdigit($a . $b)) {
            return 64;
        }

        $bits = 0;
        for ($i = 0; $i < 16; $i++) {
            $bits += self::NIBBLE_BITS[hexdec($a[$i]) ^ hexdec($b[$i])];
        }

        return $bits;
    }

    private static function decode(string $bytes): ?GdImage
    {
        $image = @imagecreatefromstring($bytes);

        return $image === false ? null : $image;
    }

    private static function dHash(GdImage $image): string
    {
        $small = imagecreatetruecolor(9, 8);
        // Composite over white so a transparent PNG hashes as it looks on a slide, not as its hidden pixels.
        imagefill($small, 0, 0, (int) imagecolorallocate($small, 255, 255, 255));
        imagecopyresampled($small, $image, 0, 0, 0, 0, 9, 8, imagesx($image), imagesy($image));

        $luma = static function (int $x, int $y) use ($small): float {
            $rgb = imagecolorat($small, $x, $y);

            return 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
        };

        $bits = '';
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $bits .= $luma($x, $y) > $luma($x + 1, $y) ? '1' : '0';
            }
        }

        $hex = '';
        for ($i = 0; $i < 64; $i += 4) {
            $hex .= dechex(bindec(substr($bits, $i, 4)));
        }

        return $hex;
    }

    private static function hasAlpha(string $bytes, string $format): bool
    {
        if ($format === 'png') {
            // IHDR colour type sits at byte 25: 4 = greyscale+alpha, 6 = RGBA. A tRNS chunk adds transparency to the others.
            return in_array(ord($bytes[25] ?? "\0"), [4, 6], true) || str_contains(substr($bytes, 0, 2048), 'tRNS');
        }
        if ($format === 'webp') {
            // Extended WebP: the flags byte follows the 'VP8X' chunk header; bit 4 is "has alpha".
            return substr($bytes, 12, 4) === 'VP8X' && (ord($bytes[20] ?? "\0") & 0x10) !== 0;
        }

        return false;
    }

    private static function exifOrientation(string $bytes): int
    {
        if (!function_exists('exif_read_data')) {
            return 1;
        }
        $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($bytes));

        return is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
    }

    private static function oriented(GdImage $image, string $bytes): GdImage
    {
        if (@getimagesizefromstring($bytes)[2] !== IMAGETYPE_JPEG) {
            return $image;
        }

        $angle = match (self::exifOrientation($bytes)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }

        return imagerotate($image, $angle, 0) ?: $image;
    }
}
