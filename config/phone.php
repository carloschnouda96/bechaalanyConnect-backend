<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Lebanese mobile numbers
    |--------------------------------------------------------------------------
    | National significant number (no leading 0) of a Lebanese mobile line, from
    | Google's libphonenumber metadata for territory LB (checked 2026-12-15):
    | 03x and 81x, 70x/71x, 76x except 762, 787-789, 790-794. 3x numbers have 7
    | digits, the rest 8. Alfa and touch ranges interleave, so the operator cannot
    | be told from the prefix.
    */
    'lb_mobile_pattern' => '(?:(?:3|81)\d|7(?:[01]\d|6[013-9]|8[7-9]|9[0-4]))\d{5}',

    /*
    | A range the pattern does not know yet (for example "86", which the client's
    | brief lists but neither source confirms) is an env change + config:clear, not
    | a deploy. Comma-separated national prefixes, no leading 0.
    */
    'lb_mobile_extra_prefixes' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('LB_MOBILE_EXTRA_PREFIXES', ''))
    ))),

];
