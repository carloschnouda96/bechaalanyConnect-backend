<?php

namespace App\Http\Middleware;

use Hellotreedigital\Cms\Models\AdminRole;
use Hellotreedigital\Cms\Models\AdminRolePermission;
use Hellotreedigital\Cms\Models\CmsPage;
use Hellotreedigital\Cms\Models\CmsLog;
use Closure;
use Illuminate\Validation\ValidationException;
use Route;
use Auth;
use View;
use Str;

/**
 * App-owned copy of the vendor AdminMiddleware (vendor/ is not deployed from this repo).
 * Only these things differ, so re-copy with care if the package is updated:
 *  - PATCH is refused: the vendor treats it as a read. The CMS forms use PUT.
 *  - A percent-encoded path is refused: routing matches the decoded path while the rights
 *    below are worked out from the raw one, so %65dit read as "show", not "edit".
 *  - A role admin cannot act on a super admin, whichever controller a route reaches. A route
 *    cache keeps the vendor's PUT|PATCH resource route ahead of the app's override.
 *  - A role admin cannot write Admin roles, change their own role, or touch or hand out a role
 *    that holds rights theirs lacks (App\Support\AdminHierarchy).
 *  - The CMS log is written after the permission check, with the record id from the route.
 *    A body field called id could otherwise name the wrong record.
 *  - A super admin's changes are logged like everybody else's. The vendor logged role admins only.
 *    A change that was refused leaves no row.
 */
class CmsAdminMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle($request, Closure $next, $guard = null)
    {
        if(($request->route()->getName() !== 'admin-profile' && $request->route()->getName() !== 'admin-profile-edit') ||
        (($request->route()->getName() == 'admin-profile' || $request->route()->getName() == 'admin-profile-edit') && !session()->has('success'))){
            if($request->cookie('hellotree_cms_login_date') && Auth::guard('admin')->user()){
                $value = $request->cookie('hellotree_cms_login_date');
                if($value && Auth::guard('admin')->user()->reset_password_date){
                    if(Auth::guard('admin')->user()->reset_password_date > $value){
                        Auth::guard('admin')->logout();
                    }
                }
            }
        }
        
        
        // Get admin
        $admin = Auth::guard('admin')->user();

        // Check if login page
        if (Route::currentRouteName() == 'admin-login') {
            if ($admin) return redirect(route('admin-home'));
            return $next($request);
        }

        if (!$admin) return redirect()->guest(route('admin-login'));

        if ($request->isMethod('patch')) abort(403);

        $rawPath = $request->getPathInfo();
        if (rawurldecode($rawPath) !== $rawPath) abort(400);

        $admin = $admin->toArray();

        // Get CMS pages
        $cms_pages = [];
        $cms_pages_db = CmsPage::orderBy('ht_pos')->get()->toArray();
        foreach ($cms_pages_db as $cms_page_db) $cms_pages[$cms_page_db['route']] = $cms_page_db;

        // If admin doesn't have a role id then he is a super admin, otherwise he is not and should get the admin permissions
        if ($admin['admin_role_id']) {
            // Get role permissions
            $admin_role_permissions = [];
            $admin_role_permissions_db = AdminRolePermission::where('admin_role_id', $admin['admin_role_id'])->get();

            // Add permissions to $cms_pages array
            foreach ($cms_pages as $key => $cms_page) {
                $page_found_in_permissions = false;
                if (!$cms_page['hidden']) {
                    foreach ($admin_role_permissions_db as $admin_role_permission_db) {
                        if ($admin_role_permission_db['cms_page_id'] == $cms_pages[$key]['id']) {
                            $cms_pages[$key]['permissions'] = [
                                'browse' => $admin_role_permission_db['browse'],
                                'read' => $admin_role_permission_db['read'],
                                'edit' => $admin_role_permission_db['edit'],
                                'add' => $admin_role_permission_db['add'],
                                'delete' => $admin_role_permission_db['delete'],
                            ];
                            $page_found_in_permissions = true;
                        }
                    }
                }
                if (!$page_found_in_permissions) {
                    $cms_pages[$key]['permissions'] = [
                        'browse' => 0,
                        'read' => 0,
                        'edit' => 0,
                        'add' => 0,
                        'delete' => 0,
                    ];
                }
            }
        } else {
            // Give the super admin all permissions
            foreach ($cms_pages as $key => $cms_page) {
                $cms_pages[$key]['permissions'] = [
                    'browse' => 1,
                    'read' => 1,
                    'edit' => 1,
                    'add' => 1,
                    'delete' => 1,
                ];
            }
        }

        // Group cms pages by parent
        $cms_pages_grouped = [];
        $last_page_added = null;
        foreach ($cms_pages as $cms_page) {
            if ($cms_page['permissions']['browse']) {
                if ($last_page_added && $last_page_added['parent_icon'] == $cms_page['parent_icon'] && $last_page_added['parent_title'] == $cms_page['parent_title']) {
                    $cms_pages_grouped[count($cms_pages_grouped) - 1]['pages'][] = $cms_page;
                } else {
                    $cms_pages_grouped[] = [
                        'icon' => $cms_page['parent_icon'],
                        'title' => $cms_page['parent_title'],
                        'pages' => [$cms_page],
                    ];
                }
                $last_page_added = $cms_page;
            }
        }

        // Save $admin in request
        $admin['cms_pages'] = $cms_pages;
        $admin['cms_pages_grouped'] = $cms_pages_grouped;
        $request->attributes->add(compact('admin'));

        // If admin have role id then he is not a super then, therefore we should check the permissions
        if ($admin['admin_role_id']) {
            // Get route prefix
            $cms_route_prefix = config('hellotree.cms_route_prefix');

            // Get requested path route
            $requested_path = substr(request()->path(), strlen($cms_route_prefix));
            if (Str::startsWith($requested_path, '/')) $requested_path = substr($requested_path, 1);

            $request_path_array = explode('/', $requested_path);
            if (!isset($request_path_array[0]) || !$request_path_array[0]) $request_path_array[0] = 'home';

            // Check if the requested page is not the home page nor profile
            if ($request_path_array[0] != 'home' && $request_path_array[0] != 'profile' && $request_path_array[0] != 'logout' && $request_path_array[0] != 'ckeditor') {
                $route = $request_path_array[0];

                // Checking if requested page is available in the CMS pages array
                if (!isset($admin['cms_pages'][$route])) abort(403);

                // Check permissions
                $admin_page_permission = $admin['cms_pages'][$route]['permissions'];
                // Guarding the record itself, because this check cannot be bypassed by route order.
                if ($route === 'admins' && isset($request_path_array[1]) && $request_path_array[1] !== 'create') {
                    $targets = array_filter(array_map('intval', explode(',', $request_path_array[1])));
                    if ($targets && \Hellotreedigital\Cms\Models\Admin::whereIn('id', $targets)->whereNull('admin_role_id')->exists()) {
                        abort(403);
                    }
                }

                // What a role admin may write on Admins and Admin roles (see AdminHierarchy).
                if (in_array($route, ['admins', 'admin-roles'], true) && ($request->isMethod('post') || $request->isMethod('put') || $request->isMethod('delete'))) {
                    $refusal = \App\Support\AdminHierarchy::refusal((int) $admin['id'], (int) $admin['admin_role_id'], $route, $request_path_array[1] ?? null, $request);
                    if ($refusal) abort(403, $refusal);
                }

                if ($request->isMethod('post')) {
                    if (!$admin_page_permission['add']) abort(403);
                } elseif ($request->isMethod('delete')) {
                    if (!$admin_page_permission['delete']) abort(403);
                } elseif ($request->isMethod('put')) {
                    if (!$admin_page_permission['edit']) abort(403);
                } else {
                    // Get Method
                    if (!isset($request_path_array[1])) { // Index page
                        if (!$admin_page_permission['browse']) abort(403);
                    } elseif ($request_path_array[1] == 'create') { // Create page
                        if (!$admin_page_permission['add']) abort(403);
                    } elseif ($request_path_array[1] == 'order') { // Order page
                        if (!$admin_page_permission['edit']) abort(403);
                    } elseif (isset($request_path_array[2]) && $request_path_array[2] == 'edit') { // Edit page
                        if (!$admin_page_permission['edit']) abort(403);
                    } else { // Show page
                        if (!$admin_page_permission['read']) abort(403);
                    }
                }
            }
        }

        // Written before the change, so one that crashes half way still leaves a trace.
        $entry = $this->log($request, $admin);
        $response = $next($request);

        if ($entry && $this->wasRefused($response)) {
            $entry->delete();
        }

        return $response;
    }

    /** Nothing was changed: a 4xx, or a form sent back to the page with its messages. */
    private function wasRefused($response): bool
    {
        return $response->isClientError() || ($response->exception ?? null) instanceof ValidationException;
    }

    /** One row per change: who, which page, which record. Never what was typed. */
    private function log($request, array $admin): ?CmsLog
    {
        [, $route, $second, $third] = array_pad($request->segments(), 4, null);
        // Pages without a row of their own (an own profile, the sign-out) have nothing to point at.
        $page = $admin['cms_pages'][$route] ?? null;
        $isUpload = $second === 'edit' && $third === 'images';

        if (!$page || $isUpload) return null;

        [$action, $recordId] = match (true) {
            $request->isMethod('post') => ['created', null],
            $request->isMethod('delete') => ['deleted', $this->recordId($request)],
            $request->isMethod('put') => $second === 'order' ? ['ordered', ''] : ['edited', $this->recordId($request)],
            default => [null, null],
        };

        if (!$action) return null;

        return CmsLog::create(array_filter([
            'admin_id' => $admin['id'],
            'cms_page_id' => $page['id'],
            // A long selection does not fit the column, and the save failed on it.
            'record_id' => $recordId === null ? null : Str::limit((string) $recordId, 185),
            'action' => $action,
        ], fn ($value) => $value !== null));
    }

    private function recordId($request)
    {
        $parameters = $request->route()->originalParameters();

        return $parameters['id'] ?? (array_values($parameters)[0] ?? null);
    }
}
