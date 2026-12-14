<?php

/**
 * @package     J2Commerce
 * @subpackage  plg_content_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\Content\J2Commerce\Extension;

use J2Commerce\Component\J2commerce\Administrator\Helper\CategoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ConfigHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ProductHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ProductTypeHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\SubtemplateHelper;
use J2Commerce\Component\J2commerce\Administrator\Service\ProductService;
use J2Commerce\Component\J2commerce\Site\Helper\ProductVisibilityHelper;
use J2Commerce\Component\J2commerce\Site\Helper\RouteHelper;
use J2Commerce\Component\J2commerce\Site\Service\ProductLayoutService;
use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Event\Content\AfterDisplayEvent;
use Joomla\CMS\Event\Content\BeforeDisplayEvent;
use Joomla\CMS\Event\Content\ContentPrepareEvent;
use Joomla\CMS\Event\Model\AfterDeleteEvent;
use Joomla\CMS\Event\Model\AfterSaveEvent;
use Joomla\CMS\Event\Model\BeforeSaveEvent;
use Joomla\CMS\Event\Model\PrepareFormEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\SubformField;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Form\FormFactoryInterface;
use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Router\Route;
use Joomla\Component\Content\Site\Helper\RouteHelper as ContentRouteHelper;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\ParameterType;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\SubscriberInterface;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * J2Commerce Content Plugin - Integrates products with Joomla articles via shortcodes and forms.
 *
 * @since  6.0.0
 */
final class J2Commerce extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;

    private const TEXT_FILTER = 'ComponentHelper::filterText';

    /**
     * Auto-load plugin language files.
     * Note: This loads from administrator/language/ which is where install copies files.
     *
     * @var bool
     */
    protected $autoloadLanguage = true;

    /** Article state as stored before the current edit-form save, keyed by article id. */
    private array $previousArticleStates = [];

    /** Articles whose J2Commerce tab switch changed the product's enabled flag in the current save. */
    private array $tabChangedEnabled = [];

    /** Full article attribs captured in onContentBeforeSave(), keyed by the table being saved. */
    private ?\WeakMap $pendingAttribs = null;

    /** Article and category access levels for render-path lookups, keyed by article id. */
    private array $articleAccess = [];

    /** Category defaults that the product save reads as single values. */
    private const CATEGORY_SCALAR_KEYS = ['default_taxprofile_id', 'default_manufacturer_id', 'default_visibility', 'default_product_type'];

    /**
     * Shortcode option → FileLayout ID mapping for card-style (list) rendering.
     *
     * The `detail` option is NOT in this map — it is special-cased to dispatch
     * the `onJ2CommerceViewProductHtml` event so the active subtemplate plugin
     * (app_bootstrap5 / app_uikit) renders it using its own `view_*.php`
     * templates, matching the real product detail page.
     */
    private const SHORTCODE_LAYOUT_MAP = [
        'full'           => 'list.category.item',
        'card'           => 'list.category.item',
        'title'          => 'list.category.item_title',
        'price'          => 'list.category.item_price',
        'saleprice'      => 'list.category.item_price',
        'regularprice'   => 'list.category.item_price',
        'sku'            => 'list.category.item_sku',
        'upc'            => 'list.category.item_upc',
        'stock'          => 'list.category.item_stock',
        'description'    => 'list.category.item_description',
        'desc'           => 'list.category.item_description',
        'images'         => 'list.category.item_images',
        'gallery'        => 'list.category.item_images',
        'mainimage'      => 'list.category.item_images',
        'thumbnail'      => 'list.category.item_images',
        'mainadditional' => 'list.category.item_images',
        'cart'           => 'list.category.item_cart',
        'cartonly'       => 'list.category.item_cart',
        'options'        => 'list.category.item_options',
        'quickview'      => 'list.category.item_quickview',
    ];

    /**
     * Options rendered together inside the same `.j2commerce-price-sku-container` flex
     * row the full item layouts use (item_simple.php et al.), so e.g. |price|sku|upc line
     * up on a shortcode the same way they do on a category/list page.
     */
    private const PRICE_SKU_GROUP_OPTIONS = ['price', 'saleprice', 'regularprice', 'sku', 'upc'];

    /** Marks where the price/SKU/UPC group's wrapper div is inserted once its contents are known. */
    private const PRICE_SKU_GROUP_PLACEHOLDER = '<!--j2commerce-price-sku-group-->';

    /** Product params key set when the state mirror disabled the product, so a later publish restores only those. */
    private const MIRROR_DISABLED_KEY = 'mirror_disabled';

    /** Ids already emitted by earlier {j2commerce} blocks on this page, so a repeat can rename its own. */
    private static array $renderedShortcodeIds = [];

    private static int $shortcodeIdSeq = 0;

    private bool $cacheCleared = false;

    private static array $articleCache = [];

    /**
     * Recursion guard for the prepare_content event dispatch.
     * Set to true while we are inside our own secondary onContentPrepare dispatch
     * so that J2Commerce's handler skips all processing for that inner call.
     *
     * @since  6.5.2
     */
    private static bool $preparingContent = false;

    /** Per-productId counter so shortcode-rendered cart forms get unique ids when a product appears more than once on a page. */
    private static array $cartFormInstanceCounts = [];

    /**
     * Clear the static article cache when an article is saved or deleted.
     *
     * @param   int  $articleId  The article ID to clear from cache.
     *
     * @return  void
     *
     * @since   6.1.0
     */
    private function clearArticleCache(int $articleId): void
    {
        unset(self::$articleCache[$articleId]);
    }

    /** @since 6.0.0 */
    public static function getSubscribedEvents(): array
    {
        return [
            'onContentPrepare'       => 'onContentPrepare',
            'onContentPrepareForm'   => 'onContentPrepareForm',
            'onContentBeforeSave'    => 'onContentBeforeSave',
            'onContentAfterSave'     => 'onContentAfterSave',
            'onContentAfterDelete'   => 'onContentAfterDelete',
            'onContentChangeState'   => 'onContentChangeState',
            'onContentBeforeDisplay' => 'onContentBeforeDisplay',
            'onContentAfterDisplay'  => 'onContentAfterDisplay',
            'onContentAfterFieldset' => 'onContentAfterFieldset',
        ];
    }

    /** @since 6.0.0 */
    public function onContentPrepare(ContentPrepareEvent $event): void
    {
        $context = $event->getContext();
        $article = $event->getItem();
        $params  = $event->getParams();

        // Guard against the recursive onContentPrepare event dispatched by our own
        // prepare_content logic at the end of this method.
        if (self::$preparingContent) {
            return;
        }

        // The indexer runs under ConsoleApplication, which has no getDocument()/
        // getWebAssetManager() — the render path below is unsafe here regardless
        // of the strip setting, so always return before reaching it.
        if ($context === 'com_finder.indexer') {
            if ((bool) $this->params->get('shortcode_strip_in_finder', 1) && isset($article->text)) {
                // preg_replace() returns null when PCRE gives up (backtrack limit on a very large
                // block). Keep the un-rewritten markup in that case — the shortcode survives
                // indexing, but $article->text does not go null under strict_types.
                $article->text = preg_replace('/{j2commerce}.*?{\/j2commerce}/s', '', $article->text) ?? $article->text;
                $article->text = preg_replace('/{j2commerce\s+[^}]*}/s', '', $article->text) ?? $article->text;
            }

            return;
        }

        // Skip backend and API processing — Route::_() crashes in API context
        if ($this->getApplication()->isClient('administrator') || $this->getApplication()->isClient('api')) {
            return;
        }

        // Skip category list views
        if (strpos($context, 'categories') !== false) {
            return;
        }

        // Called from ProductHelper::prepareProductDescriptions() to run content
        // plugins on product_short_desc / product_long_desc.  Skip all J2Commerce
        // rendering (product blocks, shortcodes, inner dispatch) so the descriptions
        // only get field tags / module tags resolved, never a duplicate product block.
        //
        // Two complementary guards:
        //   1. isPreparingDescriptions() — a definitive static flag in ProductHelper;
        //      reliable regardless of how the event subject is stored/returned.
        //   2. j2commerce_desc_context on the fakeArticle — belt-and-suspenders
        //      fallback for any code path that reaches here without the flag set.
        if (ProductHelper::isPreparingDescriptions() || !empty($article->j2commerce_desc_context)) {
            if (!(bool) $this->params->get('prepare_content', 1)) {
                $this->stripContentPluginTags($article);
            }

            return;
        }

        // Prepare Content / Preserve Tags govern article and store text only. Other
        // callers (module text, a form extension's email body) run their own
        // content-plugin dispatch, so their text is left to that single pass.
        $storeContext = str_starts_with($context, 'com_content.') || str_starts_with($context, 'com_j2commerce.');

        // When prepare_content is off, strip standard Joomla content-plugin tags
        // (loadposition / loadmodule / loadmoduleid) while preserving any patterns
        // listed in the preserve_tags parameter.
        if ($storeContext && !(bool) $this->params->get('prepare_content', 1)) {
            $this->stripContentPluginTags($article);
        }

        if (strpos($context, 'productlist') !== false) {
            // Product list: strip J2Commerce shortcodes from article descriptions,
            // then fall through to the prepare_content dispatch below so that
            // content-plugin tags in introtext / fulltext are rendered or stripped.
            $this->stripShortcodes($article);
        } else {
            // Clear caches if enabled
            if ($this->params->get('cache_control', 1) && !$this->cacheCleared) {
                $this->clearContentCaches();
            }

            // Get J2Commerce component params for placement setting
            $j2params  = ComponentHelper::getParams('com_j2commerce');
            $placement = $j2params->get('addtocart_placement', 'default');

            // Handle default position placement
            if (strpos($context, 'com_content') !== false) {
                if (\in_array($placement, ['default', 'both'], true)) {
                    if ($this->checkPublishDate($article)) {
                        $this->renderDefaultPosition($context, $article, $params);
                    }
                }
            }

            // Handle tag-based placement
            if (\in_array($placement, ['tag', 'both'], true)) {
                $this->processWithinArticle($article);
            }

            // Always process J2Commerce shortcodes
            $this->processShortcodes($context, $article, $params);
        }

        // Re-dispatch onContentPrepare with the real article so content plugins can
        // render remaining tags ({field 4}, {loadmoduleid 120}, etc.).
        //
        // Fires for $storeContext contexts — including productlist — when:
        //   - prepare_content is on  → render all plugin tags in the text, OR
        //   - preserve_tags is set   → stripContentPluginTags already removed the
        //     unwanted tags; we still need to render the ones that were preserved.
        //
        // Using the real article (not a fake stdClass) ensures context-sensitive
        // plugins like plg_content_fields can resolve field values by article ID.
        // The static flag above prevents recursion.
        $hasPreserveTags = trim((string) $this->params->get('preserve_tags', '')) !== '';

        if ($storeContext && ((bool) $this->params->get('prepare_content', 1) || $hasPreserveTags)) {
            self::$preparingContent = true;
            PluginHelper::importPlugin('content');
            $dispatcher = Factory::getContainer()->get(DispatcherInterface::class);

            try {
                // Dispatch for each text property that carries content so that
                // tags in introtext and fulltext are rendered even in list views
                // where those properties are accessed directly by templates.
                foreach (['text', 'introtext', 'fulltext'] as $prop) {
                    if (!isset($article->$prop) || $article->$prop === '') {
                        continue;
                    }

                    // When the property is text, dispatch normally.
                    // For introtext / fulltext: swap into text, dispatch, swap back
                    // so that content plugins (which only read $article->text) process it.
                    if ($prop !== 'text') {
                        if (!isset($article->text) || $article->$prop === $article->text) {
                            continue;
                        }

                        $savedText     = $article->text ?? '';
                        $article->text = $article->$prop;
                    }

                    $dispatcher->dispatch(
                        'onContentPrepare',
                        new ContentPrepareEvent('onContentPrepare', [
                            'context' => $context,
                            'subject' => $article,
                            'params'  => $params,
                            'page'    => 0,
                        ])
                    );

                    if ($prop !== 'text') {
                        $article->$prop = $article->text;
                        $article->text  = $savedText;
                    }
                }
            } finally {
                self::$preparingContent = false;
            }
        }
    }

    /** @since 6.0.0 */
    public function onContentPrepareForm(PrepareFormEvent $event): void
    {
        $form = $event->getForm();
        $data = $event->getData();

        // Check frontend editing permission
        if ($this->getApplication()->isClient('site')
            && $this->params->get('allow_frontend_product_edit', 0) == 0) {
            return;
        }

        // Verify form is a Joomla Form object
        if (!($form instanceof Form)) {
            return;
        }

        $formName  = $form->getName();
        $option    = $this->getApplication()->getInput()->get('option');
        $extension = $this->getApplication()->getInput()->get('extension');

        // Handle article forms (T1: include frontend form name 'com_content.form')
        if (\in_array($formName, ['com_content.article', 'com_content.form'], true)) {
            // T10: category restriction gate (empty list = allow all)
            $catid = (int) ($data->catid ?? 0) ?: $this->getApplication()->getInput()->getInt('catid', 0);

            if ($catid > 0 && !$this->isCategoryAllowed($catid)) {
                return;
            }

            // T4: ACL gate for site client
            if ($this->getApplication()->isClient('site')) {
                $articleId = (int) ($data->id ?? 0);

                if (!$this->canEditFrontend($articleId)) {
                    return;
                }
            }

            $this->injectArticleForm($form);

            return;
        }

        // Handle category forms - use same pattern as app_bulkdiscount
        if ($option === 'com_categories' && $extension === 'com_content') {
            // Trigger the onJ2CommerceBeforeContentPrepareForm event for other plugins
            $this->dispatchJ2CommerceFormEvent($form, $data);

            // Also inject our own category form
            $this->injectCategoryForm($form, $data);
        }

        // Tag form: our own overrides only. BeforeContentPrepareForm listeners are written for
        // article and category forms, and not all of them check which form they were handed.
        if ($formName === 'com_tags.tag') {
            $this->injectTagForm($form);
        }
    }

    /** The restrict_to_categories setting: an empty list allows every category. */
    private function isCategoryAllowed(int $catid): bool
    {
        $allowed = array_filter(array_map('intval', (array) $this->params->get('restrict_to_categories', '')));

        return $allowed === [] || \in_array($catid, $allowed, true);
    }

    /**
     * Check whether the current user may edit a frontend article's product data.
     *
     * Core ACL rules are evaluated first, then the result is passed to
     * `onJ2CommerceArticleProductACL` so marketplace and other plugins can
     * OR-allow additional scenarios (e.g., vendor ownership).
     *
     * @param   int  $articleId  Article ID, or 0 for new articles.
     *
     * @since   6.2.3
     */
    private function canEditFrontend(int $articleId, int $catid = 0): bool
    {
        $identity = $this->getApplication()->getIdentity();

        if (!$identity || $identity->guest) {
            $result = false;
        } elseif ($identity->authorise('core.edit', 'com_content')) {
            $result = true;
        } elseif ($identity->authorise('core.edit.own', 'com_content')) {
            if ($articleId === 0) {
                // New article — allow when user can create in any category
                $result = $identity->authorise('core.create', 'com_content');
            } else {
                $db    = $this->getDatabase();
                $query = $db->getQuery(true)
                    ->select($db->quoteName('created_by'))
                    ->from($db->quoteName('#__content'))
                    ->where($db->quoteName('id') . ' = :id')
                    ->bind(':id', $articleId, ParameterType::INTEGER);
                $db->setQuery($query);
                $createdBy = (int) $db->loadResult();
                $result    = ($createdBy === (int) $identity->id);
            }
        } else {
            $result = false;
        }

        if ($catid === 0 && $articleId === 0) {
            $catid = $this->getApplication()->getInput()->getInt('catid', 0);
        }

        $event = J2CommerceHelper::plugin()->event(
            'ArticleProductACL',
            [
                'article_id' => $articleId,
                'user_id'    => (int) $identity?->id,
                'catid'      => $catid,
                'result'     => $result,
            ]
        );

        return (bool) $event->getArgument('result', $result);
    }

    /**
     * Dispatch J2Commerce form event for other plugins to hook into
     */
    protected function dispatchJ2CommerceFormEvent(Form $form, $data): void
    {
        J2CommerceHelper::plugin()->event('BeforeContentPrepareForm', [$form, $data]);
    }

    protected function injectArticleForm(Form $form): void
    {
        $language = Factory::getApplication()->getLanguage();
        $language->load('plg_content_j2commerce', JPATH_ADMINISTRATOR);
        $language->load('com_j2commerce', JPATH_ADMINISTRATOR);

        Form::addFormPath(__DIR__ . '/../../forms');
        Form::addFieldPath(__DIR__ . '/../Field');
        $form->loadFile('j2commerce', false);

        $contentParams  = ComponentHelper::getParams('com_content');
        $messageDisplay = $contentParams->get('show_article_options', 0);

        if (!$messageDisplay) {
            $this->getApplication()->enqueueMessage(
                Text::_('PLG_CONTENT_J2COMMERCE_TAB_NOT_DISPLAYED'),
                'warning'
            );
        }

        // T6: Register frontend assets only on site client
        if ($this->getApplication()->isClient('site')) {
            $wa = $this->getApplication()->getDocument()->getWebAssetManager();
            $wa->registerAndUseScript(
                'plg_content_j2commerce.article-edit',
                'media/plg_content_j2commerce/js/site/article-edit.js',
                [],
                ['defer' => true]
            );
            $wa->registerAndUseStyle(
                'plg_content_j2commerce.article-edit',
                'media/plg_content_j2commerce/css/site/article-edit.css'
            );
        }
    }

    protected function injectCategoryForm(Form $form): void
    {
        $language = Factory::getApplication()->getLanguage();
        $language->load('plg_content_j2commerce', JPATH_ADMINISTRATOR);
        $language->load('com_j2commerce', JPATH_ADMINISTRATOR);

        // Load category form fields from XML file (Joomla 6 best practice)
        $form->loadFile(JPATH_PLUGINS . '/content/j2commerce/forms/category.xml');
    }

    /** The tag counterpart of injectCategoryForm() — adds the Product Tags View overrides. */
    protected function injectTagForm(Form $form): void
    {
        $language = Factory::getApplication()->getLanguage();
        $language->load('plg_content_j2commerce', JPATH_ADMINISTRATOR);
        $language->load('com_j2commerce', JPATH_ADMINISTRATOR);

        $form->loadFile(JPATH_PLUGINS . '/content/j2commerce/forms/tag.xml');
    }

    /**
     * Persist J2Commerce accordion params for a category.
     *
     * Joomla's CategoryModel runs Form::filter() before saving, which strips any
     * params sub-keys not explicitly registered in the Form XML.  The accordion
     * fields (category_display, category_elements, …) are rendered as raw HTML by
     * Categoryj2commerceField and are NOT registered, so they would be silently
     * discarded.  We work around this by reading the raw POST value and merging it
     * back into the category item's params before the table is stored.
     *
     * @since  6.1.0
     */
    private function saveCategoryJ2CommerceParams(BeforeSaveEvent $event): void
    {
        $item = $event->getItem();

        if (!\is_object($item) || ($item->extension ?? '') !== 'com_content') {
            return;
        }

        // Read accordion data from raw POST — this is the only place it still exists
        // after Joomla's form filter has run.
        // The sub-form controls render as jform[params][j2commerce][params][field]
        // (the XML files have <fields name="params">), so the actual field values
        // live one level deeper at ['params']['j2commerce']['params'].
        $jform       = $this->getApplication()->getInput()->post->get('jform', [], 'array');
        $j2ParamsRaw = $jform['params']['j2commerce']['params'] ?? null;

        if ($j2ParamsRaw === null || !\is_array($j2ParamsRaw)) {
            return;
        }

        $j2ParamsRaw = array_filter(
            $j2ParamsRaw,
            static fn ($value, $key): bool => \is_string($key) && preg_match('/^[a-z0-9_]+$/i', $key)
                && (\is_scalar($value) || (\is_array($value) && !\in_array($key, self::CATEGORY_SCALAR_KEYS, true))),
            ARRAY_FILTER_USE_BOTH
        );

        // Merge into the category params that will be stored.
        // Result: {"j2commerce": {"display_use_global": "1", ...}}
        $registry = new \Joomla\Registry\Registry($item->params ?? '{}');
        $registry->set('j2commerce', $j2ParamsRaw);
        $item->params = $registry->toString();
    }

    /**
     * Render the J2Commerce accordion template after the fieldset.
     *
     * @since  6.1.0
     */
    public function onContentAfterFieldset($event): string
    {
        // The accordion is rendered by the Categoryj2commerce form field (getInput).
        // Returning empty here avoids a duplicate accordion with a wrong prefix.
        return '';
    }

    /**
     * Handle content before save event.
     *
     * @since 6.0.0
     */
    public function onContentBeforeSave(BeforeSaveEvent $event): void
    {
        $context = $event->getContext();

        // Handle category save: Joomla's form filter strips unregistered params sub-keys,
        // so we read the j2commerce accordion data from the raw POST and inject it back
        // into the category params before the table is stored.
        if ($context === 'com_categories.category') {
            $this->saveCategoryJ2CommerceParams($event);

            return;
        }

        // Only process com_content contexts - ignore all other components
        if (!str_starts_with($context, 'com_content.')) {
            return;
        }

        // Determine valid contexts for our product integration
        $validContexts = ['com_content.article'];
        if ($this->getApplication()->isClient('site')) {
            $validContexts = ['com_content.form'];
        }

        if (!\in_array($context, $validContexts, true)) {
            return;
        }

        $data = $event->getItem();

        // Record the stored state so onContentAfterSave() can tell whether this save changed it.
        $articleId = (int) ($data->id ?? 0);

        if ($articleId && !$event->getIsNew()) {
            $db    = $this->getDatabase();
            $query = $db->getQuery(true)
                ->select($db->quoteName('state'))
                ->from($db->quoteName('#__content'))
                ->where($db->quoteName('id') . ' = :articleId')
                ->bind(':articleId', $articleId, ParameterType::INTEGER);
            $storedState = $db->setQuery($query)->loadResult();

            if ($storedState !== null) {
                $this->previousArticleStates[$articleId] = (int) $storedState;
            }
        }

        // Only a save that passed through here carries tab data to onContentAfterSave() (batch move/copy does not).
        $this->pendingAttribs ??= new \WeakMap();
        $this->pendingAttribs[$data] = (string) ($data->attribs ?? '');

        // Remove j2commerce data from attribs before article save
        $allAttribs = json_decode($data->attribs ?? '{}');
        if (isset($allAttribs->j2commerce)) {
            unset($allAttribs->j2commerce);
        }
        $data->attribs = json_encode($allAttribs);
    }

    /**
     * Handle content after save event.
     *
     * @since 6.0.0
     */
    public function onContentAfterSave(AfterSaveEvent $event): void
    {
        $context = $event->getContext();

        // Only process com_content contexts - ignore all other components
        if (!str_starts_with($context, 'com_content.')) {
            return;
        }

        $data    = $event->getItem();
        $isNew   = $event->getIsNew();

        // Determine valid contexts
        $validContexts = ['com_content.article'];
        if ($this->getApplication()->isClient('site')) {
            $validContexts = ['com_content.form'];
        }

        if (!\in_array($context, $validContexts, true)) {
            return;
        }

        $articleId = (int) ($data->id ?? 0);

        if (!$articleId) {
            return;
        }

        $this->saveArticleProductTab($data, $articleId, $isNew);
        $this->mirrorArticleStateOnSave($articleId, (int) ($data->state ?? 0), $isNew);
    }

    /** Applies the J2Commerce tab posted with the article edit form. */
    private function saveArticleProductTab(object $data, int $articleId, bool $isNew): void
    {
        $app        = $this->getApplication();
        $allAttribs = $this->pendingAttribs[$data] ?? null;

        // Save-path ACL guard: block crafted POST submissions from users without editproducts.
        // The tab is already hidden for these users, but this prevents bypassing the UI gate.
        if ($allAttribs === null || !J2CommerceHelper::canAccess('j2commerce.editproducts')) {
            return;
        }

        unset($this->pendingAttribs[$data]);

        // The form-time gates in onContentPrepareForm() see no article data on a save request.
        $catid = (int) ($data->catid ?? 0);

        if (!$this->isCategoryAllowed($catid)
            || ($app->isClient('site') && (!$this->params->get('allow_frontend_product_edit', 0) || !$this->canEditFrontend($isNew ? 0 : $articleId, $catid)))) {
            return;
        }

        $attribs = json_decode($allAttribs);

        if (!isset($attribs->j2commerce)) {
            return;
        }

        $j2data = $attribs->j2commerce;

        // Check if product already exists for this article, including a disabled one
        $existingProduct = ProductHelper::getFullProductBySource('com_content', $articleId, enabledOnly: false);

        // If being disabled, update existing product record and stop
        if (empty($j2data->enabled)) {
            // Only a real switch-off writes: a product already off may carry the mirror's restore marker.
            if ($existingProduct && !empty($existingProduct->enabled)) {
                foreach ($this->loadArticleProductRows([$articleId]) as $row) {
                    $this->writeProductState($row, 0, false);
                }

                $this->tabChangedEnabled[$articleId] = true;
                $this->clearArticleCache($articleId);
            }

            return;
        }

        // Re-enabling only flips the flag: the tab posts no product data for a disabled
        // product, so saveProduct() would try to insert a second row for this article.
        if ($existingProduct && empty($existingProduct->enabled)) {
            foreach ($this->loadArticleProductRows([$articleId]) as $row) {
                $this->writeProductState($row, 1, false);
            }

            $this->tabChangedEnabled[$articleId] = true;
            $this->clearArticleCache($articleId);

            return;
        }

        if (empty($j2data->product_type)) {
            return;
        }

        $alreadyExists = ($existingProduct && !empty($existingProduct->enabled));

        // Only save if enabled or already exists
        if ($j2data->enabled != 1 && !$alreadyExists) {
            return;
        }

        // Handle save2copy task
        $task = $app->getInput()->getString('task', '');
        if ($task === 'save2copy') {
            // Skip variable product types on copy
            if (ProductTypeHelper::has($j2data->product_type, ProductTypeHelper::VARIANTS)) {
                return;
            }

            // Reset IDs for new product
            $j2data->j2commerce_variant_id        = null;
            $j2data->j2commerce_productimage_id   = null;
            if (isset($j2data->quantity)) {
                $j2data->quantity->j2commerce_productquantity_id = null;
            }
            unset($j2data->item_options);
        }

        // The product key comes from this article, never from the form; ProductService scopes the child keys to it.
        $j2data->j2commerce_product_id = $existingProduct->j2commerce_product_id ?? null;

        // A frontend editor never reassigns the product's vendor.
        if ($app->isClient('site')) {
            $j2data->vendor_id = (int) ($existingProduct->vendor_id ?? 0);
        }

        $j2data->product_source    = 'com_content';
        $j2data->product_source_id = $articleId;

        // First save of a brand-new product: apply category-level defaults,
        // falling back to global config. Create-only — values explicitly chosen
        // by the user (e.g. "Not Taxable" = taxprofile 0) are left unchanged.
        if (!$existingProduct) {
            if (empty($j2data->taxprofile_id)) {
                $defaultTaxprofileId = $this->resolveDefaultTaxprofileId($catid);
                if ($defaultTaxprofileId > 0) {
                    $j2data->taxprofile_id = $defaultTaxprofileId;
                }
            }

            if (empty($j2data->manufacturer_id)) {
                $defaultManufacturerId = $this->resolveDefaultManufacturerId($catid);
                if ($defaultManufacturerId > 0) {
                    $j2data->manufacturer_id = $defaultManufacturerId;
                }
            }

            if (!isset($j2data->visibility) || $j2data->visibility === '') {
                $defaultVisibility = $this->resolveDefaultVisibility($catid);
                if ($defaultVisibility !== null) {
                    $j2data->visibility = $defaultVisibility;
                }
            }
        }

        // Save product using native MVC
        $this->saveProduct($j2data);

        // Newly created product: give its article a real per-category ordering value.
        // Joomla leaves a new article's ordering at 0, which makes the frontend product
        // list "Ordering" sort meaningless (every new product ties at 0).
        if (!$existingProduct) {
            $this->assignArticleOrderingIfUnset($articleId, (int) ($data->catid ?? 0));
        }

        // Clear the static article cache to ensure fresh data on next load
        $this->clearArticleCache($articleId);
    }

    /** Edit-form twin of onContentChangeState(): acts only when this save changed the article state. */
    private function mirrorArticleStateOnSave(int $articleId, int $state, bool $isNew): void
    {
        $previousState = $this->previousArticleStates[$articleId] ?? null;
        $tabChanged    = isset($this->tabChangedEnabled[$articleId]);
        unset($this->previousArticleStates[$articleId], $this->tabChangedEnabled[$articleId]);

        // A switch the editor changed in this same save is an explicit choice and outranks the mirror.
        if ($isNew || $tabChanged || $previousState === null || $previousState === $state || !$this->params->get('mirror_state', 1)) {
            return;
        }

        // Frontend editing has no list toggle, so the edit form holds the product flag to the tab's own permission there.
        if ($this->getApplication()->isClient('site') && !J2CommerceHelper::canAccess('j2commerce.editproducts')) {
            return;
        }

        $this->mirrorArticleProductState([$articleId], $state === 1);
    }

    /** Unpublishing disables and marks enabled products; publishing re-enables only marked ones. */
    private function mirrorArticleProductState(array $articleIds, bool $publish): void
    {
        $articleIds = array_values(array_unique(array_map('intval', $articleIds)));

        foreach ($this->loadArticleProductRows($articleIds) as $row) {
            if ($publish) {
                if (!empty($row->params->{self::MIRROR_DISABLED_KEY})) {
                    $this->writeProductState($row, 1, false);
                }
            } elseif ((int) $row->enabled === 1) {
                $this->writeProductState($row, 0, true);
            }
        }

        foreach ($articleIds as $articleId) {
            $this->clearArticleCache($articleId);
        }
    }

    /** Product rows for the given article ids; `params` is decoded to an object, or null when it does not hold a JSON object. */
    private function loadArticleProductRows(array $articleIds): array
    {
        if (!$articleIds) {
            return [];
        }

        $source = 'com_content';
        $db     = $this->getDatabase();
        $query  = $db->getQuery(true)
            ->select($db->quoteName(['j2commerce_product_id', 'enabled', 'params']))
            ->from($db->quoteName('#__j2commerce_products'))
            ->where($db->quoteName('product_source') . ' = :source')
            ->whereIn($db->quoteName('product_source_id'), $articleIds)
            ->bind(':source', $source);
        $rows = $db->setQuery($query)->loadObjectList();

        foreach ($rows as $row) {
            $raw         = trim((string) $row->params);
            $decoded     = ($raw === '' || $raw === 'null') ? new \stdClass() : json_decode($raw);
            $row->params = $decoded instanceof \stdClass ? $decoded : null;
        }

        return $rows;
    }

    /** Sets the enabled flag and the mirror marker; params that are not a JSON object are left untouched. */
    private function writeProductState(object $row, int $enabled, bool $mirrorDisabled): void
    {
        $productId = (int) $row->j2commerce_product_id;
        $db        = $this->getDatabase();
        $query     = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_products'))
            ->set($db->quoteName('enabled') . ' = :enabled')
            ->where($db->quoteName('j2commerce_product_id') . ' = :productId')
            ->bind(':enabled', $enabled, ParameterType::INTEGER)
            ->bind(':productId', $productId, ParameterType::INTEGER);

        if ($row->params !== null && !empty($row->params->{self::MIRROR_DISABLED_KEY}) !== $mirrorDisabled) {
            $params = clone $row->params;

            if ($mirrorDisabled) {
                $params->{self::MIRROR_DISABLED_KEY} = 1;
            } else {
                unset($params->{self::MIRROR_DISABLED_KEY});
            }

            $encoded = json_encode($params);
            $query->set($db->quoteName('params') . ' = :params')
                ->bind(':params', $encoded);
        }

        $db->setQuery($query)->execute();
    }

    /**
     * Resolve the default tax-profile ID for a new product in the given category.
     *
     * Sentinel contract (matches TaxprofileField values):
     *   null / absent key → category has no override → use global config
     *   ''               → admin explicitly chose "Use Global" → use global config
     *   '0' / 0          → admin explicitly chose "Not Taxable" → return 0
     *   > 0              → specific tax-profile ID → return that ID
     */
    private function resolveDefaultTaxprofileId(int $catid): int
    {
        if ($catid > 0) {
            // No third-arg default: returns null when the key is absent entirely.
            $raw = CategoryHelper::getCategoryParam($catid, 'default_taxprofile_id');

            if ($raw !== null && $raw !== '') {
                return (int) $raw;
            }
        }

        return (int) ConfigHelper::get('default_taxprofile_id', 0);
    }

    /** Category `default_manufacturer_id` → global config default. */
    private function resolveDefaultManufacturerId(int $catid): int
    {
        $categoryDefault = $catid > 0
            ? (int) CategoryHelper::getCategoryParam($catid, 'default_manufacturer_id', 0)
            : 0;

        return $categoryDefault > 0
            ? $categoryDefault
            : (int) ConfigHelper::get('default_manufacturer_id', 0);
    }

    /**
     * Category `default_visibility` → product integer visibility (0/1).
     * Returns null when no category or global default is configured (caller skips override).
     * The category form stores a string ('visible', 'catalog', 'search', 'hidden');
     * the product table uses 0 = hidden, 1 = visible.
     */
    private function resolveDefaultVisibility(int $catid): ?int
    {
        $raw = $catid > 0
            ? (string) CategoryHelper::getCategoryParam($catid, 'default_visibility', '')
            : '';

        if ($raw === '') {
            $raw = (string) ConfigHelper::get('default_visibility', '');
        }

        return match ($raw) {
            'visible', 'catalog', 'search' => 1,
            'hidden'                       => 0,
            default                        => null,
        };
    }

    /**
     * Set #__content.ordering to (max in category + 1) for a product article whose
     * ordering is still 0, so the frontend "Ordering" sort produces a stable result.
     */
    private function assignArticleOrderingIfUnset(int $articleId, int $catid): void
    {
        if ($articleId <= 0 || $catid <= 0) {
            return;
        }

        $db = $this->getDatabase();

        $current = (int) $db->setQuery(
            $db->getQuery(true)
                ->select($db->quoteName('ordering'))
                ->from($db->quoteName('#__content'))
                ->where($db->quoteName('id') . ' = :id')
                ->bind(':id', $articleId, ParameterType::INTEGER)
        )->loadResult();

        if ($current > 0) {
            return;
        }

        // MAX is taken across the whole category (all articles, not just products) by
        // design, so products share the same Joomla per-category ordering space.
        $max = (int) $db->setQuery(
            $db->getQuery(true)
                ->select('MAX(' . $db->quoteName('ordering') . ')')
                ->from($db->quoteName('#__content'))
                ->where($db->quoteName('catid') . ' = :catid')
                ->bind(':catid', $catid, ParameterType::INTEGER)
        )->loadResult();

        $newOrdering = $max + 1;

        $db->setQuery(
            $db->getQuery(true)
                ->update($db->quoteName('#__content'))
                ->set($db->quoteName('ordering') . ' = :ordering')
                ->where($db->quoteName('id') . ' = :aid')
                ->bind(':ordering', $newOrdering, ParameterType::INTEGER)
                ->bind(':aid', $articleId, ParameterType::INTEGER)
        )->execute();
    }

    /**
     * Handle content after delete event.
     *
     * @since 6.0.0
     */
    public function onContentAfterDelete(AfterDeleteEvent $event): void
    {
        $context = $event->getContext();

        // Only process com_content contexts - ignore all other components
        if (!str_starts_with($context, 'com_content.')) {
            return;
        }

        $data      = $event->getItem();
        $articleId = $data->id ?? 0;

        if (!$articleId) {
            return;
        }

        // Delete or disable products linked to this article
        if ($this->params->get('purge_on_delete', 0)) {
            $this->deleteProductsBySource('com_content', (int) $articleId);
        } else {
            $this->disableProductsBySource('com_content', (int) $articleId);
        }

        // Clear the static article cache
        $this->clearArticleCache((int) $articleId);
    }

    /** @since 6.2.3 */
    public function onContentChangeState($event): void
    {
        if (!$this->params->get('mirror_state', 1)) {
            return;
        }

        $context = $event->getArgument('0') ?? $event->getArgument('context');
        if ($context !== 'com_content.article') {
            return;
        }

        $pks   = $event->getArgument('1') ?? $event->getArgument('pks') ?? [];
        $value = (int) ($event->getArgument('2') ?? $event->getArgument('value') ?? 0);

        if (empty($pks)) {
            return;
        }

        // Only state=1 (published) restores the product; anything else disables it
        $this->mirrorArticleProductState((array) $pks, $value === 1);
    }

    /** @since 6.0.0 */
    public function onContentBeforeDisplay(BeforeDisplayEvent $event): void
    {
        $context = $event->getContext();
        $item    = $event->getItem();
        $params  = $event->getParams();

        if (!$this->checkPublishDate($item)) {
            return;
        }

        $j2params  = ComponentHelper::getParams('com_j2commerce');
        $placement = $j2params->get('addtocart_placement', 'default');

        if ($placement === 'tag') {
            return;
        }

        $html = $this->getProductImages('beforecontent', $context, $item, $params);
        $event->addResult($html);
    }

    /** @since 6.0.0 */
    public function onContentAfterDisplay(AfterDisplayEvent $event): void
    {
        $context = $event->getContext();
        $item    = $event->getItem();
        $params  = $event->getParams();

        if (strpos($context, 'com_content') === false) {
            return;
        }

        if (!$this->checkPublishDate($item)) {
            return;
        }

        $j2params  = ComponentHelper::getParams('com_j2commerce');
        $placement = $j2params->get('addtocart_placement', 'default');

        if ($placement === 'tag') {
            return;
        }

        // Skip product list context
        if ($context === 'com_content.category.productlist') {
            return;
        }

        $html = '';

        // Determine position setting
        if (\in_array($context, ['com_content.category', 'com_content.featured'], true)) {
            $position = $this->params->get('category_product_block_position', 'bottom');
        } else {
            $position = $this->params->get('item_product_block_position', 'bottom');
        }

        // Only render if position is afterdisplaycontent
        if (isset($item->id) && $item->id > 0 && $position === 'afterdisplaycontent') {
            $product = $this->getProductBySource('com_content', (int) $item->id);

            if ($product) {
                $html .= $this->getProductImageHtml($product, $context, $item, $params);
                $html .= $this->getProductBlock($product, $context);
            }
        }

        $html .= $this->getProductImages('aftercontent', $context, $item, $params);
        $event->addResult($html);
    }

    /**
     * @since   6.0.0
     */
    private function clearContentCaches(): void
    {
        try {
            $cacheFactory = Factory::getContainer()->get(CacheControllerFactoryInterface::class);

            $contentCache = $cacheFactory->createCacheController('', ['defaultgroup' => 'com_content']);
            $contentCache->clean();

            $j2commerceCache = $cacheFactory->createCacheController('', ['defaultgroup' => 'com_j2commerce']);
            $j2commerceCache->clean();

            $this->cacheCleared = true;
        } catch (\Throwable $e) {
            // Silently fail on cache clear
        }
    }

    /**
     * @since   6.0.0
     */
    private function stripShortcodes(object $article): void
    {
        if (!isset($article->text)) {
            return;
        }

        $matches = $this->parseShortcodes($article->text);

        if (empty($matches)) {
            return;
        }

        foreach ($matches as $match) {
            $article->text = str_replace($match[0], '', $article->text);
        }
    }

    /**
     * Strip all Joomla content-plugin-style tags from article text when prepare_content
     * is disabled. Handles both the paired form ({tagname}…{/tagname}) and the
     * self-closing form ({tagname} / {tagname attributes}).
     *
     * J2Commerce's own {j2commerce} shortcodes are intentionally skipped here — they
     * are processed or stripped elsewhere in the pipeline. Any tag whose raw text
     * contains a fragment listed in the preserve_tags plugin parameter is also kept.
     *
     * @since   6.4.0
     */
    private function stripContentPluginTags(object $article): void
    {
        // Build the preserve list from the plugin parameter.
        $preserveRaw  = trim((string) $this->params->get('preserve_tags', ''));
        $preserveList = $preserveRaw !== ''
            ? array_filter(array_map('trim', explode(',', $preserveRaw)))
            : [];

        // Returns true when the matched tag should be stripped.
        $shouldStrip = static function (string $raw, string $tagName) use ($preserveList): bool {
            if (strtolower($tagName) === 'j2commerce') {
                return false;
            }

            foreach ($preserveList as $fragment) {
                if ($fragment !== '' && stripos($raw, $fragment) !== false) {
                    return false;
                }
            }

            return true;
        };

        $strip = static function (string $text) use ($shouldStrip): string {
            $openerRe = '/\{([a-z][a-z0-9_-]*)(?:\s[^{}]*)?\}/i';

            // Paired form first: {tagname …}…{/tagname}, each opener paired with the next closer
            // of its name, in one streaming forward scan. A `.*?\{\/\1\}` regex re-scanned to the
            // end of the text from every self-closing tag (quadratic) and returned null on long
            // articles once the backtrack limit was reached.
            $lastCloser = [];

            for ($offset = 0; preg_match('/\{\/([a-z][a-z0-9_-]*)\}/i', $text, $m, PREG_OFFSET_CAPTURE, $offset); $offset = $m[0][1] + \strlen($m[0][0])) {
                $lastCloser[strtolower($m[1][0])] = $m[0][1];
            }

            if ($lastCloser) {
                $out = '';
                $pos = $offset = 0;

                while (preg_match($openerRe, $text, $m, PREG_OFFSET_CAPTURE, $offset)) {
                    [[$raw, $start], [$name]] = $m;

                    $key    = strtolower($name);
                    $offset = $start + \strlen($raw);

                    // No closer of this name follows; the self-closing pass handles it.
                    if (($lastCloser[$key] ?? -1) < $start) {
                        continue;
                    }

                    // Cannot miss: the closer recorded above starts at or after $offset.
                    $needle = '{/' . $key . '}';
                    $end    = stripos($text, $needle, $offset) + \strlen($needle);
                    $pair   = substr($text, $start, $end - $start);
                    $out .= substr($text, $pos, $start - $pos) . ($shouldStrip($pair, $name) ? '' : $pair);
                    $offset = $pos = $end;
                }

                $text = $out . substr($text, $pos);
            }

            // Self-closing form: {tagname} or {tagname attributes}
            return preg_replace_callback(
                $openerRe,
                static function (array $m) use ($shouldStrip): string {
                    return $shouldStrip($m[0], $m[1]) ? '' : $m[0];
                },
                $text
            ) ?? $text;
        };

        // Process all three text properties so that tags are stripped regardless
        // of which property is rendered by the active view template.
        foreach (['text', 'introtext', 'fulltext'] as $prop) {
            if (isset($article->$prop) && $article->$prop !== '') {
                $article->$prop = $strip($article->$prop);
            }
        }
    }

    /**
     * @since   6.0.0
     */
    private function renderDefaultPosition(string $context, object $article, object $params): void
    {
        // Determine position setting
        if (\in_array($context, ['com_content.category', 'com_content.featured'], true)) {
            $position = $this->params->get('category_product_block_position', 'bottom');
        } else {
            $position = $this->params->get('item_product_block_position', 'bottom');
        }

        if (!isset($article->id) || !$article->id || \in_array($position, ['afterdisplaycontent', 'none'], true)) {
            return;
        }

        // Never inject a product block while ProductHelper is preparing product
        // descriptions — this is the definitive last-resort guard that prevents
        // a duplicate product from appearing inside its own short/long description.
        if (ProductHelper::isPreparingDescriptions() || !empty($article->j2commerce_desc_context)) {
            return;
        }

        $product = $this->getProductBySource('com_content', (int) $article->id);

        if (!$product) {
            return;
        }

        $html      = $this->getProductBlock($product, $context);
        $imageHtml = $this->getProductImageHtml($product, $context, $article, $params);

        $productHtml = $imageHtml . $html;

        /*
         * Always append to $article->text — never to introtext or fulltext.
         *
         * The list views (category, featured, archive) seed $item->text from
         * introtext, dispatch onContentPrepare, then copy the result straight
         * back with $item->introtext = $item->text. Anything written to
         * introtext during the dispatch is therefore discarded before
         * blog_item.php ever renders it, while ->text survives on every surface.
         *
         * ONLY append. Do not overwrite introtext/fulltext and do not reassemble
         * text from introtext . fulltext — that caused the fulltext bleed in the
         * blog view.
         *
         * top:    product  →  existing content
         * bottom: existing content  →  product
         */
        if (!isset($article->text)) {
            $article->text = '';
        }

        if ($position === 'top') {
            $article->text = $productHtml . $article->text;
        } else {
            $article->text .= $productHtml;
        }
    }

    /**
     * Renders the product block via ProductLayoutService so that all product types
     * (simple, variable, flexivariable, configurable, …) use their correct layout,
     * JS handlers and asset loading — identical to the category list rendering.
     *
     * @since   6.0.0
     * @since   6.2.3  Replaced manual HTML generation with ProductLayoutService
     */
    private function getProductBlock(object $product, string $context): string
    {
        // Ensure J2Commerce language strings are loaded — on category blog pages
        // the component controller does not run (unlike product list/detail views),
        // so we replicate what ProductsController does: load('com_j2commerce', JPATH_SITE).
        Factory::getApplication()->getLanguage()->load('com_j2commerce', JPATH_SITE);

        // Load the core assets through the same helper the component uses. A hand-rolled
        // copy of the registration list is what let this surface drift out of step with
        // StrapperHelper and miss the messages asset the storefront JS calls.
        try {
            J2CommerceHelper::strapper()->loadCoreAssets();
        } catch (\Throwable) {
            // Gracefully degrade if com_j2commerce is not fully bootstrapped
        }

        if (($product->product_type ?? '') === 'flexivariable') {
            $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
            $wa->registerAndUseScript(
                'plg_j2commerce_app_flexivariable.flexivariable',
                'media/plg_j2commerce_app_flexivariable/js/flexivariable.js',
                [],
                ['defer' => true]
            );
        }

        $allOptions  = ['full', 'price', 'cart', 'options', 'sku', 'stock'];
        $displayData = $this->buildDisplayData($product, 'full', $allOptions);

        // The list layouts already implement the three add-to-cart modes, keyed on the
        // component's list_show_cart, so map this plugin's own setting onto that key.
        // List surfaces only — the setting lives in the categoryview fieldset and must
        // not reach a single article. buildArticleParams() hands back a fresh clone per
        // call, so shortcodes elsewhere keep the component default.
        $isList = \in_array($context, ['com_content.category', 'com_content.featured'], true);

        if ($isList) {
            $displayData['params']->set(
                'list_show_cart',
                (int) $this->params->get('category_product_options', 1)
            );
        }

        // buildDisplayData('full') forces SKU, UPC and stock on; the per-view settings override that.
        $viewPrefix = $isList ? 'category' : 'item';

        $displayData['showSku']     = (bool) $this->params->get($viewPrefix . '_show_sku', 1);
        $displayData['showUpc']     = (bool) $this->params->get($viewPrefix . '_show_upc', 1);
        $displayData['showStock']   = (bool) $this->params->get($viewPrefix . '_show_stock', 1);
        $displayData['showCart']    = true;
        $displayData['showPrice']   = true;
        $displayData['showTitle']   = false;
        $displayData['showImage']   = false;
        // Do NOT render the description: the article text (introtext/fulltext) is
        // already output by com_content. Since the product description for article-based
        // products is populated from exactly that text, rendering it here would cause
        // it to appear as a duplicate (double introtext).
        $displayData['showDescription'] = false;

        return ProductLayoutService::renderLayout('list.category.item', $displayData);
    }

    /** @since 6.0.0 */
    private function getProductImageHtml(object $product, string $context, object $item, object $params): string
    {
        $html = '';

        // Determine settings based on context. Only list surfaces (category/featured)
        // link the image to the product — on a single-article view the image belongs
        // to the article's own product, so a link would point at the current page.
        if (\in_array($context, ['com_content.category', 'com_content.featured'], true)) {
            $showImage       = $this->params->get('category_display_j2commerce_images', 1);
            $imageType       = $this->params->get('category_image_type', 'thumbnail');
            $imageLocation   = 'default';
            $mainWidth       = (int) $this->params->get('list_image_thumbnail_width', 120);
            $additionalWidth = (int) $this->params->get('list_product_additional_image_width', 80);
            $enableZoom      = (int) $this->params->get('category_enable_image_zoom', 1) === 1;
            $linkImage       = (int) $this->params->get('category_link_image_to_product', 1) === 1;
        } else {
            $showImage       = $this->params->get('item_display_j2commerce_images', 1);
            $imageType       = $this->params->get('item_image_type', 'main');
            $imageLocation   = $this->params->get('item_image_placement', 'default');
            $mainWidth       = (int) $this->params->get('item_product_main_image_width', 300);
            $additionalWidth = (int) $this->params->get('item_product_additional_image_width', 100);
            $enableZoom      = (int) $this->params->get('item_enable_image_zoom', 1) === 1;
            $linkImage       = false;
        }

        if (!$showImage || $imageLocation !== 'default') {
            return $html;
        }

        // A linked image navigates on click, and the zoom handler cancels that default,
        // so the two cannot both own the click. The link wins.
        $enableZoom = $enableZoom && !$linkImage;

        $images = $this->getProductImagesData($product->j2commerce_product_id, $imageType);
        // example: array(1) { [0]=> object(stdClass)#1894 (2) { ["image_path"]=> string(0) "" ["thumb_image"]=> string(0) "" } }

        if (!empty($images)) {
            $productLink = '';

            if ($linkImage) {
                // xhtml=false: escape() below handles attribute encoding.
                $productLink = $this->getArticleLink($product) ?? $product->product_link ?? Route::_(RouteHelper::getProductRoute(
                    (int) $product->j2commerce_product_id,
                    $product->alias ?? null,
                    (int) ($product->catid ?? 0) ?: null
                ), false);
            }

            $html .= '<div class="j2commerce-product-images">';
            foreach ($images as $index => $image) {
                if (!empty($image->image_path)) {
                    $img = $this->renderProductImageTag(
                        $image->image_path,
                        $index === 0 ? $mainWidth : $additionalWidth,
                        $enableZoom
                    );

                    $html .= $productLink !== ''
                        ? '<a href="' . $this->escape($productLink) . '">' . $img . '</a>'
                        : $img;
                }
            }
            $html .= '</div>';
        }

        return $html;
    }

    /** @since 6.0.0 */
    private function getProductImages(string $event, string $context, object $item, object $params): string
    {
        $imageLocation = $this->params->get('item_image_placement', 'default');
        $showImage     = $this->params->get('item_display_j2commerce_images', 1);

        if ($imageLocation !== $event || !$showImage || !isset($item->id) || $item->id < 1) {
            return '';
        }

        if (!str_contains($context, 'com_content.article')) {
            return '';
        }

        $j2params  = ComponentHelper::getParams('com_j2commerce');
        $placement = $j2params->get('addtocart_placement', 'default');

        if (!\in_array($placement, ['default', 'both'], true)) {
            return '';
        }

        $product = $this->getProductBySource('com_content', (int) $item->id);

        if (!$product) {
            return '';
        }

        $imageType       = $this->params->get('item_image_type', 'main');
        $mainWidth       = (int) $this->params->get('item_product_main_image_width', 300);
        $additionalWidth = (int) $this->params->get('item_product_additional_image_width', 100);
        $enableZoom      = (int) $this->params->get('item_enable_image_zoom', 1) === 1;
        $images          = $this->getProductImagesData($product->j2commerce_product_id, $imageType);
        $html            = '';

        if (!empty($images)) {
            $html .= '<div class="j2commerce-product-images">';
            foreach ($images as $index => $image) {
                $html .= $this->renderProductImageTag(
                    $image->image_path,
                    $index === 0 ? $mainWidth : $additionalWidth,
                    $enableZoom
                );
            }
            $html .= '</div>';
        }

        return $html;
    }

    /**
     * The first image is the main one; every image after it is an additional image
     * and takes the narrower additional width.
     *
     * @since   6.5.1
     */
    private function renderProductImageTag(string $imagePath, int $width, bool $enableZoom): string
    {
        if ($enableZoom) {
            $this->registerZoomAssets();
        }

        return '<img src="' . $this->escape($imagePath) . '" alt="" class="j2commerce-product-image"'
            . ' style="max-width: ' . $width . 'px;"'
            . ($enableZoom ? ' data-action="zoom"' : '') . '>';
    }

    /** Guarded — a category listing renders this once per product image. */
    private function registerZoomAssets(): void
    {
        static $registered = false;

        if ($registered) {
            return;
        }

        $registered = true;

        $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
        $wa->registerAndUseStyle('com_j2commerce.vendor.zoom.css', 'media/com_j2commerce/vendor/zoom-vanilla/css/zoom.css');
        $wa->registerAndUseScript('com_j2commerce.vendor.zoom', 'media/com_j2commerce/vendor/zoom-vanilla/js/zoom-vanilla.min.js', [], ['defer' => true]);
    }

    /** @since 6.0.0 */
    private function processWithinArticle(object $article): void
    {
        if (!isset($article->text) || !str_contains($article->text, '{j2commerce')) {
            return;
        }

        $this->processShortcodes('', $article, new Registry());
    }

    /** @since 6.0.0 */
    private function processShortcodes(string $context, object $article, object $params): void
    {
        if (!isset($article->text) || !str_contains($article->text, '{j2commerce')) {
            return;
        }

        // Render contexts outside the normal component controller (custom fields,
        // page builders) never boot com_j2commerce, so the site language and JS
        // assets are not guaranteed to be loaded — mirrors getProductBlock().
        Factory::getApplication()->getLanguage()->load('com_j2commerce', JPATH_SITE);

        try {
            J2CommerceHelper::strapper()->loadCoreAssets();
        } catch (\Throwable) {
            // Gracefully degrade if com_j2commerce is not fully bootstrapped
        }

        // WYSIWYG editors (TinyMCE, JCE) often wrap pasted shortcodes in <pre>
        // or <code> tags which would render the product HTML inside a monospace
        // block. Unwrap them before parsing.
        $article->text = $this->unwrapShortcodes($article->text);

        $matches = $this->parseShortcodes($article->text);

        if (empty($matches)) {
            return;
        }

        foreach ($matches as $match) {
            if (empty($match['body'])) {
                continue;
            }

            $values = explode('|', $match['body']);

            // First value is always the product ID
            if (!isset($values[0]) || !is_numeric($values[0])) {
                Log::add(
                    \sprintf('Malformed {j2commerce} shortcode body "%s" — expected a numeric product ID separated by |.', $match['body']),
                    Log::WARNING,
                    'com_j2commerce'
                );
                $article->text = $this->replaceAtPosition($article->text, $match['raw'], '');
                continue;
            }

            $productId = (int) $values[0];

            // Same gate the |detail branch resolves through, so both option
            // branches answer identically on the same request.
            if (!ProductVisibilityHelper::isViewable($productId)) {
                $article->text = $this->replaceAtPosition($article->text, $match['raw'], '');
                continue;
            }

            $product = $this->getProductById($productId);

            if (!$product) {
                $article->text = $this->replaceAtPosition($article->text, $match['raw'], '');
                continue;
            }

            // The source article's publish window and view access apply to its shortcode too.
            if (!empty($product->product_source_id)) {
                $sourceArticle = $this->getArticle((int) $product->product_source_id);

                if (!$this->checkPublishDate($sourceArticle)
                    || (($product->product_source ?? '') === 'com_content' && !$this->canViewArticle((int) $product->product_source_id))) {
                    $article->text = $this->replaceAtPosition($article->text, $match['raw'], '');
                    continue;
                }
            }

            // Options are everything after the product ID
            $options     = \array_slice($values, 1);
            $productType = $product->product_type ?? '';
            // The quickview button is absolutely positioned (bottom/end), so the block has to be its
            // containing box — otherwise it anchors to the page body and lands far from the product.
            $hasQuickview = \in_array('quickview', array_map(static fn ($o) => strtolower(trim($o)), $options), true);
            // Carries the same j2commerce-product-{id} marker the full item layouts render
            // (item_simple.php et al.). The storefront JS's AJAX price/option refresh
            // (updateProductDisplay()) locates the product's live DOM via
            // form.closest('.j2commerce-product-{id}') — without it here, a shortcode built
            // from separate option partials (e.g. |price|options|cart) has no such ancestor,
            // so the price/SKU/stock never update after an option change.
            $html = '<div class="com_j2commerce j2commerce-single-product j2commerce-shortcode j2commerce-shortcode-article j2commerce-product-'
                . $productId . '"'
                . ($hasQuickview ? ' style="position:relative;min-height:3.5rem"' : '') . '>';

            // Apply the shortcode-specific subtemplate override so that
            // ProductLayoutService::renderLayout() picks up the correct layout
            // paths for non-detail options (|full, |cart, |options, etc.).
            // The |detail branch handles this independently via the view params.
            //
            // An inline token like |subtemplate:uikit takes precedence over the
            // plugin-level shortcode_subtemplate param, letting each shortcode on
            // the same page use a different subtemplate.
            $inlineSubtemplate = null;
            foreach ($options as $_opt) {
                $_opt = strtolower(trim($_opt));
                if (str_starts_with($_opt, 'subtemplate:')) {
                    $inlineSubtemplate = substr($_opt, \strlen('subtemplate:'));
                    break;
                }
            }

            $shortcodeSubtemplate = $inlineSubtemplate !== null && $inlineSubtemplate !== ''
                ? $inlineSubtemplate
                : trim((string) $this->params->get('shortcode_subtemplate', ''));

            if ($shortcodeSubtemplate !== '') {
                ProductLayoutService::setSubtemplateOverride($shortcodeSubtemplate);
            }

            // 'cart' merges the option selectors into its own wrapped <form> (see
            // below) so that a price-modifying or required option is submitted
            // together with the product. When |options is also present in the same
            // shortcode, skip its standalone render here — otherwise it would
            // duplicate the selectors outside the form. 'cartonly' never shows
            // options, so it doesn't trigger this.
            $cartMergesOptions = \in_array(
                'cart',
                array_map(static fn ($o) => strtolower(trim($o)), $options),
                true
            );

            // An article-sourced product's short and long descriptions are this article's
            // introtext and fulltext, which com_content already prints under its own Read More
            // and Hide Intro Text settings — same reasoning as getProductBlock().
            $ownArticleProduct = $this->isOwnArticleProduct($product, $article);

            // Mirrors getProductBlock(): the category/list page loads this via the component's
            // own addJavaScript()/onJ2CommerceAfterAddJS dispatch (AppFlexivariable::onAfterAddAssets()),
            // which the content plugin never triggers — only loadCoreAssets() runs here. Registered
            // unconditionally (not just when the shortcode includes |cart/|cartonly) so a |options-only
            // or |full/|card shortcode still gets the JS its rendered selects/forms depend on.
            if ($productType === 'flexivariable') {
                $wa = Factory::getApplication()->getDocument()->getWebAssetManager();
                $wa->registerAndUseScript(
                    'plg_j2commerce_app_flexivariable.flexivariable',
                    'media/plg_j2commerce_app_flexivariable/js/flexivariable.js',
                    [],
                    ['defer' => true]
                );
            }

            $priceSkuGroupHtml      = '';
            $priceSkuGroupInserted  = false;

            foreach ($options as $option) {
                $option = strtolower(trim($option));

                // Special case: |detail dispatches onJ2CommerceViewProductHtml so the
                // active subtemplate plugin renders it with its own view_*.php files.
                if ($option === 'detail') {
                    $html .= $this->renderProductDetail($productId, $shortcodeSubtemplate, $ownArticleProduct);
                    continue;
                }

                if ($option === 'options' && $cartMergesOptions) {
                    continue;
                }

                if (!isset(self::SHORTCODE_LAYOUT_MAP[$option])) {
                    continue;
                }

                $layoutId = self::SHORTCODE_LAYOUT_MAP[$option];

                // Route variable product types to their type-specific layouts
                if (\in_array($productType, ['flexivariable'], true)) {
                    if (\in_array($option, ['price', 'saleprice', 'regularprice'], true)) {
                        $layoutId = 'list.category.item_flexiprice';
                    } elseif (\in_array($option, ['full', 'card'], true)) {
                        $layoutId = 'list.category.item';
                    } elseif ($option === 'options') {
                        // The generic item_options.php skips any option with a non-empty
                        // parent_id (it only expects configurable's cascading children) and
                        // uses an empty-string "unselected" placeholder. Flexivariable's own
                        // option tree relies on parent_id for its combinations and on a '*'
                        // sentinel that Flexivariable::onUpdateProduct() specifically checks
                        // for — rendering through the generic partial here silently drops
                        // required option fields (or submits '' instead of '*'), so the
                        // server can never resolve a matching variant and the AJAX price
                        // refresh (doAjaxFilter, wired by the generic partial) always comes
                        // back as "variant not found" instead of updated pricing.
                        $layoutId = 'list.category.item_flexivariableoptions';
                    }
                }

                // Product-type plugins may swap in their own partial for this option,
                // e.g. a grouped product's "starting from" price instead of its 0.00 parent.
                J2CommerceHelper::plugin()->event('GetShortcodeLayout', [&$layoutId, $productType, $option, $product]);

                $displayData = $this->buildDisplayData($product, $option, $options);

                // |full and |card imply a description; an explicit |description or |desc still gets one.
                if ($ownArticleProduct && !$this->optionsContainAny($options, ['description', 'desc'])) {
                    $displayData['showDescription']     = false;
                    $displayData['showLongDescription'] = false;
                }

                // Shortcode surfaces only — buildDisplayData() also serves the article
                // product block, which follows the component's own settings. 'cartonly'
                // routes to the bare cart partial and carries no option block either way.
                $displayData['showOptions'] = $option !== 'cartonly'
                    && (int) $this->params->get('shortcode_show_cart_options', 1) === 1;

                $rendered = ProductLayoutService::renderLayout($layoutId, $displayData);

                // 'cart'/'cartonly' render the bare cart-button partial, which has no
                // <form> of its own (unlike 'full'/'card', which route through the full
                // item layout that supplies one) — wrap it so the add-to-cart JS submit
                // handler (which looks for the nearest .j2commerce-addtocart-form) fires.
                if (\in_array($option, ['cart', 'cartonly'], true) && $layoutId === self::SHORTCODE_LAYOUT_MAP[$option]) {
                    // Prepend the option selectors so they land inside the same
                    // <form> as the Add to Cart button. item_options.php / item_flexi-
                    // variableoptions.php both self-gate on showOptions / an empty option
                    // set, so this is a no-op when neither applies. 'cartonly' keeps its
                    // no-options contract.
                    if ($option === 'cart') {
                        $optionsLayoutId = $productType === 'flexivariable'
                            ? 'list.category.item_flexivariableoptions'
                            : 'list.category.item_options';
                        $rendered        = ProductLayoutService::renderLayout($optionsLayoutId, $displayData) . $rendered;
                    }

                    $rendered = $this->wrapCartForm($product, $rendered);
                }

                // Group price/saleprice/regularprice/sku/upc into the same flex row the
                // full item layouts use, regardless of where each appears in the shortcode's
                // own option order — matches item_simple.php et al. visually.
                if (\in_array($option, self::PRICE_SKU_GROUP_OPTIONS, true)) {
                    if (!$priceSkuGroupInserted) {
                        $html .= self::PRICE_SKU_GROUP_PLACEHOLDER;
                        $priceSkuGroupInserted = true;
                    }

                    $priceSkuGroupHtml .= $rendered;
                } else {
                    $html .= $rendered;
                }
            }

            // Rendered through the active subtemplate (same as every other option partial)
            // rather than a hardcoded class string, so the wrapper matches whichever
            // framework (uikit, bootstrap5, ...) is actually in play — and rendered before
            // the override below is cleared, so an inline |subtemplate: token still applies.
            if ($priceSkuGroupInserted) {
                $html = str_replace(
                    self::PRICE_SKU_GROUP_PLACEHOLDER,
                    ProductLayoutService::renderLayout('list.category.item_price_sku_group', [
                        'params'    => $this->buildArticleParams(),
                        'innerHtml' => $priceSkuGroupHtml,
                    ]),
                    $html
                );
            }

            if ($shortcodeSubtemplate !== '') {
                ProductLayoutService::clearSubtemplateOverride();
            }

            $html .= '</div>';

            $html = $this->uniquifyDuplicateIds($html);

            $article->text = $this->replaceAtPosition($article->text, $match['raw'], $html);
        }
    }

    /**
     * A second {j2commerce} block for the same product re-emits the ids the first one used, so the
     * repeat's labels, aria references and collapse targets all resolved to the first block. Only
     * colliding ids are renamed, which leaves the first block — and anything a page-wide script
     * looks up by its exact id — untouched.
     */
    private function uniquifyDuplicateIds(string $html): string
    {
        if (!preg_match_all('/\bid="([^"<>]+)"/', $html, $found)) {
            return $html;
        }

        $ids        = array_values(array_unique($found[1]));
        $collisions = array_values(array_intersect($ids, self::$renderedShortcodeIds));

        self::$renderedShortcodeIds = array_merge(
            self::$renderedShortcodeIds,
            array_diff($ids, self::$renderedShortcodeIds)
        );

        if ($collisions === []) {
            return $html;
        }

        $suffix = '-sc' . ++self::$shortcodeIdSeq;

        // Longest first, so 'option-value-1' is not rewritten inside 'option-value-12'.
        usort($collisions, static fn ($a, $b) => \strlen($b) <=> \strlen($a));

        foreach ($collisions as $id) {
            $quoted = preg_quote($id, '/');
            $new    = $id . $suffix;

            // An id carries whatever the layouts emitted, so it cannot go into a replacement
            // string raw: a literal '$1' in there would expand as a backreference.
            $literal = str_replace(['\\', '$'], ['\\\\', '\\$'], $new);

            // preg_replace() returns null when PCRE gives up (backtrack limit on a very large
            // block). Keep the un-rewritten markup in that case — the ids stay duplicated, but
            // the article still renders.
            // '(?<![\w-])' rather than '\b', so 'id' does not also match the tail of 'data-id',
            // and '${1}' rather than '$1', so a group reference cannot run into an id that
            // starts with a digit.
            $html = preg_replace(
                '/(?<![\w-])(id|for|form|list|headers|aria-labelledby|aria-describedby|aria-controls|aria-owns'
                . '|aria-activedescendant|aria-details|aria-errormessage)="' . $quoted . '"/',
                '${1}="' . $literal . '"',
                $html
            ) ?? $html;

            $html = preg_replace(
                '/(?<![\w-])(href|data-src|data-bs-target|data-target|data-bs-parent|data-parent|data-binded-label)="#' . $quoted . '"/',
                '${1}="#' . $literal . '"',
                $html
            ) ?? $html;

            // Inline scripts hard-code the ids they initialise — the gallery Swiper does.
            $html = preg_replace_callback(
                '#<script\b[^>]*>.*?</script>#is',
                static fn (array $m) => preg_replace('/([\'"#])' . $quoted . '(?![\w-])/', '${1}' . $literal, $m[0]) ?? $m[0],
                $html
            ) ?? $html;

            self::$renderedShortcodeIds[] = $new;
        }

        return $html;
    }

    /**
     * Wraps a rendered cart-button partial in the same form markup the full item
     * layouts (item_simple.php et al.) provide, so the add-to-cart JS submit handler
     * has a `.j2commerce-addtocart-form` ancestor to bind to.
     *
     * @since   6.3.7
     */
    private function wrapCartForm(object $product, string $cartHtml): string
    {
        $productId   = (int) $product->j2commerce_product_id;
        $productType = htmlspecialchars($product->product_type ?? '', ENT_QUOTES, 'UTF-8');
        $action      = htmlspecialchars($product->cart_form_action ?? '', ENT_QUOTES, 'UTF-8');

        self::$cartFormInstanceCounts[$productId] = (self::$cartFormInstanceCounts[$productId] ?? 0) + 1;
        $formId                                   = 'j2commerce-addtocart-form-' . $productId . '-' . self::$cartFormInstanceCounts[$productId];

        return '<form action="' . $action . '" method="post" class="j2commerce-addtocart-form" id="' . $formId . '" '
            . 'data-product_id="' . $productId . '" data-product_type="' . $productType . '" enctype="multipart/form-data">'
            . $cartHtml . '</form>';
    }

    /**
     * Strip `<pre>` / `<code>` wrappers that WYSIWYG editors add around
     * shortcodes. This lets the replaced product HTML render as a block-level
     * element instead of inside a monospace formatted block.
     *
     * Handles both paired `{j2commerce}...{/j2commerce}` and inline
     * `{j2commerce 5|opts}` forms, with optional whitespace/&nbsp; around them.
     *
     * @since  6.0.0
     */
    private function unwrapShortcodes(string $text): string
    {
        $whitespace = '(?:\s|&nbsp;|&#160;)*';
        $shortcode  = '(?:{j2commerce}.*?{\/j2commerce}|{j2commerce\s+[0-9]+(?:\|[^}]*)?})';

        $patterns = [
            // <pre>{shortcode}</pre> with optional attributes and whitespace
            '~<pre\b[^>]*>' . $whitespace . '(' . $shortcode . ')' . $whitespace . '</pre>~is',
            // <code>{shortcode}</code>
            '~<code\b[^>]*>' . $whitespace . '(' . $shortcode . ')' . $whitespace . '</code>~is',
            // <p>{shortcode}</p> — when the shortcode is the only content in
            // its paragraph, unwrapping avoids a <div> inside <p> (invalid HTML)
            '~<p\b[^>]*>' . $whitespace . '(' . $shortcode . ')' . $whitespace . '</p>~is',
        ];

        foreach ($patterns as $pattern) {
            $text = preg_replace($pattern, '$1', $text) ?? $text;
        }

        return $text;
    }

    /** @since 6.0.0 */
    private function parseShortcodes(string $text): array
    {
        $matches = [];

        // Paired form: {j2commerce}ID|opt1|opt2{/j2commerce}
        preg_match_all('/{j2commerce}(.*?){\/j2commerce}/', $text, $paired, PREG_SET_ORDER);
        foreach ($paired as $m) {
            $matches[] = ['raw' => $m[0], 'body' => $m[1]];
        }

        // Inline form: {j2commerce ID|opt1|opt2}
        preg_match_all('/{j2commerce\s+([0-9]+(?:\|[^}]*)?)}/', $text, $inline, PREG_SET_ORDER);
        foreach ($inline as $m) {
            $matches[] = ['raw' => $m[0], 'body' => $m[1]];
        }

        return $matches;
    }

    /**
     * Render the full product detail view through the active subtemplate plugin.
     *
     * Manufactures a Site\View\Product\HtmlView + ProductModel via the component MVC
     * factory, hydrates it with the target product, then dispatches
     * `onJ2CommerceViewProductHtml` so the active subtemplate plugin (app_bootstrap5
     * / app_uikit) renders the detail view using its own subtemplate view_* files.
     *
     * @since   6.0.0
     */
    private function renderProductDetail(int $productId, string $subtemplate, bool $omitDescriptions = false): string
    {
        try {
            $app        = $this->getApplication();
            $mvcFactory = $app->bootComponent('com_j2commerce')->getMVCFactory();

            /** @var \J2Commerce\Component\J2commerce\Site\Model\ProductModel $model */
            $model = $mvcFactory->createModel('Product', 'Site', ['ignore_request' => true]);

            if (!$model) {
                return '';
            }

            $model->setState('product.id', $productId);
            $model->setState('params', $app->getParams());

            $item = $model->getItem();
            if (!$item) {
                return '';
            }

            /** @var \J2Commerce\Component\J2commerce\Site\View\Product\HtmlView $view */
            $view = $mvcFactory->createView('Product', 'Site', 'Html');

            if (!$view) {
                return '';
            }

            $view->setModel($model, true);

            // Seed the view with the same properties Site\View\Product\HtmlView::display()
            // sets before dispatching the event. The subtemplate plugin reads these.
            $params = $this->buildArticleParams();

            if ($subtemplate !== '') {
                // Subtemplate plugins expect short names like 'bootstrap5' in
                // $view->params->get('subtemplate').
                $params->set('subtemplate', SubtemplateHelper::normalize($subtemplate));
            }

            if ($omitDescriptions) {
                $params->set('item_show_sdesc', 0);
                $params->set('item_show_ldesc', 0);
            }

            // `item`, `state`, and `user` are protected on ProductView. Bind a closure
            // to the view class so we can write them without reflection overhead.
            $state    = $model->getState();
            $identity = $app->getIdentity();
            $setter   = \Closure::bind(
                function ($item, $params, $state, $user) {
                    $this->item    = $item;
                    $this->product = $item;
                    $this->params  = $params;
                    $this->state   = $state;
                    $this->user    = $user;
                },
                $view,
                \get_class($view)
            );
            $setter($item, $params, $state, $identity);

            // Same helper the product view uses: subtemplate plugins addResult() their
            // markup and eventWithHtml() joins it into the 'html' argument.
            return (string) J2CommerceHelper::plugin()
                ->eventWithHtml('ViewProductHtml', [null, &$view, $model])
                ->getArgument('html', '');
        } catch (\Throwable $e) {
            Log::add(\sprintf('Shortcode detail render failed for product %d: %s', $productId, $e->getMessage()), Log::ERROR, 'com_j2commerce');

            return '';
        }
    }

    private function isOwnArticleProduct(object $product, object $article): bool
    {
        return ($product->product_source ?? '') === 'com_content'
            && (int) ($article->id ?? 0) > 0
            && (int) ($product->product_source_id ?? 0) === (int) $article->id;
    }

    private function buildDisplayData(object $product, string $option, array $allOptions): array
    {
        $params = $this->buildArticleParams();
        $itemId = $this->resolveItemId();

        return [
            'product'         => $product,
            'params'          => $params,
            'context'         => ProductLayoutService::CONTEXT_ARTICLE,
            'contextBase'     => 'article',
            'contextSub'      => null,
            'contextChain'    => ['article', 'list'],
            'itemId'          => $itemId,
            'columns'         => 1,
            'imageWidth'      => (int) $this->params->get('shortcode_image_width', 300),
            'showImage'       => $this->optionsContainAny($allOptions, ['images', 'gallery', 'mainimage', 'thumbnail', 'mainadditional', 'full', 'card', 'detail']),
            'showTitle'       => $this->optionsContainAny($allOptions, ['title', 'full', 'card', 'detail']),
            'showPrice'       => $this->optionsContainAny($allOptions, ['price', 'saleprice', 'regularprice', 'full', 'card', 'detail']),
            'showCart'        => $this->optionsContainAny($allOptions, ['cart', 'cartonly', 'full', 'card', 'detail']),
            'showQtyField'    => !\in_array('noqty', $allOptions, true),
            'showSku'         => $this->optionsContainAny($allOptions, ['sku', 'full', 'card', 'detail']),
            'showUpc'         => $this->optionsContainAny($allOptions, ['upc', 'full', 'card', 'detail']),
            'showStock'       => $this->optionsContainAny($allOptions, ['stock', 'full', 'card', 'detail']),
            'showDescription' => $this->optionsContainAny($allOptions, ['description', 'desc', 'full', 'card', 'detail']),
            // Mirrors ProductLayoutService::renderProductItem(); item_description.php reads it unguarded.
            'showLongDescription' => (bool) $params->get('list_show_long_desc', 0),
            'showQuickview'       => \in_array('quickview', $allOptions, true),
            'linkTitle'           => true,
            'linkImage'           => true,
            'productLink'         => $this->getArticleLink($product) ?? $product->product_link ?? null,
            'cartText'            => Text::_('COM_J2COMMERCE_ADD_TO_CART'),
            'layoutBasePath'      => '',
            'shortcodeOption'     => $option,
            'priceMode'           => $this->resolvePriceMode($option),
            'imageMode'           => $this->resolveImageMode($option),
            'showOptions'         => true,
            'sourceContext'       => 'article',
        ];
    }

    private function buildArticleParams(): \Joomla\Registry\Registry
    {
        // Clone the real component config (never mutate the shared cached instance)
        // so shortcode-rendered layouts respect admin-configured options such as
        // addtocart_button_class instead of always falling back to layout defaults.
        $params = clone ComponentHelper::getParams('com_j2commerce');
        $params->set('list_no_of_columns', 1);
        $params->set('list_show_image', 1);
        $params->set('list_show_title', 1);
        $params->set('list_show_description', 0);
        $params->set('list_show_product_sku', 0);
        $params->set('list_show_product_upc', 0);
        $params->set('list_show_product_stock', 0);
        $params->set('list_enable_quickview', 0);
        $params->set('list_link_title', 1);
        $params->set('list_image_link_to_product', 1);
        $params->set('list_image_width', (int) $this->params->get('shortcode_image_width', 300));
        $params->set('list_collapsed_options', (int) $this->params->get('shortcode_collapsed_options', 1));

        return $params;
    }

    private function resolveItemId(): int
    {
        try {
            $app  = $this->getApplication();
            $menu = $app->getMenu();

            return $menu ? (int) ($menu->getActive()?->id ?? 0) : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    private function optionsContainAny(array $options, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (\in_array($needle, $options, true)) {
                return true;
            }
        }

        return false;
    }

    private function resolvePriceMode(string $option): ?string
    {
        return match ($option) {
            'saleprice'    => 'sale',
            'regularprice' => 'regular',
            default        => null,
        };
    }

    private function resolveImageMode(string $option): ?string
    {
        return match ($option) {
            'mainimage'      => 'main',
            'thumbnail'      => 'thumb',
            'mainadditional' => 'mainadditional',
            default          => null,
        };
    }

    private function replaceAtPosition(string $haystack, string $needle, string $replacement): string
    {
        $pos = strpos($haystack, $needle);

        if ($pos === false) {
            return $haystack;
        }

        return substr_replace($haystack, $replacement, $pos, \strlen($needle));
    }

    /** @since 6.0.0 */
    private function checkPublishDate(?object $article): bool
    {
        if (!$this->params->get('check_publish_date', 0)) {
            return true;
        }

        if (!$article || !isset($article->publish_up) || !isset($article->publish_down)) {
            return true;
        }

        $db       = $this->getDatabase();
        $nullDate = $db->getNullDate();
        $nowDate  = Factory::getDate('now')->toSql();

        $publishUp   = $article->publish_up;
        $publishDown = $article->publish_down;

        $validUp   = ($publishUp === $nullDate || $publishUp <= $nowDate);
        $validDown = ($publishDown === $nullDate || $publishDown >= $nowDate);

        return $validUp && $validDown;
    }

    /** Render-path lookup: only for viewers whose access levels cover the article and its category. */
    private function getProductBySource(string $source, int $sourceId): ?object
    {
        return $this->canViewArticle($sourceId) ? ProductHelper::getFullProductBySource($source, $sourceId) : null;
    }

    /** com_content lists restricted articles when show_noauth is on, so the view levels are checked here. */
    private function canViewArticle(int $articleId): bool
    {
        if (!isset($this->articleAccess[$articleId])) {
            $db    = $this->getDatabase();
            $query = $db->getQuery(true)
                ->select($db->quoteName(['c.access', 'cat.access'], ['article_access', 'category_access']))
                ->from($db->quoteName('#__content', 'c'))
                ->join('LEFT', $db->quoteName('#__categories', 'cat'), $db->quoteName('cat.id') . ' = ' . $db->quoteName('c.catid'))
                ->where($db->quoteName('c.id') . ' = :id')
                ->bind(':id', $articleId, ParameterType::INTEGER);
            $this->articleAccess[$articleId] = $db->setQuery($query)->loadRow() ?: [];
        }

        $levels = $this->getApplication()->getIdentity()?->getAuthorisedViewLevels() ?? [1];
        $access = $this->articleAccess[$articleId];

        return $access !== [] && \in_array((int) $access[0], $levels, true) && ($access[1] === null || \in_array((int) $access[1], $levels, true));
    }

    /**
     * Get full product by ID using centralized ProductHelper.
     *
     * @since 6.0.0
     * @since 6.0.8 Uses centralized ProductHelper::getFullProduct()
     */
    private function getProductById(int $productId): ?object
    {
        return ProductHelper::getFullProduct($productId);
    }

    /** @since 6.0.0 */
    private function getProductsByIds(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_products'))
            ->whereIn($db->quoteName('j2commerce_product_id'), $ids)
            ->where($db->quoteName('enabled') . ' = 1');

        $db->setQuery($query);

        return $db->loadObjectList() ?: [];
    }

    /** @since 6.0.0 */
    private function getProductVariant(int $productId): ?object
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_variants'))
            ->where($db->quoteName('product_id') . ' = :productId')
            ->where($db->quoteName('is_master') . ' = 1')
            ->bind(':productId', $productId, ParameterType::INTEGER);

        $db->setQuery($query);

        return $db->loadObject() ?: null;
    }

    /** @since 6.0.0 */
    private function getProductImagesData(int $productId, string $imageType): array
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('main_image', 'image_path'),
                $db->quoteName('thumb_image'),
            ])
            ->from($db->quoteName('#__j2commerce_productimages'))
            ->where($db->quoteName('product_id') . ' = :productId')
            ->bind(':productId', $productId, ParameterType::INTEGER)
            ->order($db->quoteName('j2commerce_productimage_id') . ' ASC');

        $db->setQuery($query);
        $images = $db->loadObjectList() ?: [];

        // Filter by type
        $result = [];
        foreach ($images as $index => $image) {
            if ($imageType === 'thumbnail' && !empty($image->thumb_image)) {
                $image->image_path = $image->thumb_image;
                $result[]          = $image;
            } elseif ($imageType === 'main' && $index === 0) {
                $result[] = $image;
            } elseif ($imageType === 'mainadditional') {
                $result[] = $image;
            }
        }

        return $result;
    }

    /** @since 6.0.0 */
    private function getManufacturer(int $manufacturerId): ?object
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('m.j2commerce_manufacturer_id'),
                $db->quoteName('a.company'),
            ])
            ->from($db->quoteName('#__j2commerce_manufacturers', 'm'))
            ->join('LEFT', $db->quoteName('#__j2commerce_addresses', 'a'), $db->quoteName('m.address_id') . ' = ' . $db->quoteName('a.j2commerce_address_id'))
            ->where($db->quoteName('m.j2commerce_manufacturer_id') . ' = :manufacturerId')
            ->bind(':manufacturerId', $manufacturerId, ParameterType::INTEGER);

        $db->setQuery($query);

        return $db->loadObject() ?: null;
    }

    /** @since 6.0.0 */
    private function getArticle(int $articleId): ?object
    {
        if (isset(self::$articleCache[$articleId])) {
            return self::$articleCache[$articleId];
        }

        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select([
                'a.*',
                $db->quoteName('c.title', 'category_title'),
                $db->quoteName('c.alias', 'category_alias'),
                $db->quoteName('c.access', 'category_access'),
            ])
            ->from($db->quoteName('#__content', 'a'))
            ->join('LEFT', $db->quoteName('#__categories', 'c'), $db->quoteName('c.id') . ' = ' . $db->quoteName('a.catid'))
            ->where($db->quoteName('a.id') . ' = :articleId')
            ->bind(':articleId', $articleId, ParameterType::INTEGER);

        $db->setQuery($query);
        $article = $db->loadObject();

        self::$articleCache[$articleId] = $article ?: null;

        return self::$articleCache[$articleId];
    }

    /**
     * Link to the source article for a com_content-sourced product.
     *
     * When a product's detail page is really a com_content article (no J2Commerce
     * "Products" menu item exists), the J2 product route falls back to /component/
     * and can 404. Building the link via the content router instead (article id +
     * category) always resolves, with no J2 menu item required.
     *
     * Returns null when the product has no source article, so callers fall back
     * to the normal J2Commerce product link. Under the "Product page" surface the
     * article redirects to the product, so the product route is returned instead.
     *
     * @since   6.6.5
     */
    private function getArticleLink(object $product): ?string
    {
        if (($product->product_source ?? '') !== 'com_content' || empty($product->product_source_id)) {
            return null;
        }

        $productId = (int) ($product->j2commerce_product_id ?? 0);

        if ($productId > 0 && ComponentHelper::getParams('com_j2commerce')->get('product_surface_mode') === 'product') {
            return Route::_(RouteHelper::getProductRoute(
                $productId,
                $product->alias ?? null,
                (int) ($product->catid ?? 0) ?: null,
                Multilanguage::isEnabled() ? $this->getArticle((int) $product->product_source_id)?->language : null
            ), false);
        }

        $article = $this->getArticle((int) $product->product_source_id);

        if (!$article) {
            return null;
        }

        // xhtml=false: escape() at the call sites handles attribute encoding.
        return Route::_(
            ContentRouteHelper::getArticleRoute(
                $article->id . ':' . $article->alias,
                (int) $article->catid,
                $article->language
            ),
            false
        );
    }

    /**
     * Save product using the behavior system via ProductService.
     *
     * This replaces the previous direct SQL approach with a behavior-based approach
     * that ensures all product types (simple, downloadable, flexivariable, etc.)
     * trigger appropriate lifecycle events and are handled consistently with
     * admin component saves.
     *
     * @param   object  $data  The product data from the article form.
     *
     * @return  bool  True on success, false on failure.
     *
     * @since   6.0.0
     * @since   6.0.11 Refactored to use ProductService with behavior system
     */
    private function saveProduct(object $data): bool
    {
        try {
            // Use ProductService directly (same pattern as ProductController and ProductHelper)
            $productService = new ProductService();

            $data->params = $this->filterAppParams($data->params ?? []);

            // Save the product using the behavior system
            // The ProductService will:
            // 1. Get the appropriate behavior based on product_type
            // 2. Call onBeforeSave to validate/transform data
            // 3. Save the main product record via Table class
            // 4. Call onAfterSave to save related data (variants, options, images, filters)
            $productId = $productService->saveProduct($data);

            if ($productId === false) {
                return false;
            }

            // Update the product ID in data if needed
            $data->j2commerce_product_id = $productId;

            return true;
        } catch (\Throwable $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');

            $this->getApplication()->enqueueMessage(Text::_('COM_J2COMMERCE_ERROR_OCCURRED'), 'error');
            return false;
        }
    }

    /** The posted app params with Joomla's text filters applied to the fields that declare them in the app's product form. */
    private function filterAppParams(mixed $params): array
    {
        $params = json_decode(\is_string($params) ? $params : (string) json_encode($params), true);

        if (!\is_array($params) || !$params) {
            return [];
        }

        $factory = Factory::getContainer()->get(FormFactoryInterface::class);

        // Read from disk rather than from the product form event, which skips disabled apps and runs each app's display code.
        foreach (glob(JPATH_PLUGINS . '/j2commerce/*/forms/*.xml') ?: [] as $file) {
            if (!str_contains((string) file_get_contents($file), self::TEXT_FILTER)) {
                continue;
            }

            // Subforms are cached by a name that includes the control, so each file needs a control of its own.
            $name = 'appfilter_' . basename(\dirname($file, 2)) . '_' . basename($file, '.xml');
            $form = $factory->createForm($name, ['control' => $name]);

            if (!$form->loadFile($file, false)) {
                throw new \RuntimeException('Unreadable app form: ' . $name);
            }

            $params = $this->filterTextFields($form, $params);
        }

        return $params;
    }

    private function filterTextFields(Form $form, array $values): array
    {
        foreach ($form->getFieldset() as $field) {
            $target = &$values;

            foreach (explode('.', ltrim($field->group . '.' . $field->fieldname, '.')) as $key) {
                if (!\is_array($target) || !isset($target[$key])) {
                    unset($target);

                    continue 2;
                }

                $target = &$target[$key];
            }

            if ($field instanceof SubformField) {
                $rows = \is_string($target) ? json_decode($target, true) : $target;

                if (\is_array($rows)) {
                    // A repeatable field can also hold one flat row, so its own level is filtered as a row too.
                    $subForm = $field->loadSubForm();
                    $rows    = $this->filterTextFields($subForm, $rows);

                    if ($field->multiple) {
                        $rows = array_map(fn (mixed $row): mixed => \is_array($row) ? $this->filterTextFields($subForm, $row) : $row, $rows);
                    }

                    $target = \is_string($target) ? json_encode($rows) : $rows;
                }
            } elseif (str_ends_with((string) $field->getAttribute('filter'), self::TEXT_FILTER)) {
                $text = [$target];
                array_walk_recursive($text, static function (mixed &$value): void {
                    $value = \is_string($value) ? ComponentHelper::filterText($value) : $value;
                });
                $target = $text[0];
            }

            unset($target);
        }

        return $values;
    }

    /**
     * Soft-disable products linked to a source by setting enabled=0.
     *
     * @since   6.2.3
     */
    private function disableProductsBySource(string $source, int $sourceId): bool
    {
        try {
            $db    = $this->getDatabase();
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__j2commerce_products'))
                ->set($db->quoteName('enabled') . ' = 0')
                ->where($db->quoteName('product_source') . ' = :source')
                ->where($db->quoteName('product_source_id') . ' = :sourceId')
                ->bind(':source', $source)
                ->bind(':sourceId', $sourceId, ParameterType::INTEGER);
            $db->setQuery($query)->execute();

            return true;
        } catch (\Exception $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');

            $this->getApplication()->enqueueMessage(Text::_('COM_J2COMMERCE_ERROR_OCCURRED'), 'error');
            return false;
        }
    }

    /**
     * Delete products linked to a source using the behavior system.
     *
     * This replaces the previous direct SQL approach with a behavior-based approach
     * that ensures proper cleanup of product-type-specific data (e.g., flexivariable
     * variants, downloadable files, etc.) via the onBeforeDelete behavior event.
     *
     * @param   string  $source    The product source (e.g., 'com_content').
     * @param   int     $sourceId  The source ID (e.g., article ID).
     *
     * @return  bool  True on success, false on failure.
     *
     * @since   6.0.0
     * @since   6.0.11 Refactored to use ProductService with behavior system
     */
    private function deleteProductsBySource(string $source, int $sourceId): bool
    {
        try {
            $db = $this->getDatabase();

            // Find product IDs linked to this source
            $query = $db->getQuery(true)
                ->select($db->quoteName('j2commerce_product_id'))
                ->from($db->quoteName('#__j2commerce_products'))
                ->where($db->quoteName('product_source') . ' = :source')
                ->where($db->quoteName('product_source_id') . ' = :sourceId')
                ->bind(':source', $source)
                ->bind(':sourceId', $sourceId, ParameterType::INTEGER);

            $db->setQuery($query);
            $productIds = $db->loadColumn();

            if (empty($productIds)) {
                return true;
            }

            // Use ProductService directly (same pattern as saveProduct)
            // This ensures onBeforeDelete is called for each product type
            // to properly clean up variants, options, images, etc.
            $productService = new ProductService();

            foreach ($productIds as $productId) {
                $productService->deleteProduct((int) $productId);
            }

            return true;
        } catch (\Exception $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');

            $this->getApplication()->enqueueMessage(Text::_('COM_J2COMMERCE_ERROR_OCCURRED'), 'error');
            return false;
        }
    }

    /** @since 6.0.0 */
    private function formatPrice(float $price): string
    {
        // Get default currency settings
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('currency_symbol'),
                $db->quoteName('currency_position'),
                $db->quoteName('currency_num_decimals'),
                $db->quoteName('currency_decimal'),
                $db->quoteName('currency_thousands'),
            ])
            ->from($db->quoteName('#__j2commerce_currencies'))
            ->where($db->quoteName('enabled') . ' = 1')
            ->order($db->quoteName('j2commerce_currency_id') . ' ASC')
            ->setLimit(1);

        $db->setQuery($query);
        $currency = $db->loadObject();

        if (!$currency) {
            return number_format($price, 2, '.', ',');
        }

        $formattedPrice = number_format(
            $price,
            (int) ($currency->currency_num_decimals ?? 2),
            $currency->currency_decimal ?? '.',
            $currency->currency_thousands ?? ','
        );

        $symbol = $currency->currency_symbol ?? '$';

        if ($currency->currency_position === 'post') {
            return $formattedPrice . $symbol;
        }

        return $symbol . $formattedPrice;
    }

    /** @since 6.0.0 */
    private function escape(string $string): string
    {
        return htmlspecialchars($string, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Price for <option>-Text (plain text, kein HTML).
     *
     * @since   6.0.0
     */
    private function formatOptionPriceInline(array $value): string
    {
        $j2params = ComponentHelper::getParams('com_j2commerce');
        $price    = (float) ($value['product_optionvalue_price'] ?? 0);

        if (!$j2params->get('product_option_price', 1) || $price <= 0) {
            return '';
        }

        $prefix = '';
        if ($j2params->get('product_option_price_prefix', 1)) {
            $prefix = (string) ($value['product_optionvalue_prefix'] ?? '+');
        }

        return ' (' . $prefix . $this->formatPrice($price) . ')';
    }

    /**
     * Price-HTML for Radio/Checkbox-Labels with <span>.
     *
     * @since   6.0.0
     */
    private function formatOptionPriceLabel(array $value): string
    {
        $j2params = ComponentHelper::getParams('com_j2commerce');
        $price    = (float) ($value['product_optionvalue_price'] ?? 0);

        if (!$j2params->get('product_option_price', 1) || $price <= 0) {
            return '';
        }

        $prefix = (string) ($value['product_optionvalue_prefix'] ?? '+');

        return ' ' . $this->escape($prefix)
            . ' <span class="j2commerce-product-price">'
            . $this->formatPrice($price)
            . '</span>';
    }
}
