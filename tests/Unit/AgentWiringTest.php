<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The PrestaShop wiring of the AgentShop registration (AgentRegistration).
 *
 * AgentRegistrationTest covers the rules. These source tests catch wiring that
 * skips them; settings-agent.spec.js covers the same paths on a running shop.
 * Every test names the bug it catches.
 */
class AgentWiringTest extends TestCase
{
    use SourceCode;

    private const ROOT = __DIR__ . '/../..';
    private const MODULE = 'monei.php';

    /**
     * Comment- and whitespace-free source of a file.
     */
    private function code(string $file): string
    {
        return (string) preg_replace('/\s+/', '', $this->codeWithoutComments(self::ROOT . '/' . $file));
    }

    /**
     * Body of a method of monei.php, up to the next method.
     */
    private function method(string $name): string
    {
        $code = $this->code(self::MODULE);
        $start = strpos($code, 'function' . $name . '(');
        $this->assertNotFalse($start, "$name not found");
        $end = preg_match('/(public|private|protected)(static)?function/', $code, $match, PREG_OFFSET_CAPTURE, $start + 1) ? $match[0][1] : strlen($code);

        return substr($code, $start, $end - $start);
    }

    private function assertBefore(string $first, string $then, string $haystack, string $message): void
    {
        $firstAt = strpos($haystack, $first);
        $thenAt = strpos($haystack, $then);
        $this->assertNotFalse($firstAt, "$message: $first not found");
        $this->assertNotFalse($thenAt, "$message: $then not found");
        $this->assertLessThan($thenAt, $firstAt, $message);
    }

    /**
     * Bug: a reconnect of a shop with Apple Pay off keeps the AgentShop on the old
     * key, so MONEI signs agent calls with a secret the shop no longer has.
     */
    public function testAConnectRegistersBeforeTheApplePayReturn(): void
    {
        $switch = $this->method('afterConnectSwitch');

        $this->assertStringContainsString('$registration=$this->agentRegistration($scope[\'idShopGroup\'],$scope[\'idShop\']);', $switch);
        $this->assertBefore('$registration->afterSwitch($mode);', 'Configuration::get(\'MONEI_ALLOW_APPLE\'', $switch, 'register before the Apple Pay return');
        $this->assertBefore('$registration->modeChanged($registration->mode());', 'Configuration::get(\'MONEI_ALLOW_APPLE\'', $switch, 'mode written by the swap');
    }

    /**
     * Bug: Disconnect blanks the keys first, so the AgentShop stays advertised and
     * nothing can disable it any more.
     */
    public function testDisconnectDeregistersBeforeTheKeysGo(): void
    {
        $content = $this->method('getContent');
        $start = strpos($content, "}elseif(Tools::isSubmit('submitMoneiDisconnect')");
        $this->assertNotFalse($start);
        $branch = substr($content, $start, strpos($content, '}elseif(Tools::isSubmit(', $start + 1) - $start);

        $this->assertBefore('->deregisterAll();', '->disconnect(', $branch, 'deregister with the keys still stored');
    }

    /**
     * Bug: the registration retry runs only on the Orders page or on every AJAX call,
     * a lock timeout breaks every back-office page, a page waits for another
     * request's registration lock, or an employee without module access triggers
     * MONEI calls.
     */
    public function testTheBackOfficeRetryRunsBeforeTheOrdersReturnAfterTheAjaxCheck(): void
    {
        $hook = $this->method('hookDisplayBackOfficeHeader');

        $this->assertStringContainsString('if(!$isAjax&&$this->canConfigure()){$this->retryAgentRegistration();}', $hook);
        $this->assertBefore('$isAjax=', '$this->retryAgentRegistration();', $hook, 'AJAX check first');
        $this->assertBefore('$this->retryAgentRegistration();', '!==\'AdminOrders\'', $hook, 'retry on every page');
        $this->assertMatchesRegularExpression(
            '/try\{if\(\$this->agentRegistration\(\$scope\[0\],\$scope\[1\],0\)->retry\(\)\)\{return;\}\}catch\(Throwable\$e\)\{/',
            $this->method('retryAgentRegistration')
        );
    }

    /**
     * Bug: the generic save loop writes the toggle, so it turns on without a
     * registration, or a form without the field turns it off.
     */
    public function testTheToggleIsSavedOnlyThroughTheRegistration(): void
    {
        $this->assertStringNotContainsString('MONEI_AGENT', $this->method('getConfigFormValues'));
        $this->assertSame(1, substr_count($this->code(self::MODULE), '->saveToggle('));
        $this->assertBefore(
            'if(!Tools::getIsset(\'MONEI_AGENT_ENABLED\')){return;}',
            '$registration->saveToggle($isWanted)',
            $this->method('saveAgentRegistration'),
            'a save without the field leaves the toggle'
        );
    }

    /**
     * Bug: a manual key replacing a connected key leaves the AgentShop on the old
     * key, a mode switch never registers the new mode, or a group-scope save enables
     * every shop of the group.
     */
    public function testTheSettingsSaveRetiresChangedKeysAndRegistersAModeSwitch(): void
    {
        $save = $this->method('postProcess');
        $toggle = $this->method('saveAgentRegistration');

        $this->assertBefore('$modeBefore=$registration->mode();', 'Configuration::updateValue($configKey,$value);', $save, 'mode read before the save');
        $this->assertBefore('Configuration::updateValue($configKey,$value);', '$registration->clearAvailability();', $save, 'availability asked again after every save');
        $this->assertStringContainsString('if(strpos($oldKey,\'mk_\')===0&&$oldKey!==$keysAfter[$mode]&&!$registration->retireMode($mode,$oldKey)){', $save);
        $this->assertBefore('->retireMode($mode,$oldKey)', '$connect->forgetSecretsOfChangedKeys(', $save, 'retire next to the secret rule');
        $this->assertStringContainsString('if($registration->mode()!==$modeBefore){$registration->modeChanged($registration->mode());}', $toggle);
        $this->assertBefore('if(Shop::isFeatureActive()&&Shop::getContext()!==Shop::CONTEXT_SHOP){', '$registration->saveToggle(', $toggle, 'one shop only');
    }

    /**
     * Bug: agent sales turn on, or a status save goes through while they are on,
     * with a succeeded state that is not paid or a held state that is: every replay
     * then reports a paid order as unpaid, or a held order as paid. Or they turn on
     * where MySQL releases the checkout lock on the next GET_LOCK.
     */
    public function testTheSaveChecksTheOrderStatesAndTheLocksWhileSalesAreOn(): void
    {
        $toggle = $this->method('saveAgentRegistration');
        $this->assertBefore('AgentOrder::canNestLocks((string)Db::getInstance()->getVersion())', '$registration->saveToggle(', $toggle, 'MySQL checked before turning on');
        $this->assertBefore('$this->agentOrderStateProblem(', '$registration->saveToggle(', $toggle, 'states checked before turning on');
        $this->assertBefore('if($problem!==null){$this->warning[]=$problem;return;}', '$registration->saveToggle(', $toggle, 'a problem refuses the toggle');

        $save = $this->method('postProcess');
        $status = substr($save, (int) strpos($save, 'case3:'), (int) strpos($save, 'case4:') - (int) strpos($save, 'case3:'));
        $this->assertStringContainsString(
            'if($this->isAgentSalesOnAnywhere()){$problem=$this->agentOrderStateProblem((int)Tools::getValue(\'MONEI_STATUS_SUCCEEDED\'),(int)Tools::getValue(\'MONEI_STATUS_FAILED\'));if($problem!==null){return$this->displayError($problem);}}',
            $status
        );
        $this->assertStringContainsString('if(!$isPaid($idSucceeded)){', $this->method('agentOrderStateProblem'));
        $this->assertStringContainsString('if($isPaid($idFailed)||$isPaid((int)Configuration::get(\'PS_OS_ERROR\'))){', $this->method('agentOrderStateProblem'));
    }

    /**
     * Bug: the server or a PHP buffer compresses the gzip file again, or cuts it at
     * its byte count, and Business Hub refuses the feed (v1.2 Product feed). The
     * dev stack has output compression off, so no spec row can catch it.
     */
    public function testTheFeedEndsCompressionAndEveryBufferBeforeItWritesTheBody(): void
    {
        $hook = $this->method('hookActionDispatcherBefore');

        $this->assertBefore("ini_set('zlib.output_compression','0');", 'echo$response[\'body\'];', $hook, 'compression off before the body');
        $this->assertBefore(
            'while(ob_get_level()>0&&(ob_get_status()[\'flags\']&PHP_OUTPUT_HANDLER_REMOVABLE)){ob_end_clean();}',
            'echo$response[\'body\'];',
            $hook,
            'every buffer ended before the body'
        );
        $this->assertBefore("header_remove('Content-Encoding');", 'echo$response[\'body\'];', $hook, 'no Content-Encoding');
        $this->assertStringNotContainsString("'Content-Encoding'=>", $this->code(self::MODULE));
    }

    /**
     * Bug: uninstall deletes the keys first, so the AgentShops stay advertised with
     * no key left to disable them, or the registration rows and tables outlive the
     * module.
     */
    public function testUninstallDeregistersBeforeItDeletesTheKeys(): void
    {
        $uninstall = $this->method('uninstall');

        $this->assertBefore('->deregisterAll();', 'Configuration::deleteByName(\'MONEI_API_KEY\');', $uninstall, 'deregister with the keys still stored');
        $this->assertStringContainsString("LIKE\\'MONEI\\\\_AGENT\\\\_%\\'", $uninstall);
        $sql = $this->code('sql/uninstall.php');
        $this->assertStringContainsString("'DROPTABLEIFEXISTS`'._DB_PREFIX_.'monei2_agent_checkout`;'", $sql);
        $this->assertStringContainsString("'DROPTABLEIFEXISTS`'._DB_PREFIX_.'monei2_agent_attempt`;'", $sql);
    }

    /**
     * Bug: with the shop's SQL cache on, a stored GET_LOCK answer lets two agent
     * callbacks of one checkout run at once, or refuses its lock forever.
     */
    public function testNoLockQueryReadsTheSqlCache(): void
    {
        $lock = $this->code('src/Service/LockService.php');

        $this->assertSame(3, substr_count($lock, '->getValue($sql,false)'));
        $this->assertStringNotContainsString('->getValue($sql)', $lock);
    }

    /**
     * Bug: core geolocation reads MONEI's egress IP as the buyer's country and
     * answers an agent call with the restricted-country page. The dev stack has no
     * MaxMind database, so no spec row can catch it.
     */
    public function testGeolocationNeverBlocksAnAgentCall(): void
    {
        $this->assertStringContainsString(
            'protectedfunctiongeolocationManagement($defaultCountry){returnfalse;}',
            $this->code('src/Controller/AgentModuleFrontController.php')
        );
    }

    /**
     * Bug: on PrestaShop 8.0 to 8.2.1, an agent call in maintenance mode calls a core
     * helper that does not exist and dies instead of answering JSON 503.
     */
    public function testTheMaintenanceBypassHelperIsCalledOnlyWhereCoreHasIt(): void
    {
        $controller = $this->code('src/Controller/AgentModuleFrontController.php');

        $this->assertStringContainsString("method_exists(\\Tools::class,'isAllowedToBypassMaintenance')&&\\Tools::isAllowedToBypassMaintenance()", $controller);
        $this->assertSame(1, substr_count($controller, 'isAllowedToBypassMaintenance()'));
    }
}
