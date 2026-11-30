<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Administrator\View\Dashboard;

\defined('_JEXEC') or die;

use J2Commerce\Component\J2commerce\Administrator\Helper\ConfigHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\CoreTemplateSyncHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\CurrencyHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\LanguageRepairHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\MenuHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OnboardingHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\SampleDataHelper;
use J2Commerce\Component\J2commerce\Administrator\Model\AnalyticsModel;
use J2Commerce\Component\J2commerce\Administrator\Model\DashboardModel;
use J2Commerce\Component\J2commerce\Administrator\SetupGuide\SetupGuideHelper;
use J2Commerce\Component\J2commerce\Administrator\View\AdminAssetsTrait;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Toolbar\ToolbarHelper;

class HtmlView extends BaseHtmlView
{
    use AdminAssetsTrait;

    public string $navbar      = '';
    public int $productsCount  = 0;
    public int $ordersCount    = 0;
    public int $customersCount = 0;
    public array $recentOrders = [];
    public array $liveUsers    = [];

    // Analytics KPIs (date-filtered)
    public float $totalRevenue      = 0.0;
    public int $orderCount          = 0;
    public int $excludedOrderCount  = 0;
    public float $conversionRate    = 0.0;
    public int $totalSessions       = 0;
    public array $revenueByDay      = [];
    public array $previousPeriod    = [];
    public string $fromDate         = '';
    public string $toDate           = '';
    public string $currencySymbol   = '';
    public string $currencyPosition = 'pre';
    public string $formattedRevenue = '';

    // Sales tabs (all-time)
    public array $monthlySales = [];
    public array $yearlySales  = [];

    /** Whether to build the trading figures at all; the template hides their blocks when false. */
    public bool $canViewReports = false;

    // Plugin quick icons
    public array $pluginQuickIcons = [];

    // Plugin dashboard messages (independent of quick icons)
    public array $dashboardMessages = [];

    // Onboarding wizard
    public bool $showOnboarding = false;

    public bool $wizardDisabled = false;

    public bool $showSetupGuide = false;

    // Sample data state
    public bool $hasProducts   = false;
    public bool $hasSampleData = false;

    public function display($tpl = null): void
    {
        $this->loadAdminAssets();
        $this->navbar         = $this->getNavbar();
        $this->canViewReports = J2CommerceHelper::canAccess('j2commerce.viewreports');

        // Register Chart.js and dashboard JS
        $wa = $this->getDocument()->getWebAssetManager();

        if ($this->canViewReports) {
            $wa->registerAndUseScript('chartjs', 'media/com_j2commerce/vendor/chartjs/js/chart.umd.min.js', [], ['defer' => true]);
            $wa->registerAndUseScript('com_j2commerce.dashboard', 'media/com_j2commerce/js/administrator/dashboard.js', [], ['defer' => true], ['chartjs']);
        }

        $wa->registerAndUseScript('com_j2commerce.liveusers', 'media/com_j2commerce/js/administrator/liveusers.js', [], ['defer' => true]);

        // Default date range: last 30 days in store timezone
        $tz      = Factory::getApplication()->getConfig()->get('offset', 'UTC');
        $storeTz = new \DateTimeZone($tz);
        $utcTz   = new \DateTimeZone('UTC');
        $now     = new \DateTimeImmutable('now', $storeTz);

        $this->toDate   = $now->format('Y-m-d');
        $this->fromDate = $now->modify('-29 days')->format('Y-m-d');

        // Convert store-local day boundaries to UTC for SQL queries
        $fromLocal    = new \DateTimeImmutable($this->fromDate . ' 00:00:00', $storeTz);
        $toLocal      = new \DateTimeImmutable($this->toDate . ' 23:59:59', $storeTz);
        $fromDateTime = $fromLocal->setTimezone($utcTz)->format('Y-m-d H:i:s');
        $toDateTime   = $toLocal->setTimezone($utcTz)->format('Y-m-d H:i:s');

        /** @var DashboardModel $model */
        $model = $this->getModel();

        $this->productsCount  = $model->getProductsCount();
        $this->ordersCount    = $model->getOrdersCount();
        $this->customersCount = $model->getCustomersCount();
        $this->recentOrders   = $model->getRecentOrders(5);
        $this->liveUsers      = $model->getLiveUsers();

        // Sample data state
        $db                = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
        $productCheckQuery = $db->getQuery(true)
            ->select('1')
            ->from($db->quoteName('#__j2commerce_products'))
            ->where($db->quoteName('enabled') . ' = 1');
        $db->setQuery($productCheckQuery, 0, 1);
        $this->hasProducts   = (bool) $db->loadResult();
        $this->hasSampleData = (new SampleDataHelper($db))->isLoaded();

        if ($this->canViewReports) {
            // All-time sales data for tabs
            $this->monthlySales = $model->getMonthlySales();
            $this->yearlySales  = $model->getYearlySales();

            // Date-filtered KPIs from AnalyticsModel
            $analyticsModel = Factory::getApplication()->bootComponent('com_j2commerce')
                ->getMVCFactory()->createModel('Analytics', 'Administrator', ['ignore_request' => true]);

            if ($analyticsModel) {
                $this->totalRevenue       = $analyticsModel->getTotalRevenue($fromDateTime, $toDateTime);
                $this->orderCount         = $analyticsModel->getOrderCount($fromDateTime, $toDateTime);
                $this->excludedOrderCount = $analyticsModel->getExcludedOrderCount($fromDateTime, $toDateTime);
                $this->revenueByDay       = $analyticsModel->getRevenueByDay($fromDateTime, $toDateTime);
                $this->previousPeriod     = $analyticsModel->getPreviousPeriodData($fromDateTime, $toDateTime);

                $breakdown            = $analyticsModel->getConversionBreakdown($fromDateTime, $toDateTime);
                $this->conversionRate = (float) ($breakdown['overallRate'] ?? 0.0);
                $this->totalSessions  = (int) ($breakdown['totalSessions'] ?? 0);
            }
        }

        // Currency formatting
        $this->currencySymbol   = CurrencyHelper::getSymbol();
        $this->currencyPosition = CurrencyHelper::getSymbolPosition();
        $this->formattedRevenue = CurrencyHelper::format($this->totalRevenue);

        $params     = ComponentHelper::getParams('com_j2commerce');
        $dateFormat = $params->get('date_format', 'Y-m-d');

        // Pass data to JavaScript
        if ($this->canViewReports) {
            $this->getDocument()->addScriptOptions('com_j2commerce.dashboard', [
                'totalRevenue'     => $this->totalRevenue,
                'orderCount'       => $this->orderCount,
                'conversionRate'   => $this->conversionRate,
                'totalSessions'    => $this->totalSessions,
                'revenueByDay'     => $this->revenueByDay,
                'previousPeriod'   => $this->previousPeriod,
                'monthlySales'     => $this->monthlySales,
                'yearlySales'      => $this->yearlySales,
                'from'             => $this->fromDate,
                'to'               => $this->toDate,
                'ajaxUrl'          => 'index.php?option=com_j2commerce&task=dashboard.getData&format=json',
                'currencySymbol'   => $this->currencySymbol,
                'currencyPosition' => $this->currencyPosition,
                'dateFormat'       => $dateFormat,
                'formattedRevenue' => $this->formattedRevenue,
                'storeTimezone'    => $tz,
            ]);
        }

        // Plugin dashboard tabs (DashboardMainTabContent/DashboardSideTabContent) are
        // dispatched by tmpl/dashboard/default.php inside the open uitab.startTabSet —
        // uitab.addTab reads static state that startTabSet must have registered first.

        // Collect plugin quick icons
        $quickIconEvent = J2CommerceHelper::plugin()->event('GetQuickIcons', ['context' => 'j2commerce_dashboard']);
        $rawIcons       = $quickIconEvent->getArgument('result', []);

        $this->pluginQuickIcons = [];

        foreach ((is_iterable($rawIcons) ? $rawIcons : []) as $entry) {
            $entry = self::normalisePluginEntry($entry, ['text' => ['name', 'title'], 'image' => ['icon']], 'j2commerce-plugin-icon');

            if ($entry === null) {
                continue;
            }

            // The quick-icon layout escapes these values; the link schemes are checked here.
            unset($entry['onclick']);
            $entry['link'] = self::allowedLink((string) ($entry['link'] ?? ''));

            if ($entry['link'] === '') {
                continue;
            }

            // ajaxurl feeds the layout's data-url; ajaxUrl feeds the dashboard script's fetch.
            foreach (['linkadd', 'ajaxurl', 'ajaxUrl'] as $key) {
                if (isset($entry[$key])) {
                    $entry[$key] = self::allowedLink((string) $entry[$key]);

                    if ($entry[$key] === '') {
                        unset($entry[$key]);
                    }
                }
            }

            if (isset($entry['access']) && \is_array($entry['access'])) {
                $user = Factory::getApplication()->getIdentity();

                // Take each pair of permission, context values.
                for ($i = 0, $n = \count($entry['access']); $i < $n; $i += 2) {
                    if (!$user->authorise($entry['access'][$i], $entry['access'][$i + 1] ?? '')) {
                        continue 2; // Skip this icon if access check fails
                    }
                }
            }

            $this->pluginQuickIcons[] = $entry;
        }

        if (!empty($this->pluginQuickIcons)) {
            $this->getDocument()->addScriptOptions('com_j2commerce.quickicons', [
                'ajaxIcons' => array_filter(
                    array_column($this->pluginQuickIcons, 'ajaxUrl', 'id'),
                    fn ($url) => !empty($url)
                ),
            ]);
        }

        // Collect dashboard messages from plugins (independent of quick icons)
        $msgEvent    = J2CommerceHelper::plugin()->event('GetDashboardMessages', ['context' => 'j2commerce_dashboard']);
        $rawMessages = $msgEvent->getArgument('result', []);

        $this->dashboardMessages = [];

        foreach ((is_iterable($rawMessages) ? $rawMessages : []) as $msg) {
            $msg = self::normalisePluginEntry($msg, ['text' => ['message']], 'j2commerce-plugin-message');

            if ($msg === null) {
                continue;
            }

            // The layout emits alert-<type>, and Bootstrap has no alert-error.
            if (($msg['type'] ?? '') === 'error') {
                $msg['type'] = 'danger';
            }

            // The layout renders `text` and `link` unescaped so core strings can carry markup.
            // A plugin's values are not core strings, so they are escaped at this boundary
            // instead — escaping in the layout would strip the markup core relies on.
            // Never double-encode: Route::_() already returns `&` as `&amp;`, and re-encoding
            // it to `&amp;amp;` renames every parameter after the first to `amp;<name>`.
            $msg['text'] = htmlspecialchars((string) $msg['text'], ENT_QUOTES, 'UTF-8', false);

            if (isset($msg['link'])) {
                // Encoding is not scheme validation, and this is the boundary a plugin's values
                // are declared safe at — a half-boundary is the kind that gets relied on.
                $msg['link'] = htmlspecialchars(self::allowedLink((string) $msg['link']), ENT_QUOTES, 'UTF-8', false);
            }

            $this->dashboardMessages[] = $msg;
        }

        // Joomla skips an extension's strings for any locale whose core pack was not yet installed,
        // so a language pack added after J2Commerce leaves those locales in English until repaired.
        $missingLocales = $this->getCurrentUser()->authorise('core.admin', 'com_j2commerce')
            ? LanguageRepairHelper::getMissingLocales()
            : [];

        if ($missingLocales !== []) {
            $this->dashboardMessages[] = [
                // The id carries the gap itself, so dismissing it never hides a later language pack.
                'id'   => 'com_j2commerce_language_gap_' . md5(implode(',', $missingLocales)),
                'text' => Text::sprintf(
                    'COM_J2COMMERCE_DASHBOARD_LANGUAGE_GAP',
                    $this->escape(implode(', ', $missingLocales))
                ),
                'type'        => 'info',
                'icon'        => 'fa-solid fa-language',
                'dismissible' => 'forever',
                'link'        => Route::_(
                    'index.php?option=com_j2commerce&task=dashboard.repairLanguages&' . Session::getFormToken() . '=1'
                ),
                'linkText' => Text::_('COM_J2COMMERCE_DASHBOARD_LANGUAGE_REPAIR'),
                'priority' => 50,
            ];
        }

        // A DB-stored template body is never rewritten by an update, so the shipped email and
        // print presets can move ahead of what a store actually sends. Sync Core Templates is
        // the action that closes that gap, and nothing else tells the merchant to run it.
        // Each half has its own Sync button on its own screen, so each gets its own message:
        // one notice covering both counts outlives the sync the merchant just ran.
        if ($this->getCurrentUser()->authorise('core.edit', 'com_j2commerce')) {
            $outdatedTemplates = (new CoreTemplateSyncHelper())->countTemplatesWithOutdatedLogo();

            if ($outdatedTemplates['email'] > 0) {
                $this->dashboardMessages[] = [
                    'id'          => 'com_j2commerce_core_email_templates_logo',
                    'text'        => Text::_('COM_J2COMMERCE_DASHBOARD_EMAIL_TEMPLATES_OUTDATED'),
                    'type'        => 'warning',
                    'icon'        => 'fa-solid fa-envelope-open-text',
                    'dismissible' => 'session',
                    'link'        => Route::_('index.php?option=com_j2commerce&view=emailtemplates'),
                    'linkText'    => Text::_('COM_J2COMMERCE_DASHBOARD_EMAIL_TEMPLATES_REVIEW'),
                    'priority'    => 40,
                ];
            }

            if ($outdatedTemplates['invoice'] > 0) {
                $this->dashboardMessages[] = [
                    'id'          => 'com_j2commerce_core_print_templates_logo',
                    'text'        => Text::_('COM_J2COMMERCE_DASHBOARD_PRINT_TEMPLATES_OUTDATED'),
                    'type'        => 'warning',
                    'icon'        => 'fa-solid fa-file-invoice',
                    'dismissible' => 'session',
                    'link'        => Route::_('index.php?option=com_j2commerce&view=invoicetemplates'),
                    'linkText'    => Text::_('COM_J2COMMERCE_INVOICETEMPLATES'),
                    'priority'    => 41,
                ];
            }
        }

        usort($this->dashboardMessages, fn ($a, $b) => ($a['priority'] ?? 500) <=> ($b['priority'] ?? 500));

        // Registered here rather than beside the charts: the notices carry their own gates,
        // none of which is j2commerce.viewreports, so an admin without that permission was
        // served the markup with no script behind it.
        if (!empty($this->dashboardMessages)) {
            $wa->registerAndUseScript('com_j2commerce.vendor.swiper', 'media/com_j2commerce/vendor/swiper/js/swiper-bundle.min.js', [], ['defer' => true]);
            $wa->registerAndUseStyle('com_j2commerce.vendor.swiper.css', 'media/com_j2commerce/vendor/swiper/css/swiper-bundle.min.css');
            $wa->registerAndUseScript('com_j2commerce.dashboard.messages', 'media/com_j2commerce/js/administrator/dashboard-messages.js', [], ['defer' => true], ['com_j2commerce.vendor.swiper']);
        }

        Text::script('COM_J2COMMERCE_DASHBOARD_SAMPLEDATA_LOADED');
        Text::script('COM_J2COMMERCE_DASHBOARD_SAMPLEDATA_REMOVED');
        Text::script('COM_J2COMMERCE_DASHBOARD_SAMPLEDATA_CONFIRM_REMOVE');
        Text::script('COM_J2COMMERCE_LOADING');

        // Sample data AJAX handlers
        $wa->addInlineScript(<<<'JS'
document.addEventListener('DOMContentLoaded', function () {
    const loadBtn   = document.getElementById('j2c-load-sampledata');
    const removeBtn = document.getElementById('j2c-remove-sampledata');
    const tokenEl   = document.getElementById('dashboard-token');

    if (!tokenEl) return;

    function getToken() {
        return tokenEl.value || '';
    }

    function reloadPage() {
        window.location.href = window.location.pathname + '?option=com_j2commerce&view=dashboard';
    }

    if (loadBtn) {
        loadBtn.addEventListener('click', async function () {
            loadBtn.disabled = true;
            const spinner = document.createElement('span');
            spinner.className = 'spinner-border spinner-border-sm me-1';
            spinner.setAttribute('role', 'status');
            loadBtn.prepend(spinner);

            const fd = new FormData();
            fd.append(getToken(), '1');

            try {
                const res  = await fetch('index.php?option=com_j2commerce&task=dashboard.loadSampleData&format=json', { method: 'POST', body: fd });
                const json = await res.json();
                if (json.success) {
                    Joomla.renderMessages({ success: [Joomla.Text._('COM_J2COMMERCE_DASHBOARD_SAMPLEDATA_LOADED')] });
                    reloadPage();
                } else {
                    Joomla.renderMessages({ error: [json.message || Joomla.Text._('COM_J2COMMERCE_LOADING')] });
                    loadBtn.disabled = false;
                    spinner.remove();
                }
            } catch {
                loadBtn.disabled = false;
                spinner.remove();
            }
        });
    }

    if (removeBtn) {
        removeBtn.addEventListener('click', async function () {
            if (!window.confirm(Joomla.Text._('COM_J2COMMERCE_DASHBOARD_SAMPLEDATA_CONFIRM_REMOVE'))) return;

            removeBtn.disabled = true;
            const spinner = document.createElement('span');
            spinner.className = 'spinner-border spinner-border-sm me-1';
            spinner.setAttribute('role', 'status');
            removeBtn.prepend(spinner);

            const fd = new FormData();
            fd.append(getToken(), '1');

            try {
                const res  = await fetch('index.php?option=com_j2commerce&task=dashboard.removeSampleData&format=json', { method: 'POST', body: fd });
                const json = await res.json();
                if (json.success) {
                    Joomla.renderMessages({ success: [Joomla.Text._('COM_J2COMMERCE_DASHBOARD_SAMPLEDATA_REMOVED')] });
                    reloadPage();
                } else {
                    Joomla.renderMessages({ error: [json.message || Joomla.Text._('COM_J2COMMERCE_LOADING')] });
                    removeBtn.disabled = false;
                    spinner.remove();
                }
            } catch {
                removeBtn.disabled = false;
                spinner.remove();
            }
        });
    }
});
JS);

        Text::script('COM_J2COMMERCE_LIVE_USERS_JUST_NOW');
        Text::script('COM_J2COMMERCE_LIVE_USERS_MINUTES_AGO');
        Text::script('COM_J2COMMERCE_ANALYTICS_NO_DATA');
        Text::script('COM_J2COMMERCE_DASHBOARD_DATA_BASED_ON');
        Text::script('COM_J2COMMERCE_DASHBOARD_DAY');
        Text::script('COM_J2COMMERCE_DASHBOARD_DAYS');
        Text::script('COM_J2COMMERCE_ANALYTICS_N_ORDERS_EXCLUDED');
        Text::script('COM_J2COMMERCE_ANALYTICS_N_ORDERS_EXCLUDED_1');
        Text::script('COM_J2COMMERCE_DASHBOARD_MSG_DISMISS_SESSION');
        Text::script('COM_J2COMMERCE_DASHBOARD_MSG_DISMISS_FOREVER');
        Text::script('COM_J2COMMERCE_LOADING');

        // Category Wizard — always register so the modal is available from setup guide and dashboard
        HTMLHelper::_('bootstrap.modal', '#j2commerceCategoryWizardModal');
        $wa->registerAndUseScript('com_j2commerce.modal-coordinator', 'media/com_j2commerce/js/administrator/modal-coordinator.js', [], ['defer' => true]);
        $wa->usePreset('choicesjs');
        $wa->registerAndUseScript('com_j2commerce.category-wizard', 'media/com_j2commerce/js/administrator/category-wizard.js', [], ['defer' => true], ['com_j2commerce.modal-coordinator']);
        $wa->registerAndUseStyle('com_j2commerce.category-wizard.css', 'media/com_j2commerce/css/administrator/category-wizard.css');

        Text::script('COM_J2COMMERCE_WIZARD_ERR_PRODUCT_NAME_REQUIRED');
        Text::script('COM_J2COMMERCE_WIZARD_ERR_CATEGORY_NAMES_REQUIRED');
        Text::script('COM_J2COMMERCE_WIZARD_ERR_OPTION_TITLE_REQUIRED');
        Text::script('COM_J2COMMERCE_WIZARD_ERR_OPTION_VALUES_REQUIRED');
        Text::script('COM_J2COMMERCE_WIZARD_ERR_CREATION_FAILED');
        Text::script('COM_J2COMMERCE_WIZARD_STEP_OF');
        Text::script('COM_J2COMMERCE_WIZARD_OPTION_TITLE_PLACEHOLDER');
        Text::script('COM_J2COMMERCE_WIZARD_OPTION_VALUE_PLACEHOLDER');
        Text::script('COM_J2COMMERCE_WIZARD_ADD_VALUE');
        Text::script('COM_J2COMMERCE_WIZARD_REMOVE_VALUE');
        Text::script('COM_J2COMMERCE_WIZARD_REMOVE_OPTION');
        Text::script('COM_J2COMMERCE_WIZARD_CATEGORY_NAME');
        Text::script('COM_J2COMMERCE_WIZARD_CATEGORY_NAMES');
        Text::script('COM_J2COMMERCE_WIZARD_CATEGORY_NAME_PLACEHOLDER');
        Text::script('COM_J2COMMERCE_WIZARD_CATEGORY_10_PLUS_NOTE');
        Text::script('COM_J2COMMERCE_WIZARD_SUCCESS_EDIT_PRODUCT');
        Text::script('COM_J2COMMERCE_WIZARD_SUCCESS_EDIT_VARIANTS');
        Text::script('COM_J2COMMERCE_WIZARD_SUCCESS_VARIANTS_NOTE');
        Text::script('COM_J2COMMERCE_WIZARD_SUCCESS_ADD_PRODUCTS');
        Text::script('COM_J2COMMERCE_WIZARD_SUCCESS_MANAGE_CATEGORIES');
        Text::script('COM_J2COMMERCE_WIZARD_SUCCESS_VIEW_STORE');
        Text::script('COM_J2COMMERCE_WIZARD_SUCCESS_NEXT_STEPS');
        Text::script('COM_J2COMMERCE_WIZARD_SUCCESS_SINGLE_CATEGORY');
        Text::script('COM_J2COMMERCE_WIZARD_SUCCESS_PRODUCT_CREATED');
        Text::script('COM_J2COMMERCE_WIZARD_SUCCESS_MENU_ITEM');
        Text::script('COM_J2COMMERCE_WIZARD_SUCCESS_ROOT_CATEGORY');
        Text::script('COM_J2COMMERCE_WIZARD_SUCCESS_SUBCATEGORIES');
        Text::script('COM_J2COMMERCE_WIZARD_SUCCESS_MENU_ITEMS');
        Text::script('COM_J2COMMERCE_WIZARD_CONFIRM_SUMMARY_SHOP_CATEGORY');
        Text::script('COM_J2COMMERCE_WIZARD_CONFIRM_SUMMARY_ARTICLE');
        Text::script('COM_J2COMMERCE_WIZARD_CONFIRM_SUMMARY_PRODUCT');
        Text::script('COM_J2COMMERCE_WIZARD_CONFIRM_SUMMARY_OPTIONS');
        Text::script('COM_J2COMMERCE_WIZARD_CONFIRM_SUMMARY_MENU_SINGLE');
        Text::script('COM_J2COMMERCE_WIZARD_CONFIRM_SUMMARY_ROOT_CATEGORY');
        Text::script('COM_J2COMMERCE_WIZARD_CONFIRM_SUMMARY_SUBCATEGORIES');
        Text::script('COM_J2COMMERCE_WIZARD_CONFIRM_SUMMARY_MENU_MULTI');
        Text::script('COM_J2COMMERCE_WIZARD_CONFIRM_SUMMARY_EXISTING_CATEGORIES');
        Text::script('COM_J2COMMERCE_WIZARD_CATEGORY_SELECT_EMPTY');
        Text::script('COM_J2COMMERCE_WIZARD_CATEGORY_SELECT_PLACEHOLDER');
        Text::script('COM_J2COMMERCE_WIZARD_ERR_SELECT_CATEGORIES');
        Text::script('COM_J2COMMERCE_ERR_GENERIC');

        // Joomla core strings for Choices.js select in the category wizard
        Text::script('JGLOBAL_TYPE_OR_SELECT_SOME_OPTIONS');
        Text::script('JGLOBAL_SELECT_NO_RESULTS_MATCH');

        // Disable Setup Wizard switches off the onboarding modal and the Setup Guide panel alike.
        $this->wizardDisabled = (int) ConfigHelper::get('disable_setup_wizard', 0) === 1;
        $this->showSetupGuide = !$this->wizardDisabled && !SetupGuideHelper::isComplete();

        if ($this->showSetupGuide) {
            HTMLHelper::_('bootstrap.offcanvas', '#j2commerce-setup-guide');
            $wa->registerAndUseScript('com_j2commerce.dom', 'media/com_j2commerce/js/site/j2commerce-dom.js', [], ['defer' => true]);
            $wa->registerAndUseScript('com_j2commerce.setup-guide', 'media/com_j2commerce/js/administrator/setup-guide.js', [], ['defer' => true], ['com_j2commerce.modal-coordinator', 'com_j2commerce.dom']);
            $wa->registerAndUseStyle('com_j2commerce.setup-guide.css', 'media/com_j2commerce/css/administrator/setup-guide.css');
            $this->getDocument()->addScriptOptions('com_j2commerce.setupGuide', [
                'isRtl' => Factory::getApplication()->getLanguage()->isRtl(),
            ]);
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_PROGRESS');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_ALL_COMPLETE');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_ALL_COMPLETE_DESC');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_DISMISS');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_ACTION_ENABLE');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_ACTION_CREATE');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_ACTION_CREATE_TASK');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_ACTION_ENABLE_TASK');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_ACTION_PUBLISH');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_ACTION_CONFIGURE');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_START_GUIDED_TOUR');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_PARAM_SAVED');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_CHECK_DOWNLOAD_ID_PLACEHOLDER');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_CHECK_DOWNLOAD_ID_SAVE');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_CHECK_DOWNLOAD_ID_CLEAR');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_ACTION_WIZARD');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_STATUS_PASS');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_STATUS_FAIL');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_STATUS_WARNING');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_STATUS_DISMISSED');
            Text::script('COM_J2COMMERCE_SETUP_GUIDE_N_OF_M_PASSED');
        }

        // Onboarding wizard — show on first visit or when re-run requested
        $onboardingComplete = (int) ConfigHelper::get('onboarding_complete', 0);

        $rerunOnboarding = !$this->wizardDisabled && Factory::getApplication()->getInput()->getInt('rerun_onboarding', 0) === 1;

        if ($rerunOnboarding) {
            OnboardingHelper::persistConfig(['onboarding_complete' => '0', 'onboarding_last_step' => '0']);
            $onboardingComplete = 0;
        }

        // A store that already has products only sees the wizard when it is re-run from the Setup Guide.
        if (!$this->wizardDisabled && $onboardingComplete === 0 && ($rerunOnboarding || $this->productsCount === 0)) {
            $this->showOnboarding = true;

            // Init Bootstrap modal JS — MUST be called before parent::display()
            HTMLHelper::_('bootstrap.modal', '#j2commerceOnboardingModal', [
                'backdrop' => 'static',
                'keyboard' => false,
            ]);

            $wa->registerAndUseScript('com_j2commerce.onboarding', 'media/com_j2commerce/js/administrator/onboarding.js', [], ['defer' => true], ['com_j2commerce.modal-coordinator']);
            $wa->registerAndUseStyle('com_j2commerce.onboarding.css', 'media/com_j2commerce/css/administrator/onboarding.css');

            // Build JS options for onboarding (replaces inline <script> in template)
            $db = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

            $currencyQuery = $db->getQuery(true)
                ->select([$db->quoteName('currency_code'), $db->quoteName('currency_symbol'), $db->quoteName('currency_position')])
                ->from($db->quoteName('#__j2commerce_currencies'))
                ->where($db->quoteName('enabled') . ' = 1');
            $currencyRows = $db->setQuery($currencyQuery)->loadObjectList();

            $currencyMeta = [];

            foreach ($currencyRows as $cr) {
                $currencyMeta[$cr->currency_code] = ['symbol' => $cr->currency_symbol, 'position' => $cr->currency_position];
            }

            $weightQuery = $db->getQuery(true)
                ->select([$db->quoteName('j2commerce_weight_id', 'id'), $db->quoteName('weight_title', 'title')])
                ->from($db->quoteName('#__j2commerce_weights'))
                ->where($db->quoteName('enabled') . ' = 1');
            $weightRows = $db->setQuery($weightQuery)->loadObjectList('id');

            $lengthQuery = $db->getQuery(true)
                ->select([$db->quoteName('j2commerce_length_id', 'id'), $db->quoteName('length_title', 'title')])
                ->from($db->quoteName('#__j2commerce_lengths'))
                ->where($db->quoteName('enabled') . ' = 1');
            $lengthRows = $db->setQuery($lengthQuery)->loadObjectList('id');

            $countryDefaults = [];
            $mappedCountries = [223, 222, 38, 13, 101, 14, 21, 33, 53, 55, 56, 57, 67, 72, 73, 81, 84, 97, 103, 105, 117, 123, 124, 132, 150, 170, 171, 175, 189, 190, 195, 203];

            foreach ($mappedCountries as $cid) {
                $def                   = OnboardingHelper::getCountryDefaults($cid);
                $countryDefaults[$cid] = [
                    'currency'    => $def['currency'],
                    'weight_id'   => $def['weight_id'],
                    'weight_name' => $weightRows[$def['weight_id']]->title ?? '',
                    'length_id'   => $def['length_id'],
                    'length_name' => $lengthRows[$def['length_id']]->title ?? '',
                ];
            }

            $resumeStep  = OnboardingHelper::getResumeStep();
            $savedZoneId = (int) ConfigHelper::get('zone_id', 0);

            $this->getDocument()->addScriptOptions('com_j2commerce.onboarding', [
                'currencyMeta'    => $currencyMeta,
                'countryDefaults' => $countryDefaults,
                'zoneAjaxUrl'     => 'index.php?option=com_j2commerce&task=ajax.getZones&response=json',
                'resumeStep'      => $resumeStep,
                'savedZoneId'     => $savedZoneId,
                'hasProducts'     => $this->productsCount > 0,
            ]);

            Text::script('COM_J2COMMERCE_ONBOARDING_BTN_CONTINUE');
            Text::script('COM_J2COMMERCE_ONBOARDING_BTN_FINISH');
            Text::script('COM_J2COMMERCE_ONBOARDING_DISMISS_CONFIRM');
            Text::script('COM_J2COMMERCE_ONBOARDING_ERR_REQUIRED');
            Text::script('COM_J2COMMERCE_ONBOARDING_ERR_NETWORK');
            Text::script('COM_J2COMMERCE_ONBOARDING_ERR_SAVE');
            Text::script('COM_J2COMMERCE_ONBOARDING_MEASUREMENTS_SYNCED');
            Text::script('COM_J2COMMERCE_ONBOARDING_TAX_CREATED');
            Text::script('COM_J2COMMERCE_ONBOARDING_TAX_SKIPPED');
            Text::script('COM_J2COMMERCE_ONBOARDING_LANG_INSTALLING');
            Text::script('COM_J2COMMERCE_ONBOARDING_LANG_SUCCESS');
            Text::script('COM_J2COMMERCE_ONBOARDING_LANG_RELOGIN');
            Text::script('COM_J2COMMERCE_ONBOARDING_READY_SUMMARY_STORE');
            Text::script('COM_J2COMMERCE_ONBOARDING_READY_SUMMARY_CURRENCY');
            Text::script('COM_J2COMMERCE_ONBOARDING_READY_SUMMARY_MEASUREMENTS');
            Text::script('COM_J2COMMERCE_ONBOARDING_READY_SUMMARY_TAX');
            Text::script('COM_J2COMMERCE_ONBOARDING_READY_SUMMARY_PRODUCTS');
            Text::script('COM_J2COMMERCE_ONBOARDING_READY_SUMMARY_NOT_CONFIGURED');
            Text::script('COM_J2COMMERCE_ONBOARDING_READY_SUMMARY_NOT_SELECTED');
            Text::script('COM_J2COMMERCE_ONBOARDING_DEFAULTS_PREVIEW');
            Text::script('COM_J2COMMERCE_ONBOARDING_DEFAULTS_PREVIEW_CURRENCY');
            Text::script('COM_J2COMMERCE_ONBOARDING_READY_SUMMARY_SHIPPING');
            Text::script('COM_J2COMMERCE_ONBOARDING_READY_SUMMARY_PAYMENT');
            Text::script('COM_J2COMMERCE_ONBOARDING_SHIPPING_NOT_REQUIRED');
            Text::script('COM_J2COMMERCE_ONBOARDING_SHIPPING_CALCULATED_LATER');
            Text::script('COM_J2COMMERCE_ONBOARDING_PAYMENT_NOT_CONFIGURED');
            Text::script('COM_J2COMMERCE_ONBOARDING_PAYMENT_NONE_WARNING');
            Text::script('COM_J2COMMERCE_ONBOARDING_FREE_SHIPPING_QUESTION');
            Text::script('COM_J2COMMERCE_ONBOARDING_SHIPPING_TYPE_QUESTION');
            Text::script('COM_J2COMMERCE_ONBOARDING_SHIPPING_ADD_RATE');
            Text::script('COM_J2COMMERCE_ONBOARDING_SHIPPING_REMOVE_RATE');
            Text::script('COM_J2COMMERCE_ONBOARDING_SHIPPING_METHOD_NAME_DEFAULT');
            Text::script('COM_J2COMMERCE_ONBOARDING_PAYMENT_SELECT');
            Text::script('COM_J2COMMERCE_ONBOARDING_PAYPAL_HELP_TEXT');
            Text::script('COM_J2COMMERCE_ONBOARDING_PAYPAL_HELP_LINK');
            Text::script('COM_J2COMMERCE_ONBOARDING_SAMPLEDATA_LOAD');
            Text::script('COM_J2COMMERCE_ONBOARDING_SAMPLEDATA_SKIP');
        }

        $this->addToolbar();
        parent::display($tpl);
    }

    // Browsers read a backslash as a slash and drop tabs and newlines, so a link holding
    // either, or any control character or space, is refused before the prefix check.
    private static function allowedLink(string $link): string
    {
        if (preg_match('/[\x00-\x20\x7F\\\\]/', $link) === 1) {
            return '';
        }

        $allowed = str_starts_with($link, 'index.php')
            || (str_starts_with($link, '/') && !str_starts_with($link, '//'))
            || str_starts_with($link, '#')
            || str_starts_with($link, 'http://')
            || str_starts_with($link, 'https://');

        return $allowed ? $link : '';
    }

    /**
     * Plugins have contributed these entries as objects and under legacy key names since
     * before the layouts settled on 'text'. Normalise both here: an object offset raises an
     * Error in PHP 8, so an unnormalised entry took the whole dashboard down with it.
     */
    private static function normalisePluginEntry(mixed $entry, array $aliases, string $idPrefix): ?array
    {
        if (\is_object($entry)) {
            $entry = get_object_vars($entry);
        }

        if (!\is_array($entry)) {
            return null;
        }

        foreach ($aliases as $canonical => $legacyKeys) {
            foreach ($legacyKeys as $legacyKey) {
                if (!isset($entry[$canonical]) && isset($entry[$legacyKey])) {
                    $entry[$canonical] = $entry[$legacyKey];
                }
            }
        }

        if (!\is_string($entry['text'] ?? null) || $entry['text'] === '') {
            return null;
        }

        // Derived from the content so a dismissed message stays dismissed across requests.
        $entry['id'] ??= $idPrefix . '-' . substr(md5(($entry['plugin'] ?? '') . $entry['text']), 0, 12);

        return $entry;
    }

    protected function getNavbar(): string
    {
        $displayData = [
            'items'  => MenuHelper::getMenuItems(),
            'active' => MenuHelper::getActiveView(),
        ];

        return LayoutHelper::render('navbar.default', $displayData, JPATH_COMPONENT_ADMINISTRATOR . '/layouts');
    }

    protected function addToolbar(): void
    {
        ToolbarHelper::title(Text::_('COM_J2COMMERCE_DASHBOARD'), 'fa-solid fa-tachometer-alt');

        if ($this->showSetupGuide) {
            $toolbar = $this->getDocument()->getToolbar();
            $toolbar->standardButton('setup-guide', 'COM_J2COMMERCE_SETUP_GUIDE', '')
                ->icon('fa-solid fa-wand-magic-sparkles text-white')
                ->listCheck(false)
                ->attributes(['class' => 'btn btn-purple'])
                ->onclick("document.getElementById('j2commerce-setup-guide') && bootstrap.Offcanvas.getOrCreateInstance(document.getElementById('j2commerce-setup-guide')).show(); return false;");
        }

        if ($this->getCurrentUser()->authorise('core.admin', 'com_j2commerce')) {
            ToolbarHelper::preferences('com_j2commerce');
        }

        ToolbarHelper::help(Text::_('COM_J2COMMERCE_DASHBOARD'), true, 'https://docs.j2commerce.com/v6/');
    }
}
