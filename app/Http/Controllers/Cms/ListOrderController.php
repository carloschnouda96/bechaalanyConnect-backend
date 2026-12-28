<?php

namespace App\Http\Controllers\Cms;

use App\Http\Controllers\Controller;
use Hellotreedigital\Cms\Controllers\CmsPageController;
use Hellotreedigital\Cms\Models\CmsPage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves the Order page. The vendor posts one input per row, and PHP drops whatever comes after
 * `max_input_vars` (1000) before the application runs: a longer list was half saved and reported
 * as saved. The page now sends the ids, in their new order, as one JSON field.
 */
class ListOrderController extends Controller
{
    public function update(Request $request, string $page, CmsPageController $cms)
    {
        $page = CmsPage::where('route', $page)->where('custom_page', 0)->whereNotNull('order_display')->where('order_display', '!=', '')->firstOrFail();
        $ids = json_decode((string) $request->input('positions'), true);

        if (!is_array($ids) || !$ids || !array_is_list($ids) || $ids !== array_filter($ids, 'is_int') || count(array_unique($ids)) !== count($ids)) {
            throw ValidationException::withMessages(['positions' => 'The new order could not be read, so nothing was saved. Reload the page and try again.']);
        }

        $model = 'App\\' . $page->model_name;

        DB::transaction(function () use ($model, $ids) {
            $current = $model::withoutGlobalScope('cms_draft_flag')->whereIn('id', $ids)->lockForUpdate()->pluck('ht_pos', 'id');
            $position = 0;

            foreach ($ids as $id) {
                // Deleted while the page was open.
                if (!$current->has($id)) {
                    continue;
                }
                if ((int) $current[$id] !== ++$position || $current[$id] === null) {
                    $model::withoutGlobalScope('cms_draft_flag')->whereKey($id)->update(['ht_pos' => $position]);
                }
            }
        });

        $cms->triggerNextJsRevalidation();

        return redirect(config('hellotree.cms_route_prefix') . '/' . $page->route)->with('success', 'Records ordered successfully');
    }
}
