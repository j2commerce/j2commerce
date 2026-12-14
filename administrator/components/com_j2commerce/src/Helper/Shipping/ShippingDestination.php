<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Administrator\Helper\Shipping;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Session\SessionInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * The ship-to address a GetShippingRates handler quotes against.
 *
 * Shipping plugins call resolve($order, $context) instead of reading the
 * 'j2commerce' session keys themselves.
 */
final class ShippingDestination
{
    /** @var array<string, array{0: string, 1: string, 2: bool}> */
    private static array $codes = [];

    /** @var array<string, array<string, mixed>> */
    private static array $addresses = [];

    public function __construct(
        public readonly int $countryId = 0,
        public readonly int $zoneId = 0,
        public readonly string $countryCode = '',
        public readonly string $zoneCode = '',
        public readonly string $postcode = '',
        public readonly string $city = '',
        public readonly string $address1 = '',
        public readonly string $address2 = '',
    ) {
    }

    /**
     * Source order: the order's own ship-to (any order object exposing a public getShippingAddress(),
     * today only the admin order-edit adapter), then the cart estimator's values when $context is
     * 'estimate' and they name a country, then the account's saved address, then the guest ship-to
     * (guests only), then the estimator's values.
     */
    public static function resolve(?object $order = null, string $context = 'checkout'): ?self
    {
        if ($order !== null && method_exists($order, 'getShippingAddress')) {
            $address = $order->getShippingAddress();

            if (\is_object($address) || \is_array($address)) {
                $destination = self::fromArray(get_object_vars((object) $address));

                if ($destination !== null) {
                    return $destination;
                }
            }
        }

        $app      = Factory::getApplication();
        $session  = $app->getSession();
        $estimate = null;

        if ($context === 'estimate') {
            $estimate = self::fromSession($session);

            if ($estimate !== null && $estimate->countryId > 0) {
                return $estimate;
            }
        }

        $userId = (int) ($app->getIdentity()?->id ?? 0);

        if ($userId > 0) {
            // A signed-in shopper's ship-to is always a saved row; guest rows carry user_id = 0.
            $addressId   = (int) $session->get('j2commerce.shipping_address_id', 0);
            $destination = $addressId > 0 ? self::fromArray(self::loadAddress($addressId, $userId)) : null;
        } else {
            $destination = self::fromArray((array) $session->get('j2commerce.guest_shipping', []));
        }

        return $destination ?? $estimate ?? self::fromSession($session);
    }

    /** Null when the address carries neither a country nor a postcode. */
    public static function fromArray(array $address): ?self
    {
        $countryId = (int) ($address['country_id'] ?? 0);
        $zoneId    = (int) ($address['zone_id'] ?? 0);
        $postcode  = self::text($address['zip'] ?? '');

        if ($countryId < 1 && $postcode === '') {
            return null;
        }

        [$countryCode, $zoneCode, $zoneInCountry] = self::codes($countryId, $zoneId);

        return new self(
            $countryId,
            $zoneInCountry ? $zoneId : 0,
            $countryCode,
            $zoneCode,
            $postcode,
            self::text($address['city'] ?? ''),
            self::text($address['address_1'] ?? ''),
            self::text($address['address_2'] ?? ''),
        );
    }

    private static function fromSession(SessionInterface $session): ?self
    {
        return self::fromArray([
            'country_id' => $session->get('j2commerce.shipping_country_id', 0),
            'zone_id'    => $session->get('j2commerce.shipping_zone_id', 0),
            'zip'        => $session->get('j2commerce.shipping_postcode', ''),
            'city'       => $session->get('j2commerce.shipping_city', ''),
        ]);
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? trim((string) $value) : '';
    }

    private static function loadAddress(int $addressId, int $userId): array
    {
        $key = $userId . ':' . $addressId;

        if (isset(self::$addresses[$key])) {
            return self::$addresses[$key];
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName(['address_1', 'address_2', 'city', 'zip', 'country_id', 'zone_id']))
            ->from($db->quoteName('#__j2commerce_addresses'))
            ->where($db->quoteName('j2commerce_address_id') . ' = :addressId')
            ->where($db->quoteName('user_id') . ' = :userId')
            ->bind(':addressId', $addressId, ParameterType::INTEGER)
            ->bind(':userId', $userId, ParameterType::INTEGER);

        return self::$addresses[$key] = $db->setQuery($query, 0, 1)->loadAssoc() ?: [];
    }

    /** @return array{0: string, 1: string, 2: bool} ISO 3166-1 alpha-2 code, zone code, whether the zone belongs to the country. */
    private static function codes(int $countryId, int $zoneId): array
    {
        if ($countryId < 1) {
            return ['', '', false];
        }

        $key = $countryId . ':' . $zoneId;

        if (isset(self::$codes[$key])) {
            return self::$codes[$key];
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select([$db->quoteName('c.country_isocode_2'), $db->quoteName('z.zone_code'), $db->quoteName('z.j2commerce_zone_id')])
            ->from($db->quoteName('#__j2commerce_countries', 'c'))
            ->join(
                'LEFT',
                $db->quoteName('#__j2commerce_zones', 'z'),
                $db->quoteName('z.j2commerce_zone_id') . ' = :zoneId AND ' . $db->quoteName('z.country_id') . ' = ' . $db->quoteName('c.j2commerce_country_id')
            )
            ->where($db->quoteName('c.j2commerce_country_id') . ' = :countryId')
            ->bind(':zoneId', $zoneId, ParameterType::INTEGER)
            ->bind(':countryId', $countryId, ParameterType::INTEGER);

        $row = $db->setQuery($query, 0, 1)->loadAssoc() ?: [];

        return self::$codes[$key] = [
            (string) ($row['country_isocode_2'] ?? ''),
            (string) ($row['zone_code'] ?? ''),
            !empty($row['j2commerce_zone_id']),
        ];
    }
}
