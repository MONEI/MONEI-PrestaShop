<?php

declare(strict_types=1);

namespace PsMonei\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use PsMonei\Service\Monei\KnownPaymentStatus;

/**
 * The status columns are ENUMs and the connection is in strict mode.
 */
class KnownPaymentStatusTest extends TestCase
{
    /**
     * Bug: a status is added to the list and not to the schema, so the callback passes
     * the check and the save throws.
     */
    public function testEachKnownStatusIsInBothStatusColumns(): void
    {
        $sql = (string) file_get_contents(__DIR__ . '/../../../sql/install.php');
        $this->assertSame(2, preg_match_all('/`status` ENUM\(([^)]*)\)/', $sql, $columns));

        foreach ($columns[1] as $values) {
            $this->assertSame([], array_diff(KnownPaymentStatus::ALL, explode(', ', str_replace('"', '', $values))));
        }
    }

    /**
     * Bug: a SEPA debit that the bank gives back reads as a failed payment and changes
     * a paid order, because a newer SDK knows the status and this module does not.
     */
    public function testReturnedIsNotKnown(): void
    {
        $this->assertFalse(KnownPaymentStatus::includes('RETURNED'));
    }
}
