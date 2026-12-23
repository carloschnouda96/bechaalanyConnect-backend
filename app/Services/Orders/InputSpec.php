<?php

namespace App\Services\Orders;

/**
 * One thing the checkout asks for. `toArray()` is the shape shipped to the storefront and
 * the reseller API, and the shape a supplier connector declares in SupplierProduct::$inputs.
 */
final class InputSpec
{
    public const PRIMARY_USER = 'recipient_user';
    public const PRIMARY_PHONE = 'recipient_phone_number';

    /**
     * @param array<string,string>|null $label   ['en' => …, 'ar' => …]; null = the storefront default for the kind
     * @param array<int,array{value:string,label:array<string,string>}>|null $options  SELECT only
     * @param array{min:float,max:float,step:float,chunk:float}|null $range  AMOUNT only, in dollars; `chunk` is the biggest single transfer
     */
    public function __construct(
        public readonly string $key,
        public readonly string $kind,
        public readonly bool $required = true,
        public readonly ?array $label = null,
        public readonly ?array $options = null,
        public readonly ?array $range = null,
    ) {
    }

    /** True when the value is stored in one of the two order columns rather than only in the snapshot. */
    public function isPrimary(): bool
    {
        return in_array($this->key, [self::PRIMARY_USER, self::PRIMARY_PHONE], true);
    }

    /** @param array<string,mixed> $data  @throws \InvalidArgumentException */
    public static function fromArray(array $data): self
    {
        $key = (string) ($data['key'] ?? '');
        $kind = (string) ($data['kind'] ?? '');

        if (!preg_match('/^[a-z0-9_]{1,40}$/', $key)) {
            throw new \InvalidArgumentException("Invalid input key \"{$key}\".");
        }
        if (!in_array($kind, InputKind::ALL, true)) {
            throw new \InvalidArgumentException("Invalid input kind \"{$kind}\".");
        }
        if ($kind === InputKind::SELECT && empty($data['options'])) {
            throw new \InvalidArgumentException("Select input \"{$key}\" has no options.");
        }

        if ($kind === InputKind::AMOUNT) {
            $range = is_array($data['range'] ?? null) ? $data['range'] : [];
            foreach (['min', 'max', 'step', 'chunk'] as $bound) {
                if (!is_numeric($range[$bound] ?? null) || $range[$bound] <= 0) {
                    throw new \InvalidArgumentException("Amount input \"{$key}\" has no valid {$bound}.");
                }
            }
        }

        return new self(
            $key,
            $kind,
            (bool) ($data['required'] ?? true),
            isset($data['label']) && is_array($data['label']) ? $data['label'] : null,
            isset($data['options']) && is_array($data['options']) ? $data['options'] : null,
            $kind === InputKind::AMOUNT ? $data['range'] : null,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return array_filter([
            'key' => $this->key,
            'kind' => $this->kind,
            'required' => $this->required,
            'label' => $this->label,
            'options' => $this->options,
            'range' => $this->range,
        ], fn ($v) => $v !== null);
    }

    /**
     * Validate a supplier-declared list (SupplierProduct::$inputs) before it is stored.
     *
     * @param array<int,array<string,mixed>> $inputs
     * @return array<int,array<string,mixed>>  normalised
     * @throws \InvalidArgumentException
     */
    public static function normaliseList(array $inputs): array
    {
        if (count($inputs) > 10) {
            throw new \InvalidArgumentException('A variation can declare at most 10 inputs.');
        }

        $seen = [];
        $out = [];

        foreach ($inputs as $input) {
            $spec = self::fromArray($input);

            if (isset($seen[$spec->key])) {
                throw new \InvalidArgumentException("Input \"{$spec->key}\" is declared twice.");
            }
            $seen[$spec->key] = true;
            $out[] = $spec->toArray();
        }

        return $out;
    }
}
