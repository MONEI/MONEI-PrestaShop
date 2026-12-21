<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

use PsMonei\Service\Payment\CheckoutToolsMethods;

/**
 * The store checkout as the MONEI checkout tools read it (contract v1 of monei.js
 * `registerCheckoutTools`): the amounts the module sends to MONEI for the cart of
 * this session, the MONEI payment methods with their flow, and the test mode.
 * views/js/front/monei-checkout-tools.js reads it on each summary, so a carrier
 * change is seen.
 *
 * Only the context cart: no cart id parameter, so no other cart can be read.
 */
class MoneiCheckouttoolsModuleFrontController extends ModuleFrontController
{
    public function postProcess()
    {
        header('Content-Type: application/json');
        header('Cache-Control: private, no-store');

        $cart = $this->context->cart;

        if (!$this->module->isWebMcpEnabled() || !Validate::isLoadedObject($cart) || !$this->module->isMoneiAvailable($cart)) {
            http_response_code(404);
            echo json_encode(['error' => 'No MONEI store checkout in this session']);
            exit;
        }

        try {
            echo json_encode($this->readCheckout($cart));
        } catch (Exception $e) {
            Monei::logError('[MONEI] Checkout tools could not read the cart [cart_id=' . (int) $cart->id . ', error=' . $e->getMessage() . ']');
            http_response_code(500);
            echo json_encode(['error' => 'The cart could not be read']);
        }
        exit;
    }

    /**
     * @return array Everything StoreCheckout needs that the page cannot say
     */
    private function readCheckout(Cart $cart)
    {
        $moneiService = Monei::getService('service.monei');
        $summary = $cart->getSummaryDetails(null, true);
        $currencyId = (int) $cart->id_currency;

        $lineItems = [];
        foreach ($summary['products'] as $product) {
            $lineItems[] = [
                'name' => empty($product['attributes']) ? $product['name'] : $product['name'] . ' - ' . $product['attributes'],
                'quantity' => (int) $product['cart_quantity'],
                // What the buyer pays for the line, tax included.
                'amountTotal' => $moneiService->toMoneiAmount((float) $product['total_wt'], $currencyId),
            ];
        }

        $paymentOptions = Monei::getService('service.payment.option')->getPaymentOptions();

        return [
            'currency' => (new Currency($currencyId))->iso_code,
            // The amount createMoneiPayment sends.
            'amountTotal' => $moneiService->getCartAmount($summary, $currencyId),
            'amountShipping' => $moneiService->toMoneiAmount((float) $summary['total_shipping'], $currencyId),
            'amountTax' => $moneiService->toMoneiAmount((float) $summary['total_tax'], $currencyId),
            'lineItems' => $lineItems,
            'paymentMethods' => CheckoutToolsMethods::build($paymentOptions ?: []),
            'testMode' => !(bool) Configuration::get('MONEI_PRODUCTION_MODE'),
        ];
    }
}
