<?php

namespace App\Services\Suppliers;

/**
 * The catalog sync refused to import one supplier row, on purpose. The row is rolled
 * back and counted as an error, and `$code` plus the message are what the admin sees on
 * Supplier health (SupplierCatalogSync::issues()), so a refusal is never just a number.
 */
class SupplierRowRefused extends \RuntimeException
{
    public const MAPPED_MISSING = 'mapped_missing';
    public const MAPPED_FOREIGN = 'mapped_foreign';
    public const MAPPED_TYPE_MISMATCH = 'mapped_type_mismatch';
    public const LOCKED_MISSING = 'locked_missing';
    public const LOCKED_TYPE_MISMATCH = 'locked_type_mismatch';
    public const GROUP_FOREIGN = 'group_foreign';
    public const GROUP_TYPE_MISMATCH = 'group_type_mismatch';

    public function __construct(public readonly string $refusalCode, string $message)
    {
        parent::__construct($message);
    }

    public function reason(): string
    {
        return $this->refusalCode;
    }

    /** What an admin can do about it. */
    public static function hint(string $code): string
    {
        return match ($code) {
            self::MAPPED_TYPE_MISMATCH => 'Open Supplier imports, edit this category, and pick a Product whose Product Type matches (Social Media Service for 1xpanel Default services), or change that product\'s type.',
            self::MAPPED_FOREIGN, self::MAPPED_MISSING => 'Open Supplier imports, edit this category, and map it to a product you created yourself.',
            self::LOCKED_TYPE_MISMATCH, self::LOCKED_MISSING => 'Open the variation and use "Send back", or move it to a product of the right type.',
            self::GROUP_TYPE_MISMATCH => 'This category mixes service kinds. Untick "Group as single product" on the category, or map it to a product.',
            self::GROUP_FOREIGN => 'Another supplier already owns this grouped product. Untick "Group as single product" on the category.',
            'db_too_long' => 'A name or id from the supplier is longer than the database allows.',
            'db_charset' => 'The supplier sent a character (such as an emoji) the database column cannot store.',
            default => 'See storage/logs/laravel.log for the full error.',
        };
    }
}
