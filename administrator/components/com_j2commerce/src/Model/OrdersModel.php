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

use J2Commerce\Component\J2commerce\Administrator\Helper\InvoiceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderPaymentHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderStatusHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\PaymentRuleHelper;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\ListModel;
use Joomla\Database\ParameterType;
use Joomla\Database\QueryInterface;

/**
 * Orders list model class.
 *
 * Provides list functionality for orders including filtering by status, date range,
 * customer, payment method, and search across order ID, email, and customer name.
 *
 * @since  6.0.7
 */
class OrdersModel extends ListModel
{
    private const EXPORT_CHUNK_SIZE = 500;

    /** Sentinel matching orders whose customer_language was never recorded. Mirrored in forms/filter_orders.xml. */
    private const LANGUAGE_NOT_RECORDED = '*none*';

    /** Normalised onJ2CommerceOrderListColumns descriptors; cached per instance. */
    private ?array $pluginColumns = null;

    public function __construct($config = [])
    {
        if (empty($config['filter_fields'])) {
            $config['filter_fields'] = [
                'j2commerce_order_id', 'a.j2commerce_order_id',
                'order_id', 'a.order_id',
                'invoice', 'invoice_number', 'a.invoice_number',
                'user_email', 'a.user_email',
                'user_id', 'a.user_id',
                'customer_type',
                'order_total', 'a.order_total',
                'order_state_id', 'a.order_state_id',
                'orderpayment_type', 'a.orderpayment_type',
                'customer_language', 'a.customer_language',
                'created_on', 'a.created_on',
                'modified_on', 'a.modified_on',
                'billing_first_name', 'oi.billing_first_name',
                'billing_last_name', 'oi.billing_last_name',
                'orderstatus_name', 'os.orderstatus_name',
                'coupon_code',
                'amount_from', 'amount_to',
                'from_j2commerce_order_id', 'to_j2commerce_order_id',
            ];
        }

        // Must happen before parent::__construct(): ListModel::populateState() validates a
        // requested list.ordering/fullordering column against $this->filter_fields on its FIRST
        // run (triggered by the first getState() call, well before getListQuery() executes), so
        // a plugin sort column merged any later is silently discarded before getListQuery() ever
        // sees it.
        foreach ($this->getPluginColumns() as $column) {
            if ($column['ordering'] !== '' && !\in_array($column['ordering'], $config['filter_fields'], true)) {
                $config['filter_fields'][] = $column['ordering'];
            }
        }

        parent::__construct($config);
    }

    /**
     * Collect and normalise third-party order-list column descriptors.
     *
     * Fires onJ2CommerceOrderListColumns once per model instance (cached): the constructor
     * needs the result to extend filter_fields, and the view needs it again to render headers/
     * cells — both read the same cached array so the event dispatches only once per request.
     *
     * @return  array<int, array{key: string, title: string, ordering: string, class: string}>
     */
    public function getPluginColumns(): array
    {
        if ($this->pluginColumns !== null) {
            return $this->pluginColumns;
        }

        $normalized = [];

        foreach (J2CommerceHelper::plugin()->eventWithArray('OrderListColumns') as $descriptor) {
            if (!\is_array($descriptor) || empty($descriptor['key']) || empty($descriptor['title'])) {
                continue;
            }

            $key = (string) $descriptor['key'];

            if (isset($normalized[$key])) {
                continue;
            }

            $ordering = (string) ($descriptor['ordering'] ?? '');

            // Security boundary: a sort column is spliced into ORDER BY as a raw identifier
            // (see getListQuery()), so only a bare or dotted column name is ever accepted.
            if ($ordering !== '' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?\z/', $ordering)) {
                $ordering = '';
            }

            $normalized[$key] = [
                'key'      => $key,
                'title'    => (string) $descriptor['title'],
                'ordering' => $ordering,
                'class'    => (string) ($descriptor['class'] ?? ''),
            ];
        }

        return $this->pluginColumns = array_values($normalized);
    }

    protected function populateState($ordering = 'a.created_on', $direction = 'desc'): void
    {
        // Let parent handle all searchtools filter[*] and list[*] fields automatically.
        // Parent reads the filter array, sets filter.* states, and manages limitstart.
        // Manual getUserStateFromRequest calls for searchtools fields are redundant and
        // can cause limitstart to be reset to 0 on every request due to type mismatches
        // between default values and raw form strings (PHP 8+ strict comparison).
        parent::populateState($ordering, $direction);

        $app = Factory::getApplication();

        // Non-searchtools filters: read from URL query params only (not from filter[] form)
        $orderStatuses = $app->getInput()->get('orderstatus', [], 'array');
        $this->setState('filter.orderstatus', $orderStatuses);

        $this->setState('filter.token', $app->getInput()->getString('token', ''));
        $this->setState('filter.user_email', $app->getInput()->getString('user_email', ''));
        $this->setState('filter.nozero', $app->getInput()->getInt('nozero', 0));
        $this->setState('filter.parent_id', $app->getInput()->getInt('parent', 0));
        $this->setState('filter.moneysum', $app->getInput()->getInt('moneysum', 0));
    }

    protected function getStoreId($id = ''): string
    {
        $id .= ':' . $this->getState('filter.search');
        $id .= ':' . $this->getState('filter.order_state_id');
        $id .= ':' . serialize($this->getState('filter.orderstatus'));
        $paymentType = $this->getState('filter.payment_type');
        $id .= ':' . (\is_array($paymentType) ? implode(',', $paymentType) : (string) $paymentType);
        $id .= ':' . $this->getState('filter.customer_language');
        $id .= ':' . $this->getState('filter.user_id');
        $id .= ':' . serialize($this->getState('filter.user_ids', []));
        $id .= ':' . $this->getState('filter.customer_type');
        $id .= ':' . $this->getState('filter.since');
        $id .= ':' . $this->getState('filter.until');
        $id .= ':' . $this->getState('filter.from_invoice');
        $id .= ':' . $this->getState('filter.to_invoice');
        $id .= ':' . $this->getState('filter.coupon_code');
        $id .= ':' . $this->getState('filter.amount_from');
        $id .= ':' . $this->getState('filter.amount_to');
        $id .= ':' . $this->getState('filter.from_j2commerce_order_id');
        $id .= ':' . $this->getState('filter.to_j2commerce_order_id');
        $id .= ':' . $this->getState('filter.token');
        $id .= ':' . $this->getState('filter.user_email');
        $id .= ':' . $this->getState('filter.parent_id');

        // Catch-all for third-party order-list columns: hashes the whole filter.* substate
        // (so any filter field a plugin adds via onContentPrepareForm is covered automatically,
        // without this model needing to know its name) plus the active plugin column set itself.
        $id .= ':' . serialize($this->getState()->toArray()['filter'] ?? []);
        $id .= ':' . implode(',', array_column($this->getPluginColumns(), 'key'));

        return parent::getStoreId($id);
    }

    protected function getListQuery(): QueryInterface
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true);

        // Select order fields
        $query->select([
            $db->quoteName('a.j2commerce_order_id'),
            $db->quoteName('a.order_id'),
            $db->quoteName('a.order_type'),
            $db->quoteName('a.parent_id'),
            $db->quoteName('a.invoice_prefix'),
            $db->quoteName('a.invoice_number'),
            $db->quoteName('a.token'),
            $db->quoteName('a.user_id'),
            $db->quoteName('a.user_email'),
            $db->quoteName('a.order_total'),
            $db->quoteName('a.order_subtotal'),
            $db->quoteName('a.order_tax'),
            $db->quoteName('a.order_shipping'),
            $db->quoteName('a.order_shipping_tax'),
            $db->quoteName('a.order_discount'),
            $db->quoteName('a.order_surcharge'),
            $db->quoteName('a.orderpayment_type'),
            $db->quoteName('a.customer_language'),
            $db->quoteName('a.transaction_id'),
            $db->quoteName('a.transaction_status'),
            $db->quoteName('a.currency_code'),
            $db->quoteName('a.currency_value'),
            $db->quoteName('a.is_shippable'),
            $db->quoteName('a.customer_note'),
            $db->quoteName('a.order_state_id'),
            $db->quoteName('a.created_on'),
            $db->quoteName('a.modified_on'),
        ]);

        // Computed invoice field
        $query->select(
            'CONCAT(IFNULL(' . $db->quoteName('a.invoice_prefix') . ', ' . $db->quote('') . '), ' .
            InvoiceHelper::invoiceNumberSql($db) . ') AS ' . $db->quoteName('invoice')
        );

        $query->from($db->quoteName('#__j2commerce_orders', 'a'));

        // Join order status
        $query->select([
            $db->quoteName('os.orderstatus_name'),
            $db->quoteName('os.orderstatus_cssclass'),
        ]);
        $query->join(
            'LEFT',
            $db->quoteName('#__j2commerce_orderstatuses', 'os') .
            ' ON ' . $db->quoteName('a.order_state_id') . ' = ' . $db->quoteName('os.j2commerce_orderstatus_id')
        );

        // Join order info for billing name
        $query->select([
            $db->quoteName('oi.billing_first_name'),
            $db->quoteName('oi.billing_last_name'),
            $db->quoteName('oi.billing_company'),
            $db->quoteName('oi.billing_phone_1'),
            $db->quoteName('oi.billing_city'),
            $db->quoteName('oi.billing_country_name'),
            $db->quoteName('oi.billing_zone_name'),
            $db->quoteName('oi.shipping_first_name'),
            $db->quoteName('oi.shipping_last_name'),
            $db->quoteName('oi.all_billing'),
            $db->quoteName('oi.all_shipping'),
            $db->quoteName('oi.all_payment'),
        ]);
        $query->join(
            'LEFT',
            $db->quoteName('#__j2commerce_orderinfos', 'oi') .
            ' ON ' . $db->quoteName('a.order_id') . ' = ' . $db->quoteName('oi.order_id') .
            $this->firstRowOn('oi', '#__j2commerce_orderinfos', 'j2commerce_orderinfo_id')
        );

        // Join order discounts for coupon info
        $query->select($db->quoteName('od.discount_code'));
        $query->join(
            'LEFT',
            $db->quoteName('#__j2commerce_orderdiscounts', 'od') .
            ' ON ' . $db->quoteName('a.order_id') . ' = ' . $db->quoteName('od.order_id') .
            ' AND ' . $db->quoteName('od.discount_type') . ' = ' . $db->quote('coupon') .
            $this->firstRowOn('od', '#__j2commerce_orderdiscounts', 'j2commerce_orderdiscount_id', 'coupon')
        );

        // Counts of attached customer uploads per order, split by attribute_type for icon indicators
        $whereAttached = ' FROM ' . $db->quoteName('#__j2commerce_uploads', 'u_pc')
            . ' WHERE ' . $db->quoteName('u_pc.order_id') . ' = ' . $db->quoteName('a.order_id')
            . ' AND ' . $db->quoteName('u_pc.status') . ' = ' . $db->quote('attached');
        $fileCountSql  = '(SELECT COUNT(*)' . $whereAttached
            . ' AND ' . $db->quoteName('u_pc.attribute_type') . ' = ' . $db->quote('file') . ')';
        $imageCountSql = '(SELECT COUNT(*)' . $whereAttached
            . ' AND ' . $db->quoteName('u_pc.attribute_type') . ' = ' . $db->quote('image') . ')';
        $query->select($fileCountSql . ' AS ' . $db->quoteName('file_upload_count'));
        $query->select($imageCountSql . ' AS ' . $db->quoteName('image_upload_count'));

        // Join order shipping for shipping info
        $query->select([
            $db->quoteName('osh.ordershipping_name'),
            $db->quoteName('osh.ordershipping_tracking_id'),
        ]);
        $query->join(
            'LEFT',
            $db->quoteName('#__j2commerce_ordershippings', 'osh') .
            ' ON ' . $db->quoteName('a.order_id') . ' = ' . $db->quoteName('osh.order_id') .
            $this->firstRowOn('osh', '#__j2commerce_ordershippings', 'j2commerce_ordershipping_id')
        );

        // Join extensions for payment plugin display name
        // Handle both short (payment_cash) and full format (plg_j2commerce_payment_cash)
        $query->select($db->quoteName('ext.name', 'payment_plugin_name'));
        $query->join(
            'LEFT',
            $db->quoteName('#__extensions', 'ext') .
            ' ON ' . $db->quoteName('ext.element') .
            ' = REPLACE(' . $db->quoteName('a.orderpayment_type') . ', ' . $db->quote('plg_j2commerce_') . ', ' . $db->quote('') . ')' .
            ' AND ' . $db->quoteName('ext.folder') . ' = ' . $db->quote('j2commerce') .
            ' AND ' . $db->quoteName('ext.type') . ' = ' . $db->quote('plugin')
        );

        // Build WHERE clause
        $this->buildWhereClause($query);

        // Let plugins extend the query for their own order-list columns (select/join/where).
        // $query is passed by object handle, so a listener's select()/join()/where() calls
        // mutate it directly; no by-ref argument or return value is needed.
        J2CommerceHelper::plugin()->event('BuildOrderListQuery', ['query' => $query, 'state' => $this->getState()]);

        // Ordering
        $orderCol = $this->state->get('list.ordering', 'a.created_on');
        $orderDir = $this->state->get('list.direction', 'DESC');

        // Validate ordering column is in filter_fields
        if (!\in_array($orderCol, $this->filter_fields)) {
            $orderCol = 'a.created_on';
        }
        if (!\in_array(strtoupper($orderDir), ['ASC', 'DESC'])) {
            $orderDir = 'DESC';
        }

        if ($orderCol === 'invoice') {
            $query->order($db->quoteName('a.invoice_prefix') . ' ' . $orderDir)
                ->order(InvoiceHelper::invoiceNumberSql($db) . ' ' . $orderDir);
        } else {
            $query->order($db->quoteName($orderCol) . ' ' . $orderDir);
        }

        return $query;
    }

    /**
     * Build WHERE clause for order list query.
     */
    protected function buildWhereClause(QueryInterface $query): void
    {
        $db = $this->getDatabase();

        // Parent/child order filter
        $parentId = (int) $this->getState('filter.parent_id', 0);
        if ($parentId > 0) {
            $query->where($db->quoteName('a.parent_id') . ' = :parentId')
                ->bind(':parentId', $parentId, ParameterType::INTEGER);
        } else {
            $query->where($db->quoteName('a.order_type') . ' = ' . $db->quote('normal'));
        }

        // Order status filter (single value)
        $orderStateId = $this->getState('filter.order_state_id');
        if (is_numeric($orderStateId) && $orderStateId > 0) {
            $stateId = (int) $orderStateId;
            $query->where($db->quoteName('a.order_state_id') . ' = :orderStateId')
                ->bind(':orderStateId', $stateId, ParameterType::INTEGER);
        }

        // Multiple order statuses filter (array)
        $orderStatuses = $this->getState('filter.orderstatus', []);
        if (!empty($orderStatuses) && \is_array($orderStatuses)) {
            if (!\in_array('*', $orderStatuses)) {
                $statusIds = array_map('intval', $orderStatuses);
                $query->whereIn($db->quoteName('a.order_state_id'), $statusIds);
            }
        }

        // Payment type filter (exact match on plugin element name; array = any of)
        $paymentType = $this->getState('filter.payment_type');
        if (\is_array($paymentType)) {
            $paymentTypes = array_values(array_filter(array_map('strval', $paymentType)));

            if ($paymentTypes !== []) {
                $query->whereIn($db->quoteName('a.orderpayment_type'), $paymentTypes, ParameterType::STRING);
            }
        } elseif (!empty($paymentType)) {
            $query->where($db->quoteName('a.orderpayment_type') . ' = :paymentType')
                ->bind(':paymentType', $paymentType);
        }

        // Customer language filter. Orders written before a language tag was recorded
        // hold an empty string, so the sentinel selects those rather than leaving them
        // unreachable from the filter.
        $customerLanguage = (string) $this->getState('filter.customer_language', '');
        if ($customerLanguage !== '') {
            if ($customerLanguage === self::LANGUAGE_NOT_RECORDED) {
                $customerLanguage = '';
            }

            $query->where($db->quoteName('a.customer_language') . ' = :customerLanguage')
                ->bind(':customerLanguage', $customerLanguage);
        }

        // User ID filter
        $userId = (int) $this->getState('filter.user_id', 0);
        if ($userId > 0) {
            $query->where($db->quoteName('a.user_id') . ' = :userId')
                ->bind(':userId', $userId, ParameterType::INTEGER);
        }

        // Multiple users filter (export panel)
        $userIds = $this->getState('filter.user_ids', []);
        if (\is_array($userIds)) {
            $userIds = array_values(array_filter(array_map('intval', $userIds)));

            if ($userIds !== []) {
                $query->whereIn($db->quoteName('a.user_id'), $userIds);
            }
        }

        // Customer type filter - a guest checkout carries no Joomla user id
        $customerType = (string) $this->getState('filter.customer_type', '');

        if ($customerType === 'guest') {
            $query->where($db->quoteName('a.user_id') . ' = 0');
        } elseif ($customerType === 'registered') {
            $query->where($db->quoteName('a.user_id') . ' > 0');
        }

        // Token filter (for guest order lookup)
        $token = $this->getState('filter.token');
        if (!empty($token)) {
            $query->where($db->quoteName('a.token') . ' = :token')
                ->bind(':token', $token);
        }

        // User email filter
        $userEmail = $this->getState('filter.user_email');
        if (!empty($userEmail)) {
            $query->where($db->quoteName('a.user_email') . ' = :userEmail')
                ->bind(':userEmail', $userEmail);
        }

        // Date range: since
        $since = trim((string) $this->getState('filter.since', ''));
        if (!empty($since) && $since !== '0000-00-00' && $since !== '0000-00-00 00:00:00') {
            $sinceDate = $this->convertTimeToUtc($since);
            $query->where($db->quoteName('a.created_on') . ' >= :since')
                ->bind(':since', $sinceDate);
        }

        // Date range: until
        $until = trim((string) $this->getState('filter.until', ''));
        if (!empty($until) && $until !== '0000-00-00' && $until !== '0000-00-00 00:00:00') {
            // Date-only values (no time component) must include the entire day,
            // otherwise the <= bound excludes almost all of the "until" day.
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) === 1) {
                $until .= ' 23:59:59';
            }

            $untilDate = $this->convertTimeToUtc($until);
            $query->where($db->quoteName('a.created_on') . ' <= :until')
                ->bind(':until', $untilDate);
        }

        // No zero totals
        $noZero = (int) $this->getState('filter.nozero', 0);
        if ($noZero > 0) {
            $query->where($db->quoteName('a.order_total') . ' > 0');
        }

        // Invoice number range over the displayed number (InvoiceHelper::invoiceNumberSql()), split into
        // a stored-number branch and a primary-key branch so each can use its index.
        $fromInvoice = (int) $this->getState('filter.from_invoice', 0);
        $toInvoice   = (int) $this->getState('filter.to_invoice', 0);

        if ($fromInvoice > 0 || $toInvoice > 0) {
            $stored   = [$db->quoteName('a.invoice_number') . ' > 0'];
            $fallback = [$db->quoteName('a.invoice_number') . ' <= 0'];

            if ($fromInvoice > 0) {
                $stored[]   = $db->quoteName('a.invoice_number') . ' >= :fromInvoice';
                $fallback[] = $db->quoteName('a.j2commerce_order_id') . ' >= :fromInvoicePk';
                $query->bind(':fromInvoice', $fromInvoice, ParameterType::INTEGER)
                    ->bind(':fromInvoicePk', $fromInvoice, ParameterType::INTEGER);
            }

            if ($toInvoice > 0) {
                $stored[]   = $db->quoteName('a.invoice_number') . ' <= :toInvoice';
                $fallback[] = $db->quoteName('a.j2commerce_order_id') . ' <= :toInvoicePk';
                $query->bind(':toInvoice', $toInvoice, ParameterType::INTEGER)
                    ->bind(':toInvoicePk', $toInvoice, ParameterType::INTEGER);
            }

            $query->where('((' . implode(' AND ', $stored) . ') OR (' . implode(' AND ', $fallback) . '))');
        }

        // Coupon code filter
        $couponCode = $this->getState('filter.coupon_code');
        if (!empty($couponCode)) {
            $couponLike = '%' . $couponCode . '%';

            // EXISTS keeps the result set free of row duplication regardless of
            // how many discount rows an order carries.
            $couponSubQuery = $db->getQuery(true)
                ->select('1')
                ->from($db->quoteName('#__j2commerce_orderdiscounts', 'odx'))
                ->where([
                    $db->quoteName('odx.order_id') . ' = ' . $db->quoteName('a.order_id'),
                    $db->quoteName('odx.discount_type') . ' = ' . $db->quote('coupon'),
                    $db->quoteName('odx.discount_code') . ' LIKE :couponCode',
                ]);

            $query->where('EXISTS (' . (string) $couponSubQuery . ')')
                ->bind(':couponCode', $couponLike);
        }

        // Amount range: from
        $amountFrom = (float) $this->getState('filter.amount_from', 0);
        if ($amountFrom > 0) {
            $query->where($db->quoteName('a.order_total') . ' >= :amountFrom')
                ->bind(':amountFrom', $amountFrom);
        }

        // Amount range: to
        $amountTo = (float) $this->getState('filter.amount_to', 0);
        if ($amountTo > 0) {
            $query->where($db->quoteName('a.order_total') . ' <= :amountTo')
                ->bind(':amountTo', $amountTo);
        }

        // Order ID range: from
        $fromOrderId = (int) $this->getState('filter.from_j2commerce_order_id', 0);
        if ($fromOrderId > 0) {
            $query->where($db->quoteName('a.j2commerce_order_id') . ' >= :fromOrderId')
                ->bind(':fromOrderId', $fromOrderId, ParameterType::INTEGER);
        }

        // Order ID range: to
        $toOrderId = (int) $this->getState('filter.to_j2commerce_order_id', 0);
        if ($toOrderId > 0) {
            $query->where($db->quoteName('a.j2commerce_order_id') . ' <= :toOrderId')
                ->bind(':toOrderId', $toOrderId, ParameterType::INTEGER);
        }

        // Search filter
        $search = $this->getState('filter.search');
        if (!empty($search)) {
            $search = trim($search);

            // Check if search looks like an email
            if (filter_var($search, FILTER_VALIDATE_EMAIL) || str_contains($search, '@')) {
                $query->where($db->quoteName('a.user_email') . ' = :searchEmail')
                    ->bind(':searchEmail', $search);
            } else {
                $searchLike = '%' . $search . '%';
                $query->where(
                    '(' .
                    $db->quoteName('a.order_id') . ' LIKE :search1 OR ' .
                    $db->quoteName('a.j2commerce_order_id') . ' LIKE :search2 OR ' .
                    $db->quoteName('a.user_email') . ' LIKE :search3 OR ' .
                    $db->quoteName('os.orderstatus_name') . ' LIKE :search4 OR ' .
                    $db->quoteName('a.orderpayment_type') . ' LIKE :search5 OR ' .
                    'CONCAT(' . $db->quoteName('oi.billing_first_name') . ', ' . $db->quote(' ') . ', ' .
                    $db->quoteName('oi.billing_last_name') . ') LIKE :search6 OR ' .
                    $db->quoteName('oi.billing_first_name') . ' LIKE :search7 OR ' .
                    $db->quoteName('oi.billing_last_name') . ' LIKE :search8 OR ' .
                    'CONCAT(IFNULL(' . $db->quoteName('a.invoice_prefix') . ', ' . $db->quote('') . '), ' .
                    InvoiceHelper::invoiceNumberSql($db) . ') LIKE :search9 OR ' .
                    'EXISTS (SELECT 1 FROM ' . $db->quoteName('#__j2commerce_orderitems', 'oitem') .
                    ' LEFT JOIN ' . $db->quoteName('#__j2commerce_variants', 'v') .
                    ' ON ' . $db->quoteName('oitem.variant_id') . ' = ' . $db->quoteName('v.j2commerce_variant_id') .
                    ' WHERE ' . $db->quoteName('oitem.order_id') . ' = ' . $db->quoteName('a.order_id') .
                    ' AND (' .
                        $db->quoteName('oitem.orderitem_name') . ' LIKE :search10 OR ' .
                        $db->quoteName('oitem.orderitem_sku') . ' LIKE :search11 OR ' .
                        $db->quoteName('v.upc') . ' LIKE :search12' .
                    '))' .
                    ')'
                )
                    ->bind(':search1', $searchLike)
                    ->bind(':search2', $searchLike)
                    ->bind(':search3', $searchLike)
                    ->bind(':search4', $searchLike)
                    ->bind(':search5', $searchLike)
                    ->bind(':search6', $searchLike)
                    ->bind(':search7', $searchLike)
                    ->bind(':search8', $searchLike)
                    ->bind(':search9', $searchLike)
                    ->bind(':search10', $searchLike)
                    ->bind(':search11', $searchLike)
                    ->bind(':search12', $searchLike);
            }
        }
    }

    /**
     * Get total order count or sum based on current filters.
     *
     * @param   bool  $sum  If true, return sum of order_total instead of count.
     *
     * @return  float|int  Order count or sum.
     */
    public function getOrdersTotal(bool $sum = false): float|int
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true);

        if ($sum) {
            $query->select('SUM(' . $db->quoteName('a.order_total') . ')');
        } else {
            $query->select('COUNT(*)');
        }

        $query->from($db->quoteName('#__j2commerce_orders', 'a'));

        // Join tables needed for filters (orderinfos is 1:1 with orders; the
        // coupon filter uses an EXISTS subquery so no discounts join is needed).
        $query->join(
            'LEFT',
            $db->quoteName('#__j2commerce_orderinfos', 'oi') .
            ' ON ' . $db->quoteName('a.order_id') . ' = ' . $db->quoteName('oi.order_id') .
            $this->firstRowOn('oi', '#__j2commerce_orderinfos', 'j2commerce_orderinfo_id')
        );

        // The search predicate matches the status name, so this join is required too.
        $query->join(
            'LEFT',
            $db->quoteName('#__j2commerce_orderstatuses', 'os') .
            ' ON ' . $db->quoteName('a.order_state_id') . ' = ' . $db->quoteName('os.j2commerce_orderstatus_id')
        );

        $this->buildWhereClause($query);
        J2CommerceHelper::plugin()->event('BuildOrderListQuery', ['query' => $query, 'state' => $this->getState()]);

        $db->setQuery($query);

        return $sum ? (float) $db->loadResult() : (int) $db->loadResult();
    }

    /**
     * Override the current filter state with explicit export filter values.
     *
     * Resets every filter the list query understands (including ones not exposed
     * in the export panel) so a stale session-persisted list filter never bleeds
     * into an export run.
     *
     * @param   array<string, mixed>  $filters  Export filter values keyed by filter name.
     */
    public function setExportFilters(array $filters): void
    {
        // Trigger populateState() so the state Registry exists before overriding it.
        $this->getState('filter.search');

        $this->setState('filter.parent_id', 0);
        $this->setState('filter.orderstatus', []);
        $this->setState('filter.token', '');
        $this->setState('filter.user_email', '');
        $this->setState('filter.nozero', 0);
        $this->setState('filter.from_invoice', 0);
        $this->setState('filter.to_invoice', 0);
        $this->setState('filter.customer_language', '');
        $this->setState('filter.customer_type', '');

        $this->setState('filter.search', (string) ($filters['search'] ?? ''));
        $this->setState('filter.since', (string) ($filters['since'] ?? ''));
        $this->setState('filter.until', (string) ($filters['until'] ?? ''));
        $this->setState('filter.from_j2commerce_order_id', (int) ($filters['from_j2commerce_order_id'] ?? 0));
        $this->setState('filter.to_j2commerce_order_id', (int) ($filters['to_j2commerce_order_id'] ?? 0));
        $this->setState('filter.user_id', 0);
        $this->setState('filter.user_ids', array_values(array_filter(array_map('intval', (array) ($filters['user_ids'] ?? [])))));
        $this->setState('filter.amount_from', (float) ($filters['amount_from'] ?? 0));
        $this->setState('filter.amount_to', (float) ($filters['amount_to'] ?? 0));
        $this->setState('filter.payment_type', array_values(array_filter(array_map('strval', (array) ($filters['payment_type'] ?? [])))));
        $this->setState('filter.order_state_id', 0);
        $this->setState('filter.orderstatus', array_values(array_filter(array_map('intval', (array) ($filters['order_state_id'] ?? [])))));
        $this->setState('filter.coupon_code', (string) ($filters['coupon_code'] ?? ''));
    }

    /**
     * Get the varchar order_id (and int PK) of every order matching the current filters.
     *
     * Lightweight — only two scalar columns per row — so the full result set can be
     * held in memory even for large exports; row/detail data is fetched separately in chunks.
     *
     * @return  array<int, object>  Objects with j2commerce_order_id and order_id.
     */
    public function getExportOrderIds(): array
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('a.j2commerce_order_id'),
                $db->quoteName('a.order_id'),
            ])
            ->from($db->quoteName('#__j2commerce_orders', 'a'));

        $query->join(
            'LEFT',
            $db->quoteName('#__j2commerce_orderinfos', 'oi') .
            ' ON ' . $db->quoteName('a.order_id') . ' = ' . $db->quoteName('oi.order_id') .
            $this->firstRowOn('oi', '#__j2commerce_orderinfos', 'j2commerce_orderinfo_id')
        );

        // The search predicate matches the status name, so this join is required too.
        $query->join(
            'LEFT',
            $db->quoteName('#__j2commerce_orderstatuses', 'os') .
            ' ON ' . $db->quoteName('a.order_state_id') . ' = ' . $db->quoteName('os.j2commerce_orderstatus_id')
        );

        $this->buildWhereClause($query);
        J2CommerceHelper::plugin()->event('BuildOrderListQuery', ['query' => $query, 'state' => $this->getState()]);

        $query->order($db->quoteName('a.j2commerce_order_id') . ' ASC');

        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    /**
     * Get the highest per-order item count across the given orders.
     *
     * Runs a lightweight aggregate query (no item column payload) in chunks
     * to avoid oversized IN() clauses on large exports.
     *
     * @param   array<int, string>  $orderIds  Varchar order_id values.
     */
    public function getExportMaxItemCount(array $orderIds): int
    {
        if (empty($orderIds)) {
            return 0;
        }

        $db  = $this->getDatabase();
        $max = 0;

        foreach (array_chunk($orderIds, self::EXPORT_CHUNK_SIZE) as $chunk) {
            // Highest per-order count via ORDER BY ... LIMIT 1: avoids a derived
            // table, which would lose the whereIn() bound parameters.
            $query = $db->getQuery(true)
                ->select('COUNT(*) AS ' . $db->quoteName('item_count'))
                ->from($db->quoteName('#__j2commerce_orderitems'))
                ->whereIn($db->quoteName('order_id'), $chunk, ParameterType::STRING)
                ->group($db->quoteName('order_id'))
                ->order($db->quoteName('item_count') . ' DESC');

            $db->setQuery($query, 0, 1);
            $chunkMax = (int) $db->loadResult();

            if ($chunkMax > $max) {
                $max = $chunkMax;
            }
        }

        return $max;
    }

    /**
     * Get order + billing/shipping detail rows for the given order_id chunk in ONE query.
     *
     * @param   array<int, string>  $orderIds  Varchar order_id values (a single chunk).
     *
     * @return  array<string, object>  Keyed by order_id.
     */
    public function getExportOrderDetails(array $orderIds): array
    {
        if (empty($orderIds)) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true);

        $query->select([
            $db->quoteName('a.j2commerce_order_id'),
            $db->quoteName('a.order_id'),
            $db->quoteName('a.invoice_prefix'),
            $db->quoteName('a.created_on'),
            $db->quoteName('a.orderpayment_type'),
            $db->quoteName('a.order_subtotal'),
            $db->quoteName('a.order_shipping'),
            $db->quoteName('a.order_tax'),
            $db->quoteName('a.order_discount'),
            $db->quoteName('a.order_total'),
            $db->quoteName('a.currency_code'),
            $db->quoteName('a.user_email'),
            $db->quoteName('os.orderstatus_name'),
            $db->quoteName('ext.name', 'payment_plugin_name'),
            $db->quoteName('od.discount_code'),
            $db->quoteName('oi.billing_first_name'),
            $db->quoteName('oi.billing_last_name'),
            $db->quoteName('oi.billing_company'),
            $db->quoteName('oi.billing_phone_1'),
            $db->quoteName('oi.billing_address_1'),
            $db->quoteName('oi.billing_address_2'),
            $db->quoteName('oi.billing_city'),
            $db->quoteName('oi.billing_zone_name'),
            $db->quoteName('oi.billing_country_name'),
            $db->quoteName('oi.billing_zip'),
            $db->quoteName('oi.shipping_company'),
            $db->quoteName('oi.shipping_first_name'),
            $db->quoteName('oi.shipping_last_name'),
            $db->quoteName('oi.shipping_address_1'),
            $db->quoteName('oi.shipping_address_2'),
            $db->quoteName('oi.shipping_city'),
            $db->quoteName('oi.shipping_zone_name'),
            $db->quoteName('oi.shipping_country_name'),
            $db->quoteName('oi.shipping_zip'),
        ]);

        $query->select(
            'CONCAT(IFNULL(' . $db->quoteName('a.invoice_prefix') . ', ' . $db->quote('') . '), ' .
            InvoiceHelper::invoiceNumberSql($db) . ') AS ' . $db->quoteName('invoice')
        );

        $query->from($db->quoteName('#__j2commerce_orders', 'a'));

        $query->join(
            'LEFT',
            $db->quoteName('#__j2commerce_orderstatuses', 'os') .
            ' ON ' . $db->quoteName('a.order_state_id') . ' = ' . $db->quoteName('os.j2commerce_orderstatus_id')
        );

        $query->join(
            'LEFT',
            $db->quoteName('#__j2commerce_orderinfos', 'oi') .
            ' ON ' . $db->quoteName('a.order_id') . ' = ' . $db->quoteName('oi.order_id') .
            $this->firstRowOn('oi', '#__j2commerce_orderinfos', 'j2commerce_orderinfo_id')
        );

        $query->join(
            'LEFT',
            $db->quoteName('#__j2commerce_orderdiscounts', 'od') .
            ' ON ' . $db->quoteName('a.order_id') . ' = ' . $db->quoteName('od.order_id') .
            ' AND ' . $db->quoteName('od.discount_type') . ' = ' . $db->quote('coupon') .
            $this->firstRowOn('od', '#__j2commerce_orderdiscounts', 'j2commerce_orderdiscount_id', 'coupon')
        );

        $query->join(
            'LEFT',
            $db->quoteName('#__extensions', 'ext') .
            ' ON ' . $db->quoteName('ext.element') .
            ' = REPLACE(' . $db->quoteName('a.orderpayment_type') . ', ' . $db->quote('plg_j2commerce_') . ', ' . $db->quote('') . ')' .
            ' AND ' . $db->quoteName('ext.folder') . ' = ' . $db->quote('j2commerce') .
            ' AND ' . $db->quoteName('ext.type') . ' = ' . $db->quote('plugin')
        );

        $query->whereIn($db->quoteName('a.order_id'), $orderIds, ParameterType::STRING);

        $db->setQuery($query);

        return $db->loadObjectList('order_id') ?: [];
    }

    /**
     * Get order items for the given order_id chunk in ONE query, grouped by order_id.
     *
     * @param   array<int, string>  $orderIds  Varchar order_id values (a single chunk).
     *
     * @return  array<string, array<int, object>>  Item rows keyed by order_id.
     */
    public function getExportOrderItems(array $orderIds): array
    {
        if (empty($orderIds)) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('order_id'),
                $db->quoteName('orderitem_name'),
                $db->quoteName('orderitem_sku'),
                $db->quoteName('orderitem_price'),
                $db->quoteName('orderitem_quantity'),
                $db->quoteName('orderitem_finalprice'),
            ])
            ->from($db->quoteName('#__j2commerce_orderitems'))
            ->whereIn($db->quoteName('order_id'), $orderIds, ParameterType::STRING)
            ->order($db->quoteName('order_id') . ' ASC')
            ->order($db->quoteName('j2commerce_orderitem_id') . ' ASC');

        $db->setQuery($query);

        $grouped = [];
        foreach ($db->loadObjectList() ?: [] as $row) {
            $grouped[$row->order_id][] = $row;
        }

        return $grouped;
    }

    /**
     * Convert local datetime to UTC.
     */
    protected function convertTimeToUtc(string $datetime, string $format = 'Y-m-d H:i:s'): string
    {
        $tz   = Factory::getApplication()->get('offset', 'UTC');
        $date = Factory::getDate($datetime, $tz);
        $date->setTimezone(new \DateTimeZone('UTC'));

        return $date->format($format);
    }

    /**
     * Cancel unpaid orders that have exceeded the hold duration.
     *
     * Orders awaiting payment — the open and new lifecycle types — that haven't been
     * modified within the configured hold_stock duration will be cancelled. One that holds
     * an authorized or taken payment stays: its money waits for a capture, not for the shopper.
     *
     * @return  int  Number of orders cancelled.
     */
    public function cancelUnpaidOrders(): int
    {
        $params = ComponentHelper::getParams('com_j2commerce');

        $heldDuration     = (int) $params->get('hold_stock', 60);
        $inventoryEnabled = (int) $params->get('enable_inventory', 0);

        // Skip if hold stock is disabled or inventory management is off
        if ($heldDuration < 1 || $inventoryEnabled !== 1) {
            return 0;
        }

        // Resolved by lifecycle type: status ids are install-dependent, so a migrated store's
        // "pending" is whatever id the source store allocated. No mapped row means nothing is
        // held in an awaiting-payment state and there is nothing to sweep. (#2545)
        $unpaidStates = OrderStatusHelper::idsOfTypes(
            OrderStatusHelper::TYPE_OPEN,
            OrderStatusHelper::TYPE_NEW
        );

        // 0 = no unambiguous cancelled row to write; there is nothing this sweep could do,
        // so answer before paying for the orders query and the component boot below.
        $cancelledStatusId = OrderStatusHelper::idOfType(
            OrderStatusHelper::TYPE_CANCELLED,
            'J2COMMERCE_CANCELLED'
        );

        if (empty($unpaidStates) || $cancelledStatusId < 1) {
            return 0;
        }

        $db         = $this->getDatabase();
        $cutoffTime = Factory::getDate('-' . $heldDuration . ' minutes')->toSql();

        // Orders the payment rule parked and offline orders (paid later, on delivery or by transfer) wait
        // on Pending by design; the hold-expiry sweep only applies to a checkout that was abandoned.
        $orderType      = 'normal';
        $parkedMarker   = '%"' . PaymentRuleHelper::MARKER . '"%';
        $offlinePayment = ['payment_cash', 'payment_banktransfer', 'payment_moneyorder'];

        // Select the integer PK — updateOrderStatus() keys on j2commerce_order_id,
        // not the varchar order_id.
        $query = $db->getQuery(true)
            ->select($db->quoteName('j2commerce_order_id'))
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('modified_on') . ' < :cutoff')
            ->where($db->quoteName('order_type') . ' = :normal')
            ->whereIn($db->quoteName('order_state_id'), $unpaidStates)
            ->where('(' . $db->quoteName('order_params') . ' IS NULL OR ' . $db->quoteName('order_params') . ' NOT LIKE :parked)')
            ->whereNotIn($db->quoteName('orderpayment_type'), $offlinePayment, ParameterType::STRING)
            ->bind(':cutoff', $cutoffTime)
            ->bind(':normal', $orderType)
            ->bind(':parked', $parkedMarker);

        $db->setQuery($query);
        $unpaidOrders = $this->withoutHeldPayments(array_map('intval', $db->loadColumn()));

        if (empty($unpaidOrders)) {
            return 0;
        }

        /** @var OrderModel|null $orderModel */
        $orderModel = Factory::getApplication()
            ->bootComponent('com_j2commerce')
            ->getMVCFactory()
            ->createModel('Order', 'Administrator', ['ignore_request' => true]);

        if (!$orderModel) {
            return 0;
        }

        $comment        = Text::_('COM_J2COMMERCE_ORDER_HISTORY_ORDER_CANCELLED');
        $cancelledCount = 0;

        // Route through the model so the status-change event and order history fire
        // instead of a raw UPDATE. $notify stays false: this is an automated
        // hold-expiry sweep and emailing every shopper whose reservation lapsed
        // would surprise the merchant.
        foreach ($unpaidOrders as $orderId) {
            if ($orderModel->updateOrderStatus((int) $orderId, $cancelledStatusId, false, $comment)) {
                $cancelledCount++;
            }
        }

        return $cancelledCount;
    }

    /**
     * @param   int[]  $orderPks
     *
     * @return  int[]
     */
    private function withoutHeldPayments(array $orderPks): array
    {
        $unpaid = [];

        // In parts: a store can have a long backlog, and one query takes a limited number of values.
        foreach (array_chunk($orderPks, 1000) as $part) {
            $summaries = OrderPaymentHelper::summaryForMany($part);

            foreach ($part as $pk) {
                if (!isset($summaries[$pk]) || !self::holdsPayment($summaries[$pk])) {
                    $unpaid[] = $pk;
                }
            }
        }

        return $unpaid;
    }

    /** An abandoned order with nothing to pay reads as paid too, but holds no money and shows no payment evidence. */
    private static function holdsPayment(array $summary): bool
    {
        return $summary['net'] > 0.0
            || (\in_array($summary['evidence'], ['ledger', 'transaction_status'], true)
                && \in_array($summary['state'], [OrderPaymentHelper::STATE_AUTHORIZED, OrderPaymentHelper::STATE_PAID], true));
    }

    public function getPendingCount(): int
    {
        $pendingStates = OrderStatusHelper::idsOfType(OrderStatusHelper::TYPE_OPEN);

        if (empty($pendingStates)) {
            return 0;
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_orders'))
            ->whereIn($db->quoteName('order_state_id'), $pendingStates);

        return (int) $db->setQuery($query)->loadResult();
    }

    /** Join guard for a child table whose order_id is not unique: keeps only the lowest-id row per order. */
    private function firstRowOn(string $alias, string $table, string $key, string $discountType = ''): string
    {
        $db  = $this->getDatabase();
        $sql = ' AND ' . $db->quoteName($alias . '.' . $key) . ' = (SELECT MIN(' . $db->quoteName($alias . '_first.' . $key) . ')'
            . ' FROM ' . $db->quoteName($table, $alias . '_first')
            . ' WHERE ' . $db->quoteName($alias . '_first.order_id') . ' = ' . $db->quoteName('a.order_id');

        if ($discountType !== '') {
            $sql .= ' AND ' . $db->quoteName($alias . '_first.discount_type') . ' = ' . $db->quote($discountType);
        }

        return $sql . ')';
    }
}
