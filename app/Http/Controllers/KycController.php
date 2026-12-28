<?php

namespace App\Http\Controllers;

use App\FixedSetting;
use App\Models\User;
use App\Support\AfterResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class KycController extends Controller
{
    private const ALREADY_SUBMITTED = [User::VERIFICATION_PENDING, User::VERIFICATION_APPROVED];

    /**
     * Receive the user's identity documents (ID front/back + selfie),
     * mark the account as pending verification and notify the admin.
     */
    public function submit(Request $request)
    {
        $requestedLocale = app()->getLocale();

        /** @var User $user */
        $user = $request->user();

        if (in_array((int) $user->verification_statuses_id, self::ALREADY_SUBMITTED, true)) {
            return response()->json(['message' => __('api.kyc.already_submitted'), 'code' => 'kyc_already_submitted'], 409);
        }

        $request->validate([
            'id_front' => 'required|image|mimes:jpeg,png,jpg,webp|max:5120',
            'id_back' => 'required|image|mimes:jpeg,png,jpg,webp|max:5120',
            'selfie' => 'required|image|mimes:jpeg,png,jpg,webp|max:5120',
        ]);

        // Stored on the PRIVATE disk. These are government ID photos and a live
        // selfie; on the `public` disk they sat under public/storage/kyc/ and were
        // served unauthenticated to anyone who had (or guessed, or found in a log)
        // the URL. They are now only reachable through an authorising controller.
        $documents = [
            'id_front_image' => $request->file('id_front')->store('kyc', 'private'),
            'id_back_image' => $request->file('id_back')->store('kyc', 'private'),
            'selfie_image' => $request->file('selfie')->store('kyc', 'private'),
        ];

        // Decided again on the locked row: a double tap sends the documents several times at
        // once, and each request was signed in while the account was still unsubmitted.
        try {
            $previous = DB::transaction(function () use (&$user, $documents) {
                $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

                if (in_array((int) $user->verification_statuses_id, self::ALREADY_SUBMITTED, true)) {
                    return null;
                }

                $previous = [$user->id_front_image, $user->id_back_image, $user->selfie_image];
                $user->forceFill($documents + ['verification_statuses_id' => User::VERIFICATION_PENDING])->save();

                return $previous;
            });
        } catch (\Throwable $e) {
            $this->deleteDocuments($documents);

            throw $e;
        }

        if ($previous === null) {
            $this->deleteDocuments($documents);

            return response()->json(['message' => __('api.kyc.already_submitted'), 'code' => 'kyc_already_submitted'], 409);
        }

        // A rejected user resubmitting used to leave their previous three files
        // behind forever, so ID scans accumulated indefinitely with nothing pointing
        // at them. Only prune once the new paths are safely persisted.
        $this->deleteDocuments($previous);

        $admin_email = FixedSetting::adminEmail();
        if ($admin_email) {
            // After the reply: the documents are saved, and a second try would only be told
            // they were already submitted.
            AfterResponse::run(function () use ($user, $requestedLocale, $admin_email) {
                Mail::send('emails.kyc-submitted', compact('user', 'requestedLocale'), function ($message) use ($admin_email, $user) {
                    $message->to($admin_email)->subject(__('emails.subjects.kyc_submitted') . ' - ' . $user->username);
                });
            }, 'KYC admin email failed', ['user_id' => $user->id]);
        }

        return response()->json([
            'message' => __('api.kyc.submitted'),
            'verification_status' => $user->verification_status,
        ], 200);
    }

    /**
     * Remove files nothing points at any more. Tolerant of paths that were written to
     * the old `public` disk before the move, and of files that are already gone.
     *
     * @param  array<string|null>  $paths
     */
    private function deleteDocuments(array $paths): void
    {
        foreach (array_filter($paths) as $path) {
            foreach (['private', 'public'] as $disk) {
                try {
                    if (Storage::disk($disk)->exists($path)) {
                        Storage::disk($disk)->delete($path);
                    }
                } catch (\Throwable $e) {
                    // Never let cleanup failure surface as a failed KYC submission —
                    // the documents are already saved and the user is already pending.
                    Log::warning('Could not delete unused KYC document', [
                        'disk' => $disk,
                        'path' => $path,
                        'exception' => $e,
                    ]);
                }
            }
        }
    }
}
