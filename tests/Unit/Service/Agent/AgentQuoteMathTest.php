<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit\Service\Agent;

use PHPUnit\Framework\TestCase;
use PsMonei\Service\Agent\AgentQuoteMath;

/**
 * MONEI checks every quote by the v1.2 quote rules 1-6 and refuses one that fails
 * as invalid_shop_response; the agent then sees 503. The total must also be the
 * cart total that validateOrder charges, or the paid order lands in an error state.
 * Expected values are hand-computed from the inputs.
 */
class AgentQuoteMathTest extends TestCase
{
    private const NO_DISCOUNT = ['discount' => 0, 'discountTax' => 0];

    /**
     * Bug: an integer id, a float amount or a missing field makes MONEI refuse every
     * quote (v1.2 test 27).
     */
    public function testTheContractExampleQuoteIsTheExactJson(): void
    {
        $quote = AgentQuoteMath::build(
            [['id' => '42', 'title' => 'Organic cotton T-shirt', 'quantity' => 2, 'net' => 2000, 'tax' => 420]],
            self::contractOptions(),
            'flat_rate:1',
            self::NO_DISCOUNT + ['total' => 3025],
            'EUR',
            []
        );

        $this->assertSame(
            '{"lines":[{"id":"42","title":"Organic cotton T-shirt","quantity":2,"unitAmount":1000,"amountTax":420,"amountTotal":2420}],"shippingOptions":[{"id":"flat_rate:1","title":"Flat rate","amount":500},{"id":"local_pickup:2","title":"Local pickup","amount":0}],"totals":{"subtotal":2000,"tax":525,"shipping":500,"total":3025},"currency":"EUR","messages":[]}',
            json_encode($quote)
        );
    }

    /**
     * Bug: a negative amount reaches MONEI as a 200 body instead of the v1.2 422. A
     * module can give a product discount larger than the line nets.
     *
     * @dataProvider discountLargerThanTheLines
     */
    public function testADiscountLargerThanTheLinesGivesNull(int $lineTax, int $discount, int $discountTax): void
    {
        $this->assertNull(AgentQuoteMath::build(
            [['id' => '42', 'title' => 'Mug', 'quantity' => 1, 'net' => 1000, 'tax' => $lineTax]],
            [],
            null,
            ['discount' => $discount, 'discountTax' => $discountTax, 'total' => 0],
            'EUR',
            []
        ));
    }

    public function discountLargerThanTheLines(): array
    {
        return [
            // The cart total of 0 would lift the net of -500 back to 0.
            'the net goes negative' => [0, 1500, 0],
            'the tax goes negative' => [210, 1000, 315],
        ];
    }

    /**
     * Bug: a valid cart with a tax-free line answers 422. The discount tax belongs to
     * the taxed line only; spread on the nets, it gives the tax-free line a tax of -10.
     */
    public function testADiscountOnAMixedRateCartLeavesTheTaxFreeLineAtZeroTax(): void
    {
        $quote = AgentQuoteMath::build(
            [
                ['id' => '1', 'title' => 'Mug', 'quantity' => 1, 'net' => 1000, 'tax' => 210],
                ['id' => '12', 'title' => 'Book', 'quantity' => 1, 'net' => 1000, 'tax' => 0],
            ],
            [],
            null,
            ['discount' => 200, 'discountTax' => 21, 'total' => 1989],
            'EUR',
            []
        );

        $this->assertSame([
            ['id' => '1', 'title' => 'Mug', 'quantity' => 1, 'unitAmount' => 900, 'amountTax' => 189, 'amountTotal' => 1089],
            ['id' => '12', 'title' => 'Book', 'quantity' => 1, 'unitAmount' => 900, 'amountTax' => 0, 'amountTotal' => 900],
        ], $quote['lines']);
        $this->assertSame(['subtotal' => 1800, 'tax' => 189, 'shipping' => 0, 'total' => 1989], $quote['totals']);
    }

    /**
     * Bug: MONEI refuses every quote on the totals check. A line net of 1000 for 3
     * units is no whole unit price, and the cart total is rounded once, so it is a
     * cent off the line sum: the cent goes to the last line.
     */
    public function testTheTotalsAddUpToTheCartTotal(): void
    {
        $quote = AgentQuoteMath::build(
            [
                ['id' => '1', 'title' => 'Mug', 'quantity' => 3, 'net' => 1000, 'tax' => 210],
                ['id' => '2-9', 'title' => 'T-shirt (M)', 'quantity' => 1, 'net' => 499, 'tax' => 105],
            ],
            [['id' => '2', 'title' => 'My carrier', 'amount' => 500, 'tax' => 105]],
            '2',
            self::NO_DISCOUNT + ['total' => 2420],
            'EUR',
            []
        );

        $this->assertSame([
            'lines' => [
                ['id' => '1', 'title' => 'Mug', 'quantity' => 3, 'unitAmount' => 333, 'amountTax' => 210, 'amountTotal' => 1210],
                ['id' => '2-9', 'title' => 'T-shirt (M)', 'quantity' => 1, 'unitAmount' => 500, 'amountTax' => 105, 'amountTotal' => 605],
            ],
            'shippingOptions' => [['id' => '2', 'title' => 'My carrier', 'amount' => 500]],
            'totals' => ['subtotal' => 1500, 'tax' => 420, 'shipping' => 500, 'total' => 2420],
            'currency' => 'EUR',
            'messages' => [],
        ], $quote);
    }

    /**
     * Bug: the first quote of a physical cart is invalid_shop_response. With no
     * selected shipping, shipping is 0 and tax is exactly the line taxes (rule 5).
     */
    public function testNoSelectedShippingAddsNoShippingOrShippingTax(): void
    {
        $quote = AgentQuoteMath::build(
            [['id' => '42', 'title' => 'Organic cotton T-shirt', 'quantity' => 2, 'net' => 2000, 'tax' => 420]],
            self::contractOptions(),
            null,
            self::NO_DISCOUNT + ['total' => 2420],
            'EUR',
            []
        );

        $this->assertSame(['subtotal' => 2000, 'tax' => 420, 'shipping' => 0, 'total' => 2420], $quote['totals']);
    }

    /**
     * Bug: the quote total is a cent off validateOrder's total, which gives an
     * error-state order. A 10% automatic rule (100 net, 21 tax) over nets 333, 333
     * and 334 gives shares of 33, 33 and the remaining 34; its free shipping makes
     * the selected carrier 0 with no shipping tax.
     */
    public function testAnAutomaticRuleFoldsIntoTheLinesWithTheRemainderOnTheLast(): void
    {
        $quote = AgentQuoteMath::build(
            [
                ['id' => '1', 'title' => 'Mug', 'quantity' => 1, 'net' => 333, 'tax' => 70],
                ['id' => '2', 'title' => 'Poster', 'quantity' => 1, 'net' => 333, 'tax' => 70],
                ['id' => '3-5', 'title' => 'T-shirt (M)', 'quantity' => 2, 'net' => 334, 'tax' => 70],
            ],
            [
                ['id' => '1', 'title' => 'My carrier', 'amount' => 700, 'tax' => 147, 'freeShipping' => true],
                ['id' => '2', 'title' => 'Express', 'amount' => 1200, 'tax' => 252],
            ],
            '1',
            ['discount' => 100, 'discountTax' => 21, 'total' => 1089],
            'EUR',
            []
        );

        $this->assertSame([
            'lines' => [
                ['id' => '1', 'title' => 'Mug', 'quantity' => 1, 'unitAmount' => 300, 'amountTax' => 63, 'amountTotal' => 363],
                ['id' => '2', 'title' => 'Poster', 'quantity' => 1, 'unitAmount' => 300, 'amountTax' => 63, 'amountTotal' => 363],
                ['id' => '3-5', 'title' => 'T-shirt (M)', 'quantity' => 2, 'unitAmount' => 150, 'amountTax' => 63, 'amountTotal' => 363],
            ],
            'shippingOptions' => [
                ['id' => '1', 'title' => 'My carrier', 'amount' => 0],
                ['id' => '2', 'title' => 'Express', 'amount' => 1200],
            ],
            'totals' => ['subtotal' => 900, 'tax' => 189, 'shipping' => 0, 'total' => 1089],
            'currency' => 'EUR',
            'messages' => [],
        ], $quote);
    }

    /**
     * Bug: rounding puts more of the discount on the last line than it holds, so a
     * valid cart (five 0.01 lines, a 0.02 rule) gets 422 and the agent sees 503.
     */
    public function testARoundingRemainderLargerThanTheLastLineMovesToTheLinesBefore(): void
    {
        $lines = [];
        foreach (['1', '2', '3', '4', '5'] as $id) {
            $lines[] = ['id' => $id, 'title' => 'Sticker ' . $id, 'quantity' => 1, 'net' => 1, 'tax' => 0];
        }

        $quote = AgentQuoteMath::build($lines, [], null, ['discount' => 2, 'discountTax' => 0, 'total' => 3], 'EUR', []);

        $this->assertSame([0, 1, 1, 1, 0], array_column($quote['lines'], 'amountTotal'));
        $this->assertSame(['subtotal' => 3, 'tax' => 0, 'shipping' => 0, 'total' => 3], $quote['totals']);
    }

    private static function contractOptions(): array
    {
        return [
            ['id' => 'flat_rate:1', 'title' => 'Flat rate', 'amount' => 500, 'tax' => 105],
            ['id' => 'local_pickup:2', 'title' => 'Local pickup', 'amount' => 0, 'tax' => 0],
        ];
    }
}
