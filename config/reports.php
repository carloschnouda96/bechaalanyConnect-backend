<?php

return [
    'orders' => [
        // Longest period one report may cover.
        'max_days' => 366,
        // PDF is memory-hungry (mPDF); above this the CSV or a shorter period is the answer.
        'pdf_max_rows' => 1000,
        // Order dates are stored in UTC; a Lebanese reporting period is in local time.
        'timezone' => 'Asia/Beirut',
        'preview_rows' => 50,
    ],
];
