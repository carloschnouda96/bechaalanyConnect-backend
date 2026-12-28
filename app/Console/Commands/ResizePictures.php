<?php

namespace App\Console\Commands;

use App\Support\ResizedImage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Makes the small copies of every uploaded picture now, so that no visitor waits for one.
 *
 * Optional: ResizedImageController makes a missing copy when it is asked for. Run it once after
 * the first deployment, as the user the website runs as. Safe to run again: it skips copies that
 * exist, and an unreadable picture is listed and keeps being shown as it was uploaded.
 */
class ResizePictures extends Command
{
    protected $signature = 'pictures:resize';

    protected $description = 'Make the small WebP copies of the uploaded pictures that do not have them yet';

    public function handle(): int
    {
        if (!function_exists('imagewebp')) {
            $this->error('PHP on this server cannot write WebP (GD extension). The original pictures stay in use.');

            return self::FAILURE;
        }

        $disk = Storage::disk('public');
        $pictures = array_values(array_filter($disk->allFiles(), [ResizedImage::class, 'covers']));
        $made = 0;
        $skipped = [];

        foreach ($pictures as $path) {
            foreach (ResizedImage::WIDTHS as $width) {
                if ($disk->exists(ResizedImage::path($width, $path))) {
                    continue;
                }
                if (ResizedImage::create($disk, $width, $path) === null) {
                    $skipped[] = $path;
                    break;
                }
                $made++;
            }
        }

        foreach ($skipped as $path) {
            $this->warn("Kept as uploaded (cannot be read or too large): {$path}");
        }
        $this->info(count($pictures) . " pictures, {$made} copies made, " . count($skipped) . ' kept as uploaded.');
        $this->line('Most memory used: ' . round(memory_get_peak_usage(true) / 1048576) . ' MB');

        return self::SUCCESS;
    }
}
