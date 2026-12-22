<?php

/**
 * Which of the Flow Board's encounters are e-signed and locked.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\FlowBoard;

use OpenEMR\Common\Database\QueryUtils;

/**
 * Looks up the locks for every encounter on the board in a few queries rather
 * than one per row, and caps each query's IN list at the batch size: a wide
 * date range can put thousands of encounters on the board.
 */
final readonly class LockedEncounters
{
    public const DEFAULT_BATCH_SIZE = 500;

    // ESign\SignatureIF::ESIGN_LOCK, which isn't autoloaded.
    private const ESIGN_LOCK = 1;

    /** @var positive-int */
    private int $batchSize;

    public function __construct(int $batchSize = self::DEFAULT_BATCH_SIZE)
    {
        if ($batchSize < 1) {
            throw new \InvalidArgumentException('The batch size must be at least 1');
        }
        $this->batchSize = $batchSize;
    }

    /**
     * @param iterable<int> $encounterIds form_encounter.encounter values; repeats and ids below 1 are ignored
     * @return array<int, true> the locked ones, as keys
     */
    public function among(iterable $encounterIds): array
    {
        $ids = [];
        foreach ($encounterIds as $id) {
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        $locked = [];
        foreach (array_chunk($ids, $this->batchSize) as $batch) {
            $placeholders = implode(',', array_fill(0, count($batch), '?'));
            $tids = QueryUtils::fetchTableColumn(
                'SELECT DISTINCT tid FROM esign_signatures WHERE `table` = ? AND is_lock = ? AND tid IN (' . $placeholders . ')',
                'tid',
                ['form_encounter', self::ESIGN_LOCK, ...$batch]
            );
            foreach ($tids as $tid) {
                if (is_numeric($tid)) {
                    $locked[(int) $tid] = true;
                }
            }
        }
        return $locked;
    }
}
