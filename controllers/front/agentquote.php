<?php

use PsMonei\Controller\AgentModuleFrontController;

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * agent.quote, at the pinned route /index.php?fc=module&module=monei&controller=agentquote.
 */
class MoneiAgentquoteModuleFrontController extends AgentModuleFrontController
{
    protected function requestType(): string
    {
        return 'agent.quote';
    }
}
