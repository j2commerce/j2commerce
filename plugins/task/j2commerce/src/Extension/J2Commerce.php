<?php

declare(strict_types=1);

/**
 * @package     J2Commerce
 * @subpackage  plg_task_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace J2Commerce\Plugin\Task\J2Commerce\Extension;

use J2Commerce\Component\J2commerce\Administrator\Helper\CartReminderHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ConfigHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderCascadeHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderStatusHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\QueueHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\ParameterType;
use Joomla\Event\Event as GenericEvent;
use Joomla\Event\SubscriberInterface;

\defined('_JEXEC') or die;

final class J2Commerce extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;
    use TaskPluginTrait;

    private const TASKS_MAP = [
        'j2commerce.clearOutdatedCarts' => [
            'langConstPrefix' => 'PLG_TASK_J2COMMERCE_CLEAR_OUTDATED_CARTS',
            'method'          => 'clearOutdatedCarts',
            'form'            => 'clearOutdatedCarts',
        ],
        'j2commerce.removeNewOrders' => [
            'langConstPrefix' => 'PLG_TASK_J2COMMERCE_REMOVE_NEW_ORDERS',
            'method'          => 'removeNewOrders',
            'form'            => 'removeNewOrders',
        ],
        'j2commerce.processQueue' => [
            'langConstPrefix' => 'PLG_TASK_J2COMMERCE_PROCESS_QUEUE',
            'method'          => 'processQueue',
            'form'            => 'processQueue',
        ],
        'j2commerce.cleanupQueueLogs' => [
            'langConstPrefix' => 'PLG_TASK_J2COMMERCE_CLEANUP_QUEUE_LOGS',
            'method'          => 'cleanupQueueLogs',
            'form'            => 'cleanupQueueLogs',
        ],
        'j2commerce.updateCurrencyRates' => [
            'langConstPrefix' => 'PLG_TASK_J2COMMERCE_UPDATE_CURRENCY_RATES',
            'method'          => 'updateCurrencyRates',
            'form'            => 'updateCurrencyRates',
        ],
        'j2commerce.cleanupOrderUploads' => [
            'langConstPrefix' => 'PLG_TASK_J2COMMERCE_CLEANUP_ORDER_UPLOADS',
            'method'          => 'cleanupOrderUploads',
            'form'            => 'cleanupOrderUploads',
        ],
        'j2commerce.scheduledTick' => [
            'langConstPrefix' => 'PLG_TASK_J2COMMERCE_SCHEDULED_TICK',
            'method'          => 'scheduledTick',
            'form'            => 'scheduledTick',
        ],
        'j2commerce.sendCartReminders' => [
            'langConstPrefix' => 'PLG_TASK_J2COMMERCE_SEND_CART_REMINDERS',
            'method'          => 'sendCartReminders',
        ],
    ];

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onTaskOptionsList'    => 'advertiseRoutines',
            'onExecuteTask'        => 'standardRoutineHandler',
            'onContentPrepareForm' => 'enhanceTaskItemForm',
        ];
    }

    /**
     * Reuses AppDiagnostics::clearOutdatedCartData() via the same event contract the frontend
     * cron controller uses — never re-implements the delete predicate. Dry-run only counts.
     */
    private function clearOutdatedCarts(ExecuteTaskEvent $event): int
    {
        $params = $event->getArgument('params');
        $dryRun = (int) ($params->dry_run ?? 1);

        $db       = $this->getDatabase();
        $daysOld  = (int) J2CommerceHelper::config()->get('clear_outdated_cart_data_term', 90);
        $cutoff   = Factory::getDate('now -' . ($daysOld * 1440) . ' minutes')->toSql();
        $cartType = 'cart';

        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_carts'))
            ->where($db->quoteName('cart_type') . ' = :cartType')
            ->where($db->quoteName('modified_on') . ' <= :cutoff')
            ->bind(':cartType', $cartType)
            ->bind(':cutoff', $cutoff);

        $count = (int) $db->setQuery($query)->loadResult();

        if ($count === 0) {
            $this->logTask('No outdated carts found matching the configured retention term.');
            return Status::OK;
        }

        if ($dryRun) {
            $this->logTask(\sprintf('[DRY RUN] Would clear %d outdated cart(s) and their items.', $count));
            return Status::OK;
        }

        PluginHelper::importPlugin('j2commerce');
        $dispatcher = Factory::getApplication()->getDispatcher();
        $dispatcher->dispatch('onJ2CommerceProcessCron', new GenericEvent('onJ2CommerceProcessCron', ['command' => 'clear_cart']));

        $this->logTask(\sprintf('Cleared %d outdated cart(s) and their items.', $count));

        return Status::OK;
    }

    private function sendCartReminders(ExecuteTaskEvent $event): int
    {
        if (!CartReminderHelper::isEnabled()) {
            $this->logTask('Cart reminder emails are switched off in the J2Commerce Emails options.');

            return Status::OK;
        }

        if (!CartReminderHelper::canBuildLinks()) {
            $this->logTask('No cart reminders sent: set the Email Site URL in the J2Commerce Emails options (or live_site in configuration.php, or pass --live-site to a command-line run) so the links in the email point at the store.');

            return Status::OK;
        }

        $this->logTask(\sprintf('Sent %d cart reminder email(s).', CartReminderHelper::sendDue()));

        return Status::OK;
    }

    private function removeNewOrders(ExecuteTaskEvent $event): int
    {
        $params        = $event->getArgument('params');
        $olderThanDays = (int) ($params->older_than_days ?? 30);
        $dryRun        = (int) ($params->dry_run ?? 1);

        $db    = $this->getDatabase();
        $query = $db->createQuery();
        $now   = $db->quote((new \DateTime('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'));

        // Status ids are install-dependent (see OrderStatusHelper) — resolve by lifecycle type,
        // never by a literal id, on a task whose selection is what gets deleted.
        $newStates = OrderStatusHelper::idsOfType(OrderStatusHelper::TYPE_NEW);

        // Handled before the query is built: whereIn() interpolates its bind names, so an empty
        // array emits `IN ()`, which MySQL rejects rather than reading as "match nothing" — and
        // the select below sits outside the try/catch guarding the delete, so it would throw
        // uncaught.
        if ($newStates === []) {
            $this->logTask('No order status carries the "new" lifecycle type — nothing to remove.');

            return Status::OK;
        }

        $query->select($db->quoteName(['j2commerce_order_id', 'order_id']))
            ->from($db->quoteName('#__j2commerce_orders'))
            ->whereIn($db->quoteName('order_state_id'), $newStates, ParameterType::INTEGER);

        if ($olderThanDays > 0) {
            $days = -1 * $olderThanDays;
            $query->where(
                $db->quoteName('created_on') . ' < ' . $query->dateAdd($now, $days, 'DAY')
            );
        }

        $db->setQuery($query);
        $orders = $db->loadObjectList();

        if (empty($orders)) {
            $this->logTask('No abandoned orders found matching criteria.');
            return Status::OK;
        }

        $orderIds = [];

        foreach ($orders as $order) {
            $orderIds[(int) $order->j2commerce_order_id] = (string) $order->order_id;
        }

        // An order in this state may already carry a payment attempt. Removing the ledger is a
        // decision that needs a human, and a scheduled task has nobody to ask — so these are left
        // alone and named in the log rather than deleted without their transaction records.
        $withLedger = OrderCascadeHelper::withTransactions($db, array_keys($orderIds));

        if ($withLedger !== []) {
            $skipped = array_intersect_key($orderIds, array_flip($withLedger));
            $this->logTask(\sprintf(
                'Skipping %d order(s) holding payment transaction records: %s',
                \count($skipped),
                implode(', ', $skipped)
            ));

            $orderIds = array_diff_key($orderIds, array_flip($withLedger));
        }

        if ($orderIds === []) {
            $this->logTask('Nothing left to delete once orders with payment records were excluded.');
            return Status::OK;
        }

        $count = \count($orderIds);

        $this->logTask(\sprintf(
            '%s %d abandoned order(s): %s',
            $dryRun ? '[DRY RUN] Would delete' : 'Deleting',
            $count,
            implode(', ', $orderIds)
        ));

        if ($dryRun) {
            $this->logTask('Dry run complete. No records were deleted.');
            return Status::OK;
        }

        try {
            // Order rows first, then the children of the ones that actually went — the same
            // ordering OrderModel::delete() uses, and for the same reason. Cascading first would
            // let a failure part way through leave earlier orders stripped but still listed, with
            // their uploaded files already unlinked and nothing to rebuild them from. This way a
            // failure leaves parentless children instead, and every order child the cascade clears
            // has an orphan check on the database health card that reports and clears them.
            $db->setQuery(
                $db->createQuery()
                    ->delete($db->quoteName('#__j2commerce_orders'))
                    ->whereIn($db->quoteName('j2commerce_order_id'), array_keys($orderIds))
            )->execute();

            $survivors = array_map('intval', (array) $db->setQuery(
                $db->createQuery()
                    ->select($db->quoteName('j2commerce_order_id'))
                    ->from($db->quoteName('#__j2commerce_orders'))
                    ->whereIn($db->quoteName('j2commerce_order_id'), array_keys($orderIds))
            )->loadColumn());

            OrderCascadeHelper::purgeChildren($db, array_diff_key($orderIds, array_flip($survivors)), false);
        } catch (\Throwable $e) {
            $this->logTask(\sprintf('ERROR: %s', $e->getMessage()));
            return Status::KNOCKOUT;
        }

        $this->logTask(\sprintf('Successfully deleted %d abandoned order(s).', $count));

        return Status::OK;
    }

    private function processQueue(ExecuteTaskEvent $event): int
    {
        $params               = $event->getArgument('params');
        $queueType            = (string) ($params->queue_type ?? '');
        $batchSize            = (int) ($params->batch_size ?? 10);
        $releaseStaleMinutes  = (int) ($params->release_stale_minutes ?? 30);

        // Register j2commerce-group subscribers before dispatching to them below.
        PluginHelper::importPlugin('j2commerce');

        QueueHelper::releaseStale($releaseStaleMinutes);

        $items = QueueHelper::claimBatch($queueType ?: '', $batchSize);

        if (empty($items)) {
            $this->logTask('No pending queue items found.');
            return Status::OK;
        }

        $db        = $this->getDatabase();
        $startedAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $startMs   = (int) (microtime(true) * 1000);

        $logQueueType = $queueType ?: 'all';
        $logStatus    = 'running';
        $itemsTotal   = \count($items);

        $query = $db->createQuery()
            ->insert($db->quoteName('#__j2commerce_queue_logs'))
            ->columns($db->quoteName(['queue_type', 'started_at', 'status', 'items_total']))
            ->values(':queue_type, :started_at, :status, :items_total')
            ->bind(':queue_type', $logQueueType)
            ->bind(':started_at', $startedAt)
            ->bind(':status', $logStatus)
            ->bind(':items_total', $itemsTotal, ParameterType::INTEGER);

        $db->setQuery($query)->execute();
        $logId = (int) $db->insertid();

        $success  = 0;
        $failed   = 0;
        $skipped  = 0;
        $details  = [];

        $dispatcher = Factory::getApplication()->getDispatcher();

        foreach ($items as $item) {
            $queueId = (int) $item->j2commerce_queue_id;

            $processEvent = new GenericEvent('onJ2CommerceQueueProcess', ['queue' => $item, 'item' => $item]);
            $dispatcher->dispatch('onJ2CommerceQueueProcess', $processEvent);

            $currentItem = QueueHelper::getQueueById($queueId);

            if ($currentItem === null || \in_array($currentItem->status, ['completed', 'failed', 'dead'], true)) {
                if ($currentItem !== null && $currentItem->status === 'completed') {
                    $success++;
                } else {
                    $failed++;
                }

                $details[] = ['id' => $queueId, 'status' => $currentItem->status ?? 'deleted'];
                continue;
            }

            // A handler that put the item back to 'pending' with a future next_attempt_at rescheduled it; keep that.
            if ($currentItem->status === 'pending'
                && (string) $currentItem->next_attempt_at > (new \DateTimeImmutable())->format('Y-m-d H:i:s')) {
                $skipped++;
                $details[] = ['id' => $queueId, 'status' => 'skipped', 'error' => 'Rescheduled by its handler', 'note' => 'Rescheduled by its handler until ' . $currentItem->next_attempt_at];
                continue;
            }

            // Nobody handled it (the responsible plugin is disabled/absent). Release it back to
            // the queue untouched rather than failing it — failing would burn an attempt and
            // eventually mark it 'dead', silently destroying valid queued work.
            QueueHelper::release($queueId, QueueHelper::unhandledCooldown((string) $item->created_on));
            $skipped++;
            $details[] = ['id' => $queueId, 'status' => 'skipped', 'error' => 'No handler processed this item (released)', 'note' => 'No handler processed this item (released)'];
        }

        $endMs       = (int) (microtime(true) * 1000);
        $durationMs  = $endMs - $startMs;
        $finishedAt  = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $finalStatus = 'completed';
        $detailsJson = json_encode($details);

        $query = $db->createQuery()
            ->update($db->quoteName('#__j2commerce_queue_logs'))
            ->set($db->quoteName('finished_at') . ' = :finished_at')
            ->set($db->quoteName('duration_ms') . ' = :duration_ms')
            ->set($db->quoteName('items_total') . ' = :items_total')
            ->set($db->quoteName('items_success') . ' = :items_success')
            ->set($db->quoteName('items_failed') . ' = :items_failed')
            ->set($db->quoteName('items_skipped') . ' = :items_skipped')
            ->set($db->quoteName('status') . ' = :status')
            ->set($db->quoteName('details') . ' = :details')
            ->where($db->quoteName('j2commerce_queue_log_id') . ' = :log_id')
            ->bind(':finished_at', $finishedAt)
            ->bind(':duration_ms', $durationMs, ParameterType::INTEGER)
            ->bind(':items_total', $itemsTotal, ParameterType::INTEGER)
            ->bind(':items_success', $success, ParameterType::INTEGER)
            ->bind(':items_failed', $failed, ParameterType::INTEGER)
            ->bind(':items_skipped', $skipped, ParameterType::INTEGER)
            ->bind(':status', $finalStatus)
            ->bind(':details', $detailsJson)
            ->bind(':log_id', $logId, ParameterType::INTEGER);

        $db->setQuery($query)->execute();

        // Completed rows are left in place: retention is owned solely by cleanupQueueLogs, which
        // honours purge_completed_queue_days. Deleting them here pre-empted that window entirely.
        $this->logTask(\sprintf(
            'Processed %d item(s): %d success, %d failed, %d skipped. Duration: %dms.',
            $itemsTotal,
            $success,
            $failed,
            $skipped,
            $durationMs
        ));

        return Status::OK;
    }

    private function cleanupQueueLogs(ExecuteTaskEvent $event): int
    {
        $params                   = $event->getArgument('params');
        // min="1" is render-only and the int filter keeps a leading minus; a 0 or negative value
        // would put the cutoff at or past now and match the whole log table.
        $olderThanDays            = max(1, (int) ($params->older_than_days ?? 90));
        $purgeCompletedQueueDays  = (int) ($params->purge_completed_queue_days ?? 30);
        $dryRun                   = (int) ($params->dry_run ?? 1);

        $db        = $this->getDatabase();
        $logCutoff = (new \DateTimeImmutable("now -{$olderThanDays} days", new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_queue_logs'))
            ->where($db->quoteName('created_on') . ' < :log_cutoff')
            ->bind(':log_cutoff', $logCutoff);
        $logCount = (int) $db->setQuery($query)->loadResult();

        $queueCount = QueueHelper::countCompleted($purgeCompletedQueueDays);

        $this->logTask(\sprintf(
            '%s %d log entries older than %d days and %d completed queue items older than %d days.',
            $dryRun ? '[DRY RUN] Would delete' : 'Deleting',
            $logCount,
            $olderThanDays,
            $queueCount,
            $purgeCompletedQueueDays
        ));

        if ($dryRun) {
            $this->logTask('Dry run complete. No records were deleted.');
            return Status::OK;
        }

        $db->setQuery(
            $db->createQuery()
                ->delete($db->quoteName('#__j2commerce_queue_logs'))
                ->where($db->quoteName('created_on') . ' < :log_cutoff')
                ->bind(':log_cutoff', $logCutoff)
        )->execute();

        $queueDeleted = QueueHelper::purgeCompleted($purgeCompletedQueueDays);

        $this->logTask(\sprintf(
            'Deleted %d log entries and %d completed queue items.',
            $logCount,
            $queueDeleted
        ));

        return Status::OK;
    }

    private function updateCurrencyRates(ExecuteTaskEvent $event): int
    {
        if (!ConfigHelper::isCurrencyAutoUpdateEnabled()) {
            $this->logTask('Automatic currency updates are disabled in the component options.');
            return Status::NO_RUN;
        }

        PluginHelper::importPlugin('j2commerce');

        $dispatcher  = Factory::getApplication()->getDispatcher();
        $updateEvent = new GenericEvent('onJ2CommerceUpdateCurrencies', []);
        $dispatcher->dispatch('onJ2CommerceUpdateCurrencies', $updateEvent);

        $result = $updateEvent->getArgument('result', null);

        if ($result === null) {
            $this->logTask('Currency updater plugin is not enabled or did not respond.');
            return Status::NO_RUN;
        }

        $this->logTask(\sprintf(
            'Updated %d rate(s), %d failed. %s',
            $result['updated'],
            $result['failed'],
            !empty($result['errors']) ? 'Errors: ' . implode('; ', $result['errors']) : ''
        ));

        return $result['failed'] > 0 && $result['updated'] === 0
            ? Status::KNOCKOUT
            : Status::OK;
    }

    private function scheduledTick(ExecuteTaskEvent $event): int
    {
        $params  = $event->getArgument('params');
        $context = trim((string) ($params->context ?? ''));

        // Register j2commerce-group subscribers before dispatching to them below. The console
        // application never fires onAfterInitialise, so nothing else imports the group under cron.
        PluginHelper::importPlugin('j2commerce');

        $dispatcher = Factory::getApplication()->getDispatcher();
        $listeners  = $dispatcher->getListeners('onJ2CommerceScheduledTick');

        if (empty($listeners)) {
            $this->logTask('No subscribers listening for onJ2CommerceScheduledTick.');
            return Status::NO_RUN;
        }

        $tick   = new GenericEvent('onJ2CommerceScheduledTick', ['context' => $context, 'params' => $params]);
        $ran    = 0;
        $failed = 0;

        // Invoked one listener at a time rather than through dispatch() so a subscriber that
        // throws cannot abort the tick for the ones queued behind it.
        foreach ($listeners as $listener) {
            try {
                $listener($tick);
                $ran++;
            } catch (\Throwable $e) {
                $failed++;
                $this->logTask(\sprintf('Subscriber failed: %s', $e->getMessage()));
            }
        }

        $this->logTask(\sprintf(
            'Scheduled tick%s: %d subscriber(s) ran, %d failed.',
            $context !== '' ? ' (context: ' . $context . ')' : '',
            $ran,
            $failed
        ));

        return $ran === 0 ? Status::KNOCKOUT : Status::OK;
    }

    private function cleanupOrderUploads(ExecuteTaskEvent $event): int
    {
        $params           = $event->getArgument('params');
        $cleanupMode      = (string) ($params->cleanup_mode ?? 'both');
        $statusIds        = array_values(array_filter(array_map('intval', (array) ($params->status_ids ?? []))));
        $retentionDays    = max(1, (int) ($params->retention_days ?? 30));
        $tmpRetentionDays = max(1, (int) ($params->tmp_retention_days ?? 7));
        $deleteDbRows     = (int) ($params->delete_db_rows ?? 0);
        $dryRun           = (int) ($params->dry_run ?? 1);

        $db   = $this->getDatabase();
        $root = ConfigHelper::getAttachmentAbsolutePath();

        if ($root === null) {
            $this->logTask('Attachment root unavailable — aborting.');
            return Status::KNOCKOUT;
        }

        $candidates = [];

        if ($cleanupMode === 'both' || $cleanupMode === 'attached') {
            if (empty($statusIds)) {
                $this->logTask('Skipping attached-uploads sweep — no statuses selected.');
            } else {
                $cutoff = (new \DateTimeImmutable("now -{$retentionDays} days", new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

                $query = $db->createQuery()
                    ->select($db->quoteName(['u.j2commerce_upload_id', 'u.saved_name', 'u.order_id', 'u.cart_id', 'u.status']))
                    ->from($db->quoteName('#__j2commerce_uploads', 'u'))
                    ->innerJoin(
                        $db->quoteName('#__j2commerce_orders', 'o')
                        . ' ON ' . $db->quoteName('o.order_id') . ' = ' . $db->quoteName('u.order_id')
                    )
                    ->where($db->quoteName('u.status') . ' = ' . $db->quote('attached'))
                    ->whereIn($db->quoteName('o.order_state_id'), $statusIds, ParameterType::INTEGER)
                    ->where($db->quoteName('o.modified_on') . ' < :cutoff')
                    ->bind(':cutoff', $cutoff);

                $candidates = array_merge($candidates, $db->setQuery($query)->loadObjectList() ?: []);
            }
        }

        if ($cleanupMode === 'both' || $cleanupMode === 'orphaned') {
            $now       = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
            $tmpCutoff = (new \DateTimeImmutable("now -{$tmpRetentionDays} days", new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

            $query = $db->createQuery()
                ->select($db->quoteName(['j2commerce_upload_id', 'saved_name', 'order_id', 'cart_id', 'status']))
                ->from($db->quoteName('#__j2commerce_uploads'))
                ->where($db->quoteName('status') . ' = ' . $db->quote('pending'))
                ->extendWhere(
                    'AND',
                    [
                        $db->quoteName('expires_on') . ' IS NOT NULL AND ' . $db->quoteName('expires_on') . ' < :now',
                        $db->quoteName('created_on') . ' < :tmpCutoff',
                    ],
                    'OR'
                )
                ->bind(':now', $now)
                ->bind(':tmpCutoff', $tmpCutoff);

            $candidates = array_merge($candidates, $db->setQuery($query)->loadObjectList() ?: []);
        }

        if (empty($candidates)) {
            $this->logTask('No upload rows matched cleanup criteria.');
            return Status::OK;
        }

        $deleted  = 0;
        $skipped  = 0;
        $failed   = 0;
        $rootReal = realpath($root);

        foreach ($candidates as $row) {
            $status    = (string) $row->status;
            $savedName = (string) $row->saved_name;
            $bucket    = $status === 'attached'
                ? 'orders/' . (string) ($row->order_id ?? '')
                : 'tmp/' . (int) ($row->cart_id ?? 0);
            $candidatePath = $root . '/' . $bucket . '/' . $savedName;
            $realPath      = realpath($candidatePath);

            if ($realPath === false) {
                // File already gone — sync the DB row in real runs.
                $skipped++;
                if (!$dryRun) {
                    $this->markUploadDeleted($db, (int) $row->j2commerce_upload_id, $deleteDbRows);
                }
                continue;
            }

            if (!str_starts_with($realPath, $rootReal . \DIRECTORY_SEPARATOR)) {
                $this->logTask(\sprintf('SKIP path escape: upload #%d -> %s', (int) $row->j2commerce_upload_id, $realPath));
                $skipped++;
                continue;
            }

            if ($dryRun) {
                $this->logTask(\sprintf('[DRY RUN] would delete upload #%d at %s', (int) $row->j2commerce_upload_id, $realPath));
                continue;
            }

            if (!@unlink($realPath)) {
                $failed++;
                continue;
            }

            $this->markUploadDeleted($db, (int) $row->j2commerce_upload_id, $deleteDbRows);
            $deleted++;
        }

        $this->logTask(\sprintf(
            '%s mode=%s candidates=%d deleted=%d skipped=%d failed=%d (delete_db_rows=%d, retention=%dd, tmp_retention=%dd)',
            $dryRun ? '[DRY RUN]' : 'Done.',
            $cleanupMode,
            \count($candidates),
            $deleted,
            $skipped,
            $failed,
            $deleteDbRows,
            $retentionDays,
            $tmpRetentionDays
        ));

        return $failed > 0 && $deleted === 0 ? Status::KNOCKOUT : Status::OK;
    }

    private function markUploadDeleted(\Joomla\Database\DatabaseInterface $db, int $uploadId, int $deleteDbRows): void
    {
        if ($deleteDbRows) {
            $query = $db->createQuery()
                ->delete($db->quoteName('#__j2commerce_uploads'))
                ->where($db->quoteName('j2commerce_upload_id') . ' = :pk')
                ->bind(':pk', $uploadId, ParameterType::INTEGER);
        } else {
            $now   = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
            $query = $db->createQuery()
                ->update($db->quoteName('#__j2commerce_uploads'))
                ->set($db->quoteName('status') . ' = ' . $db->quote('deleted'))
                ->set($db->quoteName('modified_on') . ' = :modOn')
                ->where($db->quoteName('j2commerce_upload_id') . ' = :pk')
                ->bind(':modOn', $now)
                ->bind(':pk', $uploadId, ParameterType::INTEGER);
        }

        try {
            $db->setQuery($query)->execute();
        } catch (\Throwable $e) {
            $this->logTask(\sprintf('DB update failed for upload #%d: %s', $uploadId, $e->getMessage()));
        }
    }
}
