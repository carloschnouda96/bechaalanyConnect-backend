<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Says which page still uses a record MySQL refused to delete (error 1451). */
final class BlockedDelete
{
    public static function explain(Request $request, QueryException $e): string
    {
        // "... a foreign key constraint fails (`database`.`table`, CONSTRAINT ..."
        $table = preg_match('/fails \(`[^`]+`\.`([^`]+)`/', $e->getMessage(), $match) ? $match[1] : null;
        $title = $table ? DB::table('cms_pages')->where('database_table', $table)->value('display_name_plural') : null;
        $user = $title ?: ($table ? str_replace('_', ' ', $table) : 'other records');

        $message = 'This could not be deleted because "' . $user . '" still uses it. Remove or change those records first, or switch this one off if it has an "Is Active" box.';

        // The vendor deletes a selection one by one, so the ones before the refusal are gone.
        $ids = array_filter(explode(',', (string) $request->segment(3)), 'ctype_digit');
        $page = DB::table('cms_pages')->where('route', $request->segment(2))->where('custom_page', 0)->value('database_table');
        if ($page && count($ids) > 1) {
            $deleted = count($ids) - DB::table($page)->whereIn('id', $ids)->count();
            $message .= ' ' . $deleted . ' of the ' . count($ids) . ' selected records ' . ($deleted === 1 ? 'was' : 'were') . ' deleted.';
        }

        return $message;
    }
}
