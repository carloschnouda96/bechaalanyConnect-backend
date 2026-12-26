<?php

namespace App\Http\Controllers\Cms;

use App\Http\Controllers\Controller;
use Hellotreedigital\Cms\Controllers\CmsController;
use Illuminate\Http\Request;

/**
 * The vendor `GET /asset?path=` reads a file from the package's assets folder. A missing file,
 * a folder, a refused path or no path at all threw, so each was a 500. They are a 404.
 */
class CmsAssetController extends Controller
{
    public function show(Request $request, CmsController $vendor)
    {
        $path = $request->query('path');
        if (! is_string($path) || $path === '') {
            abort(404);
        }

        try {
            return $vendor->asset($request);
        } catch (\Illuminate\Contracts\Filesystem\FileNotFoundException | \League\Flysystem\FilesystemException | \ErrorException $e) {
            abort(404);
        }
    }
}
