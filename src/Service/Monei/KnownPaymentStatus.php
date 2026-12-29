<?php

namespace PsMonei\Service\Monei;

/**
 * The payment statuses this module can process.
 *
 * The SDK returns a status it does not know as MONEI sent it, and a newer SDK can
 * know a status that this module does not handle yet. A payment with a status that is
 * not in this list must change nothing in the shop: the order state map would read it
 * as failed, and the status columns are ENUMs.
 *
 * Pure, so the unit suite can load it.
 */
final class KnownPaymentStatus
{
    /** Each one is also in the ENUMs of sql/install.php. */
    public const ALL = [
        'PENDING',
        'PENDING_PROCESSING',
        'AUTHORIZED',
        'SUCCEEDED',
        'PAID_OUT',
        'FAILED',
        'CANCELED',
        'EXPIRED',
        'REFUNDED',
        'PARTIALLY_REFUNDED',
    ];

    /**
     * @param mixed $status the status of a payment as MONEI sent it
     */
    public static function includes($status): bool
    {
        return in_array($status, self::ALL, true);
    }

    /**
     * The log text for a status that is not in the list.
     *
     * @param mixed $status
     */
    public static function describeUnknown($status): string
    {
        return 'unknown payment status ' . substr((string) json_encode($status), 0, 60);
    }
}
