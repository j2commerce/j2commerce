<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Site\Controller;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use J2Commerce\Component\J2commerce\Administrator\Helper\CartHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\CartOrder;
use J2Commerce\Component\J2commerce\Administrator\Helper\CartReminderHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ConfigHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\CustomFieldHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\InventoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ProductHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\UploadHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\UtilitiesHelper;
use J2Commerce\Component\J2commerce\Administrator\Model\CartModel;
use J2Commerce\Component\J2commerce\Administrator\Model\CouponModel;
use J2Commerce\Component\J2commerce\Site\Service\CheckoutPlacementService;
use Joomla\CMS\Factory;
use Joomla\CMS\Helper\ModuleHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\ParameterType;

/**
 * Carts Controller for site frontend
 *
 * Handles cart operations: add, update, remove, coupons, vouchers, shipping estimation
 *
 * @since  6.0.0
 */
class CartsController extends BaseController
{
    /**
     * Get the cart model from admin
     *
     * @return  CartModel
     *
     * @since   6.0.0
     */
    protected function getCartModel(): CartModel
    {
        /** @var CartModel $model */
        $model = $this->app->bootComponent('com_j2commerce')
            ->getMVCFactory()
            ->createModel('Cart', 'Administrator', ['ignore_request' => true]);

        return $model;
    }

    /**
     * Validate CSRF token for AJAX endpoints without triggering redirects.
     *
     * Joomla's Session::checkToken() and BaseController::checkToken() both
     * redirect to the homepage when the session is new (e.g., after login or
     * session regeneration). This breaks AJAX endpoints that need JSON responses.
     * This method performs the same token validation without any redirect.
     *
     * @return  bool  True if the token is valid, false otherwise.
     *
     * @since   6.0.0
     */
    private function validateAjaxToken(): bool
    {
        $token = Session::getFormToken();

        // Check X-CSRF-Token header first (for fetch/XHR); timing-safe comparison.
        $headerToken = (string) $this->input->server->get('HTTP_X_CSRF_TOKEN', '', 'alnum');

        if ($headerToken !== '' && hash_equals($token, $headerToken)) {
            return true;
        }

        // Then check POST body (truthy check, matching Joomla's Session::checkToken behavior)
        return (bool) $this->input->post->get($token, '', 'alnum');
    }

    /**
     * Start output buffering for AJAX methods.
     *
     * Captures any stray PHP output (warnings, notices, deprecations) that would
     * otherwise corrupt the JSON response. Must be paired with sendJsonResponse().
     *
     * @return  void
     *
     * @since   6.0.0
     */
    private function startAjaxBuffer(): void
    {
        ob_start();
    }

    /**
     * Send a JSON response and close the application.
     *
     * Cleans the AJAX output buffer started by startAjaxBuffer(), logs any stray
     * output (PHP warnings, etc.) that would have corrupted the JSON, sets the
     * proper Content-Type header, and sends the JSON response.
     *
     * @param   array|object  $data  The data to encode as JSON
     *
     * @return  never
     *
     * @since   6.0.0
     */
    private function sendJsonResponse(array|object $data): void
    {
        // Discard any stray output (PHP warnings, notices) that would corrupt JSON
        ob_end_clean();

        $this->app->setHeader('Content-Type', 'application/json; charset=utf-8', true);
        $this->app->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
        $this->app->setHeader('X-Content-Type-Options', 'nosniff', true);
        // close() is exit() — without this the queued headers never reach the client.
        $this->app->sendHeaders();

        echo json_encode($data);
        $this->app->close();
    }

    /**
     * Re-fetch shipping rates from plugins and validate the current selection.
     *
     * Called before rendering cart totals so that quantity/item changes that push
     * the order outside a shipping rate range are detected. If the previously
     * selected method is no longer offered, the first method is auto-selected.
     */
    private function refreshShippingMethods(): void
    {
        $session = $this->app->getSession();

        // Only refresh when the user explicitly used the cart estimator.
        // shipping_country_id is also set by checkout, so it cannot be used
        // as the guard here — it would cause shipping methods to bleed through
        // to the cart page after the user has entered their checkout address.
        if (!$session->get('force_calculate_shipping', 0, 'j2commerce')) {
            return;
        }

        /** @var \J2Commerce\Component\J2commerce\Site\Model\CartsModel $cartsModel */
        $cartsModel = $this->getModel('Carts');
        $items      = $cartsModel->getItems();

        // Cart is empty -- clear shipping session data
        if (empty($items)) {
            $session->clear('shipping_methods', 'j2commerce');
            $session->clear('shipping_values', 'j2commerce');
            $session->clear('force_calculate_shipping', 'j2commerce');

            return;
        }

        $order   = OrderHelper::getInstance()->populateOrder($items)->getOrder();
        $methods = J2CommerceHelper::plugin()->eventWithArray('GetShippingRates', [$order, 'estimate']);

        $methods = CartOrder::sortShippingRates($methods, ConfigHelper::autoApplyShippingRate());
        $methods = array_values(array_filter($methods, [CartOrder::class, 'rateChargesAreValid']));

        $session->set('shipping_methods', $methods, 'j2commerce');

        if (empty($methods)) {
            $session->clear('shipping_methods', 'j2commerce');
            $session->clear('shipping_values', 'j2commerce');

            return;
        }

        // Validate current selection against refreshed methods
        $shippingValues = $session->get('shipping_values', [], 'j2commerce');
        $selectedName   = $shippingValues['shipping_name'] ?? '';
        $found          = false;

        foreach ($methods as $method) {
            if (($method['name'] ?? '') === $selectedName) {
                $found = true;

                // Sync tax data from fresh rate (amounts/class may have changed). The resolved
                // marker is rewritten alongside the amount so it always speaks for this rate.
                $shippingValues['shipping_tax']          = $method['tax'] ?? 0;
                $shippingValues['shipping_tax_class_id'] = $method['tax_class_id'] ?? 0;
                $shippingValues['shipping_price']        = $method['price'] ?? 0;
                $shippingValues['shipping_tax_resolved'] = CartOrder::rateTaxIsResolved($method);
                $session->set('shipping_values', $shippingValues, 'j2commerce');
                break;
            }
        }

        // Current selection is still valid -- keep it
        if ($found) {
            return;
        }

        // Auto-select the first method -- cheapest when auto-select is on, otherwise
        // the one the plugin ordering puts first
        $default = $methods[0];

        $session->set('shipping_values', [
            'shipping_name'         => $default['name'],
            'shipping_price'        => $default['price'],
            'shipping_tax'          => $default['tax'],
            'shipping_tax_class_id' => $default['tax_class_id'] ?? 0,
            'shipping_extra'        => $default['extra'],
            'shipping_code'         => $default['code'],
            'shipping_plugin'       => $default['element'],
            'shipping_tax_resolved' => CartOrder::rateTaxIsResolved($default),
        ], 'j2commerce');
    }

    private function getProductNameByProductId(int $productId): string
    {
        if ($productId <= 0) {
            return 'Unknown Product';
        }

        $db    = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('c.title'))
            ->from($db->quoteName('#__j2commerce_products', 'p'))
            ->innerJoin($db->quoteName('#__content', 'c') . ' ON ' . $db->quoteName('c.id') . ' = ' . $db->quoteName('p.product_source_id'))
            ->where($db->quoteName('p.j2commerce_product_id') . ' = :productId')
            ->bind(':productId', $productId, ParameterType::INTEGER);

        $db->setQuery($query);

        return $db->loadResult() ?: 'Unknown Product';
    }

    /**
     * Add item to cart
     *
     * Handles both AJAX and regular form submissions. For AJAX requests,
     * returns JSON response with proper content-type header.
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function addItem(): void
    {
        // Check if AJAX submission early to ensure JSON response on errors
        $ajax = $this->input->getInt('ajax', 0);

        // Buffer output to prevent PHP warnings from corrupting JSON response
        if ($ajax) {
            $this->startAjaxBuffer();

            if (!$this->validateAjaxToken()) {
                $this->sendJsonResponse(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
            }
        } else {
            $this->checkToken();
        }

        try {
            $model  = $this->getCartModel();
            $result = $model->addCartItem();

            $json = [];
            if (\is_object($result)) {
                $json = (array) $result;
            } elseif (\is_array($result)) {
                $json = $result;
            }

            // Log to action log on success
            if (!empty($json['success'])) {
                $logProductId   = $this->input->getInt('product_id', 0);
                $logProductName = $this->getProductNameByProductId($logProductId);
                $logQuantity    = $this->input->getInt('product_qty', 1);
                PluginHelper::importPlugin('actionlog');
                $this->app->getDispatcher()->dispatch(
                    'onJ2CommerceAfterAddToCart',
                    new \Joomla\Event\Event('onJ2CommerceAfterAddToCart', [$logProductName, $logProductId, $logQuantity])
                );
            }

            $config  = J2CommerceHelper::config();
            $cartUrl = $model->getCartUrl();

            if ($ajax) {
                if (!empty($json['success'])) {
                    if ($config->get('addtocart_action', 1) == 3) {
                        $json['redirect'] = $cartUrl;
                    }
                }

                $json['product_redirect'] = J2CommerceHelper::platform()->getProductUrl([
                    'task' => 'view',
                    'id'   => $this->input->getInt('product_id'),
                ]);

                // Messages queued during the add (e.g. by a plugin) are never rendered by a JSON reply.
                // A caller that can show them sends return_messages=1: they are returned, or kept for the
                // next page when it redirects. Other callers keep the queue untouched, as before.
                // getMessageQueue() skips the session copy when the request already queued something,
                // so merge it here: nothing waiting is dropped and nothing is shown twice.
                $session = $this->app->getSession();
                $queue   = [];

                if ($this->input->getInt('return_messages', 0) === 1) {
                    $queue = $this->app->getMessageQueue(true);

                    foreach ((array) $session->get('application.queue', []) as $pending) {
                        if (!\in_array($pending, $queue, false)) {
                            $queue[] = $pending;
                        }
                    }
                }

                if ($queue !== []) {
                    if (!empty($json['redirect'])) {
                        $session->set('application.queue', $queue);
                    } else {
                        $session->set('application.queue', []);

                        foreach ($queue as $message) {
                            $json['messages'][$message['type'] ?? 'message'][] = (string) ($message['message'] ?? '');
                        }
                    }
                }

                $this->sendJsonResponse($json);
            } else {
                $return = $this->input->getBase64('return');

                if (!empty($return)) {
                    $returnUrl = $this->validateInternalRedirect(base64_decode($return), $cartUrl);
                } else {
                    $returnUrl = $cartUrl;
                }

                if (!empty($json['success'])) {
                    $this->setRedirect($cartUrl, Text::_('COM_J2COMMERCE_ITEM_ADDED_TO_CART'), 'success');
                } elseif (!empty($json['error'])) {
                    $error = UtilitiesHelper::errorsToString($json['error']);
                    $this->setRedirect($returnUrl, $error, 'error');
                } else {
                    $this->setRedirect($returnUrl);
                }
            }
        } catch (\Exception $e) {
            // Add-to-cart business rules (stock, min/max quantity, required options)
            // are returned in $json['error'] above; anything reaching here is an
            // infrastructure fault, so the shopper only sees a generic message.
            Log::add('carts.addItem failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            if ($ajax) {
                $this->sendJsonResponse([
                    'success' => 0,
                    'error'   => ['general' => Text::_('COM_J2COMMERCE_ERR_GENERIC')],
                ]);
            } else {
                // For non-AJAX, redirect with error message
                $this->setRedirect(
                    Route::_('index.php?option=com_j2commerce&view=carts'),
                    Text::_('COM_J2COMMERCE_ERR_GENERIC'),
                    'error'
                );
            }
        }
    }

    /**
     * Force shipping validation
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function forceshipping(): void
    {
        $this->startAjaxBuffer();

        if (!$this->validateAjaxToken()) {
            $this->sendJsonResponse(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
        }

        $json = J2CommerceHelper::plugin()->eventWithArray('ValidateShipping');

        $this->sendJsonResponse($json);
    }

    /**
     * Update cart quantities
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function update(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->checkToken();

        UtilitiesHelper::clearCache();

        $model  = $this->getCartModel();
        $result = $model->update();

        if (isset($result['error'])) {
            $msg = $result['error'];
        } else {
            $msg = Text::_('COM_J2COMMERCE_CART_UPDATED_SUCCESSFULLY');
        }

        $url = $model->getCartUrl();
        $this->setRedirect($url, $msg, 'notice');
    }

    /**
     * Clear all items from cart
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function clearCart(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->checkToken();

        UtilitiesHelper::clearCache();

        $model = $this->getCartModel();
        $items = $model->getItems();

        foreach ($items as $item) {
            $cartitem = $this->factory->createTable('Cartitem', 'Administrator');

            if ($cartitem->delete($item->j2commerce_cartitem_id)) {
                J2CommerceHelper::plugin()->event('RemoveFromCart', [$item]);
            }
        }

        $msg = Text::_('COM_J2COMMERCE_CART_CLEAR_SUCCESSFULLY');
        $url = $model->getCartUrl();
        $this->setRedirect($url, $msg, 'notice');
    }

    /**
     * Clear all items from cart via AJAX
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function clearCartAjax(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->startAjaxBuffer();

        $json = [];

        if (!$this->validateAjaxToken()) {
            $json['success'] = false;
            $json['message'] = Text::_('JINVALID_TOKEN');
            $this->sendJsonResponse($json);
        }

        UtilitiesHelper::clearCache();

        try {
            $model = $this->getCartModel();
            $items = $model->getItems();

            foreach ($items as $item) {
                $cartitem = $this->factory->createTable('Cartitem', 'Administrator');

                if ($cartitem->delete($item->j2commerce_cartitem_id)) {
                    J2CommerceHelper::plugin()->event('RemoveFromCart', [$item]);
                }
            }

            // Clear coupon, voucher, and shipping session data
            $session = $this->app->getSession();
            $session->clear('coupon', 'j2commerce');
            $session->clear('voucher', 'j2commerce');
            $session->clear('shipping_values', 'j2commerce');
            $session->clear('shipping_methods', 'j2commerce');
            $session->clear('order_fees', 'j2commerce');

            // Actionlog: track cart clear
            PluginHelper::importPlugin('actionlog');
            $this->app->getDispatcher()->dispatch(
                'onJ2CommerceAfterClearCart',
                new \Joomla\Event\Event('onJ2CommerceAfterClearCart', [])
            );

            $json['success'] = true;
            $json['message'] = Text::_('COM_J2COMMERCE_CART_CLEAR_SUCCESSFULLY');
        } catch (\Exception $e) {
            Log::add('carts.clearCartAjax failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            $json['success'] = false;
            $json['message'] = Text::_('COM_J2COMMERCE_ERR_GENERIC');
        }

        $this->sendJsonResponse($json);
    }

    /**
     * Remove single item from cart
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function remove(): void
    {
        $this->checkToken();
        UtilitiesHelper::clearCache();
        UtilitiesHelper::sendNoCacheHeaders();

        $model = $this->getCartModel();

        if ($model->deleteItem()) {
            $msg = Text::_('COM_J2COMMERCE_CART_UPDATED_SUCCESSFULLY');
        } else {
            $msg = Text::_('COM_J2COMMERCE_CART_DELETE_ERROR');
        }

        $url = $model->getCartUrl();
        $this->setRedirect($url, $msg, 'notice');
    }

    /**
     * Remove single item from cart via AJAX
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function removeAjax(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->startAjaxBuffer();

        $json = [];

        if (!$this->validateAjaxToken()) {
            $json['success'] = false;
            $json['message'] = Text::_('JINVALID_TOKEN');
            $this->sendJsonResponse($json);
        }

        UtilitiesHelper::clearCache();

        $model      = $this->getCartModel();
        $cartitemId = $this->input->getInt('cartitem_id', 0);

        if (!$cartitemId) {
            $json['success'] = false;
            $json['message'] = Text::_('COM_J2COMMERCE_INVALID_CART_ITEM');
            $this->sendJsonResponse($json);
        }

        try {
            $cartitem = $this->factory->createTable('Cartitem', 'Administrator');
            $cartitem->load($cartitemId);

            // Ownership check: verify cartitem belongs to the current user's cart
            $cart          = $model->getCart(0, false);
            $currentCartId = $cart ? (int) $cart->j2commerce_cart_id : 0;

            if (!$cartitem->j2commerce_cartitem_id || (int) $cartitem->cart_id !== $currentCartId) {
                $json['success'] = false;
                $json['message'] = Text::_('COM_J2COMMERCE_CART_ITEM_NOT_FOUND');
                $this->sendJsonResponse($json);
            }

            if ($cartitem->j2commerce_cartitem_id) {
                if ($cartitem->delete($cartitemId)) {
                    J2CommerceHelper::plugin()->event('RemoveFromCart', [$cartitem]);

                    // Actionlog: track removal with product name
                    $logRemoveProductName = $this->getProductNameByProductId((int) ($cartitem->product_id ?? 0));
                    PluginHelper::importPlugin('actionlog');
                    $this->app->getDispatcher()->dispatch(
                        'onJ2CommerceAfterRemoveFromCart',
                        new \Joomla\Event\Event('onJ2CommerceAfterRemoveFromCart', [$logRemoveProductName, (int) ($cartitem->product_id ?? 0)])
                    );

                    $json['success']  = true;
                    $json['message']  = Text::_('COM_J2COMMERCE_CART_UPDATED_SUCCESSFULLY');
                    $json['redirect'] = $model->getCartUrl();
                } else {
                    $json['success'] = false;
                    $json['message'] = Text::_('COM_J2COMMERCE_ERROR_REMOVING_ITEM');
                }
            }
        } catch (\Exception $e) {
            Log::add('carts.removeAjax failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            $json['success'] = false;
            $json['message'] = Text::_('COM_J2COMMERCE_ERR_GENERIC');
        }

        $this->sendJsonResponse($json);
    }

    /**
     * Update item quantity via AJAX
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function updateQuantityAjax(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->startAjaxBuffer();

        $json = [];

        if (!$this->validateAjaxToken()) {
            $json['success'] = false;
            $json['message'] = Text::_('JINVALID_TOKEN');
            $this->sendJsonResponse($json);
        }

        UtilitiesHelper::clearCache();

        $cartitemId = $this->input->getInt('cartitem_id', 0);
        $newQty     = $this->input->getInt('qty', 1);

        if (!$cartitemId) {
            $json['success'] = false;
            $json['message'] = Text::_('COM_J2COMMERCE_INVALID_CART_ITEM');
            $this->sendJsonResponse($json);
        }

        if ($newQty < 1) {
            $newQty = 1;
        }

        try {
            // Load the cart item
            $cartitem = $this->factory->createTable('Cartitem', 'Administrator');

            if (!$cartitem->load($cartitemId)) {
                $json['success'] = false;
                $json['message'] = Text::_('COM_J2COMMERCE_CART_ITEM_NOT_FOUND');
                $this->sendJsonResponse($json);
            }

            // Ownership check: verify cartitem belongs to the current user's cart
            $model         = $this->getCartModel();
            $cart          = $model->getCart(0, false);
            $currentCartId = $cart ? (int) $cart->j2commerce_cart_id : 0;

            if ((int) $cartitem->cart_id !== $currentCartId) {
                $json['success'] = false;
                $json['message'] = Text::_('COM_J2COMMERCE_CART_ITEM_NOT_FOUND');
                $this->sendJsonResponse($json);
            }

            $originalQty = (int) $cartitem->product_qty;

            // Validate quantity against min/max constraints
            // Load product to get constraints
            $db        = Factory::getContainer()->get('DatabaseDriver');
            $variantId = (int) $cartitem->variant_id;

            $query = $db->getQuery(true)
                ->select([
                    'v.quantity_restriction',
                    'v.min_sale_qty',
                    'v.max_sale_qty',
                    'v.use_store_config_min_sale_qty',
                    'v.use_store_config_max_sale_qty',
                    'v.manage_stock',
                    'v.availability',
                    'v.price',
                    'COALESCE(pq.quantity, 0) as stock_qty',
                ])
                ->from($db->quoteName('#__j2commerce_variants', 'v'))
                ->join('LEFT', $db->quoteName('#__j2commerce_productquantities', 'pq'), 'pq.variant_id = v.j2commerce_variant_id')
                ->where($db->quoteName('v.j2commerce_variant_id') . ' = :variantId')
                ->bind(':variantId', $variantId, ParameterType::INTEGER);

            $db->setQuery($query);
            $productInfo = $db->loadObject();

            $hasRestriction = !empty($productInfo->quantity_restriction);
            $otherQty       = max(0, ProductHelper::getShopperCartQuantity($variantId, $currentCartId) - $originalQty);

            if ($hasRestriction) {
                ProductHelper::applyQuantityRestriction($productInfo);

                $restrictedMin = (int) ($productInfo->min_sale_qty ?? 0);
                $restrictedMax = (int) ($productInfo->max_sale_qty ?? 0);

                // The limits cover the whole cart, so this line only has to supply what the others do not
                $lineMin = $restrictedMin - $otherQty;
                $lineMax = max(1, $originalQty, $restrictedMax - $otherQty);

                if ($restrictedMin > 1 && $newQty < $lineMin) {
                    $newQty          = $lineMin;
                    $json['message'] = Text::sprintf('COM_J2COMMERCE_MINIMUM_QUANTITY_REQUIRED', $restrictedMin);
                }

                if ($restrictedMax > 0 && $newQty > $lineMax) {
                    $newQty          = $lineMax;
                    $json['message'] = Text::sprintf('COM_J2COMMERCE_MAXIMUM_QUANTITY_ALLOWED', $restrictedMax);
                }
            }

            // Safety floor: quantity can never be less than 1
            if ($newQty < 1) {
                $newQty = 1;
            }

            // Each product type checks its own stock, which may be held on its parts
            if (!$model->validate($cartitem, (float) $newQty)) {
                $message   = $model->getError() ?: Text::_('COM_J2COMMERCE_ERROR_UPDATING_CART');
                $available = (int) ($productInfo->stock_qty ?? 0) - $otherQty;

                // Give what this line can hold when the product's own stock is the reason
                if (
                    $message === Text::_('COM_J2COMMERCE_STOCK_OUT_OF_STOCK')
                    && $productInfo
                    && $productInfo->manage_stock
                    && !InventoryHelper::isMarkedOutOfStock($productInfo)
                    && $available > 0
                    && $newQty > $available
                ) {
                    $message = Text::sprintf('COM_J2COMMERCE_NOT_ENOUGH_STOCK', $available);
                }

                $json['success']      = false;
                $json['message']      = $message;
                $json['original_qty'] = $originalQty;
                $this->sendJsonResponse($json);
            }

            // Update the cart item quantity
            $cartitem->product_qty = $newQty;

            if ($cartitem->store()) {
                // Actionlog: track quantity change with product name
                // NOTE: Joomla's plg_system_actionlogs auto-imports actionlog plugins on onAfterInitialise,
                // so our plg_actionlog_j2commerce subscriber is already registered. We dispatch once here.
                // Do NOT also call J2CommerceHelper::plugin()->event('AfterUpdateCartQuantity', ...)
                // as it dispatches the same event name and would cause duplicate log entries.
                $logUpdateProductName = $this->getProductNameByProductId((int) ($cartitem->product_id ?? 0));
                $this->app->getDispatcher()->dispatch(
                    'onJ2CommerceAfterUpdateCartQuantity',
                    new \Joomla\Event\Event('onJ2CommerceAfterUpdateCartQuantity', [$logUpdateProductName, $originalQty, $newQty])
                );

                $json['success']  = true;
                $json['qty']      = $newQty;
                $json['redirect'] = $model->getCartUrl();

                // Get the refreshed order with recalculated totals
                // Use the site CartsModel to get the order with proper line item calculations
                /** @var \J2Commerce\Component\J2commerce\Site\Model\CartsModel $cartsModel */
                $cartsModel = $this->getModel('Carts');
                $order      = $cartsModel->getOrder();

                if ($order) {
                    $currency             = J2CommerceHelper::currency();
                    $params               = J2CommerceHelper::config();
                    $checkoutPriceDisplay = (int) $params->get('checkout_price_display_options', 0);

                    // Find the updated item in the order and get its calculated line total
                    $orderItems = $order->getItems();
                    foreach ($orderItems as $orderItem) {
                        $itemCartId = $orderItem->cartitem_id ?? $orderItem->j2commerce_cartitem_id ?? 0;
                        if ((int) $itemCartId === $cartitemId) {
                            $lineTotal          = $order->get_formatted_lineitem_total($orderItem, $checkoutPriceDisplay);
                            $json['line_total'] = $currency->format($lineTotal);
                            break;
                        }
                    }
                }

                if (!isset($json['message'])) {
                    $json['message'] = Text::_('COM_J2COMMERCE_CART_UPDATED_SUCCESSFULLY');
                }
            } else {
                $json['success']      = false;
                $json['message']      = Text::_('COM_J2COMMERCE_ERROR_UPDATING_CART');
                $json['original_qty'] = $originalQty;
            }
        } catch (\Throwable $e) {
            Log::add('carts.updateQuantityAjax failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            $json['success']      = false;
            $json['message']      = Text::_('COM_J2COMMERCE_ERR_GENERIC');
            $json['original_qty'] = $originalQty ?? 1;
        }

        $this->sendJsonResponse($json);
    }

    /**
     * Get cart totals HTML via AJAX
     *
     * Returns the rendered cart totals section for updating without full page reload.
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function getTotalsAjax(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->startAjaxBuffer();

        $json = [];

        if (!$this->validateAjaxToken()) {
            $json['success'] = false;
            $json['message'] = Text::_('JINVALID_TOKEN');
            $this->sendJsonResponse($json);
        }

        UtilitiesHelper::clearCache();

        // Refresh shipping methods so stale selections are corrected before
        // the order is built and totals rendered.
        $this->refreshShippingMethods();

        try {
            // Get the view and model
            $view = $this->getView('Carts', 'Html', '', ['base_path' => $this->basePath]);

            /** @var \J2Commerce\Component\J2commerce\Site\Model\CartsModel $model */
            $model = $this->getModel('Carts');
            $view->setModel($model, true);
            $view->document = $this->app->getDocument();

            // CRITICAL: Populate view properties needed by default_totals.php
            // The template requires $this->order and $this->checkout_url.
            // Use the menu-item params (same as HtmlView::display()) so the
            // 'framework' field resolves correctly when registering paths.
            $view->params       = $this->app->getParams();
            $view->currency     = $model->getCurrency();
            $view->order        = $model->getOrder();
            $view->checkout_url = $model->getCheckoutUrl();

            // Register framework-specific template paths (bootstrap5/ or
            // uikit/) — display() normally does this, but AJAX bypasses it.
            $view->registerFrameworkTemplatePaths($this->app);

            // Capture the totals template output
            ob_start();
            $view->setLayout('default');
            echo $view->loadTemplate('totals');
            $html = ob_get_clean();

            // Also render shipping methods for estimate flow
            $view->shipping_methods = $model->getShippingMethods();
            $view->shipping_values  = $model->getShippingValues();

            ob_start();
            echo $view->loadTemplate('shipping');
            $shippingHtml = ob_get_clean();

            $json['success']       = true;
            $json['html']          = $html;
            $json['shipping_html'] = $shippingHtml;
        } catch (\Exception $e) {
            Log::add('carts.getTotalsAjax failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            $json['success'] = false;
            $json['message'] = Text::_('COM_J2COMMERCE_ERR_GENERIC');
        }

        $this->sendJsonResponse($json);
    }

    /**
     * AJAX mini cart update
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function ajaxmini(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->startAjaxBuffer();

        $db     = Factory::getContainer()->get('DatabaseDriver');
        $levels = $this->app->getIdentity()->getAuthorisedViewLevels();
        $now    = Factory::getDate()->toSql();
        $tag    = $this->app->getLanguage()->getTag();

        // Access, language and publish-window filters as in ModuleHelper::getModuleList(). Menu assignment
        // is skipped: the request carries no Itemid, and the page script only replaces modules it already shows.
        $load = function (array $languages) use ($db, $levels, $now): array {
            $moduleName = 'mod_j2commerce_cart';
            $query      = $db->createQuery()
                ->select($db->quoteName(['id', 'title', 'module', 'position', 'content', 'showtitle', 'params']))
                ->from($db->quoteName('#__modules'))
                ->where($db->quoteName('module') . ' = :moduleName')
                ->where($db->quoteName('published') . ' = 1')
                ->where($db->quoteName('client_id') . ' = 0')
                ->whereIn($db->quoteName('access'), $levels)
                ->whereIn($db->quoteName('language'), $languages, ParameterType::STRING)
                ->where('(' . $db->quoteName('publish_up') . ' IS NULL OR ' . $db->quoteName('publish_up') . ' <= :publishUp)')
                ->where('(' . $db->quoteName('publish_down') . ' IS NULL OR ' . $db->quoteName('publish_down') . ' >= :publishDown)')
                ->bind(':moduleName', $moduleName)
                ->bind(':publishUp', $now)
                ->bind(':publishDown', $now);

            return $db->setQuery($query)->loadObjectList();
        };

        $modules = $load(['*', $tag]);

        if (!$modules && $tag !== 'en-GB') {
            $modules = $load(['*', 'en-GB']);
        }

        $json = [];

        if (\count($modules) < 1) {
            $json['response'] = ' ';
        } else {
            foreach ($modules as $module) {
                $this->app->setUserState('mod_j2commerce_mini_cart.isAjax', '1');
                $json['response'][$module->id] = ModuleHelper::renderModule($module, ['style' => 'none']);
            }
        }

        $this->sendJsonResponse($json);
    }

    /**
     * Set currency
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function setcurrency(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->checkToken();

        UtilitiesHelper::clearCache();

        $currency     = J2CommerceHelper::currency();
        $currencyCode = $this->input->getString('currency_code', '');

        if (!empty($currencyCode)) {
            $before = $currency->getCode();

            $currency->setCurrency($currencyCode);

            if ($currency->getCode() !== $before) {
                (new CheckoutPlacementService($this->app, $this->factory))->clearCurrencyPricedState();
            }
        }

        $redirect = $this->input->getString('redirect', '');

        if (!empty($redirect)) {
            $url = $this->validateInternalRedirect(base64_decode($redirect), 'index.php');
        } else {
            $url = 'index.php';
        }

        $this->app->redirect($url);
    }

    /**
     * Apply coupon code
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function applyCoupon(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->checkToken();

        UtilitiesHelper::clearCache();

        $model  = $this->getCartModel();
        $coupon = $this->input->getString('coupon', '');

        $msg     = '';
        $msgType = 'message';

        if (!empty($coupon)) {
            $previous    = (string) $this->app->getSession()->get('coupon', '', 'j2commerce');
            $couponModel = $this->factory->createModel('Coupon', 'Administrator');
            $couponModel->setCoupon($coupon);

            $rejection = $this->rejectionAfterApply($couponModel, $coupon, $previous);

            // CouponModel::isValid() already queued its own reason during the build; add only the ones it did not.
            if ($rejection !== null && !\in_array($rejection, array_column($this->app->getMessageQueue(), 'message'), true)) {
                $msg     = htmlspecialchars($rejection, ENT_QUOTES, 'UTF-8'); // the message queue renders as HTML
                $msgType = 'warning';
            }
        }

        $redirect = $this->input->getBase64('redirect', '');

        if (!empty($redirect)) {
            $url = $this->validateInternalRedirect(base64_decode($redirect), $model->getCartUrl());
        } else {
            $url = $model->getCartUrl();
        }

        $this->setRedirect($url, $msg, $msgType);
    }

    /** Builds the order with $code applied; a refused code is replaced by the previous coupon, or removed. */
    protected function rejectionAfterApply(CouponModel $couponModel, string $code, string $previous): ?string
    {
        $cartsModel = $this->factory->createModel('Carts', 'Site', ['ignore_request' => true]);
        $cartsModel->getState();

        // Only the coupon entries are read, so skip CartsModel::getOrder()'s stock pass.
        $order  = OrderHelper::getInstance()->populateOrder($cartsModel->getItems())->getOrder();
        $reason = CartHelper::couponRejectionMessage($order, $code);

        if ($reason !== null) {
            if ($previous !== '' && strcasecmp($previous, $code) !== 0) {
                $couponModel->setCoupon($previous);
            } else {
                $couponModel->removeCoupon();
            }
        }

        return $reason;
    }

    /**
     * Remove coupon code
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function removeCoupon(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->checkToken();

        UtilitiesHelper::clearCache();

        $model       = $this->getCartModel();
        $couponModel = $this->factory->createModel('Coupon', 'Administrator');


        if ($couponModel->hasCoupon()) {
            $couponModel->removeCoupon();
            $msg     = Text::_('COM_J2COMMERCE_COUPON_REMOVED_SUCCESSFULLY');
            $msgType = 'success';
        } else {
            $msg     = Text::_('COM_J2COMMERCE_PROBLEM_REMOVING_COUPON');
            $msgType = 'notice';
        }

        $url = $model->getCartUrl();
        $this->setRedirect($url, $msg, $msgType);
    }

    /**
     * Apply voucher code
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function applyVoucher(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->checkToken();

        UtilitiesHelper::clearCache();

        $model        = $this->getCartModel();
        $voucher      = $this->input->getString('voucher', '');
        $voucherModel = $this->factory->createModel('Voucher', 'Administrator');
        if (!empty($voucher)) {
            $voucherModel->setVoucher($voucher);
        }

        $redirect = $this->input->getBase64('redirect', '');

        if (!empty($redirect)) {
            $url = $this->validateInternalRedirect(base64_decode($redirect), $model->getCartUrl());
        } else {
            $url = $model->getCartUrl();
        }

        $this->setRedirect($url);
    }

    /**
     * Remove voucher code
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function removeVoucher(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->checkToken();

        UtilitiesHelper::clearCache();

        J2CommerceHelper::plugin()->event('BeforeRemoveVoucher');

        $model        = $this->getCartModel();
        $voucherModel = $this->factory->createModel('Voucher', 'Administrator');

        if ($voucherModel->hasVoucher()) {
            $voucherModel->removeVoucher();
            $msg     = Text::_('COM_J2COMMERCE_VOUCHER_REMOVED_SUCCESSFULLY');
            $msgType = 'success';
        } else {
            $msg     = Text::_('COM_J2COMMERCE_PROBLEM_REMOVING_VOUCHER');
            $msgType = 'notice';
        }

        $url = $model->getCartUrl();
        $this->setRedirect($url, $msg, $msgType);
    }

    /**
     * Apply coupon code via AJAX
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function applyCouponAjax(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->startAjaxBuffer();

        if (!$this->validateAjaxToken()) {
            $this->sendJsonResponse(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
        }

        UtilitiesHelper::clearCache();

        $coupon = $this->input->getString('coupon', '');

        if (empty($coupon)) {
            $this->sendJsonResponse(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ENTER_COUPON_CODE')]);
        }

        try {
            $previous    = (string) $this->app->getSession()->get('coupon', '', 'j2commerce');
            $couponModel = $this->factory->createModel('Coupon', 'Administrator');
            $couponModel->setCoupon($coupon);
            $couponModel->init();

            // Build lightweight order context for validateMinimumAmount
            $orderContext                 = new \stdClass();
            $orderContext->subtotal       = 0;
            $orderContext->order_subtotal = 0;

            try {
                $cartModel = $this->factory->createModel('Cart', 'Administrator', ['ignore_request' => true]);
                $cartModel->getState();
                $items = $cartModel->getItems();

                foreach ($items as $item) {
                    $orderContext->subtotal += (float) ($item->product_subtotal ?? 0);
                }

                $orderContext->order_subtotal = $orderContext->subtotal;
            } catch (\Exception $e) {
                // Cart unavailable — subtotal stays 0, min-amount check may fail
            }

            if (!$couponModel->isValid($orderContext)) {
                // Safe to carry: isValid() relays a CouponRejection as given and collapses
                // every other throwable to a generic string. Only this component throws that
                // type, so nothing the query, date or plugin layers wrote can arrive here —
                // a subscriber raising \DomainException lands in the second arm. The enqueued
                // copy does not arrive at all — the queue is persisted in redirect() alone,
                // and this path closes instead.
                $this->sendJsonResponse([
                    'success' => false,
                    'message' => $couponModel->getError() ?: Text::_('COM_J2COMMERCE_COUPON_NOT_VALID'),
                ]);
            }

            // The lightweight context above never runs BeforeApplyCoupon; the real order build does.
            if (($rejection = $this->rejectionAfterApply($couponModel, $coupon, $previous)) !== null) {
                $this->sendJsonResponse(['success' => false, 'message' => $rejection]);
            }

            $this->sendJsonResponse([
                'success'       => true,
                'message'       => Text::_('COM_J2COMMERCE_COUPON_APPLIED_SUCCESSFULLY'),
                'coupon'        => $coupon,
                'discountLabel' => CartHelper::couponDiscountLabel($couponModel->coupon),
            ]);
        } catch (\Exception $e) {
            Log::add('carts.applyCouponAjax failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            $this->sendJsonResponse(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERR_GENERIC')]);
        }
    }

    /**
     * Remove coupon code via AJAX
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function removeCouponAjax(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->startAjaxBuffer();

        if (!$this->validateAjaxToken()) {
            $this->sendJsonResponse(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
        }

        UtilitiesHelper::clearCache();

        $json = [];

        try {
            $couponModel = $this->factory->createModel('Coupon', 'Administrator');

            if ($couponModel->hasCoupon()) {
                $couponModel->removeCoupon();
                $json = [
                    'success' => true,
                    'message' => Text::_('COM_J2COMMERCE_COUPON_REMOVED_SUCCESSFULLY'),
                ];
            } else {
                $json = [
                    'success' => false,
                    'message' => Text::_('COM_J2COMMERCE_PROBLEM_REMOVING_COUPON'),
                ];
            }
        } catch (\Exception $e) {
            Log::add('carts.removeCouponAjax failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            $json = ['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERR_GENERIC')];
        }

        $this->sendJsonResponse($json);
    }

    /**
     * Apply voucher code via AJAX
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function applyVoucherAjax(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->startAjaxBuffer();

        if (!$this->validateAjaxToken()) {
            $this->sendJsonResponse(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
        }

        UtilitiesHelper::clearCache();

        $voucher = $this->input->getString('voucher', '');

        if (empty($voucher)) {
            $this->sendJsonResponse(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ENTER_VOUCHER_CODE')]);
        }

        try {
            $voucherModel = $this->factory->createModel('Voucher', 'Administrator');
            $voucherModel->setVoucher($voucher);

            // Load voucher data and validate
            $voucherModel->voucher = $voucherModel->getVoucherByCode($voucher);

            if (!$voucherModel->isValid()) {
                // Safe to carry: isValid() relays a VoucherRejection as given and collapses
                // every other throwable to a generic string. Only this component throws that
                // type, so nothing the query, date or plugin layers wrote can arrive here —
                // a subscriber raising \DomainException lands in the second arm. The enqueued copy
                // does not arrive at all — the queue is persisted in redirect()
                // alone, and this path closes instead.
                $this->sendJsonResponse([
                    'success' => false,
                    'message' => $voucherModel->getError() ?: Text::_('COM_J2COMMERCE_VOUCHER_NOT_VALID'),
                ]);
            }

            // getVoucher() carries the ledger balance the rendered form shows — the raw row holds the face value.
            $this->sendJsonResponse([
                'success'       => true,
                'message'       => Text::_('COM_J2COMMERCE_VOUCHER_APPLIED_SUCCESSFULLY'),
                'voucher'       => $voucher,
                'discountLabel' => CartHelper::voucherBalanceLabel($voucherModel->getVoucher($voucher) ?: null),
            ]);
        } catch (\Exception $e) {
            Log::add('carts.applyVoucherAjax failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            $this->sendJsonResponse(['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERR_GENERIC')]);
        }
    }

    /**
     * Remove voucher code via AJAX
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function removeVoucherAjax(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->startAjaxBuffer();

        if (!$this->validateAjaxToken()) {
            $this->sendJsonResponse(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
        }

        UtilitiesHelper::clearCache();

        $json = [];

        try {
            J2CommerceHelper::plugin()->event('BeforeRemoveVoucher');

            $voucherModel = $this->factory->createModel('Voucher', 'Administrator');

            if ($voucherModel->hasVoucher()) {
                $voucherModel->removeVoucher();
                $json = [
                    'success' => true,
                    'message' => Text::_('COM_J2COMMERCE_VOUCHER_REMOVED_SUCCESSFULLY'),
                ];
            } else {
                $json = [
                    'success' => false,
                    'message' => Text::_('COM_J2COMMERCE_PROBLEM_REMOVING_VOUCHER'),
                ];
            }
        } catch (\Exception $e) {
            Log::add('carts.removeVoucherAjax failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            $json = ['success' => false, 'message' => Text::_('COM_J2COMMERCE_ERR_GENERIC')];
        }

        $this->sendJsonResponse($json);
    }

    /**
     * Estimate shipping/tax based on location
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function estimate(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->startAjaxBuffer();

        if (!$this->validateAjaxToken()) {
            $this->sendJsonResponse(['success' => false, 'error' => Text::_('JINVALID_TOKEN')]);
        }

        UtilitiesHelper::clearCache();

        $model = $this->getCartModel();

        $countryId       = $this->input->getInt('country_id', 0);
        $zoneId          = $this->input->getInt('zone_id', 0);
        $postcode        = $this->input->getString('postcode', '');
        $city            = $this->input->getString('city', '');
        $countryRequired = $this->input->getInt('country_required', 1);
        $zoneRequired    = $this->input->getInt('zone_required', 1);
        $postalRequired  = $this->input->getInt('postal_required', 0);

        $json   = [];
        $params = J2CommerceHelper::config();

        if (!$countryId && $countryRequired) {
            $json['error']['country_id'] = Text::_('COM_J2COMMERCE_ESTIMATE_COUNTRY_REQUIRED');
        }

        if (!$zoneId && $zoneRequired && CustomFieldHelper::isZoneRequired($countryId)) {
            $json['error']['zone_id'] = Text::_('COM_J2COMMERCE_ESTIMATE_ZONE_REQUIRED');
        }

        if (($postalRequired || $params->get('postalcode_required', 1)) && empty($postcode)) {
            $json['error']['postcode'] = Text::_('COM_J2COMMERCE_ESTIMATE_POSTALCODE_REQUIRED');
        }

        // Plugin validation event
        J2CommerceHelper::plugin()->event('BeforeShippingEstimate', [&$json]);

        if (empty($json)) {
            $this->storeEstimateAddress($countryId, $zoneId, $postcode, $city);

            $url              = $model->getCartUrl();
            $json['redirect'] = $url;
        }

        // Plugin after event
        J2CommerceHelper::plugin()->event('AfterShippingEstimate', [&$json]);

        $this->sendJsonResponse($json);
    }

    /**
     * The estimate replaces the whole destination: a field left empty clears the value an
     * earlier estimate wrote, so rates are never quoted against a mix of two addresses.
     * Without a country there is no destination, and the stored one is left alone.
     */
    private function storeEstimateAddress(int $countryId, int $zoneId, string $postcode, string $city): void
    {
        if ($countryId < 1) {
            return;
        }

        $session = $this->app->getSession();

        foreach (['shipping', 'billing'] as $type) {
            $session->set($type . '_country_id', $countryId, 'j2commerce');
            $session->set($type . '_zone_id', $zoneId, 'j2commerce');
            $session->set($type . '_postcode', $postcode, 'j2commerce');
            $session->set($type . '_city', $city, 'j2commerce');
        }

        $session->set('force_calculate_shipping', 1, 'j2commerce');
    }

    /**
     * Estimate shipping/tax based on location via AJAX
     *
     * Returns JSON response with success status and optional error messages.
     * On success, the calling JavaScript should refresh the cart totals.
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function estimateAjax(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->startAjaxBuffer();

        $json = [];

        if (!$this->validateAjaxToken()) {
            $json['success'] = false;
            $json['message'] = Text::_('JINVALID_TOKEN');
            $this->sendJsonResponse($json);
        }

        UtilitiesHelper::clearCache();

        $model   = $this->getCartModel();
        $session = $this->app->getSession();

        $countryId       = $this->input->getInt('country_id', 0);
        $zoneId          = $this->input->getInt('zone_id', 0);
        $postcode        = $this->input->getString('postcode', '');
        $city            = $this->input->getString('city', '');
        $countryRequired = $this->input->getInt('country_required', 1);
        $zoneRequired    = $this->input->getInt('zone_required', 1);
        $postalRequired  = $this->input->getInt('postal_required', 0);

        $params = J2CommerceHelper::config();

        if (!$countryId && $countryRequired) {
            $json['error']['country_id'] = Text::_('COM_J2COMMERCE_ESTIMATE_COUNTRY_REQUIRED');
        }

        if (!$zoneId && $zoneRequired && CustomFieldHelper::isZoneRequired($countryId)) {
            $json['error']['zone_id'] = Text::_('COM_J2COMMERCE_ESTIMATE_ZONE_REQUIRED');
        }

        if (($postalRequired || $params->get('postalcode_required', 1)) && empty($postcode)) {
            $json['error']['postcode'] = Text::_('COM_J2COMMERCE_ESTIMATE_POSTALCODE_REQUIRED');
        }

        // Plugin validation event
        J2CommerceHelper::plugin()->event('BeforeShippingEstimate', [&$json]);

        if (empty($json['error'])) {
            $this->storeEstimateAddress($countryId, $zoneId, $postcode, $city);

            /** @var \J2Commerce\Component\J2commerce\Site\Model\CartsModel $cartsModel */
            $cartsModel = $this->getModel('Carts');
            $items      = $cartsModel->getItems();

            if (!empty($items)) {
                $order = OrderHelper::getInstance()->populateOrder($items)->getOrder();

                $methods = J2CommerceHelper::plugin()->eventWithArray('GetShippingRates', [$order, 'estimate']);

                $methods = CartOrder::sortShippingRates($methods, ConfigHelper::autoApplyShippingRate());
                $methods = array_values(array_filter($methods, [CartOrder::class, 'rateChargesAreValid']));

                $session->set('shipping_methods', $methods, 'j2commerce');

                // Auto-select first method so totals include shipping immediately
                if (!empty($methods)) {
                    $first = $methods[0];
                    $session->set('shipping_values', [
                        'shipping_name'         => $first['name'],
                        'shipping_price'        => $first['price'],
                        'shipping_tax'          => $first['tax'],
                        'shipping_tax_class_id' => $first['tax_class_id'] ?? 0,
                        'shipping_extra'        => $first['extra'],
                        'shipping_code'         => $first['code'],
                        'shipping_plugin'       => $first['element'],
                        'shipping_tax_resolved' => CartOrder::rateTaxIsResolved($first),
                    ], 'j2commerce');
                } else {
                    $session->clear('shipping_methods', 'j2commerce');
                    $session->clear('shipping_values', 'j2commerce');
                }

                $json['shipping_method_count'] = \count($methods);
            }

            $json['success'] = true;
            $json['message'] = Text::_('COM_J2COMMERCE_SHIPPING_ESTIMATE_UPDATED');
        } else {
            $json['success'] = false;
        }

        // Plugin after event
        J2CommerceHelper::plugin()->event('AfterShippingEstimate', [&$json]);

        $this->sendJsonResponse($json);
    }

    /**
     * Update shipping method selection
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function shippingUpdate(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();
        $this->startAjaxBuffer();

        // A template override of default_calculator.php / default_shipping.php still sends
        // the old tokenless GET, and the old JS ignores the response body — so a silent
        // reject looks like "clicking a shipping option does nothing". Name the two files.
        if (!$this->validateAjaxToken()) {
            Log::add(
                'carts.shippingUpdate rejected: no CSRF token. A template override of '
                . 'tmpl/carts/{framework}/default_calculator.php or default_shipping.php is '
                . 'likely still posting the pre-6.3.0 tokenless request — re-copy both files.',
                Log::WARNING,
                'com_j2commerce'
            );

            $this->sendJsonResponse(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
        }

        UtilitiesHelper::clearCache();

        $json    = [];
        $model   = $this->getCartModel();
        $session = $this->app->getSession();

        // Rates are resolved server-side from the identifier; an unmatched selection is rejected, not silently kept.
        $selectedPlugin = $this->input->getString('shipping_plugin', '');
        $cartsModel     = $this->getModel('Carts');
        $order          = $cartsModel ? $cartsModel->getOrder() : null;
        $resolved       = $selectedPlugin !== '' && $order
            ? CartOrder::resolvePluginShippingRate(
                $order,
                $selectedPlugin,
                $this->input->getString('shipping_name', ''),
                $this->input->getString('shipping_code', '')
            )
            : null;

        if ($selectedPlugin !== '' && $resolved === null) {
            $json['success'] = false;
            $json['message'] = Text::_('COM_J2COMMERCE_CHECKOUT_SELECT_A_SHIPPING_METHOD');

            $this->sendJsonResponse($json);
        }

        $session->set('shipping_values', $resolved ?? CartOrder::emptyShippingValues(), 'j2commerce');

        $redirect         = $model->getCartUrl();
        $json['redirect'] = $redirect;

        // Plugin event
        J2CommerceHelper::plugin()->event('AfterShippingUpdate', [&$json]);

        $this->sendJsonResponse($json);
    }

    /**
     * Get zones for a country (AJAX)
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function getCountry(): void
    {
        $this->startAjaxBuffer();

        $session   = $this->app->getSession();
        $set       = $session->get('j2commerce_country_zone', [], 'j2commerce');
        $countryId = $this->input->getInt('country_id', 0);
        // Keyed by the label setting too, so a change to it is not masked by this session's cache.
        $cacheKey = $countryId . ':' . ConfigHelper::get('zone_display', 'name');

        if (!isset($set[$cacheKey])) {
            // Load country via native MVC factory
            $countryModel = $this->app->bootComponent('com_j2commerce')
                ->getMVCFactory()
                ->createModel('Country', 'Administrator', ['ignore_request' => true]);
            $countryInfo = $countryModel->getItem($countryId);

            $json = [];

            if ($countryInfo) {
                $db    = Factory::getContainer()->get('DatabaseDriver');
                $query = $db->getQuery(true);

                $query->select('a.*')
                    ->from($db->quoteName('#__j2commerce_zones', 'a'))
                    ->where($db->quoteName('a.enabled') . ' = 1')
                    ->where($db->quoteName('a.country_id') . ' = :countryId')
                    ->bind(':countryId', $countryId, ParameterType::INTEGER)
                    ->order(ConfigHelper::getZoneOrderBy($db, 'a.'));

                $db->setQuery($query);

                try {
                    $zones = $db->loadObjectList();
                } catch (\Exception $e) {
                    $zones = [];
                }

                foreach ($zones as &$zone) {
                    $zone->zone_name = ConfigHelper::getZoneLabel((string) $zone->zone_code, Text::_($zone->zone_name));
                }

                if (\is_array($zones)) {
                    $json = [
                        'country_id' => $countryInfo->j2commerce_country_id,
                        'name'       => $countryInfo->country_name,
                        'iso_code_2' => $countryInfo->country_isocode_2,
                        'iso_code_3' => $countryInfo->country_isocode_3,
                        'zone'       => $zones,
                    ];
                }
            }

            $set[$cacheKey] = $json;
            $session->set('j2commerce_country_zone', $set, 'j2commerce');
        }

        $this->sendJsonResponse($set[$cacheKey] ?? []);
    }

    /**
     * File upload handler
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function upload(): void
    {
        $this->startAjaxBuffer();

        if (!$this->validateAjaxToken()) {
            $this->sendJsonResponse(['error' => Text::_('JINVALID_TOKEN')]);
        }

        // Rolling-hour upload throttle counted over the stored rows, not the session:
        // a session counter resets itself for free on every new visit.
        if (UploadHelper::hasExceededHourlyLimit()) {
            $this->sendJsonResponse(['error' => Text::_('COM_J2COMMERCE_UPLOAD_RATE_LIMITED')]);
        }

        $files = $this->input->files->get('file');
        $json  = [];

        if ($files) {
            $model = $this->getCartModel();
            $json  = $model->validate_files($files);
        }

        $this->sendJsonResponse($json);
    }

    /**
     * Add item to wishlist
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function addtowishlist(): void
    {
        $this->startAjaxBuffer();

        if (!$this->validateAjaxToken()) {
            $this->sendJsonResponse(['success' => false, 'message' => Text::_('JINVALID_TOKEN')]);
        }

        $model = $this->getCartModel();
        $model->setCartType('wishlist');

        $result = $model->addCartItem();
        $json   = J2CommerceHelper::plugin()->eventWithArray('AfterAddingToWishlist', [$result]);

        $this->sendJsonResponse($json);
    }

    // Landing for the button in a cart reminder email: the signed link attaches a guest cart to this
    // visitor, and a customer's own cart comes back when they log in.
    public function restore(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();

        $cartId  = $this->input->getInt('cart', 0);
        $cart    = CartReminderHelper::verifyRestore($cartId, $this->input->getString('t', ''));
        $cartUrl = $this->getCartModel()->getCartUrl();
        $helper  = CartHelper::getInstance();

        if ($cart === null) {
            $this->setRedirect($cartUrl, Text::_('COM_J2COMMERCE_CART_REMINDER_LINK_EXPIRED'), 'notice');

            return;
        }

        if ((int) $cart->user_id > 0) {
            if ((int) $this->app->getIdentity()?->id !== (int) $cart->user_id) {
                $this->app->enqueueMessage(Text::_('COM_J2COMMERCE_CART_REMINDER_LOGIN_TO_RESTORE'), 'notice');
            }
        } elseif (!$helper->restoreGuestCart($cartId)) {
            $this->app->enqueueMessage(Text::_('COM_J2COMMERCE_CART_REMINDER_CART_NOT_RESTORED'), 'notice');
        }

        $this->setRedirect($cartUrl);
    }

    // Opt-out link carried by marketing emails, authorised by its signed token. The link in the
    // message only asks, because mail scanners open every link they find; the confirm form and the
    // RFC 8058 one-click POST a mailbox provider sends record the opt-out.
    public function unsubscribe(): void
    {
        UtilitiesHelper::sendNoCacheHeaders();

        $encoded = $this->input->getString('e', '');
        $token   = $this->input->getString('t', '');
        $email   = CartReminderHelper::verifyUnsubscribe($encoded, $token);
        $isPost  = $this->input->getMethod() === 'POST';

        if ($isPost && $this->input->post->getString('List-Unsubscribe', '') === 'One-Click') {
            if ($email !== '') {
                CartReminderHelper::optOut($email);
            }

            $this->app->setHeader('status', $email !== '' ? 200 : 400, true);
            $this->app->sendHeaders();
            $this->app->close();
        }

        if ($email === '') {
            $this->setRedirect(Uri::root(), Text::_('COM_J2COMMERCE_CART_REMINDER_UNSUBSCRIBE_LINK_INVALID'), 'notice');

            return;
        }

        if (!$isPost) {
            $document = $this->app->getDocument();
            $document->setTitle(Text::_('COM_J2COMMERCE_CART_REMINDER_UNSUBSCRIBE_CONFIRM_HEADING'));
            $document->setMetaData('robots', 'noindex, nofollow');

            echo LayoutHelper::render('form.unsubscribe', [
                'email'     => $email,
                'encoded'   => $encoded,
                'token'     => $token,
                'framework' => str_contains((string) J2CommerceHelper::config()->get('subtemplate', ''), 'uikit') ? 'uikit' : 'bootstrap5',
            ], JPATH_SITE . '/components/com_j2commerce/layouts');

            return;
        }

        CartReminderHelper::optOut($email);
        $this->setRedirect(Uri::root(), Text::_('COM_J2COMMERCE_CART_REMINDER_UNSUBSCRIBED'), 'message');
    }

    /**
     * Allow only same-host redirect targets (open-redirect guard).
     */
    private function validateInternalRedirect(string $url, string $fallback): string
    {
        $uri     = Uri::getInstance($url);
        $baseUri = Uri::getInstance(Uri::base());

        if ($uri->getHost() !== '' && $uri->getHost() !== $baseUri->getHost()) {
            return $fallback;
        }

        // $xhtml = false: this is a Location header, not markup — the default would
        // encode the query separators as &amp; and break the parameters.
        // Route::_() returns null on router error today and will throw from Joomla 7;
        // a failed route must yield the caller's fallback, never an empty redirect.
        try {
            return (string) (Route::_($url, false) ?? $fallback);
        } catch (\RuntimeException) {
            return $fallback;
        }
    }
}
