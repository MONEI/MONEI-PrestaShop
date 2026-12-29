<?php

require_once dirname(__FILE__) . '/vendor/autoload.php';

use Monei\Connect;
use Monei\Model\PaymentPaymentMethod;
use Monei\Model\PaymentStatus;
use PsMonei\Entity\Monei2CustomerCard;
use PsMonei\Entity\Monei2Payment;
use PsMonei\Exception\MoneiException;
use PsMonei\Repository\ConfigurationStore;
use PsMonei\Repository\CustomerMappingStore;
use PsMonei\Service\Agent\AgentAttemptStore;
use PsMonei\Service\Agent\AgentFeed;
use PsMonei\Service\Agent\AgentOrder;
use PsMonei\Service\Agent\AgentRegistration;
use PsMonei\Service\Agent\PrestaShopAgentShop;
use PsMonei\Service\Express\ExpressMethodResolver;
use PsMonei\Service\LockService;
use PsMonei\Service\Monei\ConnectService;
use PsMonei\Service\Monei\CustomerService;
use PsMonei\Service\Monei\GdprPayload;
use PsMonei\Service\Monei\MoneiClientFactory;
use PsMonei\Service\Monei\MoneiService;
use PsMonei\Service\Monei\PaymentMethodList;
use PsMonei\Service\Order\PaidOrderGuard;

if (!defined('_PS_VERSION_')) {
    exit;
}
class Monei extends PaymentModule
{
    /**
     * MONEI JS SDK. v3 is what the express checkout components and the split
     * card fields require; v2 has neither.
     */
    const MONEI_JS_URL = 'https://js.monei.com/v3/monei.js';
    // Shop contract v1.2: OpenAI Business Hub accepts only a path that ends with .jsonl.gz.
    const AGENT_FEED_FILE = 'monei-agent-feed.jsonl.gz';

    /**
     * Guards hookActionOrderStatusPostUpdate against re-entering itself.
     *
     * @var bool
     */
    private static $captureInProgress = false;

    /**
     * Express methods resolved for this request; see getExpressMethods().
     *
     * @var string[]|null
     */
    private $expressMethodsCache;

    protected $config_form = false;
    protected $paymentMethods;
    protected $moneiClient = false;

    const NAME = 'monei';
    const VERSION = '2.6.2';

    private static $serviceContainer;
    private static $serviceList;

    public function __construct()
    {
        $this->displayName = 'MONEI Payments';
        $this->name = 'monei';
        $this->tab = 'payments_gateways';
        $this->version = '2.6.2';
        $this->author = 'MONEI';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '8', 'max' => _PS_VERSION_];
        $this->bootstrap = true;

        $this->controllers = [
            'validation', 'confirmation', 'redirect', 'cards', 'errors', 'check', 'applepay',
        ];

        parent::__construct();

        $this->description = $this->l('Accept Card, Apple Pay, Google Pay, Bizum, PayPal and many more payment methods in your store.');
    }

    public function install()
    {
        if (extension_loaded('curl') == false) {
            $this->_errors[] = $this->l('You have to enable the cURL extension on your server to install this module');

            return false;
        }

        // General
        Configuration::updateValue('MONEI_TOKENIZE', false);
        Configuration::updateValue('MONEI_PRODUCTION_MODE', false);
        Configuration::updateValue('MONEI_SHOW_LOGO', true);
        Configuration::updateValue('MONEI_LOG_LEVEL', 3); // Default to ERROR only
        Configuration::updateValue('MONEI_API_KEY', '');
        Configuration::updateValue('MONEI_ACCOUNT_ID', '');
        Configuration::updateValue('MONEI_TEST_API_KEY', '');
        Configuration::updateValue('MONEI_TEST_ACCOUNT_ID', '');
        Configuration::updateValue('MONEI_EXPIRE_TIME', 600);

        // Clean up deprecated configurations
        Configuration::deleteByName('MONEI_CART_TO_ORDER');
        // Gateways
        Configuration::updateValue('MONEI_ALLOW_CARD', true);
        Configuration::updateValue('MONEI_CARD_WITH_REDIRECT', false);
        Configuration::updateValue('MONEI_ALLOW_BIZUM', false);
        Configuration::updateValue('MONEI_BIZUM_WITH_REDIRECT', false);
        Configuration::updateValue('MONEI_ALLOW_APPLE', false);
        Configuration::updateValue('MONEI_ALLOW_GOOGLE', false);
        Configuration::updateValue('MONEI_ALLOW_PAYPAL', false);
        Configuration::updateValue('MONEI_PAYPAL_WITH_REDIRECT', false);
        Configuration::updateValue('MONEI_ALLOW_MULTIBANCO', false);
        Configuration::updateValue('MONEI_ALLOW_MBWAY', false);
        // Payment Action
        Configuration::updateValue('MONEI_PAYMENT_ACTION', 'sale');
        // Status
        Configuration::updateValue('MONEI_STATUS_SUCCEEDED', Configuration::get('PS_OS_PAYMENT'));
        Configuration::updateValue('MONEI_STATUS_FAILED', Configuration::get('PS_OS_ERROR'));
        Configuration::updateValue('MONEI_STATUS_REFUNDED', Configuration::get('PS_OS_REFUND'));
        Configuration::updateValue('MONEI_STATUS_PARTIALLY_REFUNDED', Configuration::get('PS_OS_REFUND'));
        // validateOrderStates() makes these two: no PrestaShop state fits an unpaid order.
        Configuration::updateValue('MONEI_STATUS_PENDING', 0);
        Configuration::updateValue('MONEI_STATUS_AUTHORIZED', 0);
        Configuration::updateValue('MONEI_SWITCH_REFUNDS', true);
        // Card layout. The one-line CardInput stays the default; 'split' opts in
        // to separate number, expiry and CVC fields.
        Configuration::updateValue('MONEI_CARD_LAYOUT', 'single');
        // Express checkout. Off by default: it changes the storefront, so a
        // merchant opts in.
        Configuration::updateValue('MONEI_EXPRESS_ENABLED', false);
        Configuration::updateValue('MONEI_EXPRESS_LOCATIONS', 'product,cart');
        Configuration::updateValue('MONEI_EXPRESS_METHODS', 'applePay,googlePay,paypal');
        // WebMCP tools for browser agents. On by default; isWebMcpEnabled() also
        // reads a shop that upgraded without this row as on.
        Configuration::updateValue('MONEI_WEBMCP_ENABLED', true);
        // Order states that trigger an automatic capture of a pre-authorization.
        // Empty means automatic capture is off.
        Configuration::updateValue('MONEI_CAPTURE_STATUS', '');
        // Styles
        Configuration::updateValue('MONEI_CARD_INPUT_STYLE', '{"base": {"height": "42px"}, "input": {"background": "none"}}');
        Configuration::updateValue('MONEI_BIZUM_STYLE', '{"height": "48px"}');
        Configuration::updateValue('MONEI_PAYMENT_REQUEST_STYLE', '{"height": "48px"}');
        Configuration::updateValue('MONEI_PAYPAL_STYLE', '{"height": "48px"}');

        include dirname(__FILE__) . '/sql/install.php';

        $result = parent::install()
            && $this->installOrderState()
            && $this->installAdminTab('AdminMonei', 'MONEI')
            && $this->installAdminTab('AdminMoneiCapturePayment', 'MONEI Capture Payment')
            && $this->registerHook('actionFrontControllerSetMedia')
            && $this->registerHook('displayCustomerAccount')
            && $this->registerHook('actionDeleteGDPRCustomer')
            && $this->registerHook('actionExportGDPRData')
            // Delete the MONEI customer with the PrestaShop one. The update hook
            // catches the back-office soft delete, which sets `deleted` and calls
            // update() rather than delete().
            && $this->registerHook('actionObjectCustomerDeleteAfter')
            && $this->registerHook('actionObjectCustomerUpdateAfter')
            && $this->registerHook('displayBackOfficeHeader')
            && $this->registerHook('displayAdminOrder')
            && $this->registerHook('displayPaymentByBinaries')
            && $this->registerHook('paymentOptions')
            && $this->registerHook('displayPaymentReturn')
            && $this->registerHook('actionCustomerLogoutAfter')
            && $this->registerHook('moduleRoutes')
            && $this->registerHook('actionOrderSlipAdd')
            && $this->registerHook('actionGetAdminOrderButtons')
            // Capture a pre-authorization when an order reaches a configured
            // state. Registered unconditionally so it fires for every context
            // that moves an order, not only an admin click.
            && $this->registerHook('actionOrderStatusPostUpdate')
            // Express checkout surfaces. Hook placement verified against the
            // PrestaShop 8 classic theme:
            //   product  -> catalog/_partials/product-additional-info.tpl
            //   cart     -> checkout/_partials/cart-detailed-actions.tpl
            // Not the checkout payment step: by then the shopper has entered
            // email, address and carrier, so express has nothing left to collect
            // and only duplicates the ordinary wallet payment options there.
            && $this->registerHook('displayProductAdditionalInfo')
            && $this->registerHook('displayExpressCheckout')
            // The agent product feed: the Dispatcher routes neither feed path.
            && $this->registerHook('actionDispatcherBefore');

        // For PrestaShop 8.1+, register the actionGenerateDocumentReference hook
        // For PrestaShop 8.0.x, the Order override will be used instead
        if ($result && $this->isReferenceHookSupported()) {
            $result = $result && $this->registerHook('actionGenerateDocumentReference');
        } else {
            // For PrestaShop 8.0.x, install the Order override
            $result = $result && $this->installOrderOverride();
        }

        // Copy Apple Pay domain verification file to .well-known directory
        if ($result) {
            // Validate order states after installation
            $this->validateOrderStates();

            $this->copyApplePayDomainVerificationFile();

            // Regenerate .htaccess to include the new route
            if (class_exists('Tools') && method_exists('Tools', 'generateHtaccess')) {
                Tools::generateHtaccess();
            }
        }

        return $result;
    }

    public static function getService($serviceName)
    {
        $serviceName = self::NAME . '.' . $serviceName;

        if (is_null(self::$serviceContainer)) {
            $localPath = _PS_MODULE_DIR_ . self::NAME . '/';

            self::$serviceContainer = new PrestaShop\ModuleLibServiceContainer\DependencyInjection\ServiceContainer(
                self::NAME . str_replace('.', '', self::VERSION),
                $localPath
            );
        }

        if (isset(self::$serviceList[$serviceName])) {
            return self::$serviceList[$serviceName];
        }

        self::$serviceList[$serviceName] = self::$serviceContainer->getService($serviceName);

        return self::$serviceList[$serviceName];
    }

    /**
     * Log a message if it meets the configured minimum log level
     *
     * @param string $message
     * @param int $severity
     */
    public static function log($message, $severity = 1)
    {
        $minLogLevel = (int) Configuration::get('MONEI_LOG_LEVEL', 3); // Default to ERROR only

        // Treat 4 (NONE) as disabled
        if ($minLogLevel === 4) {
            return;
        }

        // Only log if the severity is at or above the configured minimum level
        // PrestaShop severity levels: 1=INFO, 2=WARNING, 3=ERROR, 4=MAJOR
        if ($severity >= $minLogLevel) {
            PrestaShopLogger::addLog($message, $severity);
        }
    }

    /**
     * Convenience method for debug/info logging
     */
    public static function logDebug($message)
    {
        self::log($message, 1); // INFO level
    }

    /**
     * Convenience method for warning logging
     */
    public static function logWarning($message)
    {
        self::log($message, 2); // WARNING level
    }

    /**
     * Convenience method for error logging
     */
    public static function logError($message)
    {
        self::log($message, 3); // ERROR level
    }

    public function getRepository($class)
    {
        return $this->get('doctrine.orm.entity_manager')->getRepository($class);
    }

    public function getDbalConnection()
    {
        return $this->get('doctrine.dbal.default_connection');
    }

    public function getLegacyContext()
    {
        return $this->get('prestashop.adapter.legacy.context');
    }

    public function getLegacyConfiguration()
    {
        return $this->get('prestashop.adapter.legacy.configuration');
    }

    public function getCacheClearerChain()
    {
        return $this->get('prestashop.core.cache.clearer.cache_clearer_chain');
    }

    /**
     * Find existing order state by name in default language
     *
     * @param string $name Name to search for in default language
     *
     * @return int|false Order state ID if found, false otherwise
     */
    private function findOrderStateByName($name)
    {
        try {
            // Get all translations for this state name
            $allTranslations = self::getOrderStateTranslations();

            // Build query to search for any of the translated names
            $names = [];
            if (isset($allTranslations[$name])) {
                $names = array_values($allTranslations[$name]);
            } else {
                $names = [$name];
            }

            $sql = 'SELECT DISTINCT os.`id_order_state` 
                    FROM `' . _DB_PREFIX_ . 'order_state` os
                    LEFT JOIN `' . _DB_PREFIX_ . 'order_state_lang` osl 
                        ON (os.`id_order_state` = osl.`id_order_state`)
                    WHERE osl.`name` IN (' . implode(',', array_map(function ($n) { return '\'' . pSQL($n) . '\''; }, $names)) . ')
                        AND os.`module_name` = \'' . pSQL($this->name) . '\'
                        AND os.`deleted` = 0
                    ORDER BY os.`id_order_state` ASC';

            // getValue() adds the LIMIT. No query cache: the state can be new.
            return (int) Db::getInstance()->getValue($sql, false);
        } catch (Exception $e) {
            Monei::logError('MONEI - findOrderStateByName - Error: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Get translations for order state names across supported languages.
     *
     * @return array<string,array<string,string>> Map: English name => [iso => translation]
     */
    public static function getOrderStateTranslations()
    {
        return [
            'Awaiting payment' => [
                'en' => 'Awaiting payment',
                'es' => 'Esperando pago',
                'ca' => 'Esperant pagament',
                'fr' => 'En attente de paiement',
                'de' => 'Zahlung ausstehend',
                'it' => 'In attesa di pagamento',
                'pt' => 'Aguardando pagamento',
                'nl' => 'Wachten op betaling',
                'pl' => 'Oczekiwanie na płatność',
                'ru' => 'Ожидание платежа',
                'no' => 'Venter på betaling',
                'et' => 'Makse ootel',
                'fi' => 'Odottaa maksua',
                'lv' => 'Gaida maksājumu',
            ],
            'Payment accepted' => [
                'en' => 'Payment accepted',
                'es' => 'Pago aceptado',
                'ca' => 'Pagament acceptat',
                'fr' => 'Paiement accepté',
                'de' => 'Zahlung akzeptiert',
                'it' => 'Pagamento accettato',
                'pt' => 'Pagamento aceito',
                'nl' => 'Betaling geaccepteerd',
                'pl' => 'Płatność zaakceptowana',
                'ru' => 'Платеж принят',
                'no' => 'Betaling godtatt',
                'et' => 'Makse aktsepteeritud',
                'fi' => 'Maksu hyväksytty',
                'lv' => 'Maksājums pieņemts',
            ],
            'Refunded' => [
                'en' => 'Refunded',
                'es' => 'Reembolsado',
                'ca' => 'Reemborsat',
                'fr' => 'Remboursé',
                'de' => 'Erstattet',
                'it' => 'Rimborsato',
                'pt' => 'Reembolsado',
                'nl' => 'Terugbetaald',
                'pl' => 'Zwrócono',
                'ru' => 'Возвращено',
                'no' => 'Refundert',
                'et' => 'Tagastatud',
                'fi' => 'Palautettu',
                'lv' => 'Atmaksāts',
            ],
            'Payment authorized' => [
                'en' => 'Payment authorized',
                'es' => 'Pago autorizado',
                'ca' => 'Pagament autoritzat',
                'fr' => 'Paiement autorisé',
                'de' => 'Zahlung autorisiert',
                'it' => 'Pagamento autorizzato',
                'pt' => 'Pagamento autorizado',
                'nl' => 'Betaling geautoriseerd',
                'pl' => 'Płatność autoryzowana',
                'ru' => 'Платеж авторизован',
                'no' => 'Betaling autorisert',
                'et' => 'Makse autoriseeritud',
                'fi' => 'Maksu valtuutettu',
                'lv' => 'Maksājums autorizēts',
            ],
        ];
    }

    /**
     * Get order state translation for a specific language
     *
     * @param string $statusName The status name in English
     * @param string $isoCode The language ISO code
     *
     * @return string The translated status name
     */
    public static function getOrderStatusTranslation($statusName, $isoCode)
    {
        $translations = self::getOrderStateTranslations();
        $isoCode = Tools::strtolower($isoCode);

        if (!isset($translations[$statusName])) {
            return $statusName;
        }

        // Return specific translation or default to English
        return $translations[$statusName][$isoCode] ?? $translations[$statusName]['en'] ?? $statusName;
    }

    /**
     * Create or update a MONEI order state
     *
     * @param string $configKey Configuration key for the state
     * @param string $englishName English name of the state
     * @param string $color Hex color for the state
     * @param array $properties Additional OrderState properties
     *
     * @return bool Success status
     */
    private function createOrUpdateOrderState($configKey, $englishName, $color, $properties = [])
    {
        // First, check if we have a valid existing state
        $stateId = (int) Configuration::get($configKey);
        if ($stateId > 0 && Validate::isLoadedObject(new OrderState($stateId))) {
            return true;
        }

        $stateId = (int) $this->findOrderStateByName($englishName);
        if ($stateId) {
            Configuration::updateValue($configKey, $stateId);

            return true;
        }

        $stateId = $this->addOrderState($englishName, $color, $properties);
        if (!$stateId) {
            Monei::logError('MONEI - Failed to create order state ' . $configKey);

            return false;
        }

        if (Shop::isFeatureActive()) {
            $shops = Shop::getShops();
            foreach ($shops as $shop) {
                Configuration::updateValue($configKey, $stateId, false, null, (int) $shop['id_shop']);
            }
        } else {
            Configuration::updateValue($configKey, $stateId);
        }

        return true;
    }

    /**
     * The module's own state for an order that is not paid yet, made when it is missing.
     *
     * @return int 0 when it cannot be made
     */
    public function getAwaitingPaymentStateId(): int
    {
        return (int) $this->findOrderStateByName('Awaiting payment')
            ?: $this->addOrderState('Awaiting payment', '#8961A5');
    }

    private function addOrderState(string $englishName, string $color, array $properties = []): int
    {
        $order_state = new OrderState();
        $order_state->name = [];

        // Set translated names for all languages
        foreach (Language::getLanguages() as $language) {
            $order_state->name[$language['id_lang']] = self::getOrderStatusTranslation($englishName, $language['iso_code']);
        }

        // Set default properties
        $order_state->send_email = false;
        $order_state->color = $color;
        $order_state->hidden = false;
        $order_state->delivery = false;
        $order_state->logable = false;
        $order_state->invoice = false;
        $order_state->module_name = $this->name;

        // Apply custom properties
        foreach ($properties as $key => $value) {
            if (property_exists($order_state, $key)) {
                $order_state->$key = $value;
            }
        }

        // For PrestaShop 8+ compatibility
        if (property_exists($order_state, 'template')) {
            $order_state->template = '';
        }

        if ($order_state->add()) {
            // Copy icon
            $source = _PS_MODULE_DIR_ . $this->name . '/views/img/mini_monei.gif';
            $destination = _PS_ROOT_DIR_ . '/img/os/' . (int) $order_state->id . '.gif';
            @copy($source, $destination);

            return (int) $order_state->id;
        }

        return 0;
    }

    /**
     * Create order state
     *
     * @return bool
     */
    private function installOrderState()
    {
        // Install authorized state
        if (!$this->createOrUpdateOrderState(
            'MONEI_STATUS_AUTHORIZED',
            'Payment authorized',
            '#4169E1'
        )) {
            return false;
        }

        return true;
    }

    /**
     * Installs a hidden Tab for AJAX calls
     *
     * @param mixed $class_name
     * @param mixed $tab_name
     *
     * @return bool
     */
    private function installAdminTab($class_name, $tab_name)
    {
        $tab = new Tab();
        $tab->active = 1;
        $tab->class_name = $class_name;
        $tab->name = [];

        foreach (Language::getLanguages(true) as $lang) {
            $tab->name[$lang['id_lang']] = $tab_name;
        }

        $tab->id_parent = -1;
        $tab->module = $this->name;

        return $tab->add();
    }

    /**
     * Install Order override for PrestaShop 8.0.x
     *
     * PrestaShop 8.0.x doesn't support the actionGenerateDocumentReference hook,
     * so we need to install an override to customize order references.
     *
     * Note: The override file is stored in overrides_ps80/ instead of override/
     * to prevent PrestaShop from auto-installing it for all versions.
     *
     * @return bool True if installation succeeded, false otherwise
     */
    private function installOrderOverride()
    {
        try {
            // Use overrides_ps80/ directory to prevent auto-installation by PrestaShop
            $moduleOverrideFile = dirname(__FILE__) . '/overrides_ps80/classes/order/Order.php';
            $targetOverrideDir = _PS_OVERRIDE_DIR_ . 'classes/order/';
            $targetOverrideFile = $targetOverrideDir . 'Order.php';

            if (!file_exists($moduleOverrideFile)) {
                Monei::logError('[MONEI] Override source file not found: ' . $moduleOverrideFile);

                return false;
            }

            // Create directory if it doesn't exist
            if (!file_exists($targetOverrideDir)) {
                if (!mkdir($targetOverrideDir, 0755, true)) {
                    Monei::logError('[MONEI] Failed to create override directory: ' . $targetOverrideDir);

                    return false;
                }
            }

            // Copy the override file
            if (!copy($moduleOverrideFile, $targetOverrideFile)) {
                Monei::logError('[MONEI] Failed to copy Order override file');

                return false;
            }

            // Clear cache to ensure override takes effect
            if (class_exists('Tools')) {
                Tools::clearCache();
                if (method_exists('Tools', 'clearSmartyCache')) {
                    Tools::clearSmartyCache();
                }
            }

            Monei::logDebug('[MONEI] Order override installed successfully for PrestaShop 8.0.x');

            return true;
        } catch (Exception $e) {
            Monei::logError('[MONEI] Exception during Order override installation: ' . $e->getMessage());

            return false;
        }
    }

    public function uninstall()
    {
        // Remove Order override if it's ours
        try {
            $overrideFile = _PS_OVERRIDE_DIR_ . 'classes/order/Order.php';
            if (file_exists($overrideFile)) {
                $content = file_get_contents($overrideFile);
                // Check if this is our override (contains monei_order_reference)
                if (strpos($content, 'monei_order_reference') !== false) {
                    // Check if there are other overrides in the file
                    $hasOtherOverrides = false;

                    // Simple check: if the file only extends OrderCore with our method, remove it
                    // Otherwise, just log a warning
                    if (preg_match('/class\s+Order\s+extends\s+OrderCore\s*{[^}]*monei_order_reference[^}]*}/', $content)) {
                        // This looks like it only contains our override
                        unlink($overrideFile);

                        // Clear cache to ensure override removal takes effect
                        Tools::clearCache();
                        Tools::clearSmartyCache();
                    }
                }
            }
        } catch (Exception $e) {
            // Log error but don't fail the uninstall
            Monei::logWarning('[MONEI] Warning: Could not remove Order override during uninstall: ' . $e->getMessage());
        }

        // Remove MONEI OrderStates
        $moneiOrderStates = [
            'MONEI_STATUS_PENDING',
            'MONEI_STATUS_AUTHORIZED',
        ];

        foreach ($moneiOrderStates as $stateConfig) {
            $stateId = Configuration::get($stateConfig);
            if ($stateId && Validate::isLoadedObject(new OrderState($stateId))) {
                // Check if some order has this state, then it shouldn't be deleted
                if (!$this->isMoneiStateUsed($stateId)) {
                    $order_state = new OrderState($stateId);
                    $order_state->delete();
                }
            }
        }

        // While the keys are still stored: each AgentShop is disabled with its own key.
        foreach ($this->agentScopes() as $scope) {
            try {
                $isAgentShopDisabled = $this->agentRegistration(...$scope)->deregisterAll();
            } catch (Throwable $e) {
                $isAgentShopDisabled = false;
                Monei::logError('[MONEI] Uninstall (shop ' . $scope[1] . '): ' . $e->getMessage());
            }
            if (!$isAgentShopDisabled) {
                Monei::logError('[MONEI] Uninstall (shop ' . $scope[1] . '): ' . $this->agentDisableWarning());
            }
        }
        $agentKeys = Db::getInstance()->executeS(
            'SELECT DISTINCT `name` FROM `' . _DB_PREFIX_ . 'configuration` WHERE `name` LIKE \'MONEI\\_AGENT\\_%\'',
            true,
            false
        );
        foreach (is_array($agentKeys) ? $agentKeys : [] as $row) {
            Configuration::deleteByName($row['name']);
        }

        // General
        Configuration::deleteByName('MONEI_TOKENIZE');
        Configuration::deleteByName('MONEI_PRODUCTION_MODE');
        Configuration::deleteByName('MONEI_SHOW_LOGO');
        Configuration::deleteByName('MONEI_LOG_LEVEL');
        Configuration::deleteByName('MONEI_API_KEY');
        Configuration::deleteByName('MONEI_ACCOUNT_ID');
        Configuration::deleteByName('MONEI_TEST_API_KEY');
        Configuration::deleteByName('MONEI_TEST_ACCOUNT_ID');
        Configuration::deleteByName('MONEI_SIGNING_SECRET');
        Configuration::deleteByName('MONEI_TEST_SIGNING_SECRET');
        Configuration::deleteByName('MONEI_CONNECT_MESSAGES');
        Configuration::deleteByName(PsMonei\Service\Monei\CallbackVerifier::QUOTA_KEY);
        foreach ((new ConfigurationStore())->globalNamesWithPrefix(ConnectService::STATE_PREFIX) as $state) {
            Configuration::deleteByName($state);
        }
        Configuration::deleteByName('MONEI_EXPIRE_TIME');
        // Gateways
        Configuration::deleteByName('MONEI_ALLOW_CARD');
        Configuration::deleteByName('MONEI_CARD_WITH_REDIRECT');
        Configuration::deleteByName('MONEI_ALLOW_BIZUM');
        Configuration::deleteByName('MONEI_BIZUM_WITH_REDIRECT');
        Configuration::deleteByName('MONEI_ALLOW_APPLE');
        Configuration::deleteByName('MONEI_ALLOW_GOOGLE');
        Configuration::deleteByName('MONEI_ALLOW_PAYPAL');
        Configuration::deleteByName('MONEI_PAYPAL_WITH_REDIRECT');
        Configuration::deleteByName('MONEI_ALLOW_MULTIBANCO');
        Configuration::deleteByName('MONEI_ALLOW_MBWAY');
        // Payment Action
        Configuration::deleteByName('MONEI_PAYMENT_ACTION');
        // Status
        Configuration::deleteByName('MONEI_STATUS_SUCCEEDED');
        Configuration::deleteByName('MONEI_STATUS_FAILED');
        Configuration::deleteByName('MONEI_SWITCH_REFUNDS');
        Configuration::deleteByName('MONEI_STATUS_REFUNDED');
        Configuration::deleteByName('MONEI_STATUS_PARTIALLY_REFUNDED');
        Configuration::deleteByName('MONEI_STATUS_PENDING');
        Configuration::deleteByName('MONEI_STATUS_AUTHORIZED');
        // Card layout and express checkout
        Configuration::deleteByName('MONEI_CARD_LAYOUT');
        Configuration::deleteByName('MONEI_EXPRESS_ENABLED');
        Configuration::deleteByName('MONEI_EXPRESS_LOCATIONS');
        Configuration::deleteByName('MONEI_EXPRESS_METHODS');
        Configuration::deleteByName('MONEI_WEBMCP_ENABLED');
        // ⚠️ Holds order state ids, which are per install. Uninstalling deletes
        // the MONEI states and a reinstall reissues their ids, so a value kept
        // across that cycle would point at unrelated states.
        Configuration::deleteByName('MONEI_CAPTURE_STATUS');

        include dirname(__FILE__) . '/sql/uninstall.php';

        // Remove Apple Pay domain verification file
        $this->removeApplePayDomainVerificationFile();

        $result = parent::uninstall();

        // Regenerate .htaccess to remove the route
        if ($result && class_exists('Tools') && method_exists('Tools', 'generateHtaccess')) {
            Tools::generateHtaccess();
        }

        return $result;
    }

    /**
     * Reset module - ensures Apple Pay file is copied and validates states
     */
    public function reset()
    {
        $result = parent::reset();

        if ($result) {
            // Validate and recover order states
            $this->validateOrderStates();

            $this->copyApplePayDomainVerificationFile();

            // Regenerate .htaccess to ensure the route is included
            if (class_exists('Tools') && method_exists('Tools', 'generateHtaccess')) {
                Tools::generateHtaccess();
            }
        }

        return $result;
    }

    /**
     * Enable module - ensures Apple Pay file is copied and validates states
     */
    public function enable($force_all = false)
    {
        $result = parent::enable($force_all);

        if ($result) {
            // Validate and recover order states
            $this->validateOrderStates();

            $this->copyApplePayDomainVerificationFile();

            // Regenerate .htaccess to ensure the route is included
            if (class_exists('Tools') && method_exists('Tools', 'generateHtaccess')) {
                Tools::generateHtaccess();
            }
        }

        return $result;
    }

    /**
     * Checks if the MONEI OrderState is used by some order
     *
     * @return bool
     */
    private function isMoneiStateUsed($stateId = null)
    {
        if ($stateId === null) {
            $stateId = Configuration::get('MONEI_STATUS_PENDING');
        }

        $sql = 'SELECT COUNT(*) FROM ' . _DB_PREFIX_ . 'orders WHERE current_state = ' . (int) $stateId;

        return Db::getInstance()->getValue($sql) > 0 ? true : false;
    }

    /**
     * Validate and recover missing order states
     *
     * @return array Missing states that couldn't be recovered
     */
    public function validateOrderStates()
    {
        $missingStates = [];
        $recoveredStates = [];

        $states = [
            'MONEI_STATUS_PENDING' => ['name' => 'Awaiting payment', 'color' => '#8961A5'],
            'MONEI_STATUS_SUCCEEDED' => ['native' => 'PS_OS_PAYMENT'],
            'MONEI_STATUS_FAILED' => ['native' => 'PS_OS_ERROR'],
            'MONEI_STATUS_REFUNDED' => ['native' => 'PS_OS_REFUND'],
            'MONEI_STATUS_PARTIALLY_REFUNDED' => ['native' => 'PS_OS_REFUND'],
            'MONEI_STATUS_AUTHORIZED' => ['name' => 'Payment authorized', 'color' => '#4169E1'],
        ];

        foreach ($states as $stateConfig => $stateInfo) {
            $stateId = (int) Configuration::get($stateConfig);

            // Check if state exists and is valid
            if ($stateId > 0 && Validate::isLoadedObject(new OrderState($stateId))) {
                continue; // State is valid
            }

            // For native PrestaShop states, try to use them
            if (isset($stateInfo['native'])) {
                $nativeStateId = (int) Configuration::get($stateInfo['native']);
                if ($nativeStateId > 0 && Validate::isLoadedObject(new OrderState($nativeStateId))) {
                    Configuration::updateValue($stateConfig, $nativeStateId);

                    continue;
                }
            }

            // For custom states, try to recover or recreate
            if (isset($stateInfo['name'])) {
                if ($this->createOrUpdateOrderState($stateConfig, $stateInfo['name'], $stateInfo['color'])) {
                } else {
                    $missingStates[] = $stateConfig;
                }
            } else {
                // Native state is missing and can't be recovered
                $missingStates[] = $stateConfig;
            }
        }

        if (count($recoveredStates) > 0) {
        }

        return $missingStates;
    }

    /**
     * Load the configuration form
     */
    public function getContent()
    {
        $message = '';

        // Validate and recover order states on configuration page load
        $missingStates = $this->validateOrderStates();
        if (!empty($missingStates)) {
            $message .= $this->displayWarning(
                $this->l('Some order states were missing and could not be recovered: ') . implode(', ', $missingStates)
            );
        }

        /*
         * If values have been submitted in the form, process.
         */
        // Tools::isSubmit() also reads the query string: a link or an image would submit.
        if ($this->isFormSubmitted() && Tools::strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $message .= $this->displayError($this->l('The form was not sent correctly. Reload the page and try again.'));
        } elseif ($this->isFormSubmitted() && !$this->hasFormToken()) {
            $message .= $this->displayError($this->l('The security token is not valid. Reload the page and try again.'));
        } elseif ($this->isFormSubmitted() && !$this->canConfigure()) {
            $message .= $this->displayError($this->trans('You do not have permission to edit this.', [], 'Admin.Notifications.Error'));
        } elseif (Tools::isSubmit('submitMoneiConnect')) {
            if (($redirectUri = $this->connectRedirectUri()) === null) {
                $message .= $this->displayError($this->l('Connect with MONEI is not available for this shop. Use manual keys.'));
            } else {
                // ⚠️ Not getAdminLink(): on PrestaShop 9 it adds the session's _token even
                // without a token, and this URL is stored and shown on a front page.
                $settingsUrl = $this->context->link->getAdminBaseLink() . basename(_PS_ADMIN_DIR_)
                    . '/index.php?controller=AdminModules&configure=' . $this->name;
                [$idShopGroup, $idShop] = $this->shopScope();
                Tools::redirect($this->connectService()->begin($redirectUri, $idShopGroup, $idShop, $settingsUrl));
            }
        } elseif (Tools::isSubmit('submitMoneiDisconnect')) {
            // While the keys are still stored: each AgentShop is disabled with its own key.
            $isAgentShopDisabled = $this->agentRegistration(...$this->shopScope())->deregisterAll();
            $this->connectService()->disconnect(...$this->shopScope());
            $message .= $this->displayConfirmation($this->l('MONEI disconnected. The keys stay active until you revoke them in the MONEI Dashboard.'));
            if (!$isAgentShopDisabled) {
                $message .= $this->displayWarning($this->agentDisableWarning());
            }
        } elseif ((bool) Tools::isSubmit('submitMoneiModule')) {
            $message .= $this->postProcess(1);
        } elseif (Tools::isSubmit('submitMoneiModuleGateways')) {
            $message .= $this->postProcess(2);
        } elseif (Tools::isSubmit('submitMoneiModuleStatus')) {
            $message .= $this->postProcess(3);
        } elseif (Tools::isSubmit('submitMoneiModuleComponentStyle')) {
            $message .= $this->postProcess(4);
        } elseif (Tools::isSubmit('submitMoneiModuleExpress')) {
            $message .= $this->postProcess(5);
        } elseif (Tools::isSubmit('submitMoneiRefreshMethods')) {
            $message .= $this->refreshPaymentMethods();
        }

        if (!$this->isFormSubmitted() && ($keyWarning = $this->storedKeyWarning()) !== null) {
            $message .= $this->displayWarning($keyWarning);
        }

        // Check Apple Pay domain verification status
        $applePayNotification = $this->checkApplePayDomainVerification();
        if ($applePayNotification) {
            $message = $applePayNotification . $message;
        }

        $message .= $this->connectMessages() . $this->connectNotice() . $this->agentNotices();

        // Assign values
        $this->context->smarty->assign([
            'monei_connect' => $this->connectPanel(),
            'module_dir' => $this->_path,
            'module_version' => $this->version,
            'module_name' => $this->name,
            'display_name' => $this->displayName,
            'helper_form_1' => $this->renderForm(),
            'helper_form_2' => $this->renderFormGateways(),
            'helper_form_3' => $this->renderFormStatus(),
            'helper_form_4' => $this->renderFormComponentStyle(),
            'helper_form_5' => $this->renderFormExpress(),
        ]);

        return $message . $this->context->smarty->fetch($this->local_path . 'views/templates/admin/configure.tpl');
    }

    /**
     * The submits of the configuration forms. Each one changes settings or calls MONEI,
     * so each one needs the form token.
     */
    private const FORM_SUBMITS = [
        'submitMoneiConnect',
        'submitMoneiDisconnect',
        'submitMoneiModule',
        'submitMoneiModuleGateways',
        'submitMoneiModuleStatus',
        'submitMoneiModuleComponentStyle',
        'submitMoneiModuleExpress',
        'submitMoneiRefreshMethods',
    ];

    private function isFormSubmitted(): bool
    {
        foreach (self::FORM_SUBMITS as $submit) {
            if (Tools::isSubmit($submit)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The token the configuration forms post.
     *
     * ⚠️ Not the admin token. PrestaShop 9 answers a wrong or missing token on the
     * module configure URL with a redirect to its own route that adds a valid token,
     * and then runs getContent, so a cross-site POST would change the settings. Its
     * token is also salted on every request, so it cannot be compared here.
     */
    private function formToken(): string
    {
        return hash_hmac('sha256', 'monei_form_' . (int) $this->context->employee->id, _COOKIE_KEY_);
    }

    private function hasFormToken(): bool
    {
        return hash_equals($this->formToken(), (string) Tools::getValue('monei_form_token'));
    }

    private function generateFormWithToken(HelperForm $helper, array $form): string
    {
        $form['form']['input'][] = ['type' => 'hidden', 'name' => 'monei_form_token'];
        $helper->tpl_vars['fields_value']['monei_form_token'] = $this->formToken();

        return $helper->generateForm([$form]);
    }

    /**
     * Save form data.
     */
    protected function postProcess($which)
    {
        // Debug: Log which section is being processed
        $areKeysStale = false;

        switch ($which) {
            case 1:
                $section = $this->l('General');
                $form_values = $this->getConfigFormValues();

                // A connect or a disconnect in another tab changed the keys after this
                // form was rendered: its key fields and mode would write the old values
                // back. The other settings of the form still save.
                if ($this->connectService()->staleModes([
                    'live' => (string) Tools::getValue('monei_key_fingerprint_live'),
                    'test' => (string) Tools::getValue('monei_key_fingerprint_test'),
                ], ...$this->shopScope())) {
                    unset($form_values['MONEI_PRODUCTION_MODE']);
                    foreach (ConnectService::KEYS as $keys) {
                        unset($form_values[$keys['accountId']], $form_values[$keys['apiKey']]);
                    }
                    $this->warning[] = $this->l('The MONEI keys changed in another tab, so the key fields were not saved. Reload this page.');
                    $areKeysStale = true;

                    break;
                }

                // The form never shows a connected key: an empty field keeps it.
                foreach (ConnectService::KEYS as $keys) {
                    if ((string) Tools::getValue($keys['apiKey']) === '' && $this->submittedApiKey($keys['apiKey']) !== '') {
                        unset($form_values[$keys['apiKey']]);
                    }
                }

                // Validate API credentials for the enabled environment
                $validationResult = $this->validateApiCredentials($form_values);
                if ($validationResult !== true) {
                    return $validationResult;
                }

                break;
            case 2:
                $section = $this->l('Payment Methods');
                $form_values = $this->getConfigFormGatewaysValues();
                $this->warnAboutSubmittedMethods($form_values);

                break;
            case 3:
                $section = $this->l('Status');
                $form_values = $this->getConfigFormStatusValues();

                if ($this->isAgentSalesOnAnywhere()) {
                    $problem = $this->agentOrderStateProblem((int) Tools::getValue('MONEI_STATUS_SUCCEEDED'), (int) Tools::getValue('MONEI_STATUS_FAILED'));
                    if ($problem !== null) {
                        return $this->displayError($problem);
                    }
                }

                break;
            case 4:
                $section = $this->l('Component Style');
                $form_values = $this->getConfigFormComponentStyleValues();

                // Validate JSON styles
                $validationResult = $this->validateComponentStyleJson($form_values);
                if ($validationResult !== true) {
                    return $validationResult;
                }

                break;
            case 5:
                $section = $this->l('Express Checkout');
                $form_values = $this->getConfigFormExpressValues();

                break;
        }

        // Store previous Apple Pay state
        $previousApplePayState = Configuration::get('MONEI_ALLOW_APPLE');

        $connect = $this->connectService();
        $scope = $this->shopScope();
        $keysBefore = $connect->apiKeys(...$scope);
        $registration = $this->agentRegistration(...$scope);
        $modeBefore = $registration->mode();

        foreach (array_keys($form_values) as $key) {
            // ⚠️ A multiple select is declared as `NAME[]` so the form posts an
            // array, but PHP names that field `NAME`. Reading `NAME[]` finds
            // nothing and would then write an empty value to a bogus key, which
            // looks exactly like the setting refusing to save.
            $configKey = substr($key, -2) === '[]' ? substr($key, 0, -2) : $key;
            $value = Tools::getValue($configKey);

            // Stored as a comma separated list, which is what everything
            // reading these settings expects.
            if (is_array($value)) {
                $value = implode(',', array_filter($value, 'strlen'));
            }

            Configuration::updateValue($configKey, $value);
        }

        // A cached "not available" or outage must not outlive the merchant's save.
        $registration->clearAvailability();
        $keysAfter = $connect->apiKeys(...$scope);
        foreach ($keysBefore as $mode => $oldKey) {
            if (strpos($oldKey, 'mk_') === 0 && $oldKey !== $keysAfter[$mode] && !$registration->retireMode($mode, $oldKey)) {
                $this->warning[] = $this->agentDisableWarning();
            }
        }
        $connect->forgetSecretsOfChangedKeys($keysBefore, ...$scope);
        if ($which === 1) {
            $this->saveAgentRegistration($registration, $modeBefore, $areKeysStale);
        }

        // Check if Apple Pay was just enabled
        $currentApplePayState = Configuration::get('MONEI_ALLOW_APPLE');

        // Register domain for Apple Pay if it's enabled (either just enabled or already was enabled)
        if ($currentApplePayState) {
            // First check if API keys are configured
            if (!MoneiService::getStoredApiKey()) {
                if (!$previousApplePayState && $currentApplePayState) {
                    $this->warning[] = $this->l('Apple Pay enabled but cannot verify domain: Please configure your MONEI API keys first.');
                }
            } else {
                try {
                    // Ensure the domain verification file is accessible
                    $this->copyApplePayDomainVerificationFile();

                    // Register domain with MONEI
                    $moneiClient = self::getService('service.monei')->getMoneiClient();
                    if ($moneiClient) {
                        $domain = str_replace(['www.', 'https://', 'http://'], '', Tools::getShopDomainSsl(false, true));

                        // Create request object as expected by MONEI API
                        $registerRequest = new Monei\Model\RegisterApplePayDomainRequest();
                        $registerRequest->setDomainName($domain);

                        $result = $moneiClient->applePayDomain->register($registerRequest);

                        // Add success message if Apple Pay was just enabled
                        if (!$previousApplePayState && $currentApplePayState) {
                            // Mark Apple Pay as verified to prevent duplicate message
                            Configuration::updateValue('MONEI_APPLE_PAY_VERIFIED', true);
                            Configuration::updateValue('MONEI_APPLE_PAY_VERIFIED_DATE', date('Y-m-d H:i:s'));

                            $this->confirmations[] = $this->l('Apple Pay domain verified successfully.');
                        }
                    }
                } catch (Exception $e) {
                    // Don't show the API error, let checkApplePayDomainVerification handle it
                    // Just mark that verification failed
                    Configuration::updateValue('MONEI_APPLE_PAY_VERIFIED', false);
                }
            }
        }

        $output = '';

        // Display any warnings
        if (!empty($this->warning)) {
            foreach ($this->warning as $warning) {
                $output .= $this->displayWarning($warning);
            }
        }

        // Display any additional confirmations
        if (!empty($this->confirmations)) {
            foreach ($this->confirmations as $confirmation) {
                $output .= $this->displayConfirmation($confirmation);
            }
        }

        // Display main confirmation
        $output .= $this->displayConfirmation($this->l('Settings saved successfully.'));

        return $output;
    }

    /**
     * The MONEI payment method that each switch of the Payment methods tab shows.
     */
    private const METHOD_SWITCHES = [
        'MONEI_ALLOW_CARD' => 'card',
        'MONEI_ALLOW_BIZUM' => 'bizum',
        'MONEI_ALLOW_APPLE' => 'applePay',
        'MONEI_ALLOW_GOOGLE' => 'googlePay',
        'MONEI_ALLOW_PAYPAL' => 'paypal',
        'MONEI_ALLOW_MULTIBANCO' => 'multibanco',
        'MONEI_ALLOW_MBWAY' => 'mbway',
    ];

    /**
     * Ask MONEI about the submitted method switches when one of them changed. Only adds
     * notices: a save keeps each switch as the merchant set it.
     *
     * @param array $storedValues the stored values of the Payment methods tab
     */
    private function warnAboutSubmittedMethods(array $storedValues): void
    {
        $submittedValues = [];
        $hasChanges = false;
        foreach (array_keys(self::METHOD_SWITCHES) as $switch) {
            $submittedValues[$switch] = Tools::getValue($switch);
            $hasChanges = $hasChanges || (bool) $submittedValues[$switch] !== (bool) $storedValues[$switch];
        }
        if (!$hasChanges) {
            return;
        }

        $apiKey = MoneiService::getStoredApiKey();
        $problem = $this->unusableKeyText($apiKey);
        if ($problem !== null) {
            $this->warning[] = $problem;

            return;
        }

        $this->warnAboutMethods(MoneiService::getPaymentMethodList()->askOnSave($apiKey), $submittedValues);
    }

    /**
     * Ask MONEI which payment methods are on, whatever the stored list says.
     *
     * @return string the result, as HTML
     */
    private function refreshPaymentMethods(): string
    {
        $apiKey = MoneiService::getStoredApiKey();
        $problem = $this->unusableKeyText($apiKey);
        if ($problem !== null) {
            return $this->displayWarning($problem);
        }

        $answer = MoneiService::getPaymentMethodList()->ask($apiKey);
        $failure = $this->failedCallText($answer['result']);
        if ($failure !== null) {
            return $this->displayWarning($failure);
        }

        $names = array_map([$this, 'getPaymentMethodName'], array_intersect(self::METHOD_SWITCHES, $answer['methods']));
        $checkedAt = Tools::displayDate(date('Y-m-d H:i:s'), true);
        if (!$names) {
            return $this->displayWarning(sprintf(
                $this->l('No payment method of this module is on in MONEI. Checked at %s. Changed it in MONEI less than a minute ago? Try again in a minute.'),
                $checkedAt
            ));
        }

        return $this->displayConfirmation(sprintf(
            $this->l('On in MONEI: %1$s. Checked at %2$s. Changed it in MONEI less than a minute ago? Try again in a minute.'),
            implode(', ', $names),
            $checkedAt
        ));
    }

    /**
     * What a page load says about the stored API key of the current mode, null when
     * there is no known problem. Makes no call.
     */
    private function storedKeyWarning(): ?string
    {
        $apiKey = MoneiService::getStoredApiKey();
        if ($apiKey === '') {
            return null;
        }

        return $this->unusableKeyText($apiKey)
            ?? (MoneiService::getPaymentMethodList()->isKeyRejected($apiKey) ? $this->failedCallText(PaymentMethodList::KEY_REJECTED) : null);
    }

    /**
     * Why the shop cannot ask MONEI with this API key, null when it can.
     */
    private function unusableKeyText(
        #[SensitiveParameter]
        string $apiKey
    ): ?string {
        if ($apiKey === '') {
            return $this->l('There is no API key here. Enter the keys in the Settings tab or select a shop.');
        }
        if (!MoneiClientFactory::isValidKeyFormat($apiKey)) {
            return $this->l('The format of the API key is not valid. Check it in the Settings tab.');
        }

        return null;
    }

    /**
     * What to tell the merchant when MONEI gave no fresh answer, null when it did.
     */
    private function failedCallText(string $result): ?string
    {
        if ($result === PaymentMethodList::KEY_REJECTED) {
            return $this->l('MONEI rejected the API key. Check it in the Settings tab.');
        }
        if ($result === PaymentMethodList::NO_ANSWER) {
            return $this->l('MONEI did not answer. Try again later.');
        }

        return null;
    }

    /**
     * Add the notice for an answer of MONEI: the call failed, or a method is on in the
     * shop and off in MONEI.
     *
     * @param array{result: string, methods: string[], accountId: ?string} $answer
     * @param array $switches the value of each method switch, by its configuration name
     */
    private function warnAboutMethods(array $answer, array $switches): void
    {
        $failure = $this->failedCallText($answer['result']);
        if ($failure !== null) {
            $this->warning[] = $failure;

            return;
        }

        $offMethods = [];
        foreach (self::METHOD_SWITCHES as $switch => $method) {
            if ($switches[$switch] && !in_array($method, $answer['methods'], true)) {
                $offMethods[] = $this->getPaymentMethodName($method);
            }
        }
        if ($offMethods) {
            $this->warning[] = sprintf(
                $this->l('Off in MONEI: %s. Buyers see a method only when it is also on in MONEI. Changed it in MONEI less than a minute ago? Try again in a minute.'),
                implode(', ', $offMethods)
            );
        }
    }

    /**
     * Check the submitted credentials. MONEI is asked only when the mode, a key or an
     * account ID changed. Of its answers, only a rejected new key refuses the save.
     *
     * @param array $form_values
     *
     * @return bool|string true if valid, error message string if invalid
     */
    protected function validateApiCredentials($form_values)
    {
        $isProductionMode = (bool) Tools::getValue('MONEI_PRODUCTION_MODE');
        $accountId = (string) Tools::getValue('MONEI_ACCOUNT_ID');
        $apiKey = $this->submittedApiKey('MONEI_API_KEY');
        $testAccountId = (string) Tools::getValue('MONEI_TEST_ACCOUNT_ID');
        $testApiKey = $this->submittedApiKey('MONEI_TEST_API_KEY');

        if ($isProductionMode && (empty($accountId) || empty($apiKey))) {
            return $this->displayError($this->l('Production environment cannot be enabled without valid Account ID and API Key.'));
        }
        // Test mode without test credentials is allowed: they can come later.
        if (!$isProductionMode && empty($testAccountId) !== empty($testApiKey)) {
            return $this->displayError($this->l('Both Test Account ID and Test API Key must be provided together.'));
        }

        $isNewApiKey = $apiKey !== (string) Configuration::get('MONEI_API_KEY');
        $isNewTestApiKey = $testApiKey !== (string) Configuration::get('MONEI_TEST_API_KEY');
        $invalidApiKey = $this->l('Invalid production credentials. Please check your Account ID and API Key.');
        $invalidTestApiKey = $this->l('Invalid test credentials. Please check your Test Account ID and Test API Key.');
        // Also the key of the other mode: a save replaces both.
        if ($isNewApiKey && !MoneiClientFactory::isValidKeyFormat($apiKey)) {
            return $this->displayError($invalidApiKey);
        }
        if ($isNewTestApiKey && !MoneiClientFactory::isValidKeyFormat($testApiKey)) {
            return $this->displayError($invalidTestApiKey);
        }

        $hasChanges = $isNewApiKey
            || $isNewTestApiKey
            || $isProductionMode !== (bool) Configuration::get('MONEI_PRODUCTION_MODE')
            || $accountId !== (string) Configuration::get('MONEI_ACCOUNT_ID')
            || $testAccountId !== (string) Configuration::get('MONEI_TEST_ACCOUNT_ID');
        $keyInUse = $isProductionMode ? $apiKey : $testApiKey;
        if (!$hasChanges || empty($keyInUse)) {
            return true;
        }

        $problem = $this->unusableKeyText($keyInUse);
        if ($problem !== null) {
            $this->warning[] = $problem;

            return true;
        }

        $answer = MoneiService::getPaymentMethodList()->askOnSave($keyInUse);
        if ($answer['result'] === PaymentMethodList::KEY_REJECTED && ($isProductionMode ? $isNewApiKey : $isNewTestApiKey)) {
            return $this->displayError($isProductionMode ? $invalidApiKey : $invalidTestApiKey);
        }

        $this->warnAboutMethods($answer, $this->getConfigFormGatewaysValues());
        if ($answer['accountId'] !== null && $answer['accountId'] !== ($isProductionMode ? $accountId : $testAccountId)) {
            $this->warning[] = $this->l('This Account ID does not belong to the API key. Payments can fail until you correct it.');
        }

        return true;
    }

    /**
     * The broker. MONEI_CONNECT_BASE_URL (a constant, else an environment variable)
     * points it at a dev broker.
     */
    private static function connectBrokerUrl(): string
    {
        $url = defined('MONEI_CONNECT_BASE_URL') ? constant('MONEI_CONNECT_BASE_URL') : getenv('MONEI_CONNECT_BASE_URL');

        return is_string($url) && $url !== '' ? $url : Connect::BASE_URL;
    }

    public function connectService(): ConnectService
    {
        return new ConnectService(
            new ConfigurationStore(),
            'time',
            [Connect::class, 'exchange'],
            static function (
                #[SensitiveParameter]
                string $apiKey
            ): int {
                try {
                    // A connect code works once, so a slow answer gets more time than at the checkout.
                    $response = MoneiClientFactory::fetchAllowedPaymentMethods($apiKey, MoneiService::getUserAgent(), 35, 10);
                } catch (Throwable $e) {
                    return 0;
                }

                return PaymentMethodList::classify($response['status'], $response['body']) === PaymentMethodList::NO_ANSWER ? 0 : $response['status'];
            },
            self::connectBrokerUrl()
        );
    }

    /**
     * The AgentShop registration of one shop scope.
     *
     * @param int $lockWait seconds to wait for another request's registration lock
     */
    public function agentRegistration(int $idShopGroup, int $idShop, int $lockWait = 10): AgentRegistration
    {
        return new AgentRegistration(
            new ConfigurationStore(),
            $idShopGroup,
            $idShop,
            static function (
                string $path,
                #[SensitiveParameter]
                array $args
            ): array {
                if (!MoneiClientFactory::isValidKeyFormat($args['headers']['Authorization'] ?? '')) {
                    Monei::logError('[MONEI] Agent shop API call not sent: the format of the MONEI API key is not valid.');

                    return ['status' => 0, 'body' => []];
                }

                try {
                    $response = (new Monei\Internal\GuzzleHttp\Client())->request($args['method'], MoneiClientFactory::apiBaseUrl() . $path, [
                        'headers' => ($args['headers'] ?? []) + ['User-Agent' => MoneiService::getUserAgent()],
                        'body' => $args['body'] ?? null,
                        'connect_timeout' => 3,
                        'timeout' => 10,
                        'http_errors' => false,
                        'allow_redirects' => false,
                    ]);
                } catch (Throwable $e) {
                    Monei::logError('[MONEI] Agent shop API call failed: ' . $e->getMessage());

                    return ['status' => 0, 'body' => []];
                }
                $body = json_decode((string) $response->getBody(), true);

                return ['status' => $response->getStatusCode(), 'body' => is_array($body) ? $body : []];
            },
            static function () use ($idShop): string {
                $shop = new Shop($idShop ?: (int) Configuration::get('PS_SHOP_DEFAULT'));

                return AgentRegistration::installPrefix((string) $shop->physical_uri, (string) $shop->virtual_uri);
            },
            static function (string $name, callable $work) use ($lockWait) {
                return (new LockService())->executeWithLock($name, $work, $lockWait);
            },
            'time'
        );
    }

    /**
     * The agent shop adapter of this request's Context, with its attempt store.
     */
    public function agentShop(): PrestaShopAgentShop
    {
        $moneiService = self::getService('service.monei');

        return new PrestaShopAgentShop($this->context, new AgentAttemptStore($this->context, [$moneiService, 'createMoneiOrderId']), $moneiService, new LockService());
    }

    /**
     * The registration scope of each shop, as shopScope() gives it when that shop is
     * edited: (0, 0) on a single-store install.
     *
     * @return int[][]
     */
    private function agentScopes(): array
    {
        if (!Shop::isFeatureActive()) {
            return [[0, 0]];
        }

        return array_map(static function ($idShop) {
            return [(int) Shop::getGroupFromShop((int) $idShop), (int) $idShop];
        }, Shop::getCompleteListOfShopsID());
    }

    private function isAgentSalesOnAnywhere(): bool
    {
        foreach ($this->agentScopes() as $scope) {
            if ($this->agentRegistration(...$scope)->isEnabled()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why agent sales cannot run with these order states, or null. An agent replay
     * reports orderPaid from the order's paid flag: a paid order must read as paid,
     * and a held one (the failed state, or PS_OS_ERROR that validateOrder forces on
     * an amount mismatch) must not.
     */
    private function agentOrderStateProblem(int $idSucceeded, int $idFailed): ?string
    {
        $isPaid = static function (int $idState): bool {
            return (bool) Db::getInstance()->getValue('SELECT `paid` FROM `' . _DB_PREFIX_ . 'order_state` WHERE `id_order_state` = ' . $idState, false);
        };
        if (!$isPaid($idSucceeded)) {
            return $this->l('AI agent sales need a "Payment succeeded" status that is considered paid.');
        }
        if ($isPaid($idFailed) || $isPaid((int) Configuration::get('PS_OS_ERROR'))) {
            return $this->l('AI agent sales need a "Payment failed" status and a "Payment error" status that are not considered paid.');
        }

        return null;
    }

    /**
     * The "Sell through AI agents" part of a General settings save. The toggle is
     * saved only through AgentRegistration, never by the generic save loop.
     */
    private function saveAgentRegistration(AgentRegistration $registration, string $modeBefore, bool $areKeysStale): void
    {
        try {
            if ($registration->mode() !== $modeBefore) {
                $registration->modeChanged($registration->mode());
            }

            // The field is rendered only while MONEI offers agent sales or they are on; a save without it changes nothing.
            if (!Tools::getIsset('MONEI_AGENT_ENABLED')) {
                return;
            }
            $isWanted = (bool) Tools::getValue('MONEI_AGENT_ENABLED');
            if (Shop::isFeatureActive() && Shop::getContext() !== Shop::CONTEXT_SHOP) {
                if ($isWanted !== $registration->isEnabled()) {
                    $this->warning[] = $this->l('Select one shop to change AI agent sales. They are set per shop.');
                }

                return;
            }
            // A connect in another tab changed the keys: only turning sales off is safe.
            if ($areKeysStale && $isWanted) {
                return;
            }
            if ($isWanted && !$registration->isEnabled()) {
                [$idShopGroup, $idShop] = $this->shopScope();
                $problem = AgentOrder::canNestLocks((string) Db::getInstance()->getVersion()) ? null : $this->l('AI agent sales need MySQL 5.7.5 or later, or MariaDB 10.0.2 or later.');
                $problem = $problem ?? $this->agentOrderStateProblem(
                    (int) Configuration::get('MONEI_STATUS_SUCCEEDED', null, $idShopGroup, $idShop),
                    (int) Configuration::get('MONEI_STATUS_FAILED', null, $idShopGroup, $idShop)
                );
                if ($problem !== null) {
                    $this->warning[] = $problem;

                    return;
                }
            }
            if (!$registration->saveToggle($isWanted)) {
                $this->warning[] = $this->l('AI agent sales could not be turned on: MONEI does not offer them now. Try again later.');
            }
        } catch (Throwable $e) {
            // Another request is updating the registration of this shop.
            self::logError('[MONEI] Agent shop settings not saved: ' . $e->getMessage());
            $this->warning[] = $this->l('AI agent sales could not be updated now. Save again.');
        }
    }

    private function agentDisableWarning(): string
    {
        return $this->l('Agent sales could not be turned off at MONEI. Revoke the key in the MONEI Dashboard.');
    }

    /**
     * The registration problems, the reconnect prompt, the agent shop profile and the
     * product feed URL of the shop being edited.
     */
    private function agentNotices(): string
    {
        [$idShopGroup, $idShop] = $this->shopScope();
        $registration = $this->agentRegistration($idShopGroup, $idShop);
        $html = '';
        if ($registration->takeDisableWarning()) {
            $html .= $this->displayError($this->agentDisableWarning());
        }
        $errors = [
            'rejected' => $this->l('MONEI rejected the agent shop registration. Check the storefront address.'),
            'otherAccount' => $this->l('This storefront is registered to another MONEI account. Contact MONEI support.'),
            'failed' => $this->l('MONEI could not update the agent shop registration.'),
        ];
        foreach ($registration->errors() as $code) {
            $html .= $this->displayError($errors[$code]);
        }
        if (!$registration->isAvailable()) {
            return $html;
        }
        if ($registration->needsReconnect()) {
            $html .= $this->displayWarning($this->l('Reconnect with MONEI to sell through AI agents. Agent sales need the key that Connect with MONEI gives.'));
        }
        $mode = $registration->mode();
        if ($registration->isRegistered($mode)) {
            $html .= $this->displayInformation(
                '<a id="monei-agent-profile" href="' . htmlspecialchars((string) $registration->state($mode)['profileUrl'], ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">'
                . $this->l('Agent shop profile') . '</a><br>'
                . $this->l('OpenAI product feed:') . ' <code id="monei-agent-feed">' . htmlspecialchars($this->agentFeedUrl($idShop), ENT_QUOTES, 'UTF-8') . '</code>'
            );
        }

        return $html;
    }

    /**
     * The feed URL of a shop. With friendly URLs off, only the index.php form
     * reaches PrestaShop.
     */
    private function agentFeedUrl(int $idShop): string
    {
        $idShop = $idShop ?: (int) Configuration::get('PS_SHOP_DEFAULT');
        $isRewritten = (bool) Configuration::get('PS_REWRITING_SETTINGS', null, null, $idShop);

        return $this->context->link->getBaseLink($idShop, true) . ($isRewritten ? '' : 'index.php/') . self::AGENT_FEED_FILE;
    }

    /**
     * Serve the agent product feed on its two paths (shop contract v1.2, Product
     * feed). The Dispatcher routes neither path, so no controller serves it.
     */
    public function hookActionDispatcherBefore($params)
    {
        // Runs on every storefront request: the path comes first, before any read.
        if ((int) ($params['controller_type'] ?? 0) !== Dispatcher::FC_FRONT) {
            return;
        }
        $base = $this->context->shop->getBaseURI();
        $path = explode('?', (string) ($_SERVER['REQUEST_URI'] ?? ''), 2)[0];
        if ($path !== $base . self::AGENT_FEED_FILE && $path !== $base . 'index.php/' . self::AGENT_FEED_FILE) {
            return;
        }

        $this->context->cookie->disallowWriting();
        $method = Tools::strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));

        try {
            $response = $this->agentFeedResponse($method);
        } catch (Throwable $e) {
            self::logError('[MONEI] Agent product feed failed [error=' . $e->getMessage() . ']');
            $response = self::agentFeedRefusal(503, 'unavailable', ['Retry-After' => '60']);
        }

        // A compressed stream would gzip the gzip file again.
        ini_set('zlib.output_compression', '0');
        // ob_end_clean() on a buffer that cannot be removed sends a notice into the body.
        while (ob_get_level() > 0 && (ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_REMOVABLE)) {
            ob_end_clean();
        }
        if (ob_get_level() > 0) {
            // The buffer can compress the file again or cut it at its byte count.
            self::logError('[MONEI] Agent product feed: the output buffer "' . ob_get_status()['name'] . '" cannot be removed');
            $response = self::agentFeedRefusal(503, 'unavailable', ['Retry-After' => '3600']);
            unset($response['headers']['Content-Length']);
        }

        header_remove('Content-Encoding');
        http_response_code($response['status']);
        foreach ($response['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($method !== 'HEAD') {
            echo $response['body'];
        }
        exit;
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function agentFeedResponse(string $method): array
    {
        if ($method !== 'GET' && $method !== 'HEAD') {
            return self::agentFeedRefusal(405, 'method', ['Allow' => 'GET, HEAD']);
        }

        $registration = $this->agentRegistration((int) $this->context->shop->id_shop_group, (int) $this->context->shop->id);
        $mode = $registration->mode();
        if (!$registration->isRegistered($mode)) {
            return self::agentFeedRefusal(404, 'not_found');
        }

        if ($this->context->container === null) {
            // No controller has run yet; the module's services need the container a
            // front controller builds.
            $this->context->container = PrestaShop\PrestaShop\Adapter\ContainerBuilder::getContainer('front', _PS_MODE_DEV_);
        }
        $gzip = (new AgentFeed($this->context, $this->agentShop(), $mode))->body();
        if ($gzip === null) {
            return self::agentFeedRefusal(503, 'unavailable', ['Retry-After' => '1']);
        }

        return [
            'status' => 200,
            'headers' => [
                'Content-Type' => 'application/gzip',
                'Content-Length' => (string) strlen($gzip),
                'Cache-Control' => 'public, max-age=60',
            ],
            'body' => $gzip,
        ];
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function agentFeedRefusal(int $status, string $error, array $headers = []): array
    {
        $body = (string) json_encode(['error' => $error]);

        return [
            'status' => $status,
            'headers' => $headers + [
                'Content-Type' => 'application/json',
                'Content-Length' => (string) strlen($body),
                'Cache-Control' => 'no-store',
            ],
            'body' => $body,
        ];
    }

    /**
     * Retry the AgentShop registration of the first shop that needs it. Each shop
     * retries at most once a minute (AgentRegistration::retry()).
     */
    private function retryAgentRegistration(): void
    {
        foreach ($this->agentScopes() as $scope) {
            try {
                // No wait: a back-office page must not hang while a save registers.
                if ($this->agentRegistration($scope[0], $scope[1], 0)->retry()) {
                    return;
                }
            } catch (Throwable $e) {
                // A lock timeout must not break the back-office page.
                self::logError('[MONEI] Agent shop registration retry failed: ' . $e->getMessage());

                return;
            }
        }
    }

    /**
     * The redirect URI that the start sends, or null when the broker would refuse the
     * callback URL. The configuration form and the start branch both use it, so the
     * form shows the button only for a URI the start sends.
     */
    private function connectRedirectUri(): ?string
    {
        try {
            $uri = Connect::canonicalRedirectUri($this->context->link->getModuleLink($this->name, 'connect'));
        } catch (InvalidArgumentException $e) {
            return null;
        }

        return Connect::callbackProblem(ConnectService::CLIENT, $uri) === null ? $uri : null;
    }

    /**
     * The access the legacy configure page requires on PrestaShop 8. PrestaShop 9
     * calls getContent() for an employee with read access on Modules only, so every
     * submit checks it here.
     */
    private function canConfigure(): bool
    {
        $employee = $this->context->employee;

        return $employee instanceof Employee
            && $this->getPermission('configure', $employee)
            && $employee->can('edit', 'AdminModulesSf');
    }

    /**
     * The shop group and shop being edited, 0 for none, as Configuration::updateValue
     * reads them.
     *
     * @return int[]
     */
    private function shopScope(): array
    {
        return [(int) Shop::getContextShopGroupID(true), (int) Shop::getContextShopID(true)];
    }

    /**
     * After a switch: register the Apple Pay domain with each new key, on a fresh client.
     *
     * @param array<string, array{accountId: string, apiKey: string, signingSecret: string}> $switched
     * @param array{idShopGroup: int, idShop: int} $scope
     */
    public function afterConnectSwitch(
        #[SensitiveParameter]
        array $switched,
        array $scope
    ): void {
        $registration = $this->agentRegistration($scope['idShopGroup'], $scope['idShop']);
        foreach (array_keys($switched) as $mode) {
            try {
                $registration->afterSwitch($mode);
            } catch (Throwable $e) {
                // The new key works: an agent registration error keeps the switch.
                Monei::logError('[MONEI] Agent shop registration after connect failed (' . $mode . '): ' . $e->getMessage());
            }
        }

        try {
            // ConnectService::swap may also have switched the shop to test mode.
            $registration->modeChanged($registration->mode());
        } catch (Throwable $e) {
            Monei::logError('[MONEI] Agent shop registration after connect failed: ' . $e->getMessage());
        }

        if (!Configuration::get('MONEI_ALLOW_APPLE', null, $scope['idShopGroup'], $scope['idShop'])) {
            return;
        }

        $this->copyApplePayDomainVerificationFile();
        $request = new Monei\Model\RegisterApplePayDomainRequest();
        $request->setDomainName(str_replace(['www.', 'https://', 'http://'], '', Tools::getShopDomainSsl(false, true)));

        foreach ($switched as $mode => $keys) {
            try {
                MoneiClientFactory::create($keys['apiKey'], MoneiService::getUserAgent())->applePayDomain->register($request);
            } catch (Throwable $e) {
                // The new key works: an Apple Pay error keeps the switch.
                Monei::logError('[MONEI] Apple Pay domain registration after connect failed (' . $mode . '): ' . $e->getMessage());
            }
        }
    }

    /**
     * Keep the messages of a connect for the shop, to show them once on its
     * configuration page: a front route cannot make a valid admin link.
     *
     * @param string[] $messages
     * @param array{idShopGroup: int, idShop: int} $scope
     */
    public function storeConnectMessages(array $messages, array $scope): void
    {
        (new ConfigurationStore())->set('MONEI_CONNECT_MESSAGES', (string) json_encode($messages), $scope['idShopGroup'], $scope['idShop']);
    }

    private function connectMessages(): string
    {
        $store = new ConfigurationStore();
        $messages = json_decode($store->get('MONEI_CONNECT_MESSAGES', ...$this->shopScope()), true);
        if (!is_array($messages) || !$messages) {
            return '';
        }

        $store->set('MONEI_CONNECT_MESSAGES', '', ...$this->shopScope());

        return $this->displayInformation(implode('<br>', array_map(static function ($message) {
            return htmlspecialchars((string) $message, ENT_QUOTES, 'UTF-8');
        }, $messages)));
    }

    /**
     * The text of a connect problem.
     *
     * @param string|null $mode 'live', 'test', or null for the whole connect
     * @param string $code A ConnectService problem, an OAuth error code, or a broker code of the mode
     */
    public function connectProblemMessage(?string $mode, string $code): string
    {
        $messages = [
            'missingCode' => $this->l('MONEI did not send a code. Nothing was changed.'),
            'unknownState' => $this->l('This connect link is not valid or was already used. Start again from the MONEI module configuration.'),
            'expiredState' => $this->l('This connect link expired. Start again from the MONEI module configuration.'),
            'otherAccount' => $this->l('This shop uses another MONEI account. Disconnect first.'),
            'otherAccountManual' => $this->l('The Live keys of this shop belong to another MONEI account. To connect this account, switch off Real environment, clear the Live Account ID and API Key fields, save, and connect again.'),
            'access_denied' => $this->l('MONEI refused the connect. Nothing was changed.'),
            'invalid_grant' => $this->l('The connect code is not valid or expired. Start again from the MONEI module configuration.'),
            'temporarily_unavailable' => $this->l('MONEI is not available now. Try again later.'),
            'keyRejected' => $this->l('The new key did not work, so the current credentials stay in use.'),
            'cap' => $this->l('Your MONEI account has too many API keys. Revoke unused keys in the MONEI Dashboard, then connect again.'),
            'not_approved' => $this->l('Live keys come after MONEI approves your account. The shop stays in test mode.'),
            'blocked' => $this->l('MONEI refused a key for this account.'),
            'ineligible' => $this->l('This MONEI account cannot get a key for this mode.'),
        ];
        $message = $messages[$code] ?? $this->l('Connect with MONEI failed. Nothing was changed.');

        if ($mode === 'live') {
            return sprintf($this->l('Live: %s'), $message);
        }
        if ($mode === 'test') {
            return sprintf($this->l('Test: %s'), $message);
        }

        return $message;
    }

    /**
     * Connect or "Use manual keys", Disconnect, and the last 4 characters of the key in use.
     */
    private function connectPanel(): array
    {
        $connect = $this->connectService();
        $live = (bool) Configuration::get('MONEI_PRODUCTION_MODE');
        $key = $connect->apiKeys(...$this->shopScope())[$live ? 'live' : 'test'];

        return [
            'action' => $this->configureUrl(),
            'token' => $this->formToken(),
            'canConnect' => $this->connectRedirectUri() !== null,
            'canChange' => $this->canConfigure(),
            'connected' => $connect->isConnected(...$this->shopScope()),
            'keyLast4' => $key === '' ? '' : substr($key, -4),
            'mode' => $live ? $this->l('Live') : $this->l('Test'),
            'dashboardKeysUrl' => 'https://dashboard.monei.com/settings/api',
        ];
    }

    /**
     * The module configure URL with its token, as the HelperForm forms post to it.
     */
    private function configureUrl(): string
    {
        return $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name
            . '&token=' . Tools::getAdminTokenLite('AdminModules');
    }

    /**
     * The API key a settings save submits. The form never shows a connected (mk_)
     * key, so an empty field means the stored one.
     */
    private function submittedApiKey(string $key): string
    {
        $value = (string) Tools::getValue($key);
        $stored = (string) Configuration::get($key);

        return $value === '' && strpos($stored, 'mk_') === 0 ? $stored : $value;
    }

    /**
     * The settings form values without a connected (mk_) key: the page would show it
     * in full. The field stays empty, with its last 4 characters as the placeholder.
     */
    private function settingsFormValues(): array
    {
        $values = $this->getConfigFormValues();
        foreach (ConnectService::KEYS as $keys) {
            if (strpos((string) $values[$keys['apiKey']], 'mk_') === 0) {
                $values[$keys['apiKey']] = '';
            }
        }
        $values['MONEI_AGENT_ENABLED'] = (int) $this->agentRegistration(...$this->shopScope())->isEnabled();

        return $values + $this->keyFingerprintValues();
    }

    private function isConnectedKey(string $key): bool
    {
        return strpos((string) Configuration::get($key), 'mk_') === 0;
    }

    private function apiKeyDescription(string $key, string $manual): string
    {
        return $this->isConnectedKey($key) ? $this->l('Set by Connect with MONEI. Leave empty to keep this key.') : $manual;
    }

    private function apiKeyPlaceholder(string $key, string $example): string
    {
        return $this->isConnectedKey($key) ? '•••• ' . substr((string) Configuration::get($key), -4) : $example;
    }

    /**
     * The fingerprint of each mode's stored key, which the settings form posts back,
     * so a save can tell that a connect in another tab changed the keys.
     */
    private function keyFingerprintValues(): array
    {
        $keys = $this->connectService()->apiKeys(...$this->shopScope());

        return [
            'monei_key_fingerprint_live' => ConnectService::keyFingerprint($keys['live']),
            'monei_key_fingerprint_test' => ConnectService::keyFingerprint($keys['test']),
        ];
    }

    /**
     * Whether to invite the shop to connect: a stored key is pk_, the shop can show
     * the Connect button, and the employee has not dismissed the invitation.
     */
    private function shouldInviteToConnect(): bool
    {
        if (!empty($this->context->cookie->monei_hide_connect_notice) || $this->connectRedirectUri() === null) {
            return false;
        }

        foreach ($this->connectService()->apiKeys(...$this->shopScope()) as $key) {
            if (strpos($key, 'pk_') === 0) {
                return true;
            }
        }

        return false;
    }

    private function connectNoticeText(string $dismissUrl): string
    {
        return '<strong>' . $this->l('Connect with MONEI to stop storing your account API key.') . '</strong> '
            . '<a href="' . htmlspecialchars($this->context->link->getAdminLink('AdminModules', true, [], ['configure' => $this->name]), ENT_QUOTES, 'UTF-8') . '">'
            . $this->l('Go to MONEI settings') . '</a> | '
            . '<a href="' . htmlspecialchars($dismissUrl, ENT_QUOTES, 'UTF-8') . '">' . $this->l('Dismiss') . '</a>';
    }

    /**
     * The invitation on the module configuration page, where PrestaShop 9 prints no
     * informations of the legacy controller.
     */
    private function connectNotice(): string
    {
        if (Tools::getValue('monei_hide_connect_notice')) {
            $this->context->cookie->monei_hide_connect_notice = 1;
        }

        return $this->shouldInviteToConnect() ? $this->displayInformation($this->connectNoticeText($this->configureUrl() . '&monei_hide_connect_notice=1')) : '';
    }

    /**
     * Get human-readable payment method name
     *
     * @param string $methodCode
     *
     * @return string
     */
    protected function getPaymentMethodName($methodCode)
    {
        $names = [
            'card' => $this->l('Credit Card'),
            'bizum' => $this->l('Bizum'),
            'applePay' => $this->l('Apple Pay'),
            'googlePay' => $this->l('Google Pay'),
            'paypal' => $this->l('PayPal'),
            'multibanco' => $this->l('Multibanco'),
            'mbway' => $this->l('MB Way'),
        ];

        return isset($names[$methodCode]) ? $names[$methodCode] : $methodCode;
    }

    /**
     * Default configuration values for HelperForm
     */
    protected function getConfigFormValues()
    {
        return [
            'MONEI_TOKENIZE' => Configuration::get('MONEI_TOKENIZE', false),
            'MONEI_PRODUCTION_MODE' => Configuration::get('MONEI_PRODUCTION_MODE', false),
            'MONEI_SHOW_LOGO' => Configuration::get('MONEI_SHOW_LOGO', true),
            'MONEI_LOG_LEVEL' => Configuration::get('MONEI_LOG_LEVEL', 3),
            'MONEI_ACCOUNT_ID' => Configuration::get('MONEI_ACCOUNT_ID', ''),
            'MONEI_API_KEY' => Configuration::get('MONEI_API_KEY', ''),
            'MONEI_TEST_ACCOUNT_ID' => Configuration::get('MONEI_TEST_ACCOUNT_ID', ''),
            'MONEI_TEST_API_KEY' => Configuration::get('MONEI_TEST_API_KEY', ''),
            'MONEI_PAYMENT_ACTION' => Configuration::get('MONEI_PAYMENT_ACTION', 'sale'),
            'MONEI_WEBMCP_ENABLED' => (int) $this->isWebMcpEnabled(),
        ];
    }

    /**
     * Default gateways values for HelperForm
     */
    protected function getConfigFormGatewaysValues()
    {
        return [
            'MONEI_ALLOW_CARD' => Configuration::get('MONEI_ALLOW_CARD', true),
            'MONEI_CARD_WITH_REDIRECT' => Configuration::get('MONEI_CARD_WITH_REDIRECT', false),
            'MONEI_ALLOW_BIZUM' => Configuration::get('MONEI_ALLOW_BIZUM', false),
            'MONEI_BIZUM_WITH_REDIRECT' => Configuration::get('MONEI_BIZUM_WITH_REDIRECT', false),
            'MONEI_ALLOW_APPLE' => Configuration::get('MONEI_ALLOW_APPLE', false),
            'MONEI_ALLOW_GOOGLE' => Configuration::get('MONEI_ALLOW_GOOGLE', false),
            'MONEI_ALLOW_PAYPAL' => Configuration::get('MONEI_ALLOW_PAYPAL', false),
            'MONEI_PAYPAL_WITH_REDIRECT' => Configuration::get('MONEI_PAYPAL_WITH_REDIRECT', false),
            'MONEI_ALLOW_MULTIBANCO' => Configuration::get('MONEI_ALLOW_MULTIBANCO', false),
            'MONEI_ALLOW_MBWAY' => Configuration::get('MONEI_ALLOW_MBWAY', false),
        ];
    }

    /**
     * Default statuses values for HelperForm
     */
    protected function getConfigFormStatusValues()
    {
        return [
            'MONEI_STATUS_PENDING' => Configuration::get('MONEI_STATUS_PENDING', Configuration::get('PS_OS_WS_PAYMENT')),
            'MONEI_STATUS_SUCCEEDED' => Configuration::get('MONEI_STATUS_SUCCEEDED', Configuration::get('PS_OS_PAYMENT')),
            'MONEI_STATUS_FAILED' => Configuration::get('MONEI_STATUS_FAILED', Configuration::get('PS_OS_ERROR')),
            'MONEI_STATUS_AUTHORIZED' => Configuration::get('MONEI_STATUS_AUTHORIZED', 0),
            'MONEI_CAPTURE_STATUS[]' => $this->explodeConfigList('MONEI_CAPTURE_STATUS'),
            'MONEI_SWITCH_REFUNDS' => Configuration::get('MONEI_SWITCH_REFUNDS', false),
            'MONEI_STATUS_REFUNDED' => Configuration::get('MONEI_STATUS_REFUNDED', Configuration::get('PS_OS_REFUND')),
            'MONEI_STATUS_PARTIALLY_REFUNDED' => Configuration::get('MONEI_STATUS_PARTIALLY_REFUNDED', Configuration::get('PS_OS_REFUND')),
        ];
    }

    /**
     * Default styles values for HelperForm
     */
    protected function getConfigFormComponentStyleValues()
    {
        return [
            'MONEI_CARD_LAYOUT' => Configuration::get('MONEI_CARD_LAYOUT', 'single'),
            'MONEI_CARD_INPUT_STYLE' => Configuration::get('MONEI_CARD_INPUT_STYLE', '{"base": {"height": "42px"}, "input": {"background": "none"}}'),
            'MONEI_BIZUM_STYLE' => Configuration::get('MONEI_BIZUM_STYLE', '{"height": "48px"}'),
            'MONEI_PAYMENT_REQUEST_STYLE' => Configuration::get('MONEI_PAYMENT_REQUEST_STYLE', '{"height": "48px"}'),
            'MONEI_PAYPAL_STYLE' => Configuration::get('MONEI_PAYPAL_STYLE', '{"height": "48px"}'),
        ];
    }

    /**
     * Create the form that will be displayed in the configuration of your module.
     */

    /**
     * Warning shown when the configured transaction type removes payment methods.
     *
     * Selecting pre-authorization does not make MB WAY and Multibanco fall back to
     * an immediate charge: it takes them off the storefront completely. Merchants
     * were never told, so the first sign was a customer asking where a payment
     * method went. The warning is rendered on both the form that sets the
     * transaction type and the form that enables the methods, because a merchant
     * only ever visits one of them.
     *
     * @return string HTML warning, or an empty string when nothing is hidden
     */
    private function getAuthHiddenMethodsWarning()
    {
        $enabled = [];
        $labels = [
            'MONEI_ALLOW_MBWAY' => ['mbway', 'MB WAY'],
            'MONEI_ALLOW_MULTIBANCO' => ['multibanco', 'Multibanco'],
        ];

        foreach ($labels as $configKey => $method) {
            if (Configuration::get($configKey)) {
                $enabled[] = $method[0];
            }
        }

        $hidden = PsMonei\Service\Monei\PaymentMethodAvailability::hiddenBy(
            $enabled,
            (string) Configuration::get('MONEI_PAYMENT_ACTION', 'sale')
        );

        if (!$hidden) {
            return '';
        }

        $names = [];
        foreach ($labels as $method) {
            if (in_array($method[0], $hidden, true)) {
                $names[] = $method[1];
            }
        }

        return '<div class="alert alert-warning">'
            . $this->l('Pre-authorization is active, so these enabled payment methods are currently hidden from your checkout:')
            . ' <strong>' . implode(', ', $names) . '</strong>. '
            . $this->l('They cannot be pre-authorized. Switch Payment Action to Sale to offer them again.')
            . '</div>';
    }

    protected function renderForm()
    {
        $helper = new HelperForm();

        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = $this->context->language->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0);

        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitMoneiModule';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');

        $helper->tpl_vars = [
            'fields_value' => $this->settingsFormValues(),
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        ];

        return $this->generateFormWithToken($helper, $this->getConfigForm());
    }

    /**
     * Creates the structure of the general form
     */
    protected function getConfigForm()
    {
        $form = [
            'form' => [
                'legend' => [
                    'title' => $this->l('Settings'),
                    'icon' => 'icon-cogs',
                ],
                'input' => [
                    [
                        'type' => 'switch',
                        'label' => $this->l('Real environment'),
                        'name' => 'MONEI_PRODUCTION_MODE',
                        'is_bool' => true,
                        'desc' => $this->l('Set to OFF/DISABLED to use the test environment.'),
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                    [
                        'col' => 3,
                        'type' => 'text',
                        'prefix' => '<i class="icon icon-key"></i>',
                        'desc' => $this->l('Your MONEI Account ID. Available at your MONEI dashboard.'),
                        'name' => 'MONEI_ACCOUNT_ID',
                        'label' => $this->l('Account ID'),
                        'placeholder' => 'f47ac10b-58cc-4372-a567-0e02b2c3d479',
                        'class' => 'monei-production-field',
                    ],
                    [
                        'col' => 3,
                        'type' => 'text',
                        'prefix' => '<i class="icon icon-key"></i>',
                        'desc' => $this->apiKeyDescription('MONEI_API_KEY', $this->l('Your MONEI API Key. Available at your MONEI dashboard.')),
                        'name' => 'MONEI_API_KEY',
                        // HelperForm renders only autocomplete="off": no password manager fills it.
                        'autocomplete' => !$this->isConnectedKey('MONEI_API_KEY'),
                        'label' => $this->l('API Key'),
                        'placeholder' => $this->apiKeyPlaceholder('MONEI_API_KEY', 'pk_live_7h3m4n1f3st0k3yf0r3x4mpl3purp0s3'),
                        'class' => 'monei-production-field',
                    ],
                    [
                        'col' => 3,
                        'type' => 'text',
                        'prefix' => '<i class="icon icon-key"></i>',
                        'desc' => $this->l('Your MONEI Test Account ID. Available at your MONEI dashboard.'),
                        'name' => 'MONEI_TEST_ACCOUNT_ID',
                        'label' => $this->l('Test Account ID'),
                        'placeholder' => '9b1deb4d-3b7d-4bad-9bdd-2.0.11b3dcb6d',
                        'class' => 'monei-test-field',
                    ],
                    [
                        'col' => 3,
                        'type' => 'text',
                        'prefix' => '<i class="icon icon-key"></i>',
                        'desc' => $this->apiKeyDescription('MONEI_TEST_API_KEY', $this->l('Your MONEI Test API Key. Available at your MONEI dashboard.')),
                        'name' => 'MONEI_TEST_API_KEY',
                        // HelperForm renders only autocomplete="off": no password manager fills it.
                        'autocomplete' => !$this->isConnectedKey('MONEI_TEST_API_KEY'),
                        'label' => $this->l('Test API Key'),
                        'placeholder' => $this->apiKeyPlaceholder('MONEI_TEST_API_KEY', 'pk_test_d3m0t3stk3yf0rd3v3l0pm3ntus4g3'),
                        'class' => 'monei-test-field',
                    ],
                    ['type' => 'hidden', 'name' => 'monei_key_fingerprint_live'],
                    ['type' => 'hidden', 'name' => 'monei_key_fingerprint_test'],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Allow Credit Card Tokenization'),
                        'name' => 'MONEI_TOKENIZE',
                        'is_bool' => true,
                        'desc' => $this->l('Allow the customers to save their credit card information.'),
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Log Level'),
                        'name' => 'MONEI_LOG_LEVEL',
                        'desc' => $this->l('Set minimum log level. Only messages at or above this level will be logged. WARNING: INFO level may impact performance.'),
                        'options' => [
                            'query' => [
                                [
                                    'id' => '1',
                                    'name' => $this->l('INFO - All messages (Debug mode)'),
                                ],
                                [
                                    'id' => '2',
                                    'name' => $this->l('WARNING - Warnings and errors only'),
                                ],
                                [
                                    'id' => '3',
                                    'name' => $this->l('ERROR - Errors only (Recommended)'),
                                ],
                                [
                                    'id' => '4',
                                    'name' => $this->l('NONE - Disable logging'),
                                ],
                            ],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Payment Action'),
                        'name' => 'MONEI_PAYMENT_ACTION',
                        'desc' => $this->l('Choose payment flow: Immediate charge (sale) or Pre-authorization (auth). Pre-authorization is supported for: Card, Apple Pay, Google Pay, PayPal. MB WAY and Multibanco cannot be pre-authorized and are removed from your checkout entirely while Pre-authorization is selected.') . $this->getAuthHiddenMethodsWarning(),
                        'options' => [
                            'query' => [
                                [
                                    'id' => 'sale',
                                    'name' => $this->l('Sale (Immediate charge)'),
                                ],
                                [
                                    'id' => 'auth',
                                    'name' => $this->l('Authorization (Pre-authorization)'),
                                ],
                            ],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Show MONEI logo'),
                        'name' => 'MONEI_SHOW_LOGO',
                        'is_bool' => true,
                        'desc' => $this->l('Shows the MONEI logo on the checkout step.'),
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('WebMCP for browser agents'),
                        'name' => 'MONEI_WEBMCP_ENABLED',
                        'is_bool' => true,
                        'desc' => $this->l('Browser agents (WebMCP) can read the checkout, select a MONEI payment method and place the order. The buyer still confirms wallets and saved cards.'),
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                ],
            ],
        ];

        $registration = $this->agentRegistration(...$this->shopScope());
        // An outage must not take away the way to turn sales off.
        if ($registration->isAvailable() || $registration->isEnabled()) {
            $form['form']['input'][] = [
                'type' => 'switch',
                'label' => $this->l('Sell through AI agents'),
                'name' => 'MONEI_AGENT_ENABLED',
                'is_bool' => true,
                'desc' => $this->l('AI agents can quote and order the products of this shop through MONEI. Set per shop.'),
                'values' => [
                    [
                        'id' => 'active_on',
                        'value' => true,
                        'label' => $this->l('Enabled'),
                    ],
                    [
                        'id' => 'active_off',
                        'value' => false,
                        'label' => $this->l('Disabled'),
                    ],
                ],
            ];
        }

        return $form;
    }

    /**
     * Create the form that will be displayed in the configuration of your module.
     */
    protected function renderFormGateways()
    {
        $helper = new HelperForm();

        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = $this->context->language->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0);

        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitMoneiModuleGateways';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');

        $helper->tpl_vars = [
            'fields_value' => $this->getConfigFormGatewaysValues(), /* Add values for your inputs */
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        ];

        return $this->generateFormWithToken($helper, $this->getConfigFormGateways());
    }

    /**
     * Creates the structure of the gateways form
     */
    protected function getConfigFormGateways()
    {
        return [
            'form' => [
                'legend' => [
                    'title' => $this->l('Payment methods'),
                    'icon' => 'icon-money',
                ],
                'input' => [
                    [
                        // Renders nothing unless the transaction type is currently
                        // hiding an enabled payment method. A merchant enabling
                        // MB WAY here would otherwise never learn that
                        // pre-authorization removes it again.
                        'type' => 'html',
                        'name' => 'MONEI_AUTH_HIDDEN_WARNING',
                        'html_content' => $this->getAuthHiddenMethodsWarning(),
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Allow Credit Card'),
                        'name' => 'MONEI_ALLOW_CARD',
                        'is_bool' => true,
                        // 'desc' => $this->l('Allow payments with Credit Card.'),
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Activate Credit Card with Redirect'),
                        'name' => 'MONEI_CARD_WITH_REDIRECT',
                        'is_bool' => true,
                        'hint' => $this->l('It is recommended to enable redirection in cases where card payments do not function correctly.'),
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Allow Bizum'),
                        'name' => 'MONEI_ALLOW_BIZUM',
                        'is_bool' => true,
                        // 'desc' => $this->l('Allow payments with Bizum.'),
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Activate Bizum with Redirect'),
                        'name' => 'MONEI_BIZUM_WITH_REDIRECT',
                        'is_bool' => true,
                        'hint' => $this->l('It is recommended to enable redirection in cases where Bizum payments do not function correctly.'),
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Allow Apple Pay'),
                        'name' => 'MONEI_ALLOW_APPLE',
                        'is_bool' => true,
                        'desc' => $this->l('Allow payments with Apple Pay. Only displayed in Safari browser.'),
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Allow Google Pay'),
                        'name' => 'MONEI_ALLOW_GOOGLE',
                        'is_bool' => true,
                        // 'desc' => $this->l('Allow payments with Google Pay.'),
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Allow PayPal'),
                        'name' => 'MONEI_ALLOW_PAYPAL',
                        'is_bool' => true,
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Activate PayPal with Redirect'),
                        'name' => 'MONEI_PAYPAL_WITH_REDIRECT',
                        'is_bool' => true,
                        'hint' => $this->l('It is recommended to enable redirection in cases where PayPal payments do not function correctly.'),
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Allow Multibanco'),
                        'name' => 'MONEI_ALLOW_MULTIBANCO',
                        'is_bool' => true,
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Allow MBWay'),
                        'name' => 'MONEI_ALLOW_MBWAY',
                        'is_bool' => true,
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                ],
            ],
        ];
    }

    /**
     * Create the form that will be displayed in the configuration of your module.
     */
    protected function renderFormStatus()
    {
        $helper = new HelperForm();

        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = $this->context->language->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0);

        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitMoneiModuleStatus';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');

        $helper->tpl_vars = [
            'fields_value' => $this->getConfigFormStatusValues(), /* Add values for your inputs */
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        ];

        return $this->generateFormWithToken($helper, $this->getConfigFormStatus());
    }

    /**
     * Create the structure of your form.
     */
    protected function getConfigFormStatus()
    {
        $order_statuses = OrderState::getOrderStates($this->context->language->id);

        return [
            'form' => [
                'legend' => [
                    'title' => $this->l('Order States'),
                    'icon' => 'icon-shopping-cart',
                ],
                'input' => [
                    [
                        'type' => 'select',
                        'label' => $this->l('Status for pending payment'),
                        'name' => 'MONEI_STATUS_PENDING',
                        'required' => true,
                        'desc' => $this->l('You must select here the default status for a pending payment.'),
                        'options' => [
                            'query' => $order_statuses,
                            'id' => 'id_order_state',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Status for succeeded payment'),
                        'name' => 'MONEI_STATUS_SUCCEEDED',
                        'required' => true,
                        'desc' => $this->l('You must select here the status for a completed payment.'),
                        'options' => [
                            'query' => $order_statuses,
                            'id' => 'id_order_state',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Status for failed payment'),
                        'name' => 'MONEI_STATUS_FAILED',
                        'required' => true,
                        'desc' => $this->l('You must select here the status for a failed payment.'),
                        'options' => [
                            'query' => $order_statuses,
                            'id' => 'id_order_state',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Status for authorized payment'),
                        'name' => 'MONEI_STATUS_AUTHORIZED',
                        'required' => true,
                        'desc' => $this->l('You must select here the status for an authorized (pre-authorized) payment that is not yet captured.'),
                        'options' => [
                            'query' => $order_statuses,
                            'id' => 'id_order_state',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Capture automatically on'),
                        'name' => 'MONEI_CAPTURE_STATUS[]',
                        'multiple' => true,
                        'desc' => $this->l('Statuses that capture a pre-authorized payment automatically. Leave empty to capture only from the order page. Applies to any change of status, including one made by another module, a scheduled task or the API.'),
                        'options' => [
                            'query' => $order_statuses,
                            'id' => 'id_order_state',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Change Status for Refunds'),
                        'name' => 'MONEI_SWITCH_REFUNDS',
                        'is_bool' => true,
                        'desc' => $this->l('Changes the order state to the ones below once a refund is done.'),
                        'values' => [
                            [
                                'id' => 'active_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'active_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Status for refunded payment'),
                        'name' => 'MONEI_STATUS_REFUNDED',
                        'required' => true,
                        'desc' => $this->l('You must select here the status for a fully refunded payment.'),
                        'options' => [
                            'query' => $order_statuses,
                            'id' => 'id_order_state',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Status for partially refunded'),
                        'name' => 'MONEI_STATUS_PARTIALLY_REFUNDED',
                        'required' => true,
                        'desc' => $this->l('You must select here the status for a partially refunded payment.'),
                        'options' => [
                            'query' => $order_statuses,
                            'id' => 'id_order_state',
                            'name' => 'name',
                        ],
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                ],
            ],
        ];
    }

    /**
     * Values bound to the express checkout form.
     *
     * @return array
     */
    protected function getConfigFormExpressValues()
    {
        return [
            'MONEI_EXPRESS_ENABLED' => Configuration::get('MONEI_EXPRESS_ENABLED', false),
            // Multiple selects post arrays, so the stored comma separated lists
            // are expanded back out for the form to preselect.
            'MONEI_EXPRESS_LOCATIONS[]' => $this->explodeConfigList('MONEI_EXPRESS_LOCATIONS'),
            'MONEI_EXPRESS_METHODS[]' => $this->explodeConfigList('MONEI_EXPRESS_METHODS'),
        ];
    }

    /**
     * Expand a comma separated configuration value into an array.
     *
     * @param string $key Configuration key
     *
     * @return array
     */
    protected function explodeConfigList($key)
    {
        $raw = (string) Configuration::get($key);

        return $raw === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $raw)), 'strlen'));
    }

    protected function renderFormExpress()
    {
        $helper = new HelperForm();

        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = $this->context->language->id;
        $helper->allow_employee_form_lang = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG', 0);

        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitMoneiModuleExpress';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');

        $helper->tpl_vars = [
            'fields_value' => $this->getConfigFormExpressValues(),
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        ];

        return $this->generateFormWithToken($helper, $this->getConfigFormExpress());
    }

    protected function getConfigFormExpress()
    {
        return [
            'form' => [
                'legend' => [
                    'title' => $this->l('Express Checkout'),
                    'icon' => 'icon-bolt',
                ],
                'input' => [
                    [
                        'type' => 'switch',
                        'label' => $this->l('Enable Express Checkout'),
                        'name' => 'MONEI_EXPRESS_ENABLED',
                        'is_bool' => true,
                        'desc' => $this->l('Show Apple Pay, Google Pay and PayPal buttons that let a customer pay without going through the full checkout. Off by default, because it changes your storefront.'),
                        'values' => [
                            [
                                'id' => 'express_on',
                                'value' => true,
                                'label' => $this->l('Enabled'),
                            ],
                            [
                                'id' => 'express_off',
                                'value' => false,
                                'label' => $this->l('Disabled'),
                            ],
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Show on'),
                        'name' => 'MONEI_EXPRESS_LOCATIONS[]',
                        'multiple' => true,
                        'desc' => $this->l('Where the express buttons appear.'),
                        'options' => [
                            'query' => [
                                ['id' => 'product', 'name' => $this->l('Product page')],
                                ['id' => 'cart', 'name' => $this->l('Cart page')],
                            ],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->l('Payment methods'),
                        'name' => 'MONEI_EXPRESS_METHODS[]',
                        'multiple' => true,
                        'desc' => $this->l('A method only appears if it is also enabled under Payment methods and offered by your MONEI account.'),
                        'options' => [
                            'query' => [
                                ['id' => 'applePay', 'name' => 'Apple Pay'],
                                ['id' => 'googlePay', 'name' => 'Google Pay'],
                                ['id' => 'paypal', 'name' => 'PayPal'],
                            ],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                ],
            ],
        ];
    }

    protected function renderFormComponentStyle()
    {
        $helper = new HelperForm();

        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = $this->context->language->id;

        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitMoneiModuleComponentStyle';
        $helper->currentIndex = $this->context->link->getAdminLink('AdminModules', false)
            . '&configure=' . $this->name . '&tab_module=' . $this->tab . '&module_name=' . $this->name;
        $helper->token = Tools::getAdminTokenLite('AdminModules');

        $helper->tpl_vars = [
            'fields_value' => $this->getConfigFormComponentStyleValues(),
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        ];

        return $this->generateFormWithToken($helper, $this->getConfigFormComponentStyle());
    }

    protected function getConfigFormComponentStyle()
    {
        return [
            'form' => [
                'legend' => [
                    'title' => $this->l('Component Style'),
                    'icon' => 'icon-paint-brush',
                ],
                'input' => [
                    [
                        'type' => 'select',
                        'label' => $this->l('Card field layout'),
                        'name' => 'MONEI_CARD_LAYOUT',
                        'desc' => $this->l('Single shows one combined field for card number, expiry date and CVC. Split shows three separate fields.'),
                        'options' => [
                            'query' => [
                                ['id' => 'single', 'name' => $this->l('Single line (default)')],
                                ['id' => 'split', 'name' => $this->l('Split fields')],
                            ],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                    ],
                    [
                        'type' => 'textarea',
                        'label' => $this->l('Card input style'),
                        'name' => 'MONEI_CARD_INPUT_STYLE',
                        'desc' => $this->l('Configure in JSON format the style of the Card Input component. Documentation: ')
                            . '<a href="https://docs.monei.com/docs/monei-js/reference/#cardinput-style-object" target="_blank">MONEI Card Input Style</a>',
                        'cols' => 60,
                        'rows' => 3,
                    ],
                    [
                        'type' => 'textarea',
                        'label' => $this->l('Bizum style'),
                        'name' => 'MONEI_BIZUM_STYLE',
                        'desc' => $this->l('Configure in JSON format the style of the Bizum component. Documentation: ')
                            . '<a href="https://docs.monei.com/docs/monei-js/reference/#bizum-options" target="_blank">MONEI Bizum Style</a>',
                        'cols' => 60,
                        'rows' => 3,
                    ],
                    [
                        'type' => 'textarea',
                        'label' => $this->l('Payment Request style'),
                        'name' => 'MONEI_PAYMENT_REQUEST_STYLE',
                        'desc' => $this->l('Configure in JSON format the style of the Payment Request component. Documentation: ')
                            . '<a href="https://docs.monei.com/docs/monei-js/reference/#paymentrequest-options" target="_blank">MONEI Payment Request Style</a>',
                        'cols' => 60,
                        'rows' => 3,
                    ],
                    [
                        'type' => 'textarea',
                        'label' => $this->l('PayPal style'),
                        'name' => 'MONEI_PAYPAL_STYLE',
                        'desc' => $this->l('Configure in JSON format the style of the PayPal component. Documentation: ')
                            . '<a href="https://docs.monei.com/docs/monei-js/reference/#paypal-options" target="_blank">MONEI PayPal Style</a>',
                        'cols' => 60,
                        'rows' => 3,
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                ],
            ],
        ];
    }

    public function isMoneiAvailable($cart)
    {
        if (!$this->active) {
            return false;
        }
        if (!$this->checkCurrency($cart)) {
            return false;
        }

        try {
            self::getService('service.monei')->getMoneiClient();
        } catch (Exception $e) {
            Monei::logError('MONEI - Exception - monei.php - isMoneiAvailable: ' . $e->getMessage() . ' - ' . $e->getFile());

            return false;
        }

        return true;
    }

    /**
     * Get MONEI client instance
     *
     * @return Monei\MoneiClient
     *
     * @throws MoneiException
     */
    public function getMoneiClient()
    {
        return self::getService('service.monei')->getMoneiClient();
    }

    /**
     * Get all available payment methods
     *
     * @return array
     */
    private function getPaymentMethods()
    {
        if ($this->paymentMethods) {
            return;
        }

        $additionalInformation = '';
        if (Configuration::get('MONEI_SHOW_LOGO')) {
            $this->context->smarty->assign([
                'module_dir' => $this->_path,
            ]);
            $additionalInformation = $this->fetch('module:monei/views/templates/front/additional_info.tpl');
        }

        $paymentOptionService = self::getService('service.payment.option');

        $paymentOptions = $paymentOptionService->getPaymentOptions();
        if (empty($paymentOptions)) {
            return;
        }

        $transactionId = $paymentOptionService->getTransactionId();

        $paymentNames = [
            'bizum' => $this->l('Bizum'),
            'card' => $this->l('Credit Card'),
            'applePay' => $this->l('Apple Pay'),
            'googlePay' => $this->l('Google Pay'),
            'paypal' => $this->l('PayPal'),
            'multibanco' => $this->l('Multibanco'),
            'mbway' => $this->l('MB Way'),
        ];

        foreach ($paymentOptions as $paymentOption) {
            $option = new PrestaShop\PrestaShop\Core\Payment\PaymentOption();
            $option->setModuleName($this->name . '-' . $paymentOption['name']);

            $testModeText = '';
            if (!(bool) Configuration::get('MONEI_PRODUCTION_MODE')) {
                $testModeText = ' (' . $this->l('Test Mode') . ')';
            }

            if (isset($paymentOption['title'])) {
                $option->setCallToActionText(
                    $paymentOption['title'] . $testModeText
                );
            } else {
                $baseTitle = $paymentNames[$paymentOption['name']];
                // Add custom title suffix if available (e.g., supported card brands)
                if (isset($paymentOption['customTitle'])) {
                    $baseTitle .= $paymentOption['customTitle'];
                }
                $option->setCallToActionText(
                    $baseTitle . $testModeText
                );
            }

            if (isset($paymentOption['additionalInformation'])) {
                $option->setAdditionalInformation($paymentOption['additionalInformation']);
            } else {
                if (!empty($additionalInformation)) {
                    $option->setAdditionalInformation($additionalInformation);
                }
            }

            if (isset($paymentOption['logo'])) {
                $option->setLogo($paymentOption['logo']);
            }

            if (isset($paymentOption['form'])) {
                $option->setForm($paymentOption['form']);
            }

            if (isset($paymentOption['action'])) {
                $option->setAction($paymentOption['action']);
            }

            if (isset($paymentOption['action'])) {
                $option->setAction($paymentOption['action']);
            } else {
                $option->setAction(
                    $this->context->link->getModuleLink($this->name, 'redirect', [
                        'method' => $paymentOption['name'],
                        'transaction_id' => $transactionId,
                    ])
                );
            }

            if (isset($paymentOption['binary'])) {
                $option->setBinary($paymentOption['binary']);
            }

            $paymentMethods[] = $option;
        }

        $this->paymentMethods = $paymentMethods;

        return;
    }

    /**
     * Return payment options available for PS 1.7+
     *
     * @param array Hook parameters
     *
     * @return array|null
     */
    public function hookPaymentOptions($params)
    {
        if (!$this->isMoneiAvailable($params['cart'])) {
            return;
        }

        $this->getPaymentMethods();
        if (!$this->paymentMethods) {
            return;
        }

        return $this->paymentMethods;
    }

    /**
     * Capture a pre-authorization when an order reaches a configured state.
     *
     * ⚠️ Registered unconditionally, for every request context. The equivalent
     * WooCommerce hook was wired for admin requests only, so any other path that
     * moves an order — a shipping module, an ERP sync, cron, the webservice API —
     * left the money authorized until it expired, with the order reading as paid
     * and nothing to explain it.
     *
     * ⚠️ This must not write the order state. The manual capture button in the
     * back office does (AdminMoneiCapturePaymentController), which is right for a
     * button but wrong here: from a status hook it would reset the state the
     * merchant just chose back to "Payment accepted", and re-enter this hook.
     *
     * @param array $params Hook parameters
     */
    public function hookActionOrderStatusPostUpdate($params)
    {
        // Re-entrancy guard. Anything this hook triggers that moves an order
        // would otherwise come straight back here.
        if (self::$captureInProgress) {
            return;
        }

        if (empty($params['id_order']) || empty($params['newOrderStatus'])) {
            return;
        }

        $order = new Order((int) $params['id_order']);
        if (!Validate::isLoadedObject($order)) {
            return;
        }

        $shouldCapture = PsMonei\Service\Monei\CaptureTrigger::shouldCapture(
            (string) $order->module,
            $this->name,
            (int) $params['newOrderStatus']->id,
            (string) Configuration::get('MONEI_CAPTURE_STATUS')
        );

        if (!$shouldCapture) {
            return;
        }

        self::$captureInProgress = true;

        try {
            // ⚠️ Read the amount with a plain query rather than through the
            // Doctrine repository. This hook has to work in every context that can
            // move an order — cron, an ERP sync, the webservice API, a CLI script —
            // and several of those bootstrap PrestaShop without the module's
            // service container, where getRepository() is null and this would be a
            // fatal in the middle of a merchant's order flow.
            //
            // One specific row: the authorized, uncaptured one, newest first. An
            // order can carry several payment rows after retries, and an
            // unordered lookup could return a failed or already captured attempt.
            // A row matched by cart with no order yet is the case where the
            // merchant chose the Authorized status itself as a trigger: that
            // transition fires inside validateOrder, before the payment is linked.
            //
            // No LIMIT: getRow appends one itself, and on 1.7 does so
            // unconditionally, which turns an explicit one into a syntax error.
            $row = Db::getInstance()->getRow(
                'SELECT id_payment, amount FROM ' . _DB_PREFIX_ . 'monei2_payment'
                . ' WHERE (id_order = ' . (int) $order->id
                . ' OR (id_order = 0 AND id_cart = ' . (int) $order->id_cart . '))'
                . ' AND status = "AUTHORIZED" AND is_captured = 0'
                . ' ORDER BY date_add DESC, id_payment DESC'
            );

            // Nothing authorized and uncaptured is not a failure: a later trigger
            // status after a successful capture lands here, and must not write a
            // false "capture failed" note on a healthy order.
            if (!$row || (int) $row['amount'] <= 0) {
                return;
            }

            // The authorized amount, not the order total. A merchant may have
            // edited the order since, and capturePayment rejects anything above
            // what was authorized. The row's own id goes with it, so the service
            // captures this row and not whichever one it would find by order.
            self::getService('service.monei')->capturePayment((int) $order->id, (int) $row['amount'], (string) $row['id_payment']);

            self::logDebug('[MONEI] Captured payment for order ' . (int) $order->id . ' on status change');
        } catch (Throwable $e) {
            // Never silent: a capture that did not happen is money that expires.
            self::logError(
                '[MONEI] Automatic capture failed for order ' . (int) $order->id . ': ' . $e->getMessage()
            );

            $this->addOrderCaptureNote($order, $e->getMessage());
        } finally {
            self::$captureInProgress = false;
        }
    }

    /**
     * Record a failed automatic capture against the order.
     *
     * @param Order $order Order to annotate
     * @param string $reason Failure reason
     */
    private function addOrderCaptureNote(Order $order, $reason)
    {
        $this->addOrderNote($order, '[MONEI] Automatic capture failed: ' . $reason);
    }

    /**
     * Append a line to the order's note.
     *
     * Uses the order's own note field. The module CLAUDE.md described a
     * monei2_admin_order_message table, but no such table or entity exists, so
     * there is nothing to write to but the order itself.
     *
     * @param Order $order Order to annotate
     * @param string $line Line to append
     */
    public function addOrderNote(Order $order, $line)
    {
        try {
            $note = trim((string) $order->note);

            $order->note = $note === '' ? $line : $note . "\n" . $line;
            $order->update();
        } catch (Exception $e) {
            self::logError('[MONEI] Could not record a note on the order: ' . $e->getMessage());
        }
    }

    public function hookDisplayPaymentByBinaries($params)
    {
        if (!$this->isMoneiAvailable($params['cart'])) {
            return;
        }

        $paymentMethodsToDisplay = [];

        $this->getPaymentMethods();
        if (!$this->paymentMethods) {
            return;
        }

        foreach ($this->paymentMethods as $paymentOption) {
            if ($paymentOption->isBinary()) {
                $paymentMethodsToDisplay[] = $paymentOption->getModuleName();
            }
        }

        $moneiService = self::getService('service.monei');
        $cartSummaryDetails = $this->context->cart->getSummaryDetails(null, true);

        if ($paymentMethodsToDisplay) {
            // Note: the values payment.js reads are published from
            // hookActionFrontControllerSetMedia, not from here. See the comment
            // there — by the time this content hook runs, the js_def block has
            // already been collected.
            $this->context->smarty->assign([
                'paymentMethodsToDisplay' => $paymentMethodsToDisplay,
                // The current total, in minor units, rendered into the markup.
                // onepagecheckoutps rebuilds this block over AJAX after a carrier,
                // coupon or quantity change and re-inits the components from it,
                // while the moneiAmount global still holds the page-load total.
                // payment.js prefers this attribute when it is present.
                'moneiAmount' => $moneiService->getCartAmount($cartSummaryDetails, $this->context->cart->id_currency),
                'moneiAmountFormatted' => $this->context->getCurrentLocale()->formatPrice(
                    $moneiService->getCartAmount($cartSummaryDetails, $this->context->cart->id_currency, true),
                    $this->context->currency->iso_code
                ),
            ]);

            return $this->fetch('module:monei/views/templates/hook/displayPaymentByBinaries.tpl');
        }
    }

    public function hookDisplayPaymentReturn($params)
    {
        $orderId = (int) $params['order']->id;
        $monei2PaymentEntity = $this->getRepository(Monei2Payment::class)->findOneBy([
            'id_order' => $orderId,
            'status' => PaymentStatus::PENDING,
        ]);
        if (!$monei2PaymentEntity) {
            return;
        }

        $moneiService = self::getService('service.monei');

        try {
            $moneiPayment = $moneiService->getMoneiPayment($monei2PaymentEntity->getId());
        } catch (MoneiException $e) {
            // Already logged. The buyer has an order: its confirmation page must open.
            return;
        }
        if ($moneiPayment
            && $moneiPayment->getPaymentMethod()
            && $moneiPayment->getPaymentMethod()->getMethod() === PaymentPaymentMethod::METHOD_MULTIBANCO
            && $moneiPayment->getStatus() === PaymentStatus::PENDING
        ) {
            return $this->fetch('module:monei/views/templates/hook/displayPaymentReturn.tpl');
        }
    }

    /**
     * Hook to display the refunds, when available
     */
    public function hookDisplayAdminOrder($params)
    {
        $orderId = (int) $params['id_order'];

        // Get ALL payments for this order (including failed and successful retries)
        $monei2PaymentEntities = $this->getRepository(Monei2Payment::class)->findBy(['id_order' => $orderId], ['date_add' => 'DESC']);
        if (empty($monei2PaymentEntities)) {
            return;
        }

        // Use the most recent payment for calculations (first in array when sorted DESC)
        $monei2PaymentEntity = $monei2PaymentEntities[0];

        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order)) {
            return;
        }

        $currency = new Currency($order->id_currency);
        if (!Validate::isLoadedObject($currency)) {
            return;
        }

        $paymentHistoryLogs = [];
        $paymentRefundLogs = [];

        // Get payment method formatter service
        $paymentMethodFormatter = self::getService('helper.payment_method_formatter');

        // Process history for ALL payments (including failed ones)
        foreach ($monei2PaymentEntities as $paymentEntity) {
            $paymentHistory = $paymentEntity->getHistoryList();
            if (!$paymentHistory->isEmpty()) {
                foreach ($paymentHistory as $history) {
                    $paymentHistoryLog = $history->toArrayLegacy();
                    $paymentHistoryLog['responseDecoded'] = $history->getResponseDecoded();
                    $paymentHistoryLog['responseB64'] = base64_encode((string) $history->getResponse());
                    $paymentHistoryLog['payment_id'] = $paymentEntity->getId(); // Add payment ID for reference

                    // Extract payment method details from response
                    $response = $history->getResponseDecoded();
                    if ($response && isset($response['paymentMethod'])) {
                        // Flatten the payment method data structure like Magento does
                        $paymentInfo = $this->flattenPaymentMethodData($response['paymentMethod']);

                        // Add additional fields from the response
                        $paymentInfo['authorizationCode'] = $response['authorizationCode'] ?? null;

                        $paymentHistoryLog['paymentDetails'] = $paymentMethodFormatter->formatAdminPaymentDetails($paymentInfo);
                    }

                    $paymentHistoryLogs[] = $paymentHistoryLog;

                    $paymentRefund = $paymentEntity->getRefundByHistoryId($history->getId());
                    if ($paymentRefund) {
                        $paymentRefundLog = $paymentRefund->toArrayLegacy();
                        $paymentRefundLog['paymentHistory'] = $paymentHistoryLog;
                        $paymentRefundLog['amountFormatted'] = $this->formatPrice($paymentRefundLog['amount_in_decimal'], $currency->iso_code);

                        $employeeEmail = '';
                        if ($paymentRefundLog['id_employee']) {
                            $employee = new Employee($paymentRefundLog['id_employee']);
                            $employeeEmail = $employee->email;
                        }

                        $paymentRefundLog['employeeEmail'] = $employeeEmail;

                        $paymentRefundLogs[] = $paymentRefundLog;
                    }
                }
            }
        }

        // Sort payment history logs by date in descending order (newest first)
        usort($paymentHistoryLogs, function ($a, $b) {
            return strtotime($b['date_add']) - strtotime($a['date_add']);
        });

        // Check if payment is capturable (AUTHORIZED status and not captured)
        $isCapturable = $monei2PaymentEntity->getStatus() === 'AUTHORIZED' && !$monei2PaymentEntity->getIsCaptured();
        $authorizedAmount = $monei2PaymentEntity->getAmount();
        $authorizedAmountFormatted = $this->formatPrice($authorizedAmount / 100, $currency->iso_code);

        // Calculate captured and remaining amounts for partial capture
        $capturedAmount = 0;
        $remainingAmount = $authorizedAmount / 100; // Convert to currency units

        // Check if there have been any partial captures
        if ($monei2PaymentEntity->getIsCaptured() && in_array($monei2PaymentEntity->getStatus(), PaidOrderGuard::SUCCESS_STATUSES, true)) {
            // If payment is marked as captured and succeeded, it's fully captured
            $capturedAmount = $authorizedAmount;
            $remainingAmount = 0;
        }

        $capturedAmountFormatted = $this->formatPrice($capturedAmount / 100, $currency->iso_code);
        $remainingAmountFormatted = $this->formatPrice($remainingAmount, $currency->iso_code);

        // Generate capture controller link
        $captureLinkController = $this->context->link->getAdminLink('AdminMoneiCapturePayment');

        $this->context->smarty->assign([
            'moneiPayment' => $monei2PaymentEntity->toArrayLegacy(),
            'isRefundable' => $monei2PaymentEntity->isRefundable(),
            'isCapturable' => $isCapturable,
            'authorizedAmount' => $authorizedAmount,
            'authorizedAmountFormatted' => $authorizedAmountFormatted,
            'capturedAmount' => $capturedAmount,
            'capturedAmountFormatted' => $capturedAmountFormatted,
            'remainingAmount' => $remainingAmount,
            'remainingAmountFormatted' => $remainingAmountFormatted,
            'captureLinkController' => $captureLinkController,
            'currencySign' => $currency->getSign('right'),
            'currencyCode' => $currency->iso_code,
            'locale' => $this->context->language->locale,
            'remainingAmountToRefund' => $monei2PaymentEntity->getRemainingAmountToRefund(),
            'totalRefundedAmount' => $monei2PaymentEntity->getRefundedAmount(),
            'totalRefundedAmountFormatted' => $this->formatPrice($monei2PaymentEntity->getRefundedAmount(true), $currency->iso_code),
            'paymentHistoryLogs' => $paymentHistoryLogs,
            'paymentRefundLogs' => $paymentRefundLogs,
            'orderId' => $orderId,
            'orderTotalPaid' => $order->getTotalPaid() * 100,
            'currencySymbol' => $currency->getSign('right'),
            'currencyIso' => $currency->iso_code,
        ]);

        return $this->display(__FILE__, 'views/templates/hook/displayAdminOrder.tpl');
    }

    /**
     * Hook to display content on payment return
     */

    /**
     * Is express checkout switched on for this surface?
     *
     * @param string $location product or cart
     *
     * @return bool
     */
    public function isExpressEnabledFor($location)
    {
        return ExpressMethodResolver::isLocationEnabled(
            (string) $location,
            (bool) Configuration::get('MONEI_EXPRESS_ENABLED'),
            (string) Configuration::get('MONEI_EXPRESS_LOCATIONS')
        );
    }

    /**
     * Express payment methods that may render right now.
     *
     * A method has to be wanted for express, enabled as a payment method, and
     * offered by the MONEI account. Express settings widen nothing.
     *
     * @return string[]
     */
    public function getExpressMethods()
    {
        // Memoised per request: registerExpressAssets() and renderExpressContainer()
        // both need it.
        if ($this->expressMethodsCache !== null) {
            return $this->expressMethodsCache;
        }

        $allowed = [];
        $flags = [
            'applePay' => 'MONEI_ALLOW_APPLE',
            'googlePay' => 'MONEI_ALLOW_GOOGLE',
            'paypal' => 'MONEI_ALLOW_PAYPAL',
        ];

        foreach ($flags as $method => $configKey) {
            if (Configuration::get($configKey)) {
                $allowed[] = $method;
            }
        }

        $configured = (string) Configuration::get('MONEI_EXPRESS_METHODS');
        // With no wallet to show, the page must not ask MONEI for the account's methods.
        $wallets = ExpressMethodResolver::resolve($configured, $allowed, ExpressMethodResolver::SUPPORTED_METHODS);
        if (!$wallets) {
            return $this->expressMethodsCache = [];
        }

        try {
            $offered = self::getService('service.monei')->getPaymentMethodsAllowed();
        } catch (Exception $e) {
            Monei::logWarning('[MONEI] Could not read the account payment methods for express: ' . $e->getMessage());

            return [];
        }

        return $this->expressMethodsCache = array_values(array_intersect($wallets, $offered));
    }

    /**
     * Load the SDK and the express client on a non checkout page.
     */
    private function registerExpressAssets()
    {
        $moneiSdkUrl = self::MONEI_JS_URL;

        $this->context->controller->registerJavascript(
            sha1($moneiSdkUrl),
            $moneiSdkUrl,
            [
                'server' => 'remote',
                'priority' => 50,
                'attributes' => 'defer',
            ]
        );

        $this->context->controller->registerJavascript(
            'module-' . $this->name . '-express',
            'modules/' . $this->name . '/views/js/front/express.js',
            [
                // Cache-bust on release so an upgraded merchant never gets stale assets.
                'version' => $this->version,
                'priority' => 95,
                'attributes' => 'defer',
                'position' => 'bottom',
            ]
        );

        $this->context->controller->registerStylesheet(
            'module-' . $this->name . '-express',
            'modules/' . $this->name . '/views/css/front/express.css',
            [
                // Cache-bust on release so an upgraded merchant never gets stale assets.
                'version' => $this->version,
                'priority' => 200,
                'media' => 'all',
            ]
        );

        // Published here rather than from the display hooks: PrestaShop collects
        // the js_def block before content hooks render.
        Media::addJsDef([
            'moneiExpress' => [
                'accountId' => MoneiService::getStoredAccountId(),
                'endpoint' => $this->context->link->getModuleLink('monei', 'express'),
                'token' => Tools::getToken(false),
                'currency' => $this->context->currency->iso_code,
                'methods' => $this->getExpressMethods(),
                'style' => json_decode(Configuration::get('MONEI_PAYMENT_REQUEST_STYLE')),
                'paypalStyle' => json_decode(Configuration::get('MONEI_PAYPAL_STYLE')),
                'paymentAction' => Configuration::get('MONEI_PAYMENT_ACTION', 'sale'),
                'errorGeneric' => $this->l('The payment could not be completed. Please try again.'),
            ],
        ]);
    }

    /**
     * Express buttons on the product page.
     *
     * @param array $params Hook parameters
     *
     * @return string
     */
    public function hookDisplayProductAdditionalInfo($params)
    {
        return $this->renderExpressContainer('product', isset($params['product']) ? $params['product'] : null);
    }

    /**
     * Express buttons on the cart page, beside the checkout button.
     *
     * @return string
     */
    public function hookDisplayExpressCheckout()
    {
        return $this->renderExpressContainer('cart');
    }

    /**
     * Render the express container for a surface, or nothing.
     *
     * @param string $location product or cart
     * @param mixed|null $product Product being viewed, on the product page
     *
     * @return string
     */
    private function renderExpressContainer($location, $product = null)
    {
        if (!$this->isExpressEnabledFor($location)) {
            return '';
        }

        $methods = $this->getExpressMethods();

        if (!$methods) {
            return '';
        }

        // ⚠️ Apple Pay and Google Pay share one slot. Both are served by the SDK's
        // PaymentRequest component, which picks whichever wallet the browser
        // offers and carries no option to constrain it — so a slot per method
        // rendered the same wallet button twice. The result of a payment says
        // which wallet was used; that is what reaches createOrder.
        $slots = [];

        foreach ($methods as $method) {
            $slot = in_array($method, ['applePay', 'googlePay'], true) ? 'paymentRequest' : $method;

            if (!in_array($slot, $slots, true)) {
                $slots[] = $slot;
            }
        }

        if (!$slots) {
            return '';
        }

        $this->context->smarty->assign([
            'moneiExpressLocation' => $location,
            'moneiExpressMethods' => $slots,
            'moneiExpressProductId' => $product ? (int) $product['id_product'] : 0,
        ]);

        return $this->fetch('module:monei/views/templates/hook/expressCheckout.tpl');
    }

    /**
     * Which storefront page is being rendered.
     *
     * ⚠️ `page_name` is not populated yet when actionFrontControllerSetMedia fires
     * on a product or cart page — it is still an empty string, so any check against
     * it silently matches nothing and no asset is ever registered. `php_self` is
     * set earlier, and is what the express surfaces are keyed off. It spells the
     * checkout page "order", which is normalised here so the rest of the module can
     * keep using one vocabulary.
     *
     * @return string product, cart, checkout, or whatever the controller reports
     */
    private function getFrontPageName()
    {
        $controller = $this->context->controller;
        $pageName = (string) $controller->page_name;

        if ($pageName === '' && property_exists($controller, 'php_self')) {
            $pageName = (string) $controller->php_self;
        }

        return $pageName === 'order' ? 'checkout' : $pageName;
    }

    /**
     * Whether browser agents get the MONEI WebMCP tools. A shop that upgraded has
     * no row yet, which reads as on, the default.
     *
     * @return bool
     */
    public function isWebMcpEnabled()
    {
        $value = Configuration::get('MONEI_WEBMCP_ENABLED');

        return $value === false || (bool) $value;
    }

    /**
     * WebMCP on a page that loads the SDK: the opt-out, or the checkout tools.
     *
     * ⚠️ The opt-out is a deferred local file at priority 51: after the SDK (50),
     * before payment.js (90) and express.js (95), so disableWebMCP() runs before any
     * MONEI component renders. "Combine, Compress and Cache" bundles only local
     * files without defer, so it cannot move the opt-out ahead of the SDK.
     *
     * @param string $pageName checkout, product or cart
     */
    private function registerWebMcpAssets($pageName)
    {
        if (!$this->isWebMcpEnabled()) {
            $this->context->controller->registerJavascript(
                'module-' . $this->name . '-webmcp-off',
                'modules/' . $this->name . '/views/js/front/monei-webmcp-off.js',
                [
                    // Cache-bust on release so an upgraded merchant never gets stale assets.
                    'version' => $this->version,
                    'priority' => 51,
                    'attributes' => 'defer',
                    'position' => 'bottom',
                ]
            );

            return;
        }

        if ($pageName !== 'checkout' || !Validate::isLoadedObject($this->context->cart) || !$this->isMoneiAvailable($this->context->cart)) {
            return;
        }

        $this->context->controller->registerJavascript(
            'module-' . $this->name . '-checkout-tools',
            'modules/' . $this->name . '/views/js/front/monei-checkout-tools.js',
            [
                // Cache-bust on release so an upgraded merchant never gets stale assets.
                'version' => $this->version,
                'priority' => 95,
                'attributes' => 'defer',
                'position' => 'bottom',
            ]
        );

        Media::addJsDef([
            'moneiCheckoutTools' => [
                'endpoint' => $this->context->link->getModuleLink($this->name, 'checkouttools'),
            ],
        ]);
    }

    public function hookActionFrontControllerSetMedia()
    {
        if (!property_exists($this->context->controller, 'page_name')) {
            return;
        }

        $pageName = $this->getFrontPageName();

        // Express checkout lives on the product and cart pages too, so the SDK and
        // its client have to load there as well — but only when a merchant has
        // actually switched express on. Nothing is added to those pages otherwise.
        if (in_array($pageName, ['product', 'cart'], true) && $this->isExpressEnabledFor($pageName)) {
            $this->registerExpressAssets();
            $this->registerWebMcpAssets($pageName);

            return;
        }

        // Checkout
        if ($pageName == 'checkout') {
            $moneiSdkUrl = self::MONEI_JS_URL;
            $this->context->controller->registerJavascript(
                sha1($moneiSdkUrl),
                $moneiSdkUrl,
                [
                    'server' => 'remote',
                    'priority' => 50,
                    'attributes' => 'defer',
                ]
            );

            // Must load before front.js, which calls the init functions this file
            // declares. Both are deferred, so they execute in registration order
            // and both finish before DOMContentLoaded fires.
            $this->context->controller->registerJavascript(
                'module-' . $this->name . '-payment',
                'modules/' . $this->name . '/views/js/front/payment.js',
                [
                    // Cache-bust on release so an upgraded merchant never gets stale assets.
                    'version' => $this->version,
                    'priority' => 90,
                    'attributes' => 'defer',
                    'position' => 'bottom',
                ]
            );

            $this->context->controller->registerJavascript(
                'module-' . $this->name . '-front',
                'modules/' . $this->name . '/views/js/front/front.js',
                [
                    // Cache-bust on release so an upgraded merchant never gets stale assets.
                    'version' => $this->version,
                    'priority' => 100,
                    'attributes' => 'defer',
                    'position' => 'bottom',
                ]
            );

            $this->registerWebMcpAssets($pageName);

            $this->context->controller->registerStylesheet(
                'module-' . $this->name . '-checkout-page',
                'modules/' . $this->name . '/views/css/front/checkout_page.css',
                [
                    // Cache-bust on release so an upgraded merchant never gets stale assets.
                    'version' => $this->version,
                    'priority' => 200,
                    'media' => 'all',
                    'position' => 'bottom',
                ]
            );

            // Check if there's a MONEI error message to display
            if (!empty($this->context->cookie->monei_checkout_error)) {
                $moneiCheckoutError = $this->context->cookie->monei_checkout_error;

                // Use PrestaShop's native error display as primary method
                $this->context->controller->errors[] = $moneiCheckoutError;

                // Clear the error from cookie after reading
                unset($this->context->cookie->monei_checkout_error);
                $this->context->cookie->write();
            }

            // ⚠️ Published here, not from hookDisplayPaymentByBinaries, even though
            // that is the hook these values describe. PrestaShop collects the
            // js_def block before content hooks render, so an addJsDef call made
            // while rendering the payment step never reaches the page: the values
            // silently do not exist, payment.js initialises nothing, and the
            // checkout renders its payment options with no working component.
            $moneiJsDef = [
                'moneiAccountId' => MoneiService::getStoredAccountId(),
                'moneiCreatePaymentUrlController' => $this->context->link->getModuleLink('monei', 'createPayment'),
                'moneiToken' => Tools::getToken(false),
                'moneiCurrency' => $this->context->currency->iso_code,
                'moneiPaymentAction' => Configuration::get('MONEI_PAYMENT_ACTION', 'sale'),
                'moneiCardLayout' => Configuration::get('MONEI_CARD_LAYOUT') === 'split' ? 'split' : 'single',
            ];

            if (Validate::isLoadedObject($this->context->cart)) {
                $moneiJsDef['moneiAmount'] = self::getService('service.monei')->getCartAmount(
                    $this->context->cart->getSummaryDetails(null, true),
                    $this->context->cart->id_currency
                );
            }

            Media::addJsDef($moneiJsDef);

            Media::addJsDef([
                'moneiProcessing' => $this->l('Processing payment...'),
                'moneiProcessingPayment' => $this->l('Processing payment...'),
                'moneiCardHolderNameNotValid' => $this->l('Card holder name is not valid'),
                'moneiMsgRetry' => $this->l('Retry'),
                'moneiCardInputStyle' => json_decode(Configuration::get('MONEI_CARD_INPUT_STYLE')),
                'moneiBizumStyle' => json_decode(Configuration::get('MONEI_BIZUM_STYLE')),
                'moneiPaymentRequestStyle' => json_decode(Configuration::get('MONEI_PAYMENT_REQUEST_STYLE')),
                'moneiPayPalStyle' => json_decode(Configuration::get('MONEI_PAYPAL_STYLE')) ?: json_decode('{"height":"48px"}'),
                'moneiErrorTitle' => $this->l('Payment Error'),
                'moneiPaymentCreationFailed' => $this->l('Payment creation failed'),
                'moneiPaymentProcessed' => $this->l('Payment processed'),
                'moneiErrorOccurred' => $this->l('An error occurred'),
                'moneiErrorOccurredWithPayPal' => $this->l('An error occurred with PayPal'),
            ]);
        }

        // Card manager
        if ($pageName == 'module-monei-customerCards') {
            Media::addJsDef([
                'MoneiVars' => [
                    'titleRemoveCard' => $this->l('Remove card'),
                    'textRemoveCard' => $this->l('Are you sure you want to remove this card?'),
                    'cancelRemoveCard' => $this->l('Cancel'),
                    'confirmRemoveCard' => $this->l('Confirm'),
                    'successfullyRemovedCard' => $this->l('Card successfully removed'),
                    'errorRemovingCard' => $this->l('An error occurred while deleting the card.'),
                    'indexUrl' => $this->context->link->getPageLink('index'),
                ],
            ]);

            $this->context->controller->registerJavascript(
                'module-' . $this->name . '-customerCards',
                'modules/' . $this->name . '/views/js/front/customerCards.js',
                [
                    // Cache-bust on release so an upgraded merchant never gets stale assets.
                    'version' => $this->version,
                    'priority' => 300,
                    'attributes' => 'defer',
                    'position' => 'bottom',
                ]
            );
        }
    }

    public function hookDisplayCustomerAccount()
    {
        $customerCards = $this->getRepository(Monei2CustomerCard::class)->findBy(['id_customer' => $this->context->customer->id]);

        $isWarehouseInstalled = Module::isEnabled('iqitelementor');

        if ($customerCards) {
            $this->context->smarty->assign('isWarehouseInstalled', $isWarehouseInstalled);

            return $this->display(__FILE__, 'views/templates/hook/displayCustomerAccount.tpl');
        }
    }

    /**
     * GDPR Compliance Hooks
     */
    public function hookActionDeleteGDPRCustomer($customer)
    {
        $payload = GdprPayload::parse($customer);

        if (isset($payload['id'])) {
            $customerIds = [$payload['id']];
        } elseif (isset($payload['email'])) {
            // psgdpr erasure by email deletes no Customer, so no object hook fires.
            // Guests included: a guest can save a card.
            $rows = Customer::getCustomersByEmail($payload['email']);
            if (!is_array($rows)) {
                return json_encode($this->l('MONEI Official: Unable to delete customer tokenized cards from database'));
            }

            $customerIds = array_map(static function ($row) {
                return (int) $row['id_customer'];
            }, $rows);
        } else {
            return json_encode(true);
        }

        $erased = true;
        foreach ($customerIds as $idCustomer) {
            $erased = $this->eraseCustomerData($idCustomer) && $erased;
        }

        return $erased
            ? json_encode(true)
            : json_encode($this->l('MONEI Official: Unable to delete customer tokenized cards from database'));
    }

    public function hookActionObjectCustomerDeleteAfter($params)
    {
        if (isset($params['object']) && $params['object'] instanceof Customer) {
            $this->eraseCustomerData((int) $params['object']->id);
        }
    }

    public function hookActionObjectCustomerUpdateAfter($params)
    {
        // The PS 8+ back-office delete with "do not allow registration again" sets
        // `deleted` (to true, not 1) and calls update(), so no delete hook fires.
        if (isset($params['object']) && $params['object'] instanceof Customer && $params['object']->deleted) {
            $this->eraseCustomerData((int) $params['object']->id);
        }
    }

    /**
     * Deletes the customer at MONEI and their saved cards here.
     *
     * Two separate steps, each through Db: these hooks also fire from cron,
     * webservice and CLI contexts, where the Doctrine repositories are unavailable,
     * and a failure of one step must not skip the other.
     */
    private function eraseCustomerData(int $idCustomer): bool
    {
        if ($idCustomer <= 0) {
            return true;
        }

        $erased = true;

        try {
            $erased = $this->buildCustomerService()->deleteCustomer($idCustomer);
        } catch (Throwable $e) {
            self::logError('[MONEI Customers] Deleting customer ' . $idCustomer . ' at MONEI failed: ' . $e->getMessage());
            $erased = false;
        }

        try {
            if (!Db::getInstance()->delete('monei2_customer_card', 'id_customer = ' . $idCustomer)) {
                self::logError('[MONEI] Deleting the saved cards of customer ' . $idCustomer . ' failed');
                $erased = false;
            }
        } catch (Throwable $e) {
            self::logError('[MONEI] Deleting the saved cards of customer ' . $idCustomer . ' failed: ' . $e->getMessage());
            $erased = false;
        }

        return $erased;
    }

    /**
     * Builds the Customers API service without Doctrine or the service container,
     * so the customer delete hooks work in every context.
     */
    public function buildCustomerService(): CustomerService
    {
        $readAccount = static function (int $idShop, bool $live): array {
            $idShopGroup = (int) Shop::getGroupFromShop($idShop);

            return [
                'accountId' => (string) Configuration::get($live ? 'MONEI_ACCOUNT_ID' : 'MONEI_TEST_ACCOUNT_ID', null, $idShopGroup, $idShop),
                'apiKey' => (string) Configuration::get($live ? 'MONEI_API_KEY' : 'MONEI_TEST_API_KEY', null, $idShopGroup, $idShop),
                'mode' => $live ? 'live' : 'test',
            ];
        };

        $accountForShop = static function (int $idShop) use ($readAccount): array {
            $live = (bool) Configuration::get('MONEI_PRODUCTION_MODE', null, (int) Shop::getGroupFromShop($idShop), $idShop);

            return $readAccount($idShop, $live);
        };

        // ⚠️ Not Shop::getShops(): its cache only holds the shops the context
        // employee may see, and a restricted employee deleting a shared customer
        // would then leave the other shops' MONEI customers in place.
        $configuredAccounts = static function () use ($readAccount): array {
            $shops = Db::getInstance()->executeS('SELECT `id_shop`, `active` FROM `' . _DB_PREFIX_ . 'shop`', true, false);
            if (!is_array($shops)) {
                throw new RuntimeException('Reading the shop list failed');
            }

            $settings = [];
            foreach ($shops as $shop) {
                foreach ([false, true] as $live) {
                    $settings[] = $readAccount((int) $shop['id_shop'], $live) + ['active' => (bool) $shop['active']];
                }
            }

            return CustomerService::mergeAccounts($settings);
        };

        $customersApi = static function (
            #[SensitiveParameter]
            string $apiKey
        ) {
            return MoneiClientFactory::create($apiKey, MoneiService::getUserAgent())->customers;
        };

        $log = static function (string $message, int $severity) {
            Monei::log($message, $severity);
        };

        return new CustomerService(new CustomerMappingStore(), $accountForShop, $configuredAccounts, $customersApi, $log);
    }

    public function hookActionExportGDPRData($customer)
    {
        if (!empty($customer['id'])) {
            try {
                $customerCards = $this->getRepository(Monei2CustomerCard::class)->findBy(['id_customer' => (int) $customer['id']]);
                if ($customerCards) {
                    $customerCardsArray = [];
                    foreach ($customerCards as $customerCard) {
                        $customerCardsArray[] = $customerCard->toArrayLegacy();
                    }

                    return json_encode($customerCardsArray);
                }
            } catch (Exception $e) {
                return json_encode($this->l('MONEI Official: Unable to export customer tokenized cards from database'));
            }
        }
    }

    public function hookActionCustomerLogoutAfter()
    {
        unset($this->context->cookie->monei_error);
    }

    public function hookModuleRoutes()
    {
        return [
            'module-monei-applepay' => [
                'controller' => 'applepay',
                'rule' => '.well-known/apple-developer-merchantid-domain-association',
                'keywords' => [],
                'params' => [
                    'fc' => 'module',
                    'module' => 'monei',
                    'controller' => 'applepay',
                ],
            ],
        ];
    }

    public function hookDisplayBackOfficeHeader()
    {
        // The legacy layout prints the controller's informations after this hook runs.
        // getContent shows the invitation on the module page itself.
        if ($this->context->controller instanceof AdminController
            && Tools::getValue('configure') !== $this->name
            && $this->shouldInviteToConnect()) {
            if (Tools::getValue('monei_hide_connect_notice')) {
                $this->context->cookie->monei_hide_connect_notice = 1;
            } else {
                $uri = (string) $_SERVER['REQUEST_URI'];
                $this->context->controller->informations[] = $this->connectNoticeText($uri . (strpos($uri, '?') === false ? '?' : '&') . 'monei_hide_connect_notice=1');
            }
        }

        $this->context->controller->addCSS($this->_path . 'views/css/admin/admin.css');
        $this->context->controller->addJS($this->_path . 'views/js/admin/admin.js');

        // PrestaShop has no cron: a failed AgentShop registration is retried on any
        // back-office page an employee who can configure the module opens.
        $isAjax = Tools::getValue('ajax') || Tools::strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        if (!$isAjax && $this->canConfigure()) {
            $this->retryAgentRegistration();
        }

        // Only for Orders controller, we dont need to load JS/CSS everywhere
        if ($this->context->controller->controller_name !== 'AdminOrders') {
            return;
        }

        // Get refund reasons from MONEI SDK with translations
        $refundReasons = [];
        if (class_exists('\Monei\Model\PaymentRefundReason')) {
            $allowableValues = Monei\Model\PaymentRefundReason::getAllowableEnumValues();
            foreach ($allowableValues as $value) {
                // Translate each refund reason
                switch ($value) {
                    case 'requested_by_customer':
                        $label = $this->l('Requested by customer');

                        break;
                    case 'duplicated':
                        $label = $this->l('Duplicated');

                        break;
                    case 'fraudulent':
                        $label = $this->l('Fraudulent');

                        break;
                    default:
                        // Fallback: convert snake_case to human-readable format
                        $label = ucwords(str_replace('_', ' ', $value));

                        break;
                }
                $refundReasons[] = [
                    'value' => $value,
                    'label' => $label,
                ];
            }
        }

        Media::addJsDef([
            'MoneiVars' => [
                'adminMoneiControllerUrl' => $this->context->link->getAdminLink('AdminMonei'),
                'refundReasons' => $refundReasons,
                'refundReasonLabel' => $this->l('MONEI refund reason'),
            ],
        ]);

        // Add fancybox for popup functionality
        $this->context->controller->addCSS('/js/jquery/plugins/fancybox/jquery.fancybox.css');
        $this->context->controller->addJS('/js/jquery/plugins/fancybox/jquery.fancybox.js');

        // Add JSON viewer for displaying payment details
        $this->context->controller->addCSS($this->_path . 'views/css/jquery.json-viewer.css');
        $this->context->controller->addJS($this->_path . 'views/js/jquery.json-viewer.js');

        // Add admin JavaScript
        $this->context->controller->addJS($this->_path . 'views/js/admin/admin.js');
    }

    /**
     * Process refund when a credit slip is created
     *
     * @param array $params
     *
     * @return void
     */
    public function hookActionOrderSlipAdd($params)
    {
        try {
            $order = $params['order'];
            $productList = $params['productList'];
            $qtyList = $params['qtyList'];

            // Get MONEI payment from repository
            $moneiPayment = $this->getRepository(Monei2Payment::class)->findOneBy(['id_order' => $order->id]);
            if (!$moneiPayment) { // Not a MONEI order, skip
                return;
            }
            $paymentId = $moneiPayment->getId();

            // Get the order slip that was just created
            $orderSlips = OrderSlip::getOrdersSlip($order->id_customer, $order->id);
            $currentSlip = end($orderSlips); // Get the most recent one

            if (!$currentSlip) {
                return;
            }

            // Calculate refund amount from the order slip
            // Start with product refund amount
            $totalRefundAmount = $currentSlip['amount'];

            // Check for shipping refund in various POST parameters PrestaShop might send
            $shippingRefundAmount = 0;

            // Check if shipping refund is included in the order slip
            if (isset($currentSlip['shipping_cost_amount']) && $currentSlip['shipping_cost_amount'] > 0) {
                $shippingRefundAmount = $currentSlip['shipping_cost_amount'];
            }

            // Also check POST parameters for partial shipping refund (PrestaShop 8 compatibility)
            // These take precedence over order slip values if present
            if (Tools::getValue('partialRefundShippingCost') !== false) {
                $shippingRefundAmount = (float) Tools::getValue('partialRefundShippingCost');
            } elseif (Tools::getValue('cancel_product') && is_array(Tools::getValue('cancel_product'))) {
                $cancelProduct = Tools::getValue('cancel_product');

                if (isset($cancelProduct['shipping_amount'])) {
                    $shippingRefundAmount = (float) $cancelProduct['shipping_amount'];
                } elseif (isset($cancelProduct['shipping']) && $cancelProduct['shipping'] == 1) {
                    // Full shipping refund requested - get original shipping cost from order
                    $shippingRefundAmount = $order->total_shipping_tax_incl;
                }
            }

            // Add shipping refund to total if present
            if ($shippingRefundAmount > 0) {
                $totalRefundAmount += $shippingRefundAmount;
            }

            $refundAmount = (int) round($totalRefundAmount * 100); // Convert to cents

            // Get currency ISO code for logging
            $currency = new Currency((int) $order->id_currency);
            $currencyCode = $currency->iso_code;
            // Get refund reason from POST data or default to requested_by_customer
            $refundReason = Tools::getValue('monei_refund_reason', 'requested_by_customer');

            // Process the refund through MONEI
            $moneiService = self::getService('service.monei');
            $employeeId = $this->context->employee ? $this->context->employee->id : 0;

            $moneiService->createRefund((int) $order->id, $refundAmount, $employeeId, $refundReason);

            // Update order status if needed
            $orderService = self::getService('service.order');
            $orderService->updateOrderStateAfterRefund((int) $order->id);
        } catch (Exception $e) {
            // Log the error
            Monei::logError('MONEI - Failed to process refund on credit slip creation: ' . $e->getMessage());

            // Re-throw the exception to prevent credit slip creation
            // Include the actual error message for debugging
            throw new PrestaShopException(
                $this->l('Refund failed in MONEI payment gateway. Please try again or contact support.')
                . ' (' . $e->getMessage() . ')'
            );
        }
    }

    /**
     * Checks if the currency is one of the granted ones
     *
     * @param mixed $cart
     *
     * @return bool
     *
     * @throws PrestaShopException
     * @throws PrestaShopDatabaseException
     */
    public function checkCurrency($cart)
    {
        $currency_order = new Currency($cart->id_currency);
        $currencies_module = $this->getCurrency();
        if (is_array($currencies_module)) {
            foreach ($currencies_module as $currency_module) {
                if ($currency_order->id == $currency_module['id_currency']) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Formats number to Currency (price)
     *
     * @param mixed $price
     *
     * @return mixed
     *
     * @throws LocalizationException
     */
    private function formatPrice($price, $currencyIso)
    {
        $locale = Tools::getContextLocale($this->context);

        return $locale->formatPrice($price, $currencyIso);
    }

    /**
     * Validates JSON configuration for component styles
     *
     * @param array $form_values
     *
     * @return bool|string Returns true if valid, error message string if invalid
     */
    private function validateComponentStyleJson($form_values)
    {
        $styleConfigs = [
            'MONEI_CARD_INPUT_STYLE' => 'Card Input',
            'MONEI_BIZUM_STYLE' => 'Bizum',
            'MONEI_PAYMENT_REQUEST_STYLE' => 'Payment Request',
            'MONEI_PAYPAL_STYLE' => 'PayPal',
        ];

        foreach ($form_values as $key => $defaultValue) {
            $value = Tools::getValue($key);

            // Skip if field is not a style configuration
            if (!isset($styleConfigs[$key])) {
                continue;
            }

            $styleName = $styleConfigs[$key];

            // Allow empty values (they will use defaults)
            if (empty(trim($value))) {
                continue;
            }

            // Validate JSON syntax only
            json_decode($value);
            $jsonError = json_last_error();

            if ($jsonError !== JSON_ERROR_NONE) {
                $errorMessage = $this->getJsonErrorMessage($jsonError);

                return $this->displayError(
                    sprintf(
                        $this->l('%s style configuration contains invalid JSON: %s'),
                        $styleName,
                        $errorMessage
                    )
                );
            }
        }

        return true;
    }

    /**
     * Get human-readable JSON error message
     *
     * @param int $errorCode
     *
     * @return string
     */
    private function getJsonErrorMessage($errorCode)
    {
        switch ($errorCode) {
            case JSON_ERROR_NONE:
                return $this->l('No errors');
            case JSON_ERROR_DEPTH:
                return $this->l('Maximum stack depth exceeded');
            case JSON_ERROR_STATE_MISMATCH:
                return $this->l('Underflow or mode mismatch');
            case JSON_ERROR_CTRL_CHAR:
                return $this->l('Unexpected control character found');
            case JSON_ERROR_SYNTAX:
                return $this->l('Syntax error, malformed JSON');
            case JSON_ERROR_UTF8:
                return $this->l('Malformed UTF-8 characters');
            default:
                return $this->l('Unknown JSON error');
        }
    }

    /**
     * Copy Apple Pay domain verification file to .well-known directory
     *
     * @return bool
     */
    public function copyApplePayDomainVerificationFile()
    {
        $sourceFile = _PS_MODULE_DIR_ . $this->name . '/files/apple-developer-merchantid-domain-association';

        // Check for Bitnami Let's Encrypt installation first
        $letsEncryptDir = $this->getBitnamiLetsEncryptPath();
        if (is_dir($letsEncryptDir) && is_writable($letsEncryptDir)) {
            $destFile = $letsEncryptDir . '/apple-developer-merchantid-domain-association';
            if (file_exists($sourceFile)) {
                return @copy($sourceFile, $destFile);
            }
        }

        // Fallback to standard .well-known directory
        $wellKnownDir = _PS_ROOT_DIR_ . '/.well-known';
        $destFile = $wellKnownDir . '/apple-developer-merchantid-domain-association';

        // Create .well-known directory if it doesn't exist
        if (!is_dir($wellKnownDir)) {
            if (!@mkdir($wellKnownDir, 0755, true)) {
                return false;
            }
        }

        // Copy the file
        if (file_exists($sourceFile)) {
            return @copy($sourceFile, $destFile);
        }

        return false;
    }

    /**
     * Remove Apple Pay domain verification file
     *
     * @return bool
     */
    private function removeApplePayDomainVerificationFile()
    {
        $removed = true;

        // Remove from Bitnami Let's Encrypt directory if it exists
        $letsEncryptFile = $this->getBitnamiLetsEncryptPath() . '/apple-developer-merchantid-domain-association';
        if (file_exists($letsEncryptFile)) {
            $removed = @unlink($letsEncryptFile) & $removed;
        }

        // Remove from standard .well-known directory
        $file = _PS_ROOT_DIR_ . '/.well-known/apple-developer-merchantid-domain-association';
        if (file_exists($file)) {
            $removed = @unlink($file) & $removed;
        }

        return $removed;
    }

    /**
     * Check Apple Pay domain verification status and return notification HTML
     *
     * @return string|null
     */
    private function checkApplePayDomainVerification()
    {
        // Only check if Apple Pay is enabled
        if (!Configuration::get('MONEI_ALLOW_APPLE')) {
            return null;
        }

        // ⚠️ The SSL domain, as registration uses. PS_SHOP_DOMAIN is the non-SSL
        // one and goes stale when a merchant moves the shop and updates only the
        // SSL domain, so the check probed the old host.
        $domain = Tools::getShopDomainSsl();
        $url = 'https://' . $domain . '/.well-known/apple-developer-merchantid-domain-association';

        // Check if file is accessible
        $context = stream_context_create([
            'http' => [
                'timeout' => 5,
                'follow_location' => 1,
            ],
            'ssl' => [
                // Disable SSL verification for domain verification check only
                // This is safe as we're checking our own domain's file accessibility
                'verify_peer' => false,
                'verify_peer_name' => false,
            ],
        ]);

        $headers = @get_headers($url, true, $context);
        $httpCode = 0;

        if ($headers && isset($headers[0])) {
            preg_match('/HTTP\/\d\.\d\s+(\d+)/', $headers[0], $matches);
            $httpCode = isset($matches[1]) ? (int) $matches[1] : 0;
        }

        if ($httpCode !== 200) {
            // Try to copy the file again
            $this->copyApplePayDomainVerificationFile();

            // Get diagnostic info
            $diagnosticInfo = $this->getApplePayDiagnosticInfo();

            // File is not accessible, show warning
            return $this->displayWarning(
                $this->l('Apple Pay domain verification file is not accessible.') . ' '
                . '<span style="color:#666;">(' . $this->l('HTTP Status:') . ' ' . ($httpCode ?: $this->l('No response')) . ')</span><br><br>'
                . '<strong>' . $this->l('To enable Apple Pay on your website, you need to:') . '</strong><br>'
                . '1. ' . $this->l('Make sure the file is accessible at:') . ' <a href="' . $url . '" target="_blank">' . $url . '</a><br>'
                . '2. ' . $this->l('If automatic setup failed, please follow these manual steps:') . '<br>'
                . '&nbsp;&nbsp;&nbsp;&nbsp;• ' . $this->l('Download the verification file from:') . ' <a href="https://assets.monei.com/apple-pay/apple-developer-merchantid-domain-association/" target="_blank">' . $this->l('MONEI Apple Pay Assets') . '</a><br>'
                . '&nbsp;&nbsp;&nbsp;&nbsp;• ' . $this->l('Upload it to your server at: /.well-known/apple-developer-merchantid-domain-association') . '<br>'
                . '&nbsp;&nbsp;&nbsp;&nbsp;• ' . $this->l('Ensure the file is accessible via HTTPS with a valid SSL certificate') . '<br><br>'
                . '<strong>' . $this->l('Common issues:') . '</strong><br>'
                . '• ' . $this->l('Let\'s Encrypt or other services may be using the .well-known directory') . '<br>'
                . '• ' . $this->l('File permissions may prevent access (should be 644)') . '<br>'
                . '• ' . $this->l('Web server configuration may block access to .well-known directory') . '<br><br>'
                . $this->l('For more information, visit:') . ' <a href="https://docs.monei.com/apis/rest/apple-pay-domain-register/" target="_blank">' . $this->l('MONEI Documentation') . '</a>'
                . $this->getServerSpecificInstructions()
                . $diagnosticInfo . '<br><br>'
                . '<a href="' . $this->context->link->getAdminLink('AdminModules') . '&configure=' . $this->name . '" class="btn btn-default">'
                . '<i class="icon-refresh"></i> ' . $this->l('Refresh to check again') . '</a>'
            );
        }

        // File is accessible, check if it was previously verified
        $wasVerified = Configuration::get('MONEI_APPLE_PAY_VERIFIED');

        // Save verification status
        Configuration::updateValue('MONEI_APPLE_PAY_VERIFIED', true);
        Configuration::updateValue('MONEI_APPLE_PAY_VERIFIED_DATE', date('Y-m-d H:i:s'));

        // Show success message only if it was previously not verified
        if (!$wasVerified) {
            return $this->displayConfirmation($this->l('Apple Pay domain verified successfully.'));
        }

        return null;
    }

    /**
     * Get server-specific instructions for Apple Pay domain verification
     *
     * @return string
     */
    private function getServerSpecificInstructions()
    {
        $instructions = '<br><br><strong>' . $this->l('Server-specific instructions:') . '</strong><br>';

        // Check for Nginx
        if (stripos($_SERVER['SERVER_SOFTWARE'] ?? '', 'nginx') !== false) {
            $instructions .= $this->l('For Nginx, add this to your server configuration:') . '<br>'
                . '<pre style="background:#f5f5f5;padding:10px;margin:5px 0;">'
                . 'location ^~ /.well-known/apple-developer-merchantid-domain-association {' . "\n"
                . '    alias ' . _PS_MODULE_DIR_ . $this->name . '/files/apple-developer-merchantid-domain-association;' . "\n"
                . '    default_type text/plain;' . "\n"
                . '}'
                . '</pre>';
        }

        // Check for Apache
        elseif (function_exists('apache_get_version') || stripos($_SERVER['SERVER_SOFTWARE'] ?? '', 'apache') !== false) {
            $instructions .= $this->l('For Apache, ensure your .htaccess allows access to .well-known:') . '<br>'
                . '<pre style="background:#f5f5f5;padding:10px;margin:5px 0;">'
                . 'RewriteRule ^\.well-known/apple-developer-merchantid-domain-association$ - [L]'
                . '</pre>';
        }

        // Check for Bitnami
        if (is_dir('/opt/bitnami')) {
            $instructions .= '<br>' . $this->l('Bitnami detected: The file should be placed in:') . '<br>'
                . '<code>/opt/bitnami/apps/letsencrypt/.well-known/</code><br>'
                . $this->l('This is because Let\'s Encrypt redirects .well-known requests.');
        }

        return $instructions;
    }

    /**
     * Get diagnostic information for Apple Pay verification issues
     *
     * @return string
     */
    private function getApplePayDiagnosticInfo()
    {
        $info = '<br><br><details style="margin-top:10px;">'
                . '<summary style="cursor:pointer;font-weight:bold;">' . $this->l('Show diagnostic information') . '</summary>'
                . '<div style="background:#f5f5f5;padding:10px;margin-top:5px;font-family:monospace;font-size:12px;">';

        // Check file locations
        $locations = [
            $this->l('Module directory') => _PS_MODULE_DIR_ . $this->name . '/files/apple-developer-merchantid-domain-association',
            $this->l('PrestaShop .well-known') => _PS_ROOT_DIR_ . '/.well-known/apple-developer-merchantid-domain-association',
            $this->l('Let\'s Encrypt .well-known') => $this->getBitnamiLetsEncryptPath() . '/apple-developer-merchantid-domain-association',
        ];

        $info .= '<strong>' . $this->l('File locations checked:') . '</strong><br>';
        foreach ($locations as $name => $path) {
            $exists = file_exists($path);
            $readable = $exists ? is_readable($path) : false;
            $info .= $name . ': ' . ($exists ? '✓ ' . $this->l('exists') : '✗ ' . $this->l('not found'));
            if ($exists) {
                $info .= ' (' . ($readable ? $this->l('readable') : $this->l('not readable')) . ', ';
                $info .= $this->l('perms:') . ' ' . substr(sprintf('%o', fileperms($path)), -4) . ')';
            }
            $info .= '<br>';
        }

        // Server info
        $info .= '<br><strong>' . $this->l('Server information:') . '</strong><br>';
        $info .= $this->l('Server software:') . ' ' . ($_SERVER['SERVER_SOFTWARE'] ?? $this->l('Unknown')) . '<br>';
        $info .= $this->l('Document root:') . ' ' . $_SERVER['DOCUMENT_ROOT'] . '<br>';
        $info .= $this->l('PrestaShop root:') . ' ' . _PS_ROOT_DIR_ . '<br>';
        $info .= $this->l('SSL enabled:') . ' ' . (Configuration::get('PS_SSL_ENABLED') ? $this->l('Yes') : $this->l('No')) . '<br>';
        $info .= $this->l('Shop domain:') . ' ' . Configuration::get('PS_SHOP_DOMAIN') . '<br>';
        $info .= $this->l('Shop SSL domain:') . ' ' . Tools::getShopDomainSsl() . '<br>';

        $info .= '</div></details>';

        return $info;
    }

    /**
     * Get Bitnami Let's Encrypt directory path
     *
     * @return string
     */
    private function getBitnamiLetsEncryptPath()
    {
        return '/opt/bitnami/apps/letsencrypt/.well-known';
    }

    /**
     * Flatten payment method data structure from MONEI API response
     * This follows the same approach as Magento to extract nested payment details
     *
     * @param array $paymentMethodData Nested payment method data from API
     *
     * @return array Flattened payment method data
     */
    private function flattenPaymentMethodData($paymentMethodData)
    {
        $result = [];

        foreach ($paymentMethodData as $key => $value) {
            if (!is_array($value)) {
                $result[$key] = $value;

                continue;
            }

            // Flatten nested arrays (like 'card', 'paypal', 'bizum', etc.)
            foreach ($value as $nestedKey => $nestedValue) {
                $result[$nestedKey] = $nestedValue;
            }
        }

        return $result;
    }

    /**
     * Hook to add capture payment button to order actions
     *
     * @param array $params Hook parameters containing order information
     */
    public function hookActionGetAdminOrderButtons(array $params)
    {
        if (!isset($params['id_order']) || !isset($params['actions_bar_buttons_collection'])) {
            return;
        }

        $orderId = (int) $params['id_order'];
        $bar = $params['actions_bar_buttons_collection'];

        // Check if this order has a MONEI payment
        $monei2PaymentEntity = $this->getRepository(Monei2Payment::class)->findOneBy(['id_order' => $orderId]);
        if (!$monei2PaymentEntity) {
            return;
        }

        // Check if payment is authorized and not yet captured
        if ($monei2PaymentEntity->getStatus() !== 'AUTHORIZED' || $monei2PaymentEntity->getIsCaptured()) {
            return;
        }

        // Get order currency for amount formatting
        $order = new Order($orderId);
        if (!Validate::isLoadedObject($order)) {
            return;
        }

        // Create a link to the MONEI payment section
        $bar->add(
            new PrestaShop\PrestaShop\Core\Action\ActionsBarButton(
                'btn-primary',
                [
                    'href' => '#monei-capture-payment-btn',
                    'onclick' => 'document.getElementById(\'monei-capture-payment-btn\').click(); return false;',
                    'title' => $this->l('Capture the authorized payment'),
                ],
                $this->l('Capture Payment')
            )
        );
    }

    /**
     * Check if actionGenerateDocumentReference hook is supported
     *
     * PrestaShop 8.1+ supports the actionGenerateDocumentReference hook,
     * while 8.0.x requires an override to customize order references.
     *
     * @return bool True if hook is supported, false if override is needed
     */
    private function isReferenceHookSupported()
    {
        return version_compare(_PS_VERSION_, '8.1.0', '>=');
    }

    /**
     * Hook to generate custom order reference (PrestaShop 8.1+)
     *
     * This hook is called by PrestaShop 8.1+ to allow modules to provide
     * a custom order reference. For PrestaShop 8.0.x, the override is used instead.
     *
     * @param array $params Hook parameters containing document type
     *
     * @return string|null Custom order reference or null to use default
     */
    public function hookActionGenerateDocumentReference($params)
    {
        // Only handle order references
        if (!isset($params['type']) || $params['type'] !== 'order') {
            return null;
        }

        // Check if a MONEI reference has been stored in context
        $context = Context::getContext();
        if (isset($context->monei_order_reference) && $context->monei_order_reference) {
            $reference = $context->monei_order_reference;
            // Clear it after use to prevent reuse
            $context->monei_order_reference = null;

            return $reference;
        }

        // Return null to use PrestaShop's default reference generation
        return null;
    }
}
