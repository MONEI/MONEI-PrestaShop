<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use PsMonei\Service\Order\PaidOrderGuard;

/**
 * PaidOrderGuard: what a callback may do to an existing order. Every row names the
 * bug it catches.
 */
class PaidOrderGuardTest extends TestCase
{
    /**
     * @dataProvider decisions
     */
    public function testTheGuardDecision(bool $isOrderPaid, string $status, bool $isOrderPayment, string $expected): void
    {
        $this->assertSame($expected, PaidOrderGuard::decide($isOrderPaid, $status, $isOrderPayment));
    }

    public function decisions(): array
    {
        return [
            // Bug: a late failure of another payment re-points the payment createRefund finds.
            'paid, FAILED of another payment' => [true, 'FAILED', false, 'ignore'],
            // Bug: an authorization of another payment moves a paid order back.
            'paid, AUTHORIZED of another payment' => [true, 'AUTHORIZED', false, 'ignore'],
            // Bug: a second success is silently kept, with no note to refund it.
            'paid, SUCCEEDED of another payment' => [true, 'SUCCEEDED', false, 'flag'],
            // Bug: a second charge whose SUCCEEDED callback was lost is paid out with no note.
            'paid, PAID_OUT of another payment' => [true, 'PAID_OUT', false, 'flag'],
            // Bug: the paying payment's retry after a crash is flagged for a refund.
            'paid, SUCCEEDED of the order payment' => [true, 'SUCCEEDED', true, 'apply'],
            // Bug: the guard blocks the failure of an unpaid order.
            'not paid, FAILED' => [false, 'FAILED', false, 'apply'],
        ];
    }
}
