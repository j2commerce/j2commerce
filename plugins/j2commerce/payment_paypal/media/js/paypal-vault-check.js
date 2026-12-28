/**
 * @package     J2Commerce
 * @subpackage  plg_j2commerce_payment_paypal
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */
(() => {
    'use strict';

    const show = (target, text, tone, icon) => {
        const alert = document.createElement('div');
        alert.className = `alert alert-${tone} mb-0`;

        if (icon) {
            const glyph = document.createElement('span');
            glyph.className = `icon-${icon} me-1`;
            glyph.setAttribute('aria-hidden', 'true');
            alert.append(glyph);
        }

        alert.append(text);
        target.replaceChildren(alert);
    };

    document.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-paypal-vault-check] button');

        if (!button) {
            return;
        }

        const panel  = button.closest('[data-paypal-vault-check]');
        const result = panel.querySelector('[data-paypal-vault-result]');
        const body   = new URLSearchParams();

        body.set(panel.dataset.token, '1');
        button.disabled = true;
        show(result, Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_VAULT_CHECK_RUNNING'), 'info', '');

        try {
            const response = await fetch(panel.dataset.url, {
                method: 'POST',
                body,
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const json    = await response.json();
            const payload = Array.isArray(json.data) ? json.data[0] : json.data;

            if (!payload || !payload.message) {
                throw new Error('empty reply');
            }

            show(result, payload.message, payload.enabled ? 'success' : 'warning', payload.enabled ? 'check-circle' : 'warning');
        } catch (error) {
            show(result, Joomla.Text._('PLG_J2COMMERCE_PAYMENT_PAYPAL_VAULT_CHECK_ERROR'), 'danger', 'times-circle');
        } finally {
            button.disabled = false;

            // Disabling the focused button can drop focus to the page.
            if (document.activeElement === document.body) {
                button.focus();
            }
        }
    });
})();
