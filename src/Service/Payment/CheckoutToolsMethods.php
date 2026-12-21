<?php

namespace PsMonei\Service\Payment;

/**
 * The MONEI payment methods of the checkout tools contract v1 (monei.js
 * `registerCheckoutTools`), built from the options PaymentOptionService gives the
 * checkout. So the tools list exactly what the page shows.
 *
 * Flow: `embedded` = a MONEI component on the page that a MONEI tool drives (card,
 * Bizum), `redirect` = the MONEI payment page, `click` = a button only the buyer
 * can press (PayPal, Apple Pay, Google Pay).
 *
 * Pure: no PrestaShop classes, so the unit suite can load it.
 */
final class CheckoutToolsMethods
{
    /**
     * @param array<int, array{name: string, binary?: bool}> $paymentOptions From PaymentOptionService::getPaymentOptions()
     *
     * @return array<int, array{method: string, flow: string}>
     */
    public static function build(array $paymentOptions): array
    {
        $methods = [];

        foreach ($paymentOptions as $option) {
            $flow = self::getFlow($option['name'], !empty($option['binary']));

            // A saved card is one more option of the card method; the summary reports it
            // as a saved card selection, not as a method.
            if ($flow !== null) {
                $methods[] = ['method' => $option['name'], 'flow' => $flow];
            }
        }

        return $methods;
    }

    /**
     * @return string|null null for an option that is not a payment method of the contract
     */
    private static function getFlow(string $name, bool $isOnPage)
    {
        switch ($name) {
            case 'card':
            case 'bizum':
                return $isOnPage ? 'embedded' : 'redirect';
            case 'paypal':
                return $isOnPage ? 'click' : 'redirect';
            case 'applePay':
            case 'googlePay':
                return 'click';
            case 'mbway':
            case 'multibanco':
                return 'redirect';
            default:
                return null;
        }
    }
}
