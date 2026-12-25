<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Administrator\Helper;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

final class QueueHelper
{
    private static ?DatabaseInterface $db = null;

    private static function db(): DatabaseInterface
    {
        return self::$db ??= Factory::getContainer()->get(DatabaseInterface::class);
    }

    /**
     * The store-wide Queue Repeat Count from Options, clamped to what the max_attempts column
     * accepts. The field's min="1" is render-only and its integer filter keeps a leading minus,
     * so a 0 or negative value would otherwise make every item terminal on its first failure.
     */
    public static function defaultMaxAttempts(): int
    {
        return max(1, min(65535, ConfigHelper::getQueueRepeatCount()));
    }

    /**
     * A null $maxAttempts takes the store-wide ceiling; callers that state their own keep it.
     */
    public static function enqueue(
        string $queueType,
        string $relationId,
        array $data,
        string $itemType = 'order',
        int $priority = 0,
        ?int $maxAttempts = null
    ): int {
        $maxAttempts = $maxAttempts ?? self::defaultMaxAttempts();
        $db          = self::db();
        $now         = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $queueData   = json_encode($data, JSON_THROW_ON_ERROR);
        $status      = 'pending';
        $attempts    = 0;

        $query = $db->getQuery(true)
            ->insert($db->quoteName('#__j2commerce_queues'))
            ->columns($db->quoteName([
                'relation_id', 'queue_type', 'item_type', 'queue_data',
                'priority', 'status', 'attempt_count', 'max_attempts',
                'created_on', 'modified_on',
            ]))
            ->values(':relation_id, :queue_type, :item_type, :queue_data, :priority, :status, :attempt_count, :max_attempts, :created_on, :modified_on')
            ->bind(':relation_id', $relationId)
            ->bind(':queue_type', $queueType)
            ->bind(':item_type', $itemType)
            ->bind(':queue_data', $queueData)
            ->bind(':priority', $priority, ParameterType::INTEGER)
            ->bind(':status', $status)
            ->bind(':attempt_count', $attempts, ParameterType::INTEGER)
            ->bind(':max_attempts', $maxAttempts, ParameterType::INTEGER)
            ->bind(':created_on', $now)
            ->bind(':modified_on', $now);

        $db->setQuery($query)->execute();

        return (int) $db->insertid();
    }

    public static function claimBatch(string $queueType, int $limit = 10, ?string $lockId = null): array
    {
        $db         = self::db();
        $lockId     = $lockId ?? uniqid('queue_', true);
        $now        = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $pending    = 'pending';
        $failed     = 'failed';
        $processing = 'processing';

        // Claim fresh 'pending' rows AND 'failed' rows whose backoff window has elapsed,
        // so transient failures actually retry. 'dead' rows (max attempts reached) are terminal.
        $selectQuery = $db->getQuery(true)
            ->select($db->quoteName('j2commerce_queue_id'))
            ->from($db->quoteName('#__j2commerce_queues'))
            ->where('(' . $db->quoteName('status') . ' = :pending OR ' . $db->quoteName('status') . ' = :failed)')
            ->where('(' . $db->quoteName('next_attempt_at') . ' IS NULL OR ' . $db->quoteName('next_attempt_at') . ' <= :now)')
            ->order($db->quoteName('priority') . ' DESC')
            // NULL sorts first: within a priority, items with no retry time go ahead, then the longest due.
            ->order($db->quoteName('next_attempt_at') . ' ASC')
            ->order($db->quoteName('created_on') . ' ASC')
            ->order($db->quoteName('j2commerce_queue_id') . ' ASC')
            ->bind(':pending', $pending)
            ->bind(':failed', $failed)
            ->bind(':now', $now)
            ->setLimit($limit);

        // An empty queue type means "all types" — the scheduled Process Queue task runs this
        // way. Only constrain by type when one was actually requested; binding an empty string
        // as an equality filter would match no rows at all (queue_type is never stored empty).
        if ($queueType !== '') {
            $selectQuery->where($db->quoteName('queue_type') . ' = :queue_type')
                ->bind(':queue_type', $queueType);
        }

        $db->setQuery($selectQuery);
        $ids = $db->loadColumn();

        if (empty($ids)) {
            return [];
        }

        $updateQuery = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_queues'))
            ->set($db->quoteName('status') . ' = :processing')
            ->set($db->quoteName('locked_at') . ' = :locked_at')
            ->set($db->quoteName('locked_by') . ' = :locked_by')
            ->set($db->quoteName('modified_on') . ' = :modified_on')
            ->whereIn($db->quoteName('j2commerce_queue_id'), $ids)
            // Checked again: another run may have claimed or finished these rows since the select above.
            ->where('(' . $db->quoteName('status') . ' = :pending OR ' . $db->quoteName('status') . ' = :failed)')
            ->where('(' . $db->quoteName('next_attempt_at') . ' IS NULL OR ' . $db->quoteName('next_attempt_at') . ' <= :now)')
            ->bind(':processing', $processing)
            ->bind(':locked_at', $now)
            ->bind(':locked_by', $lockId)
            ->bind(':modified_on', $now)
            ->bind(':pending', $pending)
            ->bind(':failed', $failed)
            ->bind(':now', $now);

        $db->setQuery($updateQuery)->execute();

        $fetchQuery = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_queues'))
            ->whereIn($db->quoteName('j2commerce_queue_id'), $ids)
            ->where($db->quoteName('locked_by') . ' = :locked_by')
            ->order($db->quoteName('priority') . ' DESC')
            ->order($db->quoteName('next_attempt_at') . ' ASC')
            ->order($db->quoteName('created_on') . ' ASC')
            ->order($db->quoteName('j2commerce_queue_id') . ' ASC')
            ->bind(':locked_by', $lockId);

        $db->setQuery($fetchQuery);

        return $db->loadObjectList() ?: [];
    }

    /**
     * Claims a specific set of rows by id for an explicit "process these now" action — unlike
     * claimBatch() this ignores the backoff window (next_attempt_at), since the operator chose
     * them deliberately. Only rows still workable ('pending' or 'failed') are locked; rows that
     * are completed, dead or already 'processing' are left untouched and not returned.
     *
     * @param  int[]  $ids
     */
    public static function claimByIds(array $ids, ?string $lockId = null): array
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));

        if (empty($ids)) {
            return [];
        }

        $db         = self::db();
        $lockId     = $lockId ?? uniqid('queue_', true);
        $now        = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $pending    = 'pending';
        $failed     = 'failed';
        $processing = 'processing';

        $updateQuery = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_queues'))
            ->set($db->quoteName('status') . ' = :processing')
            ->set($db->quoteName('locked_at') . ' = :locked_at')
            ->set($db->quoteName('locked_by') . ' = :locked_by')
            ->set($db->quoteName('modified_on') . ' = :modified_on')
            ->whereIn($db->quoteName('j2commerce_queue_id'), $ids)
            ->where('(' . $db->quoteName('status') . ' = :pending OR ' . $db->quoteName('status') . ' = :failed)')
            ->bind(':processing', $processing)
            ->bind(':locked_at', $now)
            ->bind(':locked_by', $lockId)
            ->bind(':modified_on', $now)
            ->bind(':pending', $pending)
            ->bind(':failed', $failed);

        $db->setQuery($updateQuery)->execute();

        // Fetch back only the rows this call actually locked (its own lockId) — rows skipped by
        // the status filter above keep their prior lock/owner and are correctly excluded.
        $fetchQuery = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_queues'))
            ->whereIn($db->quoteName('j2commerce_queue_id'), $ids)
            ->where($db->quoteName('locked_by') . ' = :locked_by')
            ->bind(':locked_by', $lockId);

        $db->setQuery($fetchQuery);

        return $db->loadObjectList() ?: [];
    }

    public static function complete(int $queueId): void
    {
        $db     = self::db();
        $now    = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $status = 'completed';

        $db->setQuery(
            $db->getQuery(true)
                ->update($db->quoteName('#__j2commerce_queues'))
                ->set($db->quoteName('status') . ' = :status')
                ->set($db->quoteName('processed_at') . ' = :processed_at')
                ->set($db->quoteName('locked_at') . ' = NULL')
                ->set($db->quoteName('locked_by') . ' = NULL')
                ->set($db->quoteName('modified_on') . ' = :modified_on')
                ->where($db->quoteName('j2commerce_queue_id') . ' = :id')
                ->bind(':status', $status)
                ->bind(':processed_at', $now)
                ->bind(':modified_on', $now)
                ->bind(':id', $queueId, ParameterType::INTEGER)
        )->execute();
    }

    private const RELEASE_COOLDOWN_SECONDS = 300;

    private const UNHANDLED_COOLDOWN_MAX_SECONDS = 86400;

    /** Seconds an unhandled item waits: its age, from 5 minutes to 1 day, so it is not due again in every run. */
    public static function unhandledCooldown(string $createdOn): int
    {
        $age = time() - (int) strtotime($createdOn);

        return max(self::RELEASE_COOLDOWN_SECONDS, min(self::UNHANDLED_COOLDOWN_MAX_SECONDS, $age));
    }

    /** Re-queues a claimed item without burning an attempt and clears its error_message. */
    public static function release(int $queueId, int $cooldownSeconds = self::RELEASE_COOLDOWN_SECONDS): void
    {
        $db        = self::db();
        $now       = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $nextRetry = (new \DateTimeImmutable('+' . $cooldownSeconds . ' seconds'))->format('Y-m-d H:i:s');
        $status    = 'pending';

        $db->setQuery(
            $db->getQuery(true)
                ->update($db->quoteName('#__j2commerce_queues'))
                ->set($db->quoteName('status') . ' = :status')
                ->set($db->quoteName('next_attempt_at') . ' = :next_attempt_at')
                ->set($db->quoteName('error_message') . ' = NULL')
                ->set($db->quoteName('locked_at') . ' = NULL')
                ->set($db->quoteName('locked_by') . ' = NULL')
                ->set($db->quoteName('modified_on') . ' = :modified_on')
                ->where($db->quoteName('j2commerce_queue_id') . ' = :id')
                ->bind(':status', $status)
                ->bind(':next_attempt_at', $nextRetry)
                ->bind(':modified_on', $now)
                ->bind(':id', $queueId, ParameterType::INTEGER)
        )->execute();
    }

    public static function fail(int $queueId, string $errorMessage): void
    {
        $db = self::db();

        $item = $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName(['attempt_count', 'max_attempts']))
                ->from($db->quoteName('#__j2commerce_queues'))
                ->where($db->quoteName('j2commerce_queue_id') . ' = :id')
                ->bind(':id', $queueId, ParameterType::INTEGER)
        )->loadObject();

        if ($item === null) {
            return;
        }

        $attemptCount = (int) $item->attempt_count + 1;
        $maxAttempts  = (int) $item->max_attempts;
        $now          = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        if ($attemptCount >= $maxAttempts) {
            $status          = 'dead';
            $nextAttemptAt   = null;
        } else {
            $status        = 'failed';
            $nextAttemptAt = self::calculateBackoff($attemptCount)->format('Y-m-d H:i:s');
        }

        $query = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_queues'))
            ->set($db->quoteName('status') . ' = :status')
            ->set($db->quoteName('attempt_count') . ' = :attempt_count')
            ->set($db->quoteName('error_message') . ' = :error_message')
            ->set($db->quoteName('next_attempt_at') . ' = :next_attempt_at')
            ->set($db->quoteName('processed_at') . ' = :processed_at')
            ->set($db->quoteName('locked_at') . ' = NULL')
            ->set($db->quoteName('locked_by') . ' = NULL')
            ->set($db->quoteName('modified_on') . ' = :modified_on')
            ->where($db->quoteName('j2commerce_queue_id') . ' = :id')
            ->bind(':status', $status)
            ->bind(':attempt_count', $attemptCount, ParameterType::INTEGER)
            ->bind(':error_message', $errorMessage)
            ->bind(':next_attempt_at', $nextAttemptAt)
            ->bind(':processed_at', $now)
            ->bind(':modified_on', $now)
            ->bind(':id', $queueId, ParameterType::INTEGER);

        $db->setQuery($query)->execute();
    }

    public static function releaseStale(int $minutes = 30): int
    {
        $db        = self::db();
        $cutoff    = (new \DateTimeImmutable("-{$minutes} minutes"))->format('Y-m-d H:i:s');
        $now       = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $status    = 'processing';
        $newStatus = 'pending';

        $db->setQuery(
            $db->getQuery(true)
                ->update($db->quoteName('#__j2commerce_queues'))
                ->set($db->quoteName('status') . ' = :new_status')
                ->set($db->quoteName('locked_at') . ' = NULL')
                ->set($db->quoteName('locked_by') . ' = NULL')
                ->set($db->quoteName('modified_on') . ' = :modified_on')
                ->where($db->quoteName('status') . ' = :status')
                ->where($db->quoteName('locked_at') . ' <= :cutoff')
                ->bind(':new_status', $newStatus)
                ->bind(':modified_on', $now)
                ->bind(':status', $status)
                ->bind(':cutoff', $cutoff)
        )->execute();

        return $db->getAffectedRows();
    }

    // Single definition of "old enough to purge", so the preview count and the delete cannot
    // drift apart on the column, the operator, the timezone or the floor. The default timezone
    // is deliberate: complete() and fail() stamp processed_at the same way, so reader and writer
    // agree. Pinning this to UTC without changing them would shift the cutoff off the data.
    private static function completedCutoff(int $days): string
    {
        // The form's min="1" is render-only and its integer filter keeps a leading minus, so a 0
        // or negative value would put the cutoff at or past now and match every completed row.
        return (new \DateTimeImmutable('-' . max(1, $days) . ' days'))->format('Y-m-d H:i:s');
    }

    public static function countCompleted(int $days = 30): int
    {
        $db     = self::db();
        $cutoff = self::completedCutoff($days);
        $status = 'completed';

        return (int) $db->setQuery(
            $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__j2commerce_queues'))
                ->where($db->quoteName('status') . ' = :status')
                ->where($db->quoteName('processed_at') . ' <= :cutoff')
                ->bind(':status', $status)
                ->bind(':cutoff', $cutoff)
        )->loadResult();
    }

    // Deleted in passes rather than in one statement. The completed partition is now a retention
    // window deep instead of a single run's work, so the sets that matter here are the first purge
    // after an upgrade and a retention window being shortened. One statement over either holds
    // next-key locks across idx_status_processed for the duration, against the same index the
    // claim loop writes through.
    private const PURGE_BATCH_SIZE = 1000;

    public static function purgeCompleted(int $days = 30): int
    {
        $db     = self::db();
        $cutoff = self::completedCutoff($days);
        $status = 'completed';
        $query  = $db->getQuery(true)
            ->delete($db->quoteName('#__j2commerce_queues'))
            ->where($db->quoteName('status') . ' = :status')
            ->where($db->quoteName('processed_at') . ' <= :cutoff')
            ->bind(':status', $status)
            ->bind(':cutoff', $cutoff);

        $deleted = 0;

        do {
            $db->setQuery($query, 0, self::PURGE_BATCH_SIZE)->execute();
            $rows     = $db->getAffectedRows();
            $deleted += $rows;
        } while ($rows === self::PURGE_BATCH_SIZE);

        return $deleted;
    }

    public static function retryItems(array $ids): int
    {
        if (empty($ids)) {
            return 0;
        }

        $db       = self::db();
        $now      = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $pending  = 'pending';
        $attempts = 0;

        $db->setQuery(
            $db->getQuery(true)
                ->update($db->quoteName('#__j2commerce_queues'))
                ->set($db->quoteName('status') . ' = :pending')
                ->set($db->quoteName('attempt_count') . ' = :attempts')
                ->set($db->quoteName('next_attempt_at') . ' = NULL')
                ->set($db->quoteName('error_message') . ' = NULL')
                ->set($db->quoteName('processed_at') . ' = NULL')
                ->set($db->quoteName('locked_at') . ' = NULL')
                ->set($db->quoteName('locked_by') . ' = NULL')
                ->set($db->quoteName('modified_on') . ' = :modified_on')
                ->whereIn($db->quoteName('j2commerce_queue_id'), array_map('intval', $ids))
                ->bind(':pending', $pending)
                ->bind(':attempts', $attempts, ParameterType::INTEGER)
                ->bind(':modified_on', $now)
        )->execute();

        return $db->getAffectedRows();
    }

    // Batched for the same reason as purgeCompleted(): the dead partition is unbounded by date.
    public static function purgeDead(): int
    {
        $db    = self::db();
        $dead  = 'dead';
        $query = $db->getQuery(true)
            ->delete($db->quoteName('#__j2commerce_queues'))
            ->where($db->quoteName('status') . ' = :status')
            ->bind(':status', $dead);

        $deleted = 0;

        do {
            $db->setQuery($query, 0, self::PURGE_BATCH_SIZE)->execute();
            $rows     = $db->getAffectedRows();
            $deleted += $rows;
        } while ($rows === self::PURGE_BATCH_SIZE);

        return $deleted;
    }

    public static function retryDead(string $queueType): int
    {
        $db       = self::db();
        $now      = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $dead     = 'dead';
        $pending  = 'pending';
        $attempts = 0;

        $db->setQuery(
            $db->getQuery(true)
                ->update($db->quoteName('#__j2commerce_queues'))
                ->set($db->quoteName('status') . ' = :pending')
                ->set($db->quoteName('attempt_count') . ' = :attempts')
                ->set($db->quoteName('next_attempt_at') . ' = NULL')
                ->set($db->quoteName('error_message') . ' = NULL')
                ->set($db->quoteName('processed_at') . ' = NULL')
                ->set($db->quoteName('locked_at') . ' = NULL')
                ->set($db->quoteName('locked_by') . ' = NULL')
                ->set($db->quoteName('modified_on') . ' = :modified_on')
                ->where($db->quoteName('queue_type') . ' = :queue_type')
                ->where($db->quoteName('status') . ' = :dead')
                ->bind(':pending', $pending)
                ->bind(':attempts', $attempts, ParameterType::INTEGER)
                ->bind(':modified_on', $now)
                ->bind(':queue_type', $queueType)
                ->bind(':dead', $dead)
        )->execute();

        return $db->getAffectedRows();
    }

    public static function getStats(): array
    {
        $db = self::db();

        $rows = $db->setQuery(
            $db->getQuery(true)
                ->select([
                    $db->quoteName('queue_type'),
                    $db->quoteName('status'),
                    'COUNT(*) AS ' . $db->quoteName('cnt'),
                ])
                ->from($db->quoteName('#__j2commerce_queues'))
                ->group($db->quoteName('queue_type'))
                ->group($db->quoteName('status'))
                ->order($db->quoteName('queue_type') . ' ASC')
        )->loadObjectList() ?: [];

        $stats = [];

        foreach ($rows as $row) {
            $stats[$row->queue_type][$row->status] = (int) $row->cnt;
        }

        return $stats;
    }

    public static function getQueueById(int $queueId): ?object
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        $query = $db->createQuery()
            ->select('*')
            ->from($db->quoteName('#__j2commerce_queues'))
            ->where($db->quoteName('j2commerce_queue_id') . ' = :id')
            ->bind(':id', $queueId, ParameterType::INTEGER);

        return $db->setQuery($query)->loadObject();
    }

    public static function calculateBackoff(int $attemptCount): \DateTimeImmutable
    {
        $seconds = min((int) (2 ** $attemptCount) * 60, 86400);

        return new \DateTimeImmutable("+{$seconds} seconds");
    }
}
