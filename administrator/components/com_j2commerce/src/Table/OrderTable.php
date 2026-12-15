<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Administrator\Table;

\defined('_JEXEC') or die;

use J2Commerce\Component\J2commerce\Administrator\Helper\ConfigHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\DownloadHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\InventoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderHistoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderStatusHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderUploadHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\PaymentRuleHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\RedemptionHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseDriver;
use Joomla\Event\Event;

/**
 * Order table class.
 *
 * @since  6.0.7
 */
class OrderTable extends Table
{
    use ReportsCaughtExceptionTrait;

    public function __construct(DatabaseDriver $db)
    {
        parent::__construct('#__j2commerce_orders', 'j2commerce_order_id', $db);
    }

    public function check(): bool
    {
        try {
            parent::check();
        } catch (\Exception $e) {
            return $this->fail($e);
        }

        $now = Factory::getDate()->toSql();

        // For new records, set temporary order_id and token to satisfy NOT NULL.
        // saveOrder() will overwrite them with the final values (using the PK)
        // after the first store() and do a second store().
        // Stays numeric for the consumers that cast it, but must be unique AND must never be
        // mistakable for a finalised id: store() re-points the creation history row by matching
        // this value, so a placeholder shared with another order — or equal to some finalised
        // order's id — would hand one order's history to the other. generateOrderId() returns
        // time() . <PK>, and a PK never carries a leading zero, so the '0' separator below makes
        // the two shapes structurally incapable of colliding rather than merely unlikely to.
        if (empty($this->order_id)) {
            $this->order_id = time() . '0' . str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        }

        if (empty($this->token)) {
            $this->token = bin2hex(random_bytes(16));
        }

        // Set default order type
        if (empty($this->order_type)) {
            $this->order_type = 'normal';
        }

        // Checkout reads "still unplaced" by type, so the default must be a status typed New.
        if (!isset($this->order_state_id) || $this->order_state_id === '') {
            $newStatusId = OrderStatusHelper::idOfType(OrderStatusHelper::TYPE_NEW, 'J2COMMERCE_NEW');

            if (OrderStatusHelper::getType($newStatusId) !== OrderStatusHelper::TYPE_NEW) {
                $typedNew = OrderStatusHelper::idsOfType(OrderStatusHelper::TYPE_NEW);

                $this->setError(
                    Text::sprintf('COM_J2COMMERCE_ERR_FIELD_REQUIRED', Text::_('COM_J2COMMERCE_ORDERSTATUS'))
                    . \sprintf(
                        ' (no usable order status of type "new": %d status(es) typed new, core "J2COMMERCE_NEW" row resolved to id %d with type "%s"; set the Type of your new-order status in the Order Statuses list; see the J2Commerce diagnostics)',
                        \count($typedNew),
                        $newStatusId,
                        (string) OrderStatusHelper::getType($newStatusId)
                    )
                );

                return false;
            }

            $this->order_state_id = $newStatusId;
        }

        if (!isset($this->stock_committed) || $this->stock_committed === '') {
            $this->stock_committed = 0;
        }

        // Validate user email
        if (empty($this->user_email)) {
            $this->setError(Text::sprintf('COM_J2COMMERCE_ERR_FIELD_REQUIRED', Text::_('COM_J2COMMERCE_FIELD_EMAIL')));
            return false;
        }

        // Set timestamps
        if (empty($this->j2commerce_order_id)) {
            $this->created_on = $now;
        }
        $this->modified_on = $now;

        // Set default numeric values
        $numericFields = [
            'order_total', 'order_subtotal', 'order_subtotal_ex_tax',
            'order_tax', 'order_shipping', 'order_shipping_tax',
            'order_discount', 'order_discount_tax', 'order_credit',
            'order_refund', 'order_surcharge', 'order_fees', 'currency_value',
        ];

        foreach ($numericFields as $field) {
            if (!isset($this->$field) || $this->$field === '') {
                $this->$field = 0;
            }
        }

        // Set default integer values
        $intFields = [
            'parent_id', 'subscription_id', 'cart_id', 'invoice_number',
            'user_id', 'currency_id', 'is_shippable', 'is_including_tax',
            'created_by', 'modified_by',
        ];

        foreach ($intFields as $field) {
            if (!isset($this->$field) || $this->$field === '') {
                $this->$field = 0;
            }
        }

        // Set default string values
        $stringFields = [
            'invoice_prefix', 'orderpayment_type', 'transaction_id',
            'transaction_status', 'transaction_details', 'currency_code',
            'ip_address', 'customer_note', 'customer_language',
            'customer_group',
        ];

        foreach ($stringFields as $field) {
            if (!isset($this->$field)) {
                $this->$field = '';
            }
        }

        // Shipping charges and the grand total must be zero or positive.
        foreach (['order_shipping', 'order_shipping_tax', 'order_total'] as $moneyField) {
            if (round((float) $this->$moneyField, 5) < 0) {
                $this->setError(Text::sprintf('COM_J2COMMERCE_ERR_FIELD_INVALID', $moneyField));

                return false;
            }
        }

        return true;
    }

    /** Fires onJ2CommerceBeforeOrderStatusChange (named args order_id, order_pk, old_status, new_status, source, allow, reason); a subscriber vetoes with setArgument('allow', false). Null when allowed, else the reason; a throwing subscriber counts as no veto. store() does not dispatch it. */
    public static function statusChangeVeto(string $orderId, int $orderPk, int $oldStatus, int $newStatus, string $source): ?string
    {
        PluginHelper::importPlugin('j2commerce');

        $event = new Event('onJ2CommerceBeforeOrderStatusChange', [
            'order_id'   => $orderId,
            'order_pk'   => $orderPk,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'source'     => $source,
            'allow'      => true,
            'reason'     => '',
        ]);

        try {
            Factory::getApplication()->getDispatcher()->dispatch($event->getName(), $event);
        } catch (\Throwable $e) {
            Log::add('onJ2CommerceBeforeOrderStatusChange subscriber failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            return null;
        }

        return $event->getArgument('allow', true) ? null : trim((string) $event->getArgument('reason', ''));
    }

    /**
     * Store the order and trigger side effects when status changes.
     *
     * This ensures that download grants, order history, and plugin events
     * are triggered even when payment plugins call $order->store() directly
     * instead of using OrderModel::updateOrderStatus().
     */
    public function store($updateNulls = false): bool
    {
        $user  = Factory::getApplication()->getIdentity();
        $isNew = empty($this->j2commerce_order_id);

        if ($isNew) {
            if (empty($this->created_by)) {
                $this->created_by = (int) $user->id;
            }
        }

        $this->modified_by = (int) $user->id;

        // Capture old status before storing (for new records, treat as status change from 5=Incomplete)
        $oldStatusId   = null;
        $newStatusId   = (int) $this->order_state_id;
        $statusClaimed = true;
        $oldOrderId    = '';
        $ruleDecision  = ['action' => 'allow'];

        if ($isNew) {
            $ruleDecision = $this->applyPaymentRule(0, $newStatusId);
            $newStatusId  = (int) $this->order_state_id;
        }

        if (!$isNew) {
            $db    = $this->getDatabase();
            $query = $db->getQuery(true)
                ->select($db->quoteName(['order_state_id', 'order_id']))
                ->from($db->quoteName('#__j2commerce_orders'))
                ->where($db->quoteName('j2commerce_order_id') . ' = :id')
                ->bind(':id', $this->j2commerce_order_id, \Joomla\Database\ParameterType::INTEGER);
            $db->setQuery($query);
            $row         = $db->loadObject();
            $oldStatusId = (int) ($row->order_state_id ?? 0);
            $oldOrderId  = (string) ($row->order_id ?? '');

            // Rewrites the target before the claim below, which writes order_state_id itself.
            if ($oldStatusId !== $newStatusId) {
                $ruleDecision = $this->applyPaymentRule($oldStatusId, $newStatusId);
                $newStatusId  = (int) $this->order_state_id;
            }

            // Claim the transition against the status just read, so only one writer runs
            // the side effects below. Two writers on the same order otherwise both see the
            // same old status, both clear the change check, and both append history, fire
            // the status event and re-grant downloads.
            if ($oldStatusId !== $newStatusId) {
                $statusClaimed = $this->claimStatusTransition($oldStatusId, $newStatusId);
            }
        }

        // stock_committed is owned by InventoryHelper's compare-and-set, never by the row
        // write. Table::store() persists every non-null property, so a writer holding a row
        // loaded before the flag was set would put its stale value back and the claim below
        // would then succeed against that — debiting the same order twice. Unsetting keeps
        // the column out of the statement entirely; a new row takes the column default.
        $committedProperty = $this->stock_committed ?? null;
        unset($this->stock_committed);

        // A won claim already wrote the status. A lost one means another writer moved the
        // order in between, so the status columns are kept out of this statement as well:
        // persisting them would move the order back onto a transition it no longer holds,
        // leaving the row disagreeing with the stock the winner committed against it.
        $stateProperties = null;

        if (!$statusClaimed) {
            $stateProperties = [$this->order_state_id, $this->order_state ?? null];
            unset($this->order_state_id, $this->order_state);
        }

        // Perform the actual store
        $result = parent::store($updateNulls);

        $this->stock_committed = $committedProperty ?? 0;

        if ($stateProperties !== null) {
            [$this->order_state_id, $this->order_state] = $stateProperties;
        }

        if (!$result) {
            return false;
        }

        // check() stamps a placeholder order_id = time() on the first store() of a new row,
        // before the auto-increment PK exists to build the real one; the history row for order
        // creation is written against that placeholder further down. Callers finalise order_id
        // with generateOrderId() and a second store() — order_state_id is unchanged by then, so
        // the "skip if status didn't change" return below would otherwise leave that history
        // row permanently orphaned. Re-point it here, ahead of that early return.
        if (!$isNew && $oldOrderId !== '' && $oldOrderId !== (string) $this->order_id) {
            $this->repointOrderHistories($oldOrderId, (string) $this->order_id);
        }

        PaymentRuleHelper::recordDecision((string) $this->order_id, $ruleDecision, $newStatusId, (int) ($user?->id ?? 0));

        // Skip if status didn't change (and not a new record), or if another writer owns
        // this transition
        if (!$isNew && ($oldStatusId === $newStatusId || !$statusClaimed)) {
            $this->promoteIfParked();

            return true;
        }

        // An order can be confirmed while a later, abandoned order for the same cart holds
        // the customer's uploads: the shopper reaches a gateway, comes back, changes the
        // cart, and the confirm step persists a second order that takes them. Whichever
        // order is actually paid is the one they belong to, so they are reclaimed as it
        // leaves the unpaid state — before the event below, so listeners see them.
        //
        // Only where the order starts holding: cancelling or failing one must not pull the
        // files off a sibling that is still live, which would strand them on a row that can
        // never give them back.
        if (!$isNew && OrderStatusHelper::getType($oldStatusId) === OrderStatusHelper::TYPE_NEW
            && InventoryHelper::statusHoldsStock($newStatusId)) {
            OrderUploadHelper::attachUploadsToOrder(
                (int) $this->j2commerce_order_id,
                (string) $this->order_id
            );
        }

        // Move the stock before announcing the change, matching OrderModel::updateOrderStatus().
        // A listener that reads variant quantities inside the event otherwise gets a different
        // answer depending on which writer fired for the same logical transition.
        $committed = InventoryHelper::applyStatusTransition($this->order_id, $newStatusId);

        if ($committed !== null) {
            $this->stock_committed = $committed;
        }

        // Voucher value follows the transition, as in OrderModel::updateOrderStatus(). No refusal
        // here: these writers report a payment already taken, or a free order checkout re-checked
        // (and never from a canceled or failed order), so a shortfall is recorded instead.
        if (!$isNew) {
            RedemptionHelper::onStatusChange((string) $this->order_id, (int) $oldStatusId, $newStatusId);
        }

        // Trigger plugin event for status change
        PluginHelper::importPlugin('j2commerce');
        Factory::getApplication()->triggerEvent('onJ2CommerceOrderStatusChange', [
            $this->order_id,
            $oldStatusId,
            $newStatusId,
        ]);

        // Grant download access when status changes to an allowed download status
        if (\in_array($newStatusId, ConfigHelper::getDownloadAllowedStatuses(), true)) {
            DownloadHelper::grantDownloads($this->order_id);
        }

        // Add order history entry for status change
        if ($isNew) {
            $statusComment = OrderHistoryHelper::text('COM_J2COMMERCE_ORDER_CREATED');
        } else {
            $statusComment = OrderHistoryHelper::text(
                'COM_J2COMMERCE_STATUS_CHANGED',
                $this->resolveStatusName($oldStatusId),
                $this->resolveStatusName($newStatusId)
            );
        }

        OrderHistoryHelper::add(
            orderId: $this->order_id,
            orderStateId: $newStatusId,
            comment: $statusComment,
        );

        $this->promoteIfParked();

        return true;
    }

    /** Gateway-style rule check on the in-memory row, never a refusal; a park rewrites the status and sets the marker in order_params so one store() persists status, evidence and marker together. */
    private function applyPaymentRule(int $oldStatusId, int $newStatusId): array
    {
        $decision = PaymentRuleHelper::decide($this, $oldStatusId, $newStatusId, PaymentRuleHelper::SOURCE_GATEWAY);

        if ($decision['action'] === 'park') {
            $this->order_state_id = $decision['target'];
            $this->order_params   = PaymentRuleHelper::withMarker($this->order_params ?? null, $decision['intended'], $decision['target']);
        }

        return $decision;
    }

    /** Evidence written by a later store() on a parked order releases it; the in-memory row follows the move. */
    private function promoteIfParked(): void
    {
        if (empty($this->j2commerce_order_id) || PaymentRuleHelper::readMarker($this->order_params ?? null) === null) {
            return;
        }

        try {
            $moved = PaymentRuleHelper::promote((int) $this->j2commerce_order_id);
        } catch (\Throwable $e) {
            Log::add('Payment rule promotion failed for order ' . $this->order_id . ': ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            return;
        }

        if ($moved !== null) {
            $this->order_state_id = $moved;
            $this->order_params   = PaymentRuleHelper::withoutMarker($this->order_params);
        }
    }

    /**
     * Re-point history rows written against a placeholder order_id onto the finalised one.
     *
     * A direct UPDATE, deliberately outside the status-change dispatch above: it must run on
     * every order_id change regardless of whether the status also changed, and it must never
     * become part of the listener/transaction surface that block owns.
     */
    private function repointOrderHistories(string $oldOrderId, string $newOrderId): void
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_orderhistories'))
            ->set($db->quoteName('order_id') . ' = :newOrderId')
            ->where($db->quoteName('order_id') . ' = :oldOrderId')
            ->bind(':newOrderId', $newOrderId)
            ->bind(':oldOrderId', $oldOrderId);

        $db->setQuery($query);
        $db->execute();
    }

    /** Compare-and-swap: true only for the writer whose read of the old status still held. */
    private function claimStatusTransition(int $oldStatusId, int $newStatusId): bool
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_orders'))
            ->set($db->quoteName('order_state_id') . ' = :newStatusId')
            ->where($db->quoteName('j2commerce_order_id') . ' = :id')
            ->where($db->quoteName('order_state_id') . ' = :oldStatusId')
            ->bind(':newStatusId', $newStatusId, \Joomla\Database\ParameterType::INTEGER)
            ->bind(':id', $this->j2commerce_order_id, \Joomla\Database\ParameterType::INTEGER)
            ->bind(':oldStatusId', $oldStatusId, \Joomla\Database\ParameterType::INTEGER);

        $db->setQuery($query);
        $db->execute();

        return $db->getAffectedRows() === 1;
    }

    /**
     * Resolve an order status ID to its translated status name.
     *
     * Falls back to the numeric ID when no matching status row is found.
     */
    private function resolveStatusName(?int $statusId): string
    {
        if (!$statusId) {
            return (string) ($statusId ?? '');
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('orderstatus_name'))
            ->from($db->quoteName('#__j2commerce_orderstatuses'))
            ->where($db->quoteName('j2commerce_orderstatus_id') . ' = :id')
            ->bind(':id', $statusId, \Joomla\Database\ParameterType::INTEGER);
        $db->setQuery($query);
        $name = (string) ($db->loadResult() ?? '');

        return $name !== '' ? OrderHistoryHelper::text($name) : (string) $statusId;
    }

    /**
     * Generate unique order ID after the record has been stored.
     *
     * Must be called AFTER store() so the auto-increment PK is available.
     */
    public function generateOrderId(): string
    {
        return (string) (time() . $this->j2commerce_order_id);
    }

    /** The entropy is the random suffix, not the order_id; no site secret is involved. */
    public function generateToken(): string
    {
        return md5($this->order_id . bin2hex(random_bytes(8)));
    }

    /**
     * Check if order has specific status(es).
     *
     * @param   int|array  $statusIds  Status ID or array of status IDs.
     *
     * @return  bool  True if order has one of the statuses.
     */
    public function hasStatus(int|array $statusIds): bool
    {
        if (\is_array($statusIds)) {
            return \in_array((int) $this->order_state_id, $statusIds, true);
        }

        return (int) $this->order_state_id === $statusIds;
    }
}
