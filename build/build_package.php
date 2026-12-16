<?php

declare(strict_types=1);

/**
 * J2Commerce Package Builder
 *
 * Produces a Joomla 6 type="package" ZIP containing inner ZIPs for each
 * sub-extension. Joomla's native package installer handles installation.
 *
 * @package     J2Commerce
 * @subpackage  build
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

require_once __DIR__ . '/inc/cli_guard.php';
requireCli();

// ── Configuration ──────────────────────────────────────────────────────────────

$joomlaRoot = dirname(__DIR__);
$outputDir  = $joomlaRoot . '/docs/packages';
$buildDir   = __DIR__;
$tempDir    = sys_get_temp_dir() . '/j2commerce_pkg_build_' . time();

// Read base version from j2commerce.xml manifest
$manifestPath = $joomlaRoot . '/administrator/components/com_j2commerce/j2commerce.xml';
$manifestContent = file_get_contents($manifestPath);
if (!preg_match('/<version>([^<]+)<\/version>/', $manifestContent, $matches)) {
    die("ERROR: Could not find <version> in j2commerce.xml\n");
}
// Base version = the first three dot-segments only. Any 4th segment in the
// manifest (a previously stamped dev-build digit) is stripped, so re-reading a
// stamped manifest can never compound into a 5-digit version.
$versionParts = explode('.', trim($matches[1]));
$baseVersion  = implode('.', array_slice($versionParts, 0, 3));
$baseVersionDashed = str_replace('.', '-', $baseVersion);

// ── Release tag ──────────────────────────────────────────────────────────────
// Pass --release=X.Y.Z (or --release X.Y.Z) to produce a clean release package
// instead of a dev build. The supplied version is used verbatim; the build
// counter is not incremented and no 4th digit is appended.
//
//   php build/build_package.php --release=6.5.1
//   php build/build_package.php --release 6.5.1
//
$releaseVersion       = null;
$releaseVersionDashed = '';
$argv ??= [];
foreach ($argv as $i => $arg) {
    if (preg_match('/^--release=(.+)$/', $arg, $rm)) {
        $releaseVersion = trim($rm[1]);
        break;
    }
    if ($arg === '--release' && isset($argv[$i + 1])) {
        $releaseVersion = trim($argv[$i + 1]);
        break;
    }
}

// ── Minified twins ───────────────────────────────────────────────────────────
// Pass --no-minify to build a source-only package (identical to the pre-twin
// output) for emergencies. Default: minify is on and esbuild is required.
$minifyEnabled = !\in_array('--no-minify', $argv, true);

$counterFile   = $buildDir . '/.devbuild.json';
$buildCounters = [];

if ($releaseVersion !== null) {
    if (!preg_match('/^\d+\.\d+\.\d+$/', $releaseVersion)) {
        die("ERROR: --release version must be in MAJOR.MINOR.PATCH format (e.g. 6.5.1), got: {$releaseVersion}\n");
    }
    $version              = $releaseVersion;
    $releaseVersionDashed = str_replace('.', '-', $releaseVersion);
    $buildNum             = null; // not used in release mode
} else {
    // ── Dev build number ─────────────────────────────────────────────────────
    // The authoritative counter lives in build/.devbuild.json (keyed by base
    // version) so it keeps climbing even when docs/packages is cleared.
    // Existing package filenames are still scanned as a floor so a fresh counter
    // can never collide with an already-shipped build.
    if (is_file($counterFile)) {
        $decoded = json_decode((string) file_get_contents($counterFile), true);
        if (is_array($decoded)) {
            $buildCounters = $decoded;
        }
    }
    $trackedHighest = isset($buildCounters[$baseVersion]) ? (int) $buildCounters[$baseVersion] : 0;

    // Floor from existing package filenames (legacy `_beta_{N}` + current `-{N}`).
    $scanHighest = 0;
    foreach (['com_j2commerce_', 'pkg_j2commerce_'] as $prefix) {
        $base = $outputDir . '/' . $prefix . $baseVersionDashed;
        foreach (array_merge(glob($base . '_beta_*.zip') ?: [], glob($base . '-*.zip') ?: []) as $f) {
            if (preg_match('/(?:_beta_|-)(\d+)\.zip$/', $f, $m)) {
                $scanHighest = max($scanHighest, (int) $m[1]);
            }
        }
    }

    $buildNum = max($trackedHighest, $scanHighest) + 1;

    // Version stamped into the package manifests + version.php (e.g. 6.3.2.7) so
    // 3rd-party extensions and the admin footer can identify the exact dev build.
    // The 4th digit only ever exists inside the built package — repo source files
    // (j2commerce.xml, version.php) are never modified by this script.
    $version = $baseVersion . '.' . $buildNum;
}

$excludePatterns = [
    '.git', '.gitignore', '.github', '.claude',
    'node_modules', 'tests', '__tests__',
    '.DS_Store', 'Thumbs.db',
    'composer.json', 'composer.lock',
    'package.json', 'package-lock.json',
    '.editorconfig', '.php-cs-fixer.php', 'phpunit.xml', 'phpcs.xml',
    '.env', 'docs', 'build',
    // Installer output from non-core extensions that happens to sit inside the
    // core component tree on a dev site. Each is deployed by its owning plugin's
    // installer (and removed on uninstall), so bundling the dev machine's copies
    // ships menu item types for extensions the customer never bought.
    'vendorapply',
    'wishlistsave',
    'tmpl/products/wishlist.php',
    'tmpl/products/wishlist.xml',
    'marketplace_apply',
    'marketplace_dashboard',
    'marketplace_store',
    'marketplace_vendors',
    'tmpl/products/searchresults.php',
    'tmpl/products/searchresults.xml',
];

// ── Sub-extension definitions ─────────────────────────────────────────────────

$plugins = [
    ['group' => 'system',      'element' => 'j2commerce'],
    ['group' => 'actionlog',   'element' => 'j2commerce'],
    ['group' => 'console',     'element' => 'j2commerce'],
    ['group' => 'content',     'element' => 'j2commerce'],
    ['group' => 'finder',      'element' => 'j2commerce'],
    ['group' => 'installer',   'element' => 'j2commerce'],
    ['group' => 'task',        'element' => 'j2commerce'],
    ['group' => 'user',        'element' => 'j2commerce'],
    ['group' => 'webservices', 'element' => 'j2commerce'],
    ['group' => 'schemaorg',   'element' => 'ecommerce'],
    ['group' => 'j2commerce',  'element' => 'app_bootstrap5'],
    ['group' => 'j2commerce',  'element' => 'app_flexivariable'],
    ['group' => 'j2commerce',  'element' => 'app_diagnostics'],
    ['group' => 'j2commerce',  'element' => 'app_localization_data'],
    ['group' => 'j2commerce',  'element' => 'app_currencyupdater'],
    ['group' => 'j2commerce',  'element' => 'app_uikit'],
    ['group' => 'j2commerce',  'element' => 'payment_cash'],
    ['group' => 'j2commerce',  'element' => 'payment_moneyorder'],
    ['group' => 'j2commerce',  'element' => 'payment_banktransfer'],
    ['group' => 'j2commerce',  'element' => 'payment_paypal'],
    ['group' => 'j2commerce',  'element' => 'shipping_standard'],
    ['group' => 'j2commerce',  'element' => 'shipping_free'],
    ['group' => 'j2commerce',  'element' => 'report_itemised'],
    ['group' => 'j2commerce',  'element' => 'report_products'],
    ['group' => 'sampledata',  'element' => 'j2commerce'],
];

$adminModules = [
    'mod_j2commerce_menu',
    'mod_j2commerce_orders',
    'mod_j2commerce_quickicons',
    'mod_j2commerce_stats',
];

$siteModules = [
    'mod_j2commerce_cart',
    'mod_j2commerce_currency',
    'mod_j2commerce_products',
    'mod_j2commerce_relatedproducts',
];

// ── Helper Functions ───────────────────────────────────────────────────────────

function shouldExclude(string $path, array $patterns): bool
{
    $normalized = str_replace('\\', '/', $path);
    $parts      = explode('/', $normalized);

    foreach ($patterns as $pattern) {
        if (str_contains($pattern, '/')) {
            // Slash-bearing pattern: match against full relative path or suffix.
            if ($normalized === $pattern || str_ends_with($normalized, '/' . $pattern)) {
                return true;
            }
            continue;
        }

        if (in_array($pattern, $parts, true)) {
            return true;
        }
    }

    return false;
}

/**
 * Repo-relative paths git tracks. The package is built from these alone: anything else under a
 * ship root (installer output from other extensions, ignored vendor drops, caches) stays out.
 */
function gitTrackedFiles(): array
{
    static $tracked = null;

    if ($tracked !== null) {
        return $tracked;
    }

    $root  = str_replace('\\', '/', \dirname(__DIR__));
    $lines = [];
    $code  = 0;
    exec('git -c core.quotepath=off -C ' . escapeshellarg($root) . ' ls-files 2>&1', $lines, $code);

    if ($code !== 0 || $lines === []) {
        die("ERROR: git ls-files failed in {$root} — the package is built from git-tracked files only\n");
    }

    return $tracked = array_fill_keys($lines, true);
}

function collectFiles(string $baseDir, array $excludePatterns, bool $excludeZips = false): array
{
    $files    = [];
    $baseDir  = rtrim(str_replace('\\', '/', $baseDir), '/');
    $repoRoot = str_replace('\\', '/', \dirname(__DIR__)) . '/';
    $tracked  = gitTrackedFiles();

    if (!is_dir($baseDir)) {
        echo "  WARNING: Directory not found: {$baseDir}\n";
        return $files;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($baseDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );

    foreach ($iterator as $file) {
        $filePath = str_replace('\\', '/', $file->getPathname());
        $relativePath = substr($filePath, strlen($baseDir) + 1);

        if (shouldExclude($relativePath, $excludePatterns)) {
            continue;
        }

        $repoPath = str_starts_with($filePath, $repoRoot) ? substr($filePath, \strlen($repoRoot)) : $filePath;

        if (!isset($tracked[$repoPath])) {
            $GLOBALS['untrackedSkipped'][] = $repoPath;
            continue;
        }

        if ($excludeZips && strtolower(pathinfo($filePath, PATHINFO_EXTENSION)) === 'zip') {
            continue;
        }

        $files[$relativePath] = $filePath;
    }

    return $files;
}

function stampVersion(string $xmlContent, string $version): string
{
    return preg_replace(
        '/<version>[^<]*<\/version>/',
        '<version>' . $version . '</version>',
        $xmlContent
    );
}

function stampVersionPhp(string $phpContent, string $version): string
{
    return preg_replace(
        "/define\s*\(\s*['\"]J2COMMERCE_VERSION['\"]\s*,\s*['\"][^'\"]*['\"]\s*\)/",
        "define('J2COMMERCE_VERSION', '" . $version . "')",
        $phpContent
    );
}

function stripUpdateServers(string $xmlContent): string
{
    return preg_replace('/<updateservers>.*?<\/updateservers>/s', '', $xmlContent);
}

function fixMediaFolder(string $xmlContent): string
{
    return str_replace(
        '<media destination="com_j2commerce" folder="media">',
        '<media destination="com_j2commerce" folder="media/com_j2commerce">',
        $xmlContent
    );
}

function formatSize(int $bytes): string
{
    if ($bytes >= 1048576) {
        return sprintf('%.2f MB', $bytes / 1048576);
    }
    return sprintf('%.1f KB', $bytes / 1024);
}

function findEsbuild(string $joomlaRoot): ?string
{
    $env = getenv('J2C_ESBUILD');

    $candidates = array_filter([
        $env !== false ? $env : null,
        $joomlaRoot . '/build/node_modules/@esbuild/win32-x64/esbuild.exe',
        $joomlaRoot . '/build/node_modules/.bin/esbuild',
        $joomlaRoot . '/node_modules/@esbuild/win32-x64/esbuild.exe',
        $joomlaRoot . '/node_modules/.bin/esbuild',
    ]);

    foreach ($candidates as $bin) {
        if (is_file($bin)) {
            return $bin;
        }
    }

    return null;
}

function minifyFile(string $esbuild, string $absPath): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'j2cmin');
    exec(
        '"' . $esbuild . '" "' . $absPath . '" --minify --charset=utf8 --log-level=error --outfile="' . $tmp . '" 2>&1',
        $output,
        $code
    );

    if ($code !== 0 || filesize($tmp) === 0) {
        @unlink($tmp);
        die("\nERROR: esbuild failed on {$absPath}:\n  " . implode("\n  ", $output) . "\n(Use --no-minify to build without twins.)\n");
    }

    $minified = file_get_contents($tmp);
    @unlink($tmp);

    return $minified;
}

/** Adds foo.min.js|css beside an already-added media file. Vendor and pre-minified files are skipped. */
function addMinifiedTwin(ZipArchive $zip, ?string $esbuild, string $absPath, string $zipRel): void
{
    if ($esbuild === null || !preg_match('/\.(js|css)$/', $zipRel) || preg_match('/\.min\.(js|css)$/', $zipRel)) {
        return;
    }

    if (\in_array('vendor', explode('/', str_replace('\\', '/', $zipRel)), true)) {
        return;
    }

    // A committed twin ships as-is (libraries/j2commerce/media/js has three).
    $committedTwin = preg_replace('/\.(js|css)$/', '.min.$1', $absPath);
    if (is_file($committedTwin)) {
        if (filemtime($committedTwin) < filemtime($absPath)) {
            echo "  WARNING: committed twin older than source: {$committedTwin}\n";
        }
        return;
    }

    $zip->addFromString(preg_replace('/\.(js|css)$/', '.min.$1', $zipRel), minifyFile($esbuild, $absPath));
}

function removeDir(string $dir): void
{
    if (!is_dir($dir)) return;
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

// ── SQL Alignment Validation ──────────────────────────────────────────────────

function validateSqlAlignment(string $sqlDir, string $manifestVersion): void
{
    $files = glob($sqlDir . '/*.sql');
    $highest = '0.0.0';

    foreach ($files as $file) {
        $ver = pathinfo($file, PATHINFO_FILENAME);
        if (version_compare($ver, $highest, '>')) {
            $highest = $ver;
        }
    }

    // Extract base MAJOR.MINOR.PATCH from the highest SQL filename.
    // Handles both old sub-version pattern (6.1.3.6) and new date
    // pattern (6.1.5-2026-04-04). Strip date suffix first, then
    // take only the first 3 numeric segments.
    $highestBase = explode('-', $highest, 2)[0];
    $highestParts = explode('.', $highestBase);
    $highestBase = implode('.', array_slice($highestParts, 0, 3));

    if (version_compare($highestBase, $manifestVersion, '>')) {
        die(
            "\nERROR: SQL alignment failure!\n" .
            "  Highest SQL update file: {$highest}\n" .
            "  Manifest version:        {$manifestVersion}\n" .
            "  The highest SQL base version ({$highestBase}) exceeds the manifest version.\n" .
            "  Bump the manifest version or remove/rename the SQL file.\n\n"
        );
    }

    echo "SQL alignment OK: highest={$highest}, manifest={$manifestVersion}\n";
}

// ── Inner ZIP Builders ────────────────────────────────────────────────────────

function buildComponentZip(string $joomlaRoot, string $tempDir, string $version, array $excludePatterns, ?string $esbuild): string
{
    $zipPath = $tempDir . '/com_j2commerce.zip';
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
        die("ERROR: Failed to create {$zipPath}\n");
    }

    $adminDir = $joomlaRoot . '/administrator/components/com_j2commerce';
    $count = 0;

    // 1. Manifest at root (version-stamped, update servers stripped, media folder fixed)
    $manifestContent = file_get_contents($adminDir . '/j2commerce.xml');
    $manifestContent = stampVersion($manifestContent, $version);
    $manifestContent = stripUpdateServers($manifestContent);
    $manifestContent = fixMediaFolder($manifestContent);
    $zip->addFromString('j2commerce.xml', $manifestContent);
    $count++;

    // 2. Script at root
    $scriptPath = $adminDir . '/script.j2commerce.php';
    if (file_exists($scriptPath)) {
        $zip->addFile($scriptPath, 'script.j2commerce.php');
        $count++;
    }

    // 3. Admin component files (excluding manifest and script already at root)
    $skipRootFiles = ['j2commerce.xml', 'script.j2commerce.php'];
    $adminFiles = collectFiles($adminDir, $excludePatterns);

    foreach ($adminFiles as $rel => $absPath) {
        if (in_array($rel, $skipRootFiles, true)) {
            continue;
        }
        if ($rel === 'version.php') {
            $content = file_get_contents($absPath);
            $content = stampVersionPhp($content, $version);
            $zip->addFromString('administrator/components/com_j2commerce/' . $rel, $content);
        } else {
            $zip->addFile($absPath, 'administrator/components/com_j2commerce/' . $rel);
        }
        $count++;
    }

    // 4. Site component files
    $siteDir = $joomlaRoot . '/components/com_j2commerce';
    $siteFiles = collectFiles($siteDir, $excludePatterns);
    foreach ($siteFiles as $rel => $absPath) {
        $zip->addFile($absPath, 'components/com_j2commerce/' . $rel);
        $count++;
    }

    // 4b. API component files (web services endpoints)
    $apiDir = $joomlaRoot . '/api/components/com_j2commerce';
    if (is_dir($apiDir)) {
        $apiFiles = collectFiles($apiDir, $excludePatterns);
        foreach ($apiFiles as $rel => $absPath) {
            $zip->addFile($absPath, 'api/components/com_j2commerce/' . $rel);
            $count++;
        }
    }

    // 5. Media files
    $mediaDir = $joomlaRoot . '/media/com_j2commerce';
    $mediaFiles = collectFiles($mediaDir, $excludePatterns);
    foreach ($mediaFiles as $rel => $absPath) {
        $zip->addFile($absPath, 'media/com_j2commerce/' . $rel);
        addMinifiedTwin($zip, $esbuild, $absPath, 'media/com_j2commerce/' . $rel);
        $count++;
    }

    // Admin language files are NOT bundled here. Joomla's installer deploys them from
    // the <administration><languages> block in the manifest, which sources them from
    // administrator/components/com_j2commerce/language/{tag}/ (already added above).
    // Files placed at administrator/language/** inside the zip are declared nowhere in
    // the manifest, so Installer::parseLanguages() never reads them — they were extracted
    // to the temp dir and discarded, costing ~1.8 MB compressed for no effect.
    // Note that parseLanguages() only installs a locale whose folder already exists
    // (the core language pack must be installed first); bundling files here never
    // changed that, because the installer ignores undeclared paths either way.

    $zip->close();
    echo "  com_j2commerce.zip ({$count} files)\n";
    return $zipPath;
}

function buildPluginZip(string $joomlaRoot, string $tempDir, string $group, string $element, string $version, array $excludePatterns, ?string $esbuild): ?string
{
    $sourceDir = $joomlaRoot . '/plugins/' . $group . '/' . $element;
    if (!is_dir($sourceDir)) {
        echo "  WARNING: Plugin not found: {$group}/{$element}\n";
        return null;
    }

    $zipName = 'plg_' . $group . '_' . $element . '.zip';
    $zipPath = $tempDir . '/' . $zipName;
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
        die("ERROR: Failed to create {$zipPath}\n");
    }

    $files = collectFiles($sourceDir, $excludePatterns, true);
    $count = 0;

    foreach ($files as $rel => $absPath) {
        if (preg_match('/^[^\/]+\.xml$/', $rel)) {
            $content = file_get_contents($absPath);
            $content = stampVersion($content, $version);
            $content = stripUpdateServers($content);
            $zip->addFromString($rel, $content);
        } else {
            $zip->addFile($absPath, $rel);
            if (str_starts_with($rel, 'media/')) {
                addMinifiedTwin($zip, $esbuild, $absPath, $rel);
            }
        }
        $count++;
    }

    $zip->close();
    echo "  {$zipName} ({$count} files)\n";
    return $zipPath;
}

function buildModuleZip(string $joomlaRoot, string $tempDir, string $module, string $client, string $version, array $excludePatterns): ?string
{
    $sourceDir = ($client === 'administrator')
        ? $joomlaRoot . '/administrator/modules/' . $module
        : $joomlaRoot . '/modules/' . $module;

    if (!is_dir($sourceDir)) {
        echo "  WARNING: Module not found: {$module} (client={$client})\n";
        return null;
    }

    $zipPath = $tempDir . '/' . $module . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
        die("ERROR: Failed to create {$zipPath}\n");
    }

    $files = collectFiles($sourceDir, $excludePatterns);
    $count = 0;

    foreach ($files as $rel => $absPath) {
        if (preg_match('/^[^\/]+\.xml$/', $rel)) {
            $content = file_get_contents($absPath);
            $content = stampVersion($content, $version);
            $zip->addFromString($rel, $content);
        } else {
            $zip->addFile($absPath, $rel);
        }
        $count++;
    }

    $zip->close();
    echo "  {$module}.zip ({$count} files)\n";
    return $zipPath;
}

function buildLibraryZip(string $joomlaRoot, string $tempDir, string $version, array $excludePatterns, string $libName = 'j2commerce', ?string $esbuild = null): string
{
    $sourceDir = $joomlaRoot . '/libraries/' . $libName;
    $zipPath = $tempDir . '/lib_' . $libName . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
        die("ERROR: Failed to create {$zipPath}\n");
    }

    $files = collectFiles($sourceDir, $excludePatterns);
    $count = 0;

    foreach ($files as $rel => $absPath) {
        if (preg_match('/^[^\/]+\.xml$/', $rel)) {
            $content = file_get_contents($absPath);
            $content = stampVersion($content, $version);
            $zip->addFromString($rel, $content);
        } elseif (str_ends_with($rel, 'src/Version.php')) {
            $content = file_get_contents($absPath);
            $content = preg_replace("/(const\s+VERSION\s*=\s*')[^']*(')/", '${1}' . $version . '${2}', $content);
            $zip->addFromString($rel, $content);
        } else {
            $zip->addFile($absPath, $rel);
            if (str_starts_with($rel, 'media/')) {
                addMinifiedTwin($zip, $esbuild, $absPath, $rel);
            }
        }
        $count++;
    }

    $zip->close();
    echo "  lib_{$libName}.zip ({$count} files)\n";
    return $zipPath;
}

// ── Package Manifest Generator ────────────────────────────────────────────────

function createPackageManifest(string $version, array $plugins, array $adminModules, array $siteModules, string $joomlaRoot): string
{
    $xml = '<?xml version="1.0" encoding="utf-8"?>' . "\n";
    $xml .= '<extension type="package" method="upgrade">' . "\n";
    $xml .= '    <name>J2Commerce</name>' . "\n";
    $xml .= '    <packagename>j2commerce</packagename>' . "\n";
    $xml .= '    <author>J2Commerce, LLC</author>' . "\n";
    $xml .= '    <creationDate>' . date('Y-m') . '</creationDate>' . "\n";
    $xml .= '    <copyright>(C)2024-2026 J2Commerce, LLC. All rights reserved.</copyright>' . "\n";
    $xml .= '    <authorEmail>support@j2commerce.com</authorEmail>' . "\n";
    $xml .= '    <authorUrl>https://www.j2commerce.com</authorUrl>' . "\n";
    $xml .= '    <version>' . $version . '</version>' . "\n";
    $xml .= '    <license>GNU General Public License version 2 or later; see LICENSE.txt</license>' . "\n";
    $xml .= '    <description>PKG_J2COMMERCE_DESCRIPTION</description>' . "\n";
    $xml .= "\n";
    $xml .= '    <blockChildUninstall>true</blockChildUninstall>' . "\n";
    $xml .= '    <scriptfile>script.pkg_j2commerce.php</scriptfile>' . "\n";
    $xml .= "\n";
    $xml .= '    <files>' . "\n";

    // Component first
    $xml .= '        <file type="component" id="com_j2commerce">com_j2commerce.zip</file>' . "\n";

    // Library
    $xml .= '        <file type="library" id="j2commerce">lib_j2commerce.zip</file>' . "\n";
    $xml .= '        <file type="library" id="j2commerceflow">lib_j2commerceflow.zip</file>' . "\n";

    // Plugins
    foreach ($plugins as $p) {
        $group = $p['group'];
        $element = $p['element'];
        $zipName = 'plg_' . $group . '_' . $element . '.zip';
        $xml .= '        <file type="plugin" group="' . $group . '" id="' . $element . '">' . $zipName . '</file>' . "\n";
    }

    // Admin modules
    foreach ($adminModules as $mod) {
        $xml .= '        <file type="module" id="' . $mod . '" client="administrator">' . $mod . '.zip</file>' . "\n";
    }

    // Site modules
    foreach ($siteModules as $mod) {
        $xml .= '        <file type="module" id="' . $mod . '" client="site">' . $mod . '.zip</file>' . "\n";
    }

    $xml .= '    </files>' . "\n";
    $xml .= "\n";
    // Auto-discover package-level sys.ini files. Adding pkg_j2commerce.sys.ini to a
    // new locale folder (e.g. language/pt-BR/) registers it in the manifest with no
    // further edits.
    $xml .= '    <languages folder="language">' . "\n";

    $pkgLangRoot = $joomlaRoot . '/language';
    $pkgTags     = [];

    if (is_dir($pkgLangRoot)) {
        foreach (new DirectoryIterator($pkgLangRoot) as $entry) {
            if ($entry->isDot() || !$entry->isDir() || !preg_match('/^[a-z]{2}-[A-Z]{2}$/', $entry->getFilename())) {
                continue;
            }

            $tag = $entry->getFilename();

            if (file_exists($pkgLangRoot . '/' . $tag . '/pkg_j2commerce.sys.ini')) {
                $pkgTags[] = $tag;
            }
        }
    }

    sort($pkgTags);

    if ($pkgTags === []) {
        $pkgTags = ['en-GB'];
    }

    foreach ($pkgTags as $tag) {
        $xml .= '        <language tag="' . $tag . '">' . $tag . '/pkg_j2commerce.sys.ini</language>' . "\n";
    }

    $xml .= '    </languages>' . "\n";
    $xml .= "\n";
    $xml .= '    <changelogurl>https://updates.j2commerce.com/changelogs/193.xml</changelogurl>' . "\n";
    $xml .= '    <updateservers>' . "\n";
    $xml .= '        <server type="extension" priority="1" name="J2Commerce Package Updates">' . "\n";
    $xml .= '            https://updates.j2commerce.com/pkg_j2commerce.xml' . "\n";
    $xml .= '        </server>' . "\n";
    $xml .= '    </updateservers>' . "\n";
    $xml .= '</extension>' . "\n";

    return $xml;
}

// ── Main Build ─────────────────────────────────────────────────────────────────

echo "\n=== J2Commerce Package Builder (type=package) ===\n";
echo "Version: {$version}" . ($releaseVersion !== null ? " [RELEASE]" : "") . "\n";
echo "Build Number: " . ($releaseVersion !== null ? 'RELEASE' : $buildNum) . "\n";
echo "Joomla Root: {$joomlaRoot}\n\n";

passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/check_vendors.php') . ' --build-check');

// What is in the box: ship set vs git, artifact signatures, and known CVEs in composer packages,
// vendored JavaScript (OSV.dev) and Joomla core at the declared minimum and latest release (NVD),
// escalated by CISA KEV.
// Any CRITICAL or HIGH stops the build; there is no override flag.
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/check_package_surface.php') . ' --build-check', $surface);

if ($surface !== 0) {
    exit(1);
}

// Products are edited only in their article; a link to the standalone product form fails the build.
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/check_product_edit_links.php'), $productEditLinks);

if ($productEditLinks !== 0) {
    exit(1);
}

// Install-time email/invoice seed rows must match the .html presets they are generated from.
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/generate_template_sql.php') . ' --check', $templateSqlDrift);

if ($templateSqlDrift !== 0) {
    echo "Run: php build/generate_template_sql.php\n";
    exit(1);
}

@mkdir($outputDir, 0777, true);
@mkdir($tempDir, 0777, true);

// Validate SQL alignment
$sqlDir = $joomlaRoot . '/administrator/components/com_j2commerce/sql/updates/mysql';
validateSqlAlignment($sqlDir, $version);

// Check for unresolved merge conflict markers in all PHP source files
$conflictDirs = [
    $joomlaRoot . '/administrator/components/com_j2commerce',
    $joomlaRoot . '/components/com_j2commerce',
    $joomlaRoot . '/api/components/com_j2commerce',
    $joomlaRoot . '/libraries/j2commerce',
    $joomlaRoot . '/libraries/j2commerceflow',
];

foreach ($plugins as $p) {
    $conflictDirs[] = $joomlaRoot . '/plugins/' . $p['group'] . '/' . $p['element'];
}

foreach (array_merge($adminModules, $siteModules) as $mod) {
    $clientDir = in_array($mod, $adminModules) ? 'administrator/modules' : 'modules';
    $conflictDirs[] = $joomlaRoot . '/' . $clientDir . '/' . $mod;
}

$conflictFiles = [];

foreach ($conflictDirs as $dir) {
    if (!is_dir($dir)) {
        continue;
    }

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $contents = file_get_contents($file->getPathname());

        if (preg_match('/^<{7}\s/m', $contents) || preg_match('/^>{7}\s/m', $contents)) {
            $conflictFiles[] = str_replace($joomlaRoot . '/', '', $file->getPathname());
        }
    }
}

if (!empty($conflictFiles)) {
    die(
        "\nERROR: Unresolved merge conflict markers found!\n" .
        "  The following files contain <<<<<<< or >>>>>>> markers:\n" .
        implode("\n", array_map(fn($f) => "    - {$f}", $conflictFiles)) . "\n" .
        "  Resolve all conflicts before building.\n\n"
    );
}

echo "Conflict marker check OK\n";

$esbuild = null;
if ($minifyEnabled) {
    $esbuild = findEsbuild($joomlaRoot);
    if ($esbuild === null) {
        die("\nERROR: esbuild not found (npm install, or set J2C_ESBUILD, or pass --no-minify).\n");
    }
    echo "Minifying first-party assets with esbuild: {$esbuild}\n";
}

$finalZipName = ($releaseVersion !== null)
    ? "pkg_j2commerce_{$releaseVersionDashed}.zip"
    : "pkg_j2commerce_{$baseVersionDashed}-{$buildNum}.zip";
$finalZipPath = $outputDir . '/' . $finalZipName;
echo "\nBuilding: {$finalZipName}\n\n";

$innerZips = [];
$totalFiles = 0;

// ── 1. Build inner ZIPs ──────────────────────────────────────────────────────

echo "Building component ZIP...\n";
$innerZips[] = buildComponentZip($joomlaRoot, $tempDir, $version, $excludePatterns, $esbuild);

echo "\nBuilding library ZIP...\n";
$innerZips[] = buildLibraryZip($joomlaRoot, $tempDir, $version, $excludePatterns, esbuild: $esbuild);

echo "\nBuilding j2commerceflow library ZIP...\n";
$innerZips[] = buildLibraryZip($joomlaRoot, $tempDir, $version, $excludePatterns, 'j2commerceflow', $esbuild);

echo "\nBuilding plugin ZIPs...\n";
$pluginZipCount = 0;
foreach ($plugins as $plugin) {
    $result = buildPluginZip($joomlaRoot, $tempDir, $plugin['group'], $plugin['element'], $version, $excludePatterns, $esbuild);
    if ($result) {
        $innerZips[] = $result;
        $pluginZipCount++;
    }
}

echo "\nBuilding admin module ZIPs...\n";
foreach ($adminModules as $module) {
    $result = buildModuleZip($joomlaRoot, $tempDir, $module, 'administrator', $version, $excludePatterns);
    if ($result) {
        $innerZips[] = $result;
    }
}

echo "\nBuilding site module ZIPs...\n";
foreach ($siteModules as $module) {
    $result = buildModuleZip($joomlaRoot, $tempDir, $module, 'site', $version, $excludePatterns);
    if ($result) {
        $innerZips[] = $result;
    }
}

// ── 2. Assemble outer package ZIP ─────────────────────────────────────────────

echo "\nAssembling package ZIP...\n";

$outerZip = new ZipArchive();
if ($outerZip->open($finalZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    die("ERROR: Failed to create {$finalZipPath}\n");
}

// Package manifest (generated)
$pkgManifest = createPackageManifest($version, $plugins, $adminModules, $siteModules, $joomlaRoot);
$outerZip->addFromString('pkg_j2commerce.xml', $pkgManifest);

// Package install script
$pkgScript = $buildDir . '/script.pkg_j2commerce.php';
if (file_exists($pkgScript)) {
    $outerZip->addFile($pkgScript, 'script.pkg_j2commerce.php');
} else {
    echo "  WARNING: Package script not found at {$pkgScript}\n";
}

// Package language file (add directory entries so all extractors create the folder)
$outerZip->addEmptyDir('language');
$outerZip->addEmptyDir('language/en-GB');
$pkgLang = $buildDir . '/language/en-GB/pkg_j2commerce.sys.ini';
if (file_exists($pkgLang)) {
    $outerZip->addFile($pkgLang, 'language/en-GB/pkg_j2commerce.sys.ini');
    // Also add at root en-GB/ for Joomla 6 package installer compatibility
    $outerZip->addEmptyDir('en-GB');
    $outerZip->addFile($pkgLang, 'en-GB/pkg_j2commerce.sys.ini');
} else {
    echo "  WARNING: Package language file not found at {$pkgLang}\n";
}

// Add all inner ZIPs (flat, at package root)
foreach ($innerZips as $innerZipPath) {
    $name = basename($innerZipPath);
    $outerZip->addFile($innerZipPath, $name);
}

$outerZip->close();

// Persist the dev build counter only after the package was assembled, so a
// failed build does not burn a build number. Skipped for release builds.
if ($releaseVersion === null) {
    $buildCounters[$baseVersion] = $buildNum;
    file_put_contents(
        $counterFile,
        json_encode($buildCounters, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
    );
}

// ── 3. Summary ────────────────────────────────────────────────────────────────

$totalSize = filesize($finalZipPath);
$innerCount = count($innerZips);
$extTotal = 1 + 2 + $pluginZipCount + count($adminModules) + count($siteModules); // component + libraries + plugins + modules

echo "\n╔══════════════════════════════════════════════════════════════╗\n";
echo "║                  PACKAGE BUILD SUMMARY                       ║\n";
echo "╠══════════════════════════════════════════════════════════════╣\n";
printf("║  Package Type:     %-40s  ║\n", "type=\"package\" (Joomla native)");
printf("║  Build Number:     %-40s  ║\n", $releaseVersion !== null ? 'RELEASE' : $buildNum);
printf("║  Version:          %-40s  ║\n", $version);
printf("║  Extensions:       %-40s  ║\n", $extTotal . " (1 component + 2 libraries + " . $pluginZipCount . " plugins + " . (count($adminModules) + count($siteModules)) . " modules)");
printf("║  Inner ZIPs:       %-40s  ║\n", $innerCount);
printf("║  Total Size:       %-40s  ║\n", formatSize($totalSize));
printf("║  Output:           %-40s  ║\n", $finalZipName);
echo "╠══════════════════════════════════════════════════════════════╣\n";
echo "║  Inner ZIP Breakdown:                                        ║\n";
printf("║    %-42s %10s     ║\n", "Component (com_j2commerce.zip)", "1");
printf("║    %-42s %10s     ║\n", "Library (lib_j2commerce.zip)", "1");
printf("║    %-42s %10s     ║\n", "Library (lib_j2commerceflow.zip)", "1");
printf("║    %-42s %10s     ║\n", "Plugin ZIPs", $pluginZipCount);
printf("║    %-42s %10s     ║\n", "Admin module ZIPs", count($adminModules));
printf("║    %-42s %10s     ║\n", "Site module ZIPs", count($siteModules));
echo "╚══════════════════════════════════════════════════════════════╝\n";

$untrackedSkipped = array_unique($GLOBALS['untrackedSkipped'] ?? []);
if ($untrackedSkipped !== []) {
    $byDir = [];
    foreach ($untrackedSkipped as $path) {
        $byDir[\dirname($path)] = ($byDir[\dirname($path)] ?? 0) + 1;
    }
    ksort($byDir);
    echo "\nLeft out — not tracked by git (" . \count($untrackedSkipped) . " files):\n";
    foreach ($byDir as $dir => $n) {
        echo "  {$dir}/ ({$n})\n";
    }
}

// Tracked files still ship their working-tree bytes, so say when those differ from HEAD.
exec('git -c core.quotepath=off -C ' . escapeshellarg(str_replace('\\', '/', $joomlaRoot)) . ' diff --name-only HEAD', $modified);
if ($modified !== []) {
    echo "\nWARNING: " . \count($modified) . " tracked file(s) have uncommitted changes; any inside a ship root were packaged as they are on disk:\n";
    foreach ($modified as $path) {
        echo "  {$path}\n";
    }
}

// Clean up temp directory
removeDir($tempDir);

echo "\nPackage ready: {$finalZipPath}\n";
