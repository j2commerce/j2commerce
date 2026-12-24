<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Administrator\Model\Behavior;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use J2Commerce\Component\J2commerce\Administrator\Api\ProductApiException;
use J2Commerce\Component\J2commerce\Administrator\Api\ProductApiHandlerInterface;
use J2Commerce\Component\J2commerce\Administrator\Api\ProductApiOptionsTrait;
use J2Commerce\Component\J2commerce\Administrator\Api\ProductApiSchema;
use J2Commerce\Component\J2commerce\Administrator\Api\ProductPayload;
use J2Commerce\Component\J2commerce\Administrator\Helper\ImageHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\LengthHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ProductHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\TableSaveHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\WeightHelper;
use J2Commerce\Component\J2commerce\Administrator\Model\ProductOptionsModel;
use J2Commerce\Component\J2commerce\Administrator\Model\VariantsModel;
use J2Commerce\Component\J2commerce\Administrator\Service\ProductService;
use J2Commerce\Component\J2commerce\Administrator\Service\VariantMatrixService;
use J2Commerce\Component\J2commerce\Administrator\Table\ProductTable;
use J2Commerce\Component\J2commerce\Administrator\Table\VariantTable;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Event\AbstractEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\Registry\Registry;

/**
 * Variable Product Behavior Class
 *
 * Handles lifecycle events for variable products including variant management,
 * price indexing, and option-based variant selection.
 *
 * Variable products use option combinations (e.g. size + color) that generate
 * a grid of variants. Each variant's identity is stored as a CSV of
 * product_optionvalue_ids in variant_name.
 *
 * @since 6.0.0
 */
class Variable implements ProductApiHandlerInterface
{
    use ProductApiOptionsTrait;

    /** The type token this behavior acts on; a subclass for a plugin-added type overrides it. */
    protected const PRODUCT_TYPE = 'variable';

    private array $_rawData = [];

    protected MVCFactoryInterface $mvcFactory;

    public function __construct(?MVCFactoryInterface $mvcFactory = null)
    {
        $this->mvcFactory = $mvcFactory
            ?: Factory::getApplication()->bootComponent('com_j2commerce')->getMVCFactory();
    }

    /**
     * After get item event handler - loads variant and option data for admin editing
     */
    public function onAfterGetItem(object &$model, object &$record): void
    {
        if ($record->product_type !== static::PRODUCT_TYPE) {
            return;
        }

        $app = Factory::getApplication();

        /** @var VariantsModel $variantModel */
        $variantModel = $this->mvcFactory->createModel('Variants', 'Administrator', ['ignore_request' => true]);

        // Trigger populateState() FIRST, then override — prevents session state from overwriting our filters
        $variantModel->getState();
        $variantModel->setState('filter.product_type', $record->product_type);

        $record->lengths = $variantModel->getDimensions('lengths', 'j2commerce_length_id', 'length_title');
        $record->weights = $variantModel->getDimensions('weights', 'j2commerce_weight_id', 'weight_title');

        try {
            // Load master variant
            $variantTable = $this->mvcFactory->createTable('Variant', 'Administrator');
            $variantTable->load(['product_id' => $record->j2commerce_product_id, 'is_master' => 1]);
            $record->variant = $variantTable;

            // Load child variants with pagination
            $limit = Factory::getApplication()->getConfig()->get('list_limit', 20);

            // Set variant filters AFTER populateState() has been triggered above
            $variantModel->setState('filter.product_id', $record->j2commerce_product_id);
            $variantModel->setState('filter.is_master', 0);
            $variantModel->setState('list.limit', $limit);
            $variantModel->setState('list.start', 0);

            $record->variants           = $variantModel->getItems();
            $record->variant_pagination = $variantModel->getPagination();
        } catch (\Exception $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $app->enqueueMessage(Text::_('JERROR_AN_ERROR_HAS_OCCURRED'), 'error');
            $record->variants = [];
        }

        // Load product options
        try {
            /** @var ProductOptionsModel $optionsModel */
            $optionsModel            = $this->mvcFactory->createModel('ProductOptions', 'Administrator');
            $record->product_options = $optionsModel->getOptionsByProductId((int) $record->j2commerce_product_id);
        } catch (\Exception $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $app->enqueueMessage(Text::_('JERROR_AN_ERROR_HAS_OCCURRED'), 'error');
            $record->product_options = [];
        }

        $record->params = new Registry($record->params);
    }

    /**
     * Before save event handler - validates and processes form data
     */
    public function onBeforeSave(object &$model, array &$data): void
    {
        if (!isset($data['product_type']) || $data['product_type'] !== static::PRODUCT_TYPE) {
            return;
        }

        $app           = Factory::getApplication();
        $utilityHelper = J2CommerceHelper::utilities();

        if (!isset($data['visibility'])) {
            $data['visibility'] = 1;
        }

        $data['cross_sells'] = isset($data['cross_sells']) ? $utilityHelper->to_csv($data['cross_sells']) : '';
        $data['up_sells']    = isset($data['up_sells']) ? $utilityHelper->to_csv($data['up_sells']) : '';

        if (isset($data['shippingmethods']) && !empty($data['shippingmethods'])) {
            $data['shippingmethods'] = implode(',', $data['shippingmethods']);
        }

        if (isset($data['item_options']) && \is_object($data['item_options'])) {
            $data['item_options'] = (array) $data['item_options'];
        }

        if (isset($data['item_options']) && \count($data['item_options']) > 0) {
            $data['has_options'] = 1;
        }

        // Validate min/max qty per variant
        if (isset($data['variable'])) {
            foreach ($data['variable'] as $variable) {
                if (isset($variable->max_sale_qty) && !empty($variable->max_sale_qty)
                    && isset($variable->min_sale_qty) && !empty($variable->min_sale_qty)
                    && $variable->max_sale_qty < $variable->min_sale_qty) {
                    $variable->min_sale_qty = 0;
                    $app->enqueueMessage(Text::_('COM_J2COMMERCE_MAX_SALE_QTY_NEED_TO_GRATER_THEN_MIN_SALE_QTY'), 'warning');
                }
            }
        }

        // Cast integer fields
        $integerFields = ['taxprofile_id', 'manufacturer_id', 'vendor_id', 'isdefault_variant', 'length_class_id', 'weight_class_id'];
        foreach ($integerFields as $key) {
            $data[$key] = isset($data[$key]) && !empty($data[$key]) ? (int) $data[$key] : 0;
        }

        // Cast float fields
        $floatFields = ['price', 'length', 'width', 'height', 'weight', 'min_sale_qty', 'max_sale_qty', 'notify_qty'];
        foreach ($floatFields as $key) {
            $data[$key] = ProductApiSchema::decimal($data[$key] ?? null);
        }

        // Process quantity data
        if (isset($data['quantity']) && \is_object($data['quantity'])) {
            if (!isset($data['quantity']->product_attributes) || empty($data['quantity']->product_attributes)) {
                $data['quantity']->product_attributes = '';
            }
            $data['quantity']->quantity = isset($data['quantity']->quantity) && !empty($data['quantity']->quantity)
                ? (int) $data['quantity']->quantity : 0;
        }

        // Merge existing params
        if (!empty($data['j2commerce_product_id'])) {
            /** @var ProductTable $product */
            $product = $this->mvcFactory->createTable('Product', 'Administrator');
            $product->load($data['j2commerce_product_id']);

            if (!empty($product->params)) {
                $existingParams = json_decode($product->params, true) ?? [];
                if (!isset($data['params']) || empty($data['params'])) {
                    $data['params'] = $existingParams;
                } else {
                    $data['params'] = array_merge($existingParams, (array) $data['params']);
                }
            }
        }

        if (!empty($data['params'])) {
            $data['params'] = json_encode($data['params']);
        } else {
            $data['params'] = '{}';
        }

        $this->_rawData = $data;
    }

    /**
     * After save event handler - saves variants, options, images, and runs price indexing
     */
    public function onAfterSave(object &$model): void
    {
        if (empty($this->_rawData)) {
            return;
        }

        $table = $model->getTable();

        if ($table->product_type !== static::PRODUCT_TYPE) {
            return;
        }

        // Save master variant — load by product_id + is_master to avoid
        // overwriting a child variant if a stale ID leaks through form data
        /** @var VariantTable $variant */
        $variant = $this->mvcFactory->createTable('Variant', 'Administrator');
        if (!$variant) {
            throw new \RuntimeException('Unable to create Variant table instance.');
        }
        $variant->load(['product_id' => $table->j2commerce_product_id, 'is_master' => 1]);
        $variant->bind($this->_rawData, ['j2commerce_variant_id', 'variable']);
        $variant->is_master  = 1;
        $variant->product_id = $table->j2commerce_product_id;
        // The master variant carries the product's price and stock. Rows written after it
        // are keyed to it, so a refusal ends the save rather than orphaning them.
        if (!TableSaveHelper::save($variant, 'product.save.variable.variant')) {
            return;
        }

        // Save product options
        if (isset($this->_rawData['item_options'])) {
            foreach ($this->_rawData['item_options'] as $item) {
                if (\is_array($item)) {
                    $item = (object) $item;
                }
                $poption = $this->mvcFactory->createTable('Productoption', 'Administrator');
                if (!$poption) {
                    throw new \RuntimeException('Unable to create Productoption table instance.');
                }
                $item->product_id = $table->j2commerce_product_id;
                try {
                    $poption->save($item);
                } catch (\Exception $e) {
                    throw new \Exception($e->getMessage());
                }
            }
        }

        // Save child variants
        if (isset($this->_rawData['variable'])) {
            foreach ($this->_rawData['variable'] as $variantKey => $item) {
                // Skip non-array/object entries (e.g. stray scalars from form parsing)
                if (!\is_array($item) && !\is_object($item)) {
                    continue;
                }

                if (\is_array($item)) {
                    $item = (object) $item;
                }

                // Resolve the variant ID: prefer item's own j2commerce_variant_id, fall back to array key
                $resolvedVariantId = (int) ($item->j2commerce_variant_id ?? 0);

                if ($resolvedVariantId === 0 && (int) $variantKey > 0) {
                    $resolvedVariantId = (int) $variantKey;
                }

                // Skip entries with no resolvable variant ID — these would cause a ghost INSERT
                if ($resolvedVariantId === 0) {
                    continue;
                }

                $item->j2commerce_variant_id = $resolvedVariantId;

                $intFields = ['taxprofile_id', 'manufacturer_id', 'vendor_id', 'isdefault_variant', 'length_class_id', 'weight_class_id'];
                foreach ($intFields as $key) {
                    $item->$key = isset($item->$key) && !empty($item->$key) && $item->$key > 0 ? (int) $item->$key : 0;
                }

                $floatFields = ['price', 'length', 'width', 'height', 'weight', 'min_sale_qty', 'max_sale_qty', 'notify_qty'];
                foreach ($floatFields as $key) {
                    $item->$key = isset($item->$key) && $item->$key > 0 ? ProductApiSchema::decimal($item->$key) : 0;
                }

                $item->use_store_config_max_sale_qty = !empty($item->use_store_config_max_sale_qty) ? 1 : 0;
                $item->use_store_config_min_sale_qty = !empty($item->use_store_config_min_sale_qty) ? 1 : 0;
                $item->use_store_config_notify_qty   = !empty($item->use_store_config_notify_qty) ? 1 : 0;

                // Build variant params: collect image data from top-level properties into params
                // This matches Flexivariable.php lines 369-394.
                // Seeded from the stored row, the way the master variant is (see above): the edit
                // form only round-trips the keys it renders, so writing the submitted set alone
                // silently destroys every plugin-owned key held in a child variant's params.
                $variantParams = [];
                $storedVariant = $this->mvcFactory->createTable('Variant', 'Administrator');

                if ($storedVariant && $storedVariant->load($resolvedVariantId)) {
                    $storedParams  = json_decode((string) $storedVariant->params, true);
                    $variantParams = \is_array($storedParams) ? $storedParams : [];
                }

                if (isset($item->params) && !empty($item->params)) {
                    $submittedParams = \is_string($item->params)
                        ? json_decode($item->params, true)
                        : (array) $item->params;

                    // A scalar here would make array_merge() throw a TypeError, which is an Error
                    // and so passes straight through the catch (\Exception) around the save.
                    if (\is_array($submittedParams)) {
                        $variantParams = array_merge($variantParams, $submittedParams);
                    }
                }

                // Uppy gallery data (JSON string from hidden input)
                if (!empty($item->variant_images)) {
                    $gallery = \is_string($item->variant_images)
                        ? (json_decode($item->variant_images, true) ?? [])
                        : (array) $item->variant_images;
                    $variantParams['variant_images'] = \is_array($gallery) ? array_values($gallery) : [];
                    unset($item->variant_images);
                }

                // is_main_as_thum from XML form field
                if (isset($item->is_main_as_thum)) {
                    $variantParams['is_main_as_thum'] = (int) $item->is_main_as_thum;
                    unset($item->is_main_as_thum);
                }

                $item->params = json_encode($variantParams);

                // Extract quantity data
                $quantityValue = 0;
                $quantityPkId  = 0;

                if (isset($item->quantity) && (\is_object($item->quantity) || \is_array($item->quantity))) {
                    $qObj          = (object) $item->quantity;
                    $quantityValue = (int) ($qObj->quantity ?? 0);
                    $quantityPkId  = (int) ($qObj->j2commerce_productquantity_id ?? 0);
                } else {
                    $quantityValue = (int) ($item->quantity ?? 0);
                    $quantityPkId  = (int) ($item->j2commerce_productquantity_id ?? 0);
                }

                unset($item->j2commerce_productquantity_id);

                $variantChild = $this->mvcFactory->createTable('Variant', 'Administrator');
                if (!$variantChild) {
                    throw new \RuntimeException('Unable to create Variant table instance for child variant.');
                }
                $item->product_id = $table->j2commerce_product_id;

                $quantityData = (object) [
                    'j2commerce_productquantity_id' => $quantityPkId,
                    'variant_id'                    => $resolvedVariantId,
                    'quantity'                      => $quantityValue,
                    'product_attributes'            => '',
                ];

                $quantityTable = $this->mvcFactory->createTable('Productquantity', 'Administrator');
                if (!$quantityTable) {
                    throw new \RuntimeException('Unable to create Productquantity table instance.');
                }
                $quantityTable->load(['variant_id' => $resolvedVariantId]);

                try {
                    if ($variantChild->save($item)) {
                        if (!$quantityTable->save($quantityData)) {
                            $quantityTable->getError();
                        }
                    }
                } catch (\Exception $e) {
                    throw new \Exception($e->getMessage());
                }
            }
        }

        // Save product images
        $images = $this->mvcFactory->createTable('Productimage', 'Administrator');
        if (!$images) {
            throw new \RuntimeException('Unable to create Productimage table instance.');
        }
        $this->_rawData['product_id'] = $table->j2commerce_product_id;
        $images->load(['product_id' => $table->j2commerce_product_id]);
        $images->save($this->_rawData);

        // Run price indexes
        $this->runIndexes($table);

        // Save product filters
        if (isset($this->_rawData['productfilter_ids'])) {
            $filterTable = $this->mvcFactory->createTable('Productfilter', 'Administrator');
            if (!$filterTable) {
                throw new \RuntimeException('Unable to create Productfilter table instance.');
            }
            $filterTable->addFilterToProduct($this->_rawData['productfilter_ids'], $table->j2commerce_product_id);
        }
    }

    /** Min/max price index over the priced children, one aggregate query. */
    public function runIndexes(object $table): void
    {
        $this->variantService()->refreshPriceIndex((int) $table->j2commerce_product_id);
    }

    /**
     * Before delete event handler - removes all associated variants
     */
    public function onBeforeDelete(object &$model): void
    {
        $id = $model->getState('product.id');
        if (!$id) {
            return;
        }

        /** @var ProductTable $product */
        $product = $this->mvcFactory->createTable('Product', 'Administrator');

        if ($product->load($id)) {
            if ($product->product_type !== static::PRODUCT_TYPE) {
                return;
            }

            /** @var VariantsModel $variantModel */
            $variantModel = $this->mvcFactory->createModel('Variants', 'Administrator');
            $variantModel->setState('filter.ignore_request', true);
            $variantModel->setState('filter.product_id', $id);
            $variantModel->setState('list.limit', 0);
            $variantModel->setState('list.start', 0);

            $variants = $variantModel->getItems();
            foreach ($variants as $variant) {
                $variantModel->delete($variant->j2commerce_variant_id);
            }
        }
    }

    /**
     * After get product event handler - loads product data for frontend display
     *
     * Enhances variable products with variant data, option combinations,
     * stock availability, default variant selection, and pricing.
     */
    public function onAfterGetProduct(AbstractEvent $event): void
    {
        $model   = $event->getArgument('subject');
        $product = $event->getArgument('product');

        if (!$product || !isset($product->product_type) || $product->product_type !== static::PRODUCT_TYPE) {
            return;
        }

        $productHelper = new ProductHelper();
        $pluginHelper  = J2CommerceHelper::plugin();

        $productHelper->getAddtocartAction($product);
        $productHelper->getCheckoutLink($product);
        $productHelper->getProductLink($product);

        /** @var VariantsModel $variantModel */
        $variantModel = $this->mvcFactory->createModel('Variants', 'Administrator', ['ignore_request' => true]);
        $variantModel->getState();
        $variantModel->setState('filter.product_type', $product->product_type);

        $product->lengths = $variantModel->getDimensions('lengths', 'j2commerce_length_id', 'length_title');
        $product->weights = $variantModel->getDimensions('weights', 'j2commerce_weight_id', 'weight_title');

        try {
            $variantModel->setState('filter.product_id', $product->j2commerce_product_id);
            $variantModel->setState('filter.is_master', 0);
            $variantModel->setState('list.limit', 0);

            $product->variants = $variantModel->getItems();
        } catch (\Exception $e) {
            if ($model !== null && method_exists($model, 'setError')) {
                Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
                $model->setError(Text::_('JERROR_AN_ERROR_HAS_OCCURRED'));
            }
        }

        if (empty($product->variants)) {
            return;
        }

        // Check stock availability per variant
        foreach ($product->variants as &$variant) {
            $limits = clone $variant;
            ProductHelper::applyQuantityRestriction($limits);

            $quantity = ($limits->quantity_restriction && $limits->min_sale_qty > 0)
                ? $limits->min_sale_qty
                : 1;

            $variant->availability = ProductHelper::checkStockStatus($variant, (int) $quantity) ? 1 : 0;
        }
        unset($variant);

        $allSoldOut = true;
        foreach ($product->variants as $singleVariant) {
            if ($singleVariant->availability == 1) {
                $allSoldOut = false;
                break;
            }
        }

        $product->all_sold_out = $allSoldOut;
        $product->options      = [];

        // Load product options for option-combination matching
        if ($product->has_options && $product->variants) {
            try {
                /** @var ProductOptionsModel $optionsModel */
                $optionsModel             = $this->mvcFactory->createModel('ProductOptions', 'Administrator', ['ignore_request' => true]);
                $product->product_options = $optionsModel->getOptionsByProductId((int) $product->j2commerce_product_id);
                $product->options         = $productHelper->getProductOptions($product);

                // Filter out variants with no option mapping (ghost variants)
                $product->variants = array_values(array_filter(
                    $product->variants,
                    static fn ($v) => isset($v->variant_name_ids) && $v->variant_name_ids !== ''
                ));

                if (empty($product->variants)) {
                    return;
                }
            } catch (\Exception $e) {
                return;
            }
        }

        $product->params = new Registry($product->params);

        // Load master variant params (child variants may have empty params,
        // so we fall back to the master for images)
        $masterVariantTable = $this->mvcFactory->createTable('Variant', 'Administrator');
        $masterVariantTable->load(['product_id' => $product->j2commerce_product_id, 'is_master' => 1]);
        $masterParamData = new Registry($masterVariantTable->params ?? '{}');

        // Get all variant IDs for query
        $variantIds = [];
        foreach ($product->variants as $oneVariant) {
            $productHelper->getQuantityRestriction($oneVariant);
            $variantIds[] = $oneVariant->j2commerce_variant_id;
        }

        // Select default variant
        $product->variant = ProductHelper::getDefaultVariant($product->variants) ?? reset($product->variants);

        // Honour a ?sku= deep link on the storefront: make the requested SKU's
        // variant the active one so price, image, stock and the pre-selected
        // options all render for it. An unknown SKU keeps the default variant.
        $app = Factory::getApplication();

        if ($app->isClient('site')) {
            $requestedSku = trim((string) $app->getInput()->getString('sku', ''));

            if ($requestedSku !== '') {
                foreach ($product->variants as $candidateVariant) {
                    if (isset($candidateVariant->sku) && (string) $candidateVariant->sku === $requestedSku) {
                        $product->variant = $candidateVariant;
                        break;
                    }
                }
            }
        }

        // Promote to product top-level so displayQuantity() can read them
        if (!empty($product->variant->quantity_restriction)) {
            $product->min_sale_qty = (float) ($product->variant->min_sale_qty ?? 0);
            $product->max_sale_qty = (float) ($product->variant->max_sale_qty ?? 0);
        }

        if ($product->variant->quantity_restriction && $product->variant->min_sale_qty > 0) {
            $product->quantity = $product->variant->min_sale_qty;
        } else {
            $product->quantity = 1;
        }

        // Process pricing for default variant
        $product->pricing = $productHelper->getPrice($product->variant, (int) $product->quantity);

        $paramData     = new Registry($product->variant->params);
        $mainImage     = $paramData->get('variant_main_image', '');
        $isMainAsThumb = (int) $paramData->get('is_main_as_thum', 0);

        // Check child variant's images first, then fall back to master variant's images (as onUpdateProduct does)
        $variantImages = $paramData->get('variant_images', []);
        if (empty($variantImages)) {
            $variantImages = $masterParamData->get('variant_images', []);
            if (empty($mainImage)) {
                $mainImage = $masterParamData->get('variant_main_image', '');
            }
            if (empty($isMainAsThumb)) {
                $isMainAsThumb = (int) $masterParamData->get('is_main_as_thum', 0);
            }
        }

        $gallery = (array) (\is_string($variantImages)
            ? json_decode($variantImages, true)
            : json_decode(json_encode($variantImages), true));

        // The product view renders the active variant's gallery on first load (view_images.php)
        $product->variant_gallery_images = [];
        foreach ($gallery as $img) {
            if (\is_array($img) && \is_string($img['path'] ?? null) && $img['path'] !== '') {
                $product->variant_gallery_images[] = [
                    'path' => $img['path'],
                    'alt'  => \is_scalar($img['alt_text'] ?? null) ? (string) $img['alt_text'] : '',
                ];
            }
        }

        // Fall back to the first gallery image when variant_main_image is not set
        if (empty($mainImage) && $product->variant_gallery_images) {
            $mainImage = $product->variant_gallery_images[0]['path'];
        }

        $product->main_image = !empty($mainImage) ? $mainImage : ($product->main_image ?? '');
        if ($isMainAsThumb) {
            $product->thumb_image = !empty($mainImage) ? $mainImage : ($product->thumb_image ?? '');
        }

        // Build variant JSON for frontend option-combination selection
        if ($product->has_options && $product->variants && !empty($variantIds)) {
            try {
                $db    = Factory::getContainer()->get('DatabaseDriver');
                $query = $db->getQuery(true)
                    ->select([
                        $db->quoteName('variant_id'),
                        $db->quoteName('product_optionvalue_ids'),
                    ])
                    ->from($db->quoteName('#__j2commerce_product_variant_optionvalues'))
                    ->whereIn($db->quoteName('variant_id'), $variantIds);

                $db->setQuery($query);
                $csvs = $db->loadAssocList('variant_id');

                $variantCsvs = [];
                foreach ($csvs as $variantId => $csv) {
                    $variantCsvs[$variantId] = $csv['product_optionvalue_ids'];
                }

                $product->variant_json = json_encode($variantCsvs);

                // Pre-select default option values and build default_option_selections map
                $defaultOptionValueIds = $variantCsvs[$product->variant->j2commerce_variant_id] ?? '';
                $valueArray            = $defaultOptionValueIds !== '' ? explode(',', $defaultOptionValueIds) : [];

                $product->default_option_selections = [];

                foreach ($product->options as &$option) {
                    if (\in_array($option['type'], ['select', 'radio', 'color'], true)) {
                        foreach ($option['optionvalue'] as &$optionvalue) {
                            if (\in_array($optionvalue['product_optionvalue_id'], $valueArray)) {
                                $optionvalue['product_optionvalue_default']                            = 1;
                                $product->default_option_selections[(int) $option['productoption_id']] = $optionvalue['product_optionvalue_id'];
                            }
                        }
                        unset($optionvalue);
                    }
                }
                unset($option);
            } catch (\Exception $e) {
                // Silent fail
            }
        }
    }

    /**
     * Update product event handler - handles AJAX option changes for frontend
     */
    public function onUpdateProduct(object &$model, object &$product): array|false
    {
        if ($product->product_type !== static::PRODUCT_TYPE) {
            return [];
        }

        $app           = Factory::getApplication();
        $input         = $app->getInput();
        $config        = ComponentHelper::getParams('com_j2commerce');
        $productHelper = new ProductHelper();
        $imageHelper   = J2CommerceHelper::image();
        $pluginHelper  = J2CommerceHelper::plugin();

        $options = $input->get('product_option', [], 'ARRAY');
        $options = \is_array($options) ? ProductHelper::normalizeOptionSelection($options) : [];

        if (empty($options)) {
            return [];
        }

        // Find the matching variant by option selection
        $variant = ProductHelper::getVariantByOptions($options, $product->j2commerce_product_id);

        if ($variant === null) {
            return ['error' => Text::_('COM_J2COMMERCE_VARIANT_NOT_FOUND')];
        }

        $productHelper->getQuantityRestriction($variant);

        $actualQuantity = $quantity = $input->getFloat('product_qty', 1);

        if ($variant->quantity_restriction && $variant->min_sale_qty > 0) {
            $quantity = ($variant->min_sale_qty > $quantity) ? $variant->min_sale_qty : $quantity;
            $quantity = ($variant->max_sale_qty > 0 && $quantity > $variant->max_sale_qty) ? $variant->max_sale_qty : $quantity;
            if ($quantity == 0 || !$quantity) {
                $quantity = $actualQuantity;
            }
        }

        $variant->availability = ProductHelper::checkStockStatus($variant, (int) $quantity) ? 1 : 0;
        $variant->pricing      = $productHelper->getPrice($variant, (int) $quantity);

        $pluginHelper->event('BeforeUpdateProductReturn', [&$config, $product]);

        $return               = [];
        $return['variant_id'] = $variant->j2commerce_variant_id;

        $paramData     = new Registry($variant->params);
        $isMainAsThumb = (int) $paramData->get('is_main_as_thum', 0);
        $mainImage     = $paramData->get('variant_main_image', '');

        // Variant gallery for Swiper image swap
        // Child variants may have empty params — fall back to master variant's images
        $variantImages = $paramData->get('variant_images', []);
        if (empty($variantImages)) {
            $masterVariant = $this->mvcFactory->createTable('Variant', 'Administrator');
            $masterVariant->load(['product_id' => $product->j2commerce_product_id, 'is_master' => 1]);
            $masterParams  = new Registry($masterVariant->params ?? '{}');
            $variantImages = $masterParams->get('variant_images', []);
            if (empty($mainImage)) {
                $mainImage = $masterParams->get('variant_main_image', '');
            }
            if (empty($isMainAsThumb)) {
                $isMainAsThumb = (int) $masterParams->get('is_main_as_thum', 0);
            }
        }
        if (!empty($variantImages)) {
            if (\is_string($variantImages)) {
                $variantImages = json_decode($variantImages, true) ?? [];
            }
            if (\is_object($variantImages)) {
                $variantImages = (array) json_decode(json_encode($variantImages), true);
            }

            $gallery = [];
            foreach ((array) $variantImages as $img) {
                $img  = (array) $img;
                $path = $img['path'] ?? '';
                if (empty($path)) {
                    continue;
                }
                $gallery[] = [
                    'src'       => ImageHelper::getImageUrl($path),
                    'thumb_src' => ImageHelper::getProductImage($path, 100, 'raw'),
                    'alt'       => htmlspecialchars($img['alt_text'] ?? '', ENT_QUOTES, 'UTF-8'),
                ];
            }
            if (!empty($gallery)) {
                $return['variant_gallery'] = $gallery;
            }

            // Fall back to first variant_images entry when variant_main_image is not set
            if (empty($mainImage)) {
                $firstImage = reset($variantImages);
                if (\is_array($firstImage) && !empty($firstImage['path'])) {
                    $mainImage = $firstImage['path'];
                }
            }
        }

        $thumbImage = ($isMainAsThumb && !empty($mainImage)) ? $mainImage : '';

        $return['thumb_image']      = !empty($thumbImage) ? $imageHelper->getImageUrl($thumbImage) : $imageHelper->getImageUrl($product->thumb_image);
        $return['main_image']       = !empty($mainImage) ? $imageHelper->getImageUrl($mainImage) : $imageHelper->getImageUrl($product->main_image);
        $return['is_main_as_thum']  = $isMainAsThumb;

        $return['sku']              = $variant->sku;
        $return['upc']              = $variant->upc ?? '';
        $return['quantity']         = (float) $quantity;
        $return['min_sale_qty']     = $variant->quantity_restriction ? (float) ($variant->min_sale_qty ?? 0) : 0;
        $return['max_sale_qty']     = $variant->quantity_restriction ? (float) ($variant->max_sale_qty ?? 0) : 0;
        $return['price']            = $variant->price;
        $return['availability']     = $variant->availability;
        $return['manage_stock']     = $variant->manage_stock;
        $return['allow_backorder']  = $variant->allow_backorder;

        if ($productHelper->managingStock($variant)) {
            if ($variant->availability) {
                $return['stock_status'] = $productHelper->displayStock($variant, $config);
            } else {
                $return['stock_status'] = Text::_('COM_J2COMMERCE_STOCK_OUT_OF_STOCK');
            }
        } else {
            $return['stock_status'] = '';
        }

        $return['pricing']               = [];
        $return['pricing']['base_price'] = $productHelper->displayPrice((float) $variant->pricing->base_price, $product, $config);
        $return['pricing']['price']      = $productHelper->displayPrice((float) $variant->pricing->price, $product, $config);
        $return['pricing']['original']   = [
            'base_price' => number_format((float) $variant->pricing->base_price, 5, '.', ''),
            'price'      => number_format((float) $variant->pricing->price, 5, '.', ''),
        ];

        $return['pricing']['class']         = ($variant->pricing->base_price != $variant->pricing->price) ? 'show' : 'hide';
        $return['pricing']['discount_text'] = '';

        if (isset($variant->pricing->is_discount_pricing_available) && $variant->pricing->base_price > 0) {
            $discount = (1 - ($variant->pricing->price / $variant->pricing->base_price)) * 100;
            if ($discount > 0) {
                $return['pricing']['discount_text'] = Text::sprintf('COM_J2COMMERCE_PRODUCT_OFFER', round($discount) . '%');
            }
        }

        $return['afterDisplayPrice'] = '';

        $lengthTitle = $variant->length_title ?? '';
        $weightTitle = $variant->weight_title ?? '';

        $return['dimensions']      = LengthHelper::formatDimensions($variant->length, $variant->width, $variant->height, $lengthTitle);
        $return['weight']          = WeightHelper::formatValue($variant->weight, $weightTitle);
        $return['length']          = LengthHelper::formatValue($variant->length, $lengthTitle);
        $return['width']           = LengthHelper::formatValue($variant->width, $lengthTitle);
        $return['height']          = LengthHelper::formatValue($variant->height, $lengthTitle);
        $return['weight_raw']      = (float) $variant->weight;
        $return['length_raw']      = (float) $variant->length;
        $return['width_raw']       = (float) $variant->width;
        $return['height_raw']      = (float) $variant->height;
        $return['dimensions_unit'] = $lengthTitle;
        $return['length_title']    = $lengthTitle . ((float) $variant->length > 1 ? ($lengthTitle === 'Inch' ? 'es' : 's') : '');
        $return['width_title']     = $lengthTitle . ((float) $variant->width > 1 ? ($lengthTitle === 'Inch' ? 'es' : 's') : '');
        $return['height_title']    = $lengthTitle . ((float) $variant->height > 1 ? ($lengthTitle === 'Inch' ? 'es' : 's') : '');
        $return['weight_unit']     = $variant->weight_unit ?? '';
        $return['weight_title']    = $weightTitle . ((float) $variant->weight > 1 ? 's' : '');

        $pluginHelper->event('AfterUpdateProductReturn', [&$return, $product, $config]);

        return $return;
    }

    public function apiSchema(): ProductApiSchema
    {
        return new ProductApiSchema(static::PRODUCT_TYPE, [
            'options' => ProductApiSchema::key('list|object', true, 'both', 'Create: [{option_id, values: [optionvalue ids]}]. '
                . 'Patch: {attach: [...], detach: [productoption ids], values: {upsert: [{productoption_id, optionvalue_id}], delete: [product_optionvalue ids]}}; '
                . 'a deleted value takes the variants built on it, unless one is on an order.'),
            'variants' => ProductApiSchema::key('list|object', true, 'both', 'Create: [{options: [one optionvalue id per option], sku?, upc?, price, quantity?, '
                . 'isdefault_variant?, params?, advanced_prices?}]. Patch: {upsert: [{id, ...} | {options: [...], price, ...}], delete: [variant ids]}. '
                . 'quantity sent turns stock management on for the child; shipping follows the master; the master quantity is refused. '
                . 'advanced_prices: [{price, customer_group_id?, quantity_from?, quantity_to?, date_from?, date_to?}] replaces the child\'s advanced prices '
                . '([] removes them, leaving it out keeps them); a key left out or null applies to every group, quantity or date. Dates are UTC '
                . 'YYYY-MM-DD or YYYY-MM-DD HH:MM:SS, a date-only date_to covering the whole day; at most 50 rows per entry and 500 per request.'),
        ]);
    }

    /** Extra keys a `variants` entry accepts; a subclass for a plugin type validates them in its own api*() methods. */
    protected function apiVariantKeys(): array
    {
        return [];
    }

    public function apiValidateCreate(ProductPayload $payload): void
    {
        $this->apiRefuseMasterQuantity($payload);
        $this->apiCreateDocument($payload);
    }

    /** @return array{options: list<array>, variants: list<array>}  The normalised create document. */
    protected function apiCreateDocument(ProductPayload $payload): array
    {
        return $this->apiMemo($payload, 'create', function () use ($payload): array {
            $options  = $this->optionService()->validateOptionsDocument($payload->get('options'), '/options', false);
            $variants = $this->variantService()->validateMatrixDocument($options, $payload->get('variants'), '/variants', $this->apiVariantKeys());
            $this->variantService()->assertEntrySkus($variants, '/variants');

            return ['options' => $options, 'variants' => $variants];
        });
    }

    public function apiCreate(ProductPayload $payload): int
    {
        $document           = $this->apiCreateDocument($payload);
        $row                = $payload->productRow();
        $row['has_options'] = 1;
        $id                 = (int) (new ProductService($this->mvcFactory))->saveProduct($row);

        if ($id < 1) {
            return 0;
        }

        $maps = $this->optionService()->writeOptions($id, $document['options'], 1);
        $this->variantService()->generate($id, $this->apiMatrixEntries($document['variants'], $maps['values']));

        return $id;
    }

    /**
     * The generator's entries for validated matrix variants; a subclass folds its own keys into `params` here.
     *
     * @param array<int, int> $valueMap  optionvalue_id => product_optionvalue_id
     */
    protected function apiMatrixEntries(array $variants, array $valueMap): array
    {
        $entries = [];

        foreach ($variants as $variant) {
            $entries[] = [
                'product_optionvalue_ids' => array_map(static fn (int $id): int => $valueMap[$id], $variant['options']),
                'sku'                     => $variant['sku'],
                'upc'                     => $variant['upc'],
                'price'                   => $variant['price'],
                'quantity'                => $variant['quantity'] ?? null,
                'isdefault_variant'       => $variant['isdefault_variant'],
                'params'                  => $variant['params'],
                'advanced_prices'         => $variant['advanced_prices'] ?? null,
                'pointer'                 => $variant['pointer'] ?? null,
            ];
        }

        return $entries;
    }

    public function apiValidatePatch(int $productId, ProductPayload $payload): void
    {
        $this->apiRefuseMasterQuantity($payload);
        $this->apiPatchDocument($productId, $payload);
    }

    /** @return array{options: ?array, variants: ?array} */
    protected function apiPatchDocument(int $productId, ProductPayload $payload): array
    {
        return $this->apiMemo($payload, 'patch', fn (): array => [
            'options'  => $payload->has('options') ? $this->optionService()->validateOptionsPatch($productId, $payload->get('options'), '/options', false) : null,
            'variants' => $payload->has('variants') ? $this->variantService()->validateVariantsPatch($productId, $payload->get('variants'), '/variants', 'matrix', $this->apiVariantKeys()) : null,
        ]);
    }

    public function apiPatch(int $productId, ProductPayload $payload): void
    {
        $document = $this->apiPatchDocument($productId, $payload);
        $variants = $this->variantService();

        if ($document['options'] !== null) {
            $this->optionService()->applyOptionsPatch($productId, $document['options'], 1, $variants);
            $this->optionService()->syncHasOptions($productId);
        }

        $variable = $document['variants'] !== null ? $this->apiApplyVariants($productId, $document['variants'], $variants) : [];

        $this->apiSaveProduct($payload, $variable);

        if ($document['variants'] !== null) {
            $variants->applyAdvancedPrices($document['variants']['update']);
            $variants->assertPricesStored(array_column(array_filter($document['variants']['update'], static fn (array $e): bool => isset($e['price'])), 'price', 'id'));
            $variants->ensureDefault($productId);
        }
    }

    /**
     * The deletes, the adds and the update snapshots of a validated `variants` document. Every default
     * is applied before the snapshots are read, so a snapshot cannot re-flag the old default.
     *
     * @return array<int, array>  variant id => childFormEntry(), for the behavior's `variable[]` loop.
     */
    protected function apiApplyVariants(int $productId, array $document, VariantMatrixService $variants): array
    {
        // The index is refreshed by the generate() or save that follows an add or an update.
        $variants->deleteVariants($productId, $document['delete'], refreshIndex: $document['add'] === [] && $document['update'] === []);

        if ($document['add'] !== []) {
            $valueMap = [];

            foreach ($this->optionService()->productOptions($productId) as $option) {
                foreach ($option->values as $value) {
                    $valueMap[(int) $value->optionvalue_id] = (int) $value->j2commerce_product_optionvalue_id;
                }
            }

            // The renames are applied after the adds: a generated SKU keeps clear of them.
            $reserved = array_filter(array_column($document['update'], 'sku'), static fn (string $sku): bool => $sku !== '');
            $variants->generate($productId, $this->apiMatrixEntries($document['add'], $valueMap), array_values($reserved));
        }

        foreach ($document['update'] as $entry) {
            if (($entry['isdefault_variant'] ?? 0) === 1) {
                $variants->setDefault($productId, $entry['id']);
            }
        }

        $stored   = $variants->childVariants($productId, array_column($document['update'], 'id'));
        $variable = [];

        foreach ($document['update'] as $entry) {
            if (!isset($stored[$entry['id']])) {
                throw ProductApiException::single(409, '/variants/upsert', \sprintf('variant %d is removed by the options change in this request.', $entry['id']));
            }

            $variable[$entry['id']] = $variants->childFormEntry($stored[$entry['id']], $this->apiChildChanges($entry));
        }

        return $variable;
    }

    /** The product save, when a master field, a behavior column or a child snapshot has to go through it. */
    protected function apiSaveProduct(ProductPayload $payload, array $variable): void
    {
        if (!$payload->needsProductSave() && $variable === []) {
            return;
        }

        $row = $payload->productRow();

        if ($variable !== []) {
            // The behavior's own `variable[]` loop writes the children, as the admin form save does.
            $row['variable'] = $variable;
        }

        (new ProductService($this->mvcFactory))->saveProduct($row);
    }

    /** The child changes a validated upsert entry carries; a subclass folds its own keys into `params` here. */
    protected function apiChildChanges(array $entry): array
    {
        return array_diff_key($entry, ['id' => 1]);
    }

    /** Stock lives on the children; a master `quantity` would be accepted by the shared schema and dropped. */
    protected function apiRefuseMasterQuantity(ProductPayload $payload): void
    {
        if ($payload->quantity !== null) {
            throw ProductApiException::single(400, '/quantity', \sprintf('a %s product keeps its stock per variant; send quantity on the variants entries.', static::PRODUCT_TYPE));
        }
    }
}
