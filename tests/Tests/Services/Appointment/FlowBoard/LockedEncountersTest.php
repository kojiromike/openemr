<?php

/**
 * Database test: which of the Flow Board's encounters are e-signed and locked.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Appointment\FlowBoard;

use OpenEMR\Appointment\FlowBoard\LockedEncounters;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;

final class LockedEncountersTest extends TestCase
{
    /** Marks the fixture signatures, so cleanup removes only those. */
    private const MARKER = 'flow-board-locked-encounters-test';

    // Encounter ids no real row uses.
    private const FIRST = 990000301;

    protected function setUp(): void
    {
        $this->cleanUp();
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testFindsLockedEncountersAcrossBatches(): void
    {
        // Seven encounters in batches of two, so the locks fall in different batches,
        // including the short last one.
        $encounters = range(self::FIRST, self::FIRST + 6);
        $this->insertSignature('form_encounter', self::FIRST, true);
        $this->insertSignature('form_encounter', self::FIRST + 3, true);
        $this->insertSignature('form_encounter', self::FIRST + 6, true);
        // A second lock on the same encounter is still one encounter.
        $this->insertSignature('form_encounter', self::FIRST + 6, true);

        $this->assertSame(
            [self::FIRST => true, self::FIRST + 3 => true, self::FIRST + 6 => true],
            $this->sorted((new LockedEncounters(2))->among($encounters))
        );
        $this->assertSame(
            $this->sorted((new LockedEncounters(2))->among($encounters)),
            $this->sorted((new LockedEncounters())->among($encounters)),
            'The batch size does not change the answer'
        );
    }

    public function testOnlyAnEncounterLockingSignatureCounts(): void
    {
        $this->insertSignature('form_encounter', self::FIRST, false);
        // A form's lock under the same id is not the encounter's.
        $this->insertSignature('forms', self::FIRST + 1, true);
        $this->insertSignature('form_encounter', self::FIRST + 2, true);

        $this->assertSame(
            [self::FIRST + 2 => true],
            (new LockedEncounters(2))->among([self::FIRST, self::FIRST + 1, self::FIRST + 2])
        );
    }

    public function testOnlyTheEncountersAskedAboutAreReturned(): void
    {
        $this->insertSignature('form_encounter', self::FIRST, true);
        $this->insertSignature('form_encounter', self::FIRST + 1, true);

        $this->assertSame([self::FIRST + 1 => true], (new LockedEncounters())->among([self::FIRST + 1]));
    }

    public function testRepeatsAndIdsBelowOneAreIgnored(): void
    {
        $this->insertSignature('form_encounter', self::FIRST, true);

        $this->assertSame([], (new LockedEncounters())->among([]));
        $this->assertSame([], (new LockedEncounters())->among([0, -1]));
        $this->assertSame(
            [self::FIRST => true],
            (new LockedEncounters(1))->among([self::FIRST, 0, self::FIRST, self::FIRST])
        );
    }

    public function testABatchSizeBelowOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new LockedEncounters(0);
    }

    /**
     * @param array<int, true> $locked
     * @return array<int, true>
     */
    private function sorted(array $locked): array
    {
        ksort($locked);
        return $locked;
    }

    private function insertSignature(string $table, int $id, bool $lock): void
    {
        QueryUtils::sqlInsert(
            'INSERT INTO esign_signatures (tid, `table`, uid, datetime, is_lock, hash, signature_hash) VALUES (?, ?, 1, NOW(), ?, ?, ?)',
            [$id, $table, $lock ? 1 : 0, self::MARKER, self::MARKER]
        );
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException('DELETE FROM esign_signatures WHERE hash = ?', [self::MARKER]);
    }
}
