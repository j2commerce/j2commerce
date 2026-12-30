<?php

/**
 * @package     J2Commerce
 * @subpackage  Plugin.J2Commerce.PaymentPaypal
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\J2Commerce\PaymentPaypal\Extension;

use J2Commerce\Component\J2commerce\Administrator\Helper\CartHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ConfigHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\CurrencyHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2htmlHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderHistoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderTransactionHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ProductTypeHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\RedemptionHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\TableSaveHelper;
use J2Commerce\Component\J2commerce\Administrator\Library\Plugins\Base;
use J2Commerce\Component\J2commerce\Administrator\Library\Plugins\Payment;
use J2Commerce\Component\J2commerce\Administrator\Library\Plugins\PluginLayoutTrait;
use J2Commerce\Component\J2commerce\Site\Helper\CheckoutContextHelper;
use J2Commerce\Plugin\J2Commerce\AppSubscriptionproduct\Helper\SubscriptionRenewalHelper;
use J2Commerce\Plugin\J2Commerce\PaymentPaypal\Helper\PayPalCurrencyHelper;
use J2Commerce\Plugin\J2Commerce\PaymentPaypal\Service\PayPalClient;
use J2Commerce\Plugin\J2Commerce\PaymentPaypal\Service\PayPalNvpClient;
use J2Commerce\Plugin\J2Commerce\PaymentPaypal\Service\PayPalOrders;
use J2Commerce\Plugin\J2Commerce\PaymentPaypal\Service\PayPalOrderStates;
use J2Commerce\Plugin\J2Commerce\PaymentPaypal\Service\PayPalRefunds;
use J2Commerce\Plugin\J2Commerce\PaymentPaypal\Service\PayPalSubscriptions;
use J2Commerce\Plugin\J2Commerce\PaymentPaypal\Service\PayPalWebhooks;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\Event;
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * PayPal Payment Plugin for J2Commerce - REST API v2 with Smart Payment Buttons
 *
 * Provides PayPal Smart Payment Buttons integration with REST API v2, webhooks, and refund support
 */
final class PaymentPaypal extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;
    use PluginLayoutTrait;

    protected $autoloadLanguage = true;

    protected $_name = 'payment_paypal';

    protected $_type = 'j2commerce';

    private Language $language;

    private Payment $payment;

    private Base $base;

    private ?PayPalClient $paypalClient = null;

    private ?PayPalOrders $paypalOrders = null;

    private ?PayPalWebhooks $paypalWebhooks = null;

    private ?PayPalRefunds $paypalRefunds = null;

    private ?PayPalSubscriptions $paypalSubscriptions = null;

    private ?PayPalNvpClient $paypalNvp = null;

    private static bool $loggerAdded = false;

    private const LOG_CATEGORY = 'j2commerce.paypal';

    /**
     * Recorded even with the plugin's debug off. WARNING is in the set for the notice that a
     * sandbox-configured site is transacting against the live account, and for the gateway
     * degradation notices in PayPalClient -- signals a merchant needs whether or not they
     * are debugging. Deliberately one priority wider than the component's own policy, which
     * records ERROR and above -- a gateway a merchant cannot reach is worth a line either way.
     */
    private const ALWAYS_LOGGED = Log::WARNING | Log::ERROR | Log::CRITICAL | Log::ALERT | Log::EMERGENCY;

    /** PayPal event bodies are a few kilobytes; this leaves ample room. */
    private const MAX_WEBHOOK_BODY = 262144;

    /** Marks a renewal sent on a legacy agreement, so a checkout charge on the same order waits for it. */
    private const LEGACY_ROUTE = '__agreement__';

    /** How long a payment may take to show in PayPal's transaction search; an empty lookup is no proof before that. */
    private const LOOKUP_WAIT = 10800;

    /** PayPal's verdicts on the payment itself. Only these end a charge whose first answer was lost. */
    private const TERMINAL_REFUSALS = [
        'INSTRUMENT_DECLINED',
        'PAYMENT_SOURCE_DECLINED_BY_PROCESSOR',
        'TRANSACTION_REFUSED',
        'PAYER_ACTION_REQUIRED',
        'AGREEMENT_ALREADY_CANCELLED',
    ];

    public function __construct(
        DispatcherInterface $dispatcher,
        array $config,
        Language $language,
        DatabaseInterface $db
    ) {
        parent::__construct($dispatcher, $config);

        $this->language = $language;
        $this->setDatabase($db);

        $this->language->load('com_j2commerce', JPATH_ADMINISTRATOR);
        $this->payment           = new Payment($dispatcher, $config);
        $this->payment->_element = $this->_name;
        $this->base              = new Base($dispatcher, $config);

        $this->registerLogger();
    }

    /**
     * Registered up front, not lazily from log(): the PSR-3 call sites in this plugin and in
     * PayPalWebhooks emit straight to the category, so a registration that only happened as a
     * side effect of an earlier log() call left them with nowhere to go.
     */
    private function registerLogger(): void
    {
        if (self::$loggerAdded) {
            return;
        }

        self::$loggerAdded = true;

        // The plugin keeps its own file rather than folding into com_j2commerce.log.php:
        // Log::add() fans out to every logger whose category and priority match, so a
        // Log::ALL registration on com_j2commerce would pull all component call sites into
        // this file and override the priority policy the system plugin sets deliberately.
        Log::addLogger(
            ['text_file' => 'payment_paypal.php'],
            $this->isDebug() ? Log::ALL : self::ALWAYS_LOGGED,
            [self::LOG_CATEGORY]
        );
    }

    private function isDebug(): bool
    {
        // CMSPlugin assigns params only when the config carries them, and this now runs from
        // the constructor -- a null-safe read keeps a payment plugin from fataling site-wide.
        return (int) ($this->params?->get('debug', 0) ?? 0) === 1;
    }

    private function log(string $message, int $priority = Log::DEBUG): void
    {
        // Gated on emission as well as on registration: Log::add() fans out to every logger
        // whose category and priority match, and core registers a catch-all of its own when
        // the site has "Log Almost Everything" on. The registered mask governs this plugin's
        // file only, so without this guard a debug-off install would write these lines into
        // that catch-all, which is not what the debug parameter promises.
        if (!$this->isDebug() && !($priority & self::ALWAYS_LOGGED)) {
            return;
        }

        // A request value reaches some of these messages, and the text-file logger writes the
        // message into a tab-delimited line verbatim -- a newline would forge a second entry.
        Log::add(str_replace(["\r", "\n"], ' ', $message), $priority, self::LOG_CATEGORY);
    }

    /**
     * Writes the confirmed status only when one resolved. 0 means the store has no status
     * classified 'complete' and no core row named J2COMMERCE_CONFIRMED, and writing it would
     * leave a paid order in a status that does not exist. WARNING is in ALWAYS_LOGGED, so the
     * line survives a debug-off install -- a merchant has to be able to find this.
     */
    private function applyConfirmedState(object $orderTable, int $stateId): void
    {
        if ($stateId > 0) {
            $orderTable->order_state_id = $stateId;

            return;
        }

        $this->log(
            'Capture completed for order ' . $orderTable->order_id . ' but no order status'
            . ' resolved, so the status is left unchanged. Classify a status as Complete, or'
            . ' restore the core Confirmed status.',
            Log::WARNING
        );
    }

    /**
     * Records a payment PayPal has not settled without moving the order status, which stays
     * awaiting payment until the settlement webhook arrives.
     *
     * @param array<string, mixed> $details
     * @return array{success: bool, pending?: bool, error?: string, redirect?: string}
     */
    private function recordUnsettledPayment(
        object $orderTable,
        string $transactionId,
        string $status,
        array $details,
        string $idKey
    ): array {
        // Only a status naming a refusal is a decline. Any other status that came with a transaction
        // id, an unfamiliar or empty one included, may have moved money and is held for review.
        $pending = $transactionId !== ''
            && !\in_array(strtoupper($status), ['DENIED', 'DECLINED', 'FAILED', 'EXPIRED', 'VOIDED'], true);
        $message = $pending
            ? Text::_('COM_J2COMMERCE_PAYPAL_PAYMENT_PENDING')
            : Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED');
        $failed  = [
            'success' => false,
            'pending' => false,
            'error'   => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'),
        ];

        $this->log('Payment for order ' . $orderTable->order_id . ' not settled - status: ' . $status, Log::WARNING);

        $orderPk  = (int) $orderTable->j2commerce_order_id;
        $awaiting = PayPalOrderStates::awaitingStateIds($this->params);

        if ($awaiting === [] || !$orderTable->load($orderPk)) {
            $this->log('No awaiting-payment status resolves; order ' . $orderPk . ' cannot be held', Log::ERROR);

            return $failed;
        }

        // The same capture read again (a redelivery, the buyer and the webhook both) records nothing new.
        $repeat = (string) ($orderTable->transaction_id ?? '') === $transactionId
            && strtoupper((string) ($orderTable->transaction_status ?? '')) === strtoupper($pending ? 'PENDING' : $status);

        // Only the transaction columns, and only while the order still awaits payment: a capture
        // webhook that settled it since the load must not have that settlement written back.
        $db         = $this->getDatabase();
        $storedId   = $transactionId;
        $stored     = $pending ? 'PENDING' : $status;
        $newDetails = json_encode(array_merge(
            PayPalOrderStates::details((string) ($orderTable->transaction_details ?? '')),
            $details
        ));
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_orders'))
            ->set($db->quoteName('transaction_id') . ' = :tid')
            ->set($db->quoteName('transaction_status') . ' = :tstatus')
            ->set($db->quoteName('transaction_details') . ' = :tdetails')
            ->where($db->quoteName('j2commerce_order_id') . ' = :pk')
            ->whereIn($db->quoteName('order_state_id'), $awaiting)
            ->bind(':tid', $storedId)
            ->bind(':tstatus', $stored)
            ->bind(':tdetails', $newDetails)
            ->bind(':pk', $orderPk, ParameterType::INTEGER);
        PayPalOrderStates::whereClaimable($db, $query);
        $db->setQuery($query)->execute();

        if (!$orderTable->load($orderPk)) {
            return $failed;
        }

        $ownDetails = json_decode((string) ($orderTable->transaction_details ?? '{}'), true) ?: [];
        $recorded   = (string) ($ownDetails[$idKey] ?? '') === $transactionId
            && strtoupper((string) $orderTable->transaction_status) === strtoupper($stored);

        if (!$recorded) {
            return $this->settledElsewhere($orderTable, $idKey, $pending);
        }

        // The hold is recorded: a failed history write must not turn it into a reported failure.
        try {
            if (!$repeat) {
                OrderHistoryHelper::add(
                    orderId: (string) $orderTable->order_id,
                    comment: $message,
                    orderStateId: (int) $orderTable->order_state_id
                );
            }
        } catch (\Throwable $e) {
            $this->log('Unsettled payment history write failed - ' . $e->getMessage(), Log::ERROR);
        }

        return ['success' => false, 'pending' => $pending, 'error' => $message];
    }

    /**
     * Another request settled this order while this one ran, and as the settlement owner it ran
     * AfterPayment and the emails. A REST checkout still sends the buyer to the thank-you page,
     * without a second set of emails. An NVP return runs inside confirmPayment(), which would
     * dispatch AfterPayment again on a success, so it reports the request as invalid instead.
     *
     * A declined attempt on an order an earlier payment settled is still reported as declined.
     *
     * @return array{success: bool, pending?: bool, error?: string, redirect?: string, send_emails?: bool}
     */
    private function settledElsewhere(object $orderTable, string $idKey, bool $paid): array
    {
        if (
            $paid
            && \in_array($idKey, ['capture_id', 'paypal_subscription_id'], true)
            && PayPalOrderStates::isSettledOrSettling((string) ($orderTable->transaction_status ?? ''))
        ) {
            // Until the owner has stored the order, the buyer is told the payment is being
            // verified: an owner that fails hands the claim back and PayPal settles it later.
            if (!PayPalOrderStates::isSettlementStored($orderTable, $this->params)) {
                return [
                    'success' => false,
                    'pending' => true,
                    'error'   => Text::_('COM_J2COMMERCE_PAYPAL_PAYMENT_PENDING'),
                ];
            }

            // An owner that stored the order and died before AfterPayment is finished here once it is stale.
            PayPalOrderStates::recoverFollowUps($this->getDatabase(), $orderTable, $this->params);

            return [
                'success'                  => true,
                'redirect'                 => $this->payment->getReturnUrl(),
                'send_emails'              => false,
                'after_payment_dispatched' => true,
            ];
        }

        return [
            'success' => false,
            'pending' => false,
            'error'   => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST'),
        ];
    }

    /** The money has moved and the order is stored; a failing listener must not report the payment as failed. */
    private function dispatchAfterPayment(object $orderTable): void
    {
        try {
            J2CommerceHelper::plugin()->eventWithArray('AfterPayment', [$orderTable]);
        } catch (\Throwable $e) {
            $this->log(
                'AfterPayment listener failed for order ' . $orderTable->order_id . ': ' . $e->getMessage(),
                Log::ERROR
            );
        }
    }

    /**
     * Records a new PayPal reference on the order by writing transaction_details alone, and only
     * while the order still awaits payment (any status for the agreement mark) and nothing settles
     * it. The row was loaded before a PayPal round-trip; storing all of it could put a payment
     * settled meanwhile back to awaiting.
     *
     * @param array<string, mixed> $keys
     */
    private function bindPayPalReference(object $orderTable, array $keys, string $forVault = '', ?int $ifAttempt = null): bool
    {
        $awaiting = PayPalOrderStates::awaitingStateIds($this->params);
        // The agreement mark only guards the charge against a second request, so it is written
        // whatever status the renewal order holds.
        $anyState = $forVault === self::LEGACY_ROUTE;

        if ($awaiting === [] && !$anyState) {
            return false;
        }

        $db      = $this->getDatabase();
        $orderPk = (int) $orderTable->j2commerce_order_id;

        // Merged into the details as they are now, and written only if nobody changed them since:
        // a held payment recorded during the PayPal call keeps its capture reference.
        $current = (string) $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('transaction_details'))
                ->from($db->quoteName('#__j2commerce_orders'))
                ->where($db->quoteName('j2commerce_order_id') . ' = :pk')
                ->bind(':pk', $orderPk, ParameterType::INTEGER)
        )->loadResult();
        $held    = PayPalOrderStates::details($current);

        // A charge another request sent on a different saved method has no answer yet: this one must
        // not start. The write below only lands on the details read here, so the two cannot both pass.
        if (
            $forVault !== ''
            && (string) ($held['vault_charge_open'] ?? '') === (string) $orderTable->order_id
            && !\in_array((string) ($held['paypal_vault_id'] ?? ''), ['', $forVault], true)
        ) {
            return false;
        }

        // A renewal sent on a legacy agreement has no answer yet.
        if ($forVault !== '' && $forVault !== self::LEGACY_ROUTE && (string) ($held['legacy_charge_open'] ?? '') === (string) $orderTable->order_id) {
            return false;
        }

        // A write that ends an attempt lands only on the attempt it answers: another request may have
        // closed that one and opened the next since this request was sent.
        if (
            $ifAttempt !== null
            && ((string) ($held['vault_charge_open'] ?? '') !== (string) $orderTable->order_id || (int) ($held['vault_attempt'] ?? 0) !== $ifAttempt)
        ) {
            return false;
        }

        // PayPal orders the store has seen refused: a late notice for one must not be taken for the next attempt.
        if (isset($keys['vault_refused'])) {
            $keys['vault_refused'] = \array_slice(array_values(array_unique(array_filter(array_merge(
                (array) ($held['vault_refused'] ?? []),
                (array) $keys['vault_refused']
            )))), -5);
        }

        $details = json_encode(array_merge(
            $held,
            $keys,
            ['created_at' => date('Y-m-d H:i:s')]
        ));
        $pending    = 'PENDING';
        $empty      = $db->quote('');
        $detailsCol = 'COALESCE(' . $db->quoteName('transaction_details') . ', ' . $empty . ')';
        $statusCol  = 'UPPER(COALESCE(' . $db->quoteName('transaction_status') . ', ' . $empty . '))';
        $idCol      = 'COALESCE(' . $db->quoteName('transaction_id') . ', ' . $empty . ')';
        $query      = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_orders'))
            ->set($db->quoteName('transaction_details') . ' = :details')
            ->where($db->quoteName('j2commerce_order_id') . ' = :pk')
            ->where($detailsCol . ' = :current')
            ->where('NOT (' . $statusCol . ' = :pending AND ' . $idCol . ' <> ' . $empty . ')')
            ->bind(':details', $details)
            ->bind(':pk', $orderPk, ParameterType::INTEGER)
            ->bind(':current', $current)
            ->bind(':pending', $pending);

        if (!$anyState) {
            $query->whereIn($db->quoteName('order_state_id'), $awaiting);
        }

        PayPalOrderStates::whereClaimable($db, $query);
        $db->setQuery($query)->execute();

        return $db->getAffectedRows() === 1;
    }

    /** A payment PayPal is still holding must not be started again: a second one would charge twice. */
    private function hasPendingPayment(object $orderTable): bool
    {
        return strtoupper((string) ($orderTable->transaction_status ?? '')) === 'PENDING'
            && (string) ($orderTable->transaction_id ?? '') !== '';
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'onJ2CommerceAcceptSubscriptionPayment'          => 'onAcceptSubscriptionPayment',
            'onJ2CommerceAcceptSubscriptionPaymentWithTrial' => 'onAcceptSubscriptionPayment',
            'onJ2CommerceCalculateFees'                      => 'onCalculateFees',
            'onJ2CommerceGetPaymentOptions'                  => 'onGetPaymentOptions',
            'onJ2CommerceGetPaymentPlugins'                  => 'onGetPaymentPlugins',
            'onJ2CommercePrePayment'                         => 'onPrePayment',
            'onJ2CommercePostPayment'                        => 'onPostPayment',
            'onJ2CommerceAfterPayment'                       => ['onAfterPayment', -100],
            'onJ2CommerceRefundPayment'                      => 'onRefundPayment',
            'onJ2CommerceAfterSubscriptionCanceled'          => 'onAfterSubscriptionCanceled',
            'onJ2CommerceCheckSelfBilledRenewal'             => 'onCheckSelfBilledRenewal',
            'onJ2CommerceBeforeSubscriptionPaused'           => 'onBeforeSubscriptionPaused',
            'onJ2CommerceBeforeSubscriptionResumed'          => 'onBeforeSubscriptionResumed',
            'onJ2CommerceProcessRenewalPayment'              => 'onProcessRenewalPayment',
            'onJ2CommercePaymentCreateOrder'                 => 'onPaymentCreateOrder',
            'onJ2CommercePaymentCaptureOrder'                => 'onPaymentCaptureOrder',
            'onJ2CommerceCheckoutStart'                      => 'onCheckoutStart',
            'onJ2CommerceGetQuickIcons'                      => 'onGetQuickIcons',
            'onJ2CommerceGetDashboardMessages'               => 'onGetDashboardMessages',
            'onAjaxPayment_paypal'                           => 'onAjaxHandler',
        ];
    }

    public function onAcceptSubscriptionPayment(Event $event): void
    {
        if (!($event instanceof EventInterface)) {
            return;
        }

        $args    = $event->getArguments();
        $element = $args[0] ?? null;

        if ($element !== $this->_name) {
            return;
        }

        // Still listed in the administrator, so saving the app's settings does not drop PayPal.
        $event->setArgument('result', !(Factory::getApplication()->isClient('site') && $this->vaultRefused()));
    }

    /**
     * Remembered for a day when PayPal refuses to save a payment method for this account: PayPal then
     * stops answering as a subscription method on the storefront, and the dashboard says so. A working
     * request or the settings check clears it.
     */
    private function vaultRefused(?bool $set = null): bool
    {
        try {
            $db       = $this->getDatabase();
            $sandbox  = (int) $this->params->get('sandbox', 0) === 1;
            $account  = ($sandbox ? 'sandbox|' : 'live|') . $this->params->get($sandbox ? 'sandbox_client_id' : 'client_id', '');
            $metakey  = 'vault_refused.' . substr(hash('sha256', $account), 0, 32);
            $resource = 'plugin';
            $ownerId  = 0;
            $where    = fn ($query) => $query
                ->where($db->quoteName('owner_id') . ' = :owner')
                ->where($db->quoteName('owner_resource') . ' = :res')
                ->where($db->quoteName('namespace') . ' = :ns')
                ->where($db->quoteName('metakey') . ' = :metakey')
                ->bind(':owner', $ownerId, ParameterType::INTEGER)
                ->bind(':res', $resource)
                ->bind(':ns', $this->_name)
                ->bind(':metakey', $metakey);

            if ($set === null) {
                $since = (int) $db->setQuery(
                    $where($db->getQuery(true)->select($db->quoteName('metavalue'))->from($db->quoteName('#__j2commerce_metafields')))
                )->loadResult();

                return $since > time() - 86400;
            }

            $db->setQuery($where($db->getQuery(true)->delete($db->quoteName('#__j2commerce_metafields'))))->execute();

            if ($set) {
                $since = (string) time();
                $now   = date('Y-m-d H:i:s');
                $type  = 'string';
                $empty = '';

                $db->setQuery(
                    $db->getQuery(true)
                        ->insert($db->quoteName('#__j2commerce_metafields'))
                        ->columns($db->quoteName(['metakey', 'namespace', 'scope', 'metavalue', 'valuetype', 'description', 'owner_id', 'owner_resource', 'created_at', 'updated_at']))
                        ->values(':metakey, :ns, :scope, :val, :vtype, :desc, :owner, :res, :now1, :now2')
                        ->bind(':metakey', $metakey)
                        ->bind(':ns', $this->_name)
                        ->bind(':scope', $empty)
                        ->bind(':val', $since)
                        ->bind(':vtype', $type)
                        ->bind(':desc', $empty)
                        ->bind(':owner', $ownerId, ParameterType::INTEGER)
                        ->bind(':res', $resource)
                        ->bind(':now1', $now)
                        ->bind(':now2', $now)
                )->execute();
            }

            return $set;
        } catch (\Throwable $e) {
            $this->log('vaultRefused: ' . $e->getMessage(), Log::ERROR);

            return false;
        }
    }

    public function onCalculateFees(Event $event): void
    {
        if (!($event instanceof EventInterface)) {
            return;
        }

        $args    = $event->getArguments();
        $element = $args[0] ?? null;
        $order   = $args[1] ?? null;

        if ($element !== $this->_name || $order === null) {
            return;
        }

        $paymentMethod = '';

        if (method_exists($order, 'get_payment_method')) {
            $paymentMethod = $order->get_payment_method();
        } elseif (isset($order->orderpayment_type)) {
            $paymentMethod = $order->orderpayment_type;
        }

        if ($paymentMethod !== $this->_name) {
            return;
        }

        // Inclusive prices already carry the shipping tax inside order_shipping.
        $isIncludingTax   = (int) J2CommerceHelper::config()->get('config_including_tax', 0);
        $total            = $order->order_subtotal + $order->order_shipping + ($isIncludingTax ? 0.0 : $order->order_shipping_tax);
        $surcharge        = 0.0;
        $surchargePercent = (float) $this->params->get('surcharge_percent', 0);
        $surchargeFixed   = (float) $this->params->get('surcharge_fixed', 0);

        if ($surchargePercent > 0 || $surchargeFixed > 0) {
            if ($surchargePercent > 0) {
                $surcharge += ($total * $surchargePercent) / 100;
            }

            if ($surchargeFixed > 0) {
                $surcharge += $surchargeFixed;
            }

            $name       = $this->params->get('surcharge_name', Text::_('COM_J2COMMERCE_CART_SURCHARGE'));
            $taxClassId = $this->params->get('surcharge_tax_class_id', '');
            $taxable    = !empty($taxClassId) && (int) $taxClassId > 0;

            if ($surcharge > 0) {
                $order->add_fee($name, round($surcharge, 2), $taxable, $taxClassId);
            }
        }
    }

    public function onGetPaymentOptions(Event $event): void
    {
        if (!($event instanceof EventInterface)) {
            return;
        }

        $args    = $event->getArguments();
        $element = $args[0] ?? null;
        $order   = $args[1] ?? null;

        if ($element !== $this->_name || $order === null) {
            return;
        }

        $found = true;

        $geozoneId = (int) $this->params->get('geozone_id', 0);

        if ($geozoneId > 0) {
            $order->setAddress();
            $address = $order->getBillingAddress();
            $found   = $this->checkGeozone($geozoneId, $address);
        }

        if ($found) {
            $found = $this->checkSubtotalLimits($order->order_subtotal);
        }

        $event->setArgument('result', $found);
    }

    public function onGetPaymentPlugins(Event $event): void
    {
        $result   = $event->getArgument('result', []);
        $result[] = [
            'element' => $this->_name,
            'name'    => J2htmlHelper::translateKey($this->params->get('display_name', 'PLG_J2COMMERCE_PAYMENT_PAYPAL')),
            'image'   => $this->params->get('display_image', ''),
        ];
        $event->setArgument('result', $result);
    }

    public function onCheckoutStart(Event $event): void
    {
        // PayPal wallet popup requires opener access across origins.
        Factory::getApplication()->setHeader('Cross-Origin-Opener-Policy', 'same-origin-allow-popups', true);

        // Register PayPal checkout JS during initial checkout page load.
        // This event fires in the checkout View::display(), before the page renders.
        // The JS uses MutationObserver to detect when the PayPal button container
        // appears in the DOM (via AJAX innerHTML) and dynamically loads the PayPal SDK.
        $jsKeys = [
            'BUTTON_LOAD_FAILED',
            'CANCELLED',
            'CONTACT_SUPPORT',
            'DECLINED',
            'ERROR',
            'REDIRECT_MISSING',
            'TRY_AGAIN',
        ];

        foreach ($jsKeys as $key) {
            Text::script('PLG_J2COMMERCE_PAYMENT_PAYPAL_JS_' . $key);
        }

        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->registerAndUseScript(
            'plg_j2commerce_payment_paypal.checkout',
            'media/plg_j2commerce_payment_paypal/js/paypal-checkout.js',
            [],
            ['defer' => true]
        );
    }

    public function onPrePayment(Event $event): void
    {
        $args    = $event->getArguments();
        $element = $args[0] ?? '';
        $data    = $args[1] ?? [];

        if ($element !== $this->_name) {
            return;
        }

        $result   = $event->getArgument('result', []);
        $result[] = $this->_prePayment($data);
        $event->setArgument('result', $result);
    }

    public function onPostPayment(Event $event): void
    {
        $args    = $event->getArguments();
        $element = $args[0] ?? '';
        $data    = $args[1] ?? [];

        if ($element !== $this->_name) {
            return;
        }

        $result   = $event->getArgument('result', []);
        $result[] = $this->_postPayment((object) $data);
        $event->setArgument('result', $result);
    }

    /**
     * @return array{status: int, message: string}
     */
    private function handleWebhook(): array
    {
        // PayPal sends all five signature headers with every delivery, and verification needs them.
        foreach (['TRANSMISSION_ID', 'TRANSMISSION_SIG', 'TRANSMISSION_TIME', 'AUTH_ALGO', 'CERT_URL'] as $header) {
            if (trim((string) Factory::getApplication()->getInput()->server->getString('HTTP_PAYPAL_' . $header, '')) === '') {
                return ['status' => 400, 'message' => 'Missing signature headers'];
            }
        }

        $rawBody = file_get_contents('php://input', false, null, 0, self::MAX_WEBHOOK_BODY + 1);

        if ($rawBody === false || $rawBody === '') {
            return ['status' => 400, 'message' => 'No body'];
        }

        if (\strlen($rawBody) > self::MAX_WEBHOOK_BODY) {
            return ['status' => 413, 'message' => 'Body too large'];
        }

        $payload = json_decode($rawBody, true);

        if (!\is_array($payload) || !\is_string($payload['event_type'] ?? null) || $payload['event_type'] === '') {
            return ['status' => 400, 'message' => 'Invalid event payload'];
        }

        $webhookId = (bool) $this->params->get('sandbox', 0)
            ? $this->params->get('sandbox_webhook_id', '')
            : $this->params->get('webhook_id', '');

        if (empty($webhookId)) {
            return ['status' => 400, 'message' => 'Webhook ID not configured'];
        }

        try {
            $webhooks = $this->getPayPalWebhooks();

            if (!$webhooks->verifySignature($rawBody)) {
                return ['status' => 401, 'message' => 'Invalid signature'];
            }

            return $webhooks->handleEvent($rawBody, $this->params);
        } catch (\Throwable $e) {
            Factory::getApplication()->getLogger()->error(
                'PayPal webhook error: ' . $e->getMessage(),
                ['category' => 'j2commerce.paypal']
            );

            return ['status' => 500, 'message' => 'Internal error'];
        }
    }

    public function onRefundPayment(Event $event): void
    {
        $args      = $event->getArguments();
        $element   = $args[0] ?? '';
        $orderId   = $args[1] ?? 0;
        $rawAmount = $args[2] ?? null;

        if ($element !== $this->_name) {
            return;
        }

        try {
            $orderTable = Factory::getApplication()
                ->bootComponent('com_j2commerce')
                ->getMVCFactory()
                ->createTable('Order', 'Administrator');

            if (!$orderTable->load(['order_id' => $orderId])) {
                $event->setArgument('result', ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_ORDER_NOT_FOUND')]);
                return;
            }

            $currency = $this->getCurrency($orderTable);
            $amount   = $rawAmount !== null
                ? CurrencyHelper::convertForOrder((float) $rawAmount, $orderTable)
                : null;

            // Read before the call: a refund webhook landing during it must not look like a replay.
            $orderPk        = (int) $orderTable->j2commerce_order_id;
            $hasLedger      = OrderTransactionHelper::hasLedger($orderPk);
            $refundedBefore = $hasLedger ? OrderTransactionHelper::getRefunded($orderPk) : 0.0;

            // The ledger names the refundable payment. transaction_id is not always one: a subscription
            // order stores the PayPal subscription id (I-...), whose sale is what can be refunded.
            $captureId = (string) $orderTable->transaction_id;

            if ($hasLedger) {
                $legs = OrderTransactionHelper::allocateRefund($orderPk, $amount ?? OrderTransactionHelper::getRefundable($orderPk));

                if (\count($legs) > 1) {
                    $event->setArgument('result', ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_REFUND_SPANS_PAYMENTS')]);
                    return;
                }

                $captureId = (string) ($legs[0]['gateway_txn_id'] ?? $captureId);
            }

            if ($captureId === '') {
                $event->setArgument('result', ['success' => false, 'error' => 'No capture ID found']);
                return;
            }

            $refunds = $this->getPayPalRefunds();
            $result  = $refunds->refundCapture($captureId, $amount, $currency);

            $refundStatus = strtoupper((string) ($result['body']['status'] ?? ''));

            $replied = $result['status'] >= 200 && $result['status'] < 300;

            if ($replied && \in_array($refundStatus, ['FAILED', 'CANCELLED'], true)) {
                $this->log('Refund for order ' . $orderId . ' returned status ' . $refundStatus, Log::ERROR);
                $event->setArgument('result', [
                    'success' => false,
                    'error'   => Text::_('COM_J2COMMERCE_ERR_REFUND_FAILED'),
                ]);

                return;
            }

            if ($replied) {
                $refundId        = $result['body']['id'] ?? '';
                $refundedStateId = PayPalOrderStates::resolve($this->params, PayPalOrderStates::REFUNDED);
                $replyCurrency   = strtoupper((string) ($result['body']['amount']['currency_code'] ?? $currency));
                $replyAmount     = $replyCurrency === $currency
                    ? (float) ($result['body']['amount']['value'] ?? 0)
                    : 0.0;
                $refundedAmount  = match (true) {
                    $replyAmount > 0 => (float) PayPalCurrencyHelper::format($replyAmount, $currency),
                    $amount !== null => (float) PayPalCurrencyHelper::format($amount, $currency),
                    default          => 0.0,
                };

                $recorded      = false;
                $chargedAmount = CurrencyHelper::gatewayAmount($orderTable);

                // A full refund whose reply carried no amount refunded whatever was left.
                if ($refundedAmount <= 0) {
                    $refundedAmount = (float) PayPalCurrencyHelper::format(
                        max(0.0, $chargedAmount - $refundedBefore),
                        $currency
                    );
                }

                // Keyed on PayPal's refund id so the PAYMENT.CAPTURE.REFUNDED webhook for this
                // same refund dedupes instead of adding a second reversal. The refund has already
                // happened at PayPal, so a ledger mismatch is logged rather than failing the order update.
                if ($refundId !== '' && $refundedAmount > 0 && $hasLedger) {
                    try {
                        OrderTransactionHelper::addReversal($orderPk, $this->_name, $refundId, $captureId, $refundedAmount);
                        $recorded = true;
                    } catch (\InvalidArgumentException $e) {
                        Factory::getApplication()->getLogger()->error(
                            'PayPal refund not recorded in the ledger: ' . $e->getMessage(),
                            ['category' => 'j2commerce.paypal']
                        );
                    }
                }

                // PayPal answers a repeated request id with the refund it already made. The ledger
                // holds that refund, so reporting success here would let the caller book it again.
                if (
                    $recorded
                    && PayPalCurrencyHelper::sameAmount(
                        OrderTransactionHelper::getRefunded($orderPk),
                        $refundedBefore,
                        $currency
                    )
                ) {
                    $this->log('Refund ' . $refundId . ' already recorded - order ' . $orderId, Log::WARNING);
                    $event->setArgument('result', [
                        'success' => false,
                        'error'   => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_REFUND_ALREADY_PROCESSED'),
                    ]);

                    return;
                }

                // Reloaded after the PayPal call: addReversal() re-syncs order_refund, and a webhook may have
                // written the row meanwhile, so storing the copy loaded before would write either back.
                if (!$orderTable->load($orderPk)) {
                    $event->setArgument('result', ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_ORDER_NOT_FOUND')]);

                    return;
                }

                // A partial refund is not a refunded order: the status moves only when the whole
                // charge has come back, counting earlier partial refunds from the ledger.
                $refundedTotal   = $hasLedger
                    ? OrderTransactionHelper::getRefunded($orderPk) + ($recorded ? 0.0 : $refundedAmount)
                    : $refundedAmount;
                $isFullyRefunded = $amount === null
                    || PayPalCurrencyHelper::covers($refundedTotal, $chargedAmount, $currency);
                $newStateId      = $isFullyRefunded ? $refundedStateId : 0;

                if ($newStateId > 0) {
                    $orderTable->order_state_id = $newStateId;
                }

                $transactionDetails                  = json_decode($orderTable->transaction_details ?? '{}', true);
                $transactionDetails['refund_id']     = $refundId;
                $transactionDetails['refunded_at']   = date('Y-m-d H:i:s');
                $transactionDetails['refund_amount'] = $refundedAmount;
                $orderTable->transaction_details     = json_encode($transactionDetails);
                TableSaveHelper::store($orderTable, 'paypal.refund');

                OrderHistoryHelper::add(
                    orderId: $orderTable->order_id,
                    comment: Text::sprintf(
                        'PLG_J2COMMERCE_PAYMENT_PAYPAL_REFUND_PROCESSED',
                        PayPalCurrencyHelper::format($refundedAmount, $currency),
                        $currency
                    ),
                    orderStateId: $newStateId
                );

                $event->setArgument('result', ['success' => true, 'refund_id' => $refundId]);
            } else {
                $errorMessage = $result['body']['message'] ?? 'Refund failed';
                Factory::getApplication()->getLogger()->error(
                    "PayPal refund failed: $errorMessage",
                    ['category' => 'j2commerce.paypal']
                );

                $event->setArgument('result', [
                    'success' => false,
                    'error'   => Text::_('COM_J2COMMERCE_ERR_REFUND_FAILED'),
                ]);
            }
        } catch (\Exception $e) {
            Factory::getApplication()->getLogger()->error(
                'PayPal refund exception: ' . $e->getMessage(),
                ['category' => 'j2commerce.paypal']
            );

            $event->setArgument('result', ['success' => false, 'error' => Text::_('COM_J2COMMERCE_ERR_REFUND_FAILED')]);
        }
    }

    public function onAfterSubscriptionCanceled(Event $event): void
    {
        $args    = $event->getArguments();
        $element = $args[0] ?? '';

        if ($element !== $this->_name) {
            return;
        }

        $subscriptionId = (int) ($args[1] ?? 0);
        $reason         = (string) ($args[2] ?? 'Cancelled via J2Commerce admin');

        if ($subscriptionId <= 0) {
            $event->setArgument('result', ['status' => 'subscription_cancellation_registered']);
            return;
        }

        $vaultId     = $this->loadVaultId($subscriptionId);
        $legacyBaid  = $this->loadLegacyBillingAgreementId($subscriptionId);
        $paypalSubId = $this->loadPayPalSubscriptionId($subscriptionId);

        // A plan whose cancel PayPal never confirmed may still bill: it is cancelled with the subscription.
        if ($paypalSubId === '') {
            $paypalSubId = $this->loadPayPalSubscriptionId($subscriptionId, 'paypal_subscription_id_retired');
        }

        // The store stops charging; the saved method stays at PayPal, so the customer can subscribe again.
        // A subscription that still has a plan at PayPal goes on to have that plan cancelled.
        if ($vaultId !== '' && $paypalSubId === '') {
            $event->setArgument('result', ['status' => 'subscription_cancellation_registered', 'paypal_remote' => 'vault-kept']);
            return;
        }

        if ($legacyBaid !== '') {
            $result = $this->cancelNvpBaid($subscriptionId, $legacyBaid, $reason);

            if ($paypalSubId !== '') {
                $result['paypal_plan'] = $this->cancelModernSubscription($subscriptionId, $paypalSubId, $reason);
            }

            $event->setArgument('result', $result);
            return;
        }

        if ($paypalSubId !== '') {
            $event->setArgument('result', $this->cancelModernSubscription($subscriptionId, $paypalSubId, $reason));
            return;
        }

        $this->log('onAfterSubscriptionCanceled: no PayPal credential meta for sub #' . $subscriptionId, Log::WARNING);
        $event->setArgument('result', ['status' => 'subscription_cancellation_registered', 'paypal_remote' => 'no-id']);
    }

    /**
     * Whether PayPal itself bills this subscription: a PayPal-side plan and nothing else. A saved payment
     * method or a legacy billing agreement is charged by the store, so a plan id kept next to either is
     * not billing anything.
     */
    private function isBilledByPayPalPlan(int $subscriptionId): bool
    {
        return $this->loadVaultId($subscriptionId) === ''
            && $this->loadLegacyBillingAgreementId($subscriptionId) === ''
            && $this->loadPayPalSubscriptionId($subscriptionId) !== '';
    }

    /**
     * The store's scheduled run found a due subscription. PayPal bills a plan subscription itself and
     * confirms it with PAYMENT.SALE.COMPLETED, so the store must not charge it (a charge on a subscription
     * with nothing outstanding fails and marks a healthy subscription failed). Answers ['wait' => true] to
     * make the run skip it. Once the grace period has passed, PayPal's own transaction list is looked at:
     * a sale whose notification was lost is recorded as the notification would have been; with no sale the
     * run goes on and fails the renewal. Args: [element, subscriptionId, graceDays].
     */
    public function onCheckSelfBilledRenewal(Event $event): void
    {
        $args = $event->getArguments();

        if (($args[0] ?? '') !== $this->_name) {
            return;
        }

        $subscriptionId = (int) ($args[1] ?? 0);

        // A saved payment method or a legacy billing agreement is charged by the store: its renewal runs as before.
        if (!$this->isBilledByPayPalPlan($subscriptionId)) {
            return;
        }

        $paypalSubId = $this->loadPayPalSubscriptionId($subscriptionId);
        // Null: no value saved for this plugin yet (installed before the setting existed). PayPal retries a
        // failed charge 5 and 10 days after the due date, so wait 11 days.
        // At least one day: the check would otherwise run at the due instant, before PayPal has billed.
        $graceDays   = isset($args[2]) ? max(1, (int) $args[2]) : 11;

        $dueAt = $this->loadNextPaymentTime($subscriptionId);

        // No due date to measure the wait from: the store's own renewal runs as before.
        if ($dueAt <= 0) {
            $this->log('Self-billed renewal check: subscription #' . $subscriptionId . ' has no due date', Log::WARNING);

            return;
        }

        if (time() < $dueAt + $graceDays * 86400) {
            $event->setArgument('result', ['wait' => true]);

            return;
        }

        // A subscription PayPal cannot be asked about, or whose recorded sale never moved its schedule, is
        // waited out for a few more days, not for ever: past that the run goes on, so a subscription that
        // stopped billing is no longer reported healthy.
        $unreachable = function (string $why = 'PayPal has not answered') use ($event, $subscriptionId, $dueAt, $graceDays): void {
            if (time() < $dueAt + ($graceDays + 5) * 86400) {
                $event->setArgument('result', ['wait' => true]);

                return;
            }

            $this->log('Self-billed renewal check: ' . $why . ' for subscription #' . $subscriptionId . ' since well past its due date', Log::ERROR);
        };

        try {
            $sales = $this->getPayPalSubscriptions()->listTransactions($paypalSubId, $dueAt - 43200);

            // PayPal could not be asked: failing a subscription on that would be a guess.
            if ($sales === null) {
                $unreachable();

                return;
            }

            foreach ($sales as $sale) {
                if (strtoupper((string) ($sale['status'] ?? '')) !== 'COMPLETED') {
                    continue;
                }

                $outcome = $this->getPayPalWebhooks()->recordMissedSale($paypalSubId, (array) $sale, $this->params);
                $status  = (int) $outcome['status'];

                if ($status >= 200 && $status < 300) {
                    // Recorded now, or recorded before. Only a schedule that moved shows it was applied.
                    if ($this->loadNextPaymentTime($subscriptionId) <= $dueAt) {
                        $this->log('Renewal sale ' . ($sale['id'] ?? '') . ' of subscription #' . $subscriptionId . ' is recorded but its schedule did not move; check the subscription: ' . $outcome['message'], Log::ERROR);
                        $unreachable('a recorded sale has not moved the schedule');

                        return;
                    }

                    $this->log('Renewal sale ' . ($sale['id'] ?? '') . ' of subscription #' . $subscriptionId . ' recovered from PayPal: ' . $outcome['message']);
                    $event->setArgument('result', ['wait' => true]);

                    return;
                }

                // Another request is recording this sale, or PayPal could not be asked again: not a failed renewal.
                if ($status >= 500) {
                    $unreachable('the sale could not be recorded (' . $status . ')');

                    return;
                }

                // PayPal took a payment at an amount the store did not expect. Staff decide; the renewal is not
                // failed at once, but it is not held for ever either.
                if ($status === 409) {
                    $this->log('Renewal sale ' . ($sale['id'] ?? '') . ' of subscription #' . $subscriptionId . ' does not match the expected amount; review it: ' . $outcome['message'], Log::ERROR);
                    $unreachable('a billed sale does not match the expected amount');

                    return;
                }
            }
        } catch (\Throwable $e) {
            $this->log('Self-billed renewal check exception: ' . $e->getMessage(), Log::ERROR);
            $unreachable();
        }
    }

    /** The subscription's next payment time as a Unix time, 0 when it has none. */
    private function loadNextPaymentTime(int $subscriptionId): int
    {
        $db  = $this->getDatabase();
        $due = (string) $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('next_payment_on'))
                ->from($db->quoteName('#__j2commerce_subscriptions'))
                ->where($db->quoteName('id') . ' = :sid')
                ->bind(':sid', $subscriptionId, ParameterType::INTEGER)
        )->loadResult();

        return $due !== '' && !str_starts_with($due, '0000') ? (strtotime($due . ' UTC') ?: 0) : 0;
    }

    /**
     * A customer is about to pause a subscription. PayPal bills a plan on its own schedule, so the local
     * pause alone would leave the customer charged without access: suspend it there first, and refuse the
     * pause when PayPal cannot be told. Args: [element, subscriptionId].
     */
    public function onBeforeSubscriptionPaused(Event $event): void
    {
        $this->changeRemoteBilling($event, true);
    }

    /** The customer resumes: PayPal must bill again before the site gives access back. Args: [element, subscriptionId]. */
    public function onBeforeSubscriptionResumed(Event $event): void
    {
        $this->changeRemoteBilling($event, false);
    }

    private function changeRemoteBilling(Event $event, bool $suspend): void
    {
        $args = $event->getArguments();

        if (($args[0] ?? '') !== $this->_name) {
            return;
        }

        $subscriptionId = (int) ($args[1] ?? 0);

        // No live plan (a saved method or legacy agreement is charged by the store's own schedule): the local status is enough.
        if (!$this->isBilledByPayPalPlan($subscriptionId)) {
            return;
        }

        $paypalSubId = $this->loadPayPalSubscriptionId($subscriptionId);
        $failed      = ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED')];

        try {
            $plans   = $this->getPayPalSubscriptions();
            $details = $plans->getSubscriptionDetails($paypalSubId);
            $remote  = strtoupper((string) ($details['body']['status'] ?? ''));

            if ($details['status'] < 200 || $details['status'] >= 300) {
                $event->setArgument('result', $failed);

                return;
            }

            if (\in_array($remote, ['CANCELLED', 'EXPIRED'], true)) {
                // Nothing left to bill. A pause is harmless; a resume would give access to an ended subscription.
                $event->setArgument('result', $suspend ? ['success' => true] : $failed);

                return;
            }

            $ok = $remote === ($suspend ? 'SUSPENDED' : 'ACTIVE')
                || ($suspend
                    ? $plans->suspendSubscription($paypalSubId, 'Paused by the customer')
                    : $plans->activateSubscription($paypalSubId, 'Resumed by the customer'));

            $this->log(\sprintf('%s: sub=%d paypal=%s remote=%s result=%s', $suspend ? 'pause' : 'resume', $subscriptionId, $paypalSubId, $remote, $ok ? 'ok' : 'failed'));
            $event->setArgument('result', $ok ? ['success' => true] : $failed);
        } catch (\Throwable $e) {
            $this->log('PayPal ' . ($suspend ? 'suspend' : 'activate') . ' exception: ' . $e->getMessage(), Log::ERROR);
            $event->setArgument('result', $failed);
        }
    }

    /** One billing agreement can back many local subscriptions; cancelling it remotely would stop every sibling's renewals. */
    private function baidHasLiveSiblings(int $subscriptionId, string $baid): bool
    {
        $db        = $this->getDatabase();
        $namespace = 'subscription';
        $resource  = 'subscriptions';
        $metakey   = 'billing_agreement_id';
        $canceled  = 'canceled';
        $expired   = 'expired';
        $statusCol = $db->quoteName('s.status');

        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_metafields', 'm'))
            ->join('INNER', $db->quoteName('#__j2commerce_subscriptions', 's') . ' ON ' . $db->quoteName('s.id') . ' = ' . $db->quoteName('m.owner_id'))
            ->where($db->quoteName('m.owner_resource') . ' = :res')
            ->where($db->quoteName('m.namespace') . ' = :ns')
            ->where($db->quoteName('m.metakey') . ' = :metakey')
            ->where($db->quoteName('m.metavalue') . ' = :metavalue')
            ->where($db->quoteName('m.owner_id') . ' != :sid')
            ->where('(' . $statusCol . ' IS NULL OR ' . $statusCol . ' NOT IN (:canceled, :expired))')
            ->bind(':canceled', $canceled)
            ->bind(':expired', $expired)
            ->bind(':res', $resource)
            ->bind(':ns', $namespace)
            ->bind(':metakey', $metakey)
            ->bind(':metavalue', $baid)
            ->bind(':sid', $subscriptionId, ParameterType::INTEGER);

        return (int) $db->setQuery($query)->loadResult() > 0;
    }

    /**
     * @return  array<string, mixed>
     */
    private function cancelNvpBaid(int $subscriptionId, string $baid, string $reason): array
    {
        if ($this->baidHasLiveSiblings($subscriptionId, $baid)) {
            $this->log(\sprintf('onAfterSubscriptionCanceled: sub=%d BAID=%s still backs other active subscriptions — remote cancel skipped', $subscriptionId, $baid));

            return [
                'status'        => 'subscription_cancellation_registered',
                'paypal_remote' => 'shared-kept',
                'legacy_baid'   => $baid,
            ];
        }

        $nvp = $this->getPayPalNvp();

        if (!$nvp->isConfigured()) {
            $this->log(\sprintf(
                'onAfterSubscriptionCanceled: sub=%d has BAID=%s but NVP credentials not configured — manual cancellation required at PayPal',
                $subscriptionId,
                $baid
            ), Log::WARNING);

            return [
                'status'                 => 'subscription_cancellation_registered',
                'paypal_remote'          => 'nvp-creds-missing',
                'legacy_baid'            => $baid,
                'manual_cancel_required' => true,
            ];
        }

        try {
            $response = $nvp->billAgreementUpdate($baid, 'Cancel', $reason);
            $ok       = PayPalNvpClient::isSuccess($response);

            $this->log(\sprintf(
                'onAfterSubscriptionCanceled: sub=%d nvp_baid=%s remote_cancel=%s',
                $subscriptionId,
                $baid,
                $ok ? 'ok' : 'failed'
            ));

            return [
                'status'        => 'subscription_cancellation_registered',
                'paypal_remote' => $ok ? 'cancelled-nvp' : 'failed-nvp',
                'legacy_baid'   => $baid,
                'gateway_error' => $ok ? null : PayPalNvpClient::getErrorMessage($response),
            ];
        } catch (\Throwable $e) {
            $this->log('NVP BillAgreementUpdate exception: ' . $e->getMessage(), Log::ERROR);
            return [
                'status'        => 'subscription_cancellation_registered',
                'paypal_remote' => 'exception-nvp',
                'error'         => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'),
            ];
        }
    }

    /**
     * @return  array<string, mixed>
     */
    private function cancelModernSubscription(int $subscriptionId, string $paypalSubId, string $reason): array
    {
        try {
            $ok = $this->getPayPalSubscriptions()->cancelSubscription($paypalSubId, $reason);
            $this->log(\sprintf(
                'onAfterSubscriptionCanceled: sub=%d paypal=%s remote_cancel=%s',
                $subscriptionId,
                $paypalSubId,
                $ok ? 'ok' : 'failed'
            ));
            return [
                'status'        => 'subscription_cancellation_registered',
                'paypal_remote' => $ok ? 'cancelled' : 'failed',
            ];
        } catch (\Throwable $e) {
            $this->log('Modern cancelSubscription exception: ' . $e->getMessage(), Log::ERROR);
            return [
                'status'        => 'subscription_cancellation_registered',
                'paypal_remote' => 'exception',
                'error'         => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'),
            ];
        }
    }

    /**
     * Subscription rows are created by app_subscriptionproduct in its own
     * onJ2CommerceAfterPayment listener. The Smart Buttons subscription branch
     * stashes the PayPal subscription id in the order's transaction_details
     * JSON (key `paypal_subscription_id`). This handler runs at priority -100,
     * after the subscription row exists, and writes the metakey that links
     * the local sub to the PayPal subscription resource.
     */
    public function onAfterPayment(Event $event): void
    {
        $args  = $event->getArguments();
        $order = $args[0] ?? null;

        if (!$order || empty($order->order_id)) {
            return;
        }

        if (((string) ($order->orderpayment_type ?? '')) !== $this->_name) {
            return;
        }

        $userId  = (int) ($order->user_id ?? 0);
        $details = json_decode((string) ($order->transaction_details ?? ''), true);

        if (!\is_array($details)) {
            return;
        }

        $vaultId = trim((string) ($details['paypal_vault_id'] ?? ''));

        // Before the account check: a guest's subscription is stored with user id 0 and still renews.
        if ($vaultId !== '') {
            $renewalOf = (int) ($order->subscription_id ?? 0);
            $linked    = false;
            $stored    = false;

            try {
                $written = $this->linkMetakeyToOrder((string) $order->order_id, $userId, 'paypal_vault_id', $vaultId, $renewalOf);
                $linked  = $renewalOf > 0 && $this->loadVaultId($renewalOf) !== '';
                $stored  = $renewalOf > 0 ? $linked : $written > 0;
            } catch (\Throwable $e) {
                $this->log('onAfterPayment saved-method link exception for order ' . $order->order_id . ': ' . $e->getMessage(), Log::ERROR);
            }

            // Every path that settles a renewal order ends here, so this is where a plan the
            // subscription still has at PayPal is cancelled, once the saved method is its own.
            $linked && $this->retirePlan($renewalOf, (string) $order->order_id);

            // An older PayPal-side plan the buyer approved after all has paid this order. The store
            // renews it on the saved method, so the plan ends with this one payment, once that method is stored.
            $planId = trim((string) ($details['paypal_subscription_id'] ?? ''));

            if (
                $stored
                && $planId !== ''
                && hash_equals($planId, (string) ($order->transaction_id ?? ''))
                && strtoupper((string) ($order->transaction_status ?? '')) === 'COMPLETED'
            ) {
                $this->endReplacedPlan($order, $planId);
            }

            return;
        }

        if ($userId <= 0) {
            return;
        }

        $paypalSubId   = trim((string) ($details['paypal_subscription_id'] ?? ''));
        $legacyBaid    = trim((string) ($details['billing_agreement_id'] ?? ''));

        if ($legacyBaid !== '') {
            try {
                $this->linkMetakeyToOrder((string) $order->order_id, $userId, 'billing_agreement_id', $legacyBaid);
            } catch (\Throwable $e) {
                $this->log('onAfterPayment NVP-link exception for order ' . $order->order_id . ': ' . $e->getMessage(), Log::ERROR);
            }
            return;
        }

        if ($paypalSubId === '') {
            // Not a subscription order — no link to write. Normal one-off Orders v2 capture.
            return;
        }

        try {
            $this->linkPayPalSubscriptionToOrder((string) $order->order_id, $userId, $paypalSubId);
        } catch (\Throwable $e) {
            $this->log('onAfterPayment link exception for order ' . $order->order_id . ': ' . $e->getMessage(), Log::ERROR);
        }
    }

    /** Cancels a PayPal-side plan on an order that renews on its saved method. A cancel that did not go through is noted on the order for staff; the plan's next event tries it again. */
    private function endReplacedPlan(object $order, string $planId): void
    {
        $canceled = false;

        try {
            $canceled = $this->getPayPalSubscriptions()->cancelSubscription($planId, 'Replaced by a saved payment method');
        } catch (\Throwable $e) {
            $this->log('Replaced plan cancel exception for order ' . $order->order_id . ': ' . $e->getMessage(), Log::ERROR);
        }

        if ($canceled) {
            $this->log('Replaced plan ' . $planId . ' canceled for order ' . $order->order_id);

            return;
        }

        $this->log('Replaced plan ' . $planId . ' could not be canceled for order ' . $order->order_id, Log::ERROR);
        PayPalOrderStates::addHistoryOnce(
            $this->getDatabase(),
            (object) ['order_id' => (string) $order->order_id, 'order_state_id' => (int) ($order->order_state_id ?? 0)],
            Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_PLAN_NOT_CANCELED', $planId)
        );
    }

    /** Writes a credential metakey onto the order's local subscriptions, or onto the one subscription named. Returns how many hold it. */
    private function linkMetakeyToOrder(string $orderIdString, int $userId, string $metakey, string $metavalue, int $subscriptionId = 0): int
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__j2commerce_subscriptions'))
            ->where($db->quoteName('user_id') . ' = :uid')
            ->bind(':uid', $userId, ParameterType::INTEGER);

        // A renewal order paid at checkout belongs to the subscription it names, not to one created from it.
        if ($subscriptionId > 0) {
            $query->where($db->quoteName('id') . ' = :subid')->bind(':subid', $subscriptionId, ParameterType::INTEGER);
        } else {
            $query->where($db->quoteName('order_id') . ' = :oid')->bind(':oid', $orderIdString);
        }

        $db->setQuery($query);
        $localSubs = $db->loadColumn();

        if (empty($localSubs)) {
            $this->log('linkMetakeyToOrder(' . $metakey . '): no local subs for order ' . $orderIdString . ' user ' . $userId, Log::WARNING);
            return 0;
        }

        $namespace = 'subscription';
        $resource  = 'subscriptions';
        $now       = date('Y-m-d H:i:s');
        $valuetype = 'string';
        $scope     = '';
        $desc      = '';

        foreach ($localSubs as $subId) {
            $subIdInt = (int) $subId;

            $existing = $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName('id'))
                    ->from($db->quoteName('#__j2commerce_metafields'))
                    ->where($db->quoteName('owner_id') . ' = :sid')
                    ->where($db->quoteName('owner_resource') . ' = :res')
                    ->where($db->quoteName('namespace') . ' = :ns')
                    ->where($db->quoteName('metakey') . ' = :metakey')
                    ->bind(':sid', $subIdInt, ParameterType::INTEGER)
                    ->bind(':res', $resource)
                    ->bind(':ns', $namespace)
                    ->bind(':metakey', $metakey)
            )->loadResult();

            if ($existing !== null) {
                $existing_int = (int)$existing;
                $db->setQuery(
                    $db->getQuery(true)
                        ->update($db->quoteName('#__j2commerce_metafields'))
                        ->set($db->quoteName('metavalue') . ' = :val')
                        ->where($db->quoteName('id') . ' = :id')
                        ->bind(':val', $metavalue)
                        ->bind(':id', $existing_int, ParameterType::INTEGER)
                )->execute();
            } else {
                $db->setQuery(
                    $db->getQuery(true)
                        ->insert($db->quoteName('#__j2commerce_metafields'))
                        ->columns($db->quoteName(['metakey', 'namespace', 'scope', 'metavalue', 'valuetype', 'description', 'owner_id', 'owner_resource', 'created_at', 'updated_at']))
                        ->values(':metakey, :ns, :scope, :val, :vtype, :desc, :sid, :res, :now1, :now2')
                        ->bind(':metakey', $metakey)
                        ->bind(':ns', $namespace)
                        ->bind(':scope', $scope)
                        ->bind(':val', $metavalue)
                        ->bind(':vtype', $valuetype)
                        ->bind(':desc', $desc)
                        ->bind(':sid', $subIdInt, ParameterType::INTEGER)
                        ->bind(':res', $resource)
                        ->bind(':now1', $now)
                        ->bind(':now2', $now)
                )->execute();
            }
        }

        $this->log(\sprintf('linkMetakeyToOrder: wrote %s on %d local sub(s)', $metakey, \count($localSubs)));

        return \count($localSubs);
    }

    /**
     * Capture-step branch for the NVP Express Checkout return flow. Customer
     * has approved at PayPal and bounced back with TOKEN+PayerID in URL params.
     * This calls DoExpressCheckoutPayment, extracts the BILLINGAGREEMENTID
     * (BAID), and stashes it in transaction_details so onAfterPayment writes
     * the billing_agreement_id metakey.
     *
     * Nothing starts an NVP Express Checkout any more; this finishes one a buyer began before the
     * upgrade. DELETE WHEN: no order has transaction_details.nvp_express_token without a payment.
     */
    public function completeNvpExpressCheckoutForOrder(string $orderIdString, string $token, string $payerId): array
    {
        try {
            if ($orderIdString === '' || $token === '' || $payerId === '') {
                return ['success' => false, 'error' => 'Missing order_id, nvp_token, or nvp_payer_id'];
            }

            $orderTable = Factory::getApplication()
                ->bootComponent('com_j2commerce')
                ->getMVCFactory()
                ->createTable('Order', 'Administrator');

            if (!$orderTable->load(['order_id' => $orderIdString])) {
                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_ORDER_NOT_FOUND')];
            }

            // The express token must match the one stored when this order's checkout was set up.
            $storedDetails = json_decode($orderTable->transaction_details ?? '{}', true);
            $boundToken    = (string) ($storedDetails['nvp_express_token'] ?? '');

            if ($boundToken === '' || !hash_equals($boundToken, $token)) {
                $this->log('completeNvpExpressCheckoutForOrder: express token not bound to local order - order_id: ' . $orderIdString, Log::ERROR);
                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST')];
            }

            // Only an order still awaiting payment may be completed. A settled, cancelled or
            // refunded order cannot be flipped.
            if (
                !PayPalOrderStates::isAwaitingPayment((int) $orderTable->order_state_id, $this->params)
                || (float) ($orderTable->order_refund ?? 0) > 0
            ) {
                $this->log('completeNvpExpressCheckoutForOrder: order not in a completable state - order_id: ' . $orderIdString . ', state: ' . $orderTable->order_state_id, Log::ERROR);
                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST')];
            }

            // Not a failed order whose gift card value has gone back on the card (core rule).
            if (($refusal = RedemptionHelper::blocksRepayment($orderTable)) !== null) {
                return ['success' => false, 'error' => $refusal];
            }

            $nvp = $this->getPayPalNvp();

            if (!$nvp->isConfigured()) {
                $this->log('completeNvpExpressCheckoutForOrder: NVP credentials not configured', Log::ERROR);

                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED')];
            }

            $currency = $this->getCurrency($orderTable);
            $amount   = (float) PayPalCurrencyHelper::format(CurrencyHelper::gatewayAmount($orderTable), $currency);

            $response = $nvp->doExpressCheckoutPayment(
                token:         $token,
                payerId:       $payerId,
                amount:        $amount,
                currencyCode:  $currency,
                invoiceNumber: $orderIdString,
                custom:        $orderIdString
            );

            if (!PayPalNvpClient::isSuccess($response)) {
                $this->log(
                    'completeNvpExpressCheckoutForOrder: ' . PayPalNvpClient::getErrorMessage($response),
                    Log::ERROR
                );

                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED')];
            }

            // Compare the charged amount and currency against the local order before
            // writing any paid state — a mismatch is logged for manual review.
            $chargedAmount   = (float) ($response['PAYMENTINFO_0_AMT'] ?? 0);
            $chargedCurrency = (string) ($response['PAYMENTINFO_0_CURRENCYCODE'] ?? '');

            if (
                $chargedCurrency !== $currency
                || !PayPalCurrencyHelper::sameAmount($chargedAmount, $amount, $currency)
            ) {
                $this->log(
                    'completeNvpExpressCheckoutForOrder: Amount/currency mismatch - charged ' . $chargedAmount . ' ' . $chargedCurrency
                    . ', expected ' . $amount . ' ' . $currency . ' for order_id: ' . $orderIdString,
                    Log::ERROR
                );

                // Surface it on the order page too — the buyer's money was charged
                // but the order stays unpaid until staff review.
                OrderHistoryHelper::add(
                    orderId: $orderIdString,
                    comment: Text::sprintf(
                        'COM_J2COMMERCE_ORDER_HISTORY_PAYMENT_MISMATCH',
                        $chargedAmount . ' ' . $chargedCurrency,
                        $amount . ' ' . $currency
                    ),
                    orderStateId: (int) $orderTable->order_state_id
                );

                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST')];
            }

            $baid    = (string) ($response['BILLINGAGREEMENTID'] ?? '');
            $transId = (string) ($response['PAYMENTINFO_0_TRANSACTIONID'] ?? '');

            if ($baid === '') {
                $this->log('completeNvpExpressCheckoutForOrder: NO BAID returned in DoExpressCheckoutPayment response', Log::ERROR);
                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED')];
            }

            // Same rule as the REST capture: only a completed payment confirms the order. This
            // runs inside the confirm step, where any status change reads as a finished payment.
            $paymentStatus = (string) ($response['PAYMENTINFO_0_PAYMENTSTATUS'] ?? '');

            if (!\in_array($paymentStatus, ['Completed', 'Completed-Funds-Held'], true)) {
                $unsettled = $this->recordUnsettledPayment($orderTable, $transId, $paymentStatus, [
                    'billing_agreement_id' => $baid,
                    'transaction_id'       => $transId,
                    'mode'                 => 'nvp_express',
                    'payment_status'       => $paymentStatus,
                ], 'transaction_id');

                // A classic (NVP) payment raises no REST webhook, so nothing settles this hold on
                // its own: staff confirm or cancel the order once PayPal decides.
                if (!empty($unsettled['pending'])) {
                    // The REST checkout empties the cart on a hold too, so it is not bought twice.
                    if (!CheckoutContextHelper::isOwningRequest()) {
                        CartHelper::emptyCart($orderIdString);
                    }

                    $this->log(
                        'completeNvpExpressCheckoutForOrder: payment held by PayPal for order ' . $orderIdString
                        . ' - manual review required',
                        Log::ERROR
                    );
                    try {
                        OrderHistoryHelper::add(
                            orderId: (string) $orderTable->order_id,
                            comment: Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_NVP_PENDING_REVIEW'),
                            orderStateId: (int) $orderTable->order_state_id
                        );
                    } catch (\Throwable $e) {
                        $this->log('NVP held-payment history write failed - ' . $e->getMessage(), Log::ERROR);
                    }
                }

                return $unsettled;
            }

            // Ahead of the claim, as the REST capture does: the money has moved either way.
            $this->recordLedgerCharge($orderIdString, $transId, $chargedAmount, $chargedCurrency);

            $confirmedStateId = PayPalOrderStates::resolve($this->params, PayPalOrderStates::CONFIRMED);
            $orderPk          = (int) $orderTable->j2commerce_order_id;
            $priorStatus      = (string) ($orderTable->transaction_status ?? '');

            // Same single-owner rule as the REST capture: a replayed return settles nothing twice.
            // The request that holds the claim finishes the order, so this one reports progress.
            $claim = PayPalOrderStates::claimSettlement($this->getDatabase(), $orderPk, $this->params);

            if ($claim === null) {
                return [
                    'success' => false,
                    'pending' => true,
                    'error'   => Text::_('COM_J2COMMERCE_PAYPAL_PAYMENT_PENDING'),
                ];
            }

            $outcome = PayPalOrderStates::storeUnderClaim(
                $this->getDatabase(),
                $orderPk,
                $claim,
                $priorStatus,
                function () use ($orderTable, $orderPk, $baid, $transId, $paymentStatus, $confirmedStateId): bool {
                    // Reloaded under the row lock, so an edit made during the PayPal call stays.
                    if (!$orderTable->load($orderPk)) {
                        return false;
                    }

                    $details = PayPalOrderStates::details((string) $orderTable->transaction_details);

                    $details['billing_agreement_id'] = $baid;
                    $details['transaction_id']       = $transId;
                    $details['mode']                 = 'nvp_express';
                    $details['payment_status']       = $paymentStatus;
                    $details['completed_at']         = date('Y-m-d H:i:s');

                    $orderTable->orderpayment_type   = $this->_name;
                    $orderTable->transaction_id      = $transId;
                    $orderTable->transaction_status  = 'Completed';
                    $orderTable->transaction_details = json_encode($details);

                    $this->applyConfirmedState($orderTable, $confirmedStateId);

                    return TableSaveHelper::store($orderTable, 'paypal.nvp_payment_completed');
                }
            );

            if ($outcome !== 'stored') {
                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED')];
            }

            try {
                OrderHistoryHelper::add(
                    orderId: (string) $orderTable->order_id,
                    comment: Text::sprintf(
                        'COM_J2COMMERCE_ORDER_HISTORY_PAYMENT_RECEIVED',
                        Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL')
                    ) . ' (NVP Express, BAID ' . $baid . ', TRANS ' . $transId . ')',
                    orderStateId: $confirmedStateId,
                );
            } catch (\Throwable $e) {
                $this->log(
                    'completeNvpExpressCheckoutForOrder: history write failed - ' . $e->getMessage(),
                    Log::ERROR
                );
            }

            $this->log(\sprintf(
                'completeNvpExpressCheckoutForOrder: order=%s baid=%s transId=%s',
                $orderIdString,
                $baid,
                $transId
            ));

            return [
                'success'              => true,
                'mode'                 => 'nvp',
                'billing_agreement_id' => $baid,
                'transaction_id'       => $transId,
                'redirect'             => Route::_(
                    'index.php?option=com_j2commerce&view=checkout&task=checkout.confirmPayment'
                    . '&orderpayment_type=' . $this->_name
                    . '&order_id=' . urlencode($orderIdString),
                    false
                ),
            ];
        } catch (\Throwable $e) {
            $this->log('completeNvpExpressCheckoutForOrder exception: ' . $e->getMessage(), Log::ERROR);

            return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED')];
        }
    }

    /**
     * Cron / debug-button trigger: read paypal_subscription_id from metafields,
     * call PayPal's /v1/billing/subscriptions/{id}/capture, dispatch the
     * Success / Failed / NoResponse follow-up event so app_subscriptionproduct
     * flips the local subscription status.
     *
     * Note: PayPal renewals primarily flow via webhooks (BILLING.SUBSCRIPTION.* /
     * PAYMENT.SALE.COMPLETED). This handler is for manual force-charge from the
     * subscription debug fieldset and edge cases where the cron job runs faster
     * than the webhook.
     */
    public function onProcessRenewalPayment(Event $event): void
    {
        $element      = (string) $event->getArgument('payment_method', '');
        $subscription = $event->getArgument('subscription');
        $order        = $event->getArgument('order');

        if ($element !== $this->_name || $subscription === null || $order === null) {
            return;
        }

        $result      = $event->getArgument('result', []);
        $localSubId  = (int) ($subscription->id ?? 0);

        // Branch on which metakey the sub has:
        //  1. paypal_vault_id (saved payment method)            → order charged on the saved method
        //  2. billing_agreement_id (legacy J2Store NVP)         → DoReferenceTransaction
        //  3. paypal_subscription_id (PayPal-side plan)         → /v1/billing/subscriptions/{id}/capture
        //  4. none                                              → fail with clear error
        $vaultId     = $this->loadVaultId($localSubId);
        $legacyBaid  = $this->loadLegacyBillingAgreementId($localSubId);
        $paypalSubId = $this->loadPayPalSubscriptionId($localSubId);

        // A charge the buyer started on this order with a saved method has no answer yet: no other
        // route may bill the order until it has one.
        $openOn = $this->openVaultChargeOn((string) ($order->order_id ?? ''));
        // So has a plan capture sent for this order before the subscription moved to another route.
        $planOpen = $vaultId !== '' || $legacyBaid !== '' ? $this->settleOpenPlanCapture($order) : null;

        // A saved payment method is charged for the store's own renewal order, whatever else the subscription carries.
        if ($openOn !== null && ($vaultId === '' || $openOn !== $vaultId)) {
            $this->log('Renewal held: order ' . ($order->order_id ?? '') . ' has an unanswered saved-method charge', Log::WARNING);
            [$status, $error, $extra] = ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        } elseif ($planOpen !== null) {
            [$status, $error, $extra] = $planOpen;
        } elseif ($vaultId !== '' && !$this->retirePlan($localSubId, (string) ($order->order_id ?? ''), (string) ($order->created_on ?? ''))) {
            // The plan may still bill this cycle at PayPal, so the saved method is not charged as well.
            [$status, $error, $extra] = ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        } elseif ($vaultId !== '') {
            [$status, $error, $extra] = $this->renewLegacyBaid($vaultId, $subscription, $order, true);
        } elseif ($legacyBaid !== '') {
            [$status, $error, $extra] = $this->renewLegacyBaid($legacyBaid, $subscription, $order);
        } elseif ($paypalSubId !== '') {
            [$status, $error, $extra] = $this->renewViaModernSubscriptionsApi($paypalSubId, $subscription, $order);
        } else {
            $error    = 'No PayPal payment credential stored — no paypal_vault_id, billing_agreement_id (legacy NVP) or paypal_subscription_id metakey exists for this subscription.';
            $result[] = ['success' => false, 'error' => $error];
            $event->setArgument('result', $result);
            $this->dispatchRenewalOutcome('onJ2CommerceFailedRenewalPayment', $subscription, $order, null, $error);
            return;
        }

        $result[] = array_merge([
            'success' => $status === 'success',
            'error'   => $error,
            'outcome' => $status,
        ], $extra);
        $event->setArgument('result', $result);

        $followUp = match ($status) {
            'success'     => 'onJ2CommerceSuccessRenewalPayment',
            'no_response' => 'onJ2CommerceNoResponseForRenewalPayment',
            default       => 'onJ2CommerceFailedRenewalPayment',
        };

        // A sale the notification already counted has moved the schedule; the renewal is still reported paid.
        $this->dispatchRenewalOutcome($followUp, $subscription, $order, $status === 'success' ? empty($extra['schedule_advanced']) : null, $status === 'success' ? '' : (string) $error);
    }

    /**
     * NVP DoReferenceTransaction — charges a saved BAID for a J2Commerce
     * renewal order. Mirrors the legacy J2Store byReference() pattern.
     *
     * @return  array{0: string, 1: ?string, 2: array<string, mixed>}  [status, error, extra]
     *          status is 'success' | 'failed' | 'no_response'
     */
    private function renewViaNvpReference(string $baid, object $subscription, object $order): array
    {
        $nvp = $this->getPayPalNvp();

        if (!$nvp->isConfigured()) {
            return [
                'failed',
                'Subscription #' . ($subscription->id ?? '?') . ' uses a legacy J2Store BAID (' . $baid . ') but NVP credentials (api_username/password/signature) are not configured in payment_paypal plugin params. Either configure NVP credentials or have the customer re-authorize.',
                ['needs_nvp_credentials' => true],
            ];
        }

        try {
            // Same DB row and gatewayAmount() as the Orders API path, so both charge the identical figure.
            $orderTable   = Factory::getApplication()->bootComponent('com_j2commerce')->getMVCFactory()->createTable('Order', 'Administrator');
            $source       = $orderTable->load(['order_id' => (string) ($order->order_id ?? '')]) ? $orderTable : $order;
            $amount       = CurrencyHelper::gatewayAmount($source);
            $currencyCode = $this->getCurrency($source);
            $description  = 'J2Commerce subscription renewal #' . ($subscription->id ?? '');
            $extra        = [];
            $names        = $this->getOrderItemNames((string) ($order->order_id ?? ''));

            if ($names !== '') {
                $suffix      = ' - renewal (subscription #' . ($subscription->id ?? '') . ')';
                $description = mb_strcut($names, 0, max(0, 127 - \strlen($suffix))) . $suffix;
                $formatted   = PayPalCurrencyHelper::format($amount, $currencyCode);
                // Single line equal to the total avoids NVP 10413 (item/tax sum mismatch).
                $extra       = [
                    'L_NAME0' => mb_strcut($names, 0, 127),
                    'L_QTY0'  => '1',
                    'L_AMT0'  => $formatted,
                    'ITEMAMT' => $formatted,
                ];
            }

            $response = $nvp->doReferenceTransaction(
                referenceId:    $baid,
                amount:         $amount,
                currencyCode:   $currencyCode,
                invoiceNumber:  ($source->invoice_prefix ?? '') . ($order->order_id ?? ''),
                description:    $description,
                extra:          $extra
            );
        } catch (\Throwable $e) {
            $this->log('NVP DoReferenceTransaction exception: ' . $e->getMessage(), Log::ERROR);
            return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        }

        if (PayPalNvpClient::isSuccess($response)) {
            $transId = (string) ($response['TRANSACTIONID'] ?? '');

            if (isset($response['AMT'])) {
                $this->flagRenewalAmountMismatch((string) ($order->order_id ?? ''), (float) $response['AMT'], (string) ($response['CURRENCYCODE'] ?? $currencyCode), $amount, $currencyCode);
            }

            // Same rule as the Orders API leg and the express checkout: only a completed payment confirms the order.
            $paymentStatus = (string) ($response['PAYMENTSTATUS'] ?? '');

            // An accepted charge PayPal gave no payment id for cannot be stored as paid either.
            if ($transId === '' || !\in_array($paymentStatus, ['Completed', 'Completed-Funds-Held'], true)) {
                return $this->holdNvpRenewal($source === $orderTable ? $orderTable : null, $transId, $paymentStatus, $response, $currencyCode);
            }

            $advanced = false;

            // PayPal has the money but the order does not show it: no period is added on this run.
            if (!$this->finalizeRenewalOrder(
                $order,
                $transId,
                (float) ($response['AMT'] ?? 0),
                (string) ($response['CURRENCYCODE'] ?? ''),
                [
                    'paymentinfo'    => $response['PAYMENTINFO_0_TRANSACTIONID'] ?? null,
                    'pending_reason' => $response['PENDINGREASON'] ?? null,
                    'reason_code'    => $response['REASONCODE'] ?? null,
                ],
                'renewal_nvp',
                'NVP DoReferenceTransaction',
                $advanced
            )) {
                return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), ['transaction_id' => $transId, 'gateway_response' => $response]];
            }

            return ['success', null, ['transaction_id' => $transId, 'gateway_response' => $response] + ($advanced ? ['schedule_advanced' => true] : [])];
        }

        $code = (string) ($response['L_ERRORCODE0'] ?? '');

        // No answer, an answer PayPal did not write, PayPal's own internal error (10001) or a
        // duplicate invoice number (10412): a payment may exist, so the renewal is held and the
        // order keeps its mark.
        if (
            \in_array($code, ['_TRANSPORT', '10001', '10412'], true)
            || !\in_array(strtoupper((string) ($response['ACK'] ?? '')), ['FAILURE', 'FAILUREWITHWARNING'], true)
            || (int) ($response['_http_status'] ?? 200) >= 500
        ) {
            return ['no_response', PayPalNvpClient::getErrorMessage($response), ['gateway_response' => $response]];
        }

        // 10201 = agreement canceled (sandbox-proven), 11451/11452 = canceled/expired — terminal; 'failed'
        // is dispatched once and the subscription leaves the renewal queue (only no_response retries).
        $terminal = \in_array($code, ['10201', '11451', '11452'], true);

        return ['failed', PayPalNvpClient::getErrorMessage($response), ['gateway_response' => $response] + ($terminal ? ['agreement_canceled' => true] : [])];
    }

    /**
     * A reference transaction PayPal accepted but has not completed. The order stays awaiting payment;
     * no REST webhook settles a classic payment, so staff confirm or cancel it once PayPal decides.
     *
     * @param  array<string, mixed>  $response
     * @return array{0: string, 1: ?string, 2: array<string, mixed>}  [status, error, extra]
     */
    private function holdNvpRenewal(?object $orderTable, string $transId, string $paymentStatus, array $response, string $currencyCode): array
    {
        $extra = ['transaction_id' => $transId, 'gateway_response' => $response];

        if ($orderTable === null) {
            $this->log('NVP renewal payment ' . $transId . ' (' . $paymentStatus . ') has no order row to hold it on', Log::ERROR);

            return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), $extra];
        }

        // Only a status naming a refusal is a decline, as recordUnsettledPayment() reads it.
        if (\in_array(strtoupper($paymentStatus), ['DENIED', 'DECLINED', 'FAILED', 'EXPIRED', 'VOIDED'], true)) {
            return ['failed', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), $extra];
        }

        // PayPal accepted the charge without naming the payment: the order keeps its mark and the
        // renewal stays held until staff check the payment in PayPal.
        if ($transId === '') {
            $this->log('NVP renewal for order ' . $orderTable->order_id . ' was accepted without a payment id (' . $paymentStatus . ')', Log::ERROR);
            PayPalOrderStates::addHistoryOnce($this->getDatabase(), $orderTable, Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_NVP_NO_PAYMENT_ID'));

            return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), $extra];
        }

        // PayPal may still collect this payment, so it goes on the ledger before the hold, as the Orders API leg does.
        $this->recordLedgerCharge(
            (string) $orderTable->order_id,
            $transId,
            (float) ($response['AMT'] ?? 0),
            (string) ($response['CURRENCYCODE'] ?? $currencyCode)
        );

        try {
            $held = $this->recordUnsettledPayment($orderTable, $transId, $paymentStatus, [
                'transaction_id' => $transId,
                'mode'           => 'renewal_nvp',
                'payment_status' => $paymentStatus,
                'pending_reason' => $response['PENDINGREASON'] ?? null,
                'reason_code'    => $response['REASONCODE'] ?? null,
            ], 'transaction_id');
        } catch (\Throwable $e) {
            $this->log('NVP renewal hold failed for payment ' . $transId . ': ' . $e->getMessage(), Log::ERROR);
            $held = [];
        }

        // Both outcomes below report 'success' so the accepted charge is not sent again; the order stays awaiting payment.
        if (empty($held['pending'])) {
            $this->log('NVP renewal payment ' . $transId . ' (' . $paymentStatus . ') could not be held on order ' . $orderTable->order_id, Log::ERROR);
            PayPalOrderStates::addHistoryOnce(
                $this->getDatabase(),
                $orderTable,
                Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_RENEWAL_CAPTURE_NOT_HELD', $transId)
            );

            return ['success', null, ['pending' => true] + $extra];
        }

        $this->log('NVP renewal payment ' . $transId . ' held by PayPal for order ' . $orderTable->order_id . ' - manual review required', Log::ERROR);
        PayPalOrderStates::addHistoryOnce($this->getDatabase(), $orderTable, Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_NVP_PENDING_REVIEW'));

        return ['success', null, ['pending' => true] + $extra];
    }

    /**
     * Orders v2 first (merchant-initiated capture on the BAID), NVP DoReferenceTransaction as the fallback.
     *
     * @return  array{0: string, 1: ?string, 2: array<string, mixed>}  [status, error, extra]
     */
    private function renewLegacyBaid(string $baid, object $subscription, object $order, bool $vault = false): array
    {
        return $this->renewOnStoredMethod($baid, $subscription, $order, $vault);
    }

    /** The saved method an unanswered charge on this order was sent to; null when none is open. */
    private function openVaultChargeOn(string $orderIdString): ?string
    {
        if ($orderIdString === '') {
            return null;
        }

        try {
            $db      = $this->getDatabase();
            $details = PayPalOrderStates::details((string) $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName('transaction_details'))
                    ->from($db->quoteName('#__j2commerce_orders'))
                    ->where($db->quoteName('order_id') . ' = :orderId')
                    ->bind(':orderId', $orderIdString)
            )->loadResult());
        } catch (\Throwable $e) {
            $this->log('Open charge check failed for order ' . $orderIdString . ': ' . $e->getMessage(), Log::ERROR);

            return '';
        }

        return (string) ($details['vault_charge_open'] ?? '') === $orderIdString ? (string) ($details['paypal_vault_id'] ?? '') : null;
    }

    /** @return array{0: string, 1: ?string, 2: array<string, mixed>} */
    private function renewOnStoredMethod(string $baid, object $subscription, object $order, bool $vault): array
    {
        $orderIdString = (string) ($order->order_id ?? '');

        // A renewal order that already holds a payment must never be charged again.
        try {
            $db    = $this->getDatabase();
            $query = $db->getQuery(true)
                ->select($db->quoteName(['j2commerce_order_id', 'transaction_id', 'transaction_status', 'order_state_id', 'transaction_details', 'order_params']))
                ->from($db->quoteName('#__j2commerce_orders'))
                ->where($db->quoteName('order_id') . ' = :orderId')
                ->bind(':orderId', $orderIdString)
                ->setLimit(1);
            $row = $db->setQuery($query)->loadObject();
        } catch (\Throwable $e) {
            $this->log('Renewal prior-state check failed: ' . $e->getMessage(), Log::ERROR);

            return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        }

        if ($row !== null && ($done = $this->paidBefore($row)) !== null) {
            return $done;
        }

        // A charge the buyer made on this order with another saved method has no answer yet. A second
        // method would be a second request to PayPal, so the renewal waits for that one to settle.
        $held = $row !== null ? PayPalOrderStates::details((string) ($row->transaction_details ?? '')) : [];

        if (
            $vault
            && (string) ($held['vault_charge_open'] ?? '') === $orderIdString
            && !\in_array((string) ($held['paypal_vault_id'] ?? ''), ['', $baid], true)
        ) {
            $this->log('Renewal held: order ' . $orderIdString . ' has an unanswered charge on another saved method', Log::WARNING);

            return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        }

        // The agreement route marks the order before it sends, in one write with the check for a
        // checkout charge, so the two cannot both start.
        $marked = (object) ['j2commerce_order_id' => (int) ($row->j2commerce_order_id ?? 0), 'order_id' => $orderIdString];
        // An earlier agreement request for this order was never answered.
        $unanswered = !$vault && (string) ($held['legacy_charge_open'] ?? '') === $orderIdString;

        // An order on record is not charged without the mark; one try is repeated, since the write
        // only lands on details nobody changed meanwhile.
        // A first request stamps the mark; a repeat keeps the time the unanswered one was sent.
        $mark = ['legacy_charge_open' => $orderIdString] + ($unanswered ? [] : ['legacy_opened_at' => time()]);

        if (
            !$vault
            && $row !== null
            && !$this->bindPayPalReference($marked, $mark, self::LEGACY_ROUTE)
            && !$this->bindPayPalReference($marked, $mark, self::LEGACY_ROUTE)
        ) {
            $this->log('Renewal held: order ' . $orderIdString . ' could not be marked for its charge', Log::WARNING);

            return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        }

        // The run is back although a request had no answer: staff released it as not paid. PayPal is
        // asked for a payment under the order's invoice number before anything is sent again.
        if ($unanswered && $this->getPayPalNvp()->isConfigured()) {
            $earlier = $this->settleUnansweredAgreement($order);

            if ($earlier !== null) {
                if ($row !== null && $earlier[0] !== 'no_response') {
                    $this->bindPayPalReference($marked, ['legacy_charge_open' => ''], self::LEGACY_ROUTE);
                }

                return $earlier;
            }

            // A payment sent moments ago may not be listed yet, so an empty lookup frees the order
            // only once the request is old enough, and the new request is stamped before it is sent.
            // A request with no time on record is given the full wait from now.
            $openedAt = (int) ($held['legacy_opened_at'] ?? 0);

            if ($openedAt <= 0 && $row !== null) {
                $this->bindPayPalReference($marked, ['legacy_charge_open' => $orderIdString, 'legacy_opened_at' => time()], self::LEGACY_ROUTE);
            }

            if (
                $openedAt <= 0
                || time() - $openedAt < self::LOOKUP_WAIT
                || ($row !== null && !$this->bindPayPalReference($marked, ['legacy_charge_open' => $orderIdString, 'legacy_opened_at' => time()], self::LEGACY_ROUTE))
            ) {
                $this->log('Renewal held: PayPal lists no payment for order ' . $orderIdString . ' yet', Log::WARNING);

                return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
            }

            // PayPal holds no payment for this order, so this is a first request again.
            $unanswered = false;
        }

        $outcome = $this->renewViaOrdersApi($baid, $order, $vault, $unanswered);

        // A saved payment method has no NVP route.
        if ($vault) {
            return $outcome ?? ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        }

        // The second route is a second request to PayPal: it is not taken while the first has no answer.
        $outcome ??= $unanswered
            ? ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []]
            : $this->renewViaNvpReference($baid, $subscription, $order);

        // Only an answered request frees the order: an unanswered one may have moved money.
        if ($row !== null && ($outcome[0] ?? '') !== 'no_response') {
            $this->bindPayPalReference($marked, ['legacy_charge_open' => ''], self::LEGACY_ROUTE);
        }

        return $outcome;
    }

    /**
     * Looks up what PayPal holds under the invoice number of a renewal order whose agreement request
     * had no answer. A completed payment at the order's amount and currency settles the order. Any
     * other payment that was not refused, or an unreadable answer, keeps the renewal held, and null
     * means PayPal lists none.
     *
     * @return  array{0: string, 1: ?string, 2: array<string, mixed>}|null
     */
    private function settleUnansweredAgreement(object $order): ?array
    {
        $held          = ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        $orderIdString = (string) ($order->order_id ?? '');

        try {
            $orderTable = Factory::getApplication()->bootComponent('com_j2commerce')->getMVCFactory()->createTable('Order', 'Administrator');

            if (!$orderTable->load(['order_id' => $orderIdString])) {
                return $held;
            }

            $createdOn = trim((string) ($orderTable->created_on ?? ''));
            $created   = $createdOn !== '' ? strtotime($createdOn . ' UTC') : false;
            $found     = $this->getPayPalNvp()->findByInvoice(
                ($orderTable->invoice_prefix ?? '') . $orderIdString,
                // A day before the order was written covers any clock difference; a date that cannot be read searches a year back.
                ($created !== false && $created > 0 ? $created : time() - 365 * 86400) - 86400
            );
        } catch (\Throwable $e) {
            $this->log('Renewal lookup exception for order ' . $orderIdString . ': ' . $e->getMessage(), Log::ERROR);

            return $held;
        }

        if (!PayPalNvpClient::isSuccess($found) || (int) ($found['_http_status'] ?? 200) >= 500) {
            $this->log('Renewal held: PayPal did not answer the lookup for order ' . $orderIdString, Log::WARNING);

            return [$held[0], $held[1], ['gateway_response' => $found]];
        }

        $unsettled        = false;
        $paid             = [];
        $expected         = CurrencyHelper::gatewayAmount($orderTable);
        $expectedCurrency = $this->getCurrency($orderTable);

        for ($n = 0; isset($found['L_TRANSACTIONID' . $n]); $n++) {
            $amount = (float) ($found['L_AMT' . $n] ?? 0);
            $state  = strtoupper((string) ($found['L_STATUS' . $n] ?? ''));

            // A refund is listed with a negative amount: money came in and went back, which staff settle.
            // So is a row without an amount, unless its status names a refusal.
            if ($amount <= 0) {
                $unsettled = $unsettled || $amount < 0 || !\in_array($state, ['DENIED', 'DECLINED', 'FAILED', 'EXPIRED', 'VOIDED'], true);

                continue;
            }

            if (\in_array($state, ['COMPLETED', 'COMPLETED-FUNDS-HELD'], true)) {
                $transId  = (string) $found['L_TRANSACTIONID' . $n];
                $currency = strtoupper((string) ($found['L_CURRENCYCODE' . $n] ?? ''));

                $matches  = $currency === strtoupper($expectedCurrency) && PayPalCurrencyHelper::sameAmount($amount, $expected, $expectedCurrency);

                // The row answers no request of this run, so it pays the order only at the order's own
                // amount and currency, under a payment id no other order has used.
                if ($matches && $transId !== '' && !$this->isChargedToAnotherOrder($transId, (int) $orderTable->j2commerce_order_id)) {
                    $paid[] = [$transId, $amount, $currency];

                    continue;
                }

                $matches || $this->flagRenewalAmountMismatch($orderIdString, $amount, $currency, $expected, $expectedCurrency);
            }

            // Only a status naming a refusal leaves the order without a payment, as holdNvpRenewal() reads it.
            $unsettled = $unsettled || !\in_array($state, ['DENIED', 'DECLINED', 'FAILED', 'EXPIRED', 'VOIDED'], true);
        }

        if ($paid !== [] && !$unsettled) {
            [$transId, $amount, $currency] = $paid[0];
            $advanced                      = false;

            // A second payment under the same invoice number is named on the order for staff, and
            // put on its ledger so the order view can give it back.
            foreach (\array_slice($paid, 1) as [$extraId, $extraAmount, $extraCurrency]) {
                $this->log('Renewal order ' . $orderIdString . ' has a further PayPal payment ' . $extraId . ' - manual review required', Log::ERROR);
                PayPalOrderStates::addHistoryOnce(
                    $this->getDatabase(),
                    $orderTable,
                    Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_RENEWAL_CAPTURE_NOT_HELD', $extraId)
                );

                // Not on the ledger yet: the renewal waits, and the next run lists both payments again.
                if ($this->recordSaleOnce($orderIdString, (int) $orderTable->j2commerce_order_id, ['id' => $extraId, 'amount' => $extraAmount, 'currency' => $extraCurrency]) === null) {
                    return $held;
                }
            }

            if (!$this->finalizeRenewalOrder($order, $transId, $amount, $currency, [], 'renewal_nvp', 'NVP TransactionSearch', $advanced)) {
                return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), ['transaction_id' => $transId]];
            }

            return ['success', null, ['transaction_id' => $transId] + ($advanced ? ['schedule_advanced' => true] : [])];
        }

        if ($unsettled) {
            // A completed payment held back with the others is named for staff as well.
            foreach ($paid as [$heldId]) {
                PayPalOrderStates::addHistoryOnce($this->getDatabase(), $orderTable, Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_RENEWAL_CAPTURE_NOT_HELD', $heldId));
            }

            $this->log('Renewal held: PayPal lists a payment staff must check for order ' . $orderIdString, Log::WARNING);

            return $held;
        }

        return null;
    }

    /**
     * The answer for a renewal order that holds a payment already, from its row
     * (j2commerce_order_id, transaction_id, transaction_status, order_state_id, order_params). Null when it holds none.
     *
     * @return  array{0: string, 1: ?string, 2: array<string, mixed>}|null
     */
    private function paidBefore(object $row): ?array
    {
        if ((string) $row->transaction_id !== '') {
            $confirmed = PayPalOrderStates::resolve($this->params, PayPalOrderStates::CONFIRMED);
            $txStatus  = strtoupper((string) $row->transaction_status);

            if (($confirmed > 0 && (int) $row->order_state_id === $confirmed) || \in_array($txStatus, ['COMPLETED', 'PENDING'], true)) {
                // Whoever settled the order ran AfterPayment; its stamp on the order says the period was added.
                $counted = $txStatus !== 'PENDING'
                    && (new \Joomla\Registry\Registry((string) ($row->order_params ?? '')))->get('renewal_advanced', false) === true;

                return ['success', null, ['transaction_id' => (string) $row->transaction_id]
                    + ($txStatus === 'PENDING' ? ['pending' => true] : [])
                    + ($counted ? ['schedule_advanced' => true] : [])];
            }
        }

        // The ledger is written before the order is stored, so a failed store leaves an empty transaction_id but a charge row.
        // A payment PayPal denied left its row too: that one is no payment.
        if ((int) $row->j2commerce_order_id > 0 && strtoupper((string) $row->transaction_status) !== 'DENIED') {
            try {
                foreach (OrderTransactionHelper::getCharges((int) $row->j2commerce_order_id) as $charge) {
                    if ($charge->type === 'DEBIT' && (string) $charge->gateway_txn_id !== '') {
                        return ['success', null, ['transaction_id' => (string) $charge->gateway_txn_id]];
                    }
                }
            } catch (\Throwable $e) {
                $this->log('Renewal ledger prior-state check failed: ' . $e->getMessage(), Log::ERROR);

                return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
            }
        }

        return null;
    }

    /** Whether the request that stored a renewal payment has also added its period. Waits a moment for it to finish. */
    private function renewalCounted(string $orderIdString): bool
    {
        $db = $this->getDatabase();

        for ($try = 0; $try < 6; $try++) {
            $params = (string) $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName('order_params'))
                    ->from($db->quoteName('#__j2commerce_orders'))
                    ->where($db->quoteName('order_id') . ' = :orderId')
                    ->bind(':orderId', $orderIdString)
            )->loadResult();

            if ((new \Joomla\Registry\Registry($params))->get('renewal_advanced', false) === true) {
                return true;
            }

            usleep(500000);
        }

        return false;
    }

    /** A paid amount or currency that differs from what was sent is logged and noted on the order; the money moved, so the order is still finalized. */
    private function flagRenewalAmountMismatch(string $orderIdString, float $paid, string $paidCurrency, float $expected, string $expectedCurrency): void
    {
        $paidCurrency = strtoupper($paidCurrency);

        if ($paidCurrency === strtoupper($expectedCurrency) && PayPalCurrencyHelper::sameAmount($paid, $expected, $expectedCurrency)) {
            return;
        }

        $captured = $paid . ' ' . $paidCurrency;
        $sent     = PayPalCurrencyHelper::format($expected, $expectedCurrency) . ' ' . strtoupper($expectedCurrency);

        $this->log('Renewal amount mismatch on order ' . $orderIdString . ': paid ' . $captured . ', sent ' . $sent . ' - manual review required', Log::ERROR);

        try {
            $orderTable = Factory::getApplication()->bootComponent('com_j2commerce')->getMVCFactory()->createTable('Order', 'Administrator');

            if ($orderTable->load(['order_id' => $orderIdString])) {
                PayPalOrderStates::addHistoryOnce(
                    $this->getDatabase(),
                    $orderTable,
                    Text::sprintf('COM_J2COMMERCE_ORDER_HISTORY_PAYMENT_MISMATCH', $captured, $sent)
                );
            }
        } catch (\Throwable $e) {
            $this->log('Renewal amount mismatch note failed for order ' . $orderIdString . ': ' . $e->getMessage(), Log::ERROR);
        }
    }

    /**
     * @return  array{0: string, 1: ?string, 2: array<string, mixed>}|null  null = let NVP try instead
     */
    private function renewViaOrdersApi(string $baid, object $order, bool $vault = false, bool $unanswered = false): ?array
    {
        $sandbox = (bool) (int) $this->params->get('sandbox', 0);
        $keys    = $sandbox ? ['sandbox_client_id', 'sandbox_client_secret'] : ['client_id', 'client_secret'];

        if ((string) $this->params->get($keys[0], '') === '' || (string) $this->params->get($keys[1], '') === '') {
            return null;
        }

        $nvpAvailable = !$vault && $this->getPayPalNvp()->isConfigured();

        try {
            $orderTable = Factory::getApplication()
                ->bootComponent('com_j2commerce')
                ->getMVCFactory()
                ->createTable('Order', 'Administrator');

            $orderIdString = (string) ($order->order_id ?? '');

            if (!$orderTable->load(['order_id' => $orderIdString])) {
                return null;
            }

            $currency = $this->getCurrency($orderTable);

            if (!PayPalCurrencyHelper::isValid($currency)) {
                $this->log('Orders API renewal skipped: invalid currency "' . $currency . '" on order ' . $orderIdString, Log::DEBUG);

                return null;
            }

            $payload = $this->buildOrderData($orderTable, $orderIdString, $currency);
            // Nothing has been sent yet, so an auth failure here is safe to hand to NVP.
            $this->getPayPalClient()->getAccessToken();
        } catch (\Throwable $e) {
            $this->log('Orders API renewal not attempted: ' . $e->getMessage(), Log::WARNING);

            return null;
        }

        // A renewal order starts as a copy of another order's details. Its own references are written
        // before the charge, so a capture whose answer is lost can still be matched to this order.
        // The attempt number is the order's own too: the buyer's checkout repeats this request with it.
        $stored  = PayPalOrderStates::details((string) ($orderTable->transaction_details ?? ''));
        $attempt = (int) ($stored['vault_attempt'] ?? 0);
        // A charge the buyer's checkout left unanswered is repeated exactly as it was sent.
        $wasOpen = $vault && (string) ($stored['vault_charge_open'] ?? '') === $orderIdString;
        $byBuyer = $wasOpen && (string) ($stored['vault_charge_by'] ?? '') === 'buyer';

        if ($vault && !$this->bindPayPalReference($orderTable, [
            'paypal_order_id'   => '',
            'capture_id'        => '',
            'paypal_vault_id'   => $baid,
            'vault_charge_open' => $orderIdString,
            'vault_charge_by'   => $byBuyer ? 'buyer' : 'store',
        ] + ($wasOpen ? [] : ['vault_opened_at' => time()]), $baid)) {
            $this->log('Orders API renewal not attempted: order ' . $orderIdString . ' could not be marked', Log::ERROR);

            return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        }

        // The number the order holds once it is marked: an attempt may have been closed since it was read.
        // A mark that is no longer this request's belongs to a newer attempt: nothing is sent.
        $attempt = $vault ? $this->storedAttempt($orderTable, $baid) : $attempt;

        if ($attempt === null) {
            $this->log('Orders API renewal not attempted: order ' . $orderIdString . ' was marked by another request', Log::ERROR);

            return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        }

        try {
            $result = $vault
                ? $this->getPayPalOrders()->chargeVaultToken($baid, $payload, $byBuyer, $attempt)
                : $this->getPayPalOrders()->chargeBillingAgreement($baid, $payload);
        } catch (\Throwable $e) {
            $this->log('Orders API renewal exception: ' . $e->getMessage(), Log::ERROR);

            return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        }

        $status  = (int) $result['status'];
        $body    = $result['body'];
        $issue   = (string) ($body['details'][0]['issue'] ?? $body['name'] ?? '');
        $debugId = (string) ($body['debug_id'] ?? '');

        if ($status >= 200 && $status < 300) {
            $capture = $body['purchase_units'][0]['payments']['captures'][0] ?? null;
            $capId   = (string) ($capture['id'] ?? '');
            $capStat = (string) ($capture['status'] ?? '');

            if ($capId === '') {
                $this->log('Orders API renewal: no capture in response, order ' . $orderIdString . ' debug_id ' . $debugId, Log::ERROR);

                return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
            }

            if (\in_array($capStat, ['DECLINED', 'FAILED'], true)) {
                $this->log('Orders API renewal capture ' . $capStat . ', order ' . $orderIdString . ' capture ' . $capId, Log::ERROR);
                $vault && $this->bindPayPalReference($orderTable, [
                    'vault_charge_open' => '',
                    'vault_attempt'     => $attempt + 1,
                    'vault_refused'     => [(string) ($body['id'] ?? '')],
                ], '', $attempt);

                return ['failed', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
            }

            $capAmount     = (float) ($capture['amount']['value'] ?? 0);
            $capCurrency   = (string) ($capture['amount']['currency_code'] ?? $currency);
            $pendingReason = (string) ($capture['status_details']['reason'] ?? '');
            $summary       = [
                'id'             => $body['id'] ?? null,
                'status'         => $body['status'] ?? null,
                'capture_id'     => $capId,
                'capture_status' => $capStat,
                'debug_id'       => $debugId ?: null,
            ];

            $this->flagRenewalAmountMismatch($orderIdString, $capAmount, $capCurrency, (float) $payload['total'], $currency);

            // Anything but a settled capture is held, never confirmed: the subscription advances on
            // 'success', but the order stays awaiting payment until the capture webhook settles or demotes it.
            if ($capStat !== 'COMPLETED' || ($body['status'] ?? '') !== 'COMPLETED') {
                $this->recordLedgerCharge($orderIdString, $capId, $capAmount, $capCurrency);

                $held = $this->recordUnsettledPayment(
                    $orderTable,
                    $capId,
                    $capStat,
                    ['paypal_order_id' => $body['id'] ?? null, 'capture_id' => $capId, 'pending_reason' => $pendingReason ?: null],
                    'capture_id'
                );

                if (empty($held['pending']) && empty($held['success'])) {
                    $this->log('Orders API renewal capture ' . $capId . ' (' . $capStat . ') could not be held on order ' . $orderIdString, Log::ERROR);
                    PayPalOrderStates::addHistoryOnce(
                        $this->getDatabase(),
                        $orderTable,
                        Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_RENEWAL_CAPTURE_NOT_HELD', $capId)
                    );
                }

                // The capture notice settled the order while this request ran: it adds the period.
                if (!empty($held['success'])) {
                    return $this->renewalCounted($orderIdString)
                        ? ['success', null, ['transaction_id' => $capId, 'gateway_response' => $summary, 'schedule_advanced' => true]]
                        : ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), ['transaction_id' => $capId, 'gateway_response' => $summary]];
                }

                return ['success', null, ['pending' => true, 'transaction_id' => $capId, 'gateway_response' => $summary]];
            }

            $advanced = false;

            // PayPal has the money but the order does not show it: a person has to look, and no period is added.
            if (!$this->finalizeRenewalOrder(
                $order,
                $capId,
                $capAmount,
                $capCurrency,
                ['paypal_order_id' => $body['id'] ?? null, 'pending_reason' => $pendingReason ?: null],
                $vault ? 'renewal_vault' : 'renewal_orders_api',
                $vault ? 'Orders API saved payment method capture' : 'Orders API BAID capture',
                $advanced
            )) {
                return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), ['transaction_id' => $capId, 'gateway_response' => $summary]];
            }

            return ['success', null, ['transaction_id' => $capId, 'gateway_response' => $summary] + ($advanced ? ['schedule_advanced' => true] : [])];
        }

        $this->log('Orders API renewal HTTP ' . $status . ' issue ' . $issue . ' debug_id ' . $debugId . ' order ' . $orderIdString, Log::ERROR);

        // A refusal that followed a server error on the same request says nothing about the first try.
        if (!empty($result['uncertain'])) {
            return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        }

        if ($issue === 'AGREEMENT_ALREADY_CANCELLED') {
            $vault && $this->bindPayPalReference($orderTable, ['vault_charge_open' => '', 'vault_attempt' => $attempt + 1], '', $attempt);

            return ['failed', $vault ? 'The saved PayPal payment method was cancelled.' : 'PayPal billing agreement ' . $baid . ' was cancelled.', ['agreement_canceled' => true]];
        }

        if ($issue === 'DUPLICATE_INVOICE_ID') {
            $this->log('Renewal rejected as a duplicate invoice: a payment may already exist at PayPal for invoice ' . $payload['invoice_id'] . ' - reconcile manually', Log::ERROR);
            PayPalOrderStates::addHistoryOnce(
                $this->getDatabase(),
                $orderTable,
                Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_RENEWAL_DUPLICATE_INVOICE', $payload['invoice_id'])
            );

            return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        }

        // 0 / 3xx / 409 / 429 / 5xx, an in-flight duplicate request, and a refusal that followed a
        // server error on the same request: PayPal may have charged, so NVP must not be tried.
        if ($status < 400 || $status === 409 || $status === 429 || $status >= 500 || !empty($result['uncertain']) || $issue === 'ORDER_ALREADY_CAPTURED' || str_contains($issue, 'PREVIOUS_REQUEST') || str_contains($issue, 'IN_PROGRESS')) {
            return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        }

        // A repeat of an unanswered charge is closed only by PayPal's verdict on the payment itself:
        // an error about the request (401, 403, a validation error) says nothing about the first one.
        // The same holds for an agreement request that was never answered.
        if (($wasOpen || $unanswered) && !\in_array($issue, self::TERMINAL_REFUSALS, true)) {
            return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        }

        // PayPal refused: nothing is outstanding on this order, and the next try is a new request.
        $vault && $this->bindPayPalReference($orderTable, ['vault_charge_open' => '', 'vault_attempt' => $attempt + 1], '', $attempt);

        $declined = ['INSTRUMENT_DECLINED', 'PAYMENT_SOURCE_DECLINED_BY_PROCESSOR', 'TRANSACTION_REFUSED', 'PAYER_ACTION_REQUIRED'];

        if (\in_array($issue, $declined, true)) {
            return ['failed', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), ['gateway_response' => ['issue' => $issue, 'debug_id' => $debugId ?: null]]];
        }

        if ($vault) {
            return ['failed', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), ['gateway_response' => ['issue' => $issue ?: 'HTTP ' . $status, 'debug_id' => $debugId ?: null]]];
        }

        // Any other rejection happened before a charge could exist, so NVP may try.
        return $nvpAvailable
            ? null
            : ['failed', 'PayPal rejected billing agreement ' . $baid . ' (' . ($issue ?: 'HTTP ' . $status) . ') and NVP credentials are not configured for a fallback.', []];
    }

    private function getOrderItemNames(string $orderIdString): string
    {
        if ($orderIdString === '') {
            return '';
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('orderitem_name'))
            ->from($db->quoteName('#__j2commerce_orderitems'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->order($db->quoteName('j2commerce_orderitem_id'))
            ->bind(':orderId', $orderIdString);

        return implode(', ', array_filter(array_map('trim', $db->setQuery($query)->loadColumn() ?: [])));
    }

    /**
     * Coupon and voucher limits for an order a buyer placed. A renewal order the subscription app
     * made carries its discount by the product's own setting, so the limits are not applied to it.
     */
    private function blocksCheckoutPlacement(object $orderTable): ?string
    {
        return (int) ($orderTable->subscription_id ?? 0) > 0 ? null : RedemptionHelper::blocksPlacement($orderTable);
    }

    private function isChargedToAnotherOrder(string $txnId, int $orderPk, bool $orCounted = true): bool
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_ordertransactions'))
            ->where($db->quoteName('gateway_txn_id') . ' = :txnId')
            ->where($db->quoteName('order_id') . ' <> :orderPk')
            ->bind(':txnId', $txnId)
            ->bind(':orderPk', $orderPk, ParameterType::INTEGER);

        // A sale the renewal notification counted has been used too, though it sits on no order.
        return (int) $db->setQuery($query)->loadResult() > 0 || ($orCounted && $this->getPayPalWebhooks()->isSaleCounted($txnId));
    }

    /**
     * Puts a sale on this order's ledger unless another order holds it, one request at a time per sale.
     * True when recorded, false when it is another order's, null when the lock was not had or the
     * write did not land.
     *
     * @param array{id: string, amount: float, currency: string} $payment
     */
    private function recordSaleOnce(string $orderIdString, int $orderPk, array $payment): ?bool
    {
        $locks = RedemptionHelper::acquireLocks(['ps:' . md5($payment['id'])]);

        if ($locks === null) {
            return null;
        }

        try {
            if ($this->isChargedToAnotherOrder($payment['id'], $orderPk)) {
                return false;
            }

            $this->recordLedgerCharge($orderIdString, $payment['id'], $payment['amount'], $payment['currency']);

            // A write that did not land leaves the sale unrecorded, so it is not reported as recorded.
            return \in_array($payment['id'], array_column(OrderTransactionHelper::getCharges($orderPk), 'gateway_txn_id'), true) ? true : null;
        } finally {
            RedemptionHelper::releaseLocks($locks);
        }
    }

    /** Ledger charge for a payment taken outside the Orders v2 capture, so the order view can refund it. Dedupes on the id. */
    private function recordLedgerCharge(string $orderIdString, string $txnId, float $amount, string $currency): void
    {
        if ($orderIdString === '' || $txnId === '' || $amount <= 0 || $currency === '') {
            return;
        }

        try {
            $db      = $this->getDatabase();
            $orderPk = (int) $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName('j2commerce_order_id'))
                    ->from($db->quoteName('#__j2commerce_orders'))
                    ->where($db->quoteName('order_id') . ' = :orderId')
                    ->bind(':orderId', $orderIdString)
            )->loadResult();

            if ($orderPk > 0) {
                OrderTransactionHelper::addCharge($orderPk, $this->_name, $txnId, $amount, strtoupper($currency), promote: false);
            }
        } catch (\Throwable $e) {
            $this->log('Ledger charge not recorded for order ' . $orderIdString . ': ' . $e->getMessage(), Log::ERROR);
        }
    }

    /** @param array<string, mixed> $details */
    private function finalizeRenewalOrder(object $order, string $transactionId, float $amount, string $currency, array $details, string $type, string $label, bool &$advanced = false): bool
    {
        $advanced = false;

        try {
            $orderTable = Factory::getApplication()
                ->bootComponent('com_j2commerce')
                ->getMVCFactory()
                ->createTable('Order', 'Administrator');

            if (!$orderTable->load(['order_id' => (string) ($order->order_id ?? '')])) {
                $this->log('finalizeRenewalOrder: order ' . ($order->order_id ?? '') . ' not found for payment ' . $transactionId, Log::ERROR);

                return false;
            }

            $this->recordLedgerCharge((string) $orderTable->order_id, $transactionId, $amount, $currency);

            // A settled or refunded order is never rewritten by a later payment; staff see the payment instead.
            $confirmedId = PayPalOrderStates::resolve($this->params, PayPalOrderStates::CONFIRMED);
            $settled     = ($confirmedId > 0 && (int) $orderTable->order_state_id === $confirmedId)
                || strtoupper((string) ($orderTable->transaction_status ?? '')) === 'COMPLETED';

            // A settled order with no payment id was confirmed ahead of its payment: this payment is its own.
            $settledBy = (string) ($orderTable->transaction_id ?? '');

            if ((float) ($orderTable->order_refund ?? 0) > 0 || ($settled && $settledBy !== '' && $settledBy !== $transactionId)) {
                $this->log('finalizeRenewalOrder: order ' . $orderTable->order_id . ' is already settled or refunded; payment ' . $transactionId . ' not applied', Log::ERROR);
                PayPalOrderStates::addHistoryOnce(
                    $this->getDatabase(),
                    $orderTable,
                    Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_RENEWAL_PAYMENT_NOT_APPLIED', $transactionId)
                );

                return false;
            }

            // The capture notice has stored this same payment already. The order is not written a
            // second time. Whoever stored it runs AfterPayment, which adds the period to the schedule.
            if ($settled && $settledBy === $transactionId) {
                return $advanced = $this->storedPaymentCounted($orderTable, $transactionId);
            }

            $db      = $this->getDatabase();
            $orderPk = (int) $orderTable->j2commerce_order_id;
            $prior   = (string) ($orderTable->transaction_status ?? '');
            $write   = function () use ($orderTable, $orderPk, $transactionId, $details, $type): bool {
                if (!$orderTable->load($orderPk)) {
                    return false;
                }

                $orderTable->transaction_id     = $transactionId;
                $orderTable->transaction_status = 'Completed';
                $orderTable->orderpayment_type  = $this->_name;

                $this->applyConfirmedState($orderTable, PayPalOrderStates::resolve($this->params, PayPalOrderStates::CONFIRMED));

                $orderTable->transaction_details = json_encode(['transaction_id' => $transactionId] + $details + [
                    'type'         => $type,
                    'completed_at' => date('Y-m-d H:i:s'),
                ]);

                return TableSaveHelper::store($orderTable, 'paypal.' . $type);
            };

            // The capture notice may settle this order at the same moment. One of the two owns the
            // settlement, so the order is written once and one period is added to the schedule.
            $claim = PayPalOrderStates::claimSettlement($db, $orderPk, $this->params);

            if ($claim !== null) {
                $outcome = PayPalOrderStates::storeUnderClaim($db, $orderPk, $claim, $prior, $write);

                // Another request took the settlement over; until it has stored the order nothing says the payment shows.
                if ($outcome === 'lost') {
                    $this->log('finalizeRenewalOrder: settlement of order ' . $orderTable->order_id . ' was taken over; payment ' . $transactionId . ' has to be checked', Log::ERROR);

                    return false;
                }

                if ($outcome !== 'stored') {
                    $this->log('finalizeRenewalOrder: order ' . $orderTable->order_id . ' not stored after payment ' . $transactionId, Log::ERROR);

                    return false;
                }
            } else {
                if (!$orderTable->load($orderPk)) {
                    return false;
                }

                $owner  = (string) ($orderTable->transaction_id ?? '');
                $status = strtoupper((string) ($orderTable->transaction_status ?? ''));

                // The capture notice has just stored this same payment; it runs AfterPayment, which adds the period.
                if ($status === 'COMPLETED' && $owner === $transactionId) {
                    return $advanced = $this->storedPaymentCounted($orderTable, $transactionId);
                }

                // Another request is still settling this order: nothing says yet that the payment shows.
                if ($status !== 'COMPLETED' && PayPalOrderStates::isSettledOrSettling($status)) {
                    $this->log('finalizeRenewalOrder: order ' . $orderTable->order_id . ' is being settled by another request; payment ' . $transactionId . ' has to be checked', Log::ERROR);

                    return false;
                }

                // Only an order confirmed ahead of its payment, with no payment on it, is written without a
                // claim. The row is held from the check to the write, so an order cancelled or paid
                // otherwise during the PayPal call keeps its state.
                $db->transactionStart();

                try {
                    $locked = $db->setQuery(
                        'SELECT ' . implode(', ', $db->quoteName(['order_state_id', 'transaction_id', 'order_refund']))
                        . ' FROM ' . $db->quoteName('#__j2commerce_orders')
                        . ' WHERE ' . $db->quoteName('j2commerce_order_id') . ' = ' . $orderPk . ' FOR UPDATE'
                    )->loadObject();
                    $usable = $locked !== null
                        && $confirmedId > 0
                        && (int) $locked->order_state_id === $confirmedId
                        && (string) ($locked->transaction_id ?? '') === ''
                        && (float) ($locked->order_refund ?? 0) <= 0;
                    $stored = $usable && $write();

                    $stored ? $db->transactionCommit() : $db->transactionRollback();
                } catch (\Throwable $e) {
                    $db->transactionRollback();

                    throw $e;
                }

                if (!$usable) {
                    $this->log('finalizeRenewalOrder: order ' . $orderTable->order_id . ' changed during the payment; payment ' . $transactionId . ' not applied', Log::ERROR);
                    PayPalOrderStates::addHistoryOnce(
                        $db,
                        $orderTable,
                        Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_RENEWAL_PAYMENT_NOT_APPLIED', $transactionId)
                    );

                    return false;
                }

                if (!$stored) {
                    $this->log('finalizeRenewalOrder: order ' . $orderTable->order_id . ' not stored after payment ' . $transactionId, Log::ERROR);

                    return false;
                }
            }

            OrderHistoryHelper::add(
                orderId: (string) $orderTable->order_id,
                comment: Text::sprintf(
                    'COM_J2COMMERCE_ORDER_HISTORY_PAYMENT_RECEIVED',
                    Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL')
                ) . ' (' . $label . ' ' . $transactionId . ')',
                orderStateId: (int) $orderTable->order_state_id,
            );

            return true;
        } catch (\Throwable $e) {
            $this->log('finalizeRenewalOrder exception for payment ' . $transactionId . ': ' . $e->getMessage(), Log::ERROR);

            return false;
        }
    }

    /**
     * Modern REST Subscriptions API renewal — for subs created post-migration.
     * Wraps the existing PayPalSubscriptions::captureRenewalPayment() shape so
     * onProcessRenewalPayment can route uniformly.
     *
     * @return  array{0: string, 1: ?string, 2: array<string, mixed>}  [status, error, extra]
     */
    private function renewViaModernSubscriptionsApi(string $paypalSubId, object $subscription, object $order): array
    {
        $held          = ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        $orderIdString = (string) ($order->order_id ?? '');
        $marked        = null;

        try {
            $orderTable = Factory::getApplication()->bootComponent('com_j2commerce')->getMVCFactory()->createTable('Order', 'Administrator');

            if ($orderIdString !== '' && $orderTable->load(['order_id' => $orderIdString])) {
                // An order that holds a payment is not captured again, and a capture without a final
                // answer is looked up before another one is sent.
                $earlier = $this->paidBefore($orderTable) ?? $this->settleAcceptedPlanCapture($paypalSubId, $orderTable, $order);

                if ($earlier !== null) {
                    return $earlier;
                }

                // Marked before the capture is sent, so an answer that never arrives is looked up too.
                $mark = ['plan_capture_open' => $orderIdString, 'plan_capture_at' => time(), 'plan_capture_sale' => '', 'plan_capture_plan' => $paypalSubId];

                if (!$this->bindPayPalReference($orderTable, $mark, self::LEGACY_ROUTE)) {
                    $this->log('Renewal held: the plan capture could not be marked on order ' . $orderIdString, Log::ERROR);

                    return $held;
                }

                $marked = $orderTable;
            }

            $outcome = $this->getPayPalSubscriptions()->captureRenewalPayment($subscription, $order, $paypalSubId);
        } catch (\Throwable $e) {
            $this->log('Modern subscription capture exception: ' . $e->getMessage(), Log::ERROR);

            return $held;
        }

        $extra  = ['gateway_response' => $outcome['gateway_response'] ?? null, 'transaction_id' => $outcome['transaction_id'] ?? null];
        $status = (string) ($outcome['status'] ?? 'failed');

        if ($status === 'success') {
            $saleId = (string) ($outcome['transaction_id'] ?? '');
            // The sale notification counts the same sale; whichever comes first moves the schedule.
            $locks = $saleId === '' ? [] : RedemptionHelper::acquireLocks(['ps:' . md5($saleId)]);

            try {
                if ($locks === null || ($saleId !== '' && $this->getPayPalWebhooks()->isSaleCounted($saleId))) {
                    $extra['schedule_advanced'] = true;
                } elseif ($saleId !== '') {
                    $this->getPayPalWebhooks()->recordCountedSale($saleId);
                }

                $this->recordLedgerCharge(
                    $orderIdString,
                    $saleId,
                    CurrencyHelper::convertForOrder((float) ($order->order_total ?? 0), $order),
                    $this->getCurrency($order)
                );
            } finally {
                RedemptionHelper::releaseLocks($locks ?? []);
            }
        }

        // PayPal accepted the capture without naming a completed payment: staff find the reference on
        // the order, and a payment PayPal did name is theirs to count, not the sale notification's.
        if (!empty($outcome['accepted'])) {
            $heldSale = (string) ($outcome['transaction_id'] ?? '');
            $locks    = $heldSale === '' ? [] : RedemptionHelper::acquireLocks(['ps:' . md5($heldSale)]);

            try {
                if ($locks !== null && $heldSale !== '' && !$this->getPayPalWebhooks()->isSaleCounted($heldSale)) {
                    $this->getPayPalWebhooks()->recordCountedSale($heldSale);

                    // Named on the mark only when this request counted it: the next run waits for that payment.
                    if ($marked !== null && !$this->bindPayPalReference($marked, ['plan_capture_sale' => $heldSale], self::LEGACY_ROUTE)) {
                        $this->log('Plan payment ' . $heldSale . ' not named on the mark of order ' . $orderIdString, Log::ERROR);
                    }
                }
            } catch (\Throwable $e) {
                $this->log('Plan payment ' . $heldSale . ' not counted for order ' . $orderIdString . ': ' . $e->getMessage(), Log::ERROR);
            } finally {
                RedemptionHelper::releaseLocks($locks ?? []);
            }

            PayPalOrderStates::addHistoryOnce(
                $this->getDatabase(),
                (object) ['order_id' => $orderIdString, 'order_state_id' => (int) ($order->order_state_id ?? 0)],
                Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_RENEWAL_CAPTURE_NOT_HELD', $heldSale ?: $paypalSubId)
            );
        }

        // A final answer closes the mark; without one it stays for the next run's lookup.
        if ($marked !== null && \in_array($status, ['success', 'failed'], true) && !$this->bindPayPalReference($marked, ['plan_capture_open' => ''], self::LEGACY_ROUTE)) {
            $this->log('Plan capture mark not cleared on order ' . $orderIdString, Log::WARNING);
        }

        return [$status, isset($outcome['error']) ? (string) $outcome['error'] : null, $extra];
    }

    /** The plan capture lookup for an order that is about to be charged on another route. */
    private function settleOpenPlanCapture(object $order): ?array
    {
        try {
            $orderTable = Factory::getApplication()->bootComponent('com_j2commerce')->getMVCFactory()->createTable('Order', 'Administrator');

            return $orderTable->load(['order_id' => (string) ($order->order_id ?? '')]) ? $this->settleAcceptedPlanCapture('', $orderTable, $order) : null;
        } catch (\Throwable $e) {
            $this->log('Plan capture lookup exception for order ' . ($order->order_id ?? '') . ': ' . $e->getMessage(), Log::ERROR);

            return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        }
    }

    /**
     * What became of a plan capture that has no final answer on the order. Null when no such
     * capture is open, or when another charge may be sent.
     *
     * @return  array{0: string, 1: ?string, 2: array<string, mixed>}|null
     */
    private function settleAcceptedPlanCapture(string $paypalSubId, object $orderTable, object $order): ?array
    {
        $held          = ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), []];
        $orderIdString = (string) $orderTable->order_id;
        $details       = PayPalOrderStates::details((string) ($orderTable->transaction_details ?? ''));

        if ($orderIdString === '' || (string) ($details['plan_capture_open'] ?? '') !== $orderIdString) {
            return null;
        }

        $planId = (string) ($details['plan_capture_plan'] ?? '') ?: $paypalSubId;
        $since  = (int) ($details['plan_capture_at'] ?? 0);
        $named  = (string) ($details['plan_capture_sale'] ?? '');
        $sales  = $planId === '' ? null : $this->getPayPalSubscriptions()->listTransactions($planId, $since);

        if ($sales === null) {
            $this->log('Renewal held: PayPal did not list the plan payments for order ' . $orderIdString, Log::WARNING);

            return $held;
        }

        $orderPk          = (int) $orderTable->j2commerce_order_id;
        $expected         = CurrencyHelper::gatewayAmount($orderTable);
        $expectedCurrency = strtoupper($this->getCurrency($orderTable));
        $paid             = null;
        $unsettled        = false;
        $refused          = false;
        $namedListed      = false;

        foreach ($sales as $sale) {
            $saleId      = (string) ($sale['id'] ?? '');
            $state       = strtoupper((string) ($sale['status'] ?? ''));
            $amount      = (float) ($sale['amount_with_breakdown']['gross_amount']['value'] ?? 0);
            $currency    = strtoupper((string) ($sale['amount_with_breakdown']['gross_amount']['currency_code'] ?? ''));
            $matches     = $amount > 0 && $currency === $expectedCurrency && PayPalCurrencyHelper::sameAmount($amount, $expected, $expectedCurrency);
            $namedListed = $namedListed || ($named !== '' && $saleId === $named);

            if (\in_array($state, ['DECLINED', 'FAILED'], true)) {
                // Without a name, a refusal is this capture's only at the order's amount and after the request.
                $taken   = strtotime((string) ($sale['time'] ?? ''));
                $refused = $refused || ($named !== '' ? $saleId === $named : $matches && $since > 0 && $taken !== false && $taken >= $since - 60);

                continue;
            }

            if ($saleId === '') {
                $unsettled = true;

                continue;
            }

            // A payment on another order's ledger is that order's.
            if ($saleId !== $named && $this->isChargedToAnotherOrder($saleId, $orderPk, false)) {
                continue;
            }

            if ($state === 'COMPLETED' && $matches && $paid === null) {
                $paid = [$saleId, $amount, $currency];

                continue;
            }

            // Pending, given back, at another amount or a second payment: staff settle it.
            $unsettled = true;

            if ($state === 'COMPLETED' && !$matches) {
                $this->flagRenewalAmountMismatch($orderIdString, $amount, $currency, $expected, $expectedCurrency);

                continue;
            }

            PayPalOrderStates::addHistoryOnce($this->getDatabase(), $orderTable, Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_RENEWAL_CAPTURE_NOT_HELD', $saleId));
        }

        // The payment PayPal named is this capture's: another one does not stand in for it while it is not listed.
        if ($unsettled || ($paid !== null && $named !== '' && !$namedListed)) {
            // A completed payment held back with the others is named for staff as well.
            if ($paid !== null) {
                PayPalOrderStates::addHistoryOnce($this->getDatabase(), $orderTable, Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_RENEWAL_CAPTURE_NOT_HELD', $paid[0]));
            }

            $this->log('Renewal held: PayPal lists a plan payment staff must check for order ' . $orderIdString, Log::WARNING);

            return $held;
        }

        if ($paid !== null) {
            [$saleId, $amount, $currency] = $paid;
            $locks                        = RedemptionHelper::acquireLocks(['ps:' . md5($saleId)]);

            if ($locks === null) {
                return $held;
            }

            try {
                if ($saleId !== $named && $this->isChargedToAnotherOrder($saleId, $orderPk, false)) {
                    return $held;
                }

                $counted = $this->getPayPalWebhooks()->isSaleCounted($saleId);
                $counted || $this->getPayPalWebhooks()->recordCountedSale($saleId);
                $advanced = false;

                // Stored on the order as the agreement route stores a found payment; the store replaces the mark.
                if (!$this->finalizeRenewalOrder($order, $saleId, $amount, $currency, [], 'renewal_plan', 'plan payment', $advanced)) {
                    return ['no_response', Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), ['transaction_id' => $saleId]];
                }
            } finally {
                RedemptionHelper::releaseLocks($locks);
            }

            // A payment the sale notification counted has moved the schedule; one this store counted itself has not.
            return ['success', null, ['transaction_id' => $saleId] + ($advanced || ($counted && $saleId !== $named) ? ['schedule_advanced' => true] : [])];
        }

        // A payment PayPal named is waited for until PayPal lists it; an unnamed one for a while,
        // as PayPal may list it late. Only a refusal lets another charge go out at once.
        if (!$refused && ($named !== '' || $since <= 0 || time() - $since < self::LOOKUP_WAIT)) {
            $since <= 0 && $this->bindPayPalReference($orderTable, ['plan_capture_at' => time()], self::LEGACY_ROUTE);
            $this->log('Renewal held: PayPal lists no plan payment for order ' . $orderIdString . ' yet', Log::WARNING);

            return $held;
        }

        return $this->bindPayPalReference($orderTable, ['plan_capture_open' => ''], self::LEGACY_ROUTE) ? null : $held;
    }

    private function dispatchRenewalOutcome(string $eventName, object $subscription, object $order, ?bool $updateRenewalDate = null, string $failureReason = ''): void
    {
        $args = ['subscription' => $subscription, 'order' => $order];

        if ($updateRenewalDate !== null) {
            $args['updateRenewalDate'] = $updateRenewalDate;
        }

        if ($failureReason !== '') {
            $args['failure_reason'] = $failureReason;
        }

        Factory::getApplication()->getDispatcher()->dispatch($eventName, new Event($eventName, $args));
    }

    private function loadVaultId(int $subscriptionId): string
    {
        if ($subscriptionId <= 0) {
            return '';
        }

        $db        = $this->getDatabase();
        $metakey   = 'paypal_vault_id';
        $namespace = 'subscription';
        $resource  = 'subscriptions';

        $query = $db->getQuery(true)
            ->select($db->quoteName('metavalue'))
            ->from($db->quoteName('#__j2commerce_metafields'))
            ->where($db->quoteName('owner_id') . ' = :sid')
            ->where($db->quoteName('owner_resource') . ' = :res')
            ->where($db->quoteName('namespace') . ' = :ns')
            ->where($db->quoteName('metakey') . ' = :metakey')
            ->bind(':sid', $subscriptionId, ParameterType::INTEGER)
            ->bind(':res', $resource)
            ->bind(':ns', $namespace)
            ->bind(':metakey', $metakey)
            ->setLimit(1);

        return (string) ($db->setQuery($query)->loadResult() ?? '');
    }

    /** The payment is on the order already; false until the request that stored it has added the period too. */
    private function storedPaymentCounted(object $orderTable, string $transactionId): bool
    {
        if ($this->renewalCounted((string) $orderTable->order_id)) {
            return true;
        }

        $this->log('finalizeRenewalOrder: payment ' . $transactionId . ' is stored on order ' . $orderTable->order_id . ' but its period is not counted yet', Log::ERROR);

        return false;
    }

    /**
     * A subscription now paid from a saved method leaves its PayPal-side plan. The link is set aside
     * first, so the plan's own cancel notice cannot end the local subscription. Before a charge
     * ($billedSince given) the plan is stopped first and its payments are read afterwards: a plan
     * that took the period's payment keeps its set-aside link, so every later try is refused too.
     * False means the saved method must not be charged.
     */
    private function retirePlan(int $subscriptionId, string $orderIdString = '', ?string $billedSince = null): bool
    {
        $planId  = $this->loadPayPalSubscriptionId($subscriptionId);
        $pending = $planId === '' ? $this->loadPayPalSubscriptionId($subscriptionId, 'paypal_subscription_id_retired') : '';

        if ($planId === '' && $pending === '') {
            return true;
        }

        $planId = $planId !== '' ? $planId : $pending;

        $rename = function (string $from, string $to) use ($subscriptionId, $planId): void {
            $db        = $this->getDatabase();
            $namespace = 'subscription';
            $resource  = 'subscriptions';

            $db->setQuery(
                $db->getQuery(true)
                    ->update($db->quoteName('#__j2commerce_metafields'))
                    ->set($db->quoteName('metakey') . ' = :to')
                    ->where($db->quoteName('owner_id') . ' = :sid')
                    ->where($db->quoteName('owner_resource') . ' = :res')
                    ->where($db->quoteName('namespace') . ' = :ns')
                    ->where($db->quoteName('metakey') . ' = :from')
                    ->where($db->quoteName('metavalue') . ' = :plan')
                    ->bind(':to', $to)
                    ->bind(':sid', $subscriptionId, ParameterType::INTEGER)
                    ->bind(':res', $resource)
                    ->bind(':ns', $namespace)
                    ->bind(':from', $from)
                    ->bind(':plan', $planId)
            )->execute();
        };

        $cancelled = false;
        $billed    = false;

        try {
            if ($pending === '') {
                $rename('paypal_subscription_id', 'paypal_subscription_id_retired');
            }

            $cancelled = $this->getPayPalSubscriptions()->cancelSubscription($planId, 'Replaced by a saved payment method');

            // Read after the cancel: a stopped plan takes no further payment, so this answer stands.
            if ($cancelled && $billedSince !== null) {
                $billed = $this->planBilledFor($planId, $billedSince);
            }

            // Only a confirmed cancel with no payment to account for leaves the set-aside state.
            $cancelled && $billed === false && $rename('paypal_subscription_id_retired', 'paypal_subscription_id_canceled');
        } catch (\Throwable $e) {
            $billed = $cancelled ? null : $billed;
            $this->log('retirePlan: exception for subscription #' . $subscriptionId . ' - ' . $e->getMessage(), Log::ERROR);
        }

        if ($cancelled && $billed === false) {
            return true;
        }

        if ($cancelled) {
            $this->log('retirePlan: the plan of subscription #' . $subscriptionId . ($billed ? ' has taken a payment for this period' : ' could not be read'), Log::ERROR);
            $billed && $this->notePlanOnOrder($orderIdString, 'PLG_J2COMMERCE_PAYMENT_PAYPAL_PLAN_ALREADY_BILLED', $planId);

            return false;
        }

        // The link stays set aside: PayPal may have cancelled the plan although no answer came back, and
        // its cancel notice must not end the local subscription. The next renewal and a cancel in the
        // store reach a set-aside plan again, and its sales are still counted.
        $this->log('retirePlan: PayPal did not cancel the plan of subscription #' . $subscriptionId, Log::ERROR);
        $this->notePlanOnOrder($orderIdString, 'PLG_J2COMMERCE_PAYMENT_PAYPAL_PLAN_NOT_CANCELED', $planId);

        return false;
    }

    private function notePlanOnOrder(string $orderIdString, string $key, string $planId): void
    {
        try {
            $orderTable = Factory::getApplication()->bootComponent('com_j2commerce')->getMVCFactory()->createTable('Order', 'Administrator');

            if ($orderIdString !== '' && $orderTable->load(['order_id' => $orderIdString])) {
                PayPalOrderStates::addHistoryOnce($this->getDatabase(), $orderTable, Text::sprintf($key, $planId));
            }
        } catch (\Throwable $e) {
            $this->log('notePlanOnOrder: note failed for order ' . $orderIdString . ' - ' . $e->getMessage(), Log::ERROR);
        }
    }

    /**
     * Whether the plan took a payment for the period an order bills: its last payment is no older
     * than a day before the order was made. Null when PayPal gave no usable answer.
     */
    private function planBilledFor(string $planId, string $orderCreatedOn): ?bool
    {
        $remote = $this->getPayPalSubscriptions()->getSubscriptionDetails($planId);
        $code   = (int) ($remote['status'] ?? 0);

        if ($code === 404) {
            return false;
        }

        if ($code !== 200) {
            return null;
        }

        // An answer without the plan's own status is not a reading of the plan, and a plan that can
        // still bill has no final answer yet: this is asked once the plan is stopped.
        $state = \is_array($remote['body'] ?? null) ? strtoupper((string) ($remote['body']['status'] ?? '')) : '';

        if ($state === '' || \in_array($state, ['APPROVED', 'ACTIVE', 'SUSPENDED'], true)) {
            return null;
        }

        $time = (string) ($remote['body']['billing_info']['last_payment']['time'] ?? '');

        // A plan that never took a payment has no last payment; one without a time cannot be placed.
        if ($time === '') {
            return isset($remote['body']['billing_info']['last_payment']) ? null : false;
        }

        $last = strtotime($time);
        $made = $orderCreatedOn !== '' ? strtotime($orderCreatedOn . ' UTC') : false;

        return $last === false ? null : $last >= ($made !== false ? $made : time()) - 86400;
    }

    /**
     * Read the PayPal subscription id from metafields linked to a local sub.
     */

    private function loadPayPalSubscriptionId(int $subscriptionId, string $metakey = 'paypal_subscription_id'): string
    {
        if ($subscriptionId <= 0) {
            return '';
        }

        $db        = $this->getDatabase();
        $namespace = 'subscription';
        $resource  = 'subscriptions';

        $query = $db->getQuery(true)
            ->select($db->quoteName('metavalue'))
            ->from($db->quoteName('#__j2commerce_metafields'))
            ->where($db->quoteName('owner_id') . ' = :sid')
            ->where($db->quoteName('owner_resource') . ' = :res')
            ->where($db->quoteName('namespace') . ' = :ns')
            ->where($db->quoteName('metakey') . ' = :metakey')
            ->bind(':sid', $subscriptionId, ParameterType::INTEGER)
            ->bind(':res', $resource)
            ->bind(':ns', $namespace)
            ->bind(':metakey', $metakey)
            ->setLimit(1);

        $db->setQuery($query);

        return (string) ($db->loadResult() ?? '');
    }

    /**
     * Detect a legacy J2Store paypal `billing_agreement_id` metakey on this sub.
     * Used by renewal/cancel flows to emit a clear "needs re-authorization"
     * outcome instead of silently failing — the BAID was issued via PayPal NVP
     * (deprecated) and is incompatible with the REST Subscriptions API used by
     * this plugin.
     */
    private function loadLegacyBillingAgreementId(int $subscriptionId): string
    {
        if ($subscriptionId <= 0) {
            return '';
        }

        $db        = $this->getDatabase();
        $metakey   = 'billing_agreement_id';
        $namespace = 'subscription';
        $resource  = 'subscriptions';

        $query = $db->getQuery(true)
            ->select($db->quoteName('metavalue'))
            ->from($db->quoteName('#__j2commerce_metafields'))
            ->where($db->quoteName('owner_id') . ' = :sid')
            ->where($db->quoteName('owner_resource') . ' = :res')
            ->where($db->quoteName('namespace') . ' = :ns')
            ->where($db->quoteName('metakey') . ' = :metakey')
            ->bind(':sid', $subscriptionId, ParameterType::INTEGER)
            ->bind(':res', $resource)
            ->bind(':ns', $namespace)
            ->bind(':metakey', $metakey)
            ->setLimit(1);

        $db->setQuery($query);

        return (string) ($db->loadResult() ?? '');
    }

    /**
     * Link a PayPal subscription resource id to all local subs sharing this order.
     * Writes the paypal_subscription_id metafield so renewal/cancel flows can find it.
     */
    private function linkPayPalSubscriptionToOrder(string $orderIdString, int $userId, string $paypalSubId): void
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__j2commerce_subscriptions'))
            ->where($db->quoteName('order_id') . ' = :oid')
            ->where($db->quoteName('user_id') . ' = :uid')
            ->bind(':oid', $orderIdString)
            ->bind(':uid', $userId, ParameterType::INTEGER);
        $db->setQuery($query);
        $localSubs = $db->loadColumn();

        if (empty($localSubs)) {
            $this->log('linkPayPalSubscriptionToOrder: no local subs for order ' . $orderIdString . ' user ' . $userId, Log::WARNING);
            return;
        }

        $metakey   = 'paypal_subscription_id';
        $namespace = 'subscription';
        $resource  = 'subscriptions';
        $now       = date('Y-m-d H:i:s');
        $valuetype = 'string';
        $scope     = '';
        $desc      = '';

        foreach ($localSubs as $subId) {
            $subIdInt = (int) $subId;

            $existing = $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName('id'))
                    ->from($db->quoteName('#__j2commerce_metafields'))
                    ->where($db->quoteName('owner_id') . ' = :sid')
                    ->where($db->quoteName('owner_resource') . ' = :res')
                    ->where($db->quoteName('namespace') . ' = :ns')
                    ->where($db->quoteName('metakey') . ' = :metakey')
                    ->bind(':sid', $subIdInt, ParameterType::INTEGER)
                    ->bind(':res', $resource)
                    ->bind(':ns', $namespace)
                    ->bind(':metakey', $metakey)
            )->loadResult();

            if ($existing !== null) {
                $existing1 = (int)$existing;
                $db->setQuery(
                    $db->getQuery(true)
                        ->update($db->quoteName('#__j2commerce_metafields'))
                        ->set($db->quoteName('metavalue') . ' = :val')
                        ->where($db->quoteName('id') . ' = :id')
                        ->bind(':val', $paypalSubId)
                        ->bind(':id', $existing1, ParameterType::INTEGER)
                )->execute();
            } else {
                $db->setQuery(
                    $db->getQuery(true)
                        ->insert($db->quoteName('#__j2commerce_metafields'))
                        ->columns($db->quoteName(['metakey', 'namespace', 'scope', 'metavalue', 'valuetype', 'description', 'owner_id', 'owner_resource', 'created_at', 'updated_at']))
                        ->values(':metakey, :ns, :scope, :val, :vtype, :desc, :sid, :res, :now1, :now2')
                        ->bind(':metakey', $metakey)
                        ->bind(':ns', $namespace)
                        ->bind(':scope', $scope)
                        ->bind(':val', $paypalSubId)
                        ->bind(':vtype', $valuetype)
                        ->bind(':desc', $desc)
                        ->bind(':sid', $subIdInt, ParameterType::INTEGER)
                        ->bind(':res', $resource)
                        ->bind(':now1', $now)
                        ->bind(':now2', $now)
                )->execute();
            }
        }

        $this->log(\sprintf(
            'linkPayPalSubscriptionToOrder: linked PayPal sub %s to %d local sub(s)',
            $paypalSubId,
            \count($localSubs)
        ));
    }

    public function onPaymentCreateOrder(Event $event): void
    {
        $args    = $event->getArguments();
        $element = $args[0] ?? '';
        $data    = $args[1] ?? [];

        if ($element !== $this->_name) {
            return;
        }

        $orderId = (string) ($data['order_id'] ?? '');

        // A subscription order asks the buyer to save PayPal as a payment method; the store then
        // charges this order and every renewal itself. No plan or schedule is created at PayPal.
        if ($this->isSubscriptionOrder($orderId)) {
            $this->log('onPaymentCreateOrder: subscription detected for order_id: ' . $orderId);

            $result = $this->createPayPalOrder($data, true);
        } else {
            $this->log('onPaymentCreateOrder: Starting PayPal order creation for order_id: ' . ($data['order_id'] ?? 'N/A'));
            $result = $this->createPayPalOrder($data);
        }

        $event->setArgument('result', $result);
    }

    public function onPaymentCaptureOrder(Event $event): void
    {
        $args    = $event->getArguments();
        $element = $args[0] ?? '';
        $data    = $args[1] ?? [];

        if ($element !== $this->_name) {
            return;
        }

        $orderId              = (string) ($data['order_id'] ?? '');
        $paypalOrderId        = (string) ($data['paypal_order_id'] ?? '');
        $paypalSubscriptionId = (string) ($data['paypal_subscription_id'] ?? '');
        $nvpToken             = (string) ($data['nvp_token'] ?? '');
        $nvpPayerId           = (string) ($data['nvp_payer_id'] ?? '');
        $setupToken           = (string) ($data['vault_setup_token'] ?? '');

        // A subscription is recognised from the order's own items, not from a request field, and
        // each path checks the PayPal identifier it is handed against the one bound to the order.
        if ($nvpToken !== '') {
            $this->log('onPaymentCaptureOrder: completing NVP Express Checkout for order_id: ' . $orderId);
            $result = $this->completeNvpExpressCheckoutForOrder($orderId, $nvpToken, $nvpPayerId);
        } elseif ($this->isSubscriptionOrder($orderId)) {
            $this->log('onPaymentCaptureOrder: subscription detected for order_id: ' . $orderId);

            // A buyer who approved a PayPal-side plan on a page loaded before this version is still finalized that way.
            $result = $paypalSubscriptionId !== '' && $setupToken === ''
                ? $this->finalizePayPalSubscriptionApproval($orderId, $paypalSubscriptionId)
                : $this->capturePayPalOrder('', $orderId, $setupToken);
        } else {
            $result = $this->capturePayPalOrder($paypalOrderId, $orderId);
        }

        // A pending result means the buyer has paid and the payment settles later through a
        // webhook, which has no session: the cart is emptied now so it is not bought twice.
        if (!empty($result['pending']) && !CheckoutContextHelper::isOwningRequest()) {
            CartHelper::emptyCart($orderId);
        }

        $event->setArgument('result', $result);
    }

    /**
     * True when the cart for this order contains at least one subscription product
     * (a type registered with the subscription capability).
     */
    private function isSubscriptionOrder(string $orderIdString): bool
    {
        $types = ProductTypeHelper::typesWith(ProductTypeHelper::SUBSCRIPTION);

        if ($orderIdString === '' || $types === []) {
            return false;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true);
        $query->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_orderitems'))
            ->where($db->quoteName('order_id') . ' = :oid')
            ->where($db->quoteName('product_type') . ' IN (' . implode(',', $query->bindArray($types, ParameterType::STRING)) . ')')
            ->bind(':oid', $orderIdString);

        $db->setQuery($query);

        return (int) $db->loadResult() > 0;
    }

    /**
     * onApprove branch for subscription carts. PayPal bills the first payment itself, so no
     * Orders v2 capture call is made: the order is marked paid once PayPal shows the subscription
     * ACTIVE and that first payment completed for what the order charges. Until it does, the order
     * is held awaiting payment and the sale webhook comes back through here to settle it.
     *
     * The subsequent onJ2CommerceAfterPayment listener (priority -100) writes
     * the paypal_subscription_id metakey to link the local subscription row.
     *
     * @param array{id: string, amount: float, currency: string}|null $verifiedSale A completed sale on this
     *        subscription that a signature-checked webhook delivered; PayPal is not asked again for it.
     */
    public function finalizePayPalSubscriptionApproval(string $orderIdString, string $paypalSubscriptionId, ?array $verifiedSale = null): array
    {
        $placementLocks = [];

        try {
            if ($orderIdString === '') {
                return ['success' => false, 'error' => 'Missing order_id'];
            }

            $orderTable = Factory::getApplication()
                ->bootComponent('com_j2commerce')
                ->getMVCFactory()
                ->createTable('Order', 'Administrator');

            if (!$orderTable->load(['order_id' => $orderIdString])) {
                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_ORDER_NOT_FOUND')];
            }

            $details = json_decode((string) ($orderTable->transaction_details ?? '{}'), true) ?: [];

            // Re-assert the subscription was created for this local order — a body
            // subscription id is accepted only when it matches the one stored at
            // creation. A request-supplied id on an order that has none is rejected.
            $storedSubId = (string) ($details['paypal_subscription_id'] ?? '');

            if ($storedSubId === '') {
                $this->log('finalizePayPalSubscriptionApproval: no stored subscription id on order ' . $orderIdString, Log::ERROR);
                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST')];
            }

            if ($paypalSubscriptionId === '') {
                $paypalSubscriptionId = $storedSubId;
            }

            if (!hash_equals($storedSubId, $paypalSubscriptionId)) {
                $this->log('finalizePayPalSubscriptionApproval: subscription id mismatch on order ' . $orderIdString, Log::ERROR);
                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST')];
            }

            // Only an order still awaiting payment may be finalized. A settled, cancelled or
            // refunded order cannot be flipped.
            if (
                !PayPalOrderStates::isAwaitingPayment((int) $orderTable->order_state_id, $this->params)
                || (float) ($orderTable->order_refund ?? 0) > 0
            ) {
                $this->log('finalizePayPalSubscriptionApproval: order not in a finalizable state - order_id: ' . $orderIdString . ', state: ' . $orderTable->order_state_id, Log::ERROR);

                // Another request, usually the sale notification, has settled or is settling this order.
                if (
                    (float) ($orderTable->order_refund ?? 0) <= 0
                    && PayPalOrderStates::isSettledOrSettling((string) ($orderTable->transaction_status ?? ''))
                ) {
                    return $this->settledElsewhere($orderTable, 'paypal_subscription_id', true);
                }

                // Finishes follow-ups an earlier request stored but did not complete, where any are due.
                PayPalOrderStates::recoverFollowUps($this->getDatabase(), $orderTable, $this->params);

                // A notified sale stays on the order's ledger, where staff can see and refund it.
                if (
                    $verifiedSale !== null
                    && (string) ($verifiedSale['id'] ?? '') !== ''
                    && $this->recordSaleOnce($orderIdString, (int) $orderTable->j2commerce_order_id, [
                        'id'       => (string) $verifiedSale['id'],
                        'amount'   => (float) ($verifiedSale['amount'] ?? 0),
                        'currency' => (string) ($verifiedSale['currency'] ?? ''),
                    ]) === null
                ) {
                    return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), 'transient' => true];
                }

                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST')];
            }

            $info   = $this->getPayPalSubscriptions()->getSubscriptionDetails($paypalSubscriptionId);
            $status = strtoupper((string) ($info['body']['status'] ?? ''));

            // ACTIVE only: APPROVAL_PENDING means the buyer never approved (nothing
            // charged), and APPROVED means authorized but not yet billed. PayPal can
            // transiently report APPROVED for a few seconds right after a successful
            // approval — re-fetch once before rejecting so an honest buyer isn't
            // bounced into creating a duplicate subscription.
            if ($status === 'APPROVED') {
                sleep(2);
                $info   = $this->getPayPalSubscriptions()->getSubscriptionDetails($paypalSubscriptionId);
                $status = strtoupper((string) ($info['body']['status'] ?? ''));
            }

            if ($status !== 'ACTIVE') {
                $this->log(
                    'finalizePayPalSubscriptionApproval: unexpected PayPal sub status=' . $status . ' for ' . $paypalSubscriptionId,
                    Log::WARNING
                );

                $lookup = (int) ($info['status'] ?? 0);

                // A notified sale whose subscription could not be read is delivered again.
                if ($verifiedSale !== null && ($lookup !== 200 || $status === 'APPROVED')) {
                    return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), 'transient' => true];
                }

                // A completed sale on a subscription PayPal does not show as active is money received: held for staff.
                if ($verifiedSale !== null) {
                    return $this->holdSubscriptionPaymentForReview(
                        $orderTable,
                        $paypalSubscriptionId,
                        $status,
                        $verifiedSale,
                        Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_SUBSCRIPTION_INACTIVE_REVIEW', $paypalSubscriptionId)
                    );
                }

                // A lookup PayPal did not answer, or an approval it has not activated yet, is worth another delivery.
                return [
                    'success'   => false,
                    'error'     => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'),
                    'transient' => $status === 'APPROVED' || $lookup === 0 || $lookup === 429 || $lookup >= 500,
                ];
            }

            // The plan was priced from this order when it was created, so the subscription must
            // still bill on that plan.
            $storedPlanId = (string) ($details['paypal_plan_id'] ?? '');
            $activePlanId = (string) ($info['body']['plan_id'] ?? '');

            if ($storedPlanId === '' || !hash_equals($storedPlanId, $activePlanId)) {
                $this->log('finalizePayPalSubscriptionApproval: plan mismatch on order ' . $orderIdString, Log::ERROR);

                // PayPal has billed the first cycle by now, so staff see it on the order too.
                $note = Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_SUBSCRIPTION_PLAN_MISMATCH', $paypalSubscriptionId);

                // A notified sale is recorded on the order and held with the same note.
                if ($verifiedSale !== null) {
                    return $this->holdSubscriptionPaymentForReview($orderTable, $paypalSubscriptionId, $status, $verifiedSale, $note);
                }

                PayPalOrderStates::addHistoryOnce($this->getDatabase(), $orderTable, $note);

                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED')];
            }

            // An active subscription is not a payment. The order is paid once PayPal shows the first
            // payment completed for the amount and currency the plan bills first: this order's total.
            $expectedCcy    = strtoupper($this->getCurrency($orderTable));
            $expectedAmount = (float) PayPalCurrencyHelper::format(
                CurrencyHelper::convertForOrder((float) ($orderTable->order_total ?? 0), $orderTable),
                $expectedCcy
            );

            if ($verifiedSale !== null) {
                // A sale without an id, or one another order already holds, is not this order's payment; the order is left as it is.
                if (
                    (string) ($verifiedSale['id'] ?? '') === ''
                    || $this->isChargedToAnotherOrder((string) $verifiedSale['id'], (int) $orderTable->j2commerce_order_id)
                ) {
                    return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST')];
                }

                // Compared even when nothing is due on the first cycle, so a collected amount is never dropped.
                $saleCcy = strtoupper((string) ($verifiedSale['currency'] ?? ''));
                $payment = [
                    'state' => $expectedAmount > 0 && $saleCcy === $expectedCcy && PayPalCurrencyHelper::sameAmount((float) ($verifiedSale['amount'] ?? 0), $expectedAmount, $expectedCcy)
                        ? 'paid'
                        : 'mismatch',
                    'id'       => (string) ($verifiedSale['id'] ?? ''),
                    'amount'   => (float) ($verifiedSale['amount'] ?? 0),
                    'currency' => $saleCcy,
                ];
            } elseif ($expectedAmount <= 0) {
                // A payment already held on the order for review keeps it held: nothing was due, yet something was collected.
                if (!empty($details['payment_under_review']) || OrderTransactionHelper::getCharges((int) $orderTable->j2commerce_order_id) !== []) {
                    return ['success' => false, 'pending' => true, 'review' => true, 'error' => Text::_('COM_J2COMMERCE_PAYPAL_PAYMENT_PENDING')];
                }

                // Nothing is due on the first cycle, so there is no payment to wait for.
                $payment = ['state' => 'paid', 'id' => '', 'amount' => 0.0, 'currency' => $expectedCcy];
            } else {
                $payment = $this->findFirstSubscriptionPayment($paypalSubscriptionId, $expectedAmount, $expectedCcy, 3, $orderTable);
            }

            if ($payment['state'] === 'mismatch') {
                $this->log(
                    'finalizePayPalSubscriptionApproval: Amount/currency mismatch - paid ' . $payment['amount'] . ' ' . $payment['currency']
                    . ', expected ' . $expectedAmount . ' ' . $expectedCcy . ' for order_id: ' . $orderIdString,
                    Log::ERROR
                );

                // PayPal collected it, so the order is held for staff; the sale goes on the ledger when its id is known.
                return $this->holdSubscriptionPaymentForReview($orderTable, $paypalSubscriptionId, $status, $payment, Text::sprintf(
                    'COM_J2COMMERCE_ORDER_HISTORY_PAYMENT_MISMATCH',
                    $payment['amount'] . ' ' . $payment['currency'],
                    $expectedAmount . ' ' . $expectedCcy
                ));
            }

            $holdDetails = [
                'paypal_subscription_id' => $paypalSubscriptionId,
                'subscription_status'    => $status,
            ];

            if ($payment['state'] !== 'paid') {
                return $this->recordUnsettledPayment($orderTable, $paypalSubscriptionId, 'PENDING', $holdDetails, 'paypal_subscription_id');
            }

            // The sale is the refundable payment (the I- subscription id is not), so it goes on the
            // ledger ahead of the claim, as the capture path does. Only a first cycle with nothing
            // due has no sale id.
            if ($payment['id'] !== '') {
                $recorded = $this->recordSaleOnce($orderIdString, (int) $orderTable->j2commerce_order_id, $payment);

                if ($recorded === false && $verifiedSale !== null) {
                    return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST')];
                }

                // Not this order's sale, or not checked yet: the order stays held and a later notification settles it.
                if ($recorded !== true) {
                    return ($recorded === null ? ['transient' => true] : [])
                        + $this->recordUnsettledPayment($orderTable, $paypalSubscriptionId, 'PENDING', $holdDetails, 'paypal_subscription_id');
                }
            }

            // Placement on the same coupon or voucher is serialized from here until the order is
            // stored, as the capture path does.
            $placementLocks = RedemptionHelper::acquireLocks(RedemptionHelper::lockKeys($orderIdString));

            if ($placementLocks === null) {
                $placementLocks = [];
                $this->log('finalizePayPalSubscriptionApproval: placement locks not available - order_id: ' . $orderIdString, Log::ERROR);

                // PayPal has billed: the payment is held on the order and the sale webhook settles it.
                return ['transient' => true]
                    + $this->recordUnsettledPayment($orderTable, $paypalSubscriptionId, 'PENDING', $holdDetails, 'paypal_subscription_id');
            }

            // A coupon or voucher no longer available to this order keeps it unconfirmed. PayPal has
            // billed by now, so the order is held for staff.
            if (($refusal = RedemptionHelper::blocksRepayment($orderTable) ?? $this->blocksCheckoutPlacement($orderTable)) !== null) {
                $this->log('finalizePayPalSubscriptionApproval: discount no longer redeemable - order_id: ' . $orderIdString . ': ' . $refusal, Log::ERROR);

                // A sale id, when known, went on the ledger above, so no payment is passed.
                return $this->holdSubscriptionPaymentForReview(
                    $orderTable,
                    $paypalSubscriptionId,
                    $status,
                    [],
                    Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_SUBSCRIPTION_DISCOUNT_REVIEW', $paypalSubscriptionId)
                );
            }

            $confirmedStateId = PayPalOrderStates::resolve($this->params, PayPalOrderStates::CONFIRMED);
            $orderPk          = (int) $orderTable->j2commerce_order_id;
            $priorStatus      = (string) ($orderTable->transaction_status ?? '');

            // A double submit must not settle the order, or create its subscription, twice.
            $claim = PayPalOrderStates::claimSettlement($this->getDatabase(), $orderPk, $this->params);

            if ($claim === null) {
                // Where no paid status resolves, a settled order is still awaiting payment and lands here.
                if (!$orderTable->load($orderPk)) {
                    return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), 'transient' => true];
                }

                // Another request owns the settlement. Until it has stored the order the outcome is open,
                // so the buyer is told the payment is being verified and a notification is delivered again.
                if (
                    (float) ($orderTable->order_refund ?? 0) <= 0
                    && PayPalOrderStates::isSettledOrSettling((string) ($orderTable->transaction_status ?? ''))
                ) {
                    return $this->settledElsewhere($orderTable, 'paypal_subscription_id', true);
                }

                PayPalOrderStates::recoverFollowUps($this->getDatabase(), $orderTable, $this->params);

                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST')];
            }

            $outcome = PayPalOrderStates::storeUnderClaim(
                $this->getDatabase(),
                $orderPk,
                $claim,
                $priorStatus,
                function () use ($orderTable, $orderPk, $paypalSubscriptionId, $status, $confirmedStateId): bool {
                    // Reloaded under the row lock, so an edit made during the PayPal call stays.
                    if (!$orderTable->load($orderPk)) {
                        return false;
                    }

                    $details = PayPalOrderStates::details((string) $orderTable->transaction_details);

                    $orderTable->orderpayment_type   = $this->_name;
                    $orderTable->transaction_id      = $paypalSubscriptionId;
                    $orderTable->transaction_status  = 'Completed';

                    $this->applyConfirmedState($orderTable, $confirmedStateId);

                    $details['paypal_subscription_id'] = $paypalSubscriptionId;
                    $details['subscription_status']    = $status;
                    $details['approved_at']            = date('Y-m-d H:i:s');

                    $orderTable->transaction_details = json_encode(PayPalOrderStates::withFollowUpsPending($details));

                    return TableSaveHelper::store($orderTable, 'paypal.subscription_approved');
                }
            );

            if ($outcome !== 'stored') {
                // A takeover now owns the claim and settles the payment the buyer has made.
                if ($outcome === 'lost') {
                    return [
                        'success' => false,
                        'pending' => true,
                        'error'   => Text::_('COM_J2COMMERCE_PAYPAL_PAYMENT_PENDING'),
                    ];
                }

                // The claim was handed back, so another delivery can settle the order.
                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), 'transient' => true];
            }

            try {
                OrderHistoryHelper::add(
                    orderId: (string) $orderTable->order_id,
                    comment: Text::sprintf(
                        'COM_J2COMMERCE_ORDER_HISTORY_PAYMENT_RECEIVED',
                        Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL')
                    ) . ' (subscription ' . $paypalSubscriptionId . ', status ' . $status . ')',
                    orderStateId: $confirmedStateId,
                );
            } catch (\Throwable $e) {
                $this->log(
                    'finalizePayPalSubscriptionApproval: history write failed - ' . $e->getMessage(),
                    Log::ERROR
                );
            }

            // This approval is reached from the Smart Buttons onApprove call, which never passes
            // through confirmPayment(): the subscription row and its PayPal link are written here.
            $this->dispatchAfterPayment($orderTable);
            PayPalOrderStates::completeFollowUps($this->getDatabase(), $orderTable);

            $this->log(\sprintf(
                'finalizePayPalSubscriptionApproval: order=%s paypal_sub=%s status=%s',
                $orderIdString,
                $paypalSubscriptionId,
                $status
            ));

            return [
                'success'                  => true,
                'is_subscription'          => true,
                'paypal_subscription_id'   => $paypalSubscriptionId,
                'remote_status'            => $status,
                'redirect'                 => $this->payment->getReturnUrl(),
                'after_payment_dispatched' => true,
            ];
        } catch (\Throwable $e) {
            $this->log('finalizePayPalSubscriptionApproval exception: ' . $e->getMessage(), Log::ERROR);

            return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), 'transient' => true];
        } finally {
            RedemptionHelper::releaseLocks($placementLocks);
        }
    }

    /**
     * PayPal collected a payment this order cannot be confirmed on. The order stays awaiting payment
     * with the payment held on it, so it cannot be paid a second time, and staff get the note.
     *
     * @param  array<string, mixed>  $payment  id, amount and currency of the sale, when it is not on the ledger yet.
     * @return array{success: bool, review: bool, pending?: bool, error?: string}
     */
    private function holdSubscriptionPaymentForReview(object $orderTable, string $paypalSubscriptionId, string $status, array $payment, string $note): array
    {
        if ((string) ($payment['id'] ?? '') !== '') {
            $recorded = $this->recordSaleOnce((string) $orderTable->order_id, (int) $orderTable->j2commerce_order_id, [
                'id'       => (string) $payment['id'],
                'amount'   => (float) ($payment['amount'] ?? 0),
                'currency' => (string) ($payment['currency'] ?? ''),
            ]);
            $unrecorded = $recorded === null;

            // Another order's sale is not put on this order.
            if ($recorded === false) {
                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST')];
            }
        }

        // A sale that could not be recorded this time still holds the order; 'transient' asks for another delivery to record it.
        $retry = empty($unrecorded) ? [] : ['transient' => true];

        $held = $this->recordUnsettledPayment($orderTable, $paypalSubscriptionId, 'PENDING', [
            'paypal_subscription_id' => $paypalSubscriptionId,
            'subscription_status'    => $status,
            'payment_under_review'   => true,
        ], 'paypal_subscription_id');

        PayPalOrderStates::addHistoryOnce($this->getDatabase(), $orderTable, $note);

        return ['review' => true] + $retry + $held;
    }

    /**
     * The first payment PayPal lists on a subscription, matched against what the order charges:
     * 'paid' with the sale id, 'mismatch' when PayPal collected something else, 'none' when no
     * completed sale is listed yet or the list was not answered.
     *
     * Only a listed sale taken after the order was created, and not already on another order, counts.
     * The subscription's own totals carry no sale id, so they never place an order.
     *
     * @return array{state: string, id: string, amount: float, currency: string}
     */
    private function findFirstSubscriptionPayment(string $paypalSubscriptionId, float $expected, string $currency, int $checks, object $orderTable): array
    {
        $subs      = $this->getPayPalSubscriptions();
        $orderPk   = (int) ($orderTable->j2commerce_order_id ?? 0);
        $notBefore = (int) strtotime((string) ($orderTable->created_on ?? '') . ' UTC');
        // Five minutes of clock difference between the store and PayPal is allowed.
        $isLater = static fn (mixed $time): bool => $notBefore > 0
            && \is_string($time)
            && ($taken = strtotime($time)) !== false
            && $taken >= $notBefore - 300;

        for ($check = 1; ; $check++) {
            $other = null;
            $sales = $subs->listTransactions($paypalSubscriptionId, $notBefore);

            foreach ($sales ?? [] as $sale) {
                $saleId = (string) ($sale['id'] ?? '');

                if (
                    $saleId === ''
                    || strtoupper((string) ($sale['status'] ?? '')) !== 'COMPLETED'
                    || !$isLater($sale['time'] ?? null)
                    || $this->isChargedToAnotherOrder($saleId, $orderPk)
                ) {
                    continue;
                }

                $found = [
                    'id'       => $saleId,
                    'amount'   => (float) ($sale['amount_with_breakdown']['gross_amount']['value'] ?? 0),
                    'currency' => strtoupper((string) ($sale['amount_with_breakdown']['gross_amount']['currency_code'] ?? '')),
                ];

                if ($found['currency'] === $currency && PayPalCurrencyHelper::sameAmount($found['amount'], $expected, $currency)) {
                    return ['state' => 'paid'] + $found;
                }

                $other ??= $found;
            }

            if ($other !== null) {
                return ['state' => 'mismatch'] + $other;
            }

            // An unanswered lookup is not waited on: the sale notification settles the order.
            if ($sales === null || $check >= $checks) {
                return ['state' => 'none', 'id' => '', 'amount' => 0.0, 'currency' => $currency];
            }

            sleep(2);
        }
    }

    public function _prePayment(array $data): string
    {
        $this->log('_prePayment: Preparing PayPal payment form for order_id: ' . ($data['order_id'] ?? 'N/A'));

        $vars = new \stdClass();

        $vars->order_id            = $data['order_id'];
        $vars->orderpayment_id     = $data['orderpayment_id'] ?? 0;
        $vars->orderpayment_amount = $data['orderpayment_amount'];
        $vars->orderpayment_type   = $this->_name;

        $vars->display_name         = J2htmlHelper::translateKey($this->params->get('display_name', 'PLG_J2COMMERCE_PAYMENT_PAYPAL'));
        $vars->display_image        = $this->params->get('display_image', '');
        $vars->onbeforepayment_text = $this->params->get('onbeforepayment', '');

        $order = Factory::getApplication()
            ->bootComponent('com_j2commerce')
            ->getMVCFactory()
            ->createTable('Order', 'Administrator');
        $order->load(['order_id' => $vars->order_id]);

        $sandbox         = (int) $this->params->get('sandbox', 0);
        $vars->sandbox   = (bool) $sandbox;
        $vars->client_id = $sandbox
            ? $this->params->get('sandbox_client_id', '')
            : $this->params->get('client_id', '');

        $vars->currency_code = $this->getCurrency($order);

        $vars->create_order_url = Route::_(
            'index.php?option=com_j2commerce&task=checkout.createPayPalOrder&format=json',
            false
        );
        $vars->capture_order_url = Route::_(
            'index.php?option=com_j2commerce&task=checkout.capturePayPalOrder&format=json',
            false
        );
        $vars->csrf_token = Session::getFormToken();
        $vars->debug      = (int) $this->params->get('debug', 0);

        $vars->is_subscription = $this->isSubscriptionOrder((string) $vars->order_id);
        // PayPal's approval page for a saved payment method shows no amount, so the store states it.
        $vars->subscription_notice = $vars->is_subscription
            ? (CurrencyHelper::baseChargeAmount($order) > 0.0
                ? Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_SUBSCRIPTION_NOTICE', CurrencyHelper::formatForOrder(CurrencyHelper::baseChargeAmount($order), $order))
                : Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_SUBSCRIPTION_NOTICE_TRIAL'))
            : '';

        $this->log('_prePayment: Prepared vars - order_id: ' . $vars->order_id . ', currency: ' . $vars->currency_code . ', amount: ' . $vars->orderpayment_amount . ', is_subscription: ' . ($vars->is_subscription ? '1' : '0'));

        return $this->_getLayout('prepayment', $vars);
    }

    public function _postPayment(object $data): string
    {
        $app     = Factory::getApplication();
        $vars    = new \stdClass();
        $paction = $app->input->getString('paction');
        $html    = '';

        $this->log('_postPayment: Processing payment response with paction: ' . $paction);

        // isAlreadyFinalized short-circuit — re-entry from a side-finalised flow
        // (Smart Buttons capture, vault subscription approval, replayed NVP
        // return). Order has transaction_status=Completed; skip the gateway
        // call and render the postpayment template. For the vault and NVP flows
        // CheckoutController then dispatches onJ2CommerceAfterPayment via the
        // no-paction branch; a Smart Buttons capture dispatched it itself. Without
        // this guard, a refresh on the return URL would re-call
        // DoExpressCheckoutPayment and fail.
        $orderIdFromUrl = (string) $app->input->getString('order_id', '');

        if ($orderIdFromUrl === '') {
            $orderIdFromUrl = (string) ($data->order_id ?? '');
        }

        if ($paction === '' && $orderIdFromUrl !== '' && $this->isAlreadyFinalized($orderIdFromUrl)) {
            $this->log('_postPayment: Order ' . $orderIdFromUrl . ' already finalized — rendering postpayment template');
            $vars->onafterpayment_text = Text::_($this->params->get('onafterpayment', ''));

            return $this->_getLayout('postpayment', $vars) . $this->base->_displayArticle();
        }

        // NVP Express Checkout return handling — customer just bounced back from
        // PayPal with TOKEN + PayerID query params. Run DoExpressCheckoutPayment
        // BEFORE the standard postpayment flow so the BAID gets stored and
        // onJ2CommerceAfterPayment fires with the right transaction_details.
        $nvpFlag    = $app->input->getInt('nvp', 0);
        $nvpToken   = (string) $app->input->getString('token', '');
        $nvpPayerId = (string) $app->input->getString('PayerID', '');

        if ($nvpFlag === 1 && $nvpToken !== '' && $nvpPayerId !== '') {
            $this->log('_postPayment NVP return: order=' . $orderIdFromUrl);

            $completion = $this->completeNvpExpressCheckoutForOrder($orderIdFromUrl, $nvpToken, $nvpPayerId);

            if (empty($completion['success'])) {
                $vars->message = (string) ($completion['error'] ?? Text::_($this->params->get('onerrorpayment', 'PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED')));
                return $this->_getLayout('message', $vars);
            }

            // NVP completion stamped billing_agreement_id and
            // transaction_status=Completed onto the order. Render the
            // postpayment template now and let CheckoutController dispatch
            // onJ2CommerceAfterPayment via the no-paction branch (which writes
            // the metakey, creates the subscription row, and sends emails).
            $vars->onafterpayment_text = Text::_($this->params->get('onafterpayment', ''));

            return $this->_getLayout('postpayment', $vars) . $this->base->_displayArticle();
        }

        switch ($paction) {
            case 'display':
                $vars->onafterpayment_text = Text::_($this->params->get('onafterpayment', ''));
                $html                      = $this->_getLayout('postpayment', $vars);
                $html .= $this->base->_displayArticle();
                $this->log('_postPayment: Displaying success message');
                break;

            case 'cancel':
                $vars->message = Text::_($this->params->get('oncancelpayment', 'PLG_J2COMMERCE_PAYMENT_PAYPAL_CANCELLED'));
                $html          = $this->_getLayout('message', $vars);
                $this->log('_postPayment: Payment cancelled by user');
                break;

            default:
                $vars->message = Text::_($this->params->get('onerrorpayment', 'PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'));
                $html          = $this->_getLayout('message', $vars);
                $this->log('_postPayment: Payment error - paction: ' . $paction, Log::ERROR);
                break;
        }

        return $html;
    }

    /**
     * True when the given order has already been finalised at PayPal
     * (transaction_status === 'Completed'). Used as a short-circuit in
     * _postPayment so a refresh / replay of the return URL doesn't re-call
     * the gateway.
     */
    private function isAlreadyFinalized(string $orderIdString): bool
    {
        if ($orderIdString === '') {
            return false;
        }

        try {
            $orderTable = Factory::getApplication()
                ->bootComponent('com_j2commerce')
                ->getMVCFactory()
                ->createTable('Order', 'Administrator');

            if (!$orderTable->load(['order_id' => $orderIdString])) {
                return false;
            }

            return strtolower((string) ($orderTable->transaction_status ?? '')) === 'completed';
        } catch (\Throwable $e) {
            $this->log('isAlreadyFinalized exception: ' . $e->getMessage(), Log::ERROR);

            return false;
        }
    }

    /** With $vaultSetup the buyer is asked to save PayPal as a payment method and no PayPal order is created yet. */
    public function createPayPalOrder(array $data, bool $vaultSetup = false): array
    {
        try {
            $orderId = $data['order_id'] ?? '';

            if (empty($orderId)) {
                $this->log('createPayPalOrder: Missing order_id in request', Log::ERROR);
                return ['success' => false, 'error' => 'Missing order_id'];
            }

            $this->log('createPayPalOrder: Starting order creation for order_id: ' . $orderId);

            $orderTable = Factory::getApplication()
                ->bootComponent('com_j2commerce')
                ->getMVCFactory()
                ->createTable('Order', 'Administrator');

            if (!$orderTable->load(['order_id' => $orderId])) {
                $this->log('createPayPalOrder: Order not found - order_id: ' . $orderId, Log::ERROR);
                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_ORDER_NOT_FOUND')];
            }

            if ($this->hasPendingPayment($orderTable)) {
                return [
                    'success' => false,
                    'pending' => true,
                    'error'   => Text::_('COM_J2COMMERCE_PAYPAL_PAYMENT_PENDING'),
                ];
            }

            // The same entry rule capturePayPalOrder() applies, so a new PayPal order cannot
            // replace the binding of an order that is no longer awaiting payment.
            if (
                !PayPalOrderStates::isAwaitingPayment((int) $orderTable->order_state_id, $this->params)
                || (float) ($orderTable->order_refund ?? 0) > 0
                || PayPalOrderStates::isSettledOrSettling((string) ($orderTable->transaction_status ?? ''))
            ) {
                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST')];
            }

            $currency = $this->getCurrency($orderTable);

            if (!PayPalCurrencyHelper::isValid($currency)) {
                $this->log('createPayPalOrder: Unsupported currency - ' . $currency, Log::ERROR);
                return [
                    'success' => false,
                    'error'   => Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_CURRENCY_NOT_SUPPORTED', $currency),
                ];
            }

            $orderData = $this->buildOrderData($orderTable, $orderId, $currency);

            $this->log('createPayPalOrder: Sending order data to PayPal API - order_id: ' . $orderId . ', total: ' . $orderData['total'] . ' ' . $currency . ', items: ' . \count($orderData['items']));

            $orders = $this->getPayPalOrders();
            $root   = rtrim(Uri::root(), '/') . '/';
            $result = $vaultSetup ? $orders->createSetupToken($root, $root) : $orders->createOrder($orderData);
            $refKey = $vaultSetup ? 'vault_setup_token' : 'paypal_order_id';

            $this->log('createPayPalOrder: PayPal API response - status: ' . $result['status']);

            if ($result['status'] >= 200 && $result['status'] < 300) {
                $paypalOrderId = (string) ($result['body']['id'] ?? '');

                if ($paypalOrderId === '' || !$this->bindPayPalReference($orderTable, [$refKey => $paypalOrderId])) {
                    $this->log(
                        $paypalOrderId === ''
                            ? 'createPayPalOrder: PayPal returned no id for order ' . $orderId
                            : 'createPayPalOrder: order ' . $orderId . ' stopped awaiting payment during the call',
                        Log::ERROR
                    );

                    return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST')];
                }

                if ($vaultSetup && $this->vaultRefused()) {
                    $this->vaultRefused(false);
                }

                $this->log('createPayPalOrder: Success - ' . $refKey . ($vaultSetup ? '' : ': ' . $paypalOrderId));
                return ['success' => true, $refKey => $paypalOrderId];
            }

            // PayPal refuses the request itself when the account may not save payment methods.
            if ($vaultSetup && $result['status'] === 403) {
                $this->log('createPayPalOrder: saving payment methods is not available on this PayPal account (HTTP ' . $result['status'] . ')', Log::ERROR);
                $this->vaultRefused(true);

                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_VAULT_NOT_AVAILABLE')];
            }

            $errorMessage = $result['body']['message'] ?? 'PayPal order creation failed';
            $details      = $result['body']['details'] ?? [];
            $detailStr    = !empty($details) ? ' Details: ' . json_encode($details) : '';
            $this->log("createPayPalOrder: Failed (HTTP {$result['status']}) - $errorMessage$detailStr", Log::ERROR);

            return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED')];
        } catch (\Throwable $e) {
            $this->log('createPayPalOrder: Exception - ' . $e->getMessage(), Log::ERROR);
            Factory::getApplication()->getLogger()->error(
                'PayPal order creation exception: ' . $e->getMessage(),
                ['category' => 'j2commerce.paypal']
            );

            return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED')];
        }
    }

    /**
     * The saved method is kept on the order with the approval it came from. A later approval replaces
     * it only after PayPal refused the earlier charge: while that answer is unknown the same request
     * is repeated, so one order is never charged on two methods.
     *
     * @param array<string, mixed> $details
     * @return array{status: int, body: array<string, mixed>}
     */
    private function chargeApprovedSetup(object $orderTable, string $setupToken, array $details): array
    {
        $orders  = $this->getPayPalOrders();
        $vaultId = (string) ($details['paypal_vault_id'] ?? '');
        // The marker names this order: a renewal order starts as a copy of another order's details.
        $open    = (string) ($details['vault_charge_open'] ?? '') === (string) $orderTable->order_id;
        $zero    = CurrencyHelper::gatewayAmount($orderTable) <= 0.0 && (float) $orderTable->order_total <= 0.0;

        if ($vaultId === '' || (!$open && !hash_equals((string) ($details['vault_id_token'] ?? ''), $setupToken))) {
            $token   = $orders->createPaymentToken($setupToken);
            $vaultId = $token['status'] >= 200 && $token['status'] < 300 ? (string) ($token['body']['id'] ?? '') : '';

            if ($vaultId === '') {
                $this->log('chargeApprovedSetup: no saved payment method for order ' . $orderTable->order_id . ' (HTTP ' . $token['status'] . ')', Log::ERROR);

                return ['status' => $token['status'] >= 400 ? $token['status'] : 502, 'body' => $token['body'], 'unsent' => true];
            }
        }

        $orderId = (string) $orderTable->order_id;
        $data    = $zero ? [] : $this->buildOrderData($orderTable, $orderId, $this->getCurrency($orderTable));

        // Checked before the attempt is opened: a charge that cannot be built is never sent, so nothing may wait on it.
        if (!$zero && !$open) {
            try {
                $orders->assertBuildable($data);
            } catch (\RuntimeException $e) {
                $this->log('chargeApprovedSetup: order ' . $orderId . ' cannot be charged - ' . $e->getMessage(), Log::ERROR);

                return ['status' => 422, 'body' => [], 'unsent' => true];
            }
        }

        // A renewal order leaves the subscription's plan at PayPal here, in the same order as a
        // scheduled renewal: the plan is stopped, then its payments are read. The saved method is
        // put on the order first, and the order is marked for its charge only afterwards, so no
        // other request can send the charge while the plan is still being settled.
        $renewalOf = (int) ($orderTable->subscription_id ?? 0);

        if (!$open && $renewalOf > 0) {
            if (!$this->bindPayPalReference($orderTable, ['paypal_vault_id' => $vaultId, 'vault_id_token' => $setupToken, 'paypal_order_id' => ''], $vaultId)) {
                $this->log('chargeApprovedSetup: order ' . $orderId . ' changed during the request', Log::ERROR);

                return ['status' => 409, 'body' => [], 'unsent' => true];
            }

            if (!$this->retirePlan($renewalOf, $orderId, (string) ($orderTable->created_on ?? ''))) {
                $this->log('chargeApprovedSetup: PayPal plan of renewal order ' . $orderId . ' is not settled; saved method not charged', Log::ERROR);

                return ['status' => 503, 'body' => [], 'unsent' => true];
            }
        }

        if (!$open && !$this->bindPayPalReference($orderTable, [
            'paypal_vault_id'   => $vaultId,
            'vault_id_token'    => $setupToken,
            'vault_charge_open' => $zero ? '' : (string) $orderTable->order_id,
            'vault_charge_by'   => 'buyer',
            'vault_opened_at'   => time(),
            // A renewal order starts as a copy of another order's details.
            'paypal_order_id' => '',
        ], $vaultId)) {
            $this->log('chargeApprovedSetup: order ' . $orderTable->order_id . ' changed during the request', Log::ERROR);

            return ['status' => 409, 'body' => [], 'unsent' => true];
        }

        // Nothing to pay today: the saved method is all this order needs.
        if ($zero) {
            return ['status' => 200, 'body' => ['purchase_units' => [['payments' => ['captures' => [[
                'id'     => '',
                'status' => 'COMPLETED',
                'amount' => ['value' => '0', 'currency_code' => $this->getCurrency($orderTable)],
            ]]]]]]];
        }

        // The attempt number is read once the order is marked: a renewal run may have closed an
        // attempt since the details were read, and the charge, its record and every repeat use one number.
        $attempt = (int) ($details['vault_attempt'] ?? 0);

        if (!$open) {
            $marked = $this->storedAttempt($orderTable, $vaultId);

            // A mark that is no longer this request's belongs to a newer attempt: nothing is sent.
            if ($marked === null) {
                return ['status' => 409, 'body' => [], 'unsent' => true];
            }

            $attempt = $marked;
        }

        return ['attempt' => $attempt] + $orders->chargeVaultToken(
            $vaultId,
            $data,
            // A charge a renewal run left unanswered is repeated exactly as it was sent.
            !$open || (string) ($details['vault_charge_by'] ?? '') !== 'store',
            $attempt
        );
    }

    /** The attempt number of the charge this order is marked for on the given saved method; null when the mark is another request's. */
    private function storedAttempt(object $orderTable, string $vaultId): ?int
    {
        $db      = $this->getDatabase();
        $orderPk = (int) $orderTable->j2commerce_order_id;
        $details = PayPalOrderStates::details((string) $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('transaction_details'))
                ->from($db->quoteName('#__j2commerce_orders'))
                ->where($db->quoteName('j2commerce_order_id') . ' = :pk')
                ->bind(':pk', $orderPk, ParameterType::INTEGER)
        )->loadResult());

        return (string) ($details['vault_charge_open'] ?? '') === (string) $orderTable->order_id && (string) ($details['paypal_vault_id'] ?? '') === $vaultId
            ? (int) ($details['vault_attempt'] ?? 0)
            : null;
    }

    /**
     * Records PayPal's order id, which the capture webhooks match on, and closes the attempt after a
     * refusal so the buyer's next approval is used and sent as a new request.
     *
     * @param array<string, mixed> $details
     * @param array{status: int, body: array<string, mixed>} $result
     */
    private function noteSetupCharge(object $orderTable, array $details, array $result): void
    {
        $status  = (int) $result['status'];
        $capture = strtoupper((string) ($result['body']['purchase_units'][0]['payments']['captures'][0]['status'] ?? ''));
        $issue   = (string) ($result['body']['details'][0]['issue'] ?? $result['body']['name'] ?? '');
        // 409, 429, a duplicate invoice and an in-flight duplicate request: PayPal may have charged, so the attempt stays open.
        $unknown = \in_array($status, [409, 429], true) || !empty($result['uncertain']) || \in_array($issue, ['DUPLICATE_INVOICE_ID', 'ORDER_ALREADY_CAPTURED'], true) || str_contains($issue, 'PREVIOUS_REQUEST') || str_contains($issue, 'IN_PROGRESS');
        // A repeat of an unanswered charge is closed only by PayPal's verdict on the payment itself:
        // an error about the request (401, 403) says nothing about the first one.
        $repeat  = (string) ($details['vault_charge_open'] ?? '') === (string) $orderTable->order_id;
        // An answer to a request that never reached the charge closes nothing: another request may hold the attempt.
        $refused = empty($result['unsent']) && (
            ($status >= 400 && $status < 500 && !$unknown && (!$repeat || \in_array($issue, self::TERMINAL_REFUSALS, true)))
            || \in_array($capture, ['DECLINED', 'FAILED'], true)
        );
        $keys    = [];

        if ((string) ($result['body']['id'] ?? '') !== '') {
            $keys['paypal_order_id'] = (string) $result['body']['id'];
        }

        if ($refused) {
            $keys['vault_charge_open'] = '';
            $keys['vault_attempt']     = (int) ($result['attempt'] ?? $details['vault_attempt'] ?? 0) + 1;

            if (isset($keys['paypal_order_id'])) {
                $keys['vault_refused'] = [$keys['paypal_order_id']];
            }
        }

        if ($keys !== [] && !$this->bindPayPalReference($orderTable, $keys, '', (int) ($result['attempt'] ?? $details['vault_attempt'] ?? 0))) {
            $this->log('noteSetupCharge: could not record the PayPal reference on order ' . $orderTable->order_id, Log::ERROR);
        }
    }

    /** @return array<string, mixed> */
    private function buildOrderData(object $orderTable, string $orderId, string $currency): array
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true);

        $query->select($db->quoteName(['orderitem_name', 'orderitem_quantity', 'orderitem_finalprice', 'orderitem_sku']))
            ->from($db->quoteName('#__j2commerce_orderitems'))
            ->where($db->quoteName('order_id') . ' = :order_id')
            ->bind(':order_id', $orderId);

        $db->setQuery($query);
        $orderItems = $db->loadObjectList();

        $items = [];

        foreach ($orderItems as $item) {
            $quantity = max(1, (int) $item->orderitem_quantity);

            // orderitem_finalprice is the line as order_subtotal counts it: option prices
            // included and any plugin line discount already taken off.
            $items[] = [
                'name'        => $item->orderitem_name,
                'quantity'    => $quantity,
                'unit_amount' => CurrencyHelper::convertForOrder((float) $item->orderitem_finalprice / $quantity, $orderTable),
                'sku'         => $item->orderitem_sku ?? '',
            ];
        }

        $shipping = CurrencyHelper::convertForOrder((float) $orderTable->order_shipping, $orderTable);

        if (ConfigHelper::pricesIncludeTax()) {
            // Prices are tax-inclusive: orderitem_price and order_shipping already contain
            // the tax. Sending order_tax / order_shipping_tax as a separate tax_total would
            // double-charge the customer. Set tax_total to zero so the breakdown is:
            // item_total (incl.) + shipping (incl.) + 0 = order_total.
            $tax = 0.0;
        } else {
            // Prices are tax-exclusive: add both product and shipping taxes explicitly.
            $tax = CurrencyHelper::convertForOrder((float) $orderTable->order_tax + (float) $orderTable->order_shipping_tax, $orderTable);
        }
        $discount = CurrencyHelper::convertForOrder((float) $orderTable->order_discount + (float) $orderTable->order_credit, $orderTable);
        // Fees and their tax are carried in order_surcharge, not order_tax.
        $handling = CurrencyHelper::convertForOrder((float) $orderTable->order_surcharge, $orderTable);
        $total    = CurrencyHelper::gatewayAmount($orderTable);

        return [
            'order_id'            => $orderId,
            'j2commerce_order_id' => $orderTable->j2commerce_order_id ?? $orderId,
            'invoice_id'          => $orderTable->invoice_prefix . $orderId,
            'currency_code'       => $currency,
            'total'               => $total,
            'shipping'            => $shipping,
            'tax'                 => $tax,
            'discount'            => $discount,
            'handling'            => $handling,
            'items'               => $items,
        ];
    }

    /** With $setupToken the buyer approved saving PayPal: the saved method is created and charged for this order. */
    public function capturePayPalOrder(string $paypalOrderId, string $orderId, ?string $setupToken = null): array
    {
        $placementLocks = [];

        try {
            $this->log('capturePayPalOrder: Starting capture - paypal_order_id: ' . $paypalOrderId . ', order_id: ' . $orderId);

            // Placement on the same coupon or voucher is serialised from here until the order is
            // stored, as confirmPayment() does for the other gateways. The buyer's return and the
            // approval webhook both come through here, so one check covers both.
            $placementLocks = RedemptionHelper::acquireLocks(RedemptionHelper::lockKeys($orderId));

            if ($placementLocks === null) {
                $placementLocks = [];
                $this->log('capturePayPalOrder: placement locks not available - order_id: ' . $orderId, Log::ERROR);

                // Nothing has been captured yet, so the webhook is told to try again.
                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), 'transient' => true];
            }

            $orderTable = Factory::getApplication()
                ->bootComponent('com_j2commerce')
                ->getMVCFactory()
                ->createTable('Order', 'Administrator');

            if (!$orderTable->load(['order_id' => $orderId])) {
                $this->log('capturePayPalOrder: Order not found - order_id: ' . $orderId, Log::ERROR);
                return [
                    'success' => false,
                    'error'   => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_ORDER_NOT_FOUND'),
                ];
            }

            // The PayPal order id must match the one stored on this local order.
            $storedDetails = json_decode($orderTable->transaction_details ?? '{}', true);
            $boundPayPalId = (string) ($storedDetails[$setupToken === null ? 'paypal_order_id' : 'vault_setup_token'] ?? '');

            if ($boundPayPalId === '' || !hash_equals($boundPayPalId, $setupToken ?? $paypalOrderId)) {
                $this->log('capturePayPalOrder: PayPal order id not bound to local order - order_id: ' . $orderId, Log::ERROR);
                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST')];
            }

            if ($this->hasPendingPayment($orderTable)) {
                return [
                    'success' => false,
                    'pending' => true,
                    'error'   => Text::_('COM_J2COMMERCE_PAYPAL_PAYMENT_PENDING'),
                ];
            }

            // Only an order still awaiting payment may be captured. A settled, cancelled or
            // refunded order cannot be flipped.
            if (
                !PayPalOrderStates::isAwaitingPayment((int) $orderTable->order_state_id, $this->params)
                || (float) ($orderTable->order_refund ?? 0) > 0
            ) {
                // The approval webhook may have captured and stored this order before the buyer's
                // own request arrived: the buyer has paid, so they are sent on, not told it failed.
                if (
                    (float) ($orderTable->order_refund ?? 0) <= 0
                    && PayPalOrderStates::isSettledOrSettling((string) ($orderTable->transaction_status ?? ''))
                ) {
                    return $this->settledElsewhere($orderTable, 'capture_id', true);
                }

                $this->log('capturePayPalOrder: Order not in a capturable state - order_id: ' . $orderId . ', state: ' . $orderTable->order_state_id, Log::ERROR);
                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST')];
            }

            // Not a failed order whose gift card value has gone back on the card (core rule). Checked
            // here rather than at the controller, so the approval webhook's capture is held to it too.
            if (($refusal = RedemptionHelper::blocksRepayment($orderTable)) !== null) {
                return ['success' => false, 'error' => $refusal];
            }

            // Not an order whose coupon or voucher another order has used up since the confirm step.
            // Refused before the capture call, so no money has moved.
            if (($refusal = $this->blocksCheckoutPlacement($orderTable)) !== null) {
                $this->log('capturePayPalOrder: discount no longer redeemable - order_id: ' . $orderId . ': ' . $refusal, Log::ERROR);

                return ['success' => false, 'error' => $refusal];
            }

            // A checkout that began before the store ran its own renewals may have left an approved
            // PayPal-side plan on this order. It is stopped first, or PayPal would bill it as well.
            $stalePlan = \is_array($storedDetails) ? (string) ($storedDetails['paypal_subscription_id'] ?? '') : '';
            $renewalOf = (int) ($orderTable->subscription_id ?? 0);

            if ($setupToken !== null && $stalePlan !== '' && $renewalOf === 0) {
                $stopped = false;

                try {
                    $plans   = $this->getPayPalSubscriptions();
                    $remote  = $plans->getSubscriptionDetails($stalePlan);
                    $billing = \in_array(strtoupper((string) ($remote['body']['status'] ?? '')), ['APPROVED', 'ACTIVE', 'SUSPENDED'], true);

                    // A plan the buyer never approved, or one PayPal no longer knows, cannot bill.
                    $stopped = (int) $remote['status'] === 404
                        || ((int) $remote['status'] === 200 && (string) ($remote['body']['status'] ?? '') !== '' && !$billing)
                        || ($billing && $plans->cancelSubscription($stalePlan, 'Replaced by a saved payment method'));

                    // Read once the plan is stopped, so the answer stands: a plan that has taken a
                    // payment already makes a charge on the saved method a second one.
                    $after = $stopped && (int) $remote['status'] !== 404 ? $plans->getSubscriptionDetails($stalePlan) : null;

                    if ($after !== null && (
                        (int) $after['status'] !== 200
                        || (string) ($after['body']['status'] ?? '') === ''
                        || \in_array(strtoupper((string) $after['body']['status']), ['APPROVED', 'ACTIVE', 'SUSPENDED'], true)
                    )) {
                        $stopped = false;
                    } elseif ($after !== null && isset($after['body']['billing_info']['last_payment'])) {
                        $this->log('capturePayPalOrder: PayPal plan on order ' . $orderId . ' has already taken a payment', Log::ERROR);
                        PayPalOrderStates::addHistoryOnce(
                            $this->getDatabase(),
                            $orderTable,
                            Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_PLAN_ALREADY_BILLED', $stalePlan)
                        );

                        return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED')];
                    }
                } catch (\Throwable $e) {
                    $stopped = false;
                    $this->log('capturePayPalOrder: PayPal plan stop exception - ' . $e->getMessage(), Log::ERROR);
                }

                if (!$stopped) {
                    $this->log('capturePayPalOrder: PayPal plan on order ' . $orderId . ' could not be stopped', Log::ERROR);

                    return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), 'transient' => true];
                }
            }

            $this->log('capturePayPalOrder: Sending capture request to PayPal API');

            $orders = $this->getPayPalOrders();
            $result = $setupToken === null
                ? $orders->captureOrder($paypalOrderId)
                : $this->chargeApprovedSetup($orderTable, $setupToken, \is_array($storedDetails) ? $storedDetails : []);

            if ($setupToken !== null) {
                // Another request for this order got there first: the buyer is sent on if it is paid.
                if (
                    $result['status'] === 409
                    && $orderTable->load((int) $orderTable->j2commerce_order_id)
                    && PayPalOrderStates::isSettledOrSettling((string) ($orderTable->transaction_status ?? ''))
                ) {
                    return $this->settledElsewhere($orderTable, 'capture_id', true);
                }

                $this->noteSetupCharge($orderTable, \is_array($storedDetails) ? $storedDetails : [], $result);
            }

            $this->log('capturePayPalOrder: PayPal API response - status: ' . $result['status']);

            // The buyer's return and the approval webhook can both capture the same order. The one
            // PayPal refuses reads the capture back and joins the settlement claim below, so it does
            // not report a payment the buyer has made as failed.
            if (
                $result['status'] === 422
                && ($result['body']['details'][0]['issue'] ?? '') === 'ORDER_ALREADY_CAPTURED'
            ) {
                $this->log('capturePayPalOrder: Order already captured - reading the capture back');
                $result = $orders->getOrder($paypalOrderId);
            }

            if ($result['status'] >= 200 && $result['status'] < 300) {
                $capture = $result['body']['purchase_units'][0]['payments']['captures'][0] ?? null;

                if (!$capture) {
                    $this->log('capturePayPalOrder: No capture data in response', Log::ERROR);
                    return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED')];
                }

                $captureId     = $capture['id'] ?? '';
                $captureStatus = $capture['status'] ?? '';

                // Compare the captured amount and currency against the local order before
                // writing any paid state — a mismatched capture is logged for manual review.
                $captureAmount   = (float) ($capture['amount']['value'] ?? 0);
                $captureCurrency = (string) ($capture['amount']['currency_code'] ?? '');
                $expectedCcy     = $this->getCurrency($orderTable);
                $expectedAmount  = (float) PayPalCurrencyHelper::format(CurrencyHelper::gatewayAmount($orderTable), $expectedCcy);

                if (
                    $captureCurrency !== $expectedCcy
                    || !PayPalCurrencyHelper::sameAmount($captureAmount, $expectedAmount, $expectedCcy)
                ) {
                    $this->log(
                        'capturePayPalOrder: Amount/currency mismatch - captured ' . $captureAmount . ' ' . $captureCurrency
                        . ', expected ' . $expectedAmount . ' ' . $expectedCcy . ' for order_id: ' . $orderId,
                        Log::ERROR
                    );
                    Factory::getApplication()->getLogger()->error(
                        'PayPal capture amount mismatch — manual review required',
                        ['category' => 'j2commerce.paypal', 'order_id' => $orderId, 'captured' => $captureAmount . ' ' . $captureCurrency, 'expected' => $expectedAmount . ' ' . $expectedCcy]
                    );

                    // Surface it on the order page too — the buyer's money was captured
                    // but the order stays unpaid until staff review. Once only: the buyer's capture,
                    // the approval webhook and its redeliveries all read the same capture back.
                    PayPalOrderStates::addHistoryOnce($this->getDatabase(), $orderTable, Text::sprintf(
                        'COM_J2COMMERCE_ORDER_HISTORY_PAYMENT_MISMATCH',
                        $captureAmount . ' ' . $captureCurrency,
                        $expectedAmount . ' ' . $expectedCcy
                    ));

                    return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST')];
                }

                // Only a COMPLETED capture has moved the money. A pending one (an eCheck, a held
                // payment) is settled by the capture webhooks, so the order stays awaiting payment:
                // a status change here would read as a finished payment to the confirm step.
                if ($captureStatus !== 'COMPLETED') {
                    return $this->recordUnsettledPayment($orderTable, $captureId, $captureStatus, [
                        'capture_id'       => $captureId,
                        'capture_status'   => $captureStatus,
                        'captured_at'      => date('Y-m-d H:i:s'),
                        'capture_response' => $result['body'],
                    ], 'capture_id');
                }

                // The capture webhook, or a second checkout request for the same PayPal order, may
                // settle this order too. Only the claim owner stores it and runs the follow-ups.
                $orderPk     = (int) $orderTable->j2commerce_order_id;
                $priorStatus = (string) ($orderTable->transaction_status ?? '');

                $this->log('capturePayPalOrder: Capture successful - capture_id: ' . $captureId . ', status: ' . $captureStatus);

                // Written before the claim and the store, so a retry after either fails still
                // dedupes on the capture id; the money has moved either way.
                if ($captureId !== '') {
                    OrderTransactionHelper::addCharge(
                        $orderPk,
                        $this->_name,
                        $captureId,
                        $captureAmount,
                        $captureCurrency
                    );
                }

                $claim = PayPalOrderStates::claimSettlement($this->getDatabase(), $orderPk, $this->params);

                if ($claim === null) {
                    return $orderTable->load($orderPk)
                        ? $this->settledElsewhere($orderTable, 'capture_id', true)
                        : ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_INVALID_REQUEST')];
                }

                // Any failure from here on hands the claim back: a claim left held would stop the
                // capture webhook from ever settling an order the buyer has paid for.
                $outcome = PayPalOrderStates::storeUnderClaim(
                    $this->getDatabase(),
                    $orderPk,
                    $claim,
                    $priorStatus,
                    function () use ($orderTable, $orderPk, $captureId, $captureStatus, $result): bool {
                        // Reloaded under the row lock, so an edit made during the PayPal call stays.
                        if (!$orderTable->load($orderPk)) {
                            return false;
                        }

                        $orderTable->transaction_id     = $captureId;
                        $orderTable->transaction_status = $captureStatus;

                        $this->applyConfirmedState(
                            $orderTable,
                            PayPalOrderStates::resolve($this->params, PayPalOrderStates::CONFIRMED)
                        );

                        $transactionDetails = PayPalOrderStates::details((string) $orderTable->transaction_details);

                        $transactionDetails['capture_id']       = $captureId;
                        $transactionDetails['capture_status']   = $captureStatus;
                        $transactionDetails['captured_at']      = date('Y-m-d H:i:s');
                        $transactionDetails['capture_response'] = $result['body'];
                        $orderTable->transaction_details        = json_encode(PayPalOrderStates::withFollowUpsPending($transactionDetails));

                        return (bool) $orderTable->store();
                    }
                );

                if ($outcome === 'stored') {
                    // The order is stored: nothing past this point may report the payment as failed.
                    try {
                        OrderHistoryHelper::add(
                            orderId: $orderTable->order_id,
                            comment: Text::sprintf(
                                'COM_J2COMMERCE_ORDER_HISTORY_PAYMENT_RECEIVED',
                                Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL')
                            ),
                            orderStateId: (int) $orderTable->order_state_id
                        );
                    } catch (\Throwable $e) {
                        $this->log('capturePayPalOrder: history write failed - ' . $e->getMessage(), Log::ERROR);
                    }

                    // The Smart Buttons flow lands on the confirmation view and never reaches
                    // confirmPayment(), which is what dispatches AfterPayment on every other path.
                    $this->dispatchAfterPayment($orderTable);
                    PayPalOrderStates::completeFollowUps($this->getDatabase(), $orderTable);

                    $this->log('capturePayPalOrder: Order updated successfully');
                    return [
                        'success'                  => true,
                        'redirect'                 => $this->payment->getReturnUrl(),
                        'after_payment_dispatched' => true,
                    ];
                }

                // A takeover now owns the claim and settles the payment the buyer has made.
                if ($outcome === 'lost') {
                    return [
                        'success' => false,
                        'pending' => true,
                        'error'   => Text::_('COM_J2COMMERCE_PAYPAL_PAYMENT_PENDING'),
                    ];
                }

                $this->log('capturePayPalOrder: Failed to store order - ' . $orderTable->getError(), Log::ERROR);
                return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED')];
            }

            $errorMessage = $result['body']['message'] ?? 'PayPal capture failed';
            $this->log("capturePayPalOrder: Capture failed - $errorMessage", Log::ERROR);
            Factory::getApplication()->getLogger()->error(
                "PayPal capture failed: $errorMessage",
                [
                    'category' => 'j2commerce.paypal',
                    'name'     => $result['body']['name'] ?? '',
                    'debug_id' => $result['body']['debug_id'] ?? '',
                ]
            );

            // The checkout script restarts PayPal's own flow on a declined card, so the issue code
            // travels on its own field; the message stays a translated string. `transient` marks a
            // failure PayPal may succeed on later (no response, 429, 5xx), so the approval webhook
            // answers 503 and PayPal redelivers.
            return [
                'success'   => false,
                'error'     => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'),
                'code'      => (string) ($result['body']['details'][0]['issue'] ?? ''),
                'transient' => $result['status'] === 0 || $result['status'] === 429 || $result['status'] >= 500,
            ];
        } catch (\Throwable $e) {
            $this->log('capturePayPalOrder: Exception - ' . $e->getMessage(), Log::ERROR);
            Factory::getApplication()->getLogger()->error(
                'PayPal capture exception: ' . $e->getMessage(),
                ['category' => 'j2commerce.paypal']
            );

            return ['success' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED'), 'transient' => true];
        } finally {
            RedemptionHelper::releaseLocks($placementLocks);
        }
    }

    private function getPayPalClient(): PayPalClient
    {
        if (!$this->paypalClient) {
            $sandbox  = (bool) $this->params->get('sandbox', 0);
            $clientId = $sandbox
                ? $this->params->get('sandbox_client_id', '')
                : $this->params->get('client_id', '');
            $clientSecret = $sandbox
                ? $this->params->get('sandbox_client_secret', '')
                : $this->params->get('client_secret', '');

            $this->paypalClient = new PayPalClient($clientId, $clientSecret, $sandbox, $this->isDebug());
        }

        return $this->paypalClient;
    }

    private function getPayPalOrders(): PayPalOrders
    {
        if (!$this->paypalOrders) {
            $this->paypalOrders = new PayPalOrders($this->getPayPalClient());
        }

        return $this->paypalOrders;
    }

    private function getPayPalWebhooks(): PayPalWebhooks
    {
        if (!$this->paypalWebhooks) {
            $sandbox              = (bool) $this->params->get('sandbox', 0);
            $webhookId            = $sandbox
                ? $this->params->get('sandbox_webhook_id', '')
                : $this->params->get('webhook_id', '');
            $this->paypalWebhooks = new PayPalWebhooks(
                $this->getPayPalClient(),
                $webhookId,
                $this->getDatabase(),
                $this->capturePayPalOrder(...),
                $this->finalizePayPalSubscriptionApproval(...),
                $this->createPaidRenewalOrder(...)
            );
        }

        return $this->paypalWebhooks;
    }

    /**
     * PayPal billed a renewal on its own schedule: copy the subscription's template order, then mark the
     * copy paid with the sale (ledger charge, transaction id, confirmed status, history).
     * Null when no order could be created; an order that could not be marked paid is still returned and logged.
     * $advanced is set when marking the order paid already moved the subscription's schedule.
     */
    private function createPaidRenewalOrder(object $subscription, string $saleId, float $amount, string $currency, bool &$advanced = false): ?object
    {
        $advanced = false;

        if (!class_exists(SubscriptionRenewalHelper::class)
            || !method_exists(SubscriptionRenewalHelper::class, 'createRenewalOrderForBilledCycle')) {
            return null;
        }

        $order = SubscriptionRenewalHelper::createRenewalOrderForBilledCycle($subscription, $this->getDatabase());

        if ($order === null) {
            return null;
        }

        // The sale was already compared with the parent order; the new order carries its own total, and
        // a payment is only written on an order it matches. A mismatch leaves the order unpaid for staff.
        $orderTable = Factory::getApplication()
            ->bootComponent('com_j2commerce')
            ->getMVCFactory()
            ->createTable('Order', 'Administrator');

        if (!$orderTable->load(['order_id' => (string) ($order->order_id ?? '')])) {
            $this->log('Renewal order ' . ($order->order_id ?? '') . ' created but could not be loaded to check sale ' . $saleId . '; not marked paid', Log::ERROR);

            return $order;
        }

        if (
            strtoupper($this->getCurrency($orderTable)) !== strtoupper($currency)
            || !PayPalCurrencyHelper::sameAmount($amount, CurrencyHelper::gatewayAmount($orderTable), $currency)
        ) {
            $this->log(
                'Renewal order ' . ($order->order_id ?? '') . ' created but sale ' . $saleId . ' (' . $amount . ' ' . $currency
                . ') does not match its total; not marked paid, reconcile it manually',
                Log::ERROR
            );

            return $order;
        }

        if (!$this->finalizeRenewalOrder($order, $saleId, $amount, $currency, ['paypal_sale_id' => $saleId], 'subscription_renewal', 'Sale', $advanced)) {
            $this->log('Renewal order ' . ($order->order_id ?? '') . ' created but not marked paid for sale ' . $saleId, Log::ERROR);
        }

        return $order;
    }

    private function getPayPalRefunds(): PayPalRefunds
    {
        if (!$this->paypalRefunds) {
            $this->paypalRefunds = new PayPalRefunds($this->getPayPalClient());
        }

        return $this->paypalRefunds;
    }

    private function getPayPalSubscriptions(): PayPalSubscriptions
    {
        if (!$this->paypalSubscriptions) {
            $this->paypalSubscriptions = new PayPalSubscriptions($this->getPayPalClient());
        }

        return $this->paypalSubscriptions;
    }

    /**
     * NVP client for legacy J2Store BAID renewals (Path C hybrid).
     *
     * Credential selection follows availability, NOT the site's REST sandbox
     * toggle:
     *   - When site is sandbox=1: prefer sandbox NVP creds; fall back to live
     *     NVP creds if sandbox creds are blank (PayPal stopped issuing sandbox
     *     NVP to new merchants — live-only is common for J2Store migrants).
     *   - When site is sandbox=0: live NVP creds only.
     *
     * The fallback logs a warning each time it's used so admins know they're
     * hitting live PayPal endpoints during sandbox testing. Migrated BAIDs are
     * live-account-issued anyway, so a live-NVP fallback is the only way to
     * actually exercise renewals against real BAIDs.
     *
     * Returns a configured client even when ALL credentials are blank — caller
     * checks ->isConfigured() before invoking renewal methods.
     */
    private function getPayPalNvp(): PayPalNvpClient
    {
        if (!$this->paypalNvp) {
            $siteSandbox = (bool) (int) $this->params->get('sandbox', 0);

            $sandboxUser = (string) $this->params->get('sandbox_api_username', '');
            $sandboxPwd  = (string) $this->params->get('sandbox_api_password', '');
            $sandboxSig  = (string) $this->params->get('sandbox_api_signature', '');
            $liveUser    = (string) $this->params->get('api_username', '');
            $livePwd     = (string) $this->params->get('api_password', '');
            $liveSig     = (string) $this->params->get('api_signature', '');

            $sandboxConfigured = $sandboxUser !== '' && $sandboxPwd !== '' && $sandboxSig !== '';
            $liveConfigured    = $liveUser !== '' && $livePwd !== '' && $liveSig !== '';

            // Pick which credential set + endpoint to use:
            //   - Sandbox creds available → use sandbox endpoint
            //   - No sandbox creds but live creds available → use live endpoint
            //     (warn when this happens during sandbox-mode testing)
            //   - Neither → empty client; isConfigured() returns false
            if ($siteSandbox && $sandboxConfigured) {
                $useSandbox = true;
                $useUser    = $sandboxUser;
                $usePwd     = $sandboxPwd;
                $useSig     = $sandboxSig;
            } elseif ($liveConfigured) {
                $useSandbox = false;
                $useUser    = $liveUser;
                $usePwd     = $livePwd;
                $useSig     = $liveSig;

                if ($siteSandbox) {
                    $this->log(
                        'NVP fallback: site is sandbox=1 but only LIVE NVP credentials are configured — NVP renewals will hit api-3t.paypal.com against your LIVE PayPal account. This is intentional for testing migrated J2Store BAIDs (which are live-account-issued).',
                        Log::WARNING
                    );
                }
            } else {
                $useSandbox = $siteSandbox;
                $useUser    = '';
                $usePwd     = '';
                $useSig     = '';
            }

            $logger = function (string $message, int $priority): void {
                $this->log($message, $priority);
            };

            $this->paypalNvp = new PayPalNvpClient(
                apiUsername:  $useUser,
                apiPassword:  $usePwd,
                apiSignature: $useSig,
                sandbox:      $useSandbox,
                debug:        (bool) (int) $this->params->get('debug', 0),
                logger:       \Closure::fromCallable($logger)
            );
        }

        return $this->paypalNvp;
    }

    private function checkGeozone(int $geozoneId, array $address): bool
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true);

        $countryId = (int) ($address['country_id'] ?? 0);
        $zoneId    = (int) ($address['zone_id'] ?? 0);

        $query->select($db->quoteName('gz.j2commerce_geozone_id'))
            ->from($db->quoteName('#__j2commerce_geozones', 'gz'))
            ->innerJoin(
                $db->quoteName('#__j2commerce_geozonerules', 'gzr')
                . ' ON ' . $db->quoteName('gzr.geozone_id') . ' = ' . $db->quoteName('gz.j2commerce_geozone_id')
            )
            ->where($db->quoteName('gz.j2commerce_geozone_id') . ' = :geozoneId')
            ->where($db->quoteName('gzr.country_id') . ' = :countryId')
            ->where('(' . $db->quoteName('gzr.zone_id') . ' = 0 OR ' . $db->quoteName('gzr.zone_id') . ' = :zoneId)')
            ->bind(':geozoneId', $geozoneId, ParameterType::INTEGER)
            ->bind(':countryId', $countryId, ParameterType::INTEGER)
            ->bind(':zoneId', $zoneId, ParameterType::INTEGER);

        $db->setQuery($query);
        $result = $db->loadResult();

        return !empty($result);
    }

    private function checkSubtotalLimits(float $subtotal): bool
    {
        $minSubtotal = (float) $this->params->get('min_subtotal', 0);
        $maxSubtotal = (float) $this->params->get('max_subtotal', -1);

        if ($minSubtotal > 0 && $subtotal < $minSubtotal) {
            return false;
        }

        if ($maxSubtotal >= 0 && $subtotal > $maxSubtotal) {
            return false;
        }

        return true;
    }

    /**
     * AJAX entry point for the PayPal sandbox subscription test harness.
     *
     * Routed via:
     *   index.php?option=com_ajax&group=j2commerce&plugin=payment_paypal&format=json&task=<task>
     *
     * Tasks:
     *   testCredentials       — exercise OAuth (validates client_id + secret)
     *   testCreateSubscription — full flow: catalog product → billing plan → subscription, returns approve_url
     *   testCheckStatus       — given paypal_subscription_id query param, returns PayPal subscription details
     *   testCancel            — given paypal_subscription_id query param, cancels at PayPal
     *
     * All tasks gate on core.admin ACL + form token. The test tasks refuse to run when sandbox=0;
     * checkVaultAccess runs in both modes.
     */
    public function onAjaxHandler(Event $event): void
    {
        $app  = Factory::getApplication();
        $task = $app->getInput()->getCmd('task', '');

        // The webhook is a server-to-server POST: it carries no Joomla session and no form
        // token, so it is answered before the session gates. Its authentication is PayPal's
        // own signature, verified inside the handler. The status is sent explicitly because
        // com_ajax sets one only for a Throwable, and PayPal retries anything not 2xx.
        if ($task === 'webhook') {
            $outcome = $this->handleWebhook();

            $app->setHeader('status', (int) $outcome['status'], true);
            $app->sendHeaders();

            echo json_encode(['message' => $outcome['message']]);
            $app->close();
        }

        $user = $app->getIdentity();

        if (!$user || $user->guest || !$user->authorise('core.admin')) {
            $event->setArgument('result', ['ok' => false, 'error' => 'Forbidden', 'message' => Text::_('JERROR_ALERTNOAUTHOR'), 'status' => 403]);
            return;
        }

        if ($app->getInput()->getMethod() !== 'POST' || !Session::checkToken('post')) {
            $event->setArgument('result', ['ok' => false, 'error' => 'Invalid token', 'status' => 403]);
            return;
        }

        // Read-only question to PayPal, so it runs in live mode too.
        if ($task === 'checkVaultAccess') {
            $event->setArgument('result', $this->checkVaultAccess());

            return;
        }

        if ((int) $this->params->get('sandbox', 0) !== 1) {
            $event->setArgument('result', [
                'ok'    => false,
                'error' => 'Test harness only runs in sandbox mode. Enable "Use sandbox" in plugin params first.',
            ]);
            return;
        }

        try {
            $result = match ($task) {
                'testCredentials'        => $this->testSandboxCredentials(),
                'testCreateSubscription' => $this->testSandboxCreateSubscription(),
                'testCheckStatus'        => $this->testSandboxCheckStatus(),
                'testCancel'             => $this->testSandboxCancel(),
                'testNvpCredentials'     => $this->testSandboxNvpCredentials(),
                default                  => ['ok' => false, 'error' => 'Unknown task: ' . $task],
            };
        } catch (\Throwable $e) {
            $this->log('Sandbox test ' . $task . ' exception: ' . $e->getMessage(), Log::ERROR);
            $result = ['ok' => false, 'error' => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_PAYMENT_FAILED')];
        }

        $event->setArgument('result', $result);
    }

    /**
     * PayPal accepts a request to save a payment method only from an account approved for it. The
     * request made here is never shown to a buyer, so nothing is saved and it lapses on its own.
     *
     * @return array{ok: bool, enabled: bool, message: string}
     */
    private function checkVaultAccess(): array
    {
        $mode = Text::_((int) $this->params->get('sandbox', 0) === 1 ? 'PLG_J2COMMERCE_PAYMENT_PAYPAL_MODE_SANDBOX' : 'PLG_J2COMMERCE_PAYMENT_PAYPAL_MODE_LIVE');

        try {
            $root   = rtrim(Uri::root(), '/') . '/';
            $result = $this->getPayPalOrders()->createSetupToken($root, $root);
        } catch (\Throwable $e) {
            $this->log('checkVaultAccess exception: ' . $e->getMessage(), Log::ERROR);

            // The client reports a refused Client ID or Secret as an exception naming the status.
            $key = str_contains($e->getMessage(), 'HTTP 401') ? 'PLG_J2COMMERCE_PAYMENT_PAYPAL_VAULT_CHECK_BAD_KEYS' : 'PLG_J2COMMERCE_PAYMENT_PAYPAL_VAULT_CHECK_NO_ANSWER';

            return ['ok' => false, 'enabled' => false, 'message' => Text::sprintf($key, $mode)];
        }

        $status = (int) $result['status'];

        if ($status >= 200 && $status < 300) {
            $this->vaultRefused(false);

            return ['ok' => true, 'enabled' => true, 'message' => Text::sprintf('PLG_J2COMMERCE_PAYMENT_PAYPAL_VAULT_CHECK_ENABLED', $mode)];
        }

        $this->log('checkVaultAccess: HTTP ' . $status . ' ' . ($result['body']['details'][0]['issue'] ?? $result['body']['name'] ?? ''), Log::WARNING);

        // 403 is PayPal's answer to an account that may not save payment methods, the same test checkout
        // uses; 401 means the Client ID or Secret is wrong. Any other status says nothing about the account.
        $key = match ($status) {
            401     => 'PLG_J2COMMERCE_PAYMENT_PAYPAL_VAULT_CHECK_BAD_KEYS',
            403     => 'PLG_J2COMMERCE_PAYMENT_PAYPAL_VAULT_CHECK_DISABLED',
            default => 'PLG_J2COMMERCE_PAYMENT_PAYPAL_VAULT_CHECK_NO_ANSWER',
        };

        if ($key === 'PLG_J2COMMERCE_PAYMENT_PAYPAL_VAULT_CHECK_DISABLED') {
            $this->vaultRefused(true);
        }

        return ['ok' => true, 'enabled' => false, 'message' => Text::sprintf($key, $mode)];
    }

    /**
     * Step 1 — exercise OAuth via a single GET against an endpoint that requires a token.
     * Bad credentials → 401; good → 200 with the bearer working.
     */
    private function testSandboxCredentials(): array
    {
        $client = $this->getPayPalClient();

        // GET /v1/billing/plans?page_size=1 is cheap and only succeeds with a valid token.
        $response = $client->request('GET', '/v1/billing/plans?page_size=1');
        $status   = (int) ($response['status'] ?? 0);

        if ($status >= 200 && $status < 300) {
            return ['ok' => true, 'message' => 'Sandbox credentials valid (bearer token authenticated against /v1/billing/plans)'];
        }

        return [
            'ok'     => false,
            'status' => $status,
            'error'  => 'Credentials test failed — HTTP ' . $status,
            'detail' => $response['body'] ?? null,
            'hint'   => 'Verify sandbox_client_id and sandbox_secret in plugin params; sandbox account must have Subscriptions enabled.',
        ];
    }

    /**
     * Step 2 — full create flow. Creates a real catalog product + plan + subscription
     * in the connected PayPal sandbox account. Plan is $1.00/day (Subscriptions API
     * minimum interval is DAY), set to 5 cycles total so it auto-expires if forgotten.
     *
     * Returns the approve URL — the admin clicks it, logs into a sandbox PERSONAL
     * account, approves, and PayPal redirects back. After approval, click "Check
     * Status" to verify ACTIVE + read the next billing date.
     */
    private function testSandboxCreateSubscription(): array
    {
        $subs = $this->getPayPalSubscriptions();

        $fakeSubscription = (object) [
            'id'                  => 9999000 + random_int(1, 9999),
            'product_id'          => 99,
            'period'              => 'DAY',
            'period_units'        => 1,
            'subscription_length' => 5,
            'renewal_amount'      => 1.00,
        ];

        $fakeOrder = (object) [
            'order_id'    => 'TEST-' . date('YmdHis'),
            'order_total' => 1.00,
        ];

        $brand = Factory::getApplication()->get('sitename', 'J2Commerce');

        $context = [
            'brand_name'     => $brand,
            'product_name'   => 'J2Commerce Sandbox Test Subscription',
            'currency_code'  => 'USD',
            'catalog_prefix' => 'j2c-sandboxtest',
        ];

        $productId = $subs->getOrCreateCatalogProduct($fakeSubscription, $context);
        $planId    = $subs->createBillingPlan($fakeSubscription, $fakeOrder, $context);

        $returnUrl = Factory::getApplication()->get('live_site') ?: rtrim(\Joomla\CMS\Uri\Uri::root(), '/');
        $context += [
            'subscriber_given_name' => 'Sandbox',
            'subscriber_surname'    => 'Tester',
            'subscriber_email'      => 'sandbox-tester@example.com',
            'return_url'            => $returnUrl . '/index.php?paypal_test=approved',
            'cancel_url'            => $returnUrl . '/index.php?paypal_test=cancelled',
        ];

        $created = $subs->createSubscription($planId, $fakeSubscription, $context);

        if (empty($created['success'])) {
            return [
                'ok'         => false,
                'error'      => $created['error'] ?? 'Unknown error during createSubscription',
                'product_id' => $productId,
                'plan_id'    => $planId,
            ];
        }

        return [
            'ok'                     => true,
            'message'                => 'Subscription created in PayPal sandbox. Open the approve_url in a new tab, log in with a sandbox PERSONAL account, approve, then run "testCheckStatus".',
            'paypal_subscription_id' => $created['id'],
            'status'                 => $created['status'],
            'approve_url'            => $created['approve_url'],
            'product_id'             => $productId,
            'plan_id'                => $planId,
        ];
    }

    private function testSandboxCheckStatus(): array
    {
        $paypalSubId = trim((string) Factory::getApplication()->getInput()->getString('paypal_subscription_id', ''));

        if ($paypalSubId === '') {
            return ['ok' => false, 'error' => 'paypal_subscription_id query param required'];
        }

        $details = $this->getPayPalSubscriptions()->getSubscriptionDetails($paypalSubId);
        $body    = $details['body'] ?? [];
        $status  = (string) ($body['status'] ?? 'UNKNOWN');

        return [
            'ok'                     => ($details['status'] >= 200 && $details['status'] < 300),
            'http_status'            => $details['status'],
            'paypal_subscription_id' => $paypalSubId,
            'remote_status'          => $status,
            'next_billing_time'      => $body['billing_info']['next_billing_time'] ?? null,
            'plan_id'                => $body['plan_id'] ?? null,
            'subscriber_email'       => $body['subscriber']['email_address'] ?? null,
            'last_payment'           => $body['billing_info']['last_payment'] ?? null,
            'failed_payments_count'  => $body['billing_info']['failed_payments_count'] ?? null,
            'raw'                    => $body,
        ];
    }

    private function testSandboxCancel(): array
    {
        $paypalSubId = trim((string) Factory::getApplication()->getInput()->getString('paypal_subscription_id', ''));

        if ($paypalSubId === '') {
            return ['ok' => false, 'error' => 'paypal_subscription_id query param required'];
        }

        $ok = $this->getPayPalSubscriptions()->cancelSubscription($paypalSubId, 'Sandbox test cleanup');

        return [
            'ok'                     => $ok,
            'paypal_subscription_id' => $paypalSubId,
            'message'                => $ok ? 'Cancelled at PayPal' : 'Cancel failed — see plugin log',
        ];
    }

    /**
     * Test the NVP transport + credentials. Calls BillAgreementUpdate against a
     * deliberately bogus REFERENCEID — PayPal will return ACK=Failure with a
     * specific error code (10201 / 10004) when credentials are GOOD but the BAID
     * doesn't exist. That's the success indicator: the request was authenticated
     * and parsed by PayPal, just rejected because the BAID is bogus.
     *
     * If credentials are bad, PayPal returns a different error: 10002 "Security
     * header is not valid" — which the test surfaces as configuration error.
     *
     * Credential fallback: tries sandbox creds first; if any blank, falls back
     * to live creds against the LIVE PayPal NVP endpoint (clearly labelled in
     * the response so the admin knows). PayPal stopped issuing sandbox NVP
     * credentials to new merchants — many existing J2Store merchants only have
     * live NVP creds, and the BillAgreementUpdate-with-bogus-BAID test is
     * harmless against live (no charge, no state change).
     */
    private function testSandboxNvpCredentials(): array
    {
        $sandboxUser = (string) $this->params->get('sandbox_api_username', '');
        $sandboxPwd  = (string) $this->params->get('sandbox_api_password', '');
        $sandboxSig  = (string) $this->params->get('sandbox_api_signature', '');

        $liveUser = (string) $this->params->get('api_username', '');
        $livePwd  = (string) $this->params->get('api_password', '');
        $liveSig  = (string) $this->params->get('api_signature', '');

        $sandboxConfigured = $sandboxUser !== '' && $sandboxPwd !== '' && $sandboxSig !== '';
        $liveConfigured    = $liveUser !== '' && $livePwd !== '' && $liveSig !== '';

        if (!$sandboxConfigured && !$liveConfigured) {
            return [
                'ok'    => false,
                'error' => 'No NVP credentials configured. Fill EITHER the live (api_*) OR sandbox (sandbox_api_*) NVP credential fields.',
                'hint'  => 'NVP credentials are needed only if you have migrated J2Store subscriptions with billing_agreement_id metakey. PayPal stopped issuing NVP credentials to new merchants in 2023 — existing J2Store merchants typically have LIVE creds (sandbox NVP is rarer to obtain).',
            ];
        }

        $useLive = !$sandboxConfigured && $liveConfigured;
        $logger  = function (string $message, int $priority): void {
            $this->log($message, $priority);
        };

        $client = new PayPalNvpClient(
            apiUsername:  $useLive ? $liveUser : $sandboxUser,
            apiPassword:  $useLive ? $livePwd : $sandboxPwd,
            apiSignature: $useLive ? $liveSig : $sandboxSig,
            sandbox:      !$useLive,
            debug:        (bool) (int) $this->params->get('debug', 0),
            logger:       \Closure::fromCallable($logger)
        );

        $bogusReferenceId = 'B-NVPTEST' . str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        $response         = $client->getBillAgreementDetails($bogusReferenceId);

        $code     = (string) ($response['L_ERRORCODE0'] ?? '');
        $short    = (string) ($response['L_SHORTMESSAGE0'] ?? '');
        $endpoint = $useLive ? 'api-3t.paypal.com (LIVE)' : 'api-3t.sandbox.paypal.com (sandbox)';

        // Auth failure codes — credentials are wrong / signature mismatch
        $authFailureCodes = ['10002', '10001'];

        if (\in_array($code, $authFailureCodes, true)) {
            return [
                'ok'               => false,
                'used_credentials' => $useLive ? 'live' : 'sandbox',
                'tested_endpoint'  => $endpoint,
                'error'            => 'NVP authentication failed: [' . $code . '] ' . $short,
                'gateway_response' => $response,
                'hint'             => 'Verify ' . ($useLive ? 'live' : 'sandbox') . ' api_username, api_password, and api_signature match your PayPal account exactly. They are case-sensitive and have no surrounding whitespace.',
            ];
        }

        $message = 'NVP credentials authenticated against ' . $endpoint
            . ' (PayPal accepted the request — error ' . $code . ' / "' . $short
            . '" is expected for the bogus test BAID, which means transport + auth work correctly).';

        if ($useLive) {
            $message = '⚠️ Tested with LIVE NVP credentials (sandbox creds were blank). The bogus BAID test does NOT charge or change anything at PayPal — it is safe against live. ' . $message;
        }

        return [
            'ok'               => true,
            'used_credentials' => $useLive ? 'live' : 'sandbox',
            'tested_endpoint'  => $endpoint,
            'message'          => $message,
            'gateway_response' => $response,
            'note'             => 'Now ready to renew migrated J2Store subscriptions with billing_agreement_id metakey via the renewal cron.'
                . ($useLive ? ' Note: live NVP creds will be used for ALL renewals (sandbox toggle in plugin params controls REST sandbox/live, NOT NVP — NVP routes by which credential set is configured).' : ''),
        ];
    }

    private function getCurrency(object $order): string
    {
        return PayPalCurrencyHelper::orderCurrency($order);
    }

    protected function _getLayout(string $layout, ?\stdClass $vars = null): string
    {
        return $this->resolvePluginLayout($layout, ['vars' => $vars]);
    }

    public function onGetQuickIcons(Event $event): void
    {
        if (!$this->params->get('show_dashboard_icon', 0)) {
            return;
        }

        $result = $event->getArgument('result', []);

        $isSandbox = (bool) $this->params->get('sandbox', 0);
        $label     = $this->params->get('dashboard_icon_label', '') ?: Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL');

        $icon = [
            'id'    => 'j2commerce-paypal',
            'link'  => Route::_('index.php?option=com_plugins&task=plugin.edit&layout=edit&extension_id=' . (int) $this->getExtensionId()),
            'image' => 'fa-brands fa-paypal',
            'text'  => $label,
            'class' => $isSandbox ? 'warning' : 'success',
            'badge' => $isSandbox ? Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_SANDBOX') : Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_LIVE'),
        ];

        $result[] = $icon;
        $event->setArgument('result', $result);
    }

    public function onGetDashboardMessages(Event $event): void
    {
        $result = $event->getArgument('result', []);
        $link   = Route::_('index.php?option=com_plugins&task=plugin.edit&layout=edit&extension_id=' . (int) $this->getExtensionId());

        if ($this->vaultRefused()) {
            $result[] = [
                'id'          => 'plg_payment_paypal_vault_refused',
                'text'        => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_VAULT_REFUSED_WARNING'),
                'type'        => 'warning',
                'icon'        => 'fa-brands fa-paypal',
                'dismissible' => 'session',
                'link'        => $link,
                'linkText'    => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_CONFIGURE'),
                'priority'    => 90,
            ];
            $event->setArgument('result', $result);
        }

        if (!(bool) $this->params->get('sandbox', 0)) {
            return;
        }

        $result[] = [
            'id'          => 'plg_payment_paypal_sandbox_warning',
            'text'        => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_SANDBOX_WARNING'),
            'type'        => 'warning',
            'icon'        => 'fa-brands fa-paypal',
            'dismissible' => 'session',
            'link'        => $link,
            'linkText'    => Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_CONFIGURE'),
            'priority'    => 100,
        ];
        $event->setArgument('result', $result);
    }

    private function getExtensionId(): int
    {
        $db = $this->getDatabase();

        $query = $db->getQuery(true)
            ->select($db->quoteName('extension_id'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote($this->_name))
            ->where($db->quoteName('folder') . ' = ' . $db->quote($this->_type))
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'));

        return (int) $db->setQuery($query)->loadResult();
    }
}
