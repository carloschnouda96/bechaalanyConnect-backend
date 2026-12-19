<?php

/** CMS-only two-factor knobs. The customer side lives in config/services.php (`two_factor`). */
return [
    // Kill switch. Off: the CMS signs in with a password alone, exactly as before.
    'enabled' => (bool) env('CMS_2FA_ENABLED', true),
    // On: every admin must enrol at their next sign-in. Off: enrolment is voluntary.
    'enforced' => (bool) env('CMS_2FA_ENFORCED', true),
    // How long a password-checked, not yet second-factor-checked sign-in stays open.
    'pending_ttl' => 300,
    'max_attempts_per_pending' => 5,
    'issuer' => env('CMS_2FA_ISSUER', 'Bechaalany Connect CMS'),
];
