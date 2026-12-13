<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Administrator\Service;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use J2Commerce\Component\J2commerce\Administrator\Api\ProductApiHandlerInterface;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ProductHelper;
use J2Commerce\Component\J2commerce\Administrator\Model\Behavior\Configurable;
use J2Commerce\Component\J2commerce\Administrator\Model\Behavior\Downloadable;
use J2Commerce\Component\J2commerce\Administrator\Model\Behavior\Flexivariable;
use J2Commerce\Component\J2commerce\Administrator\Model\Behavior\Simple;
use J2Commerce\Component\J2commerce\Administrator\Model\Behavior\Variable;
use J2Commerce\Component\J2commerce\Administrator\Model\ProductsModel;
use J2Commerce\Component\J2commerce\Administrator\Table\ProductTable;
use Joomla\CMS\Event\Finder as FinderEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Product Service Class
 *
 * Centralizes product save/delete operations using the behavior system.
 * This ensures all product types trigger appropriate lifecycle events
 * (onBeforeSave, onAfterSave, onBeforeDelete) regardless of whether
 * the save originates from the admin component or the content plugin.
 *
 * Usage:
 *   $service = new ProductService();
 *   $service->saveProduct($productData);
 *   $service->deleteProduct($productId);
 *
 * @since 6.0.0
 */
class ProductService
{
    private const CORE_TYPES = ['simple', 'configurable', 'downloadable', 'flexivariable', 'variable'];

    private const API_METHODS = ['apiSchema', 'apiValidateCreate', 'apiCreate', 'apiValidatePatch', 'apiPatch', 'apiRead'];

    /**
     * MVC Factory for creating models and tables
     *
     * @var MVCFactoryInterface
     * @since 6.0.0
     */
    private MVCFactoryInterface $mvcFactory;

    /**
     * Cached behavior instances by product type
     *
     * @var array<string, object>
     * @since 6.0.0
     */
    private array $behaviors = [];

    /** @var list<string>|null */
    private ?array $creatableTypes = null;

    private static int $searchDeferDepth = 0;

    /** @var array<string, FinderEvent\AfterSaveEvent|FinderEvent\AfterDeleteEvent> */
    private static array $searchDeferred = [];

    /**
     * Constructor
     *
     * @param   MVCFactoryInterface|null  $mvcFactory  MVC Factory (optional)
     *
     * @since   6.0.0
     */
    public function __construct(?MVCFactoryInterface $mvcFactory = null)
    {
        $this->mvcFactory = $mvcFactory
            ?: Factory::getApplication()->bootComponent('com_j2commerce')->getMVCFactory();
    }

    /**
     * Get the behavior class for a product type
     *
     * Returns the appropriate behavior class based on product type.
     * Behaviors are cached for reuse within the same request.
     *
     * @param   string  $productType  The product type (simple, downloadable, flexivariable, etc.)
     *
     * @return  object  The behavior instance
     *
     * @since   6.0.0
     */
    public function getBehavior(string $productType): object
    {
        if (!isset($this->behaviors[$productType])) {
            $this->behaviors[$productType] = match ($productType) {
                'simple'        => new Simple($this->mvcFactory),
                'configurable'  => new Configurable($this->mvcFactory),
                'downloadable'  => new Downloadable($this->mvcFactory),
                'flexivariable' => new Flexivariable($this->mvcFactory),
                'variable'      => new Variable($this->mvcFactory),
                default         => $this->getPluginBehavior($productType),
            };
        }

        return $this->behaviors[$productType];
    }

    /** The behavior registered for a type, or null; the Simple fallback stays in getBehavior() for saveProduct(). */
    public function findBehavior(string $productType): ?object
    {
        if (\in_array($productType, self::CORE_TYPES, true)) {
            return $this->getBehavior($productType);
        }

        $event = J2CommerceHelper::plugin()->event('GetProductBehavior', [$productType, $this->mvcFactory]);

        foreach ($event->getArgument('result', []) as $result) {
            if (\is_object($result)) {
                return $this->behaviors[$productType] = $result;
            }
        }

        return null;
    }

    // A subclass of a core behavior opts in by declaring apiSchema() itself (or the interface); an inherited apiSchema() alone is not a handler.
    public function apiHandler(string $productType): ?object
    {
        $behavior = $this->findBehavior($productType);

        if ($behavior === null || !self::isApiHandler($behavior) || !self::declaresApiHandler($behavior)) {
            return null;
        }

        return $behavior->apiSchema()->type === $productType ? $behavior : null;
    }

    /**
     * Whether the behavior's own class declares apiSchema() or lists ProductApiHandlerInterface. A
     * plugin subtype that only extends a core behavior (Variable reports static::PRODUCT_TYPE) would
     * otherwise pass the type check with core's handler and no validation of its own.
     */
    private static function declaresApiHandler(object $behavior): bool
    {
        $class = new \ReflectionClass($behavior);

        if ($class->getMethod('apiSchema')->getDeclaringClass()->getName() === $class->getName()) {
            return true;
        }

        $parent = $class->getParentClass();

        return $class->implementsInterface(ProductApiHandlerInterface::class)
            && ($parent === false || !$parent->implementsInterface(ProductApiHandlerInterface::class));
    }

    /** @return list<string>  Types the API can create: the core types plus every registered type with a handler. */
    public function creatableTypes(): array
    {
        if ($this->creatableTypes !== null) {
            return $this->creatableTypes;
        }

        $types = array_unique(array_merge(self::CORE_TYPES, array_map('strval', array_keys(ProductHelper::getProductTypes()))));

        return $this->creatableTypes = array_values(array_filter($types, fn (string $type): bool => $this->apiHandler($type) !== null));
    }

    /**
     * A plugin behavior cannot `implements` an interface its host core may not ship yet (a fatal
     * at class load), so until the floor moves a behavior that carries all six api*() methods
     * counts as a handler.
     * DELETE WHEN: minimum supported J2Commerce core >= the release that ships ProductApiHandlerInterface.
     */
    public static function isApiHandler(object $behavior): bool
    {
        if ($behavior instanceof ProductApiHandlerInterface) {
            return true;
        }

        foreach (self::API_METHODS as $method) {
            if (!method_exists($behavior, $method)) {
                return false;
            }
        }

        return true;
    }

    /** Joomla's Table puts the raw database text in getError(): log it and hand back a generic exception. */
    private function saveFailure(ProductTable $table): \Exception
    {
        Log::add('Product save failed: ' . $table->getError(), Log::ERROR, 'com_j2commerce');

        return new \Exception(Text::_('JERROR_AN_ERROR_HAS_OCCURRED'));
    }

    /**
     * Save a product using the proper behavior pattern
     *
     * This method:
     * 1. Gets the appropriate behavior based on product_type
     * 2. Calls onBeforeSave to validate/transform data
     * 3. Saves the main product record via Table class
     * 4. Calls onAfterSave to save related data (variants, options, images, etc.)
     *
     * @param   object|array  $data  The product data to save
     *
     * @return  int|false  The product ID on success, false on failure
     *
     * @throws  \Exception  On database errors
     *
     * @since   6.0.0
     */
    public function saveProduct(object|array $data): int|false
    {
        // Convert object to array if needed
        if (\is_object($data)) {
            $data = $this->objectToArray($data);
        }

        if (!empty($data['product_source']) && !empty($data['product_source_id'])) {
            $data['j2commerce_product_id'] = $this->sourceScopedProductId($data);
        }

        $productType = $data['product_type'] ?? 'simple';
        $behavior    = $this->getBehavior($productType);

        // Extract param-type fields from flat form data into params
        // These fields are submitted as flat keys (e.g. jform[attribs][j2commerce][product_css_class])
        // but must be stored in the params JSON column, not as direct DB columns
        $paramFields   = ['product_css_class'];
        $currentParams = $data['params'] ?? [];

        if (\is_string($currentParams)) {
            $currentParams = json_decode($currentParams, true) ?? [];
        }
        if (\is_object($currentParams)) {
            $currentParams = (array) $currentParams;
        }
        foreach ($paramFields as $field) {
            if (\array_key_exists($field, $data)) {
                $currentParams[$field] = $data[$field];
                unset($data[$field]);
            }
        }
        $data['params'] = $currentParams;

        // Create a ProductsModel for the behavior
        /** @var ProductsModel $model */
        $model = $this->mvcFactory->createModel('Products', 'Administrator', ['ignore_request' => true]);

        // Product behaviors do not dispatch these events (DefaultBehavior is unused), so dispatch them here.
        J2CommerceHelper::plugin()->event('BeforeSaveProduct', [&$data, $model]);

        // Call onBeforeSave to validate and transform data
        $behavior->onBeforeSave($model, $data);

        // Save the main product record via Table
        /** @var ProductTable $productTable */
        $productTable = $this->mvcFactory->createTable('Product', 'Administrator');

        // Load existing record if updating
        if (!empty($data['j2commerce_product_id'])) {
            $productTable->load($data['j2commerce_product_id']);
        }

        $isNew = empty($productTable->j2commerce_product_id);

        // Bind data to table
        if (!$productTable->bind($data)) {
            throw $this->saveFailure($productTable);
        }

        // Explicitly set nullable integer fields that should be 0 when empty
        // Joomla's bind() may not overwrite existing values with 0 for nullable int columns
        $nullableIntFields = ['manufacturer_id', 'vendor_id', 'taxprofile_id'];
        foreach ($nullableIntFields as $field) {
            if (\array_key_exists($field, $data)) {
                $productTable->$field = (int) $data[$field];
            }
        }

        // Check and store
        if (!$productTable->check()) {
            throw new \Exception($productTable->getError());
        }

        if (!$productTable->store()) {
            throw $this->saveFailure($productTable);
        }

        // Update the product ID in data if new
        $data['j2commerce_product_id'] = $productTable->j2commerce_product_id;
        $data                          = $this->scopeChildKeys($data, (int) $productTable->j2commerce_product_id);

        // Set the raw data in behavior for onAfterSave
        // Different behaviors have different methods for this
        if (method_exists($behavior, 'setRawData')) {
            $behavior->setRawData($data);
        } else {
            // For behaviors without setRawData, use reflection
            $reflectionClass = new \ReflectionClass($behavior);
            $rawDataProperty = $reflectionClass->getProperty('_rawData');
            $rawDataProperty->setAccessible(true);
            $rawDataProperty->setValue($behavior, $data);
        }

        // Create a wrapper that provides the getTable method the behavior expects
        $modelWrapper = new class ($productTable) {
            private ProductTable $table;

            public function __construct(ProductTable $table)
            {
                $this->table = $table;
            }

            public function getTable(): ProductTable
            {
                return $this->table;
            }

            public function getState(string $property, $default = null): mixed
            {
                return $default;
            }

            public function setState(string $property, $value): void
            {
                // No-op for wrapper
            }
        };

        // Call onAfterSave to save related data (variants, options, images, filters)
        $behavior->onAfterSave($modelWrapper);

        J2CommerceHelper::plugin()->event('AfterSaveProduct', [$productTable, $data]);

        self::syncSearchIndex(new FinderEvent\AfterSaveEvent('onFinderAfterSave', ['context' => 'com_j2commerce.product', 'subject' => $productTable, 'isNew' => $isNew]));

        return (int) $productTable->j2commerce_product_id;
    }

    /**
     * Delete a product using the proper behavior pattern
     *
     * This method:
     * 1. Loads the product to get its type
     * 2. Gets the appropriate behavior based on product_type
     * 3. Calls onBeforeDelete to clean up related data
     * 4. Deletes the main product record
     *
     * @param   int  $productId  The product ID to delete
     *
     * @return  bool  True on success, false on failure
     *
     * @since   6.0.0
     */
    public function deleteProduct(int $productId): bool
    {
        if (!$productId) {
            return false;
        }

        // Load the product to get its type
        /** @var ProductTable $productTable */
        $productTable = $this->mvcFactory->createTable('Product', 'Administrator');

        if (!$productTable->load($productId)) {
            return false;
        }

        $productType = $productTable->product_type ?? 'simple';
        $behavior    = $this->getBehavior($productType);

        // Create a ProductsModel and set the product ID in state
        /** @var ProductsModel $model */
        $model = $this->mvcFactory->createModel('Products', 'Administrator', ['ignore_request' => true]);
        $model->setState('product.id', $productId);

        J2CommerceHelper::plugin()->event('BeforeDeleteProduct', [$productId, $model]);

        // Call onBeforeDelete to clean up related data (variants, etc.)
        $behavior->onBeforeDelete($model);

        // Delete the product record
        if (!$productTable->delete($productId)) {
            return false;
        }

        return true;
    }

    /** Smart Search is secondary to the product write: a failure is logged, never thrown into the save. */
    public static function syncSearchIndex(FinderEvent\AfterSaveEvent|FinderEvent\AfterDeleteEvent $event): void
    {
        if (self::deferSearchEvent($event)) {
            return;
        }

        try {
            PluginHelper::importPlugin('finder');
            Factory::getApplication()->getDispatcher()->dispatch($event->getName(), $event);
        } catch (\Throwable $e) {
            Log::add('Smart Search sync failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }
    }

    /** Queues the event while a deferral is open (the latest event per product wins); true when queued. */
    public static function deferSearchEvent(FinderEvent\AfterSaveEvent|FinderEvent\AfterDeleteEvent $event): bool
    {
        if (self::$searchDeferDepth < 1) {
            return false;
        }

        self::$searchDeferred[$event->getName() . ':' . (int) ($event->getItem()->j2commerce_product_id ?? 0)] = $event;

        return true;
    }

    /** Smart Search indexing truncates its token tables, which commits an open transaction, so a transaction defers it. */
    public static function beginSearchDeferral(): void
    {
        self::$searchDeferDepth++;
    }

    /** The outermost end replays the queued events after a commit, or drops them after a rollback. */
    public static function endSearchDeferral(bool $committed): void
    {
        if (--self::$searchDeferDepth > 0) {
            return;
        }

        self::$searchDeferDepth = 0;
        $events                 = self::$searchDeferred;
        self::$searchDeferred   = [];

        if ($committed) {
            array_walk($events, static fn ($event) => self::syncSearchIndex($event));
        }
    }

    /** The product key for a source-bound save: the posted id only when that row belongs to the named source. */
    private function sourceScopedProductId(array $data): ?int
    {
        $postedId = (int) ($data['j2commerce_product_id'] ?? 0);
        $source   = (string) $data['product_source'];
        $sourceId = (int) $data['product_source_id'];

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName('j2commerce_product_id'))
            ->from($db->quoteName('#__j2commerce_products'))
            ->where($db->quoteName('product_source') . ' = :source')
            ->where($db->quoteName('product_source_id') . ' = :sourceId')
            ->order($db->quoteName('j2commerce_product_id') . ' ASC')
            ->bind(':source', $source)
            ->bind(':sourceId', $sourceId, ParameterType::INTEGER);
        $ids = array_map('intval', $db->setQuery($query)->loadColumn() ?: []);

        return \in_array($postedId, $ids, true) ? $postedId : ($ids[0] ?? null);
    }

    /**
     * Child-row keys in save data (master variant, quantities, image row, options, child variants)
     * are kept only when the row belongs to this product; the behaviors bind them as primary keys.
     */
    private function scopeChildKeys(array $data, int $productId): array
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        $query = $db->getQuery(true)
            ->select($db->quoteName(['j2commerce_variant_id', 'is_master']))
            ->from($db->quoteName('#__j2commerce_variants'))
            ->where($db->quoteName('product_id') . ' = :productId')
            ->bind(':productId', $productId, ParameterType::INTEGER);
        $variants = array_map('intval', $db->setQuery($query)->loadAssocList('j2commerce_variant_id', 'is_master') ?: []);
        $masterId = (int) (array_search(1, $variants, true) ?: 0);

        $quantityIds = [];

        if ($variants !== []) {
            $query = $db->getQuery(true)
                ->select($db->quoteName(['variant_id', 'j2commerce_productquantity_id']))
                ->from($db->quoteName('#__j2commerce_productquantities'))
                ->whereIn($db->quoteName('variant_id'), array_keys($variants));
            $quantityIds = array_map('intval', $db->setQuery($query)->loadAssocList('variant_id', 'j2commerce_productquantity_id') ?: []);
        }

        $ownedIds = static function (string $table, string $key) use ($db, $productId): array {
            $query = $db->getQuery(true)
                ->select($db->quoteName($key))
                ->from($db->quoteName($table))
                ->where($db->quoteName('product_id') . ' = :productId')
                ->bind(':productId', $productId, ParameterType::INTEGER);

            return array_map('intval', $db->setQuery($query)->loadColumn() ?: []);
        };

        // An absent key leaves the row the behavior loads for this product in place; null would insert a new one.
        unset($data['variant_id'], $data['is_master'], $data['j2commerce_variant_id']);

        if ($masterId) {
            $data['j2commerce_variant_id'] = $masterId;
        }

        if (empty($data['j2commerce_productimage_id'])
            || !\in_array((int) $data['j2commerce_productimage_id'], $ownedIds('#__j2commerce_productimages', 'j2commerce_productimage_id'), true)) {
            unset($data['j2commerce_productimage_id']);
        }

        if (isset($data['quantity']) && (\is_array($data['quantity']) || \is_object($data['quantity']))) {
            $quantity = $this->objectToArray($data['quantity']);
            unset($quantity['variant_id'], $quantity['j2commerce_productquantity_id']);
            $data['quantity'] = $quantity;
        }

        if (!empty($data['item_options']) && (\is_array($data['item_options']) || \is_object($data['item_options']))) {
            $optionIds            = $ownedIds('#__j2commerce_product_options', 'j2commerce_productoption_id');
            $data['item_options'] = array_filter(
                $this->objectToArray($data['item_options']),
                static fn ($item): bool => \is_array($item) && (empty($item['j2commerce_productoption_id'])
                    || \in_array((int) $item['j2commerce_productoption_id'], $optionIds, true))
            );
        }

        if (isset($data['variable']) && (\is_array($data['variable']) || \is_object($data['variable']))) {
            $children = [];

            foreach ($this->objectToArray($data['variable']) as $key => $item) {
                if (!\is_array($item)) {
                    continue;
                }

                $variantId = (int) ($item['j2commerce_variant_id'] ?? 0) ?: (int) $key;

                // The variant key and any posted id must name the same child of this product.
                if (($variants[$variantId] ?? 1) !== 0 || ((string) $key !== (string) $variantId && (int) $key > 0)) {
                    continue;
                }

                $quantityId = $quantityIds[$variantId] ?? 0;

                if (isset($item['quantity']) && \is_array($item['quantity'])) {
                    $item['quantity']['j2commerce_productquantity_id'] = $quantityId;
                    unset($item['quantity']['variant_id']);
                }

                if (\array_key_exists('j2commerce_productquantity_id', $item)) {
                    $item['j2commerce_productquantity_id'] = $quantityId;
                }

                unset($item['product_id'], $item['is_master']);
                $item['j2commerce_variant_id'] = $variantId;
                $children[$variantId]          = $item;
            }

            $data['variable'] = $children;
        }

        if (!empty($data['deleted_options'])) {
            $deleted                 = array_map('intval', explode(',', (string) $data['deleted_options']));
            $data['deleted_options'] = implode(',', array_intersect($deleted, $ownedIds('#__j2commerce_product_options', 'j2commerce_productoption_id')));
        }

        if (!empty($data['files']) && (\is_array($data['files']) || \is_object($data['files']))) {
            $fileIds       = $ownedIds('#__j2commerce_productfiles', 'j2commerce_productfile_id');
            $data['files'] = $this->objectToArray($data['files']);

            foreach ($data['files'] as $n => $file) {
                if (\is_array($file) && !\in_array((int) ($file['id'] ?? 0), $fileIds, true)) {
                    unset($data['files'][$n]['id']);
                }
            }
        }

        return $data;
    }

    /**
     * Recursively convert an object to array
     *
     * @param   mixed  $data  The data to convert
     *
     * @return  mixed  The converted data
     *
     * @since   6.0.0
     */
    private function objectToArray(mixed $data): mixed
    {
        if (\is_object($data)) {
            $data = (array) $data;
        }

        if (\is_array($data)) {
            foreach ($data as $key => $value) {
                $data[$key] = $this->objectToArray($value);
            }
        }

        return $data;
    }

    /**
     * Get the MVC Factory
     *
     * @return  MVCFactoryInterface  The MVC Factory
     *
     * @since   6.0.0
     */
    public function getMVCFactory(): MVCFactoryInterface
    {
        return $this->mvcFactory;
    }

    private function getPluginBehavior(string $productType): object
    {
        $event   = J2CommerceHelper::plugin()->event('GetProductBehavior', [$productType, $this->mvcFactory]);
        $results = $event->getArgument('result', []);

        foreach ($results as $result) {
            if (\is_object($result)) {
                return $result;
            }
        }

        return new Simple($this->mvcFactory);
    }
}
