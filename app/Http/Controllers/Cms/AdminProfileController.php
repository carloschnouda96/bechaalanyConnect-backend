<?php

namespace App\Http\Controllers\Cms;

use App\Http\Controllers\Controller;
use App\Support\AdminHierarchy;
use Hellotreedigital\Cms\Controllers\CmsController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * An admin's own profile. The vendor checks only that the two password fields match, so anyone
 * at an unlocked browser could replace the password with one letter. A new password now needs
 * the current one and the staff password rule; the rest of the save is the vendor's.
 */
class AdminProfileController extends Controller
{
    public function update(Request $request, CmsController $vendor)
    {
        $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'password' => ['nullable', 'confirmed', AdminHierarchy::passwordRule()],
            'current_password' => ['required_with:password', 'nullable', 'string'],
        ], [
            'current_password.required_with' => 'Enter your current password to set a new one.',
        ]);

        if ($request->filled('password')
            && ! Hash::check((string) $request->input('current_password'), Auth::guard('admin')->user()->getAuthPassword())) {
            throw ValidationException::withMessages(['current_password' => 'Your current password is not correct.']);
        }

        return $vendor->editProfile($request);
    }
}
