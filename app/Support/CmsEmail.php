<?php

namespace App\Support;

/** The vendor form never checks what is typed into an email field. */
final class CmsEmail
{
    /**
     * An address already stored is let through as it is: staff may not know the right one and
     * still have to be able to change the rest of the record.
     *
     * @return string[]
     */
    public static function rules(mixed $posted, ?string $stored = null): array
    {
        return $stored !== null && $posted === $stored ? ['nullable'] : ['nullable', 'email', 'max:191'];
    }
}
