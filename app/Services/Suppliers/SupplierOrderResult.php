<?php

namespace App\Services\Suppliers;

/**
 * Normalised outcome of placing or polling a supplier order. Each connector maps
 * its own status vocabulary onto the three values below so the fulfillment engine
 * reacts uniformly:
 *   - COMPLETED / PENDING  → order stays APPROVED (PENDING is still being polled)
 *   - FAILED               → refund the customer + move the local order to REJECTED
 */
class SupplierOrderResult
{
    public const PENDING = 'pending';
    public const COMPLETED = 'completed';
    public const FAILED = 'failed';

    /** An order sent with its outcome unknown. Not polled; staff resolve it in the CMS. */
    public const PARKED_ID_PREFIX = 'parked-';

    /**
     * Key in `raw` (orders.external_response) for an order held PENDING because a person has to
     * decide it. Supplier health lists every order that carries it.
     */
    public const NEEDS_REVIEW = 'needs_review';

    /** Key in `raw` for a code the supplier delivered after the order already had another one. */
    public const UNUSED_CODE = 'unused_code';

    /**
     * Key in `raw` when a person, not the supplier, recorded the delivery. A purchase that is
     * accepted after that is a second one; seen first by a status check, it is the same one.
     */
    public const BY_HAND = 'delivered_by_hand';

    /** NEEDS_REVIEW plus the per-connector flags that came before it. */
    public const REVIEW_KEYS = [
        self::NEEDS_REVIEW,
        'usharez_needs_review',
        'umanage_needs_review',
        'topupapp_needs_review',
        'bycel_needs_review',
    ];

    /** Why a stored supplier response asks for a person, or null when it does not. */
    public static function reviewReason($raw): ?string
    {
        if (!is_array($raw)) {
            return null;
        }

        foreach (self::REVIEW_KEYS as $key) {
            if (!empty($raw[$key])) {
                return is_string($raw[$key]) ? $raw[$key] : 'needs_review';
            }
        }

        return null;
    }

    public function __construct(
        /** The supplier's order id, when one was returned. */
        public ?string $externalOrderId,
        /** One of PENDING | COMPLETED | FAILED. */
        public string $status,
        /** Raw decoded supplier payload, persisted to orders.external_response. */
        public array $raw = [],
    ) {
    }
}
