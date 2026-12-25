<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Administrator\Controller;

\defined('_JEXEC') or die;

use J2Commerce\Component\J2commerce\Administrator\Helper\QueueHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\AdminController;
use Joomla\CMS\Plugin\PluginHelper as JoomlaPluginHelper;
use Joomla\CMS\Router\Route;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Event\Event as GenericEvent;

class QueuesController extends AdminController
{
    use WriteAccessTrait;

    /** Mirrors the default on plugins/task/j2commerce/forms/cleanupQueueLogs.xml. */
    private const DEFAULT_COMPLETED_RETENTION_DAYS = 30;

    protected string $writeAction = 'j2commerce.editsetup';

    protected $text_prefix = 'COM_J2COMMERCE';

    public function getModel($name = 'Queue', $prefix = 'Administrator', $config = ['ignore_request' => true])
    {
        return parent::getModel($name, $prefix, $config);
    }

    public function retryFailed(): bool
    {
        $this->checkToken();

        if (!$this->app->getIdentity()->authorise('core.edit.state', 'com_j2commerce')) {
            $this->app->enqueueMessage(Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');
            $this->setRedirect(Route::_('index.php?option=com_j2commerce&view=queues', false));
            return false;
        }

        $cid = (array) $this->input->get('cid', [], 'int');
        $cid = array_filter($cid);

        if (empty($cid)) {
            $this->app->enqueueMessage(Text::_('JLIB_HTML_PLEASE_MAKE_A_SELECTION_FROM_THE_LIST'), 'warning');
            $this->setRedirect(Route::_('index.php?option=com_j2commerce&view=queues', false));
            return false;
        }

        $count = QueueHelper::retryItems($cid);
        $this->app->enqueueMessage(Text::sprintf('COM_J2COMMERCE_QUEUE_N_ITEMS_RETRIED', $count));
        $this->setRedirect(Route::_('index.php?option=com_j2commerce&view=queues', false));
        return true;
    }

    public function purgeCompleted(): bool
    {
        $this->checkToken();

        if (!$this->app->getIdentity()->authorise('core.delete', 'com_j2commerce')) {
            $this->app->enqueueMessage(Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');
            $this->setRedirect(Route::_('index.php?option=com_j2commerce&view=queues', false));
            return false;
        }

        $count = QueueHelper::purgeCompleted($this->getCompletedRetentionDays());
        $this->app->enqueueMessage(Text::sprintf('COM_J2COMMERCE_QUEUE_N_ITEMS_PURGED', $count));
        $this->setRedirect(Route::_('index.php?option=com_j2commerce&view=queues', false));
        return true;
    }

    /** Reads the cleanupQueueLogs task's own window so the manual purge matches the scheduled one. */
    private function getCompletedRetentionDays(): int
    {
        $db   = Factory::getContainer()->get(DatabaseInterface::class);
        $type = 'j2commerce.cleanupQueueLogs';

        $params = $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__scheduler_tasks'))
                ->where($db->quoteName('type') . ' = :type')
                ->where($db->quoteName('state') . ' <> -2')
                ->order($db->quoteName('id') . ' ASC')
                ->bind(':type', $type),
            0,
            1
        )->loadResult();

        $decoded = json_decode((string) $params, true);
        $days    = \is_array($decoded) ? (int) ($decoded['purge_completed_queue_days'] ?? 0) : 0;

        return $days > 0 ? $days : self::DEFAULT_COMPLETED_RETENTION_DAYS;
    }

    public function purgeDead(): bool
    {
        $this->checkToken();

        if (!$this->app->getIdentity()->authorise('core.delete', 'com_j2commerce')) {
            $this->app->enqueueMessage(Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');
            $this->setRedirect(Route::_('index.php?option=com_j2commerce&view=queues', false));
            return false;
        }

        $count = QueueHelper::purgeDead();
        $this->app->enqueueMessage(Text::sprintf('COM_J2COMMERCE_QUEUE_N_ITEMS_PURGED', $count));
        $this->setRedirect(Route::_('index.php?option=com_j2commerce&view=queues', false));
        return true;
    }

    public function processNow(): bool
    {
        $this->checkToken();

        if (!$this->app->getIdentity()->authorise('core.edit.state', 'com_j2commerce')) {
            $this->app->enqueueMessage(Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');
            $this->setRedirect(Route::_('index.php?option=com_j2commerce&view=queues', false));
            return false;
        }

        $cid       = array_filter((array) $this->input->get('cid', [], 'int'));
        $filters   = $this->input->get('filter', [], 'array');
        $queueType = trim($filters['queue_type'] ?? '');

        if ($queueType === '') {
            $queueType = $this->app->getUserState('com_j2commerce.queues.filter.queue_type', '');
        }

        $redirectUrl = Route::_(
            'index.php?option=com_j2commerce&view=queues'
            . ($queueType !== '' ? '&filter_queue_type=' . rawurlencode($queueType) : ''),
            false
        );

        QueueHelper::releaseStale(30);

        // A checkbox selection means "process exactly these rows now" (backoff ignored). With no
        // selection the button falls back to draining the next due batch of the filtered type.
        if (!empty($cid)) {
            $items        = QueueHelper::claimByIds($cid);
            $logQueueType = $queueType !== '' ? $queueType : 'selected';
        } elseif ($queueType !== '') {
            $items        = QueueHelper::claimBatch($queueType, 10);
            $logQueueType = $queueType;
        } else {
            $this->app->enqueueMessage(Text::_('COM_J2COMMERCE_QUEUE_NO_QUEUE_TYPE_SELECTED'), 'warning');
            $this->setRedirect(Route::_('index.php?option=com_j2commerce&view=queues', false));
            return false;
        }

        if (empty($items)) {
            $this->app->enqueueMessage(Text::sprintf('COM_J2COMMERCE_QUEUE_NO_PENDING_ITEMS', $logQueueType), 'info');
            $this->setRedirect($redirectUrl);
            return true;
        }

        $db         = Factory::getContainer()->get(DatabaseInterface::class);
        $startedAt  = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $startMs    = (int) (microtime(true) * 1000);
        $logStatus  = 'running';
        $itemsTotal = \count($items);

        $query = $db->getQuery(true)
            ->insert($db->quoteName('#__j2commerce_queue_logs'))
            ->columns($db->quoteName(['queue_type', 'started_at', 'status', 'items_total']))
            ->values(':queue_type, :started_at, :status, :items_total')
            ->bind(':queue_type', $logQueueType)
            ->bind(':started_at', $startedAt)
            ->bind(':status', $logStatus)
            ->bind(':items_total', $itemsTotal, ParameterType::INTEGER);

        $db->setQuery($query)->execute();
        $logId = (int) $db->insertid();

        JoomlaPluginHelper::importPlugin('j2commerce');

        $dispatcher = $this->app->getDispatcher();
        $success    = 0;
        $failed     = 0;
        $skipped    = 0;
        $details    = [];

        foreach ($items as $item) {
            $queueId      = (int) $item->j2commerce_queue_id;
            $processEvent = new GenericEvent('onJ2CommerceQueueProcess', ['queue' => $item, 'item' => $item]);
            $dispatcher->dispatch('onJ2CommerceQueueProcess', $processEvent);

            $currentItem = QueueHelper::getQueueById($queueId);

            if ($currentItem === null || \in_array($currentItem->status, ['completed', 'failed', 'dead'], true)) {
                if ($currentItem !== null && $currentItem->status === 'completed') {
                    $success++;
                } else {
                    $failed++;
                }

                $detail = [
                    'id'          => $queueId,
                    'status'      => $currentItem->status ?? 'deleted',
                    'relation_id' => $currentItem->relation_id ?? '',
                    'item_type'   => $currentItem->item_type ?? '',
                ];

                if (!empty($currentItem->error_message)) {
                    $detail['error'] = $currentItem->error_message;
                }

                $details[] = $detail;
                continue;
            }

            // A handler that put the item back to 'pending' with a future next_attempt_at rescheduled it; keep that.
            if ($currentItem->status === 'pending'
                && (string) $currentItem->next_attempt_at > (new \DateTimeImmutable())->format('Y-m-d H:i:s')) {
                $skipped++;
                $details[] = [
                    'id'          => $queueId,
                    'status'      => 'skipped',
                    'relation_id' => $item->relation_id ?? '',
                    'item_type'   => $item->item_type ?? '',
                    'error'       => 'Rescheduled by its handler',
                    'note'        => 'Rescheduled by its handler until ' . $currentItem->next_attempt_at,
                ];
                continue;
            }

            // Nobody handled it (the responsible plugin is disabled/absent). Release it back to
            // the queue untouched rather than failing it — failing would burn an attempt and
            // eventually mark it 'dead', silently destroying valid queued work.
            QueueHelper::release($queueId, QueueHelper::unhandledCooldown((string) $item->created_on));
            $skipped++;
            $details[] = [
                'id'          => $queueId,
                'status'      => 'skipped',
                'relation_id' => $item->relation_id ?? '',
                'item_type'   => $item->item_type ?? '',
                'error'       => 'No handler processed this item (released)',
                'note'        => 'No handler processed this item (released)',
            ];
        }

        $endMs       = (int) (microtime(true) * 1000);
        $durationMs  = $endMs - $startMs;
        $finishedAt  = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $finalStatus = 'completed';
        $detailsJson = json_encode($details);

        $query = $db->getQuery(true)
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

        // Completed rows are left in place: retention is owned solely by the cleanupQueueLogs
        // task, which honours purge_completed_queue_days. Deleting them here pre-empted it.
        $this->app->enqueueMessage(
            Text::sprintf('COM_J2COMMERCE_QUEUE_PROCESS_SUMMARY', $success, $failed, $skipped),
            $failed > 0 ? 'warning' : 'message'
        );

        if ($failed > 0) {
            $this->app->enqueueMessage(Text::_('COM_J2COMMERCE_QUEUE_PROCESS_SEE_LOGS'), 'info');
        }

        $this->setRedirect($redirectUrl);
        return true;
    }
}
