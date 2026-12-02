<?php

/**
 * @package     J2Commerce
 * @subpackage  plg_actionlog_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\Actionlog\J2commerce\Extension;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use J2Commerce\Component\J2commerce\Administrator\Helper\OrderStatusHelper;
use Joomla\Application\SessionAwareWebApplicationInterface;
use Joomla\CMS\Cache\CacheController;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Mail\Exception\MailDisabledException;
use Joomla\CMS\Mail\MailerFactoryInterface;
use Joomla\CMS\Mail\MailHelper;
use Joomla\CMS\User\UserFactoryAwareTrait;
use Joomla\Component\Actionlogs\Administrator\Helper\ActionlogsHelper;
use Joomla\Component\Actionlogs\Administrator\Plugin\ActionLogPlugin;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\ParameterType;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;

final class J2commerce extends ActionLogPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;
    use UserFactoryAwareTrait;

    private const EXTENSION = 'com_j2commerce';

    /** Characters of export-filter text kept in one audit row. */
    private const MAX_FILTER_DESCRIPTION = 1000;

    /** Ids listed in one publish/unpublish audit row; the rest are counted. */
    private const MAX_LOGGED_IDS = 50;

    /** Minutes during which repeat notifications for the same event are suppressed. */
    private const NOTIFICATION_THROTTLE_MINUTES = 5;

    /** Cart audit rows one session may write per window; later cart events in that window are not logged. */
    private const MAX_CART_LOGS_PER_WINDOW = 50;

    private const CART_LOG_WINDOW_SECONDS = 3600;

    private const PRIORITY_BROWSE   = 1;
    private const PRIORITY_ACTION   = 2;
    private const PRIORITY_SUCCESS  = 3;
    private const PRIORITY_WARNING  = 4;
    private const PRIORITY_CRITICAL = 5;

    private const ADMIN_CONTEXT_MAP = [
        // Products
        'com_j2commerce.product'       => ['log_admin_products', 'PRODUCT'],
        'com_j2commerce.productprice'  => ['log_admin_products', 'PRODUCT_PRICE'],
        'com_j2commerce.productoption' => ['log_admin_products', 'PRODUCT_OPTION'],
        // Orders
        'com_j2commerce.order'     => ['log_admin_orders', 'ORDER'],
        'com_j2commerce.orderitem' => ['log_admin_orders', 'ORDER_ITEM'],
        // Coupons & Vouchers
        'com_j2commerce.coupon'  => ['log_admin_coupons', 'COUPON'],
        'com_j2commerce.voucher' => ['log_admin_coupons', 'VOUCHER'],
        // Tax
        'com_j2commerce.taxprofile' => ['log_admin_tax', 'TAX_PROFILE'],
        'com_j2commerce.taxrate'    => ['log_admin_tax', 'TAX_RATE'],
        'com_j2commerce.taxrule'    => ['log_admin_tax', 'TAX_RULE'],
        'com_j2commerce.geozone'    => ['log_admin_tax', 'GEO_ZONE'],
        // Shipping
        'com_j2commerce.shippingmethod' => ['log_admin_shipping', 'SHIPPING_METHOD'],
        // Payment
        'com_j2commerce.paymentmethod' => ['log_admin_payment', 'PAYMENT_METHOD'],
        // Customers
        'com_j2commerce.customer' => ['log_admin_customers', 'CUSTOMER'],
        // Configuration
        'com_j2commerce.currency'        => ['log_admin_configuration', 'CURRENCY'],
        'com_j2commerce.emailtemplate'   => ['log_admin_configuration', 'EMAIL_TEMPLATE'],
        'com_j2commerce.invoicetemplate' => ['log_admin_configuration', 'INVOICE_TEMPLATE'],
        'com_j2commerce.orderstatus'     => ['log_admin_configuration', 'ORDER_STATUS'],
        // Catalog
        'com_j2commerce.option'       => ['log_admin_catalog', 'OPTION'],
        'com_j2commerce.filtergroup'  => ['log_admin_catalog', 'FILTER_GROUP'],
        'com_j2commerce.manufacturer' => ['log_admin_catalog', 'MANUFACTURER'],
        'com_j2commerce.length'       => ['log_admin_catalog', 'LENGTH_UNIT'],
        'com_j2commerce.weight'       => ['log_admin_catalog', 'WEIGHT_UNIT'],
        'com_j2commerce.country'      => ['log_admin_catalog', 'COUNTRY'],
        'com_j2commerce.zone'         => ['log_admin_catalog', 'ZONE'],
        'com_j2commerce.customfield'  => ['log_admin_catalog', 'CUSTOM_FIELD'],
        'com_j2commerce.vendor'       => ['log_admin_catalog', 'VENDOR'],
    ];

    private static bool $paymentSectionLogged = false;

    public static function getSubscribedEvents(): array
    {
        return [
            // Cart events
            'onJ2CommerceAfterAddToCart'          => 'onAfterAddToCart',
            'onJ2CommerceAfterRemoveFromCart'     => 'onAfterRemoveFromCart',
            'onJ2CommerceAfterUpdateCartQuantity' => 'onAfterUpdateCartQuantity',
            'onJ2CommerceAfterClearCart'          => 'onAfterClearCart',
            // Checkout funnel events
            'onJ2CommerceCheckoutStart'            => 'onCheckoutStart',
            'onJ2CommerceCheckoutLogin'            => 'onCheckoutLogin',
            'onJ2CommerceCheckoutBillingComplete'  => 'onCheckoutBillingComplete',
            'onJ2CommerceCheckoutShippingComplete' => 'onCheckoutShippingComplete',
            'onJ2CommerceGetPaymentPlugins'        => 'onGetPaymentPlugins',
            'onJ2CommerceAfterOrderValidate'       => 'onAfterOrderValidate',
            'onJ2CommerceAfterPayment'             => 'onAfterPayment',
            // Order admin events
            'onJ2CommerceOrderStatusChange'     => 'onAfterOrderStatusChange',
            'onJ2CommerceAfterAdminOrderCreate' => 'onAfterAdminOrderCreate',
            'onJ2CommerceAfterAdminOrderEdit'   => 'onAfterAdminOrderEdit',
            'onJ2CommerceAfterOrderExport'      => 'onAfterOrderExport',
            // Voucher balance events
            'onJ2CommerceVoucherBalanceAdjusted' => 'onVoucherBalanceAdjusted',
            // Admin content events (fired by Joomla's AdminModel)
            'onContentAfterSave'   => 'onContentAfterSave',
            'onContentAfterDelete' => 'onContentAfterDelete',
            'onContentChangeState' => 'onContentChangeState',
        ];
    }

    // ---------------------------------------------------------------
    // Cart event handlers
    // ---------------------------------------------------------------

    public function onAfterAddToCart(Event $event): void
    {
        if (!$this->shouldLogCartEvent()) {
            return;
        }

        $args        = $this->extractArgs($event, 3);
        $productName = (string) ($args[0] ?? '');
        $productId   = (int) ($args[1] ?? 0);
        $quantity    = (int) ($args[2] ?? 1);

        $langKey = 'PLG_ACTIONLOG_J2COMMERCE_CART_ADD';
        $message = $this->buildMessage($langKey, [
            'product_name' => $productName,
            'product_id'   => $productId,
            'quantity'     => $quantity,
        ]);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_BROWSE, $message);
    }

    public function onAfterRemoveFromCart(Event $event): void
    {
        if (!$this->shouldLogCartEvent()) {
            return;
        }

        $args        = $this->extractArgs($event, 2);
        $productName = (string) ($args[0] ?? 'Unknown Product');
        $productId   = (int) ($args[1] ?? 0);

        $langKey = 'PLG_ACTIONLOG_J2COMMERCE_CART_REMOVE';
        $message = $this->buildMessage($langKey, [
            'product_name' => $productName,
            'product_id'   => $productId,
        ]);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_BROWSE, $message);
    }

    public function onAfterUpdateCartQuantity(Event $event): void
    {
        if (!$this->shouldLogCartEvent()) {
            return;
        }

        $args        = $this->extractArgs($event, 3);
        $productName = (string) ($args[0] ?? 'Unknown Product');
        $oldQty      = (int) ($args[1] ?? 0);
        $newQty      = (int) ($args[2] ?? 0);

        $langKey = 'PLG_ACTIONLOG_J2COMMERCE_CART_UPDATE_QTY';
        $message = $this->buildMessage($langKey, [
            'product_name' => $productName,
            'old_qty'      => $oldQty,
            'new_qty'      => $newQty,
        ]);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_BROWSE, $message);
    }

    public function onAfterClearCart(Event $event): void
    {
        if (!$this->shouldLogCartEvent()) {
            return;
        }

        $langKey = 'PLG_ACTIONLOG_J2COMMERCE_CART_CLEAR';
        $message = $this->buildMessage($langKey);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_BROWSE, $message);
    }

    // ---------------------------------------------------------------
    // Checkout funnel event handlers
    // ---------------------------------------------------------------

    public function onCheckoutStart(Event $event): void
    {
        if (!$this->params->get('log_checkout_events', 1)) {
            return;
        }

        $langKey = 'PLG_ACTIONLOG_J2COMMERCE_CHECKOUT_START';
        $message = $this->buildMessage($langKey);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_ACTION, $message);
    }

    public function onCheckoutLogin(Event $event): void
    {
        if (!$this->params->get('log_checkout_events', 1)) {
            return;
        }

        $langKey = 'PLG_ACTIONLOG_J2COMMERCE_CHECKOUT_LOGIN';
        $message = $this->buildMessage($langKey);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_ACTION, $message);
    }

    public function onCheckoutBillingComplete(Event $event): void
    {
        if (!$this->params->get('log_checkout_events', 1)) {
            return;
        }

        $langKey = 'PLG_ACTIONLOG_J2COMMERCE_CHECKOUT_BILLING';
        $message = $this->buildMessage($langKey);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_ACTION, $message);
    }

    public function onCheckoutShippingComplete(Event $event): void
    {
        if (!$this->params->get('log_checkout_events', 1)) {
            return;
        }

        $langKey = 'PLG_ACTIONLOG_J2COMMERCE_CHECKOUT_SHIPPING';
        $message = $this->buildMessage($langKey);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_ACTION, $message);
    }

    public function onGetPaymentPlugins(Event $event): void
    {
        if (!$this->params->get('log_checkout_events', 1)) {
            return;
        }

        if (self::$paymentSectionLogged) {
            return;
        }

        self::$paymentSectionLogged = true;

        $langKey = 'PLG_ACTIONLOG_J2COMMERCE_CHECKOUT_PAYMENT';
        $message = $this->buildMessage($langKey);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_ACTION, $message);
    }

    public function onAfterOrderValidate(Event $event): void
    {
        if (!$this->params->get('log_checkout_events', 1)) {
            return;
        }

        $langKey = 'PLG_ACTIONLOG_J2COMMERCE_CHECKOUT_CONFIRM';
        $message = $this->buildMessage($langKey);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_SUCCESS, $message);
    }

    // ---------------------------------------------------------------
    // Order event handlers
    // ---------------------------------------------------------------

    public function onAfterPayment(Event $event): void
    {
        if (!$this->params->get('log_order_events', 1)) {
            return;
        }

        $args       = $this->extractArgs($event, 1);
        $orderTable = $args[0] ?? null;

        if ($orderTable === null) {
            return;
        }

        $orderId      = $orderTable->order_id ?? '';
        $orderStateId = (int) ($orderTable->order_state_id ?? 0);
        $statusName   = $this->getOrderStatusName($orderStateId);

        // Status ids are install-dependent, so the outcome is read from the status type.
        $statusType = OrderStatusHelper::getType($orderStateId);

        if ($this->isFailedStatus($orderStateId)) {
            $priority = self::PRIORITY_WARNING;
            $langKey  = 'PLG_ACTIONLOG_J2COMMERCE_ORDER_PAYMENT_FAILED';
        } elseif ($statusType === OrderStatusHelper::TYPE_NEW) {
            $priority = self::PRIORITY_WARNING;
            $langKey  = 'PLG_ACTIONLOG_J2COMMERCE_ORDER_PAYMENT_NEW';
        } elseif (OrderStatusHelper::isFinalized($statusType)) {
            $priority = self::PRIORITY_SUCCESS;
            $langKey  = 'PLG_ACTIONLOG_J2COMMERCE_ORDER_PAYMENT_SUCCESS';
        } else {
            $priority = self::PRIORITY_SUCCESS;
            $langKey  = 'PLG_ACTIONLOG_J2COMMERCE_ORDER_PAYMENT_NEW';
        }

        $message = $this->buildMessage($langKey, [
            'order_id'    => $orderId,
            'status_name' => $statusName,
            'state_id'    => $orderStateId,
        ]);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, $priority, $message);
    }

    public function onAfterOrderStatusChange(Event $event): void
    {
        if (!$this->params->get('log_order_events', 1)) {
            return;
        }

        // OrderTable::store() passes (order_id, old, new); OrderModel::updateOrderStatus()
        // passes (pk, order_id, old, new, notify). Only the first starts with the string id.
        $args = $this->extractArgs($event, 4);

        if (!\is_string($args[0])) {
            array_shift($args);
        }

        // A new order row reports no previous status: it was just created, so there is no transition to log.
        if ($args[1] === null) {
            return;
        }

        $orderId    = (string) ($args[0] ?? '');
        $oldStateId = (int) $args[1];
        $newStateId = (int) ($args[2] ?? 0);

        $oldStatusName = $this->getOrderStatusName($oldStateId);
        $newStatusName = $this->getOrderStatusName($newStateId);

        // Above PRIORITY_ACTION so order transitions are never held back by the storefront-activity throttle.
        $priority = $this->isFailedStatus($newStateId)
            ? self::PRIORITY_WARNING
            : self::PRIORITY_SUCCESS;

        $langKey = 'PLG_ACTIONLOG_J2COMMERCE_ORDER_STATUS_CHANGE';
        $message = $this->buildMessage($langKey, [
            'order_id'        => $orderId,
            'old_status_name' => $oldStatusName,
            'new_status_name' => $newStatusName,
            'old_state_id'    => $oldStateId,
            'new_state_id'    => $newStateId,
        ]);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, $priority, $message);
    }

    public function onAfterAdminOrderCreate(Event $event): void
    {
        if (!$this->params->get('log_order_events', 1)) {
            return;
        }

        $args    = $this->extractArgs($event, 3);
        $orderId = (string) ($args[0] ?? '');

        $langKey = 'PLG_ACTIONLOG_J2COMMERCE_ADMIN_ORDER_CREATE';
        $message = $this->buildMessage($langKey, ['order_id' => $orderId]);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_ACTION, $message);
    }

    public function onAfterAdminOrderEdit(Event $event): void
    {
        if (!$this->params->get('log_order_events', 1)) {
            return;
        }

        $args    = $this->extractArgs($event, 3);
        $orderId = (string) ($args[0] ?? '');

        $langKey = 'PLG_ACTIONLOG_J2COMMERCE_ADMIN_ORDER_EDIT';
        $message = $this->buildMessage($langKey, ['order_id' => $orderId]);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_ACTION, $message);
    }

    /**
     * A bulk CSV extract of orders — the largest personal-data egress in the component,
     * so it is logged at warning priority even though nothing was changed.
     */
    public function onAfterOrderExport(Event $event): void
    {
        if (!$this->params->get('log_order_events', 1)) {
            return;
        }

        $args    = $this->extractArgs($event, 3);
        $rows    = (int) ($args[0] ?? 0);
        $filters = \is_array($args[1] ?? null) ? $args[1] : [];

        $langKey = 'PLG_ACTIONLOG_J2COMMERCE_ORDER_EXPORT';
        $message = $this->buildMessage($langKey, [
            'rows'    => $rows,
            'filters' => $this->describeExportFilters($filters),
        ]);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_WARNING, $message);
    }

    public function onVoucherBalanceAdjusted(Event $event): void
    {
        if (!$this->params->get('log_admin_coupons', 1)) {
            return;
        }

        $args         = $this->extractArgs($event, 5);
        $voucherId    = (int) ($args[0] ?? 0);
        $type         = (string) ($args[1] ?? '');
        $delta        = (float) ($args[2] ?? 0.0);
        $newBalance   = (float) ($args[3] ?? 0.0);
        $reason       = (string) ($args[4] ?? '');
        $signedAmount = ($delta >= 0 ? '+' : '') . number_format($delta, 2);

        $langKey = 'PLG_ACTIONLOG_J2COMMERCE_VOUCHER_BALANCE_ADJUSTED';
        $message = $this->buildMessage($langKey, [
            'voucher_id'    => $voucherId,
            'itemlink'      => 'index.php?option=com_j2commerce&view=voucher&layout=history&id=' . $voucherId,
            'type'          => Text::_('PLG_ACTIONLOG_J2COMMERCE_ADJUSTMENT_TYPE_' . strtoupper($type)),
            'signed_amount' => $signedAmount,
            'new_balance'   => number_format($newBalance, 2),
            'reason'        => $reason,
        ]);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_ACTION, $message);
    }

    // ---------------------------------------------------------------
    // Admin content event handlers
    // ---------------------------------------------------------------

    public function onContentAfterSave(Event $event): void
    {
        if (!$this->isAdminOrApiClient()) {
            return;
        }

        $context = $event->getArgument('context', '');
        $mapping = self::ADMIN_CONTEXT_MAP[$context] ?? null;

        if ($mapping === null) {
            return;
        }

        [$paramKey, $typeKey] = $mapping;

        if (!$this->params->get($paramKey, 1)) {
            return;
        }

        $item   = (object) $event->getArgument('subject', []);
        $isNew  = (bool) $event->getArgument('isNew', false);
        $title  = $this->getAdminItemTitle($item);
        $id     = $this->getAdminItemId($item);
        $entity = substr($context, strrpos($context, '.') + 1);

        $langKey = $isNew
            ? 'PLG_ACTIONLOG_J2COMMERCE_ADMIN_ITEM_ADDED'
            : 'PLG_ACTIONLOG_J2COMMERCE_ADMIN_ITEM_UPDATED';

        $message = $this->buildMessage($langKey, [
            'type'     => Text::_('PLG_ACTIONLOG_J2COMMERCE_TYPE_' . $typeKey),
            'title'    => $title ?: '#' . $id,
            'itemlink' => 'index.php?option=com_j2commerce&task=' . $entity . '.edit&id=' . $id,
            'id'       => $id,
        ]);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_ACTION, $message);
    }

    public function onContentAfterDelete(Event $event): void
    {
        if (!$this->isAdminOrApiClient()) {
            return;
        }

        $context = $event->getArgument('context', '');
        $mapping = self::ADMIN_CONTEXT_MAP[$context] ?? null;

        if ($mapping === null) {
            return;
        }

        [$paramKey, $typeKey] = $mapping;

        if (!$this->params->get($paramKey, 1)) {
            return;
        }

        $item  = (object) $event->getArgument('subject', []);
        $title = $this->getAdminItemTitle($item);
        $id    = $this->getAdminItemId($item);

        $langKey = 'PLG_ACTIONLOG_J2COMMERCE_ADMIN_ITEM_DELETED';
        $message = $this->buildMessage($langKey, [
            'type'  => Text::_('PLG_ACTIONLOG_J2COMMERCE_TYPE_' . $typeKey),
            'title' => $title ?: '#' . $id,
            'id'    => $id,
        ]);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_WARNING, $message);
    }

    public function onContentChangeState(Event $event): void
    {
        if (!$this->isAdminOrApiClient()) {
            return;
        }

        $context = $event->getArgument('context', '');
        $mapping = self::ADMIN_CONTEXT_MAP[$context] ?? null;

        if ($mapping === null) {
            return;
        }

        [$paramKey, $typeKey] = $mapping;

        if (!$this->params->get($paramKey, 1)) {
            return;
        }

        $pks   = array_unique(array_filter(array_map('intval', (array) $event->getArgument('subject', []))));
        $value = (int) $event->getArgument('value', 0);
        $count = \count($pks);

        if ($count === 0) {
            return;
        }

        $langKey = $value === 1
            ? 'PLG_ACTIONLOG_J2COMMERCE_ADMIN_ITEMS_PUBLISHED'
            : 'PLG_ACTIONLOG_J2COMMERCE_ADMIN_ITEMS_UNPUBLISHED';

        $message = $this->buildMessage($langKey, [
            'type'  => Text::_('PLG_ACTIONLOG_J2COMMERCE_TYPE_' . $typeKey),
            'count' => $count,
            'ids'   => $this->describeIds($pks),
        ]);

        $this->addLog([$message], $langKey, self::EXTENSION, $this->getUserId());
        $this->checkEmailNotification($langKey, self::PRIORITY_ACTION, $message);
    }

    // ---------------------------------------------------------------
    // Private helpers
    // ---------------------------------------------------------------

    private function buildMessage(string $titleKey, array $args = []): array
    {
        $userId   = $this->getUserId();
        $identity = $this->getApplication()->getIdentity();

        $username = ($userId > 0 && $identity !== null)
            ? $identity->username
            : Text::_('PLG_ACTIONLOG_J2COMMERCE_GUEST');

        $accountlink = ($userId > 0)
            ? 'index.php?option=com_users&task=user.edit&id=' . $userId
            : '';

        return array_merge([
            'userid'      => $userId,
            'username'    => $username,
            'accountlink' => $accountlink,
            'action'      => $titleKey,
            'device_type' => $this->detectDeviceType(),
        ], $args);
    }

    /**
     * Detect device type from the User-Agent header.
     *
     * @return  string  'Desktop', 'Mobile', or 'Tablet'
     */
    private function detectDeviceType(): string
    {
        $ua = $this->getApplication()->input->server->getString('HTTP_USER_AGENT', '');

        if ($ua === '') {
            return 'Unknown';
        }

        // Tablet patterns (check before mobile — many tablets also match mobile)
        if (preg_match('/iPad|Android(?!.*Mobile)|Tablet|PlayBook|Silk/i', $ua)) {
            return 'Tablet';
        }

        // Mobile patterns
        if (preg_match('/Mobile|iPhone|iPod|Android.*Mobile|webOS|BlackBerry|Opera Mini|IEMobile/i', $ua)) {
            return 'Mobile';
        }

        return 'Desktop';
    }

    /**
     * Flatten the applied export filters into one scalar for the log message. Must stay a
     * string: core escapes every message value with htmlspecialchars(), which throws on an array.
     */
    private function describeExportFilters(array $filters): string
    {
        $parts = [];

        foreach ($filters as $key => $value) {
            if (\is_array($value)) {
                $value = implode('|', array_map('strval', $value));
            }

            $value = trim((string) $value);

            if ($value === '') {
                continue;
            }

            $parts[] = $key . '=' . $value;
        }

        if ($parts === []) {
            return Text::_('PLG_ACTIONLOG_J2COMMERCE_ORDER_EXPORT_NO_FILTERS');
        }

        // Capped because the values are request-controlled and #__action_logs.message is TEXT:
        // padding a filter array until the row exceeds 65535 bytes would make the INSERT throw,
        // and addLog() swallows that — the export would then complete with no audit row at all.
        $description = implode(', ', $parts);

        // mb_* so the cut never lands mid-character: invalid UTF-8 makes the json_encode()
        // in addLog() return false and the audit row would be stored empty.
        return mb_strlen($description) > self::MAX_FILTER_DESCRIPTION
            ? mb_substr($description, 0, self::MAX_FILTER_DESCRIPTION) . '…'
            : $description;
    }

    private function isAdminOrApiClient(): bool
    {
        $app = $this->getApplication();

        return $app->isClient('administrator') || $app->isClient('api');
    }

    private function shouldLogCartEvent(): bool
    {
        if (!$this->params->get('log_cart_events', 1)) {
            return false;
        }

        $app = $this->getApplication();

        // The cap covers storefront visitors only: staff and API writes stay fully audited, and non-web apps (CLI) are exempt.
        if ($this->isAdminOrApiClient() || !$app instanceof SessionAwareWebApplicationInterface) {
            return true;
        }

        $session = $app->getSession();
        $now     = time();
        $start   = (int) $session->get('plg_actionlog_j2commerce.cart_window_start', 0);
        $count   = (int) $session->get('plg_actionlog_j2commerce.cart_window_count', 0);

        if ($now - $start >= self::CART_LOG_WINDOW_SECONDS) {
            $start = $now;
            $count = 0;
        }

        if ($count >= self::MAX_CART_LOGS_PER_WINDOW) {
            return false;
        }

        $session->set('plg_actionlog_j2commerce.cart_window_start', $start);
        $session->set('plg_actionlog_j2commerce.cart_window_count', $count + 1);

        return true;
    }

    private function describeIds(array $pks): string
    {
        $listed = implode(', ', \array_slice($pks, 0, self::MAX_LOGGED_IDS));
        $rest   = \count($pks) - self::MAX_LOGGED_IDS;

        return $rest > 0 ? $listed . ' ' . Text::sprintf('PLG_ACTIONLOG_J2COMMERCE_IDS_MORE', $rest) : $listed;
    }

    /** Browse/Action notifications can fire on storefront activity, so only those are throttled. */
    private function getThrottleCache(int $priority): ?CacheController
    {
        if ($priority > self::PRIORITY_ACTION) {
            return null;
        }

        try {
            return Factory::getContainer()->get(CacheControllerFactoryInterface::class)->createCacheController('output', [
                'defaultgroup' => 'plg_actionlog_j2commerce',
                'caching'      => true,
                'storage'      => 'file',
                'locking'      => false,
                'lifetime'     => self::NOTIFICATION_THROTTLE_MINUTES,
            ]);
        } catch (\Exception $e) {
            Log::add('Action log notification throttle unavailable (' . $e::class . ').', Log::ERROR, self::EXTENSION);

            return null;
        }
    }

    private function getUserId(): int
    {
        $identity = $this->getApplication()->getIdentity();

        return ($identity !== null) ? (int) $identity->id : 0;
    }

    private function extractArgs(Event $event, int $count): array
    {
        $args = [];

        for ($i = 0; $i < $count; $i++) {
            try {
                $args[] = $event->getArgument($i);
            } catch (\InvalidArgumentException) {
                $args[] = null;
            }
        }

        return $args;
    }

    private function getAdminItemTitle(object $item): string
    {
        foreach (['title', 'name', 'coupon_name', 'voucher_name', 'orderstatus_name', 'country_name', 'zone_name', 'manufacturer_name', 'option_name', 'filter_name'] as $field) {
            if (!empty($item->$field)) {
                return (string) $item->$field;
            }
        }

        return '';
    }

    private function getAdminItemId(object $item): int|string
    {
        if (method_exists($item, 'getId')) {
            return $item->getId();
        }

        if (isset($item->id) && $item->id) {
            return $item->id;
        }

        return 0;
    }

    private function isFailedStatus(int $orderStateId): bool
    {
        return \in_array(
            OrderStatusHelper::getType($orderStateId),
            [OrderStatusHelper::TYPE_FAILED, OrderStatusHelper::TYPE_CANCELLED],
            true
        );
    }

    private function getOrderStatusName(int $orderStateId): string
    {
        // Ensure component language is loaded (status names are language constants)
        $this->getApplication()->getLanguage()->load('com_j2commerce', JPATH_ADMINISTRATOR);

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('orderstatus_name'))
            ->from($db->quoteName('#__j2commerce_orderstatuses'))
            ->where($db->quoteName('j2commerce_orderstatus_id') . ' = :id')
            ->bind(':id', $orderStateId, ParameterType::INTEGER);

        $db->setQuery($query);

        try {
            $name = $db->loadResult();
        } catch (\RuntimeException) {
            return 'Unknown';
        }

        return $name ? Text::_($name) : 'Unknown';
    }

    private function checkEmailNotification(string $langKey, int $priority, array $message): void
    {
        $threshold = (int) $this->params->get('notification_level', 4);

        if ($priority < $threshold) {
            return;
        }

        // Keyed per acting user so storefront (guest) traffic never holds back a staff member's notification.
        $throttle    = $this->getThrottleCache($priority);
        $throttleKey = $langKey . '.' . $this->getUserId();

        if ($throttle !== null && $throttle->get($throttleKey) !== false) {
            return;
        }

        $usergroups = $this->params->get('notification_usergroups', []);

        if (empty($usergroups)) {
            return;
        }

        if (\is_string($usergroups)) {
            $usergroups = json_decode($usergroups, true) ?: [];
        }

        if (!\is_array($usergroups) || $usergroups === []) {
            return;
        }

        $usergroups = array_map('intval', $usergroups);

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('DISTINCT ' . $db->quoteName('u.email'))
            ->from($db->quoteName('#__users', 'u'))
            ->join('INNER', $db->quoteName('#__user_usergroup_map', 'm')
                . ' ON ' . $db->quoteName('m.user_id') . ' = ' . $db->quoteName('u.id'))
            ->where($db->quoteName('u.block') . ' = 0')
            ->whereIn($db->quoteName('m.group_id'), $usergroups);

        $db->setQuery($query);

        try {
            $emails = $db->loadColumn();
        } catch (\RuntimeException) {
            return;
        }

        $emails = array_values(array_filter($emails, [MailHelper::class, 'isEmailAddress']));

        if ($emails === []) {
            return;
        }

        // Build a fake log object for ActionlogsHelper::getHumanReadableLogMessage()
        $log                       = new \stdClass();
        $log->message_language_key = strtoupper($langKey);
        $log->message              = json_encode($message);

        ActionlogsHelper::loadActionLogPluginsLanguage();
        $readableMessage = ActionlogsHelper::getHumanReadableLogMessage($log, false);

        $app     = $this->getApplication();
        $subject = Text::sprintf('PLG_ACTIONLOG_J2COMMERCE_EMAIL_SUBJECT', $app->get('sitename', 'J2Commerce'));
        $body    = Text::sprintf('PLG_ACTIONLOG_J2COMMERCE_EMAIL_BODY', $readableMessage, $app->get('sitename', 'J2Commerce'));

        try {
            $mailer = Factory::getContainer()->get(MailerFactoryInterface::class)->createMailer();
            $mailer->addBcc($emails);
            $mailer->setSubject($subject);
            $mailer->setBody($body);
            $mailer->isHtml(false);

            if ($mailer->Send() === true) {
                $throttle?->store('1', $throttleKey);
            }
        } catch (MailDisabledException) {
            // Site mail is switched off in Global Configuration: nothing to report.
        } catch (\Exception $e) {
            // Class only: mailer messages can carry recipient addresses. Never rethrown, so a mail
            // failure cannot break the request. At Browse/Action level the mark also bounds retries and log lines.
            Log::add('Action log notification mail failed (' . $e::class . ').', Log::ERROR, self::EXTENSION);
            $throttle?->store('1', $throttleKey);
        }
    }
}
