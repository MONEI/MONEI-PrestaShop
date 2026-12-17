<?php

namespace PsMonei\Service\Order;

/**
 * What a payment callback may do to an order that already exists.
 *
 * A paid order keeps its state and the payment that paid it. A payment that is
 * not the order's own payment changes nothing; a second success of it gets an
 * order note so staff refund it. The order's own payment is applied, so its
 * callback can repair rows a crash left out.
 *
 * Pure, so the unit suite can load it.
 */
final class PaidOrderGuard
{
    /** PAID_OUT follows SUCCEEDED, and is the only success callback when that one was lost. */
    public const SUCCESS_STATUSES = ['SUCCEEDED', 'PAID_OUT'];

    /**
     * @param bool $isOrderPaid the order has reached a paid state, read inside the lock
     * @param string $status the MONEI status of the payment
     * @param bool $isOrderPayment the payment is the one the order records, or the order records none
     *
     * @return string apply: process the callback as usual; ignore: change nothing;
     *                flag: change nothing but add a refund note
     */
    public static function decide(bool $isOrderPaid, string $status, bool $isOrderPayment): string
    {
        if (!$isOrderPaid || $isOrderPayment) {
            return 'apply';
        }

        return in_array($status, self::SUCCESS_STATUSES, true) ? 'flag' : 'ignore';
    }
}
