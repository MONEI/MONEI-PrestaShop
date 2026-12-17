<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit\Service\Agent;

use PHPUnit\Framework\TestCase;
use PsMonei\Service\Agent\AgentFeedRow;

/**
 * The feed rows OpenAI shows to buyers (shop contract v1.2, Product feed). Expected
 * values are the contract's price rules and its `18.00 USD` format.
 */
class AgentFeedRowTest extends TestCase
{
    /**
     * Bug: a sale shows as the regular price, so the buyer never sees the discount.
     */
    public function testASaleSendsTheRegularPriceAndTheSalePrice(): void
    {
        $row = AgentFeedRow::build(self::product(), 1500, 1800, 'EUR');

        $this->assertSame('18.00 EUR', $row['price']);
        $this->assertSame('15.00 EUR', $row['sale_price']);
    }

    /**
     * Bug: a sale_price equal to the price advertises a sale that does not exist.
     */
    public function testNoReductionSendsOnlyThePrice(): void
    {
        $row = AgentFeedRow::build(self::product(), 1500, 1500, 'EUR');

        $this->assertSame('15.00 EUR', $row['price']);
        $this->assertArrayNotHasKey('sale_price', $row);
    }

    /**
     * Bug: a free or unpriced product is advertised (v1.2 price rule 3).
     */
    public function testAZeroActivePriceSkipsTheRow(): void
    {
        $this->assertNull(AgentFeedRow::build(self::product(), 0, 1800, 'EUR'));
    }

    /**
     * Bug: a shop in a currency the quote refuses (price_changed) advertises rows no
     * agent can buy.
     */
    public function testACurrencyOutsideTheContractSetSkipsTheRow(): void
    {
        $this->assertNull(AgentFeedRow::build(self::product(), 1500, 1500, 'JPY'));
    }

    /**
     * Bug: a row with no image reaches OpenAI, which refuses the feed (v1.2 "Skip a
     * row with no image or URL").
     */
    public function testARowWithNoImageIsSkipped(): void
    {
        $this->assertNull(AgentFeedRow::build(['imageUrl' => ''] + self::product(), 1500, 1500, 'EUR'));
    }

    /**
     * Bug: OpenAI cannot group the variants of one product.
     */
    public function testACombinationRowCarriesTheVariantFields(): void
    {
        $row = AgentFeedRow::build(
            ['itemId' => '1-2', 'groupId' => '1', 'variant' => ['Size' => 'M', 'Color' => 'Black']] + self::product(),
            1500,
            1500,
            'EUR'
        );

        $this->assertSame('1-2', $row['item_id']);
        $this->assertSame('1', $row['group_id']);
        $this->assertTrue($row['listing_has_variations']);
        $this->assertSame('{"Size":"M","Color":"Black"}', json_encode($row['variant_dict']));
    }

    private static function product(): array
    {
        return [
            'itemId' => '6',
            'title' => 'Mug',
            'description' => 'A mug',
            'brand' => 'Studio Design',
            'sellerName' => 'My shop',
            'url' => 'https://shop.example/6-mug.html',
            'imageUrl' => 'https://shop.example/6-large_default/mug.jpg',
            'availability' => 'in_stock',
            'targetCountries' => ['ES'],
            'storeCountry' => 'ES',
            'sellerUrl' => 'https://shop.example/',
            'sellerTos' => null,
            'groupId' => null,
            'variant' => [],
        ];
    }
}
