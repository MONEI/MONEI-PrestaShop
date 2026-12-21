<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use PsMonei\Service\Payment\CheckoutToolsMethods;

/**
 * The flow of a method tells the agent which tool pays with it. A wrong flow sends
 * the agent to a tool that does not exist on the page, or lets monei_place_order
 * submit a method only the buyer can pay with.
 */
class CheckoutToolsMethodsTest extends TestCase
{
    public function testEmbeddedCardAndBizumAreDrivenOnThePage(): void
    {
        $this->assertSame(
            [['method' => 'card', 'flow' => 'embedded'], ['method' => 'bizum', 'flow' => 'embedded']],
            CheckoutToolsMethods::build([
                ['name' => 'card', 'binary' => true],
                ['name' => 'bizum', 'binary' => true],
            ])
        );
    }

    public function testCardAndBizumWithRedirectOpenTheMoneiPaymentPage(): void
    {
        $this->assertSame(
            [['method' => 'card', 'flow' => 'redirect'], ['method' => 'bizum', 'flow' => 'redirect']],
            CheckoutToolsMethods::build([
                ['name' => 'card', 'binary' => false],
                ['name' => 'bizum', 'binary' => false],
            ])
        );
    }

    public function testPayPalIsABuyerClickOnThePageAndARedirectOtherwise(): void
    {
        $this->assertSame([['method' => 'paypal', 'flow' => 'click']], CheckoutToolsMethods::build([['name' => 'paypal', 'binary' => true]]));
        $this->assertSame([['method' => 'paypal', 'flow' => 'redirect']], CheckoutToolsMethods::build([['name' => 'paypal', 'binary' => false]]));
    }

    public function testWalletsNeedTheBuyerAndPortugueseMethodsRedirect(): void
    {
        $this->assertSame(
            [
                ['method' => 'googlePay', 'flow' => 'click'],
                ['method' => 'mbway', 'flow' => 'redirect'],
                ['method' => 'multibanco', 'flow' => 'redirect'],
            ],
            CheckoutToolsMethods::build([
                ['name' => 'googlePay', 'binary' => true],
                ['name' => 'mbway', 'binary' => false],
                ['name' => 'multibanco', 'binary' => false],
            ])
        );
    }

    public function testSavedCardsAddNoMethod(): void
    {
        // Each saved card is an option of its own. Listed as methods, they would give
        // `card` twice or an unknown method, and monei.js refuses the whole summary.
        $this->assertSame(
            [['method' => 'card', 'flow' => 'embedded']],
            CheckoutToolsMethods::build([
                ['name' => 'card', 'binary' => true],
                ['name' => 'tokenized_card', 'title' => 'VISA ****4242'],
                ['name' => 'tokenized_card', 'title' => 'MASTERCARD ****4444'],
            ])
        );
    }
}
