<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Administrator\Model;

\defined('_JEXEC') or die;

use J2Commerce\Component\J2commerce\Administrator\Exception\UserFacingException;
use J2Commerce\Component\J2commerce\Administrator\Helper\ConfigHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\CurrencyHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\CustomFieldHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\DownloadHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\EmailHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ImageHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\InventoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\InvoiceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2htmlHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderCascadeHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderHistoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderItemAttributeHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderPaymentHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderStatusHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderUploadHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\PaymentRuleHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ProductHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ProductTypeHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\RedemptionHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\TaxHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\UserHelper;
use J2Commerce\Component\J2commerce\Administrator\Model\Trait\CascadingDeleteTrait;
use J2Commerce\Component\J2commerce\Administrator\Table\OrderTable;
use Joomla\CMS\Access\Access;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\LanguageHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Mail\Mail;
use Joomla\CMS\Mail\MailerFactoryInterface;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Table\Table;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\CMS\User\UserHelper as JoomlaUserHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Database\QueryInterface;
use Joomla\Registry\Registry;

/**
 * Order item model class.
 *
 * Provides single order functionality including retrieving order details,
 * related items, addresses, taxes, shipping, discounts, and status management.
 *
 * @since  6.0.7
 */
class OrderModel extends AdminModel
{
    use CascadingDeleteTrait;

    public $typeAlias = 'com_j2commerce.order';

    private bool $paymentTypeKept = false;

    protected $text_prefix = 'COM_J2COMMERCE_ORDER';

    /** Option types the order editor can change on an existing line; any other type stays as recorded. */
    private const EDITABLE_OPTION_TYPES = ['select', 'radio', 'color', 'checkbox', 'text', 'textarea', 'date', 'time', 'datetime', 'number', 'email', 'url'];

    /** Option types whose values carry a price modifier (mirrors ProductHelper::getOptionPrice()). */
    private const PRICED_OPTION_TYPES = ['select', 'radio', 'color', 'checkbox'];

    /**
     * @var array|null Cached order items
     */
    protected ?array $orderItems = null;

    /**
     * @var object|null Cached order info (billing/shipping)
     */
    protected ?object $orderInfo = null;

    /**
     * Removing an order removes its transaction records too, but only once the administrator has
     * been told that is what will happen. The request flag is a confirmation of intent, never a
     * permission: the count is taken here, and a missing flag refuses the delete outright so a
     * request that skips the UI gets the safe outcome.
     */
    public function delete(&$pks): bool
    {
        // The webservices DELETE route passes a scalar. Without this the loop below iterates zero
        // times, skipping the whole cascade and the confirmation, while the order row still goes.
        $pks = (array) $pks;

        $db = $this->getDatabase();

        // Narrowed to what the caller may actually delete, so the count the confirmation quotes
        // matches the orders that would go.
        $orderIds = [];

        foreach ($this->deletableKeys($pks) as $pk) {
            $query = $db->getQuery(true)
                ->select($db->quoteName('order_id'))
                ->from($db->quoteName('#__j2commerce_orders'))
                ->where($db->quoteName('j2commerce_order_id') . ' = :pk')
                ->bind(':pk', $pk, ParameterType::INTEGER);
            $db->setQuery($query);
            $orderId = $db->loadResult();

            if ($orderId) {
                $orderIds[$pk] = (string) $orderId;
            }
        }

        // A placed order's voucher redemption is part of the card's balance; deleting its rows would
        // hand that value back with no ledger line, or a second time after a cancellation credit.
        $holding = [];

        if ($orderIds !== []) {
            $voucherType = 'voucher';
            $rows        = $db->setQuery(
                $db->getQuery(true)
                    ->select('DISTINCT ' . $db->quoteName('o.order_id') . ', ' . $db->quoteName('o.order_state_id'))
                    ->from($db->quoteName('#__j2commerce_orders', 'o'))
                    ->join('INNER', $db->quoteName('#__j2commerce_orderdiscounts', 'od'), $db->quoteName('od.order_id') . ' = ' . $db->quoteName('o.order_id'))
                    ->whereIn($db->quoteName('o.order_id'), array_values($orderIds), ParameterType::STRING)
                    ->where($db->quoteName('od.discount_type') . ' = :voucherType')
                    ->bind(':voucherType', $voucherType)
            )->loadObjectList();

            foreach ($rows as $row) {
                if (OrderStatusHelper::getType((int) $row->order_state_id) !== OrderStatusHelper::TYPE_NEW) {
                    $holding[] = $row->order_id;
                }
            }
        }

        if ($holding !== []) {
            throw new UserFacingException(Text::sprintf('COM_J2COMMERCE_ERR_ORDER_DELETE_VOUCHER', implode(', ', $holding)));
        }

        $transactionCount = self::countTransactions($db, array_keys($orderIds));

        if ($transactionCount > 0 && !Factory::getApplication()->getInput()->getBool('confirm_transactions', false)) {
            throw new UserFacingException(Text::sprintf(
                'COM_J2COMMERCE_ORDER_DELETE_TRANSACTIONS_NOT_CONFIRMED',
                \count($orderIds),
                $transactionCount
            ));
        }

        // The parent row goes first. AdminModel::delete() stops at the first key that fails to
        // load or canDelete(), and the load-failure branch reports success as it stops, so a stale
        // key ahead of a live one would otherwise leave a stripped order standing and say it went.
        // Cascading only what is verifiably gone also means a failure here leaves parentless
        // children rather than a stripped survivor, which is the recoverable direction: a survivor
        // has had its upload files unlinked already. Every order child the cascade clears has an
        // orphan check on the database health card, so that residue is reportable and clearable.
        $result = parent::delete($pks);

        if ($orderIds !== []) {
            $survivors = array_map('intval', (array) $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName('j2commerce_order_id'))
                    ->from($db->quoteName('#__j2commerce_orders'))
                    ->whereIn($db->quoteName('j2commerce_order_id'), array_keys($orderIds))
            )->loadColumn());

            $orderIds = array_diff_key($orderIds, array_flip($survivors));
        }

        // Re-counted against the orders that actually went, so the audit line below is exact.
        $transactionCount = self::countTransactions($db, array_keys($orderIds));

        // #__j2commerce_voucheradjustments is deliberately not part of this: it is the voucher's
        // own balance ledger and belongs to voucher delete.
        OrderCascadeHelper::purgeChildren($db, $orderIds, true);

        if ($transactionCount > 0) {
            // WARNING rather than INFO: these are financial records and the delete cannot be
            // undone, so it has to be recorded whether or not debug logging is on.
            Log::add(
                \sprintf(
                    'Deleted %d order(s) [%s] together with %d payment transaction record(s).',
                    \count($orderIds),
                    implode(', ', $orderIds),
                    $transactionCount
                ),
                Log::WARNING,
                'com_j2commerce'
            );
        }

        return $result;
    }

    /**
     * Payment transaction rows for the given order primary keys. #__j2commerce_ordertransactions
     * keys on j2commerce_order_id, not on the varchar order number every other order child uses.
     *
     * @param  int[]  $orderPks
     */
    public static function countTransactions(DatabaseInterface $db, array $orderPks): int
    {
        return OrderCascadeHelper::countTransactions($db, $orderPks);
    }

    protected function populateState(): void
    {
        $app = Factory::getApplication();

        // Check for 'id' first (standard Joomla), then 'j2commerce_order_id'
        $pk = $app->getInput()->getInt('id', 0);

        if ($pk === 0) {
            $pk = $app->getInput()->getInt('j2commerce_order_id', 0);
        }

        $this->setState($this->getName() . '.id', $pk);

        $params = ComponentHelper::getParams('com_j2commerce');
        $this->setState('params', $params);
    }

    public function getForm($data = [], $loadData = true): Form|false
    {
        $form = $this->loadForm('com_j2commerce.order', 'order', ['control' => 'jform', 'load_data' => $loadData]);

        if (empty($form)) {
            return false;
        }

        return $form;
    }

    public function getTable($name = 'Order', $prefix = 'Administrator', $options = []): Table
    {
        return parent::getTable($name, $prefix, $options);
    }

    /**
     * Create the order row from the Basic tab data on the first "Next" click.
     * Uses the checkout two-pass save (store() to get the PK, then generate
     * order_id = time() . PK + token, then store() again) so manually-created
     * orders share the exact same order_id format as checkout orders.
     *
     * @return  array{id: int, order_id: string}
     */
    public function createOrderFromEdit(array $data): array
    {
        $app  = Factory::getApplication();
        $user = $app->getIdentity();
        $type = (string) ($data['customer_type'] ?? 'registered');

        if ($type === 'guest') {
            $email = trim((string) ($data['user_email'] ?? ''));

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_GUEST_EMAIL_REQUIRED'));
            }

            $customerId       = 0;
            $customerEmail    = $email;
            $customerGroup    = (string) (int) ComponentHelper::getParams('com_users')->get('guest_usergroup', 1);
            $customerLanguage = '';
        } else {
            $customerId = (int) ($data['user_id'] ?? 0);

            if ($customerId < 1) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_CUSTOMER_REQUIRED'));
            }

            $customer = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($customerId);

            if (!$customer || (int) $customer->id !== $customerId) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_CUSTOMER_REQUIRED'));
            }

            $customerEmail    = (string) $customer->email;
            $customerGroup    = implode(',', Access::getGroupsByUser($customerId, false));
            $customerLanguage = (string) $customer->getParam('language', '');
        }

        // The order records the language the CUSTOMER reads it back in. Taking the current
        // request's tag would stamp the backend operator's locale onto someone else's order,
        // and every notification about it would then go out in the wrong language.
        if ($customerLanguage === '' || !isset(LanguageHelper::getInstalledLanguages(0)[$customerLanguage])) {
            $customerLanguage = EmailHelper::siteDefaultLanguage();
        }

        $currencyCode  = ConfigHelper::getDefaultCurrency();
        $invoicePrefix = (string) ComponentHelper::getParams('com_j2commerce')->get('invoice_prefix', '');

        /** @var \J2Commerce\Component\J2commerce\Administrator\Table\OrderTable $table */
        $table = $this->getTable();

        $table->bind([
            'user_id'           => $customerId,
            'user_email'        => $customerEmail,
            'cart_id'           => 0,
            'currency_code'     => $currencyCode,
            'currency_id'       => CurrencyHelper::getId($currencyCode),
            'currency_value'    => 1,
            'invoice_prefix'    => $invoicePrefix,
            'customer_language' => $customerLanguage,
            'customer_note'     => (string) ($data['customer_note'] ?? ''),
            'customer_group'    => $customerGroup,
            'ip_address'        => '',
            'created_by'        => (int) $user->id,
            'modified_by'       => (int) $user->id,
        ]);

        if (!$table->check() || !$table->store()) {
            throw new \RuntimeException($table->getError() ?: Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED'));
        }

        // Two-pass save: the PK is only known after the first store(), so the
        // real order_id (time() . PK, matching checkout) is generated and saved
        // in a second store() — see Helper/CartOrder.php's saveOrder().
        $table->order_id = $table->generateOrderId();
        $table->token    = $table->generateToken();

        if ($invoicePrefix !== '') {
            $table->invoice_number = (int) $table->j2commerce_order_id;
        }

        if (!$table->store()) {
            throw new \RuntimeException($table->getError() ?: Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED'));
        }

        $this->ensureOrderInfo((string) $table->order_id);

        // Attribution: who created this order from the admin editor.
        $this->addAdminNote(
            (string) $table->order_id,
            5,
            Text::sprintf('COM_J2COMMERCE_ORDER_CREATED_BY_ADMIN', (string) $user->name),
            'system_note'
        );

        // Actions log — fire-and-forget; logging must never break order creation.
        try {
            PluginHelper::importPlugin('actionlog');
            $app->getDispatcher()->dispatch(
                'onJ2CommerceAfterAdminOrderCreate',
                new \Joomla\Event\Event('onJ2CommerceAfterAdminOrderCreate', [
                    (string) $table->order_id,
                    (int) $table->j2commerce_order_id,
                    (int) $user->id,
                ])
            );
        } catch (\Throwable $e) {
            // Ignore.
        }

        return ['id' => (int) $table->j2commerce_order_id, 'order_id' => (string) $table->order_id];
    }

    /**
     * Create a Joomla customer account from the admin order editor's "New
     * Customer" modal, then optionally send a minimal welcome notification.
     *
     * @return  array{id: int, name: string, email: string}
     *
     * @throws  \RuntimeException  When validation fails or the account can't be saved.
     */
    public function createCustomer(string $name, string $email, string $username, bool $sendEmail): array
    {
        $name     = trim($name);
        $email    = trim($email);
        $username = trim($username) !== '' ? trim($username) : $email;

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $username === '') {
            throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_CUSTOMER_REQUIRED'));
        }

        if (UserHelper::usernameExists($username)) {
            throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_USERNAME_TAKEN'));
        }

        if (UserHelper::emailExists($email)) {
            throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_EMAIL_TAKEN'));
        }

        $groupId = (int) ComponentHelper::getParams('com_users')->get('new_usertype', 2);

        $user           = new User();
        $user->id       = 0;
        $user->name     = $name;
        $user->username = $username;
        $user->email    = $email;
        $user->password = JoomlaUserHelper::hashPassword(JoomlaUserHelper::genRandomPassword());
        $user->block    = 0;
        $user->groups   = [$groupId];

        if (!$user->save()) {
            throw new \RuntimeException($user->getError() ?: Text::_('COM_J2COMMERCE_ERROR_SAVE_FAILED'));
        }

        if ($sendEmail) {
            $this->sendCustomerWelcomeEmail($user);
        }

        return ['id' => (int) $user->id, 'name' => (string) $user->name, 'email' => (string) $user->email];
    }

    /** Minimal account-created notice; never includes the generated password. */
    private function sendCustomerWelcomeEmail(User $user): void
    {
        $config   = Factory::getApplication()->getConfig();
        $siteName = (string) $config->get('sitename');

        $subject = Text::sprintf('COM_J2COMMERCE_CUSTOMER_WELCOME_EMAIL_SUBJECT', $siteName);
        $message = Text::sprintf(
            'COM_J2COMMERCE_CUSTOMER_WELCOME_EMAIL_BODY',
            $user->name,
            $siteName,
            $user->username,
            Uri::root() . 'index.php?option=com_users&view=reset'
        );

        try {
            $mailer = Factory::getContainer()->get(MailerFactoryInterface::class)->createMailer();
            $mailer->addRecipient($user->email);
            $mailer->setSubject($subject);
            $mailer->setBody($message);
            $mailer->send();
        } catch (\Throwable $e) {
            Log::add('Customer welcome email failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');
        }
    }

    /** Seed an empty orderinfos row so the billing/shipping tabs render cleanly. */
    private function ensureOrderInfo(string $orderId): void
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('j2commerce_orderinfo_id'))
            ->from($db->quoteName('#__j2commerce_orderinfos'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);
        $db->setQuery($query);

        if ($db->loadResult()) {
            return;
        }

        $row               = new \stdClass();
        $row->order_id     = $orderId;
        $row->shipping_zip = '';
        $row->all_billing  = '{}';
        $row->all_shipping = '{}';
        $row->all_payment  = '{}';

        $db->insertObject('#__j2commerce_orderinfos', $row, 'j2commerce_orderinfo_id');
    }

    protected function loadFormData(): mixed
    {
        $app  = Factory::getApplication();
        $data = $app->getUserState('com_j2commerce.edit.order.data', []);

        if (empty($data)) {
            $data = $this->getItem();
        }

        $this->preprocessData('com_j2commerce.order', $data);

        return $data;
    }

    /**
     * Get a single order with all related data.
     *
     * Returns the order record enriched with:
     * - Order status name and CSS class
     * - Order items
     * - Billing and shipping info
     * - Order taxes
     * - Order shipping details
     * - Order discounts/coupons
     * - Order history
     * - Invoice number (computed)
     *
     * @param   int|null  $pk  The order primary key (j2commerce_order_id).
     *
     * @return  object|false  Order object or false on failure.
     */
    public function getItem($pk = null): object|false
    {
        if ($pk === null) {
            $pk = (int) $this->getState($this->getName() . '.id');
        }

        $item = parent::getItem($pk);

        if ($item === false) {
            return $item;
        }

        if (empty($item->j2commerce_order_id)) {
            // Brand-new, unsaved order (id=0) — seed display defaults AND the same
            // computed-property shape a saved order has, so every edit tab renders
            // cleanly (blank) before the first save without undefined-property notices.
            $item->customer_type        = 'registered';
            $item->currency_code        = ConfigHelper::getDefaultCurrency();
            $item->user_id              = 0;
            $item->order_id             = '';
            $item->orderstatus_name     = '';
            $item->orderstatus_cssclass = '';
            $item->invoice              = '';
            $item->orderitems           = [];
            $item->orderinfo            = null;
            $item->ordertaxes           = [];
            $item->ordershipping        = null;
            $item->orderdiscounts       = [];
            $item->orderfees            = [];
            $item->orderhistory         = [];

            return $item;
        }

        $item->customer_type = ((int) $item->user_id > 0) ? 'registered' : 'guest';

        // Add order status info
        $item->orderstatus_name     = '';
        $item->orderstatus_cssclass = '';

        if (!empty($item->order_state_id)) {
            $status = $this->getOrderStatus((int) $item->order_state_id);
            if ($status) {
                $item->orderstatus_name     = $status->orderstatus_name;
                $item->orderstatus_cssclass = $status->orderstatus_cssclass;
            }
        }

        // Compute invoice number
        $item->invoice = $this->getInvoiceNumber($item);

        // Load related data
        $orderId              = $item->order_id;
        $item->orderitems     = $this->getOrderItems($orderId);
        $item->orderinfo      = $this->getOrderInfo($orderId);
        $item->ordertaxes     = $this->getOrderTaxes($orderId);
        $item->ordershipping  = $this->getOrderShipping($orderId);
        $item->orderdiscounts = $this->getOrderDiscounts($orderId);
        $item->orderfees      = $this->getOrderFees($orderId);
        $item->orderhistory   = $this->getOrderHistory($orderId);

        return $item;
    }

    /**
     * Get order status by ID.
     */
    protected function getOrderStatus(int $statusId): ?object
    {
        static $statuses = [];

        if (!isset($statuses[$statusId])) {
            $db    = $this->getDatabase();
            $query = $db->getQuery(true)
                ->select([
                    $db->quoteName('orderstatus_name'),
                    $db->quoteName('orderstatus_cssclass'),
                ])
                ->from($db->quoteName('#__j2commerce_orderstatuses'))
                ->where($db->quoteName('j2commerce_orderstatus_id') . ' = :statusId')
                ->bind(':statusId', $statusId, ParameterType::INTEGER);

            $db->setQuery($query);
            $statuses[$statusId] = $db->loadObject();
        }

        return $statuses[$statusId];
    }

    /**
     * Get order items for a given order.
     *
     * @param   string  $orderId  The order_id (varchar field).
     *
     * @return  array  Array of order item objects.
     */
    public function getOrderItems(string $orderId): array
    {
        if (empty($orderId)) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_orderitems'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->order($db->quoteName('j2commerce_orderitem_id') . ' ASC')
            ->bind(':orderId', $orderId);

        $db->setQuery($query);
        $items = $db->loadObjectList() ?: [];

        // Parse item attributes for each item
        foreach ($items as $item) {
            $item->orderitemattributes = OrderItemAttributeHelper::parseRawAttributes(
                $item->orderitem_attributes ?? '',
                (int) ($item->product_id ?? 0)
            );
        }

        $this->enrichItemStock($items);
        $this->enrichItemArticles($items);

        return $items;
    }

    /**
     * Attach the linked com_content article id to each order item (one batched query, no N+1).
     * Items whose product row is gone, is not sourced from com_content, or carries no source id
     * resolve to 0 so the caller renders them without a link.
     */
    private function enrichItemArticles(array $items): void
    {
        $productIds = array_values(array_unique(array_filter(array_map(
            static fn ($it): int => (int) ($it->product_id ?? 0),
            $items
        ))));

        $map = [];

        if (!empty($productIds)) {
            $contentOption = 'com_content';
            $db            = $this->getDatabase();
            $query         = $db->getQuery(true)
                ->select($db->quoteName(['j2commerce_product_id', 'product_source_id']))
                ->from($db->quoteName('#__j2commerce_products'))
                ->whereIn($db->quoteName('j2commerce_product_id'), $productIds, ParameterType::INTEGER)
                ->where($db->quoteName('product_source') . ' = :source')
                ->where($db->quoteName('product_source_id') . ' > 0')
                ->bind(':source', $contentOption, ParameterType::STRING);

            $db->setQuery($query);

            foreach ($db->loadObjectList() ?: [] as $row) {
                $map[(int) $row->j2commerce_product_id] = (int) $row->product_source_id;
            }
        }

        foreach ($items as $item) {
            $item->article_id = $map[(int) ($item->product_id ?? 0)] ?? 0;
        }
    }

    /** Attach live stock_quantity + manages_stock to each order item (one batched query, no N+1). */
    private function enrichItemStock(array $items): void
    {
        $variantIds = array_values(array_unique(array_filter(array_map(
            static fn ($it): int => (int) ($it->variant_id ?? 0),
            $items
        ))));

        $map = [];

        if (!empty($variantIds)) {
            $db    = $this->getDatabase();
            $query = $db->getQuery(true)
                ->select([
                    $db->quoteName('v.j2commerce_variant_id', 'variant_id'),
                    $db->quoteName('v.manage_stock'),
                    $db->quoteName('pq.quantity'),
                ])
                ->from($db->quoteName('#__j2commerce_variants', 'v'))
                ->join(
                    'LEFT',
                    $db->quoteName('#__j2commerce_productquantities', 'pq')
                    . ' ON ' . $db->quoteName('pq.variant_id') . ' = ' . $db->quoteName('v.j2commerce_variant_id')
                )
                ->whereIn($db->quoteName('v.j2commerce_variant_id'), $variantIds, ParameterType::INTEGER);
            $db->setQuery($query);

            foreach ($db->loadObjectList() ?: [] as $row) {
                $map[(int) $row->variant_id] = $row;
            }
        }

        foreach ($items as $item) {
            $info                 = $map[(int) ($item->variant_id ?? 0)] ?? null;
            $item->manages_stock  = $info !== null && (int) $info->manage_stock === 1;
            $item->stock_quantity = $info !== null ? (int) $info->quantity : 0;
            $item->image_url      = $this->resolveItemImage((int) ($item->product_id ?? 0));
        }
    }

    /** Resolve a small product thumbnail URL (tiny → thumb → main), or '' when none. */
    public function resolveItemImage(int $productId): string
    {
        if ($productId < 1) {
            return '';
        }

        $images = ProductHelper::getProductImages($productId);

        if (!$images) {
            return '';
        }

        $path = (string) ($images->tiny_image ?: $images->thumb_image ?: $images->main_image ?: '');

        return $path !== '' ? ImageHelper::getProductImage($path, 42, 'raw', 42) : '';
    }

    /** Resolve the product THUMBNAIL image URL (thumb → main), or '' when none. Used by the catalog tiles. */
    public function resolveThumbImage(int $productId): string
    {
        if ($productId < 1) {
            return '';
        }

        $images = ProductHelper::getProductImages($productId);

        if (!$images) {
            return '';
        }

        $path = (string) ($images->thumb_image ?: $images->main_image ?: '');

        return $path !== '' ? ImageHelper::getImageUrl($path) : '';
    }

    /** Order-item option attributes as flat [{label, value}] pairs (for the appended-row payload). */
    public function getOrderItemAttributePairs(int $orderitemId): array
    {
        if ($orderitemId < 1) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('orderitemattribute_name', 'label'),
                $db->quoteName('orderitemattribute_value', 'value'),
            ])
            ->from($db->quoteName('#__j2commerce_orderitemattributes'))
            ->where($db->quoteName('orderitem_id') . ' = :oid')
            ->bind(':oid', $orderitemId, ParameterType::INTEGER);
        $db->setQuery($query);

        return array_map(
            static fn ($r): array => ['label' => (string) $r->label, 'value' => (string) $r->value],
            $db->loadObjectList() ?: []
        );
    }

    /**
     * Adjust a managed variant's stock for an already-committed order and log it.
     * Returns the new stock, or null when the order isn't stock-committed / not managed.
     */
    private function commitStockAdjust(string $orderId, object $variant, int $delta, string $itemName): ?int
    {
        if ($delta === 0 || !InventoryHelper::isManagingStock($variant)) {
            return null;
        }

        $variantId = (int) ($variant->j2commerce_variant_id ?? $variant->variant_id ?? 0);

        if ($variantId < 1) {
            return null;
        }

        $oldStock = InventoryHelper::getStockQuantity($variantId);
        $newStock = InventoryHelper::adjustStockAndAvailability($variantId, $delta, InventoryHelper::isBackorderAllowed($variant));
        InventoryHelper::adjustSold($variantId, -$delta);

        OrderHistoryHelper::add(
            orderId: $orderId,
            comment: OrderHistoryHelper::text('COM_J2COMMERCE_ORDERITEM_STOCK_ADJUSTED', $itemName, $oldStock, $newStock),
        );

        return $newStock;
    }

    /** Does this order currently hold deducted stock? */
    public function isStockCommitted(object $order): bool
    {
        if (isset($order->stock_committed)) {
            return (int) $order->stock_committed === 1;
        }

        return InventoryHelper::orderStockCommitted((string) ($order->order_id ?? ''));
    }

    /** @return array<string, array{label: string, checked: bool}> Refund-modal checkboxes from onJ2CommerceGetRefundOptions: each addResult() is one ['name', 'label', 'checked'] option or a list of them; the first plugin to claim a name wins. */
    public function getRefundOptions(object $order): array
    {
        try {
            $results = (array) J2CommerceHelper::plugin()->event('GetRefundOptions', [$order])->getEventResult();
        } catch (\Throwable $e) {
            // Optional checkboxes: a failing listener must not block the refund or the order view.
            Log::add('GetRefundOptions for order ' . ($order->order_id ?? '') . ': ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            return [];
        }

        $options = [];

        foreach ($results as $result) {
            foreach (\is_array($result) && array_is_list($result) ? $result : [$result] as $option) {
                $name = \is_array($option) ? (string) ($option['name'] ?? '') : '';

                if (preg_match('/^[a-z][a-z0-9_]*$/', $name) && !isset($options[$name])) {
                    $options[$name] = ['label' => Text::_((string) ($option['label'] ?? $name)), 'checked' => !empty($option['checked'])];
                }
            }
        }

        return $options;
    }

    /** Supplemental-charge capability of the order's gateway ('token_charge' | 'order_update' | 'none'). */
    public function getSupplementalCapability(object $order): string
    {
        try {
            $results = J2CommerceHelper::plugin()->eventWithArray('GetSupplementalPaymentCapability', [
                'payment_method' => (string) ($order->orderpayment_type ?? ''),
                'order'          => $order,
                'result'         => [],
            ]);

            foreach ($results as $result) {
                if (\is_array($result) && \in_array($result['capability'] ?? '', ['token_charge', 'order_update'], true)) {
                    return (string) $result['capability'];
                }
            }
        } catch (\Throwable $e) {
            // A misbehaving gateway must not break the editor — treat as no capability.
        }

        return 'none';
    }

    /**
     * Best stored credential for the order's user, restricted to the gateway that
     * took the original payment (mirrors app_aftersalespecial's resolver — providers
     * store their name as 'authorizenet' OR 'payment_authorizenet').
     */
    public function resolveStoredPaymentProfile(int $userId, string $paymentElement): ?object
    {
        if ($userId <= 0 || $paymentElement === '') {
            return null;
        }

        $fullName  = $paymentElement;
        $shortName = str_starts_with($paymentElement, 'payment_')
            ? substr($paymentElement, \strlen('payment_'))
            : $paymentElement;

        try {
            $db    = $this->getDatabase();
            $query = $db->getQuery(true)
                ->select($db->quoteName([
                    'id', 'user_id', 'provider', 'customer_profile_id', 'environment', 'is_default',
                    'created_at', 'updated_at', 'payment_token', 'token_label', 'is_renewal_default',
                ]))
                ->from($db->quoteName('#__j2commerce_paymentprofiles'))
                ->where($db->quoteName('user_id') . ' = :userId')
                ->where($db->quoteName('provider') . ' IN (:providerFull, :providerShort)')
                ->bind(':userId', $userId, ParameterType::INTEGER)
                ->bind(':providerFull', $fullName)
                ->bind(':providerShort', $shortName)
                ->order($db->quoteName('is_renewal_default') . ' DESC, ' . $db->quoteName('is_default') . ' DESC');

            return $db->setQuery($query, 0, 1)->loadObject() ?: null;
        } catch (\Throwable $e) {
            // Payment-profiles table may not exist on this install.
            return null;
        }
    }

    /**
     * Get order billing/shipping info.
     *
     * @param   string  $orderId  The order_id.
     * @param   string  $type     Optional: 'billing', 'shipping', or null for both.
     *
     * @return  object|null  Order info object.
     */
    public function getOrderInfo(string $orderId, ?string $type = null): ?object
    {
        if (empty($orderId)) {
            return null;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_orderinfos'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);

        $db->setQuery($query);
        $info = $db->loadObject();

        if (!$info) {
            return null;
        }

        // Parse custom field JSON data
        foreach (['all_billing', 'all_shipping', 'all_payment'] as $field) {
            if (!empty($info->$field)) {
                try {
                    $info->{$field . '_parsed'} = new Registry(stripslashes($info->$field));
                } catch (\Exception $e) {
                    $info->{$field . '_parsed'} = new Registry();
                }
            }
        }

        return $info;
    }

    /**
     * Get order tax breakdown.
     *
     * @param   string  $orderId  The order_id.
     *
     * @return  array  Array of order tax objects.
     */
    public function getOrderTaxes(string $orderId): array
    {
        if (empty($orderId)) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_ordertaxes'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->order($db->quoteName('j2commerce_ordertax_id') . ' ASC')
            ->bind(':orderId', $orderId);

        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    /**
     * Get order shipping details.
     *
     * @param   string  $orderId  The order_id.
     *
     * @return  object|null  Order shipping object.
     */
    public function getOrderShipping(string $orderId): ?object
    {
        if (empty($orderId)) {
            return null;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_ordershippings'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            // An order can carry more than one shipping row. Order both this read and the
            // write in saveOrderShipping() the same way, so the edit form saves the row it
            // displayed rather than whichever row the storage engine happened to return.
            ->order($db->quoteName('j2commerce_ordershipping_id') . ' ASC')
            ->bind(':orderId', $orderId);

        $db->setQuery($query);

        return $db->loadObject();
    }

    /**
     * Get order discounts/coupons.
     *
     * @param   string       $orderId  The order_id.
     * @param   string|null  $type     Optional: 'coupon', 'voucher', etc.
     *
     * @return  array  Array of order discount objects.
     */
    public function getOrderDiscounts(string $orderId, ?string $type = null): array
    {
        if (empty($orderId)) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_orderdiscounts'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->order($db->quoteName('j2commerce_orderdiscount_id') . ' ASC')
            ->bind(':orderId', $orderId);

        if ($type !== null) {
            $query->where($db->quoteName('discount_type') . ' = :type')
                ->bind(':type', $type);
        }

        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    public function getOrderFees(string $orderId): array
    {
        if (empty($orderId)) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_orderfees'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->order($db->quoteName('j2commerce_orderfee_id') . ' ASC')
            ->bind(':orderId', $orderId);

        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    /**
     * Get order status change history.
     *
     * @param   string  $orderId  The order_id.
     *
     * @return  array  Array of order history objects.
     */
    public function getOrderHistory(string $orderId): array
    {
        if (empty($orderId)) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('oh') . '.*',
                $db->quoteName('os.orderstatus_name'),
                $db->quoteName('os.orderstatus_cssclass'),
            ])
            ->from($db->quoteName('#__j2commerce_orderhistories', 'oh'))
            ->join(
                'LEFT',
                $db->quoteName('#__j2commerce_orderstatuses', 'os') .
                ' ON ' . $db->quoteName('oh.order_state_id') . ' = ' . $db->quoteName('os.j2commerce_orderstatus_id')
            )
            ->where($db->quoteName('oh.order_id') . ' = :orderId')
            ->order($db->quoteName('oh.created_on') . ' DESC')
            ->order($db->quoteName('oh.j2commerce_orderhistory_id') . ' DESC')
            ->bind(':orderId', $orderId);

        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    public function getOrderHistoryPaginated(string $orderId, int $offset, int $limit): array
    {
        if (empty($orderId)) {
            return ['items' => [], 'total' => 0];
        }

        $db = $this->getDatabase();

        $countQuery = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_orderhistories'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':orderId', $orderId, ParameterType::STRING);
        $db->setQuery($countQuery);
        $total = (int) $db->loadResult();

        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('oh') . '.*',
                $db->quoteName('os.orderstatus_name'),
                $db->quoteName('os.orderstatus_cssclass'),
            ])
            ->from($db->quoteName('#__j2commerce_orderhistories', 'oh'))
            ->join(
                'LEFT',
                $db->quoteName('#__j2commerce_orderstatuses', 'os') .
                ' ON ' . $db->quoteName('oh.order_state_id') . ' = ' . $db->quoteName('os.j2commerce_orderstatus_id')
            )
            ->where($db->quoteName('oh.order_id') . ' = :orderId')
            ->order($db->quoteName('oh.created_on') . ' DESC')
            ->order($db->quoteName('oh.j2commerce_orderhistory_id') . ' DESC')
            ->bind(':orderId', $orderId, ParameterType::STRING);

        $db->setQuery($query, $offset, $limit);

        return [
            'items' => $db->loadObjectList() ?: [],
            'total' => $total,
        ];
    }

    public function getInvoiceNumber(object $order): string
    {
        return InvoiceHelper::getInvoiceNumber($order);
    }

    /**
     * Generate the next invoice number for a new order.
     *
     * @return  array  Array with 'prefix' and 'number' keys.
     */
    public function generateInvoiceNumber(): array
    {
        $params = ComponentHelper::getParams('com_j2commerce');
        $prefix = $params->get('invoice_prefix', 'INV-');

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('MAX(' . $db->quoteName('invoice_number') . ')')
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('invoice_prefix') . ' = :prefix')
            ->bind(':prefix', $prefix);

        $db->setQuery($query);
        $lastNumber = (int) $db->loadResult();

        return [
            'prefix' => $prefix,
            'number' => $lastNumber + 1,
        ];
    }

    /**
     * Update order status.
     *
     * @param   int     $orderId      The j2commerce_order_id.
     * @param   int     $newStatusId  The new order_state_id.
     * @param   bool    $notify       Whether to notify the customer.
     * @param   string  $comment      Optional comment for history.
     * @param   bool    $refuseShortfall  A merchant's own change: refuse a move that makes the order
     *                                    count past a coupon or voucher limit, and return a paid
     *                                    order's voucher value when it is canceled or failed.
     * @param   bool    $requirePaymentRecord  A merchant's own change: refuse a move into a Confirmed-type status with no recorded payment. Callers that report a payment leave it false and the order is held instead.
     *
     * @return  bool  True on success.
     */
    public function updateOrderStatus(int $orderId, int $newStatusId, bool $notify = false, string $comment = '', bool $refuseShortfall = false, bool $requirePaymentRecord = false): bool
    {
        $db     = $this->getDatabase();
        $now    = Factory::getDate()->toSql();
        $user   = Factory::getApplication()->getIdentity();
        $userId = $user ? $user->id : 0;

        // Get order's order_id (varchar); the rest is what the redemption re-check reads.
        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('j2commerce_order_id'),
                $db->quoteName('order_id'),
                $db->quoteName('order_state_id'),
                $db->quoteName('user_id'),
                $db->quoteName('user_email'),
                $db->quoteName('currency_code'),
                $db->quoteName('currency_value'),
                $db->quoteName('order_total'),
                $db->quoteName('order_params'),
                $db->quoteName('transaction_status'),
                $db->quoteName('order_refund'),
            ])
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('j2commerce_order_id') . ' = :orderId')
            ->bind(':orderId', $orderId, ParameterType::INTEGER);

        $db->setQuery($query);
        $order = $db->loadObject();

        if (!$order) {
            $this->setError(Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND'));
            return false;
        }

        $oldStatusId = (int) $order->order_state_id;

        // Skip if status hasn't changed
        if ($oldStatusId === $newStatusId) {
            return true;
        }

        // Get new status info
        $status = $this->getOrderStatus($newStatusId);
        if (!$status) {
            $this->setError(Text::_('COM_J2COMMERCE_ORDER_STATUS_NOT_FOUND'));
            return false;
        }

        // The payment rule runs before the veto, so subscribers only see a move the rule allowed or the held target.
        $decision = PaymentRuleHelper::decide(
            $order,
            $oldStatusId,
            $newStatusId,
            $requirePaymentRecord ? PaymentRuleHelper::SOURCE_MERCHANT : PaymentRuleHelper::SOURCE_GATEWAY
        );

        if ($decision['action'] === 'refuse') {
            $paymentSummary = OrderPaymentHelper::summary($order);

            // Already HTML-safe: model errors render as HTML in the admin messages.
            $this->setError(PaymentRuleHelper::refusalMessage(
                $order,
                $paymentSummary,
                $newStatusId,
                J2CommerceHelper::canAccess('j2commerce.recordpayment')
            ));

            return false;
        }

        if ($decision['action'] === 'park') {
            if ($decision['target'] === $oldStatusId) {
                // Already on the held status: nothing moves, so this returns true after only the marker and its history line.
                PaymentRuleHelper::holdInPlace($orderId, (string) $order->order_id, $decision, $oldStatusId, $notify, (int) $userId);

                return true;
            }

            $newStatusId = $decision['target'];
            $status      = $this->getOrderStatus($newStatusId);

            if (!$status) {
                $this->setError(Text::_('COM_J2COMMERCE_ORDER_STATUS_NOT_FOUND'));
                return false;
            }
        }

        // Vetoable by onJ2CommerceBeforeOrderStatusChange; the reason renders as HTML in the admin messages.
        if (($vetoReason = OrderTable::statusChangeVeto((string) $order->order_id, $orderId, $oldStatusId, $newStatusId, 'model')) !== null) {
            $this->setError($vetoReason !== ''
                ? htmlspecialchars($vetoReason, ENT_QUOTES, 'UTF-8')
                : Text::_('COM_J2COMMERCE_ORDER_STATUS_UPDATE_FAILED'));

            return false;
        }

        // An order that starts counting again is checked against its coupon and voucher limits
        // under their locks, held until its own redemption counts, so a second order cannot pass
        // the same check in between. A caller that does not refuse waits only briefly, then moves
        // the order anyway; RedemptionHelper::onStatusChange() writes any shortfall to its history.
        $locks = [];

        try {
            if (RedemptionHelper::entersCounting($oldStatusId, $newStatusId)) {
                $taken = RedemptionHelper::acquireLocks(RedemptionHelper::lockKeys((string) $order->order_id), $refuseShortfall ? 10 : 2);

                if ($taken === null && $refuseShortfall) {
                    $this->setError(Text::_('COM_J2COMMERCE_ERR_REDEMPTION_BUSY'));

                    return false;
                }

                $locks = $taken ?? [];

                if ($refuseShortfall && ($shortfall = RedemptionHelper::findShortfall($order)) !== null) {
                    $this->setError($shortfall);

                    return false;
                }
            }

            // Compare-and-swap on the status read above: the write only lands while the order
            // still holds it. Without the predicate two writers handling the same order — a
            // webhook redelivery alongside an admin save, or two passes of the hold_stock
            // sweep — both pass the change check above and both run every side effect below,
            // appending a second history row, firing the status event twice and re-granting
            // downloads. Zero affected rows means someone else moved the order first, which is
            // a completed transition rather than a failure, so it reports success and does no
            // further work.
            $updateQuery = $db->getQuery(true)
                ->update($db->quoteName('#__j2commerce_orders'))
                ->set($db->quoteName('order_state_id') . ' = :newStatusId')
                ->set($db->quoteName('modified_on') . ' = :now')
                ->set($db->quoteName('modified_by') . ' = :userId')
                ->where($db->quoteName('j2commerce_order_id') . ' = :orderId')
                ->where($db->quoteName('order_state_id') . ' = :oldStatusId')
                ->bind(':newStatusId', $newStatusId, ParameterType::INTEGER)
                ->bind(':now', $now)
                ->bind(':userId', $userId, ParameterType::INTEGER)
                ->bind(':orderId', $orderId, ParameterType::INTEGER)
                ->bind(':oldStatusId', $oldStatusId, ParameterType::INTEGER);

            $db->setQuery($updateQuery);

            if (!$db->execute()) {
                $this->setError(Text::_('COM_J2COMMERCE_ORDER_STATUS_UPDATE_FAILED'));
                return false;
            }

            if ($db->getAffectedRows() !== 1) {
                return true;
            }

            // Reclaim any customer uploads a later, abandoned order for the same cart took —
            // see the matching call in OrderTable::store(). Runs on the winner of the
            // compare-and-swap above, before the status event, so listeners see them.
            if (OrderStatusHelper::getType($oldStatusId) === OrderStatusHelper::TYPE_NEW
                && InventoryHelper::statusHoldsStock($newStatusId)) {
                OrderUploadHelper::attachUploadsToOrder($orderId, (string) $order->order_id);
            }

            // Inventory. This model writes order_state_id directly rather than through
            // OrderTable::store(), so without this call every status change made here —
            // the admin dropdown, the bulk action, the hold_stock sweep and the shipping
            // plugins — moved the order but left stock untouched in both directions.
            InventoryHelper::applyStatusTransition($order->order_id, $newStatusId);

            // Before the status event, so a listener reads settled voucher balances.
            RedemptionHelper::onStatusChange((string) $order->order_id, $oldStatusId, $newStatusId, $refuseShortfall);
        } finally {
            RedemptionHelper::releaseLocks($locks);
        }

        // Add history entry with status change comment if none provided
        $historyComment = $comment;

        if (empty($historyComment)) {
            $oldStatus      = $this->getOrderStatus($oldStatusId);
            $oldName        = OrderHistoryHelper::text($oldStatus->orderstatus_name ?? '') ?: '#' . $oldStatusId;
            $historyComment = OrderHistoryHelper::text('COM_J2COMMERCE_ORDER_HISTORY_STATUS_CHANGED', $oldName, OrderHistoryHelper::text($status->orderstatus_name));
        }

        $this->addOrderHistory($order->order_id, $newStatusId, $notify, $historyComment);

        // A parked marker survives only while the order still sits on its parked status; any move off it discards the marker, and a new park writes one for the status just stored.
        $marker = PaymentRuleHelper::readMarker($order->order_params);

        if ($marker !== null && $marker['parked'] === $oldStatusId) {
            PaymentRuleHelper::clearMarker($orderId);
        }

        if ($decision['action'] === 'park') {
            PaymentRuleHelper::writeMarker($orderId, $decision['intended'], $newStatusId, $notify);
        }

        PaymentRuleHelper::recordDecision((string) $order->order_id, $decision, $newStatusId, (int) $userId);

        // Grant download access when status changes to an allowed download status
        if (\in_array($newStatusId, ConfigHelper::getDownloadAllowedStatuses(), true)) {
            DownloadHelper::grantDownloads($order->order_id);
        }

        // Trigger plugin event
        PluginHelper::importPlugin('j2commerce');
        Factory::getApplication()->triggerEvent('onJ2CommerceOrderStatusChange', [
            $orderId,
            $order->order_id,
            $oldStatusId,
            $newStatusId,
            $notify,
        ]);

        // Send notification emails when requested
        if ($notify) {
            $this->sendOrderNotification($order->order_id, true, true);
        }

        // Evidence that landed between the decision and the marker write would otherwise leave the order parked until the next ledger write.
        if ($decision['action'] === 'park') {
            PaymentRuleHelper::promote($orderId);
        }

        return true;
    }

    /**
     * Add entry to order history.
     *
     * @param   string  $orderId    The order_id (varchar).
     * @param   int     $statusId   The order_state_id.
     * @param   bool    $notify     Whether customer was notified.
     * @param   string  $comment    Comment text.
     *
     * @return  bool  True on success.
     */
    public function addOrderHistory(string $orderId, int $statusId, bool $notify = false, string $comment = ''): bool
    {
        $db          = $this->getDatabase();
        $now         = Factory::getDate()->toSql();
        $user        = Factory::getApplication()->getIdentity();
        $userId      = $user ? $user->id : 0;
        $notifyInt   = $notify ? 1 : 0;
        $emptyParams = '{}';

        $query = $db->getQuery(true)
            ->insert($db->quoteName('#__j2commerce_orderhistories'))
            ->columns([
                $db->quoteName('order_id'),
                $db->quoteName('order_state_id'),
                $db->quoteName('notify_customer'),
                $db->quoteName('comment'),
                $db->quoteName('created_on'),
                $db->quoteName('created_by'),
                $db->quoteName('params'),
            ])
            ->values(':orderId, :statusId, :notify, :comment, :createdOn, :createdBy, :params')
            ->bind(':orderId', $orderId)
            ->bind(':statusId', $statusId, ParameterType::INTEGER)
            ->bind(':notify', $notifyInt, ParameterType::INTEGER)
            ->bind(':comment', $comment)
            ->bind(':createdOn', $now)
            ->bind(':createdBy', $userId, ParameterType::INTEGER)
            ->bind(':params', $emptyParams);

        $db->setQuery($query);

        return $db->execute();
    }

    /** Insert an internal admin note into order history (never notifies customer). */
    public function addAdminNote(string $orderId, int $statusId, string $comment, string $type = 'admin_note'): bool
    {
        $db        = $this->getDatabase();
        $now       = Factory::getDate()->toSql();
        $user      = Factory::getApplication()->getIdentity();
        $userId    = $user ? $user->id : 0;
        $notifyInt = 0;
        $params    = json_encode(['type' => $type]);

        $query = $db->getQuery(true)
            ->insert($db->quoteName('#__j2commerce_orderhistories'))
            ->columns([
                $db->quoteName('order_id'),
                $db->quoteName('order_state_id'),
                $db->quoteName('notify_customer'),
                $db->quoteName('comment'),
                $db->quoteName('created_on'),
                $db->quoteName('created_by'),
                $db->quoteName('params'),
            ])
            ->values(':orderId, :statusId, :notify, :comment, :createdOn, :createdBy, :params')
            ->bind(':orderId', $orderId)
            ->bind(':statusId', $statusId, ParameterType::INTEGER)
            ->bind(':notify', $notifyInt, ParameterType::INTEGER)
            ->bind(':comment', $comment)
            ->bind(':createdOn', $now)
            ->bind(':createdBy', $userId, ParameterType::INTEGER)
            ->bind(':params', $params);

        $db->setQuery($query);

        return $db->execute();
    }

    /** Delete an admin note only if it belongs to the given user. */
    public function deleteAdminNote(int $historyId, int $userId): bool
    {
        $db = $this->getDatabase();

        $query = $db->getQuery(true)
            ->delete($db->quoteName('#__j2commerce_orderhistories'))
            ->where($db->quoteName('j2commerce_orderhistory_id') . ' = :historyId')
            ->where($db->quoteName('created_by') . ' = :userId')
            ->where($db->quoteName('params') . ' LIKE ' . $db->quote('%"type":"admin_note"%'))
            ->bind(':historyId', $historyId, ParameterType::INTEGER)
            ->bind(':userId', $userId, ParameterType::INTEGER);

        $db->setQuery($query);
        $db->execute();

        return $db->getAffectedRows() > 0;
    }

    /**
     * Check if order has a specific status or one of multiple statuses.
     *
     * @param   int        $orderId    The j2commerce_order_id.
     * @param   int|array  $statusIds  Status ID or array of status IDs to check.
     *
     * @return  bool  True if order has one of the specified statuses.
     */
    public function hasStatus(int $orderId, int|array $statusIds): bool
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('order_state_id'))
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('j2commerce_order_id') . ' = :orderId')
            ->bind(':orderId', $orderId, ParameterType::INTEGER);

        $db->setQuery($query);
        $currentStatus = (int) $db->loadResult();

        if (\is_array($statusIds)) {
            return \in_array($currentStatus, $statusIds);
        }

        return $currentStatus === $statusIds;
    }

    /**
     * Get total item count in an order.
     *
     * @param   string  $orderId  The order_id.
     *
     * @return  int  Total quantity of items.
     */
    public function getItemCount(string $orderId): int
    {
        if (empty($orderId)) {
            return 0;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('SUM(CAST(' . $db->quoteName('orderitem_quantity') . ' AS UNSIGNED))')
            ->from($db->quoteName('#__j2commerce_orderitems'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);

        $db->setQuery($query);

        return (int) $db->loadResult();
    }

    /**
     * Check if order requires shipping.
     *
     * @param   int  $orderId  The j2commerce_order_id.
     *
     * @return  bool  True if order is shippable.
     */
    public function isShippable(int $orderId): bool
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('is_shippable'))
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('j2commerce_order_id') . ' = :orderId')
            ->bind(':orderId', $orderId, ParameterType::INTEGER);

        $db->setQuery($query);

        return (bool) $db->loadResult();
    }

    /**
     * Load order by token (for guest order tracking).
     *
     * @param   string  $token  The order token.
     *
     * @return  object|null  Order object or null.
     */
    public function loadByToken(string $token): ?object
    {
        if (empty($token)) {
            return null;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('j2commerce_order_id'))
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('token') . ' = :token')
            ->bind(':token', $token);

        $db->setQuery($query);
        $orderId = (int) $db->loadResult();

        if ($orderId > 0) {
            $this->setState($this->getName() . '.id', $orderId);
            return $this->getItem($orderId);
        }

        return null;
    }

    /**
     * Get orders for a specific user.
     *
     * @param   int  $userId  The Joomla user ID.
     *
     * @return  array  Array of order objects.
     */
    public function getOrdersByUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('a') . '.*',
                'CONCAT(IFNULL(' . $db->quoteName('a.invoice_prefix') . ', ' . $db->quote('') . '), ' .
                InvoiceHelper::invoiceNumberSql($db) . ') AS ' . $db->quoteName('invoice'),
                $db->quoteName('os.orderstatus_name'),
                $db->quoteName('os.orderstatus_cssclass'),
            ])
            ->from($db->quoteName('#__j2commerce_orders', 'a'))
            ->join(
                'LEFT',
                $db->quoteName('#__j2commerce_orderstatuses', 'os') .
                ' ON ' . $db->quoteName('a.order_state_id') . ' = ' . $db->quoteName('os.j2commerce_orderstatus_id')
            )
            ->where($db->quoteName('a.user_id') . ' = :userId')
            ->where($db->quoteName('a.order_type') . ' = ' . $db->quote('normal'))
            ->order($db->quoteName('a.created_on') . ' DESC')
            ->bind(':userId', $userId, ParameterType::INTEGER);

        // Exclude the orders the shopper never completed, by lifecycle type rather than by
        // id — ids are install-dependent. Nothing mapped to it, nothing to exclude. (#2545)
        if ($newStates = OrderStatusHelper::idsOfType(OrderStatusHelper::TYPE_NEW)) {
            $query->whereNotIn($db->quoteName('a.order_state_id'), $newStates);
        }

        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    public function getFirstOrderDate(int $userId): ?string
    {
        if ($userId <= 0) {
            return null;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('MIN(' . $db->quoteName('created_on') . ')')
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('user_id') . ' = :userId')
            ->where($db->quoteName('order_type') . ' = ' . $db->quote('normal'))
            ->bind(':userId', $userId, ParameterType::INTEGER);

        $db->setQuery($query);

        return $db->loadResult() ?: null;
    }

    public function getOrderCountByUser(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        // Neither the orders the shopper never completed nor the ones that were cancelled
        // count toward their order history. By lifecycle type, not by id. (#2545)
        $excludeStatuses = OrderStatusHelper::idsOfTypes(
            OrderStatusHelper::TYPE_NEW,
            OrderStatusHelper::TYPE_CANCELLED
        );

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('user_id') . ' = :userId')
            ->where($db->quoteName('order_type') . ' = ' . $db->quote('normal'))
            ->bind(':userId', $userId, ParameterType::INTEGER);

        if ($excludeStatuses) {
            $query->whereNotIn($db->quoteName('order_state_id'), $excludeStatuses);
        }

        $db->setQuery($query);

        return (int) $db->loadResult();
    }

    /**
     * Written into ordershipping_label_claim while a label is being bought, so a second
     * concurrent request finds the slot taken. It lives in its own column and never in
     * ordershipping_tracking_id, which only ever holds a real carrier tracking number.
     */
    public const LABEL_SLOT_PENDING = '__j2c_label_pending__';

    /**
     * Take the label slot for this order, if it is free and there is a shipping row to take
     * it on. The conditional UPDATE is the lock: buying a shipping label costs the merchant
     * money, so the slot has to be claimed before the carrier is called, not after. A row
     * that already carries a tracking number has had its label bought, so it is not free.
     */
    public function claimLabelSlot(int $orderId): bool
    {
        $db         = $this->getDatabase();
        $orderIdStr = $this->getOrderIdString($orderId);

        if ($orderIdStr === '') {
            return false;
        }

        $pending = self::LABEL_SLOT_PENDING;
        $query   = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_ordershippings'))
            ->set($db->quoteName('ordershipping_label_claim') . ' = :pending')
            ->where($db->quoteName('order_id') . ' = :orderIdStr')
            // LENGTH() and not = '': both columns collate PAD SPACE, under which a value
            // made only of zero-weight characters -- a plain space, but also NBSP, U+3000
            // or a stray BOM, which is what a paste out of a carrier portal or a spreadsheet
            // tends to leave behind -- compares equal to the empty string. Read as free, such
            // a row would let a second billable label be bought on an order that already has
            // one. LENGTH() counts bytes, so it answers the same question for every writer
            // and every collation, and it fails closed: a row holding stray whitespace is
            // treated as taken until someone clears the field.
            ->where('(' . $db->quoteName('ordershipping_label_claim') . ' IS NULL OR LENGTH('
                . $db->quoteName('ordershipping_label_claim') . ') = 0)')
            ->where('(' . $db->quoteName('ordershipping_tracking_id') . ' IS NULL OR LENGTH('
                . $db->quoteName('ordershipping_tracking_id') . ') = 0)')
            ->bind(':pending', $pending)
            ->bind(':orderIdStr', $orderIdStr);

        $db->setQuery($query);
        $db->execute();

        // The claim moves from empty to the sentinel, so the value always changes and the
        // affected-row count is not subject to the unchanged-value zero MySQL reports.
        return $db->getAffectedRows() > 0;
    }

    /** Hand back a slot claimed by claimLabelSlot() when no label was bought after all. */
    public function releaseLabelSlot(int $orderId): void
    {
        $db         = $this->getDatabase();
        $orderIdStr = $this->getOrderIdString($orderId);

        if ($orderIdStr === '') {
            return;
        }

        $pending = self::LABEL_SLOT_PENDING;
        $query   = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_ordershippings'))
            ->set($db->quoteName('ordershipping_label_claim') . ' = ' . $db->quote(''))
            ->where($db->quoteName('order_id') . ' = :orderIdStr')
            ->where($db->quoteName('ordershipping_label_claim') . ' = :pending')
            ->bind(':orderIdStr', $orderIdStr)
            ->bind(':pending', $pending);

        $db->setQuery($query);
        $db->execute();
    }

    /**
     * Whether a label purchase is still holding this shipping row's slot. The 502 path in the
     * API deliberately leaves a claim held when a handler answered but gave nothing storable,
     * so this is what tells an operator "a label may already have been bought" apart from "no
     * tracking yet" now that the two no longer share a column. Takes the loaded row rather
     * than an id: every caller already has one.
     */
    public static function isLabelSlotHeld(?object $shipping): bool
    {
        return (string) ($shipping->ordershipping_label_claim ?? '') === self::LABEL_SLOT_PENDING;
    }

    private function getOrderIdString(int $orderId): string
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('order_id'))
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('j2commerce_order_id') . ' = :orderId')
            ->bind(':orderId', $orderId, ParameterType::INTEGER);

        $db->setQuery($query);

        return (string) $db->loadResult();
    }

    public function saveTrackingNumber(int $orderId, string $trackingId): bool
    {
        // This method only ever sets a real tracking number, and it releases the label claim
        // as a side effect. An empty value would therefore hand the billable slot back while
        // storing nothing, so it is refused here rather than in each caller -- the API route
        // already rejects it, the admin AJAX route did not, and plugins call this directly.
        // Deliberately clearing a tracking number is the order edit form's job.
        if (trim($trackingId) === '') {
            return false;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('order_id'))
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('j2commerce_order_id') . ' = :orderId')
            ->bind(':orderId', $orderId, ParameterType::INTEGER);

        $db->setQuery($query);
        $orderIdStr = $db->loadResult();

        if (!$orderIdStr) {
            return false;
        }

        // The UPDATE below reports success whether or not it matched a row, so an order with
        // no shipping row would silently keep no tracking number and report that it saved.
        $existsQuery = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_ordershippings'))
            ->where($db->quoteName('order_id') . ' = :orderIdStr')
            ->bind(':orderIdStr', $orderIdStr);

        $db->setQuery($existsQuery);

        if ((int) $db->loadResult() === 0) {
            return false;
        }

        // Storing a tracking number is the outcome the claim was held for, so it releases the
        // claim in the same statement. That also gives an operator looking at a slot held by
        // the 502 path a way to resolve it: typing the tracking number in clears the claim.
        $updateQuery = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_ordershippings'))
            ->set($db->quoteName('ordershipping_tracking_id') . ' = :trackingId')
            ->set($db->quoteName('ordershipping_label_claim') . ' = ' . $db->quote(''))
            ->where($db->quoteName('order_id') . ' = :orderIdStr')
            ->bind(':trackingId', $trackingId)
            ->bind(':orderIdStr', $orderIdStr);

        $db->setQuery($updateQuery);
        $executed = $db->execute();

        // Let extensions (e.g. payment/fulfillment plugins) react to a tracking
        // number being added — there is otherwise no signal for this.
        if ($executed) {
            J2CommerceHelper::plugin()->event(
                'AfterSaveTrackingNumber',
                ['order_id' => $orderIdStr, 'tracking_id' => $trackingId]
            );
        }

        return (bool) $executed;
    }

    /** True when the last saveOrderEditData() call left a submitted payment type unsaved. */
    public function paymentTypeWasKept(): bool
    {
        return $this->paymentTypeKept;
    }

    /** Accepts the order's current type, "none", or an enabled payment plugin. An imported order keeps its type. */
    private function isSelectablePaymentType(int $pk, string $paymentType): bool
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('orderpayment_type'))
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('j2commerce_order_id') . ' = :pk')
            ->bind(':pk', $pk, ParameterType::INTEGER);
        $current = (string) $db->setQuery($query)->loadResult();

        if ($paymentType === $current) {
            return true;
        }

        if (str_starts_with($current, 'imported')) {
            return false;
        }

        return $paymentType === 'none'
            || (str_starts_with($paymentType, 'payment_') && PluginHelper::isEnabled('j2commerce', $paymentType));
    }

    /**
     * Persist the editable order-edit form fields (order + shipping details).
     */
    public function saveOrderEditData(int $pk, array $data): bool
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('order_id'))
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('j2commerce_order_id') . ' = :pk')
            ->bind(':pk', $pk, ParameterType::INTEGER);
        $db->setQuery($query);
        $orderId = $db->loadResult();

        if (!$orderId) {
            return false;
        }

        $email    = trim((string) ($data['user_email'] ?? ''));
        $language = (string) ($data['customer_language'] ?? '');
        $created  = trim((string) ($data['created_on'] ?? ''));
        $now      = Factory::getDate()->toSql();

        $update = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_orders'))
            ->set($db->quoteName('modified_on') . ' = :modifiedOn')
            ->where($db->quoteName('j2commerce_order_id') . ' = :pk')
            ->bind(':modifiedOn', $now)
            ->bind(':pk', $pk, ParameterType::INTEGER);

        $emailValid = $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL);

        if ($emailValid) {
            $update->set($db->quoteName('user_email') . ' = :userEmail')
                ->bind(':userEmail', $email);
        }

        // Held to the languages the order form offers; any other value leaves the stored one as it is.
        if (\array_key_exists('customer_language', $data)
            && ($language === '' || isset(LanguageHelper::getContentLanguages([0, 1])[$language]))
        ) {
            $update->set($db->quoteName('customer_language') . ' = :customerLanguage')
                ->bind(':customerLanguage', $language);
        }

        if ($created !== '' && strtotime($created) !== false) {
            $createdSql = Factory::getDate($created)->toSql();
            $update->set($db->quoteName('created_on') . ' = :createdOn')
                ->bind(':createdOn', $createdSql);
        }

        $this->paymentTypeKept = false;

        if (\array_key_exists('orderpayment_type', $data)) {
            $paymentType = \is_scalar($data['orderpayment_type']) ? (string) $data['orderpayment_type'] : '';

            if ($this->isSelectablePaymentType($pk, $paymentType)) {
                $update->set($db->quoteName('orderpayment_type') . ' = :paymentType')
                    ->bind(':paymentType', $paymentType);
            } else {
                $this->paymentTypeKept = true;
                Log::add('Order ' . $pk . ': payment type not changed, the submitted value is not an enabled payment plugin.', Log::WARNING, 'com_j2commerce');
            }
        }

        $db->transactionStart(true);

        try {
            $db->setQuery($update)->execute();

            // Download rows (guest lookup) and coupon redemptions (per-customer limits) each keep
            // their own copy of the order's email, so both follow it.
            if ($emailValid) {
                $orderIdStr = (string) $orderId;

                foreach (['#__j2commerce_orderdownloads' => 'user_email', '#__j2commerce_orderdiscounts' => 'discount_customer_email'] as $table => $column) {
                    $copy = $db->getQuery(true)
                        ->update($db->quoteName($table))
                        ->set($db->quoteName($column) . ' = :copyEmail')
                        ->where($db->quoteName('order_id') . ' = :copyOrderId')
                        ->bind(':copyEmail', $email)
                        ->bind(':copyOrderId', $orderIdStr);
                    $db->setQuery($copy)->execute();
                }
            }

            $db->transactionCommit(true);
        } catch (\Throwable $e) {
            $db->transactionRollback(true);

            throw $e;
        }

        if (array_intersect_key(array_flip(self::SHIPPING_SAVE_FIELDS), $data)) {
            $this->saveOrderShipping($orderId, $data);
        }

        return true;
    }

    /** The shipping fields the order edit form can submit. Named once, so the caller's
     *  "is there anything to do" test and the per-field writes below cannot drift apart. */
    private const SHIPPING_SAVE_FIELDS = [
        'ordershipping_name',
        'ordershipping_price',
        'ordershipping_tax',
        'ordershipping_tracking_id',
    ];

    /** Update or create the ordershippings row for an order. */
    protected function saveOrderShipping(string $orderId, array $data): void
    {
        if (!array_intersect_key(array_flip(self::SHIPPING_SAVE_FIELDS), $data)) {
            return;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('j2commerce_ordershipping_id'))
            ->from($db->quoteName('#__j2commerce_ordershippings'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            // Same ordering as getOrderShipping(), so this updates the row the form showed.
            ->order($db->quoteName('j2commerce_ordershipping_id') . ' ASC')
            ->bind(':orderId', $orderId);
        $db->setQuery($query);
        $shippingId = (int) $db->loadResult();

        $name     = (string) ($data['ordershipping_name'] ?? '');
        $price    = number_format((float) ($data['ordershipping_price'] ?? 0), 5, '.', '');
        $tax      = number_format((float) ($data['ordershipping_tax'] ?? 0), 5, '.', '');
        // Trimmed at the source, so the guard below and the stored value agree with
        // saveTrackingNumber(), which refuses on trim(). The column collates PAD SPACE,
        // so an untrimmed ' ' would both satisfy the guard and still read as empty to
        // claimLabelSlot()'s free-slot test -- releasing the claim and leaving the slot
        // takeable in one save.
        $tracking = trim((string) ($data['ordershipping_tracking_id'] ?? ''));

        if ($shippingId > 0) {
            $update = $db->getQuery(true)
                ->update($db->quoteName('#__j2commerce_ordershippings'))
                ->where($db->quoteName('j2commerce_ordershipping_id') . ' = :shippingId')
                ->bind(':shippingId', $shippingId, ParameterType::INTEGER);

            // Only the fields the caller actually supplied, as the payment branch above
            // already does. The trigger in save() fires on any one of these four, so
            // writing all four unconditionally let a save made for one of them blank the
            // other three back to the '' / 0 defaults read above.
            if (\array_key_exists('ordershipping_name', $data)) {
                $update->set($db->quoteName('ordershipping_name') . ' = :name')
                    ->bind(':name', $name);
            }

            if (\array_key_exists('ordershipping_price', $data)) {
                $update->set($db->quoteName('ordershipping_price') . ' = :price')
                    ->bind(':price', $price);
            }

            if (\array_key_exists('ordershipping_tax', $data)) {
                $update->set($db->quoteName('ordershipping_tax') . ' = :tax')
                    ->bind(':tax', $tax);
            }

            if (\array_key_exists('ordershipping_tracking_id', $data)) {
                $update->set($db->quoteName('ordershipping_tracking_id') . ' = :tracking')
                    ->bind(':tracking', $tracking);

                // Storing a number is what the claim was held for, so this is the same
                // release saveTrackingNumber() performs -- including its precondition, which
                // is why the two now agree. Emptying the field is not a release: the claim is
                // what stops a second billable label, and the form surfaces it in its own
                // badge for a person to act on deliberately.
                if ($tracking !== '') {
                    $update->set($db->quoteName('ordershipping_label_claim') . ' = ' . $db->quote(''));
                }
            }

            $db->setQuery($update);
            $db->execute();

            return;
        }

        $row = (object) [
            'order_id'                  => $orderId,
            'ordershipping_type'        => '',
            'ordershipping_price'       => $price,
            'ordershipping_name'        => $name,
            'ordershipping_code'        => '',
            'ordershipping_tax'         => $tax,
            'ordershipping_extra'       => '0.00000',
            'ordershipping_tracking_id' => $tracking,
        ];
        $db->insertObject('#__j2commerce_ordershippings', $row, 'j2commerce_ordershipping_id');
    }

    /**
     * Update quantities and unit prices of existing order items, re-extending
     * line totals (orderitem_finalprice* are quantity-extended values).
     * Stock is intentionally NOT adjusted here — inventory changes only on
     * add/remove item and via the explicit Inventory ± buttons.
     */
    public function updateOrderItemLines(string $orderId, array $quantities, array $prices, bool $commitStock = false): int
    {
        $db      = $this->getDatabase();
        $query   = $db->getQuery(true)
            ->select([
                $db->quoteName('oi.j2commerce_orderitem_id'),
                $db->quoteName('oi.orderitem_quantity'),
                $db->quoteName('oi.orderitem_price'),
                $db->quoteName('oi.orderitem_option_price'),
                $db->quoteName('oi.orderitem_per_item_tax'),
                $db->quoteName('oi.orderitem_tax'),
                $db->quoteName('oi.orderitem_finalprice'),
                $db->quoteName('oi.orderitem_discount'),
                $db->quoteName('oi.orderitem_weight'),
                $db->quoteName('oi.orderitem_name'),
                $db->quoteName('oi.variant_id'),
                $db->quoteName('v.manage_stock'),
                $db->quoteName('v.allow_backorder'),
            ])
            ->from($db->quoteName('#__j2commerce_orderitems', 'oi'))
            ->join(
                'LEFT',
                $db->quoteName('#__j2commerce_variants', 'v')
                . ' ON ' . $db->quoteName('v.j2commerce_variant_id') . ' = ' . $db->quoteName('oi.variant_id')
            )
            ->where($db->quoteName('oi.order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);
        $db->setQuery($query);
        $items   = $db->loadObjectList('j2commerce_orderitem_id') ?: [];
        $updated = 0;

        $including = (int) $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('is_including_tax'))
                ->from($db->quoteName('#__j2commerce_orders'))
                ->where($db->quoteName('order_id') . ' = :orderId')
                ->bind(':orderId', $orderId)
        )->loadResult() === 1;

        foreach ($items as $itemId => $row) {
            $qty   = isset($quantities[$itemId]) ? max(1, (int) $quantities[$itemId]) : (int) $row->orderitem_quantity;
            $price = isset($prices[$itemId]) ? max(0.0, (float) $prices[$itemId]) : (float) $row->orderitem_price;

            if ($qty === (int) $row->orderitem_quantity && abs($price - (float) $row->orderitem_price) < 0.000001) {
                continue;
            }

            $optionPrice = (float) $row->orderitem_option_price;
            $perItemTax  = (float) $row->orderitem_per_item_tax;
            $discount    = (float) $row->orderitem_discount;
            $finalPrice  = $this->recomputeOrderItemFinalPrice($orderId, $row, $price, $optionPrice, $qty, $discount);
            $oldFinal    = (float) $row->orderitem_finalprice;
            // The line keeps the tax it was sold at, scaled with its value, like the sibling editors.
            $lineTax     = $oldFinal > 0.0 ? (float) $row->orderitem_tax * ($finalPrice / $oldFinal) : $perItemTax * $qty;

            $qtyStr         = (string) $qty;
            $priceStr       = number_format($price, 5, '.', '');
            $finalStr       = number_format($finalPrice, 5, '.', '');
            $taxStr         = number_format($lineTax, 5, '.', '');
            $perItemTaxStr  = number_format($lineTax / $qty, 5, '.', '');
            $withTaxStr     = number_format($including ? $finalPrice : $finalPrice + $lineTax, 5, '.', '');
            $withoutTaxStr  = number_format($including ? $finalPrice - $lineTax : $finalPrice, 5, '.', '');
            $weightTotalStr = (string) ((float) $row->orderitem_weight * $qty);
            $rowId          = (int) $itemId;

            $update = $db->getQuery(true)
                ->update($db->quoteName('#__j2commerce_orderitems'))
                ->set($db->quoteName('orderitem_quantity') . ' = :qty')
                ->set($db->quoteName('orderitem_price') . ' = :price')
                ->set($db->quoteName('orderitem_finalprice') . ' = :finalPrice')
                ->set($db->quoteName('orderitem_tax') . ' = :lineTax')
                ->set($db->quoteName('orderitem_per_item_tax') . ' = :perItemTax')
                ->set($db->quoteName('orderitem_finalprice_without_tax') . ' = :finalNoTax')
                ->set($db->quoteName('orderitem_finalprice_with_tax') . ' = :finalWithTax')
                ->set($db->quoteName('orderitem_weight_total') . ' = :weightTotal')
                ->where($db->quoteName('j2commerce_orderitem_id') . ' = :itemId')
                ->bind(':qty', $qtyStr)
                ->bind(':price', $priceStr)
                ->bind(':finalPrice', $finalStr)
                ->bind(':lineTax', $taxStr)
                ->bind(':perItemTax', $perItemTaxStr)
                ->bind(':finalNoTax', $withoutTaxStr)
                ->bind(':finalWithTax', $withTaxStr)
                ->bind(':weightTotal', $weightTotalStr)
                ->bind(':itemId', $rowId, ParameterType::INTEGER);
            $db->setQuery($update);
            $db->execute();

            // On already-committed orders, deduct the increase / restore the decrease.
            $qtyDelta = $qty - (int) $row->orderitem_quantity;
            if ($commitStock && $qtyDelta !== 0 && (int) ($row->variant_id ?? 0) > 0) {
                $this->commitStockAdjust($orderId, $row, -$qtyDelta, (string) ($row->orderitem_name ?? ''));
            }

            $updated++;
        }

        return $updated;
    }

    /**
     * Extend a line to its stored total, giving subscribers the chance to replace the result.
     *
     * Column ownership on an admin edit: the component RECOMPUTES orderitem_finalprice,
     * orderitem_finalprice_with_tax, orderitem_finalprice_without_tax and orderitem_weight_total
     * on every line edit, plus orderitem_option_price, orderitem_weight and orderitem_tax when the
     * options or variant change. It does NOT recompute orderitem_price, orderitem_quantity or
     * orderitem_discount — those stay as whoever wrote them last, extensions included.
     *
     * That split is why this hook exists. orderitem_price is extension-writable while
     * orderitem_option_price is derived by the component, so without a hook an adjusted base price
     * would be recombined with an option price computed on the original basis and stored as a
     * figure belonging to neither. A subscriber replaces $payload->final_price to keep the line on
     * its own basis; the line tax each caller derives afterwards follows the price returned here.
     *
     * $line carries only the columns its caller loaded and differs between them; the payload
     * object is the stable part of the contract.
     */
    private function recomputeOrderItemFinalPrice(
        string $orderId,
        object $line,
        float $price,
        float $optionPrice,
        int $qty,
        float $discount
    ): float {
        $payload = (object) [
            'final_price'  => max(0.0, ($price + $optionPrice) * $qty - $discount),
            'price'        => $price,
            'option_price' => $optionPrice,
            'quantity'     => $qty,
            'discount'     => $discount,
        ];

        J2CommerceHelper::plugin()->event('RecalculateOrderItemFinalPrice', [&$payload, $line, $orderId]);

        return max(0.0, (float) $payload->final_price);
    }

    /** Search enabled product variants by name (title) or SKU for the admin order editor. */
    public function searchProductVariants(string $term, int $limit = 10, bool $excludeSubscription = false, int $offset = 0): array
    {
        if (trim($term) === '') {
            return [];
        }

        $db     = $this->getDatabase();
        $search = '%' . trim($term) . '%';

        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('v.j2commerce_variant_id', 'variant_id'),
                $db->quoteName('v.sku'),
                $db->quoteName('v.price'),
                $db->quoteName('p.j2commerce_product_id', 'product_id'),
                $db->quoteName('p.product_type'),
                $db->quoteName('c.title', 'product_name'),
            ])
            ->from($db->quoteName('#__j2commerce_variants', 'v'))
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_products', 'p')
                . ' ON ' . $db->quoteName('p.j2commerce_product_id') . ' = ' . $db->quoteName('v.product_id')
            )
            ->join(
                'INNER',
                $db->quoteName('#__content', 'c')
                . ' ON ' . $db->quoteName('c.id') . ' = ' . $db->quoteName('p.product_source_id')
                . ' AND ' . $db->quoteName('p.product_source') . ' = ' . $db->quote('com_content')
            )
            ->where($db->quoteName('p.enabled') . ' = 1')
            // Master rows of variable products are placeholders, not purchasable variants.
            ->where(
                'NOT (' . $db->quoteName('v.is_master') . ' = 1 AND '
                . $db->quoteName('p.product_type') . ' = ' . $db->quote('variable') . ')'
            )
            ->where(
                '(' . $db->quoteName('v.sku') . ' LIKE :sku'
                . ' OR ' . $db->quoteName('c.title') . ' LIKE :title' . ')'
            )
            ->bind(':sku', $search)
            ->bind(':title', $search)
            ->order($db->quoteName('c.title') . ' ASC, ' . $db->quoteName('v.j2commerce_variant_id') . ' ASC')
            ->setLimit($limit, $offset);

        if ($excludeSubscription) {
            $subTypes = implode(',', $query->bindArray(ProductTypeHelper::typesWith(ProductTypeHelper::SUBSCRIPTION) ?: [''], ParameterType::STRING));
            // A NULL product_type is not a subscription — keep it (NULL NOT IN (...) is NULL, which would drop the row).
            $query->where(
                '(' . $db->quoteName('p.product_type') . ' IS NULL'
                . ' OR ' . $db->quoteName('p.product_type') . ' NOT IN (' . $subTypes . '))'
            );
        }

        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    /** Count matching product variants for the search pager (same filters as the search). */
    public function countSearchProductVariants(string $term, bool $excludeSubscription = false): int
    {
        if (trim($term) === '') {
            return 0;
        }

        $db     = $this->getDatabase();
        $search = '%' . trim($term) . '%';

        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_variants', 'v'))
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_products', 'p')
                . ' ON ' . $db->quoteName('p.j2commerce_product_id') . ' = ' . $db->quoteName('v.product_id')
            )
            ->join(
                'INNER',
                $db->quoteName('#__content', 'c')
                . ' ON ' . $db->quoteName('c.id') . ' = ' . $db->quoteName('p.product_source_id')
                . ' AND ' . $db->quoteName('p.product_source') . ' = ' . $db->quote('com_content')
            )
            ->where($db->quoteName('p.enabled') . ' = 1')
            ->where(
                'NOT (' . $db->quoteName('v.is_master') . ' = 1 AND '
                . $db->quoteName('p.product_type') . ' = ' . $db->quote('variable') . ')'
            )
            ->where(
                '(' . $db->quoteName('v.sku') . ' LIKE :sku'
                . ' OR ' . $db->quoteName('c.title') . ' LIKE :title' . ')'
            )
            ->bind(':sku', $search)
            ->bind(':title', $search);

        if ($excludeSubscription) {
            $subTypes = implode(',', $query->bindArray(ProductTypeHelper::typesWith(ProductTypeHelper::SUBSCRIPTION) ?: [''], ParameterType::STRING));
            $query->where(
                '(' . $db->quoteName('p.product_type') . ' IS NULL'
                . ' OR ' . $db->quoteName('p.product_type') . ' NOT IN (' . $subTypes . '))'
            );
        }

        $db->setQuery($query);

        return (int) $db->loadResult();
    }

    /** Add a product variant to an order as a new line item. */
    public function addOrderItemFromVariant(string $orderId, int $variantId, int $qty = 1, bool $blockSubscription = false, bool $commitStock = false): ?object
    {
        $qty = max(1, $qty);
        $db  = $this->getDatabase();

        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('v.j2commerce_variant_id'),
                $db->quoteName('v.product_id'),
                $db->quoteName('v.sku'),
                $db->quoteName('v.price'),
                $db->quoteName('v.weight'),
                $db->quoteName('v.manage_stock'),
                $db->quoteName('v.allow_backorder'),
                $db->quoteName('p.product_type'),
                $db->quoteName('p.taxprofile_id'),
                $db->quoteName('p.vendor_id'),
                $db->quoteName('c.title', 'product_name'),
            ])
            ->from($db->quoteName('#__j2commerce_variants', 'v'))
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_products', 'p')
                . ' ON ' . $db->quoteName('p.j2commerce_product_id') . ' = ' . $db->quoteName('v.product_id')
            )
            ->join(
                'LEFT',
                $db->quoteName('#__content', 'c')
                . ' ON ' . $db->quoteName('c.id') . ' = ' . $db->quoteName('p.product_source_id')
                . ' AND ' . $db->quoteName('p.product_source') . ' = ' . $db->quote('com_content')
            )
            ->where($db->quoteName('v.j2commerce_variant_id') . ' = :variantId')
            ->bind(':variantId', $variantId, ParameterType::INTEGER);
        $db->setQuery($query);
        $variant = $db->loadObject();

        if (!$variant) {
            return null;
        }

        // Guest orders must never carry subscription products (enforced at add time, not just in search).
        if ($blockSubscription && ProductTypeHelper::has($variant->product_type, ProductTypeHelper::SUBSCRIPTION)) {
            return null;
        }

        if (InventoryHelper::isManagingStock($variant)
            && !InventoryHelper::isBackorderAllowed($variant)
            && InventoryHelper::getAvailableQuantity((int) $variant->j2commerce_variant_id) < $qty
        ) {
            throw new UserFacingException(Text::_('COM_J2COMMERCE_NOT_ENOUGH_STOCK'));
        }

        $price      = (float) $variant->price;
        $finalPrice = $price * $qty;
        $user       = Factory::getApplication()->getIdentity();

        // Persist the product image paths in orderitem_params so the order view,
        // confirmation, and my-account templates render the thumbnail the same way
        // as a checkout-created line (they all read orderitem_params->thumb_image).
        // Strip the "#joomlaImage://..." metadata fragment so the stored value is a
        // clean path — matching what checkout stores.
        $cleanImagePath  = static fn ($path): string => explode('#', (string) $path, 2)[0];
        $images          = ProductHelper::getProductImages((int) $variant->product_id);
        $orderItemParams = json_encode([
            'thumb_image' => $images ? $cleanImagePath($images->thumb_image ?? $images->main_image ?? '') : '',
            'main_image'  => $images ? $cleanImagePath($images->main_image ?? '') : '',
        ]);

        $row = (object) [
            'order_id'                         => $orderId,
            'orderitem_type'                   => 'normal',
            'cart_id'                          => 0,
            'cartitem_id'                      => 0,
            'product_id'                       => (int) $variant->product_id,
            'product_type'                     => (string) ($variant->product_type ?? 'simple'),
            'variant_id'                       => (int) $variant->j2commerce_variant_id,
            'vendor_id'                        => (int) ($variant->vendor_id ?? 0),
            'orderitem_sku'                    => (string) ($variant->sku ?? ''),
            'orderitem_name'                   => (string) ($variant->product_name ?? $variant->sku ?? ''),
            'orderitem_attributes'             => '',
            'orderitem_quantity'               => (string) $qty,
            'orderitem_taxprofile_id'          => (int) ($variant->taxprofile_id ?? 0),
            'orderitem_per_item_tax'           => '0.00000',
            'orderitem_tax'                    => '0.00000',
            'orderitem_discount'               => '0.00000',
            'orderitem_discount_tax'           => '0.00000',
            'orderitem_price'                  => number_format($price, 5, '.', ''),
            'orderitem_option_price'           => '0.00000',
            'orderitem_finalprice'             => number_format($finalPrice, 5, '.', ''),
            'orderitem_finalprice_with_tax'    => number_format($finalPrice, 5, '.', ''),
            'orderitem_finalprice_without_tax' => number_format($finalPrice, 5, '.', ''),
            'orderitem_params'                 => $orderItemParams,
            'created_on'                       => Factory::getDate()->toSql(),
            'created_by'                       => (int) ($user?->id ?? 0),
            'orderitem_weight'                 => (string) ((float) ($variant->weight ?? 0)),
            'orderitem_weight_total'           => (string) ((float) ($variant->weight ?? 0) * $qty),
        ];

        // Let extensions substitute per-line values (e.g. a per-variant tax profile) before the row is
        // persisted — the admin counterpart to the storefront onJ2CommerceGetDiscountedPrice seam.
        // $row is passed by reference; $variant carries the variant_id needed to resolve a per-variant value.
        $baseline = (array) $row;

        J2CommerceHelper::plugin()->event('BeforeAddOrderItem', [&$row, $variant]);

        OrderHelper::normalizeOrderItemRow($row, $baseline);

        $db->insertObject('#__j2commerce_orderitems', $row, 'j2commerce_orderitem_id');

        // Fires once the row is persisted and carries its real j2commerce_orderitem_id,
        // for extensions that need the finished record rather than the pre-insert draft.
        J2CommerceHelper::plugin()->event('AfterAddOrderItem', [&$row, $variant]);

        $this->copyVariantAttributes((int) $row->j2commerce_orderitem_id, (int) $variant->j2commerce_variant_id);

        // Deduct stock only when the order already commits stock (Confirmed/Pending);
        // drafts commit at confirmation via reduceOrderStock (avoids double-deduction).
        $row->manages_stock = InventoryHelper::isManagingStock($variant);

        $newStock = $commitStock
            ? $this->commitStockAdjust($orderId, $variant, -$qty, (string) ($variant->product_name ?? $row->orderitem_name))
            : null;

        $row->stock_quantity = $newStock ?? InventoryHelper::getStockQuantity((int) $variant->j2commerce_variant_id);
        $row->image_url      = $this->resolveItemImage((int) $variant->product_id);

        return $row;
    }

    /** Copy a variant's option values into orderitemattributes rows for display. */
    protected function copyVariantAttributes(int $orderitemId, int $variantId): void
    {
        if ($orderitemId < 1 || $variantId < 1) {
            return;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('product_optionvalue_ids'))
            ->from($db->quoteName('#__j2commerce_product_variant_optionvalues'))
            ->where($db->quoteName('variant_id') . ' = :variantId')
            ->bind(':variantId', $variantId, ParameterType::INTEGER);
        $db->setQuery($query);
        $ids = array_filter(array_map('intval', explode(',', (string) $db->loadResult())));

        if (empty($ids)) {
            return;
        }

        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('pov.j2commerce_product_optionvalue_id'),
                $db->quoteName('pov.productoption_id'),
                $db->quoteName('pov.product_optionvalue_price'),
                $db->quoteName('pov.product_optionvalue_prefix'),
                $db->quoteName('o.option_name'),
                $db->quoteName('o.type'),
                $db->quoteName('ov.optionvalue_name'),
            ])
            ->from($db->quoteName('#__j2commerce_product_optionvalues', 'pov'))
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_product_options', 'po')
                . ' ON ' . $db->quoteName('po.j2commerce_productoption_id') . ' = ' . $db->quoteName('pov.productoption_id')
            )
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_options', 'o')
                . ' ON ' . $db->quoteName('o.j2commerce_option_id') . ' = ' . $db->quoteName('po.option_id')
            )
            ->join(
                'LEFT',
                $db->quoteName('#__j2commerce_optionvalues', 'ov')
                . ' ON ' . $db->quoteName('ov.j2commerce_optionvalue_id') . ' = ' . $db->quoteName('pov.optionvalue_id')
            )
            ->whereIn($db->quoteName('pov.j2commerce_product_optionvalue_id'), $ids, ParameterType::INTEGER);
        $db->setQuery($query);

        foreach ($db->loadObjectList() ?: [] as $value) {
            $attr = (object) [
                'orderitem_id'                   => $orderitemId,
                'productattributeoption_id'      => (int) $value->productoption_id,
                'productattributeoptionvalue_id' => (int) $value->j2commerce_product_optionvalue_id,
                'orderitemattribute_name'        => (string) $value->option_name,
                'orderitemattribute_value'       => (string) ($value->optionvalue_name ?? ''),
                'orderitemattribute_prefix'      => substr((string) ($value->product_optionvalue_prefix ?: '+'), 0, 1),
                'orderitemattribute_price'       => number_format((float) $value->product_optionvalue_price, 5, '.', ''),
                'orderitemattribute_code'        => '',
                'orderitemattribute_type'        => (string) ($value->type ?? 'select'),
            ];
            $db->insertObject('#__j2commerce_orderitemattributes', $attr, 'j2commerce_orderitemattribute_id');
        }
    }

    /** Product ids (from $productIds) carrying at least one non-variant option the order editor can change. */
    public function getProductsWithEditableOptions(array $productIds): array
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds), static fn (int $id): bool => $id > 0)));

        if ($productIds === []) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true);
        $query->select('DISTINCT ' . $db->quoteName('po.product_id'))
            ->from($db->quoteName('#__j2commerce_product_options', 'po'))
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_options', 'o')
                . ' ON ' . $db->quoteName('o.j2commerce_option_id') . ' = ' . $db->quoteName('po.option_id')
            )
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_products', 'pp')
                . ' ON ' . $db->quoteName('pp.j2commerce_product_id') . ' = ' . $db->quoteName('po.product_id')
            )
            ->whereIn($db->quoteName('po.product_id'), $productIds, ParameterType::INTEGER)
            ->where('NOT ' . $this->variantOptionCondition($query))
            ->whereIn($db->quoteName('o.type'), self::EDITABLE_OPTION_TYPES, ParameterType::STRING);
        $db->setQuery($query);

        return array_map('intval', $db->loadColumn() ?: []);
    }

    /** The Update Options modal payload for one line of this order, or null when the line has nothing to edit. */
    public function getOrderItemOptionsEditor(string $orderId, int $orderitemId): ?array
    {
        $line    = $this->loadOrderLine($orderId, $orderitemId);
        $options = $line ? $this->loadEditableProductOptions((int) $line->product_id) : [];

        if ($options === []) {
            return null;
        }

        ['matched' => $matched, 'preserved' => $preserved] = $this->matchLineAttributes($this->readLineAttributes($line), $options);

        $payload = [];

        foreach ($options as $id => $option) {
            $attrs    = $matched[$id] ?? [];
            $selected = [];

            foreach ($attrs as $attr) {
                $selected[(int) ($attr->productattributeoptionvalue_id ?? 0)] = (float) ($attr->orderitemattribute_price ?? 0);
            }

            // The storefront stores text options entity-encoded (ProductHelper); decode once so the
            // pre-filled field shows the text and a re-save does not encode it a second time.
            $payload[] = self::optionPayload(
                $option,
                $selected,
                html_entity_decode((string) ($attrs[0]->orderitemattribute_value ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')
            );
        }

        $variantNames = array_map([self::class, 'normalizeOptionName'], $this->loadVariantOptionNames((int) $line->product_id));
        $kept         = [];

        foreach ($preserved as $attr) {
            $name = (string) ($attr->orderitemattribute_name ?? '');
            $type = (string) ($attr->orderitemattribute_type ?? '');

            // Variant values belong to the variant, and upload values are stored under a mangled file name.
            if ($name === '' || \in_array($type, ['file', 'image'], true) || \in_array(self::normalizeOptionName($name), $variantNames, true)) {
                continue;
            }

            $kept[] = [
                'label' => J2htmlHelper::translateKey($name),
                'value' => html_entity_decode(\is_scalar($attr->orderitemattribute_value ?? null) ? (string) $attr->orderitemattribute_value : '', ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            ];
        }

        return [
            'line' => [
                'id'       => (int) $line->j2commerce_orderitem_id,
                'name'     => (string) $line->orderitem_name,
                'price'    => (float) $line->orderitem_price,
                'quantity' => max(1, (int) $line->orderitem_quantity),
                'discount' => (float) $line->orderitem_discount,
                // The option price share the editable options do not account for (variant or plugin-priced).
                'fixed_option_price' => round(array_reduce(
                    array_merge([], ...array_values($matched)),
                    static fn (float $carry, object $attr): float => $carry - self::signedAmount((string) $attr->orderitemattribute_prefix, (float) $attr->orderitemattribute_price),
                    (float) $line->orderitem_option_price
                ), 5),
            ],
            'options' => $payload,
            'kept'    => $kept,
        ];
    }

    /**
     * Replace the editable option values of one order line, re-derive its option price, final
     * prices, tax and weight, and mirror the result into orderitem_attributes and the attribute rows.
     *
     * @return  array{changes: string[], attributes: array, line: object}
     *
     * @throws  \RuntimeException  With a translated message when the submission does not fit the line's product.
     */
    public function updateOrderItemOptions(object $order, int $orderitemId, array $submitted, array $priceOverrides): array
    {
        $orderId = (string) $order->order_id;
        $line    = $this->loadOrderLine($orderId, $orderitemId);
        $options = $line ? $this->loadEditableProductOptions((int) $line->product_id) : [];

        if ($options === []) {
            throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
        }

        $entries = $this->buildOptionEntries($options, $submitted, $priceOverrides);

        ['matched' => $matched, 'preserved' => $preserved] = $this->matchLineAttributes($this->readLineAttributes($line), $options);

        J2CommerceHelper::plugin()->event('BeforeUpdateOrderItemOptions', [&$entries, $line, $order]);

        $changes = [];

        foreach ($options as $id => $option) {
            $before = implode(', ', array_map([self::class, 'describeAttribute'], $matched[$id] ?? []));
            $after  = implode(', ', array_map(
                [self::class, 'describeAttribute'],
                array_filter($entries, static fn (object $e): bool => (int) ($e->productattributeoption_id ?? 0) === $id)
            ));

            if ($before !== $after) {
                $changes[] = J2htmlHelper::translateKey((string) $option->option_name) . ': '
                    . ($before === '' ? Text::_('JNONE') : $before) . ' → ' . ($after === '' ? Text::_('JNONE') : $after);
            }
        }

        if ($changes === []) {
            return ['changes' => [], 'attributes' => [], 'line' => $line];
        }

        // Only the editable options' share of the stored option price and weight is swapped, so any
        // amount a plugin-priced or variant option contributed at checkout stays on the line.
        $optionPrice = (float) $line->orderitem_option_price;
        $unitWeight  = (float) $line->orderitem_weight;

        foreach ($matched as $id => $attrs) {
            foreach ($attrs as $attr) {
                $optionPrice -= self::signedAmount((string) $attr->orderitemattribute_prefix, (float) $attr->orderitemattribute_price);
                $unitWeight -= self::optionValueWeight($options[$id]->values[(int) $attr->productattributeoptionvalue_id] ?? null);
            }
        }

        foreach ($entries as $entry) {
            $optionId    = (int) ($entry->productattributeoption_id ?? 0);
            $optionPrice += self::signedAmount((string) ($entry->orderitemattribute_prefix ?? ''), (float) ($entry->orderitemattribute_price ?? 0));
            $unitWeight += self::optionValueWeight($options[$optionId]->values[(int) ($entry->productattributeoptionvalue_id ?? 0)] ?? null);
        }

        $qty        = max(1, (int) $line->orderitem_quantity);
        $unitWeight = max(0.0, $unitWeight);
        $finalPrice = $this->recomputeOrderItemFinalPrice(
            $orderId,
            $line,
            (float) $line->orderitem_price,
            $optionPrice,
            $qty,
            (float) $line->orderitem_discount
        );
        $oldFinal   = (float) $line->orderitem_finalprice;

        // The line keeps the tax rate it was sold at; Recalculate re-derives tax from the profile when wanted.
        $lineTax   = $oldFinal > 0.0 ? (float) $line->orderitem_tax * ($finalPrice / $oldFinal) : (float) $line->orderitem_tax;
        $including = (int) ($order->is_including_tax ?? 0) === 1;

        $attributes = array_merge($preserved, $entries);
        $db         = $this->getDatabase();

        $attributesJson = json_encode($attributes, JSON_THROW_ON_ERROR);
        $optionPriceStr = number_format($optionPrice, 5, '.', '');
        $finalStr       = number_format($finalPrice, 5, '.', '');
        $withTaxStr     = number_format($including ? $finalPrice : $finalPrice + $lineTax, 5, '.', '');
        $lineTaxStr     = number_format($lineTax, 5, '.', '');
        $perItemTaxStr  = number_format($lineTax / $qty, 5, '.', '');
        $weightStr      = (string) $unitWeight;
        $weightTotalStr = (string) ($unitWeight * $qty);

        $db->transactionStart(true);

        try {
            $update = $db->getQuery(true)
                ->update($db->quoteName('#__j2commerce_orderitems'))
                ->set($db->quoteName('orderitem_attributes') . ' = :attributes')
                ->set($db->quoteName('orderitem_option_price') . ' = :optionPrice')
                ->set($db->quoteName('orderitem_finalprice') . ' = :finalPrice')
                ->set($db->quoteName('orderitem_finalprice_without_tax') . ' = :finalNoTax')
                ->set($db->quoteName('orderitem_finalprice_with_tax') . ' = :finalWithTax')
                ->set($db->quoteName('orderitem_tax') . ' = :lineTax')
                ->set($db->quoteName('orderitem_per_item_tax') . ' = :perItemTax')
                ->set($db->quoteName('orderitem_weight') . ' = :weight')
                ->set($db->quoteName('orderitem_weight_total') . ' = :weightTotal')
                ->where($db->quoteName('j2commerce_orderitem_id') . ' = :itemId')
                ->bind(':attributes', $attributesJson)
                ->bind(':optionPrice', $optionPriceStr)
                ->bind(':finalPrice', $finalStr)
                ->bind(':finalNoTax', $finalStr)
                ->bind(':finalWithTax', $withTaxStr)
                ->bind(':lineTax', $lineTaxStr)
                ->bind(':perItemTax', $perItemTaxStr)
                ->bind(':weight', $weightStr)
                ->bind(':weightTotal', $weightTotalStr)
                ->bind(':itemId', $orderitemId, ParameterType::INTEGER);
            $db->setQuery($update)->execute();

            $this->replaceAttributeRows($orderitemId, $attributes);

            $db->transactionCommit(true);
        } catch (\Throwable $e) {
            $db->transactionRollback(true);

            throw $e;
        }

        $line = $this->loadOrderLine($orderId, $orderitemId);

        J2CommerceHelper::plugin()->event('AfterUpdateOrderItemOptions', [$line, $attributes, $order]);

        return ['changes' => $changes, 'attributes' => self::attributePairs($attributes), 'line' => $line];
    }

    /**
     * The Update Options modal payload for a catalog product about to be added, or null when the
     * variant is not an enabled product's or the product has nothing to choose.
     */
    public function getProductOptionsEditor(int $variantId): ?array
    {
        if ($variantId < 1) {
            return null;
        }

        $db     = $this->getDatabase();
        $source = 'com_content';
        $query  = $db->getQuery(true)
            ->select([
                $db->quoteName('v.product_id'),
                $db->quoteName('v.price'),
                $db->quoteName('v.sku'),
                $db->quoteName('c.title', 'product_name'),
            ])
            ->from($db->quoteName('#__j2commerce_variants', 'v'))
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_products', 'p')
                . ' ON ' . $db->quoteName('p.j2commerce_product_id') . ' = ' . $db->quoteName('v.product_id')
            )
            ->join(
                'LEFT',
                $db->quoteName('#__content', 'c')
                . ' ON ' . $db->quoteName('c.id') . ' = ' . $db->quoteName('p.product_source_id')
                . ' AND ' . $db->quoteName('p.product_source') . ' = :source'
            )
            ->where($db->quoteName('v.j2commerce_variant_id') . ' = :variantId')
            ->where($db->quoteName('p.enabled') . ' = 1')
            ->bind(':source', $source)
            ->bind(':variantId', $variantId, ParameterType::INTEGER);
        $db->setQuery($query);
        $variant = $db->loadObject();
        $options = $variant ? $this->loadEditableProductOptions((int) $variant->product_id) : [];

        if ($options === []) {
            return null;
        }

        return [
            'line' => [
                'id'                 => 0,
                'name'               => (string) ($variant->product_name ?? $variant->sku ?? ''),
                'price'              => (float) $variant->price,
                'quantity'           => 1,
                'discount'           => 0.0,
                'fixed_option_price' => 0.0,
            ],
            'options' => array_values(array_map(static fn (object $option): array => self::optionPayload($option), $options)),
            'kept'    => [],
        ];
    }

    /**
     * Throws the translated message updateOrderItemOptions() would for this selection, without
     * touching any order line, so a product can be checked before its line is created.
     *
     * @throws  \RuntimeException
     */
    public function validateProductOptionSelection(int $productId, array $submitted, array $priceOverrides): void
    {
        $this->buildOptionEntries($this->loadEditableProductOptions($productId), $submitted, $priceOverrides);
    }

    public function getVariantProductId(int $variantId): int
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('product_id'))
            ->from($db->quoteName('#__j2commerce_variants'))
            ->where($db->quoteName('j2commerce_variant_id') . ' = :variantId')
            ->bind(':variantId', $variantId, ParameterType::INTEGER);
        $db->setQuery($query);

        return (int) $db->loadResult();
    }

    /**
     * One option of the modal payload; $selected maps chosen product optionvalue ids to the price recorded for them.
     */
    private static function optionPayload(object $option, array $selected = [], string $text = ''): array
    {
        $priced = \in_array($option->type, self::PRICED_OPTION_TYPES, true);

        return [
            'id'       => (int) $option->id,
            'label'    => J2htmlHelper::translateKey((string) $option->option_name),
            'type'     => (string) $option->type,
            'required' => (int) $option->required === 1 && (int) $option->parent_id === 0,
            'values'   => $priced ? array_values(array_map(
                static fn (object $value): array => [
                    'id'       => (int) $value->id,
                    'label'    => J2htmlHelper::translateKey((string) ($value->optionvalue_name ?? '')),
                    'prefix'   => (string) $value->product_optionvalue_prefix,
                    'price'    => round((float) $value->product_optionvalue_price, 5),
                    'selected' => \array_key_exists((int) $value->id, $selected),
                    'override' => $selected[(int) $value->id] ?? null,
                ],
                $option->values
            )) : [],
            'text' => $priced ? '' : $text,
        ];
    }

    /**
     * Check a submitted selection against a product's editable options and build the attribute
     * records it stands for.
     *
     * @throws  \RuntimeException  With a translated message on an unknown option or value, a malformed value or a missing required option.
     */
    private function buildOptionEntries(array $options, array $submitted, array $priceOverrides): array
    {
        foreach (array_keys($submitted) as $key) {
            if ((string) (int) $key !== (string) $key || !isset($options[(int) $key])) {
                throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDERITEM_OPTIONS_INVALID'));
            }
        }

        $entries = [];

        foreach ($options as $id => $option) {
            $label = J2htmlHelper::translateKey((string) $option->option_name);
            $raw   = $submitted[$id] ?? null;
            $count = 0;

            if (\in_array($option->type, self::PRICED_OPTION_TYPES, true)) {
                if (\is_array($raw) && $option->type !== 'checkbox') {
                    throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDERITEM_OPTIONS_INVALID'));
                }

                $valueIds = $raw === null || $raw === '' ? [] : array_unique((array) $raw);

                foreach ($valueIds as $valueId) {
                    if (!\is_scalar($valueId) || !ctype_digit((string) $valueId) || !isset($option->values[(int) $valueId])) {
                        throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDERITEM_OPTIONS_INVALID'));
                    }

                    $valueId  = (int) $valueId;
                    $value    = $option->values[$valueId];
                    $override = $priceOverrides[$valueId] ?? null;

                    if ($override !== null && (!\is_scalar($override) || !is_numeric($override))) {
                        throw new UserFacingException(Text::sprintf('COM_J2COMMERCE_ORDERITEM_OPTION_VALUE_INVALID', $label));
                    }

                    $entries[] = (object) [
                        'orderitemattribute_name'        => (string) $option->option_name,
                        'orderitemattribute_value'       => (string) ($value->optionvalue_name ?? ''),
                        'orderitemattribute_type'        => (string) $option->type,
                        'orderitemattribute_price'       => round(max(0.0, (float) ($override ?? $value->product_optionvalue_price)), 5),
                        'orderitemattribute_prefix'      => substr((string) $value->product_optionvalue_prefix, 0, 1),
                        'orderitemattribute_code'        => '',
                        'productattributeoption_id'      => $id,
                        'productattributeoptionvalue_id' => $valueId,
                    ];
                    $count++;
                }
            } else {
                if (\is_array($raw)) {
                    throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDERITEM_OPTIONS_INVALID'));
                }

                $control = $option->type === 'textarea' ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u';
                $text    = trim((string) preg_replace($control, '', (string) ($raw ?? '')));

                if ($text !== '') {
                    if (!self::isValidOptionText((string) $option->type, $text)) {
                        throw new UserFacingException(Text::sprintf('COM_J2COMMERCE_ORDERITEM_OPTION_VALUE_INVALID', $label));
                    }

                    $entries[] = (object) [
                        'orderitemattribute_name'        => (string) $option->option_name,
                        'orderitemattribute_value'       => $text,
                        'orderitemattribute_type'        => (string) $option->type,
                        'orderitemattribute_price'       => 0,
                        'orderitemattribute_prefix'      => '',
                        'orderitemattribute_code'        => '',
                        'productattributeoption_id'      => $id,
                        'productattributeoptionvalue_id' => 0,
                    ];
                    $count++;
                }
            }

            // Child options only apply when their parent value is chosen, so only top-level options are enforced.
            if ($count === 0 && (int) $option->required === 1 && (int) $option->parent_id === 0) {
                throw new UserFacingException(Text::sprintf('COM_J2COMMERCE_ERR_FIELD_REQUIRED', $label));
            }
        }

        return $entries;
    }

    private function loadOrderLine(string $orderId, int $orderitemId): ?object
    {
        if ($orderId === '' || $orderitemId < 1) {
            return null;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName([
                'j2commerce_orderitem_id',
                'product_id',
                'product_type',
                'variant_id',
                'orderitem_sku',
                'orderitem_name',
                'orderitem_attributes',
                'orderitem_quantity',
                'orderitem_price',
                'orderitem_option_price',
                'orderitem_discount',
                'orderitem_finalprice',
                'orderitem_tax',
                'orderitem_weight',
            ]))
            ->from($db->quoteName('#__j2commerce_orderitems'))
            ->where($db->quoteName('j2commerce_orderitem_id') . ' = :itemId')
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':itemId', $orderitemId, ParameterType::INTEGER)
            ->bind(':orderId', $orderId);
        $db->setQuery($query);

        return $db->loadObject() ?: null;
    }

    /**
     * Both sides of a variant swap, for the Update Variant confirm step.
     *
     * @throws  \RuntimeException  With a translated message when the variant cannot replace the line's.
     */
    public function getOrderItemVariantSwap(string $orderId, int $orderitemId, int $variantId): array
    {
        [$line, , $target] = $this->resolveVariantSwap($orderId, $orderitemId, $variantId);

        return [
            'line' => [
                'id'       => (int) $line->j2commerce_orderitem_id,
                'name'     => (string) $line->orderitem_name,
                'quantity' => max(1, (int) $line->orderitem_quantity),
            ],
            'current' => [
                'sku'     => (string) $line->orderitem_sku,
                'options' => $this->describeVariant((int) $line->variant_id),
                'price'   => round((float) $line->orderitem_price, 5),
            ],
            'target' => [
                'id'      => (int) $target->j2commerce_variant_id,
                'sku'     => (string) ($target->sku ?? ''),
                'options' => $this->describeVariant((int) $target->j2commerce_variant_id),
                'price'   => round((float) $target->price, 5),
            ],
        ];
    }

    /**
     * Move an order line to another variant of the same product: SKU, unit price, weight and the
     * variant's attributes follow it, the line's other recorded attributes stay, and on an order
     * that already holds stock the old variant's units are returned and the new variant's taken.
     *
     * @return  array{changes: string[], attributes: array, line: object, stock: int, manages_stock: bool}
     *
     * @throws  \RuntimeException  With a translated message when the variant cannot replace the line's.
     */
    public function updateOrderItemVariant(object $order, int $orderitemId, int $variantId, ?float $priceOverride): array
    {
        $orderId                   = (string) $order->order_id;
        [$line, $current, $target] = $this->resolveVariantSwap($orderId, $orderitemId, $variantId);
        $targetId                  = (int) $target->j2commerce_variant_id;

        $variantNames = array_map([self::class, 'normalizeOptionName'], $this->loadVariantOptionNames((int) $line->product_id));
        $kept         = array_values(array_filter(
            $this->readLineAttributes($line),
            static fn (object $attr): bool => !\in_array(
                self::normalizeOptionName(\is_scalar($attr->orderitemattribute_name ?? null) ? (string) $attr->orderitemattribute_name : ''),
                $variantNames,
                true
            )
        ));

        // A variable product's price lives on the variant, so its option values carry no price of their own (as at checkout).
        $variantEntries = array_map(static fn (object $value): object => (object) [
            'orderitemattribute_name'        => (string) $value->option_name,
            'orderitemattribute_value'       => (string) ($value->optionvalue_name ?? ''),
            'orderitemattribute_type'        => (string) ($value->type ?? 'select'),
            'orderitemattribute_price'       => 0,
            'orderitemattribute_prefix'      => '',
            'orderitemattribute_code'        => '',
            'productattributeoption_id'      => (int) $value->productoption_id,
            'productattributeoptionvalue_id' => (int) $value->j2commerce_product_optionvalue_id,
        ], $this->loadVariantOptionValues($targetId));

        // The variant itself is fixed by the validation above; a handler may adjust what the line records for it.
        $update = (object) [
            'sku'        => (string) ($target->sku ?? ''),
            'price'      => round(max(0.0, $priceOverride ?? (float) $target->price), 5),
            'attributes' => array_merge($variantEntries, $kept),
        ];

        J2CommerceHelper::plugin()->event('BeforeUpdateOrderItemVariant', [&$update, $line, $target, $order]);

        $qty        = max(1, (int) $line->orderitem_quantity);
        $price      = max(0.0, (float) $update->price);
        $attributes = array_values(array_filter((array) $update->attributes, 'is_object'));
        $unitWeight = max(0.0, (float) $line->orderitem_weight - (float) ($current->weight ?? 0) + (float) ($target->weight ?? 0));
        $finalPrice = $this->recomputeOrderItemFinalPrice(
            $orderId,
            $line,
            $price,
            (float) $line->orderitem_option_price,
            $qty,
            (float) $line->orderitem_discount
        );
        $oldFinal   = (float) $line->orderitem_finalprice;
        $lineTax    = $oldFinal > 0.0 ? (float) $line->orderitem_tax * ($finalPrice / $oldFinal) : (float) $line->orderitem_tax;
        $including  = (int) ($order->is_including_tax ?? 0) === 1;

        $changes = [
            Text::_('COM_J2COMMERCE_VARIANT') . ': '
            . self::variantLabel((string) $line->orderitem_sku, $this->describeVariant((int) $line->variant_id))
            . ' → ' . self::variantLabel((string) $update->sku, $this->describeVariant($targetId)),
        ];

        if (abs($price - (float) $line->orderitem_price) > 0.000001) {
            $changes[] = Text::_('COM_J2COMMERCE_FIELD_UNIT_PRICE') . ': '
                . number_format((float) $line->orderitem_price, 2, '.', '') . ' → ' . number_format($price, 2, '.', '');
        }

        $db             = $this->getDatabase();
        $attributesJson = json_encode($attributes, JSON_THROW_ON_ERROR);
        $skuStr         = mb_substr((string) $update->sku, 0, 255);
        $priceStr       = number_format($price, 5, '.', '');
        $finalStr       = number_format($finalPrice, 5, '.', '');
        $withTaxStr     = number_format($including ? $finalPrice : $finalPrice + $lineTax, 5, '.', '');
        $lineTaxStr     = number_format($lineTax, 5, '.', '');
        $perItemTaxStr  = number_format($lineTax / $qty, 5, '.', '');
        $weightStr      = (string) $unitWeight;
        $weightTotalStr = (string) ($unitWeight * $qty);
        $itemName       = (string) $line->orderitem_name;

        $db->transactionStart(true);

        try {
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__j2commerce_orderitems'))
                ->set($db->quoteName('variant_id') . ' = :variantId')
                ->set($db->quoteName('orderitem_sku') . ' = :sku')
                ->set($db->quoteName('orderitem_price') . ' = :price')
                ->set($db->quoteName('orderitem_attributes') . ' = :attributes')
                ->set($db->quoteName('orderitem_finalprice') . ' = :finalPrice')
                ->set($db->quoteName('orderitem_finalprice_without_tax') . ' = :finalNoTax')
                ->set($db->quoteName('orderitem_finalprice_with_tax') . ' = :finalWithTax')
                ->set($db->quoteName('orderitem_tax') . ' = :lineTax')
                ->set($db->quoteName('orderitem_per_item_tax') . ' = :perItemTax')
                ->set($db->quoteName('orderitem_weight') . ' = :weight')
                ->set($db->quoteName('orderitem_weight_total') . ' = :weightTotal')
                ->where($db->quoteName('j2commerce_orderitem_id') . ' = :itemId')
                ->bind(':variantId', $targetId, ParameterType::INTEGER)
                ->bind(':sku', $skuStr)
                ->bind(':price', $priceStr)
                ->bind(':attributes', $attributesJson)
                ->bind(':finalPrice', $finalStr)
                ->bind(':finalNoTax', $finalStr)
                ->bind(':finalWithTax', $withTaxStr)
                ->bind(':lineTax', $lineTaxStr)
                ->bind(':perItemTax', $perItemTaxStr)
                ->bind(':weight', $weightStr)
                ->bind(':weightTotal', $weightTotalStr)
                ->bind(':itemId', $orderitemId, ParameterType::INTEGER);
            $db->setQuery($query)->execute();

            $this->replaceAttributeRows($orderitemId, $attributes);

            // Drafts commit stock at confirmation, so only an order already holding stock moves it now.
            if ($this->isStockCommitted($order)) {
                if ($current !== null) {
                    $this->commitStockAdjust($orderId, $current, $qty, $itemName);
                }

                $this->commitStockAdjust($orderId, $target, -$qty, $itemName);
            }

            $db->transactionCommit(true);
        } catch (\Throwable $e) {
            $db->transactionRollback(true);

            throw $e;
        }

        $line = $this->loadOrderLine($orderId, $orderitemId);

        J2CommerceHelper::plugin()->event('AfterUpdateOrderItemVariant', [$line, $target, $order]);

        return [
            'changes'       => $changes,
            'attributes'    => self::attributePairs($attributes),
            'line'          => $line,
            'stock'         => InventoryHelper::getStockQuantity($targetId),
            'manages_stock' => InventoryHelper::isManagingStock($target),
        ];
    }

    /**
     * @return  array{0: object, 1: ?object, 2: object}  The line, its current variant (null once deleted) and the target variant.
     *
     * @throws  \RuntimeException  With a translated message when the swap is not allowed.
     */
    private function resolveVariantSwap(string $orderId, int $orderitemId, int $variantId): array
    {
        $line = $this->loadOrderLine($orderId, $orderitemId);

        if (!$line || !\in_array((string) $line->product_type, ProductHelper::getVariableProductTypes(), true)) {
            throw new UserFacingException(Text::_('COM_J2COMMERCE_ERROR_INVALID_REQUEST'));
        }

        // Looked up within the line's own product, so a variant of any other product is simply not found.
        $target = $this->loadProductVariant((int) $line->product_id, $variantId);

        if ($target === null) {
            throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDERITEM_VARIANT_INVALID'));
        }

        if ((int) $target->j2commerce_variant_id === (int) $line->variant_id) {
            throw new UserFacingException(Text::_('COM_J2COMMERCE_ORDERITEM_VARIANT_UNCHANGED'));
        }

        if (InventoryHelper::isMarkedOutOfStock($target)
            || (InventoryHelper::isManagingStock($target)
                && !InventoryHelper::isBackorderAllowed($target)
                && InventoryHelper::getAvailableQuantity((int) $target->j2commerce_variant_id) < max(1, (int) $line->orderitem_quantity))
        ) {
            throw new UserFacingException(Text::_('COM_J2COMMERCE_NOT_ENOUGH_STOCK'));
        }

        return [$line, $this->loadProductVariant((int) $line->product_id, (int) $line->variant_id), $target];
    }

    /** A sellable (non-master) variant of the given product, or null. */
    private function loadProductVariant(int $productId, int $variantId): ?object
    {
        if ($productId < 1 || $variantId < 1) {
            return null;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName([
                'j2commerce_variant_id',
                'product_id',
                'sku',
                'price',
                'weight',
                'manage_stock',
                'allow_backorder',
                'availability',
            ]))
            ->from($db->quoteName('#__j2commerce_variants'))
            ->where($db->quoteName('j2commerce_variant_id') . ' = :variantId')
            ->where($db->quoteName('product_id') . ' = :productId')
            ->where('COALESCE(' . $db->quoteName('is_master') . ', 0) = 0')
            ->bind(':variantId', $variantId, ParameterType::INTEGER)
            ->bind(':productId', $productId, ParameterType::INTEGER);
        $db->setQuery($query);

        return $db->loadObject() ?: null;
    }

    /** The product optionvalues a variant is made of, in option order. */
    private function loadVariantOptionValues(int $variantId): array
    {
        if ($variantId < 1) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('product_optionvalue_ids'))
            ->from($db->quoteName('#__j2commerce_product_variant_optionvalues'))
            ->where($db->quoteName('variant_id') . ' = :variantId')
            ->bind(':variantId', $variantId, ParameterType::INTEGER);
        $db->setQuery($query);
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) $db->loadResult()))));

        if ($ids === []) {
            return [];
        }

        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('pov.j2commerce_product_optionvalue_id'),
                $db->quoteName('pov.productoption_id'),
                $db->quoteName('o.option_name'),
                $db->quoteName('o.type'),
                $db->quoteName('ov.optionvalue_name'),
            ])
            ->from($db->quoteName('#__j2commerce_product_optionvalues', 'pov'))
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_product_options', 'po')
                . ' ON ' . $db->quoteName('po.j2commerce_productoption_id') . ' = ' . $db->quoteName('pov.productoption_id')
            )
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_options', 'o')
                . ' ON ' . $db->quoteName('o.j2commerce_option_id') . ' = ' . $db->quoteName('po.option_id')
            )
            ->join(
                'LEFT',
                $db->quoteName('#__j2commerce_optionvalues', 'ov')
                . ' ON ' . $db->quoteName('ov.j2commerce_optionvalue_id') . ' = ' . $db->quoteName('pov.optionvalue_id')
            )
            ->whereIn($db->quoteName('pov.j2commerce_product_optionvalue_id'), $ids, ParameterType::INTEGER)
            ->order([$db->quoteName('po.ordering') . ' ASC', $db->quoteName('po.j2commerce_productoption_id') . ' ASC']);
        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    private function describeVariant(int $variantId): string
    {
        return implode(', ', array_filter(array_map(
            static fn (object $value): string => J2htmlHelper::translateKey((string) ($value->optionvalue_name ?? '')),
            $this->loadVariantOptionValues($variantId)
        )));
    }

    private static function variantLabel(string $sku, string $options): string
    {
        return match (true) {
            $sku !== '' && $options !== '' => $sku . ' (' . $options . ')',
            $sku !== ''                    => $sku,
            default                        => $options,
        };
    }

    /** Rewrite a line's #__j2commerce_orderitemattributes rows to mirror its orderitem_attributes. */
    private function replaceAttributeRows(int $orderitemId, array $attributes): void
    {
        $db = $this->getDatabase();

        $db->setQuery(
            $db->getQuery(true)
                ->delete($db->quoteName('#__j2commerce_orderitemattributes'))
                ->where($db->quoteName('orderitem_id') . ' = :itemId')
                ->bind(':itemId', $orderitemId, ParameterType::INTEGER)
        )->execute();

        $str = static fn ($value): string => \is_scalar($value) ? (string) $value : '';

        foreach ($attributes as $attr) {
            $row = (object) [
                'orderitem_id'                   => $orderitemId,
                'productattributeoption_id'      => (int) ($attr->productattributeoption_id ?? 0),
                'productattributeoptionvalue_id' => (int) ($attr->productattributeoptionvalue_id ?? 0),
                'orderitemattribute_name'        => mb_substr($str($attr->orderitemattribute_name ?? ''), 0, 255),
                'orderitemattribute_value'       => mb_substr($str($attr->orderitemattribute_value ?? ''), 0, 255),
                'orderitemattribute_prefix'      => substr($str($attr->orderitemattribute_prefix ?? ''), 0, 1),
                'orderitemattribute_price'       => number_format((float) ($attr->orderitemattribute_price ?? 0), 5, '.', ''),
                'orderitemattribute_code'        => mb_substr($str($attr->orderitemattribute_code ?? ''), 0, 255),
                'orderitemattribute_type'        => mb_substr($str($attr->orderitemattribute_type ?? '') ?: 'select', 0, 255),
            ];
            $db->insertObject('#__j2commerce_orderitemattributes', $row, 'j2commerce_orderitemattribute_id');
        }
    }

    /** Label/value pairs for the order editor's line, grouped and resolved the way the order views render them. Values are decoded plain text: insert with textContent or escape on output. */
    private static function attributePairs(array $attributes): array
    {
        $pairs = [];

        foreach (OrderItemAttributeHelper::groupAndDeduplicate($attributes) as $group) {
            foreach ($group['items'] as $item) {
                $qty     = (int) ($item['qty'] ?? 1);
                $pairs[] = [
                    'label' => ($qty > 1 ? '(' . $qty . ') ' : '') . J2htmlHelper::translateKey((string) $item['name']),
                    'value' => html_entity_decode(J2htmlHelper::translateKey((string) $item['value']), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                ];
            }
        }

        return $pairs;
    }

    /** Editable non-variant options of a product keyed by productoption id, each with ->values keyed by product optionvalue id. */
    private function loadEditableProductOptions(int $productId): array
    {
        if ($productId < 1) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true);
        $query->select([
            $db->quoteName('po.j2commerce_productoption_id', 'id'),
            $db->quoteName('po.parent_id'),
            $db->quoteName('po.required'),
            $db->quoteName('o.option_name'),
            $db->quoteName('o.type'),
        ])
            ->from($db->quoteName('#__j2commerce_product_options', 'po'))
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_options', 'o')
                . ' ON ' . $db->quoteName('o.j2commerce_option_id') . ' = ' . $db->quoteName('po.option_id')
            )
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_products', 'pp')
                . ' ON ' . $db->quoteName('pp.j2commerce_product_id') . ' = ' . $db->quoteName('po.product_id')
            )
            ->where($db->quoteName('po.product_id') . ' = :productId')
            ->where('NOT ' . $this->variantOptionCondition($query))
            ->whereIn($db->quoteName('o.type'), self::EDITABLE_OPTION_TYPES, ParameterType::STRING)
            ->order([$db->quoteName('po.ordering') . ' ASC', $db->quoteName('po.j2commerce_productoption_id') . ' ASC'])
            ->bind(':productId', $productId, ParameterType::INTEGER);
        $db->setQuery($query);

        $options = [];

        foreach ($db->loadObjectList() ?: [] as $option) {
            $option->values                 = [];
            $options[(int) $option->id]     = $option;
        }

        if ($options === []) {
            return [];
        }

        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('pov.j2commerce_product_optionvalue_id', 'id'),
                $db->quoteName('pov.productoption_id'),
                $db->quoteName('pov.product_optionvalue_price'),
                $db->quoteName('pov.product_optionvalue_prefix'),
                $db->quoteName('pov.product_optionvalue_weight'),
                $db->quoteName('pov.product_optionvalue_weight_prefix'),
                $db->quoteName('ov.optionvalue_name'),
            ])
            ->from($db->quoteName('#__j2commerce_product_optionvalues', 'pov'))
            ->join(
                'LEFT',
                $db->quoteName('#__j2commerce_optionvalues', 'ov')
                . ' ON ' . $db->quoteName('ov.j2commerce_optionvalue_id') . ' = ' . $db->quoteName('pov.optionvalue_id')
            )
            ->whereIn($db->quoteName('pov.productoption_id'), array_keys($options), ParameterType::INTEGER)
            ->order([$db->quoteName('pov.ordering') . ' ASC', $db->quoteName('pov.j2commerce_product_optionvalue_id') . ' ASC']);
        $db->setQuery($query);

        foreach ($db->loadObjectList() ?: [] as $value) {
            $options[(int) $value->productoption_id]->values[(int) $value->id] = $value;
        }

        return $options;
    }

    private function loadVariantOptionNames(int $productId): array
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true);
        $query->select($db->quoteName('o.option_name'))
            ->from($db->quoteName('#__j2commerce_product_options', 'po'))
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_options', 'o')
                . ' ON ' . $db->quoteName('o.j2commerce_option_id') . ' = ' . $db->quoteName('po.option_id')
            )
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_products', 'pp')
                . ' ON ' . $db->quoteName('pp.j2commerce_product_id') . ' = ' . $db->quoteName('po.product_id')
            )
            ->where($db->quoteName('po.product_id') . ' = :productId')
            ->where($this->variantOptionCondition($query))
            ->bind(':productId', $productId, ParameterType::INTEGER);
        $db->setQuery($query);

        return $db->loadColumn() ?: [];
    }

    /**
     * SQL condition, true when product option `po` (with its product joined as `pp`) defines
     * variants: flagged is_variant, or on a variable product type referenced by one of the
     * product's variants. Options stored before the flag was written carry is_variant = 0, so
     * the flag alone would treat a variable product's Size or Color as a free-standing option.
     */
    private function variantOptionCondition(QueryInterface $query): string
    {
        $db    = $this->getDatabase();
        $types = implode(',', $query->bindArray(ProductHelper::getVariableProductTypes(), ParameterType::STRING));

        $referenced = $db->getQuery(true)
            ->select('1')
            ->from($db->quoteName('#__j2commerce_variants', 'vv'))
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_product_variant_optionvalues', 'vpo')
                . ' ON ' . $db->quoteName('vpo.variant_id') . ' = ' . $db->quoteName('vv.j2commerce_variant_id')
            )
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_product_optionvalues', 'vpov')
                . ' ON ' . $db->quoteName('vpov.productoption_id') . ' = ' . $db->quoteName('po.j2commerce_productoption_id')
                . ' AND FIND_IN_SET(' . $db->quoteName('vpov.j2commerce_product_optionvalue_id') . ', ' . $db->quoteName('vpo.product_optionvalue_ids') . ') > 0'
            )
            ->where($db->quoteName('vv.product_id') . ' = ' . $db->quoteName('po.product_id'));

        return '(' . $db->quoteName('po.is_variant') . ' = 1 OR ('
            . $db->quoteName('pp.product_type') . ' IN (' . $types . ') AND EXISTS (' . $referenced . ')))';
    }

    /** The line's recorded attributes: the column (what the order views read), else the attribute rows. */
    private function readLineAttributes(object $line): array
    {
        $attributes = OrderItemAttributeHelper::parseRawAttributes((string) ($line->orderitem_attributes ?? ''), (int) $line->product_id);

        if ($attributes === []) {
            $db    = $this->getDatabase();
            $rowId = (int) $line->j2commerce_orderitem_id;
            $query = $db->getQuery(true)
                ->select($db->quoteName([
                    'productattributeoption_id',
                    'productattributeoptionvalue_id',
                    'orderitemattribute_name',
                    'orderitemattribute_value',
                    'orderitemattribute_prefix',
                    'orderitemattribute_price',
                    'orderitemattribute_code',
                    'orderitemattribute_type',
                ]))
                ->from($db->quoteName('#__j2commerce_orderitemattributes'))
                ->where($db->quoteName('orderitem_id') . ' = :itemId')
                ->order($db->quoteName('j2commerce_orderitemattribute_id') . ' ASC')
                ->bind(':itemId', $rowId, ParameterType::INTEGER);
            $db->setQuery($query);
            $attributes = $db->loadObjectList() ?: [];
        }

        return array_values(array_map(static fn ($attr): object => (object) $attr, array_filter($attributes, static fn ($attr): bool => \is_object($attr) || \is_array($attr))));
    }

    /**
     * Split recorded attributes into those belonging to an editable option (keyed by option id, each
     * resolved to a product optionvalue id with its prefix and price filled in) and those left as they are.
     * Checkout records carry names only, so ids are tried first and names second.
     *
     * @return  array{matched: array<int, object[]>, preserved: object[]}
     */
    private function matchLineAttributes(array $attributes, array $options): array
    {
        $byName = [];

        foreach ($options as $id => $option) {
            $byName[self::normalizeOptionName((string) $option->option_name)]                             ??= $id;
            $byName[self::normalizeOptionName(J2htmlHelper::translateKey((string) $option->option_name))] ??= $id;
        }

        $matched   = [];
        $preserved = [];

        foreach ($attributes as $attr) {
            $optionId = (int) ($attr->productattributeoption_id ?? 0);

            if (!isset($options[$optionId])) {
                $optionId = $byName[self::normalizeOptionName(\is_scalar($attr->orderitemattribute_name ?? null) ? (string) $attr->orderitemattribute_name : '')] ?? 0;
            }

            $option = $options[$optionId] ?? null;
            $type   = (string) ($attr->orderitemattribute_type ?? '');

            if ($option === null || ($type !== '' && $type !== $option->type) || !\is_scalar($attr->orderitemattribute_value ?? '')) {
                $preserved[] = $attr;
                continue;
            }

            if (!\in_array($option->type, self::PRICED_OPTION_TYPES, true)) {
                $matched[$optionId][] = $attr;
                continue;
            }

            $resolved = $this->resolveAttributeValues($option, $attr);

            if ($resolved === []) {
                $preserved[] = $attr;
                continue;
            }

            foreach ($resolved as $valueId => $value) {
                $copy = clone $attr;

                $copy->productattributeoption_id      = $optionId;
                $copy->productattributeoptionvalue_id = $valueId;
                $copy->orderitemattribute_value       = (string) ($value->optionvalue_name ?? '');

                // A single record naming several values carries no per-value price, so the product's applies.
                if (\count($resolved) > 1 || !is_numeric($attr->orderitemattribute_price ?? null)) {
                    $copy->orderitemattribute_price = (float) $value->product_optionvalue_price;
                }

                if (!\in_array($attr->orderitemattribute_prefix ?? null, ['+', '-'], true) || \count($resolved) > 1) {
                    $copy->orderitemattribute_prefix = substr((string) $value->product_optionvalue_prefix, 0, 1);
                }

                $copy->orderitemattribute_price = (float) $copy->orderitemattribute_price;
                $matched[$optionId][]           = $copy;
            }
        }

        return ['matched' => $matched, 'preserved' => $preserved];
    }

    /** Product optionvalues an attribute record names: by id, then by value name, then by a "A, B" joined list. */
    private function resolveAttributeValues(object $option, object $attr): array
    {
        $valueId = (int) ($attr->productattributeoptionvalue_id ?? 0);

        if (isset($option->values[$valueId])) {
            return [$valueId => $option->values[$valueId]];
        }

        $find = static function (string $name) use ($option): ?int {
            $name = self::normalizeOptionName($name);

            foreach ($option->values as $id => $value) {
                $raw = (string) ($value->optionvalue_name ?? '');

                if ($name === self::normalizeOptionName($raw) || $name === self::normalizeOptionName(J2htmlHelper::translateKey($raw))) {
                    return $id;
                }
            }

            return null;
        };

        $recorded = (string) ($attr->orderitemattribute_value ?? '');
        $whole    = $find($recorded);

        if ($whole !== null) {
            return [$whole => $option->values[$whole]];
        }

        $found = [];

        foreach (explode(',', $recorded) as $part) {
            $id = $find($part);

            if ($id === null) {
                return [];
            }

            $found[$id] = $option->values[$id];
        }

        return \count($found) > 1 ? $found : [];
    }

    private static function normalizeOptionName(string $name): string
    {
        return mb_strtolower(trim(html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    private static function isValidOptionText(string $type, string $text): bool
    {
        if (mb_strlen($text) > 255) {
            return false;
        }

        return match ($type) {
            'number' => is_numeric($text),
            'email'  => filter_var($text, FILTER_VALIDATE_EMAIL) !== false,
            'url'    => filter_var($text, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $text) === 1,
            default  => true,
        };
    }

    /** "Value (+10.00)" for the order history note; a text value or a free value stays bare. */
    private static function describeAttribute(object $attr): string
    {
        $value  = html_entity_decode(\is_scalar($attr->orderitemattribute_value ?? null) ? (string) $attr->orderitemattribute_value : '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $price  = (float) ($attr->orderitemattribute_price ?? 0);
        $prefix = (string) ($attr->orderitemattribute_prefix ?? '');

        if (\in_array($attr->orderitemattribute_type ?? '', self::PRICED_OPTION_TYPES, true)) {
            $value = J2htmlHelper::translateKey($value);
        }

        return $price > 0.0 && ($prefix === '+' || $prefix === '-')
            ? $value . ' (' . $prefix . number_format($price, 2, '.', '') . ')'
            : $value;
    }

    /** Same prefix rule as ProductHelper::getOptionPrice(): '+' adds, '-' subtracts, anything else is ignored. */
    private static function signedAmount(string $prefix, float $amount): float
    {
        return match ($prefix) {
            '+'     => $amount,
            '-'     => -$amount,
            default => 0.0,
        };
    }

    private static function optionValueWeight(?object $value): float
    {
        return $value === null
            ? 0.0
            : self::signedAmount((string) $value->product_optionvalue_weight_prefix, (float) $value->product_optionvalue_weight);
    }

    /** Remove order items by primary key, returning the removed item names. */
    public function removeOrderItems(string $orderId, array $itemIds, bool $commitStock = false): array
    {
        $itemIds = array_values(array_filter(array_map('intval', $itemIds), static fn (int $id) => $id > 0));

        if (empty($itemIds)) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('oi.j2commerce_orderitem_id'),
                $db->quoteName('oi.orderitem_name'),
                $db->quoteName('oi.orderitem_quantity'),
                $db->quoteName('oi.variant_id'),
                $db->quoteName('v.manage_stock'),
                $db->quoteName('v.allow_backorder'),
            ])
            ->from($db->quoteName('#__j2commerce_orderitems', 'oi'))
            ->join(
                'LEFT',
                $db->quoteName('#__j2commerce_variants', 'v')
                . ' ON ' . $db->quoteName('v.j2commerce_variant_id') . ' = ' . $db->quoteName('oi.variant_id')
            )
            ->where($db->quoteName('oi.order_id') . ' = :orderId')
            ->whereIn($db->quoteName('oi.j2commerce_orderitem_id'), $itemIds, ParameterType::INTEGER)
            ->bind(':orderId', $orderId);
        $db->setQuery($query);
        $rows = $db->loadObjectList() ?: [];

        if (empty($rows)) {
            return [];
        }

        // Restore stock for managed variants only when the order already commits stock
        // (drafts never deducted, so nothing to restore).
        if ($commitStock) {
            foreach ($rows as $row) {
                if ((int) ($row->variant_id ?? 0) > 0) {
                    $this->commitStockAdjust($orderId, $row, (int) $row->orderitem_quantity, (string) $row->orderitem_name);
                }
            }
        }

        $foundIds = array_map(static fn (object $row) => (int) $row->j2commerce_orderitem_id, $rows);

        $db->setQuery(
            $db->getQuery(true)
                ->delete($db->quoteName('#__j2commerce_orderitemattributes'))
                ->whereIn($db->quoteName('orderitem_id'), $foundIds, ParameterType::INTEGER)
        );
        $db->execute();

        $db->setQuery(
            $db->getQuery(true)
                ->delete($db->quoteName('#__j2commerce_orderitems'))
                ->whereIn($db->quoteName('j2commerce_orderitem_id'), $foundIds, ParameterType::INTEGER)
        );
        $db->execute();

        return array_map(static fn (object $row) => (string) $row->orderitem_name, $rows);
    }

    private const ADDRESS_FIELDS = [
        'first_name', 'last_name', 'middle_name', 'company', 'address_1', 'address_2',
        'city', 'zip', 'zone_id', 'country_id', 'phone_1', 'phone_2', 'fax', 'tax_number',
    ];

    /** Resolve country/zone display names for an address payload. */
    private function resolveGeoNames(int $countryId, int $zoneId): array
    {
        $db          = $this->getDatabase();
        $countryName = '';
        $zoneName    = '';

        if ($countryId > 0) {
            $query = $db->getQuery(true)
                ->select($db->quoteName('country_name'))
                ->from($db->quoteName('#__j2commerce_countries'))
                ->where($db->quoteName('j2commerce_country_id') . ' = :countryId')
                ->bind(':countryId', $countryId, ParameterType::INTEGER);
            $db->setQuery($query);
            $countryName = (string) $db->loadResult();
        }

        if ($zoneId > 0) {
            $query = $db->getQuery(true)
                ->select($db->quoteName('zone_name'))
                ->from($db->quoteName('#__j2commerce_zones'))
                ->where($db->quoteName('j2commerce_zone_id') . ' = :zoneId')
                ->bind(':zoneId', $zoneId, ParameterType::INTEGER);
            $db->setQuery($query);
            $zoneName = (string) $db->loadResult();
        }

        return [$countryName, $zoneName];
    }

    /** Update (or create) the billing/shipping block of the orderinfos row. */
    public function saveOrderAddress(string $orderId, string $type, array $data): bool
    {
        if (!\in_array($type, ['billing', 'shipping'], true)) {
            return false;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['j2commerce_orderinfo_id', 'all_' . $type]))
            ->from($db->quoteName('#__j2commerce_orderinfos'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);
        $db->setQuery($query);
        $existing = $db->loadObject();
        $infoId   = (int) ($existing->j2commerce_orderinfo_id ?? 0);

        $countryId                = (int) ($data['country_id'] ?? 0);
        $zoneId                   = (int) ($data['zone_id'] ?? 0);
        [$countryName, $zoneName] = $this->resolveGeoNames($countryId, $zoneId);

        $row = new \stdClass();

        foreach (self::ADDRESS_FIELDS as $field) {
            if (!\array_key_exists($field, $data)) {
                continue;
            }

            $column         = $type . '_' . $field;
            $row->{$column} = \in_array($field, ['zone_id', 'country_id'], true)
                ? (int) $data[$field]
                : (string) $data[$field];
        }

        $row->{$type . '_country_name'} = $countryName;
        $row->{$type . '_zone_name'}    = $zoneName;

        // Custom field values live in the snapshot, not in columns. Merge rather than
        // replace: the snapshot also carries the address keys the order was built from,
        // and a field the admin cannot see here must not be dropped by an edit here.
        $namekeys = CustomFieldHelper::getOrderFieldNamekeys($type);

        if ($namekeys !== []) {
            $snapshot = CustomFieldHelper::decodeOrderSnapshot($existing->{'all_' . $type} ?? null);

            foreach ($namekeys as $namekey) {
                if (\array_key_exists($namekey, $data)) {
                    $snapshot[$namekey] = (string) $data[$namekey];
                }
            }

            $row->{'all_' . $type} = json_encode($snapshot);
        }

        if ($infoId > 0) {
            $row->j2commerce_orderinfo_id = $infoId;

            return (bool) $db->updateObject('#__j2commerce_orderinfos', $row, 'j2commerce_orderinfo_id');
        }

        $row->order_id      = $orderId;
        $row->all_billing  ??= '{}';
        $row->all_shipping ??= '{}';
        $row->all_payment  ??= '{}';

        // shipping_zip is NOT NULL without a DB default — seed it when only billing is saved.
        $row->shipping_zip ??= '';

        return (bool) $db->insertObject('#__j2commerce_orderinfos', $row, 'j2commerce_orderinfo_id');
    }

    /** Copy the billing address onto the shipping address (the "same as billing" option). */
    public function copyBillingToShipping(string $orderId): bool
    {
        if (empty($orderId)) {
            return false;
        }

        $fields = [
            'company', 'last_name', 'first_name', 'middle_name',
            'phone_1', 'phone_2', 'fax', 'address_1', 'address_2',
            'city', 'zip', 'zone_name', 'country_name', 'zone_id',
            'country_id', 'tax_number',
        ];

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)->update($db->quoteName('#__j2commerce_orderinfos'));

        foreach ($fields as $field) {
            $query->set($db->quoteName('shipping_' . $field) . ' = ' . $db->quoteName('billing_' . $field));
        }

        $query->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);

        $db->setQuery($query);
        $db->execute();

        return true;
    }

    /** Saved addresses of the order's customer, with resolved geo names. */
    public function getSavedAddresses(int $userId): array
    {
        if ($userId < 1) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName([
                'j2commerce_address_id', 'first_name', 'last_name', 'company', 'address_1', 'address_2',
                'city', 'zip', 'zone_id', 'country_id', 'phone_1', 'phone_2', 'fax', 'tax_number', 'type',
            ]))
            ->from($db->quoteName('#__j2commerce_addresses'))
            ->where($db->quoteName('user_id') . ' = :userId')
            ->bind(':userId', $userId, ParameterType::INTEGER)
            ->order($db->quoteName('j2commerce_address_id') . ' DESC');
        $db->setQuery($query);
        $addresses = $db->loadObjectList() ?: [];

        foreach ($addresses as $address) {
            [$address->country_name, $address->zone_name] = $this->resolveGeoNames(
                (int) $address->country_id,
                (int) $address->zone_id
            );
        }

        return $addresses;
    }

    /** Copy one of the customer's saved addresses onto the order. */
    public function applySavedAddress(string $orderId, string $type, int $addressId, int $userId): bool
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_addresses'))
            ->where($db->quoteName('j2commerce_address_id') . ' = :addressId')
            ->where($db->quoteName('user_id') . ' = :userId')
            ->bind(':addressId', $addressId, ParameterType::INTEGER)
            ->bind(':userId', $userId, ParameterType::INTEGER);
        $db->setQuery($query);
        $address = $db->loadObject();

        if (!$address) {
            return false;
        }

        $data = [];

        foreach (self::ADDRESS_FIELDS as $field) {
            $data[$field] = $address->{$field} ?? '';
        }

        // Each custom field is its own column on the addresses table, so a saved row
        // answers them the same way it answers the fixed ones.
        foreach (CustomFieldHelper::getOrderFieldNamekeys($type) as $namekey) {
            if (property_exists($address, $namekey)) {
                $data[$namekey] = $address->{$namekey};
            }
        }

        return $this->saveOrderAddress($orderId, $type, $data);
    }

    public function getCountries(): array
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['j2commerce_country_id', 'country_name']))
            ->from($db->quoteName('#__j2commerce_countries'))
            ->where($db->quoteName('enabled') . ' = 1')
            ->order($db->quoteName('country_name') . ' ASC');
        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    public function getZones(int $countryId): array
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['j2commerce_zone_id', 'zone_name']))
            ->from($db->quoteName('#__j2commerce_zones'))
            ->where($db->quoteName('country_id') . ' = :countryId')
            ->where($db->quoteName('enabled') . ' = 1')
            ->bind(':countryId', $countryId, ParameterType::INTEGER)
            ->order($db->quoteName('zone_name') . ' ASC');
        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    /** Add a manual (non-taxable) fee row; plugin-supplied fees carry their own tax. */
    public function addOrderFee(string $orderId, string $name, float $amount, bool $taxable = false): bool
    {
        if ($name === '' || $amount <= 0) {
            return false;
        }

        $row = (object) [
            'order_id'     => $orderId,
            'name'         => $name,
            'amount'       => number_format($amount, 5, '.', ''),
            'tax_class_id' => 0,
            'taxable'      => $taxable ? 1 : 0,
            'tax'          => '0.00000',
            'tax_data'     => '{}',
            'fee_type'     => 'admin',
        ];

        return (bool) $this->getDatabase()->insertObject('#__j2commerce_orderfees', $row, 'j2commerce_orderfee_id');
    }

    public function removeOrderFee(string $orderId, int $feeId): bool
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->delete($db->quoteName('#__j2commerce_orderfees'))
            ->where($db->quoteName('j2commerce_orderfee_id') . ' = :feeId')
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':feeId', $feeId, ParameterType::INTEGER)
            ->bind(':orderId', $orderId);
        $db->setQuery($query);
        $db->execute();

        return $db->getAffectedRows() > 0;
    }

    /**
     * Apply a coupon to the order, replacing any previously applied coupon.
     * Returns [success(bool), message(string)].
     */
    public function applyCouponToOrder(object $order, string $code): array
    {
        $couponModel = Factory::getApplication()
            ->bootComponent('com_j2commerce')
            ->getMVCFactory()
            ->createModel('Coupon', 'Administrator', ['ignore_request' => true]);

        $coupon = $couponModel->getCouponByCode($code);

        if (!$coupon) {
            return [false, Text::_('COM_J2COMMERCE_COUPON_NOT_VALID')];
        }

        $couponModel->setCoupon($code);
        $couponModel->init();

        $subtotal = (float) $order->order_subtotal;
        $lines    = $this->couponLines($this->getOrderItems((string) $order->order_id));

        $context                   = new \stdClass();
        $context->order_id         = $order->order_id;
        $context->subtotal         = $subtotal;
        $context->order_subtotal   = $subtotal;
        $context->subtotal_ex_tax  = (float) ($order->order_subtotal_ex_tax ?? $subtotal);
        $context->product_ids      = array_map(static fn (object $line): int => $line->product_id, array_values($lines));

        if (!$couponModel->isAdminValid($context)) {
            return [false, $couponModel->getError() ?: Text::_('COM_J2COMMERCE_COUPON_NOT_VALID')];
        }

        $valueType = (string) ($coupon->value_type ?? '');
        $value     = (float) ($coupon->value ?? 0);

        [$discount, $shares] = $couponModel->calculateDiscount($coupon, $lines, $subtotal);
        $discount            = round($discount, 2);

        if ($discount <= 0) {
            return [false, Text::_('COM_J2COMMERCE_COUPON_NOT_APPLICABLE')];
        }

        $productShares = [];

        foreach ($shares as $key => $share) {
            $productShares[$lines[$key]->product_id] = ($productShares[$lines[$key]->product_id] ?? 0.0) + $share;
        }

        $this->removeDiscountsByType($order->order_id, 'coupon');
        $this->insertOrderDiscount($order, [
            'discount_type'       => 'coupon',
            'discount_entity_id'  => (int) $coupon->j2commerce_coupon_id,
            'discount_title'      => (string) ($coupon->coupon_name ?: $coupon->coupon_code),
            'discount_code'       => (string) $coupon->coupon_code,
            'discount_value'      => (string) $value,
            'discount_value_type' => $valueType,
            'discount_amount'     => $discount,
            'discount_params'     => $productShares ? json_encode(['product_shares' => $productShares]) : '{}',
        ]);
        $this->syncOrderDiscountTotal($order->order_id);

        return [true, Text::_('COM_J2COMMERCE_COUPON_APPLIED_SUCCESSFULLY')];
    }

    /**
     * Each order line's share of the order's product coupons, keyed by orderitem id. Read from the
     * per-product split each coupon row recorded when it was applied, scaled to the amount the row
     * took off and divided among that product's lines by value; a product no longer on the order
     * keeps no share, so its money is spread with the rest.
     *
     * @return  array<int, float>
     */
    private function productCouponLineShares(string $orderId, array $orderItems): array
    {
        $db    = $this->getDatabase();
        $type  = 'coupon';
        $query = $db->getQuery(true)
            ->select($db->quoteName(['discount_amount', 'discount_params']))
            ->from($db->quoteName('#__j2commerce_orderdiscounts'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->where($db->quoteName('discount_type') . ' = :type')
            ->bind(':orderId', $orderId)
            ->bind(':type', $type);

        $productShares = [];

        foreach ($db->setQuery($query)->loadObjectList() as $row) {
            $params = json_decode((string) $row->discount_params, true);
            $split  = \is_array($params) && \is_array($params['product_shares'] ?? null) ? $params['product_shares'] : [];
            $sum    = array_sum(array_map('floatval', $split));

            foreach ($sum > 0 ? $split : [] as $productId => $amount) {
                $productShares[(int) $productId] = ($productShares[(int) $productId] ?? 0.0) + (float) $amount * (float) $row->discount_amount / $sum;
            }
        }

        if (!$productShares) {
            return [];
        }

        $productValue = [];

        foreach ($orderItems as $item) {
            $productValue[(int) $item->product_id] = ($productValue[(int) $item->product_id] ?? 0.0) + max(0.0, (float) $item->orderitem_finalprice);
        }

        $lineShares = [];

        foreach ($orderItems as $item) {
            $productId = (int) $item->product_id;
            $amount    = max(0.0, (float) $item->orderitem_finalprice);

            if (isset($productShares[$productId]) && ($productValue[$productId] ?? 0) > 0) {
                $lineShares[(int) $item->j2commerce_orderitem_id] = min($amount, $productShares[$productId] * $amount / $productValue[$productId]);
            }
        }

        return $lineShares;
    }

    /**
     * Order items in the shape CouponModel::calculateDiscount() reads, keyed by orderitem id.
     *
     * @return  array<int, object>
     */
    private function couponLines(array $orderItems): array
    {
        $lines = [];

        foreach ($orderItems as $item) {
            $qty = (float) $item->orderitem_quantity;

            if ($qty <= 0) {
                continue;
            }

            $lines[(int) $item->j2commerce_orderitem_id] = (object) [
                'product_id' => (int) $item->product_id,
                'quantity'   => $qty,
                'unit_price' => (float) $item->orderitem_finalprice / $qty,
            ];
        }

        return $lines;
    }

    /**
     * Apply a gift voucher to the order, replacing any previously applied voucher.
     * Returns [success(bool), message(string)].
     */
    public function applyVoucherToOrder(object $order, string $code): array
    {
        $voucherModel = Factory::getApplication()
            ->bootComponent('com_j2commerce')
            ->getMVCFactory()
            ->createModel('Voucher', 'Administrator', ['ignore_request' => true]);

        $voucher = $voucherModel->getVoucherByCode($code);

        if (!$voucher) {
            return [false, Text::_('COM_J2COMMERCE_VOUCHER_DOES_NOT_EXIST')];
        }

        if (RedemptionHelper::releases((int) (RedemptionHelper::loadOrder((string) $order->order_id)->order_state_id ?? 0))) {
            return [false, Text::_('COM_J2COMMERCE_ERR_VOUCHER_ORDER_RELEASED')];
        }

        // Assign directly instead of setVoucher() — admin edits must not touch the session cart.
        $voucherModel->voucher = $voucher;

        if (!$voucherModel->isAdminValid($order)) {
            return [false, $voucherModel->getError() ?: Text::_('COM_J2COMMERCE_VOUCHER_NOT_APPLICABLE')];
        }

        $balance  = $voucherModel->getRemainingBalance((int) $voucher->j2commerce_voucher_id, (string) $order->order_id);
        $subtotal = (float) $order->order_subtotal;
        $discount = round(max(0.0, min($balance, $subtotal)), 2);

        if ($discount <= 0) {
            return [false, Text::_('COM_J2COMMERCE_VOUCHER_USAGE_LIMIT_HAS_REACHED')];
        }

        $this->removeDiscountsByType($order->order_id, 'voucher');
        $this->insertOrderDiscount($order, [
            'discount_type'       => 'voucher',
            'discount_entity_id'  => (int) $voucher->j2commerce_voucher_id,
            'discount_title'      => Text::_('COM_J2COMMERCE_VOUCHER'),
            'discount_code'       => (string) $voucher->voucher_code,
            'discount_value'      => (string) $voucher->voucher_value,
            'discount_value_type' => 'voucher',
            'discount_amount'     => $discount,
        ]);
        $this->syncOrderDiscountTotal($order->order_id);

        return [true, Text::_('COM_J2COMMERCE_VOUCHER_APPLIED_SUCCESSFULLY')];
    }

    /** Delete one applied discount row and resync the order discount total. */
    public function removeOrderDiscount(string $orderId, int $discountId): bool
    {
        $db = $this->getDatabase();

        // A cancelled or failed order's voucher value has been credited back; removing the row
        // would return it a second time.
        $row = $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName(['od.discount_type', 'o.order_state_id']))
                ->from($db->quoteName('#__j2commerce_orderdiscounts', 'od'))
                ->join('LEFT', $db->quoteName('#__j2commerce_orders', 'o'), $db->quoteName('o.order_id') . ' = ' . $db->quoteName('od.order_id'))
                ->where($db->quoteName('od.j2commerce_orderdiscount_id') . ' = :discountId')
                ->where($db->quoteName('od.order_id') . ' = :orderId')
                ->bind(':discountId', $discountId, ParameterType::INTEGER)
                ->bind(':orderId', $orderId)
        )->loadObject();

        if ($row && $row->discount_type === 'voucher' && RedemptionHelper::releases((int) $row->order_state_id)) {
            $this->setError(Text::_('COM_J2COMMERCE_ERR_VOUCHER_ORDER_RELEASED'));

            return false;
        }

        $query = $db->getQuery(true)
            ->delete($db->quoteName('#__j2commerce_orderdiscounts'))
            ->where($db->quoteName('j2commerce_orderdiscount_id') . ' = :discountId')
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':discountId', $discountId, ParameterType::INTEGER)
            ->bind(':orderId', $orderId);
        $db->setQuery($query);
        $db->execute();

        $removed = $db->getAffectedRows() > 0;

        if ($removed) {
            $this->syncOrderDiscountTotal($orderId);
        }

        return $removed;
    }

    private function removeDiscountsByType(string $orderId, string $type): void
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->delete($db->quoteName('#__j2commerce_orderdiscounts'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->where($db->quoteName('discount_type') . ' = :type')
            ->bind(':orderId', $orderId)
            ->bind(':type', $type);
        $db->setQuery($query);
        $db->execute();
    }

    private function insertOrderDiscount(object $order, array $data): void
    {
        $row = (object) [
            'order_id'                => $order->order_id,
            'discount_type'           => $data['discount_type'],
            'discount_entity_id'      => (int) $data['discount_entity_id'],
            'discount_title'          => $data['discount_title'],
            'discount_code'           => $data['discount_code'],
            'discount_value'          => $data['discount_value'],
            'discount_value_type'     => $data['discount_value_type'],
            'discount_customer_email' => (string) ($order->user_email ?? ''),
            'user_id'                 => (int) ($order->user_id ?? 0),
            'discount_amount'         => number_format((float) $data['discount_amount'], 5, '.', ''),
            'discount_tax'            => '0.00000',
            'discount_params'         => $data['discount_params'] ?? '{}',
        ];

        $this->getDatabase()->insertObject('#__j2commerce_orderdiscounts', $row, 'j2commerce_orderdiscount_id');
    }

    /**
     * Resync orders.order_discount with the sum of the orderdiscounts rows.
     *
     * Public because checkout calls it too: CartOrder::saveOrder() writes one row per
     * discount code but only ever knew the coupon/voucher half of the column, so a
     * plugin cart-discount left it at 0 and every later recalculateOrderTotals() rebuilt
     * the total without it. The rows are the record; this column mirrors them.
     */
    public function syncOrderDiscountTotal(string $orderId): void
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('COALESCE(SUM(' . $db->quoteName('discount_amount') . '), 0)')
            ->from($db->quoteName('#__j2commerce_orderdiscounts'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);
        $db->setQuery($query);
        $total = number_format((float) $db->loadResult(), 5, '.', '');

        // order_discount_tax is deliberately left alone. It has no core reader, but two shipped
        // extensions fold it into a discount base, and it has been NULL on every checkout order —
        // populating it here would move renewal pricing and vendor commission without warning.
        $update = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_orders'))
            ->set($db->quoteName('order_discount') . ' = :total')
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':total', $total)
            ->bind(':orderId', $orderId);
        $db->setQuery($update);
        $db->execute();
    }

    /** Build the tax address from the order's shipping (fallback billing) address. */
    private function getOrderTaxAddress(string $orderId): ?\stdClass
    {
        $info = $this->getOrderInfo($orderId);

        if (!$info) {
            return null;
        }

        if ((int) ($info->shipping_country_id ?? 0) > 0) {
            return (object) [
                'country_id' => (int) $info->shipping_country_id,
                'zone_id'    => (int) ($info->shipping_zone_id ?? 0),
                'postcode'   => (string) ($info->shipping_zip ?? ''),
            ];
        }

        if ((int) ($info->billing_country_id ?? 0) > 0) {
            return (object) [
                'country_id' => (int) $info->billing_country_id,
                'zone_id'    => (int) ($info->billing_zone_id ?? 0),
                'postcode'   => (string) ($info->billing_zip ?? ''),
            ];
        }

        return null;
    }

    /**
     * Recompute per-line, shipping and fee tax from tax profiles against the order's own
     * address, rebuild the ordertaxes rows, then recalculate the totals.
     *
     * Shipping tax and any taxable payment-method surcharge are folded into the matching
     * profile's rebuilt row the same way CartOrder::buildDisplayTaxRates() combines them at
     * checkout — shipping only when `combine_tax_calculations` is on (it has its own
     * order_shipping_tax column/line for split mode), the surcharge always (it has none).
     * Without this, every "Recalculate" wiped both back out of the rebuilt rows.
     *
     * onJ2CommerceBeforeRecomputeOrderTax (args: orderId, order, items, address) lets a tax engine
     * claim profiles: each subscriber addResult()s ['taxprofile_id' => int, 'rows' => int[]]
     * after re-quoting that profile's lines itself. Claimed lines are left untouched here, and
     * exactly the ordertaxes ids in a claim's `rows` are kept; a claim also means the engine
     * quotes the order's shipping tax, so it is not merged here.
     */
    public function recomputeOrderTax(string $orderId): array
    {
        $db      = $this->getDatabase();
        $address = $this->getOrderTaxAddress($orderId);

        $geozones = $address
            ? TaxHelper::getCustomerGeozones($address)
            : [];

        $query = $db->getQuery(true)
            ->select($db->quoteName([
                'j2commerce_order_id',
                'order_id',
                'user_id',
                'currency_code',
                'currency_value',
                'is_including_tax',
            ]))
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);
        $db->setQuery($query);
        $order          = $db->loadObject();
        $isIncludingTax = (int) ($order->is_including_tax ?? 0) === 1;

        $orderItems      = $this->getOrderItems($orderId);
        $claimedProfiles = [];
        $claimedRows     = [];

        if ($order) {
            $claimEvent = J2CommerceHelper::plugin()->event('BeforeRecomputeOrderTax', [
                'orderId' => $orderId,
                'order'   => $order,
                'items'   => $orderItems,
                'address' => $address,
            ]);

            foreach ((array) $claimEvent->getArgument('result', []) as $claim) {
                if (!\is_array($claim) || (int) ($claim['taxprofile_id'] ?? 0) <= 0) {
                    continue;
                }

                $claimedProfiles[(int) $claim['taxprofile_id']] = true;

                foreach ((array) ($claim['rows'] ?? []) as $rowId) {
                    $claimedRows[(int) $rowId] = (int) $rowId;
                }
            }
        }

        $hasUnclaimedTaxedLine = false;

        // A coupon (or any plugin cart discount persisted as a non-voucher row) reduces the
        // price, so it shrinks the taxable base the same way CartOrder::
        // recalculateTaxAfterDiscounts() scales it at checkout — otherwise every line here is
        // taxed on its full, pre-discount orderitem_finalprice regardless of what the shopper
        // was actually charged for it. A voucher is a payment instrument, not a price
        // reduction (it settles what's owed; the goods are still valued, and taxed, in full),
        // so it is excluded, matching that method's own exclusion.
        $query = $db->getQuery(true)
            ->select([
                'COALESCE(SUM(' . $db->quoteName('orderitem_finalprice') . '), 0) AS subtotal',
            ])
            ->from($db->quoteName('#__j2commerce_orderitems'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);
        $db->setQuery($query);
        $itemSubtotal = (float) ($db->loadResult() ?? 0);

        $query = $db->getQuery(true)
            ->select('COALESCE(SUM(' . $db->quoteName('discount_amount') . '), 0)')
            ->from($db->quoteName('#__j2commerce_orderdiscounts'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->where($db->quoteName('discount_type') . ' != ' . $db->quote('voucher'))
            ->bind(':orderId', $orderId);
        $db->setQuery($query);
        $priceReducingDiscount = (float) ($db->loadResult() ?? 0);

        $discountRatio = $itemSubtotal > 0
            ? max(0.0, $itemSubtotal - $priceReducingDiscount) / $itemSubtotal
            : 1.0;

        // A product coupon's money stays on the lines it covers; the rest of the price-reducing
        // discount is spread by line value, as CartOrder::recalculateTaxAfterDiscounts() does.
        // The spread goes by what each line has left after its product coupon, so none of it lands
        // on a line the coupon already took to zero.
        $lineShares = $this->productCouponLineShares($orderId, $orderItems);
        $spread     = max(0.0, $priceReducingDiscount - array_sum($lineShares));
        $leftTotal  = 0.0;

        foreach ($orderItems as $item) {
            $leftTotal += max(0.0, (float) $item->orderitem_finalprice - ($lineShares[(int) $item->j2commerce_orderitem_id] ?? 0.0));
        }

        $taxRates = [];

        foreach ($orderItems as $item) {
            $taxprofileId = (int) ($item->orderitem_taxprofile_id ?? 0);

            if ($taxprofileId > 0 && isset($claimedProfiles[$taxprofileId])) {
                continue;
            }

            $hasUnclaimedTaxedLine = $hasUnclaimedTaxedLine || $taxprofileId > 0;
            $qty                   = max(1, (int) $item->orderitem_quantity);
            $lineAmount            = (float) $item->orderitem_finalprice;
            $lineTax               = 0.0;

            if ($taxprofileId > 0 && !empty($geozones) && $lineAmount > 0) {
                $ratesets = TaxHelper::getTaxRatesForProfile(
                    $taxprofileId,
                    $geozones,
                    $address
                );

                $totalPct = 0.0;

                foreach ($ratesets as $rate) {
                    $totalPct += (float) ($rate->rate ?? $rate->tax_percent ?? 0);
                }

                if ($totalPct > 0) {
                    $lineTax = $isIncludingTax
                        ? $lineAmount * $totalPct / (100 + $totalPct)
                        : $lineAmount * ($totalPct / 100);
                    if ($lineShares) {
                        $left = max(0.0, $lineAmount - ($lineShares[(int) $item->j2commerce_orderitem_id] ?? 0.0));
                        $lineTax *= max(0.0, $left - ($leftTotal > 0 ? $spread * $left / $leftTotal : 0.0)) / $lineAmount;
                    } else {
                        $lineTax *= $discountRatio;
                    }

                    foreach ($ratesets as $rate) {
                        $pct     = (float) ($rate->rate ?? $rate->tax_percent ?? 0);
                        $rateKey = ($rate->name ?? '') . '_' . ($rate->j2commerce_taxrate_id ?? 0);
                        $amount  = $lineTax * ($pct / $totalPct);

                        if (!isset($taxRates[$rateKey])) {
                            $taxRates[$rateKey] = (object) [
                                'taxprofile_id' => $taxprofileId,
                                'title'         => (string) ($rate->name ?? $rate->taxrate_name ?? ''),
                                'percent'       => $pct,
                                'amount'        => 0.0,
                            ];
                        }

                        $taxRates[$rateKey]->amount += $amount;
                    }
                }
            }

            $lineTaxStr    = number_format($lineTax, 5, '.', '');
            $perItemTaxStr = number_format($lineTax / $qty, 5, '.', '');
            $withTaxStr    = number_format($isIncludingTax ? $lineAmount : $lineAmount + $lineTax, 5, '.', '');
            $withoutTaxStr = number_format($isIncludingTax ? $lineAmount - $lineTax : $lineAmount, 5, '.', '');
            $itemId        = (int) $item->j2commerce_orderitem_id;

            $update = $db->getQuery(true)
                ->update($db->quoteName('#__j2commerce_orderitems'))
                ->set($db->quoteName('orderitem_tax') . ' = :lineTax')
                ->set($db->quoteName('orderitem_per_item_tax') . ' = :perItemTax')
                ->set($db->quoteName('orderitem_finalprice_with_tax') . ' = :withTax')
                ->set($db->quoteName('orderitem_finalprice_without_tax') . ' = :withoutTax')
                ->where($db->quoteName('j2commerce_orderitem_id') . ' = :itemId')
                ->bind(':lineTax', $lineTaxStr)
                ->bind(':perItemTax', $perItemTaxStr)
                ->bind(':withTax', $withTaxStr)
                ->bind(':withoutTax', $withoutTaxStr)
                ->bind(':itemId', $itemId, ParameterType::INTEGER);
            $db->setQuery($update);
            $db->execute();
        }

        // With every taxed line on a claimed profile the claiming engine owns the whole tax
        // display, shipping and fee tax included, exactly as on a freshly placed order.
        $engineOwnsDisplay = $claimedProfiles !== [] && !$hasUnclaimedTaxedLine;
        $combineTax        = (int) J2CommerceHelper::config()->get('combine_tax_calculations', 1);

        if ($combineTax && $claimedProfiles === []) {
            $shipping    = $this->getOrderShipping($orderId);
            $shippingTax = (float) ($shipping->ordershipping_tax ?? 0);

            if ($shippingTax > 0) {
                $shippingTaxClassId = $this->resolveShippingTaxClassId($shipping);

                if ($shippingTaxClassId > 0 && !isset($claimedProfiles[$shippingTaxClassId])) {
                    $this->mergeRecomputedTaxAmount($taxRates, $shippingTaxClassId, $shippingTax, $geozones);
                }
            }
        }

        foreach ($engineOwnsDisplay ? [] : $this->getOrderFees($orderId) as $fee) {
            $feeTax        = (float) ($fee->tax ?? 0);
            $feeTaxClassId = (int) ($fee->tax_class_id ?? 0);

            if ($feeTax > 0 && $feeTaxClassId > 0 && !isset($claimedProfiles[$feeTaxClassId])) {
                $this->mergeRecomputedTaxAmount($taxRates, $feeTaxClassId, $feeTax, $geozones);
            }
        }

        // Rebuild the per-rate tax summary rows, keeping the ones a claiming engine owns.
        $deleteTaxRows = $db->getQuery(true)
            ->delete($db->quoteName('#__j2commerce_ordertaxes'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);

        if ($claimedRows !== []) {
            $keepRows = array_values($claimedRows);
            $deleteTaxRows->whereNotIn($db->quoteName('j2commerce_ordertax_id'), $keepRows, ParameterType::INTEGER);
        }

        $db->setQuery($deleteTaxRows);
        $db->execute();

        foreach ($taxRates as $rate) {
            if ($rate->amount <= 0) {
                continue;
            }

            $row = (object) [
                'order_id'         => $orderId,
                'ordertax_title'   => $rate->title,
                'ordertax_percent' => number_format($rate->percent, 5, '.', ''),
                'ordertax_amount'  => number_format($rate->amount, 5, '.', ''),
            ];
            $db->insertObject('#__j2commerce_ordertaxes', $row, 'j2commerce_ordertax_id');
        }

        // Every line above was rewritten, zeros included, so the sum is this order's tax even
        // when it comes to nothing — an order recomputed into a geozone that taxes none of it
        // has to be able to reach zero.
        return $this->recalculateOrderTotals($orderId, true);
    }

    /**
     * Add $amount to the rebuilt rate row already covering $taxClassId, or resolve and append a
     * new one for it when none of the item-tax rows share its profile (e.g. a surcharge taxed
     * under a profile nothing on the order otherwise uses). Mirrors
     * CartOrder::mergeTaxAmountIntoDisplayRates(), which this schema cannot call directly since
     * admin recalculation starts from the persisted rows, not a live cart.
     *
     * @param   array<string, object>  $taxRates  Rebuilt rate rows so far ([taxprofile_id,
     *                                             title, percent, amount]), modified in place.
     * @param   array                  $geozones  Geozone IDs for the order's tax address.
     *
     * @since   6.6.5
     */
    private function mergeRecomputedTaxAmount(
        array &$taxRates,
        int $taxClassId,
        float $amount,
        array $geozones
    ): void {
        foreach ($taxRates as $rate) {
            if ((int) ($rate->taxprofile_id ?? 0) === $taxClassId) {
                $rate->amount += $amount;

                return;
            }
        }

        if (empty($geozones)) {
            return;
        }

        $rate = TaxHelper::getTaxRateForGeozone($taxClassId, $geozones);

        if ($rate) {
            $taxRates['profile_' . $taxClassId] = (object) [
                'taxprofile_id' => $taxClassId,
                'title'         => (string) ($rate->taxprofile_name ?: ($rate->taxrate_name ?? '')),
                'percent'       => (float) ($rate->tax_percent ?? 0),
                'amount'        => $amount,
            ];
        }
    }

    /**
     * Resolve the tax_class_id for an order's saved shipping row — the direct column a plugin
     * (e.g. AtoShip) may have set, falling back to the standard shipping method's own tax class.
     * Mirrors CartOrder::getShippingTaxClassId(), which reads the live shippingRate instead of
     * a persisted row.
     *
     * @since   6.6.5
     */
    private function resolveShippingTaxClassId(?object $shipping): int
    {
        if (!$shipping) {
            return 0;
        }

        if (!empty($shipping->ordershipping_tax_class_id ?? null)) {
            return (int) $shipping->ordershipping_tax_class_id;
        }

        $methodId = (int) ($shipping->ordershipping_code ?? 0);

        if ($methodId <= 0) {
            return 0;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('tax_class_id'))
            ->from($db->quoteName('#__j2commerce_shippingmethods'))
            ->where($db->quoteName('j2commerce_shippingmethod_id') . ' = :methodId')
            ->bind(':methodId', $methodId, ParameterType::INTEGER);
        $db->setQuery($query);

        return (int) ($db->loadResult() ?? 0);
    }

    /**
     * Recalculate and persist order totals from the current line items,
     * shipping, fees, surcharge and discounts. Returns the stored totals.
     *
     * onJ2CommerceAfterRecalculateOrderTotals is dispatched once the figures are recalculated but
     * BEFORE they are written, and a replacement array returned through it is what gets written —
     * so a subscriber never needs a second UPDATE to correct the row afterwards.
     *
     * @param  bool  $itemTaxIsAuthoritative  The caller has just written orderitem_tax for every
     *                                        line, so an all-zero sum is recorded data rather than
     *                                        an absent value. See the tax note below.
     */
    public function recalculateOrderTotals(string $orderId, bool $itemTaxIsAuthoritative = false): array
    {
        $db = $this->getDatabase();

        $query = $db->getQuery(true)
            ->select([
                'COALESCE(SUM(' . $db->quoteName('orderitem_finalprice') . '), 0) AS subtotal',
                'COALESCE(SUM(' . $db->quoteName('orderitem_tax') . '), 0) AS tax',
            ])
            ->from($db->quoteName('#__j2commerce_orderitems'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);
        $db->setQuery($query);
        $itemTotals = $db->loadObject();

        $query = $db->getQuery(true)
            ->select([
                'COALESCE(' . $db->quoteName('ordershipping_price') . ', 0) + COALESCE(' . $db->quoteName('ordershipping_extra') . ', 0) AS shipping',
                'COALESCE(' . $db->quoteName('ordershipping_tax') . ', 0) AS shipping_tax',
            ])
            ->from($db->quoteName('#__j2commerce_ordershippings'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            // Third reader of a single shipping row, and it runs straight after every save.
            // Same ordering as getOrderShipping() and saveOrderShipping(), so totals are
            // recomputed from the row the form displayed and wrote.
            ->order($db->quoteName('j2commerce_ordershipping_id') . ' ASC')
            ->bind(':orderId', $orderId);
        $db->setQuery($query);
        $shippingTotals = $db->loadObject();

        $query = $db->getQuery(true)
            ->select([
                'COALESCE(SUM(' . $db->quoteName('amount') . '), 0) AS fee_amount',
                'COALESCE(SUM(' . $db->quoteName('tax') . '), 0) AS fee_tax',
                'COUNT(*) AS fee_rows',
            ])
            ->from($db->quoteName('#__j2commerce_orderfees'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);
        $db->setQuery($query);
        $feeTotals = $db->loadObject();

        $query = $db->getQuery(true)
            ->select($db->quoteName([
                'j2commerce_order_id',
                'order_discount',
                'order_surcharge',
                'order_credit',
                'order_tax',
                'is_including_tax',
                'currency_code',
            ]))
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);
        $db->setQuery($query);
        $order = $db->loadObject();

        if (!$order) {
            return [];
        }

        // The order's own currency decides the precision, not a hardcoded two places: a
        // 0-decimal currency (JPY) rebuilt at 2dp reintroduces the fractions checkout had
        // already settled, and a 3-decimal one (BHD, KWD) loses a digit of a real charge.
        // This is the same scale CartOrder::quantizeTotals() used when the order was placed,
        // so an admin recalculation lands on the figure the shopper was charged.
        $scale       = CurrencyHelper::getDecimalPlace((string) ($order->currency_code ?? ''));
        $subtotal    = round((float) ($itemTotals->subtotal ?? 0), $scale);
        // Same authoritative-store question the fee component answers below. orderitem_tax is
        // written only by recomputeOrderTax(), which checkout never calls, so an order placed
        // through the storefront can carry its item tax solely in orders.order_tax with every
        // line at 0.00000. Taking the (zero) per-line sum as authoritative there drops the tax
        // out of order_total and then overwrites the one column that still held it.
        //
        // The fallback is orders.order_tax and NOT SUM(ordertaxes.ordertax_amount): the latter
        // also carries the shipping tax, which $shippingTax adds separately, so it would
        // double-count it.
        //
        // The stored value cannot answer that question on its own: orderitem_tax is NOT NULL and
        // legacy rows hold 0.00000 rather than NULL, so "never recorded" and "genuinely zero"
        // read identically. Inferring it from the sum therefore errs toward preserving a real
        // charge — which in turn leaves a caller that has deliberately recalculated the tax down
        // to zero with no way to record that. $itemTaxIsAuthoritative is that way: a caller that
        // has just written every line's tax takes the sum whatever it is. The inference stays the
        // default for the legacy paths that still rely on it.
        $itemTaxSum  = round((float) ($itemTotals->tax ?? 0), $scale);
        $tax         = ($itemTaxIsAuthoritative || $itemTaxSum > 0)
            ? $itemTaxSum
            : round((float) $order->order_tax, $scale);
        $shipping    = round((float) ($shippingTotals->shipping ?? 0), $scale);
        $shippingTax = round((float) ($shippingTotals->shipping_tax ?? 0), $scale);
        // Re-cap the applied discount if items were removed/reduced after it was applied.
        $discount    = min((float) $order->order_discount, $subtotal);
        // order_surcharge and the #__j2commerce_orderfees rows are the same money, not two
        // components: CartOrder::loadFees() and saveOrderFees() both write from one get_fees()
        // call. Adding them together inflated order_total by the fee on every admin
        // recalculation.
        //
        // Which side is authoritative depends on whether fee rows exist. When they do they
        // win - they are itemised, they carry the tax, and an admin-added fee (addOrderFee(),
        // fee_type 'admin') only ever exists as a row, never in the column. When they do not,
        // the column is the ONLY record of the charge: saveOrderFees() skips rows whose amount
        // is not positive, and removeOrderFee() deletes rows without touching the column, so
        // an order can legitimately carry a surcharge with no rows behind it. Treating the
        // (zero) row sum as authoritative there would drop a real charge off order_total and
        // then overwrite the one column that still remembered it.
        $feeRows      = (int) ($feeTotals->fee_rows ?? 0);
        $fees         = round((float) ($feeTotals->fee_amount ?? 0) + (float) ($feeTotals->fee_tax ?? 0), $scale);
        $surcharge    = round((float) $order->order_surcharge, $scale);
        $feeComponent = $feeRows > 0 ? $fees : $surcharge;
        $credit       = (float) $order->order_credit;

        // Tax-inclusive stores already carry item tax inside the subtotal.
        $itemTaxComponent = ((int) $order->is_including_tax === 1) ? 0.0 : $tax;

        $total = round(
            $subtotal + $itemTaxComponent + $shipping + $shippingTax + $feeComponent - $discount - $credit,
            $scale
        );

        $subtotalEx = ((int) $order->is_including_tax === 1) ? round($subtotal - $tax, $scale) : $subtotal;

        $totals = [
            'subtotal'        => $subtotal,
            'subtotal_ex_tax' => $subtotalEx,
            'tax'             => $tax,
            'shipping'        => $shipping,
            'shipping_tax'    => $shippingTax,
            'discount'        => round($discount, $scale),
            'surcharge'       => $feeRows > 0 ? 0.0 : $surcharge,
            'fees'            => round($feeRows > 0 ? $fees : 0.0, $scale),
            'total'           => max(0.0, $total),
        ];

        // Dispatched BEFORE the row is written, and what it returns is what gets written. An
        // extension that keeps its own basis for this order (e.g. a partial-payment parent whose
        // lines hold the deposit, not the full price) therefore replaces these totals outright,
        // rather than letting the component's figures land and correcting them with a second
        // UPDATE — which wrote the row twice where a subscriber acted, and left the component's
        // figures standing where none did. Array references do not survive PluginEvent
        // construction, so the result list is the only return channel; the last full array wins.
        $event   = J2CommerceHelper::plugin()->event('AfterRecalculateOrderTotals', [
            'orderId' => $orderId,
            'totals'  => $totals,
        ]);
        $results = $event->getArgument('result');

        foreach (\is_array($results) ? array_reverse($results) : [] as $candidate) {
            if (\is_array($candidate) && isset($candidate['total'])) {
                $totals = $candidate;

                break;
            }
        }

        // Every key a subscriber omits keeps the component's own figure. subtotal_ex_tax is the
        // one written column that the payload did not originally carry, so a subscriber built
        // against that earlier shape returns none: derive it from the pair it did return, not
        // from the values it replaced.
        $storedSubtotal   = (float) ($totals['subtotal'] ?? $subtotal);
        $storedTax        = (float) ($totals['tax'] ?? $tax);
        $storedSubtotalEx = isset($totals['subtotal_ex_tax'])
            ? (float) $totals['subtotal_ex_tax']
            : (((int) $order->is_including_tax === 1) ? round($storedSubtotal - $storedTax, $scale) : $storedSubtotal);

        $subtotalStr   = number_format($storedSubtotal, 5, '.', '');
        $subtotalExStr = number_format($storedSubtotalEx, 5, '.', '');
        $taxStr        = number_format($storedTax, 5, '.', '');
        $shippingStr   = number_format((float) ($totals['shipping'] ?? $shipping), 5, '.', '');
        $shipTaxStr    = number_format((float) ($totals['shipping_tax'] ?? $shippingTax), 5, '.', '');
        $feesStr       = number_format((float) ($totals['fees'] ?? ($feeRows > 0 ? $fees : 0.0)), 5, '.', '');
        $totalStr      = number_format(max(0.0, (float) ($totals['total'] ?? $total)), 5, '.', '');
        $now           = Factory::getDate()->toSql();
        $pk            = (int) $order->j2commerce_order_id;

        $update = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_orders'))
            ->set($db->quoteName('order_subtotal') . ' = :subtotal')
            ->set($db->quoteName('order_subtotal_ex_tax') . ' = :subtotalEx')
            ->set($db->quoteName('order_tax') . ' = :tax')
            ->set($db->quoteName('order_shipping') . ' = :shipping')
            ->set($db->quoteName('order_shipping_tax') . ' = :shippingTax')
            ->set($db->quoteName('order_fees') . ' = :fees')
            ->set($db->quoteName('order_total') . ' = :total')
            ->set($db->quoteName('modified_on') . ' = :modifiedOn')
            ->where($db->quoteName('j2commerce_order_id') . ' = :pk')
            ->bind(':subtotal', $subtotalStr)
            ->bind(':subtotalEx', $subtotalExStr)
            ->bind(':tax', $taxStr)
            ->bind(':shipping', $shippingStr)
            ->bind(':shippingTax', $shipTaxStr)
            ->bind(':fees', $feesStr)
            ->bind(':total', $totalStr)
            ->bind(':modifiedOn', $now)
            ->bind(':pk', $pk, ParameterType::INTEGER);

        // Only clear the deprecated column once the rows have taken the charge over.
        // EmailHelper adds order_surcharge AND order_fees together, and the storefront
        // fallbacks suppress the column only when rows exist, so leaving both populated
        // would show and total the same fee twice. Where there are no rows the column is
        // the only surviving record of the charge and is deliberately not written at all.
        if ($feeRows > 0) {
            $clearedSurcharge = number_format(0, 5, '.', '');
            $update->set($db->quoteName('order_surcharge') . ' = :surcharge')
                ->bind(':surcharge', $clearedSurcharge);
        }

        $db->setQuery($update);
        $db->execute();

        // Display-only overlay for the caller (every one of them feeds this straight into the
        // admin order-edit panel's single Fees/Surcharge/Tax rows via totalsPayload()): fee
        // amount bare, its tax folded into Tax, the same convention OrderHelper::
        // getFormattedOrderTotals() and CartOrder::buildDisplayTaxRates() already use for the
        // order view, confirmation page and invoices/emails. $storedTax/$feesStr above were
        // already derived from the pre-overlay $totals and the row is already written, so this
        // cannot touch order_tax/order_fees/order_surcharge as stored.
        $feeBareDisplay = $feeRows > 0 ? round((float) ($feeTotals->fee_amount ?? 0), $scale) : (float) ($totals['surcharge'] ?? 0.0);
        $feeTaxDisplay  = $feeRows > 0 ? round((float) ($feeTotals->fee_tax ?? 0), $scale) : 0.0;

        $totals['fees']      = $feeBareDisplay;
        $totals['surcharge'] = $feeRows > 0 ? 0.0 : $feeBareDisplay;
        $totals['tax']       = round(
            (float) ($totals['tax'] ?? $tax) + (float) ($totals['shipping_tax'] ?? $shippingTax) + $feeTaxDisplay,
            $scale
        );

        return $totals;
    }

    /**
     * Prepare the table before saving.
     */
    protected function prepareTable($table): void
    {
        $now = Factory::getDate()->toSql();

        if (empty($table->j2commerce_order_id)) {
            // New order
            $table->created_on  = $now;
            $table->modified_on = $now;

            // Generate order_id if not set
            if (empty($table->order_id)) {
                $table->order_id = $this->generateOrderId();
            }

            // Generate token if not set
            if (empty($table->token)) {
                $table->token = $this->generateToken();
            }
        } else {
            // Existing order - update modified
            $table->modified_on = $now;
        }
    }

    /**
     * Send order notification emails to customer and/or admin.
     *
     * Loads the order, retrieves matching email templates via EmailHelper,
     * sends each email, and logs results to order history.
     *
     * @param   string  $orderId         The order_id (varchar).
     * @param   bool    $notifyCustomer  Send to customer.
     * @param   bool    $notifyAdmin     Send to admin.
     *
     * @return  array{sent: int, customer_sent: int, admin_sent: int, errors: string[]}
     */
    public function sendOrderNotification(string $orderId, bool $notifyCustomer = true, bool $notifyAdmin = true): array
    {
        $result = ['sent' => 0, 'customer_sent' => 0, 'admin_sent' => 0, 'errors' => []];

        if (empty($orderId)) {
            $result['errors'][] = 'No order ID provided';
            return $result;
        }

        // Load full order record by order_id (varchar)
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);

        $db->setQuery($query);
        $order = $db->loadObject();

        if (!$order) {
            $result['errors'][] = Text::_('COM_J2COMMERCE_ORDER_NOT_FOUND');
            return $result;
        }

        $emailHelper = EmailHelper::getInstance();

        PluginHelper::importPlugin('j2commerce');
        $app = Factory::getApplication();

        // Send customer emails
        if ($notifyCustomer) {
            $customerEmails   = $emailHelper->getOrderEmails($order, 'customer');
            $result['errors'] = $this->recordRejectedRecipients($orderId, (int) $order->order_state_id, $customerEmails);

            foreach ($customerEmails as $template) {
                if (!isset($template->mailer) || !$template->mailer instanceof Mail) {
                    continue;
                }

                try {
                    $app->getDispatcher()->dispatch(
                        'onJ2CommerceBeforeOrderNotification',
                        new \Joomla\Event\Event('onJ2CommerceBeforeOrderNotification', [
                            'order'  => $order,
                            'mailer' => $template->mailer,
                            'type'   => 'customer',
                        ])
                    );

                    $recipients = $template->mailer->getAllRecipientAddresses();

                    if (!empty($recipients)) {
                        if ($template->mailer->Send() !== true) {
                            throw new \RuntimeException($template->mailer->ErrorInfo ?: 'The mailer refused the message');
                        }

                        $result['sent']++;
                        $result['customer_sent']++;
                        $this->recordOrderEmail(
                            $orderId,
                            (int) $order->order_state_id,
                            OrderHistoryHelper::text('COM_J2COMMERCE_CUSTOMER_NOTIFIED', $template->mailer->Subject),
                            true
                        );
                    }
                } catch (\Throwable $e) {
                    $errorMsg           = OrderHistoryHelper::text('COM_J2COMMERCE_EMAIL_SEND_FAILED', Text::_('JERROR_AN_ERROR_HAS_OCCURRED'));
                    $result['errors'][] = $errorMsg;
                    Log::add('Order email send failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');
                    $this->recordOrderEmail($orderId, (int) $order->order_state_id, $errorMsg);
                }
            }
        }

        // Send admin emails
        if ($notifyAdmin) {
            $adminEmails      = $emailHelper->getOrderEmails($order, 'admin');
            $result['errors'] = array_merge(
                $result['errors'],
                $this->recordRejectedRecipients($orderId, (int) $order->order_state_id, $adminEmails)
            );

            foreach ($adminEmails as $template) {
                if (!isset($template->mailer) || !$template->mailer instanceof Mail) {
                    continue;
                }

                try {
                    $app->getDispatcher()->dispatch(
                        'onJ2CommerceBeforeOrderNotificationAdmin',
                        new \Joomla\Event\Event('onJ2CommerceBeforeOrderNotificationAdmin', [
                            'order'  => $order,
                            'mailer' => $template->mailer,
                        ])
                    );

                    $recipients = $template->mailer->getAllRecipientAddresses();

                    if (!empty($recipients)) {
                        if ($template->mailer->Send() !== true) {
                            throw new \RuntimeException($template->mailer->ErrorInfo ?: 'The mailer refused the message');
                        }

                        $result['sent']++;
                        $result['admin_sent']++;
                        $this->recordOrderEmail(
                            $orderId,
                            (int) $order->order_state_id,
                            OrderHistoryHelper::text('COM_J2COMMERCE_ADMIN_NOTIFIED', $template->mailer->Subject)
                        );
                    }
                } catch (\Throwable $e) {
                    $errorMsg           = OrderHistoryHelper::text('COM_J2COMMERCE_EMAIL_SEND_FAILED', Text::_('JERROR_AN_ERROR_HAS_OCCURRED'));
                    $result['errors'][] = $errorMsg;
                    Log::add('Admin order email send failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');
                    $this->recordOrderEmail(
                        $orderId,
                        (int) $order->order_state_id,
                        OrderHistoryHelper::text('COM_J2COMMERCE_EMAIL_SEND_FAILED', $template->mailer->Subject)
                    );
                }
            }
        }

        return $result;
    }

    /**
     * Note the addresses the mailer did not accept. The note names them; the returned error does not.
     *
     * @return  string[]
     */
    private function recordRejectedRecipients(string $orderId, int $statusId, array $templates): array
    {
        $rejected = array_unique(array_merge(...array_column($templates, 'rejected_recipients')));

        if ($rejected === []) {
            return [];
        }

        $this->recordOrderEmail(
            $orderId,
            $statusId,
            OrderHistoryHelper::text('COM_J2COMMERCE_EMAIL_SEND_FAILED', implode(', ', $rejected))
        );

        return [OrderHistoryHelper::text('COM_J2COMMERCE_EMAIL_SEND_FAILED', Text::_('JERROR_AN_ERROR_HAS_OCCURRED'))];
    }

    /** Internal unless the customer was notified. A row that cannot be saved must not stop the remaining emails. */
    private function recordOrderEmail(string $orderId, int $statusId, string $comment, bool $customerNotified = false): void
    {
        try {
            if ($customerNotified) {
                $this->addOrderHistory($orderId, $statusId, true, $comment);
            } else {
                $this->addAdminNote($orderId, $statusId, $comment, 'system_note');
            }
        } catch (\Throwable $e) {
            Log::add('Order email history row not saved: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }
    }

    /**
     * Generate unique order ID.
     *
     * @return  string  Unique order identifier.
     */
    protected function generateOrderId(): string
    {
        return date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
    }

    /**
     * Generate secure token for order.
     *
     * @return  string  Secure token.
     */
    protected function generateToken(): string
    {
        return bin2hex(random_bytes(16));
    }
}
