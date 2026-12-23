<?php

namespace App\Services\Orders;

/** What kind of value a checkout input collects. Each kind has one fixed validation rule. */
final class InputKind
{
    public const USER_ID = 'user_id';
    public const PHONE = 'phone';
    public const WHATSAPP = 'whatsapp';
    public const LINK = 'link';
    public const TEXT = 'text';
    public const NUMBER = 'number';
    public const SELECT = 'select';
    /** A dollar amount within the spec's range, in fixed steps (see AmountPricing). */
    public const AMOUNT = 'amount';

    public const ALL = [self::USER_ID, self::PHONE, self::WHATSAPP, self::LINK, self::TEXT, self::NUMBER, self::SELECT, self::AMOUNT];
}
