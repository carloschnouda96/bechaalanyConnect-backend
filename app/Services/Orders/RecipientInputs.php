<?php

namespace App\Services\Orders;

use App\Order;
use App\Product;
use App\ProductsVariation;
use App\Support\PhoneNumber;

/**
 * The single answer to "what does checkout ask for, and is the answer acceptable".
 *
 * Layered: the inputs a supplier declares for the variation (`input_fields`, rewritten by
 * the sync) win; otherwise the product type decides, exactly as it always has:
 *
 *   1 direct recharge → user id     3 telecom → phone     4 coin → user id
 *   2 code            → nothing     5 social  → link
 *
 * Validation uses only our own fixed rule per kind. A supplier never sends a pattern that
 * is evaluated here.
 *
 * Only the columns an input names are written, so a stale value for the other column can
 * never reach an order. The storefront and the reseller API share this, because both go
 * through OrderPlacement.
 */
final class RecipientInputs
{
    /** @return InputSpec[] */
    public static function for(ProductsVariation $variation): array
    {
        $declared = $variation->input_fields;

        if (is_array($declared) && $declared !== []) {
            return array_map(fn ($input) => InputSpec::fromArray($input), $declared);
        }

        return self::forType((int) ($variation->product->product_type_id ?? 0));
    }

    /** @return InputSpec[] */
    public static function forType(int $type): array
    {
        return match ($type) {
            Product::TYPE_PHONE => [new InputSpec(InputSpec::PRIMARY_PHONE, InputKind::PHONE)],
            Product::TYPE_USER_ID, Product::TYPE_COIN => [new InputSpec(InputSpec::PRIMARY_USER, InputKind::USER_ID)],
            Product::TYPE_SOCIAL => [new InputSpec(InputSpec::PRIMARY_USER, InputKind::LINK)],
            default => [],
        };
    }

    /**
     * Validate and normalise what the customer sent.
     *
     * @param array<string,mixed> $input  recipient_user, recipient_phone_number, recipient_fields[]
     * @return array{recipient_user:?string,recipient_phone_number:?string,snapshot:array<int,array<string,mixed>>}
     * @throws OrderPlacementException
     */
    public static function resolve(ProductsVariation $variation, array $input): array
    {
        $result = ['recipient_user' => null, 'recipient_phone_number' => null, 'snapshot' => []];
        $extra = is_array($input['recipient_fields'] ?? null) ? $input['recipient_fields'] : [];

        foreach (self::for($variation) as $spec) {
            $raw = match ($spec->key) {
                InputSpec::PRIMARY_USER => $input['recipient_user'] ?? null,
                InputSpec::PRIMARY_PHONE => $input['recipient_phone_number'] ?? null,
                default => $extra[$spec->key] ?? null,
            };
            $value = is_scalar($raw) ? trim((string) $raw) : '';

            if ($value === '') {
                if ($spec->required) {
                    throw self::missing($spec);
                }

                continue;
            }

            $value = self::normalise($spec, $value);

            match ($spec->key) {
                InputSpec::PRIMARY_USER => $result['recipient_user'] = $value,
                InputSpec::PRIMARY_PHONE => $result['recipient_phone_number'] = $value,
                default => null,
            };

            $result['snapshot'][] = [
                'key' => $spec->key,
                'kind' => $spec->kind,
                'label' => self::labelFor($spec),
                'value' => $value,
            ];
        }

        return $result;
    }

    /**
     * Display lines for an order: from the snapshot when it has one, else from the legacy
     * columns with default labels, so an order placed before the snapshot reads the same.
     *
     * @return array<int,array{label:string,value:string}>
     */
    public static function displayLines(Order $order, string $locale = 'en'): array
    {
        $locale = in_array($locale, ['en', 'ar'], true) ? $locale : 'en';
        $lines = [];

        if (is_array($order->recipient_inputs) && $order->recipient_inputs !== []) {
            foreach ($order->recipient_inputs as $row) {
                $label = $row['label'][$locale] ?? $row['label']['en'] ?? __('inputs.' . ($row['kind'] ?? 'text'), [], $locale);
                $value = (string) ($row['value'] ?? '');
                if (($row['kind'] ?? null) === InputKind::PHONE) {
                    $value = PhoneNumber::lebaneseDisplay($value) ?? $value;
                }
                if (($row['kind'] ?? null) === InputKind::AMOUNT) {
                    $value = '$' . $value;
                }
                $lines[] = ['label' => (string) $label, 'value' => $value];
            }

            return $lines;
        }

        if (filled($order->recipient_user)) {
            $lines[] = ['label' => __('inputs.user_id', [], $locale), 'value' => (string) $order->recipient_user];
        }
        if (filled($order->recipient_phone_number)) {
            $lines[] = ['label' => __('inputs.phone', [], $locale), 'value' => (string) $order->recipient_phone_number];
        }

        return $lines;
    }

    /** The amount an order was placed for, in cents, or null when it is not an amount order. */
    public static function amountCents(?array $snapshot): ?int
    {
        foreach ($snapshot ?? [] as $row) {
            if (($row['kind'] ?? null) === InputKind::AMOUNT) {
                return AmountPricing::toCents((string) ($row['value'] ?? ''));
            }
        }

        return null;
    }

    private static function missing(InputSpec $spec): OrderPlacementException
    {
        if ($spec->key === InputSpec::PRIMARY_PHONE) {
            return new OrderPlacementException('recipient_phone_required', __('api.orders.phone_required'), 422);
        }
        if ($spec->key === InputSpec::PRIMARY_USER) {
            return new OrderPlacementException('recipient_user_required', __('api.orders.user_id_required'), 422);
        }

        return new OrderPlacementException(
            'recipient_field_required',
            __('api.orders.recipient_field_required', ['label' => self::labelFor($spec)[app()->getLocale()] ?? self::labelFor($spec)['en']]),
            422,
            ['field' => $spec->key],
        );
    }

    private static function invalid(InputSpec $spec): OrderPlacementException
    {
        $label = self::labelFor($spec);

        return new OrderPlacementException(
            'recipient_invalid',
            __('api.orders.recipient_invalid', ['label' => $label[app()->getLocale()] ?? $label['en']]),
            422,
            ['field' => $spec->key, 'kind' => $spec->kind],
        );
    }

    /** @throws OrderPlacementException */
    private static function normalise(InputSpec $spec, string $value): string
    {
        switch ($spec->kind) {
            case InputKind::PHONE:
                // A Lebanese mobile line (Alfa, touch, …), written however the customer likes
                // ("03 123 456", "+961 71 123 456", Arabic digits) and stored in one shape,
                // 03123456 / 71123456, so staff and every supplier connector read the same thing.
                // Strict here only: a connector never calls isLebaneseMobile(), so an older
                // order is never failed by a newer rule.
                if (!PhoneNumber::isLebaneseMobile($value)) {
                    throw new OrderPlacementException('recipient_invalid', __('api.orders.invalid_lebanese_mobile'), 422, [
                        'field' => $spec->key,
                        'kind' => $spec->kind,
                    ]);
                }

                return (string) PhoneNumber::toLebaneseNational($value);

            case InputKind::WHATSAPP:
                $e164 = PhoneNumber::toE164($value, (string) config('services.swift.whatsapp_default_cc', '961'));
                if ($e164 === null) {
                    throw self::invalid($spec);
                }

                return $e164;

            case InputKind::NUMBER:
                if (!preg_match('/^[0-9]{1,32}$/', $value)) {
                    throw self::invalid($spec);
                }

                return $value;

            case InputKind::SELECT:
                $allowed = array_map(fn ($o) => (string) ($o['value'] ?? ''), $spec->options ?? []);
                if (!in_array($value, $allowed, true)) {
                    throw self::invalid($spec);
                }

                return $value;

            case InputKind::AMOUNT:
                $cents = AmountPricing::toCents($value);
                $min = AmountPricing::rangeCents($spec, 'min');
                $max = AmountPricing::rangeCents($spec, 'max');
                $step = AmountPricing::rangeCents($spec, 'step');
                if ($cents === null || $cents < $min || $cents > $max || $cents % $step !== 0) {
                    $figures = ['min' => AmountPricing::format($min), 'max' => AmountPricing::format($max), 'step' => AmountPricing::format($step)];
                    throw new OrderPlacementException('recipient_invalid', __('api.orders.invalid_amount', $figures), 422, [
                        'field' => $spec->key,
                        'kind' => $spec->kind,
                    ] + $figures);
                }

                return AmountPricing::format($cents);

            default: // USER_ID, LINK, TEXT
                // The number typed on an Arabic or Persian keyboard is the one the supplier must
                // get. Not for links and free text, where the characters are part of the answer.
                if ($spec->kind === InputKind::USER_ID) {
                    $value = PhoneNumber::foldDigits($value);
                }
                if (mb_strlen($value) > 255 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                    throw self::invalid($spec);
                }

                return $value;
        }
    }

    /** @return array<string,string> */
    private static function labelFor(InputSpec $spec): array
    {
        return [
            'en' => $spec->label['en'] ?? __('inputs.' . $spec->kind, [], 'en'),
            'ar' => $spec->label['ar'] ?? __('inputs.' . $spec->kind, [], 'ar'),
        ];
    }
}
