<?php

namespace App\Services\Suppliers;

/**
 * Normalised view of a single supplier product, produced by every connector's
 * fetchCatalog(). This is the one vocabulary SupplierCatalogSync understands —
 * each supplier's quirks (Yassen per-unit pricing vs Swift per-1000 rates,
 * `available` flags vs presence-implies-available, differing field names) are
 * absorbed by the connector before this DTO is built.
 */
class SupplierProduct
{
    public function __construct(
        /** Supplier's own product/service id (stored as external_id). */
        public string $externalId,
        public string $name,
        /** Supplier category id used to group/allow-list imports. */
        public string $categoryExternalId,
        public string $categoryName,
        public ?string $categoryImage,
        /** Cost for ONE unit, already normalised (e.g. Swift rate / 1000). */
        public float $unitCost,
        /** Whether the supplier currently offers this product. */
        public bool $available,
        /** Local product_type_id driving the storefront purchase form. */
        public int $productTypeId,
        /** Allowed amounts / {min,max} range for the quantity selector, or null. */
        public ?array $qtyValues = null,
        /** Supplier-native type label kept for reference (e.g. "package", "Default"). */
        public ?string $externalType = null,
        /**
         * Per-product image URL, when the supplier offers one (only U-Manage does —
         * Yassen exposes a category image only, Swift/1xpanel/usharez none). Applied
         * on first import only; an admin's CMS upload is never overwritten.
         */
        public ?string $image = null,
        /**
         * Customer-facing service details (quality, speed, refill, link, start
         * time, drop, notes, average time) — only Perfect Panel connectors that
         * scrape their panel's public services page fill it. null = "this run has
         * no details", which leaves whatever is stored untouched.
         */
        public ?array $details = null,
        /**
         * Staff-only record of what the supplier offers for this row (usharez
         * quota: source, price and cost in LBP, every competing row). Stored in
         * products_variations.supplier_offer, which is hidden from the public
         * payload. null = "this run has none", which keeps what is stored.
         */
        public ?array $supplierOffer = null,
        /**
         * What checkout must ask the customer for, as InputSpec arrays (key, kind,
         * required, label, options). null = this connector declares nothing, so the
         * product type decides; [] = explicitly no input. Stored in
         * products_variations.input_fields on every sync.
         */
        public ?array $inputs = null,
    ) {
    }
}
