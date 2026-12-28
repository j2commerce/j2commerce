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
 * Country and zone seed checker.
 *
 * Fails on an empty code, a code used twice within a country (or by two countries), a duplicate id,
 * a zone of an unknown country, a name with unexpected characters, and a seed line it cannot read.
 * It also fails when a ZoneDataHelper correction and the seed disagree, because a new store and an
 * updated store would then hold different data.
 *
 * Usage: php build/check_zone_data.php   (exit 1 on any finding)
 */

declare(strict_types=1);

const TEXT = "'((?:[^'\\\\]|\\\\.|'')*)'";

$base     = \dirname(__DIR__) . '/administrator/components/com_j2commerce/';
$findings = [];

/** @return list<list<string>> */
function readRows(string $file, string $pattern, array &$findings): array
{
    $rows  = [];
    $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];

    foreach ($lines as $index => $line) {
        if (!preg_match('~^[\s,]*\(|VALUES\s*\(~i', $line)) {
            continue;
        }

        $place = basename($file) . ':' . ($index + 1);

        if (!preg_match($pattern, $line, $match)) {
            $findings[] = "$place cannot be read: " . trim($line);
            continue;
        }

        $ending = str_starts_with(ltrim($lines[$index + 1] ?? ''), '(') ? ',' : ';';

        if (!str_ends_with(rtrim($line), $ending)) {
            $findings[] = "$place must end in \"$ending\"";
        }

        $rows[] = array_map(static fn (string $value): string => str_replace(["''", "\\'"], "'", $value), \array_slice($match, 1));
    }

    return $rows;
}

function hasUnexpectedCharacters(string $name): bool
{
    return trim($name) !== $name || !preg_match("~^[\\p{L}\\p{M}\\p{Nd} .,'’()/&-]+$~u", $name) || str_contains($name, '  ');
}

$countries = [];
$numbers   = [];
$isoCodes  = [];

foreach (readRows($base . 'sql/install/mysql/countries.sql', '~^\s*\((\d+),\s*' . TEXT . ',\s*' . TEXT . ',\s*' . TEXT . ',\s*(\d+),\s*([01]),\s*\d+\)[,;]?\s*$~u', $findings) as [$id, $name, $iso2, $iso3, $number, $enabled]) {
    if (isset($countries[$id])) {
        $findings[] = "country $id is listed twice";
    }

    if (!preg_match('~^[A-Z]{2}$~', $iso2) || !preg_match('~^[A-Z]{3}$~', $iso3)) {
        $findings[] = "country $id \"$name\" has a missing or malformed code: \"$iso2\", \"$iso3\"";
    }

    foreach ([$iso2, $iso3] as $code) {
        if (isset($isoCodes[$code])) {
            $findings[] = "country $id \"$name\" repeats the code \"$code\" of country {$isoCodes[$code]}";
        }

        $isoCodes[$code] = $id;
    }

    if (hasUnexpectedCharacters($name)) {
        $findings[] = "country $id has unexpected characters in its name: \"$name\"";
    }

    $countries[$id] = [$iso2, $iso3, $name, (int) $enabled];
    $numbers[$id]   = (int) $number;
}

$zones     = [];
$zoneCodes = [];

foreach (readRows($base . 'sql/install/mysql/zones.sql', '~^\s*\((\d+),\s*(\d+),\s*' . TEXT . ',\s*' . TEXT . ',\s*([01]),\s*\d+\)[,;]?\s*$~u', $findings) as [$id, $countryId, $code, $name, $enabled]) {
    if (isset($zones[$id])) {
        $findings[] = "zone $id is listed twice";
    }

    if (!isset($countries[$countryId])) {
        $findings[] = "zone $id \"$name\" belongs to the unknown country $countryId";
    }

    $key = $countryId . '|' . mb_strtoupper($code);

    if (trim($code) === '') {
        $findings[] = "zone $id \"$name\" (country $countryId) has an empty code";
    } elseif (trim($code) !== $code) {
        $findings[] = "zone $id \"$name\" (country $countryId) has spaces around its code";
    } elseif (isset($zoneCodes[$key])) {
        $findings[] = "zone $id \"$name\" repeats the code \"$code\" of zone {$zoneCodes[$key]} in country $countryId";
    }

    $zoneCodes[$key] = $id;

    if (hasUnexpectedCharacters($name)) {
        $findings[] = "zone $id has unexpected characters in its name: \"$name\"";
    }

    $zones[$id] = [(int) $countryId, $code, $name, (int) $enabled];
}

if (\count($countries) < 200 || \count($zones) < 3000) {
    $findings[] = \sprintf('only %d countries and %d zones were read; the seed files or this checker are broken', \count($countries), \count($zones));
}

\define('_JEXEC', 1);
require $base . 'src/Helper/ZoneDataHelper.php';

$helper = new ReflectionClass(J2Commerce\Component\J2commerce\Administrator\Helper\ZoneDataHelper::class);

// A later release may correct the same row again, so only the last word on each row is compared.
$expected = ['zone' => [], 'country' => []];

foreach ($helper->getConstant('CORRECTIONS') as $entries) {
    foreach ($entries['rename'] as [$id, $countryId, $code, , $name]) {
        $expected['zone'][$id] = [$countryId, $code, $name, 1];
    }

    foreach ($entries['recode'] as [$id, $countryId, , , $code, $name]) {
        $expected['zone'][$id] = [$countryId, $code, $name, 1];
    }

    foreach ($entries['retire'] as [$id, $countryId, $code, $shipped]) {
        $expected['zone'][$id] = [$countryId, $code, end($shipped), 0];
    }

    foreach ($entries['add'] as [$id, $countryId, $code, $name]) {
        $expected['zone'][$id] = [$countryId, $code, $name, 1];
    }
}

foreach ($helper->getConstant('COUNTRY_CORRECTIONS') as $entries) {
    foreach ($entries['change'] as [$id, , , , $iso2, $iso3, $name]) {
        $expected['country'][$id] = [$iso2, $iso3, $name, 1];
    }

    foreach ($entries['retire'] as [$id, $iso2, $iso3, $shipped]) {
        $expected['country'][$id] = [$iso2, $iso3, end($shipped), 0];
    }

    foreach ($entries['add'] as [$id, $iso2, $iso3, $number, $name]) {
        if (($numbers[$id] ?? null) !== (int) $number) {
            $findings[] = "country $id: the correction gives the number $number but the seed has " . ($numbers[$id] ?? 'none');
        }

        $expected['country'][$id] = [$iso2, $iso3, $name, 1];
    }
}

foreach (['zone' => $zones, 'country' => $countries] as $type => $seed) {
    foreach ($expected[$type] as $id => $row) {
        if (($seed[$id] ?? null) !== $row) {
            $findings[] = "$type $id: the correction gives " . json_encode($row, JSON_UNESCAPED_UNICODE) . ' but the seed has ' . json_encode($seed[$id] ?? null, JSON_UNESCAPED_UNICODE);
        }
    }
}

foreach ($findings as $finding) {
    echo $finding, PHP_EOL;
}

printf("%d countries, %d zones, %d finding(s)\n", \count($countries), \count($zones), \count($findings));

exit($findings === [] ? 0 : 1);
