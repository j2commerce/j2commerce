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

use J2Commerce\Component\J2commerce\Administrator\Exception\UserFacingException;
use J2Commerce\Component\J2commerce\Administrator\Helper\CurrencyHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\EmailHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2htmlHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderHistoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderPayGrantHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderPaymentHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderRecordedPaymentHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderStatusHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderTransactionHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\PackingSlipHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\PaymentRuleHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ProductHelper;
use Joomla\CMS\Date\Date;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\FormController;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Order item controller class.
 *
 * Handles single-item operations: view, edit status, add notes.
 * Orders are typically view-only after creation (cannot be edited like regular entities).
 *
 * @since  6.0.7
 */
class OrderController extends FormController
{
    protected $option = 'com_j2commerce';

    protected $view_item = 'order';

    protected $view_list = 'orders';

    protected $text_prefix = 'COM_J2COMMERCE';

    public function edit($key = null, $urlVar = 'id')
    {
        return parent::edit($key, $urlVar);
    }

    /**
     * Toolbar Save/Apply for the order edit layout. Routes through the same
     * persistence as the AJAX endpoints (the generic jform/Table path cannot
     * persist item lines or shipping details).
     */
    public function save($key = null, $urlVar = 'id')
    {
        $this->checkToken();

        $orderId = $this->input->getInt('id', 0);
        $editUrl = Route::_('index.php?option=com_j2commerce&view=order&layout=edit&id=' . $orderId, false);
        $listUrl = Route::_('index.php?option=com_j2commerce&view=orders', false);

        if (!$this->app->getIdentity()->authorise('core.edit', 'com_j2commerce')
            || !J2CommerceHelper::canAccess('j2commerce.editorders')
        ) {
            $this->setRedirect($listUrl, Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

            return false;
        }

        $model = $this->getModel();
        $order = $orderId > 0 ? $model->getItem($orderId) : null;

        if (!$order || empty($order->order_id)) {
            $this->setRedirect($listUrl, Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'), 'error');

            return false;
        }

        try {
            $jform = $this->input->post->get('jform', [], 'array');
            $qty   = $this->input->post->get('orderitem_qty', [], 'array');
            $price = $this->input->post->get('orderitem_price_edit', [], 'array');

            $model->saveOrderEditData($orderId, $jform);

            if ($model->paymentTypeWasKept()) {
                $this->app->enqueueMessage(Text::_('COM_J2COMMERCE_ORDER_PAYMENT_TYPE_NOT_CHANGED'), 'warning');
            }

            if (!empty($qty) || !empty($price)) {
                $model->updateOrderItemLines($order->order_id, $qty, $price, $model->isStockCommitted($order));
            }

            $model->recalculateOrderTotals($order->order_id);

            $notify    = $this->input->post->getInt('notify_customer', 0) === 1;
            $newStatus = $this->input->post->getInt('order_state_id', 0);

            if ($newStatus > 0 && $newStatus !== (int) $order->order_state_id) {
                // A status change writes its own history + fires the status event and
                // (when notifying) sends its own notification, so don't also fire a plain one.
                if (!$model->updateOrderStatus($orderId, $newStatus, $notify, '', true, true)) {
                    $this->app->enqueueMessage(
                        implode("\n", $model->getErrors()) ?: Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED'),
                        'warning'
                    );
                }
            } elseif ($notify) {
                $model->sendOrderNotification($order->order_id, true, false);
            }

            // Attribution: who edited this order from the admin editor. Written on
            // the deliberate toolbar Save only — the per-tab AJAX saves would spam.
            $actingUser = $this->app->getIdentity();
            $model->addAdminNote(
                (string) $order->order_id,
                $newStatus > 0 ? $newStatus : (int) $order->order_state_id,
                Text::sprintf('COM_J2COMMERCE_ORDER_EDITED_BY_ADMIN', (string) $actingUser->name),
                'system_note'
            );

            // Actions log — fire-and-forget; logging must never break saving.
            try {
                \Joomla\CMS\Plugin\PluginHelper::importPlugin('actionlog');
                $this->app->getDispatcher()->dispatch(
                    'onJ2CommerceAfterAdminOrderEdit',
                    new \Joomla\Event\Event('onJ2CommerceAfterAdminOrderEdit', [
                        (string) $order->order_id,
                        $orderId,
                        (int) $actingUser->id,
                    ])
                );
            } catch (\Throwable $e) {
                // Ignore.
            }

            $this->setMessage(Text::_('COM_J2COMMERCE_ORDER_CHANGES_SAVED'));
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->app->enqueueMessage(Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED'), 'warning');
            $this->setRedirect($editUrl);

            return false;
        } catch (\Exception $e) {
            $this->app->enqueueMessage(UserFacingException::messageFor($e), 'warning');
            $this->setRedirect($editUrl);

            return false;
        }

        // Save & Close lands on the order VIEW (not the list) so the owner sees
        // the result of their edit; Apply stays on the editor.
        $viewUrl = Route::_('index.php?option=com_j2commerce&view=order&layout=view&id=' . $orderId, false);
        $this->setRedirect($this->getTask() === 'apply' ? $editUrl : $viewUrl);

        return true;
    }

    public function cancel($key = 'id')
    {
        return parent::cancel($key);
    }

    /**
     * Update order status from the single order view.
     *
     * @return  void
     *
     * @since   6.0.7
     */
    public function updatestatus(): void
    {
        $this->checkToken();

        // Same core.edit pair the AJAX twin and the toolbar Save enforce.
        if (!$this->app->getIdentity()->authorise('core.edit', 'com_j2commerce')
            || !J2CommerceHelper::canAccess('j2commerce.editorders')
        ) {
            $this->setRedirect(
                Route::_('index.php?option=com_j2commerce&view=orders', false),
                Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'),
                'error'
            );

            return;
        }

        $orderId  = $this->input->getInt('id', 0);
        $statusId = $this->input->post->getInt('order_state_id', 0);
        $notify   = $this->input->post->getInt('notify_customer', 0) === 1;
        $comment  = $this->input->post->getString('status_comment', '');

        try {
            if ($orderId < 1) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            if ($statusId < 1) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_NO_STATUS_SELECTED'));
            }

            $model = $this->getModel();

            if ($model->updateOrderStatus($orderId, $statusId, false, $comment, true, true)) {
                if ($notify) {
                    $order        = $model->getItem($orderId);
                    $notifyResult = $order && !empty($order->order_id)
                        ? $model->sendOrderNotification($order->order_id, true, true)
                        : ['customer_sent' => 0, 'errors' => []];

                    if (($notifyResult['customer_sent'] ?? 0) === 0) {
                        $reason = !empty($notifyResult['errors'])
                            ? implode('; ', $notifyResult['errors'])
                            : Text::_('COM_J2COMMERCE_NO_EMAIL_TEMPLATES_FOUND');

                        $this->app->enqueueMessage(
                            Text::sprintf('COM_J2COMMERCE_ORDER_STATUS_UPDATED_NO_CUSTOMER_EMAIL', $reason),
                            'warning'
                        );
                    } else {
                        $this->setMessage(Text::_('COM_J2COMMERCE_ORDER_STATUS_UPDATED'));
                    }
                } else {
                    $this->setMessage(Text::_('COM_J2COMMERCE_ORDER_STATUS_UPDATED'));
                }
            } else {
                $errors = $model->getErrors();
                throw new UserFacingException(implode("\n", $errors));
            }
        } catch (\Exception $e) {
            $this->app->enqueueMessage(UserFacingException::messageFor($e), 'warning');
        }

        $this->setRedirect(Route::_('index.php?option=com_j2commerce&view=order&layout=edit&id=' . $orderId, false));
    }

    /**
     * Add a note to order history.
     *
     * @return  void
     *
     * @since   6.0.7
     */
    public function addnote(): void
    {
        $this->checkToken();

        // Same core.edit pair the AJAX twin and the toolbar Save enforce.
        if (!$this->app->getIdentity()->authorise('core.edit', 'com_j2commerce')
            || !J2CommerceHelper::canAccess('j2commerce.editorders')
        ) {
            $this->setRedirect(
                Route::_('index.php?option=com_j2commerce&view=orders', false),
                Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'),
                'error'
            );

            return;
        }

        $orderId = $this->input->getInt('id', 0);
        $comment = $this->input->post->getString('order_note', '');
        $notify  = $this->input->post->getInt('notify_customer', 0) === 1;

        try {
            if ($orderId < 1) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            if (empty(trim($comment))) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_NOTE_REQUIRED'));
            }

            $model = $this->getModel();
            $order = $model->getItem($orderId);

            if (!$order || empty($order->order_id)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            if ($model->addOrderHistory($order->order_id, (int) $order->order_state_id, $notify, $comment)) {
                $this->setMessage(Text::_('COM_J2COMMERCE_ORDER_NOTE_ADDED'));
            } else {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_ADDING_NOTE'));
            }
        } catch (\Exception $e) {
            $this->app->enqueueMessage(UserFacingException::messageFor($e), 'warning');
        }

        $this->setRedirect(Route::_('index.php?option=com_j2commerce&view=order&layout=edit&id=' . $orderId, false));
    }

    private function sendJsonError(\Throwable $e): void
    {
        $this->sendJson(['success' => false, 'message' => UserFacingException::messageFor($e)]);
    }

    /** JSON exit for the AJAX tasks. close() is exit(), so the headers flush first. */
    private function sendJson(mixed $data): void
    {
        $this->app->setHeader('Content-Type', 'application/json; charset=utf-8');
        $this->app->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
        $this->app->setHeader('X-Content-Type-Options', 'nosniff', true);
        $this->app->sendHeaders();

        echo json_encode($data);
        $this->app->close();
    }

    public function ajaxSaveTracking(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $orderId    = $this->input->post->getInt('order_id', 0);
        $trackingId = $this->input->post->getString('tracking_id', '');

        try {
            if ($orderId < 1) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            // The model refuses an empty value because saving one also releases the label
            // claim. Say so here rather than letting it fall through to the generic save
            // failure, which would not tell the operator where a tracking number is cleared.
            if (trim($trackingId) === '') {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERR_TRACKING_NUMBER_REQUIRED'));
            }

            $model = $this->getModel();

            if ($model->saveTrackingNumber($orderId, $trackingId)) {
                $this->sendJson(['success' => true, 'message' => Text::_('COM_J2COMMERCE_TRACKING_NUMBER_SAVED')]);
            } else {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_SAVING_TRACKING'));
            }
        } catch (\Exception $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERR_GENERIC')]);
        }
    }

    public function ajaxUpdateStatus(): void
    {
        // The canonical order-edit gate: token, core.edit, and the editorders check the
        // non-AJAX twin and both Orders-list routes make. Calling it rather than repeating
        // it keeps this route from drifting away from the other sixteen again.
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $orderId  = $this->input->post->getInt('order_id', 0);
        $statusId = $this->input->post->getInt('order_state_id', 0);
        $notify   = $this->input->post->getInt('notify_customer', 0) === 1;

        try {
            if ($orderId < 1 || $statusId < 1) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            $model = $this->getModel();

            if (!$model->updateOrderStatus($orderId, $statusId, false, '', true, true)) {
                $errors = $model->getErrors();
                throw new UserFacingException(implode("\n", $errors));
            }

            $message     = Text::_('COM_J2COMMERCE_ORDER_STATUS_UPDATED');
            $messageType = 'success';

            if ($notify) {
                $order        = $model->getItem($orderId);
                $notifyResult = $order && !empty($order->order_id)
                    ? $model->sendOrderNotification($order->order_id, true, true)
                    : ['customer_sent' => 0, 'errors' => []];

                if (($notifyResult['customer_sent'] ?? 0) === 0) {
                    $reason      = !empty($notifyResult['errors'])
                        ? implode('; ', $notifyResult['errors'])
                        : Text::_('COM_J2COMMERCE_NO_EMAIL_TEMPLATES_FOUND');
                    $message     = Text::sprintf('COM_J2COMMERCE_ORDER_STATUS_UPDATED_NO_CUSTOMER_EMAIL', $reason);
                    $messageType = 'warning';
                }
            }

            $status = $this->getStatusInfo($statusId);

            $this->sendJson([
                'success'     => true,
                'message'     => $message,
                'messageType' => $messageType,
                'data'        => [
                    'statusName' => Text::_($status->orderstatus_name ?? ''),
                    'cssclass'   => J2htmlHelper::badgeClass($status->orderstatus_cssclass ?? 'badge text-bg-secondary'),
                ],
            ]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    public function ajaxResendEmail(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $orderId = $this->input->post->getInt('order_id', 0);

        try {
            if ($orderId < 1) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            $model = $this->getModel();
            $order = $model->getItem($orderId);

            if (!$order || empty($order->order_id)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            $result = $model->sendOrderNotification($order->order_id, true, true);

            if ($result['sent'] > 0) {
                $message = Text::sprintf('COM_J2COMMERCE_EMAILS_SENT_SUCCESSFULLY', $result['sent']);

                if (!empty($result['errors'])) {
                    $message .= ' (' . implode('; ', $result['errors']) . ')';
                }

                $this->sendJson(['success' => true, 'message' => $message]);
            } else {
                $errorMsg = !empty($result['errors'])
                    ? implode('; ', $result['errors'])
                    : Text::_('COM_J2COMMERCE_NO_EMAIL_TEMPLATES_FOUND');
                $this->sendJson(['success' => false, 'message' => $errorMsg]);
            }
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    public function ajaxAddNote(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $orderId = $this->input->post->getInt('order_id', 0);
        $note    = trim($this->input->post->getString('admin_note', ''));

        try {
            if ($orderId < 1) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            if ($note === '') {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_NOTE_REQUIRED'));
            }

            $model = $this->getModel();
            $order = $model->getItem($orderId);

            if (!$order || empty($order->order_id)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            if ($model->addAdminNote($order->order_id, (int) $order->order_state_id, $note)) {
                $this->sendJson(['success' => true, 'message' => Text::_('COM_J2COMMERCE_ORDER_NOTE_ADDED')]);
            } else {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_ADDING_NOTE'));
            }
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    public function ajaxDeleteNote(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $historyId = $this->input->post->getInt('history_id', 0);

        try {
            if ($historyId < 1) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            $model         = $this->getModel();
            $currentUserId = Factory::getApplication()->getIdentity()?->id ?? 0;

            if ($model->deleteAdminNote($historyId, $currentUserId)) {
                $this->sendJson(['success' => true, 'message' => Text::_('COM_J2COMMERCE_ORDER_NOTE_DELETED')]);
            } else {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_DELETING_NOTE'));
            }
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    public function ajaxGetHistory(): void
    {
        // A read, so it gates on vieworders — the same action View/Order/HtmlView.php uses to
        // withhold this exact data. core.edit is the wrong question to ask of a timeline.
        if (!$this->checkOrderViewAccess()) {
            return;
        }

        $orderId = $this->input->post->getInt('order_id', 0);
        $page    = max(1, $this->input->post->getInt('page', 1));
        // ?: 20 as the sibling at ajaxSearchProducts does — a 0 here would make the page-count
        // division throw a DivisionByZeroError, which is an Error and escapes the catch below.
        $limit   = (int) $this->app->get('list_limit', 20) ?: 20;
        $offset  = ($page - 1) * $limit;

        try {
            if ($orderId < 1) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            $model = $this->getModel();
            $order = $model->getItem($orderId);

            if (!$order || empty($order->order_id)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            $result     = $model->getOrderHistoryPaginated($order->order_id, $offset, $limit);
            $totalPages = $result['total'] > 0 ? (int) ceil($result['total'] / $limit) : 1;

            $componentParams = \Joomla\CMS\Component\ComponentHelper::getParams('com_j2commerce');
            $dateFormat      = $componentParams->get('date_format', 'Y-m-d');
            $timeFormat      = $componentParams->get('time_format', 'H:i:s');

            $items        = [];
            $historyItems = $result['items'];
            $firstKey     = array_key_first($historyItems);
            $lastKey      = array_key_last($historyItems);

            foreach ($historyItems as $i => $history) {
                $cssClass = $history->orderstatus_cssclass ?? 'badge text-bg-secondary';
                $keywords = ['success', 'info', 'primary', 'warning', 'danger'];
                $color    = 'secondary';
                foreach ($keywords as $kw) {
                    if (str_contains($cssClass, $kw)) {
                        $color = $kw;
                        break;
                    }
                }

                $comment = $history->comment ?? '';

                $params      = json_decode($history->params ?? '{}', true) ?: [];
                $isAdminNote = ($params['type'] ?? '') === 'admin_note';

                $iconEvent = J2CommerceHelper::plugin()->event(
                    'RenderOrderHistoryIcon',
                    ['order' => $order, 'historyItem' => $history, 'icon' => '']
                );
                $pluginIcon = J2CommerceHelper::sanitizeHistoryIconClass(
                    (string) $iconEvent->getArgument('icon', '')
                );

                $items[] = [
                    'id'               => (int) ($history->j2commerce_orderhistory_id ?? 0),
                    'orderstatus_name' => Text::_($history->orderstatus_name ?? 'Unknown'),
                    'order_state_id'   => (int) ($history->order_state_id ?? 0),
                    'color'            => $color,
                    'date'             => \Joomla\CMS\HTML\HTMLHelper::_('date', $history->created_on, $dateFormat),
                    'time'             => \Joomla\CMS\HTML\HTMLHelper::_('date', $history->created_on, $timeFormat),
                    'comment'          => $comment,
                    'createdBy'        => (int) ($history->created_by ?? 0),
                    'isFirst'          => ($offset === 0 && $i === $firstKey),
                    'isLast'           => ($i === $lastKey),
                    'isNotification'   => stripos($comment, 'notified with') !== false,
                    'isItemRemoved'    => stripos($comment, 'item removed') !== false,
                    'isAdminNote'      => $isAdminNote,
                    'pluginIcon'       => $pluginIcon,
                ];
            }

            $this->sendJson([
                'success'    => true,
                'items'      => $items,
                'page'       => $page,
                'totalPages' => $totalPages,
                'total'      => $result['total'],
            ]);
        } catch (\Exception $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERR_GENERIC')]);
        }
    }

    /** Render a single packing slip as a standalone HTML document. */
    public function packingSlip(): void
    {
        // Authorisation only, no token: this is a GET reached from an admin print link that carries none.
        if (!$this->requirePackingSlipAccess()) {
            return;
        }

        $orderId = $this->input->getInt('id', 0);

        if ($orderId < 1) {
            echo '<div class="alert alert-danger">' . Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND') . '</div>';
            $this->app->close();
            return;
        }

        $model = $this->getModel();
        $order = $model->getItem($orderId);

        if (!$order || empty($order->order_id)) {
            echo '<div class="alert alert-danger">' . Text::_('COM_J2COMMERCE_ORDER_MISMATCH') . '</div>';
            $this->app->close();
            return;
        }

        echo $this->renderPackingSlipHtml($order);
        $this->app->close();
    }

    /** Render multiple packing slips for checked orders (one per page). */
    public function printPackingSlips(): void
    {
        Session::checkToken('get') or Session::checkToken() or jexit(Text::_('JINVALID_TOKEN'));

        if (!$this->requirePackingSlipAccess()) {
            return;
        }

        $cid = $this->input->get('cid', [], 'array');
        $cid = array_map('intval', $cid);
        $cid = array_filter($cid, fn (int $id) => $id > 0);

        if (empty($cid)) {
            echo '<div class="alert alert-warning">' . Text::_('JGLOBAL_NO_ITEM_SELECTED') . '</div>';
            $this->app->close();
            return;
        }

        $model       = $this->getModel();
        $helper      = PackingSlipHelper::getInstance();
        $emailHelper = EmailHelper::getInstance();

        $slipBodies = [];
        $cssBlocks  = [];

        foreach ($cid as $id) {
            $order = $model->getItem($id);

            if (!$order || empty($order->order_id)) {
                continue;
            }

            // The batch can span orders that match different templates, so collect the CSS of
            // every matched record rather than assuming one stylesheet covers all of them.
            $css = trim((string) ($helper->getSelectedTemplate($order)?->custom_css ?? ''));

            if ($css !== '' && !\in_array($css, $cssBlocks, true)) {
                $cssBlocks[] = $css;
            }

            $packingSlipHtml = $helper->getFormattedPackingSlip($order, 'admin');

            // Extract <style> blocks from each slip. The closing pattern is a best effort at the
            // element boundary, not the tokenizer's exact rule.
            $slipBodies[] = preg_replace('#<style\b[^>]*>.*?</\s*style\b[^>]*>#si', '', $packingSlipHtml) ?? '';
        }

        if (empty($slipBodies)) {
            echo '<div class="alert alert-warning">' . Text::_('COM_J2COMMERCE_ORDER_MISMATCH') . '</div>';
            $this->app->close();
            return;
        }

        // Get extracted styles from the first slip's template (they're all the same template)
        $firstOrder      = $model->getItem($cid[0]);
        $extractedStyles = '';

        if ($firstOrder && !empty($firstOrder->order_id)) {
            $fullHtml = $helper->getFormattedPackingSlip($firstOrder, 'admin');
            preg_replace_callback(
                '#<style\b[^>]*>(.*?)</\s*style\b[^>]*>#si',
                function (array $m) use (&$extractedStyles): string {
                    $extractedStyles .= $m[1] . "\n";
                    return '';
                },
                $fullHtml
            );
        }

        $body      = implode("\n<div style=\"page-break-before: always;\"></div>\n", $slipBodies);
        $customCss = implode("\n", $cssBlocks);

        // custom_css is stored with filter="raw" and the extracted blocks come from the template
        // body, so both reach this element unfiltered. CSS has no syntax that needs "<", and
        // dropping a character cannot spell it again, so the combined text cannot end the element
        // or open a tag. Removing only "</style" is single-pass and can be reassembled around.
        $safeCss = str_replace('<', '', $extractedStyles . "\n" . $customCss);

        $html = '<!DOCTYPE html><html><head>'
            . '<meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<title>' . Text::_('COM_J2COMMERCE_PRINT_PACKING_SLIPS') . '</title>'
            . '<style>'
            . 'body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;margin:0;padding:20px;color:#333;background:#f8fafc;-webkit-print-color-adjust:exact;print-color-adjust:exact;}'
            . 'table{border-collapse:collapse;border-spacing:0;}img{max-width:100%;height:auto;border:0;}'
            . '.no-print{margin-bottom:20px;display:flex;gap:8px;justify-content:center;align-items:center;}'
            . '.no-print button{padding:10px 24px;border:1px solid #d1d5db;border-radius:6px;background:#fff;color:#333;cursor:pointer;font-size:14px;font-family:inherit;line-height:1.5;-webkit-appearance:none;appearance:none;}'
            . '.no-print button:hover{background:#f3f4f6;}'
            . $safeCss
            . '@media print{.no-print{display:none!important;}body{margin:0;padding:0;background:#fff;}*{-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important;color-adjust:exact!important;}}'
            . '</style>'
            . '</head><body>'
            . '<div class="no-print">'
            . '<button onclick="window.print()">' . Text::_('COM_J2COMMERCE_PRINT') . '</button>'
            . '<button onclick="window.close()">' . Text::_('JCLOSE') . '</button>'
            . '<span style="color:#6b7280;font-size:14px;">' . Text::sprintf('COM_J2COMMERCE_PRINT_PACKING_SLIPS_COUNT', \count($slipBodies)) . '</span>'
            . '</div>'
            . $body
            . '<script>window.onload=function(){window.print();};</script>'
            . '</body></html>';

        header('Content-Type: text/html; charset=utf-8');
        echo $html;
        $this->app->close();
    }

    /** Render a complete standalone HTML packing slip for a single order. */
    private function renderPackingSlipHtml(object $order): string
    {
        $helper          = PackingSlipHelper::getInstance();
        $packingSlipHtml = $helper->getFormattedPackingSlip($order, 'admin');

        // The closing pattern is a best effort at the element boundary, not the tokenizer's
        // exact rule; whatever it leaves behind is neutralised with the CSS below.
        $extractedStyles = '';
        $bodyHtml        = preg_replace_callback(
            '#<style\b[^>]*>(.*?)</\s*style\b[^>]*>#si',
            function (array $m) use (&$extractedStyles): string {
                $extractedStyles .= $m[1] . "\n";
                return '';
            },
            $packingSlipHtml
        );

        $customCss = trim((string) ($helper->getSelectedTemplate($order)?->custom_css ?? ''));

        // custom_css is stored with filter="raw" and the extracted blocks come from the template
        // body, so both reach this element unfiltered. CSS has no syntax that needs "<", and
        // dropping a character cannot spell it again, so the combined text cannot end the element
        // or open a tag. Removing only "</style" is single-pass and can be reassembled around.
        $safeCss = str_replace('<', '', $extractedStyles . "\n" . $customCss);

        return '<!DOCTYPE html><html><head>'
            . '<meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<title>' . Text::sprintf('COM_J2COMMERCE_PACKING_SLIP_TITLE', htmlspecialchars($order->order_id)) . '</title>'
            . '<style>'
            . 'body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue",Arial,sans-serif;margin:0;padding:20px;color:#333;background:#f8fafc;-webkit-print-color-adjust:exact;print-color-adjust:exact;}'
            . 'table{border-collapse:collapse;border-spacing:0;}img{max-width:100%;height:auto;border:0;}'
            . '.no-print{margin-bottom:20px;display:flex;gap:8px;justify-content:center;}'
            . '.no-print button{padding:10px 24px;border:1px solid #d1d5db;border-radius:6px;background:#fff;color:#333;cursor:pointer;font-size:14px;font-family:inherit;line-height:1.5;-webkit-appearance:none;appearance:none;}'
            . '.no-print button:hover{background:#f3f4f6;}'
            . $safeCss
            . '@media print{.no-print{display:none!important;}body{margin:0;padding:0;background:#fff;}*{-webkit-print-color-adjust:exact!important;print-color-adjust:exact!important;color-adjust:exact!important;}}'
            . '</style>'
            . '</head><body>'
            . '<div class="no-print">'
            . '<button onclick="window.print()">' . Text::_('COM_J2COMMERCE_PRINT') . '</button>'
            . '<button onclick="window.close()">' . Text::_('JCLOSE') . '</button>'
            . '</div>'
            . $bodyHtml
            . '<script>window.onload=function(){window.print();};</script>'
            . '</body></html>';
    }

    /** CSRF + core.edit/core.create + the j2commerce.editorders gate for order-edit AJAX endpoints. */
    private function checkOrderEditAccess(string $action = 'core.edit'): bool
    {
        return $this->checkAjaxAccess($action, 'j2commerce.editorders');
    }

    /** The order-edit gate plus the dedicated action for a task that moves money through a gateway. */
    private function checkOrderMoneyAccess(string $action): bool
    {
        if (!$this->checkOrderEditAccess()) {
            return false;
        }

        if (!J2CommerceHelper::canAccess($action)) {
            $this->sendJson(['success' => false, 'message' => Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN')]);

            return false;
        }

        return true;
    }

    /** CSRF + the j2commerce.vieworders gate for read-only order AJAX endpoints. */
    private function checkOrderViewAccess(): bool
    {
        return $this->checkAjaxAccess('core.manage', 'j2commerce.vieworders');
    }

    /**
     * Save the editable order-edit fields (used by the tab Next/Back buttons).
     * When order_id is 0 (blank new-order form), the first call creates the
     * order row instead of updating one.
     */
    public function ajaxSaveOrderEdit(): void
    {
        $orderId = $this->input->post->getInt('order_id', 0);

        if (!$this->checkOrderEditAccess($orderId < 1 ? 'core.create' : 'core.edit')) {
            return;
        }

        $jform = $this->input->post->get('jform', [], 'array');
        $qty   = $this->input->post->get('orderitem_qty', [], 'array');
        $price = $this->input->post->get('orderitem_price_edit', [], 'array');

        try {
            $model = $this->getModel();

            if ($orderId < 1) {
                $created = $model->createOrderFromEdit($jform);
                $order   = $model->getItem($created['id']);
                $totals  = $model->recalculateOrderTotals($created['order_id']);

                $this->sendJson([
                    'success'   => true,
                    'created'   => true,
                    'order_id'  => $created['id'],
                    'order_ref' => $created['order_id'],
                    'message'   => Text::_('COM_J2COMMERCE_ORDER_CREATED'),
                    'totals'    => $this->totalsPayload($totals, $order),
                    'redirect'  => Route::_('index.php?option=com_j2commerce&view=order&layout=edit&id=' . $created['id'], false),
                    // Reveal the Take Payment button without a page reload.
                    'take_payment_url' => OrderPayGrantHelper::isPayable($order) ? OrderPayGrantHelper::buildUrl($created['id']) : '',
                ]);
                return;
            }

            $order = $model->getItem($orderId);

            if (!$order || empty($order->order_id)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            if (!$model->saveOrderEditData($orderId, $jform)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            if (!empty($qty) || !empty($price)) {
                $model->updateOrderItemLines($order->order_id, $qty, $price, $model->isStockCommitted($order));
            }

            $totals = $model->recalculateOrderTotals($order->order_id);

            $message = Text::_('COM_J2COMMERCE_ORDER_CHANGES_SAVED');

            if ($model->paymentTypeWasKept()) {
                $message .= ' ' . Text::_('COM_J2COMMERCE_ORDER_PAYMENT_TYPE_NOT_CHANGED');
            }

            $this->sendJson([
                'success' => true,
                'message' => $message,
                'totals'  => $this->totalsPayload($totals, $order),
            ]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    /** Create a Joomla customer account from the order editor's "New Customer" modal. */
    public function ajaxCreateCustomer(): void
    {
        if (!$this->checkOrderEditAccess('core.create')) {
            return;
        }

        // This saves a real, unblocked Joomla account into the com_users default group, so it
        // asks for the capability that owns accounts as well as the one that owns orders.
        // core.create on com_j2commerce is permission to build an order, not to mint a login.
        if (!$this->app->getIdentity()->authorise('core.create', 'com_users')) {
            $this->sendJson(['success' => false, 'message' => Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN')]);
            return;
        }

        $name      = trim($this->input->post->getString('name', ''));
        $email     = trim($this->input->post->getString('email', ''));
        $username  = trim($this->input->post->getString('username', ''));
        $sendEmail = $this->input->post->getInt('send_email', 0) === 1;

        try {
            $customer = $this->getModel()->createCustomer($name, $email, $username, $sendEmail);

            $this->sendJson([
                'success' => true,
                'id'      => $customer['id'],
                'name'    => $customer['name'],
                'email'   => $customer['email'],
                'message' => Text::_('COM_J2COMMERCE_CUSTOMER_CREATED'),
            ]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    /** Search enabled product variants by SKU or title for the order editor. */
    public function ajaxSearchProducts(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $orderId = $this->input->post->getInt('order_id', 0);
        $term    = trim($this->input->post->getString('term', ''));
        $page    = max(1, $this->input->post->getInt('page', 1));

        try {
            if ($term === '') {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            $model = $this->getModel();

            // Guest orders (user_id < 1) must never offer subscription products.
            $excludeSubscription = false;
            $currency            = '';
            $rate                = 0.0;

            if ($orderId > 0) {
                $order = $model->getItem($orderId);

                if ($order && !empty($order->order_id)) {
                    $excludeSubscription = (int) $order->user_id < 1;
                    $currency            = (string) $order->currency_code;
                    $rate                = CurrencyHelper::orderRate($order);
                }
            }

            $limit      = (int) $this->app->get('list_limit', 20) ?: 20;
            $offset     = ($page - 1) * $limit;
            $total      = $model->countSearchProductVariants($term, $excludeSubscription);
            $results    = $model->searchProductVariants($term, $limit, $excludeSubscription, $offset);
            $totalPages = $total > 0 ? (int) ceil($total / $limit) : 1;
            $editable   = $model->getProductsWithEditableOptions(array_map(static fn (object $row): int => (int) $row->product_id, $results));

            $this->sendJson([
                'success'    => true,
                'page'       => $page,
                'totalPages' => $totalPages,
                'total'      => $total,
                'results'    => array_map(static fn (object $row) => [
                    'variant_id'      => (int) $row->variant_id,
                    'sku'             => (string) $row->sku,
                    'name'            => (string) $row->product_name,
                    'price'           => number_format((float) $row->price, 2, '.', ''),
                    'price_formatted' => CurrencyHelper::format((float) $row->price, $currency, $rate),
                    'image'           => $model->resolveThumbImage((int) $row->product_id),
                    'has_options'     => \in_array((int) $row->product_id, $editable, true),
                ], $results),
            ]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    /** The editable options of a catalog product about to be added, for the options modal. */
    public function ajaxGetProductOptions(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        try {
            $editor = $this->getModel()->getProductOptionsEditor($this->input->post->getInt('variant_id', 0));

            $this->sendJson($editor === null
                ? ['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST')]
                : ['success' => true, 'data' => $editor]);
        } catch (\Throwable $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST')]);
        }
    }

    /** Add a product variant as a new order line item and recalculate totals. */
    public function ajaxAddOrderItem(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $orderId   = $this->input->post->getInt('order_id', 0);
        $variantId = $this->input->post->getInt('variant_id', 0);
        $qty       = $this->input->post->getInt('quantity', 1);
        $options   = $this->input->post->get('options', [], 'array');
        $prices    = $this->input->post->get('option_price', [], 'array');

        try {
            if ($orderId < 1 || $variantId < 1) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            $model = $this->getModel();
            $order = $model->getItem($orderId);

            if (!$order || empty($order->order_id)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            $productId = $model->getVariantProductId($variantId);
            $editable  = $productId > 0 && $model->getProductsWithEditableOptions([$productId]) !== [];

            // Checked before the line exists, so a product is never added with its required options missing.
            if ($editable) {
                $model->validateProductOptionSelection($productId, $options, $prices);
            }

            $db = Factory::getContainer()->get(DatabaseInterface::class);
            $db->transactionStart(true);

            try {
                $item = $model->addOrderItemFromVariant(
                    $order->order_id,
                    $variantId,
                    $qty,
                    (int) $order->user_id < 1,
                    $model->isStockCommitted($order)
                );

                if ($item === null) {
                    throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
                }

                if ($editable) {
                    $item->orderitem_finalprice = $model->updateOrderItemOptions($order, (int) $item->j2commerce_orderitem_id, $options, $prices)['line']->orderitem_finalprice;
                }

                $db->transactionCommit(true);
            } catch (\Throwable $e) {
                $db->transactionRollback(true);

                throw $e;
            }

            $totals = $model->recalculateOrderTotals($order->order_id);

            $model->addAdminNote(
                $order->order_id,
                (int) $order->order_state_id,
                Text::sprintf('COM_J2COMMERCE_ORDER_ITEM_ADDED_NOTE', $item->orderitem_name),
                'system_note'
            );

            $this->sendJson([
                'success' => true,
                'message' => Text::_('COM_J2COMMERCE_ORDER_ITEM_ADDED'),
                'totals'  => $this->totalsPayload($totals, $order),
                'line'    => [
                    'id'                   => (int) $item->j2commerce_orderitem_id,
                    'name'                 => (string) $item->orderitem_name,
                    'sku'                  => (string) ($item->orderitem_sku ?? ''),
                    'quantity'             => (int) $item->orderitem_quantity,
                    'price'                => number_format((float) $item->orderitem_price, 2, '.', ''),
                    'price_formatted'      => CurrencyHelper::formatForOrder((float) $item->orderitem_price, $order),
                    'finalprice_formatted' => CurrencyHelper::formatForOrder((float) $item->orderitem_finalprice, $order),
                    'stock'                => (int) ($item->stock_quantity ?? 0),
                    'manages_stock'        => (bool) ($item->manages_stock ?? false),
                    'image_url'            => (string) ($item->image_url ?? ''),
                    'attributes'           => $model->getOrderItemAttributePairs((int) $item->j2commerce_orderitem_id),
                    'has_options'          => $editable,
                    'has_variants'         => \in_array((string) ($item->product_type ?? ''), ProductHelper::getVariableProductTypes(), true),
                ],
            ]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        } catch (\Throwable $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        }
    }

    /** Update line quantities/prices and recalculate totals. */
    public function ajaxUpdateItems(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $orderId = $this->input->post->getInt('order_id', 0);
        $qty     = $this->input->post->get('orderitem_qty', [], 'array');
        $price   = $this->input->post->get('orderitem_price_edit', [], 'array');

        try {
            if ($orderId < 1) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            $model = $this->getModel();
            $order = $model->getItem($orderId);

            if (!$order || empty($order->order_id)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            $model->updateOrderItemLines($order->order_id, $qty, $price, $model->isStockCommitted($order));
            $totals = $model->recalculateOrderTotals($order->order_id);

            // Return refreshed line totals + live stock so the UI can update rows in place.
            $lines = [];

            foreach ($model->getOrderItems($order->order_id) as $line) {
                $lines[(int) $line->j2commerce_orderitem_id] = [
                    'quantity'             => (int) $line->orderitem_quantity,
                    'price'                => number_format((float) $line->orderitem_price, 2, '.', ''),
                    'finalprice'           => number_format((float) $line->orderitem_finalprice, 2, '.', ''),
                    'finalprice_formatted' => CurrencyHelper::formatForOrder((float) $line->orderitem_finalprice, $order),
                    'stock'                => (int) ($line->stock_quantity ?? 0),
                    'manages_stock'        => (bool) ($line->manages_stock ?? false),
                ];
            }

            $this->sendJson([
                'success' => true,
                'message' => Text::_('COM_J2COMMERCE_ORDER_CHANGES_SAVED'),
                'totals'  => $this->totalsPayload($totals, $order),
                'lines'   => $lines,
            ]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    /** The editable options of one order line, for the Update Options modal. */
    public function ajaxGetOrderItemOptions(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $order = $this->loadOrderForAjax();

        if ($order === null) {
            return;
        }

        try {
            $editor = $this->getModel()->getOrderItemOptionsEditor(
                (string) $order->order_id,
                $this->input->post->getInt('orderitem_id', 0)
            );

            $this->sendJson($editor === null
                ? ['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST')]
                : ['success' => true, 'data' => $editor]);
        } catch (\Throwable $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST')]);
        }
    }

    /** Save the option values and option prices of one order line, then recalculate totals. */
    public function ajaxUpdateOrderItemOptions(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $order = $this->loadOrderForAjax();

        if ($order === null) {
            return;
        }

        try {
            $model  = $this->getModel();
            $result = $model->updateOrderItemOptions(
                $order,
                $this->input->post->getInt('orderitem_id', 0),
                $this->input->post->get('options', [], 'array'),
                $this->input->post->get('option_price', [], 'array')
            );

            if ($result['changes'] === []) {
                $this->sendJson([
                    'success' => true,
                    'changed' => false,
                    'message' => Text::_('COM_J2COMMERCE_ORDERITEM_OPTIONS_NO_CHANGES'),
                ]);

                return;
            }

            $line   = $result['line'];
            $totals = $model->recalculateOrderTotals((string) $order->order_id);
            $final  = CurrencyHelper::formatForOrder((float) $line->orderitem_finalprice, $order);

            $model->addAdminNote(
                (string) $order->order_id,
                (int) $order->order_state_id,
                Text::sprintf('COM_J2COMMERCE_ORDERITEM_OPTIONS_CHANGED_NOTE', $line->orderitem_name, implode('; ', $result['changes'])),
                'system_note'
            );

            $this->sendJson([
                'success'  => true,
                'changed'  => true,
                'message'  => Text::_('COM_J2COMMERCE_ORDERITEM_OPTIONS_UPDATED'),
                'announce' => Text::sprintf('COM_J2COMMERCE_ORDERITEM_OPTIONS_UPDATED_FOR', $line->orderitem_name, $final),
                'totals'   => $this->totalsPayload($totals, $order),
                'line'     => [
                    'id'                   => (int) $line->j2commerce_orderitem_id,
                    'finalprice_formatted' => $final,
                    'attributes'           => $result['attributes'],
                ],
            ]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException | \JsonException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (UserFacingException $e) {
            $this->sendJson(['success' => false, 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        }
    }

    /** Both sides of a variant swap on one order line, for the Update Variant confirm step. */
    public function ajaxGetOrderItemVariantSwap(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $order = $this->loadOrderForAjax();

        if ($order === null) {
            return;
        }

        try {
            $swap = $this->getModel()->getOrderItemVariantSwap(
                (string) $order->order_id,
                $this->input->post->getInt('orderitem_id', 0),
                $this->input->post->getInt('variant_id', 0)
            );

            $swap['current']['price_formatted'] = CurrencyHelper::formatForOrder((float) $swap['current']['price'], $order);
            $swap['target']['price_formatted']  = CurrencyHelper::formatForOrder((float) $swap['target']['price'], $order);

            $this->sendJson(['success' => true, 'data' => $swap]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST')]);
        } catch (UserFacingException $e) {
            $this->sendJson(['success' => false, 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST')]);
        }
    }

    /** Move one order line to another variant of its product, then recalculate totals. */
    public function ajaxUpdateOrderItemVariant(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $order = $this->loadOrderForAjax();

        if ($order === null) {
            return;
        }

        $rawPrice = trim($this->input->post->getString('price', ''));

        if ($rawPrice !== '' && !is_numeric($rawPrice)) {
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST')]);

            return;
        }

        try {
            $model  = $this->getModel();
            $result = $model->updateOrderItemVariant(
                $order,
                $this->input->post->getInt('orderitem_id', 0),
                $this->input->post->getInt('variant_id', 0),
                $rawPrice === '' ? null : (float) $rawPrice
            );

            $line   = $result['line'];
            $totals = $model->recalculateOrderTotals((string) $order->order_id);
            $final  = CurrencyHelper::formatForOrder((float) $line->orderitem_finalprice, $order);

            $model->addAdminNote(
                (string) $order->order_id,
                (int) $order->order_state_id,
                Text::sprintf('COM_J2COMMERCE_ORDERITEM_VARIANT_CHANGED_NOTE', $line->orderitem_name, implode('; ', $result['changes'])),
                'system_note'
            );

            $this->sendJson([
                'success'  => true,
                'message'  => Text::_('COM_J2COMMERCE_ORDERITEM_VARIANT_UPDATED'),
                'announce' => Text::sprintf('COM_J2COMMERCE_ORDERITEM_VARIANT_UPDATED_FOR', $line->orderitem_name, $final),
                'totals'   => $this->totalsPayload($totals, $order),
                'line'     => [
                    'id'                   => (int) $line->j2commerce_orderitem_id,
                    'sku'                  => (string) $line->orderitem_sku,
                    'price'                => number_format((float) $line->orderitem_price, 2, '.', ''),
                    'price_formatted'      => CurrencyHelper::formatForOrder((float) $line->orderitem_price, $order),
                    'finalprice_formatted' => $final,
                    'attributes'           => $result['attributes'],
                    'stock'                => (int) $result['stock'],
                    'manages_stock'        => (bool) $result['manages_stock'],
                ],
            ]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException | \JsonException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (UserFacingException $e) {
            $this->sendJson(['success' => false, 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        }
    }

    /** Remove selected order items and recalculate totals. */
    public function ajaxRemoveItems(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $orderId = $this->input->post->getInt('order_id', 0);
        $itemIds = $this->input->post->get('cid', [], 'array');

        try {
            if ($orderId < 1 || empty($itemIds)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            $model = $this->getModel();
            $order = $model->getItem($orderId);

            if (!$order || empty($order->order_id)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            $removed = $model->removeOrderItems($order->order_id, $itemIds, $model->isStockCommitted($order));

            if (empty($removed)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            $totals = $model->recalculateOrderTotals($order->order_id);

            foreach ($removed as $name) {
                $model->addAdminNote(
                    $order->order_id,
                    (int) $order->order_state_id,
                    Text::sprintf('COM_J2COMMERCE_ORDER_ITEM_REMOVED_NOTE', $name),
                    'system_note'
                );
            }

            $this->sendJson([
                'success' => true,
                'message' => Text::_('COM_J2COMMERCE_ORDER_ITEMS_REMOVED'),
                'totals'  => $this->totalsPayload($totals, $order),
            ]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    /** Recalculate and persist order totals. */
    public function ajaxRecalculate(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $orderId = $this->input->post->getInt('order_id', 0);

        try {
            if ($orderId < 1) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            $model = $this->getModel();
            $order = $model->getItem($orderId);

            if (!$order || empty($order->order_id)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            }

            $totals = $model->recomputeOrderTax($order->order_id);

            $this->sendJson([
                'success' => true,
                'message' => Text::_('COM_J2COMMERCE_ORDER_TOTALS_RECALCULATED'),
                'totals'  => $this->totalsPayload($totals, $order),
            ]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    /** Append order-currency formatted strings (stored rate, rows footed to the Total) to a totals array for the JS layer. */
    private function totalsPayload(array $totals, object $order): array
    {
        $formatted = [];

        foreach ($totals as $name => $value) {
            $formatted[$name] = CurrencyHelper::formatForOrder((float) $value, $order);
        }

        if ($totals !== []) {
            $code = (string) ($order->currency_code ?? '');

            foreach (OrderHelper::getFootedSummary($totals, $order) as $name => $display) {
                $formatted[$name] = CurrencyHelper::format($display, $code, 1.0);
            }

            // The Discount row carries store credit too (as the footed figure does), so the row toggle sees it.
            $totals['discount'] = (float) ($totals['discount'] ?? 0) + (float) ($order->order_credit ?? 0);
        }

        $totals['formatted'] = $formatted;

        return $totals;
    }

    /** Load + validate the order for an order-edit AJAX call, or emit the JSON error. */
    private function loadOrderForAjax(): ?object
    {
        $orderId = $this->input->post->getInt('order_id', 0);
        $order   = $orderId > 0 ? $this->getModel()->getItem($orderId) : null;

        if (!$order || empty($order->order_id)) {
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND')]);
            return null;
        }

        return $order;
    }

    /** Save the billing or shipping address block from the address edit form. */
    public function ajaxSaveAddress(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $type    = $this->input->post->getWord('address_type', '');
        $address = $this->input->post->get('address', [], 'array');

        try {
            if (!($order = $this->loadOrderForAjax())) {
                return;
            }

            if (!\in_array($type, ['billing', 'shipping'], true) || empty($address)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            if (!$this->getModel()->saveOrderAddress($order->order_id, $type, $address)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED'));
            }

            $this->sendJson(['success' => true, 'message' => Text::_('COM_J2COMMERCE_ORDER_CHANGES_SAVED')]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    /** List the customer's saved addresses for the choose-alternate dialog. */
    public function ajaxGetSavedAddresses(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        try {
            if (!($order = $this->loadOrderForAjax())) {
                return;
            }

            $addresses = $this->getModel()->getSavedAddresses((int) $order->user_id);

            $this->sendJson(['success' => true, 'addresses' => $addresses]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    /** Copy a saved customer address onto the order (billing or shipping). */
    public function ajaxApplySavedAddress(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $type      = $this->input->post->getWord('address_type', '');
        $addressId = $this->input->post->getInt('address_id', 0);

        try {
            if (!($order = $this->loadOrderForAjax())) {
                return;
            }

            if (!\in_array($type, ['billing', 'shipping'], true) || $addressId < 1) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            if (!$this->getModel()->applySavedAddress($order->order_id, $type, $addressId, (int) $order->user_id)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            $this->sendJson(['success' => true, 'message' => Text::_('COM_J2COMMERCE_ORDER_CHANGES_SAVED')]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    /** Zones for a country (address form cascade). */
    public function ajaxGetZones(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $countryId = $this->input->post->getInt('country_id', 0);

        $this->sendJson(['success' => true, 'zones' => $this->getModel()->getZones($countryId)]);
    }

    /** Copy the billing address onto the shipping address ("same as billing"). */
    public function ajaxCopyBillingToShipping(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        try {
            if (!($order = $this->loadOrderForAjax())) {
                return;
            }

            if (!$this->getModel()->copyBillingToShipping($order->order_id)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED'));
            }

            $this->sendJson(['success' => true, 'message' => Text::_('COM_J2COMMERCE_ORDER_CHANGES_SAVED')]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    /**
     * Refund part or all of the order's payment through its own gateway
     * (onJ2CommerceRefundPayment). Amounts arrive/display in the order (ledger)
     * currency; the event contract hands the gateway a BASE-currency figure.
     */
    public function ajaxRefundOrderPayment(): void
    {
        if (!$this->checkOrderMoneyAccess('j2commerce.refundpayment')) {
            return;
        }

        $amount = (float) $this->input->post->getString('amount', '0');

        try {
            if (!($order = $this->loadOrderForAjax())) {
                return;
            }

            $orderPk = (int) $order->j2commerce_order_id;
            $element = (string) ($order->orderpayment_type ?? '');

            // Same per-order lock as Record Payment, so a repeated submit cannot read the refundable figure twice.
            // sendJson() exits, so the lock is freed with the request's database session.
            if (OrderRecordedPaymentHelper::acquireLock($orderPk) === null) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERR_RECORD_PAYMENT_BUSY'));
            }

            if ($element === '') {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            $currencyCode = (string) ($order->currency_code ?? '');
            $decimals     = CurrencyHelper::getDecimalPlace($currencyCode);
            $epsilon      = 10 ** -$decimals / 2;
            $amount       = round($amount, $decimals);
            $refundable   = OrderTransactionHelper::getRefundable($orderPk);

            if ($amount < $epsilon || $amount > $refundable + $epsilon) {
                throw new UserFacingException(Text::sprintf(
                    'COM_J2COMMERCE_ERR_REFUND_OUT_OF_RANGE',
                    CurrencyHelper::format($refundable, $currencyCode, 1.0)
                ));
            }

            $refundedBefore = OrderTransactionHelper::getRefunded($orderPk);

            // Read before the refund: what a plugin offers can depend on state the refund changes.
            $optionNames = array_keys($this->getModel()->getRefundOptions($order));

            // Event contract (all gateways): args = [element, (int) varchar order_id,
            // amount in STORE BASE currency] — gateways convert to display internally.
            $rate       = CurrencyHelper::orderRate($order);
            $baseAmount = $amount / $rate;

            $event  = J2CommerceHelper::plugin()->event('RefundPayment', [$element, (int) $order->order_id, $baseAmount]);
            $result = $event->getArgument('result');

            if (!\is_array($result) || empty($result['success'])) {
                $gatewayMessage = \is_array($result) ? (string) ($result['error'] ?? $result['message'] ?? '') : '';
                throw new UserFacingException($gatewayMessage !== '' ? $gatewayMessage : Text::_('COM_J2COMMERCE_ERR_REFUND_FAILED'));
            }

            // A 'void' outcome reversed the whole unsettled capture, not just the
            // requested figure — the ledger AND the audit note record what actually happened.
            $ledgerAmount = ($result['action'] ?? '') === 'void' ? $refundable : $amount;

            // Double-entry guard: only write the ledger when the gateway didn't
            // (airwallex/quickpay self-write reversals; authorize.net does not).
            if (abs(OrderTransactionHelper::getRefunded($orderPk) - $refundedBefore) < $epsilon) {
                $userId = (int) ($this->app->getIdentity()?->id ?? 0);
                $batch  = uniqid('', true);

                foreach (OrderTransactionHelper::allocateRefund($orderPk, $ledgerAmount) as $i => $leg) {
                    OrderTransactionHelper::addReversal(
                        $orderPk,
                        $element,
                        'admin-refund-' . $orderPk . '-' . $batch . '-' . $i,
                        $leg['gateway_txn_id'],
                        $leg['amount'],
                        $userId
                    );
                }
            }

            $this->getModel()->addAdminNote(
                $order->order_id,
                (int) $order->order_state_id,
                Text::sprintf('COM_J2COMMERCE_ORDER_REFUND_NOTE', CurrencyHelper::format($ledgerAmount, $currencyCode, 1.0), $element),
                'system_note'
            );

            // The money has moved; a follow-up failure is logged, never reported as a failed refund.
            try {
                // Every option offered for this order, each true only when the admin left it ticked:
                // a plugin needs the unticked case too (e.g. to record that a subscription was kept).
                $requested = $this->input->post->get('refund_options', [], 'array');
                $options   = [];

                foreach ($optionNames as $name) {
                    $options[$name] = \in_array($name, $requested, true);
                }

                J2CommerceHelper::plugin()->event('AfterRefundPayment', [
                    $order,
                    $ledgerAmount,
                    OrderTransactionHelper::getRefundable($orderPk) < $epsilon,
                    $options,
                ]);
            } catch (\Throwable $e) {
                Log::add('AfterRefundPayment for order ' . $order->order_id . ': ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');
            }

            $this->sendJson(['success' => true, 'message' => Text::_('COM_J2COMMERCE_REFUND_DONE')]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Throwable $e) {
            // \Throwable, not \Exception: a gateway listener's \Error must still answer in JSON.
            $this->sendJsonError($e);
        }
    }

    /**
     * Charge the outstanding balance on the customer's stored payment method via
     * the gateway's supplemental-payment capability (same events the after-sale
     * specials app uses). Amounts are in the order (ledger/display) currency.
     */
    public function ajaxChargeOrderBalance(): void
    {
        if (!$this->checkOrderMoneyAccess('j2commerce.chargepayment')) {
            return;
        }

        $amount = (float) $this->input->post->getString('amount', '0');

        try {
            if (!($order = $this->loadOrderForAjax())) {
                return;
            }

            $orderPk = (int) $order->j2commerce_order_id;
            $element = (string) ($order->orderpayment_type ?? '');
            $model   = $this->getModel();

            // Same per-order lock as Record Payment, so a repeated submit cannot read the balance due twice.
            // sendJson() exits, so the lock is freed with the request's database session.
            if (OrderRecordedPaymentHelper::acquireLock($orderPk) === null) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERR_RECORD_PAYMENT_BUSY'));
            }

            // Parity with the UI gate: balance charges only apply to ledgered orders.
            if (!OrderTransactionHelper::hasLedger($orderPk)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            // Capability + stored profile are re-resolved server-side — never trusted
            // from the client.
            $profile = $model->resolveStoredPaymentProfile((int) ($order->user_id ?? 0), $element);

            if ($element === '' || $profile === null || $model->getSupplementalCapability($order) !== 'token_charge') {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            $currencyCode = (string) ($order->currency_code ?? '');
            $decimals     = CurrencyHelper::getDecimalPlace($currencyCode);
            $epsilon      = 10 ** -$decimals / 2;
            $amount       = round($amount, $decimals);

            $rate              = CurrencyHelper::orderRate($order);
            $orderTotalDisplay = round((float) ($order->order_total ?? 0) * $rate, $decimals);
            $balanceDue        = max(0.0, $orderTotalDisplay - max(0.0, OrderTransactionHelper::getNetPaid($orderPk)));

            if ($amount < $epsilon || $amount > $balanceDue + $epsilon) {
                throw new UserFacingException(Text::sprintf(
                    'COM_J2COMMERCE_ERR_CHARGE_OUT_OF_RANGE',
                    CurrencyHelper::format($balanceDue, $currencyCode, 1.0)
                ));
            }

            $netPaidBefore = OrderTransactionHelper::getNetPaid($orderPk);
            $reference     = 'j2c-admin-balance-' . $orderPk . '-' . time();

            $results = J2CommerceHelper::plugin()->eventWithArray('ProcessSupplementalPayment', [
                'payment_method'  => $element,
                'order'           => $order,
                'amount'          => $amount,
                'payment_profile' => $profile,
                'reference'       => $reference,
                'result'          => [],
            ]);

            $outcome = null;

            foreach ($results as $result) {
                if (\is_array($result) && !empty($result['status'])) {
                    $outcome = $result;
                    break;
                }
            }

            if (($outcome['status'] ?? '') !== 'success') {
                $gatewayMessage = (string) ($outcome['message'] ?? '');
                throw new UserFacingException($gatewayMessage !== '' ? $gatewayMessage : Text::_('COM_J2COMMERCE_ERR_CHARGE_FAILED'));
            }

            $transactionId = (string) ($outcome['transaction_id'] ?? '');

            // Double-entry guard: write the DEBIT only when the gateway didn't.
            if (abs(OrderTransactionHelper::getNetPaid($orderPk) - $netPaidBefore) < $epsilon) {
                OrderTransactionHelper::addCharge(
                    $orderPk,
                    $element,
                    $transactionId !== '' ? $transactionId : $reference,
                    $amount,
                    $currencyCode,
                    (int) ($this->app->getIdentity()?->id ?? 0)
                );
            }

            $model->addAdminNote(
                $order->order_id,
                (int) $order->order_state_id,
                Text::sprintf(
                    'COM_J2COMMERCE_ORDER_BALANCE_CHARGE_NOTE',
                    CurrencyHelper::format($amount, $currencyCode, 1.0),
                    $transactionId !== '' ? $transactionId : $reference
                ),
                'system_note'
            );

            $this->sendJson(['success' => true, 'message' => Text::_('COM_J2COMMERCE_CHARGE_DONE')]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    /** Add a manual fee, recompute tax when taxable, and return fresh totals. */
    public function ajaxAddFee(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $name    = trim($this->input->post->getString('fee_name', ''));
        $amount  = (float) $this->input->post->getString('fee_amount', '0');
        $taxable = $this->input->post->getInt('fee_taxable', 0) === 1;

        try {
            if (!($order = $this->loadOrderForAjax())) {
                return;
            }

            if ($name === '' || $amount <= 0) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            $model = $this->getModel();

            if (!$model->addOrderFee($order->order_id, $name, $amount, $taxable)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED'));
            }

            $totals = $model->recalculateOrderTotals($order->order_id);

            $this->sendJson([
                'success' => true,
                'message' => Text::_('COM_J2COMMERCE_ORDER_FEE_ADDED'),
                'totals'  => $this->totalsPayload($totals, $order),
            ]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    /** Remove a fee row and return fresh totals. */
    public function ajaxRemoveFee(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $feeId = $this->input->post->getInt('fee_id', 0);

        try {
            if (!($order = $this->loadOrderForAjax())) {
                return;
            }

            $model = $this->getModel();

            if ($feeId < 1 || !$model->removeOrderFee($order->order_id, $feeId)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            $totals = $model->recalculateOrderTotals($order->order_id);

            $this->sendJson([
                'success' => true,
                'message' => Text::_('COM_J2COMMERCE_ORDER_FEE_REMOVED'),
                'totals'  => $this->totalsPayload($totals, $order),
            ]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    /** Apply a coupon code to the order. */
    public function ajaxApplyCoupon(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $code = trim($this->input->post->getString('coupon_code', ''));

        try {
            if (!($order = $this->loadOrderForAjax())) {
                return;
            }

            if ($code === '') {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ENTER_COUPON_CODE'));
            }

            $model               = $this->getModel();
            [$success, $message] = $model->applyCouponToOrder($order, $code);

            if (!$success) {
                $this->sendJson(['success' => false, 'message' => $message]);
                return;
            }

            // A coupon shrinks the taxable base — recomputeOrderTax() (not the plainer
            // recalculateOrderTotals()) re-derives every line's tax against it, otherwise the
            // panel keeps showing tax on the pre-discount price until a separate manual
            // Recalculate.
            $totals = $model->recomputeOrderTax($order->order_id);

            $this->sendJson([
                'success' => true,
                'message' => $message,
                'totals'  => $this->totalsPayload($totals, $order),
            ]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    /** Apply a gift voucher code to the order. */
    public function ajaxApplyVoucher(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $code = trim($this->input->post->getString('voucher_code', ''));

        try {
            if (!($order = $this->loadOrderForAjax())) {
                return;
            }

            if ($code === '') {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            $model               = $this->getModel();
            [$success, $message] = $model->applyVoucherToOrder($order, $code);

            if (!$success) {
                $this->sendJson(['success' => false, 'message' => $message]);
                return;
            }

            // A voucher does not itself change the taxable base (recomputeOrderTax() excludes
            // it the same way CartOrder::recalculateTaxAfterDiscounts() does), but a coupon may
            // already be on this order, and that combination needs re-deriving here too —
            // plain recalculateOrderTotals() would just re-sum whatever tax was last stored.
            $totals = $model->recomputeOrderTax($order->order_id);

            $this->sendJson([
                'success' => true,
                'message' => $message,
                'totals'  => $this->totalsPayload($totals, $order),
            ]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Exception $e) {
            $this->sendJsonError($e);
        }
    }

    /** Remove an applied discount (coupon or voucher) from the order. */
    public function ajaxRemoveDiscount(): void
    {
        if (!$this->checkOrderEditAccess()) {
            return;
        }

        $discountId = $this->input->post->getInt('discount_id', 0);

        try {
            if (!($order = $this->loadOrderForAjax())) {
                return;
            }

            $model = $this->getModel();

            if ($discountId < 1 || !$model->removeOrderDiscount($order->order_id, $discountId)) {
                throw new UserFacingException($model->getError() ?: Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
            }

            // Removing a coupon widens the taxable base back out — recomputeOrderTax() re-derives
            // tax against it immediately, same reasoning as ajaxApplyCoupon().
            $totals = $model->recomputeOrderTax($order->order_id);

            $this->sendJson([
                'success' => true,
                'message' => Text::_('COM_J2COMMERCE_ORDER_DISCOUNT_REMOVED'),
                'totals'  => $this->totalsPayload($totals, $order),
            ]);
        } catch (\Joomla\Database\Exception\ExecutionFailureException $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED')]);
        } catch (\Exception $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERR_GENERIC')]);
        }
    }

    public function ajaxRecordPayment(): void
    {
        $this->recordLedgerEntry(false);
    }

    /** Never contacts a gateway and never moves the status. */
    public function ajaxRecordRefund(): void
    {
        $this->recordLedgerEntry(true);
    }

    private function recordLedgerEntry(bool $refund): void
    {
        if (!$this->checkOrderMoneyAccess('j2commerce.recordpayment')) {
            return;
        }

        try {
            if (!($order = $this->loadOrderForAjax())) {
                return;
            }

            $lock = OrderRecordedPaymentHelper::acquireLock((int) $order->j2commerce_order_id);

            if ($lock === null) {
                $this->sendJson(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERR_RECORD_PAYMENT_BUSY')]);

                return;
            }

            try {
                $outcome = $this->writeLedgerEntry($order, $refund);
            } finally {
                OrderRecordedPaymentHelper::releaseLock($lock);
            }

            $result = $outcome['success'] ? $this->ledgerResponse($order, $refund, $outcome) : $outcome;
        } catch (\Throwable $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $result = ['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERR_GENERIC')];
        }

        $this->sendJson($result);
    }

    /**
     * Validates and writes one manual ledger row plus its history line, inside the named lock.
     *
     * @return array{success: bool, message?: string, field?: string, ledger_id?: int, amount?: float}
     */
    private function writeLedgerEntry(object $order, bool $refund): array
    {
        $pk       = (int) $order->j2commerce_order_id;
        $user     = $this->app->getIdentity();
        $userId   = (int) $user->id;
        $fig      = OrderRecordedPaymentHelper::figures($order);
        $currency = $fig['currency'];
        // Half the currency's smallest unit; it absorbs rounding so a balance of 10.00 accepts "10" and "10.00".
        $epsilon = $fig['threshold'];
        $fmt     = static fn (float $value): string => CurrencyHelper::format($value, $currency, 1.0);
        $fail    = static fn (string $message, string $field = ''): array => ['success' => false, 'message' => $message, 'field' => $field];

        $method = $this->input->post->getCmd('payment_method', '');

        // Payments are accepted only for the enabled core offline methods; refunds keep any enabled method.
        $allowed = $refund ? OrderRecordedPaymentHelper::methodOptions() : OrderRecordedPaymentHelper::offlineMethodOptions();

        if (!isset($allowed[$method])) {
            return $fail(Text::_('COM_J2COMMERCE_ERR_RECORD_PAYMENT_METHOD'), 'payment_method');
        }

        $manual = OrderRecordedPaymentHelper::manualRows($pk);

        if ($refund) {
            $limit       = OrderRecordedPaymentHelper::manualRefundable($manual, $fig['decimals']);
            $amountError = Text::sprintf('COM_J2COMMERCE_ERR_RECORD_REFUND_AMOUNT', $fmt($limit));
        } else {
            $statusType = OrderStatusHelper::getType((int) $order->order_state_id);

            if (
                \in_array($statusType, [OrderStatusHelper::TYPE_CANCELLED, OrderStatusHelper::TYPE_REFUNDED], true)
                || $fig['total'] <= $epsilon
                || $fig['balance'] <= $epsilon
            ) {
                return $fail(Text::_('COM_J2COMMERCE_ERR_RECORD_PAYMENT_NOT_ALLOWED'));
            }

            $limit       = $fig['balance'];
            $amountError = Text::sprintf('COM_J2COMMERCE_ERR_RECORD_PAYMENT_AMOUNT', $fmt($limit));
        }

        $amount = $this->parseLedgerAmount($this->input->post->getString('amount', ''), $fig['decimals']);

        if ($amount === null || $amount < $epsilon || $amount > $limit + $epsilon) {
            return $fail($amountError, 'amount');
        }

        $dateField = $refund ? 'refunded_on' : 'received_on';
        $date      = $this->parseLedgerDate($this->input->post->getString($dateField, ''), $order);

        if ($date === null) {
            return $fail(Text::_('COM_J2COMMERCE_ERR_RECORD_PAYMENT_DATE'), $dateField);
        }

        $reference = mb_substr(trim(strip_tags($this->input->post->getString('reference', ''))), 0, 255);
        $note      = mb_substr(trim(strip_tags($this->input->post->getString('note', ''))), 0, 1000);

        // Manual rows carry no idempotency key (OrderTransactionHelper::writeRow()), so a double
        // submit (same user, direction, amount and reference within 120 seconds) is caught here,
        // inside the lock, against the rows already stored.
        $now = (new Date('now'))->toUnix();

        foreach ($manual as $row) {
            if (
                (((string) $row->type === 'REVERSAL') === $refund)
                && (int) $row->created_by === $userId
                && abs((float) $row->amount - $amount) < $epsilon
                && (string) ($row->reference ?? '') === $reference
                && $now - (new Date((string) $row->created_at))->toUnix() < 120
            ) {
                return $fail(Text::_('COM_J2COMMERCE_ERR_RECORD_PAYMENT_DUPLICATE'));
            }
        }

        if ($refund) {
            $ledgerId = OrderTransactionHelper::addManualReversal($pk, $amount, $currency, $method, $reference, $note, $userId, $date . ' 00:00:00');
        } else {
            // Promotion is deferred until the payment line is in the history, so it reads before the status move.
            $ledgerId = OrderTransactionHelper::addManualCharge($pk, $amount, $currency, $method, $reference, $note, $date . ' 00:00:00', $userId, false);
        }

        $after = OrderRecordedPaymentHelper::figures($order);

        $transactionStatus = $refund
            ? ($after['net'] <= $epsilon ? 'Refunded' : 'Partially Refunded')
            : ($after['balance'] <= $epsilon ? 'Completed' : null);

        if ($transactionStatus !== null) {
            OrderTransactionHelper::setTransactionStatus($pk, $transactionStatus, $userId);
        }

        OrderHistoryHelper::add(
            (string) $order->order_id,
            Text::sprintf(
                $refund ? 'COM_J2COMMERCE_HISTORY_REFUND_RECORDED' : 'COM_J2COMMERCE_HISTORY_PAYMENT_RECORDED',
                $fmt($amount),
                OrderRecordedPaymentHelper::methodLabel($method),
                $reference !== '' ? $reference : '-',
                (string) $user->name
            ),
            (int) $order->order_state_id,
            false,
            $userId,
            ['ledger_id' => $ledgerId]
        );

        if (!$refund) {
            // The Confirm checkbox decides whether a parked order is released by this payment.
            if ($this->input->post->getInt('confirm', 0) === 1) {
                try {
                    PaymentRuleHelper::promoteIfSatisfied($pk);
                } catch (\Throwable $e) {
                    Log::add('Payment rule promotion failed for order ' . $pk . ': ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');
                }
            }

            try {
                J2CommerceHelper::plugin()->eventWithArray('AfterRecordPayment', [
                    'order'     => $order,
                    'ledger_id' => $ledgerId,
                    'amount'    => $amount,
                    'method'    => $method,
                    'reference' => $reference,
                    'user_id'   => $userId,
                ]);
            } catch (\Throwable $e) {
                Log::add('AfterRecordPayment listener failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
            }
        }

        return ['success' => true, 'ledger_id' => $ledgerId, 'amount' => $amount];
    }

    /** Optional Confirmed move, after the lock is released (it has its own compare-and-swap and redemption locks), and the envelope the order view updates itself from. */
    private function ledgerResponse(object $order, bool $refund, array $outcome): array
    {
        $pk       = (int) $order->j2commerce_order_id;
        $fig      = OrderRecordedPaymentHelper::figures($order);
        $currency = $fig['currency'];
        $amount   = CurrencyHelper::format((float) $outcome['amount'], $currency, 1.0);
        $statusId = OrderPaymentHelper::currentStatusId($pk);
        $message  = Text::sprintf($refund ? 'COM_J2COMMERCE_MSG_REFUND_RECORDED' : 'COM_J2COMMERCE_MSG_PAYMENT_RECORDED', $amount);

        if (!$refund && $this->input->post->getInt('confirm', 0) === 1 && OrderPaymentHelper::state($pk) === 'paid') {
            $confirmedId = OrderStatusHelper::idOfType(OrderStatusHelper::TYPE_COMPLETE, 'J2COMMERCE_CONFIRMED');

            if (
                $confirmedId > 0
                && \in_array(OrderStatusHelper::getType($statusId), [OrderStatusHelper::TYPE_NEW, OrderStatusHelper::TYPE_OPEN, OrderStatusHelper::TYPE_FAILED], true)
            ) {
                $model  = $this->getModel();
                $reason = '';

                try {
                    if (!$model->updateOrderStatus($pk, $confirmedId, false, '', true, true)) {
                        $reason = trim(strip_tags(implode(' ', array_filter(array_map(
                            static fn ($error): string => \is_string($error) ? $error : '',
                            $model->getErrors()
                        )))));
                    }
                } catch (\Throwable $e) {
                    Log::add('Confirmed move after Record Payment failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');
                    $reason = Text::_('COM_J2COMMERCE_ERR_GENERIC');
                }

                $statusId = OrderPaymentHelper::currentStatusId($pk);

                if ($statusId === $confirmedId) {
                    $message = Text::sprintf('COM_J2COMMERCE_MSG_PAYMENT_RECORDED_CONFIRMED', $amount, Text::_((string) ($this->getStatusInfo($statusId)->orderstatus_name ?? '')));
                } else {
                    $message = Text::sprintf('COM_J2COMMERCE_MSG_PAYMENT_RECORDED_STATUS_KEPT', $amount, $reason !== '' ? $reason : Text::_('COM_J2COMMERCE_ERR_GENERIC'));
                }
            }
        }

        $order->order_state_id = $statusId;
        $info                  = $this->getStatusInfo($statusId);

        return [
            'success' => true,
            'message' => $message,
            'state'   => OrderRecordedPaymentHelper::indicator($order, OrderPaymentHelper::summary($pk)),
            'status'  => [
                'id'       => $statusId,
                'name'     => Text::_((string) ($info->orderstatus_name ?? '')),
                'cssclass' => J2htmlHelper::badgeClass((string) ($info->orderstatus_cssclass ?? 'badge text-bg-secondary')),
            ],
            'figures' => OrderRecordedPaymentHelper::payload($order),
        ];
    }

    /** Accepts "10", "10.50" and "10,50" (one comma, 1-2 decimals), rounded to the currency's scale; "1,000" is ambiguous, so it and anything else yield null. */
    private function parseLedgerAmount(string $raw, int $decimals): ?float
    {
        $raw = str_replace([' ', "\u{00A0}"], '', trim($raw));

        if (preg_match('/^\d{1,12},\d{1,2}$/', $raw) === 1) {
            $raw = str_replace(',', '.', $raw);
        }

        return preg_match('/^\d{1,12}(\.\d{1,6})?$/', $raw) === 1 ? round((float) $raw, $decimals) : null;
    }

    /** Y-m-d, not in the future and not before the order was placed (both in the user's timezone). */
    private function parseLedgerDate(string $raw, object $order): ?string
    {
        $today = (string) HTMLHelper::_('date', 'now', 'Y-m-d');
        $raw   = trim($raw) === '' ? $today : trim($raw);

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        $placed = (string) HTMLHelper::_('date', (string) ($order->created_on ?? 'now'), 'Y-m-d');

        return $raw > $today || $raw < $placed ? null : $raw;
    }

    protected function validateAjaxToken(): bool
    {
        $token = \Joomla\CMS\Session\Session::getFormToken();

        // Timing-safe comparison for the header variant; the POST variant only
        // checks for the token's presence as a key, matching Session::checkToken().
        $headerToken = (string) $this->input->server->get('HTTP_X_CSRF_TOKEN', '', 'alnum');

        if ($headerToken !== '' && hash_equals($token, $headerToken)) {
            return true;
        }

        return $this->input->post->get($token, '', 'alnum') === '1';
    }

    /**
     * Authorisation gate for the packing-slip render tasks, which emit HTML rather
     * than JSON. Emits the denial and closes the app, returning false so the caller
     * can just `return`.
     */
    private function requirePackingSlipAccess(): bool
    {
        $user = $this->app->getIdentity();

        if (!$user || $user->guest || !J2CommerceHelper::canAccess('j2commerce.vieworders')) {
            echo '<div class="alert alert-danger">' . Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN') . '</div>';
            $this->app->close();

            return false;
        }

        return true;
    }

    /**
     * CSRF token + backend ACL gate for the order AJAX endpoints: a core.* capability and
     * the j2commerce.* action the endpoint belongs to. On failure it emits the JSON error
     * and closes the app, returning false so the caller can just `return`.
     *
     * Private, and $j2Action is required, so an endpoint cannot be added later that takes
     * the core check alone — which is how ajaxGetHistory came to serve the order timeline
     * to a caller holding core.edit but denied j2commerce.vieworders.
     */
    private function checkAjaxAccess(string $action, string $j2Action): bool
    {
        if (!$this->validateAjaxToken()) {
            $this->sendJson(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            return false;
        }

        $user = $this->app->getIdentity();

        if (!$user || $user->guest || !$user->authorise($action, 'com_j2commerce') || !J2CommerceHelper::canAccess($j2Action)) {
            $this->sendJson(['success' => false, 'message' => Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN')]);
            return false;
        }

        return true;
    }

    private function getStatusInfo(int $statusId): ?object
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('orderstatus_name'),
                $db->quoteName('orderstatus_cssclass'),
            ])
            ->from($db->quoteName('#__j2commerce_orderstatuses'))
            ->where($db->quoteName('j2commerce_orderstatus_id') . ' = :statusId')
            ->bind(':statusId', $statusId, ParameterType::INTEGER);

        $db->setQuery($query);

        return $db->loadObject();
    }
}
