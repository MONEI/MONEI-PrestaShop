<?php

use PsMonei\Controller\AgentModuleFrontController;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * agent.order, at the pinned route /index.php?fc=module&module=monei&controller=agentorder.
 */
class MoneiAgentorderModuleFrontController extends AgentModuleFrontController
{
    protected function requestType(): string
    {
        return 'agent.order';
    }
}
