<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

\defined('_JEXEC') or die;

use J2Commerce\Component\J2commerce\Administrator\CliCommands\SeedOrderLedgerCommand;
use J2Commerce\Component\J2commerce\Administrator\Helper\AclSeedHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\AttachmentDenyFileHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\CoreTemplateSyncHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\DownloadHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\InventoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderHistoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderStatusHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\StockCommittedSeedHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\VersionHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ZoneDataHelper;
use Joomla\CMS\Access\Access;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Filter\InputFilter;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\CMS\Installer\InstallerScriptTrait;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Filesystem\File;
use Joomla\Registry\Registry;

// InstallerScriptTrait is @since 6.0, so on an older Joomla the class below cannot be declared
// at all and the version floor inside it never gets to run. Without this the refusal reads as
// "trait not found" instead of naming the requirement. PHP binds a class that depends on an
// autoloaded trait at the point of declaration, so this statement is reached first.
// DELETE WHEN: a J2Commerce 6 package can no longer be handed to a Joomla 5 installer.
if (!trait_exists(InstallerScriptTrait::class)) {
    throw new \RuntimeException('J2Commerce requires Joomla 6.0 or later. This site is running Joomla ' . JVERSION . '.');
}

class Com_J2commerceInstallerScript implements InstallerScriptInterface
{
    // The interface obliges this class to declare preflight(), and a class method silently wins
    // over the trait's of the same name — which would leave the trait's own implementation, and
    // so the version floors, unreachable. The alias is what keeps it callable from the override.
    use InstallerScriptTrait {
        preflight as private traitPreflight;
    }

    /** Params flag: the asset rules have been settled once, so no later update re-seeds them. */
    private const DEFAULT_ACL_FLAG = 'default_acl_seeded';
    private const API_ACL_FLAG     = 'api_acl_migrated';

    /** First release where checkout registration follows allow_registration alone (#2580). */
    private const REGISTRATION_SETTING_SPLIT_VERSION = '6.6.4';

    /** Params flag: carryRegistrationSetting() has turned allow_registration off once. */
    private const REGISTRATION_CARRIED_FLAG = 'registration_setting_carried';

    private string $debugLogFile = '';

    private bool $loggerRegistered = false;

    /** Installed component version read in preflight, before the update overwrites manifest_cache. */
    private string $previousVersion = '';

    // InstallerScriptTrait declares these as typed properties of its own. Redeclaring one here
    // with a different default is an incompatible trait composition and fatals at class load,
    // so the values are assigned rather than declared. There is no ceiling counterpart: neither
    // the trait nor the base class reads a maximum version, so the $maximumJoomlaVersion this
    // class used to carry never gated anything.
    public function __construct()
    {
        $this->minimumPhp    = '8.3';
        $this->minimumJoomla = '6.0';

        // Rolling a site back to an earlier release is supported, so the trait's downgrade
        // guard stays off. This is the same choice the class made before by not calling the
        // inherited preflight at all; it is now stated rather than implied.
        $this->allowDowngrades = true;
    }

    // On a fresh install the PSR-4 map for this namespace is built at the start of the
    // request, before the component exists, so the helper will not autoload here.
    private function loadCoreTemplateSyncHelper(): void
    {
        $helperFile = JPATH_ADMINISTRATOR . '/components/com_j2commerce/src/Helper/CoreTemplateSyncHelper.php';

        if (!class_exists(CoreTemplateSyncHelper::class) && file_exists($helperFile)) {
            require_once $helperFile;
        }
    }
    // Log::add(..., 'com_j2commerce') is discarded unless a logger listens for the category.
    // The formatted-text logger writes a die-guarded .php file under the site's log path.
    private function registerInstallLogger(): void
    {
        if ($this->loggerRegistered) {
            return;
        }

        Log::addLogger(['text_file' => 'com_j2commerce.php'], Log::ALL, ['com_j2commerce']);
        $this->loggerRegistered = true;
    }

    /**
     * Always-on install trace. Written as .php behind Joomla's own die guard, because
     * the log directory ships no .htaccess and a plain .log is served verbatim.
     * Never pass exception text here — use Log::add() for that.
     */

    private function debugLog(string $message): void
    {
        if (!$this->debugLogFile) {
            $logPath            = Factory::getApplication()->get('log_path', JPATH_ADMINISTRATOR . '/logs');
            $this->debugLogFile = $logPath . '/j2commerce_install_debug.php';

            if (!is_file($this->debugLogFile)) {
                file_put_contents($this->debugLogFile, "#\n#<?php die('Forbidden.'); ?>\n");
            }
        }

        file_put_contents($this->debugLogFile, date('[Y-m-d H:i:s] ') . $message . "\n", FILE_APPEND);
    }

    public function preflight(string $route, InstallerAdapter $adapter): bool
    {
        $this->registerInstallLogger();
        $this->debugLog("=== PREFLIGHT START (route={$route}) ===");

        // Applies $minimumPhp and $minimumJoomla. Both were previously declared under names the
        // base class does not read, and nothing called the inherited check, so neither floor
        // fired; the Joomla one was re-stated inline here instead and the PHP one went unchecked.
        // Downgrades still pass, via $allowDowngrades in the constructor.
        if (!$this->traitPreflight($route, $adapter)) {
            $this->debugLog('PREFLIGHT: failed the PHP/Joomla version check');
            return false;
        }

        if (!\function_exists('curl_init') || !\is_callable('curl_init')) {
            Log::add('cURL extension is not enabled in your PHP installation.', Log::WARNING, 'jerror');
            return false;
        }

        if (!\function_exists('json_encode')) {
            Log::add('JSON extension is not enabled in your PHP installation.', Log::WARNING, 'jerror');
            return false;
        }

        // Detect broken previous install: extension record exists (route=update)
        // but core database tables are missing. Run install SQL to create them
        // before Joomla attempts schema updates on non-existent tables.
        if ($route === 'update') {
            $this->repairMissingTables($adapter);
            $this->previousVersion = $this->readInstalledVersion();
        }

        if ($route === 'install') {
            $this->reconcileRetainedTables($adapter);
        }

        $this->debugLog("PREFLIGHT: passed all checks");
        return true;
    }

    private function repairMissingTables(InstallerAdapter $adapter): void
    {
        $db        = Factory::getContainer()->get(DatabaseInterface::class);
        $allTables = $db->getTableList();
        $prefix    = $db->getPrefix();

        $coreTables = [
            'j2commerce_products',
            'j2commerce_variants',
            'j2commerce_orders',
            'j2commerce_countries',
        ];

        $missing = 0;

        foreach ($coreTables as $table) {
            if (!\in_array($prefix . $table, $allTables)) {
                $missing++;
            }
        }

        if ($missing === 0) {
            return;
        }

        $this->debugLog("REPAIR: {$missing} core tables missing — running install SQL");

        $installer = $adapter->getParent();
        $sqlFile   = $installer->getPath('source') . '/administrator/components/com_j2commerce/sql/install.mysql.utf8.sql';

        if (!file_exists($sqlFile)) {
            $this->debugLog("REPAIR: install SQL file not found at {$sqlFile}");
            return;
        }

        $this->executeSqlFile($sqlFile);
        $this->debugLog("REPAIR: install SQL executed — tables created");
    }

    /** Uninstall keeps the tables but drops the #__schemas row, so a reinstall runs no update delta; add the columns the install SQL defines and kept tables lack. */
    private function reconcileRetainedTables(InstallerAdapter $adapter): void
    {
        $sqlFile = $adapter->getParent()->getPath('source') . '/administrator/components/com_j2commerce/sql/install.mysql.utf8.sql';

        if (!is_file($sqlFile)) {
            return;
        }

        $db       = Factory::getContainer()->get(DatabaseInterface::class);
        $existing = array_flip($db->getTableList());
        $prefix   = $db->getPrefix();
        $added    = 0;

        foreach (DatabaseDriver::splitSql(file_get_contents($sqlFile)) as $query) {
            if (!preg_match('/^\s*CREATE TABLE IF NOT EXISTS `#__(\w+)` \((.+)\)[^)]*$/s', $query, $m)
                || !isset($existing[$prefix . $m[1]])) {
                continue;
            }

            $table   = '#__' . $m[1];
            $columns = $db->getTableColumns($table, false);

            foreach (preg_split('/\R/', $m[2]) as $line) {
                if (!preg_match('/^\s*`(\w+)`\s+(.+?),?\s*$/', $line, $col) || isset($columns[$col[1]])) {
                    continue;
                }

                try {
                    $db->setQuery('ALTER TABLE ' . $db->quoteName($table) . ' ADD COLUMN ' . $db->quoteName($col[1]) . ' ' . $col[2])->execute();
                    $added++;
                } catch (\Throwable $e) {
                    Log::add('Retained table column repair failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
                }
            }
        }

        if ($added > 0) {
            $this->debugLog("REINSTALL: added {$added} missing columns to retained tables");
        }

        if (!isset($existing[$prefix . 'j2commerce_orderstatuses'])
            || !isset($db->getTableColumns('#__j2commerce_orderstatuses', false)['orderstatus_type'])) {
            return;
        }

        // The seed INSERT IGNORE skips kept core rows, so give untyped ones the seed's types (keep in step with that seed).
        $types = [
            'J2COMMERCE_CONFIRMED' => 'complete',
            'J2COMMERCE_PROCESSED' => 'approved',
            'J2COMMERCE_FAILED'    => 'failed',
            'J2COMMERCE_PENDING'   => 'open',
            'J2COMMERCE_NEW'       => 'new',
            'J2COMMERCE_CANCELLED' => 'cancelled',
            'J2COMMERCE_SHIPPED'   => 'shipped',
            'J2COMMERCE_DELIVERED' => 'delivered',
        ];

        foreach ($types as $name => $type) {
            $query = $db->createQuery()
                ->update($db->quoteName('#__j2commerce_orderstatuses'))
                ->set($db->quoteName('orderstatus_type') . ' = :type')
                ->where($db->quoteName('orderstatus_core') . ' = 1')
                ->where($db->quoteName('orderstatus_name') . ' = :name')
                ->where($db->quoteName('orderstatus_type') . ' IS NULL')
                ->bind(':type', $type)
                ->bind(':name', $name);

            try {
                $db->setQuery($query)->execute();
            } catch (\Throwable $e) {
                Log::add('Retained order status type backfill failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
            }
        }
    }

    public function install(InstallerAdapter $adapter): bool
    {
        $this->debugLog("=== INSTALL START ===");
        $this->installLocalisation($adapter);
        $this->debugLog("INSTALL: localisation complete");

        $this->setDefaultParams();
        $this->debugLog("INSTALL: default params set");

        $this->setDefaultAcl();
        $this->debugLog("INSTALL: default ACL rules set");

        $this->ensureFilesFolder();

        $this->protectStoredDownloadFiles();

        Factory::getApplication()->enqueueMessage(Text::_('COM_J2COMMERCE_INSTALL_SUCCESS'), 'success');

        $this->debugLog("=== INSTALL END ===");
        return true;
    }

    public function update(InstallerAdapter $adapter): bool
    {
        $this->debugLog("=== UPDATE START ===");

        $this->installLocalisation($adapter);
        $this->debugLog("UPDATE: localisation seeded (idempotent)");

        $this->setDefaultAcl();
        $this->debugLog("UPDATE: default ACL rules set (if empty)");

        $this->ensureFilesFolder();

        $this->protectStoredDownloadFiles();

        $this->cleanupStaleCheckoutTemplates();

        $this->removeRetiredSchemaorgClasses();

        $this->removeRetiredSiteLayouts();

        $this->removeObsoleteSchemaUpdates($adapter);

        $this->seedOrderLedgerOnce();

        $this->filterOfflinePaymentTextsOnce();

        $this->migratePaymentDashboardIcons();

        $this->carryRegistrationSetting();

        Factory::getApplication()->enqueueMessage(Text::_('COM_J2COMMERCE_UPDATE_SUCCESS'), 'success');

        $this->debugLog("=== UPDATE END ===");
        return true;
    }

    /**
     * Clear the icon class that releases up to 6.6.1 saved into a payment plugin's
     * dashboard_icon_label (otherwise it renders as the tile's caption), moving it to
     * dashboard_icon_class when that is still empty. Idempotent: a migrated row has an
     * empty label and no longer matches. Retire in 6.6.3 along with the matching
     * str_starts_with() fallback in each payment plugin's onGetQuickIcons().
     */
    private function migratePaymentDashboardIcons(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        try {
            $query = $db->getQuery(true)
                ->select($db->quoteName(['extension_id', 'params']))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('j2commerce'))
                // Escaped underscore: bare _ is a LIKE single-character wildcard.
                ->where($db->quoteName('element') . ' LIKE ' . $db->quote('payment\_%'));

            $moved = 0;

            foreach ($db->setQuery($query)->loadObjectList() as $row) {
                $params = new Registry($row->params);
                $label  = trim((string) $params->get('dashboard_icon_label', ''));

                if (!str_starts_with($label, 'fa-')) {
                    continue;
                }

                // A row that already has a class still needs the class string out of its label.
                if (trim((string) $params->get('dashboard_icon_class', '')) === '') {
                    // Some of those saved defaults were never real icons (fa-solid fa-elavon).
                    $params->set('dashboard_icon_class', $this->isKnownIconClass($label) ? $label : 'fa-solid fa-credit-card');
                }

                $params->set('dashboard_icon_label', '');

                $json = $params->toString();
                $id   = (int) $row->extension_id;

                $update = $db->getQuery(true)
                    ->update($db->quoteName('#__extensions'))
                    ->set($db->quoteName('params') . ' = :params')
                    ->where($db->quoteName('extension_id') . ' = :id')
                    ->bind(':params', $json)
                    ->bind(':id', $id, ParameterType::INTEGER);

                $db->setQuery($update)->execute();
                $moved++;
            }

            $this->debugLog('DASHBOARD ICONS: moved ' . $moved . ' payment plugin icon class(es) out of the label field');
        } catch (\Throwable $e) {
            $this->debugLog('DASHBOARD ICONS: migration failed (see the j2commerce log)');
            Log::add('Payment dashboard icon migration failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }
    }

    /**
     * Whether every glyph token in a Font Awesome class string exists in the admin
     * template's stylesheet. Unreadable stylesheet answers true, so a value is never
     * discarded on a site whose admin template ships Font Awesome somewhere else.
     * That permissive answer is only safe while layouts/dashboard/quickicon.php keeps
     * escaping the class it renders — keep the two together.
     */
    private function isKnownIconClass(string $class): bool
    {
        static $icons = null;

        if ($icons === null) {
            $css = JPATH_ROOT . '/media/templates/administrator/atum/css/vendor/fontawesome-free/fontawesome.css';

            if (!is_readable($css)) {
                $icons = false;
            } else {
                preg_match_all('/^\.fa-[a-z0-9-]+(?:,\s*\.fa-[a-z0-9-]+)*\s*\{/m', (string) file_get_contents($css), $m);
                preg_match_all('/\.(fa-[a-z0-9-]+)/', implode("\n", $m[0]), $names);
                $icons = array_flip($names[1]);
            }
        }

        if ($icons === false) {
            return true;
        }

        // fa/fas/far/fab and fa-solid/fa-regular/fa-brands select the face, not a glyph.
        $styles = ['fa', 'fas', 'far', 'fab', 'fa-solid', 'fa-regular', 'fa-brands'];
        $glyphs = array_diff(preg_split('/\s+/', trim($class)) ?: [], $styles);

        foreach ($glyphs as $glyph) {
            if (!isset($icons[$glyph])) {
                return false;
            }
        }

        return $glyphs !== [];
    }

    /** Remove pre-subfolder checkout templates left behind on existing sites; harmless if absent. */
    private function cleanupStaleCheckoutTemplates(): void
    {
        $stale = [
            'default.php', 'default_billing.php', 'default_cartsummary.php',
            'default_confirm.php', 'default_guest.php', 'default_login.php',
            'default_register.php', 'default_shipping.php',
            'default_shipping_payment.php', 'default_sidecart.php',
        ];
        $dir = JPATH_SITE . '/components/com_j2commerce/tmpl/checkout/';

        foreach ($stale as $file) {
            $path = $dir . $file;
            if (is_file($path) && @unlink($path)) {
                $this->debugLog("UPDATE: removed stale checkout template {$file}");
            }
        }
    }

    /**
     * plg_schemaorg_ecommerce installs by <folder>src</folder> and Joomla never deletes a file a
     * newer package no longer ships, so classes retired from that tree stay on upgraded sites and
     * keep answering class_exists() probes. Runs before the plugin's own upgrade in the package
     * order; the new zip does not carry these paths, so they cannot come back.
     */
    private function removeRetiredSchemaorgClasses(): void
    {
        $retired = [
            'Schema/ProductSchemaBuilder.php',
            'Schema/BreadcrumbSchemaBuilder.php',
            'Schema/ItemListSchemaBuilder.php',
            'Schema/OrganizationSchemaBuilder.php',
            'Event/BreadcrumbSchemaPrepareEvent.php',
            'Event/ItemListSchemaPrepareEvent.php',
        ];
        $dir = JPATH_SITE . '/plugins/schemaorg/ecommerce/src/';

        foreach ($retired as $file) {
            $path = $dir . $file;
            if (is_file($path) && @unlink($path)) {
                $this->debugLog("UPDATE: removed retired schemaorg class {$file}");
            }
        }
    }

    /**
     * Drop site layouts the installed package no longer ships. Joomla overwrites files on update
     * but never deletes retired ones, so a layout dropped from the tree stays on every upgraded
     * site - and this one calls a helper method that was removed with it, so anything that did
     * reach it would fatal. Harmless if already absent, which is the fresh-install case.
     */
    private function removeRetiredSiteLayouts(): void
    {
        $retired = [
            'order/customfields.php',
        ];
        $dir = JPATH_SITE . '/components/com_j2commerce/layouts/';

        foreach ($retired as $file) {
            $path = $dir . $file;
            if (is_file($path) && @unlink($path)) {
                $this->debugLog("UPDATE: removed retired site layout {$file}");
            }
        }
    }

    /**
     * Drop schema update files the installed package no longer ships. Joomla overwrites files on
     * update but never deletes retired ones, and ChangeSet parses every .sql in the folder without
     * consulting #__schemas — so a retired delta keeps being reported by Extensions -> Manage ->
     * Database forever, and Fix re-executes its DDL every time it is clicked.
     *
     * MUST run after Installer::parseSchemaUpdates(), never in preflight: until that pass completes,
     * the on-disk files are the live upgrade bridge — a site still at an old #__schemas version
     * executes them from this same folder to reach the current schema.
     *
     * The shipped set is read from the extracted package rather than hardcoded, so re-adding a
     * retired filename can never delete a live file.
     */
    private function removeObsoleteSchemaUpdates(InstallerAdapter $adapter): void
    {
        $installed = JPATH_ADMINISTRATOR . '/components/com_j2commerce/sql/updates/mysql';
        $shipped   = $adapter->getParent()->getPath('source')
            . '/administrator/components/com_j2commerce/sql/updates/mysql';

        if (!is_dir($installed) || !is_dir($shipped)) {
            return;
        }

        $keep = array_flip(array_map('basename', glob($shipped . '/*.sql') ?: []));

        // An unreadable source must never be read as "the package ships nothing".
        if (!$keep) {
            return;
        }

        foreach (glob($installed . '/*.sql') ?: [] as $path) {
            $file = basename($path);

            // Only names matching the generated delta pattern are ever removed, so an
            // unrelated .sql dropped in this folder by hand is left alone.
            if (isset($keep[$file]) || !preg_match('/^\d+\.\d+\.\d+(\.\d+)?(-\d{4}-\d{2}-\d{2})?(-\d+)?\.sql$/D', $file)) {
                continue;
            }

            if (@unlink($path)) {
                $this->debugLog("UPDATE: removed obsolete schema update file {$file}");
            }
        }
    }

    /**
     * The queue key is otherwise generated the first time an administrator renders component
     * Options, so a store whose Options screen has never been opened has none — and both the
     * cron endpoint and the payment hash read '' as a result. Seeding it here makes the value
     * exist before either surface reads it. Idempotent: an existing 32-character key stands.
     *
     * @since  6.6.0
     */
    private function seedQueueKey(): void
    {
        $db      = Factory::getContainer()->get(DatabaseInterface::class);
        $element = 'com_j2commerce';
        $type    = 'component';

        try {
            $query = $db->getQuery(true)
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = :element')
                ->where($db->quoteName('type') . ' = :type')
                ->bind(':element', $element)
                ->bind(':type', $type);
            $db->setQuery($query);
            $registry = new Registry((string) ($db->loadResult() ?: ''));

            if (preg_match('/^[a-f0-9]{32}$/', (string) $registry->get('queue_key', ''))) {
                return;
            }

            $registry->set('queue_key', md5(Factory::getApplication()->get('sitename', 'J2Commerce') . time() . bin2hex(random_bytes(8))));
            $params = $registry->toString();

            $update = $db->getQuery(true)
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('params') . ' = :params')
                ->where($db->quoteName('element') . ' = :element')
                ->where($db->quoteName('type') . ' = :type')
                ->bind(':params', $params)
                ->bind(':element', $element)
                ->bind(':type', $type);
            $db->setQuery($update)->execute();

            $this->debugLog('QUEUE KEY: seeded');
        } catch (\Throwable $e) {
            // Seeding must never abort a package install. Options still generates the key on
            // first render, so the next Options view recovers.
            $this->debugLog('QUEUE KEY: seed failed (see the j2commerce log)');
            Log::add('Queue key seed failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }
    }

    /**
     * One-time backfill of the order-transaction ledger (issue j2commerce#1184).
     * Guarded by a `#__extensions.params` flag so it only runs once per site; per-order
     * failures are already logged and skipped inside SeedOrderLedgerCommand::run(), and a
     * top-level failure here (e.g. autoload not yet refreshed) is caught so it never aborts
     * the update — it simply retries on the next update.
     */
    private function seedOrderLedgerOnce(): void
    {
        $db      = Factory::getContainer()->get(DatabaseInterface::class);
        $element = 'com_j2commerce';
        $type    = 'component';

        $query = $db->getQuery(true)
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = :element')
            ->where($db->quoteName('type') . ' = :type')
            ->bind(':element', $element)
            ->bind(':type', $type);
        $db->setQuery($query);
        $registry = new Registry((string) ($db->loadResult() ?: ''));

        if ($registry->get('order_ledger_seeded', false)) {
            return;
        }

        $commandFile = JPATH_ADMINISTRATOR . '/components/com_j2commerce/src/CliCommands/SeedOrderLedgerCommand.php';

        if (!class_exists(SeedOrderLedgerCommand::class) && file_exists($commandFile)) {
            require_once $commandFile;
        }

        try {
            $result = SeedOrderLedgerCommand::run();
            $this->debugLog(\sprintf(
                'ORDER LEDGER SEED: seeded=%d skipped=%d failed=%d',
                $result['seeded'] ?? 0,
                $result['skipped'] ?? 0,
                $result['failed'] ?? 0
            ));
        } catch (\Throwable $e) {
            $this->debugLog('ORDER LEDGER SEED: aborted with error (see the j2commerce log)');
            Log::add('Order ledger seed failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
            return;
        }

        $registry->set('order_ledger_seeded', true);
        $params = $registry->toString();

        $update = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('element') . ' = :element')
            ->where($db->quoteName('type') . ' = :type')
            ->bind(':params', $params)
            ->bind(':element', $element)
            ->bind(':type', $type);
        $db->setQuery($update);
        $db->execute();
    }

    /**
     * The offline payment plugins' merchant texts gained filter="safehtml" in #2485, which only
     * runs on save. Apply it once to values stored before that, so they render as they would
     * after an open-and-save of the plugin. Rows whose values are already clean are not written.
     */
    private function filterOfflinePaymentTextsOnce(): void
    {
        $db        = Factory::getContainer()->get(DatabaseInterface::class);
        $component = 'com_j2commerce';
        $type      = 'component';

        try {
            $query = $db->getQuery(true)
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = :element')
                ->where($db->quoteName('type') . ' = :type')
                ->bind(':element', $component)
                ->bind(':type', $type);
            $componentParams = new Registry((string) ($db->setQuery($query)->loadResult() ?: ''));

            if ($componentParams->get('offline_payment_text_filtered', false)) {
                return;
            }

            $elements = ['payment_banktransfer', 'payment_cash', 'payment_moneyorder'];
            $keys     = ['onselection', 'onbeforepayment', 'onafterpayment', 'onerrorpayment'];
            $filter   = InputFilter::getInstance([], [], InputFilter::ONLY_BLOCK_DEFINED_TAGS, InputFilter::ONLY_BLOCK_DEFINED_ATTRIBUTES);
            $folder   = 'j2commerce';
            $plugin   = 'plugin';

            $query = $db->getQuery(true)
                ->select($db->quoteName(['extension_id', 'params']))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = :type')
                ->where($db->quoteName('folder') . ' = :folder')
                ->whereIn($db->quoteName('element'), $elements, ParameterType::STRING)
                ->bind(':type', $plugin)
                ->bind(':folder', $folder);
            $rows = $db->setQuery($query)->loadObjectList();

            foreach ($rows as $row) {
                $params  = new Registry((string) $row->params);
                $changed = false;

                foreach ($keys as $key) {
                    $value = $params->get($key);

                    if (!\is_string($value) || $value === '') {
                        continue;
                    }

                    $clean = $filter->clean($value, 'html');

                    if ($clean !== $value) {
                        $params->set($key, $clean);
                        $changed = true;
                    }
                }

                if (!$changed) {
                    continue;
                }

                $json = $params->toString();
                $id   = (int) $row->extension_id;

                $update = $db->getQuery(true)
                    ->update($db->quoteName('#__extensions'))
                    ->set($db->quoteName('params') . ' = :params')
                    ->where($db->quoteName('extension_id') . ' = :id')
                    ->bind(':params', $json)
                    ->bind(':id', $id, ParameterType::INTEGER);
                $db->setQuery($update)->execute();
            }

            $componentParams->set('offline_payment_text_filtered', true);
            $flagged = $componentParams->toString();

            $update = $db->getQuery(true)
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('params') . ' = :params')
                ->where($db->quoteName('element') . ' = :element')
                ->where($db->quoteName('type') . ' = :type')
                ->bind(':params', $flagged)
                ->bind(':element', $component)
                ->bind(':type', $type);
            $db->setQuery($update)->execute();

            $this->debugLog('OFFLINE PAYMENT TEXT: filtered');
        } catch (\Throwable $e) {
            // Never abort the update; the flag stays unset, so the next update retries.
            $this->debugLog('OFFLINE PAYMENT TEXT: filter failed (see the j2commerce log)');
            Log::add('Offline payment text filter failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }
    }

    private function readInstalledVersion(): string
    {
        $helperFile = JPATH_ADMINISTRATOR . '/components/com_j2commerce/src/Helper/VersionHelper.php';

        if (!class_exists(VersionHelper::class) && file_exists($helperFile)) {
            require_once $helperFile;
        }

        try {
            return class_exists(VersionHelper::class) ? VersionHelper::getInstalledVersion() : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Before REGISTRATION_SETTING_SPLIT_VERSION, the checkout register handler also required com_users
     * allowUserRegistration. It now follows allow_registration alone (#2580), so a store that relied on
     * the Joomla switch to stop checkout accounts keeps that result: allow_registration is turned off
     * once, on the update that crosses the version. Later updates start at or above it and skip this,
     * so a merchant who switches the setting back on is never overridden. The params flag covers a
     * downgrade followed by a second crossing, for as long as no Options save has dropped it.
     */
    private function carryRegistrationSetting(): void
    {
        if ($this->previousVersion === '' || version_compare($this->previousVersion, self::REGISTRATION_SETTING_SPLIT_VERSION, '>=')) {
            return;
        }

        try {
            if ((int) ComponentHelper::getParams('com_users')->get('allowUserRegistration', 1) === 1) {
                return;
            }

            $db = Factory::getContainer()->get(DatabaseInterface::class);

            $query = $db->getQuery(true)
                ->select([$db->quoteName('extension_id'), $db->quoteName('params')])
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_j2commerce'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $extension = $db->setQuery($query)->loadObject();

            if (!$extension) {
                return;
            }

            $storedParams = (string) $extension->params;
            $params       = new Registry($storedParams);

            if ($params->get(self::REGISTRATION_CARRIED_FLAG) || (int) $params->get('allow_registration', 1) === 0) {
                return;
            }

            $params->set('allow_registration', 0);
            $params->set(self::REGISTRATION_CARRIED_FLAG, 1);

            $paramsJson  = $params->toString();
            $extensionId = (int) $extension->extension_id;

            // Compare and swap on the bytes this ran against, as splitLimitOrderstatuses() does.
            $update = $db->getQuery(true)
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('params') . ' = :params')
                ->where($db->quoteName('extension_id') . ' = :id')
                ->where('CAST(' . $db->quoteName('params') . ' AS BINARY) = :expected')
                ->bind(':params', $paramsJson)
                ->bind(':expected', $storedParams)
                ->bind(':id', $extensionId, ParameterType::INTEGER);

            $db->setQuery($update)->execute();

            $this->debugLog(
                $db->getAffectedRows() === 0
                    ? 'REGISTRATION: extension params changed while carrying allowUserRegistration — left as saved'
                    : 'REGISTRATION: allow_registration turned off to match com_users allowUserRegistration'
            );
        } catch (\Throwable $e) {
            // Never abort the update; the setting stays as saved.
            $this->debugLog('REGISTRATION: carrying allowUserRegistration failed (see the j2commerce log)');
            Log::add('Registration setting carry failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }
    }

    public function uninstall(InstallerAdapter $adapter): bool
    {
        // Sub-extension uninstallation is handled by the package.
        return true;
    }

    public function postflight(string $route, InstallerAdapter $adapter): bool
    {
        $this->debugLog("=== POSTFLIGHT START (route={$route}) ===");

        if ($route === 'uninstall') {
            return true;
        }

        // Clear autoload cache so new namespaces are discovered
        $cacheFile = JPATH_ADMINISTRATOR . '/cache/autoload_psr4.php';
        if (file_exists($cacheFile)) {
            @unlink($cacheFile);
        }

        // Ensure plg_finder_j2commerce runs after all other finder plugins
        // so purgeLinkedArticlesFromIndex() catches articles indexed in the same batch
        $this->setFinderPluginOrdering();

        $this->seedCustomAclActions();

        try {
            $this->migrateApiPermission($route);
        } catch (\Throwable $e) {
            // The flag stays unset, so the API keeps core.manage as its floor until the next update.
            $this->debugLog('migrateApiPermission failed (see the j2commerce log)');
            Log::add('migrateApiPermission failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }

        $this->seedQueueKey();
        $this->seedStockCommitted();
        $this->repairVariantAvailability();
        $this->repairUploadsClientIp();
        $this->ensureCartReminderTemplate();
        $this->removeLegacyDebugLog();
        $this->splitLimitOrderstatuses();
        $this->seedDownloadOrderstatuses();
        $this->grantPendingDownloads();

        $this->debugLog("=== POSTFLIGHT END ===");

        return true;
    }

    /**
     * `limit_orderstatuses` fed both the My Profile order filter and the download grant; each
     * now has its own key. Carry the stored value into whichever of the two is still unset,
     * then drop the old key. Idempotent — a second run finds no old key and returns.
     */
    private function splitLimitOrderstatuses(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        $query = $db->getQuery(true)
            ->select([$db->quoteName('extension_id'), $db->quoteName('params')])
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_j2commerce'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
        $extension = $db->setQuery($query)->loadObject();

        if (!$extension) {
            return;
        }

        $storedParams = (string) $extension->params;
        $params       = new Registry($storedParams);

        if (!$params->exists('limit_orderstatuses')) {
            return;
        }

        $legacy = $params->get('limit_orderstatuses');

        foreach (['myprofile_orderstatuses', 'download_orderstatuses'] as $key) {
            if (!$params->exists($key)) {
                $params->set($key, $legacy);
            }
        }

        $params->remove('limit_orderstatuses');

        $paramsJson  = $params->toString();
        $extensionId = (int) $extension->extension_id;

        // Compare and swap on the bytes this ran against, as seedDefaultAcl() does.
        $update = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('extension_id') . ' = :id')
            ->where('CAST(' . $db->quoteName('params') . ' AS BINARY) = :expected')
            ->bind(':params', $paramsJson)
            ->bind(':expected', $storedParams)
            ->bind(':id', $extensionId, ParameterType::INTEGER);

        $db->setQuery($update)->execute();

        if ($db->getAffectedRows() === 0) {
            $this->debugLog('ORDERSTATUSES: extension params changed while splitting limit_orderstatuses — left as saved');
        }
    }

    /**
     * `download_orderstatuses` drives both the download grant and the serve-time filter, and the
     * two resolve an empty value in opposite directions (issue #2170): the grant falls back to
     * Confirmed, the filter to no restriction, so a granted file stayed servable after the order
     * was cancelled. Seeding the post-purchase window makes the empty value unreachable and both
     * readers see the same list. Only fills a missing or empty value — a merchant's own selection
     * is never overwritten — so a second run returns early.
     */
    private function seedDownloadOrderstatuses(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        try {
            $query = $db->getQuery(true)
                ->select([$db->quoteName('extension_id'), $db->quoteName('params')])
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_j2commerce'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
            $extension = $db->setQuery($query)->loadObject();

            if (!$extension) {
                return;
            }

            $storedParams = (string) $extension->params;
            $params       = new Registry($storedParams);

            if (!empty($params->get('download_orderstatuses', ''))) {
                return;
            }

            // Status ids are install-dependent, so the window is resolved by name.
            $names = ['J2COMMERCE_CONFIRMED', 'J2COMMERCE_PROCESSED', 'J2COMMERCE_SHIPPED', 'J2COMMERCE_DELIVERED'];
            $ids   = $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName('j2commerce_orderstatus_id'))
                    ->from($db->quoteName('#__j2commerce_orderstatuses'))
                    ->whereIn($db->quoteName('orderstatus_name'), $names, ParameterType::STRING)
            )->loadColumn();

            if (!$ids) {
                $this->debugLog('DOWNLOAD STATUSES: no core statuses resolved - left unset');

                return;
            }

            $params->set('download_orderstatuses', array_map('intval', $ids));

            $paramsJson  = $params->toString();
            $extensionId = (int) $extension->extension_id;

            // Compare and swap on the bytes this ran against, as splitLimitOrderstatuses() does.
            $update = $db->getQuery(true)
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('params') . ' = :params')
                ->where($db->quoteName('extension_id') . ' = :id')
                ->where('CAST(' . $db->quoteName('params') . ' AS BINARY) = :expected')
                ->bind(':params', $paramsJson)
                ->bind(':expected', $storedParams)
                ->bind(':id', $extensionId, ParameterType::INTEGER);

            $db->setQuery($update)->execute();

            if ($db->getAffectedRows() === 0) {
                $this->debugLog('DOWNLOAD STATUSES: extension params changed while seeding - left as saved');

                return;
            }

            $this->debugLog('DOWNLOAD STATUSES: seeded');
        } catch (\Throwable $e) {
            // Seeding must never abort a package install; both readers keep their own fallback.
            $this->debugLog('DOWNLOAD STATUSES: seed failed (see the j2commerce log)');
            Log::add('Download order status seed failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }
    }

    /**
     * Download access is otherwise granted only on a status change, so an order already sitting in
     * a listed status when the list was seeded or edited stays ungranted. Unattended, this covers
     * only statuses whose type says the payment run finished; saving the options also covers the
     * other listed statuses, except New.
     */
    private function grantPendingDownloads(): void
    {
        try {
            // The namespace does not autoload on a fresh install, so the grant's helpers are loaded by path.
            $helpers = [
                DownloadHelper::class     => 'DownloadHelper',
                OrderHistoryHelper::class => 'OrderHistoryHelper',
                OrderStatusHelper::class  => 'OrderStatusHelper',
            ];

            foreach ($helpers as $class => $file) {
                $helperFile = JPATH_ADMINISTRATOR . '/components/com_j2commerce/src/Helper/' . $file . '.php';

                if (!class_exists($class) && file_exists($helperFile)) {
                    require_once $helperFile;
                }
            }

            // The pre-update class may already be loaded in this request and has no such method.
            if (!method_exists(DownloadHelper::class, 'grantPendingDownloads')) {
                $this->debugLog('PENDING DOWNLOADS: helper unavailable - save the component options to run the grant');

                return;
            }

            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->getQuery(true)
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_j2commerce'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));

            $value  = (new Registry((string) $db->setQuery($query)->loadResult()))->get('download_orderstatuses', []);
            $listed = array_map('intval', \is_array($value) ? $value : explode(',', (string) $value));
            $ids    = array_intersect($listed, OrderStatusHelper::idsOfTypes(...OrderStatusHelper::FINALIZED_TYPES));

            $this->debugLog('PENDING DOWNLOADS: granted on ' . DownloadHelper::grantPendingDownloads($ids) . ' order(s)');
        } catch (\Throwable $e) {
            // Must never abort a package install; the next save of the options runs the grant again.
            $this->debugLog('PENDING DOWNLOADS: grant failed (see the j2commerce log)');
            Log::add('Pending download grant failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }
    }

    /**
     * Re-enable variants that hold stock but sit at availability 0/NULL. Mirrors the 6.5.1 delta
     * SQL, which Database -> Fix skips: schema repair only builds check queries for RENAME/ALTER/
     * CREATE, so an UPDATE in a delta file never replays once the schema version has moved past
     * it. Idempotent — a second run matches nothing.
     */
    private function repairVariantAvailability(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        try {
            $db->setQuery(
                'UPDATE ' . $db->quoteName('#__j2commerce_variants', 'v')
                . ' INNER JOIN ' . $db->quoteName('#__j2commerce_productquantities', 'pq')
                . ' ON ' . $db->quoteName('pq.variant_id') . ' = ' . $db->quoteName('v.j2commerce_variant_id')
                . ' SET ' . $db->quoteName('v.availability') . ' = 1'
                . ' WHERE COALESCE(' . $db->quoteName('v.availability') . ', 0) = 0'
                . ' AND ' . $db->quoteName('pq.quantity') . ' > 0'
            )->execute();

            $restocked = $db->getAffectedRows();

            // Variants that do not manage stock have no quantity row to join against.
            $db->setQuery(
                'UPDATE ' . $db->quoteName('#__j2commerce_variants')
                . ' SET ' . $db->quoteName('availability') . ' = 1'
                . ' WHERE ' . $db->quoteName('availability') . ' IS NULL'
                . ' AND COALESCE(' . $db->quoteName('manage_stock') . ', 0) <> 1'
            )->execute();

            $this->debugLog(
                'AVAILABILITY: re-enabled ' . $restocked . ' in-stock variant(s) and '
                . $db->getAffectedRows() . ' non-stock-managed variant(s)'
            );
        } catch (\Throwable $e) {
            $this->debugLog('AVAILABILITY: repair failed (see the j2commerce log)');
            Log::add('Variant availability repair failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }
    }

    /**
     * Seed the Cart Reminder email template when it is missing. Database -> Fix never replays an
     * INSERT, so a site whose schema version moved past 6.6.5-2026-10-20-2 without running it has
     * no template and CartReminderHelper::sendDue() sends nothing. Replays that delta's own
     * guarded INSERT ... WHERE NOT EXISTS instead of carrying another copy of the template body;
     * CoreTemplateSyncHelper is not used because it rewrites every core template row. Idempotent.
     */
    private function ensureCartReminderTemplate(): void
    {
        $db      = Factory::getContainer()->get(DatabaseInterface::class);
        $coreKey = 'email.cartreminder.customer';

        try {
            $query = $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__j2commerce_emailtemplates'))
                ->where($db->quoteName('core_key') . ' = :coreKey')
                ->bind(':coreKey', $coreKey);

            if ((int) $db->setQuery($query)->loadResult() > 0) {
                return;
            }

            $delta = JPATH_ADMINISTRATOR . '/components/com_j2commerce/sql/updates/mysql/6.6.5-2026-10-20-2.sql';

            if (!is_file($delta)) {
                $this->debugLog('CART REMINDER: delta file missing, template not seeded');
                return;
            }

            foreach (DatabaseDriver::splitSql((string) file_get_contents($delta)) as $statement) {
                if (str_starts_with(ltrim($statement), 'INSERT INTO `#__j2commerce_emailtemplates`')) {
                    $db->setQuery($statement)->execute();
                    $this->debugLog('CART REMINDER: seeded missing template (' . $db->getAffectedRows() . ' row)');
                    return;
                }
            }

            $this->debugLog('CART REMINDER: template INSERT not found in delta, template not seeded');
            Log::add('Cart reminder template seed skipped: INSERT not found in ' . basename($delta), Log::WARNING, 'com_j2commerce');
        } catch (\Throwable $e) {
            $this->debugLog('CART REMINDER: template seed failed (see the j2commerce log)');
            Log::add('Cart reminder template seed failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }
    }

    /**
     * Restore #__j2commerce_uploads.client_ip when the 6.5.0-2026-07-30 delta skipped it.
     * That ALTER is marked CAN FAIL, so a site can pass the update with the column absent —
     * and the column is the upload throttle's whole counter: without it the cap answers
     * "under the limit" to every request and no caller can tell that apart from a real
     * count. Idempotent; the delta is left in place for sites where it did land.
     */
    private function repairUploadsClientIp(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        try {
            if (isset($db->getTableColumns('#__j2commerce_uploads', true)['client_ip'])) {
                return;
            }

            $db->setQuery(
                'ALTER TABLE ' . $db->quoteName('#__j2commerce_uploads')
                . ' ADD COLUMN ' . $db->quoteName('client_ip') . ' varchar(64) NOT NULL DEFAULT ' . $db->quote('')
                . " COMMENT 'Salted SHA-256 throttle key — u: user id, i: client IP; not reversible'"
                . ' AFTER ' . $db->quoteName('file_size')
            )->execute();

            // Separate statement: an install that somehow carries the index but not the
            // column must not lose the column to the index failing.
            try {
                $db->setQuery(
                    'ALTER TABLE ' . $db->quoteName('#__j2commerce_uploads')
                    . ' ADD INDEX ' . $db->quoteName('idx_client_ip')
                    . ' (' . $db->quoteName('client_ip') . ', ' . $db->quoteName('created_on') . ')'
                )->execute();
            } catch (\Throwable $e) {
                $this->debugLog('UPLOADS CLIENT_IP: column added, index already present');
            }

            $this->debugLog('UPLOADS CLIENT_IP: column restored — the upload throttle can count again');
        } catch (\Throwable $e) {
            // Left to the runtime warning hasClientIpColumn() already logs on every probe.
            $this->debugLog('UPLOADS CLIENT_IP: repair failed (see the j2commerce log)');
            Log::add(
                'Could not add #__j2commerce_uploads.client_ip; the upload rate limit stays off: '
                    . $e->getMessage(),
                Log::WARNING,
                'com_j2commerce'
            );
        }
    }

    /** Retire the pre-6.x unguarded .log left behind on upgraded sites. */
    private function removeLegacyDebugLog(): void
    {
        $legacy = Factory::getApplication()->get('log_path', JPATH_ADMINISTRATOR . '/logs')
            . '/j2commerce_install_debug.log';

        if (is_file($legacy)) {
            @unlink($legacy);
            $this->debugLog('CLEANUP: removed the legacy unguarded install debug log');
        }
    }

    // ── Finder plugin ordering ─────────────────────────────────────────────────

    /**
     * Set plg_finder_j2commerce ordering to 99 so it runs after all other
     * finder plugins. This ensures purgeLinkedArticlesFromIndex() catches
     * content articles indexed in the same batch request.
     */
    private function setFinderPluginOrdering(): void
    {
        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);

            $query = $db->getQuery(true)
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('ordering') . ' = 99')
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote('finder'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('j2commerce'));

            $db->setQuery($query);
            $db->execute();
        } catch (\Throwable $e) {
            $this->debugLog('setFinderPluginOrdering failed (see the j2commerce log)');
            Log::add('setFinderPluginOrdering failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }
    }

    // ── Stock commitment seeding ─────────────────────────────────────────────

    /**
     * Seed stock_committed on existing orders, once. The component boot runs the same helper,
     * so a site whose column arrived through Database -> Fix still converges.
     */
    private function seedStockCommitted(): void
    {
        // On a fresh install the PSR-4 map for this namespace is built at the start of the
        // request, before the component exists, so neither helper autoloads here. The seed
        // reads its status set from InventoryHelper, so that one has to be present too.
        $helpers = [
            'StockCommittedSeedHelper' => StockCommittedSeedHelper::class,
            'InventoryHelper'          => InventoryHelper::class,
        ];

        foreach ($helpers as $file => $class) {
            $path = JPATH_ADMINISTRATOR . '/components/com_j2commerce/src/Helper/' . $file . '.php';

            if (!class_exists($class) && file_exists($path)) {
                require_once $path;
            }
        }

        StockCommittedSeedHelper::ensureSeeded(fn (string $message) => $this->debugLog($message));
    }

    // ── Custom ACL action seeding ────────────────────────────────────────────

    /**
     * Seed the custom actions declared in access.xml. The component boot runs the same helper,
     * so a site that never executes this postflight still converges.
     */
    private function seedCustomAclActions(): void
    {
        // On a fresh install the PSR-4 map for this namespace is built at the start of the
        // request, before the component exists, so the helper will not autoload here.
        $helperFile = JPATH_ADMINISTRATOR . '/components/com_j2commerce/src/Helper/AclSeedHelper.php';

        if (!class_exists(AclSeedHelper::class) && file_exists($helperFile)) {
            require_once $helperFile;
        }

        try {
            AclSeedHelper::ensureSeeded(fn (string $message) => $this->debugLog($message));
        } catch (\Throwable $e) {
            // Log the failure: the flag stays unset, so canAccess() keeps its core.manage fallback.
            $this->debugLog('seedCustomAclActions failed (see the j2commerce log)');
            Log::add('seedCustomAclActions failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');

            Factory::getApplication()->enqueueMessage(
                Text::_('COM_J2COMMERCE_INSTALL_ACL_SEED_FAILED'),
                'warning'
            );
        }
    }

    // ── Default component params on fresh install ──────────────────────────────

    /**
     * Populate #__extensions params with config.xml defaults on fresh install.
     * Prevents empty-params edge case where the frontend renders the wrong layout.
     */
    private function setDefaultParams(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // Read current params — only set defaults if truly empty
        $query = $db->getQuery(true)
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_j2commerce'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
        $db->setQuery($query);
        $currentParams = (string) $db->loadResult();

        $registry = new Registry($currentParams);

        if ($registry->count() > 0) {
            return;
        }

        // Parse config.xml and extract every field's default attribute
        $configFile = JPATH_ADMINISTRATOR . '/components/com_j2commerce/config.xml';

        if (!file_exists($configFile)) {
            return;
        }

        $xml = simplexml_load_file($configFile);

        if ($xml === false) {
            return;
        }

        $skipTypes = ['spacer', 'button', 'note', 'cronlasthit', 'queuekey', 'currencymanager'];
        $defaults  = [];

        foreach ($xml->xpath('//field[@name and @default]') as $field) {
            $name    = (string) $field['name'];
            $type    = strtolower((string) ($field['type'] ?? ''));
            $default = (string) $field['default'];

            if (\in_array($type, $skipTypes, true) || $default === '') {
                continue;
            }

            $defaults[$name] = $default;
        }

        if (empty($defaults)) {
            return;
        }

        $registry = new Registry($defaults);
        $params   = $registry->toString();

        $update = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = ' . $db->quote($params))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_j2commerce'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
        $db->setQuery($update);
        $db->execute();
    }

    // ── Default ACL rules ──────────────────────────────────────────────────────

    /**
     * Set sensible default ACL rules for com_j2commerce if rules are empty.
     *
     * @since  6.2.0
     */
    private function setDefaultAcl(): void
    {
        try {
            $this->seedDefaultAcl();
        } catch (\Throwable $e) {
            // Seeding defaults must never abort a package update. The flag stays unset, so the
            // next update retries, and canAccess() keeps its core.manage fallback meanwhile.
            $this->debugLog('setDefaultAcl failed (see the j2commerce log)');
            Log::add('setDefaultAcl failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }
    }

    /**
     * Runs from both install() and update(), so it is guarded by a one-time params flag:
     * '{}' is what an administrator who clears every permission leaves behind, and it is
     * byte-identical to the row com_config writes on the first Options save. Without the flag
     * a deliberate reset would be re-populated by every subsequent update.
     */
    private function seedDefaultAcl(): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        $query = $db->getQuery(true)
            ->select([$db->quoteName('extension_id'), $db->quoteName('params')])
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_j2commerce'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
        $db->setQuery($query);
        $extension = $db->loadObject();

        if (!$extension) {
            return;
        }

        $storedParams = (string) $extension->params;

        if ((int) (new Registry($storedParams))->get(self::DEFAULT_ACL_FLAG, 0) === 1) {
            return;
        }

        $query = $db->getQuery(true)
            ->select([$db->quoteName('id'), $db->quoteName('rules')])
            ->from($db->quoteName('#__assets'))
            ->where($db->quoteName('name') . ' = ' . $db->quote('com_j2commerce'));
        $db->setQuery($query);
        $asset = $db->loadObject();

        if (!$asset) {
            return;
        }

        $storedRules = (string) $asset->rules;

        // Already configured: record that the defaults are settled so a later reset stands.
        if (trim($storedRules) !== '' && trim($storedRules) !== '{}') {
            $this->writeDefaultAclFlag($db, (int) $extension->extension_id, $storedParams);

            return;
        }

        // Super User (8): inherits everything, so it needs no rule of its own.
        // Administrator (7): full component control, including Options and every edit-tier action.
        // Manager (6): core.manage plus the read and create tier of day-to-day work.
        // FORCE_OBJECT so a single-group map can never serialise as a JSON array, which
        // Access would then read back with the wrong keys.
        $rules = json_encode([
            'core.admin'               => ['7' => 1],
            'core.options'             => ['7' => 1],
            'core.manage'              => ['6' => 1],
            'core.create'              => ['6' => 1],
            'core.delete'              => ['7' => 1],
            'core.edit'                => ['6' => 1],
            'core.edit.state'          => ['6' => 1],
            'core.edit.own'            => ['6' => 1],
            'core.fulfilment'          => ['7' => 1],
            'j2commerce.vieworders'    => ['6' => 1],
            'j2commerce.editorders'    => ['7' => 1],
            'j2commerce.exportorders'  => ['7' => 1],
            'j2commerce.recordpayment' => ['7' => 1],
            'j2commerce.chargepayment' => ['7' => 1],
            'j2commerce.refundpayment' => ['7' => 1],
            'j2commerce.viewproducts'  => ['6' => 1],
            'j2commerce.editproducts'  => ['7' => 1],
            'j2commerce.viewreports'   => ['7' => 1],
            'j2commerce.viewsetup'     => ['7' => 1],
            'j2commerce.editsetup'     => ['7' => 1],
        ], JSON_FORCE_OBJECT);

        $assetId = (int) $asset->id;

        // Compare and swap on the bytes this ran against: an administrator may have saved
        // Options → Permissions since the read, and that save must win. CAST to BINARY because
        // the default utf8mb4_unicode_ci is case-insensitive, accent-insensitive and PAD SPACE.
        $update = $db->getQuery(true)
            ->update($db->quoteName('#__assets'))
            ->set($db->quoteName('rules') . ' = :rules')
            ->where($db->quoteName('id') . ' = :id')
            ->where('CAST(' . $db->quoteName('rules') . ' AS BINARY) = :expected')
            ->bind(':rules', $rules)
            ->bind(':expected', $storedRules)
            ->bind(':id', $assetId, ParameterType::INTEGER);

        $db->setQuery($update)->execute();

        if ($db->getAffectedRows() === 0) {
            $this->debugLog('ACL DEFAULTS: asset rules changed while seeding — left as saved');

            return;
        }

        Access::clearStatics();

        $this->writeDefaultAclFlag($db, (int) $extension->extension_id, $storedParams);
    }

    /**
     * Carry the component's core.manage rule into core.api once, on Joomla 6.2.1 or newer.
     *
     * Joomla 6.2.1 made core.api the Web Services permission, and its upgrade SQL copies
     * core.manage across only where an asset has no core.api key. A Permissions save made
     * while access.xml declares core.api stores the key once any group has an explicit
     * core.api value, so the component asset can reach 6.2.1 without the copy, and a
     * core.manage deny set for the component would then not apply to the API. Except on a
     * fresh install, this copies core.manage when core.api holds no rule, as Joomla's upgrade
     * SQL does, and otherwise adds each explicit core.manage deny (never an allow) that
     * core.api does not set for that group. A fresh install keeps core's default, where
     * core.api is inherited from the root asset. The API floor stays core.manage until
     * API_ACL_FLAG is recorded, whichever order Joomla and J2Commerce are upgraded in.
     * The flag lives in #__extensions.custom_data rather than params: the Options form binds
     * params from posted data, so a flag there could be set by anyone who can save Options.
     * DELETE WHEN: $minimumJoomla is 6.2.1 or newer and every supported upgrade source
     * records API_ACL_FLAG.
     */
    private function migrateApiPermission(string $route): void
    {
        if (version_compare(JVERSION, '6.2.1-dev', '<')) {
            return;
        }

        $db      = Factory::getContainer()->get(DatabaseInterface::class);
        $element = 'com_j2commerce';
        $type    = 'component';
        $query   = $db->getQuery(true)
            ->select([$db->quoteName('extension_id'), $db->quoteName('custom_data')])
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = :element')
            ->where($db->quoteName('type') . ' = :type')
            ->bind(':element', $element)
            ->bind(':type', $type);
        $extension = $db->setQuery($query)->loadObject();

        if (!$extension) {
            return;
        }

        $storedData = (string) $extension->custom_data;
        $data       = json_decode($storedData, true);
        $data       = \is_array($data) ? $data : [];

        if ((int) ($data[self::API_ACL_FLAG] ?? 0) === 1) {
            return;
        }

        // A lost compare leaves the flag unset, so the next update carries the rule again.
        if ($route !== 'install' && !$this->carryManageRuleToApi($db)) {
            $this->debugLog('ACL: component rules changed while carrying core.manage to core.api — flag left unset');

            return;
        }

        $data[self::API_ACL_FLAG] = 1;
        $newData                  = json_encode($data);
        $extensionId              = (int) $extension->extension_id;

        $update = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('custom_data') . ' = :data')
            ->where($db->quoteName('extension_id') . ' = :id')
            ->where('CAST(' . $db->quoteName('custom_data') . ' AS BINARY) = :expected')
            ->bind(':data', $newData)
            ->bind(':expected', $storedData)
            ->bind(':id', $extensionId, ParameterType::INTEGER);

        $db->setQuery($update)->execute();

        if ($db->getAffectedRows() === 0) {
            $this->debugLog('ACL: extension custom_data changed before ' . self::API_ACL_FLAG . ' was recorded — flag left unset');
        }
    }

    /** False only when a Permissions save landed between the read and the write. */
    private function carryManageRuleToApi(DatabaseInterface $db): bool
    {
        $name  = 'com_j2commerce';
        $query = $db->getQuery(true)
            ->select([$db->quoteName('id'), $db->quoteName('rules')])
            ->from($db->quoteName('#__assets'))
            ->where($db->quoteName('name') . ' = :name')
            ->bind(':name', $name);
        $asset = $db->setQuery($query)->loadObject();

        if (!$asset) {
            return true;
        }

        $storedRules = (string) $asset->rules;
        $rules       = json_decode($storedRules, true);

        if (!\is_array($rules) || !\is_array($rules['core.manage'] ?? null)) {
            return true;
        }

        $api     = \is_array($rules['core.api'] ?? null) ? $rules['core.api'] : null;
        $changed = $api === null;

        if ($changed) {
            $api = $rules['core.manage'];
        } else {
            foreach ($rules['core.manage'] as $group => $value) {
                if ((int) $value === 0 && !\array_key_exists($group, $api)) {
                    $api[$group] = 0;
                    $changed     = true;
                }
            }
        }

        if (!$changed || $api === []) {
            return true;
        }

        $rules['core.api'] = $api;
        $newRules          = json_encode($rules, JSON_FORCE_OBJECT);
        $assetId           = (int) $asset->id;

        // Compare and swap, as seedDefaultAcl() does: a Permissions save since the read wins.
        $update = $db->getQuery(true)
            ->update($db->quoteName('#__assets'))
            ->set($db->quoteName('rules') . ' = :rules')
            ->where($db->quoteName('id') . ' = :id')
            ->where('CAST(' . $db->quoteName('rules') . ' AS BINARY) = :expected')
            ->bind(':rules', $newRules)
            ->bind(':expected', $storedRules)
            ->bind(':id', $assetId, ParameterType::INTEGER);

        $db->setQuery($update)->execute();

        if ($db->getAffectedRows() === 0) {
            return false;
        }

        Access::clearStatics();
        $this->debugLog('ACL: carried core.manage to core.api on the component asset');

        return true;
    }

    /** A lost compare here is harmless: the rules are written, and the next update re-reads them. */
    private function writeDefaultAclFlag(DatabaseInterface $db, int $extensionId, string $expected): void
    {
        $params = new Registry($expected);
        $params->set(self::DEFAULT_ACL_FLAG, 1);

        $paramsJson = $params->toString();

        $query = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('extension_id') . ' = :id')
            ->where('CAST(' . $db->quoteName('params') . ' AS BINARY) = :expected')
            ->bind(':params', $paramsJson)
            ->bind(':expected', $expected)
            ->bind(':id', $extensionId, ParameterType::INTEGER);

        $db->setQuery($query)->execute();

        if ($db->getAffectedRows() === 0) {
            $this->debugLog('ACL DEFAULTS: extension params changed while seeding — flag left unset');
        }
    }

    // ── Localisation data install ────────────────────────────────────────────────

    private function loadZoneDataHelper(): void
    {
        // The namespace map is read before install runs; on a reinstall over kept tables the
        // component's namespace may not be in it yet.
        $helperFile = JPATH_ADMINISTRATOR . '/components/com_j2commerce/src/Helper/ZoneDataHelper.php';

        if (!class_exists(ZoneDataHelper::class) && file_exists($helperFile)) {
            require_once $helperFile;
        }
    }

    /** Runs only on an already-seeded table; a fresh seed from countries.sql already carries every correction. */
    private function refreshCountryData(DatabaseInterface $db): void
    {
        $this->loadZoneDataHelper();

        $result = ZoneDataHelper::applyCountries($db, $this->previousVersion);

        $this->debugLog(\sprintf(
            'LOCALISATION: countries changed %d, retired %d, added %d, kept as the store set them %d, withdrawn but in use %d',
            $result['changed'],
            $result['retired'],
            $result['added'],
            $result['kept'],
            $result['in_use']
        ));
    }

    /** Runs only on an already-seeded table; a fresh seed from zones.sql already carries every correction. */
    private function refreshZoneData(DatabaseInterface $db): void
    {
        $this->loadZoneDataHelper();

        $result = ZoneDataHelper::apply($db, $this->previousVersion);

        $this->debugLog(\sprintf(
            'LOCALISATION: zones renamed %d, recoded %d, retired %d, added %d, kept as the store set them %d, outdated but in use %d',
            $result['renamed'],
            $result['recoded'],
            $result['retired'],
            $result['added'],
            $result['kept'],
            $result['in_use']
        ));
    }

    private function installLocalisation(InstallerAdapter $adapter): void
    {
        $this->debugLog("LOCALISATION: start");
        $installer = $adapter->getParent();
        $db        = Factory::getContainer()->get(DatabaseInterface::class);
        $alltables = $db->getTableList();
        $prefix    = $db->getPrefix();

        // Install countries if needed
        try {
            $needsCountries = !\in_array($prefix . 'j2commerce_countries', $alltables);

            if (!$needsCountries) {
                $query = $db->getQuery(true)
                    ->select('COUNT(*)')
                    ->from($db->quoteName('#__j2commerce_countries'));
                $db->setQuery($query);
                $needsCountries = ((int) $db->loadResult()) < 1;
            }

            if ($needsCountries) {
                $this->executeSqlFile($installer->getPath('source') . '/administrator/components/com_j2commerce/sql/install/mysql/countries.sql');
            } else {
                $this->refreshCountryData($db);
            }
        } catch (\Throwable $e) {
            $this->debugLog('LOCALISATION: countries error (see the j2commerce log)');
            Log::add('Error installing countries: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }

        // Install zones if needed
        try {
            $needsZones = !\in_array($prefix . 'j2commerce_zones', $alltables);

            if (!$needsZones) {
                $query = $db->getQuery(true)
                    ->select('COUNT(*)')
                    ->from($db->quoteName('#__j2commerce_zones'));
                $db->setQuery($query);
                $needsZones = ((int) $db->loadResult()) < 1;
            }

            if ($needsZones) {
                $this->executeSqlFile($installer->getPath('source') . '/administrator/components/com_j2commerce/sql/install/mysql/zones.sql');
            } else {
                $this->refreshZoneData($db);
            }
        } catch (\Throwable $e) {
            $this->debugLog('LOCALISATION: zones error (see the j2commerce log)');
            Log::add('Error installing zones: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }

        // Install metrics (lengths and weights)
        try {
            $this->executeSqlFile($installer->getPath('source') . '/administrator/components/com_j2commerce/sql/install/mysql/lengths.sql');
            $this->executeSqlFile($installer->getPath('source') . '/administrator/components/com_j2commerce/sql/install/mysql/weights.sql');
        } catch (\Throwable $e) {
            $this->debugLog('LOCALISATION: metrics error (see the j2commerce log)');
            Log::add('Error installing metrics: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }

        // Install email templates if needed
        try {
            $needsEmails = !\in_array($prefix . 'j2commerce_emailtemplates', $alltables);

            if (!$needsEmails) {
                $query = $db->getQuery(true)
                    ->select('COUNT(*)')
                    ->from($db->quoteName('#__j2commerce_emailtemplates'));
                $db->setQuery($query);
                $needsEmails = ((int) $db->loadResult()) < 1;
            }

            if ($needsEmails) {
                $this->executeSqlFile($installer->getPath('source') . '/administrator/components/com_j2commerce/sql/install/mysql/emailtemplates.sql');

                // Freshly-seeded rows may lag the currently-installed .html presets — overwrite immediately.
                $this->loadCoreTemplateSyncHelper();

                try {
                    (new CoreTemplateSyncHelper())->syncEmailTemplates();
                } catch (\Throwable $e) {
                    $this->debugLog('LOCALISATION: email templates sync error (see the j2commerce log)');
                    Log::add('Error syncing core email templates: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
                }
            }
        } catch (\Throwable $e) {
            $this->debugLog('LOCALISATION: email templates error (see the j2commerce log)');
            Log::add('Error installing email templates: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }

        // Install invoice templates if needed
        try {
            $needsInvoices = !\in_array($prefix . 'j2commerce_invoicetemplates', $alltables);

            if (!$needsInvoices) {
                $query = $db->getQuery(true)
                    ->select('COUNT(*)')
                    ->from($db->quoteName('#__j2commerce_invoicetemplates'));
                $db->setQuery($query);
                $needsInvoices = ((int) $db->loadResult()) < 1;
            }

            if ($needsInvoices) {
                $this->executeSqlFile($installer->getPath('source') . '/administrator/components/com_j2commerce/sql/install/mysql/invoicetemplates.sql');

                // Freshly-seeded rows may lag the currently-installed .html presets — overwrite immediately.
                $this->loadCoreTemplateSyncHelper();

                try {
                    (new CoreTemplateSyncHelper())->syncInvoiceTemplates();
                } catch (\Throwable $e) {
                    $this->debugLog('LOCALISATION: invoice templates sync error (see the j2commerce log)');
                    Log::add('Error syncing core invoice templates: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
                }
            }
        } catch (\Throwable $e) {
            $this->debugLog('LOCALISATION: invoice templates error (see the j2commerce log)');
            Log::add('Error installing invoice templates: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }

        // Install guided tours if guided tours exist
        try {
            $guidedToursExist = (\in_array($prefix . 'guidedtours', $alltables) && \in_array($prefix . 'guidedtour_steps', $alltables));

            if ($guidedToursExist) {
                $this->executeSqlFile($installer->getPath('source') . '/administrator/components/com_j2commerce/sql/install/mysql/guidedtours.sql');
            }
        } catch (\Throwable $e) {
            $this->debugLog('LOCALISATION: guided tours error (see the j2commerce log)');
            Log::add('Error installing guided tours: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }
    }

    private function executeSqlFile(string $sqlPath): void
    {
        if (!File::exists($sqlPath)) {
            $this->debugLog("SQL FILE: not found: {$sqlPath}");
            return;
        }

        $this->debugLog("SQL FILE: executing {$sqlPath}");
        $db      = Factory::getContainer()->get(DatabaseInterface::class);
        $queries = DatabaseDriver::splitSql(file_get_contents($sqlPath));
        $this->debugLog("SQL FILE: " . \count($queries) . " queries found");

        $executed = 0;
        $skipped  = 0;
        foreach ($queries as $query) {
            $query = trim($query);
            if ($query !== '' && $query[0] !== '#') {
                try {
                    $db->setQuery($query);
                    $db->execute();
                    $executed++;
                } catch (\Throwable $e) {
                    $this->debugLog("SQL ERROR in {$sqlPath} (see the j2commerce log)");
                    Log::add('SQL Error: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
                }
            } else {
                $skipped++;
            }
        }
        $this->debugLog("SQL FILE: {$executed} executed, {$skipped} skipped");
    }

    // ── Customer-upload storage tree (Issue #1056) ─────────────────────────────

    /**
     * Create the files/com_j2commerce/ storage tree with .htaccess protection.
     * Idempotent — re-runs safely on every install + update.
     *
     * @since  6.3.0
     */
    private function ensureFilesFolder(): void
    {
        // Same manual include as the seed helpers: on a fresh install the PSR-4 map for this
        // namespace is built at the start of the request, before the component exists.
        $helperFile = JPATH_ADMINISTRATOR . '/components/com_j2commerce/src/Helper/AttachmentDenyFileHelper.php';

        if (!class_exists(AttachmentDenyFileHelper::class) && file_exists($helperFile)) {
            require_once $helperFile;
        }

        // Normalised the same way ConfigHelper::getAttachmentPath() does, including its
        // fallback for a value that normalises away entirely (a lone '/'), so the installer
        // and the runtime never disagree about which directory the config names.
        $relative = trim(str_replace('\\', '/', $this->readAttachmentFolderPath()), '/');
        $relative = $relative !== '' ? $relative : AttachmentDenyFileHelper::defaultPath();
        $resolved = $this->resolveAttachmentRoot($relative);

        // Nothing is written for a path that will not confine. Returning here leaves the tree
        // unmade rather than dropping a deny-all ruleset somewhere it was never meant to go.
        if ($resolved === null) {
            $message = 'The configured attachment folder path could not be created or does not resolve '
                . 'inside the site root. The upload storage tree was not created and no deny files were '
                . 'written. Correct the attachment folder path in the J2Commerce options.';

            // Enqueued as well as logged: category j2commerce matches no logger on a default
            // site, and an unprotected upload tree must not be announced only where nobody reads.
            $this->debugLog('ENSURE FILES FOLDER: configured path could not be created or does not resolve inside the site root — skipped');
            Log::add($message, Log::WARNING, 'com_j2commerce');
            Factory::getApplication()->enqueueMessage($message, 'warning');

            return;
        }

        [$root, $createdNow] = $resolved;

        $owned = AttachmentDenyFileHelper::ownsTree(
            $root,
            $createdNow,
            $relative === AttachmentDenyFileHelper::defaultPath()
        );

        foreach (['', '/tmp', '/orders'] as $sub) {
            $dir = $root . $sub;

            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                $this->debugLog("ENSURE FILES FOLDER: failed to create {$dir}");
                continue;
            }

            $this->writeFileIfMissing($dir . '/index.html', '<!DOCTYPE html><title></title>');
        }

        // Deny the whole tree: every legitimate read is streamed by PHP, nothing links to a URL here.
        AttachmentDenyFileHelper::writeDenyPair($root, $relative, $owned, fn (string $message) => $this->debugLog($message));

        // Recorded once the tree is known to resolve, so the site keeps naming this directory
        // instead of re-deriving it: the derived default follows Joomla's own file storage
        // location and the presence of the legacy tree, either of which can move afterwards
        // and leave already-stored files unresolvable and outside the retention cleanup.
        $this->persistAttachmentFolderPath($relative);

        if (!$owned) {
            // The tree stays usable for uploads but carries no deny pair, and the README is
            // withheld so a foreign directory is never marked as J2Commerce's for later runs.
            Factory::getApplication()->enqueueMessage(
                'The configured attachment folder is a pre-existing directory that J2Commerce does not own, '
                    . 'so no web-access deny files were written into it. Protect it in your web server '
                    . 'configuration, or point the attachment folder path at a dedicated directory.',
                'warning'
            );

            $this->debugLog("ENSURE FILES FOLDER: tree at {$root} ready (deny files withheld — directory not owned)");

            return;
        }

        $this->debugLog("ENSURE FILES FOLDER: tree at {$root} ready");
    }

    /**
     * Cover the downloadable product files that are already stored.
     *
     * ensureFilesFolder() denies the attachment root, but 'images' is an allowed download
     * root too, and files recorded under it predate the save-side write — no later run
     * would otherwise reach them until each product happens to be re-saved.
     *
     * @since  6.6.0
     */
    private function protectStoredDownloadFiles(): void
    {
        $helperFile = JPATH_ADMINISTRATOR . '/components/com_j2commerce/src/Helper/DownloadHelper.php';

        if (!class_exists(DownloadHelper::class) && file_exists($helperFile)) {
            require_once $helperFile;
        }

        if (!class_exists(DownloadHelper::class)) {
            $this->debugLog('PROTECT DOWNLOAD FILES: DownloadHelper unavailable — skipped');

            return;
        }

        // A fresh install has no table yet, and an update must not die here. It must not pass
        // silently either: whoever ran the update is the only one in a position to act on it.
        try {
            DownloadHelper::protectRecordedFiles(fn (string $message) => $this->debugLog($message));
        } catch (\Throwable $e) {
            $this->debugLog('PROTECT DOWNLOAD FILES: skipped');

            Log::add(
                'Stored downloadable files were not checked for direct web access: ' . $e->getMessage(),
                Log::ERROR,
                'com_j2commerce'
            );

            Factory::getApplication()->enqueueMessage(
                'J2Commerce could not check that the downloadable files already stored are denied direct '
                    . 'web access. Open a product with downloadable files and save it to try again.',
                'warning'
            );

            return;
        }

        $this->debugLog('PROTECT DOWNLOAD FILES: stored files checked');
    }

    /**
     * Pin the resolved storage root into the attachmentfolderpath param when the component
     * names none of its own, merged into the stored params rather than replacing them. The
     * value written is the one every consumer resolves to right now, so nothing already on
     * disk moves; what changes is that a later Global Configuration edit, or the legacy tree
     * appearing or disappearing, no longer moves the root out from under stored files.
     *
     * @since  6.5.0
     */
    private function persistAttachmentFolderPath(string $relative): void
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        $query = $db->getQuery(true)
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_j2commerce'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
        $db->setQuery($query);

        $registry = new Registry((string) ($db->loadResult() ?: ''));

        if (trim((string) $registry->get('attachmentfolderpath', '')) !== '') {
            return;
        }

        $registry->set('attachmentfolderpath', $relative);
        $params = $registry->toString();

        $update = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_j2commerce'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->bind(':params', $params);
        $db->setQuery($update);
        $db->execute();

        $this->debugLog("ENSURE FILES FOLDER: recorded attachmentfolderpath = {$relative}");
    }

    /**
     * Absolute, confined on-disk root for the upload tree plus whether this run created it,
     * or null when the configured value will not resolve inside the site.
     *
     * trim($value, '/') strips slash characters from the ends only — it never removes a '..'
     * segment — so the path has to be confined rather than merely trimmed. The prefix test
     * appends a separator so a sibling directory whose name starts with the root's is not
     * accepted, and the root itself is rejected: denying it would 403 the whole site.
     *
     * @return array{0: string, 1: bool}|null
     */
    private function resolveAttachmentRoot(string $relative): ?array
    {
        if (
            $relative === ''
            || $relative === '.'
            || \in_array('..', explode('/', $relative), true)
            || preg_match('#^[a-zA-Z]:#', $relative)
        ) {
            return null;
        }

        $absolute = JPATH_ROOT . '/' . $relative;
        $created  = !is_dir($absolute) && @mkdir($absolute, 0755, true);

        if (!$created && !is_dir($absolute)) {
            $this->debugLog("ENSURE FILES FOLDER: could not create {$absolute}");

            return null;
        }

        $real     = realpath($absolute);
        $rootReal = realpath(JPATH_ROOT);

        if ($real === false || $rootReal === false) {
            return null;
        }

        $real     = rtrim(str_replace('\\', '/', $real), '/');
        $rootReal = rtrim(str_replace('\\', '/', $rootReal), '/');

        if ($real === $rootReal || !str_starts_with($real . '/', $rootReal . '/')) {
            return null;
        }

        return [$real, $created];
    }

    /** Read attachmentfolderpath from com_j2commerce params with safe fallback. */
    private function readAttachmentFolderPath(): string
    {
        $default = AttachmentDenyFileHelper::defaultPath();
        $db      = Factory::getContainer()->get(DatabaseInterface::class);

        $query = $db->getQuery(true)
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_j2commerce'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));
        $db->setQuery($query);

        $params = (string) ($db->loadResult() ?: '');
        $value  = trim((string) (new Registry($params))->get('attachmentfolderpath', ''));

        return $value !== '' ? $value : $default;
    }

    /** Write file only if it doesn't already exist. Logs and continues on failure. */
    private function writeFileIfMissing(string $path, string $contents): void
    {
        if (file_exists($path)) {
            return;
        }

        $this->writeFileOverwrite($path, $contents);
    }

    /** Write file, overwriting any existing copy. Logs and continues on failure. */
    private function writeFileOverwrite(string $path, string $contents): void
    {
        if (@file_put_contents($path, $contents) === false) {
            // Surfaced to the configured logger as well as the trace: a failed deny-file write
            // leaves the tree readable over HTTP, which the trace alone would never announce.
            $this->debugLog("ENSURE FILES FOLDER: failed to write {$path}");
            Log::add('Failed to write ' . $path, Log::WARNING, 'com_j2commerce');
        }
    }
}

// InstallerAdapter::setupScriptfile() takes the value this file returns. Returning the instance
// is what selects the InstallerScriptInterface path; without it Joomla falls back to loading the
// class by name and wrapping it in LegacyInstallerScript, which emits a deprecation notice.
return new Com_J2commerceInstallerScript();
