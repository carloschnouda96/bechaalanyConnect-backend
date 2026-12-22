<?php

namespace App\Services\TwoFactor;

/** Eight one-time codes, `xxxxx-xxxxx`, shown once and stored only as sha256. */
class RecoveryCodes
{
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789'; // no look-alikes (i l o 0 1)

    /** @return array{plain: string[], hashes: string[]} */
    public function generate(int $count = 8): array
    {
        $plain = [];
        for ($i = 0; $i < $count; $i++) {
            $plain[] = $this->chunk(5) . '-' . $this->chunk(5);
        }

        return ['plain' => $plain, 'hashes' => array_map([$this, 'hash'], $plain)];
    }

    public function hash(string $code): string
    {
        return hash('sha256', $this->normalise($code));
    }

    public function normalise(string $input): string
    {
        return strtolower(preg_replace('/[\s-]+/', '', $input));
    }

    public function looksLikeRecoveryCode(string $input): bool
    {
        return (bool) preg_match('/^[a-z0-9]{10}$/', $this->normalise($input));
    }

    /** @return string|null the matching stored hash (to remove), compared in constant time */
    public function match(string $input, array $hashes): ?string
    {
        $candidate = $this->hash($input);
        $found = null;
        foreach ($hashes as $hash) {
            if (hash_equals((string) $hash, $candidate)) {
                $found = $hash;
            }
        }

        return $found;
    }

    private function chunk(int $length): string
    {
        $out = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < $length; $i++) {
            $out .= self::ALPHABET[random_int(0, $max)];
        }

        return $out;
    }
}
