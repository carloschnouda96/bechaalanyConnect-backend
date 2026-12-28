<?php

namespace App\Http\Controllers\Cms;

use App\Http\Controllers\Controller;
use App\Support\CmsDraftFlag;
use App\Support\CmsEmail;
use App\Support\CmsRecordVersion;
use App\User;
use Hellotreedigital\Cms\Controllers\CmsPageController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UsersController extends Controller
{
    /** @var CmsPageController */
    protected $cmsPageController;

    public function __construct(CmsPageController $cmsPageController)
    {
        $this->cmsPageController = $cmsPageController;
    }

    public function store(Request $request)
    {
        $this->validateIdentity($request, null);

        return $this->cmsPageController->store($request, 'users');
    }

    /** `unique` reads the table, so an address held by a deleted customer counts as taken. */
    private function validateIdentity(Request $request, ?User $current): void
    {
        $request->validate([
            'username' => ['nullable', 'string', 'max:191', Rule::unique('users', 'username')->ignore($current)],
            'email' => [...CmsEmail::rules($request->input('email'), $current?->email), Rule::unique('users', 'email')->ignore($current)],
        ], [
            'username.unique' => 'Another customer (perhaps a deleted one) already has this username.',
            'email.unique' => 'Another customer (perhaps a deleted one) already has this email address.',
        ]);
    }

    public function update(Request $request, $id)
    {
        CmsDraftFlag::strip($request);

        // A KYC decision is made in the review queue, which checks the documents the
        // reviewer saw are still the current ones. A form save here wrote back whatever
        // status it had loaded, so it could approve unseen documents or undo a review.
        $request->request->remove('verification_statuses_id');
        $request->request->remove('rejection_reason');
        $request->query->remove('verification_statuses_id');
        $request->query->remove('rejection_reason');

        // The row is held through the vendor save. An old form would hand back a price tier or
        // API access that was taken away since.
        DB::transaction(function () use ($request, $id) {
            $current = User::withoutGlobalScope('cms_draft_flag')->whereKey($id)->lockForUpdate()->firstOrFail();

            if (CmsRecordVersion::isStale($request->input(CmsRecordVersion::FIELD), $current)) {
                throw ValidationException::withMessages([CmsRecordVersion::FIELD => [CmsRecordVersion::MESSAGE]]);
            }

            $this->validateIdentity($request, $current);

            $this->cmsPageController->update($request, $id, 'users');
        });

        return url(config('hellotree.cms_route_prefix') . '/users');
    }
}
