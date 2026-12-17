<?php

namespace PsMonei\Service\Agent;

/**
 * One OpenAI product object of the agent product feed (shop contract v1.2, Product feed).
 */
final class AgentFeedRow
{
    /**
     * @param array{itemId: string, title: string, description: string, brand: string, sellerName: string,
     *              url: string, imageUrl: string, availability: string, targetCountries: string[],
     *              storeCountry: string, sellerUrl: string, sellerTos: ?string, groupId: ?string,
     *              variant: array<string, string>} $product
     * @param int $activeMinor the price the quote charges for one unit, minor units
     * @param int $regularMinor the same price with no reduction, minor units
     *
     * @return array|null null skips the row
     */
    public static function build(array $product, int $activeMinor, int $regularMinor, string $currency): ?array
    {
        // The quote refuses every other currency with price_changed.
        if ($activeMinor <= 0 || $product['url'] === '' || $product['imageUrl'] === '' || !AgentOrder::isSupportedCurrency($currency)) {
            return null;
        }

        $prices = $regularMinor > $activeMinor
            ? ['price' => self::price($regularMinor, $currency), 'sale_price' => self::price($activeMinor, $currency)]
            : ['price' => self::price($activeMinor, $currency)];

        $row = [
            'item_id' => $product['itemId'],
            'title' => $product['title'],
            'description' => $product['description'] !== '' ? $product['description'] : $product['title'],
            'brand' => $product['brand'] !== '' ? $product['brand'] : $product['sellerName'],
            'seller_name' => $product['sellerName'],
            'url' => $product['url'],
            'image_url' => $product['imageUrl'],
            'availability' => $product['availability'],
            'target_countries' => $product['targetCountries'],
            'store_country' => $product['storeCountry'],
        ] + $prices + ['seller_url' => $product['sellerUrl']];

        if ($product['sellerTos'] !== null) {
            $row['seller_tos'] = $product['sellerTos'];
        }
        if ($product['groupId'] !== null) {
            $row['group_id'] = $product['groupId'];
            $row['listing_has_variations'] = true;
            $row['variant_dict'] = (object) $product['variant'];
        }

        return $row;
    }

    /**
     * Every v1.2 currency has two decimals, so the minor amount is major x 100.
     */
    private static function price(int $minor, string $currency): string
    {
        return sprintf('%d.%02d %s', intdiv($minor, 100), $minor % 100, $currency);
    }
}
