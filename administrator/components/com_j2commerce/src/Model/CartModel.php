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

use J2Commerce\Component\J2commerce\Administrator\Helper\CartHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ConfigHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ProductHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\UploadHelper;
use J2Commerce\Component\J2commerce\Site\Helper\ProductVisibilityHelper;
use J2Commerce\Component\J2commerce\Site\Helper\RouteHelper;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Filter\InputFilter;
use Joomla\CMS\Helper\MediaHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Object\CMSObject;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Filesystem\File;
use Joomla\Registry\Registry;

/**
 * Cart Model for single cart operations.
 *
 * Provides cart operations: add item, update, remove, get cart, validate, etc.
 * This model is used by both admin and site frontend for cart manipulation.
 *
 * @since  6.0.0
 */
class CartModel extends BaseDatabaseModel
{
    /** One plugin owns a type's cart behavior; its object is reused for every line, so keep it stateless. Detect with \defined(). */
    public const PLUGIN_BEHAVIOR_EVENT = 'GetCartBehavior';

    /** Largest line quantity the decimal(12,4) product_qty column holds. */
    public const MAX_LINE_QTY = 99999999;

    /** Quantity displays a cart behavior may return from onGetCartQuantityDisplay(). Detect with \defined(). */
    public const QUANTITY_EDITABLE = 'editable';
    public const QUANTITY_FIXED    = 'fixed';
    public const QUANTITY_HIDDEN   = 'hidden';

    private ?int $resolvedCartId = null;

    /** Plugin-supplied cart behaviors per product type, including misses (null). */
    private array $pluginBehaviors = [];

    /**
     * Default behaviors to load for cart item processing.
     *
     * @var    array
     * @since  6.0.0
     */
    protected array $default_behaviors = ['filters', 'cartdefault'];

    /**
     * Behavior prefix for loading product type behaviors.
     *
     * @var    string
     * @since  6.0.0
     */
    private string $behavior_prefix = 'Cart';

    /**
     * Cached cart items.
     *
     * @var    array|null
     * @since  6.0.0
     */
    protected ?array $_cartitems = null;

    /**
     * Cart type (cart, wishlist, etc.).
     *
     * @var    string
     * @since  6.0.0
     */
    protected string $cart_type = 'cart';

    /**
     * Database instance.
     *
     * @var    DatabaseInterface|null
     * @since  6.0.0
     */
    protected ?DatabaseInterface $db = null;

    /**
     * Constructor.
     *
     * @param   array  $config  An optional associative array of configuration settings.
     *
     * @since   6.0.0
     */
    public function __construct($config = [])
    {
        parent::__construct($config);

        $this->db = Factory::getContainer()->get(DatabaseInterface::class);
    }

    /**
     * Add item to cart.
     *
     * Validates product and triggers behavior-based processing.
     *
     * @return  array|object  Result array or object with success/error info.
     *
     * @since   6.0.0
     */
    public function addCartItem(): array|object
    {
        $app    = Factory::getApplication();
        $errors = [];
        $json   = new CMSObject();

        // Check product ID
        $productId = $app->getInput()->getInt('product_id', 0);

        if (!$productId) {
            $errors['error'] = ['general' => Text::_('COM_J2COMMERCE_PRODUCT_NOT_FOUND')];
            return $errors;
        }

        // Check quantity is positive
        $quantity = $app->getInput()->getFloat('product_qty', 1);

        if ($quantity <= 0) {
            $errors['error'] = ['general' => Text::_('COM_J2COMMERCE_PRODUCT_INVALID_QUANTITY')];
            return $errors;
        }

        // Load product via native ProductHelper
        $product = ProductHelper::getFullProduct($productId, true, true);

        // Validate product was found
        if (!$product) {
            $errors['error'] = ['general' => Text::_('COM_J2COMMERCE_PRODUCT_NOT_FOUND')];
            return $errors;
        }

        // enabled holds for every client — the helper waives it for users who may edit content,
        // which suits a preview but not a purchase. Site requests additionally hold to the same
        // article and category predicates as the product listings; visibility stays out of it,
        // since that controls category list display only. Back-office order entry stops at
        // enabled: a store manager may add a product that is not on the storefront.
        $blocked = ($product->enabled ?? 0) != 1
            || ($app->isClient('site') && !ProductVisibilityHelper::isViewable($productId));

        if ($blocked) {
            $errors['error'] = ['general' => Text::_('COM_J2COMMERCE_PRODUCT_NOT_ENABLED_CANNOT_ADDTOCART')];
            return $errors;
        }

        if (($product->j2commerce_product_id ?? 0) != $productId) {
            $errors['error'] = ['general' => Text::_('COM_J2COMMERCE_PRODUCT_NOT_FOUND')];
            return $errors;
        }

        // Keep only the options the storefront offers for this product, so a form rendered before
        // an option was unpublished cannot still add it. Every cart behavior reads this input.
        if ($app->isClient('site')) {
            $posted = $app->getInput()->get('product_option', [], 'ARRAY');

            if (\is_array($posted) && $posted !== []) {
                $offeredOptions = $product->product_options ?? [];

                // A configurable product lists only its top-level options on the storefront; the child
                // options a parent value reveals are offered too, and the model keeps its published check.
                if (($product->product_type ?? '') === 'configurable') {
                    $optionsModel = $app->bootComponent('com_j2commerce')->getMVCFactory()
                        ->createModel('ProductOptions', 'Administrator', ['ignore_request' => true]);
                    $optionsModel->setState('filter.product_id', $productId);
                    $optionsModel->setState('list.limit', 0);
                    $optionsModel->setState('list.start', 0);
                    $offeredOptions = $optionsModel->getItems() ?: [];
                }

                $offered = array_flip(array_map(
                    'intval',
                    array_column($offeredOptions, 'j2commerce_productoption_id')
                ));
                $app->getInput()->set('product_option', array_intersect_key($posted, $offered));
            }
        }

        // Load product type behavior
        $behavior = $this->getBehavior($product->product_type ?: 'simple');

        if ($behavior && method_exists($behavior, 'onBeforeAddCartItem')) {
            try {
                $behavior->onBeforeAddCartItem($this, $product, $json);
            } catch (\Exception $e) {
                Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');

                $message = Text::_('COM_J2COMMERCE_ERROR_OCCURRED');
                $this->setError($message);
                $errors['error'] = ['general' => $message];

                return $errors;
            }
        }

        return $json->result ?? $json;
    }

    /**
     * Add item to cart with given item data.
     *
     * @param   object  $item  Cart item object with required properties.
     *
     * @return  object|false  Cart object on success, false on failure.
     *
     * @since   6.0.0
     */
    public function addItem(object $item): object|false
    {
        $cart = $this->getCart();

        if (empty($cart) || empty($cart->j2commerce_cart_id)) {
            return false;
        }

        // product_type must come from the caller (Cart{Type} behavior or reorder
        // controller). Never default to 'simple' — that downgrades subscription /
        // variable / configurable / etc. products and breaks downstream routing.
        $itemProductType = trim((string) ($item->product_type ?? ''));

        if ($itemProductType === '') {
            $this->setError('CartModel::addItem requires $item->product_type — refusing to default to "simple"');
            return false;
        }

        $db  = $this->db;
        $app = Factory::getApplication();

        // Prepare search keys
        $cartId         = (int) $cart->j2commerce_cart_id;
        $variantId      = (int) $item->variant_id;
        $productOptions = $item->product_options ?? '';
        $signature      = $this->buildCartItemSignature($item);

        // Check if item already exists in cart
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_cartitems'))
            ->where($db->quoteName('cart_id') . ' = :cartId')
            ->where($db->quoteName('variant_id') . ' = :variantId')
            ->where($db->quoteName('product_options') . ' = :options')
            ->bind(':cartId', $cartId, ParameterType::INTEGER)
            ->bind(':variantId', $variantId, ParameterType::INTEGER)
            ->bind(':options', $productOptions);

        $db->setQuery($query);
        $existingItem = CartHelper::matchCartItemSignature($db->loadObjectList() ?: [], $signature);

        // Prepare cart item params
        $itemParams = new Registry();

        if (isset($item->cartitem_params)) {
            if (\is_array($item->cartitem_params)) {
                $itemParams->loadArray($item->cartitem_params);
            } else {
                $itemParams->loadString($item->cartitem_params);
            }
        }

        // The signature key is core-owned. Drop whatever the caller supplied so only the
        // value computed from BuildCartItemSignature can ever occupy it.
        $itemParams->remove(CartHelper::CART_ITEM_SIGNATURE_PARAM);

        if ($signature !== '') {
            $itemParams->set(CartHelper::CART_ITEM_SIGNATURE_PARAM, $signature);
        }

        $cartitemParams = $itemParams->toString('JSON');

        // Trigger plugin event
        J2CommerceHelper::plugin()->event('BeforeLoadCartItemForAdd', [&$item]);

        // A quantity that rounds to zero at the column's 4 decimals would store an empty line.
        if (round((float) ($item->product_qty ?? 0), 4) <= 0) {
            $this->setError(Text::_('COM_J2COMMERCE_CART_ERROR'));
            return false;
        }

        if ($existingItem) {
            // Update existing item quantity
            $newQty = min(self::MAX_LINE_QTY, (float) $existingItem->product_qty + (float) $item->product_qty);

            // Merge params
            $existingParams = new Registry($existingItem->cartitem_params);
            $existingParams->merge($itemParams);
            $mergedParams = $existingParams->toString('JSON');

            $updateQuery = $db->getQuery(true)
                ->update($db->quoteName('#__j2commerce_cartitems'))
                ->set($db->quoteName('product_qty') . ' = :qty')
                ->set($db->quoteName('cartitem_params') . ' = :params')
                ->where($db->quoteName('j2commerce_cartitem_id') . ' = :itemId')
                ->bind(':qty', $newQty)
                ->bind(':params', $mergedParams)
                ->bind(':itemId', $existingItem->j2commerce_cartitem_id, ParameterType::INTEGER);

            $db->setQuery($updateQuery);
            $db->execute();

            // Trigger after add event
            $this->triggerAfterAddCartItem($existingItem);
        } else {
            // Insert new cart item
            $productId   = (int) $item->product_id;
            $vendorId    = (int) ($item->vendor_id ?? 0);
            $productType = $itemProductType;
            $productQty  = min(self::MAX_LINE_QTY, (float) $item->product_qty);

            $insertQuery = $db->getQuery(true)
                ->insert($db->quoteName('#__j2commerce_cartitems'))
                ->columns($db->quoteName([
                    'cart_id',
                    'product_id',
                    'variant_id',
                    'vendor_id',
                    'product_type',
                    'cartitem_params',
                    'product_qty',
                    'product_options',
                ]))
                ->values(':cartId, :productId, :variantId, :vendorId, :productType, :params, :qty, :options')
                ->bind(':cartId', $cartId, ParameterType::INTEGER)
                ->bind(':productId', $productId, ParameterType::INTEGER)
                ->bind(':variantId', $variantId, ParameterType::INTEGER)
                ->bind(':vendorId', $vendorId, ParameterType::INTEGER)
                ->bind(':productType', $productType)
                ->bind(':params', $cartitemParams)
                ->bind(':qty', $productQty)
                ->bind(':options', $productOptions);

            $db->setQuery($insertQuery);

            if (!$db->execute()) {
                return false;
            }

            // Get inserted item for event
            $newItemId                       = $db->insertid();
            $newItem                         = new \stdClass();
            $newItem->j2commerce_cartitem_id = $newItemId;
            $newItem->cart_id                = $cartId;
            $newItem->product_id             = $productId;
            $newItem->variant_id             = $variantId;

            $this->triggerAfterAddCartItem($newItem);
        }

        return $cart;
    }

    /**
     * Build the plugin-contributed discriminator for the "same item" merge key.
     *
     * Plugins that need two otherwise-identical adds to stay on separate cart lines
     * return a short string via $event->addResult(). Results are sorted and joined so
     * the signature is order-independent, then persisted in cartitem_params. When no
     * plugin contributes, the signature is empty and merge behaviour is unchanged.
     *
     * @param   object  $item  Cart item object about to be added.
     *
     * @return  string  Signature, or an empty string when no plugin contributes one.
     *
     * @since   6.1.0
     */
    protected function buildCartItemSignature(object $item): string
    {
        $results = J2CommerceHelper::plugin()->eventWithArray('BuildCartItemSignature', [$item]);
        $parts   = [];

        foreach ($results as $result) {
            if (!\is_scalar($result)) {
                continue;
            }

            $result = trim((string) $result);

            if ($result !== '') {
                $parts[] = $result;
            }
        }

        sort($parts);

        return implode('|', $parts);
    }

    /**
     * Trigger after add cart item event.
     *
     * @param   object  $item  Cart item object.
     *
     * @return  void
     *
     * @since   6.0.0
     */
    protected function triggerAfterAddCartItem(object $item): void
    {
        CartHelper::flushCartCounts();
        CartHelper::touchCart((int) ($item->cart_id ?? 0));

        try {
            J2CommerceHelper::plugin()->event('AfterAddCartItem', [$this, $item]);
        } catch (\Exception $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');

            $this->setError(Text::_('COM_J2COMMERCE_ERROR_OCCURRED'));
        }
    }

    /**
     * Get cart for current user/session.
     *
     * @param   int   $cartId          Optional specific cart ID to load.
     * @param   bool  $needCreateCart  Whether to create cart if none exists.
     *
     * @return  object|null  Cart object or null.
     *
     * @since   6.0.0
     */
    public function getCart(int $cartId = 0, bool $needCreateCart = true): ?object
    {
        return CartHelper::getInstance()->getCart($cartId, $needCreateCart, $this->cart_type);
    }

    /**
     * Get cart items.
     *
     * @param   bool  $force  Force reload.
     *
     * @return  array  Cart items array.
     *
     * @since   6.0.0
     */
    public function getItems(bool $force = false): array
    {
        $cart = $this->getCart(0, false);

        if (!$cart || empty($cart->j2commerce_cart_id)) {
            return [];
        }

        static $cartsets = [];

        if ($force) {
            $cartsets = [];
        }

        $cartId = (int) $cart->j2commerce_cart_id;

        if (!isset($cartsets[$cartId])) {
            // Load cart items via CartItems model
            $cartItemsModel = Factory::getApplication()
                ->bootComponent('com_j2commerce')
                ->getMVCFactory()
                ->createModel('CartItems', 'Administrator', ['ignore_request' => true]);

            // Force populateState() to run first, then override cart_id filter.
            // Without this, getItems() triggers populateState() which overwrites
            // the programmatic setState with an empty value from user state.
            $cartItemsModel->getState();
            $cartItemsModel->setState('filter.cart_id', $cartId);
            $items = $cartItemsModel->getItems();

            if (!\is_array($items)) {
                $items = [];
            }

            // A line whose product has since stopped resolving is dropped from every site
            // surface at once — this is the single loader behind the cart, the mini-cart,
            // checkout, the totals and the order build. The row is left in place rather than
            // deleted, so a brief unpublish costs the shopper nothing and the line returns
            // with the product. enabled is held to separately because the helper waives it
            // for users who may edit content. Wishlists keep their lines: they are long-lived
            // by nature, and moving one to a cart goes through addCartItem() anyway.
            $app = Factory::getApplication();

            if ($this->cart_type === 'cart' && $app->isClient('site')) {
                $session   = $app->getSession();
                $announced = $session->get('unavailable_announced', [], 'j2commerce');
                $kept      = [];
                $isNew     = false;

                foreach ($items as $item) {
                    if (
                        (int) ($item->product_enabled ?? 0) === 1
                        && ProductVisibilityHelper::isViewable((int) ($item->product_id ?? 0))
                    ) {
                        $kept[] = $item;
                        continue;
                    }

                    // The row survives, so without this the mini-cart would re-announce the
                    // same line on every page load for the rest of the session.
                    $cartitemId = (int) ($item->j2commerce_cartitem_id ?? 0);

                    if (\in_array($cartitemId, $announced, true)) {
                        continue;
                    }

                    $announced[] = $cartitemId;
                    $isNew       = true;

                    $app->enqueueMessage(
                        Text::sprintf(
                            'COM_J2COMMERCE_CART_ITEM_NO_LONGER_AVAILABLE',
                            trim((string) ($item->product_name ?? '')) ?: Text::_('COM_J2COMMERCE_PRODUCT')
                        ),
                        'warning'
                    );
                }

                if ($isNew) {
                    $session->set('unavailable_announced', $announced, 'j2commerce');
                }

                $items = $kept;
            }

            // Process each item with product type behavior
            foreach ($items as &$item) {
                $behavior = $this->getBehavior($item->product_type ?: 'simple');

                if ($behavior && method_exists($behavior, 'onGetCartItems')) {
                    try {
                        $behavior->onGetCartItems($this, $item);
                    } catch (\Exception $e) {
                        Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');

                        $this->setError(Text::_('COM_J2COMMERCE_ERROR_OCCURRED'));
                    }
                }

                $item->quantity_display = $this->getQuantityDisplay($item);
            }

            // Trigger plugin event
            J2CommerceHelper::plugin()->event('AfterGetCartItems', [&$items]);

            $cartsets[$cartId] = $items;
        }

        return $cartsets[$cartId];
    }

    /**
     * Update cart quantities.
     *
     * @return  array  Result with success or error.
     *
     * @since   6.0.0
     */
    public function update(): array
    {
        $app    = Factory::getApplication();
        $post   = $app->getInput()->getArray(['quantities' => 'ARRAY']);
        $cartId = $this->getCartId();
        $json   = [];

        if (!isset($post['quantities']) || !\is_array($post['quantities'])) {
            return $json;
        }

        $db = $this->db;

        foreach ($post['quantities'] as $cartitemId => $quantity) {
            $cartitemId = (int) $cartitemId;
            $quantity   = min(self::MAX_LINE_QTY, floor((float) $quantity));

            // Load cart item
            $query = $db->getQuery(true)
                ->select('*')
                ->from($db->quoteName('#__j2commerce_cartitems'))
                ->where($db->quoteName('j2commerce_cartitem_id') . ' = :itemId')
                ->bind(':itemId', $cartitemId, ParameterType::INTEGER);

            $db->setQuery($query);
            $cartitem = $db->loadObject();

            if (!$cartitem || (int) $cartitem->cart_id !== $cartId) {
                continue;
            }

            // Below 1 removes the line, as the remove button does, so quantity limits do not apply
            if ($quantity < 1) {
                $this->removeItemById($cartitemId, $cartitem);
                continue;
            }

            // Validate quantity
            if (!$this->validate($cartitem, $quantity)) {
                $json['error'] = $this->getError();
                continue;
            }

            // Update quantity
            $updateQuery = $db->getQuery(true)
                ->update($db->quoteName('#__j2commerce_cartitems'))
                ->set($db->quoteName('product_qty') . ' = :qty')
                ->where($db->quoteName('j2commerce_cartitem_id') . ' = :itemId')
                ->bind(':qty', $quantity)
                ->bind(':itemId', $cartitemId, ParameterType::INTEGER);

            $db->setQuery($updateQuery);
            $db->execute();
        }

        CartHelper::flushCartCounts();
        CartHelper::touchCart($cartId);

        // Trigger plugin event
        J2CommerceHelper::plugin()->event('AfterUpdateCart', [$cartId, $post]);

        return $json;
    }

    /**
     * Delete item from cart.
     *
     * @return  bool  True on success.
     *
     * @since   6.0.0
     */
    public function deleteItem(): bool
    {
        $app        = Factory::getApplication();
        $cartitemId = $app->getInput()->getInt('cartitem_id', 0);

        if (!$cartitemId) {
            $this->setError(Text::_('COM_J2COMMERCE_CART_DELETE_ERROR'));
            return false;
        }

        $db = $this->db;

        // Load cart item
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_cartitems'))
            ->where($db->quoteName('j2commerce_cartitem_id') . ' = :itemId')
            ->bind(':itemId', $cartitemId, ParameterType::INTEGER);

        $db->setQuery($query);
        $cartitem = $db->loadObject();

        if (!$cartitem) {
            $this->setError(Text::_('COM_J2COMMERCE_CART_DELETE_ERROR'));
            return false;
        }

        if ((int) $cartitem->cart_id !== $this->getCartId()) {
            $this->setError(Text::_('COM_J2COMMERCE_CART_DELETE_ERROR'));
            return false;
        }

        return $this->removeItemById($cartitemId, $cartitem);
    }

    /**
     * Remove cart item by ID.
     *
     * @param   int     $cartitemId  Cart item ID.
     * @param   object  $cartitem    Cart item object.
     *
     * @return  bool  True on success.
     *
     * @since   6.0.0
     */
    protected function removeItemById(int $cartitemId, object $cartitem): bool
    {
        $db = $this->db;

        // Create item object for event
        $item                         = new CMSObject();
        $item->product_id             = $cartitem->product_id;
        $item->variant_id             = $cartitem->variant_id;
        $item->product_options        = $cartitem->product_options ?? '';
        $item->j2commerce_cartitem_id = $cartitemId;

        // Delete the item
        $deleteQuery = $db->getQuery(true)
            ->delete($db->quoteName('#__j2commerce_cartitems'))
            ->where($db->quoteName('j2commerce_cartitem_id') . ' = :itemId')
            ->bind(':itemId', $cartitemId, ParameterType::INTEGER);

        $db->setQuery($deleteQuery);

        if ($db->execute()) {
            CartHelper::flushCartCounts();
            CartHelper::touchCart((int) ($cartitem->cart_id ?? 0));
            J2CommerceHelper::plugin()->event('RemoveFromCart', [$item]);
            return true;
        }

        $this->setError(Text::_('COM_J2COMMERCE_CART_DELETE_ERROR'));
        return false;
    }

    /**
     * Validate cart item quantity.
     *
     * @param   object  $cartitem  Cart item object.
     * @param   float   $quantity  Desired quantity.
     *
     * @return  bool  True if valid.
     *
     * @since   6.0.0
     */
    public function validate(object $cartitem, float $quantity): bool
    {
        $cart = $this->getCart($this->getCartId(), false);

        if ($cart && $cart->cart_type !== 'cart') {
            return true;
        }

        if (
            $this->getQuantityDisplay($cartitem) !== self::QUANTITY_EDITABLE
            && $quantity !== (float) ($cartitem->product_qty ?? 0)
        ) {
            $this->setError(Text::_('COM_J2COMMERCE_CART_QUANTITY_FIXED'));

            return false;
        }

        $behavior = $this->getBehavior($cartitem->product_type ?: 'simple');

        if ($behavior && method_exists($behavior, 'onValidateCart')) {
            try {
                return $behavior->onValidateCart($this, $cartitem, $quantity);
            } catch (\Throwable $e) {
                Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');

                $this->setError(Text::_('COM_J2COMMERCE_ERROR_OCCURRED'));

                return false;
            }
        }

        return true;
    }

    /**
     * A line's quantity display (QUANTITY_*), chosen by its type's cart behavior; $item may be the bare cartitems row.
     * Fixed and hidden refuse edits of the line. Adding the item again still merges into it unless the type signs its
     * lines through BuildCartItemSignature.
     */
    public function getQuantityDisplay(object $item): string
    {
        $behavior = $this->getBehavior(($item->product_type ?? '') ?: 'simple');

        if (!$behavior || !method_exists($behavior, 'onGetCartQuantityDisplay')) {
            return self::QUANTITY_EDITABLE;
        }

        try {
            $display = $behavior->onGetCartQuantityDisplay($this, $item);
        } catch (\Throwable $e) {
            Log::add($behavior::class . '::onGetCartQuantityDisplay: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            return self::QUANTITY_EDITABLE;
        }

        return \in_array($display, [self::QUANTITY_FIXED, self::QUANTITY_HIDDEN], true) ? $display : self::QUANTITY_EDITABLE;
    }

    /**
     * Validate uploaded files.
     *
     * @param   array  $files  Files array.
     *
     * @return  array  Result with success/error info.
     *
     * @since   6.0.0
     */
    public function validate_files(array $files = []): array
    {
        $app  = Factory::getApplication();
        $json = [];

        if (\count($files) < 1) {
            $files = $app->getInput()->files->get('file');
        }

        $uploadResult = $this->uploadFile($files);

        if ($uploadResult === false) {
            $json['error'] = $this->getError();
        } else {
            J2CommerceHelper::plugin()->event('AfterValidateFiles', [&$json, &$uploadResult]);

            if (empty($json)) {
                $user   = Factory::getApplication()->getIdentity();
                $stored = UploadHelper::createPendingUpload(
                    $this->getCartId(),
                    (string) $uploadResult['original_name'],
                    (string) $uploadResult['mangled_name'],
                    (string) $uploadResult['saved_name'],
                    (string) $uploadResult['mime_type'],
                    (int) ($uploadResult['file_size'] ?? 0),
                    (int) ($user->id ?? 0)
                );

                if (!$stored) {
                    $json['error'] = Text::sprintf('COM_J2COMMERCE_UPLOAD_ERR_GENERIC_ERROR');
                }
            }
        }

        if (empty($json['error'])) {
            $json['name']    = $uploadResult['original_name'];
            $json['code']    = $uploadResult['mangled_name'];
            $json['success'] = Text::_('COM_J2COMMERCE_UPLOAD_SUCCESSFUL');
        }

        return $json;
    }

    /**
     * Replicates MediaHelper::canUpload's filename/extension/MIME/size/PHP-tag checks
     * inline so guests can upload product-option files when the Allow Guest Uploads
     * config flag is enabled, without flipping Joomla's global media restrictions.
     * Skips ONLY the user-group gate; every other security check is preserved.
     *
     * @param   array  $file  File array from $_FILES.
     *
     * @return  string|null  Error message, or null when the file is acceptable.
     *
     * @since   6.0.0
     */
    protected function validateGuestUpload(array $file): ?string
    {
        if (empty($file['name'])) {
            return Text::_('JLIB_MEDIA_ERROR_UPLOAD_INPUT');
        }

        if ($file['name'] !== File::makeSafe($file['name'])) {
            return Text::_('JLIB_MEDIA_ERROR_WARNFILENAME');
        }

        $parts = explode('.', $file['name']);

        if (\count($parts) < 2) {
            return Text::_('JLIB_MEDIA_ERROR_WARNFILETYPE');
        }

        array_shift($parts);
        $parts = array_map('strtolower', $parts);

        $executables = array_merge(MediaHelper::EXECUTABLES, InputFilter::FORBIDDEN_FILE_EXTENSIONS);

        if (array_intersect($parts, $executables)) {
            return Text::_('JLIB_MEDIA_ERROR_WARNFILETYPE');
        }

        $filetype    = array_pop($parts);
        $mediaParams = ComponentHelper::getParams('com_media');
        $allowable   = array_map('trim', explode(',', (string) $mediaParams->get('restrict_uploads_extensions', 'bmp,gif,jpg,jpeg,png,webp,avif,ico,mp3,m4a,mp4a,ogg,mp4,mp4v,mpeg,mov,odg,odp,ods,odt,pdf,png,ppt,txt,xcf,xls,csv')));

        if ($filetype === '' || !\in_array($filetype, $allowable, true)) {
            return Text::_('JLIB_MEDIA_ERROR_WARNFILETYPE');
        }

        // MediaHelper::canUpload() ends in a private isValidSvg() branch we cannot
        // reach from here. Rather than replicate the sanitiser and risk drifting
        // from it, deny SVG on the guest path outright — an unsanitised SVG for a
        // guest while authenticated users get the sanitiser is the wrong way round.
        if (\in_array($filetype, ['svg', 'svgz'], true)) {
            return Text::_('JLIB_MEDIA_ERROR_WARNFILETYPE');
        }

        $maxSize = (int) $mediaParams->get('upload_maxsize', 0) * 1024 * 1024;

        if ($maxSize > 0 && (int) ($file['size'] ?? 0) > $maxSize) {
            return Text::_('JLIB_MEDIA_ERROR_WARNFILETOOLARGE');
        }

        if (empty($file['tmp_name'])) {
            return Text::_('JLIB_MEDIA_ERROR_WARNFILETOOLARGE');
        }

        $mime = MediaHelper::getMimeType($file['tmp_name'], MediaHelper::isImage($file['tmp_name']));

        if ($mime === false) {
            return Text::_('JLIB_MEDIA_ERROR_WARNINVALID_MIME');
        }

        if ((int) $mediaParams->get('check_mime', 1) === 1) {
            $allowedMime = $mediaParams->get(
                'upload_mime',
                'image/jpeg,image/gif,image/png,image/bmp,image/webp,image/avif,application/msword,'
                    . 'application/excel,application/pdf,application/powerpoint,text/plain,application/x-zip'
            );
            $allowedMime = array_map('trim', explode(',', str_replace('\\', '', (string) $allowedMime)));

            if (!\in_array($mime, $allowedMime, true)) {
                return Text::sprintf('JLIB_MEDIA_ERROR_WARNINVALID_MIMETYPE', $mime);
            }
        }

        $content = file_get_contents($file['tmp_name']);

        if ($content !== false && preg_match('/\<\?php/i', $content)) {
            return Text::_('COM_J2COMMERCE_UPLOAD_FILE_PHP_TAGS');
        }

        return null;
    }

    /**
     * Upload file with validation.
     *
     * @param   array  $file         File array from $_FILES.
     * @param   bool   $checkUpload  Whether to validate upload.
     *
     * @return  array|false  Upload info array or false on failure.
     *
     * @since   6.0.0
     */
    protected function uploadFile(array $file, bool $checkUpload = true): array|false
    {
        if (!isset($file['name'])) {
            $this->setError(Text::_('COM_J2COMMERCE_ATTACHMENTS_ERR_NOFILE'));
            return false;
        }

        // Preserve the shopper's original filename for storage + display, then
        // sanitize a working copy so Joomla's File::makeSafe (called inside
        // MediaHelper::canUpload) accepts names with spaces and parens.
        $originalName = (string) $file['name'];
        $file['name'] = self::sanitizeUploadFileName($originalName);

        if ($checkUpload) {
            $app              = Factory::getApplication();
            $isGuest          = $app->getIdentity()?->guest ?? true;
            $j2cParams        = ComponentHelper::getParams('com_j2commerce');
            $allowGuestBypass = $isGuest && (int) $j2cParams->get('allow_guest_uploads', 0) === 1;

            if ($allowGuestBypass) {
                $err = $this->validateGuestUpload($file);

                if ($err !== null) {
                    $this->setError(Text::_('COM_J2COMMERCE_UPLOAD_ERR_MEDIAHELPER_ERROR') . ' ' . $err);
                    return false;
                }
            } else {
                $mediaHelper = new MediaHelper();

                if (!$mediaHelper->canUpload($file)) {
                    $errors = $app->getMessageQueue();

                    if (\count($errors)) {
                        $error = array_pop($errors);
                        $err   = $error['message'];
                    } else {
                        $err = '';
                    }

                    if (!empty($err)) {
                        $this->setError(Text::_('COM_J2COMMERCE_UPLOAD_ERR_MEDIAHELPER_ERROR') . ' ' . $err);
                    } else {
                        $this->setError(Text::_('COM_J2COMMERCE_UPLOAD_ERR_GENERIC_ERROR'));
                    }

                    return false;
                }

                // canUpload() only scans files it rejects; scan the ones it passed too.
                $content = file_get_contents($file['tmp_name']);

                if ($content !== false && preg_match('/\<\?php/i', $content)) {
                    $this->setError(Text::_('COM_J2COMMERCE_UPLOAD_ERR_MEDIAHELPER_ERROR') . ' ' . Text::_('COM_J2COMMERCE_UPLOAD_FILE_PHP_TAGS'));
                    return false;
                }
            }
        }

        $attachmentRoot = ConfigHelper::getAttachmentAbsolutePath();

        if ($attachmentRoot === null) {
            $this->setError(Text::_('COM_J2COMMERCE_UPLOAD_ERROR_FOLDER_PERMISSION_ERROR'));
            return false;
        }

        $cartId       = $this->getCartId();
        $uploadFolder = $attachmentRoot . '/tmp/' . $cartId;

        if (!is_dir($uploadFolder) && !mkdir($uploadFolder, 0755, true) && !is_dir($uploadFolder)) {
            $this->setError(Text::_('COM_J2COMMERCE_UPLOAD_ERROR_FOLDER_PERMISSION_ERROR'));
            return false;
        }

        UploadHelper::ensureIndexHtml($uploadFolder);

        $extension   = strtolower(File::getExt($file['name']));
        $name        = UploadHelper::randomToken() . ($extension !== '' ? '.' . $extension : '');
        $mangledname = UploadHelper::randomToken();
        $filepath    = $uploadFolder . '/' . $name;

        if (!move_uploaded_file($file['tmp_name'], $filepath)) {
            $this->setError(Text::_('COM_J2COMMERCE_UPLOAD_ERR_CANTJFILEUPLOAD'));
            return false;
        }

        // Get MIME type
        if (\function_exists('mime_content_type')) {
            $mime = mime_content_type($filepath);
        } elseif (\function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime  = finfo_file($finfo, $filepath);
        } else {
            $mime = 'application/octet-stream';
        }

        return [
            'original_name' => $originalName,
            'mangled_name'  => $mangledname,
            'saved_name'    => $name,
            'mime_type'     => $mime,
            'file_size'     => filesize($filepath) ?: 0,
        ];
    }

    /**
     * Sanitize an uploaded filename to satisfy Joomla's File::makeSafe rules
     * while preserving the original extension.
     */
    protected static function sanitizeUploadFileName(string $name): string
    {
        $name = html_entity_decode($name, ENT_QUOTES, 'UTF-8');
        $info = pathinfo($name);
        $base = $info['filename'] ?? '';
        $ext  = isset($info['extension']) ? '.' . $info['extension'] : '';

        $base = preg_replace('/[^A-Za-z0-9_\-]/', '_', $base) ?? '';
        $base = trim($base, '_');

        if ($base === '') {
            $base = 'upload';
        }

        return $base . $ext;
    }

    /**
     * Get cart URL.
     *
     * @return  string  Cart URL.
     *
     * @since   6.0.0
     */
    public function getCartUrl(): string
    {
        $url = J2CommerceHelper::platform()->getCartUrl();

        J2CommerceHelper::plugin()->event('GetCartLink', [&$url]);

        return $url;
    }

    /**
     * Get checkout URL.
     *
     * @return  string  Checkout URL.
     *
     * @since   6.0.0
     */
    public function getCheckoutUrl(): string
    {
        $url = RouteHelper::getActiveCheckoutUrl();

        J2CommerceHelper::plugin()->event('GetCheckoutLink', [&$url]);

        return $url;
    }

    /**
     * Get continue shopping URL configuration.
     *
     * @return  object  Object with 'type' and 'url' properties.
     *
     * @since   6.0.0
     */
    public function getContinueShoppingUrl(): object
    {
        $params = J2CommerceHelper::config();
        $type   = $params->get('config_continue_shopping_page', 'previous');

        $item       = new CMSObject();
        $item->type = $type;

        switch ($type) {
            case 'menu':
                $menuItemid = $params->get('continue_shopping_page_menu', '');

                if (empty($menuItemid)) {
                    $item->url  = '';
                    $item->type = 'previous';
                } else {
                    $app      = Factory::getApplication();
                    $menu     = $app->getMenu('site');
                    $menuItem = $menu->getItem($menuItemid);

                    if (\is_object($menuItem)) {
                        $item->url = Route::_($menuItem->link . '&Itemid=' . $menuItem->id, false);
                    } else {
                        $item->url  = '';
                        $item->type = 'previous';
                    }
                }
                break;

            case 'url':
                $customUrl = $params->get('config_continue_shopping_page_url', '');

                if (empty($customUrl)) {
                    $item->url  = '';
                    $item->type = 'previous';
                } else {
                    $item->url = $customUrl;
                }
                break;

            case 'previous':
            default:
                $item->url = '';
                break;
        }

        J2CommerceHelper::plugin()->event('GetContinueShoppingUrl', [&$item]);

        return $item;
    }

    /**
     * Get empty cart redirect URL.
     *
     * @return  string|null  Redirect URL or null.
     *
     * @since   6.0.0
     */
    public function getEmptyCartRedirectUrl(): ?string
    {
        $app = Factory::getApplication();

        // On the site the active menu item's params are merged over the component's, so a cart
        // or checkout menu item can name its own destination. Registry::merge() skips empty
        // values, which is what makes the fields' "Use Global" option fall back to config.xml.
        $params = $app->isClient('site') ? $app->getParams('com_j2commerce') : J2CommerceHelper::config();
        $type   = $params->get('config_cart_empty_redirect', 'cart');
        $url    = '';

        switch ($type) {
            case 'homepage':
                $menu    = $app->getMenu('site');
                $default = $menu->getDefault($app->getLanguage()->getTag());
                $url     = $default ? Route::_($default->link . '&Itemid=' . $default->id, false) : Route::_('index.php', false);
                break;

            case 'menu':
                $menuItemid = $params->get('continue_cart_redirect_menu', '');

                if (!empty($menuItemid)) {
                    $menu     = $app->getMenu('site');
                    $menuItem = $menu->getItem($menuItemid);

                    if (\is_object($menuItem)) {
                        $url = Route::_($menuItem->link . '&Itemid=' . $menuItem->id, false);
                    }
                }
                break;

            case 'url':
                $url = $params->get('config_cart_redirect_page_url', '');
                break;

            case 'cart':
            default:
                $url = '';
                break;
        }

        return $url ?: null;
    }

    /** Resolved (and memoised) through CartHelper — never creates a cart, so an ownership probe has no side effect. */
    public function getCartId(): int
    {
        return $this->resolvedCartId ??= (int) ($this->getCart(0, false)->j2commerce_cart_id ?? 0);
    }

    /**
     * Set cart type.
     *
     * @param   string  $type  Cart type (cart, wishlist, etc.).
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function setCartType(string $type = 'cart'): void
    {
        $this->cart_type = $type;
    }

    /**
     * Get cart type.
     *
     * @return  string  Cart type.
     *
     * @since   6.0.0
     */
    public function getCartType(): string
    {
        return $this->cart_type;
    }

    /**
     * Get behavior class name for product type.
     *
     * A type with no behavior of its own deliberately gets none: CartDefault recomputes
     * pricing from the master variant, which would overwrite a price an unhandled type
     * computed for itself. Product-level data such as taxprofile_id reaches those lines
     * from the CartItems query instead.
     *
     * @param   string  $productType  Product type (simple, variable, etc.).
     *
     * @return  string|null  Fully qualified class name or null.
     *
     * @since   6.0.0
     */
    protected function getBehaviorClass(string $productType): ?string
    {
        $className = 'J2Commerce\\Component\\J2commerce\\Administrator\\Model\\Behavior\\' .
            $this->behavior_prefix . ucfirst($productType);

        return class_exists($className) ? $className : null;
    }

    /** Core behavior first; otherwise the first onJ2CommerceGetCartBehavior result exposing a cart hook. */
    protected function getBehavior(string $productType): ?object
    {
        $behaviorClass = $this->getBehaviorClass($productType);

        if ($behaviorClass) {
            return new $behaviorClass();
        }

        if (!\array_key_exists($productType, $this->pluginBehaviors)) {
            $results = J2CommerceHelper::plugin()->eventWithArray(self::PLUGIN_BEHAVIOR_EVENT, ['product_type' => $productType]);

            $this->pluginBehaviors[$productType] = null;

            foreach ($results as $result) {
                if (
                    \is_object($result)
                    && (method_exists($result, 'onBeforeAddCartItem')
                        || method_exists($result, 'onGetCartItems')
                        || method_exists($result, 'onValidateCart')
                        || method_exists($result, 'onGetCartQuantityDisplay'))
                ) {
                    $this->pluginBehaviors[$productType] = $result;
                    break;
                }
            }
        }

        return $this->pluginBehaviors[$productType];
    }

    /**
     * Method to get a table object.
     *
     * @param   string  $name     The table name.
     * @param   string  $prefix   The table prefix.
     * @param   array   $options  Configuration array.
     *
     * @return  Table  A Table object.
     *
     * @since   6.0.0
     */
    public function getTable($name = 'Cart', $prefix = 'Administrator', $options = []): Table
    {
        return parent::getTable($name, $prefix, $options);
    }
}
