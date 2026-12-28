<?php

namespace App\Http\Controllers;

use App\Support\ResizedImage;
use Illuminate\Support\Facades\Storage;

/**
 * Makes a small WebP copy of an uploaded picture the first time it is asked for.
 *
 * The copy is saved at the address it was asked under, below public/storage, so the web server
 * answers every later request without PHP. New uploads need nothing: their names are unique.
 */
class ResizedImageController extends Controller
{
    public function __invoke(int $width, string $path)
    {
        $disk = Storage::disk('public');
        abort_unless(in_array($width, ResizedImage::WIDTHS, true) && ResizedImage::covers($path) && $disk->exists($path), 404);

        $copy = ResizedImage::path($width, $path);
        $content = $disk->exists($copy) ? $disk->get($copy) : ResizedImage::create($disk, $width, $path);
        // Cannot be converted here: the original is heavier but always right.
        if ($content === null) {
            return redirect($disk->url($path))->header('Cache-Control', 'public, max-age=3600');
        }

        return response($content)
            ->header('Content-Type', 'image/webp')
            ->header('Cache-Control', 'public, max-age=31536000, immutable');
    }
}
