#!/usr/bin/env php
<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

/**
 * Shipped-artifact surface audit + dependency advisory scan.
 *
 * The existing pre-build gates answer "is the code right". This one answers a
 * question nothing else in the pipeline asks: *what is actually in the box*.
 *
 * `build_package.php` walks each ship root against a `$excludePatterns`
 * deny-list and then keeps only what `git ls-files` tracks, so nothing that is
 * merely left inside an extension directory can reach a package. This gate
 * audits both halves: artifact signatures in what does ship, and what the build
 * leaves out, because a file shipped code still refers to breaks every install
 * when it was never committed.
 *
 * The dependency half answers the other question the build never asked: what
 * version of each vendored package is actually in the box, and does any
 * published advisory range cover it.
 *
 * Three public feeds extend the composer advisories:
 *   - OSV.dev for the vendored JavaScript dists (declared in build/vendors.json and in any
 *     <ship root>/**\/vendor/vendor.json), and as a second source for composer packages;
 *   - NVD for the Joomla core versions a merchant may run (the declared minimum and the
 *     latest release);
 *   - CISA KEV, which escalates any matched CVE that is being actively exploited to CRITICAL.
 *
 * Usage:
 *   php build/check_package_surface.php                 — full report
 *   php build/check_package_surface.php --build-check   — compact; exit 1 on CRITICAL or HIGH
 *   php build/check_package_surface.php --strict        — accepted for old callers; HIGH now always blocks
 *   php build/check_package_surface.php --deps          — composer advisories only
 *   php build/check_package_surface.php --js            — vendored JavaScript only
 *   php build/check_package_surface.php --core          — Joomla core versions only
 *   php build/check_package_surface.php --surface       — shipped-file audit only
 *   php build/check_package_surface.php --offline       — never touch the network
 *   php build/check_package_surface.php --refresh       — ignore the advisory cache
 *   php build/check_package_surface.php --json          — machine-readable
 *   php build/check_package_surface.php --self-test     — matcher and feed-parser tests
 *
 * A CRITICAL or HIGH advisory with no fixed release yet is accepted only through a reviewed
 * entry in build/surface-accepted.json that names its package and expires within 30 days.
 * Actively exploited (KEV) CVEs, feed outages and manifest findings cannot be accepted.
 *
 * A cached feed copy older than 7 days is not used: past that, the feed counts as unavailable.
 * NVD lists a CVE under the Joomla CPE only after analysis, so a CVE still awaiting analysis
 * is not matched by the core lane.
 *
 * Exit codes:
 *   0  clean, or findings below HIGH (accepted entries do not count)
 *   1  abort — CRITICAL or HIGH
 *   2  bad invocation / the gate could not determine the ship set
 */

declare(strict_types=1);

require_once __DIR__ . '/inc/cli_guard.php';
requireCli();

const ROOT_DIR       = __DIR__ . '/..';
const CACHE_TTL      = 86400;
const USER_AGENT     = 'j2commerce-package-surface-check';
const ACCEPT_MAX_DAY = 30;
const STALE_MAX      = 7 * 86400;
const CACHE_FORMAT   = 'v2';

/**
 * Where the advisory cache lives.
 *
 * `sys_get_temp_dir()` so it works on every checkout — a machine-specific path
 * makes the cache a silent no-op for everyone else, and every CI run then pays
 * a live round-trip for data that changes daily at most. Override with
 * J2C_SURFACE_CACHE when a build wants the cache somewhere it persists between
 * runs.
 */
function cacheFile(): string
{
    $override = getenv('J2C_SURFACE_CACHE');

    if (\is_string($override) && $override !== '') {
        return $override;
    }

    // NOT a predictable name directly in the shared temp root. On POSIX that is
    // /tmp, mode 1777, so any local user could pre-create the file with an empty
    // advisory set and a fresh timestamp — the scan would read it, report
    // "advisories: cache (date)", and suppress a finding that would otherwise
    // abort the build.
    $dir = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/j2c-surface-' . (string) getmyuid();

    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }

    // Windows ignores the mode and gives every user their own temp root anyway,
    // so this only bites on POSIX — which is exactly where a shared /tmp does.
    // A pre-existing directory we do not own, or one anybody can write to, is
    // not trustworthy: return an unwritable sentinel so both the read and the
    // write miss and the scan falls back to a live fetch. Degrading to slower
    // beats trusting a cache somebody else can seed.
    if (DIRECTORY_SEPARATOR === '/' && is_dir($dir)) {
        $stat = @stat($dir);

        if ($stat === false || $stat['uid'] !== getmyuid() || ($stat['mode'] & 0022) !== 0) {
            return '';
        }
    }

    return $dir . '/advisories.json';
}

/** The whole cache, loaded once per run; every feed keeps its own key prefix in it. */
function &cacheData(): array
{
    static $data = null;

    if ($data === null) {
        $file = cacheFile();
        $read = ($file !== '' && is_file($file)) ? json_decode((string) file_get_contents($file), true) : null;
        $data = \is_array($read) ? $read : [];
    }

    return $data;
}

function cacheSave(): void
{
    $file = cacheFile();

    // Entries from an older CACHE_FORMAT are dropped rather than carried forward.
    $keep = array_filter(cacheData(), static fn ($k) => str_starts_with((string) $k, CACHE_FORMAT . ':'), ARRAY_FILTER_USE_KEY);
    $json = json_encode($keep, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

    if ($file === '' || $json === false || !is_dir(\dirname($file))) {
        return;
    }

    // Write then rename, so a concurrent run never reads a half-written cache.
    $tmp = $file . '.tmp' . getmypid();

    if (@file_put_contents($tmp, $json) !== false && !@rename($tmp, $file)) {
        @unlink($tmp);
    }
}

/**
 * One feed read with the cache rules every lane shares: fresh cache wins, --offline never
 * touches the network, a failed fetch falls back to a STALE copy up to STALE_MAX old, and no
 * usable copy is UNAVAILABLE — never an empty "clean" result.
 *
 * @param callable(): ?array $fetch  null = the feed could not be read
 * @return array{data: ?array, source: string}
 */
function cachedFetch(string $key, string $label, bool $offline, bool $refresh, callable $fetch): array
{
    // Bump CACHE_FORMAT when what a fetch stores changes, so entries an older gate wrote are never read.
    $key   = CACHE_FORMAT . ':' . $key;
    $cache = &cacheData();
    // A fetched time that is not an integer, or lies in the future, is not one this script wrote: ignore the entry.
    $hit   = isset($cache[$key]['data']) && \is_int($cache[$key]['fetched'] ?? null) && $cache[$key]['fetched'] <= time() ? $cache[$key] : null;

    if (!$refresh && $hit !== null && (time() - $hit['fetched']) < CACHE_TTL) {
        return ['data' => $hit['data'], 'source' => 'cache (' . date('Y-m-d H:i', $hit['fetched']) . ')'];
    }

    $usable = $hit !== null && (time() - $hit['fetched']) < STALE_MAX;
    $reason = $offline ? '--offline' : $label . ' unreachable';

    $data   = $offline ? null : $fetch();

    if ($data === null) {
        return $usable
            ? ['data' => $hit['data'], 'source' => 'STALE cache (' . date('Y-m-d', $hit['fetched']) . ') — ' . $reason]
            : ['data' => null, 'source' => 'UNAVAILABLE — ' . $reason . ', no cache from the last ' . (STALE_MAX / 86400) . ' days'];
    }

    $cache[$key] = ['fetched' => time(), 'data' => $data];
    cacheSave();

    return ['data' => $data, 'source' => $label . ' (live)'];
}

/** Decoded JSON body, or null on any failure: network, non-2xx status or a body that is not JSON. */
function httpJson(string $url, ?array $post = null, array $headers = [], int $timeout = 20): ?array
{
    $accept = preg_grep('/^Accept:/i', $headers) ? '' : "Accept: application/json\r\n";
    $head   = 'User-Agent: ' . USER_AGENT . "\r\n" . $accept . implode('', array_map(static fn ($h) => $h . "\r\n", $headers));
    // No redirects: every endpoint answers directly, and a redirect would re-send the apiKey header.
    $opts   = ['timeout' => $timeout, 'follow_location' => false, 'ignore_errors' => true, 'header' => $head];

    if ($post !== null) {
        $opts['method']   = 'POST';
        $opts['header'] .= "Content-Type: application/json\r\n";
        $opts['content']  = json_encode($post, JSON_UNESCAPED_SLASHES);
    }

    $body = @file_get_contents($url, false, stream_context_create(['http' => $opts]));

    // PHP 8.4 added http_get_last_response_headers(); 8.5 deprecates the $http_response_header local.
    // DELETE WHEN: minimum supported PHP >= 8.4 (then drop the $http_response_header fallback).
    $lines  = \function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
    $status = 0;

    foreach ($lines as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $status = (int) $m[1];
        }
    }

    if ($body === false || $status < 200 || $status > 299) {
        return null;
    }

    $data = json_decode($body, true);

    return \is_array($data) ? $data : null;
}

/** Feed text made safe for a terminal: C0 and C1 control characters (escape sequences) become spaces. */
function feedText(mixed $value): string
{
    $s = (string) (\is_scalar($value) ? $value : '');

    return trim(preg_replace('/[\x00-\x1F\x7F\x{80}-\x{9F}]+/u', ' ', $s) ?? preg_replace('/[\x00-\x1F\x7F-\xFF]+/', ' ', $s));
}

/** CVSS 3.x base score from a vector string (FIRST spec §7.1), or null when the vector is not v3. */
function cvss3BaseScore(string $vector): ?float
{
    if (!preg_match('#^CVSS:3\.[01]/#', $vector)) {
        return null;
    }

    $m = [];
    foreach (explode('/', substr($vector, 9)) as $part) {
        [$k, $v] = array_pad(explode(':', $part, 2), 2, '');
        $m[$k]   = $v;
    }

    $changed = ($m['S'] ?? 'U') === 'C';
    $av      = ['N' => 0.85, 'A' => 0.62, 'L' => 0.55, 'P' => 0.2][$m['AV'] ?? ''] ?? null;
    $ac      = ['L' => 0.77, 'H' => 0.44][$m['AC'] ?? ''] ?? null;
    $pr      = ($changed ? ['N' => 0.85, 'L' => 0.68, 'H' => 0.5] : ['N' => 0.85, 'L' => 0.62, 'H' => 0.27])[$m['PR'] ?? ''] ?? null;
    $ui      = ['N' => 0.85, 'R' => 0.62][$m['UI'] ?? ''] ?? null;
    $cia     = ['H' => 0.56, 'L' => 0.22, 'N' => 0.0];
    $c       = $cia[$m['C'] ?? ''] ?? null;
    $i       = $cia[$m['I'] ?? ''] ?? null;
    $a       = $cia[$m['A'] ?? ''] ?? null;

    if (\in_array(null, [$av, $ac, $pr, $ui, $c, $i, $a], true)) {
        return null;
    }

    $iss     = 1 - ((1 - $c) * (1 - $i) * (1 - $a));
    $impact  = $changed ? 7.52 * ($iss - 0.029) - 3.25 * (($iss - 0.02) ** 15) : 6.42 * $iss;
    $exploit = 8.22 * $av * $ac * $pr * $ui;

    if ($impact <= 0) {
        return 0.0;
    }

    $raw = $changed ? min(1.08 * ($impact + $exploit), 10) : min($impact + $exploit, 10);

    // Spec "Roundup": smallest one-decimal value >= input, computed on integers to dodge float error.
    $int = (int) round($raw * 100000);

    return $int % 10000 === 0 ? $int / 100000.0 : (floor($int / 10000) + 1) / 10.0;
}

/** Missing score data maps to HIGH: an advisory nobody scored must not pass quietly. */
function severityFromScore(?float $score): string
{
    return match (true) {
        $score === null => 'HIGH',
        $score >= 9.0   => 'CRITICAL',
        $score >= 7.0   => 'HIGH',
        $score >= 4.0   => 'MEDIUM',
        default         => 'LOW',
    };
}

/** sha256 of the bytes with CRLF folded to LF, so a checkout's line-ending setting cannot change it. */
function vendorHash(string $file): ?string
{
    $body = @file_get_contents($file);

    return $body === false ? null : hash('sha256', str_replace("\r\n", "\n", $body));
}

/**
 * Names that must never ship, matched on the WHOLE basename or a path segment.
 *
 * Deliberately NOT the same list as build_package.php's `$excludePatterns`.
 * That list is what the build already removes; this one is what should never
 * have been in the tree to begin with, so an overlap is a redundant safety net
 * and a non-overlap is the actual finding.
 *
 * @var array<string, array{0:string, 1:string, 2:string}>  regex => [severity, class, why]
 */
const ARTIFACT_SIGNATURES = [
    // Source-control and editor residue.
    '#\.(bak|orig|rej|swp|swo|save|tmp|old)$#i' => ['HIGH', 'editor/merge residue', 'a .bak of a PHP file is served as PHP source or as plain text — either way it publishes code the release removed'],
    '#(^|/)[^/]+~$#'                            => ['HIGH', 'editor backup', 'same exposure as a .bak, under a name the deny-list does not carry'],
    '#\.(diff|patch)$#i'                        => ['MEDIUM', 'patch residue', 'publishes the shape of a change, and often the pre-fix code'],

    // Database material — but NOT the schema an extension is required to ship.
    // `sql/install/**` and `sql/updates/**` are how Joomla installs and upgrades
    // a component; flagging them would fire 41 times on a clean tree and teach
    // everyone to ignore this gate. Only a .sql somewhere it has no business
    // being is a finding.
    '#^(?!.*(^|/)sql/).*\.(sql|sqlite|db|dump)$#i' => ['CRITICAL', 'database artifact', 'a dump outside the extension\'s sql/ schema directory is a whole-database read for anyone who guesses the name'],
    '#\.(log|err)$#i'                              => ['HIGH', 'log artifact', 'application logs carry request parameters, ids and stack traces'],

    // Credentials and keys.
    '#(^|/)\.env#i'                                                                             => ['CRITICAL', 'credential file', 'ships live credentials to every install'],
    '#\.(pem|key|p12|pfx|jks|keystore)$#i'                                                      => ['CRITICAL', 'private key material', 'ships a private key to every install'],
    '#(^|/)(id_rsa|id_ed25519|\.htpasswd|\.netrc|credentials\.json|service-account.*\.json)$#i' => ['CRITICAL', 'credential file', 'ships live credentials to every install'],

    // Debug tooling — the classic drop-a-shell-by-accident class.
    '#(^|/)(phpinfo|info|test|debug|shell|adminer|phpunit|_test|tmp)\.php$#i' => ['CRITICAL', 'debug/diagnostic endpoint', 'an unauthenticated diagnostic endpoint under a web root; phpinfo alone discloses paths, extensions and env'],
    '#(^|/)(xdebug|profiler|cachegrind)[^/]*$#i'                              => ['HIGH', 'profiler output', 'profiler output carries absolute paths and often request data'],

    // Test material that the deny-list only catches under exactly "tests".
    '#(^|/)(test|tests|spec|specs|fixtures?|__fixtures__|cypress|e2e)/#i' => ['MEDIUM', 'test material', 'fixtures routinely carry seeded credentials and sample customer data'],

    // Archives inside an extension directory.
    '#\.(zip|tar|gz|tgz|rar|7z)$#i' => ['MEDIUM', 'nested archive', 'an archive inside a shipped directory is content nothing has reviewed'],

    // OS residue that carries path/user information.
    '#(^|/)(\.DS_Store|Thumbs\.db|desktop\.ini)$#i' => ['LOW', 'OS residue', 'leaks local directory structure and usernames'],
];

/**
 * Vendored libraries that carry no composer metadata.
 *
 * Without a machine-readable version there is nothing for an advisory range to
 * be compared against, so these are reported as unpinned rather than silently
 * treated as fine. Recording a version here brings the entry into the normal
 * comparison.
 *
 * @var array<string, array{packagist:?string, path:string, version:?string, note:string}>
 */
const UNMANAGED_VENDORED = [
    'boxpacker' => [
        'packagist' => 'dvdoug/boxpacker',
        'path'      => 'libraries/j2commerce/vendor/dvdoug/boxpacker',
        'version'   => '4.1.1',
        'note'      => 'vendored by hand; carries its own autoload.php and is absent from installed.json. '
            . 'Version established 2026-09-16 by fingerprint, since the copy is stripped to LICENSE, '
            . 'autoload.php and src/ with no composer.json, CHANGELOG or version string: its src/ listing '
            . 'matches 4.1.1 exactly (4.2.0 adds LinkedItem and LinkedItemGroupEnforcer, which are absent), '
            . 'and all six files that differ between 4.1.0 and 4.1.1 match 4.1.1 byte for byte while none '
            . 'match 4.1.0. Re-establish the same way if the copy is ever refreshed — a wrong version here '
            . 'reports clean against the wrong advisory range, which is the one direction this must not fail in.',
    ],
];

// --- invocation -------------------------------------------------------------

$opt = static fn (string $flag): bool => \in_array('--' . $flag, $argv, true);

$buildCheck = $opt('build-check');
$json       = $opt('json');
$offline    = $opt('offline');
$refresh    = $opt('refresh');

// Lane selection. No lane flag = every lane. --strict is still accepted so existing callers keep
// working, but changes nothing: HIGH blocks on every run.
$lanes = array_filter(['surface' => $opt('surface'), 'deps' => $opt('deps'), 'js' => $opt('js'), 'core' => $opt('core')]);
$run   = static fn (string $lane): bool => $lanes === [] || isset($lanes[$lane]);

$root = realpath(ROOT_DIR);

if ($root === false) {
    fwrite(STDERR, "ERROR: cannot resolve repository root\n");
    exit(2);
}

$root = str_replace('\\', '/', $root);

$findings = [];

/**
 * $extra carries lane (surface|deps|js|core|manifest|feed), id (an advisory id; defaults to a
 * hash of class + where, stable across runs) and, for advisories, package, version, aliases.
 *
 * @param string $sev  CRITICAL | HIGH | MEDIUM | LOW
 */
function finding(array &$out, string $sev, string $class, string $where, string $what, string $fix, array $extra = []): void
{
    $out[] = [
        'severity' => $sev,
        'class'    => $class,
        'where'    => $where,
        'what'     => $what,
        'fix'      => $fix,
        'lane'     => $extra['lane'] ?? 'surface',
        'id'       => $extra['id'] ?? substr(sha1($class . '|' . $where), 0, 12),
    ] + array_diff_key($extra, ['lane' => 1, 'id' => 1]);
}

// --- ship set ---------------------------------------------------------------

/**
 * Reads the ship roots out of build_package.php rather than restating them.
 *
 * Parsed from the source, never `include`d: that file executes a whole build at
 * top level. A restated copy here would be a second list to keep in sync, and
 * the first time it drifted this gate would audit a surface the build does not
 * actually produce — silently clean on exactly the files that ship.
 *
 * @return array{roots:list<string>, excludes:list<string>}
 */
function shipDefinitions(string $root): array
{
    $src = @file_get_contents($root . '/build/build_package.php');

    if ($src === false) {
        fwrite(STDERR, "ERROR: build/build_package.php not readable — cannot determine the ship set\n");
        exit(2);
    }

    $excludes = [];
    if (preg_match('/\$excludePatterns\s*=\s*\[(.*?)\n\];/s', $src, $m)) {
        preg_match_all('/[\'"]([^\'"]+)[\'"]/', $m[1], $e);
        $excludes = $e[1];
    }

    if ($excludes === []) {
        fwrite(STDERR, "ERROR: could not parse \$excludePatterns from build_package.php\n");
        exit(2);
    }

    $roots = [
        'administrator/components/com_j2commerce',
        'components/com_j2commerce',
        'api/components/com_j2commerce',
        'media/com_j2commerce',
        'libraries/j2commerce',
        'libraries/j2commerceflow',
    ];

    if (preg_match('/\$plugins\s*=\s*\[(.*?)\n\];/s', $src, $m)) {
        preg_match_all('/\[\s*[\'"]group[\'"]\s*=>\s*[\'"]([^\'"]+)[\'"]\s*,\s*[\'"]element[\'"]\s*=>\s*[\'"]([^\'"]+)[\'"]/', $m[1], $p, PREG_SET_ORDER);
        foreach ($p as $hit) {
            $roots[] = 'plugins/' . $hit[1] . '/' . $hit[2];
        }
    }

    foreach (['adminModules' => 'administrator/modules', 'siteModules' => 'modules'] as $var => $dir) {
        if (preg_match('/\$' . $var . '\s*=\s*\[(.*?)\n\];/s', $src, $m)) {
            preg_match_all('/[\'"](mod_[a-z0-9_]+)[\'"]/', $m[1], $mm);
            foreach ($mm[1] as $mod) {
                $roots[] = $dir . '/' . $mod;
            }
        }
    }

    if (\count($roots) < 20) {
        fwrite(STDERR, "ERROR: parsed only " . \count($roots) . " ship roots — build_package.php shape changed\n");
        exit(2);
    }

    return ['roots' => $roots, 'excludes' => $excludes];
}

/** Mirrors build_package.php::shouldExclude() — same segment-wise semantics. */
function shipExcluded(string $relative, array $patterns): bool
{
    $parts = explode('/', $relative);

    foreach ($patterns as $pattern) {
        if (\in_array($pattern, $parts, true) || str_contains($relative, $pattern)) {
            return true;
        }
    }

    return false;
}

/**
 * Every file under the ship roots that survives `$excludePatterns`, repo-relative.
 * The build then keeps only the git-tracked ones.
 *
 * @return list<string>
 */
function predictShipSet(string $root, array $def): array
{
    $files = [];

    foreach ($def['roots'] as $rel) {
        $abs = $root . '/' . $rel;

        if (!is_dir($abs)) {
            continue;
        }

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($abs, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        // buildPluginZip() passes $excludeZips — a plugin that ships its own
        // installer payload (plugins/installer/j2commerce/j2commerce.zip) is
        // already dropped by the build, so flagging it here would be a finding
        // about a file that never reaches a package.
        $dropZips = str_starts_with($rel, 'plugins/');

        foreach ($it as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            $repo = substr($path, \strlen($root) + 1);

            if (shipExcluded(substr($path, \strlen($abs) + 1), $def['excludes'])) {
                continue;
            }

            if ($dropZips && strtolower($file->getExtension()) === 'zip') {
                continue;
            }

            $files[] = $repo;
        }
    }

    sort($files);

    return $files;
}

/**
 * Which of $paths .gitignore deliberately excludes.
 *
 * The distinction matters more than the untracked flag itself. A file nobody
 * tracked *and* nobody ignored is an accident — it reached an extension
 * directory and no one has ever looked at it. A file ignored ON PURPOSE that
 * the build would nonetheless bundle is a different problem: the local tree
 * carries something (a paid product type, a generated cache) that was never
 * meant to leave this machine, and the build has no idea.
 *
 * One batched `--stdin` call; a per-file `check-ignore` would be one process
 * spawn per file and this list runs to the hundreds.
 *
 * @param  list<string> $paths
 * @return array<string, true>
 */
function ignoredFiles(string $root, array $paths): array
{
    if ($paths === []) {
        return [];
    }

    $tmp = tempnam(sys_get_temp_dir(), 'j2csurf');

    if ($tmp === false) {
        return [];
    }

    // Same guard as the probe file in check_platform_packages.php: registered
    // before the write, so a fatal during exec cannot leak it. tempnam() is
    // already O_EXCL and 0600, so the stakes are lower — this is consistency,
    // not a hole.
    register_shutdown_function(static function () use ($tmp): void {
        @unlink($tmp);
    });

    file_put_contents($tmp, implode("\n", $paths) . "\n");

    $cmd  = 'git -c core.quotepath=off -C ' . escapeshellarg($root) . ' check-ignore --stdin < ' . escapeshellarg($tmp) . ' 2>&1';
    $out  = [];
    $code = 0;
    exec($cmd, $out, $code);

    @unlink($tmp);

    // Exit 1 simply means "nothing matched"; only >1 is a real failure.
    if ($code > 1) {
        return [];
    }

    $ignored = [];
    foreach ($out as $line) {
        $ignored[trim(str_replace('\\', '/', $line))] = true;
    }

    return $ignored;
}

/** @return array<string, true> */
function trackedFiles(string $root): array
{
    $out   = [];
    $cmd   = 'git -c core.quotepath=off -C ' . escapeshellarg($root) . ' ls-files 2>&1';
    $lines = [];
    $code  = 0;
    exec($cmd, $lines, $code);

    if ($code !== 0) {
        fwrite(STDERR, "ERROR: git ls-files failed — the surface audit needs a git worktree\n");
        exit(2);
    }

    foreach ($lines as $line) {
        $out[trim($line)] = true;
    }

    return $out;
}

/**
 * Left-out files that shipped code still names, keyed to the first file naming them.
 *
 * Matched on the last three path segments: enough to tell `csvexport/vendor/autoload.php` from
 * the library's own `vendor/autoload.php`, and still found when a media path is referenced
 * through its installed prefix (`media/lib_x/css/vendor/x6.css` for `media/css/vendor/x6.css`).
 *
 * @param  list<string> $shipSet
 * @param  list<string> $leftOut
 * @return array<string, string>
 */
function referencedByShipSet(string $root, array $shipSet, array $leftOut): array
{
    $needles = [];

    foreach ($leftOut as $rel) {
        $needles[$rel] = implode('/', \array_slice(explode('/', $rel), -3));
    }

    $found = [];

    foreach ($shipSet as $file) {
        if (!preg_match('/\.(php|js|xml|css|json|html|ini)$/i', $file)) {
            continue;
        }

        $body = (string) @file_get_contents($root . '/' . $file);

        foreach ($needles as $rel => $needle) {
            if (str_contains($body, $needle)) {
                $found[$rel] = $file;
                unset($needles[$rel]);
            }
        }

        if ($needles === []) {
            break;
        }
    }

    return $found;
}

// --- dependency inventory ---------------------------------------------------

/**
 * Every dependency that ships, with its version.
 *
 * Reads `vendor/composer/installed.json` rather than `composer.lock`: the lock
 * records what was *resolved*, installed.json records what is *on disk*, and it
 * is the bytes on disk that go into the zip. They disagree whenever someone
 * hand-edits a vendor tree — which is precisely the case this gate exists for.
 *
 * @return array<string, array{version:string, source:string}>
 */
function dependencyInventory(string $root, array $shipRoots): array
{
    $inventory = [];

    // Joomla's own libraries/vendor and the repo-root vendor/ are the CMS's and
    // the dev toolchain's — neither ships in a J2Commerce package.
    $skip = ['#^libraries/vendor/#', '#^vendor/#', '#/node_modules/#', '#^\.claude/#', '#^administrator/components/com_(?!j2commerce)#'];

    foreach ($shipRoots as $rel) {
        $abs = $root . '/' . $rel;

        if (!is_dir($abs)) {
            continue;
        }

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($abs, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        foreach ($it as $file) {
            if ($file->getFilename() !== 'installed.json') {
                continue;
            }

            $path = str_replace('\\', '/', $file->getPathname());

            if (!str_contains($path, '/vendor/composer/')) {
                continue;
            }

            $repo = substr($path, \strlen($root) + 1);

            foreach ($skip as $re) {
                if (preg_match($re, $repo)) {
                    continue 2;
                }
            }

            $data = json_decode((string) file_get_contents($path), true);

            foreach (($data['packages'] ?? $data ?? []) as $pkg) {
                if (!isset($pkg['name'], $pkg['version'])) {
                    continue;
                }

                // First writer wins, so the report names one representative
                // path per package rather than N copies of the same advisory.
                $inventory[$pkg['name']] ??= ['version' => $pkg['version'], 'source' => $repo];
            }
        }
    }

    ksort($inventory);

    return $inventory;
}

// --- advisory matching ------------------------------------------------------

/** A moving branch reference (dev-main, 2.x-dev) or no version at all: nothing an advisory range can order. */
function isBranchVersion(string $v): bool
{
    return $v === '' || str_starts_with($v, 'dev-') || str_ends_with($v, '-dev');
}

/** Strips the decoration Packagist and composer disagree about. */
function normaliseVersion(string $v): string
{
    $v = ltrim(trim($v), 'vV');
    $v = preg_replace('/[+@].*$/', '', $v) ?? $v;

    return $v;
}

/**
 * True when $version satisfies one Composer-style constraint clause.
 *
 * Packagist's `affectedVersions` is `|`-separated OR of `,`-separated AND, with
 * plain `<`, `<=`, `>`, `>=`, `!=`, `==` operators — no carets, no tildes. That
 * is the entire grammar this has to handle, so it handles exactly that and
 * nothing more.
 */
function satisfiesClause(string $version, string $clause): bool
{
    $clause = trim($clause);

    if ($clause === '' || $clause === '*') {
        return true;
    }

    if (!preg_match('/^(>=|<=|!=|==|=|>|<)?\s*(.+)$/', $clause, $m)) {
        return false;
    }

    $op     = $m[1] === '' || $m[1] === '=' ? '==' : $m[1];
    $target = normaliseVersion($m[2]);

    return version_compare($version, $target, $op);
}

function versionIsAffected(string $version, string $affected): bool
{
    $version  = normaliseVersion($version);
    $affected = trim($affected);

    // No range at all is missing data, not "affects everything". Treating it as
    // a match would raise a finding on every package the moment Packagist
    // omitted the field.
    if ($affected === '') {
        return false;
    }

    // A branch alias (dev-main, 2.x-dev) has no comparable ordering. Treating
    // it as unaffected would be a silent pass on the least-pinned dependency in
    // the tree, so it is reported separately as unpinned instead.
    if (isBranchVersion($version)) {
        return false;
    }

    foreach (explode('|', $affected) as $orGroup) {
        $all = true;

        foreach (explode(',', $orGroup) as $clause) {
            if (!satisfiesClause($version, $clause)) {
                $all = false;
                break;
            }
        }

        if ($all) {
            return true;
        }
    }

    return false;
}

/**
 * Fetches advisories for the whole package set in one request, cached by the
 * sha256 of that set.
 *
 * One batched call, not one per package: the gate runs on every build, and N
 * sequential HTTPS round-trips is the difference between a gate people keep and
 * a gate people pass `--offline` to forever.
 *
 * @param  list<string> $packages
 * @return array{advisories:array<string, array>, source:string}
 */
function fetchAdvisories(array $packages, bool $offline, bool $refresh): array
{
    sort($packages);

    $query = implode('&', array_map(static fn ($p) => 'packages%5B%5D=' . rawurlencode($p), $packages));
    $res   = cachedFetch('packagist:' . hash('sha256', implode("\n", $packages)), 'packagist.org', $offline, $refresh, static function () use ($query): ?array {
        $decoded = httpJson('https://packagist.org/api/security-advisories/?' . $query);

        // A 200 without the advisories key is an error envelope, not "no advisories".
        return \is_array($decoded['advisories'] ?? null) ? ['advisories' => $decoded['advisories']] : null;
    });

    return ['advisories' => $res['data']['advisories'] ?? [], 'source' => $res['source']];
}

// --- vendored JavaScript + OSV.dev ------------------------------------------

/**
 * Every vendored script, read from the declared manifests, with the integrity checks that keep
 * a manifest honest.
 *
 * Version strings scraped out of minified dists are missing for some libraries and ambiguous
 * even where found (one bundle carries several sub-package versions), so the version comes
 * from a manifest: build/vendors.json, which check_vendors.php already maintains, plus any
 * `vendor/vendor.json` under a ship root (same schema, dest relative to the repository root).
 * The sha256 ties each declared version to the bytes: a file upgraded by hand while the
 * manifest still names the old version is exactly the stale entry this exists to catch.
 *
 * @param  list<string> $onDisk   every file under the ship roots, tracked or not
 * @param  list<string> $shipSet  the tracked part, which is what ships
 * @return list<array{name:string, npm:string, version:string, manifest:string}>
 */
function jsVendorInventory(string $root, array $onDisk, array $shipSet, array &$findings, bool $buildCheck): array
{
    $manifests = [__DIR__ . '/vendors.json'];

    foreach ($onDisk as $rel) {
        if (preg_match('#(^|/)vendor/vendor\.json$#', $rel)) {
            $manifests[] = $root . '/' . $rel;
        }
    }

    $packages = [];
    $listed   = [];

    foreach ($manifests as $file) {
        $norm  = str_replace('\\', '/', $file);
        $label = str_starts_with($norm, $root . '/') ? substr($norm, \strlen($root) + 1) : $norm;
        $data  = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        if (!\is_array($data) || !isset($data['vendors']) || !\is_array($data['vendors'])) {
            finding($findings, 'HIGH', 'vendor manifest unreadable', $label, 'the manifest is missing or is not valid JSON with a "vendors" list, so none of the scripts it declares can be checked against an advisory feed', 'restore the file or fix its JSON', ['lane' => 'manifest']);
            continue;
        }

        foreach ($data['vendors'] as $v) {
            $name = (string) ($v['npm'] ?? '');
            $ver  = normaliseVersion((string) ($v['version'] ?? ''));

            // OSV answers for one exact version; a range, tag or wildcard would be matched as nothing.
            if ($name === '' || !preg_match('/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/D', $ver)) {
                finding($findings, 'HIGH', 'unpinned vendored script', $label . ' — ' . ($v['name'] ?? $name ?: '?'), 'no npm name or no exact x.y.z version is declared' . ($ver !== '' ? ' ("' . $ver . '")' : '') . ', so no advisory can be matched against it', 'record the exact npm package and version in ' . $label, ['lane' => 'manifest']);
            } else {
                $packages[] = ['name' => (string) ($v['name'] ?? $name), 'npm' => $name, 'version' => $ver, 'manifest' => $label];
            }

            foreach (($v['files'] ?? []) as $f) {
                $dest = ltrim((string) ($f['dest'] ?? ''), '/');

                if ($dest === '') {
                    continue;
                }

                $listed[$dest] = true;
                $hash          = vendorHash($root . '/' . $dest);

                if ($hash === null) {
                    finding($findings, 'HIGH', 'vendored file listed but missing', $dest, 'declared in ' . $label . ' but not on disk', 'restore the file or remove the entry', ['lane' => 'manifest']);
                } elseif (!isset($f['sha256'])) {
                    finding($findings, $buildCheck ? 'HIGH' : 'MEDIUM', 'vendored file has no recorded hash', $dest, 'nothing ties the declared version (' . $name . ' ' . $ver . ') to these bytes, so a hand upgrade would leave the manifest stale without notice', 'run php build/check_vendors.php --rehash (build/vendors.json) or record sha256 in ' . $label, ['lane' => 'manifest']);
                } elseif (!hash_equals(strtolower((string) $f['sha256']), $hash)) {
                    finding($findings, 'HIGH', 'vendored file changed, manifest not updated', $dest, 'the bytes no longer match the sha256 recorded in ' . $label . ', so the declared version (' . $name . ' ' . $ver . ') is no longer evidence of what ships, and the advisory check below is answering for a different file', 'update the version and sha256 in ' . $label . ' to match the file (php build/check_vendors.php --rehash for build/vendors.json)', ['lane' => 'manifest']);
                }
            }
        }
    }

    foreach ($shipSet as $rel) {
        if (!preg_match('#(^|/)vendor/.+\.m?js$#i', $rel) || isset($listed[$rel])) {
            continue;
        }

        // A composer package's own assets are covered by the composer lane through installed.json.
        // $prefix is the path up to and including the first "vendor/" segment.
        $prefix = substr('/' . $rel, 1, (int) strpos('/' . $rel, '/vendor/') + 7);
        if (is_file($root . '/' . $prefix . 'composer/installed.json')) {
            continue;
        }

        finding($findings, 'HIGH', 'unlisted vendored script', $rel, 'a third-party script ships but no manifest declares its package and version, so the advisory check cannot see it', 'add it to build/vendors.json (media/com_j2commerce) or to the vendor/vendor.json of its ship root, with version and sha256', ['lane' => 'manifest']);
    }

    return $packages;
}

/**
 * Vulnerabilities from OSV.dev for every package at its exact version: one querybatch for the
 * whole set, then one record fetch per vulnerability id, each cached on its own.
 *
 * OSV answers "affected at this version" itself, so no range matching happens here.
 *
 * @param  list<array{ecosystem:string, name:string, version:string}> $pkgs
 * @return array{vulns: array<int, list<array>>, source: string}  vulns index-aligned with $pkgs
 */
function fetchOsv(array $pkgs, bool $offline, bool $refresh): array
{
    if ($pkgs === []) {
        return ['vulns' => [], 'source' => 'not run'];
    }

    $lines = array_map(static fn ($p) => $p['ecosystem'] . '|' . $p['name'] . '|' . $p['version'], $pkgs);
    $batch = cachedFetch('osv:' . hash('sha256', implode("\n", $lines)), 'api.osv.dev', $offline, $refresh, static function () use ($pkgs): ?array {
        $queries = array_map(static fn ($p) => ['package' => ['ecosystem' => $p['ecosystem'], 'name' => $p['name']], 'version' => $p['version']], $pkgs);
        $res     = httpJson('https://api.osv.dev/v1/querybatch', ['queries' => $queries], [], 30);

        if ($res === null || \count($res['results'] ?? []) !== \count($pkgs)) {
            return null;
        }

        $ids = array_map(static fn ($r) => array_column($r['vulns'] ?? [], 'id'), $res['results']);

        // A package with more vulns than one page carries next_page_token; fetch the rest, or fail.
        $tokens = array_filter(array_map(static fn ($r) => $r['next_page_token'] ?? null, $res['results']));

        for ($round = 0; $tokens !== []; $round++) {
            if ($round >= 20) {
                return null;
            }

            $keys = array_keys($tokens);
            $page = httpJson('https://api.osv.dev/v1/querybatch', ['queries' => array_map(static fn ($i) => $queries[$i] + ['page_token' => $tokens[$i]], $keys)], [], 30);

            if ($page === null || \count($page['results'] ?? []) !== \count($keys)) {
                return null;
            }

            $tokens = [];

            foreach ($keys as $n => $i) {
                $ids[$i] = array_merge($ids[$i], array_column($page['results'][$n]['vulns'] ?? [], 'id'));

                if (!empty($page['results'][$n]['next_page_token'])) {
                    $tokens[$i] = $page['results'][$n]['next_page_token'];
                }
            }
        }

        return ['ids' => $ids];
    });

    $out = [];

    foreach (($batch['data']['ids'] ?? []) as $i => $ids) {
        foreach ($ids as $id) {
            $rec       = cachedFetch('osv-vuln:' . $id, 'api.osv.dev', $offline, $refresh, static fn () => httpJson('https://api.osv.dev/v1/vulns/' . rawurlencode($id)));
            $out[$i][] = osvSummary($rec['data'] ?? ['id' => $id]);
        }
    }

    return ['vulns' => $out, 'source' => $batch['source']];
}

/** The fields this gate reports from one OSV record, with its severity resolved. */
function osvSummary(array $rec): array
{
    // GitHub-reviewed records carry the advisory's own rating; otherwise score the CVSS v3
    // vector. A v4-only or unscored record stays null and reports as HIGH.
    $rated = strtoupper((string) ($rec['database_specific']['severity'] ?? ''));
    $score = null;

    foreach (($rec['severity'] ?? []) as $s) {
        $score ??= cvss3BaseScore((string) ($s['score'] ?? ''));
    }

    $sev = match ($rated) {
        'CRITICAL'           => 'CRITICAL',
        'HIGH'               => 'HIGH',
        'MODERATE', 'MEDIUM' => 'MEDIUM',
        'LOW'                => 'LOW',
        default              => severityFromScore($score),
    };

    $summary = feedText($rec['summary'] ?? '');

    return [
        'id'       => feedText($rec['id'] ?? '') ?: '?',
        'aliases'  => array_values(array_filter(array_map('feedText', \is_array($rec['aliases'] ?? null) ? $rec['aliases'] : []))),
        'summary'  => $summary !== '' ? $summary : (mb_substr(feedText($rec['details'] ?? ''), 0, 160) ?: 'no summary'),
        'severity' => $sev,
        'score'    => $score,
    ];
}

// --- Joomla core versions + NVD ---------------------------------------------

/** The minimum Joomla version the component's installer script enforces, as x.y.z. */
function declaredMinimumJoomla(string $root): ?string
{
    $src = (string) @file_get_contents($root . '/administrator/components/com_j2commerce/script.j2commerce.php');

    if (!preg_match('/minimumJoomla\s*=\s*[\'"](\d+(?:\.\d+){0,2})[\'"]/', $src, $m)) {
        return null;
    }

    return implode('.', array_pad(explode('.', $m[1]), 3, '0'));
}

/** Newest stable Joomla release tag (x.y.z, no pre-release) from the joomla-cms GitHub releases. */
function latestJoomlaRelease(bool $offline, bool $refresh): array
{
    $res = cachedFetch('joomla-latest', 'api.github.com', $offline, $refresh, static function (): ?array {
        $list = httpJson('https://api.github.com/repos/joomla/joomla-cms/releases?per_page=30', null, ['Accept: application/vnd.github+json']);

        if ($list === null) {
            return null;
        }

        $tags = array_filter(array_map(
            static fn ($r) => (!($r['prerelease'] ?? true) && !($r['draft'] ?? true) && preg_match('/^\d+\.\d+\.\d+$/D', (string) ($r['tag_name'] ?? ''))) ? $r['tag_name'] : null,
            $list
        ));
        usort($tags, 'version_compare');

        return $tags === [] ? null : ['version' => end($tags)];
    });

    return ['version' => $res['data']['version'] ?? null, 'source' => $res['source']];
}

/**
 * Every CVE NVD ties to the Joomla core CPE, reduced to what the version test needs.
 *
 * One request for the whole product (a few hundred CVEs, paged at 2000) instead of one per version:
 * NVD's own per-version filters were measured returning CVEs that never affected the asked
 * version (unbounded wildcard entries from 2006-2015) and missing one that does
 * (CVE-2023-23752 for 4.2.7), so the version test is done here, on the match criteria.
 */
function fetchNvdJoomlaCore(bool $offline, bool $refresh): array
{
    $res = cachedFetch('nvd-joomla-core', 'services.nvd.nist.gov', $offline, $refresh, static function (): ?array {
        $key     = getenv('NVD_API_KEY');
        $headers = \is_string($key) && $key !== '' ? ['apiKey: ' . $key] : [];
        $cves    = [];

        // NVD allows 5 requests per 30 s without a key and 50 with one; pages are 2000 CVEs.
        for ($start = 0, $total = 1; $start < $total;) {
            if ($start > 0) {
                usleep($headers === [] ? 6000000 : 700000);
            }

            // NVD's product name is "joomla!", with the bang CPE-escaped; nvdSummary() matches the same prefix.
            $page = httpJson('https://services.nvd.nist.gov/rest/json/cves/2.0?virtualMatchString=' . rawurlencode('cpe:2.3:a:joomla:joomla\\!') . '&resultsPerPage=2000&startIndex=' . $start, null, $headers, 60);
            $got  = (int) ($page['resultsPerPage'] ?? 0);

            if ($page === null || ($got === 0 && (int) ($page['totalResults'] ?? 0) > 0)) {
                return null;
            }

            foreach (($page['vulnerabilities'] ?? []) as $v) {
                $cves[] = nvdSummary($v['cve'] ?? []);
            }

            $total  = (int) ($page['totalResults'] ?? 0);
            $start += max($got, 1);
        }

        // Joomla core has had CVEs every year since 2005: an empty answer is a broken query.
        return $cves === [] ? null : ['cves' => $cves];
    });

    return ['cves' => $res['data']['cves'] ?? null, 'source' => $res['source']];
}

/** One NVD CVE trimmed to id, score and its vulnerable Joomla-core match criteria. */
function nvdSummary(array $cve): array
{
    $score = null;

    foreach (['cvssMetricV40', 'cvssMetricV31', 'cvssMetricV30', 'cvssMetricV2'] as $k) {
        foreach (($cve['metrics'][$k] ?? []) as $metric) {
            $score ??= isset($metric['cvssData']['baseScore']) ? (float) $metric['cvssData']['baseScore'] : null;
        }
    }

    $matches = [];

    foreach (($cve['configurations'] ?? []) as $cfg) {
        foreach (($cfg['nodes'] ?? []) as $node) {
            foreach (($node['cpeMatch'] ?? []) as $m) {
                if (($m['vulnerable'] ?? false) !== true || !str_starts_with((string) ($m['criteria'] ?? ''), 'cpe:2.3:a:joomla:joomla\\!:')) {
                    continue;
                }

                // CPE 2.3 field 5 is the version.
                $matches[] = array_filter([
                    'v'  => explode(':', (string) $m['criteria'])[5] ?? '*',
                    'si' => $m['versionStartIncluding'] ?? null,
                    'se' => $m['versionStartExcluding'] ?? null,
                    'ei' => $m['versionEndIncluding'] ?? null,
                    'ee' => $m['versionEndExcluding'] ?? null,
                ], static fn ($x) => $x !== null);
            }
        }
    }

    $desc = '';
    foreach (($cve['descriptions'] ?? []) as $d) {
        if (($d['lang'] ?? '') === 'en') {
            $desc = (string) $d['value'];
            break;
        }
    }

    $desc = feedText($desc);

    return ['id' => feedText($cve['id'] ?? '') ?: '?', 'score' => $score, 'summary' => mb_substr($desc, 0, 160), 'matches' => $matches];
}

/**
 * True when one trimmed NVD CVE affects Joomla $version.
 *
 * A wildcard criterion with no range bound at all is skipped: NVD carries hundreds of those
 * from 2006-2015 extension CVEs that named the platform without a version, and counting them
 * would report every Joomla release ever made as affected.
 */
function nvdAffects(array $cve, string $version): bool
{
    foreach ($cve['matches'] as $m) {
        if (!\in_array($m['v'], ['*', '-'], true)) {
            if (version_compare($version, $m['v'], '==')) {
                return true;
            }
            continue;
        }

        if (!isset($m['si']) && !isset($m['se']) && !isset($m['ei']) && !isset($m['ee'])) {
            continue;
        }

        if ((isset($m['si']) && version_compare($version, $m['si'], '<'))
            || (isset($m['se']) && version_compare($version, $m['se'], '<='))
            || (isset($m['ei']) && version_compare($version, $m['ei'], '>'))
            || (isset($m['ee']) && version_compare($version, $m['ee'], '>='))) {
            continue;
        }

        return true;
    }

    return false;
}

// --- CISA KEV ---------------------------------------------------------------

/** @return array{kev: ?array<string, string>, source: string}  cveID => dateAdded */
function fetchKev(bool $offline, bool $refresh): array
{
    $res = cachedFetch('kev', 'cisa.gov KEV', $offline, $refresh, static function (): ?array {
        $feed = httpJson('https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json', null, [], 30);

        $index = $feed === null ? [] : kevIndex($feed);

        // The real catalog holds well over a thousand entries; an empty index is an error envelope.
        return $index === [] ? null : ['kev' => $index];
    });

    return ['kev' => $res['data']['kev'] ?? null, 'source' => $res['source']];
}

/** @return array<string, string> */
function kevIndex(array $feed): array
{
    $out = [];

    foreach (($feed['vulnerabilities'] ?? []) as $v) {
        $id = feedText($v['cveID'] ?? '');

        if ($id !== '') {
            $out[$id] = feedText($v['dateAdded'] ?? '');
        }
    }

    return $out;
}

// --- accepted findings ------------------------------------------------------

/**
 * Reviewed exceptions from build/surface-accepted.json, valid ones only.
 *
 * An entry needs id, package, reason, accepted_by, accepted_on and expires. accepted_on may
 * not lie in the future, and expires must fall within ACCEPT_MAX_DAY days of accepted_on. A
 * malformed or over-long entry is reported and ignored, so it can never widen what it covers.
 *
 * @return array{valid: array<string, array>, all: list<array>}  valid is keyed "id|package"
 */
function acceptedEntries(array &$findings): array
{
    $file = __DIR__ . '/surface-accepted.json';

    if (!is_file($file)) {
        return ['valid' => [], 'all' => []];
    }

    $data  = json_decode((string) file_get_contents($file), true);
    $today = new DateTimeImmutable('today');
    $date  = static function (string $s): ?DateTimeImmutable {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);

        // Round-trip check: createFromFormat() rolls 2099-99-99 into a real date instead of failing.
        return $d !== false && $d->format('Y-m-d') === $s ? $d : null;
    };
    $valid = [];
    $all   = [];

    if (!\is_array($data)) {
        finding($findings, 'HIGH', 'accepted list unreadable', 'build/surface-accepted.json', 'the file is not valid JSON, so no exception in it can be honoured and none can be checked', 'fix the JSON', ['lane' => 'manifest']);

        return ['valid' => [], 'all' => []];
    }

    if (!\is_array($data['accepted'] ?? null)) {
        finding($findings, 'MEDIUM', 'accepted list has no "accepted" array', 'build/surface-accepted.json', 'no entry in the file is read', 'put the entries in an "accepted" array', ['lane' => 'manifest']);

        return ['valid' => [], 'all' => []];
    }

    foreach ($data['accepted'] as $e) {
        $e   = \is_array($e) ? $e : [];
        $id  = (string) ($e['id'] ?? '');
        $pkg = (string) ($e['package'] ?? '');
        $on  = $date((string) ($e['accepted_on'] ?? ''));
        $ex  = $date((string) ($e['expires'] ?? ''));
        $ok  = $id !== '' && $pkg !== '' && trim((string) ($e['reason'] ?? '')) !== '' && trim((string) ($e['accepted_by'] ?? '')) !== ''
            && $on !== null && $ex !== null && $on <= $today && $ex >= $on && $on->diff($ex)->days <= ACCEPT_MAX_DAY;

        if (!$ok) {
            finding($findings, 'MEDIUM', 'accepted entry invalid', 'build/surface-accepted.json — ' . ($id ?: '?'), 'needs id, package, reason, accepted_by, accepted_on (not in the future) and expires (YYYY-MM-DD), with expires at most ' . ACCEPT_MAX_DAY . ' days after accepted_on; it is ignored', 'fix the entry or remove it', ['lane' => 'manifest']);
            continue;
        }

        $entry = ['id' => $id, 'package' => $pkg, 'reason' => (string) $e['reason'], 'accepted_by' => (string) $e['accepted_by'], 'accepted_on' => $on->format('Y-m-d'), 'expires' => $ex->format('Y-m-d'), 'expired' => $ex < $today];
        $all[] = $entry;

        if (!$entry['expired']) {
            $valid[$id . '|' . $pkg] = $entry;
        }
    }

    return ['valid' => $valid, 'all' => $all];
}

// --- duplicates of core-provided packages -----------------------------------

/**
 * Packages Joomla core itself ships and registers at boot.
 *
 * Core's Composer autoloader is registered during framework bootstrap and
 * carries a full CLASSMAP as well as PSR-4 prefixes. A classmap is consulted
 * before any prefix, so for any package in this list core's copy wins the whole
 * request — no matter what an extension registers afterwards.
 *
 * A second copy of one of these therefore cannot execute. It is shipped bytes
 * that never run, and worse, it is a version number that looks live: it shows up
 * in audits, it drifts, and someone eventually "fixes" a defect by patching the
 * copy nothing loads. That is not hypothetical — it is exactly how phpseclib
 * came to sit in three places in this project at three versions.
 *
 * @return array<string, string>  package name => core's version
 */
function coreProvidedPackages(string $root): array
{
    $file = $root . '/libraries/vendor/composer/installed.json';

    if (!is_file($file)) {
        return [];
    }

    $data = json_decode((string) file_get_contents($file), true);
    $out  = [];

    foreach (($data['packages'] ?? $data ?? []) as $pkg) {
        if (isset($pkg['name'], $pkg['version'])) {
            $out[$pkg['name']] = $pkg['version'];
        }
    }

    return $out;
}

/**
 * Every package vendored under the core ship roots.
 *
 * Limited to what this package ships: the dev site also holds every non-core
 * extension on disk, and those are released from j2commerce6extensions, not
 * gated here. Detection is by path shape — `**​/vendor/<vendor>/<package>/` —
 * because the offending copies are precisely the ones with no composer metadata.
 *
 * @return array<string, string>  package name => repo-relative path
 */
function vendoredPackages(string $root, array $shipRoots): array
{
    // Walked on DISK, not through `git ls-files`: git keeps listing a tracked
    // file after it has been deleted, which would keep reporting a duplicate
    // that was correctly removed.
    // Fixed-depth globs rather than a recursive walk. Walking every extension
    // tree took ~19s because it descends into each vendored package's own
    // sources; these patterns stop at `vendor/<vendor>/<package>` and run in
    // well under a second. The shapes cover where extensions actually put a
    // vendor tree in this project: at the extension root, under lib/, and under
    // library/.
    $patterns = [
        'plugins/*/*/vendor/*/*',
        'plugins/*/*/lib/vendor/*/*',
        'plugins/*/*/library/vendor/*/*',
        'plugins/*/*/lib/*/vendor/*/*',
        'modules/*/vendor/*/*',
        'modules/*/lib/vendor/*/*',
        'administrator/modules/*/vendor/*/*',
        'administrator/components/*/vendor/*/*',
        'components/*/vendor/*/*',
        'libraries/*/vendor/*/*',
        'libraries/*/*/vendor/*/*',
    ];

    $found = [];

    foreach ($patterns as $pattern) {
        foreach (glob($root . '/' . $pattern, GLOB_ONLYDIR | GLOB_NOSORT) ?: [] as $abs) {
            $rel = substr(str_replace('\\', '/', $abs), \strlen($root) + 1);

            // Core's own vendor tree is the baseline, never a duplicate of itself.
            if (str_starts_with($rel, 'libraries/vendor/')) {
                continue;
            }

            $shipped = array_filter($shipRoots, static fn ($r) => str_starts_with($rel, $r . '/'));

            if ($shipped === [] || !preg_match('#(?:^|/)vendor/([a-z0-9._-]+)/([a-z0-9._-]+)$#i', $rel, $m)) {
                continue;
            }

            // composer/ and bin/ under a vendor dir are scaffolding, not packages.
            if ($m[1] === 'composer' || $m[1] === 'bin') {
                continue;
            }

            $found[$m[1] . '/' . $m[2]] ??= $rel;
        }
    }

    ksort($found);

    return $found;
}

// --- self-test --------------------------------------------------------------

/**
 * Asserts the advisory range matcher against real Packagist strings.
 *
 * This is the only piece of logic here that can fail silently in the dangerous
 * direction: a range it fails to parse reports the dependency CLEAN. The cases
 * below are copied verbatim from live packagist.org responses for the packages
 * this repository actually vendors.
 */
if ($opt('self-test')) {
    $cases = [
        // [version, affectedVersions, expected]
        ['3.0.50', '>=0.1.1,<=1.0.28|>=3.0.0,<=3.0.51|>=2.0.0,<=2.0.53', true],
        ['3.0.52', '>=0.1.1,<=1.0.28|>=3.0.0,<=3.0.51|>=2.0.0,<=2.0.53', false],
        ['3.0.50', '>=3.0.0,<=3.0.53|>=2.0.0,<=2.0.54|>=0.1.1,<=1.0.29', true],
        ['v3.1.5', '<3.1.6', true],
        ['v3.1.6', '<3.1.6', false],
        ['3.1.7', '<3.1.6', false],
        // A leading `v` on either side must not change the verdict.
        ['2.7.0', '<=v2.7.0', true],
        // An OR group where only the second clause matches.
        ['1.0.29', '>=3.0.0,<=3.0.53|>=0.1.1,<=1.0.29', true],
        // Branch refs are never "unaffected" by accident — they are reported
        // separately as unpinned, so the matcher must return false here.
        ['dev-main', '<99.0.0', false],
        ['2.x-dev', '<99.0.0', false],
        // An empty range must not match everything.
        ['1.0.0', '', false],
    ];

    $failed = 0;
    $total  = \count($cases);

    foreach ($cases as [$version, $range, $expected]) {
        $got = versionIsAffected($version, $range);

        if ($got !== $expected) {
            $failed++;
            echo "FAIL  {$version} vs '{$range}' — expected " . var_export($expected, true) . ", got " . var_export($got, true) . "\n";
        }
    }

    // Feed parsers, against responses saved from the live APIs on 2026-12-16 (the NVD and KEV
    // files are subsets of the real feeds, cut by script: whole records, none edited).
    $fx    = static fn (string $f): array => json_decode((string) file_get_contents(__DIR__ . '/fixtures/package-surface/' . $f), true) ?? [];
    $check = static function (string $label, mixed $got, mixed $want) use (&$failed, &$total): void {
        $total++;

        if ($got !== $want) {
            $failed++;
            echo "FAIL  {$label} — expected " . json_encode($want) . ', got ' . json_encode($got) . "\n";
        }
    };

    $batch = $fx('osv-querybatch-swiper.json');
    $check('OSV batch: swiper 6.4.0 is affected', array_column($batch['results'][0]['vulns'] ?? [], 'id'), ['GHSA-p3hc-fv2j-rp68']);
    $check('OSV batch: swiper 14.4.0 is not', $batch['results'][1]['vulns'] ?? [], []);

    $rec = osvSummary($fx('osv-vuln-GHSA-p3hc-fv2j-rp68.json'));
    $check('OSV record severity', $rec['severity'], 'CRITICAL');
    $check('OSV record CVE alias', \in_array('CVE-2021-23370', $rec['aliases'], true), true);

    $check('CVSS 3.1 9.8', cvss3BaseScore('CVSS:3.1/AV:N/AC:L/PR:N/UI:N/S:U/C:H/I:H/A:H'), 9.8);
    $check('CVSS 3.1 6.1 (scope changed)', cvss3BaseScore('CVSS:3.1/AV:N/AC:L/PR:N/UI:R/S:C/C:L/I:L/A:N'), 6.1);
    $check('CVSS 3.1 6.5', cvss3BaseScore('CVSS:3.1/AV:N/AC:L/PR:L/UI:N/S:U/C:H/I:N/A:N'), 6.5);
    $check('CVSS v4 vector is not scored as v3', cvss3BaseScore('CVSS:4.0/AV:N/AC:L/AT:N/PR:N/UI:N/VC:H/VI:H/VA:H/SC:N/SI:N/SA:N'), null);
    $check('no score reports HIGH', severityFromScore(null), 'HIGH');

    $nvd      = array_map(static fn ($v) => nvdSummary($v['cve']), $fx('nvd-joomla-core-subset.json')['vulnerabilities'] ?? []);
    $affected = static fn (string $ver): array => array_values(array_map(static fn ($c) => $c['id'], array_filter($nvd, static fn ($c) => nvdAffects($c, $ver))));
    $check('NVD fixture loaded', \count($nvd), 4);
    $check('NVD Joomla 4.2.7 (range + range; unbounded and exact-4.2.0 excluded)', $affected('4.2.7'), ['CVE-2023-23752', 'CVE-2023-40626']);
    $check('NVD Joomla 4.2.0 (exact-version criterion)', $affected('4.2.0'), ['CVE-2022-27911', 'CVE-2023-23752', 'CVE-2023-40626']);
    $check('NVD Joomla 4.2.8 (end-excluding bound)', $affected('4.2.8'), ['CVE-2023-40626']);
    $check('NVD Joomla 6.2.2', $affected('6.2.2'), []);

    $kev = kevIndex($fx('kev-joomla-subset.json'));
    $check('KEV lists CVE-2023-23752', $kev['CVE-2023-23752'] ?? null, '2024-01-08');

    echo $failed === 0
        ? "self-test OK ({$total} cases)\n"
        : "self-test FAILED ({$failed} of {$total})\n";

    exit($failed === 0 ? 0 : 1);
}

// --- run --------------------------------------------------------------------

$def     = shipDefinitions($root);
$sources = ['packagist' => 'not run', 'osv' => 'not run', 'nvd' => 'not run', 'kev' => 'not run'];
$onDisk  = [];
$shipSet = [];

if ($run('surface') || $run('js')) {
    $onDisk  = predictShipSet($root, $def);
    $tracked = trackedFiles($root);

    // build_package.php packages git-tracked files only: the tracked part of the ship roots is
    // what ships, and the rest is left out of every package.
    $shipSet = array_values(array_filter($onDisk, static fn ($rel) => isset($tracked[$rel])));
}

if ($run('surface')) {
    $leftOut = array_values(array_filter($onDisk, static fn ($rel) => !isset($tracked[$rel])));
    $ignored = ignoredFiles($root, $leftOut);
    $wanted  = referencedByShipSet($root, $shipSet, $leftOut);

    // Ignored files roll up by directory. Reporting 158 separate lines for one gitignore rule
    // buries every other finding, and the decision is per-rule anyway, never per-file.
    $ignoredDirs = [];

    foreach ($leftOut as $rel) {
        if (isset($wanted[$rel])) {
            finding(
                $findings,
                'HIGH',
                'referenced file left out of the package',
                $rel,
                'shipped code names it (' . $wanted[$rel] . '), but git does not track it, so the build leaves it out and that reference breaks on every install',
                'commit it (git add -f when a .gitignore rule covers it), or remove the reference'
            );
            continue;
        }

        if (isset($ignored[$rel])) {
            $ignoredDirs[\dirname($rel)][] = $rel;
            continue;
        }

        finding(
            $findings,
            'MEDIUM',
            'untracked file under a ship root',
            $rel,
            'git neither tracks nor ignores it, so the build leaves it out; if it belongs in this release it was never committed',
            'commit it if it belongs in the release, otherwise remove it or cover it with a .gitignore rule'
        );
    }

    ksort($ignoredDirs);

    foreach ($ignoredDirs as $dir => $members) {
        finding(
            $findings,
            'LOW',
            'gitignored files left out of the package',
            $dir . '/  (' . \count($members) . ' file' . (\count($members) === 1 ? '' : 's') . ', e.g. ' . basename($members[0]) . ')',
            'a .gitignore rule keeps these out of the repository, so the build leaves them out as well',
            'nothing to do unless one of them belongs in the release, in which case commit it'
        );
    }

    foreach ($shipSet as $rel) {
        foreach (ARTIFACT_SIGNATURES as $re => [$sev, $class, $why]) {
            if (preg_match($re, $rel)) {
                finding($findings, $sev, $class, $rel, $why, 'remove it from the extension directory, or exclude it in build/build_package.php');
                break;
            }
        }

        // Executable PHP under a media root. media/ is the one tree Joomla
        // serves directly and the one an upload can land in, so a .php there is
        // both a served endpoint and a plausible drop target.
        if (str_starts_with($rel, 'media/') && str_ends_with($rel, '.php') && basename($rel) !== 'index.php') {
            finding(
                $findings,
                'CRITICAL',
                'executable PHP under a web-served media root',
                $rel,
                'media/ is served directly and is the tree uploads land in; a PHP file here is a reachable endpoint, and its presence proves the directory executes PHP at all',
                'move the logic into the extension\'s src/ tree and leave media/ to assets, or confirm this is an intentional entry point and record why'
            );
        }
    }
}

// A feed with neither a live answer nor a cached copy from the last STALE_MAX (a usable stale
// copy is named in the sources line). Under --build-check that blocks; elsewhere it is reported.
$feedDown = static function (string $label, string $source, string $lane) use (&$findings, $buildCheck): void {
    if (!str_contains($source, 'UNAVAILABLE')) {
        return;
    }

    finding(
        $findings,
        $buildCheck ? 'HIGH' : 'MEDIUM',
        'advisory feed unavailable',
        $label,
        'the ' . $lane . ' check could not run — ' . $source . '. A clean ' . $lane . ' section in this report proves nothing',
        're-run with network access (under --offline a cached copy from the last ' . (STALE_MAX / 86400) . ' days is enough)',
        ['lane' => 'feed', 'id' => 'feed:' . $label]
    );
};

if ($run('surface') || $run('deps')) {
    // Duplicates of packages Joomla core already provides. Runs on both modes: this
    // is a shipped-artifact defect AND a dependency-hygiene one, and skipping it
    // under --surface would hide the case it was written for.
    $coreProvided = coreProvidedPackages($root);

    // libraries/vendor is Joomla's, not ours, so a standalone checkout of this
    // repository has no platform inventory to compare against. Say so: a silent skip
    // here reads exactly like "no duplicates found", which is the one wrong
    // conclusion this check exists to prevent.
    if ($coreProvided === []) {
        finding(
            $findings,
            'MEDIUM',
            'duplicate check did not run',
            'libraries/vendor/composer/installed.json',
            'no platform package inventory was found, so nothing could be compared against it. That file is Joomla\'s and is absent from a standalone checkout — expected there, but it means this check found nothing rather than confirming nothing is wrong',
            'run this where the extensions are deployed into a Joomla install, which is also where packaging happens'
        );
    }

    foreach (vendoredPackages($root, $def['roots']) as $pkg => $where) {
        if (!isset($coreProvided[$pkg])) {
            continue;
        }

        finding(
            $findings,
            'HIGH',
            'duplicate of a core-provided package',
            $where . ' — ' . $pkg,
            'Joomla core ships ' . $pkg . ' ' . $coreProvided[$pkg] . ' and registers it at boot with a classmap, which is consulted before any PSR-4 prefix. Core\'s copy therefore wins the whole request and this one can never execute — it ships to every merchant as dead bytes, while presenting a version number that looks live and drifts',
            'remove this copy and use core\'s. If a specific version is genuinely required, that constraint cannot be met by vendoring a second copy — it has to be raised with Joomla core, or the consumer has to load its copy under a different namespace',
            ['lane' => 'deps']
        );
    }
}

$inventory = [];
$reported  = [];   // package => advisory ids and aliases already reported, so a second feed does not repeat them

if ($run('deps')) {
    $inventory = dependencyInventory($root, $def['roots']);

    foreach (UNMANAGED_VENDORED as $name => $meta) {
        if (!is_dir($root . '/' . $meta['path'])) {
            continue;
        }

        if ($meta['version'] === null) {
            finding(
                $findings,
                'HIGH',
                'unpinned vendored dependency',
                $meta['path'],
                'ships with no readable version (' . $meta['note'] . '), so there is nothing for an advisory range to be compared against and this entry cannot be evaluated either way',
                'pin the exact upstream version in UNMANAGED_VENDORED in this file (or re-vendor it through composer so installed.json carries it)',
                ['lane' => 'deps']
            );

            continue;
        }

        if ($meta['packagist'] === null) {
            finding(
                $findings,
                'HIGH',
                'vendored dependency without a package name',
                $meta['path'],
                'version ' . $meta['version'] . ' is recorded but no Packagist name, so neither advisory feed can be asked about it',
                'set the packagist name for this entry in UNMANAGED_VENDORED in this file',
                ['lane' => 'deps']
            );

            continue;
        }

        $inventory[$meta['packagist']] ??= ['version' => $meta['version'], 'source' => $meta['path'] . ' (pinned by hand)'];
    }

    foreach ($inventory as $name => $meta) {
        if (isBranchVersion(normaliseVersion($meta['version']))) {
            finding(
                $findings,
                $buildCheck ? 'HIGH' : 'MEDIUM',
                'unpinned dependency version',
                $meta['source'] . ' — ' . $name,
                'installed at "' . $meta['version'] . '", a moving branch reference with no comparable ordering, so no advisory range can ever match it',
                'pin to a released tag so the advisory scan can evaluate it',
                ['lane' => 'deps']
            );
        }
    }

    if ($inventory !== []) {
        $result               = fetchAdvisories(array_keys($inventory), $offline, $refresh);
        $sources['packagist'] = $result['source'];
        $feedDown('packagist.org', $result['source'], 'composer advisory');

        foreach ($result['advisories'] as $pkg => $list) {
            if (!isset($inventory[$pkg])) {
                continue;
            }

            $version = $inventory[$pkg]['version'];

            foreach ($list as $adv) {
                if (!versionIsAffected($version, (string) ($adv['affectedVersions'] ?? ''))) {
                    continue;
                }

                $sev = match (strtolower((string) ($adv['severity'] ?? ''))) {
                    'critical'           => 'CRITICAL',
                    'high'               => 'HIGH',
                    'medium', 'moderate' => 'MEDIUM',
                    'low'                => 'LOW',
                    // Unscored counts as HIGH, as in the OSV lane.
                    default => 'HIGH',
                };

                $cveId = feedText($adv['cve'] ?? '');
                $advId = feedText($adv['advisoryId'] ?? '');
                $ids   = array_values(array_filter(array_unique(array_merge(
                    [$advId, $cveId],
                    array_map(static fn ($s) => feedText($s['remoteId'] ?? ''), \is_array($adv['sources'] ?? null) ? $adv['sources'] : [])
                ))));

                foreach ($ids as $id) {
                    $reported[$pkg][$id] = true;
                }

                finding(
                    $findings,
                    $sev,
                    'known-vulnerable dependency',
                    $inventory[$pkg]['source'] . ' — ' . $pkg . ' ' . $version,
                    ($cveId ?: $advId ?: '?') . ': ' . (feedText($adv['title'] ?? '') ?: 'no title') . ' (affects ' . (feedText($adv['affectedVersions'] ?? '') ?: '?') . ')',
                    'update ' . $pkg . ' past the affected range and re-run this gate',
                    ['lane' => 'deps', 'id' => $cveId ?: $advId ?: '?', 'package' => $pkg, 'version' => $version, 'aliases' => $ids]
                );
            }
        }
    }
}

// OSV.dev: the vendored JavaScript, plus the composer set again as a second source.
$jsPackages = $run('js') ? jsVendorInventory($root, $onDisk, $shipSet, $findings, $buildCheck) : [];
$osvQuery   = [];

foreach ($jsPackages as $p) {
    $osvQuery[] = ['ecosystem' => 'npm', 'name' => $p['npm'], 'version' => $p['version'], 'where' => $p['manifest'], 'lane' => 'js'];
}

foreach ($inventory as $name => $meta) {
    $v = normaliseVersion($meta['version']);

    if (!isBranchVersion($v)) {
        $osvQuery[] = ['ecosystem' => 'Packagist', 'name' => $name, 'version' => $v, 'where' => $meta['source'], 'lane' => 'deps'];
    }
}

if ($osvQuery !== []) {
    $osv            = fetchOsv(array_map(static fn ($q) => array_intersect_key($q, ['ecosystem' => 1, 'name' => 1, 'version' => 1]), $osvQuery), $offline, $refresh);
    $sources['osv'] = $osv['source'];
    $feedDown('api.osv.dev', $osv['source'], 'OSV advisory');

    foreach ($osvQuery as $i => $q) {
        foreach (($osv['vulns'][$i] ?? []) as $vuln) {
            $ids = array_merge([$vuln['id']], $vuln['aliases']);

            // Already reported by Packagist: keep one line, at the higher of the two ratings, carrying
            // both feeds' ids so the KEV step can match a CVE only one of them lists.
            if (array_intersect_key($reported[$q['name']] ?? [], array_flip($ids)) !== []) {
                $rank = ['LOW' => 1, 'MEDIUM' => 2, 'HIGH' => 3, 'CRITICAL' => 4];

                foreach ($findings as &$f) {
                    if (($f['package'] ?? null) !== $q['name'] || array_intersect(array_merge([$f['id']], $f['aliases'] ?? []), $ids) === []) {
                        continue;
                    }

                    $f['aliases'] = array_values(array_unique(array_merge($f['aliases'] ?? [], $ids)));

                    if (($rank[$vuln['severity']] ?? 0) > ($rank[$f['severity']] ?? 0)) {
                        $f['severity'] = $vuln['severity'];
                    }
                }
                unset($f);
                continue;
            }

            foreach ($ids as $id) {
                $reported[$q['name']][$id] = true;
            }

            $cve = current(array_filter($ids, static fn ($id) => str_starts_with($id, 'CVE-'))) ?: $vuln['id'];

            finding(
                $findings,
                $vuln['severity'],
                $q['lane'] === 'js' ? 'known-vulnerable vendored script' : 'known-vulnerable dependency',
                $q['where'] . ' — ' . $q['name'] . ' ' . $q['version'],
                $cve . ': ' . $vuln['summary'] . ($vuln['score'] !== null ? ' (CVSS ' . $vuln['score'] . ')' : '') . ' — https://osv.dev/vulnerability/' . $vuln['id'],
                'update ' . $q['name'] . ' to a release OSV lists as fixed' . ($q['lane'] === 'js' ? ', then record the new version and sha256 in ' . $q['where'] : '') . ', and re-run this gate',
                ['lane' => $q['lane'], 'id' => $cve, 'package' => $q['name'], 'version' => $q['version'], 'aliases' => $ids]
            );
        }
    }
}

// Joomla core: the oldest version the component installs on, and the newest release.
$joomla = ['minimum' => null, 'latest' => null];

if ($run('core')) {
    $joomla['minimum'] = declaredMinimumJoomla($root);
    $latest            = latestJoomlaRelease($offline, $refresh);
    $joomla['latest']  = $latest['version'];
    $feedDown('api.github.com', $latest['source'], 'latest Joomla release');

    if ($joomla['minimum'] === null) {
        finding($findings, 'HIGH', 'minimum Joomla version not found', 'administrator/components/com_j2commerce/script.j2commerce.php', 'no $this->minimumJoomla = \'x.y\' assignment was found, so the core check cannot tell which platform versions a merchant may run', 'restore the assignment, or update declaredMinimumJoomla() in this file to where it moved', ['lane' => 'core']);
    }

    $nvd            = fetchNvdJoomlaCore($offline, $refresh);
    $sources['nvd'] = $nvd['source'];
    $feedDown('services.nvd.nist.gov', $nvd['source'], 'Joomla core CVE');

    $minOnly = [];

    foreach ($nvd['cves'] ?? [] as $cve) {
        if ($joomla['latest'] !== null && nvdAffects($cve, $joomla['latest'])) {
            finding(
                $findings,
                severityFromScore($cve['score']),
                'Joomla release affected by a published CVE',
                'Joomla ' . $joomla['latest'] . ' (latest release)',
                $cve['id'] . ': ' . $cve['summary'] . ($cve['score'] !== null ? ' (CVSS ' . $cve['score'] . ')' : ''),
                'wait for the Joomla release that fixes it, then re-run this gate; a package built now ships onto a platform with no fix available',
                ['lane' => 'core', 'id' => $cve['id'], 'package' => 'joomla/cms', 'version' => $joomla['latest'], 'aliases' => [$cve['id']]]
            );
        } elseif ($joomla['minimum'] !== null && nvdAffects($cve, $joomla['minimum'])) {
            $minOnly[$cve['id']] = $cve;
        }
    }

    if ($minOnly !== []) {
        finding(
            $findings,
            'MEDIUM',
            'declared minimum Joomla has published CVEs',
            'Joomla ' . $joomla['minimum'] . ' (minimum in script.j2commerce.php)',
            \count($minOnly) . ' CVE(s) affect the oldest Joomla the component installs on but not the latest release: ' . implode(', ', \array_slice(array_keys($minOnly), 0, 12)) . (\count($minOnly) > 12 ? ', …' : ''),
            'consider raising $minimumJoomla so the installer refuses platform versions with known fixes available',
            ['lane' => 'core', 'id' => 'core-minimum:' . $joomla['minimum'], 'aliases' => array_keys($minOnly)]
        );

    }
}

// CISA KEV: any matched CVE on the actively-exploited list is CRITICAL, whatever its score.
if ($run('deps') || $run('js') || $run('core')) {
    $kev            = fetchKev($offline, $refresh);
    $sources['kev'] = $kev['source'];
    $feedDown('cisa.gov KEV', $kev['source'], 'actively-exploited (KEV)');

    foreach ($findings as &$f) {
        if ($f['class'] === 'declared minimum Joomla has published CVEs') {
            continue;
        }

        foreach (array_merge([$f['id']], $f['aliases'] ?? []) as $id) {
            if (isset($kev['kev'][$id])) {
                $f['severity']  = 'CRITICAL';
                $f['kev']       = true;
                $f['kev_added'] = $kev['kev'][$id];
                $f['what']      = 'KEV: actively exploited (added ' . $kev['kev'][$id] . '). ' . $f['what'];
                break;
            }
        }
    }
    unset($f);

    foreach (($minOnly ?? []) as $id => $cve) {
        if (isset($kev['kev'][$id])) {
            finding(
                $findings,
                'CRITICAL',
                'declared minimum Joomla has an actively exploited CVE',
                'Joomla ' . $joomla['minimum'] . ' (minimum in script.j2commerce.php)',
                'KEV: actively exploited (added ' . $kev['kev'][$id] . '). ' . $id . ': ' . $cve['summary'],
                'raise $minimumJoomla past the release that fixed ' . $id,
                ['lane' => 'core', 'id' => $id, 'aliases' => [$id], 'kev' => true, 'kev_added' => $kev['kev'][$id]]
            );
        }
    }
}

// Reviewed exceptions: a valid entry takes its finding out of the abort count, never out of the report.
// Only advisory lanes qualify, and an entry covers its id for the named package only.
$accepted = acceptedEntries($findings);
$expired  = [];

foreach ($accepted['all'] as $e) {
    if ($e['expired']) {
        $expired[$e['id'] . '|' . $e['package']] = $e;
    }
}

foreach ($findings as &$f) {
    // An actively exploited CVE always blocks until it is resolved.
    if (!\in_array($f['lane'], ['deps', 'js', 'core'], true) || !empty($f['kev'])) {
        continue;
    }

    $pkg = $f['package'] ?? ($f['lane'] === 'core' ? 'joomla/cms' : '');

    foreach (array_merge([$f['id']], $f['aliases'] ?? []) as $id) {
        if (isset($accepted['valid'][$id . '|' . $pkg])) {
            $f['accepted'] = $accepted['valid'][$id . '|' . $pkg]['expires'];
            break;
        }

        if (isset($expired[$id . '|' . $pkg])) {
            $f['what'] .= ' (its build/surface-accepted.json entry expired ' . $expired[$id . '|' . $pkg]['expires'] . ')';
            break;
        }
    }
}
unset($f);

// --- report -----------------------------------------------------------------

$order = ['CRITICAL' => 0, 'HIGH' => 1, 'MEDIUM' => 2, 'LOW' => 3];
usort($findings, static fn ($a, $b) => [$order[$a['severity']], $a['where']] <=> [$order[$b['severity']], $b['where']]);

$counts  = ['CRITICAL' => 0, 'HIGH' => 0, 'MEDIUM' => 0, 'LOW' => 0];
$blocked = 0;

foreach ($findings as $f) {
    $counts[$f['severity']]++;

    if (($f['severity'] === 'CRITICAL' || $f['severity'] === 'HIGH') && !isset($f['accepted'])) {
        $blocked++;
    }
}

$abort      = $blocked > 0;
$sourceLine = implode(', ', array_map(static fn ($k, $v) => $k . ': ' . $v, array_keys($sources), $sources));
$tag        = static fn (array $f): string => isset($f['accepted']) ? ' (accepted until ' . $f['accepted'] . ')' : '';

if ($json) {
    echo json_encode([
        'findings'        => $findings,
        'counts'          => $counts,
        'dependencies'    => $inventory,
        'vendored_js'     => $jsPackages,
        'joomla'          => $joomla,
        'advisory_source' => $sources['packagist'],
        'sources'         => $sources,
        'accepted'        => $accepted['all'],
        'abort'           => $abort,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
    exit($abort ? 1 : 0);
}

if ($buildCheck) {
    if ($findings === []) {
        echo 'Package surface check OK (' . \count($inventory) . ' deps, ' . \count($jsPackages) . " vendored scripts; {$sourceLine})\n";
        exit(0);
    }

    echo "\nPackage surface check: {$counts['CRITICAL']} CRITICAL, {$counts['HIGH']} HIGH, {$counts['MEDIUM']} MEDIUM, {$counts['LOW']} LOW\n";
    echo "  sources: {$sourceLine}\n";

    foreach ($findings as $f) {
        if ($f['severity'] === 'CRITICAL' || $f['severity'] === 'HIGH') {
            echo "  [{$f['severity']}] {$f['where']} — {$f['class']}" . $tag($f) . "\n";
        }
    }

    if ($counts['MEDIUM'] + $counts['LOW'] > 0) {
        echo "  (" . ($counts['MEDIUM'] + $counts['LOW']) . " lower-severity — run `php build/check_package_surface.php` for the full report)\n";
    }

    if ($abort) {
        echo "\nERROR: refusing to build. Resolve the CRITICAL and HIGH findings above; there is no override flag.\n";
        echo "       An advisory with no fixed release yet can be accepted for up to " . ACCEPT_MAX_DAY . " days in build/surface-accepted.json.\n\n";
        exit(1);
    }

    echo "\n";
    exit(0);
}

echo "\nPackage Surface Audit\n";
echo str_repeat('─', 78) . "\n";
echo "Dependencies inventoried: " . \count($inventory) . "\n";
echo "Vendored scripts:         " . \count($jsPackages) . "\n";
echo "Joomla checked:           " . ($run('core') ? 'minimum ' . ($joomla['minimum'] ?? '?') . ', latest ' . ($joomla['latest'] ?? '?') : 'not run') . "\n";
foreach ($sources as $k => $v) {
    echo str_pad('Source ' . $k . ':', 26) . $v . "\n";
}
echo "Findings:                 {$counts['CRITICAL']} CRITICAL, {$counts['HIGH']} HIGH, {$counts['MEDIUM']} MEDIUM, {$counts['LOW']} LOW\n\n";

if ($findings === []) {
    echo "Nothing shipped that git does not track, no artifact signatures, no matching advisories.\n\n";
    exit(0);
}

$current = null;
foreach ($findings as $f) {
    if ($f['severity'] !== $current) {
        $current = $f['severity'];
        echo "\n" . $current . "\n" . str_repeat('─', \strlen($current)) . "\n";
    }

    echo "  {$f['where']}" . $tag($f) . "\n";
    echo "    class: {$f['class']}\n";
    echo "    why:   {$f['what']}\n";
    echo "    fix:   {$f['fix']}\n\n";
}

if ($abort) {
    echo "ABORT: CRITICAL or HIGH findings present.\n\n";
}

exit($abort ? 1 : 0);
