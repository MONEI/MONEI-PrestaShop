<?php

namespace PsMonei\Service\Agent;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * The gzip bytes of the agent product feed of one shop and mode (shop contract
 * v1.2, Product feed).
 *
 * The file lives under the cache directory, never in ps_configuration (a TEXT
 * column). It is fresh for 60 s; while another request rebuilds it, a copy of up
 * to 5 minutes is served.
 *
 * It takes the PrestaShop adapter, not AgentShopInterface, on purpose: the feed
 * and the payment callback are PrestaShop-side code, and only AgentOrder needs the
 * port.
 */
class AgentFeed
{
    private const FRESH = 60;
    private const STALE = 300;

    /** @var \Context */
    private $context;
    /** @var PrestaShopAgentShop */
    private $shop;
    /** @var string */
    private $mode;

    public function __construct(\Context $context, PrestaShopAgentShop $shop, string $mode)
    {
        $this->context = $context;
        $this->shop = $shop;
        $this->mode = $mode;
    }

    /**
     * @return string|null the gzip bytes; null while another request rebuilds and no
     *                     copy of up to 5 minutes exists
     */
    public function body(): ?string
    {
        $fresh = $this->cached(self::FRESH);
        if ($fresh !== null) {
            return $fresh;
        }

        $gzip = null;
        $isLocked = $this->shop->withLock('agent_feed_' . (int) $this->context->shop->id . '_' . $this->mode, 0, function () use (&$gzip) {
            // Another request may have rebuilt it since the first read.
            $gzip = $this->cached(self::FRESH);
            if ($gzip !== null) {
                return;
            }

            $bytes = gzencode($this->jsonLines());
            if ($bytes === false) {
                throw new \RuntimeException('gzencode failed');
            }
            $this->store($bytes);
            $gzip = $bytes;
        });

        return $isLocked ? $gzip : $this->cached(self::STALE);
    }

    private function path(): string
    {
        return _PS_CACHE_DIR_ . 'monei/agent-feed-' . (int) $this->context->shop->id . '-' . $this->mode . '.jsonl.gz';
    }

    private function cached(int $maxAge): ?string
    {
        $path = $this->path();
        clearstatcache(true, $path);
        $modified = @filemtime($path);
        if ($modified === false || time() - $modified >= $maxAge) {
            return null;
        }
        $bytes = @file_get_contents($path);

        return $bytes === false ? null : $bytes;
    }

    /**
     * Write to a temporary file and rename it, so a reader never sees half a file.
     */
    private function store(string $gzip): void
    {
        $path = $this->path();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create ' . $dir);
        }
        $temporary = $path . '.' . getmypid() . '.tmp';
        if (file_put_contents($temporary, $gzip) !== strlen($gzip) || !rename($temporary, $path)) {
            @unlink($temporary);

            throw new \RuntimeException('Cannot write ' . $path);
        }
    }

    private function jsonLines(): string
    {
        $this->pinContext();
        $idShop = (int) $this->context->shop->id;
        $idLang = (int) $this->context->language->id;
        $currency = (string) $this->context->currency->iso_code;
        $shared = $this->sharedFields($idShop, $idLang);
        // With stock management off, core sells every product and its quantity is stale.
        $isStockManaged = (bool) \Configuration::get('PS_STOCK_MANAGEMENT');

        $lines = '';
        foreach ($this->productIds($idShop) as $idProduct) {
            $product = new \Product($idProduct, false, $idLang, $idShop);
            foreach ($this->items($product, $idLang) as $item) {
                $id = $item['idAttribute'] ? $idProduct . '-' . $item['idAttribute'] : (string) $idProduct;
                if (!$this->shop->isSellable($id)) {
                    continue;
                }
                $row = AgentFeedRow::build(
                    [
                        'itemId' => $id,
                        'title' => $item['variant'] ? $product->name . ' - ' . implode(', ', $item['variant']) : (string) $product->name,
                        'description' => self::plainText((string) ($product->description ?: $product->description_short)),
                        'brand' => (string) \Manufacturer::getNameById((int) $product->id_manufacturer),
                        'url' => (string) $this->context->link->getProductLink($product, null, null, null, $idLang, $idShop, $item['idAttribute'] ?: null),
                        'imageUrl' => $this->imageUrl($product, $item['idAttribute'], $idLang, $idShop),
                        'availability' => !$isStockManaged || \StockAvailable::getQuantityAvailableByProduct($idProduct, $item['idAttribute'] ?: null, $idShop) > 0 ? 'in_stock' : 'backorder',
                        'groupId' => $item['idAttribute'] ? (string) $idProduct : null,
                        'variant' => $item['variant'],
                    ] + $shared,
                    $this->shop->unitPrice($idProduct, $item['idAttribute'], true),
                    $this->shop->unitPrice($idProduct, $item['idAttribute'], false),
                    $currency
                );
                if ($row !== null) {
                    $lines .= json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                }
            }
            \Product::resetStaticCache();
        }

        return $lines;
    }

    /**
     * One public file serves every visitor, so the rows are built as the quote
     * prices them, never in the language, currency, group or country of the
     * visitor whose request rebuilds the file.
     */
    private function pinContext(): void
    {
        $this->context->language = new \Language((int) \Configuration::get('PS_LANG_DEFAULT'));
        $this->context->currency = new \Currency((int) \Configuration::get('PS_CURRENCY_DEFAULT'));
        $this->context->country = new \Country((int) \Configuration::get('PS_COUNTRY_DEFAULT'));
        $this->context->customer = new \Customer();
    }

    /**
     * @return array the row fields every product shares
     */
    private function sharedFields(int $idShop, int $idLang): array
    {
        $tos = new \CMS((int) \Configuration::get('PS_CONDITIONS_CMS_ID'), $idLang, $idShop);
        $isTosPublished = \Validate::isLoadedObject($tos) && $tos->active && $tos->isAssociatedToShop($idShop);
        $storeCountry = (int) \Configuration::get('PS_SHOP_COUNTRY_ID') ?: (int) \Configuration::get('PS_COUNTRY_DEFAULT');

        return [
            'sellerName' => (string) \Configuration::get('PS_SHOP_NAME'),
            'sellerUrl' => (string) $this->context->link->getBaseLink($idShop, true),
            'sellerTos' => $isTosPublished ? (string) $this->context->link->getCMSLink($tos, null, true, $idLang, $idShop) : null,
            'targetCountries' => array_values(array_column(\Country::getCountries($idLang, true), 'iso_code')),
            'storeCountry' => (string) \Country::getIsoById($storeCountry),
        ];
    }

    /**
     * Active, visible and orderable products of the shop. With customer groups on,
     * only products the guest group may see: the quote's guest is in that group.
     *
     * @return int[]
     */
    private function productIds(int $idShop): array
    {
        $guestAccess = \Group::isFeatureActive()
            ? ' AND EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'category_product` cp INNER JOIN `' . _DB_PREFIX_ . 'category_group` cg ON cg.`id_category` = cp.`id_category`'
                . ' WHERE cp.`id_product` = ps.`id_product` AND cg.`id_group` = ' . (int) \Configuration::get('PS_GUEST_GROUP') . ')'
            : '';
        $rows = \Db::getInstance()->executeS(
            'SELECT ps.`id_product` FROM `' . _DB_PREFIX_ . 'product_shop` ps WHERE ps.`id_shop` = ' . $idShop
            . ' AND ps.`active` = 1 AND ps.`available_for_order` = 1 AND ps.`visibility` <> \'none\'' . $guestAccess
            . ' ORDER BY ps.`id_product`',
            true,
            false
        );

        return array_map('intval', array_column(is_array($rows) ? $rows : [], 'id_product'));
    }

    /**
     * The product itself, or each of its combinations: a product with combinations
     * has no row of its own, as the quote needs the combination in the line id.
     *
     * @return array<int, array{idAttribute: int, variant: array<string, string>}>
     */
    private function items(\Product $product, int $idLang): array
    {
        $variants = [];
        foreach ($product->getAttributeCombinations($idLang) as $combination) {
            $variants[(int) $combination['id_product_attribute']][(string) $combination['group_name']] = (string) $combination['attribute_name'];
        }
        if (!$variants) {
            return [['idAttribute' => 0, 'variant' => []]];
        }

        $items = [];
        foreach ($variants as $idAttribute => $variant) {
            $items[] = ['idAttribute' => $idAttribute, 'variant' => $variant];
        }

        return $items;
    }

    private function imageUrl(\Product $product, int $idAttribute, int $idLang, int $idShop): string
    {
        $image = $idAttribute ? \Image::getBestImageAttribute($idShop, $idLang, (int) $product->id, $idAttribute) : null;
        if (empty($image['id_image'])) {
            $image = \Product::getCover((int) $product->id);
        }
        if (empty($image['id_image'])) {
            return '';
        }

        return (string) $this->context->link->getImageLink(
            (string) $product->link_rewrite,
            (int) $product->id . '-' . (int) $image['id_image'],
            \ImageType::getFormattedName('large')
        );
    }

    private static function plainText(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
}
