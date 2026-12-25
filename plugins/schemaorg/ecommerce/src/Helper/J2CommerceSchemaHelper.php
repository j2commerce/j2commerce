<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  Schemaorg.ecommerce
 *
 * @copyright   (C) 2024-2026 J2Commerce, LLC All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Plugin\Schemaorg\Ecommerce\Helper;

use J2Commerce\Component\J2commerce\Administrator\Helper\ImageHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\InventoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ProductHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ProductTypeHelper;
use J2Commerce\Component\J2commerce\Site\Helper\ProductVisibilityHelper;
use J2Commerce\Component\J2commerce\Site\Helper\RouteHelper;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;
use Joomla\String\StringHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Helper class for extracting J2Commerce product data for schema generation.
 *
 * This class provides methods to detect J2Commerce products, extract product data,
 * and map J2Commerce fields to schema.org properties.
 *
 * @since  6.0.0
 */
class J2CommerceSchemaHelper
{
    /**
     * Singleton instance
     *
     * @var    J2CommerceSchemaHelper|null
     * @since  6.0.0
     */
    private static ?J2CommerceSchemaHelper $instance = null;

    /**
     * Database interface
     *
     * @var    DatabaseInterface
     * @since  6.0.0
     */
    private DatabaseInterface $db;

    /**
     * J2Commerce configuration cache
     *
     * @var    array|null
     * @since  6.0.0
     */
    private ?array $j2commerceConfig = null;

    /**
     * Product cache to avoid repeated queries
     *
     * @var    array
     * @since  6.0.0
     */
    private array $productCache = [];

    /**
     * Constructor
     *
     * @since  6.0.0
     */
    public function __construct()
    {
        $this->db = Factory::getContainer()->get(DatabaseInterface::class);
    }

    /**
     * Get the singleton instance
     *
     * @return  J2CommerceSchemaHelper
     *
     * @since   6.0.0
     */
    public static function getInstance(): J2CommerceSchemaHelper
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Check if J2Commerce is installed and enabled
     *
     * @return  boolean  True if J2Commerce is available
     *
     * @since   6.0.0
     */
    public function isJ2CommerceAvailable(): bool
    {
        // Check if the component is enabled
        if (!ComponentHelper::isEnabled('com_j2commerce')) {
            return false;
        }

        return class_exists(J2CommerceHelper::class);
    }

    /**
     * Get J2Commerce product by article ID
     *
     * @param   int  $articleId  The Joomla article ID
     *
     * @return  object|null  The product object or null if not found
     *
     * @since   6.0.0
     */
    public function getProductByArticleId(int $articleId): ?object
    {
        $cacheKey = 'article_' . $articleId;

        if (isset($this->productCache[$cacheKey])) {
            return $this->productCache[$cacheKey];
        }

        if (!$this->isJ2CommerceAvailable()) {
            return null;
        }

        try {
            // Query the product table
            $query = $this->db->getQuery(true)
                ->select('p.*')
                ->from($this->db->quoteName('#__j2commerce_products', 'p'))
                ->where($this->db->quoteName('p.product_source') . ' = ' . $this->db->quote('com_content'))
                ->where($this->db->quoteName('p.product_source_id') . ' = :articleId')
                ->where($this->db->quoteName('p.enabled') . ' = 1')
                ->bind(':articleId', $articleId, ParameterType::INTEGER);

            $this->db->setQuery($query);
            $product = $this->db->loadObject();

            // The article id comes from request input, so it also resolves while an
            // error document renders — describe only what the visitor may see.
            if (!$product || !ProductVisibilityHelper::isViewable((int) $product->j2commerce_product_id)) {
                $this->productCache[$cacheKey] = null;
                return null;
            }

            // Load additional product data
            $this->loadProductDetails($product);

            $this->productCache[$cacheKey] = $product;

            return $product;

        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Get J2Commerce product by product ID
     *
     * @param   int  $productId  The J2Commerce product ID
     *
     * @return  object|null  The product object or null if not found
     *
     * @since   6.0.0
     */
    public function getProductById(int $productId): ?object
    {
        $cacheKey = 'product_' . $productId;

        if (isset($this->productCache[$cacheKey])) {
            return $this->productCache[$cacheKey];
        }

        if (!$this->isJ2CommerceAvailable() || !ProductVisibilityHelper::isViewable($productId)) {
            $this->productCache[$cacheKey] = null;
            return null;
        }

        try {
            $productHelper = J2CommerceHelper::product();
            $product       = $productHelper->getFullProduct($productId);


            if (!$product || !isset($product->j2commerce_product_id)) {
                // Fallback to direct database query
                $query = $this->db->getQuery(true)
                    ->select('p.*')
                    ->from($this->db->quoteName('#__j2commerce_products', 'p'))
                    ->where($this->db->quoteName('p.j2commerce_product_id') . ' = :productId')
                    ->where($this->db->quoteName('p.enabled') . ' = 1')
                    ->bind(':productId', $productId, ParameterType::INTEGER);

                $this->db->setQuery($query);
                $product = $this->db->loadObject();

                if (!$product) {
                    $this->productCache[$cacheKey] = null;
                    return null;
                }
            }

            $this->loadProductDetails($product);

            $this->productCache[$cacheKey] = $product;

            return $product;

        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Load additional product details (variants, images, etc.)
     *
     * @param   object  $product  The product object to populate
     *
     * @return  void
     *
     * @since   6.0.0
     */
    private function loadProductDetails(object $product): void
    {
        $productId = (int) $product->j2commerce_product_id;

        // Load the master variant if not already loaded
        if (!isset($product->variant) || empty($product->variant)) {
            $product->variant = $this->getMasterVariant($productId);
        }

        // Load all variants - always check the database for variable products
        if (ProductTypeHelper::has($product->product_type ?? '', ProductTypeHelper::VARIANTS)) {
            // Only load if it is not already populated
            if (!isset($product->variants) || empty($product->variants)) {
                $product->variants = $this->getAllVariants($productId);
            }
        } else {
            // For simple products, use the master variant only
            $product->variants = $product->variant ? [$product->variant] : [];
        }

        // Load product images
        $product->images = $this->getProductImages($productId);

        // Load article data for name/description
        if ($product->product_source === 'com_content' && $product->product_source_id) {
            $product->source = $this->getArticleData((int) $product->product_source_id);
        }

        // Load manufacturer if set
        if (!empty($product->manufacturer_id)) {
            $product->manufacturer = $this->getManufacturer((int) $product->manufacturer_id);
        }
    }

    /**
     * Get the master variant for a product
     *
     * @param   int  $productId  The product ID
     *
     * @return  object|null  The variant object or null
     *
     * @since   6.0.0
     */
    public function getMasterVariant(int $productId): ?object
    {
        $query = $this->db->getQuery(true)
            ->select('v.*')
            ->from($this->db->quoteName('#__j2commerce_variants', 'v'))
            ->where($this->db->quoteName('v.product_id') . ' = :productId')
            ->where($this->db->quoteName('v.is_master') . ' = 1')
            ->bind(':productId', $productId, ParameterType::INTEGER);

        $this->db->setQuery($query);
        $variant = $this->db->loadObject();

        if ($variant) {
            // Load quantity data
            $this->loadVariantQuantity($variant);
        }

        return $variant;
    }

    /**
     * Get all variants for a product
     *
     * @param   int  $productId  The product ID
     *
     * @return  array  Array of variant objects
     *
     * @since   6.0.0
     */
    public function getAllVariants(int $productId): array
    {
        // Join with product_variant_optionvalues to get the variant_name (option value IDs)
        $query = $this->db->getQuery(true)
            ->select('v.*')
            ->select($this->db->quoteName('pvo.product_optionvalue_ids', 'variant_name'))
            ->from($this->db->quoteName('#__j2commerce_variants', 'v'))
            ->join(
                'LEFT',
                $this->db->quoteName('#__j2commerce_product_variant_optionvalues', 'pvo')
                . ' ON ' . $this->db->quoteName('v.j2commerce_variant_id') . ' = ' . $this->db->quoteName('pvo.variant_id')
            )
            ->where($this->db->quoteName('v.product_id') . ' = :productId')
            ->bind(':productId', $productId, ParameterType::INTEGER);

        $this->db->setQuery($query);
        $variants = $this->db->loadObjectList();

        foreach ($variants as $variant) {
            $this->loadVariantQuantity($variant);
        }

        return $variants ?: [];
    }

    /**
     * Load quantity data for a variant
     *
     * @param   object  $variant  The variant object
     *
     * @return  void
     *
     * @since   6.0.0
     */
    private function loadVariantQuantity(object $variant): void
    {
        $variantId = (int) $variant->j2commerce_variant_id;

        $query = $this->db->getQuery(true)
            ->select('pq.quantity, pq.sold')
            ->from($this->db->quoteName('#__j2commerce_productquantities', 'pq'))
            ->where($this->db->quoteName('pq.variant_id') . ' = :variantId')
            ->bind(':variantId', $variantId, ParameterType::INTEGER);

        $this->db->setQuery($query);
        $qty = $this->db->loadObject();

        $variant->quantity = $qty->quantity ?? 0;
        $variant->sold_qty = $qty->sold ?? 0;
    }

    /**
     * Get product images
     *
     * @param   int  $productId  The product ID
     *
     * @return  object|null  The images object or null
     *
     * @since   6.0.0
     */
    public function getProductImages(int $productId): ?object
    {
        $query = $this->db->getQuery(true)
            ->select('*')
            ->from($this->db->quoteName('#__j2commerce_productimages'))
            ->where($this->db->quoteName('product_id') . ' = :productId')
            ->bind(':productId', $productId, ParameterType::INTEGER);

        $this->db->setQuery($query);

        return $this->db->loadObject();
    }

    /**
     * Get article data
     *
     * @param   int  $articleId  The article ID
     *
     * @return  object|null  The article object or null
     *
     * @since   6.0.0
     */
    public function getArticleData(int $articleId): ?object
    {
        $query = $this->db->getQuery(true)
            ->select('c.id, c.title, c.alias, c.introtext, c.fulltext, c.state, c.catid, c.images, c.access')
            ->from($this->db->quoteName('#__content', 'c'))
            ->where($this->db->quoteName('c.id') . ' = :articleId')
            ->bind(':articleId', $articleId, ParameterType::INTEGER);

        $this->db->setQuery($query);

        return $this->db->loadObject();
    }

    /**
     * A J2Commerce product can be overridden from two schemaorg surfaces -- the linked
     * article's own tab (com_content.article) and the native product form
     * (com_j2commerce.product) -- but a page renders under only one of them, and the core
     * matcher only finds a row whose context and itemId both match the render. Read the row
     * for whichever context is being asked about, so the caller can also try the sibling.
     */
    public function getStoredSchemaOverride(string $context, int $itemId): array
    {
        if ($itemId <= 0) {
            return [];
        }

        $query = $this->db->getQuery(true)
            ->select($this->db->quoteName('schema'))
            ->from($this->db->quoteName('#__schemaorg'))
            ->where($this->db->quoteName('context') . ' = :context')
            ->where($this->db->quoteName('itemId') . ' = :itemId')
            ->where($this->db->quoteName('schemaType') . ' = ' . $this->db->quote('Ecommerce'))
            ->bind(':context', $context)
            ->bind(':itemId', $itemId, ParameterType::INTEGER);

        $this->db->setQuery($query);

        $stored = $this->db->loadResult();

        return empty($stored) ? [] : (new Registry($stored))->toArray();
    }

    /**
     * Get manufacturer data
     *
     * @param   int  $manufacturerId  The manufacturer ID
     *
     * @return  object|null  The manufacturer object or null
     *
     * @since   6.0.0
     */
    public function getManufacturer(int $manufacturerId): ?object
    {
        $query = $this->db->getQuery(true)
            ->select('m.*, a.company')
            ->from($this->db->quoteName('#__j2commerce_manufacturers', 'm'))
            ->join(
                'LEFT',
                $this->db->quoteName('#__j2commerce_addresses', 'a')
                . ' ON ' . $this->db->quoteName('m.address_id') . ' = ' . $this->db->quoteName('a.j2commerce_address_id')
            )
            ->where($this->db->quoteName('m.j2commerce_manufacturer_id') . ' = :manufacturerId')
            ->bind(':manufacturerId', $manufacturerId, ParameterType::INTEGER);

        $this->db->setQuery($query);

        return $this->db->loadObject();
    }

    /**
     * Get J2Commerce configuration value
     *
     * @param   string  $key      The configuration key
     * @param   mixed   $default  The default value
     *
     * @return  mixed  The configuration value
     *
     * @since   6.0.0
     */
    public function getConfig(string $key, $default = null)
    {
        return ComponentHelper::getParams('com_j2commerce')->get($key, $default);
    }




    /**
     * Get the store currency code
     *
     * @return  string  The currency code (e.g., 'USD')
     *
     * @since   6.0.0
     */
    public function getCurrencyCode(): string
    {
        return $this->getConfig('config_currency', 'USD');
    }

    /**
     * Get the store name
     *
     * @return  string  The store name
     *
     * @since   6.0.0
     */
    public function getStoreName(): string
    {
        return $this->getConfig('store_name', '');
    }

    /**
     * Map product availability to schema.org availability URL
     *
     * @param   object  $variant  The variant object
     *
     * @return  string  The schema.org availability URL
     *
     * @since   6.0.0
     */
    /**
     * The schema.org availability the product page's own stock decision implies.
     *
     * ProductHelper::checkStockStatus() is what components/com_j2commerce/tmpl/product/
     * default_stock.php ultimately renders, so it is the only correct source here. A second
     * reading of the raw columns drifts from it - this method used to return InStock whenever
     * manage_stock was off, which contradicted the owner's own Stock Status switch.
     *
     * @param   object  $variant  The variant object
     *
     * @return  string  A schema.org availability URL
     *
     * @since   6.0.0
     */
    public function mapAvailability(object $variant): string
    {
        // The owner's manual switch outranks everything, exactly as checkStockStatus() has it.
        if (InventoryHelper::isMarkedOutOfStock($variant)) {
            return 'https://schema.org/OutOfStock';
        }

        $quantity = $this->minimumQuantity($variant);

        if (!ProductHelper::managingStock($variant) || ProductHelper::validateStock($variant, $quantity)) {
            return 'https://schema.org/InStock';
        }

        // checkStockStatus() stops one step earlier and calls this purchasable, because a store
        // that accepts backorders can still take the order. Schema has to say whether the goods
        // are on hand, so the two answers separate here rather than collapsing into InStock.
        return ProductHelper::backordersAllowed($variant)
            ? 'https://schema.org/BackOrder'
            : 'https://schema.org/OutOfStock';
    }

    /** The smallest quantity a shopper can order, from the store's settings when the variant follows them. */
    private function minimumQuantity(object $variant): int
    {
        if ((int) ($variant->quantity_restriction ?? 0) !== 1) {
            return 1;
        }

        // Callers pass the stored row, which keeps its own numbers while the store's apply.
        $variant = clone $variant;
        ProductHelper::applyQuantityRestriction($variant);

        return max(1, (int) ($variant->min_sale_qty ?? 0));
    }

    /**
     * Get the product price (base price without tax modifications)
     *
     * @param   object  $variant  The variant object
     *
     * @return  float  The product price
     *
     * @since   6.0.0
     */
    public function getProductPrice(object $variant, ?object $product = null): float
    {
        $productHelper = J2CommerceHelper::product();

        // price is the raw base column; the page renders getPrice()->price (tiered, sale and
        // customer-group pricing) run through the configured tax display adjustment.
        $quantity = $this->minimumQuantity($variant);

        $pricing = $productHelper->getPrice($variant, $quantity);
        $price   = $pricing === false ? (float) ($variant->price ?? 0.00) : (float) $pricing->price;

        return $productHelper->getDisplayPrice($price, $product);
    }

    /**
     * Build full URL for product
     *
     * @param   object  $product  The product object
     *
     * @return  string  The full product URL
     *
     * @since   6.0.0
     */
    public function getProductUrl(object $product): string
    {
        // Use J2Commerce's RouteHelper for proper SEF URL generation
        if ($this->isJ2CommerceAvailable() && isset($product->j2commerce_product_id)) {
            try {
                $productId = (int) $product->j2commerce_product_id;
                $alias     = $product->alias ?? null;
                $catid     = (int) ($product->catid ?? 0) ?: null;

                // Route::_() already resolves the base path, so prefixing Uri::root()
                // repeats it on a subdirectory install. Let Route build the absolute
                // URL instead, unescaped — this value is emitted into JSON-LD, not HTML.
                return Route::_(
                    RouteHelper::getProductRoute($productId, $alias, $catid),
                    false,
                    Route::TLS_IGNORE,
                    true
                );
            } catch (\Exception $e) {
                // Fall through to article URL
            }
        }

        return Uri::root();
    }

    /**
     * Get full image URL
     *
     * @param   string  $imagePath  The relative image path
     *
     * @return  string  The full image URL
     *
     * @since   6.0.0
     */
    public function getImageUrl(string $imagePath): string
    {
        return str_replace(' ', '%20', ImageHelper::getImageUrl($imagePath));
    }

    /**
     * Get all product images as an array of URLs
     *
     * @param   object  $product  The product object
     *
     * @return  array  Array of image URLs
     *
     * @since   6.0.0
     */
    public function getAllProductImages(object $product): array
    {
        $images = [];

        if (!isset($product->images) || !$product->images) {
            // Try to get from article images
            if (isset($product->source->images)) {
                $articleImages = json_decode($product->source->images, true);

                if (!empty($articleImages['image_intro'])) {
                    $images[] = $this->getImageUrl($articleImages['image_intro']);
                }

                if (!empty($articleImages['image_fulltext'])) {
                    $images[] = $this->getImageUrl($articleImages['image_fulltext']);
                }
            }

            return $images;
        }

        // Main image
        if (!empty($product->images->main_image)) {
            $images[] = $this->getImageUrl($product->images->main_image);
        }

        // Thumbnail (if different from main)
        if (!empty($product->images->thumb_image) && $product->images->thumb_image !== $product->images->main_image) {
            $images[] = $this->getImageUrl($product->images->thumb_image);
        }

        // Additional images
        if (!empty($product->images->additional_images)) {
            $additionalImages = json_decode($product->images->additional_images, true);

            if (\is_array($additionalImages)) {
                foreach ($additionalImages as $img) {
                    if (!empty($img)) {
                        $images[] = $this->getImageUrl($img);
                    }
                }
            }
        }

        return array_unique($images);
    }

    /**
     * Get the product name
     *
     * @param   object  $product  The product object
     *
     * @return  string  The product name
     *
     * @since   6.0.0
     */
    public function getProductName(object $product): string
    {
        // Check for product_name first (from J2Commerce)
        if (!empty($product->product_name)) {
            return $product->product_name;
        }

        if (isset($product->source->title)) {
            return $product->source->title;
        }

        return '';
    }

    /** variant_name is a raw id CSV from getAllVariants(), or a label the component already resolved - only the id form needs resolving. */
    public function getVariantLabel(object $variant): string
    {
        $raw = trim((string) ($variant->variant_name_ids ?? $variant->variant_name ?? ''));

        if ($raw === '' || preg_match('/^\d+(?:\s*,\s*\d+)*$/', $raw) !== 1 || !class_exists(J2CommerceHelper::class)) {
            return $raw;
        }

        // Resolve one id at a time. getVariantNamesByCSV() joins with a bare comma, which
        // is indistinguishable from a comma inside an option value name such as "1,000 ct".
        $helper = J2CommerceHelper::product();
        $names  = array_filter(array_map(
            static fn (int $id): string => trim($helper->getOptionValueName($id)),
            array_filter(array_map('intval', explode(',', $raw)))
        ));

        return $names !== [] ? implode(', ', $names) : $raw;
    }

    /**
     * Get product description
     *
     * @param   object  $product  The product object
     * @param   int     $maxLength  Maximum description length (0 = unlimited)
     *
     * @return  string  The product description
     *
     * @since   6.0.0
     */
    public function getProductDescription(object $product, int $maxLength = 0): string
    {
        $description = '';

        // Try to get from article introtext
        if (isset($product->source->introtext)) {
            $description = strip_tags($product->source->introtext);
        }

        // Clean up whitespace
        $description = preg_replace('/\s+/', ' ', trim($description));

        // Truncate if needed
        if ($maxLength > 0 && StringHelper::strlen($description) > $maxLength) {
            $description = StringHelper::substr($description, 0, max(0, $maxLength - 3)) . '...';
        }

        return $description;
    }

    /**
     * Check if product is a variable product type
     *
     * @param   object  $product  The product object
     *
     * @return  boolean  True if variable product
     *
     * @since   6.0.0
     */
    public function isVariableProduct(object $product): bool
    {
        return ProductTypeHelper::has($product->product_type ?? '', ProductTypeHelper::VARIANTS);
    }

    /**
     * Get variant option names for variesBy property
     *
     * @param   int  $productId  The product ID
     *
     * @return  array  Array of option names
     *
     * @since   6.0.0
     */
    public function getVariantOptions(int $productId): array
    {
        $query = $this->db->getQuery(true)
            ->select('DISTINCT o.option_name')
            ->from($this->db->quoteName('#__j2commerce_product_options', 'po'))
            ->join('LEFT', $this->db->quoteName('#__j2commerce_options', 'o') . ' ON po.option_id = o.j2commerce_option_id')
            ->where($this->db->quoteName('po.product_id') . ' = :productId')
            ->where($this->db->quoteName('po.is_variant') . ' = 1')
            ->bind(':productId', $productId, ParameterType::INTEGER);

        $this->db->setQuery($query);
        $results = $this->db->loadColumn();

        return $results ?: [];
    }

    /**
     * Map option name to schema.org property URL
     *
     * @param   string  $optionName  The option name
     *
     * @return  string  The schema.org property URL
     *
     * @since   6.0.0
     */
    public function mapOptionToSchemaProperty(string $optionName): string
    {
        $optionLower = strtolower($optionName);

        $mapping = [
            'color'    => 'https://schema.org/color',
            'colour'   => 'https://schema.org/color',
            'size'     => 'https://schema.org/size',
            'material' => 'https://schema.org/material',
            'pattern'  => 'https://schema.org/pattern',
            'width'    => 'https://schema.org/width',
            'height'   => 'https://schema.org/height',
            'depth'    => 'https://schema.org/depth',
            'weight'   => 'https://schema.org/weight',
        ];

        return $mapping[$optionLower] ?? 'https://schema.org/' . ucfirst($optionLower);
    }

    /**
     * Clear the product cache
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function clearCache(): void
    {
        $this->productCache = [];
    }

    /**
     * Plain text for every string in a graph node, whoever composed it. Entities are decoded
     * BEFORE tags are stripped so an encoded tag cannot survive the strip; the result no longer
     * depends on which JSON flags the platform serialiser chooses.
     */
    public function normaliseStrings(array $data): array
    {
        foreach ($data as $key => $value) {
            $data[$key] = match (true) {
                \is_array($value)  => $this->normaliseStrings($value),
                \is_string($value) => trim(strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'))),
                default            => $value,
            };
        }

        return $data;
    }

    /**
     * Keep only review markup that is eligible to be published.
     *
     * Google requires an AggregateRating to carry at least one of ratingCount or reviewCount,
     * and requires the markup to reflect review content the visitor can actually see; an
     * aggregate with no count, or an empty review list, is neither. One place decides
     * eligibility for every provider and every dispatch site, rather than each of them
     * being trusted to decide it correctly.
     *
     * A product with nothing to show therefore carries no aggregateRating and no review key
     * at all -- absent, rather than present and empty or null.
     */
    public function normaliseReviewSchema(array $schema): array
    {
        if (\array_key_exists('review', $schema) && (!\is_array($schema['review']) || $schema['review'] === [])) {
            unset($schema['review']);
        }

        if (!\array_key_exists('aggregateRating', $schema)) {
            return $schema;
        }

        $rating = $schema['aggregateRating'];

        $hasCount = \is_array($rating)
            && (($rating['ratingCount'] ?? null) !== null || ($rating['reviewCount'] ?? null) !== null);

        if (!$hasCount || ($rating['ratingValue'] ?? null) === null) {
            unset($schema['aggregateRating']);
        }

        return $schema;
    }
}
