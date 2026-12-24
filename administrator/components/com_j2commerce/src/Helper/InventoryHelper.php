<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Administrator\Helper;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

/**
 * Inventory Helper class for J2Commerce.
 *
 * Provides static methods for inventory and stock management operations.
 * Handles stock tracking, quantity validation, backorders, and stock status display.
 *
 * @since  6.0.0
 */
class InventoryHelper
{
    /**
     * Cached database instance
     *
     * @var   DatabaseInterface|null
     * @since 6.0.0
     */
    private static ?DatabaseInterface $db = null;

    // =========================================================================
    // DATABASE ACCESS
    // =========================================================================

    /**
     * Get the database instance via Joomla 6 DI container.
     *
     * @return  DatabaseInterface
     *
     * @since   6.0.0
     */
    private static function getDatabase(): DatabaseInterface
    {
        if (self::$db === null) {
            self::$db = Factory::getContainer()->get(DatabaseInterface::class);
        }

        return self::$db;
    }

    // =========================================================================
    // STOCK MANAGEMENT CORE METHODS
    // =========================================================================

    /**
     * Check if inventory management is enabled for a variant.
     *
     * A variant has managed stock when:
     * 1. Global inventory is enabled in component config
     * 2. The variant's manage_stock flag is set to 1
     *
     * @param   object       $variant  The variant object with manage_stock property.
     * @param   bool|null    $globalInventoryEnabled  Override for global setting (for testing).
     *
     * @return  bool  True if managing stock for this variant.
     *
     * @since   6.0.0
     */
    public static function isManagingStock(object $variant, ?bool $globalInventoryEnabled = null): bool
    {
        // Get global inventory setting if not overridden
        if ($globalInventoryEnabled === null) {
            // TODO: Get from J2Commerce config when ConfigHelper is available
            // $globalInventoryEnabled = ConfigHelper::get('enable_inventory', true);
            $globalInventoryEnabled = true;
        }

        // If global inventory is disabled, no variants are managed
        if (!$globalInventoryEnabled) {
            return false;
        }

        // Check variant-level manage_stock flag
        if (empty($variant->manage_stock) || $variant->manage_stock != 1) {
            return false;
        }

        return true;
    }

    /**
     * Has the store owner marked this variant out of stock?
     *
     * `availability` is the owner-authored Stock Status select. It applies only while the
     * variant manages stock: an unmanaged variant is always in stock, whatever the row holds,
     * and the admin forms hide the select for it.
     *
     * Only an explicit 0 counts. NULL means the row predates the column being maintained, and
     * empty()/!$value would read those as out of stock and strand every one of them.
     *
     * @param   object  $variant  The variant object with manage_stock and availability properties.
     *
     * @return  bool  True when stock is managed and the owner set Stock Status to Out of Stock.
     *
     * @since   6.6.0
     */
    public static function isMarkedOutOfStock(object $variant): bool
    {
        return self::isManagingStock($variant) && isset($variant->availability) && (int) $variant->availability === 0;
    }

    /**
     * Check if backorders are allowed for a variant.
     *
     * Backorder values:
     * - 0 = No backorders allowed
     * - 1 = Allow backorders (silent)
     * - 2 = Allow backorders with notification
     *
     * @param   object  $variant  The variant object with allow_backorder property.
     *
     * @return  bool  True if backorders are allowed (value >= 1).
     *
     * @since   6.0.0
     */
    public static function isBackorderAllowed(object $variant): bool
    {
        return isset($variant->allow_backorder) && (int) $variant->allow_backorder >= 1;
    }

    /**
     * Check if backorders require customer notification.
     *
     * Only returns true when:
     * 1. Stock is being managed
     * 2. allow_backorder = 2 (notify customer)
     *
     * @param   object  $variant  The variant object.
     *
     * @return  bool  True if backorder notification is required.
     *
     * @since   6.0.0
     */
    public static function requiresBackorderNotification(object $variant): bool
    {
        return self::isManagingStock($variant)
            && !empty($variant->allow_backorder)
            && (int) $variant->allow_backorder === 2;
    }

    // =========================================================================
    // STOCK QUANTITY METHODS
    // =========================================================================

    /**
     * Get stock quantity for a variant from the productquantities table.
     *
     * @param   int  $variantId  The variant ID.
     *
     * @return  int  Available stock quantity (excluding on_hold).
     *
     * @since   6.0.0
     */
    public static function getStockQuantity(int $variantId): int
    {
        if ($variantId < 1) {
            return 0;
        }

        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('quantity'))
            ->from($db->quoteName('#__j2commerce_productquantities'))
            ->where($db->quoteName('variant_id') . ' = :variantId')
            ->bind(':variantId', $variantId, ParameterType::INTEGER);

        $db->setQuery($query);

        return (int) ($db->loadResult() ?? 0);
    }

    /**
     * Get full stock record for a variant including on_hold and sold counts.
     *
     * @param   int  $variantId  The variant ID.
     *
     * @return  object|null  Stock record object or null if not found.
     *
     * @since   6.0.0
     */
    public static function getStockRecord(int $variantId): ?object
    {
        if ($variantId < 1) {
            return null;
        }

        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName([
                'j2commerce_productquantity_id',
                'variant_id',
                'quantity',
                'on_hold',
                'sold',
                'product_attributes',
            ]))
            ->from($db->quoteName('#__j2commerce_productquantities'))
            ->where($db->quoteName('variant_id') . ' = :variantId')
            ->bind(':variantId', $variantId, ParameterType::INTEGER);

        $db->setQuery($query);

        return $db->loadObject() ?: null;
    }

    /**
     * Get available quantity (quantity minus on_hold).
     *
     * @param   int  $variantId  The variant ID.
     *
     * @return  int  Available quantity for purchase.
     *
     * @since   6.0.0
     */
    public static function getAvailableQuantity(int $variantId): int
    {
        $record = self::getStockRecord($variantId);

        if (!$record) {
            return 0;
        }

        $available = (int) $record->quantity - (int) $record->on_hold;

        return max(0, $available);
    }

    /**
     * Get on-hold quantity for a variant.
     *
     * On-hold stock is reserved for pending orders but not yet confirmed.
     *
     * @param   int  $variantId  The variant ID.
     *
     * @return  int  On-hold quantity.
     *
     * @since   6.0.0
     */
    public static function getOnHoldQuantity(int $variantId): int
    {
        if ($variantId < 1) {
            return 0;
        }

        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('on_hold'))
            ->from($db->quoteName('#__j2commerce_productquantities'))
            ->where($db->quoteName('variant_id') . ' = :variantId')
            ->bind(':variantId', $variantId, ParameterType::INTEGER);

        $db->setQuery($query);

        return (int) ($db->loadResult() ?? 0);
    }

    /**
     * Get sold quantity for a variant.
     *
     * @param   int  $variantId  The variant ID.
     *
     * @return  int  Total sold quantity.
     *
     * @since   6.0.0
     */
    public static function getSoldQuantity(int $variantId): int
    {
        if ($variantId < 1) {
            return 0;
        }

        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('sold'))
            ->from($db->quoteName('#__j2commerce_productquantities'))
            ->where($db->quoteName('variant_id') . ' = :variantId')
            ->bind(':variantId', $variantId, ParameterType::INTEGER);

        $db->setQuery($query);

        return (int) ($db->loadResult() ?? 0);
    }

    // =========================================================================
    // STOCK VALIDATION METHODS
    // =========================================================================

    /**
     * Check overall stock status for a variant and requested quantity.
     *
     * This is the main entry point for stock validation during add-to-cart.
     *
     * @param   object  $variant   The variant object.
     * @param   int     $quantity  The requested quantity.
     *
     * @return  bool  True if stock is available (or backorders allowed).
     *
     * @since   6.0.0
     */
    public static function checkStockStatus(object $variant, int $quantity): bool
    {
        // Out Of Stock set by the owner (stock-managed variants only) outranks quantity and backorders.
        if (self::isMarkedOutOfStock($variant)) {
            return false;
        }

        // If not managing stock, always available
        if (!self::isManagingStock($variant)) {
            return true;
        }

        // If backorders are allowed, always available
        if (self::isBackorderAllowed($variant)) {
            return true;
        }

        // Validate against actual stock
        return self::validateStock($variant, $quantity);
    }

    /**
     * Validate stock quantity against variant availability.
     *
     * Checks:
     * 1. Stock quantity > 0
     * 2. Requested qty <= available stock
     * 3. Variant availability flag is set
     *
     * @param   object  $variant   The variant object with quantity and availability.
     * @param   int     $quantity  The requested quantity.
     *
     * @return  bool  True if stock is sufficient.
     *
     * @since   6.0.0
     */
    public static function validateStock(object $variant, int $quantity = 1): bool
    {
        $variantQty = (int) ($variant->quantity ?? 0);

        // No stock available
        if ($variantQty <= 0) {
            return false;
        }

        // Requested quantity exceeds available stock
        if ($quantity > $variantQty) {
            return false;
        }

        // Check availability flag (product can be set to unavailable even with stock)
        if (empty($variant->availability)) {
            return false;
        }

        return true;
    }

    /**
     * Check if a variant is in stock.
     *
     * True when stock is not managed. Otherwise the owner's Out Of Stock wins, then backorders, then quantity.
     *
     * @param   object  $variant  The variant object.
     *
     * @return  bool  True if in stock.
     *
     * @since   6.0.0
     */
    public static function isInStock(object $variant): bool
    {
        if (!self::isManagingStock($variant)) {
            return true;
        }

        if (self::isMarkedOutOfStock($variant)) {
            return false;
        }

        // If backorders are allowed, always considered "in stock"
        if (self::isBackorderAllowed($variant)) {
            return true;
        }

        $quantity = (int) ($variant->quantity ?? 0);

        return $quantity > 0 && !empty($variant->availability);
    }

    /**
     * Check if a variant is out of stock.
     *
     * @param   object  $variant  The variant object.
     *
     * @return  bool  True if out of stock.
     *
     * @since   6.0.0
     */
    public static function isOutOfStock(object $variant): bool
    {
        return !self::isInStock($variant);
    }

    /**
     * Check if the stock is low (at or below a notification threshold).
     *
     * @param   object  $variant  The variant object with quantity and notify_qty.
     *
     * @return  bool  True if the stock is at or below notification level.
     *
     * @since   6.0.0
     */
    public static function isLowStock(object $variant): bool
    {
        $quantity  = (int) ($variant->quantity ?? 0);
        $notifyQty = (int) ($variant->notify_qty ?? 0);

        // If no notification threshold set, never considered "low"
        if ($notifyQty <= 0) {
            return false;
        }

        return $quantity > 0 && $quantity <= $notifyQty;
    }

    // =========================================================================
    // QUANTITY RESTRICTION METHODS
    // =========================================================================

    /**
     * Apply store configuration defaults to variant quantity restrictions.
     *
     * If variant is configured to use store defaults, copies those values.
     * Modifies the variant object by reference.
     *
     * @param   object    $variant       The variant object (modified by reference).
     * @param   Registry  $storeConfig   Store configuration (optional).
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public static function applyQuantityRestrictions(object &$variant, ?Registry $storeConfig = null): void
    {
        $storeConfig ??= ConfigHelper::getParams();
        $storeMinSaleQty = $storeConfig->get('store_min_sale_qty', 1.0);
        $storeMaxSaleQty = $storeConfig->get('store_max_sale_qty', 0.0);
        $storeNotifyQty  = $storeConfig->get('store_notify_qty', 0.0);

        // Apply min sale quantity from store config
        if (!empty($variant->use_store_config_min_sale_qty) && $variant->use_store_config_min_sale_qty > 0) {
            $variant->min_sale_qty = (float) $storeMinSaleQty;
        }

        // Apply max sale quantity from store config
        if (!empty($variant->use_store_config_max_sale_qty) && $variant->use_store_config_max_sale_qty > 0) {
            $variant->max_sale_qty = (float) $storeMaxSaleQty;
        }

        // Apply notification quantity from store config
        if (!empty($variant->use_store_config_notify_qty) && $variant->use_store_config_notify_qty > 0) {
            $variant->notify_qty = (float) $storeNotifyQty;
        }
    }

    /**
     * Validate quantity against min/max sale restrictions.
     *
     * @param   object  $variant       The variant object with restriction settings.
     * @param   float   $cartTotalQty  Current quantity of this variant in cart.
     * @param   float   $addToQty      Additional quantity being added.
     *
     * @return  string  Error message if validation fails, empty string if valid.
     *
     * @since   6.0.0
     */
    public static function validateQuantityRestrictions(
        object $variant,
        float $cartTotalQty,
        float $addToQty = 0.0
    ): string {
        // Skip validation if restrictions not enabled
        if (empty($variant->quantity_restriction)) {
            return '';
        }

        $quantityTotal = $cartTotalQty + $addToQty;
        $min           = (float) ($variant->min_sale_qty ?? 0);
        $max           = (float) ($variant->max_sale_qty ?? 0);

        // Check maximum first (more common restriction)
        if ($max > 0 && $quantityTotal > $max) {
            return Text::sprintf(
                'COM_J2COMMERCE_ERROR_MAX_QUANTITY_FOR_PRODUCT',
                (int) $max,
                (int) $cartTotalQty
            );
        }

        // Check minimum
        if ($min > 0 && $quantityTotal < $min) {
            return Text::sprintf(
                'COM_J2COMMERCE_ERROR_MIN_QUANTITY_FOR_PRODUCT',
                (int) $min
            );
        }

        return '';
    }

    /**
     * Get the minimum purchase quantity for a variant.
     *
     * @param   object  $variant  The variant object.
     *
     * @return  float  Minimum quantity (0 = no minimum).
     *
     * @since   6.0.0
     */
    public static function getMinimumQuantity(object $variant): float
    {
        if (empty($variant->quantity_restriction)) {
            return 0.0;
        }

        return (float) ($variant->min_sale_qty ?? 0);
    }

    /**
     * Get the maximum purchase quantity for a variant.
     *
     * @param   object  $variant  The variant object.
     *
     * @return  float  Maximum quantity (0 = no maximum).
     *
     * @since   6.0.0
     */
    public static function getMaximumQuantity(object $variant): float
    {
        if (empty($variant->quantity_restriction)) {
            return 0.0;
        }

        return (float) ($variant->max_sale_qty ?? 0);
    }

    // =========================================================================
    // CART QUANTITY METHODS
    // =========================================================================

    /**
     * Get the quantity of a variant already held in the relevant basket.
     *
     * ProductHelper::getTotalCartQuantity() owns this rule; this method only forwards to it
     * so the two cannot answer the same question differently.
     *
     * @param   int  $variantId  The variant ID.
     * @param   int  $cartId     Optional cart ID. When 0, resolves the current shopper's own
     *                           basket on the site app; elsewhere there is no shopper basket.
     *
     * @return  int  Quantity of the variant in that basket.
     *
     * @since   6.0.0
     *
     * @deprecated  6.6.2  Use ProductHelper::getTotalCartQuantity() instead.
     */
    public static function getCartQuantity(int $variantId, int $cartId = 0): int
    {
        return ProductHelper::getTotalCartQuantity($variantId, $cartId);
    }

    /**
     * Check if adding quantity would exceed stock.
     *
     * Weighs the caller's own basket, not every live basket — see
     * ProductHelper::getTotalCartQuantity() for why other baskets hold no stock.
     *
     * @param   object  $variant   The variant object.
     * @param   int     $addQty    Quantity to add.
     * @param   int     $cartId    Current cart ID (for existing quantity check).
     *
     * @return  bool  True if addition is allowed.
     *
     * @since   6.0.0
     *
     * @deprecated  6.6.2  Gate on ProductHelper::getTotalCartQuantity() instead.
     */
    public static function canAddToCart(object $variant, int $addQty, int $cartId = 0): bool
    {
        // If not managing stock or backorders allowed, can always add
        if (!self::isManagingStock($variant) || self::isBackorderAllowed($variant)) {
            return true;
        }

        $variantId      = (int) ($variant->j2commerce_variant_id ?? 0);
        $currentCartQty = self::getCartQuantity($variantId, $cartId);
        $totalQty       = $currentCartQty + $addQty;
        $availableQty   = (int) ($variant->quantity ?? 0);

        return $totalQty <= $availableQty;
    }

    // =========================================================================
    // STOCK DISPLAY METHODS
    // =========================================================================

    /**
     * Get stock status display text for a variant.
     *
     * Display options:
     * - always_show: Always show quantity or "in stock"
     * - low_stock: Only show when at/below notification threshold
     * - no_display: Never show stock info
     *
     * @param   object    $variant  The variant object.
     * @param   Registry  $params   Display parameters with stock_display_format.
     *
     * @return  string  Stock status text (may be empty based on settings).
     *
     * @since   6.0.0
     */
    public static function getStockDisplayText(object $variant, Registry $params): string
    {
        $displayFormat = $params->get('stock_display_format', 'always_show');
        $quantity      = (int) ($variant->quantity ?? 0);
        $notifyQty     = (int) ($variant->notify_qty ?? 0);

        switch ($displayFormat) {
            case 'always_show':
            default:
                if ($quantity > 0) {
                    $text = Text::sprintf('COM_J2COMMERCE_IN_STOCK_WITH_QUANTITY', $quantity);
                } else {
                    $text = Text::_('COM_J2COMMERCE_IN_STOCK');
                }

                // Backorder notification overrides normal display
                if (self::isBackorderAllowed($variant)
                    && self::requiresBackorderNotification($variant)
                    && $quantity < 1
                ) {
                    $text = Text::_('COM_J2COMMERCE_BACKORDER_NOTIFICATION');
                }

                return $text;

            case 'low_stock':
                // Only show if low stock
                if ($quantity > 0 && $quantity <= $notifyQty) {
                    $text = Text::sprintf('COM_J2COMMERCE_LOW_STOCK_WITH_QUANTITY', $quantity);
                } else {
                    $text = '';
                }

                // Backorder notification
                if (self::isBackorderAllowed($variant)
                    && self::requiresBackorderNotification($variant)
                    && $quantity < 1
                ) {
                    $text = Text::_('COM_J2COMMERCE_BACKORDER_NOTIFICATION');
                }

                return $text;

            case 'no_display':
                return '';
        }
    }

    /**
     * Get stock status CSS class for styling.
     *
     * @param   object  $variant  The variant object.
     *
     * @return  string  CSS class name.
     *
     * @since   6.0.0
     */
    public static function getStockStatusClass(object $variant): string
    {
        if (self::isOutOfStock($variant)) {
            if (self::isBackorderAllowed($variant)) {
                return 'j2commerce-stock-backorder';
            }

            return 'j2commerce-stock-out';
        }

        if (self::isLowStock($variant)) {
            return 'j2commerce-stock-low';
        }

        return 'j2commerce-stock-in';
    }

    /**
     * Get stock status badge HTML.
     *
     * @param   object    $variant  The variant object.
     * @param   Registry  $params   Display parameters.
     *
     * @return  string  HTML for stock status badge.
     *
     * @since   6.0.0
     */
    public static function getStockBadge(object $variant, Registry $params): string
    {
        $text = self::getStockDisplayText($variant, $params);

        if (empty($text)) {
            return '';
        }

        $class = self::getStockStatusClass($variant);

        return \sprintf(
            '<span class="badge %s">%s</span>',
            htmlspecialchars($class, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($text, ENT_QUOTES, 'UTF-8')
        );
    }

    // =========================================================================
    // INVENTORY AGGREGATION METHODS
    // =========================================================================

    /**
     * Get total stock across all variants for a product.
     *
     * @param   int  $productId  The product ID.
     *
     * @return  int  Total stock quantity.
     *
     * @since   6.0.0
     */
    public static function getProductTotalStock(int $productId): int
    {
        if ($productId < 1) {
            return 0;
        }

        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->select('SUM(' . $db->quoteName('pq.quantity') . ') AS total_stock')
            ->from($db->quoteName('#__j2commerce_productquantities', 'pq'))
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_variants', 'v') . ' ON ' .
                $db->quoteName('v.j2commerce_variant_id') . ' = ' . $db->quoteName('pq.variant_id')
            )
            ->where($db->quoteName('v.product_id') . ' = :productId')
            ->bind(':productId', $productId, ParameterType::INTEGER);

        $db->setQuery($query);

        return (int) ($db->loadResult() ?? 0);
    }

    /**
     * Get stock status summary for all variants of a product.
     *
     * @param   int  $productId  The product ID.
     *
     * @return  array  Array with keys: total_stock, variants_in_stock, variants_out_of_stock.
     *
     * @since   6.0.0
     */
    public static function getProductStockSummary(int $productId): array
    {
        if ($productId < 1) {
            return [
                'total_stock'           => 0,
                'variants_in_stock'     => 0,
                'variants_out_of_stock' => 0,
            ];
        }

        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->select([
                'SUM(' . $db->quoteName('pq.quantity') . ') AS total_stock',
                'SUM(CASE WHEN ' . $db->quoteName('pq.quantity') . ' > 0 THEN 1 ELSE 0 END) AS in_stock',
                'SUM(CASE WHEN ' . $db->quoteName('pq.quantity') . ' <= 0 THEN 1 ELSE 0 END) AS out_of_stock',
            ])
            ->from($db->quoteName('#__j2commerce_productquantities', 'pq'))
            ->join(
                'INNER',
                $db->quoteName('#__j2commerce_variants', 'v') . ' ON ' .
                $db->quoteName('v.j2commerce_variant_id') . ' = ' . $db->quoteName('pq.variant_id')
            )
            ->where($db->quoteName('v.product_id') . ' = :productId')
            ->bind(':productId', $productId, ParameterType::INTEGER);

        $db->setQuery($query);
        $result = $db->loadObject();

        return [
            'total_stock'           => (int) ($result->total_stock ?? 0),
            'variants_in_stock'     => (int) ($result->in_stock ?? 0),
            'variants_out_of_stock' => (int) ($result->out_of_stock ?? 0),
        ];
    }

    /**
     * Check if all variants of a product are sold out.
     *
     * @param   int  $productId  The product ID.
     *
     * @return  bool  True if all variants are out of stock.
     *
     * @since   6.0.0
     */
    public static function isProductSoldOut(int $productId): bool
    {
        $summary = self::getProductStockSummary($productId);

        return $summary['variants_in_stock'] === 0;
    }

    // =========================================================================
    // LOW STOCK REPORTING METHODS
    // =========================================================================

    /**
     * Get list of variants with low stock.
     *
     * @param   int|null  $limit  Maximum results to return (null = all).
     *
     * @return  array  Array of variant objects with low stock.
     *
     * @since   6.0.0
     */
    public static function getLowStockVariants(?int $limit = null): array
    {
        $db        = self::getDatabase();
        $notifyQty = self::effectiveNotifyQtySql();
        $query     = $db->getQuery(true)
            ->select($db->quoteName([
                'v.j2commerce_variant_id',
                'v.product_id',
                'v.sku',
                'pq.quantity',
            ]))
            ->select($notifyQty . ' AS ' . $db->quoteName('notify_qty'))
            ->from($db->quoteName('#__j2commerce_variants', 'v'))
            ->join(
                'LEFT',
                $db->quoteName('#__j2commerce_productquantities', 'pq') . ' ON ' .
                $db->quoteName('pq.variant_id') . ' = ' . $db->quoteName('v.j2commerce_variant_id')
            )
            ->where($db->quoteName('v.manage_stock') . ' = 1')
            ->where($db->quoteName('pq.quantity') . ' > 0')
            ->where($db->quoteName('pq.quantity') . ' <= ' . $notifyQty)
            ->where($notifyQty . ' > 0')
            ->order($db->quoteName('pq.quantity') . ' ASC');

        if ($limit !== null && $limit > 0) {
            $query->setLimit($limit);
        }

        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    /**
     * Get list of variants that are out of stock.
     *
     * @param   int|null  $limit  Maximum results to return (null = all).
     *
     * @return  array  Array of variant objects that are out of stock.
     *
     * @since   6.0.0
     */
    public static function getOutOfStockVariants(?int $limit = null): array
    {
        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName([
                'v.j2commerce_variant_id',
                'v.product_id',
                'v.sku',
                'v.allow_backorder',
                'pq.quantity',
            ]))
            ->from($db->quoteName('#__j2commerce_variants', 'v'))
            ->join(
                'LEFT',
                $db->quoteName('#__j2commerce_productquantities', 'pq') . ' ON ' .
                $db->quoteName('pq.variant_id') . ' = ' . $db->quoteName('v.j2commerce_variant_id')
            )
            ->where($db->quoteName('v.manage_stock') . ' = 1')
            ->where('(' . $db->quoteName('pq.quantity') . ' <= 0 OR ' . $db->quoteName('pq.quantity') . ' IS NULL)')
            ->order($db->quoteName('v.j2commerce_variant_id') . ' ASC');

        if ($limit !== null && $limit > 0) {
            $query->setLimit($limit);
        }

        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    /**
     * Get count of variants with low stock.
     *
     * @return  int  Count of low stock variants.
     *
     * @since   6.0.0
     */
    public static function getLowStockCount(): int
    {
        $db        = self::getDatabase();
        $notifyQty = self::effectiveNotifyQtySql();
        $query     = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_variants', 'v'))
            ->join(
                'LEFT',
                $db->quoteName('#__j2commerce_productquantities', 'pq') . ' ON ' .
                $db->quoteName('pq.variant_id') . ' = ' . $db->quoteName('v.j2commerce_variant_id')
            )
            ->where($db->quoteName('v.manage_stock') . ' = 1')
            ->where($db->quoteName('pq.quantity') . ' > 0')
            ->where($db->quoteName('pq.quantity') . ' <= ' . $notifyQty)
            ->where($notifyQty . ' > 0');

        $db->setQuery($query);

        return (int) $db->loadResult();
    }

    /** SQL for the low stock threshold in force on variant row `v`: the store's, or its own. */
    private static function effectiveNotifyQtySql(): string
    {
        $db = self::getDatabase();

        return 'CASE WHEN ' . $db->quoteName('v.use_store_config_notify_qty') . ' > 0 THEN '
            . ConfigHelper::getNotifyQuantity() . ' ELSE ' . $db->quoteName('v.notify_qty') . ' END';
    }

    /**
     * Get count of out of stock variants.
     *
     * @return  int  Count of out of stock variants.
     *
     * @since   6.0.0
     */
    public static function getOutOfStockCount(): int
    {
        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_variants', 'v'))
            ->join(
                'LEFT',
                $db->quoteName('#__j2commerce_productquantities', 'pq') . ' ON ' .
                $db->quoteName('pq.variant_id') . ' = ' . $db->quoteName('v.j2commerce_variant_id')
            )
            ->where($db->quoteName('v.manage_stock') . ' = 1')
            ->where('(' . $db->quoteName('pq.quantity') . ' <= 0 OR ' . $db->quoteName('pq.quantity') . ' IS NULL)');

        $db->setQuery($query);

        return (int) $db->loadResult();
    }

    // =========================================================================
    // ORDER STOCK REDUCTION & RESTORATION
    // =========================================================================

    // New is not placed yet, Cancelled gave its units back, Failed is a dead end nothing sweeps.
    // Refunded holds, as in RedemptionHelper: partial refunds share the type. Unclassified holds.
    public const NON_HOLDING_TYPES = [
        OrderStatusHelper::TYPE_NEW,
        OrderStatusHelper::TYPE_FAILED,
        OrderStatusHelper::TYPE_CANCELLED,
    ];

    /**
     * The ids StockCommittedSeedHelper and OrderUploadHelper query with, empty unless every
     * non-holding type is assigned: a partial set would seed unplaced orders as committed.
     *
     * @return int[]
     */
    public static function nonHoldingStatusIds(): array
    {
        $ids = [];

        foreach (self::NON_HOLDING_TYPES as $type) {
            if (!$typed = OrderStatusHelper::idsOfType($type)) {
                return [];
            }

            $ids = [...$ids, ...$typed];
        }

        return $ids;
    }

    /**
     * Does an order in this status hold reserved stock?
     *
     * @since   6.5.0
     */
    public static function statusHoldsStock(int $statusId): bool
    {
        return !\in_array(OrderStatusHelper::getType($statusId), self::NON_HOLDING_TYPES, true);
    }

    /** Does this order currently hold deducted stock? */
    public static function orderStockCommitted(string $orderId): bool
    {
        if ($orderId === '') {
            return false;
        }

        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName('stock_committed'))
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);

        $db->setQuery($query);

        return (int) $db->loadResult() === 1;
    }

    /**
     * Claim the transition by flipping the flag, and report whether this caller won it.
     *
     * The conditional UPDATE is the lock. Two requests arriving together — a webhook
     * delivered twice, or one racing the shopper's browser return — would otherwise both
     * read the old value and both move the stock.
     */
    private static function claimStockCommitted(string $orderId, bool $committed): bool
    {
        $db   = self::getDatabase();
        $to   = $committed ? 1 : 0;
        $from = $committed ? 0 : 1;

        $query = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_orders'))
            ->set($db->quoteName('stock_committed') . ' = :to')
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->where($db->quoteName('stock_committed') . ' = :from')
            ->bind(':to', $to, ParameterType::INTEGER)
            ->bind(':from', $from, ParameterType::INTEGER)
            ->bind(':orderId', $orderId);

        $db->setQuery($query);
        $db->execute();

        return $db->getAffectedRows() === 1;
    }

    /**
     * Apply the inventory side of an order status transition.
     *
     * Driven by what the order actually did, not by where it has been: the prior status
     * only ever described the rule in force when that status was written, and that rule
     * has changed. stock_committed records the debit itself, so a status set the order
     * never earned cannot produce a credit, and an order created in one pass at a holding
     * status — with no items to debit yet — never claims one.
     *
     * @param   string  $orderId      The order_id string (NOT the PK).
     * @param   int     $newStatusId  Status being written.
     *
     * @return  int|null  The new stock_committed value when it changed, otherwise null.
     *
     * @since   6.5.0
     */
    public static function applyStatusTransition(string $orderId, int $newStatusId): ?int
    {
        if ($orderId === '') {
            return null;
        }

        if (self::statusHoldsStock($newStatusId)) {
            // Claim before debiting, so a concurrent writer cannot debit the same order.
            if (!self::claimStockCommitted($orderId, true)) {
                return null;
            }

            // An order with no items yet — created in one pass at a holding status — has
            // nothing to account for. Release the claim so it can never credit later.
            if (!self::reduceOrderStock($orderId)) {
                self::claimStockCommitted($orderId, false);

                return null;
            }

            return 1;
        }

        if (!self::claimStockCommitted($orderId, false)) {
            return null;
        }

        self::restoreOrderStock($orderId);

        return 0;
    }

    /**
     * Reduce stock for all items in an order.
     *
     * Called when an order status changes to Confirmed (1).
     * Reduce stock quantities for all items in a confirmed order.
     *
     * @param   string  $orderId  The order_id string (NOT the PK).
     *
     * @return  void
     *
     * @since   6.0.10
     */
    public static function reduceOrderStock(string $orderId): bool
    {
        if (empty($orderId)) {
            return false;
        }

        $items = self::loadOrderItemsWithVariants($orderId);

        if (empty($items)) {
            return false;
        }


        \Joomla\CMS\Plugin\PluginHelper::importPlugin('j2commerce');

        foreach ($items as $item) {
            if ((int) ($item->product_id ?? 0) <= 0 || (int) ($item->variant_id ?? 0) <= 0) {
                continue;
            }

            $variant = self::buildVariantObject($item);

            // Dispatched before the gate: a composite parent deliberately does not manage its
            // own stock, so a listener that adjusts the components has to see the item core
            // is about to skip.
            J2CommerceHelper::plugin()->event('BeforeStockReduction', [$orderId, &$item]);

            if (!self::isManagingStock($variant)) {
                continue;
            }

            $qty            = (int) $item->orderitem_quantity;
            $oldStock       = self::getStockQuantity((int) $item->variant_id);
            $allowBackorder = self::isBackorderAllowed($variant);
            $wasAlreadyZero = ($oldStock <= 0 && $allowBackorder);

            // Stock Status is the owner's to set: a sell-out reads as out of stock from the
            // quantity, and stamping the flag here left it Out of Stock after every restock.
            $newStock = self::adjustVariantStock((int) $item->variant_id, -$qty);
            self::adjustSold((int) $item->variant_id, $qty);

            $historyComment = OrderHistoryHelper::text(
                'COM_J2COMMERCE_ORDERITEM_STOCK_REDUCED',
                $item->orderitem_name ?? '',
                $oldStock,
                $newStock
            );

            if ($wasAlreadyZero) {
                $historyComment .= ' (backorder)';
            }

            OrderHistoryHelper::add(orderId: $orderId, comment: $historyComment);

            $variant->quantity = $newStock;
            self::sendStockNotifications($variant, $newStock, $qty, $orderId);

            J2CommerceHelper::plugin()->event('AfterStockAdjust', [(int) $item->variant_id, $newStock]);
        }

        // Items existed, so this order's stock is now accounted for — even if every line
        // turned out to be unmanaged and nothing actually moved.
        return true;
    }

    /**
     * Restore stock for all items in an order.
     *
     * Called when an order status changes to Cancelled (6).
     * Restore stock quantities for all items in a cancelled/refunded order.
     *
     * @param   string  $orderId  The order_id string (NOT the PK).
     *
     * @return  void
     *
     * @since   6.0.10
     */
    public static function restoreOrderStock(string $orderId): void
    {
        if (empty($orderId)) {
            return;
        }

        $items = self::loadOrderItemsWithVariants($orderId);

        if (empty($items)) {
            return;
        }

        \Joomla\CMS\Plugin\PluginHelper::importPlugin('j2commerce');

        foreach ($items as $item) {
            if ((int) ($item->product_id ?? 0) <= 0 || (int) ($item->variant_id ?? 0) <= 0) {
                continue;
            }

            $variant = self::buildVariantObject($item);

            // Mirrors reduceOrderStock(): dispatched before the gate so a cancellation restores
            // the same set the order decremented.
            J2CommerceHelper::plugin()->event('BeforeStockRestore', [$orderId, &$item]);

            if (!self::isManagingStock($variant)) {
                continue;
            }

            $qty      = (int) $item->orderitem_quantity;
            $oldStock = self::getStockQuantity((int) $item->variant_id);

            $newStock = self::adjustVariantStock((int) $item->variant_id, $qty);
            self::adjustSold((int) $item->variant_id, -$qty);

            if ($newStock > 0) {
                self::setVariantAvailability((int) $item->variant_id, 1);
            }

            OrderHistoryHelper::add(
                orderId: $orderId,
                comment: OrderHistoryHelper::text(
                    'COM_J2COMMERCE_ORDERITEM_STOCK_INCREASED',
                    $item->orderitem_name ?? '',
                    $oldStock,
                    $newStock
                ),
            );

            J2CommerceHelper::plugin()->event('AfterStockAdjust', [(int) $item->variant_id, $newStock]);
        }
    }

    /**
     * Load order items joined with variant data for stock processing.
     *
     * @param   string  $orderId  The order_id string.
     *
     * @return  array  List of order item objects with variant fields.
     *
     * @since   6.0.10
     */
    private static function loadOrderItemsWithVariants(string $orderId): array
    {
        $db = self::getDatabase();

        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('oi.product_id'),
                $db->quoteName('oi.product_type'),
                $db->quoteName('oi.variant_id'),
                $db->quoteName('oi.orderitem_type'),
                $db->quoteName('oi.orderitem_quantity'),
                $db->quoteName('oi.orderitem_name'),
                $db->quoteName('oi.orderitem_sku'),
                $db->quoteName('oi.orderitem_params'),
                $db->quoteName('v.manage_stock'),
                $db->quoteName('v.allow_backorder'),
                $db->quoteName('v.notify_qty'),
                $db->quoteName('v.use_store_config_notify_qty'),
            ])
            ->from($db->quoteName('#__j2commerce_orderitems', 'oi'))
            ->join(
                'LEFT',
                $db->quoteName('#__j2commerce_variants', 'v') .
                ' ON ' . $db->quoteName('v.j2commerce_variant_id') . ' = ' . $db->quoteName('oi.variant_id')
            )
            ->where($db->quoteName('oi.order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);

        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    /**
     * Build a variant-like object from an order item row.
     *
     * @param   object  $item  Order item row with variant fields from JOIN.
     *
     * @return  object  Variant object suitable for isManagingStock/isBackorderAllowed checks.
     *
     * @since   6.0.10
     */
    private static function buildVariantObject(object $item): object
    {
        $variant = (object) [
            'j2commerce_variant_id'       => (int) $item->variant_id,
            'product_id'                  => (int) $item->product_id,
            'manage_stock'                => (int) ($item->manage_stock ?? 0),
            'allow_backorder'             => (int) ($item->allow_backorder ?? 0),
            'notify_qty'                  => (float) ($item->notify_qty ?? 0),
            'use_store_config_notify_qty' => (int) ($item->use_store_config_notify_qty ?? 0),
            'sku'                         => $item->orderitem_sku ?? '',
        ];

        self::applyQuantityRestrictions($variant);

        return $variant;
    }

    /**
     * Adjust variant stock quantity atomically.
     *
     * Uses atomic SQL update to prevent race conditions on concurrent orders.
     *
     * @param   int   $variantId       The variant ID.
     * @param   int   $delta           Amount to adjust (negative to reduce).
     * @param   bool  $allowNegative   Whether the variant may sell past zero (backorders).
     *
     * @return  int  The new stock quantity.
     *
     * @since   6.0.10
     */
    /**
     * Public entry point for single-variant stock adjustment (admin order editing).
     *
     * $allowNegative no longer affects the stored value — stock is always recorded as the
     * signed truth — but the parameter is kept so existing callers, including any using
     * named arguments, are unaffected. adjustStockAndAvailability() still consults it to
     * decide whether hitting zero should mark the variant unavailable.
     */
    public static function adjustStock(int $variantId, int $delta, bool $allowNegative = false): int
    {
        $newStock = self::adjustVariantStock($variantId, $delta);

        J2CommerceHelper::plugin()->event('AfterStockAdjust', [$variantId, $newStock]);

        return $newStock;
    }

    /**
     * Adjust a variant's stock and, as restoreOrderStock() does, mark it in stock again once
     * the quantity is positive. A sell-out is left to the quantity, never stamped on the flag.
     * $allowNegative is kept for existing callers. Returns new stock.
     */
    public static function adjustStockAndAvailability(int $variantId, int $delta, bool $allowNegative = false): int
    {
        $newStock = self::adjustVariantStock($variantId, $delta);

        if ($newStock > 0) {
            self::setVariantAvailability($variantId, 1);
        }

        J2CommerceHelper::plugin()->event('AfterStockAdjust', [$variantId, $newStock]);

        return $newStock;
    }

    /** Move a variant's sold count with an order's stock; never below zero. */
    public static function adjustSold(int $variantId, int $delta): void
    {
        if ($variantId < 1 || $delta === 0) {
            return;
        }

        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_productquantities'))
            ->set($db->quoteName('sold') . ' = GREATEST(0, ' . $db->quoteName('sold') . ' + :delta)')
            ->where($db->quoteName('variant_id') . ' = :variantId')
            ->bind(':delta', $delta, ParameterType::INTEGER)
            ->bind(':variantId', $variantId, ParameterType::INTEGER);

        $db->setQuery($query)->execute();
    }

    /**
     * Apply a signed delta to a variant's stock and return the resulting quantity.
     *
     * Nothing is clamped here. A debit used to stop at zero while the matching credit
     * added back the full line quantity, so a debit larger than the stock on hand
     * returned more than it ever took and manufactured the difference. Storing the true
     * signed value keeps the two symmetrical; a negative reads as oversold, which is a
     * fact worth keeping. Callers that must not show a negative use
     * getAvailableQuantity(), which floors at zero for display.
     */
    private static function adjustVariantStock(int $variantId, int $delta): int
    {
        $db = self::getDatabase();

        // Check if record exists
        $query = $db->getQuery(true)
            ->select($db->quoteName('j2commerce_productquantity_id'))
            ->from($db->quoteName('#__j2commerce_productquantities'))
            ->where($db->quoteName('variant_id') . ' = :variantId')
            ->bind(':variantId', $variantId, ParameterType::INTEGER);

        $db->setQuery($query);
        $existingId = $db->loadResult();

        if ($existingId) {
            // Atomic update — avoids read-then-write race condition
            $db->setQuery(
                'UPDATE ' . $db->quoteName('#__j2commerce_productquantities') .
                ' SET ' . $db->quoteName('quantity') . ' = ' .
                $db->quoteName('quantity') . ' + ' . (int) $delta .
                ' WHERE ' . $db->quoteName('variant_id') . ' = ' . (int) $variantId
            );

            $db->execute();
        } else {
            // Insert new record. A debit against a variant with no quantity row still
            // records what it took, so the matching credit returns that and no more.
            $newQty = $delta;

            $query = $db->getQuery(true)
                ->insert($db->quoteName('#__j2commerce_productquantities'))
                ->columns($db->quoteName(['variant_id', 'quantity', 'on_hold', 'sold', 'product_attributes']))
                ->values((int) $variantId . ', ' . (int) $newQty . ', 0, 0, ' . $db->quote(''));

            $db->setQuery($query);
            $db->execute();
        }

        // Read back the actual new quantity
        return self::getStockQuantity($variantId);
    }

    /**
     * Set variant availability flag.
     *
     * @param   int  $variantId     The variant ID.
     * @param   int  $availability  0 = unavailable, 1 = available.
     *
     * @return  void
     *
     * @since   6.0.10
     */
    private static function setVariantAvailability(int $variantId, int $availability): void
    {
        $db = self::getDatabase();

        $query = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_variants'))
            ->set($db->quoteName('availability') . ' = :availability')
            ->where($db->quoteName('j2commerce_variant_id') . ' = :variantId')
            ->bind(':availability', $availability, ParameterType::INTEGER)
            ->bind(':variantId', $variantId, ParameterType::INTEGER);

        $db->setQuery($query);
        $db->execute();
    }

    /**
     * Dispatch stock notification events after stock change.
     *
     * Dispatches: onJ2CommerceProductOnBackorder, onJ2CommerceNotifyNoStock, onJ2CommerceNotifyLowStock
     *
     * @param   object  $variant     Variant object (must have notify_qty, quantity).
     * @param   int     $newStock    The new stock quantity after adjustment.
     * @param   int     $qtyOrdered  The quantity ordered/restored.
     * @param   string  $orderId     The order_id string.
     *
     * @return  void
     *
     * @since   6.0.10
     */
    private static function sendStockNotifications(object $variant, int $newStock, int $qtyOrdered, string $orderId): void
    {
        $pluginHelper = J2CommerceHelper::plugin();

        if ($newStock < 0) {
            $pluginHelper->event('ProductOnBackorder', [$variant, $orderId, $qtyOrdered]);
        }

        $notificationSent = false;

        if ($newStock <= 0) {
            $pluginHelper->event('NotifyNoStock', [$variant]);
            $notificationSent = true;
        }

        $notifyQty = (float) ($variant->notify_qty ?? 0);

        if (!$notificationSent && $notifyQty > 0 && $notifyQty >= $newStock) {
            $pluginHelper->event('NotifyLowStock', [$variant, $newStock]);
        }
    }
}
