<?php

/**
 * @package     J2Commerce
 * @subpackage  plg_system_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\System\J2Commerce\Helper;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Http\HttpFactory;

class GeocodingHelper
{
    /** Precision of a result; PRECISION_UNKNOWN is also what rows cached before 6.7.1 carry. */
    public const PRECISION_UNKNOWN  = '';
    public const PRECISION_ADDRESS  = 'address';
    public const PRECISION_STREET   = 'street';
    public const PRECISION_POSTCODE = 'postcode';
    public const PRECISION_CITY     = 'city';
    public const PRECISION_REGION   = 'region';

    private const NOMINATIM_URL = 'https://nominatim.openstreetmap.org/search';

    private const SOURCE_NOMINATIM = 'nominatim';

    /** Cache duration: 90 days in seconds. Set to 0 for permanent. */
    private const CACHE_TTL = 7776000;

    /** "Not found" answers expire sooner (7 days): the address may be added to the map data. */
    private const MISS_TTL = 604800;

    /** Stored in the precision column of a "not found" row, never returned to callers. */
    private const PRECISION_NONE = 'none';

    /** The usage policy allows one request per second; the rest absorbs wake-up and connection jitter. */
    private const REQUEST_INTERVAL_US = 1200000;

    /** A lookup, including its city fallback, waits no longer than this for its turn; then it is skipped. */
    private const MAX_WAIT_US = 5000000;

    /** After a failed request nobody asks again for this long, so page views do not queue for a service that is down. */
    private const FAILURE_PAUSE_US = 30000000;

    /** Neither the queue nor a pause reaches this far ahead, so a later slot means the database clock was set back. */
    private const STALE_SLOT_US = 60000000;

    private const HTTP_TIMEOUT_SECONDS = 5;

    /** The shared row is normally locked for milliseconds; a caller's open transaction can hold it much longer. */
    private const LOCK_WAIT_SECONDS = 2;

    /** Same length as the address_text column; a longer address is not a usable search. */
    private const MAX_ADDRESS_LENGTH = 500;

    private const DB_NOW_US = "TIMESTAMPDIFF(MICROSECOND, '1970-01-01 00:00:00', UTC_TIMESTAMP(6))";

    /** Expired rows removed after each new one, so addresses do not outlive their use for long. */
    private const PURGE_BATCH = 50;

    /** @return array{lat: float, lng: float}|null */
    public static function geocode(string $address, string $nominatimEmail = ''): ?array
    {
        $budget = self::MAX_WAIT_US;

        return self::coordinates(self::lookup($address, $nominatimEmail, $budget) ?: null);
    }

    /** @return array{lat: float, lng: float}|null */
    public static function geocodeStructured(
        string $street,
        string $city,
        string $state = '',
        string $zip = '',
        string $country = '',
        string $nominatimEmail = ''
    ): ?array {
        return self::coordinates(self::geocodeDetailed($street, $city, $state, $zip, $country, $nominatimEmail));
    }

    /**
     * Same lookup as geocodeStructured(), plus how precise the match is and which service supplied it.
     *
     * @return array{lat: float, lng: float, precision: string, source: string}|null
     */
    public static function geocodeDetailed(
        string $street,
        string $city,
        string $state = '',
        string $zip = '',
        string $country = '',
        string $nominatimEmail = ''
    ): ?array {
        $fullAddress = implode(', ', array_filter([$street, $city, $state, $zip, $country]));
        $cityAddress = implode(', ', array_filter([$city, $state, $zip, $country]));

        $budget = self::MAX_WAIT_US;
        $result = self::lookup($fullAddress, $nominatimEmail, $budget);

        // Skipped or failed: the street may well exist, so do not offer the city in its place.
        if ($result === false) {
            return null;
        }

        if ($cityAddress === $fullAddress) {
            return self::withoutStreetPrecision($result);
        }

        return $result ?? self::withoutStreetPrecision(self::lookup($cityAddress, $nominatimEmail, $budget) ?: null);
    }

    /** True for postcode, city and region matches. Street, address and unknown (rows cached before 6.7.1) count as exact. */
    public static function isApproximate(string $precision): bool
    {
        return \in_array($precision, [self::PRECISION_POSTCODE, self::PRECISION_CITY, self::PRECISION_REGION], true);
    }

    /** A lookup that sent no street cannot have found one, whatever the service or an older cache row says. */
    private static function withoutStreetPrecision(?array $result): ?array
    {
        if ($result !== null && !self::isApproximate($result['precision'])) {
            $result['precision'] = self::PRECISION_CITY;
        }

        return $result;
    }

    /** @return array{lat: float, lng: float}|null */
    private static function coordinates(?array $result): ?array
    {
        return $result === null ? null : ['lat' => $result['lat'], 'lng' => $result['lng']];
    }

    /**
     * Null means the address was not found; false means the lookup was skipped or failed and may work later.
     *
     * @param int $budget Microseconds this page view may still wait; reduced by the time waited.
     *
     * @return array{lat: float, lng: float, precision: string, source: string}|false|null
     */
    private static function lookup(string $address, string $nominatimEmail, int &$budget): array|false|null
    {
        $address = trim(mb_substr(trim($address), 0, self::MAX_ADDRESS_LENGTH));

        if ($address === '') {
            return null;
        }

        $cacheKey = self::normalizeAddress($address);
        // "Not found" rows use their own key, so code that reads this table by address hash never sees them.
        $missKey = md5('miss|' . $cacheKey);
        $answer  = self::cachedAnswer($cacheKey, $missKey);

        if ($answer !== false) {
            return $answer;
        }

        $waited = self::waitForTurn($budget);

        if ($waited === null) {
            return false;
        }

        // Another request, such as a reload of the same page, may have stored the answer meanwhile.
        if ($waited > 0) {
            $budget -= $waited;
            $answer = self::cachedAnswer($cacheKey, $missKey);

            if ($answer !== false) {
                return $answer;
            }
        }

        $result = self::callNominatim($address, $nominatimEmail);

        if ($result === false) {
            return false;
        }

        if ($result === null) {
            self::saveToCache($missKey, $address, [
                'lat'       => 0.0,
                'lng'       => 0.0,
                'precision' => self::PRECISION_NONE,
                'source'    => self::SOURCE_NOMINATIM,
            ]);

            return null;
        }

        self::saveToCache($cacheKey, $address, $result);

        return $result;
    }

    /** @return array{lat: float, lng: float, precision: string, source: string}|false|null False when nothing is cached, null when a "not found" answer is. */
    private static function cachedAnswer(string $cacheKey, string $missKey): array|false|null
    {
        return self::getFromCache($cacheKey, self::CACHE_TTL)
            ?? (self::getFromCache($missKey, self::MISS_TTL) === null ? false : null);
    }

    private static function normalizeAddress(string $address): string
    {
        $normalized = mb_strtolower($address, 'UTF-8');
        $normalized = preg_replace('/\s+/', ' ', $normalized);
        $normalized = preg_replace('/[.,]+$/', '', $normalized);

        return md5(trim($normalized));
    }

    /** @return array{lat: float, lng: float, precision: string, source: string}|null */
    private static function getFromCache(string $cacheKey, int $ttl): ?array
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true);

        $query->select($db->quoteName(['latitude', 'longitude', 'precision', 'source', 'created']))
            ->from($db->quoteName('#__j2commerce_geocode_cache'))
            ->where($db->quoteName('address_hash') . ' = :hash')
            ->bind(':hash', $cacheKey);

        try {
            $row = $db->setQuery($query)->loadObject();
        } catch (\Exception $e) {
            Log::add('Geocode cache read failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            return null;
        }

        if ($row === null) {
            return null;
        }

        if ($ttl > 0 && (time() - strtotime($row->created)) > $ttl) {
            self::deleteFromCache($cacheKey);

            return null;
        }

        return [
            'lat'       => (float) $row->latitude,
            'lng'       => (float) $row->longitude,
            'precision' => (string) $row->precision,
            'source'    => (string) $row->source,
        ];
    }

    /**
     * Null means the service answered "no such address"; false means it gave no usable answer, which must not be cached.
     *
     * @return array{lat: float, lng: float, precision: string, source: string}|false|null
     */
    private static function callNominatim(string $address, string $nominatimEmail): array|false|null
    {
        $userAgent = 'J2Commerce-LeafletMap/6.0 (' . ($nominatimEmail ?: 'admin@example.com') . ')';

        $params = [
            'q'              => $address,
            'format'         => 'jsonv2',
            'addressdetails' => 0,
            'limit'          => 1,
        ];

        $url = self::NOMINATIM_URL . '?' . http_build_query($params);

        try {
            // Certificate verification stays on: the response is cached for 90 days.
            $http     = (new HttpFactory())->getHttp();
            $response = $http->get($url, [
                'User-Agent' => $userAgent,
                'Accept'     => 'application/json',
            ], self::HTTP_TIMEOUT_SECONDS);

            if ($response->getStatusCode() !== 200) {
                Log::add(
                    'Nominatim API returned HTTP ' . $response->getStatusCode() . ' for address ref ' . self::logReference($address),
                    Log::WARNING,
                    'com_j2commerce'
                );

                // These reject this one address; any other status means the service itself is refusing or down.
                if (!\in_array($response->getStatusCode(), [400, 413, 414], true)) {
                    self::pauseRequests();
                }

                return false;
            }

            $data = json_decode((string) $response->getBody(), true);

            if ($data === []) {
                Log::add(
                    'Nominatim returned no results for address ref ' . self::logReference($address),
                    Log::INFO,
                    'com_j2commerce'
                );

                return null;
            }

            if (!isset($data[0]['lat'], $data[0]['lon'])) {
                Log::add('Nominatim returned an unreadable response for address ref ' . self::logReference($address), Log::WARNING, 'com_j2commerce');
                self::pauseRequests();

                return false;
            }

            return [
                'lat'       => (float) $data[0]['lat'],
                'lng'       => (float) $data[0]['lon'],
                'precision' => self::precisionFromResult($data[0]),
                'source'    => self::SOURCE_NOMINATIM,
            ];
        } catch (\Exception $e) {
            Log::add(
                // The transport's message can repeat the request URL, which holds the address.
                'Nominatim geocoding error (' . $e::class . ') for address ref ' . self::logReference($address),
                Log::ERROR,
                'com_j2commerce'
            );
            self::pauseRequests();

            return false;
        }
    }

    /** A short reference in place of the address, so log lines can be matched to each other. */
    private static function logReference(string $address): string
    {
        return substr(hash_hmac('sha256', $address, (string) Factory::getApplication()->get('secret')), 0, 8);
    }

    /** Rank bands: https://nominatim.org/release-docs/latest/customize/Ranking/ (postcodes have no fixed rank). */
    private static function precisionFromResult(array $place): string
    {
        if (($place['addresstype'] ?? '') === 'postcode' || ($place['type'] ?? '') === 'postcode') {
            return self::PRECISION_POSTCODE;
        }

        $rank = (int) ($place['place_rank'] ?? 0);

        return match (true) {
            $rank >= 28 => self::PRECISION_ADDRESS,
            $rank >= 26 => self::PRECISION_STREET,
            $rank >= 13 => self::PRECISION_CITY,
            $rank >= 1  => self::PRECISION_REGION,
            default     => self::PRECISION_UNKNOWN,
        };
    }

    /** @param array{lat: float, lng: float, precision: string, source: string} $result */
    private static function saveToCache(string $cacheKey, string $address, array $result): void
    {
        $db  = Factory::getContainer()->get(DatabaseInterface::class);
        $now = Factory::getDate()->toSql();

        $record = (object) [
            'address_hash' => $cacheKey,
            'address_text' => mb_substr($address, 0, self::MAX_ADDRESS_LENGTH),
            'latitude'     => $result['lat'],
            'longitude'    => $result['lng'],
            'precision'    => $result['precision'],
            'source'       => $result['source'],
            'created'      => $now,
        ];

        try {
            $db->insertObject('#__j2commerce_geocode_cache', $record);
            self::purgeExpired($db);
        } catch (\Exception $e) {
            Log::add(
                'Geocode cache write skipped (likely duplicate): ' . $e->getMessage(),
                Log::DEBUG,
                'com_j2commerce'
            );
        }
    }

    private static function purgeExpired(DatabaseInterface $db): void
    {
        if (self::CACHE_TTL === 0) {
            return;
        }

        $cutoff     = Factory::getDate('-' . self::CACHE_TTL . ' seconds')->toSql();
        $missCutoff = Factory::getDate('-' . self::MISS_TTL . ' seconds')->toSql();
        $none       = self::PRECISION_NONE;
        $created    = $db->quoteName('created');
        $isMiss     = $db->quoteName('precision') . ' = :none';
        $query      = $db->getQuery(true)
            ->delete($db->quoteName('#__j2commerce_geocode_cache'))
            ->where('(' . $created . ' < :cutoff OR (' . $created . ' < :missCutoff AND ' . $isMiss . '))')
            ->bind(':cutoff', $cutoff)
            ->bind(':missCutoff', $missCutoff)
            ->bind(':none', $none)
            ->setLimit(self::PURGE_BATCH);

        $db->setQuery($query)->execute();
    }

    private static function deleteFromCache(string $cacheKey): void
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true);

        $query->delete($db->quoteName('#__j2commerce_geocode_cache'))
            ->where($db->quoteName('address_hash') . ' = :hash')
            ->bind(':hash', $cacheKey);

        try {
            $db->setQuery($query)->execute();
        } catch (\Exception $e) {
            Log::add('Geocode cache delete failed: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');
        }
    }

    /**
     * Claims the next free request slot and sleeps until it.
     *
     * @return int|null Microseconds waited, or null when the queue is longer than $maxWait or unavailable.
     */
    private static function waitForTurn(int $maxWait): ?int
    {
        try {
            $db   = Factory::getContainer()->get(DatabaseInterface::class);
            $wait = self::withShortLockWait($db, static fn (): ?int => self::claimSlot($db, $maxWait));

            if ($wait === null) {
                // Either the queue is too long, or this is the first lookup and the service has no row yet.
                $service = self::SOURCE_NOMINATIM;
                $query   = $db->getQuery(true)
                    ->select('COUNT(*)')
                    ->from($db->quoteName('#__j2commerce_geocode_throttle'))
                    ->where($db->quoteName('service') . ' = :service')
                    ->bind(':service', $service);

                if ((int) $db->setQuery($query)->loadResult() === 0) {
                    $db->setQuery(
                        'INSERT IGNORE INTO ' . $db->quoteName('#__j2commerce_geocode_throttle')
                        . ' (' . $db->quoteName('service') . ', ' . $db->quoteName('next_slot') . ')'
                        . ' VALUES (' . $db->quote($service) . ', 0)'
                    )->execute();

                    $wait = self::withShortLockWait($db, static fn (): ?int => self::claimSlot($db, $maxWait));
                }
            }
        } catch (\Exception $e) {
            Log::add('Geocoding request slot unavailable: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            return null;
        }

        if ($wait === null) {
            Log::add('Geocoding lookup skipped: the request queue is full', Log::INFO, 'com_j2commerce');

            return null;
        }

        if ($wait > 0) {
            usleep($wait);
        }

        return $wait;
    }

    /** Moves the shared slot past the longest wait, so lookups are skipped at once until the pause ends. */
    private static function pauseRequests(): void
    {
        try {
            $db      = Factory::getContainer()->get(DatabaseInterface::class);
            $service = self::SOURCE_NOMINATIM;
            $slot    = $db->quoteName('next_slot');
            $query   = $db->getQuery(true)
                ->update($db->quoteName('#__j2commerce_geocode_throttle'))
                ->set($slot . ' = GREATEST(' . $slot . ', ' . self::DB_NOW_US . ' + ' . self::FAILURE_PAUSE_US . ')')
                ->where($db->quoteName('service') . ' = :service')
                ->bind(':service', $service);

            self::withShortLockWait($db, static fn () => $db->setQuery($query)->execute());
        } catch (\Exception $e) {
            Log::add('Geocoding pause could not be set: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');
        }
    }

    /** Runs a write to the shared row, giving up after LOCK_WAIT_SECONDS instead of the server's usual limit. */
    private static function withShortLockWait(DatabaseInterface $db, callable $write): mixed
    {
        $usual = (int) $db->setQuery('SELECT @@SESSION.innodb_lock_wait_timeout')->loadResult();
        $db->setQuery('SET SESSION innodb_lock_wait_timeout = ' . self::LOCK_WAIT_SECONDS)->execute();

        try {
            return $write();
        } finally {
            $db->setQuery('SET SESSION innodb_lock_wait_timeout = ' . $usual)->execute();
        }
    }

    /**
     * One UPDATE reads and moves the shared timestamp, so parallel requests on any web server get different slots.
     * Only the database clock is used, in UTC; web server clocks may disagree and local time repeats an hour.
     * Inside a caller's transaction the row stays locked until that commits; see LOCK_WAIT_SECONDS.
     * LAST_INSERT_ID(expr) hands the claimed slot back to this connection only, so it is read after the UPDATE.
     * The second half of the WHERE reclaims a stale slot (STALE_SLOT_US), which would otherwise block every lookup.
     *
     * @return int|null Microseconds until the claimed slot, or null when none was claimed.
     */
    private static function claimSlot(DatabaseInterface $db, int $maxWait): ?int
    {
        $service = self::SOURCE_NOMINATIM;
        $stale   = self::STALE_SLOT_US;
        $slot    = $db->quoteName('next_slot');
        $now     = self::DB_NOW_US;

        $query = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_geocode_throttle'))
            ->set(
                $slot . ' = LAST_INSERT_ID(IF(' . $slot . ' > ' . $now . ' + ' . $stale . ', ' . $now
                . ', GREATEST(' . $slot . ', ' . $now . '))) + ' . self::REQUEST_INTERVAL_US
            )
            ->where($db->quoteName('service') . ' = :service')
            ->where('(' . $slot . ' <= ' . $now . ' + ' . $maxWait . ' OR ' . $slot . ' > ' . $now . ' + ' . $stale . ')')
            ->bind(':service', $service, ParameterType::STRING);

        $db->setQuery($query)->execute();

        if ($db->getAffectedRows() === 0) {
            return null;
        }

        $wait = (int) $db->setQuery('SELECT CAST(LAST_INSERT_ID() AS SIGNED) - ' . $now)->loadResult();

        return min($maxWait, max(0, $wait));
    }
}
