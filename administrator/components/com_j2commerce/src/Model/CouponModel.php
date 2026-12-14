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

use J2Commerce\Component\J2commerce\Administrator\Exception\CouponRejection;
use J2Commerce\Component\J2commerce\Administrator\Helper\CartHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\CartOrder;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderStatusHelper;
use J2Commerce\Component\J2commerce\Administrator\Table\CouponTable;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Table\Table;
use Joomla\Database\ParameterType;
use Joomla\String\StringHelper;

/**
 * Coupon item model class.
 *
 * @since  6.0.6
 */
class CouponModel extends AdminModel
{
    /**
     * The type alias for this content type.
     *
     * @var    string
     * @since  6.0.6
     */
    public $typeAlias = 'com_j2commerce.coupon';

    /**
     * The prefix to use with controller messages.
     *
     * @var    string
     * @since  6.0.6
     */
    protected $text_prefix = 'COM_J2COMMERCE_COUPON';

    /**
     * The coupon object for validation
     *
     * @var    object|null
     * @since  6.0.6
     */
    public $coupon = null;

    /**
     * Limit usage to X items
     *
     * @var    string
     * @since  6.0.6
     */
    public $limit_usage_to_x_items = '';

    /**
     * The coupon code from session/cart
     *
     * @var    string
     * @since  6.0.6
     */
    public string $code = '';

    /**
     * Method to auto-populate the model state.
     *
     * CRITICAL: This override is required because the parent AdminModel::populateState()
     * looks for a URL parameter named after the table's primary key (j2commerce_coupon_id),
     * but Joomla's standard convention uses 'id' as the URL parameter.
     *
     * Also supports j2commerce_coupon_id for history layout URLs.
     *
     * @return  void
     *
     * @since   6.0.6
     */
    protected function populateState(): void
    {
        $app = Factory::getApplication();

        // Check for 'id' first (standard Joomla), then 'j2commerce_coupon_id' (for history links)
        $pk = $app->getInput()->getInt('id', 0);

        if ($pk === 0) {
            $pk = $app->getInput()->getInt('j2commerce_coupon_id', 0);
        }

        $this->setState($this->getName() . '.id', $pk);

        $params = ComponentHelper::getParams('com_j2commerce');
        $this->setState('params', $params);
    }

    /**
     * Method to get the record form.
     *
     * @param   array    $data      Data for the form.
     * @param   boolean  $loadData  True if the form is to load its own data (default case), false if not.
     *
     * @return  Form|false  A Form object on success, false on failure
     *
     * @since   6.0.6
     */
    public function getForm($data = [], $loadData = true): Form|false
    {
        $form = $this->loadForm('com_j2commerce.coupon', 'coupon', ['control' => 'jform', 'load_data' => $loadData]);

        if (empty($form)) {
            return false;
        }

        // Modify the form based on access controls
        if (!$this->canEditState((object) $data)) {
            $form->setFieldAttribute('ordering', 'disabled', 'true');
            $form->setFieldAttribute('enabled', 'disabled', 'true');
            $form->setFieldAttribute('ordering', 'filter', 'unset');
            $form->setFieldAttribute('enabled', 'filter', 'unset');
        }

        return $form;
    }

    /**
     * Method to get a table object.
     *
     * @param   string  $name     The table name. Optional.
     * @param   string  $prefix   The class prefix. Optional.
     * @param   array   $options  Configuration array for model. Optional.
     *
     * @return  Table  A Table object
     *
     * @since   6.0.6
     */
    public function getTable($name = 'Coupon', $prefix = 'Administrator', $options = []): Table
    {
        return parent::getTable($name, $prefix, $options);
    }

    /**
     * Method to get the data that should be injected in the form.
     *
     * @return  mixed  The data for the form.
     *
     * @since   6.0.6
     */
    protected function loadFormData(): mixed
    {
        $app  = Factory::getApplication();
        $data = $app->getUserState('com_j2commerce.edit.coupon.data', []);

        if (empty($data)) {
            $data = $this->getItem();

            // Prime some default values for new records
            // Note: $data is a stdClass from getItem(), so use property assignment, not set()
            if ($this->getState($this->getName() . '.id') == 0) {
                $data->enabled = $app->getInput()->getInt('enabled', 1);
            }
        }

        // A multiple list field preselects from an array, not from the stored comma-separated string.
        if (\is_object($data) && \is_string($data->brand_ids ?? null)) {
            $data->brand_ids = array_values(array_filter(explode(',', $data->brand_ids)));
        }

        $this->preprocessData('com_j2commerce.coupon', $data);

        return $data;
    }

    /**
     * Method to get a single record.
     *
     * @param   integer  $pk  The id of the primary key.
     *
     * @return  mixed  Object on success, false on failure.
     *
     * @since   6.0.6
     */
    public function getItem($pk = null): mixed
    {
        if ($pk === null) {
            $pk = $this->getState($this->getName() . '.id');
        }

        if ($item = parent::getItem($pk)) {
            // Handle string fields that might be null
            $stringFields = ['users', 'mycategory', 'brand_ids', 'products', 'user_group', 'product_category'];
            foreach ($stringFields as $field) {
                if (isset($item->$field)) {
                    $item->$field = \is_string($item->$field) ? $item->$field : '';
                }
            }

            // Ensure date fields are properly formatted
            if (isset($item->valid_from) && ($item->valid_from === '0000-00-00 00:00:00' || $item->valid_from === null)) {
                $item->valid_from = '';
            }

            if (isset($item->valid_to) && ($item->valid_to === '0000-00-00 00:00:00' || $item->valid_to === null)) {
                $item->valid_to = '';
            }

            // The form shows its default for a name it does not offer, and the next save would store that default.
            $item->value_type = CouponTable::EARLIER_TYPES[$item->value_type ?? ''] ?? $item->value_type ?? 'fixed_cart';
        }

        return $item;
    }

    /**
     * Initialize coupon from session/cart.
     *
     * Loads the coupon code from session/cart and populates
     * the $coupon property with the coupon data. This method
     * MUST be called before any validation methods.
     *
     * @return  bool  True if coupon was initialized, false if no coupon.
     *
     * @since   6.0.6
     */
    public function init(): bool
    {
        // Get coupon code from session/cart
        $this->code = $this->getCouponFromCart();

        if (empty($this->code)) {
            return false;
        }

        static $couponsets = [];

        if (!isset($couponsets[$this->code])) {
            $coupon                  = $this->getCouponByCode($this->code);
            $couponsets[$this->code] = $coupon;
        }

        $this->coupon = $couponsets[$this->code];

        if (isset($this->coupon->max_quantity)) {
            $this->limit_usage_to_x_items = (string) $this->coupon->max_quantity;
        }

        return true;
    }

    /**
     * Get coupon code from cart or session.
     *
     * First checks the cart table for cart_coupon, then falls back to session.
     *
     * @return  string  The coupon code or empty string.
     *
     * @since   6.0.6
     */
    protected function getCouponFromCart(): string
    {
        $app     = Factory::getApplication();
        $session = $app->getSession();

        try {
            // Get the CartModel via MVC Factory
            /** @var CartModel $cartModel */
            $cartModel = $app->bootComponent('com_j2commerce')
                ->getMVCFactory()
                ->createModel('Cart', 'Administrator', ['ignore_request' => true]);

            if ($cartModel) {
                $cart = $cartModel->getCart(0, false);

                if (isset($cart->cart_coupon) && !empty($cart->cart_coupon)) {
                    // Sync cart coupon to session
                    $session->set('coupon', $cart->cart_coupon, 'j2commerce');

                    return $cart->cart_coupon;
                }
            }
        } catch (\Exception $e) {
            // Fall through to session
        }

        return $session->get('coupon', '', 'j2commerce');
    }

    /**
     * Prepare and sanitize the table before saving.
     *
     * @param   Table  $table  The Table object.
     *
     * @return  void
     *
     * @since   6.0.6
     */
    protected function prepareTable($table): void
    {
        // Trim coupon name
        if (!empty($table->coupon_name)) {
            $table->coupon_name = trim($table->coupon_name);
        }

        // Trim and uppercase coupon code
        if (!empty($table->coupon_code)) {
            $table->coupon_code = strtoupper(trim($table->coupon_code));
        }

        // Ensure value is numeric
        if (empty($table->value) || !is_numeric($table->value)) {
            $table->value = 0;
        }

        // The form's user_utc filter has already converted both dates to UTC, so only
        // the empty/null-date normalisation is left to do here.
        $nullDate = $this->getDatabase()->getNullDate();

        if (empty($table->valid_from) || $table->valid_from === $nullDate) {
            $table->valid_from = null;
        }

        if (empty($table->valid_to) || $table->valid_to === $nullDate) {
            $table->valid_to = null;
        }
    }

    /**
     * Method to save the form data.
     *
     * @param   array  $data  The form data.
     *
     * @return  boolean  True on success, False on error.
     *
     * @since   6.0.6
     */
    public function save($data): bool
    {
        $data['coupon_code'] = strtoupper(trim($data['coupon_code'] ?? ''));

        // Map published to enabled if set
        if (isset($data['published'])) {
            $data['enabled'] = $data['published'];
            unset($data['published']);
        }

        // Ensure numeric fields are properly formatted
        if (isset($data['value'])) {
            $data['value'] = (float) $data['value'];
        }

        if (isset($data['max_value'])) {
            $data['max_value'] = (string) $data['max_value'];
        }

        if (isset($data['min_subtotal'])) {
            $data['min_subtotal'] = (string) $data['min_subtotal'];
        }

        // Handle checkbox fields
        $data['free_shipping'] = isset($data['free_shipping']) ? (int) $data['free_shipping'] : 0;
        $data['logged']        = isset($data['logged']) ? (int) $data['logged'] : 0;

        // Handle integer fields
        $data['max_uses']          = isset($data['max_uses']) ? (int) $data['max_uses'] : 0;
        $data['max_customer_uses'] = isset($data['max_customer_uses']) ? (int) $data['max_customer_uses'] : 0;

        // Blank means every unit; an empty string would not fit the integer column.
        if (\array_key_exists('max_quantity', $data)) {
            $data['max_quantity'] = max(0, (int) $data['max_quantity']);
        }

        // Handle date fields
        if (isset($data['valid_from']) && empty($data['valid_from'])) {
            $data['valid_from'] = null;
        }

        if (isset($data['valid_to']) && empty($data['valid_to'])) {
            $data['valid_to'] = null;
        }

        if (isset($data['valid_from']) && ($data['valid_from'] !== null) && isset($data['valid_to']) && ($data['valid_to'] !== null) && ($data['valid_from'] >= $data['valid_to'])) {
            $this->setError(Text::_("COM_J2COMMERCE_COUPON_VALID_FROM_DATE_GREATER_THAN_VALID_TO_DATE"));
            return false;
        }

        // Set default value_type if not provided
        if (!isset($data['value_type']) || empty($data['value_type'])) {
            $data['value_type'] = 'fixed_cart';
        }

        // Include the content plugins for the on save events
        PluginHelper::importPlugin('content');

        // Handle save2copy
        $app = Factory::getApplication();
        if ($app->getInput()->get('task') === 'save2copy') {
            $origTable = clone $this->getTable();
            $origTable->load($app->getInput()->getInt('id'));

            if ($data['coupon_name'] === $origTable->coupon_name) {
                [$name]              = $this->generateNewTitle(null, null, $data['coupon_name']);
                $data['coupon_name'] = $name;
            }

            if ($data['coupon_code'] === $origTable->coupon_code) {
                $data['coupon_code'] = $this->generateNewCouponCode($data['coupon_code']);
            }

            $data['enabled'] = 0;
        }

        return parent::save($data);
    }

    /**
     * Method to change the published state of one or more records.
     *
     * @param   array    &$pks   A list of the primary keys to change.
     * @param   integer  $value  The value of the published state.
     *
     * @return  boolean  True on success.
     *
     * @since   6.0.6
     */
    public function publish(&$pks, $value = 1): bool
    {
        PluginHelper::importPlugin('content');

        return parent::publish($pks, $value);
    }

    /**
     * Method to duplicate one or more records.
     *
     * @param   array  $pks  A list of the primary keys to duplicate.
     *
     * @return  boolean  True on success, false on failure.
     *
     * @since   6.0.6
     */
    public function duplicate(array &$pks): bool
    {
        $user = $this->getCurrentUser();

        if (!$user->authorise('core.create', 'com_j2commerce')) {
            throw new \Exception(Text::_('JERROR_CORE_CREATE_NOT_PERMITTED'));
        }

        $table = $this->getTable();

        foreach ($pks as $pk) {
            if ($table->load($pk, true)) {
                $table->j2commerce_coupon_id = 0;
                $table->enabled              = 0;

                [$name]             = $this->generateNewTitle(null, null, $table->coupon_name);
                $table->coupon_name = $name;

                $table->coupon_code = $this->generateNewCouponCode($table->coupon_code);

                if (!$table->check() || !$table->store()) {
                    throw new \Exception($table->getError());
                }
            } else {
                throw new \Exception($table->getError());
            }
        }

        $this->cleanCache();

        return true;
    }

    /**
     * Method to generate a new coupon name.
     *
     * @param   integer|null  $categoryId  The id of the category (unused but required for parent signature).
     * @param   string|null   $alias       The alias (unused but required for parent signature).
     * @param   string        $title       The title.
     *
     * @return  array  Contains the modified title and alias.
     *
     * @since   6.0.6
     */
    protected function generateNewTitle($categoryId, $alias, $title): array
    {
        $table = $this->getTable();

        while ($table->load(['coupon_name' => $title])) {
            $title = StringHelper::increment($title);
        }

        return [$title, $alias];
    }

    /**
     * Method to generate a new coupon code.
     *
     * @param   string  $couponCode  The original coupon code.
     *
     * @return  string  The new coupon code.
     *
     * @since   6.0.6
     */
    protected function generateNewCouponCode(string $couponCode): string
    {
        $table   = $this->getTable();
        $newCode = $couponCode;
        $i       = 1;

        while ($table->load(['coupon_code' => $newCode])) {
            $newCode = $couponCode . '_' . $i;
            $i++;
            $table->reset();
        }

        return $newCode;
    }

    /**
     * Get detailed coupon usage history for display.
     *
     * Returns order details for all orders that used this coupon,
     * including order information, customer email, and discount amount.
     *
     * @param   int  $couponId  The coupon ID. Defaults to current item.
     *
     * @return  array  Array of order objects with usage details.
     *
     * @since   6.0.6
     */
    public function getCouponUsageDetails(int $couponId = 0): array
    {
        if ($couponId === 0) {
            $couponId = (int) $this->getState($this->getName() . '.id');
        }

        if ($couponId === 0) {
            return [];
        }

        // Keep orders the shopper never completed out of the report. Resolved by lifecycle
        // type, not by id: ids are install-dependent. Nothing mapped to it means there is
        // nothing to exclude, so the predicate is dropped rather than emitted empty. (#2545)
        $newStates = OrderStatusHelper::idsOfType(OrderStatusHelper::TYPE_NEW);

        $db    = $this->getDatabase();
        $query = $db->getQuery(true);

        $query->select([
                $db->quoteName('o.j2commerce_order_id'),
                $db->quoteName('o.order_id'),
                $db->quoteName('o.invoice_prefix'),
                $db->quoteName('o.invoice_number'),
                $db->quoteName('o.user_email'),
                $db->quoteName('o.created_on'),
                $db->quoteName('od.discount_amount', 'total'),
                $db->quoteName('od.discount_code'),
            ])
            ->from($db->quoteName('#__j2commerce_orderdiscounts', 'od'))
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_orders', 'o') . ' ON ' . $db->quoteName('od.order_id') . ' = ' . $db->quoteName('o.order_id')
            )
            ->where($db->quoteName('od.discount_entity_id') . ' = :couponId')
            ->where($db->quoteName('od.discount_type') . ' = ' . $db->quote('coupon'))
            ->order($db->quoteName('o.created_on') . ' DESC')
            ->bind(':couponId', $couponId, ParameterType::INTEGER);

        if ($newStates) {
            $query->whereNotIn($db->quoteName('o.order_state_id'), $newStates);
        }

        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    /**
     * Get coupon usage count.
     *
     * @param   int     $couponId        The coupon ID.
     * @param   string  $userId          Optional user ID to filter.
     * @param   string  $currentOrderId  Order being checked out, excluded from the count.
     *
     * @return  int  The number of times the coupon has been used.
     *
     * @since   6.0.6
     */
    public function getCouponHistory(int $couponId, string $userId = '', string $currentOrderId = ''): int
    {
        static $history = [];

        $cacheKey = $userId . '|' . $currentOrderId;

        if (!isset($history[$couponId][$cacheKey])) {
            $db    = $this->getDatabase();
            $query = $db->getQuery(true);

            $query->select('COUNT(*) AS total')
                ->from($db->quoteName('#__j2commerce_orderdiscounts', 'od'))
                ->join('LEFT', $db->quoteName('#__j2commerce_orders', 'o') . ' ON od.order_id = o.order_id')
                ->where($db->quoteName('od.discount_entity_id') . ' = :couponId')
                ->where($db->quoteName('od.discount_type') . ' = ' . $db->quote('coupon'))
                ->bind(':couponId', $couponId, ParameterType::INTEGER);

            // No placed set to narrow by: count every redemption rather than emitting an
            // empty IN (), which MySQL rejects and isValid() would turn into every coupon
            // being refused. Counting failed and abandoned attempts too can still decline a
            // shopper early against max_customer_uses, so this is the lesser of two wrongs on
            // a store that has had the classifications stripped, not a correct reading. (#2545)
            if ($placedStates = $this->getPlacedOrderStates()) {
                $query->whereIn($db->quoteName('o.order_state_id'), $placedStates);
            }

            if ($currentOrderId !== '') {
                $query->where($db->quoteName('od.order_id') . ' != :currentOrderId')
                    ->bind(':currentOrderId', $currentOrderId);
            }

            if (!empty($userId)) {
                $userIdInt = (int) $userId;
                $query->where($db->quoteName('od.user_id') . ' = :userId')
                    ->bind(':userId', $userIdInt, ParameterType::INTEGER);
            }

            $db->setQuery($query);
            $history[$couponId][$cacheKey] = (int) $db->loadResult();
        }

        return $history[$couponId][$cacheKey];
    }

    /**
     * Order states that count as a real redemption. Mirrors the clear_cart_states config
     * so a Failed, New or Cancelled attempt never consumes a shopper's budget.
     *
     * Can be empty, on a store where the merchant set no clear_cart_states and no row
     * carries a placed classification — both callers drop the predicate in that case. A
     * placed status left unclassified is likewise invisible here, so it does not add to
     * the count; the installer classifies the core rows, so that takes a deliberate blanking.
     */
    private function getPlacedOrderStates(): array
    {
        $states = array_values(array_filter(array_map('intval', (array) J2CommerceHelper::config()->get('clear_cart_states', []))));

        return $states ?: OrderStatusHelper::idsOfTypes(...OrderStatusHelper::PLACED_TYPES);
    }

    /**
     * Count prior coupon uses across orders placed with a given email address
     * (guest enforcement for max_customer_uses).
     *
     * @param   int     $couponId        The coupon ID.
     * @param   string  $email           Lower-cased customer email.
     * @param   string  $currentOrderId  Order being checked out, excluded from the count.
     *
     * @return  int  The number of times the coupon has been used with this email.
     *
     * @since   6.3.0
     */
    public function getCouponHistoryByEmail(int $couponId, string $email, string $currentOrderId = ''): int
    {
        static $history = [];

        $cacheKey = $email . '|' . $currentOrderId;

        if (!isset($history[$couponId][$cacheKey])) {
            $db    = $this->getDatabase();
            $query = $db->getQuery(true);

            $query->select('COUNT(*) AS total')
                ->from($db->quoteName('#__j2commerce_orderdiscounts', 'od'))
                ->join('LEFT', $db->quoteName('#__j2commerce_orders', 'o') . ' ON od.order_id = o.order_id')
                ->where($db->quoteName('od.discount_entity_id') . ' = :couponId')
                ->where($db->quoteName('od.discount_type') . ' = ' . $db->quote('coupon'))
                ->where('LOWER(' . $db->quoteName('od.discount_customer_email') . ') = :email')
                ->bind(':couponId', $couponId, ParameterType::INTEGER)
                ->bind(':email', $email);

            // Empty placed set: see getCouponHistory(). (#2545)
            if ($placedStates = $this->getPlacedOrderStates()) {
                $query->whereIn($db->quoteName('o.order_state_id'), $placedStates);
            }

            if ($currentOrderId !== '') {
                $query->where($db->quoteName('od.order_id') . ' != :currentOrderId')
                    ->bind(':currentOrderId', $currentOrderId);
            }

            $db->setQuery($query);
            $history[$couponId][$cacheKey] = (int) $db->loadResult();
        }

        return $history[$couponId][$cacheKey];
    }

    /**
     * Check if coupon is valid for an order.
     *
     * @param   object  $order  The order object.
     *
     * @return  bool  True if valid.
     *
     * @since   6.0.6
     */
    public function isValid(object $order): bool
    {
        try {
            // Trigger before validation plugin event
            $app = Factory::getApplication();
            PluginHelper::importPlugin('j2commerce');

            $couponStatus = false;
            J2CommerceHelper::plugin()->event('BeforeCouponIsValid', [$this, $order, &$couponStatus]);

            if ($couponStatus) {
                return true;
            }

            $this->validateEnabled();
            $this->validateExists();
            $this->validateUsageLimit($order);
            $this->validateUserLogged();
            $this->validateUsers();
            $this->validateUserGroup();
            $this->validateUserUsageLimit($order);
            $this->validateExpiryDate();
            $this->validateMinimumAmount($order);
            $this->validateProductIds();

            // Trigger validation plugin event - allow plugins to run their own validation
            $results = J2CommerceHelper::plugin()->eventWithArray('CouponIsValid', [$this, $order]);

            if (\in_array(false, $results, true)) {
                throw new CouponRejection(Text::_('COM_J2COMMERCE_COUPON_NOT_APPLICABLE'));
            }
        } catch (CouponRejection $e) {
            // A rejection this model raised itself — nothing else can throw this type — so
            // the message is one of its own constants naming the shopper's coupon.
            Log::add(\sprintf('Coupon "%s" rejected: %s', $this->coupon->coupon_code ?? '', $e->getMessage()), Log::INFO, 'com_j2commerce');

            $this->setError($e->getMessage());
            Factory::getApplication()->enqueueMessage($e->getMessage(), 'warning');
            $this->removeCoupon();

            return false;
        } catch (\Throwable $e) {
            // Anything else came from a query, a date parse or a subscriber, and carries text
            // this model cannot vouch for. \Throwable rather than \Exception: a non-scalar
            // valid_from/valid_to raises a TypeError, which is still a refused coupon.
            Log::add('Coupon validation failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            $generic = Text::_('COM_J2COMMERCE_COUPON_NOT_VALID');
            $this->setError($generic);
            Factory::getApplication()->enqueueMessage($generic, 'warning');
            $this->removeCoupon();

            return false;
        }

        return true;
    }

    /**
     * Check if coupon is valid for admin.
     *
     * @param   object  $order  The order object.
     *
     * @return  bool  True if valid.
     *
     * @since   6.0.6
     */
    public function isAdminValid(object $order): bool
    {
        try {
            $this->validateEnabled();
            $this->validateExists();
            $this->validateExpiryDate();
            $this->validateMinimumAmount($order);
            $this->validateAdminProductIds($order);

            $results = J2CommerceHelper::plugin()->eventWithArray('CouponIsValid', [$this, $order]);
            if (\in_array(false, $results, true)) {
                throw new CouponRejection(Text::_('COM_J2COMMERCE_COUPON_NOT_APPLICABLE'));
            }
        } catch (CouponRejection $e) {
            Log::add(\sprintf('Coupon "%s" rejected: %s', $this->coupon->coupon_code ?? '', $e->getMessage()), Log::INFO, 'com_j2commerce');

            $this->setError($e->getMessage());
            Factory::getApplication()->enqueueMessage($e->getMessage(), 'warning');
            $this->removeCoupon();

            return false;
        } catch (\Throwable $e) {
            Log::add('Coupon validation failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            $generic = Text::_('COM_J2COMMERCE_COUPON_NOT_VALID');
            $this->setError($generic);
            Factory::getApplication()->enqueueMessage($generic, 'warning');
            $this->removeCoupon();

            return false;
        }

        return true;
    }

    /**
     * Check if coupon is valid for cart.
     *
     * @return  bool  True if valid for cart.
     *
     * @since   6.0.6
     */
    public function isValidForCart(): bool
    {
        return $this->isType(['fixed_cart', 'percentage_cart']);
    }

    /**
     * Check if coupon is valid for a product.
     *
     * @param   object  $product  The product object.
     *
     * @return  bool  True if valid for product.
     *
     * @since   6.0.6
     */
    public function isValidForProduct(object $product): bool
    {
        if (!$this->isType(['fixed_product', 'percentage_product'])) {
            return false;
        }

        $valid            = false;
        $couponProducts   = $this->getSelectedProducts();
        $couponCategories = [];
        $brands           = [];

        if (!empty($this->coupon->product_category)) {
            $couponCategories = explode(',', $this->coupon->product_category);
        }

        if (!empty($this->coupon->brand_ids)) {
            $brands = explode(',', $this->coupon->brand_ids);
        }

        // No restrictions - all items discounted
        if (!\count($couponCategories) && !\count($couponProducts) && !\count($brands)) {
            return true;
        }

        // Check products
        if (\count($couponProducts) > 0) {
            if (\in_array($product->product_id, $couponProducts)) {
                $valid = true;
            }
        }

        // Check categories
        if (\count($couponCategories) > 0 && isset($product->product_source) && $product->product_source === 'com_content') {
            $db    = $this->getDatabase();
            $query = $db->getQuery(true);
            $query->select('catid')
                ->from($db->quoteName('#__content'))
                ->where($db->quoteName('id') . ' = :sourceId')
                ->bind(':sourceId', $product->product_source_id, ParameterType::INTEGER);
            $db->setQuery($query);
            $catId = $db->loadResult();

            if ($catId && \in_array($catId, $couponCategories)) {
                $valid = true;
            }
        }

        // Check brands
        if (\count($brands) > 0) {
            $manufacturerId = $product->cartitem->manufacturer_id ?? '';
            if (!empty($manufacturerId) && \in_array($manufacturerId, $brands)) {
                $valid = true;
            }
        }

        return $valid;
    }

    /**
     * Validate coupon is enabled in config.
     *
     * @return  void
     *
     * @throws  CouponRejection
     * @since   6.0.6
     */
    private function validateEnabled(): void
    {
        $params = ComponentHelper::getParams('com_j2commerce');

        if ($params->get('enable_coupon', 0) == 0) {
            throw new CouponRejection(Text::_('COM_J2COMMERCE_COUPON_NOT_EXIST'));
        }
    }

    /**
     * Validate coupon exists.
     *
     * @return  void
     *
     * @throws  CouponRejection
     * @since   6.0.6
     */
    private function validateExists(): void
    {
        if (!$this->coupon) {
            throw new CouponRejection(Text::_('COM_J2COMMERCE_COUPON_NOT_EXIST'));
        }
    }

    /**
     * Validate coupon usage limit.
     *
     * @param   object  $order  The order being checked out.
     *
     * @return  void
     *
     * @throws  CouponRejection
     * @since   6.0.6
     */
    private function validateUsageLimit(object $order): void
    {
        $total = $this->getCouponHistory($this->coupon->j2commerce_coupon_id, '', (string) ($order->order_id ?? ''));

        if ($this->coupon->max_uses > 0 && ($total >= $this->coupon->max_uses)) {
            throw new CouponRejection(Text::_('COM_J2COMMERCE_COUPON_USAGE_LIMIT_REACHED'));
        }
    }

    /**
     * Validate user is logged in if required.
     *
     * @return  void
     *
     * @throws  CouponRejection
     * @since   6.0.6
     */
    private function validateUserLogged(): void
    {
        $user = Factory::getApplication()->getIdentity();

        if ($this->coupon->logged && !$user->id) {
            throw new CouponRejection(Text::_('COM_J2COMMERCE_COUPON_LOGIN_REQUIRED'));
        }
    }

    /**
     * Validate user is allowed to use coupon.
     *
     * @return  void
     *
     * @throws  CouponRejection
     * @since   6.0.6
     */
    private function validateUsers(): void
    {
        $user = Factory::getApplication()->getIdentity();

        if (!empty($this->coupon->users)) {
            if ($user->id <= 0) {
                throw new CouponRejection(Text::_('COM_J2COMMERCE_COUPON_NOT_APPLICABLE'));
            }

            $users = explode(',', $this->coupon->users);

            if (\count($users) && !\in_array($user->id, $users)) {
                throw new CouponRejection(Text::_('COM_J2COMMERCE_COUPON_NOT_APPLICABLE'));
            }
        }
    }

    /**
     * Validate user group.
     *
     * @return  void
     *
     * @throws  CouponRejection
     * @since   6.0.6
     */
    private function validateUserGroup(): void
    {
        $user = Factory::getApplication()->getIdentity();

        if (empty($this->coupon->user_group)) {
            return;
        }

        // A guest has no direct groups; its authorised groups (Public + Guest) let a coupon aimed at those still apply.
        $userGroups    = $user->guest ? $user->getAuthorisedGroups() : (array) $user->groups;
        $allowedGroups = array_map('intval', explode(',', $this->coupon->user_group));

        if (!array_intersect($allowedGroups, array_map('intval', $userGroups))) {
            throw new CouponRejection(Text::_('COM_J2COMMERCE_COUPON_NOT_APPLICABLE'));
        }
    }

    /**
     * Validate user usage limit.
     *
     * @return  void
     *
     * @throws  CouponRejection
     * @since   6.0.6
     */
    private function validateUserUsageLimit(object $order): void
    {
        $user    = Factory::getApplication()->getIdentity();
        $maxUses = (int) $this->coupon->max_customer_uses;

        // The shopper's own in-flight order already carries this coupon's discount row, so
        // it must not count against them when a declined card sends them round again.
        $currentOrderId = (string) ($order->order_id ?? '');

        if ($user->id) {
            if ($maxUses > 0
                && $this->getCouponHistory($this->coupon->j2commerce_coupon_id, (string) $user->id, $currentOrderId) >= $maxUses) {
                throw new CouponRejection(Text::_('COM_J2COMMERCE_COUPON_USER_USAGE_LIMIT_REACHED'));
            }

            // The account id only counts redemptions made while signed in, so a
            // shopper who redeemed as a guest and then registered would be handed a
            // second budget. Count the account's own address as well — same customer
            // by every identifier the store holds. The two counts overlap on signed-in
            // orders, so they are compared separately rather than summed.
            $accountEmail = $order instanceof CartOrder
                ? $order->resolveCheckoutEmail()
                : (string) ($user->email ?? '');
            $accountEmail = strtolower(trim($accountEmail));

            if ($maxUses > 0 && $accountEmail !== ''
                && $this->getCouponHistoryByEmail($this->coupon->j2commerce_coupon_id, $accountEmail, $currentOrderId) >= $maxUses) {
                throw new CouponRejection(Text::_('COM_J2COMMERCE_COUPON_USER_USAGE_LIMIT_REACHED'));
            }

            return;
        }

        // Guests: no identity, so count prior uses by checkout email, resolved through the
        // same helper saveOrder() uses. A cart-page application arrives as a bare stdClass
        // with no email yet and stays provisional until the CartOrder is built at confirm.
        // Accepted limit: the address is self-asserted, so a guest who types a different one
        // starts a fresh budget — an IP fallback would deny anyone behind shared NAT.
        if ($maxUses > 0) {
            $email = $order instanceof CartOrder ? $order->resolveCheckoutEmail() : '';

            if ($email === '') {
                $email = (string) ($order->user_email ?? '');
            }

            if ($email === '') {
                $guestData = (array) Factory::getApplication()->getSession()->get('guest', [], 'j2commerce');
                $email     = (string) ($guestData['email'] ?? '');
            }

            $email = strtolower(trim($email));

            if ($email !== ''
                && $this->getCouponHistoryByEmail($this->coupon->j2commerce_coupon_id, $email, $currentOrderId) >= $maxUses) {
                throw new CouponRejection(Text::_('COM_J2COMMERCE_COUPON_USER_USAGE_LIMIT_REACHED'));
            }
        }
    }

    /**
     * Validate coupon expiry date.
     *
     * @return  void
     *
     * @throws  CouponRejection
     * @since   6.0.6
     */
    private function validateExpiryDate(): void
    {
        $db       = $this->getDatabase();
        $nullDate = $db->getNullDate();

        // Dates are stored in UTC (converted on save via USER_UTC logic).
        // Compare everything in UTC so the check is timezone-independent.
        $now = Factory::getDate('now')->toSql();

        $validFrom = $this->coupon->valid_from;
        $validTo   = $this->coupon->valid_to;

        $isValidFrom = (empty($validFrom) || $validFrom === $nullDate || Factory::getDate($validFrom)->toSql() <= $now);
        $isValidTo   = (empty($validTo) || $validTo === $nullDate || Factory::getDate($validTo)->toSql() >= $now);

        if (!$isValidFrom || !$isValidTo) {
            throw new CouponRejection(Text::_('COM_J2COMMERCE_COUPON_HAS_EXPIRED'));
        }
    }

    /**
     * Validate minimum order amount.
     *
     * @param   object  $order  The order object.
     *
     * @return  void
     *
     * @throws  CouponRejection
     * @since   6.0.6
     */
    private function validateMinimumAmount(object $order): void
    {
        if (isset($this->coupon->min_subtotal) && (float) $this->coupon->min_subtotal > 0) {
            $subtotal = $order->order_subtotal ?? $order->subtotal ?? 0;

            if ((float) $this->coupon->min_subtotal > (float) $subtotal) {
                // The threshold here is deliberate shopper guidance, not a leak — do not genericise.
                throw new CouponRejection(Text::sprintf('COM_J2COMMERCE_COUPON_MINIMUM_NOT_MET', $this->coupon->min_subtotal));
            }
        }
    }

    /**
     * Validate coupon is valid for products in cart.
     *
     * @return  void
     *
     * @throws  CouponRejection
     * @since   6.0.6
     */
    private function validateProductIds(): void
    {
        if (!$this->hasProductScope($this->coupon)) {
            return;
        }

        try {
            /** @var CartModel $cartModel */
            $cartModel = Factory::getApplication()->bootComponent('com_j2commerce')
                ->getMVCFactory()
                ->createModel('Cart', 'Administrator', ['ignore_request' => true]);

            if ($cartModel) {
                $cartItems = $cartModel->getItems();

                if (!\count($cartItems)) {
                    return;
                }

                $productIds = array_map(static fn ($cartItem) => (int) $cartItem->product_id, $cartItems);

                if (!$this->getEligibleProductIds($this->coupon, $productIds)) {
                    throw new CouponRejection(Text::_('COM_J2COMMERCE_COUPON_NOT_VALID_FOR_PRODUCT'));
                }
            }
        } catch (CouponRejection $e) {
            // This method's own refusal, told apart by type rather than by comparing the
            // message to a Text::_() call that resolves differently per site language.
            throw $e;
        } catch (\Exception $e) {
            // The cart model could not answer, which is not the shopper's coupon being wrong.
            // \Exception rather than \Throwable deliberately: this is the one arm that lets
            // validation continue, so an \Error must pass to isValid(), which refuses.
            Log::add('Coupon product validation skipped: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }
    }

    /**
     * Validate coupon is valid for products in admin order.
     *
     * @param   object  $order  The order object with getItems() method.
     *
     * @return  void
     *
     * @throws  CouponRejection  If coupon is not valid for any order products.
     *
     * @since   6.0.6
     */
    private function validateAdminProductIds(object $order): void
    {
        if (!$this->hasProductScope($this->coupon) || !Factory::getApplication()->isClient('administrator')) {
            return;
        }

        $productIds = $order->product_ids
            ?? array_map(static fn ($item) => (int) $item->product_id, method_exists($order, 'getItems') ? $order->getItems() : []);

        if ($productIds && !$this->getEligibleProductIds($this->coupon, $productIds)) {
            throw new CouponRejection(Text::_('COM_J2COMMERCE_COUPON_NOT_VALID_FOR_PRODUCT'));
        }
    }

    /**
     * Get selected products from coupon.
     *
     * @return  array  Array of product IDs.
     *
     * @since   6.0.6
     */
    public function getSelectedProducts(): array
    {
        $products = [];

        if (!empty($this->coupon->products)) {
            $products = explode(',', $this->coupon->products);
        }

        return $products;
    }

    /**
     * The given product ids the coupon's product, category and brand scope covers. A coupon with
     * no scope covers every product; a product qualifies by matching any one of the three lists.
     *
     * @param   int[]  $productIds
     *
     * @return  int[]
     */
    public function getEligibleProductIds(object $coupon, array $productIds): array
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));

        if (!$this->hasProductScope($coupon)) {
            return $productIds;
        }

        $products   = $this->csvIds((string) ($coupon->products ?? ''));
        $categories = $this->csvIds((string) ($coupon->product_category ?? ''));
        $brands     = $this->csvIds((string) ($coupon->brand_ids ?? ''));

        $eligible = array_values(array_intersect($productIds, $products));
        $rest     = array_values(array_diff($productIds, $eligible));

        if (!$rest || (!$categories && !$brands)) {
            return $eligible;
        }

        $db     = $this->getDatabase();
        $source = 'com_content';
        $query  = $db->getQuery(true)
            ->select([
                $db->quoteName('p.j2commerce_product_id', 'product_id'),
                $db->quoteName('p.manufacturer_id'),
                $db->quoteName('c.catid'),
            ])
            ->from($db->quoteName('#__j2commerce_products', 'p'))
            ->join(
                'LEFT',
                $db->quoteName('#__content', 'c'),
                $db->quoteName('c.id') . ' = ' . $db->quoteName('p.product_source_id')
                . ' AND ' . $db->quoteName('p.product_source') . ' = :source'
            )
            ->whereIn($db->quoteName('p.j2commerce_product_id'), $rest)
            ->bind(':source', $source);

        foreach ($db->setQuery($query)->loadObjectList() as $row) {
            if (\in_array((int) $row->catid, $categories, true) || \in_array((int) $row->manufacturer_id, $brands, true)) {
                $eligible[] = (int) $row->product_id;
            }
        }

        return $eligible;
    }

    /**
     * The discount a coupon gives on the given lines, capped by its Maximum Discount Value and the
     * subtotal. A product coupon discounts only the lines its scope covers, per unit and up to its
     * Limit Quantity Usage across all of them (0 = every unit); the second element holds each such
     * line's share, keyed as $lines is, so tax can be taken off exactly those lines.
     *
     * @param   array<int|string, object{product_id: int, quantity: float, unit_price: float}>  $lines
     *
     * @return  array{0: float, 1: array<int|string, float>}
     */
    public function calculateDiscount(object $coupon, array $lines, float $subtotal): array
    {
        $type   = (string) ($coupon->value_type ?? '');
        $value  = max(0.0, (float) ($coupon->value ?? 0));
        $shares = [];

        if (\in_array($type, ['fixed_product', 'percentage_product'], true)) {
            $eligible  = array_flip($this->getEligibleProductIds($coupon, array_map(static fn ($line) => (int) $line->product_id, $lines)));
            $limit     = max(0, (int) ($coupon->max_quantity ?? 0));
            $remaining = $limit;

            // The quantity limit goes to covered lines in the order they appear; a free line earns
            // nothing, so it uses up none of it.
            foreach ($lines as $key => $line) {
                $qty  = (float) $line->quantity;
                $unit = (float) $line->unit_price;

                if (!isset($eligible[(int) $line->product_id]) || $qty <= 0 || $unit <= 0 || ($limit > 0 && $remaining <= 0)) {
                    continue;
                }

                if ($limit > 0) {
                    $qty = min($qty, $remaining);
                    $remaining -= $qty;
                }

                $perUnit      = $type === 'percentage_product' ? $unit * $value / 100 : $value;
                $shares[$key] = min($perUnit, $unit) * $qty;
            }

            $discount = array_sum($shares);
        } else {
            $discount = str_starts_with($type, 'percentage') ? $subtotal * $value / 100 : $value;
        }

        $maxValue = (float) ($coupon->max_value ?? 0);
        $capped   = max(0.0, min($discount, $subtotal, $maxValue > 0 ? $maxValue : PHP_FLOAT_MAX));

        if ($capped < $discount) {
            $shares = array_map(static fn (float $share): float => $share * $capped / $discount, $shares);
        }

        return [$capped, $shares];
    }

    private function hasProductScope(object $coupon): bool
    {
        return !empty($coupon->products) || !empty($coupon->product_category) || !empty($coupon->brand_ids);
    }

    /** @return int[] */
    private function csvIds(string $csv): array
    {
        return array_values(array_filter(array_map('intval', explode(',', $csv))));
    }

    /**
     * Get coupon by code.
     *
     * @param   string  $code  The coupon code.
     *
     * @return  object|null  The coupon object or null.
     *
     * @since   6.0.6
     */
    public function getCouponByCode(string $code): ?object
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true);

        $query->select('*')
            ->from($db->quoteName('#__j2commerce_coupons'))
            ->where($db->quoteName('coupon_code') . ' = :code')
            ->where($db->quoteName('enabled') . ' = 1')
            ->bind(':code', $code);

        $db->setQuery($query);

        return $db->loadObject();
    }

    /** Batch variant — single query for multiple codes, keyed by coupon_code. */
    public function getCouponsByCodes(array $codes): array
    {
        $codes = array_filter($codes);

        if (empty($codes)) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['coupon_code', 'value_type', 'value']))
            ->from($db->quoteName('#__j2commerce_coupons'))
            ->whereIn($db->quoteName('coupon_code'), $codes, ParameterType::STRING)
            ->where($db->quoteName('enabled') . ' = 1');

        return $db->setQuery($query)->loadObjectList('coupon_code');
    }

    /**
     * Check coupon type.
     *
     * @param   string|array  $type  Type or array of types to check.
     *
     * @return  bool  True if coupon matches type.
     *
     * @since   6.0.6
     */
    public function isType(string|array $type): bool
    {
        if (!$this->coupon) {
            return false;
        }

        if (\is_array($type)) {
            return \in_array($this->coupon->value_type, $type);
        }

        return $this->coupon->value_type === $type;
    }

    /**
     * Get discount amount for cart item.
     *
     * @param   float        $discountingAmount  The amount to discount.
     * @param   object|null  $cartItem           The cart item.
     * @param   object       $order              The order object.
     * @param   bool         $single             Whether this is for a single item.
     *
     * @return  float  The discount amount.
     *
     * @since   6.0.6
     */
    public function getDiscountAmount(float $discountingAmount, ?object $cartItem, object $order, bool $single = true): float
    {
        $discount    = 0.0;
        $cartItemQty = $cartItem === null ? 1 : ($cartItem->orderitem_quantity ?? 1);

        if ($this->isType(['percentage_product', 'percentage_cart'])) {
            // Percentage based discount
            $discount = $this->coupon->value * ($discountingAmount / 100);
        } elseif ($this->isType('fixed_cart') && $cartItem !== null && isset($order->subtotal_ex_tax) && $order->subtotal_ex_tax > 0) {
            // Fixed cart discount - proportionally distributed
            $params           = ComponentHelper::getParams('com_j2commerce');
            $actualPrice      = ($cartItem->orderitem_price ?? 0) + ($cartItem->orderitem_option_price ?? 0);
            $priceForDiscount = $actualPrice * $cartItemQty;

            if ($params->get('config_including_tax', 0)) {
                $discountPercent = $priceForDiscount / ($order->subtotal ?? 1);
            } else {
                $discountPercent = $priceForDiscount / ($order->subtotal_ex_tax ?? 1);
            }

            $discount = ($this->coupon->value * $discountPercent) / $cartItemQty;
        } elseif ($this->isType('fixed_product')) {
            // Fixed product discount
            $discount = min($this->coupon->value, $discountingAmount);
            $discount = $single ? $discount : $discount * $cartItemQty;
        }

        // Cap discount at discounting amount
        $discount = min($discount, $discountingAmount);

        // Handle limit_usage_to_x_items
        if ($this->isType(['percentage_product', 'fixed_product']) && $discountingAmount > 0) {
            if ($this->limit_usage_to_x_items === '' || $this->limit_usage_to_x_items == 0) {
                $limitUsageQty = $cartItemQty;
            } else {
                $limitUsageQty                = min((int) $this->limit_usage_to_x_items, $cartItemQty);
                $this->limit_usage_to_x_items = (string) max(0, (int) $this->limit_usage_to_x_items - $limitUsageQty);
            }

            if ($single) {
                $discount = ($discount * $limitUsageQty) / $cartItemQty;
            } else {
                $discount = ($discount / $cartItemQty) * $limitUsageQty;
            }
        }

        // Handle free shipping
        if (!empty($this->coupon->free_shipping) && method_exists($order, 'allow_free_shipping')) {
            $order->allow_free_shipping();
        }
        J2CommerceHelper::plugin()->event('GetCouponDiscountAmount', [
            &$discount,
            $discountingAmount,
            $cartItem,
            $order,
            $this,
            $single,
        ]);

        return $discount;
    }

    /**
     * Get coupon discount types.
     *
     * Third-party developers can add new coupon value types via the
     * onJ2CommerceGetCouponDiscountTypes plugin event.
     *
     * @return  array  Array of discount types.
     *
     * @since   6.0.6
     */
    public function getCouponDiscountTypes(): array
    {
        $list = [
            'percentage_cart'    => Text::_('COM_J2COMMERCE_VALUE_TYPE_PERCENTAGE_CART'),
            'fixed_cart'         => Text::_('COM_J2COMMERCE_VALUE_TYPE_FIXED_CART'),
            'percentage_product' => Text::_('COM_J2COMMERCE_VALUE_TYPE_PERCENTAGE_PRODUCT'),
            'fixed_product'      => Text::_('COM_J2COMMERCE_VALUE_TYPE_FIXED_PRODUCT'),
        ];

        J2CommerceHelper::plugin()->event('GetCouponDiscountTypes', [&$list]);

        return $list;
    }

    /**
     * Get current coupon from session/cart.
     *
     * First checks the cart table for cart_coupon, then falls back to session.
     * This ensures consistency between cart and session storage.
     *
     * @return  string  The coupon code.
     *
     * @since   6.0.6
     */
    public function getCoupon(): string
    {
        return $this->getCouponFromCart();
    }

    /**
     * Check if session/cart has a coupon.
     *
     * Syncs the cart_coupon field to session if found.
     *
     * @return  bool  True if coupon exists.
     *
     * @since   6.0.6
     */
    public function hasCoupon(): bool
    {
        $app     = Factory::getApplication();
        $session = $app->getSession();

        try {
            /** @var CartModel $cartModel */
            $cartModel = $app->bootComponent('com_j2commerce')
                ->getMVCFactory()
                ->createModel('Cart', 'Administrator', ['ignore_request' => true]);

            if ($cartModel) {
                $cart = $cartModel->getCart(0, false);

                if (isset($cart->cart_coupon) && !empty($cart->cart_coupon)) {
                    // Sync to session
                    $session->set('coupon', $cart->cart_coupon, 'j2commerce');

                    return true;
                }
            }
        } catch (\Exception $e) {
            // Fall through to session check
        }

        return $session->has('coupon', 'j2commerce');
    }

    /**
     * Set coupon in session and cart table.
     *
     * Updates both the session and the cart table to maintain
     * consistency across the application.
     *
     * @param   string  $couponCode  The coupon code.
     *
     * @return  void
     *
     * @since   6.0.6
     */
    public function setCoupon(string $couponCode = ''): void
    {
        $app     = Factory::getApplication();
        $session = $app->getSession();

        // Set in session
        $session->set('coupon', $couponCode, 'j2commerce');

        // Also update cart table
        try {
            /** @var CartModel $cartModel */
            $cartModel = $app->bootComponent('com_j2commerce')
                ->getMVCFactory()
                ->createModel('Cart', 'Administrator', ['ignore_request' => true]);

            if ($cartModel) {
                $cart = $cartModel->getCart(0, false);

                if (isset($cart->j2commerce_cart_id) && !empty($cart->j2commerce_cart_id)) {
                    $db     = $this->getDatabase();
                    $query  = $db->getQuery(true);
                    $cartId = (int) $cart->j2commerce_cart_id;

                    $query->update($db->quoteName('#__j2commerce_carts'))
                        ->set($db->quoteName('cart_coupon') . ' = :coupon')
                        ->where($db->quoteName('j2commerce_cart_id') . ' = :cartId')
                        ->bind(':coupon', $couponCode)
                        ->bind(':cartId', $cartId, ParameterType::INTEGER);

                    $db->setQuery($query);
                    $db->execute();
                    CartHelper::touchCart($cartId);
                }
            }
        } catch (\Exception $e) {
            // Log error but don't fail - session is already set
        }
    }

    /**
     * Remove coupon from session and cart table.
     *
     * Clears the coupon from both session and cart table
     * to maintain consistency.
     *
     * @return  void
     *
     * @since   6.0.6
     */
    public function removeCoupon(): void
    {
        $app = Factory::getApplication();

        // Clear from session
        $app->getSession()->clear('coupon', 'j2commerce');

        // Also clear from cart table
        try {
            /** @var CartModel $cartModel */
            $cartModel = $app->bootComponent('com_j2commerce')
                ->getMVCFactory()
                ->createModel('Cart', 'Administrator', ['ignore_request' => true]);

            if ($cartModel) {
                $cart = $cartModel->getCart(0, false);

                if (isset($cart->j2commerce_cart_id) && !empty($cart->j2commerce_cart_id)) {
                    $db          = $this->getDatabase();
                    $query       = $db->getQuery(true);
                    $emptyCoupon = '';
                    $cartId      = (int) $cart->j2commerce_cart_id;

                    $query->update($db->quoteName('#__j2commerce_carts'))
                        ->set($db->quoteName('cart_coupon') . ' = :coupon')
                        ->where($db->quoteName('j2commerce_cart_id') . ' = :cartId')
                        ->bind(':coupon', $emptyCoupon)
                        ->bind(':cartId', $cartId, ParameterType::INTEGER);

                    $db->setQuery($query);
                    $db->execute();
                    CartHelper::touchCart($cartId);
                }
            }
        } catch (\Exception $e) {
            // Log error but don't fail - session is already cleared
        }
    }
}
