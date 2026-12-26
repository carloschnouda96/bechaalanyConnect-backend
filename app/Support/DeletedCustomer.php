<?php

namespace App\Support;

use App\User;
use Illuminate\Pagination\AbstractPaginator;

/**
 * Customers are soft-deleted, so the `users` relation of their orders and top-ups is empty and the
 * CMS showed nobody. This puts the deleted customer on the row, for display only.
 */
final class DeletedCustomer
{
    /** @param iterable<\Illuminate\Database\Eloquent\Model> $rows orders or top-ups */
    public static function name(iterable $rows): void
    {
        // collect() on a page of results would turn the rows into arrays.
        $missing = collect($rows instanceof AbstractPaginator ? $rows->items() : $rows)->filter(fn ($row) => $row->users_id && !$row->users);
        if ($missing->isEmpty()) {
            return;
        }

        $deleted = User::withoutGlobalScope('cms_draft_flag')->onlyTrashed()->whereIn('id', $missing->pluck('users_id'))->get()
            ->each(fn (User $user) => $user->username .= ' (deleted)')
            ->keyBy('id');

        foreach ($missing as $row) {
            $row->setRelation('users', $deleted->get($row->users_id));
        }
    }
}
