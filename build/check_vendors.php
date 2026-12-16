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
 * Vendor library version checker and updater.
 *
 * Usage:
 *   php build/check_vendors.php              — check current vs latest
 *   php build/check_vendors.php --update     — download latest files from unpkg
 *   php build/check_vendors.php --pin        — update vendors.json to match latest versions
 *   php build/check_vendors.php --build-check — compact warning for build scripts (always exits 0)
 *   php build/check_vendors.php --rehash     — record each file's sha256 in vendors.json (no network)
 *
 * --update records the new hashes itself. check_package_surface.php fails the build when a
 * vendored file no longer matches its recorded sha256, so a hand-copied upgrade cannot leave
 * the declared version (and the advisory check that reads it) describing different bytes.
 */

declare(strict_types=1);

require_once __DIR__ . '/inc/cli_guard.php';
requireCli();

define('ROOT', dirname(__DIR__));

$update     = in_array('--update', $argv);
$pin        = in_array('--pin', $argv);
$buildCheck = in_array('--build-check', $argv);
$rehash     = in_array('--rehash', $argv);

if ($buildCheck) {
    runBuildCheck();
    exit(0);
}

$manifest = json_decode(file_get_contents(__DIR__ . '/vendors.json'), true);

if (!$manifest || empty($manifest['vendors'])) {
    echo "ERROR: Could not read build/vendors.json\n";
    exit(1);
}

if ($rehash) {
    $manifest = rehashManifest($manifest, $missing);
    writeManifest($manifest);

    if ($missing !== []) {
        echo "Not on disk, hash left unchanged: " . implode(', ', $missing) . "\n";
        exit(1);
    }

    echo "vendors.json hashes updated.\n";
    exit(0);
}

$col = [
    'reset'  => "\033[0m",
    'green'  => "\033[32m",
    'yellow' => "\033[33m",
    'red'    => "\033[31m",
    'cyan'   => "\033[36m",
    'bold'   => "\033[1m",
    'dim'    => "\033[2m",
];

$hasUpdates = false;
$errors     = [];
$latestMap  = [];

echo "\n{$col['bold']}Checking vendor libraries...{$col['reset']}\n\n";
printf("%-35s %-12s %-12s %s\n", 'Library', 'Current', 'Latest', 'Status');
echo str_repeat('─', 80) . "\n";

foreach ($manifest['vendors'] as $i => $vendor) {
    $name    = $vendor['name'];
    $npm     = $vendor['npm'];
    $current = $vendor['version'];

    $latest        = fetchLatestVersion($npm);
    $latestMap[$i] = $latest;

    if ($latest === null) {
        $status = "{$col['dim']}registry error{$col['reset']}";
        $errors[] = $npm;
    } elseif ($current === null) {
        $status = "{$col['yellow']}untracked — pin to: {$latest}{$col['reset']}";
        $hasUpdates = true;
    } elseif ($current === $latest) {
        $status = "{$col['green']}up to date{$col['reset']}";
    } else {
        [$cMaj, $cMin] = explode('.', $current . '.0.0');
        [$lMaj, $lMin] = explode('.', $latest . '.0.0');
        if ($lMaj > $cMaj) {
            $status = "{$col['red']}MAJOR update available{$col['reset']}";
        } elseif ($lMin > $cMin) {
            $status = "{$col['yellow']}minor update available{$col['reset']}";
        } else {
            $status = "{$col['cyan']}patch available{$col['reset']}";
        }
        $hasUpdates = true;
    }

    printf(
        "%-35s %-12s %-12s %s\n",
        $name,
        $current ?? ($col['dim'] . 'unknown' . $col['reset']),
        $latest ?? 'n/a',
        $status
    );
}

echo "\n";

if (!empty($errors)) {
    echo "{$col['yellow']}Registry lookup failed for: " . implode(', ', $errors) . "{$col['reset']}\n\n";
}

if ($pin || $update) {
    $downloaded = [];
    $repinned   = [];

    foreach ($manifest['vendors'] as $i => $vendor) {
        $latest = $latestMap[$i] ?? null;
        if ($latest === null) {
            continue;
        }

        if ($pin && $vendor['version'] !== $latest) {
            echo "Pinning {$vendor['name']} {$vendor['version']} → {$latest}\n";
            $manifest['vendors'][$i]['version'] = $latest;
            $repinned[]                         = $i;
        }

        if ($update) {
            $vendorForDownload = $pin ? $manifest['vendors'][$i] : $vendor;
            $downloaded        = array_merge($downloaded, downloadVendorFiles($vendorForDownload, $col));
        }
    }

    // A hash describes bytes on disk: only files downloaded in this run get a new one, and a
    // re-pinned file that was not downloaded loses its old hash rather than vouch for old bytes.
    foreach ($repinned as $i) {
        foreach ($manifest['vendors'][$i]['files'] as $j => $file) {
            if (!\in_array($file['dest'], $downloaded, true)) {
                unset($manifest['vendors'][$i]['files'][$j]['sha256']);
            }
        }
    }

    writeManifest($update ? rehashManifest($manifest, $missing, $downloaded) : $manifest);
    echo "{$col['green']}vendors.json updated.{$col['reset']}\n";
}

if (!$hasUpdates && empty($errors)) {
    echo "{$col['green']}All vendors are up to date.{$col['reset']}\n";
} elseif ($hasUpdates && !$update) {
    echo "Run {$col['bold']}php build/check_vendors.php --update --pin{$col['reset']} to download latest files and update vendors.json.\n";
}

echo "\n";

// ─── Helpers ────────────────────────────────────────────────────────────────

/**
 * Same digest as check_package_surface.php::vendorHash(): CRLF folded to LF first.
 *
 * @param ?list<string> $only  limit to these dest paths; null = every file
 */
function rehashManifest(array $manifest, ?array &$missing = [], ?array $only = null): array
{
    $missing = [];

    foreach ($manifest['vendors'] as $i => $vendor) {
        foreach (($vendor['files'] ?? []) as $j => $file) {
            if ($only !== null && !\in_array($file['dest'] ?? '', $only, true)) {
                continue;
            }

            $body = @file_get_contents(ROOT . '/' . ($file['dest'] ?? ''));

            if ($body === false) {
                $missing[] = $file['dest'] ?? '?';
                continue;
            }

            $manifest['vendors'][$i]['files'][$j]['sha256'] = hash('sha256', str_replace("\r\n", "\n", $body));
        }
    }

    return $manifest;
}

function writeManifest(array $manifest): void
{
    file_put_contents(__DIR__ . '/vendors.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}

function runBuildCheck(): void
{
    $manifest = json_decode(file_get_contents(__DIR__ . '/vendors.json'), true);
    if (!$manifest || empty($manifest['vendors'])) {
        return;
    }

    $outdated  = [];
    $upToDate  = [];
    $total     = count($manifest['vendors']);

    foreach ($manifest['vendors'] as $vendor) {
        $latest = fetchLatestVersion($vendor['npm']);
        if ($latest === null || $latest === $vendor['version']) {
            $upToDate[] = $vendor['name'];
            continue;
        }
        $outdated[] = sprintf(
            '  %-35s %s → %s',
            $vendor['name'],
            $vendor['version'] ?? 'untracked',
            $latest
        );
    }

    $line = str_repeat('─', 62);

    if (empty($outdated)) {
        $checked = count($upToDate);
        echo "Vendors: {$checked}/{$total} up to date\n";
        return;
    }

    $upToDateCount = count($upToDate);
    echo "\n┌{$line}┐\n";
    echo "│  ⚠  VENDOR LIBRARIES HAVE UPDATES AVAILABLE" . str_repeat(' ', 16) . "│\n";
    echo "├{$line}┤\n";
    foreach ($outdated as $row) {
        echo "│" . str_pad($row, 62) . "│\n";
    }
    if ($upToDateCount > 0) {
        $okLine = "  {$upToDateCount} other " . ($upToDateCount === 1 ? 'library' : 'libraries') . " up to date";
        echo "│" . str_pad($okLine, 62) . "│\n";
    }
    echo "├{$line}┤\n";
    echo "│  To update, run:                                             │\n";
    echo "│    php build/check_vendors.php --update --pin               │\n";
    echo "│  Then commit the updated vendor files and vendors.json.      │\n";
    echo "└{$line}┘\n\n";
}

function fetchLatestVersion(string $npm): ?string
{
    $url = 'https://registry.npmjs.org/' . rawurlencode($npm) . '/latest';
    $ctx = stream_context_create(['http' => [
        'timeout' => 10,
        'header'  => "User-Agent: j2commerce-vendor-checker\r\n",
    ]]);

    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) {
        return null;
    }

    $data = json_decode($body, true);
    return $data['version'] ?? null;
}

/** unpkg redirects a version range to the exact file; follow those, but only within unpkg.com. */
function fetchUnpkg(string $url): string|false
{
    for ($hop = 0; $hop < 5; $hop++) {
        $ctx  = stream_context_create(['http' => [
            'timeout'         => 30,
            'follow_location' => false,
            'ignore_errors'   => true,
            'header'          => "User-Agent: j2commerce-vendor-checker\r\n",
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        // PHP 8.4 added http_get_last_response_headers(); 8.5 deprecates the $http_response_header local.
        // DELETE WHEN: minimum supported PHP >= 8.4 (then drop the $http_response_header fallback).
        $head   = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
        $status = 0;
        $next   = null;

        foreach ($head as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
                $next   = null;
            } elseif (preg_match('#^Location:\s*(\S+)#i', $line, $m)) {
                $next = $m[1];
            }
        }

        if ($status >= 200 && $status < 300) {
            return $body;
        }

        if ($status < 300 || $status > 399 || $next === null) {
            return false;
        }

        $url = str_starts_with($next, '/') ? 'https://unpkg.com' . $next : $next;

        if (!str_starts_with($url, 'https://unpkg.com/')) {
            return false;
        }
    }

    return false;
}

/** @return list<string>  dest paths written */
function downloadVendorFiles(array $vendor, array $col): array
{
    $version = $vendor['version'];
    $written = [];
    if ($version === null) {
        echo "{$col['dim']}Skipping {$vendor['name']} — version not pinned{$col['reset']}\n";
        return $written;
    }

    foreach ($vendor['files'] as $file) {
        $url  = "https://unpkg.com/{$vendor['npm']}@{$version}/{$file['src']}";
        $dest = ROOT . '/' . $file['dest'];

        $dir = dirname($dest);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $body = fetchUnpkg($url);
        if ($body === false || strlen($body) < 100) {
            echo "{$col['red']}FAILED{$col['reset']} {$vendor['name']}: {$file['src']}\n";
            continue;
        }

        if (file_put_contents($dest, $body) !== false) {
            $written[] = $file['dest'];
        }
        $kb = round(strlen($body) / 1024);
        echo "{$col['green']}OK{$col['reset']}     {$vendor['name']}: {$file['dest']} ({$kb}KB)\n";
    }

    return $written;
}
