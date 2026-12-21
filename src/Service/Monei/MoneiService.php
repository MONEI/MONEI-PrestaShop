<?php

namespace PsMonei\Service\Monei;

if (!defined('_PS_VERSION_')) {
    exit;
}

use Monei\Model\CapturePaymentRequest;
use Monei\Model\CreatePaymentRequest;
use Monei\Model\Payment;
use Monei\Model\PaymentBillingDetails;
use Monei\Model\PaymentCustomer;
use Monei\Model\PaymentPaymentMethodBizumInput;
use Monei\Model\PaymentPaymentMethodInput;
use Monei\Model\PaymentTransactionType;
use Monei\Model\RefundPaymentRequest;
use PrestaShop\PrestaShop\Adapter\LegacyContext;
use PsMonei\Entity\Monei2CustomerCard;
use PsMonei\Entity\Monei2History;
use PsMonei\Entity\Monei2Payment;
use PsMonei\Entity\Monei2Refund;
use PsMonei\Exception\MoneiException;
use PsMonei\Repository\MoneiCustomerCardRepository;
use PsMonei\Repository\MoneiHistoryRepository;
use PsMonei\Repository\MoneiPaymentRepository;
use PsMonei\Repository\MoneiRefundRepository;

class MoneiService
{
    // Payment methods that do not support AUTH transaction type
    const UNSUPPORTED_AUTH_METHODS = PaymentMethodAvailability::UNSUPPORTED_AUTH_METHODS;

    private $legacyContext;
    private $moneiPaymentRepository;
    private $moneiCustomerCardRepository;
    private $moneiRefundRepository;
    private $moneiHistoryRepository;
    /** @var CustomerService|null */
    private $customerService;
    private $lastError;
    /** @var bool */
    private $isLastCreateRefused = false;

    /**
     * Static cache of payment methods to avoid repeated API calls within a single request
     *
     * @var array<string, array{data: array, timestamp: int}>
     */
    private static $paymentMethodsCache = [];

    /**
     * Cache lifetime in seconds (1 minute)
     */
    private const CACHE_LIFETIME = 60;

    public function __construct(
        LegacyContext $legacyContext,
        MoneiPaymentRepository $moneiPaymentRepository,
        MoneiCustomerCardRepository $moneiCustomerCardRepository,
        MoneiRefundRepository $moneiRefundRepository,
        MoneiHistoryRepository $moneiHistoryRepository,
        ?CustomerService $customerService = null
    ) {
        $this->legacyContext = $legacyContext;
        $this->moneiPaymentRepository = $moneiPaymentRepository;
        $this->moneiCustomerCardRepository = $moneiCustomerCardRepository;
        $this->moneiRefundRepository = $moneiRefundRepository;
        $this->moneiHistoryRepository = $moneiHistoryRepository;
        // Optional: a container cached before the upgrade still builds this with
        // five arguments. Without it, payments are not linked to a MONEI customer.
        $this->customerService = $customerService;
    }

    /**
     * Get standardized user agent string for MONEI API requests
     *
     * @return string
     */
    public static function getUserAgent()
    {
        return sprintf(
            'MONEI/PrestaShop/%s (PrestaShop v%s; PHP v%s)',
            \Monei::VERSION,
            _PS_VERSION_,
            PHP_VERSION
        );
    }

    public function getMoneiClient()
    {
        if ((bool) \Configuration::get('MONEI_PRODUCTION_MODE')) {
            $apiKey = \Configuration::get('MONEI_API_KEY');
        } else {
            $apiKey = \Configuration::get('MONEI_TEST_API_KEY');
        }

        if (!$apiKey) {
            throw new MoneiException('Monei client not initialized.', MoneiException::MONEI_CLIENT_NOT_INITIALIZED);
        }

        return MoneiClientFactory::create($apiKey, self::getUserAgent());
    }

    /**
     * Get full payment methods response from MONEI API
     *
     * @return \Monei\Model\PaymentMethods|null
     */
    public function getPaymentMethodsResponse()
    {
        // Initialize accountId outside try block so it's available in catch
        $accountId = null;

        try {
            $moneiClient = $this->getMoneiClient();

            if ((bool) \Configuration::get('MONEI_PRODUCTION_MODE')) {
                $accountId = \Configuration::get('MONEI_ACCOUNT_ID');
            } else {
                $accountId = \Configuration::get('MONEI_TEST_ACCOUNT_ID');
            }

            if (!$accountId) {
                throw new MoneiException('Monei account id is not set.', MoneiException::MONEI_ACCOUNT_ID_IS_EMPTY);
            }

            // Create cache key based on account ID
            $cacheKey = $accountId . '_response';
            $currentTime = time();

            // Return from static cache if already fetched and not expired
            if (isset(self::$paymentMethodsCache[$cacheKey])
                    && ($currentTime - self::$paymentMethodsCache[$cacheKey]['timestamp'] < self::CACHE_LIFETIME)) {
                return self::$paymentMethodsCache[$cacheKey]['data'];
            }

            $moneiAccountInformation = $moneiClient->paymentMethods->get($accountId);

            // Store in static cache with timestamp
            self::$paymentMethodsCache[$cacheKey] = [
                'data' => $moneiAccountInformation,
                'timestamp' => $currentTime,
            ];

            return $moneiAccountInformation;
        } catch (\Exception $e) {
            $errorMessage = $this->extractErrorMessage($e);

            \Monei::logWarning('[MONEI] Get payment methods failed [account_id=' . ($accountId ?: 'unknown') . ', error=' . $errorMessage . ']');

            return null;
        }
    }

    public function getPaymentMethodsAllowed()
    {
        $response = $this->getPaymentMethodsResponse();
        if ($response) {
            return $response->getPaymentMethods();
        }

        return [];
    }

    /**
     * Get available card brands from MONEI API
     *
     * @return array List of available card brands
     */
    public function getAvailableCardBrands(): array
    {
        try {
            $response = $this->getPaymentMethodsResponse();
            if (!$response) {
                return $this->getDefaultCardBrands();
            }

            $metadata = $response->getMetadata();
            if (!$metadata) {
                return $this->getDefaultCardBrands();
            }

            $card = $metadata->getCard();
            if (!$card) {
                return $this->getDefaultCardBrands();
            }

            $brands = $card->getBrands();
            if (!$brands || empty($brands)) {
                return $this->getDefaultCardBrands();
            }

            // Normalize brands to lowercase for consistency
            return array_map('strtolower', $brands);
        } catch (\Exception $e) {
            $errorMessage = $this->extractErrorMessage($e);

            \Monei::logWarning('[MONEI] Get available card brands failed [error=' . $errorMessage . ']');

            return $this->getDefaultCardBrands();
        }
    }

    /**
     * Get default card brands as fallback
     *
     * @return array Default card brands
     */
    private function getDefaultCardBrands(): array
    {
        return ['visa', 'mastercard', 'amex', 'discover', 'diners', 'jcb', 'unionpay', 'maestro'];
    }

    public function getMoneiPayment($moneiPaymentId)
    {
        $moneiClient = $this->getMoneiClient();

        if (!isset($moneiClient->payments)) {
            throw new MoneiException('Monei client payments not initialized.', MoneiException::MONEI_CLIENT_NOT_INITIALIZED);
        }

        try {
            return $moneiClient->payments->get($moneiPaymentId);
        } catch (\Exception $ex) {
            $errorMessage = $this->extractErrorMessage($ex);

            \Monei::logError('[MONEI] Get payment failed [payment_id=' . $moneiPaymentId . ', error=' . $errorMessage . ']');

            throw new MoneiException($errorMessage, MoneiException::PAYMENT_NOT_FOUND, $ex);
        }
    }

    public function createMoneiOrderId(int $cartId, ?int $idShop = null)
    {
        // Generate a deterministic 9-character reference for the same cart ID
        // This ensures idempotency - same cart always gets same reference

        $shopId = $idShop ?? \Context::getContext()->shop->id;

        // Get the cookie key - it's always defined in PrestaShop after bootstrap
        // If not defined, load it from parameters.php directly
        if (!defined('_COOKIE_KEY_')) {
            // This should only happen in rare cases where bootstrap hasn't run
            // Load directly from parameters.php (works for PS 1.7.x and 8.x)
            $parametersFile = _PS_ROOT_DIR_ . '/app/config/parameters.php';
            if (file_exists($parametersFile)) {
                $parameters = include $parametersFile;
                if (isset($parameters['parameters']['cookie_key'])) {
                    $cookieKey = $parameters['parameters']['cookie_key'];
                } else {
                    // This should never happen in a proper PrestaShop installation
                    throw new \Exception('Cookie key not found in parameters.php');
                }
            } else {
                // This should never happen in a proper PrestaShop installation
                throw new \Exception('Parameters.php file not found');
            }
        } else {
            $cookieKey = _COOKIE_KEY_;
        }

        // Create deterministic string with enough entropy
        $uniqueString = $cartId . '-' . $shopId . '-' . $cookieKey;

        // Use base36 encoding (0-9, A-Z) for maximum entropy in 9 chars
        // This gives us 36^9 = 101,559,956,668,416 possible combinations
        $hash = strtoupper(substr(base_convert(sha1($uniqueString), 16, 36), 0, 9));

        return $hash;
    }

    public function extractCartIdFromMoneiOrderId($moneiOrderId)
    {
        // Legacy support for old format (cartId-hash)
        if (strpos($moneiOrderId, '-') !== false) {
            $parts = explode('-', $moneiOrderId);
            if (is_numeric($parts[0])) {
                return (int) $parts[0];
            }
        }

        // Legacy support for old format with 'm'
        $pos = strpos($moneiOrderId, 'm');
        if ($pos !== false) {
            return (int) substr($moneiOrderId, 0, $pos);
        }

        // For new format, cart ID should be retrieved from payment metadata
        // This method is kept for backward compatibility
        return 0;
    }

    public function getCartIdFromPayment(Payment $payment)
    {
        // Try to get cart ID from metadata first (new approach)
        $metadata = $payment->getMetadata();

        if ($metadata) {
            // Handle both object and array formats
            if (is_object($metadata)) {
                if (property_exists($metadata, 'cart_id')) {
                    return (int) $metadata->cart_id;
                }
            } elseif (is_array($metadata)) {
                if (isset($metadata['cart_id'])) {
                    return (int) $metadata['cart_id'];
                }
            }
        }

        // Fallback to extracting from order ID (legacy approach)
        $cartId = $this->extractCartIdFromMoneiOrderId($payment->getOrderId());
        if ($cartId > 0) {
            return $cartId;
        }

        // Last resort: Try to find cart by matching the order reference in database
        // This handles new hash format when metadata is missing
        $orderId = $payment->getOrderId();
        if (!empty($orderId)) {
            // Check if an order exists with this reference
            $sql = 'SELECT id_cart FROM ' . _DB_PREFIX_ . 'orders 
                    WHERE reference = "' . pSQL($orderId) . '" 
                    LIMIT 1';
            $cartIdFromOrder = (int) \Db::getInstance()->getValue($sql);
            if ($cartIdFromOrder > 0) {
                return $cartIdFromOrder;
            }

            // Also check in payments table in case order hasn't been created yet
            $sql = 'SELECT id_cart FROM ' . _DB_PREFIX_ . 'monei2_payment 
                    WHERE id_order = "' . pSQL($orderId) . '" 
                    LIMIT 1';
            $cartIdFromPayment = (int) \Db::getInstance()->getValue($sql);
            if ($cartIdFromPayment > 0) {
                return $cartIdFromPayment;
            }
        }

        throw new MoneiException('Unable to determine cart ID from payment', MoneiException::INVALID_ORDER_ID_FORMAT);
    }

    public function getCartAmount(array $cartSummaryDetails, int $currencyId, bool $withoutFormatting = false)
    {
        if (empty($cartSummaryDetails)) {
            throw new MoneiException('Cart summary details cannot be empty', MoneiException::CART_SUMMARY_DETAILS_EMPTY);
        }

        $totalPrice = $cartSummaryDetails['total_price_without_tax'] + $cartSummaryDetails['total_tax'];

        return $withoutFormatting ? $this->roundToCurrency($totalPrice, $currencyId) : $this->toMoneiAmount($totalPrice, $currencyId);
    }

    /**
     * An amount in the currency's major unit, as the integer MONEI takes. The same
     * conversion as the cart total that createMoneiPayment sends.
     */
    public function toMoneiAmount(float $amount, int $currencyId): int
    {
        return (int) number_format($this->roundToCurrency($amount, $currencyId), 2, '', '');
    }

    private function roundToCurrency(float $amount, int $currencyId): float
    {
        $currency = new \Currency($currencyId);
        if (!\Validate::isLoadedObject($currency)) {
            throw new MoneiException('Invalid currency ID provided', MoneiException::INVALID_CURRENCY_ID_PROVIDED);
        }

        $decimals = is_array($currency) ? (int) $currency['decimals'] : (int) $currency->decimals;

        return (float) \Tools::ps_round($amount, $decimals * 2);
    }

    public function getCustomerData(\Customer $customer, int $cartAddressInvoiceId, $returnMoneiCustomerObject = false)
    {
        if (!\Validate::isLoadedObject($customer)) {
            throw new MoneiException('The customer could not be loaded correctly', MoneiException::CUSTOMER_NOT_FOUND);
        }

        $addressInvoice = new \Address((int) $cartAddressInvoiceId);
        if (!\Validate::isLoadedObject($addressInvoice)) {
            throw new MoneiException('The address could not be loaded correctly', MoneiException::ADDRESS_NOT_FOUND);
        }

        // Note: Removing colons from email addresses may break valid emails
        // Consider using proper email validation instead
        // For now, keeping the behavior but adding a warning log
        $email = $customer->email;
        if (strpos($email, ':') !== false) {
            \Monei::logWarning('[MONEI] getCustomerData - Email contains colon, which will be removed: ' . $email);
            $email = str_replace(':', '', $email);
        }

        $customerData = [
            'name' => $customer->firstname . ' ' . $customer->lastname,
            'email' => $email,
            'phone' => $addressInvoice->phone_mobile ?: $addressInvoice->phone,
        ];

        return $returnMoneiCustomerObject ? new PaymentCustomer($customerData) : $customerData;
    }

    public function getAddressData(int $addressId, string $customerEmail, bool $returnMoneiBillingObject = false)
    {
        $address = new \Address((int) $addressId);
        if (!\Validate::isLoadedObject($address)) {
            throw new MoneiException('The address could not be loaded correctly', MoneiException::ADDRESS_NOT_FOUND);
        }

        $country = new \Country($address->id_country, (int) $this->legacyContext->getLanguage()->id);
        if (!\Validate::isLoadedObject($country)) {
            throw new MoneiException('The country could not be loaded correctly', MoneiException::COUNTRY_NOT_FOUND);
        }

        $state = new \State((int) $address->id_state, (int) $this->legacyContext->getLanguage()->id);
        $stateName = $state->name ?: '';

        $billingData = [
            'name' => "{$address->firstname} {$address->lastname}",
            'email' => $customerEmail,
            'phone' => $address->phone_mobile ?: $address->phone,
            'company' => $address->company,
            'address' => [
                'line1' => $address->address1,
                'line2' => $address->address2,
                'zip' => $address->postcode,
                'city' => $address->city,
                'state' => $stateName,
                'country' => $country->iso_code,
            ],
        ];

        return $returnMoneiBillingObject ? new PaymentBillingDetails($billingData) : $billingData;
    }

    public function getPaymentMethodsAvailable()
    {
        $paymentMethods = [];

        $allowedMethods = [
            'MONEI_ALLOW_CARD' => 'card',
            'MONEI_ALLOW_BIZUM' => 'bizum',
            'MONEI_ALLOW_APPLE' => 'applePay',
            'MONEI_ALLOW_GOOGLE' => 'googlePay',
            'MONEI_ALLOW_PAYPAL' => 'paypal',
            'MONEI_ALLOW_MULTIBANCO' => 'multibanco',
            'MONEI_ALLOW_MBWAY' => 'mbway',
        ];

        foreach ($allowedMethods as $configKey => $method) {
            if (\Configuration::get($configKey)) {
                $paymentMethods[] = $method;
            }
        }

        // MB WAY and Multibanco cannot be pre-authorized, so `auth` removes them
        // from the storefront. The settings screen warns about this; see
        // PaymentMethodAvailability.
        return PaymentMethodAvailability::filter(
            $paymentMethods,
            (string) \Configuration::get('MONEI_PAYMENT_ACTION')
        );
    }

    public function getTotalRefundedByIdOrder(int $orderId)
    {
        $payment = $this->moneiPaymentRepository->findOneBy(['id_order' => $orderId]);
        if (!$payment) {
            return 0;
        }

        $totalRefunded = 0;
        foreach ($payment->getRefundList() as $refund) {
            $totalRefunded += $refund->getAmount();
        }

        return $totalRefunded;
    }

    public function saveMoneiPayment(Payment $moneiPayment, int $orderId = 0, int $employeeId = 0)
    {
        $cartId = $this->getCartIdFromPayment($moneiPayment);

        $monei2PaymentEntity = $this->moneiPaymentRepository->findOneById($moneiPayment->getId()) ?? new Monei2Payment();

        $monei2PaymentEntity->setId($moneiPayment->getId());
        $monei2PaymentEntity->setCartId($cartId);
        $monei2PaymentEntity->setOrderId($orderId);
        $monei2PaymentEntity->setOrderMoneiId($moneiPayment->getOrderId());
        $monei2PaymentEntity->setAmount($moneiPayment->getAmount());
        $monei2PaymentEntity->setRefundedAmount($moneiPayment->getRefundedAmount());
        $monei2PaymentEntity->setCurrency($moneiPayment->getCurrency());
        $monei2PaymentEntity->setAuthorizationCode($moneiPayment->getAuthorizationCode());
        $monei2PaymentEntity->setStatus($moneiPayment->getStatus());
        $monei2PaymentEntity->setStatusCode($moneiPayment->getStatusCode());
        $monei2PaymentEntity->setDateAdd($moneiPayment->getCreatedAt());
        $monei2PaymentEntity->setDateUpd($moneiPayment->getUpdatedAt());

        // Check if we should add a new history entry
        // Skip history for PENDING payments to avoid clutter, but still save the payment entity
        $shouldAddHistory = $moneiPayment->getStatus() !== \Monei\Model\PaymentStatus::PENDING;
        $currentStatus = $moneiPayment->getStatus();
        $currentStatusCode = $moneiPayment->getStatusCode();

        // Get existing history entries - only check if we're planning to add history
        if ($shouldAddHistory) {
            $historyList = $monei2PaymentEntity->getHistoryList();
            if ($historyList && count($historyList) > 0) {
                // Get the last history entry efficiently using Doctrine's last() method
                $lastHistory = $historyList->last();

                // Only add new history if status has changed
                if ($lastHistory && $lastHistory->getStatus() === $currentStatus && $lastHistory->getStatusCode() === $currentStatusCode) {
                    $shouldAddHistory = false;
                }
            }
        }

        if ($shouldAddHistory) {
            $monei2HistoryEntity = new Monei2History();
            $monei2HistoryEntity->setStatus($currentStatus);
            $monei2HistoryEntity->setStatusCode($currentStatusCode);

            // Build payment response data array
            $paymentData = [
                'id' => $moneiPayment->getId(),
                'status' => $moneiPayment->getStatus(),
                'statusCode' => $moneiPayment->getStatusCode(),
                'statusMessage' => $moneiPayment->getStatusMessage(),
                'authorizationCode' => $moneiPayment->getAuthorizationCode(),
                'amount' => $moneiPayment->getAmount(),
                'currency' => $moneiPayment->getCurrency(),
                'livemode' => $moneiPayment->getLivemode(),
            ];

            // Add payment method details if available
            if ($moneiPayment->getPaymentMethod()) {
                $paymentData['paymentMethod'] = $moneiPayment->getPaymentMethod()->jsonSerialize();
            }

            // Add session details if available (customer browser/device info)
            if ($moneiPayment->getSessionDetails()) {
                $paymentData['sessionDetails'] = $moneiPayment->getSessionDetails()->jsonSerialize();
            }

            $monei2HistoryEntity->setResponse(json_encode($paymentData));
            $monei2PaymentEntity->addHistory($monei2HistoryEntity);
        }

        if ($moneiPayment->getLastRefundAmount() > 0 && $shouldAddHistory && isset($monei2HistoryEntity)) {
            $monei2Refund = new Monei2Refund();
            $monei2Refund->setHistory($monei2HistoryEntity);
            $monei2Refund->setEmployeeId($employeeId);
            $monei2Refund->setReason($moneiPayment->getLastRefundReason());
            $monei2Refund->setAmount($moneiPayment->getLastRefundAmount());
            $monei2PaymentEntity->addRefund($monei2Refund);
        }

        $this->moneiPaymentRepository->save($monei2PaymentEntity);

        return $monei2PaymentEntity;
    }

    public function saveMoneiToken(Payment $moneiPayment, int $customerId): void
    {
        $paymentMethod = $moneiPayment->getPaymentMethod();
        $cardPayment = $paymentMethod ? $paymentMethod->getCard() : null;
        $paymentToken = $moneiPayment->getPaymentToken();
        if ($cardPayment && $paymentToken) {
            $monei2CustomerCard = $this->moneiCustomerCardRepository->findOneBy([
                'tokenized' => $paymentToken,
                'expiration' => $cardPayment->getExpiration(),
                'last_four' => $cardPayment->getLast4(),
            ]);

            if (!$monei2CustomerCard) {
                $monei2CustomerCard = new Monei2CustomerCard();
                $monei2CustomerCard->setCustomerId($customerId);
                $monei2CustomerCard->setBrand($cardPayment->getBrand());
                $monei2CustomerCard->setCountry($cardPayment->getCountry());
                $monei2CustomerCard->setLastFour($cardPayment->getLast4());
                $monei2CustomerCard->setExpiration($cardPayment->getExpiration());
                $monei2CustomerCard->setTokenized($paymentToken);

                $this->moneiCustomerCardRepository->save($monei2CustomerCard);
            }
        }
    }

    public function createMoneiPayment(\Cart $cart, bool $tokenizeCard = false, int $cardTokenId = 0, string $paymentMethod = '')
    {
        $built = $this->buildPaymentRequest($cart, $tokenizeCard, $cardTokenId, $paymentMethod);

        $this->isLastCreateRefused = false;

        try {
            $moneiPaymentResponse = $this->sendPaymentRequest($built);

            $this->saveMoneiPayment($moneiPaymentResponse);

            return $moneiPaymentResponse;
        } catch (\Exception $ex) {
            $errorMessage = $this->extractErrorMessage($ex);
            // Only a MONEI refusal says no payment exists. A timeout, or a row
            // save that failed after MONEI created the payment, does not.
            $this->isLastCreateRefused = $ex instanceof \Monei\ApiException
                && CreateRefusal::isRefusedStatus((int) $ex->getCode());

            \Monei::logError('[MONEI] Payment creation failed [cart_id=' . $cart->id
                . ', order_id=' . $built['request']->getOrderId()
                . ', error=' . $errorMessage . ']');

            return false;
        }
    }

    /**
     * The create request of an agent order (shop contract v1.2): always SALE, one
     * instrument, and the checkout id and attempt in the metadata. Its orderId is
     * hashed with the cart's own shop, so it stays the same in every request.
     *
     * @param array $agent the verified agent.order body
     *
     * @return array{request: CreatePaymentRequest, customer: \Customer, customerData: PaymentCustomer|null, idShop: int}
     *
     * @throws MoneiException when the cart cannot be built into a request
     */
    public function buildAgentPayment(\Cart $cart, array $agent): array
    {
        $isBizum = isset($agent['bizumPhone']);
        $built = $this->buildPaymentRequest($cart, false, 0, $isBizum ? 'bizum' : 'card');
        $request = $built['request'];

        $request->setOrderId($this->createMoneiOrderId((int) $cart->id, (int) $cart->id_shop));

        $metadata = $request->getMetadata();
        $metadata->agentCheckoutId = $agent['agentCheckoutId'];
        $metadata->attempt = $agent['attempt'];

        if ($isBizum) {
            $request->setAllowedPaymentMethods(['bizum']);
            $request->setPaymentMethod(new PaymentPaymentMethodInput([
                'bizum' => new PaymentPaymentMethodBizumInput(['phone_number' => $agent['bizumPhone']]),
            ]));
        } else {
            $request->setAllowedPaymentMethods(['card']);
            $request->setSessionId($agent['sessionId']);
        }

        $request->setTransactionType(PaymentTransactionType::SALE);
        $request->setAutoRecover(false);
        $request->setCompleteUrl($this->legacyContext->getContext()->link->getPageLink('guest-tracking'));
        // Not setCancelUrl(null), which throws, and not offsetUnset(), which breaks
        // the serialization of the request.
        $request->offsetSet('cancel_url', null);

        return $built;
    }

    /**
     * Send an agent create. A failure of the row save after a good create still
     * returns the payment: the money may move, so the order step must answer it.
     *
     * @param array $built from buildAgentPayment
     * @param callable $withLock runs a callable under the checkout lock, which the
     *                           callback of the same checkout holds too
     *
     * @throws MoneiException when the request is not sent
     * @throws \Monei\ApiException when MONEI refuses the create
     */
    public function sendAgentPayment(array $built, callable $withLock): Payment
    {
        $payment = $this->sendPaymentRequest($built);

        try {
            $withLock(function () use ($payment) {
                // A fast callback may already have saved the row with its order and
                // status, and a save here would reset both.
                if ($this->moneiPaymentRepository->findOneById($payment->getId()) === null) {
                    $this->saveMoneiPayment($payment);
                }
            });
        } catch (\Exception $ex) {
            \Monei::logError('[MONEI] Agent payment row save failed [payment_id=' . $payment->getId()
                . ', error=' . $this->extractErrorMessage($ex) . ']');
        }

        return $payment;
    }

    /**
     * @return array{request: CreatePaymentRequest, customer: \Customer, customerData: PaymentCustomer|null, idShop: int}
     *
     * @throws MoneiException when the cart cannot be built into a request
     */
    private function buildPaymentRequest(\Cart $cart, bool $tokenizeCard, int $cardTokenId, string $paymentMethod): array
    {
        if (!$cart) {
            throw new MoneiException('The cart could not be loaded correctly');
        }

        $summaryDetails = $cart->getSummaryDetails(null, true);
        if (empty($summaryDetails)) {
            \Monei::logError('[MONEI] Cart validation failed - Empty cart [cart_id=' . $cart->id . ', products=' . count($cart->getProducts()) . ']');

            throw new MoneiException('The cart summary is empty', MoneiException::CART_AMOUNT_EMPTY);
        }

        $cartAmount = $this->getCartAmount($summaryDetails, $cart->id_currency);
        if (empty($cartAmount)) {
            throw new MoneiException('The cart amount is empty', MoneiException::CART_AMOUNT_EMPTY);
        }

        $currency = new \Currency($cart->id_currency);
        if (!\Validate::isLoadedObject($currency)) {
            throw new MoneiException('The currency could not be loaded correctly', MoneiException::CURRENCY_NOT_FOUND);
        }

        $customer = new \Customer($cart->id_customer);
        if (!\Validate::isLoadedObject($customer)) {
            throw new MoneiException('The customer could not be loaded correctly', MoneiException::CUSTOMER_NOT_FOUND);
        }

        $link = $this->legacyContext->getContext()->link;

        $orderId = $this->createMoneiOrderId($cart->id);

        $createPaymentRequest = new CreatePaymentRequest();

        // Convert metadata to object format as expected by MONEI API
        $metadata = new \stdClass();
        $metadata->cart_id = $cart->id;
        $metadata->shop_id = \Context::getContext()->shop->id;
        $metadata->shop_name = \Configuration::get('PS_SHOP_NAME');

        // Allow modules to add custom data to payment metadata
        // Example: Preserve cookies, add tracking data, etc.
        \Hook::exec('actionMoneiBeforePaymentCreate', [
            'cart' => $cart,
            'metadata' => &$metadata,
            'payment_method' => $paymentMethod,
        ]);

        $createPaymentRequest
            ->setOrderId($orderId)
            ->setAmount($cartAmount)
            ->setCurrency($currency->iso_code)
            ->setMetadata($metadata)
            ->setCompleteUrl(
                $link->getModuleLink('monei', 'confirmation', [
                    'cart_id' => $cart->id,
                    'order_id' => $orderId,
                ])
            )
            ->setCallbackUrl(
                $link->getModuleLink('monei', 'validation')
            )
            ->setCancelUrl(
                $this->legacyContext->getFrontUrl('order')
            );

        $customerData = $this->getCustomerData($customer, (int) $cart->id_address_invoice, true);
        if (!empty($customerData)) {
            $createPaymentRequest->setCustomer($customerData);
        }

        $billingDetails = $this->getAddressData((int) $cart->id_address_invoice, $customer->email, true);
        if (!empty($billingDetails)) {
            $createPaymentRequest->setBillingDetails($billingDetails);
        }

        $shippingDetails = $this->getAddressData((int) $cart->id_address_delivery, $customer->email, true);
        if (!empty($shippingDetails)) {
            $createPaymentRequest->setShippingDetails($shippingDetails);
        }

        // Set the allowed payment methods based on the selected payment method
        if (!empty($paymentMethod)) {
            // Map the payment method names to MONEI API values
            $paymentMethodMap = [
                'multibanco' => 'multibanco',
                'mbway' => 'mbway',
                'paypal' => 'paypal',
                'card' => 'card',
                'bizum' => 'bizum',
                'applePay' => 'applePay',
                'googlePay' => 'googlePay',
            ];

            // Only set allowedPaymentMethods for specific redirect payment methods
            if (in_array($paymentMethod, ['multibanco', 'mbway', 'paypal', 'bizum'])) {
                $mappedMethod = $paymentMethodMap[$paymentMethod] ?? null;
                if ($mappedMethod) {
                    $createPaymentRequest->setAllowedPaymentMethods([$mappedMethod]);
                }
            }
        }
        // Note: When no specific payment method is provided, we don't set allowedPaymentMethods
        // This allows MONEI to handle all available methods on their end

        // Set the payment token
        if ($tokenizeCard) {
            $createPaymentRequest->setGeneratePaymentToken(true);
        } elseif ($cardTokenId) {
            $monei2CustomerCard = $this->moneiCustomerCardRepository->findOneBy([
                'id' => $cardTokenId,
                'id_customer' => $customer->id,
            ]);

            if ($monei2CustomerCard) {
                $createPaymentRequest->setPaymentToken($monei2CustomerCard->getTokenized());
                $createPaymentRequest->setGeneratePaymentToken(false);
            }
        }

        // Set transaction type based on payment action configuration (matching Magento logic)
        $paymentAction = \Configuration::get('MONEI_PAYMENT_ACTION');

        if ($paymentAction === 'auth') {
            $allowedMethods = $createPaymentRequest->getAllowedPaymentMethods();

            // Only check for unsupported methods if allowed methods are explicitly set
            // If no methods are specified (null/empty), all methods are available so use AUTH
            $hasUnsupportedMethod = $allowedMethods
                && is_array($allowedMethods)
                && !empty(array_intersect($allowedMethods, self::UNSUPPORTED_AUTH_METHODS));

            if (!$hasUnsupportedMethod) {
                $createPaymentRequest->setTransactionType(PaymentTransactionType::AUTH);
            }
        // Note: If unsupported methods are found, transaction type remains default (SALE)
        } else {
            // Default to SALE for immediate charge
            $createPaymentRequest->setTransactionType(PaymentTransactionType::SALE);
        }

        return [
            'request' => $createPaymentRequest,
            'customer' => $customer,
            'customerData' => $customerData,
            'idShop' => (int) \Context::getContext()->shop->id,
        ];
    }

    /**
     * Make the SDK create, and nothing else.
     *
     * @param array $built from buildPaymentRequest
     *
     * @throws MoneiException when the request is not sent
     */
    private function sendPaymentRequest(array $built): Payment
    {
        $createPaymentRequest = $built['request'];
        $customer = $built['customer'];
        $customerData = $built['customerData'];

        $moneiClient = $this->getMoneiClient();

        if (!isset($moneiClient->payments)) {
            throw new MoneiException('Monei client payments not initialized', MoneiException::MONEI_CLIENT_NOT_INITIALIZED);
        }

        if (!$createPaymentRequest->valid()) {
            throw new MoneiException('The payment request is not valid', MoneiException::PAYMENT_REQUEST_NOT_VALID);
        }

        if ($this->customerService !== null) {
            $idShop = $built['idShop'];

            PaymentCustomerLink::link(
                $this->customerService,
                $createPaymentRequest,
                $idShop,
                (int) $customer->id,
                (bool) $customer->is_guest,
                (bool) $customer->deleted,
                $customerData
            );

            return PaymentCustomerLink::create(
                $this->customerService,
                $createPaymentRequest,
                $idShop,
                (int) $customer->id,
                static function (CreatePaymentRequest $request) use ($moneiClient) {
                    return $moneiClient->payments->create($request);
                }
            );
        }

        return $moneiClient->payments->create($createPaymentRequest);
    }

    public function createRefund(int $orderId, int $amount, int $employeeId, string $reason)
    {
        $moneiPayment = $this->moneiPaymentRepository->findOneBy(['id_order' => $orderId]);
        if (!$moneiPayment) {
            throw new MoneiException('The order could not be loaded correctly', MoneiException::ORDER_NOT_FOUND);
        }

        if ($amount <= 0) {
            throw new MoneiException('Refund amount must be greater than zero', MoneiException::REFUND_AMOUNT_MUST_BE_GREATER_THAN_ZERO);
        }

        $totalRefunded = $this->getTotalRefundedByIdOrder($orderId);
        $maxRefundable = $moneiPayment->getAmount() - $totalRefunded;

        if ($amount > $maxRefundable) {
            throw new MoneiException('Refund amount exceeds available refundable balance', MoneiException::REFUND_AMOUNT_EXCEEDS_AVAILABLE_REFUNDABLE_BALANCE);
        }

        $refundPaymentRequest = new RefundPaymentRequest();
        $refundPaymentRequest->setAmount($amount);
        $refundPaymentRequest->setRefundReason($reason);

        try {
            $moneiPayment = $this->getMoneiClient()->payments->refund($moneiPayment->getId(), $refundPaymentRequest);
        } catch (\Exception $ex) {
            $errorMessage = $this->extractErrorMessage($ex);

            \Monei::logError('[MONEI] Refund creation failed [order_id=' . $orderId
                . ', payment_id=' . $moneiPayment->getId()
                . ', amount=' . $amount
                . ', reason=' . $reason
                . ', error=' . $errorMessage . ']');

            throw new MoneiException('Failed to create refund: ' . $errorMessage, MoneiException::REFUND_CREATION_FAILED);
        }

        $this->saveMoneiPayment($moneiPayment, $orderId, $employeeId);
    }

    public function capturePayment(int $orderId, int $amount, ?string $paymentId = null)
    {
        // A caller that already chose a row passes its id, so the row captured is
        // the row it examined. Looking up by order alone is unordered and can
        // land on another attempt when an order carries several.
        $moneiPayment = $paymentId !== null
            ? $this->moneiPaymentRepository->findOneBy(['id' => $paymentId])
            : $this->moneiPaymentRepository->findOneBy(['id_order' => $orderId]);
        if (!$moneiPayment) {
            throw new MoneiException('Payment record not found for order', MoneiException::ORDER_NOT_FOUND);
        }

        $paymentId = $moneiPayment->getId();
        if (empty($paymentId)) {
            throw new MoneiException('Payment ID is empty', MoneiException::PAYMENT_ID_EMPTY);
        }

        if ($moneiPayment->getStatus() === 'SUCCEEDED' || $moneiPayment->getIsCaptured()) {
            throw new MoneiException('Payment is already captured', MoneiException::PAYMENT_ALREADY_CAPTURED);
        }

        if ($moneiPayment->getStatus() !== 'AUTHORIZED') {
            throw new MoneiException('Payment is not in authorized state', MoneiException::PAYMENT_NOT_AUTHORIZED);
        }

        if ($amount <= 0) {
            throw new MoneiException('Capture amount must be greater than zero', MoneiException::INVALID_CAPTURE_AMOUNT);
        }

        if ($amount > $moneiPayment->getAmount()) {
            throw new MoneiException('Capture amount exceeds authorized amount', MoneiException::CAPTURE_AMOUNT_EXCEEDS_AUTHORIZED);
        }

        $captureRequest = new CapturePaymentRequest();
        $captureRequest->setAmount($amount);

        try {
            $capturedPayment = $this->getMoneiClient()->payments->capture($paymentId, $captureRequest);
        } catch (\Exception $ex) {
            $errorMessage = $this->extractErrorMessage($ex);

            \Monei::logError('[MONEI] Capture payment failed [payment_id=' . $paymentId . ', amount=' . $amount . ', error=' . $errorMessage . ']');

            throw new MoneiException('Failed to capture payment: ' . $errorMessage, MoneiException::CAPTURE_FAILED);
        }

        $moneiPayment->setStatus($capturedPayment->getStatus());
        $moneiPayment->setStatusCode($capturedPayment->getStatusCode());
        $moneiPayment->setAuthorizationCode($capturedPayment->getAuthorizationCode());
        $moneiPayment->setIsCaptured(true);
        $moneiPayment->setDateUpd(time());

        $this->moneiPaymentRepository->save($moneiPayment);

        $monei2History = new Monei2History();
        $monei2History->setPayment($moneiPayment);
        $monei2History->setStatus($capturedPayment->getStatus());
        $monei2History->setStatusCode($capturedPayment->getStatusCode());
        $monei2History->setResponse(json_encode($capturedPayment));
        $monei2History->setDateAdd(new \DateTime());

        $this->moneiHistoryRepository->save($monei2History);

        return $capturedPayment;
    }

    /**
     * Extract clean error message from API exceptions
     *
     * @param \Exception $ex
     *
     * @return string
     */
    private function extractErrorMessage(\Exception $ex)
    {
        $errorMessage = $ex->getMessage();

        // Extract clean error message from MONEI ApiException
        if ($ex instanceof \Monei\ApiException) {
            $responseBody = $ex->getResponseBody();

            // The response body might be a string that needs to be decoded
            if (is_string($responseBody)) {
                $decoded = json_decode($responseBody);
                if ($decoded !== null) {
                    $responseBody = $decoded;
                }
            }

            // Extract error message from response body
            if (is_object($responseBody) && isset($responseBody->error)) {
                if (is_string($responseBody->error)) {
                    $errorMessage = $responseBody->error;
                } elseif (is_object($responseBody->error) && isset($responseBody->error->message)) {
                    $errorMessage = $responseBody->error->message;
                }
            } elseif (is_array($responseBody) && isset($responseBody['error'])) {
                if (is_string($responseBody['error'])) {
                    $errorMessage = $responseBody['error'];
                } elseif (is_array($responseBody['error']) && isset($responseBody['error']['message'])) {
                    $errorMessage = $responseBody['error']['message'];
                }
            }
        }

        // Store the last error
        $this->lastError = $errorMessage;

        return $errorMessage;
    }

    /**
     * Get the last error message
     *
     * @return string|null
     */
    public function getLastError()
    {
        return $this->lastError;
    }

    /**
     * Whether MONEI refused the last createMoneiPayment, so no payment exists.
     *
     * @return bool
     */
    public function isLastCreateRefused()
    {
        return $this->isLastCreateRefused;
    }
}
