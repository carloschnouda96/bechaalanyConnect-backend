<?php

namespace App\Services\Catalog;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Who is looking at the catalog: a guest, or a customer of a given user type.
 *
 * Always built from the database user row (or from nobody), never from anything the client
 * sends, so a customer cannot claim a type. A customer with no user type sees what a guest
 * sees. Used by the Product / ProductsVariation `visibleTo()` scopes.
 */
final class CatalogAudience
{
    public const REQUEST_ATTRIBUTE = 'catalog_audience';

    private function __construct(public readonly ?int $userTypeId)
    {
    }

    public static function guest(): self
    {
        return new self(null);
    }

    public static function forUser(?User $user): self
    {
        return new self($user?->user_types_id ? (int) $user->user_types_id : null);
    }

    /**
     * The viewer of a public catalog request. The route is not behind auth:sanctum, so the
     * token is looked at without being required. An invalid or expired token is a guest.
     */
    public static function fromRequest(Request $request): self
    {
        $existing = $request->attributes->get(self::REQUEST_ATTRIBUTE);
        if ($existing instanceof self) {
            return $existing;
        }

        $user = $request->user('sanctum');

        return self::forUser($user instanceof User ? $user : null);
    }

    public function isGuest(): bool
    {
        return $this->userTypeId === null;
    }

    /** A stable label for cache keys and logs: "public" or "t:3". */
    public function key(): string
    {
        return $this->userTypeId === null ? 'public' : 't:' . $this->userTypeId;
    }
}
