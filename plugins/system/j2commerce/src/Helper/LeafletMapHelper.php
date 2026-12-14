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

use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Registry\Registry;

class LeafletMapHelper
{
    private const CONFIRMATION_MAP_ID = 'j2c-confirmation-map';

    /** Closest zoom for an approximate match: region matches use REGION_ZOOM, postcode and city matches CITY_ZOOM. */
    private const CITY_ZOOM   = 11;
    private const REGION_ZOOM = 7;

    public static function loadMap(string $address, string $mapId = 'leaflet-map'): bool
    {
        $address = trim($address);

        if ($address === '') {
            return false;
        }

        $params = self::getPluginParams();
        $email  = self::getNominatimEmail($params);
        $coords = GeocodingHelper::geocode($address, $email);

        if ($coords === null) {
            return false;
        }

        return self::registerMapAssets($coords, $address, $mapId, $params);
    }

    public static function loadMapStructured(
        string $street,
        string $city,
        string $state = '',
        string $zip = '',
        string $country = '',
        string $mapId = 'leaflet-map'
    ): bool {
        $params = self::getPluginParams();

        // Checked here, not in the layouts, so template overrides of the confirmation page follow the setting too.
        if ($mapId === self::CONFIRMATION_MAP_ID && !(int) $params->get('leaflet_show_on_order_confirm', 1)) {
            return false;
        }

        $email  = self::getNominatimEmail($params);
        $coords = GeocodingHelper::geocodeDetailed($street, $city, $state, $zip, $country, $email);

        if ($coords === null) {
            return false;
        }

        $area = implode(', ', array_filter([$city, $state, $zip, $country]));

        if ($area === '' || !GeocodingHelper::isApproximate($coords['precision'])) {
            $displayAddress = implode(', ', array_filter([$street, $city, $state, $zip, $country]));

            return self::registerMapAssets($coords, $displayAddress, $mapId, $params);
        }

        $maxZoom = $coords['precision'] === GeocodingHelper::PRECISION_REGION ? self::REGION_ZOOM : self::CITY_ZOOM;

        $params->set('leaflet_map_zoom', min((int) $params->get('leaflet_map_zoom', 15), $maxZoom));

        return self::registerMapAssets(
            $coords,
            $area,
            $mapId,
            $params,
            Text::sprintf('COM_J2COMMERCE_CONFIRMATION_MAP_APPROXIMATE', $area)
        );
    }

    private static function registerMapAssets(
        array $coords,
        string $address,
        string $mapId,
        Registry $params,
        string $note = ''
    ): bool {
        $document = Factory::getApplication()->getDocument();
        $wa       = $document->getWebAssetManager();

        $wa->registerAndUseStyle('com_j2commerce.vendor.leaflet.css', 'media/com_j2commerce/vendor/leaflet/css/leaflet.css');
        $wa->registerAndUseStyle('com_j2commerce.leaflet-custom.css', 'media/com_j2commerce/css/site/leaflet-custom.css');
        $wa->registerAndUseScript('com_j2commerce.vendor.leaflet', 'media/com_j2commerce/vendor/leaflet/js/leaflet.js', [], ['defer' => false]);
        $wa->registerAndUseScript('com_j2commerce.map-init', 'media/com_j2commerce/js/site/map-init.js', [], ['defer' => true]);

        $document->addScriptOptions('com_j2commerce.leafletmap', [
            'maps' => [
                $mapId => [
                    'lat'          => $coords['lat'],
                    'lng'          => $coords['lng'],
                    'zoom'         => (int) $params->get('leaflet_map_zoom', 15),
                    'height'       => (int) $params->get('leaflet_map_height', 250),
                    'address'      => $address,
                    'note'         => $note,
                    'tileProvider' => $params->get('leaflet_tile_provider', 'osm'),
                ],
            ],
        ]);

        return true;
    }

    private static function getPluginParams(): Registry
    {
        $plugin = PluginHelper::getPlugin('system', 'j2commerce');

        return new Registry($plugin->params ?? '{}');
    }

    /** Falls back to J2Commerce admin email if leaflet-specific email is empty. */
    private static function getNominatimEmail(Registry $params): string
    {
        $email = trim((string) $params->get('leaflet_nominatim_email', ''));

        if ($email !== '') {
            return $email;
        }

        try {
            $adminEmail = trim((string) J2CommerceHelper::config()->get('admin_email', ''));
            $firstEmail = trim(explode(',', $adminEmail)[0]);

            return filter_var($firstEmail, FILTER_VALIDATE_EMAIL) ? $firstEmail : '';
        } catch (\Throwable $e) {
            return '';
        }
    }
}
