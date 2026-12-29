/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

(function (window, document) {
    'use strict';

    const DEFAULTS = {
        countryName: 'country_id',
        zoneName: 'zone_id',
        baseUrl: 'index.php?option=com_j2commerce',
        countryId: '',
        zoneId: '',
    };

    function text(key) {
        return window.Joomla && window.Joomla.Text ? window.Joomla.Text._(key) : key;
    }

    /** Server returns <option> markup; J2CommerceDom.parse strips any script before adoption. */
    function adoptOptions(select, html) {
        select.replaceChildren(window.J2CommerceDom.parse(html, { strict: true }));
    }

    function fetchOptions(url) {
        let target;

        try {
            target = new URL(url, document.baseURI);
        } catch {
            return Promise.reject(new Error('Invalid request URL'));
        }

        // The base URL comes from a data attribute, so only this site's own address is requested.
        if (target.origin !== window.location.origin) {
            return Promise.reject(new Error('Cross-origin request refused'));
        }

        return fetch(target.href).then(response => {
            if (!response.ok) {
                throw new Error(`Request failed with status ${response.status}`);
            }

            return response.text();
        });
    }

    /**
     * Wire a country select to a zone select inside `container`.
     *
     * Options are read from the container's data attributes (data-country-name,
     * data-zone-name, data-base-url, data-country-id, data-zone-id) and may be
     * overridden by the `overrides` argument.
     */
    function init(container, overrides) {
        if (!container) {
            return;
        }

        const data = container.dataset;
        const config = Object.assign({}, DEFAULTS, {
            countryName: data.countryName || DEFAULTS.countryName,
            zoneName: data.zoneName || DEFAULTS.zoneName,
            baseUrl: data.baseUrl || DEFAULTS.baseUrl,
            countryId: data.countryId || '',
            zoneId: data.zoneId || '',
        }, overrides || {});

        const countrySelect = container.querySelector(`select[name="${config.countryName}"]`);
        const zoneSelect = container.querySelector(`select[name="${config.zoneName}"]`);

        if (!countrySelect) {
            return;
        }

        const separator = config.baseUrl.includes('?') ? '&' : '?';
        // Fall back to the rendered selection so a failed form submission keeps its values.
        const savedCountryId = config.countryId || countrySelect.value || '';
        const savedZoneId = config.zoneId || (zoneSelect ? zoneSelect.value : '') || '';

        // Kept on the element: a second init() may find the requirement already lifted.
        if (zoneSelect && zoneSelect.dataset.j2cZoneRequired === undefined) {
            zoneSelect.dataset.j2cZoneRequired = zoneSelect.required ? '1' : '0';
        }

        function placeholder(select, key) {
            select.replaceChildren(new Option(text(key), ''));
        }

        /** A country without zones has nothing to choose, so the field is not required for it. */
        function syncZoneRequired(countryHasZones) {
            zoneSelect.required = countryHasZones && zoneSelect.dataset.j2cZoneRequired === '1';
        }

        function loadZones(countryId, selectedZoneId) {
            // Counted on the element, so only the answer for the latest country is used.
            const request = String(Number(zoneSelect.dataset.j2cZoneRequest || 0) + 1);
            zoneSelect.dataset.j2cZoneRequest = request;

            placeholder(zoneSelect, 'COM_J2COMMERCE_LOADING');
            zoneSelect.disabled = true;
            syncZoneRequired(true);

            if (!countryId || countryId === '0') {
                placeholder(zoneSelect, 'COM_J2COMMERCE_SELECT_ZONE');
                zoneSelect.disabled = false;

                return;
            }

            let url = `${config.baseUrl}${separator}task=ajax.getZones&country_id=${encodeURIComponent(countryId)}`;

            if (selectedZoneId && selectedZoneId !== '0') {
                url += `&zone_id=${encodeURIComponent(selectedZoneId)}`;
            }

            fetchOptions(url)
                .then(html => {
                    if (zoneSelect.dataset.j2cZoneRequest !== request) {
                        return;
                    }

                    adoptOptions(zoneSelect, html);
                    syncZoneRequired(zoneSelect.querySelector('option[value]:not([value=""])') !== null);
                    zoneSelect.disabled = false;
                })
                .catch(error => {
                    if (zoneSelect.dataset.j2cZoneRequest !== request) {
                        return;
                    }

                    console.error('Error loading zones:', error);
                    placeholder(zoneSelect, 'COM_J2COMMERCE_SELECT_ZONE');
                    // Nothing to choose from; the server still asks for a zone where one is needed.
                    syncZoneRequired(false);
                    zoneSelect.disabled = false;
                });
        }

        let countryUrl = `${config.baseUrl}${separator}task=ajax.getCountries`;

        if (savedCountryId && savedCountryId !== '0') {
            countryUrl += `&country_id=${encodeURIComponent(savedCountryId)}`;
        }

        fetchOptions(countryUrl)
            .then(html => {
                adoptOptions(countrySelect, html);

                if (countrySelect.value && zoneSelect) {
                    loadZones(countrySelect.value, savedZoneId);
                }
            })
            .catch(error => console.error('Error loading countries:', error));

        if (!zoneSelect) {
            return;
        }

        countrySelect.addEventListener('change', () => loadZones(countrySelect.value, ''));
    }

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('[data-j2c-countryzone]').forEach(container => init(container));
    });

    window.J2CommerceCountryZone = { init };
})(window, document);
