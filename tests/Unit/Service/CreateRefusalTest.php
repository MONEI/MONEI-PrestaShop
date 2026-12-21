<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use PsMonei\Service\Monei\CreateRefusal;

/**
 * A refusal tells the buyer's browser and the agent that no payment exists, so
 * they may submit again. Calling an uncertain answer a refusal invites a second
 * payment; calling a refusal uncertain stops a buyer who could retry.
 */
class CreateRefusalTest extends TestCase
{
    /**
     * @dataProvider statuses
     */
    public function testOnlyAClientErrorOtherThanATimeoutIsARefusal(int $httpStatus, bool $isRefused): void
    {
        $this->assertSame($isRefused, CreateRefusal::isRefusedStatus($httpStatus));
    }

    public static function statuses(): array
    {
        return [
            'bad request' => [400, true],
            'last client error' => [499, true],
            'request timeout' => [408, false],
            'server error' => [500, false],
            'curl timeout code' => [28, false],
        ];
    }
}
