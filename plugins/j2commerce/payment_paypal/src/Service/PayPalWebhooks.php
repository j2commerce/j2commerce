<?php

/**
 * @package     J2Commerce
 * @subpackage  plg_j2commerce_payment_paypal
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\J2Commerce\PaymentPaypal\Service;

\defined('_JEXEC') or die;

use J2Commerce\Component\J2commerce\Administrator\Helper\CartHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\CurrencyHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderHistoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderStatusHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderTransactionHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\RedemptionHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\TableSaveHelper;
use J2Commerce\Plugin\J2Commerce\PaymentPaypal\Helper\PayPalCurrencyHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Event\Event;
use Joomla\Registry\Registry;

final class PayPalWebhooks
{
    /** Ledger of handled webhook event ids, kept in the generic metafields store. */
    private const EVENT_NAMESPACE = 'paypal';
    private const EVENT_RESOURCE  = 'paypal_webhook_events';
    private const EVENT_METAKEY   = 'webhook_event_id';
    private const SALE_RESOURCE   = 'paypal_renewal_sales';
    private const SALE_METAKEY    = 'sale_id';

    /** Every event type handleEvent() acts on; the plugin form lists them for the merchant to subscribe to. */
    public const HANDLED_EVENTS = [
        'CHECKOUT.ORDER.APPROVED',
        'PAYMENT.CAPTURE.COMPLETED',
        'PAYMENT.CAPTURE.PENDING',
        'PAYMENT.CAPTURE.DENIED',
        'PAYMENT.CAPTURE.REFUNDED',
        'PAYMENT.CAPTURE.REVERSED',
        'CUSTOMER.DISPUTE.CREATED',
        'CUSTOMER.DISPUTE.RESOLVED',
        'BILLING.SUBSCRIPTION.ACTIVATED',
        'BILLING.SUBSCRIPTION.CANCELLED',
        'BILLING.SUBSCRIPTION.SUSPENDED',
        'BILLING.SUBSCRIPTION.EXPIRED',
        'BILLING.SUBSCRIPTION.PAYMENT.FAILED',
        'PAYMENT.SALE.COMPLETED',
        'PAYMENT.SALE.REFUNDED',
    ];

    /**
     * @param \Closure(string, string): array<string, mixed> $captureApprovedOrder checkout capture: (PayPal order id, local order_id)
     * @param (\Closure(string, string, array{id: string, amount: float, currency: string}): array<string, mixed>)|null $settleSubscriptionOrder
     *        subscription checkout settlement: (local order_id, PayPal subscription id, the completed sale)
     * @param (\Closure(object, string, float, string, bool): ?object)|null $createRenewalOrder
     *        creates and pays the order of a renewal PayPal billed: (subscription, sale id, amount, currency, &$scheduleAdvanced)
     */
    public function __construct(
        private PayPalClient $client,
        private string $webhookId,
        private DatabaseInterface $db,
        private \Closure $captureApprovedOrder,
        private ?\Closure $settleSubscriptionOrder = null,
        private ?\Closure $createRenewalOrder = null
    ) {
    }

    public function verifySignature(string $rawBody): bool
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_PAYPAL_')) {
                $headerName           = str_replace('_', '-', substr($key, 5));
                $headers[$headerName] = $value;
            }
        }

        $verifyBody = [
            'auth_algo'         => $headers['PAYPAL-AUTH-ALGO'] ?? '',
            'cert_url'          => $headers['PAYPAL-CERT-URL'] ?? '',
            'transmission_id'   => $headers['PAYPAL-TRANSMISSION-ID'] ?? '',
            'transmission_sig'  => $headers['PAYPAL-TRANSMISSION-SIG'] ?? '',
            'transmission_time' => $headers['PAYPAL-TRANSMISSION-TIME'] ?? '',
            'webhook_id'        => $this->webhookId,
            'webhook_event'     => json_decode($rawBody, true),
        ];

        $result = $this->client->request('POST', '/v1/notifications/verify-webhook-signature', $verifyBody);

        return ($result['body']['verification_status'] ?? '') === 'SUCCESS';
    }

    /**
     * @return array{status: int, message: string}
     */
    public function handleEvent(string $rawBody, Registry $params): array
    {
        $event = json_decode($rawBody, true);
        if (!$event || !isset($event['event_type'])) {
            return ['status' => 400, 'message' => 'Invalid event payload'];
        }

        $eventId = $event['id'] ?? '';
        if ($this->isAlreadyProcessed($eventId)) {
            return ['status' => 200, 'message' => 'Event already processed'];
        }

        try {
            $result = match ($event['event_type']) {
                'CHECKOUT.ORDER.APPROVED'             => $this->handleOrderApproved($event, $params),
                'PAYMENT.CAPTURE.COMPLETED'           => $this->handleCaptureCompleted($event, $params),
                'PAYMENT.CAPTURE.PENDING'             => $this->handleCapturePending($event, $params),
                'PAYMENT.CAPTURE.DENIED'              => $this->handleCaptureDenied($event, $params),
                'PAYMENT.CAPTURE.REFUNDED'            => $this->handleCaptureRefunded($event, $params),
                'PAYMENT.CAPTURE.REVERSED'            => $this->handleCaptureReversed($event, $params),
                'CUSTOMER.DISPUTE.CREATED'            => $this->handleDisputeCreated($event, $params),
                'CUSTOMER.DISPUTE.RESOLVED'           => $this->handleDisputeResolved($event, $params),
                'BILLING.SUBSCRIPTION.ACTIVATED'      => $this->handleSubscriptionActivated($event, $params),
                'BILLING.SUBSCRIPTION.CANCELLED'      => $this->handleSubscriptionStatusChange($event, 'canceled', $params),
                'BILLING.SUBSCRIPTION.SUSPENDED'      => $this->handleSubscriptionStatusChange($event, 'pending', $params),
                'BILLING.SUBSCRIPTION.EXPIRED'        => $this->handleSubscriptionStatusChange($event, 'expired', $params),
                'PAYMENT.SALE.COMPLETED'              => $this->handleSubscriptionRenewalSuccess($event, $params),
                'PAYMENT.SALE.REFUNDED'               => $this->handleSaleRefunded($event, $params),
                'BILLING.SUBSCRIPTION.PAYMENT.FAILED' => $this->handleSubscriptionRenewalFailed($event, $params),
                default                               => ['status' => 200, 'message' => 'Event type not handled: ' . $event['event_type']],
            };

            if ($eventId !== '' && $result['status'] >= 200 && $result['status'] < 300) {
                // Recorded only on a 2xx: PayPal retries anything else, and a claim taken
                // before the handler ran would answer that retry "already processed".
                $this->recordProcessedEvent($eventId);
            }

            return $result;
        } catch (\Throwable $e) {
            Factory::getApplication()->getLogger()->error(
                'PayPal webhook handler error: ' . $e->getMessage(),
                ['category' => 'j2commerce.paypal']
            );

            return ['status' => 500, 'message' => 'Internal error'];
        }
    }

    /**
     * Map a PayPal subscription id (I-XXX...) to a local J2Commerce subscription id
     * by reading the paypal_subscription_id metafield set at onJ2CommerceAfterPayment.
     */
    private function loadLocalSubscriptionByPayPalId(string $paypalSubscriptionId, bool $orSetAside = false): ?\stdClass
    {
        if ($paypalSubscriptionId === '') {
            return null;
        }

        $metakeys      = $orSetAside
            ? ['paypal_subscription_id', 'paypal_subscription_id_retired', 'paypal_subscription_id_canceled']
            : ['paypal_subscription_id'];
        $namespace     = 'subscription';
        $ownerResource = 'subscriptions';

        $query = $this->db->getQuery(true)
            ->select('s.*')
            ->from($this->db->quoteName('#__j2commerce_metafields', 'm'))
            ->innerJoin(
                $this->db->quoteName('#__j2commerce_subscriptions', 's')
                . ' ON ' . $this->db->quoteName('s.id') . ' = ' . $this->db->quoteName('m.owner_id')
            )
            ->whereIn($this->db->quoteName('m.metakey'), $metakeys, ParameterType::STRING)
            ->where($this->db->quoteName('m.namespace') . ' = :ns')
            ->where($this->db->quoteName('m.owner_resource') . ' = :res')
            ->where($this->db->quoteName('m.metavalue') . ' = :pps')
            ->bind(':ns', $namespace)
            ->bind(':res', $ownerResource)
            ->bind(':pps', $paypalSubscriptionId)
            ->setLimit(1);

        $this->db->setQuery($query);

        return $this->db->loadObject() ?: null;
    }

    /**
     * @param array<string, mixed> $event
     * @return array{status: int, message: string}
     */
    private function handleSubscriptionActivated(array $event, Registry $params): array
    {
        $paypalSubId  = (string) ($event['resource']['id'] ?? '');
        $subscription = $this->loadLocalSubscriptionByPayPalId($paypalSubId);

        // AfterPayment creates the local subscription. Its order's approval may still be running it,
        // or may have died before it could, in which case this delivery finishes it.
        if ($subscription === null && ($order = $this->loadOrderByPayPalSubscriptionId($paypalSubId))) {
            $pending = $this->followUpsResponse($order, $params);

            if ($pending !== null) {
                return $pending;
            }

            $subscription = $this->loadLocalSubscriptionByPayPalId($paypalSubId);
        }

        if ($subscription === null) {
            return $this->stopReplacedPlan($paypalSubId, false)
                ?? ['status' => 404, 'message' => 'Local subscription not found for ' . $paypalSubId];
        }

        $current = (string) ($subscription->status ?? '');

        // Activation lands as active, in_trial or future (the listener maps it by date), so a replay on a live
        // subscription would repeat its history and email. PayPal never reactivates an ended subscription.
        if (\in_array($current, ['active', 'in_trial', 'future'], true)) {
            return ['status' => 200, 'message' => 'Subscription #' . $subscription->id . ' already active'];
        }

        if (\in_array($current, ['canceled', 'expired'], true)) {
            return ['status' => 200, 'message' => 'Subscription #' . $subscription->id . ' has ended; activation ignored'];
        }

        Factory::getApplication()->getDispatcher()->dispatch(
            'onJ2CommerceChangeSubscriptionStatus',
            new Event('onJ2CommerceChangeSubscriptionStatus', [(int) $subscription->id, 'active', 1])
        );

        return ['status' => 200, 'message' => 'Subscription #' . $subscription->id . ' activated'];
    }

    /**
     * A PayPal-side plan left unapproved on an order that was then paid with a saved payment method
     * can still be approved later. The store runs that order's renewals, so the plan is canceled.
     * The order gets a note when the plan has billed or could not be canceled. Null when no such
     * order holds the plan.
     *
     * @return array{status: int, message: string}|null
     */
    private function stopReplacedPlan(string $paypalSubId, bool $billed): ?array
    {
        if (preg_match('/^I-[A-Z0-9]{6,40}$/', $paypalSubId) !== 1) {
            return null;
        }

        $like  = '%' . $paypalSubId . '%';
        $type  = 'payment_paypal';
        $query = $this->db->getQuery(true)
            ->select($this->db->quoteName(['j2commerce_order_id', 'order_id', 'subscription_id', 'order_state_id', 'order_total', 'transaction_id', 'transaction_status', 'transaction_details']))
            ->from($this->db->quoteName('#__j2commerce_orders'))
            ->where($this->db->quoteName('transaction_details') . ' LIKE :sub_id')
            ->where($this->db->quoteName('orderpayment_type') . ' = :type')
            ->order($this->db->quoteName('j2commerce_order_id') . ' DESC')
            ->bind(':sub_id', $like)
            ->bind(':type', $type);
        $order = null;

        foreach ($this->db->setQuery($query, 0, 200)->loadObjectList() as $candidate) {
            $details = PayPalOrderStates::details((string) ($candidate->transaction_details ?? ''));
            $paidBy  = (string) ($candidate->transaction_id ?? '');

            // Settled on the saved method: by a capture the checkout or the capture event
            // recorded, or with nothing to pay at the start. An order the plan itself paid while
            // a subscription of its own holds that method renews on it too, so its plan was to end as well.
            $settled = match ($paidBy) {
                ''           => (float) ($candidate->order_total ?? 0) <= 0.0,
                $paypalSubId => $this->subscriptionHoldsMethod($candidate, (string) ($details['paypal_vault_id'] ?? '')),
                default      => hash_equals((string) ($details['capture_id'] ?? ''), $paidBy) || !empty($details['capture_completed_at']),
            };

            // LIKE only narrows; the decoded id decides. A method that was merely stored says
            // nothing about who bills this order.
            if (
                hash_equals((string) ($details['paypal_subscription_id'] ?? ''), $paypalSubId)
                && (string) ($details['paypal_vault_id'] ?? '') !== ''
                && $settled
                // A payment given back later was still made on the saved method.
                && \in_array(strtoupper((string) ($candidate->transaction_status ?? '')), ['COMPLETED', 'REFUNDED', 'REVERSED'], true)
            ) {
                $order = $candidate;

                break;
            }
        }

        if ($order === null) {
            return null;
        }

        $canceled = false;
        $gone     = false;

        try {
            $plans    = new PayPalSubscriptions($this->client);
            $canceled = $plans->cancelSubscription($paypalSubId, 'Replaced by a saved payment method');
            // A plan PayPal no longer has cannot bill, and asking again would not change the answer.
            $gone = !$canceled && (int) ($plans->getSubscriptionDetails($paypalSubId)['status'] ?? 0) === 404;
        } catch (\Throwable $e) {
            Factory::getApplication()->getLogger()->error(
                'PayPal replaced plan cancel exception: ' . $e->getMessage(),
                ['category' => 'j2commerce.paypal', 'order_id' => $order->order_id]
            );
        }

        if ($billed) {
            PayPalOrderStates::addHistoryOnce($this->db, $order, Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_PLAN_ALREADY_BILLED', $paypalSubId));
        }

        if ($gone) {
            return ['status' => 200, 'message' => 'Replaced plan ' . $paypalSubId . ' no longer exists at PayPal'];
        }

        if (!$canceled) {
            Factory::getApplication()->getLogger()->error(
                'PayPal replaced plan cancel failed',
                ['category' => 'j2commerce.paypal', 'order_id' => $order->order_id]
            );
            PayPalOrderStates::addHistoryOnce($this->db, $order, Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_PLAN_NOT_CANCELED', $paypalSubId));

            // Delivered again, so the cancel is tried again.
            return ['status' => 503, 'message' => 'Replaced plan ' . $paypalSubId . ' could not be canceled'];
        }

        return ['status' => 200, 'message' => 'Replaced plan ' . $paypalSubId . ' canceled on order ' . $order->order_id];
    }

    /** Whether a subscription made from this order, or the one the order renews, holds this saved method. */
    private function subscriptionHoldsMethod(object $order, string $vaultId): bool
    {
        if ($vaultId === '') {
            return false;
        }

        $orderId   = (string) $order->order_id;
        $renews    = (int) ($order->subscription_id ?? 0);
        $namespace = 'subscription';
        $resource  = 'subscriptions';
        $metakey   = 'paypal_vault_id';
        $query     = $this->db->getQuery(true)
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__j2commerce_metafields', 'm'))
            ->innerJoin(
                $this->db->quoteName('#__j2commerce_subscriptions', 's')
                . ' ON ' . $this->db->quoteName('s.id') . ' = ' . $this->db->quoteName('m.owner_id')
            )
            ->where($this->db->quoteName('m.metakey') . ' = :metakey')
            ->where($this->db->quoteName('m.namespace') . ' = :ns')
            ->where($this->db->quoteName('m.owner_resource') . ' = :res')
            ->where($this->db->quoteName('m.metavalue') . ' = :vault')
            ->where('(' . $this->db->quoteName('s.order_id') . ' = :oid OR ' . $this->db->quoteName('s.id') . ' = :renews)')
            ->bind(':metakey', $metakey)
            ->bind(':ns', $namespace)
            ->bind(':res', $resource)
            ->bind(':vault', $vaultId)
            ->bind(':oid', $orderId)
            ->bind(':renews', $renews, ParameterType::INTEGER);

        return (int) $this->db->setQuery($query)->loadResult() > 0;
    }

    /**
     * Handle CANCELLED, SUSPENDED, EXPIRED — direct status changes on the local sub.
     *
     * @param array<string, mixed> $event
     * @return array{status: int, message: string}
     */
    private function handleSubscriptionStatusChange(array $event, string $newStatus, Registry $params): array
    {
        $paypalSubId  = (string) ($event['resource']['id'] ?? '');
        $subscription = $this->loadLocalSubscriptionByPayPalId($paypalSubId);

        if ($subscription === null) {
            return $this->noteUnpaidCheckoutOrder($paypalSubId, $params, \in_array($newStatus, ['canceled', 'expired'], true))
                ?? ['status' => 404, 'message' => 'Local subscription not found for ' . $paypalSubId];
        }

        // A pause made on the site suspends the subscription here first; this notice only echoes it back.
        if ($newStatus === 'pending' && (string) ($subscription->status ?? '') === 'on_hold') {
            return ['status' => 200, 'message' => 'Subscription #' . $subscription->id . ' already paused'];
        }

        Factory::getApplication()->getDispatcher()->dispatch(
            'onJ2CommerceChangeSubscriptionStatus',
            new Event('onJ2CommerceChangeSubscriptionStatus', [(int) $subscription->id, $newStatus, 1])
        );

        return ['status' => 200, 'message' => 'Subscription #' . $subscription->id . ' → ' . $newStatus];
    }

    /**
     * Recurring sale completed — dispatch SuccessRenewalPayment so the local sub
     * advances its billing cycle and (optionally) creates a renewal order shell.
     *
     * @param array<string, mixed> $event
     * @return array{status: int, message: string}
     */
    private function handleSubscriptionRenewalSuccess(array $event, Registry $params): array
    {
        $resource    = $event['resource'] ?? [];
        $paypalSubId = (string) ($resource['billing_agreement_id'] ?? '');

        if ($paypalSubId === '') {
            // Not a recurring sale event (could be a regular Orders v2 capture echo) — ignore.
            return ['status' => 200, 'message' => 'Sale event not subscription-related'];
        }

        // A plan set aside for a saved payment method bills until PayPal confirms its cancel, and a sale
        // taken just before the cancel is announced after it: both still count.
        $subscription = $this->loadLocalSubscriptionByPayPalId($paypalSubId, true);

        if ($subscription === null) {
            // No local subscription yet: this may be the first payment of a checkout order still awaiting it.
            $settled = $this->settleCheckoutOrder($paypalSubId, $resource, $params);

            if ($settled !== null) {
                return $settled;
            }

            // A sale already on an order's ledger was recorded when that order was approved.
            $saleId = (string) ($resource['id'] ?? '');

            if ($saleId !== '' && $this->isSaleOnLedger($saleId)) {
                return ['status' => 200, 'message' => 'Sale already recorded'];
            }

            return $this->stopReplacedPlan($paypalSubId, strtolower((string) ($resource['state'] ?? '')) === 'completed')
                ?? ['status' => 404, 'message' => 'Local subscription not found for ' . $paypalSubId];
        }

        $saleId = (string) ($resource['id'] ?? '');

        if ($saleId === '' || strtolower((string) ($resource['state'] ?? '')) !== 'completed') {
            return ['status' => 200, 'message' => 'Sale not completed; nothing recorded'];
        }

        // One request at a time per sale, shared with the checkout approval that may record the same sale.
        $locks = RedemptionHelper::acquireLocks(['ps:' . md5($saleId)]);

        if ($locks === null) {
            return ['status' => 503, 'message' => 'Sale is being handled; retry'];
        }

        try {
            return $this->applySubscriptionSale($subscription, $paypalSubId, $resource);
        } finally {
            RedemptionHelper::releaseLocks($locks);
        }
    }

    /**
     * A completed sale on a subscription this store has linked: the first cycle's sale goes on the
     * checkout order, any later one advances the schedule once. Runs under the sale's lock.
     *
     * @param array<string, mixed> $resource
     * @return array{status: int, message: string}
     */
    private function applySubscriptionSale(\stdClass $subscription, string $paypalSubId, array $resource): array
    {
        $saleId = (string) ($resource['id'] ?? '');

        // Counted before, or already on an order's ledger: this sale has been used.
        if ($this->isSaleCounted($saleId) || $this->isSaleOnLedger($saleId)) {
            return ['status' => 200, 'message' => 'Sale already recorded'];
        }

        // Compare the sale against the subscription before advancing the cycle, the way
        // handleCaptureCompleted() compares a capture against its order. Without this the
        // cycle advances for the local renewal amount whatever the sale actually was.
        $saleAmount   = (float) ($resource['amount']['total'] ?? 0);
        $saleCurrency = strtoupper(trim((string) ($resource['amount']['currency'] ?? '')));
        $parentOrder  = $this->loadSubscriptionParentOrder($subscription);

        // The expectation is the plan's fixed_price, which createBillingPlan() derives from
        // the parent order's total in the order's own currency -- not renewal_amount, which
        // is a different quantity and would reject every renewal carrying tax, shipping, a
        // discount, more than one unit, or a display currency other than the base one.
        $expectedCurrency = $parentOrder === null ? '' : $this->orderCurrency($parentOrder);
        $expectedAmount   = $parentOrder === null
            ? null
            : $this->roundToCurrency(
                CurrencyHelper::convertForOrder((float) ($parentOrder->order_total ?? 0), $parentOrder),
                $expectedCurrency
            );

        // A plan on a store-set schedule bills the parent order once, then this figure every cycle.
        $recurring = $parentOrder === null ? null : (json_decode((string) ($parentOrder->transaction_details ?? ''), true)['paypal_recurring_total'] ?? null);

        // Only a sale at the setup amount can be the first one; any other sale at the recurring figure is a renewal.
        $isRenewalAmount = $recurring !== null && PayPalCurrencyHelper::sameAmount($saleAmount, (float) $recurring, $saleCurrency)
            && !($expectedAmount !== null && PayPalCurrencyHelper::sameAmount($saleAmount, $expectedAmount, $saleCurrency));

        if ($recurring !== null && PayPalCurrencyHelper::sameAmount($saleAmount, (float) $recurring, $saleCurrency)) {
            $expectedAmount = (float) $recurring;
        }

        if (
            $expectedAmount === null
            || $expectedCurrency === ''
            || $saleCurrency !== $expectedCurrency
            || !PayPalCurrencyHelper::sameAmount($saleAmount, $expectedAmount, $saleCurrency)
        ) {
            Factory::getApplication()->getLogger()->error(
                'PayPal webhook renewal amount mismatch — manual review required',
                [
                    'category'     => 'j2commerce.paypal',
                    'subscription' => $subscription->id ?? '',
                    'received'     => $saleAmount . ' ' . $saleCurrency,
                    'expected'     => ($expectedAmount ?? 'unresolved') . ' ' . $expectedCurrency,
                ]
            );

            return ['status' => 409, 'message' => 'Amount/currency mismatch'];
        }

        // The first cycle's sale is also announced here. It belongs to the checkout order and is no
        // renewal: approval already recorded it (or does so now when it posted late), and advancing the
        // cycle for it would bill-date the subscription one period ahead.
        $parentPk = (int) ($parentOrder->j2commerce_order_id ?? 0);
        $charges  = array_column(OrderTransactionHelper::getCharges($parentPk), 'gateway_txn_id');

        if ($saleId !== '' && \in_array($saleId, $charges, true)) {
            return ['status' => 200, 'message' => 'First-cycle sale already recorded'];
        }

        // Both sides UTC: orders.created_on is stored in UTC and create_time is ISO 8601.
        $orderedAt = strtotime((string) ($parentOrder->created_on ?? '') . ' UTC') ?: 0;
        $saleAt    = strtotime((string) ($resource['create_time'] ?? '')) ?: 0;

        if ($saleId !== '' && $charges === [] && !$isRenewalAmount) {
            // Most first sales post within minutes. A later (or redelivered) one is the first cycle
            // when PayPal lists no other sale on the subscription before it.
            $isFirstCycle = $orderedAt > 0 && $saleAt > 0 && abs($saleAt - $orderedAt) < 86400;

            if (!$isFirstCycle && $orderedAt > 0 && $saleAt > $orderedAt) {
                $list = $this->client->request(
                    'GET',
                    '/v1/billing/subscriptions/' . rawurlencode($paypalSubId) . '/transactions?start_time='
                    . rawurlencode(gmdate('Y-m-d\TH:i:s\Z', $orderedAt - 86400)) . '&end_time=' . rawurlencode(gmdate('Y-m-d\TH:i:s\Z', $saleAt + 60))
                );

                if ((int) ($list['status'] ?? 0) !== 200) {
                    return ['status' => 503, 'message' => 'Subscription transactions unavailable'];
                }

                $earlier = array_filter(
                    (array) ($list['body']['transactions'] ?? []),
                    static fn ($t) => ($t['id'] ?? '') !== $saleId && (strtotime((string) ($t['time'] ?? '')) ?: PHP_INT_MAX) < $saleAt
                );
                $isFirstCycle = $earlier === [];
            }

            if ($isFirstCycle) {
                OrderTransactionHelper::addCharge($parentPk, 'payment_paypal', $saleId, $saleAmount, $saleCurrency);

                return ['status' => 200, 'message' => 'First-cycle sale recorded on the checkout order'];
            }
        }

        // The setup amount is billed once; a second sale at it is not what this plan charges.
        if ($recurring !== null && !PayPalCurrencyHelper::sameAmount($saleAmount, (float) $recurring, $saleCurrency)) {
            Factory::getApplication()->getLogger()->error(
                'PayPal webhook renewal amount mismatch — manual review required',
                [
                    'category'     => 'j2commerce.paypal',
                    'subscription' => $subscription->id ?? '',
                    'received'     => $saleAmount . ' ' . $saleCurrency,
                    'expected'     => $recurring . ' ' . $expectedCurrency,
                ]
            );

            return ['status' => 409, 'message' => 'Amount/currency mismatch'];
        }

        // Counted first: a listener that fails part-way must not let a second delivery advance the
        // schedule again. The failure is logged with the sale so staff can check the subscription.
        $this->recordCountedSale($saleId);

        // Every renewal PayPal bills gets its own paid order, so the shop can ship it and account for it.
        $renewalOrder = null;
        // Set when paying the new order already moved the schedule: moving it again would give a free cycle.
        $advanced     = false;

        try {
            $renewalOrder = $this->createRenewalOrder === null
                ? null
                : ($this->createRenewalOrder)($subscription, $saleId, $saleAmount, $saleCurrency, $advanced);
        } catch (\Throwable $e) {
            Factory::getApplication()->getLogger()->error(
                'PayPal renewal order not created: ' . $e->getMessage(),
                ['category' => 'j2commerce.paypal', 'subscription' => $subscription->id ?? '', 'sale' => $saleId]
            );
        }

        if ($renewalOrder === null) {
            // The schedule still moves, since PayPal has billed. Staff can see the missing order in the log.
            Factory::getApplication()->getLogger()->error(
                'PayPal renewal billed but no renewal order was created; create it by hand',
                ['category' => 'j2commerce.paypal', 'subscription' => $subscription->id ?? '', 'sale' => $saleId]
            );

            // Build a minimal order-like object the renewal helper can consume.
            $renewalOrder = (object) [
                'order_id'       => (string) ($subscription->order_id ?? ''),
                'order_total'    => (float) $expectedAmount,
                'currency_code'  => $expectedCurrency,
                'transaction_id' => $saleId,
                'paypal_sale_id' => $saleId,
            ];
        }

        try {
            Factory::getApplication()->getDispatcher()->dispatch(
                'onJ2CommerceSuccessRenewalPayment',
                new Event('onJ2CommerceSuccessRenewalPayment', [
                    'subscription'      => $subscription,
                    'order'             => $renewalOrder,
                    'updateRenewalDate' => !$advanced,
                ])
            );
        } catch (\Throwable $e) {
            Factory::getApplication()->getLogger()->error(
                'PayPal renewal sale counted but its follow-up failed; check the subscription schedule',
                ['category' => 'j2commerce.paypal', 'subscription' => $subscription->id ?? '', 'sale' => $saleId]
            );

            throw $e;
        }

        return ['status' => 200, 'message' => 'Subscription #' . $subscription->id . ' renewal recorded'];
    }

    /**
     * A sale PayPal billed whose notification never arrived, found in the subscription's transaction list:
     * it is handled exactly like the notification would have been.
     *
     * @param array<string, mixed> $transaction one entry of GET /v1/billing/subscriptions/{id}/transactions
     * @return array{status: int, message: string}
     */
    public function recordMissedSale(string $paypalSubId, array $transaction, Registry $params): array
    {
        $gross = (array) ($transaction['amount_with_breakdown']['gross_amount'] ?? []);

        return $this->handleSubscriptionRenewalSuccess([
            'resource' => [
                'id'                   => (string) ($transaction['id'] ?? ''),
                'state'                => strtolower((string) ($transaction['status'] ?? '')),
                'billing_agreement_id' => $paypalSubId,
                'create_time'          => (string) ($transaction['time'] ?? ''),
                'amount'               => [
                    'total'    => (string) ($gross['value'] ?? '0'),
                    'currency' => (string) ($gross['currency_code'] ?? ''),
                ],
            ],
        ], $params);
    }

    /** Has this sale already advanced a subscription's schedule through the renewal notification? */
    public function isSaleCounted(string $saleId): bool
    {
        $namespace = self::EVENT_NAMESPACE;
        $resource  = self::SALE_RESOURCE;
        $metakey   = self::SALE_METAKEY;
        $query     = $this->db->getQuery(true)
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__j2commerce_metafields'))
            ->where($this->db->quoteName('namespace') . ' = :ns')
            ->where($this->db->quoteName('owner_resource') . ' = :res')
            ->where($this->db->quoteName('metakey') . ' = :metakey')
            ->where($this->db->quoteName('metavalue') . ' = :sale')
            ->bind(':ns', $namespace)
            ->bind(':res', $resource)
            ->bind(':metakey', $metakey)
            ->bind(':sale', $saleId);

        return (int) $this->db->setQuery($query)->loadResult() > 0;
    }

    /** Kept for good, unlike event ids: a sale stays usable at PayPal long after its notification. */
    public function recordCountedSale(string $saleId): void
    {
        $row = (object) [
            'metakey'        => self::SALE_METAKEY,
            'namespace'      => self::EVENT_NAMESPACE,
            'scope'          => '',
            'metavalue'      => $saleId,
            'valuetype'      => 'string',
            'description'    => '',
            'owner_id'       => 0,
            'owner_resource' => self::SALE_RESOURCE,
            'created_at'     => date('Y-m-d H:i:s'),
            'updated_at'     => date('Y-m-d H:i:s'),
        ];

        $this->db->insertObject('#__j2commerce_metafields', $row);
    }

    /**
     * @param array<string, mixed> $event
     * @return array{status: int, message: string}
     */
    private function handleSubscriptionRenewalFailed(array $event, Registry $params): array
    {
        $resource    = $event['resource'] ?? [];
        $paypalSubId = (string) ($resource['id'] ?? '');

        $subscription = $this->loadLocalSubscriptionByPayPalId($paypalSubId);

        if ($subscription === null) {
            return $this->noteUnpaidCheckoutOrder($paypalSubId, $params, false)
                ?? ['status' => 404, 'message' => 'Local subscription not found for ' . $paypalSubId];
        }

        $renewalOrder = (object) [
            'order_id'      => (string) ($subscription->order_id ?? ''),
            'order_total'   => (float) ($subscription->renewal_amount ?? 0),
            'currency_code' => 'USD',
        ];

        Factory::getApplication()->getDispatcher()->dispatch(
            'onJ2CommerceFailedRenewalPayment',
            new Event('onJ2CommerceFailedRenewalPayment', [
                'subscription' => $subscription,
                'order'        => $renewalOrder,
            ])
        );

        return ['status' => 200, 'message' => 'Subscription #' . $subscription->id . ' renewal failure recorded'];
    }

    /**
     * Settles a subscription checkout order from the completed sale PayPal announces for it.
     * Null when the sale is not completed or no order still awaits payment on this subscription.
     *
     * @param array<string, mixed> $resource
     * @return array{status: int, message: string}|null
     */
    private function settleCheckoutOrder(string $paypalSubId, array $resource, Registry $params): ?array
    {
        if (
            $this->settleSubscriptionOrder === null
            || (string) ($resource['id'] ?? '') === ''
            || strtolower((string) ($resource['state'] ?? '')) !== 'completed'
        ) {
            return null;
        }

        $order = $this->loadOrderAwaitingSubscriptionPayment($paypalSubId, $params);

        if ($order === null) {
            return null;
        }

        // A held order's cart was emptied when the buyer approved; anything in it now is a later cart.
        $emptyCart = strtoupper((string) ($order->transaction_status ?? '')) !== 'PENDING';

        $result = ($this->settleSubscriptionOrder)((string) $order->order_id, $paypalSubId, [
            'id'       => (string) ($resource['id'] ?? ''),
            'amount'   => (float) ($resource['amount']['total'] ?? 0),
            'currency' => strtoupper(trim((string) ($resource['amount']['currency'] ?? ''))),
        ]);

        if (!empty($result['success'])) {
            if (($result['send_emails'] ?? true) !== false) {
                $this->sendOrderEmails((string) $order->order_id, true);
            }

            // The buyer is not on this request, so their cart would otherwise survive the purchase.
            if ($emptyCart) {
                CartHelper::emptyCart((string) $order->order_id);
            }

            return ['status' => 200, 'message' => 'Subscription order settled'];
        }

        // PayPal has billed, so the cart must not be bought again while the order is held.
        if ($emptyCart && (!empty($result['review']) || !empty($result['pending']))) {
            CartHelper::emptyCart((string) $order->order_id);
        }

        // Held for staff with the sale recorded: delivering it again would change nothing.
        if (!empty($result['review']) && empty($result['transient'])) {
            return ['status' => 200, 'message' => 'Payment held for review'];
        }

        if (!empty($result['pending']) || !empty($result['transient'])) {
            return ['status' => 503, 'message' => 'Settlement not completed; retry'];
        }

        return ['status' => 200, 'message' => 'Sale not applied; order left awaiting payment'];
    }

    /**
     * Records that PayPal did not collect the first payment of a checkout order still awaiting it;
     * a closed subscription also lifts the hold. Null when there is no such order.
     *
     * @return array{status: int, message: string}|null
     */
    private function noteUnpaidCheckoutOrder(string $paypalSubId, Registry $params, bool $closed): ?array
    {
        $order = $this->loadOrderAwaitingSubscriptionPayment($paypalSubId, $params);

        if ($order === null) {
            return null;
        }

        $orderPk = (int) $order->j2commerce_order_id;

        // A payment on record means PayPal did collect: the order is with staff and is not called unpaid.
        if (
            !empty(PayPalOrderStates::details((string) ($order->transaction_details ?? ''))['payment_under_review'])
            || OrderTransactionHelper::getCharges($orderPk) !== []
        ) {
            return ['status' => 200, 'message' => 'Checkout order has a recorded payment; left for review'];
        }

        // PayPal has stopped collecting for good, so the hold is lifted and the buyer can pay the order again.
        if ($closed) {
            $failed  = 'FAILED';
            $pending = 'PENDING';
            $query   = $this->db->getQuery(true)
                ->update($this->db->quoteName('#__j2commerce_orders'))
                ->set($this->db->quoteName('transaction_status') . ' = :failed')
                ->where($this->db->quoteName('j2commerce_order_id') . ' = :pk')
                ->where($this->db->quoteName('transaction_id') . ' = :sub_id')
                ->where($this->db->quoteName('transaction_status') . ' = :pending')
                ->whereIn($this->db->quoteName('order_state_id'), PayPalOrderStates::awaitingStateIds($params))
                ->bind(':failed', $failed)
                ->bind(':pk', $orderPk, ParameterType::INTEGER)
                ->bind(':sub_id', $paypalSubId)
                ->bind(':pending', $pending);
            $this->db->setQuery($query)->execute();
        }

        PayPalOrderStates::addHistoryOnce(
            $this->db,
            $order,
            Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_SUBSCRIPTION_FIRST_PAYMENT_NOT_RECEIVED', $paypalSubId)
        );

        return ['status' => 200, 'message' => 'Unpaid checkout order noted'];
    }

    /** The checkout order created for this PayPal subscription, while it still awaits payment. */
    private function loadOrderAwaitingSubscriptionPayment(string $paypalSubId, Registry $params): ?\stdClass
    {
        $awaiting = PayPalOrderStates::awaitingStateIds($params);

        // PayPal subscription ids are "I-" plus capitals and digits. LIKE only narrows; the decoded id decides.
        if ($awaiting === [] || preg_match('/^I-[A-Z0-9]{6,40}$/', $paypalSubId) !== 1) {
            return null;
        }

        $like  = '%' . $paypalSubId . '%';
        $query = $this->db->getQuery(true)
            ->select($this->db->quoteName(['j2commerce_order_id', 'order_id', 'order_state_id', 'order_refund', 'transaction_status', 'transaction_details']))
            ->from($this->db->quoteName('#__j2commerce_orders'))
            ->where($this->db->quoteName('transaction_details') . ' LIKE :sub_id')
            ->whereIn($this->db->quoteName('order_state_id'), $awaiting)
            ->order($this->db->quoteName('j2commerce_order_id') . ' DESC')
            ->bind(':sub_id', $like);

        foreach ($this->db->setQuery($query, 0, 5)->loadObjectList() as $order) {
            $bound = (string) (PayPalOrderStates::details((string) ($order->transaction_details ?? ''))['paypal_subscription_id'] ?? '');

            // A completed payment record is a paid order, or a copy made from one: neither awaits a first payment.
            if (strtoupper((string) ($order->transaction_status ?? '')) === 'COMPLETED') {
                continue;
            }

            if ($bound !== '' && hash_equals($bound, $paypalSubId) && (float) ($order->order_refund ?? 0) <= 0) {
                return $order;
            }
        }

        return null;
    }

    public function isAlreadyProcessed(string $eventId): bool
    {
        if ($eventId === '') {
            return false;
        }

        $namespace = self::EVENT_NAMESPACE;
        $resource  = self::EVENT_RESOURCE;
        $metakey   = self::EVENT_METAKEY;

        $query = $this->db->getQuery(true)
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__j2commerce_metafields'))
            ->where($this->db->quoteName('namespace') . ' = :ns')
            ->where($this->db->quoteName('owner_resource') . ' = :res')
            ->where($this->db->quoteName('metakey') . ' = :metakey')
            ->where($this->db->quoteName('metavalue') . ' = :event_id')
            ->bind(':ns', $namespace)
            ->bind(':res', $resource)
            ->bind(':metakey', $metakey)
            ->bind(':event_id', $eventId);

        if ((int) $this->db->setQuery($query)->loadResult() > 0) {
            return true;
        }

        // Capture-completed also stamps the id onto the order itself, and did so before this
        // ledger existed, so an order still carrying it counts as handled.
        $likePattern = '%"webhook_event_id":"' . addcslashes($eventId, '%_\\') . '"%';

        $query = $this->db->getQuery(true)
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__j2commerce_orders'))
            ->where($this->db->quoteName('transaction_details') . ' LIKE :event_id')
            ->bind(':event_id', $likePattern);

        return (int) $this->db->setQuery($query)->loadResult() > 0;
    }

    /**
     * Ledger an event id so a redelivery is recognised whatever branch handled it. Only
     * handleCaptureCompleted() used to write one, which left every subscription branch
     * un-deduped: a redelivered renewal advanced the billing cycle a second time.
     */
    private function recordProcessedEvent(string $eventId): void
    {
        $namespace = self::EVENT_NAMESPACE;
        $resource  = self::EVENT_RESOURCE;
        $metakey   = self::EVENT_METAKEY;
        $valuetype = 'string';
        $scope     = '';
        $desc      = '';
        $now       = date('Y-m-d H:i:s');

        $query = $this->db->getQuery(true)
            ->insert($this->db->quoteName('#__j2commerce_metafields'))
            ->columns($this->db->quoteName([
                'metakey', 'namespace', 'scope', 'metavalue', 'valuetype',
                'description', 'owner_id', 'owner_resource', 'created_at', 'updated_at',
            ]))
            ->values(':metakey, :ns, :scope, :event_id, :vtype, :desc, 0, :res, :created, :updated')
            ->bind(':metakey', $metakey)
            ->bind(':ns', $namespace)
            ->bind(':scope', $scope)
            ->bind(':event_id', $eventId)
            ->bind(':vtype', $valuetype)
            ->bind(':desc', $desc)
            ->bind(':res', $resource)
            ->bind(':created', $now)
            ->bind(':updated', $now);

        $this->db->setQuery($query)->execute();

        $this->pruneProcessedEvents();
    }

    /**
     * One row per delivery, so the ledger is trimmed to a window comfortably wider than
     * PayPal's retry schedule. Anything older than that can no longer be redelivered.
     *
     * Run on a fraction of deliveries: created_at carries no index, so a sweep on every
     * callback would put a scan of the whole metafields table on the webhook's own request.
     */
    private function pruneProcessedEvents(): void
    {
        if (random_int(1, 100) !== 1) {
            return;
        }

        $namespace = self::EVENT_NAMESPACE;
        $resource  = self::EVENT_RESOURCE;
        $cutoff    = date('Y-m-d H:i:s', strtotime('-90 days'));

        $query = $this->db->getQuery(true)
            ->delete($this->db->quoteName('#__j2commerce_metafields'))
            ->where($this->db->quoteName('namespace') . ' = :ns')
            ->where($this->db->quoteName('owner_resource') . ' = :res')
            ->where($this->db->quoteName('created_at') . ' < :cutoff')
            ->bind(':ns', $namespace)
            ->bind(':res', $resource)
            ->bind(':cutoff', $cutoff);

        $this->db->setQuery($query)->execute();
    }

    /**
     * @param array<string, mixed> $event
     * @return array{status: int, message: string}
     */
    private function handleCaptureCompleted(array $event, Registry $params): array
    {
        $resource  = $event['resource'] ?? [];
        $customId  = $resource['custom_id'] ?? '';
        $captureId = $resource['id'] ?? '';

        if (!$customId) {
            return ['status' => 400, 'message' => 'Missing custom_id'];
        }

        $order = $this->loadOrderByLocalId($customId);
        if (!$order) {
            return ['status' => 404, 'message' => 'Order not found'];
        }

        $orderTable = Factory::getApplication()
            ->bootComponent('com_j2commerce')
            ->getMVCFactory()
            ->createTable('Order', 'Administrator');

        if (!$orderTable->load(['order_id' => $order->order_id])) {
            return ['status' => 404, 'message' => 'Order not found'];
        }

        // Bind: the captured PayPal order id must match the one stored on this local order.
        $storedDetails = json_decode($orderTable->transaction_details ?? '{}', true);
        $boundPayPalId = (string) ($storedDetails['paypal_order_id'] ?? '');
        $eventOrderId  = (string) ($resource['supplementary_data']['related_ids']['order_id'] ?? '');

        // A saved-method charge whose answer never reached the store left no PayPal order id here.
        if (
            $eventOrderId !== ''
            && $boundPayPalId !== $eventOrderId
            && \is_array($storedDetails)
            && (string) ($storedDetails['vault_charge_open'] ?? '') === (string) $orderTable->order_id
        ) {
            $boundPayPalId = $this->adoptOpenVaultCharge($orderTable, $eventOrderId);
        }

        if ($boundPayPalId === '' || $eventOrderId === '' || !hash_equals($boundPayPalId, $eventOrderId)) {
            return ['status' => 400, 'message' => 'PayPal order id not bound to local order'];
        }

        // The capture itself must say so too, not only the event type. Acknowledged without action,
        // since redelivering the same event cannot change its status.
        if (strtoupper((string) ($resource['status'] ?? '')) !== 'COMPLETED') {
            return ['status' => 200, 'message' => 'Capture not completed; ignored'];
        }

        // Prior-state guard: only an order still awaiting payment may be captured; a settled,
        // cancelled or refunded one cannot be flipped. Matches capturePayPalOrder().
        if (
            !PayPalOrderStates::isAwaitingPayment((int) $orderTable->order_state_id, $params)
            || (float) ($orderTable->order_refund ?? 0) > 0
        ) {
            if (!PayPalOrderStates::isSettledOrSettling((string) ($orderTable->transaction_status ?? ''))) {
                $this->noteCaptureOnClosedOrder($orderTable, $captureId);
            }

            PayPalOrderStates::recoverFollowUps($this->db, $orderTable, $params);

            return ['status' => 409, 'message' => 'Order not in a capturable state'];
        }

        // Compare the captured amount and currency against the local order before
        // writing any paid state — a mismatched capture is logged for manual review.
        $captureAmount   = (float) ($resource['amount']['value'] ?? 0);
        $captureCurrency = (string) ($resource['amount']['currency_code'] ?? '');
        $expectedCcy     = $this->orderCurrency($orderTable);
        $expectedAmount  = $this->roundToCurrency(CurrencyHelper::gatewayAmount($orderTable), $expectedCcy);

        if (
            $captureCurrency !== $expectedCcy
            || !PayPalCurrencyHelper::sameAmount($captureAmount, $expectedAmount, $expectedCcy)
        ) {
            Factory::getApplication()->getLogger()->error(
                'PayPal webhook capture amount mismatch — manual review required',
                [
                    'category' => 'j2commerce.paypal',
                    'order_id' => $order->order_id,
                    'captured' => $captureAmount . ' ' . $captureCurrency,
                    'expected' => $expectedAmount . ' ' . $expectedCcy,
                ]
            );

            PayPalOrderStates::addHistoryOnce($this->db, $orderTable, Text::sprintf(
                'COM_J2COMMERCE_ORDER_HISTORY_PAYMENT_MISMATCH',
                $captureAmount . ' ' . $captureCurrency,
                $expectedAmount . ' ' . $expectedCcy
            ));

            return ['status' => 409, 'message' => 'Amount/currency mismatch'];
        }

        // Ahead of the store: a retry after a failed store passes the guard again and dedupes
        // on the capture id, where a retry after the store would stop at the 409 above.
        if ($captureId !== '') {
            OrderTransactionHelper::addCharge(
                (int) $orderTable->j2commerce_order_id,
                'payment_paypal',
                $captureId,
                $captureAmount,
                $captureCurrency
            );
        }

        $confirmedStateId = PayPalOrderStates::resolve($params, PayPalOrderStates::CONFIRMED);

        // The checkout capture may settle this order too. Only the claim owner stores it and runs
        // AfterPayment and the emails; that includes a held payment, and a checkout response the
        // buyer never received.
        $orderPk     = (int) $orderTable->j2commerce_order_id;
        $priorStatus = (string) ($orderTable->transaction_status ?? '');

        $claim = PayPalOrderStates::claimSettlement($this->db, $orderPk, $params);

        if ($claim === null) {
            // The claim is held but the owner has not stored the order yet (or died before it
            // could): ask PayPal to deliver this event again.
            if ($orderTable->load($orderPk) && PayPalOrderStates::isSettlementStored($orderTable, $params)) {
                if (!PayPalOrderStates::isSettledOrSettling((string) ($orderTable->transaction_status ?? ''))) {
                    $this->noteCaptureOnClosedOrder($orderTable, $captureId);
                }

                return $this->followUpsResponse($orderTable, $params) ?? ['status' => 200, 'message' => 'Order already settled'];
            }

            Factory::getApplication()->getLogger()->error(
                'PayPal capture settlement claimed but not stored — staff review if this repeats',
                ['category' => 'j2commerce.paypal', 'order_id' => $orderTable->order_id ?? $orderPk]
            );

            return ['status' => 503, 'message' => 'Settlement in progress'];
        }

        // Reloaded under the row lock, so an edit made since the first load is not written back;
        // state and transaction fields then go out in one store().
        $outcome = PayPalOrderStates::storeUnderClaim(
            $this->db,
            $orderPk,
            $claim,
            $priorStatus,
            static function () use ($orderTable, $orderPk, $confirmedStateId, $captureId, $event): bool {
                if (!$orderTable->load($orderPk)) {
                    return false;
                }

                if ($confirmedStateId > 0) {
                    $orderTable->order_state_id = $confirmedStateId;
                }

                $details = PayPalOrderStates::details((string) $orderTable->transaction_details);

                $details['webhook_event_id']     = $event['id'] ?? '';
                $details['capture_completed_at'] = date('Y-m-d H:i:s');

                $orderTable->transaction_id      = $captureId;
                $orderTable->transaction_status  = 'COMPLETED';
                $orderTable->transaction_details = json_encode(PayPalOrderStates::withFollowUpsPending($details));

                return TableSaveHelper::store($orderTable, 'paypal.webhook.capture_completed');
            }
        );

        // A takeover replaced a claim this delivery held too long: the new owner settles it.
        if ($outcome === 'lost') {
            return ['status' => 503, 'message' => 'Settlement taken over'];
        }

        // The claim was handed back, so PayPal's redelivery can settle the order.
        if ($outcome === 'failed') {
            return ['status' => 500, 'message' => 'Capture write failed'];
        }

        // The order is stored: nothing past this point may stop AfterPayment and the emails.
        try {
            OrderHistoryHelper::add(
                orderId: (string) $orderTable->order_id,
                comment: Text::sprintf('COM_J2COMMERCE_PAYPAL_PAYMENT_COMPLETED', $captureId),
                orderStateId: (int) $orderTable->order_state_id,
            );
        } catch (\Throwable $e) {
            Factory::getApplication()->getLogger()->error(
                'PayPal webhook history write failed: ' . $e->getMessage(),
                ['category' => 'j2commerce.paypal', 'order_id' => $orderTable->order_id]
            );
        }

        try {
            J2CommerceHelper::plugin()->eventWithArray('AfterPayment', [$orderTable]);
        } catch (\Throwable $e) {
            Factory::getApplication()->getLogger()->error(
                'PayPal webhook AfterPayment listener failed: ' . $e->getMessage(),
                ['category' => 'j2commerce.paypal', 'order_id' => $orderTable->order_id]
            );
        }

        $this->sendOrderEmails((string) $orderTable->order_id, true);

        PayPalOrderStates::completeFollowUps($this->db, $orderTable);

        return ['status' => 200, 'message' => 'Capture completed'];
    }

    /**
     * Captures an order the buyer approved at PayPal but never returned to the shop to finish.
     * The checkout capture runs it, so the binding, state and amount guards and the settlement
     * claim are the same; the buyer's own capture, if it arrives too, joins the same claim.
     *
     * @param array<string, mixed> $event
     * @return array{status: int, message: string}
     */
    private function handleOrderApproved(array $event, Registry $params): array
    {
        $resource      = $event['resource'] ?? [];
        $paypalOrderId = (string) ($resource['id'] ?? '');
        $customId      = (string) ($resource['purchase_units'][0]['custom_id'] ?? '');

        if (
            strtoupper((string) ($resource['status'] ?? '')) !== 'APPROVED'
            || strtoupper((string) ($resource['intent'] ?? '')) !== 'CAPTURE'
        ) {
            return ['status' => 200, 'message' => 'Order not awaiting capture; ignored'];
        }

        $order = $customId !== '' ? $this->loadOrderByLocalId($customId) : null;

        if (!$order) {
            return ['status' => 200, 'message' => 'Order not found; ignored'];
        }

        $storedDetails = json_decode($order->transaction_details ?? '{}', true);
        $boundPayPalId = (string) (\is_array($storedDetails) ? ($storedDetails['paypal_order_id'] ?? '') : '');

        if ($paypalOrderId === '' || $boundPayPalId === '' || !hash_equals($boundPayPalId, $paypalOrderId)) {
            return ['status' => 200, 'message' => 'PayPal order id not bound to local order; ignored'];
        }

        // Settled, being settled, closed or refunded: a redelivery after any of those has nothing to capture.
        // An owner that settled it may still be running, or may have died before, its AfterPayment.
        if (
            !PayPalOrderStates::isAwaitingPayment((int) $order->order_state_id, $params)
            || (float) ($order->order_refund ?? 0) > 0
            || PayPalOrderStates::isSettledOrSettling((string) ($order->transaction_status ?? ''))
        ) {
            return $this->followUpsResponse($order, $params) ?? ['status' => 200, 'message' => 'Order no longer awaiting payment'];
        }

        // A held payment is settled by the PAYMENT.CAPTURE.* webhooks, not by capturing again.
        if (strtoupper((string) ($order->transaction_status ?? '')) === 'PENDING' && (string) ($order->transaction_id ?? '') !== '') {
            return ['status' => 200, 'message' => 'Payment held; settled by the capture webhooks'];
        }

        $result = ($this->captureApprovedOrder)($paypalOrderId, (string) $order->order_id);

        if (!empty($result['success'])) {
            // A request that found the order settled by the buyer's own capture sends nothing.
            if (($result['send_emails'] ?? true) !== false) {
                $this->sendOrderEmails((string) $order->order_id, true);
            }

            // The buyer is not on this request, so their cart would otherwise survive the purchase.
            CartHelper::emptyCart((string) $order->order_id);

            return ['status' => 200, 'message' => 'Approved order captured'];
        }

        // Held by PayPal, or another request holds the settlement and has not stored it yet. Either way
        // PayPal delivers this again: a held payment then stops at the check above, and a claim owner
        // that failed has handed the claim back so the redelivery can settle the order.
        if (!empty($result['pending'])) {
            CartHelper::emptyCart((string) $order->order_id);

            return ['status' => 503, 'message' => 'Payment pending; retry'];
        }

        // Only a failure without a usable PayPal answer (no response, 429, 5xx) is worth PayPal delivering this again.
        if (!empty($result['transient'])) {
            return ['status' => 503, 'message' => 'Capture not reached; retry'];
        }

        return ['status' => 200, 'message' => 'Capture refused; order left awaiting payment'];
    }

    /**
     * For an order another request settled: 503 while its owner may still be running AfterPayment,
     * so PayPal comes back; an owner gone past the follow-up window (an hour) is finished here.
     *
     * @return array{status: int, message: string}|null
     */
    private function followUpsResponse(object $order, Registry $params): ?array
    {
        $status = strtoupper((string) ($order->transaction_status ?? ''));
        $state  = PayPalOrderStates::followUps($order);

        // A live claim not yet stored: if its owner fails it hands the claim back, and only a
        // redelivery would then settle the order.
        if ($state === 'running' || ($status !== 'COMPLETED' && PayPalOrderStates::isSettledOrSettling($status))) {
            return ['status' => 503, 'message' => 'Settlement follow-ups in progress'];
        }

        if ($state === 'abandoned') {
            try {
                $orderTable = Factory::getApplication()
                    ->bootComponent('com_j2commerce')
                    ->getMVCFactory()
                    ->createTable('Order', 'Administrator');

                if ($orderTable->load((int) $order->j2commerce_order_id)) {
                    PayPalOrderStates::recoverFollowUps($this->db, $orderTable, $params);
                }
            } catch (\Throwable $e) {
                Factory::getApplication()->getLogger()->error(
                    'PayPal AfterPayment recovery load failed: ' . $e->getMessage(),
                    ['category' => 'j2commerce.paypal', 'order_id' => $order->order_id ?? '']
                );
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $event
     * @return array{status: int, message: string}
     */
    private function handleCapturePending(array $event, Registry $params): array
    {
        $resource = $event['resource'] ?? [];
        $customId = $resource['custom_id'] ?? '';

        if (!$customId) {
            return ['status' => 400, 'message' => 'Missing custom_id'];
        }

        $order = $this->loadOrderByLocalId($customId);
        if (!$order) {
            return ['status' => 404, 'message' => 'Order not found'];
        }

        $this->adoptIfOpen($order, $resource);

        // Same binding the completed handler applies. A capture resource always carries the
        // related order id, so an absent one is treated as a mismatch here.
        if ($this->matchesBinding($order, $resource) !== true) {
            return ['status' => 400, 'message' => 'PayPal order id not bound to local order'];
        }

        // A late or out-of-order pre-settlement event must not demote an order that has
        // already settled: store() fires the transition, which releases stock while the
        // download grant it issued stays live. A reversal or refund may still demote.
        if ($this->hasSettled($order, $params)) {
            return ['status' => 409, 'message' => 'Order already settled'];
        }

        // A notice that arrives after PayPal's refusal of the same order does not put the hold back.
        $refused = (array) (PayPalOrderStates::details((string) ($order->transaction_details ?? ''))['vault_refused'] ?? []);

        if (\in_array((string) ($resource['supplementary_data']['related_ids']['order_id'] ?? ''), $refused, true)) {
            return ['status' => 200, 'message' => 'Capture already refused; ignored'];
        }

        // The same comparison the completed notice makes, before the order is shown as held.
        $captureAmount   = (float) ($resource['amount']['value'] ?? 0);
        $captureCurrency = (string) ($resource['amount']['currency_code'] ?? '');
        $expectedCcy     = $this->orderCurrency($order);
        $expectedAmount  = $this->roundToCurrency(CurrencyHelper::gatewayAmount($order), $expectedCcy);

        if (
            $captureCurrency !== $expectedCcy
            || !PayPalCurrencyHelper::sameAmount($captureAmount, $expectedAmount, $expectedCcy)
        ) {
            Factory::getApplication()->getLogger()->error(
                'PayPal webhook pending capture amount mismatch — manual review required',
                [
                    'category' => 'j2commerce.paypal',
                    'order_id' => $order->order_id,
                    'captured' => $captureAmount . ' ' . $captureCurrency,
                    'expected' => $expectedAmount . ' ' . $expectedCcy,
                ]
            );

            PayPalOrderStates::addHistoryOnce($this->db, $order, Text::sprintf(
                'COM_J2COMMERCE_ORDER_HISTORY_PAYMENT_MISMATCH',
                $captureAmount . ' ' . $captureCurrency,
                $expectedAmount . ' ' . $expectedCcy
            ));

            return ['status' => 409, 'message' => 'Amount/currency mismatch'];
        }

        $pendingStateId = PayPalOrderStates::resolve($params, PayPalOrderStates::PENDING);

        // A redelivered or out-of-order event must not rewrite a status the order already
        // holds: OrderTable::store() moves stock and grants downloads on every transition.
        if (
            $pendingStateId > 0
            && (int) $order->order_state_id === $pendingStateId
            && strtoupper((string) ($order->transaction_status ?? '')) === 'PENDING'
        ) {
            return ['status' => 200, 'message' => 'Order already in the requested state'];
        }

        // Recorded as held even when the checkout never saved its own result, so no second
        // PayPal order can be started for it.
        $write = $this->updateOrderStatus(
            $order,
            $pendingStateId,
            Text::_('COM_J2COMMERCE_PAYPAL_PAYMENT_PENDING'),
            'PENDING',
            (string) ($resource['id'] ?? ''),
            true
        );

        if ($write === 'failed') {
            return ['status' => 500, 'message' => 'Order update failed'];
        }

        if ($write === 'skipped') {
            return ['status' => 409, 'message' => 'Order already settled'];
        }

        return ['status' => 200, 'message' => 'Capture pending'];
    }

    /**
     * @param array<string, mixed> $event
     * @return array{status: int, message: string}
     */
    private function handleCaptureDenied(array $event, Registry $params): array
    {
        $resource = $event['resource'] ?? [];
        $customId = $resource['custom_id'] ?? '';

        if (!$customId) {
            return ['status' => 400, 'message' => 'Missing custom_id'];
        }

        $order = $this->loadOrderByLocalId($customId);
        if (!$order) {
            return ['status' => 404, 'message' => 'Order not found'];
        }

        $this->adoptIfOpen($order, $resource);

        // Same binding the completed handler applies. A capture resource always carries the
        // related order id, so an absent one is treated as a mismatch here.
        if ($this->matchesBinding($order, $resource) !== true) {
            return ['status' => 400, 'message' => 'PayPal order id not bound to local order'];
        }

        // A late or out-of-order pre-settlement event must not demote an order that has
        // already settled: store() fires the transition, which releases stock while the
        // download grant it issued stays live. A reversal or refund may still demote.
        if ($this->hasSettled($order, $params)) {
            return ['status' => 409, 'message' => 'Order already settled'];
        }

        $failedStateId = PayPalOrderStates::resolve($params, PayPalOrderStates::FAILED);

        // A redelivered or out-of-order event must not rewrite a status the order already
        // holds: OrderTable::store() moves stock and grants downloads on every transition.
        if (
            $failedStateId > 0
            && (int) $order->order_state_id === $failedStateId
            && strtoupper((string) ($order->transaction_status ?? '')) === 'DENIED'
        ) {
            // The order already shows an earlier refusal; this one still ends the attempt it answers.
            $this->closeVaultAttempt($order, (string) ($resource['supplementary_data']['related_ids']['order_id'] ?? ''));

            return ['status' => 200, 'message' => 'Order already in the requested state'];
        }

        // The checkout told this buyer the payment was pending and emptied the cart, so the
        // decline is the first news they get of it.
        $wasHeld = strtoupper((string) ($order->transaction_status ?? '')) === 'PENDING';

        $write = $this->updateOrderStatus(
            $order,
            $failedStateId,
            Text::_('COM_J2COMMERCE_PAYPAL_PAYMENT_DENIED'),
            'DENIED',
            '',
            true
        );

        if ($write === 'failed') {
            return ['status' => 500, 'message' => 'Order update failed'];
        }

        if ($write === 'skipped') {
            return ['status' => 409, 'message' => 'Order already settled'];
        }

        $this->closeVaultAttempt($order, (string) ($resource['supplementary_data']['related_ids']['order_id'] ?? ''));

        if ($wasHeld) {
            $this->sendOrderEmails((string) $order->order_id, false);
        }

        return ['status' => 200, 'message' => 'Capture denied'];
    }

    /**
     * A pending or denied notice for a saved-method charge whose answer never reached the store:
     * the order takes PayPal's order id on PayPal's own record of it, as the completed notice does.
     *
     * @param array<string, mixed> $resource
     */
    private function adoptIfOpen(\stdClass $order, array $resource): void
    {
        $details      = json_decode((string) ($order->transaction_details ?? ''), true);
        $eventOrderId = (string) ($resource['supplementary_data']['related_ids']['order_id'] ?? '');

        if (
            $eventOrderId === ''
            || !\is_array($details)
            || (string) ($details['paypal_order_id'] ?? '') === $eventOrderId
            || (string) ($details['vault_charge_open'] ?? '') !== (string) $order->order_id
        ) {
            return;
        }

        $this->adoptOpenVaultCharge($order, $eventOrderId);
    }

    /** PayPal has answered the saved-method charge with a refusal: the next approval is a new request. */
    private function closeVaultAttempt(\stdClass $order, string $paypalOrderId): void
    {
        try {
            $orderPk = (int) $order->j2commerce_order_id;
            $current = (string) $this->db->setQuery(
                $this->db->getQuery(true)
                    ->select($this->db->quoteName('transaction_details'))
                    ->from($this->db->quoteName('#__j2commerce_orders'))
                    ->where($this->db->quoteName('j2commerce_order_id') . ' = :pk')
                    ->bind(':pk', $orderPk, ParameterType::INTEGER)
            )->loadResult();
            $details = json_decode($current, true);

            // Only the attempt this notice answers: a newer one has no PayPal order yet, or another.
            if (
                !\is_array($details)
                || $paypalOrderId === ''
                || (string) ($details['vault_charge_open'] ?? '') !== (string) $order->order_id
                || (string) ($details['paypal_order_id'] ?? '') !== $paypalOrderId
                || \in_array($paypalOrderId, (array) ($details['vault_refused'] ?? []), true)
            ) {
                return;
            }

            $details['vault_charge_open'] = '';
            $details['vault_attempt']     = (int) ($details['vault_attempt'] ?? 0) + 1;

            // A late notice for this refused PayPal order must not be taken for the next attempt.
            if ((string) ($details['paypal_order_id'] ?? '') !== '') {
                $details['vault_refused'] = \array_slice(array_values(array_unique(array_merge(
                    (array) ($details['vault_refused'] ?? []),
                    [(string) $details['paypal_order_id']]
                ))), -5);
            }

            $updated = json_encode($details);

            $this->db->setQuery(
                $this->db->getQuery(true)
                    ->update($this->db->quoteName('#__j2commerce_orders'))
                    ->set($this->db->quoteName('transaction_details') . ' = :details')
                    ->where($this->db->quoteName('j2commerce_order_id') . ' = :pk')
                    ->where($this->db->quoteName('transaction_details') . ' = :current')
                    ->bind(':details', $updated)
                    ->bind(':pk', $orderPk, ParameterType::INTEGER)
                    ->bind(':current', $current)
            )->execute();
        } catch (\Throwable $e) {
            Factory::getApplication()->getLogger()->error(
                'PayPal webhook could not close the saved-method attempt: ' . $e->getMessage(),
                ['category' => 'j2commerce.paypal', 'order_id' => $order->order_id]
            );
        }
    }

    /**
     * @param array<string, mixed> $event
     * @return array{status: int, message: string}
     */
    private function handleCaptureRefunded(array $event, Registry $params): array
    {
        $resource = $event['resource'] ?? [];
        $customId = $resource['custom_id'] ?? '';

        if (!$customId) {
            return ['status' => 400, 'message' => 'Missing custom_id'];
        }

        $order = $this->loadOrderByLocalId($customId);
        if (!$order) {
            return ['status' => 404, 'message' => 'Order not found'];
        }

        // A refund or reversal revokes value already delivered, so it is discarded only on a
        // positive mismatch. An event carrying neither identifier is still acted on -- the
        // custom_id already resolved it, and dropping it would leave the order reading paid.
        if ($this->matchesBinding($order, $resource) === false) {
            return ['status' => 400, 'message' => 'PayPal order id not bound to local order'];
        }

        return $this->applyRefund($order, $resource, $params);
    }

    /**
     * A refund of a subscription sale, made in PayPal or by the order view. The resource is a v1
     * refund (sale_id, amount.total); its id is the refund id the order view already ledgered, so
     * that case dedupes.
     *
     * @param array<string, mixed> $event
     * @return array{status: int, message: string}
     */
    private function handleSaleRefunded(array $event, Registry $params): array
    {
        $resource = $event['resource'] ?? [];
        $saleId   = (string) ($resource['sale_id'] ?? '');
        $order    = $saleId === '' ? null : $this->loadOrderBySaleId($saleId);

        if ($order === null) {
            // Not a sale this store charged (e.g. an Orders v2 capture, handled by CAPTURE.REFUNDED).
            return ['status' => 200, 'message' => 'Sale not linked to a local order'];
        }

        return $this->applyRefund($order, [
            'id'     => (string) ($resource['id'] ?? ''),
            'amount' => [
                'value'         => abs((float) ($resource['amount']['total'] ?? 0)),
                'currency_code' => (string) ($resource['amount']['currency'] ?? ''),
            ],
            'supplementary_data' => ['related_ids' => ['capture_id' => $saleId]],
        ], $params);
    }

    private function isSaleOnLedger(string $saleId): bool
    {
        $plugin = 'payment_paypal';
        $query  = $this->db->getQuery(true)
            ->select('COUNT(*)')
            ->from($this->db->quoteName('#__j2commerce_ordertransactions'))
            ->where($this->db->quoteName('gateway_txn_id') . ' = :sale')
            ->where($this->db->quoteName('plugin') . ' = :plugin')
            ->bind(':sale', $saleId)
            ->bind(':plugin', $plugin);

        return (int) $this->db->setQuery($query)->loadResult() > 0;
    }

    /** The order whose ledger charged this sale, else the one whose transaction id it is. */
    private function loadOrderBySaleId(string $saleId): ?\stdClass
    {
        $plugin = 'payment_paypal';
        $type   = 'DEBIT';
        $query  = $this->db->getQuery(true)
            ->select($this->db->quoteName('order_id'))
            ->from($this->db->quoteName('#__j2commerce_ordertransactions'))
            ->where($this->db->quoteName('gateway_txn_id') . ' = :sale')
            ->where($this->db->quoteName('plugin') . ' = :plugin')
            ->where($this->db->quoteName('type') . ' = :type')
            ->bind(':sale', $saleId)
            ->bind(':plugin', $plugin)
            ->bind(':type', $type)
            ->setLimit(1);
        $orderPk = (int) $this->db->setQuery($query)->loadResult();

        $query = $this->db->getQuery(true)
            ->select('*')
            ->from($this->db->quoteName('#__j2commerce_orders'))
            ->setLimit(1);

        if ($orderPk > 0) {
            $query->where($this->db->quoteName('j2commerce_order_id') . ' = :pk')
                ->bind(':pk', $orderPk, ParameterType::INTEGER);
        } else {
            $query->where($this->db->quoteName('transaction_id') . ' = :sale')
                ->where($this->db->quoteName('orderpayment_type') . ' = :plugin')
                ->bind(':sale', $saleId)
                ->bind(':plugin', $plugin);
        }

        return $this->db->setQuery($query)->loadObject() ?: null;
    }

    /**
     * @param array<string, mixed> $resource
     * @return array{status: int, message: string}
     */
    private function applyRefund(\stdClass $order, array $resource, Registry $params): array
    {
        $currency = $this->orderCurrency($order);

        if (!$this->matchesOrderCurrency($order, $resource, $currency)) {
            return ['status' => 409, 'message' => 'Currency mismatch'];
        }

        $refundAmount  = $this->roundToCurrency((float) ($resource['amount']['value'] ?? 0), $currency);
        $chargedAmount = CurrencyHelper::gatewayAmount($order);

        if ($refundAmount <= 0) {
            return ['status' => 400, 'message' => 'Refund amount missing'];
        }

        // order_refund is not written directly: it is a base-currency column that addReversal()
        // re-syncs from the ledger.
        $recorded = $this->recordReversal($order, $resource, $refundAmount);

        // A partial refund is not a refunded order: the status moves only when the whole
        // charge has come back, counting earlier partial refunds from the ledger.
        $orderPk         = (int) $order->j2commerce_order_id;
        $refundedTotal   = OrderTransactionHelper::hasLedger($orderPk)
            ? OrderTransactionHelper::getRefunded($orderPk) + ($recorded ? 0.0 : $refundAmount)
            : $refundAmount;
        $isFullyRefunded = $chargedAmount > 0
            && PayPalCurrencyHelper::covers($refundedTotal, $chargedAmount, $currency);
        $refundedStateId = $isFullyRefunded
            ? PayPalOrderStates::resolve($params, PayPalOrderStates::REFUNDED)
            : 0;

        if ($refundedStateId > 0 && (int) $order->order_state_id === $refundedStateId) {
            return ['status' => 200, 'message' => 'Order already in the requested state'];
        }

        $write = $this->updateOrderStatus(
            $order,
            $refundedStateId,
            Text::_('COM_J2COMMERCE_PAYPAL_PAYMENT_REFUNDED'),
            $refundedStateId > 0 ? 'REFUNDED' : ''
        );

        if ($write === 'failed') {
            return ['status' => 500, 'message' => 'Order update failed'];
        }

        if ($write === 'skipped') {
            return ['status' => 409, 'message' => 'Order already settled'];
        }

        return ['status' => 200, 'message' => $isFullyRefunded ? 'Capture refunded' : 'Partial refund, order status unchanged'];
    }

    /**
     * @param array<string, mixed> $event
     * @return array{status: int, message: string}
     */
    private function handleCaptureReversed(array $event, Registry $params): array
    {
        $resource = $event['resource'] ?? [];
        $customId = $resource['custom_id'] ?? '';

        if (!$customId) {
            return ['status' => 400, 'message' => 'Missing custom_id'];
        }

        $order = $this->loadOrderByLocalId($customId);
        if (!$order) {
            return ['status' => 404, 'message' => 'Order not found'];
        }

        // A refund or reversal revokes value already delivered, so it is discarded only on a
        // positive mismatch. An event carrying neither identifier is still acted on -- the
        // custom_id already resolved it, and dropping it would leave the order reading paid.
        if ($this->matchesBinding($order, $resource) === false) {
            return ['status' => 400, 'message' => 'PayPal order id not bound to local order'];
        }

        $currency = $this->orderCurrency($order);

        if (!$this->matchesOrderCurrency($order, $resource, $currency)) {
            return ['status' => 409, 'message' => 'Currency mismatch'];
        }

        $this->recordReversal(
            $order,
            $resource,
            $this->roundToCurrency((float) ($resource['amount']['value'] ?? 0), $currency)
        );

        $failedStateId = PayPalOrderStates::resolve($params, PayPalOrderStates::FAILED);

        // A redelivered or out-of-order event must not rewrite a status the order already
        // holds: OrderTable::store() moves stock and grants downloads on every transition.
        if (
            $failedStateId > 0
            && (int) $order->order_state_id === $failedStateId
            && strtoupper((string) ($order->transaction_status ?? '')) === 'REVERSED'
        ) {
            return ['status' => 200, 'message' => 'Order already in the requested state'];
        }

        $write = $this->updateOrderStatus(
            $order,
            $failedStateId,
            Text::_('COM_J2COMMERCE_PAYPAL_PAYMENT_REVERSED') . ' - FLAG FOR REVIEW',
            'REVERSED'
        );

        if ($write === 'failed') {
            return ['status' => 500, 'message' => 'Order update failed'];
        }

        if ($write === 'skipped') {
            return ['status' => 409, 'message' => 'Order already settled'];
        }

        return ['status' => 200, 'message' => 'Capture reversed'];
    }

    /**
     * @param array<string, mixed> $event
     * @return array{status: int, message: string}
     */
    private function handleDisputeCreated(array $event, Registry $params): array
    {
        $resource  = $event['resource'] ?? [];
        $disputeId = $resource['dispute_id'] ?? '';

        Factory::getApplication()->getLogger()->warning(
            "PayPal dispute created: $disputeId",
            ['category' => 'j2commerce.paypal']
        );

        return ['status' => 200, 'message' => 'Dispute logged'];
    }

    /**
     * @param array<string, mixed> $event
     * @return array{status: int, message: string}
     */
    private function handleDisputeResolved(array $event, Registry $params): array
    {
        $resource  = $event['resource'] ?? [];
        $disputeId = $resource['dispute_id'] ?? '';

        Factory::getApplication()->getLogger()->info(
            "PayPal dispute resolved: $disputeId",
            ['category' => 'j2commerce.paypal']
        );

        return ['status' => 200, 'message' => 'Dispute resolved logged'];
    }

    /**
     * Keyed on the resource's own id, so a replayed webhook — or the webhook that follows an
     * admin refund, which already wrote this id — dedupes. Orders captured before the ledger
     * existed have no parent row to reverse against and keep their pre-ledger behaviour. A parent
     * mismatch is logged, not thrown: a 500 would make PayPal retry an event that can never succeed
     * and hold back the status change the money movement calls for.
     *
     * @param array<string, mixed> $resource
     */
    private function recordReversal(\stdClass $order, array $resource, float $amount): bool
    {
        $orderPk   = (int) $order->j2commerce_order_id;
        $txnId     = (string) ($resource['id'] ?? '');
        $captureId = (string) ($resource['supplementary_data']['related_ids']['capture_id'] ?? '')
            ?: (string) ($order->transaction_id ?? '');

        if ($amount <= 0 || $txnId === '' || $captureId === '' || !OrderTransactionHelper::hasLedger($orderPk)) {
            return false;
        }

        try {
            OrderTransactionHelper::addReversal($orderPk, 'payment_paypal', $txnId, $captureId, $amount);

            return true;
        } catch (\InvalidArgumentException $e) {
            Factory::getApplication()->getLogger()->error(
                'PayPal reversal not recorded in the ledger: ' . $e->getMessage(),
                ['category' => 'j2commerce.paypal']
            );

            return false;
        }
    }

    /**
     * Has this order already reached a settled outcome? Resolved by type, never by a literal
     * id -- PayPalOrderStates is explicit that ids are install-dependent.
     */
    private function hasSettled(\stdClass $order, Registry $params): bool
    {
        $current   = (int) $order->order_state_id;
        $confirmed = PayPalOrderStates::resolve($params, PayPalOrderStates::CONFIRMED);
        $refunded  = PayPalOrderStates::resolve($params, PayPalOrderStates::REFUNDED);

        // A completed transaction counts even where no Complete status resolves and the order
        // status was left unchanged.
        return ($confirmed > 0 && $current === $confirmed)
            || ($refunded > 0 && $current === $refunded)
            || (float) ($order->order_refund ?? 0) > 0
            || PayPalOrderStates::isSettledOrSettling((string) ($order->transaction_status ?? ''));
    }

    /**
     * True only when every value the write intended is on the row: an order already in the target
     * status is not proof the write landed while its transaction status still differs.
     */
    private function rowShowsWrite(int $orderPk, int $stateId, string $transactionStatus, string $transactionId): bool
    {
        try {
            $query = $this->db->getQuery(true)
                ->select($this->db->quoteName(['order_state_id', 'transaction_status', 'transaction_id']))
                ->from($this->db->quoteName('#__j2commerce_orders'))
                ->where($this->db->quoteName('j2commerce_order_id') . ' = :pk')
                ->bind(':pk', $orderPk, ParameterType::INTEGER);
            $row = $this->db->setQuery($query)->loadObject();
        } catch (\Throwable) {
            return false;
        }

        // A status alone could already have been on the row, so the transaction status is required.
        return $row !== null
            && $transactionStatus !== ''
            && ($stateId <= 0 || (int) $row->order_state_id === $stateId)
            && (string) $row->transaction_status === $transactionStatus
            && ($transactionId === '' || (string) $row->transaction_id === $transactionId);
    }

    private function sendOrderEmails(string $orderId, bool $notifyAdmin): void
    {
        try {
            Factory::getApplication()->bootComponent('com_j2commerce')->getMVCFactory()
                ->createModel('Order', 'Administrator')
                ->sendOrderNotification($orderId, true, $notifyAdmin);
        } catch (\Throwable $e) {
            Factory::getApplication()->getLogger()->error(
                'PayPal webhook order email failed: ' . $e->getMessage(),
                ['category' => 'j2commerce.paypal', 'order_id' => $orderId]
            );
        }
    }

    /** PayPal is billed the plan's formatted price, so the expectation is rounded the same way. */
    private function roundToCurrency(float $amount, string $currency): float
    {
        return (float) PayPalCurrencyHelper::format($amount, $currency);
    }

    /**
     * Mirrors the fallback the plugin prices a plan with: currency_code is NOT NULL but may
     * be empty on a migrated row, and the plan would have been priced in USD in that case.
     */
    private function orderCurrency(object $order): string
    {
        return PayPalCurrencyHelper::orderCurrency($order);
    }

    /** Capture and renewal already check currency; a refund in another currency is not this order's money. */
    private function matchesOrderCurrency(\stdClass $order, array $resource, string $currency): bool
    {
        $eventCurrency = strtoupper(trim((string) ($resource['amount']['currency_code'] ?? '')));

        if ($eventCurrency === '' || $eventCurrency === $currency) {
            return true;
        }

        Factory::getApplication()->getLogger()->error(
            'PayPal webhook refund/reversal currency mismatch — manual review required',
            [
                'category' => 'j2commerce.paypal',
                'order_id' => $order->order_id,
                'received' => $eventCurrency,
                'expected' => $currency,
            ]
        );

        return false;
    }

    /** The order a subscription approval settled: it stores the PayPal subscription id as its transaction id. */
    private function loadOrderByPayPalSubscriptionId(string $paypalSubscriptionId): ?\stdClass
    {
        if ($paypalSubscriptionId === '') {
            return null;
        }

        $type  = 'payment_paypal';
        $query = $this->db->getQuery(true)
            ->select('*')
            ->from($this->db->quoteName('#__j2commerce_orders'))
            ->where($this->db->quoteName('transaction_id') . ' = :sub_id')
            ->where($this->db->quoteName('orderpayment_type') . ' = :type')
            ->bind(':sub_id', $paypalSubscriptionId)
            ->bind(':type', $type)
            ->setLimit(1);

        $order = $this->db->setQuery($query)->loadObject();

        if (!$order) {
            return null;
        }

        $bound = (string) (PayPalOrderStates::details((string) ($order->transaction_details ?? ''))['paypal_subscription_id'] ?? '');

        return $bound !== '' && hash_equals($bound, $paypalSubscriptionId) ? $order : null;
    }

    /**
     * The subscription carries neither the billed amount nor a currency, so the parent order
     * it was created from is authoritative for both.
     */
    private function loadSubscriptionParentOrder(\stdClass $subscription): ?\stdClass
    {
        $parentOrderId = (string) ($subscription->order_id ?? '');

        if ($parentOrderId === '') {
            return null;
        }

        $query = $this->db->getQuery(true);
        $query->select('*')
            ->from($this->db->quoteName('#__j2commerce_orders'))
            ->where($this->db->quoteName('order_id') . ' = :parent_order_id')
            ->bind(':parent_order_id', $parentOrderId)
            ->setLimit(1);

        $this->db->setQuery($query);

        return $this->db->loadObject();
    }

    /**
     * Binds a PayPal order to the local order it was created for, on PayPal's own record of it: the
     * event alone is not enough. Returns the bound id, or an empty string when it is not this order's.
     */
    private function adoptOpenVaultCharge(object $orderTable, string $paypalOrderId): string
    {
        $known = json_decode((string) ($orderTable->transaction_details ?? ''), true);

        $known = \is_array($known) ? $known : [];

        // The open attempt already has its PayPal order, or this one belongs to an earlier attempt
        // PayPal refused: a late notice for it answers no open charge.
        if (
            (string) ($known['paypal_order_id'] ?? '') !== ''
            || \in_array($paypalOrderId, (array) ($known['vault_refused'] ?? []), true)
        ) {
            return '';
        }

        try {
            $remote = $this->client->request('GET', '/v2/checkout/orders/' . rawurlencode($paypalOrderId));
        } catch (\Throwable) {
            return '';
        }

        $unit = $remote['body']['purchase_units'][0] ?? [];

        if (
            (int) $remote['status'] !== 200
            || (string) ($unit['custom_id'] ?? '') !== (string) $orderTable->j2commerce_order_id
            || (string) ($unit['invoice_id'] ?? '') !== $orderTable->invoice_prefix . $orderTable->order_id
        ) {
            return '';
        }

        // A PayPal order made before this attempt was opened belongs to an earlier one.
        $openedAt = (int) ($known['vault_opened_at'] ?? 0);
        $madeAt   = strtotime((string) ($remote['body']['create_time'] ?? ''));

        if ($openedAt > 0 && $madeAt !== false && $madeAt < $openedAt - 300) {
            return '';
        }

        $orderPk = (int) $orderTable->j2commerce_order_id;
        $current = (string) $orderTable->transaction_details;
        $details = json_decode($current, true);
        $details = \is_array($details) ? $details : [];

        $details['paypal_order_id'] = $paypalOrderId;
        $updated                    = json_encode($details);

        $this->db->setQuery(
            $this->db->getQuery(true)
                ->update($this->db->quoteName('#__j2commerce_orders'))
                ->set($this->db->quoteName('transaction_details') . ' = :details')
                ->where($this->db->quoteName('j2commerce_order_id') . ' = :pk')
                ->where($this->db->quoteName('transaction_details') . ' = :current')
                ->bind(':details', $updated)
                ->bind(':pk', $orderPk, ParameterType::INTEGER)
                ->bind(':current', $current)
        )->execute();

        if ($this->db->getAffectedRows() !== 1) {
            return '';
        }

        $orderTable->transaction_details = $updated;

        return $paypalOrderId;
    }

    /**
     * Resolves the order from the event's custom_id, which PayPalOrders sets to the local
     * primary key. It is neither the PayPal order id held in transaction_details nor the
     * generated order_id string, so it is matched against the key it actually holds.
     */
    private function loadOrderByLocalId(string $customId): ?\stdClass
    {
        if (!ctype_digit($customId)) {
            return null;
        }

        $orderPk = (int) $customId;

        $query = $this->db->getQuery(true);
        $query->select('*')
            ->from($this->db->quoteName('#__j2commerce_orders'))
            ->where($this->db->quoteName('j2commerce_order_id') . ' = :order_pk')
            ->bind(':order_pk', $orderPk, ParameterType::INTEGER)
            ->setLimit(1);

        $this->db->setQuery($query);
        return $this->db->loadObject();
    }

    /**
     * Does the event name the gateway identifiers this local order was bound to?
     *
     * Returns null when the event carries neither identifier. A capture resource always
     * carries the related order id, but a refund or reversal resource is a different shape,
     * so the callers decide what an absent identifier means rather than this method
     * assuming a mismatch and discarding an event that revokes delivered value.
     *
     * @param array<string, mixed> $resource
     */
    private function matchesBinding(\stdClass $order, array $resource): ?bool
    {
        $storedDetails = json_decode($order->transaction_details ?? '{}', true);
        $storedDetails = \is_array($storedDetails) ? $storedDetails : [];
        $relatedIds    = $resource['supplementary_data']['related_ids'] ?? [];

        $eventOrderId   = (string) ($relatedIds['order_id'] ?? '');
        $eventCaptureId = (string) ($relatedIds['capture_id'] ?? '');

        $boundPayPalId = (string) ($storedDetails['paypal_order_id'] ?? '');
        $boundCapture  = (string) ($order->transaction_id ?? '');

        if ($eventOrderId !== '' && $boundPayPalId !== '') {
            return hash_equals($boundPayPalId, $eventOrderId);
        }

        if ($eventCaptureId !== '' && $boundCapture !== '') {
            return hash_equals($boundCapture, $eventCaptureId);
        }

        return null;
    }

    /**
     * A non-empty $transactionStatus replaces the stored one, so a denied capture no longer reads as held.
     *
     * @return 'done'|'skipped'|'failed'
     */
    private function updateOrderStatus(
        \stdClass $order,
        int $newStateId,
        string $comment,
        string $transactionStatus = '',
        string $transactionId = '',
        bool $unlessSettled = false
    ): string {
        if ($newStateId <= 0 && $transactionStatus === '') {
            return 'done';
        }

        $orderTable = Factory::getApplication()
            ->bootComponent('com_j2commerce')
            ->getMVCFactory()
            ->createTable('Order', 'Administrator');

        // The row is locked from the settled check to the store, so a settlement claim that lands
        // meanwhile waits rather than being overwritten by a pending or denied status.
        $this->db->transactionStart();

        try {
            // The query builder has no MySQL row-lock clause, so the statement is written out; it
            // stays a query object so the order id remains a bound value.
            $orderPk = (int) $order->j2commerce_order_id;
            $lock    = $this->db->createQuery()
                ->setQuery(
                    'SELECT ' . $this->db->quoteName('transaction_status')
                    . ' FROM ' . $this->db->quoteName('#__j2commerce_orders')
                    . ' WHERE ' . $this->db->quoteName('j2commerce_order_id') . ' = :pk FOR UPDATE'
                )
                ->bind(':pk', $orderPk, ParameterType::INTEGER);
            $current = (string) $this->db->setQuery($lock)->loadResult();

            if ($unlessSettled && PayPalOrderStates::isSettledOrSettling($current)) {
                $this->db->transactionCommit();

                return 'skipped';
            }

            // An unloaded table is treated as new by store(), which would insert a placeholder
            // order rather than update this one.
            if (!$orderTable->load(['order_id' => $order->order_id])) {
                $this->db->transactionRollback();

                return 'failed';
            }

            if ($newStateId > 0) {
                $orderTable->order_state_id = $newStateId;
            }

            if ($transactionStatus !== '') {
                $orderTable->transaction_status = $transactionStatus;
            }

            if ($transactionId !== '') {
                $orderTable->transaction_id = $transactionId;
            }

            $stored = TableSaveHelper::store($orderTable, 'paypal.webhook.order_status');
        } catch (\Throwable $e) {
            $stored = false;

            // A logger failure must not leave the transaction open.
            try {
                Factory::getApplication()->getLogger()->error(
                    'PayPal webhook status write failed: ' . $e->getMessage(),
                    ['category' => 'j2commerce.paypal', 'order_id' => $order->order_id]
                );
            } catch (\Throwable) {
            }
        }

        // A store that throws or reports failure after its status listeners ran has already moved
        // stock or sent mail: keep a write that landed, so PayPal's redelivery does not repeat them.
        $orderPk = (int) $order->j2commerce_order_id;

        if (!$stored && !$this->rowShowsWrite($orderPk, $newStateId, $transactionStatus, $transactionId)) {
            $this->db->transactionRollback();

            return 'failed';
        }

        $this->db->transactionCommit();

        try {
            OrderHistoryHelper::add(
                orderId: (string) $order->order_id,
                comment: $comment,
                orderStateId: (int) $orderTable->order_state_id,
            );
        } catch (\Throwable $e) {
            try {
                Factory::getApplication()->getLogger()->error(
                    'PayPal webhook history write failed: ' . $e->getMessage(),
                    ['category' => 'j2commerce.paypal', 'order_id' => $order->order_id]
                );
            } catch (\Throwable) {
            }
        }

        return 'done';
    }

    /**
     * Money captured on an order that is closed without being paid (cancelled or refunded before
     * PayPal completed it) needs a person to refund or reinstate it. An order staff marked paid by
     * hand is not closed, and one that was paid and then refunded has had its money returned, so
     * neither raises anything.
     */
    private function noteCaptureOnClosedOrder(object $orderTable, string $captureId): void
    {
        // A reversal (chargeback) records a ledger refund too, but it still needs a person.
        $reversed = strtoupper((string) ($orderTable->transaction_status ?? '')) === 'REVERSED';

        if (
            !$reversed
            && (
                OrderStatusHelper::isFinalized(OrderStatusHelper::getType((int) $orderTable->order_state_id))
                || (float) ($orderTable->order_refund ?? 0) > 0
                || strtoupper((string) ($orderTable->transaction_status ?? '')) === 'REFUNDED'
            )
        ) {
            return;
        }

        // The history note below is what staff act on, so a logger failure must not skip it.
        try {
            Factory::getApplication()->getLogger()->error(
                'PayPal captured a payment for an order that is no longer awaiting payment',
                ['category' => 'j2commerce.paypal', 'order_id' => $orderTable->order_id, 'capture' => $captureId]
            );
        } catch (\Throwable) {
        }

        PayPalOrderStates::addHistoryOnce(
            $this->db,
            $orderTable,
            Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_CAPTURE_ON_CLOSED_ORDER', $captureId)
        );
    }
}
