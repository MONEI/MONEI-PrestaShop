<?php

namespace PsMonei\Exception;

/**
 * An agent request names a country or state the shop does not know. The route
 * answers 400 `request`.
 */
class AgentRequestException extends \Exception
{
}
