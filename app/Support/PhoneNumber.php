<?php

namespace App\Support;

/**
 * Phone number shapes, in one place. Pure and static: no I/O, no config reads except
 * the default country code the caller passes in.
 *
 * Lebanese mobile numbers are 8 national digits where the leading 0 belongs to the
 * operator prefix (03…); international form drops it (+961 3 123456).
 */
final class PhoneNumber
{
    /** Digits only (a leading "+" or "00" is dropped); null unless that leaves 7-15 digits. */
    public static function clean(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', self::foldDigits((string) $raw));

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        return strlen($digits) >= 7 && strlen($digits) <= 15 ? $digits : null;
    }

    /**
     * E.164, "+9613123456". A number written with "+" or "00" is taken as international.
     * Without either, 7-8 digits (or a leading 0) are national and take $defaultCc; 9-15
     * digits are taken as already carrying their country code.
     */
    public static function toE164(?string $raw, string $defaultCc = '961'): ?string
    {
        $raw = trim((string) $raw);
        $digits = self::clean($raw);

        if ($digits === null) {
            return null;
        }

        $international = str_starts_with($raw, '+') || str_starts_with($raw, '00');

        if (!$international) {
            if (str_starts_with($digits, '0')) {
                $digits = $defaultCc . ltrim($digits, '0');
            } elseif (strlen($digits) <= 8) {
                $digits = $defaultCc . $digits;
            }
        }

        // "+961 03 …": the 0 is only dialled inside Lebanon. Other countries can need theirs.
        $digits = preg_replace('/^9610+/', '961', $digits);

        return strlen($digits) >= 8 && strlen($digits) <= 15 ? '+' . $digits : null;
    }

    /**
     * The number to keep on a customer's account, whose column holds digits only. Null when it
     * cannot be a phone number. The country is not guessed: a number typed without one stays so.
     */
    public static function forAccount(?string $raw): ?string
    {
        $digits = self::clean($raw);

        // The form puts the country code in front, and Lebanese customers type "03 …" after it.
        return $digits === null ? null : preg_replace('/^9610(?=\d{7}$)/', '961', $digits);
    }

    /** Arabic-Indic (٠-٩) and Persian (۰-۹) digits as ASCII; a customer's keyboard may produce them. */
    public static function foldDigits(string $text): string
    {
        return strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
    }

    /**
     * The national significant number of a Lebanese line: no 00961 / +961 / 961, no trunk 0
     * (so "03 123 456", "+961 3 123 456", "+961 03 123456" and "3123456" all give "3123456").
     * Lenient on purpose: it only strips, it never judges. Null when nothing usable is left.
     */
    public static function lebaneseNsn(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', self::foldDigits((string) $raw));

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if (str_starts_with($digits, '961') && strlen($digits) > 8) {
            $digits = substr($digits, 3);
        }
        $digits = ltrim($digits, '0');

        return strlen($digits) >= 7 && strlen($digits) <= 8 ? $digits : null;
    }

    /**
     * Strict: is this a Lebanese MOBILE number (not a landline, not foreign)? Used where a
     * customer or a staff member types a number, never by the supplier connectors, so an
     * order that was accepted under an older rule is never failed (and refunded) by a newer one.
     */
    public static function isLebaneseMobile(?string $raw): bool
    {
        $nsn = self::lebaneseNsn($raw);

        if ($nsn === null) {
            return false;
        }
        if (preg_match('/^(?:' . config('phone.lb_mobile_pattern') . ')$/', $nsn)) {
            return true;
        }

        foreach ((array) config('phone.lb_mobile_extra_prefixes', []) as $prefix) {
            if ($prefix !== '' && str_starts_with($nsn, ltrim($prefix, '0'))) {
                return true;
            }
        }

        return false;
    }

    /** "03 123 456" / "71 123 456" for people to read; null when it is not a Lebanese number. */
    public static function lebaneseDisplay(?string $raw): ?string
    {
        $national = self::toLebaneseNational($raw);

        if ($national === null) {
            return null;
        }

        // 03 123 456 and 71 123 456: two digits, then 3 and 3.
        return substr($national, 0, 2) . ' ' . substr($national, 2, 3) . ' ' . substr($national, 5);
    }

    /**
     * A Lebanese number in the shape a supplier wants. Styles: "national8" 03123456 (the
     * operator 0 stays), "strip_leading_zero" 3123456, "intl961" 9613123456, "e164" +9613123456.
     * Lenient (see lebaneseNsn); null when no 7-8 digit number can be found.
     */
    public static function toLebaneseNational(?string $raw, string $format = 'national8'): ?string
    {
        $nsn = self::lebaneseNsn($raw);

        if ($nsn === null) {
            return null;
        }

        return match ($format) {
            'strip_leading_zero' => $nsn,
            'intl961' => '961' . $nsn,
            'e164' => '+961' . $nsn,
            // 7-digit numbers (03…) keep the operator zero; 8-digit ones (71…, 81…) have none.
            default => strlen($nsn) === 7 ? '0' . $nsn : $nsn,
        };
    }
}
