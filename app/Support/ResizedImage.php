<?php

namespace App\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use RuntimeException;
use Throwable;

/** Small WebP copies of uploaded pictures. The originals are never touched. */
class ResizedImage
{
    /** The same list as `deviceSizes` and `imageSizes` in the storefront's next.config.js. */
    public const WIDTHS = [96, 320, 480, 640, 960, 1280, 1920];

    private const QUALITY = 80;

    /**
     * Running out of memory cannot be caught, and 128 MB is the usual limit. A 12 megapixel
     * phone photo (JPEG) fits; the other formats need about twice the memory to decode.
     */
    private const MAX_PIXELS_JPEG = 12_200_000;

    private const MAX_PIXELS = 8_000_000;

    /** Folders that once held receipts and identity photos: never copied, so a copy cannot outlive one. */
    private const PRIVATE_FOLDERS = 'kyc|receipts|credits-transfer|users';

    /**
     * Whether copies are made of the file at this address.
     *
     * No part may be empty or start with a dot: the disk reads "/receipts/a.png" and
     * "./receipts/a.png" as "receipts/a.png", which would get around the folder rule.
     */
    public static function covers(string $path): bool
    {
        return preg_match('#^(?!(resized|' . self::PRIVATE_FOLDERS . ')/)([\w-][\w. -]*/)*[\w-][\w. -]*\.(png|jpe?g|webp)\z#i', $path) === 1;
    }

    /**
     * Makes the copy and saves it where the web server will look for it.
     *
     * @return string|null the WebP file, or null when it cannot be made. A copy that cannot be
     *                     saved is reported and still returned: it is only slower next time.
     */
    public static function create(Filesystem $disk, int $width, string $path): ?string
    {
        $content = self::make($disk->path($path), $width);
        if ($content === null) {
            return null;
        }

        // Two visitors can ask at once. The rename means nobody is sent half a file.
        $copy = self::path($width, $path);
        $unfinished = $copy . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (!$disk->put($unfinished, $content) || !$disk->move($unfinished, $copy)) {
            report(new RuntimeException("Could not save the small picture {$copy}. Check who owns storage/app/public/resized."));
        }

        return $content;
    }

    public static function path(int $width, string $path): string
    {
        return "resized/{$width}/{$path}.webp";
    }

    /** Removes every copy of a picture that is being deleted, or it would stay public. */
    public static function forget(Filesystem $disk, string $path): void
    {
        if (self::covers($path)) {
            $disk->delete(array_map(fn (int $width) => self::path($width, $path), self::WIDTHS));
        }
    }

    /** The WebP file, never larger than the original's own width, or null when it cannot be made. */
    public static function make(string $file, int $width): ?string
    {
        if (!function_exists('imagewebp')) {
            return null;
        }

        try {
            [$fullWidth, $fullHeight, $type] = @getimagesize($file) ?: [0, 0, 0];
            // Without EXIF a sideways photo cannot be told apart, and a wrong copy is kept for a year.
            if ($type === IMAGETYPE_JPEG && !function_exists('exif_read_data')) {
                return null;
            }
            if ($fullWidth < 1 || $fullHeight < 1 || $fullWidth * $fullHeight > ($type === IMAGETYPE_JPEG ? self::MAX_PIXELS_JPEG : self::MAX_PIXELS)) {
                return null;
            }

            $source = match ($type) {
                IMAGETYPE_PNG => @imagecreatefrompng($file),
                IMAGETYPE_JPEG => @imagecreatefromjpeg($file),
                IMAGETYPE_WEBP => @imagecreatefromwebp($file),
                default => false,
            };
            if (!$source) {
                return null;
            }
            [$angle, $mirrored] = $type === IMAGETYPE_JPEG ? self::turn($file) : [0, false];
            // Lying on its side: the height is what becomes the width.
            $scale = min(1, $width / ($angle % 180 ? $fullHeight : $fullWidth));
            $newWidth = max(1, (int) round($fullWidth * $scale));
            $newHeight = max(1, (int) round($fullHeight * $scale));

            $small = imagecreatetruecolor($newWidth, $newHeight);
            imagealphablending($small, false);
            imagesavealpha($small, true);
            imagecopyresampled($small, $source, 0, 0, 0, 0, $newWidth, $newHeight, $fullWidth, $fullHeight);
            unset($source);
            // After shrinking, because turning needs a second full copy in memory.
            $small = $angle ? imagerotate($small, $angle, 0) : $small;
            if ($mirrored) {
                imageflip($small, IMG_FLIP_HORIZONTAL);
            }

            ob_start();
            $done = imagewebp($small, null, self::QUALITY);
            $content = (string) ob_get_clean();

            return $done && $content !== '' ? $content : null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Phones save photos sideways with a note on how to show them, and WebP drops the note.
     *
     * @return array{int, bool} degrees to turn counterclockwise, then whether to mirror
     */
    private static function turn(string $file): array
    {
        $orientation = (int) (@exif_read_data($file)['Orientation'] ?? 1);

        return [
            [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0,
            in_array($orientation, [2, 4, 5, 7], true),
        ];
    }
}
