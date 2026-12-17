<?php

namespace PsMonei\Controller;

if (!defined('_PS_VERSION_')) {
    exit;
}

use PsMonei\Exception\AgentRequestException;
use PsMonei\Service\Agent\AgentAttemptStore;
use PsMonei\Service\Agent\AgentOrder;
use PsMonei\Service\Agent\AgentRequest;
use PsMonei\Service\Agent\AgentSignature;
use PsMonei\Service\Agent\PrestaShopAgentShop;
use PsMonei\Service\LockService;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * A signed agent route of shop contract v1.2: agentquote or agentorder.
 *
 * MONEI is the caller, not a visitor: no cookie is written, geolocation never
 * blocks it, and every answer is JSON with the v1.2 status, also in maintenance.
 */
abstract class AgentModuleFrontController extends \ModuleFrontController
{
    private const MAX_BODY = 262144;

    /**
     * @return string agent.quote or agent.order
     */
    abstract protected function requestType(): string;

    public function init()
    {
        $this->context->cookie->disallowWriting();
        parent::init();
    }

    public function postProcess()
    {
        try {
            $answer = $this->answer();
        } catch (AgentRequestException $e) {
            $answer = ['status' => 400, 'body' => ['error' => 'request']];
        } catch (\Throwable $e) {
            \Monei::logError('[MONEI] Agent ' . $this->requestType() . ' failed [error=' . $e->getMessage() . ']');
            $answer = ['status' => 503, 'body' => ['error' => 'unavailable']];
        }

        $this->sendJson($answer['status'], $answer['body']);
    }

    /**
     * MONEI's egress IP says nothing about the buyer's country.
     */
    protected function geolocationManagement($defaultCountry)
    {
        return false;
    }

    /**
     * Core's own maintenance rule, answered as JSON.
     */
    protected function displayMaintenancePage()
    {
        if (!$this->maintenance && (int) \Configuration::get('PS_SHOP_ENABLE')) {
            return;
        }
        $allowedIps = array_map('trim', explode(',', (string) \Configuration::get('PS_MAINTENANCE_IP')));
        // Tools::isAllowedToBypassMaintenance() first ships in PrestaShop 8.2.2.
        $isBypassAllowed = method_exists(\Tools::class, 'isAllowedToBypassMaintenance') && \Tools::isAllowedToBypassMaintenance();
        if ($isBypassAllowed || IpUtils::checkIp(\Tools::getRemoteAddr(), $allowedIps)) {
            return;
        }

        $this->sendJson(503, ['error' => 'unavailable']);
    }

    /**
     * @return array{status: int, body: array}
     */
    private function answer(): array
    {
        if (\Tools::strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');

            return ['status' => 405, 'body' => ['error' => 'method']];
        }

        $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        if (strlen($body) > self::MAX_BODY) {
            return ['status' => 401, 'body' => ['error' => 'signature']];
        }

        // The body's mode picks the registration whose AgentShop id and secret sign it.
        $decoded = json_decode($body, true);
        $bodyMode = is_array($decoded) && ($decoded['mode'] ?? null) === 'live' ? 'live' : 'test';
        $registration = $this->module->agentRegistration((int) $this->context->shop->id_shop_group, (int) $this->context->shop->id);
        $data = AgentSignature::verify(
            $body,
            (string) ($_SERVER['HTTP_MONEI_SIGNATURE'] ?? ''),
            $this->requestType(),
            (string) ($registration->state($bodyMode)['agentShopId'] ?? ''),
            $registration->signingSecret($bodyMode),
            time()
        );
        if ($data === null) {
            return ['status' => 401, 'body' => ['error' => 'signature']];
        }
        if (!AgentRequest::isValid($data)) {
            return ['status' => 400, 'body' => ['error' => 'request']];
        }

        $shopMode = \Configuration::get('MONEI_PRODUCTION_MODE') ? 'live' : 'test';
        $mode = $registration->isRegistered($shopMode) ? $shopMode : null;

        $moneiService = \Monei::getService('service.monei');
        $store = new AgentAttemptStore($this->context, [$moneiService, 'createMoneiOrderId']);
        $orders = new AgentOrder(new PrestaShopAgentShop($this->context, $store, $moneiService, new LockService()), $store, 'time');

        return $this->requestType() === 'agent.quote' ? $orders->quote($data, $mode) : $orders->submit($data, $mode);
    }

    private function sendJson(int $status, array $body): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($body, JSON_UNESCAPED_SLASHES);
        exit;
    }
}
