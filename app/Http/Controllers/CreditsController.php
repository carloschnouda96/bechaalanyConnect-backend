<?php

namespace App\Http\Controllers;

use App\CreditsTransfer;
use App\CreditsType;
use App\FixedSetting;
use App\Support\AfterResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class CreditsController extends Controller
{
    private const MAX_PENDING_TOPUPS = 10;

    //Get all credits types
    public function getCredits(Request $request)
    {
        $credits_types = CreditsType::orderBy('ht_pos')->get();

        return response()->json([
            'credits_types' => $credits_types,
        ]);
    }
    //Get user credits
    public function getUserCredits(Request $request)
    {
        $statuses = [
            'accepted' => CreditsTransfer::STATUS_APPROVED,
            'pending' => CreditsTransfer::STATUS_PENDING,
            'rejected' => CreditsTransfer::STATUS_REJECTED,
        ];
        $status = $request->validate(['status' => ['sometimes', Rule::in(array_keys($statuses))]])['status'] ?? null;
        $limit = min(100, max(1, (int) $request->get('limit', 10)));
        $credits = CreditsTransfer::where('users_id', auth()->id())
            ->when($status, fn ($query) => $query->where('statuses_id', $statuses[$status]))
            ->with(['credits_types'])
            ->orderBy('created_at', 'desc')
            ->paginate($limit);

        return response()->json([
            'credits' => $credits->items(),
            'total' => $credits->total(),
            'current_page' => $credits->currentPage(),
            'per_page' => $credits->perPage(),
            'last_page' => $credits->lastPage()
        ]);
    }

    //Get single credit type by slug
    public function getSingleCreditType($locale, $slug)
    {
        $credit_type = CreditsType::where('slug', $slug)->firstOrFail();

        return response()->json([
            'credit_type' => $credit_type,
        ]);
    }

    /** The largest single top-up a customer can ask for. */
    public const MAX_TOPUP = 999999.99;

    //Handle transfer credit request
    public function transferCreditRequest(Request $request)
    {
        // Null-safe: FixedSetting::first()->admin_email fataled when the settings row
        // was missing or draft-flagged, blocking every credit request.
        $admin_email = FixedSetting::adminEmail();

        //get Current User
        $user = $request->user();

        if ($user->verification_status !== 'approved') {
            return response()->json(['message' => __('api.credits.kyc_required')], 403);
        }

        // Validate the request data
        $validatedData = $request->validate([
            // Two decimals, because that is what the record holds: 10.555 was confirmed as
            // 10.555 and credited as 10.56. The ceiling keeps a request inside what a balance
            // can hold; the old one let through an amount no approval could ever credit.
            'amount' => ['required', 'numeric', 'min:1', 'max:' . self::MAX_TOPUP, 'regex:/^\d+(\.\d{1,2})?$/'],
            'receipt_image' => 'required|image|mimes:jpeg,png,jpg,gif,webp|max:5120',
            'credits_types_id' => 'required|integer|exists:credits_types,id',
        ]);

        // Each request stores a 5 MB file and mails the admin, and nothing would ever clean
        // up a pile of top-ups nobody can act on.
        $pending = CreditsTransfer::where('users_id', $user->id)
            ->where('statuses_id', CreditsTransfer::STATUS_PENDING)
            ->count();
        if ($pending >= self::MAX_PENDING_TOPUPS) {
            return response()->json([
                'message' => __('api.credits.too_many_pending'),
                'code' => 'too_many_pending_topups',
            ], 429);
        }

        // PRIVATE disk: a payment receipt is a bank/wallet screenshot carrying the
        // customer's name, account or phone number and transfer reference. On the
        // `public` disk these were served straight off public/storage/receipts/ with
        // no authentication. Reachable now only via the owner-scoped route below
        // (or the admin panel).
        $receiptImagePath = $request->file('receipt_image')->store('receipts', 'private');

        // A file with no row is on no list and counts towards no cap.
        try {
            $transferRequest = new CreditsTransfer();
            $transferRequest->users_id = $user->id;
            $transferRequest->amount = $validatedData['amount'];
            $transferRequest->receipt_image = $receiptImagePath;
            $transferRequest->credits_types_id = $validatedData['credits_types_id'];
            $transferRequest->statuses_id = CreditsTransfer::STATUS_PENDING;
            $transferRequest->save();
        } catch (\Throwable $e) {
            Storage::disk('private')->delete($receiptImagePath);

            throw $e;
        }

        if ($admin_email) {
            $subject = __('emails.subjects.new_credit_request') . ' - ' . $user->username;

            // After the reply: the request is saved and visible in the CMS, and a slow mail server
            // must not make the customer think it failed and send it again.
            AfterResponse::run(function () use ($user, $transferRequest, $admin_email, $subject) {
                Mail::send('emails.admin-new-credit-transfer-request', compact('user', 'transferRequest'), function ($message) use ($admin_email, $subject) {
                    $message->to($admin_email)->subject($subject);
                });
            }, 'Credit transfer admin notification failed', ['transfer_id' => $transferRequest->id]);
        }

        return response()->json([
            'message' => __('api.credits.request_submitted'),
            'transfer_request' => $transferRequest,
        ]);
    }

    /**
     * Stream a payment receipt.
     *
     * Reached through a temporary signed URL (see routes/api.php `credits.receipt`),
     * because the storefront renders receipts in an <img> tag which cannot send an
     * Authorization header. Authorisation therefore lives in the signature: a URL is
     * only ever minted while serialising a transfer through an owner-scoped query
     * (CreditsController::getUserCredits filters on users_id), and the `signed`
     * middleware rejects any URL that was altered or has expired.
     */
    public function receipt(Request $request, $id)
    {
        $transfer = CreditsTransfer::find($id);

        if (!$transfer || blank($transfer->receipt_image)) {
            return response()->json(['message' => __('api.credits.receipt_not_found'), 'code' => 'not_found'], 404);
        }

        foreach (['private', 'public'] as $disk) {
            // `public` is checked as a fallback so receipts uploaded before the move
            // keep working until the migrate command has run.
            if (Storage::disk($disk)->exists($transfer->receipt_image)) {
                return Storage::disk($disk)->response(
                    $transfer->receipt_image,
                    null,
                    ['Cache-Control' => 'private, max-age=0, no-store']
                );
            }
        }

        return response()->json(['message' => __('api.credits.receipt_not_found'), 'code' => 'not_found'], 404);
    }
}
