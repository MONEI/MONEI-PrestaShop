<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit\Service;

use Monei\Model\Payment;
use PHPUnit\Framework\TestCase;
use PsMonei\Service\Monei\MoneiService;

/**
 * Saving the card token runs on every successful order. It must not stop the order
 * when the payment carries no card.
 */
class SaveMoneiTokenTest extends TestCase
{
    /**
     * Bug: a SUCCEEDED payment with a token but no payment method calls getCard() on
     * null, and the callback fails after the order was made.
     */
    public function testAPaymentWithoutAPaymentMethodSavesNothing(): void
    {
        // Without the constructor the repositories are null: a save attempt fails too.
        $service = (new \ReflectionClass(MoneiService::class))->newInstanceWithoutConstructor();

        $service->saveMoneiToken(new Payment(['id' => 'pay_1', 'status' => 'SUCCEEDED', 'payment_token' => 'tok_1']), 1);

        $this->addToAssertionCount(1);
    }
}
