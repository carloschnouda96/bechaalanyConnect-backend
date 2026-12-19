<?php

namespace App\Services\Topupapp;

use App\Services\Suppliers\SupplierApiException;

/** HTTP 429, or a call made while a 429's Retry-After is still running. Retryable; nothing was processed. */
class TopupappRateLimitedException extends SupplierApiException
{
}
