<?php

namespace PsMonei\Service\Monei;

/**
 * Whether a failed MONEI payment create is a refusal, so no payment exists and
 * the buyer or agent may try again. Anything else may have created the payment.
 *
 * Pure: no PrestaShop classes, so the unit suite can load it.
 */
final class CreateRefusal
{
    /**
     * @param int $httpStatus the HTTP status of the MONEI answer; a connection
     *                        error carries a cURL code, never 4xx
     */
    public static function isRefusedStatus(int $httpStatus): bool
    {
        // 408: the request timed out and MONEI may still have created the payment.
        return $httpStatus >= 400 && $httpStatus < 500 && $httpStatus !== 408;
    }
}
