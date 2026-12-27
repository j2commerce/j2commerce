<?php

declare(strict_types=1);

/**
 * @package     J2Commerce
 * @subpackage  plg_schemaorg_ecommerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Plugin\Schemaorg\Ecommerce\Extension;

use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ProductHelper;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Event\Plugin\System\Schemaorg\BeforeCompileHeadEvent;
use Joomla\CMS\Event\Plugin\System\Schemaorg\PrepareFormEvent;
use Joomla\CMS\Event\Plugin\System\Schemaorg\PrepareSaveEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Schemaorg\SchemaorgPluginTrait;
use Joomla\CMS\Schemaorg\SchemaorgPrepareDateTrait;
use Joomla\CMS\Schemaorg\SchemaorgPrepareImageTrait;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Event\Priority;
use Joomla\Event\SubscriberInterface;
use Joomla\Plugin\Schemaorg\Ecommerce\Event\FormPrepareEvent;
use Joomla\Plugin\Schemaorg\Ecommerce\Event\OffersSchemaPrepareEvent;
use Joomla\Plugin\Schemaorg\Ecommerce\Event\OrganizationSchemaPrepareEvent;
use Joomla\Plugin\Schemaorg\Ecommerce\Event\ProductSchemaPrepareEvent;
use Joomla\Plugin\Schemaorg\Ecommerce\Event\ReviewsSchemaPrepareEvent;
use Joomla\Plugin\Schemaorg\Ecommerce\Event\VariantSchemaPrepareEvent;
use Joomla\Plugin\Schemaorg\Ecommerce\Helper\J2CommerceSchemaHelper;
use Joomla\Plugin\Schemaorg\Ecommerce\Schema\ShippingServiceSchemaBuilder;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

final class Ecommerce extends CMSPlugin implements SubscriberInterface
{
    use SchemaorgPluginTrait;
    use SchemaorgPrepareDateTrait;
    use SchemaorgPrepareImageTrait;

    public $autoloadLanguage = true;

    protected $pluginName = 'Ecommerce';

    private ?J2CommerceSchemaHelper $helper = null;

    public static function getSubscribedEvents(): array
    {
        return [
            'onSchemaPrepareForm'       => 'onSchemaPrepareForm',
            'onSchemaBeforeCompileHead' => ['onSchemaBeforeCompileHead', Priority::BELOW_NORMAL],
            'onSchemaPrepareSave'       => 'onSchemaPrepareSave',
        ];
    }

    private function getHelper(): J2CommerceSchemaHelper
    {
        return $this->helper ??= J2CommerceSchemaHelper::getInstance();
    }

    public function onSchemaPrepareForm(PrepareFormEvent $event): void
    {
        $form    = $event->getForm();
        $context = $form->getName();

        if (!$this->isSupported($context)) {
            return;
        }

        $this->addSchemaType($event);

        $form->addFieldPath(JPATH_PLUGINS . '/' . $this->_type . '/' . $this->_name . '/src/Field');

        $formPath = JPATH_PLUGINS . '/' . $this->_type . '/' . $this->_name . '/forms/schemaorg.xml';

        if (is_file($formPath)) {
            $form->loadFile($formPath);
        }

        $itemId = $this->getApplication()->getInput()->getInt('id', 0);
        $this->dispatchFormEvent($form, $context, $itemId > 0 ? $itemId : null);
    }

    public function onSchemaBeforeCompileHead(BeforeCompileHeadEvent $event): void
    {
        $debugMode = (bool) $this->params->get('debug_mode', 0);
        $debugInfo = [];

        $schema = $event->getSchema();
        $graph  = $schema->get('@graph');

        if ($graph instanceof Registry) {
            $graph = $graph->toArray();
        } elseif (!\is_array($graph)) {
            $graph = [];
        }

        $context           = $this->getCurrentProductContext();
        $hasEcommerceEntry = false;
        $hasProductEntry   = false;

        foreach ($graph as $entry) {
            $type = $entry['@type'] ?? null;

            if ($type === 'Ecommerce') {
                $hasEcommerceEntry = true;
            } elseif (\in_array($type, ['Product', 'ProductGroup'], true)) {
                $hasProductEntry = true;
            }
        }

        foreach ($graph as &$entry) {
            if (($entry['@type'] ?? null) === 'Ecommerce') {
                $entry             = $this->buildProductSchema($entry);
                $hasEcommerceEntry = true;
            }
        }

        unset($entry);

        if (!$hasEcommerceEntry && !$hasProductEntry && $context['type'] !== null && $context['id'] !== null) {
            $helper = $this->getHelper();

            if ($helper->isJ2CommerceAvailable()) {
                $product = match ($context['type']) {
                    'article' => $helper->getProductByArticleId($context['id']),
                    'product' => $helper->getProductById($context['id']),
                    default   => null,
                };

                if ($product !== null) {
                    // The override may have been entered on the surface this request is NOT
                    // rendering: a product is editable both through its linked article's tab
                    // (com_content.article) and through the native product form
                    // (com_j2commerce.product). The core matcher only finds a row whose
                    // context and itemId both match the render, so a product page found no
                    // row for an override entered on the article and fell through to a bare
                    // schema -- which is how a stored price reached no page at all. Ask for
                    // this render's own context first, then the sibling.
                    $entry = $context['type'] === 'article'
                        ? $helper->getStoredSchemaOverride('com_content.article', (int) $context['id'])
                        : $helper->getStoredSchemaOverride('com_j2commerce.product', (int) $context['id']);

                    if (empty($entry)) {
                        $entry = $context['type'] === 'article'
                            ? $helper->getStoredSchemaOverride(
                                'com_j2commerce.product',
                                (int) $product->j2commerce_product_id
                            )
                            : ((string) ($product->product_source ?? '') === 'com_content'
                                && !empty($product->product_source_id)
                                    ? $helper->getStoredSchemaOverride(
                                        'com_content.article',
                                        (int) $product->product_source_id
                                    )
                                    : []);
                    }

                    $productSchema = $this->buildProductSchema($entry);

                    if (!empty($productSchema['@type'])) {
                        $productSchema['@id'] = Uri::root() . '#/schema/Product/' . $product->j2commerce_product_id;

                        foreach ($graph as $graphEntry) {
                            if (($graphEntry['@type'] ?? null) === 'WebPage' && isset($graphEntry['@id'])) {
                                $productSchema['isPartOf'] = ['@id' => $graphEntry['@id']];
                                break;
                            }
                        }

                        $graph[] = $productSchema;

                        if ($debugMode) {
                            $debugInfo[] = 'Product schema injected for product_id=' . $product->j2commerce_product_id;
                        }
                    }
                }
            }
        }

        $graph = $this->addOrganizationPolicies($graph);

        $schema->set('@graph', $graph);

        if ($debugMode && !empty($debugInfo)) {
            $this->getApplication()->getDocument()->addCustomTag(
                '<!-- Ecommerce Schema Debug: ' . implode(' | ', $debugInfo) . ' -->'
            );
        }
    }

    public function onSchemaPrepareSave(PrepareSaveEvent $event): void
    {
        $subject = $event->getData();

        if (empty($subject->schemaType) || $subject->schemaType !== 'Ecommerce' || !isset($subject->schema)) {
            return;
        }

        // plg_system_schemaorg has already unwrapped the form data to the inner
        // schemaType object before dispatching, so $subject->schema IS the Ecommerce
        // payload - there is no 'Ecommerce' key left to descend into.
        $ecommerceData = (new Registry($subject->schema))->toArray();

        if (empty($ecommerceData)) {
            return;
        }

        $ecommerceData = $this->validateSchemaData($ecommerceData);
        $ecommerceData = $this->cleanSchemaData($ecommerceData);

        $subject->schema = (new Registry($ecommerceData))->toString();

        $event->setArgument('subject', $subject);
    }

    /** Google wants ShippingService / MerchantReturnPolicy under Organization on one policy page, not on every product. */
    private function addOrganizationPolicies(array $graph): array
    {
        $policyItem = (int) $this->params->get('policy_menu_item', 0);
        $active     = $this->getApplication()->getMenu()->getActive();

        if ($policyItem === 0 || $active === null || (int) $active->id !== $policyItem) {
            return $graph;
        }

        foreach ($graph as $index => $entry) {
            if (($entry['@type'] ?? null) !== 'Organization') {
                continue;
            }

            $services = $this->buildShippingServices();

            if ($services !== []) {
                $entry['hasShippingService'] = \count($services) === 1 ? $services[0] : $services;
            }

            $returnPolicy = $this->buildReturnPolicy();

            if ($returnPolicy !== null) {
                $entry['hasMerchantReturnPolicy'] = $returnPolicy;
            }

            $graph[$index] = $this->cleanSchemaData($this->getHelper()->normaliseStrings($this->dispatchOrganizationEvent($entry)));
            break;
        }

        return $graph;
    }

    private function buildShippingServices(): array
    {
        if (!$this->getHelper()->isJ2CommerceAvailable() || !PluginHelper::isEnabled('j2commerce', 'shipping_standard')) {
            return [];
        }

        $builder = new ShippingServiceSchemaBuilder(
            Factory::getContainer()->get(DatabaseInterface::class),
            $this->params,
            ComponentHelper::getParams('com_j2commerce'),
            (string) $this->getApplication()->get('offset', 'UTC'),
        );

        return $builder->build();
    }

    /** Mirrors the offer-level policy plg_system_j2commerce emits, from the same params, so the two cannot drift. */
    private function buildReturnPolicy(): ?array
    {
        $plugin = PluginHelper::getPlugin('system', 'j2commerce');

        if (!$plugin) {
            return null;
        }

        $params  = new Registry($plugin->params);
        $country = strtoupper(trim((string) $params->get('return_country', '')));

        if ((int) $params->get('return_policy_enabled', 0) !== 1 || $country === '') {
            return null;
        }

        return [
            '@type'                => 'MerchantReturnPolicy',
            'applicableCountry'    => $country,
            'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
            'merchantReturnDays'   => (int) $params->get('return_days', 30),
            'returnMethod'         => 'https://schema.org/ReturnByMail',
            'returnFees'           => 'https://schema.org/' . $params->get('return_fees', 'FreeReturn'),
        ];
    }

    /** @return array{type: string|null, id: int|null} */
    private function getCurrentProductContext(): array
    {
        $input  = $this->getApplication()->getInput();
        $option = $input->getCmd('option');
        $view   = $input->getCmd('view');
        $id     = $input->getInt('id', 0);

        if ($option === 'com_content' && $view === 'article' && $id > 0) {
            return ['type' => 'article', 'id' => $id];
        }

        if ($option === 'com_j2commerce') {
            if ($view === 'product' && $id > 0) {
                return ['type' => 'product', 'id' => $id];
            }

            $productId = $input->getInt('product_id', 0);

            if ($productId > 0) {
                return ['type' => 'product', 'id' => $productId];
            }
        }

        return ['type' => null, 'id' => null];
    }

    protected function buildProductSchema(array $entry): array
    {
        $helper  = $this->getHelper();
        $product = null;
        $context = ['type' => null, 'id' => null];

        if ($helper->isJ2CommerceAvailable()) {
            $context = $this->getCurrentProductContext();

            $product = match ($context['type']) {
                'article' => $context['id'] ? $helper->getProductByArticleId($context['id']) : null,
                'product' => $context['id'] ? $helper->getProductById($context['id']) : null,
                default   => null,
            };
        }

        $isVariable   = $product && $helper->isVariableProduct($product);
        $variantCount = \count($product->variants ?? []);

        $schema = $isVariable && $variantCount > 1
            ? $this->buildProductGroupSchema($entry, $product)
            : $this->buildSimpleProductSchema(
                $entry,
                $product,
                $this->canPublishPrice() || ($product === null && !$this->isStorePage($context))
            );

        return $this->cleanSchemaData($helper->normaliseStrings($schema));
    }

    /**
     * Whether the page belongs to a store product, including one that is not shown right now.
     *
     * @param   array{type: string|null, id: int|null}  $context
     */
    private function isStorePage(array $context): bool
    {
        if ($context['type'] !== 'article') {
            return $context['type'] === 'product';
        }

        try {
            $db        = Factory::getContainer()->get(DatabaseInterface::class);
            $source    = 'com_content';
            $articleId = (int) $context['id'];

            $query = $db->getQuery(true)
                ->select($db->quoteName('j2commerce_product_id'))
                ->from($db->quoteName('#__j2commerce_products'))
                ->where($db->quoteName('product_source') . ' = :source')
                ->where($db->quoteName('product_source_id') . ' = :articleId')
                ->bind(':source', $source)
                ->bind(':articleId', $articleId, ParameterType::INTEGER)
                ->setLimit(1);

            return (int) $db->setQuery($query)->loadResult() > 0;
        } catch (\Throwable) {
            return true;
        }
    }

    private function buildSimpleProductSchema(array $entry, ?object $product, bool $withOffer): array
    {
        $helper = $this->getHelper();

        $schema = [
            '@type' => 'Product',
            'name'  => !empty($entry['name']) ? $entry['name'] : ($product ? $helper->getProductName($product) : ''),
        ];

        if (!empty($entry['description'])) {
            $schema['description'] = strip_tags($entry['description']);
        } elseif ($product) {
            $description = $helper->getProductDescription($product, 5000);

            if (!empty($description)) {
                $schema['description'] = $description;
            }
        }

        $images = $this->buildImagesArray($entry, $product);

        if (!empty($images)) {
            $schema['image'] = \count($images) === 1 ? $images[0] : $images;
        }

        $schema['sku'] = !empty($entry['sku'])
            ? $entry['sku']
            : ($product?->variant?->sku ?? '');

        if (!empty($entry['gtin'])) {
            $schema['gtin'] = $entry['gtin'];
        } elseif (!empty($product?->variant?->upc)) {
            $schema['gtin'] = $product->variant->upc;
        }

        if (!empty($entry['mpn'])) {
            $schema['mpn'] = $entry['mpn'];
        }

        $schema['brand'] = $this->buildBrandSchema($entry, $product);

        // A hand-entered entry on a page with no store product is not a store price.
        if ($withOffer) {
            $schema['offers'] = $this->buildOffersSchema($entry, $product);
        }

        if ($product) {
            $schema['url'] = $helper->getProductUrl($product);
        }

        $schema = $this->cleanSchemaData($schema);

        $context   = $this->getCurrentProductContext();
        $articleId = $context['type'] === 'article' ? $context['id'] : null;

        $schema = $this->dispatchProductEvent($schema, $product, $articleId);

        if ($product) {
            $schema = $this->dispatchReviewsEvent($schema, (int) $product->j2commerce_product_id, $articleId);
        }

        return $schema;
    }

    private function buildProductGroupSchema(array $entry, object $product): array
    {
        $helper = $this->getHelper();

        $schema = [
            '@type'          => 'ProductGroup',
            'productGroupID' => 'pg-' . $product->j2commerce_product_id,
            'name'           => !empty($entry['name']) ? $entry['name'] : $helper->getProductName($product),
        ];

        if (!empty($entry['description'])) {
            $schema['description'] = strip_tags($entry['description']);
        } else {
            $description = $helper->getProductDescription($product, 5000);

            if (!empty($description)) {
                $schema['description'] = $description;
            }
        }

        $images = $this->buildImagesArray($entry, $product);

        if (!empty($images)) {
            $schema['image'] = \count($images) === 1 ? $images[0] : $images;
        }

        $schema['brand'] = $this->buildBrandSchema($entry, $product);
        $schema['url']   = $helper->getProductUrl($product);

        $variesBy = $this->buildVariesByArray($product);

        if (!empty($variesBy)) {
            $schema['variesBy'] = $variesBy;
        }

        $variants = $this->buildVariantSchemas($product, $entry);

        if (!empty($variants)) {
            $schema['hasVariant'] = $variants;
        }

        $schema  = $this->cleanSchemaData($schema);
        $context = $this->getCurrentProductContext();

        return $this->dispatchReviewsEvent(
            $schema,
            (int) $product->j2commerce_product_id,
            $context['type'] === 'article' ? $context['id'] : null,
        );
    }

    private function buildImagesArray(array $entry, ?object $product): array
    {
        $images = [];
        $helper = $this->getHelper();

        // prepareImage() strips the #joomlaImage:// fragment but leaves a relative
        // path; JSON-LD image URLs must be absolute, which is getImageUrl()'s job.
        $absolute = function ($value) use ($helper): string {
            $clean = (string) $this->prepareImage($value);

            return $clean !== '' ? $helper->getImageUrl($clean) : '';
        };

        if (!empty($entry['image'])) {
            $images[] = $absolute($entry['image']);
        }

        if (!empty($entry['additionalImages']) && \is_array($entry['additionalImages'])) {
            foreach ($entry['additionalImages'] as $img) {
                if (!empty($img['image'])) {
                    $images[] = $absolute($img['image']);
                }
            }
        }

        if (empty($images) && $product) {
            $images = array_merge($images, $this->getHelper()->getAllProductImages($product));
        }

        return array_values(array_unique(array_filter($images)));
    }

    private function buildBrandSchema(array $entry, ?object $product): ?array
    {
        if (!empty($entry['brand']['name'])) {
            return ['@type' => 'Brand', 'name' => $entry['brand']['name']];
        }

        if (!empty($product?->manufacturer?->company)) {
            return ['@type' => 'Brand', 'name' => $product->manufacturer->company];
        }

        $defaultBrand = $this->params->get('default_brand', '');

        if (!empty($defaultBrand)) {
            return ['@type' => 'Brand', 'name' => $defaultBrand];
        }

        return null;
    }

    /** The Offer follows the same store setting as the price on the rendered page. */
    private function canPublishPrice(): bool
    {
        return !$this->getHelper()->isJ2CommerceAvailable()
            || ProductHelper::canShowPrice(J2CommerceHelper::config()->getParams());
    }

    private function buildOffersSchema(array $entry, ?object $product): array
    {
        $helper = $this->getHelper();

        $offer = ['@type' => 'Offer'];

        $offerPrice = $this->overridePrice($entry['offers']['price'] ?? null);

        if ($offerPrice !== null) {
            $offer['price'] = (string) number_format($offerPrice, 2, '.', '');
        } elseif ($product?->variant) {
            $offer['price'] = (string) number_format($helper->getProductPrice($product->variant, $product), 2, '.', '');
        }

        $offer['priceCurrency'] = !empty($entry['offers']['priceCurrency'])
            ? $entry['offers']['priceCurrency']
            : $helper->getCurrencyCode();

        if (!empty($entry['offers']['availability'])) {
            $offer['availability'] = $entry['offers']['availability'];
        } elseif ($product?->variant) {
            $offer['availability'] = $helper->mapAvailability($product->variant);
        } else {
            $offer['availability'] = 'https://schema.org/InStock';
        }

        if (!empty($entry['offers']['url'])) {
            $offer['url'] = $entry['offers']['url'];
        } elseif ($product) {
            $offer['url'] = $helper->getProductUrl($product);
        }

        if (!empty($entry['offers']['priceValidUntil'])) {
            $offer['priceValidUntil'] = $this->prepareDate($entry['offers']['priceValidUntil']);
        }

        $seller = $this->buildSellerSchema($entry);

        if ($seller) {
            $offer['seller'] = $seller;
        }

        if ($product?->variant) {
            $offer = $this->dispatchOffersEvent($offer, $product->variant, (int) $product->j2commerce_product_id);
        }

        return $offer;
    }

    private function buildSellerSchema(array $entry): ?array
    {
        if (!empty($entry['offers']['seller']['name'])) {
            return ['@type' => 'Organization', 'name' => $entry['offers']['seller']['name']];
        }

        $sellerName = $this->params->get('organization_name', '') ?: $this->getHelper()->getStoreName();

        return !empty($sellerName)
            ? ['@type' => 'Organization', 'name' => $sellerName]
            : null;
    }

    private function buildVariesByArray(object $product): array
    {
        $helper  = $this->getHelper();
        $options = $helper->getVariantOptions((int) $product->j2commerce_product_id);

        return array_unique(array_map([$helper, 'mapOptionToSchemaProperty'], $options));
    }

    private function buildVariantSchemas(object $product, array $entry): array
    {
        $helper          = $this->getHelper();
        $variants        = [];
        $productId       = (int) $product->j2commerce_product_id;
        $canPublishPrice = $this->canPublishPrice();

        // Google Merchant requires image on every hasVariant Product; it does not
        // inherit the parent ProductGroup's image. Keep the parent's first image as
        // the last resort so no variant ships without one.
        $parentImage    = $this->buildImagesArray($entry, $product)[0] ?? null;
        $masterParams   = $this->resolveMasterParams($product);
        $overridesBySku = [];

        foreach ((array) ($entry['variantOverrides'] ?? []) as $overrideRow) {
            $overrideRow = (array) $overrideRow;
            $overrideSku = trim((string) ($overrideRow['variantSku'] ?? ''));

            if ($overrideSku !== '') {
                $overridesBySku[$overrideSku] = $overrideRow;
            }
        }

        foreach ($product->variants as $variant) {
            if ((int) $variant->is_master === 1) {
                continue;
            }

            $override = $overridesBySku[trim((string) ($variant->sku ?? ''))] ?? [];
            $label    = $helper->getVariantLabel($variant);

            $variantSchema = [
                '@type' => 'Product',
                'name'  => !empty($override['name'])
                    ? (string) $override['name']
                    : $helper->getProductName($product) . ($label !== '' ? ' - ' . $label : ''),
            ];

            if (!empty($variant->sku)) {
                $variantSchema['sku'] = $variant->sku;
            }

            if (!empty($override['gtin'])) {
                $variantSchema['gtin'] = (string) $override['gtin'];
            } elseif (!empty($variant->upc)) {
                $variantSchema['gtin'] = $variant->upc;
            }

            if (!empty($override['mpn'])) {
                $variantSchema['mpn'] = (string) $override['mpn'];
            }

            foreach (['color', 'size', 'material', 'pattern'] as $property) {
                if (!empty($override[$property])) {
                    $variantSchema[$property] = (string) $override[$property];
                }
            }

            $variantImage = $this->resolveVariantImage($variant, $override, $masterParams, $parentImage);

            if ($variantImage !== null) {
                $variantSchema['image'] = $variantImage;
            }

            if ($canPublishPrice) {
                // Override first, then the same figures the product page shows - matching the
                // precedence buildOffersSchema() already applies to offers.price/availability.
                $variantPrice = $this->overridePrice($override['price'] ?? null)
                    ?? $helper->getProductPrice($variant, $product);

                $variantOffer = [
                    '@type'         => 'Offer',
                    'price'         => (string) number_format($variantPrice, 2, '.', ''),
                    'priceCurrency' => $helper->getCurrencyCode(),
                    'availability'  => !empty($override['availability'])
                        ? (string) $override['availability']
                        : $helper->mapAvailability($variant),
                ];

                $seller = $this->buildSellerSchema($entry);

                if ($seller) {
                    $variantOffer['seller'] = $seller;
                }

                $variantSchema['offers'] = $this->dispatchOffersEvent($variantOffer, $variant, $productId);
            }

            $variantSchema = $this->dispatchVariantEvent($variantSchema, $variant, $productId, $product);

            $variants[] = $variantSchema;
        }

        return $variants;
    }

    /** Mirrors the storefront fallback (own image, then the master variant's, then the parent's) so schema cannot show a different picture. */
    private function resolveVariantImage(object $variant, array $override, ?Registry $masterParams, ?string $parentImage): ?string
    {
        $helper = $this->getHelper();

        if (!empty($override['image'])) {
            // prepareImage() only strips the #joomlaImage:// fragment; getImageUrl()
            // is what prepends Uri::root(), and Google needs the absolute form.
            $clean = (string) $this->prepareImage($override['image']);

            if ($clean !== '') {
                return $helper->getImageUrl($clean) ?: null;
            }
        }

        $path = $this->firstVariantImagePath(new Registry($variant->params ?? ''));

        // A child variant routinely leaves its own image params empty and shows the
        // master's gallery instead; Variable::updateProductReturn() does the same.
        if ($path === '' && $masterParams !== null) {
            $path = $this->firstVariantImagePath($masterParams);
        }

        return $path !== '' ? ($helper->getImageUrl($path) ?: $parentImage) : $parentImage;
    }

    /** variant_images is stored as a JSON string, an array of arrays or an array of objects. */
    private function firstVariantImagePath(Registry $params): string
    {
        $path = trim((string) $params->get('variant_main_image', ''));

        if ($path !== '') {
            return $path;
        }

        $gallery = $params->get('variant_images', []);
        $gallery = \is_string($gallery)
            ? (json_decode($gallery, true) ?? [])
            : (array) json_decode(json_encode($gallery), true);
        $first   = (array) (reset($gallery) ?: []);

        return trim((string) ($first['path'] ?? ''));
    }

    /** VariantsModel excludes the master row, so it is not always in $product->variants. */
    private function resolveMasterParams(object $product): ?Registry
    {
        foreach ($product->variants ?? [] as $variant) {
            if ((int) ($variant->is_master ?? 0) === 1) {
                return new Registry($variant->params ?? '');
            }
        }

        $master = $this->getHelper()->getMasterVariant((int) $product->j2commerce_product_id);

        return $master ? new Registry($master->params ?? '') : null;
    }

    /** A merchant-entered price only overrides the resolved one when it is a real, non-negative number. */
    private function overridePrice(mixed $value): ?float
    {
        return is_numeric($value) && (float) $value >= 0 ? (float) $value : null;
    }

    private function validateSchemaData(array $data): array
    {
        if (isset($data['offers']['price'])) {
            $price                   = $this->overridePrice($data['offers']['price']);
            $data['offers']['price'] = $price === null ? '' : (string) number_format($price, 2, '.', '');
        }

        if (isset($data['offers']['priceCurrency'])) {
            $data['offers']['priceCurrency'] = strtoupper(substr(preg_replace('/[^A-Za-z]/', '', $data['offers']['priceCurrency']), 0, 3));
        }

        if (isset($data['gtin'])) {
            $data['gtin'] = preg_replace('/[^0-9]/', '', $data['gtin']);
        }

        $validAvailability = [
            'https://schema.org/InStock',
            'https://schema.org/OutOfStock',
            'https://schema.org/PreOrder',
            'https://schema.org/BackOrder',
            'https://schema.org/Discontinued',
            'https://schema.org/LimitedAvailability',
            'https://schema.org/OnlineOnly',
            'https://schema.org/SoldOut',
        ];

        if (isset($data['offers']['availability']) && !\in_array($data['offers']['availability'], $validAvailability, true)) {
            $data['offers']['availability'] = 'https://schema.org/InStock';
        }

        // The variant rows carry the same two fields and were held to neither standard.
        // Confine them on the way in as well as on the way out, so a later consumer reading
        // the stored value directly cannot inherit one the offer path would have rejected.
        foreach ((array) ($data['variantOverrides'] ?? []) as $index => $row) {
            if (!\is_array($row)) {
                continue;
            }

            if (isset($row['price'])) {
                $price                                     = $this->overridePrice($row['price']);
                $data['variantOverrides'][$index]['price'] = $price === null
                    ? ''
                    : (string) number_format($price, 2, '.', '');
            }

            if (!empty($row['availability']) && !\in_array($row['availability'], $validAvailability, true)) {
                $data['variantOverrides'][$index]['availability'] = '';
            }
        }

        return $data;
    }

    protected function cleanSchemaData(array $data): array
    {
        $cleaned = [];

        foreach ($data as $key => $value) {
            if ($value === '' || $value === null) {
                continue;
            }

            if (\is_array($value)) {
                $value = $this->cleanSchemaData($value);

                if (empty($value)) {
                    continue;
                }
            }

            $cleaned[$key] = $value;
        }

        return $cleaned;
    }

    protected function dispatchProductEvent(array $schema, ?object $product, ?int $articleId = null): array
    {
        $event = new ProductSchemaPrepareEvent(
            'onJ2CommerceSchemaProductPrepare',
            [
                'subject'   => $schema,
                'product'   => $product,
                'articleId' => $articleId,
            ]
        );

        $this->getApplication()->getDispatcher()->dispatch('onJ2CommerceSchemaProductPrepare', $event);

        return $event->getSchema();
    }

    protected function dispatchReviewsEvent(array $schema, int $productId, ?int $articleId = null): array
    {
        PluginHelper::importPlugin('j2commerce');

        $event = new ReviewsSchemaPrepareEvent(
            'onJ2CommerceSchemaReviewsPrepare',
            [
                'subject'   => $schema,
                'productId' => $productId,
                'articleId' => $articleId,
            ]
        );

        $this->getApplication()->getDispatcher()->dispatch('onJ2CommerceSchemaReviewsPrepare', $event);

        return $this->getHelper()->normaliseReviewSchema($event->getSchema());
    }

    protected function dispatchOffersEvent(array $offerSchema, object $variant, int $productId): array
    {
        $event = new OffersSchemaPrepareEvent(
            'onJ2CommerceSchemaOffersPrepare',
            [
                'subject'   => $offerSchema,
                'variant'   => $variant,
                'productId' => $productId,
            ]
        );

        $this->getApplication()->getDispatcher()->dispatch('onJ2CommerceSchemaOffersPrepare', $event);

        return $event->getSchema();
    }

    protected function dispatchVariantEvent(
        array $variantSchema,
        object $variant,
        int $productId,
        object $parentProduct,
    ): array {
        $event = new VariantSchemaPrepareEvent(
            'onJ2CommerceSchemaVariantPrepare',
            [
                'subject'        => $variantSchema,
                'variant'        => $variant,
                'productId'      => $productId,
                'parentProduct'  => $parentProduct,
                'variantOptions' => [],
            ]
        );

        $this->getApplication()->getDispatcher()->dispatch('onJ2CommerceSchemaVariantPrepare', $event);

        return $event->getSchema();
    }

    protected function dispatchFormEvent(Form $form, string $context, ?int $itemId = null): void
    {
        $event = new FormPrepareEvent(
            'onJ2CommerceSchemaFormPrepare',
            [
                'subject' => $form,
                'context' => $context,
                'itemId'  => $itemId,
            ]
        );

        $this->getApplication()->getDispatcher()->dispatch('onJ2CommerceSchemaFormPrepare', $event);
    }

    protected function dispatchOrganizationEvent(array $schema): array
    {
        $event = new OrganizationSchemaPrepareEvent(
            'onJ2CommerceSchemaOrganizationPrepare',
            [
                'subject' => $schema,
            ]
        );

        $this->getApplication()->getDispatcher()->dispatch('onJ2CommerceSchemaOrganizationPrepare', $event);

        return $event->getSchema();
    }
}
