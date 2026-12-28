<?php

namespace App\Http\Controllers\Cms;

use App\Support\ResizedImage;
use Hellotreedigital\Cms\Controllers\CmsMediaController;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;

/**
 * The CMS media library without the small copies the site makes of each picture.
 * The list is the package's own, which reads every file on the public disk and cannot be told to skip a folder.
 */
class MediaController extends CmsMediaController
{
    public function showMedia(Request $request)
    {
        $disk = Storage::disk('public');
        $search = $request->input('custom_search');
        $needle = is_string($search) ? strtolower($search) : '';
        $sortBy = in_array($request->input('sort_by'), ['file_name', 'file_path', 'folder_name', 'size'], true) ? $request->input('sort_by') : 'updated_at';

        $items = collect($disk->allFiles())
            ->reject(fn (string $file) => str_starts_with($file, 'resized/') || str_starts_with(basename($file), '.'))
            ->filter(fn (string $file) => $needle === '' || str_contains(strtolower($file), $needle))
            ->map(fn (string $file) => [
                'file_name' => basename($file),
                'file_path' => $file,
                'folder_name' => dirname($file),
                'size' => $disk->size($file),
                'updated_at' => date('Y-m-d H:i:s', $disk->lastModified($file)),
            ])
            ->sortBy($sortBy, SORT_REGULAR, $request->input('sort_order') !== 'asc');

        $page = LengthAwarePaginator::resolveCurrentPage();

        return view('cms::pages/cms-media/index', [
            'mediaItems' => new LengthAwarePaginator($items->forPage($page, 20)->values(), $items->count(), 20, $page, [
                'path' => $request->url(),
                'query' => $request->query(),
            ]),
            'search' => $search,
        ]);
    }

    public function destroy(Request $request)
    {
        $response = parent::destroy($request);

        if (is_string($request->delete_path)) {
            ResizedImage::forget(Storage::disk('public'), $request->delete_path);
        }

        return $response;
    }
}
