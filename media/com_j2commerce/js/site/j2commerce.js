/**
 * J2Commerce Site JavaScript
 *
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 *
 */

'use strict';

const J2Commerce = {
    baseUrl: '',

    /** Resolve a URL from the page or a response; only same-origin http(s) addresses come back, anything else null. */
    sameOriginUrl(value) {
        if (typeof value !== 'string' || value === '') return null;

        try {
            const url = new URL(value, document.baseURI);

            return url.origin === window.location.origin && /^https?:$/.test(url.protocol) ? url.href : null;
        } catch {
            return null;
        }
    },

    /**
     * Initialize all J2Commerce functionality
     */
    init() {
        this.baseUrl = this.getBaseUrl();
        //this.initImageGallery();
        this.bindEvents();
        this.initColorOptionLabels();
        this.initRadioOptionLabels();
        this.initShippingSameAsBilling();
        // Server-rendered checkbox options need the same binding the swapped-in
        // child containers get, or a listing card's boxes answer to nothing.
        this.initConfigCheckboxes(document);
        this.initConfigurableDefaults();
        this.initVariantDeepLink();
        this.equalizeHeights();
        let _eqTimer;
        window.addEventListener('resize', () => {
            clearTimeout(_eqTimer);
            _eqTimer = setTimeout(() => this.equalizeHeights(), 150);
        });
    },

    /**
     * Get base URL for AJAX requests
     * @returns {string}
     */
    getBaseUrl() {
        if (window.j2commerceURL) return window.j2commerceURL;
        if (typeof Joomla !== 'undefined' && Joomla.getOptions) {
            const paths = Joomla.getOptions('system.paths');
            if (paths?.rootFull) return paths.rootFull.replace(/\/?$/, '/');
            if (paths?.root !== undefined) return window.location.origin + paths.root + '/';
        }
        const base = document.querySelector('base[href]');
        if (base) return base.href.replace(/\/?$/, '/');
        return '';
    },

    /**
     * Query string part naming the page's language, so an AJAX response (its text and its links)
     * comes back in it. Empty on single-language sites.
     * @returns {string}
     */
    getLanguageParam() {
        const lang = typeof Joomla !== 'undefined' && Joomla.getOptions
            ? Joomla.getOptions('com_j2commerce.language')
            : null;
        return lang ? `&lang=${encodeURIComponent(lang)}` : '';
    },

    /**
     * Whether this script resolves the selected variant for a product type. The list comes from
     * ProductTypeHelper (capability client_variant) so plugin-added types are included.
     * @param {string} productType
     * @returns {boolean}
     */
    resolvesVariant(productType) {
        const types = typeof Joomla !== 'undefined' && Joomla.getOptions
            ? Joomla.getOptions('com_j2commerce.productTypes')?.clientVariant
            : null;
        return (Array.isArray(types) ? types : ['variable']).includes(productType);
    },

    /**
     * Get CSRF token from Joomla
     * @returns {string}
     */
    getCsrfToken() {
        const tokenInput = Array.from(document.querySelectorAll('input[type="hidden"][value="1"]'))
            .find((el) => /^[0-9a-f]{32}$/.test(el.name));
        if (tokenInput) return tokenInput.name;
        if (typeof Joomla !== 'undefined' && Joomla.getOptions) {
            const token = Joomla.getOptions('csrf.token');
            if (token) return token;
        }
        return '';
    },

    // =========================================================================
    // CART FUNCTIONALITY
    // =========================================================================

    // Messages a plugin queued during the add (json.messages = { type: [text] }) plus any extra ones,
    // rendered in ONE call: Joomla.renderMessages clears earlier alerts, so a second call would drop them.
    showQueuedMessages(json, extra = {}) {
        const messages = { ...(json?.messages && typeof json.messages === 'object' ? json.messages : {}) };

        Object.entries(extra).forEach(([type, list]) => {
            messages[type] = [...(messages[type] || []), ...list];
        });

        if (!Object.keys(messages).length || typeof J2CommerceDom === 'undefined') {
            return false;
        }

        J2CommerceDom.showMessages(messages);
        document.getElementById('system-message-container')?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });

        return true;
    },

    /**
     * Add item to cart via button click (simple products)
     * @param {HTMLElement} button - The add to cart button
     */
    async addToCartButton(button) {
        const productId = button.dataset.product_id || button.dataset.productId;
        if (!productId) return true;

        button.classList.remove('added');
        button.classList.add('loading');

        const data = new FormData();
        data.append('option', 'com_j2commerce');
        data.append('view', 'carts');
        data.append('task', 'addItem');
        data.append('ajax', '1');
        data.append('return_messages', '1');

        // Copy all data attributes to form data
        Object.entries(button.dataset).forEach(([key, value]) => {
            data.append(key, value);
        });

        this.dispatchEvent('addingToCart', { button, data });

        const href = this.sameOriginUrl(button.getAttribute('href')) || 'index.php';

        try {
            const response = await fetch(href, {
                method: 'POST',
                body: data,
                headers: { 'Cache-Control': 'no-cache' }
            });
            const json = await response.json();

            if (!json) {
                button.classList.remove('loading');
                return;
            }

            if (json.error) {
                const errorMsg = json.error.stock || json.error.general || json.error.product
                    || (typeof json.error === 'string' ? json.error : '');
                if (this.showQueuedMessages(json, errorMsg ? { error: [errorMsg] } : {}) && errorMsg) {
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                }
                button.classList.remove('loading');
                return;
            }

            this.showQueuedMessages(json);

            if (json.success) {
                button.classList.remove('loading');
                button.classList.add('added');
                const complete = button.parentElement?.querySelector('.cart-action-complete');
                if (complete) complete.style.display = 'block';
                this.dispatchEvent('afterAddingToCart', { button, response: json, type: 'link' });
                this.dispatchEvent('cart:updated', { type: 'add' });
            }

            const redirect = this.sameOriginUrl(json.redirect);

            if (json.redirect && !redirect) console.warn('J2Commerce: cross-origin redirect ignored');

            if (redirect) {
                window.location.href = redirect;
                return;
            }

            // Same unrecognised failure shape as addToCartForm() — without this the
            // spinner keeps running on a button the shopper can still click.
            if (!json.success) {
                button.classList.remove('loading');
            }
        } catch (error) {
            console.error('Cart error:', error);
            button.classList.remove('loading');
        }
    },

    /**
     * Add item to cart via form submission
     * @param {HTMLFormElement} form - The add to cart form
     * @param {Event} e - The submit event
     */
    async addToCartForm(form, e) {
        e.preventDefault();

        // Re-entry guard instead of disabling the button: a disabled button drops keyboard focus to <body>.
        if (form.dataset.j2cAdding === '1') return;
        form.dataset.j2cAdding = '1';

        const submitBtn = form.querySelector('button[type="submit"], input[type="submit"]');
        const actionAlways = submitBtn?.dataset.cartActionAlways;
        const actionDone = submitBtn?.dataset.cartActionDone;
        const actionTimeout = parseInt(submitBtn?.dataset.cartActionTimeout || '0', 10);

        if (submitBtn) {
            if (submitBtn.tagName === 'BUTTON') submitBtn.textContent = actionAlways;
            else submitBtn.value = actionAlways;
            submitBtn.setAttribute('aria-disabled', 'true');
        }

        const formData = new FormData(form);
        formData.set('ajax', '1');
        formData.set('return_messages', '1');
        const href = this.sameOriginUrl(form.getAttribute('action')) || 'index.php';

        this.dispatchEvent('addingToCart', { form, data: formData });

        try {
            const response = await fetch(href, {
                method: 'POST',
                body: formData,
                headers: { 'Cache-Control': 'no-cache' }
            });
            const json = await response.json();

            if (submitBtn) submitBtn.removeAttribute('aria-disabled');

            this.showQueuedMessages(json);

            // Remove previous notifications
            form.querySelectorAll('.j2success, .j2warning, .j2attention, .j2information, .j2error').forEach(el => el.remove());
            document.querySelectorAll('.j2commerce-notification').forEach(el => el.style.display = 'none');

            if (json.error) {
                if (submitBtn) { if (submitBtn.tagName === 'BUTTON') submitBtn.textContent = actionDone; else submitBtn.value = actionDone; }

                if (json.error.option) {
                    let firstErrEl = null;
                    Object.entries(json.error.option).forEach(([key, msg]) => {
                        const optEl = this.findById(form, `option-${key}`) || this.findById(form, `child-option-${key}`);
                        if (optEl) {
                            const span = document.createElement('span');
                            span.className = 'j2error';
                            // Injected after the response, so it needs a role to be announced.
                            span.setAttribute('role', 'alert');
                            span.textContent = msg;
                            optEl.insertAdjacentElement('afterend', span);
                            // Keep the earliest option in page order, not response order.
                            if (!firstErrEl || (firstErrEl.compareDocumentPosition(optEl) & Node.DOCUMENT_POSITION_PRECEDING)) {
                                firstErrEl = optEl;
                            }
                        }
                    });

                    if (firstErrEl) {
                        const target = firstErrEl.matches('input, select, textarea, button')
                            ? firstErrEl
                            : firstErrEl.querySelector('input:not([type="hidden"]), select, textarea, button');
                        const reduce = this.prefersReducedMotion();
                        firstErrEl.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'center' });
                        if (target) target.focus({ preventScroll: true });
                    }
                }

                const notifications = form.querySelector('.j2commerce-notifications');
                if (json.error.stock && notifications) {
                    notifications.textContent = '';
                    const stockErr = document.createElement('span');
                    stockErr.className = 'j2error';
                    stockErr.textContent = json.error.stock;
                    notifications.appendChild(stockErr);
                }
                if (json.error.general && notifications) {
                    notifications.textContent = '';
                    const generalErr = document.createElement('span');
                    generalErr.className = 'j2error';
                    generalErr.textContent = json.error.general;
                    notifications.appendChild(generalErr);
                }
                if (json.error.product && notifications) {
                    const span = document.createElement('span');
                    span.className = 'j2error';
                    span.textContent = json.error.product;
                    notifications.insertAdjacentElement('afterend', span);
                }

                // Mirrors the success branch's afterAddingToCart so a product-type plugin can
                // render its own detail on a rejected add. Without it the failure path is
                // silent to plugins and only the generic notification span is written.
                this.dispatchEvent('addToCartFailed', { form, response: json });

                return;
            }

            if (json.success) {
                setTimeout(() => {
                    if (submitBtn) { if (submitBtn.tagName === 'BUTTON') submitBtn.textContent = actionDone; else submitBtn.value = actionDone; }
                    const complete = form.querySelector('.cart-action-complete');
                    if (complete) {
                        complete.style.opacity = '0';
                        complete.style.display = 'block';
                        complete.style.transition = 'opacity 0.5s';
                        requestAnimationFrame(() => complete.style.opacity = '1');
                    }
                }, actionTimeout);

                this.dispatchEvent('afterAddingToCart', { form, response: json, type: 'normal' });
                this.dispatchEvent('cart:updated', { type: 'add' });
            }

            const redirect = this.sameOriginUrl(json.redirect);

            if (json.redirect && !redirect) console.warn('J2Commerce: cross-origin redirect ignored');

            if (redirect) {
                window.location.href = redirect;
                return;
            }

            // A failure that carries neither `error` nor `success` (a token mismatch, a
            // missing cart, an unhandled product type) would otherwise leave the button
            // stuck on its "adding" label with nothing on screen to explain why.
            if (!json.success) {
                if (submitBtn) {
                    if (submitBtn.tagName === 'BUTTON') submitBtn.textContent = actionDone;
                    else submitBtn.value = actionDone;
                }

                const notifications = form.querySelector('.j2commerce-notifications');
                if (notifications && typeof json.message === 'string' && json.message) {
                    const failure = document.createElement('span');
                    failure.className = 'j2error';
                    failure.textContent = json.message;
                    notifications.replaceChildren(failure);
                }
            }
        } catch (error) {
            console.error('Cart form error:', error);
            if (submitBtn) {
                submitBtn.removeAttribute('aria-disabled');
                if (submitBtn.tagName === 'BUTTON') submitBtn.textContent = actionDone;
                else submitBtn.value = actionDone;
            }
        } finally {
            delete form.dataset.j2cAdding;
        }
    },

    // =========================================================================
    // AJAX TASK EXECUTION
    // =========================================================================

    /**
     * Execute a generic AJAX task
     * @param {string} url - The URL to call
     * @param {string} containerId - Container element ID for response
     * @param {HTMLFormElement|null} form - Optional form element
     * @param {string} msg - Message to display
     * @param {Object} formdata - Additional form data
     */
    async doTask(url, containerId, form, msg, formdata) {
        const container = document.getElementById(containerId);
        if (!url) return;

        const loaderHtml = `<span class="wait"><img src="${this.baseUrl}media/com_j2commerce/images/loader.gif" alt="" /></span>`;

        if (container) {
            container.before(this.parseHtmlFragment(loaderHtml));
        }

        const params = new URLSearchParams(formdata || {});

        try {
            const response = await fetch(`${url}&${params.toString()}`, {
                method: 'GET',
                headers: { 'Cache-Control': 'no-cache' }
            });
            const json = await response.json();

            document.querySelectorAll('.wait').forEach(el => el.remove());

            if (container && json.msg) {
                container.textContent = json.msg;
            }
        } catch (error) {
            console.error('Task error:', error);
            document.querySelectorAll('.wait').forEach(el => el.remove());
        }
    },

    // =========================================================================
    // SHIPPING FUNCTIONALITY
    // =========================================================================

    /**
     * Set shipping rate values in hidden form fields
     * @param {string} name - Shipping method name
     * @param {number} price - Shipping price
     * @param {number} tax - Shipping tax
     * @param {string} extra - Extra shipping data
     * @param {string} code - Shipping code
     * @param {string} combined - Combined value
     * @param {string} shipElement - Shipping element
     * @param {string} cssId - CSS class ID for display
     */
    setShippingRate(name, price, tax, extra, code, combined, shipElement, cssId) {
        const fields = {
            'shipping_name': name,
            'shipping_code': code,
            'shipping_price': price,
            'shipping_tax': tax,
            'shipping_extra': extra
        };

        Object.entries(fields).forEach(([fieldName, value]) => {
            const input = document.querySelector(`input[type="hidden"][name="${fieldName}"]`);
            if (input) input.value = value;
        });

        // Hide all shipping elements and show selected one
        const wrapper = document.getElementById('onCheckoutShipping_wrapper');
        if (wrapper) {
            wrapper.querySelectorAll('.shipping_element').forEach(el => el.style.display = 'none');
            const selected = wrapper.querySelector(`.${cssId}_select_text`);
            if (selected) selected.style.display = 'block';
        }
    },

    /**
     * Initialize shipping same as billing checkbox
     */
    initShippingSameAsBilling() {
        const checkbox = document.getElementById('j2commerce_shipping_make_same');
        if (!checkbox) return;

        const section = document.getElementById('j2commerce_shipping_section');
        if (!section) return;

        const toggleSection = () => {
            if (checkbox.checked) {
                section.style.display = 'none';
                section.querySelectorAll('.input-label, .input-text').forEach(el => {
                    el.classList.remove('required');
                });
            } else {
                section.style.display = 'block';
            }
        };

        checkbox.addEventListener('change', toggleSection);
        toggleSection();
    },

    // =========================================================================
    // PRODUCT FILTER/VARIANT FUNCTIONALITY
    // =========================================================================

    /**
     * Get matching variant ID from selected options
     * @param {Object} variants - Map of variant combinations to IDs
     * @param {string} selected - Comma-separated selected option values
     * @returns {string|undefined}
     */
    getMatchingVariant(variants, selected) {
        for (const [id, combination] of Object.entries(variants)) {
            if (combination === selected) return id;
        }
        return undefined;
    },

    // A checkbox option that takes part in a variant combination is single-choice:
    // ProductHelper::getCombinations() puts exactly one member per option in a stored key, so a
    // second checked box can never resolve. Clear the siblings before the key is read.
    enforceSingleVariantSelection(element) {
        if (!(element instanceof HTMLInputElement) || element.type !== 'checkbox') return;
        if (element.dataset.isVariant !== '1' || !element.checked) return;

        const scope = element.form || element.closest('.option');
        if (!scope) return;

        scope.querySelectorAll(`input[type="checkbox"][name="${CSS.escape(element.name)}"]:checked`)
            .forEach((sibling) => {
                if (sibling !== element) sibling.checked = false;
            });
    },

    /**
     * Build the variant lookup key for a product form.
     *
     * Scoped to controls named product_option[...] so third-party selects and
     * radios placed inside the same form are never swept into the key. The
     * data-is-variant filter is applied only when the markup actually supplies
     * the attribute, so layouts that predate it keep working.
     *
     * @param {HTMLFormElement} form
     * @returns {string} Comma-separated option values, numerically sorted
     */
    collectVariantCsv(form) {
        const controls = Array.from(form.querySelectorAll(
            'select[name^="product_option["],'
            + ' input[type="radio"][name^="product_option["]:checked,'
            + ' input[type="checkbox"][name^="product_option["]:checked'
        ));
        const marked = controls.filter(el => el.dataset.isVariant !== undefined);
        const source = marked.length ? marked : controls;

        return source
            .filter(el => el.value && el.dataset.isVariant !== '0')
            .map(el => el.value)
            .sort((a, b) => a - b)
            .join(',');
    },

    // Resolve the element that triggered an inline onchange/onclick handler.
    // Prefer the live event target so duplicate IDs — which occur when the same
    // product is rendered twice on a page (detail/list view + a products module)
    // — resolve to the instance the user actually interacted with, not the first
    // match in the document. Falls back to ID lookup for programmatic callers.
    resolveTriggerElement(elementId) {
        if (elementId instanceof Element) return elementId;

        const evt = window.event;
        if (evt && evt.target instanceof Element) return evt.target;

        const cleanId = String(elementId).replace(/^#/, '');
        return document.getElementById(cleanId) || document.querySelector(`[id="${cleanId}"]`);
    },

    // A repeated {j2commerce} shortcode renames its colliding ids with a '-scN' suffix
    // (plg_content_j2commerce), so an exact id lookup would miss the second instance.
    findById(scope, id) {
        if (!scope) return null;
        const esc = String(id).replace(/(["\\])/g, '\\$1');
        return scope.querySelector(`[id="${esc}"], [id^="${esc}-sc"]`);
    },

    /**
     * Handle AJAX filter for product options
     * @param {string} povId - Product option value ID
     * @param {number} productId - Product ID
     * @param {string} poId - Product option ID
     * @param {string} elementId - Triggering element ID
     */
    async doAjaxFilter(povId, productId, poId, elementId) {
        const element = this.resolveTriggerElement(elementId);
        if (!element) return;

        const form = element.closest('form');
        if (!form || (form.dataset.product_id ?? form.dataset.productId) != productId) return;

        // Resolve the child-options container. Keep the current set visible (dimmed,
        // height reserved) while the new set loads — no eager wipe, so no layout collapse.
        // Scope to the triggering form first so the correct instance is updated when
        // the same product is rendered twice on a page (duplicate IDs).
        const childContainer = this.findById(form, `ChildOptions${poId}`)
            || this.findById(form, `child-ChildOptions${poId}`)
            || this.findById(document, `ChildOptions${poId}`)
            || this.findById(document, `child-ChildOptions${poId}`);
        if (childContainer) {
            this.setChildLoading(childContainer, true);
        }
        const optionsContainer = form?.querySelector('[id^="configurable-options-"]')
            || element.closest('.options') || element.closest('.j2commerce-product-options');
        if (optionsContainer) {
            optionsContainer.querySelectorAll(`[data-hidden-by-parent="${poId}"]`).forEach(el => {
                el.classList.remove('d-none');
                el.classList.remove('uk-hidden');
                el.removeAttribute('data-hidden-by-parent');
            });
        }

        const formData = new FormData(form);
        const values = {};

        // Convert FormData to object, excluding task and view
        for (const [key, value] of formData.entries()) {
            if (key !== 'task' && key !== 'view') {
                this.collectValue(values, key, value);
            }
        }
        values.product_id = productId;

        this.dispatchEvent('beforeAjaxFilter', { form, values });

        if (!this.baseUrl) this.baseUrl = this.getBaseUrl();

        // Element-level spinner only when there is no child container to show the
        // in-place overlay (e.g. variable-product price/image refresh).
        if (element && !childContainer) {
            const wait = document.createElement('span');
            wait.className = 'wait';
            const waitImg = document.createElement('img');
            waitImg.src = `${this.baseUrl}media/com_j2commerce/images/loader.gif`;
            waitImg.alt = '';
            wait.append(' ', waitImg);
            element.appendChild(wait);
        }

        const params = this.buildParams(values);
        const url = `${this.baseUrl}index.php?option=com_j2commerce&view=product&task=product.update&po_id=${poId}&pov_id=${povId}&product_id=${productId}${this.getLanguageParam()}`;

        try {
            const response = await fetch(`${url}&${params.toString()}`, {
                method: 'GET',
                headers: { 'Cache-Control': 'no-cache' }
            });
            const json = await response.json();

            document.querySelectorAll('.wait').forEach(el => el.remove());

            this.updateProductDisplay(productId, json, form);

            // Swap the child options in place with a crossfade (no collapse, gap, or
            // spinner-in-empty-space, and no surrounding layout shift).
            if (childContainer) {
                if (json.optionhtml) {
                    this.swapChildContent(childContainer, this.parseHtmlFragment(json.optionhtml));
                    this.initConfigCheckboxes(childContainer);
                    this.initColorOptionLabels();
                    this.initInjectedFields(childContainer);
                    this.triggerChildDefaults(childContainer, productId);
                } else {
                    this.collapseChild(childContainer);
                }
            }

            // Hide standalone options that are now shown as injected children
            const container = form?.querySelector('[id^="configurable-options-"]')
                || element.closest('.options') || element.closest('.j2commerce-product-options');
            if (container && json.child_option_ids?.length) {
                for (const childPoId of json.child_option_ids) {
                    const standalone = this.findById(container, `option-${childPoId}`);
                    if (standalone && !standalone.closest('[id^="ChildOptions"]')) {
                        standalone.classList.add('d-none');
                        standalone.setAttribute('data-hidden-by-parent', poId);
                    }
                    const childPlaceholder = this.findById(container, `ChildOptions${childPoId}`);
                    if (childPlaceholder && !childPlaceholder.closest('[id^="ChildOptions"]')) {
                        childPlaceholder.classList.add('d-none');
                        childPlaceholder.setAttribute('data-hidden-by-parent', poId);
                    }
                }
            }

            this.dispatchEvent('afterAjaxFilterResponse', { productId, response: json });
        } catch (error) {
            console.error('AJAX filter error:', error);
            document.querySelectorAll('.wait').forEach(el => el.remove());
            if (childContainer) this.setChildLoading(childContainer, false);
        }
    },

    // True when the visitor has asked the OS/browser to minimise motion.
    prefersReducedMotion() {
        return typeof matchMedia === 'function'
            && matchMedia('(prefers-reduced-motion: reduce)').matches;
    },

    // Parse server-rendered option HTML into an inert fragment. Scripts are dropped and
    // inline onchange attributes preserved, which is what the child layout expects.
    parseHtmlFragment(html) {
        return J2CommerceDom.parse(html);
    },

    // Mark a child-options container as loading without shifting layout: hold its current
    // height, dim it, and show a centred overlay spinner over the still-visible old set.
    // No-op for an empty container (e.g. a grandchild placeholder) so it never flashes
    // phantom height — grandchildren, if any, grow in from 0.
    setChildLoading(container, loading) {
        if (!container) return;
        if (loading) {
            if (container.childElementCount === 0) return;
            if (getComputedStyle(container).position === 'static') {
                container.style.position = 'relative';
            }
            container.style.minHeight = `${Math.max(container.offsetHeight, 24)}px`;
            container.style.transition = 'opacity .2s ease';
            container.style.opacity = '0.45';
            container.style.pointerEvents = 'none';
            if (!container.querySelector(':scope > .j2commerce-options-spinner')) {
                const spinner = document.createElement('span');
                spinner.className = 'j2commerce-options-spinner';
                spinner.style.cssText = 'position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);z-index:2;';
                const spinnerImg = document.createElement('img');
                spinnerImg.src = `${this.baseUrl}media/com_j2commerce/images/loader.gif`;
                spinnerImg.alt = '';
                spinner.appendChild(spinnerImg);
                container.appendChild(spinner);
            }
        } else {
            container.querySelectorAll(':scope > .j2commerce-options-spinner').forEach(s => s.remove());
            container.style.opacity = '';
            container.style.pointerEvents = '';
            container.style.minHeight = '';
        }
    },

    // Replace a container's children with new nodes via a pure opacity crossfade.
    // No height/overflow manipulation: the new set takes its natural height immediately,
    // so equal-size option sets (the common case) produce ZERO layout shift, and a
    // genuinely different-size set resizes once cleanly instead of animating a push.
    swapChildContent(container, fragment) {
        container.replaceChildren(fragment);
        container.style.minHeight = '';
        container.style.pointerEvents = '';

        if (this.prefersReducedMotion()) {
            container.style.opacity = '';
            return;
        }

        container.style.transition = 'opacity .2s ease';
        container.style.opacity = '0.4';
        container.getBoundingClientRect();
        container.style.opacity = '1';

        const cleanup = () => {
            container.style.opacity = '';
            container.style.transition = '';
            container.removeEventListener('transitionend', cleanup);
        };
        container.addEventListener('transitionend', cleanup);
        setTimeout(cleanup, 240);
    },

    // Empty a child-options container (parent deselected / no children) with a short fade.
    collapseChild(container) {
        if (container.childElementCount === 0 || this.prefersReducedMotion()) {
            container.replaceChildren();
            this.setChildLoading(container, false);
            return;
        }

        container.style.transition = 'opacity .15s ease';
        container.style.opacity = '0';

        const done = () => {
            container.replaceChildren();
            container.style.opacity = '';
            container.style.transition = '';
            container.style.minHeight = '';
            container.style.pointerEvents = '';
            container.removeEventListener('transitionend', done);
        };
        container.addEventListener('transitionend', done);
        setTimeout(done, 180);
    },

    // Attach change listeners to configurable checkbox options injected via innerHTML
    // Widgets injected after page load: their own bootstrap ran at DOMContentLoaded and will
    // never see these nodes. The upload fields expose a scoped init; core's calendar binds on
    // joomla:updated, which is the event it documents for exactly this case.
    initInjectedFields(container) {
        if (window.J2CommerceOptionUpload) {
            window.J2CommerceOptionUpload.init(container);
        }

        // Dispatched ON the container, as core's own subform does: _initCalendars() reads
        // event.target, so this scopes the re-init to the injected nodes.
        if (container.querySelector('.field-calendar')) {
            container.dispatchEvent(new CustomEvent('joomla:updated', { bubbles: true, cancelable: true }));
        }
    },

    initConfigCheckboxes(container) {
        container.querySelectorAll('[data-config-checkbox="1"]').forEach(div => {
            const productId = div.dataset.productId;
            const poId = div.dataset.poId;
            div.querySelectorAll('input[type="checkbox"]').forEach(cb => {
                cb.addEventListener('change', () => {
                    const checked = div.querySelector('input[type="checkbox"]:checked');
                    this.doAjaxFilter(checked ? checked.value : '', productId, poId, '#' + div.id);
                });
            });
        });
    },

    // Auto-fire doAjaxFilter for any pre-selected defaults inside a child options container
    triggerChildDefaults(container, productId) {
        container.querySelectorAll('.option').forEach(optDiv => {
            const poId = optDiv.id?.replace(/^(child-)?option-/, '');
            if (!poId) return;

            const select = optDiv.querySelector('select');
            if (select?.value) {
                this.doAjaxFilter(select.value, productId, poId, '#' + optDiv.id);
                return;
            }

            const radio = optDiv.querySelector('input[type="radio"]:checked');
            if (radio?.value) {
                this.doAjaxFilter(radio.value, productId, poId, '#' + optDiv.id);
            }
        });
    },

    // On page load, fire doAjaxFilter for configurable parent options with a pre-selected default
    initConfigurableDefaults() {
        document.querySelectorAll('[id^="configurable-options-"]').forEach(container => {
            const productId = container.id.replace('configurable-options-', '');

            container.querySelectorAll('.option').forEach(optDiv => {
                const poId = optDiv.id?.replace(/^(child-)?option-/, '');
                if (!poId) return;

                const select = optDiv.querySelector('select');
                if (select?.value) {
                    this.doAjaxFilter(select.value, productId, poId, '#' + optDiv.id);
                    return;
                }

                const radio = optDiv.querySelector('input[type="radio"]:checked');
                if (radio?.value) {
                    this.doAjaxFilter(radio.value, productId, poId, '#' + optDiv.id);
                }
            });
        });
    },

    // On page load, honour a ?variant_id=N deep link on the product detail page
    // by pre-selecting the options that make up that variant. When the param is
    // absent or does not belong to the product, the server-rendered default
    // selection is left untouched.
    initVariantDeepLink() {
        const requestedVariant = new URLSearchParams(window.location.search).get('variant_id');
        if (!requestedVariant || !/^\d+$/.test(requestedVariant)) return;

        document.querySelectorAll('form[data-product_variants]').forEach(form => {
            let variants;
            try {
                variants = JSON.parse(form.dataset.product_variants || '{}');
            } catch (e) {
                return;
            }

            // The variant map is keyed by variant id; the value is the
            // comma-separated option-value combination for that variant.
            const combination = variants[requestedVariant];
            if (combination === undefined) return;

            const productId = form.dataset.product_id ?? form.dataset.productId;
            const povIds = String(combination).split(',').filter(Boolean);

            povIds.forEach(pov => {
                const choice = this.findById(form, 'option-value-' + pov);
                if (choice && (choice.type === 'radio' || choice.type === 'checkbox')) {
                    choice.checked = true;
                    return;
                }

                const select = Array.from(form.querySelectorAll('select'))
                    .find(s => s.querySelector('option[value="' + CSS.escape(pov) + '"]'));
                if (select) select.value = pov;
            });

            const variantInput = form.querySelector('input[name="variant_id"]');
            if (variantInput) variantInput.value = requestedVariant;

            // Re-sync price, SKU, image and stock for the deep-linked variant via
            // the existing update path (recomputes the variant from the inputs).
            const firstOption = form.querySelector('[id^="option-"]');
            if (firstOption && productId) {
                this.doAjaxPrice(productId, firstOption.id);
            }

            this.initRadioOptionLabels();
            this.initColorOptionLabels();
        });
    },

    // Update a list/module card's product links (image + title) with the
    // selected variant id. No-op on the product detail page, which has no
    // .j2commerce-product-item wrapper. A falsy variantId strips the param so
    // the link falls back to the default variant.
    syncCardVariantLinks(form, variantId) {
        const card = form.closest('.j2commerce-product-item');
        if (!card) return;

        const anchors = card.querySelectorAll(
            '.j2commerce-product-image a[href], .j2commerce-product-title a[href]'
        );

        anchors.forEach(a => {
            const href = a.getAttribute('href');
            if (!href || href.startsWith('javascript:') || href.startsWith('#')) return;
            a.setAttribute('href', this.setQueryParam(href, 'variant_id', variantId || null));
        });
    },

    // Set (value truthy) or remove (value falsy) a query-string parameter on a
    // URL, preserving the path, other params and any hash fragment.
    setQueryParam(url, key, value) {
        const hashIndex = url.indexOf('#');
        const hash = hashIndex >= 0 ? url.slice(hashIndex) : '';
        const path = hashIndex >= 0 ? url.slice(0, hashIndex) : url;
        const qIndex = path.indexOf('?');
        const base = qIndex >= 0 ? path.slice(0, qIndex) : path;
        const params = new URLSearchParams(qIndex >= 0 ? path.slice(qIndex + 1) : '');

        if (value) {
            params.set(key, value);
        } else {
            params.delete(key);
        }

        const query = params.toString();
        return base + (query ? '?' + query : '') + hash;
    },

    // Record one form entry. A multi-select control (a checkbox option) submits
    // the same name once per selected value, so the repeats are kept as a list
    // rather than each one displacing the one before it.
    collectValue(values, key, value) {
        if (!(key in values)) {
            values[key] = value;
            return;
        }

        values[key] = Array.isArray(values[key]) ? [...values[key], value] : [values[key], value];
    },

    // Turn the collected form entries into a query string, emitting one pair per
    // value so a list arrives at the server as the list it was. The session token
    // is a form field rather than a parameter of this request, so it is left out
    // the same way task and view are.
    buildParams(values) {
        const params = new URLSearchParams();

        Object.entries(values).forEach(([key, value]) => {
            if (this.isSessionToken(key)) {
                return;
            }

            if (Array.isArray(value)) {
                value.forEach(entry => params.append(key, entry));
            } else {
                params.append(key, value);
            }
        });

        return params;
    },

    // Joomla names the session token field after the token itself, so it is the
    // 32-character hexadecimal name carrying a value of 1.
    isSessionToken(key) {
        return /^[0-9a-f]{32}$/.test(key);
    },

    /**
     * Handle AJAX price update
     * @param {number} productId - Product ID
     * @param {string} elementId - Triggering element ID
     */
    async doAjaxPrice(productId, elementId) {
        const element = this.resolveTriggerElement(elementId);
        if (!element) return;

        const form = element.closest('form');
        if (!form || (form.dataset.product_id ?? form.dataset.productId) != productId) return;

        // Before the form is read, not after — the posted values and the variant key are both
        // derived from it below.
        this.enforceSingleVariantSelection(element);

        const submitBtn = form.querySelector('button[type="submit"], input[type="submit"]');
        if (submitBtn) submitBtn.disabled = true;

        const formData = new FormData(form);
        const values = {};

        for (const [key, value] of formData.entries()) {
            if (key !== 'task' && key !== 'view') {
                this.collectValue(values, key, value);
            }
        }
        values.product_id = productId;

        // Handle variable product types
        const productType = form.dataset.product_type;
        if (this.resolvesVariant(productType)) {
            const selectedVariant = this.collectVariantCsv(form);
            const variants = form.dataset.product_variants ? JSON.parse(form.dataset.product_variants) : {};
            const variantId = this.getMatchingVariant(variants, selectedVariant);

            const variantInput = form.querySelector('input[name="variant_id"]');
            if (variantInput) variantInput.value = variantId || '';
            values.variant_id = variantId;

            // On list/module cards, keep the product links in sync with the
            // selected variant so clicking the image or title opens the detail
            // page with that variant pre-selected (consumed by initVariantDeepLink).
            this.syncCardVariantLinks(form, variantId);
        }

        this.dispatchEvent('beforeAjaxPrice', { form, values });

        // Clear previous errors
        const notifications = document.querySelector('.j2commerce-notifications .j2error');
        if (notifications) notifications.replaceChildren();

        const params = this.buildParams(values);
        if (!this.baseUrl) this.baseUrl = this.getBaseUrl();
        const url = `${this.baseUrl}index.php?option=com_j2commerce&view=product&task=product.update${this.getLanguageParam()}`;

        try {
            const response = await fetch(`${url}&${params.toString()}`, {
                method: 'GET',
                headers: { 'Cache-Control': 'no-cache' }
            });
            const json = await response.json();

            if (submitBtn) submitBtn.disabled = false;

            this.updateProductDisplay(productId, json, form);

            this.dispatchEvent('afterAjaxFilter', { productId, response: json });
            this.dispatchEvent('afterAjaxPrice', { productId, response: json });
        } catch (error) {
            console.error('AJAX price error:', error);
            if (submitBtn) submitBtn.disabled = false;
        }
    },

    /**
     * Update product display with AJAX response data
     * @param {number} productId - Product ID
     * @param {Object} response - AJAX response data
     * @param {HTMLFormElement} form - The product form
     */
    /**
     * Sets every add-to-cart button in a product container to the selected variant's stock
     * state. Shared by every variant switcher so no product type keeps its own copy.
     */
    setCartButtonAvailability(container, available, statusText = '') {
        if (!container) return;

        container.querySelectorAll('.j2commerce-cart-button').forEach((button) => {
            const label = button.querySelector('.j2commerce-cart-button-label') || button;
            const text = available ? button.dataset.cartActionDone : button.dataset.outOfStockLabel;

            button.disabled = !available;
            button.classList.toggle('j2commerce-out-of-stock', !available);

            if (text) {
                label.textContent = text;
            }
        });

        // Anything mirroring the button (a sticky add-to-cart bar, say) re-reads it from here.
        container.dispatchEvent(new CustomEvent('j2commerce:variantChanged', { bubbles: true, detail: { available } }));

        // An empty status still clears the previous variant's announcement.
        if (statusText || document.getElementById('j2commerce-live-status')) {
            this.announce(statusText);
        }
    },

    /** Speaks a short status through one shared polite live region (WCAG 4.1.3). */
    announce(message) {
        let region = document.getElementById('j2commerce-live-status');

        if (!region) {
            region = document.createElement('div');
            region.id = 'j2commerce-live-status';
            region.setAttribute('role', 'status');
            region.style.cssText = 'position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0';
            document.body.appendChild(region);
        }

        window.clearTimeout(this._announceTimer);
        region.textContent = '';
        this._announceTimer = window.setTimeout(() => { region.textContent = message; }, 50);
    },

    updateProductDisplay(productId, response, form) {
        // Resolve the container from the triggering form first so the correct
        // instance updates when the same product appears twice on a page (e.g.
        // detail/list view + a products module). Fall back to the global lookup
        // for callers with no form context.
        const product = (form && (form.closest(`.j2commerce-product-${productId}`) || form.closest(`.product-${productId}`)))
            || document.querySelector(`.j2commerce-product-${productId}`)
            || document.querySelector(`.product-${productId}`);
        if (!product || response.error) return;

        // SKU — detail uses .sku, list uses .sku-value
        if (response.sku) {
            const sku = product.querySelector('.sku-value') || product.querySelector('.sku');
            if (sku) sku.textContent = response.sku;
        }

        // UPC — detail uses .upc, list uses .upc-value (parity with SKU)
        if (typeof response.upc !== 'undefined') {
            const upc = product.querySelector('.upc-value') || product.querySelector('.upc');
            if (upc) upc.textContent = response.upc;
        }

        // Pricing — handle both standard (.base-price/.sale-price) and flexiprice (.j2commerce-flexiprice) layouts
        if (response.pricing?.price) {
            const basePrice = product.querySelector('.base-price');
            const salePrice = product.querySelector('.sale-price');
            const flexiPrice = product.querySelector('.j2commerce-flexiprice');

            if (basePrice || salePrice) {
                // Standard price layout (detail view, simple products)
                if (basePrice && response.pricing.base_price) {
                    basePrice.replaceChildren(this.parseHtmlFragment(response.pricing.base_price));
                    if (response.pricing.class) {
                        basePrice.style.display = response.pricing.class === 'show' ? 'block' : 'none';
                    }
                }
                if (salePrice) salePrice.replaceChildren(this.parseHtmlFragment(response.pricing.price));
            } else if (flexiPrice) {
                // Flexiprice layout (list views) — replace range/from with specific variant price
                let html = '';
                if (response.pricing.base_price && response.pricing.class === 'show') {
                    html += `<del class="base-price text-body-tertiary">${response.pricing.base_price}</del> `;
                }
                html += `<span class="sale-price">${response.pricing.price}</span>`;
                flexiPrice.replaceChildren(this.parseHtmlFragment(html));
            }
        }

        // After display price
        if (response.afterDisplayPrice) {
            const adp = product.querySelector('.afterDisplayPrice');
            if (adp) adp.replaceChildren(this.parseHtmlFragment(response.afterDisplayPrice));
        }

        // Quantity
        if (response.quantity) {
            const qtyInput = product.querySelector('input[name="product_qty"]');
            if (qtyInput) {
                qtyInput.value = response.quantity;
                const productType = form?.dataset.product_type;
                if (this.resolvesVariant(productType)) {
                    qtyInput.setAttribute('value', response.quantity);
                }

                // Update min/max constraints when the selected variant changes.
                // Note: gated on response.quantity because PHP always sends all three together.
                if (response.min_sale_qty !== undefined) {
                    const minQty = parseInt(response.min_sale_qty, 10) || 1;
                    qtyInput.setAttribute('min', minQty);
                }
                if (response.max_sale_qty !== undefined) {
                    const maxQty = parseInt(response.max_sale_qty, 10) || 0;
                    if (maxQty > 0) {
                        qtyInput.setAttribute('max', maxQty);
                    } else {
                        qtyInput.removeAttribute('max');
                    }
                }

                this.updateCountInputStates(qtyInput);
            }
        }

        // Dimensions
        if (response.dimensions) {
            const dims = product.querySelector('.product-dimensions');
            if (dims) dims.textContent = response.dimensions;
        }

        // Weight
        if (response.weight) {
            const weight = product.querySelector('.product-weight');
            if (weight) weight.textContent = response.weight;
        }

        // Main image — skip legacy swap if variant gallery handled by Swiper
        if (response.main_image && !response.variant_gallery?.length) {
            const mainImages = [
                product.querySelector(`.j2commerce-product-main-image-${productId}`),
                product.querySelector('.j2commerce-mainimage .j2commerce-img-responsive'),
                product.querySelector('.j2commerce-product-additional-images .additional-mainimage')
            ];
            mainImages.forEach(img => {
                if (img) img.src = response.main_image;
            });
        }

        // Variant gallery swap (Swiper) — scope to this product's own container so a
        // second instance of the same product on the page swaps its own gallery, not
        // the first instance's (the ids collide and get a '-scN' suffix on the repeat).
        if (typeof this.swapGalleryImages === 'function') {
            this.swapGalleryImages(productId, response.variant_gallery, product);
        }

        // Discount text
        const discountEl = product.querySelector('.discount-percentage');
        if (discountEl) {
            if (response.pricing?.discount_text) {
                discountEl.replaceChildren(this.parseHtmlFragment(response.pricing.discount_text));
                discountEl.classList.remove('no-discount');
            } else {
                discountEl.classList.add('no-discount');
            }
        }

        // Stock status
        if (typeof response.stock_status !== 'undefined') {
            const inStock = response.availability === 1;

            // List-view layout: in-stock/out-of-stock class lives on the container div itself
            const listStock = product.querySelector('.j2commerce-product-stock');
            if (listStock) {
                listStock.classList.toggle('in-stock', inStock);
                listStock.classList.toggle('out-of-stock', !inStock);
                listStock.textContent = response.stock_status;
            }

            // Plugin product-view layout: child span carries the in-stock/out-of-stock class
            const pluginStock = product.querySelector('.j2commerce-product-stock-container');
            if (pluginStock) {
                const span = document.createElement('span');
                span.className = inStock ? 'in-stock' : 'out-of-stock';
                span.textContent = response.stock_status;
                pluginStock.replaceChildren(span);
            }

            // Default core template: child span carries instock/outofstock class (no hyphen)
            const defaultStock = product.querySelector('.product-stock-container');
            if (defaultStock) {
                const span = document.createElement('span');
                span.className = inStock ? 'instock' : 'outofstock';
                span.textContent = response.stock_status;
                defaultStock.replaceChildren(span);
            }
        }

        // Every add-to-cart button in this product follows the selected variant's stock.
        if (typeof response.availability !== 'undefined') {
            this.setCartButtonAvailability(product, Number(response.availability) === 1, String(response.stock_status ?? ''));
        }

        // Variant ID — always update from server response as authoritative fallback
        if (response.variant_id) {
            const vi = form?.querySelector('input[name="variant_id"]');
            if (vi) vi.value = response.variant_id;
        }

        // Product-type plugins update their own markup from their own response keys.
        this.dispatchEvent('productDisplayUpdated', { productId, product, response, form });
    },



    // =========================================================================
    // VARIANT GALLERY SWAP (Swiper)
    // =========================================================================

    _escAttr(str) {
        return String(str).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    },

    swapGalleryImages(productId, variantGallery, scope = document) {
        // Suffix-tolerant: a second {j2commerce} block for the same product renames its
        // colliding gallery id to '-scN', so an exact-id lookup would find the first
        // instance's gallery. Fall back to a document-wide findById for programmatic
        // callers with no scope.
        const galleryEl = this.findById(scope, 'product-gallery-' + productId)
            || this.findById(document, 'product-gallery-' + productId);
        if (!galleryEl) return;

        const mainEl = galleryEl.querySelector('.product-gallery-main');
        const thumbsEl = galleryEl.querySelector('.product-gallery-thumbs');
        if (!mainEl) return;

        const enableZoom = mainEl.dataset.enableZoom === '1';

        // Case C: No variant images — restore original gallery only if a swap is active
        // (avoids needless destroy/rebuild/reinit — and the image flash — on every option change)
        if (!variantGallery || variantGallery.length === 0) {
            if (galleryEl.dataset.variantSwapped === '1') {
                this.restoreOriginalGallery(mainEl, thumbsEl, enableZoom);
                galleryEl.dataset.variantSwapped = '0';
            }
            return;
        }

        // Case A: Single variant image — replace only first slide
        if (variantGallery.length === 1) {
            this.replaceFirstSlide(mainEl, thumbsEl, variantGallery[0], enableZoom);
        } else {
            // Case B: Multiple variant images — replace entire gallery
            this.replaceAllSlides(mainEl, thumbsEl, variantGallery, enableZoom);
        }

        galleryEl.dataset.variantSwapped = '1';
    },

    /** Builds the thumbnail slides the rendered gallery lacks and shows the thumbnail row; returns whether the gallery has several slides. */
    syncGalleryThumbs(mainEl, thumbsEl) {
        const mainSlides = mainEl.querySelectorAll('.swiper-wrapper > .swiper-slide');
        const hasMultiple = mainSlides.length > 1;
        const thumbsWrapper = thumbsEl?.querySelector('.swiper-wrapper');

        if (!hasMultiple || !thumbsWrapper) return hasMultiple;

        if (!thumbsWrapper.children.length) {
            mainSlides.forEach((slide, index) => {
                const mainImg = slide.querySelector('img');
                const thumbSlide = document.createElement('div');
                thumbSlide.className = 'swiper-slide';
                if (slide.hasAttribute('data-j2c-keep')) thumbSlide.setAttribute('data-j2c-keep', '');

                const thumbSrc = slide.dataset.thumbSrc || mainImg?.getAttribute('src');
                if (thumbSrc) {
                    const img = document.createElement('img');
                    img.src = thumbSrc;
                    img.alt = mainImg?.alt ?? '';
                    img.className = 'product-thumb';
                    img.width = 100;
                    img.height = 100;
                    thumbSlide.appendChild(img);
                } else {
                    // The slide must stay: thumbs and main swiper are linked by index. Never an empty box.
                    thumbSlide.textContent = slide.dataset.thumbLabel || slide.getAttribute('aria-label') || String(index + 1);
                }

                thumbsWrapper.appendChild(thumbSlide);
            });
        }

        thumbsEl.style.display = '';
        mainEl.querySelectorAll('.swiper-button-prev, .swiper-button-next').forEach(btn => {
            btn.style.display = '';
        });

        return true;
    },

    /** Slides marked data-j2c-keep (added by an extension) survive a gallery swap. */
    captureKeptSlides(el) {
        const wrapper = el?.querySelector('.swiper-wrapper');
        if (!wrapper) return [];

        // A kept main slide needs a kept thumb slide when the thumbs wrapper has slides; capture runs on both wrappers.
        const slides = Array.from(wrapper.children);
        const photoCount = slides.filter(slide => !slide.hasAttribute('data-j2c-keep')).length;
        const kept = [];
        let photosBefore = 0;

        slides.forEach(slide => {
            if (!slide.hasAttribute('data-j2c-keep')) {
                photosBefore++;
                return;
            }
            kept.push({ node: slide, photosBefore, trailing: photosBefore >= photoCount });
        });

        return kept;
    },

    /** Re-inserts kept slides at the same place relative to the photo slides: leading, between, or trailing. */
    placeKeptSlides(el, kept) {
        if (!kept.length) return;

        const wrapper = el.querySelector('.swiper-wrapper');
        const photos = Array.from(wrapper.children);

        kept.forEach(({ node, photosBefore, trailing }) => {
            wrapper.insertBefore(node, trailing ? null : (photos[photosBefore] ?? null));
        });
    },

    firstPhotoIndex(el) {
        const slides = Array.from(el.querySelector('.swiper-wrapper')?.children ?? []);

        return Math.max(0, slides.findIndex(slide => !slide.hasAttribute('data-j2c-keep')));
    },

    replaceFirstSlide(mainEl, thumbsEl, image, enableZoom) {
        const firstMainImg = mainEl.querySelector('.swiper-slide:not([data-j2c-keep]) img');
        if (firstMainImg) {
            firstMainImg.src = image.src;
            if (image.alt) firstMainImg.alt = image.alt;
            if (enableZoom && typeof Zoom !== 'undefined') new Zoom(firstMainImg);
        }

        if (thumbsEl) {
            const firstThumb = thumbsEl.querySelector('.swiper-slide:not([data-j2c-keep]) img');
            if (firstThumb) {
                firstThumb.src = image.thumb_src;
                if (image.alt) firstThumb.alt = image.alt;
            }
        }

        mainEl._swiper?.slideTo(this.firstPhotoIndex(mainEl));
        thumbsEl?._swiper?.slideTo(this.firstPhotoIndex(thumbsEl));
    },

    replaceAllSlides(mainEl, thumbsEl, images, enableZoom) {
        const mainSwiper = mainEl._swiper;
        const thumbSwiper = thumbsEl?._swiper;
        const keptMain = this.captureKeptSlides(mainEl);
        const keptThumbs = this.captureKeptSlides(thumbsEl);

        if (mainSwiper) mainSwiper.destroy(true, true);
        if (thumbSwiper) thumbSwiper.destroy(true, true);

        const zoomIcon = enableZoom
            ? '<span class="product-zoom-icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/><line x1="11" y1="8" x2="11" y2="14"/><line x1="8" y1="11" x2="14" y2="11"/></svg></span>'
            : '';

        mainEl.querySelector('.swiper-wrapper').replaceChildren(this.parseHtmlFragment(images.map(img =>
            `<div class="swiper-slide"><img src="${this._escAttr(img.src)}" alt="${this._escAttr(img.alt || '')}" class="j2commerce-product-main-image" ${enableZoom ? 'data-action="zoom"' : ''} loading="lazy" />${zoomIcon}</div>`
        ).join('')));

        if (thumbsEl) {
            thumbsEl.querySelector('.swiper-wrapper').replaceChildren(this.parseHtmlFragment(images.map(img =>
                `<div class="swiper-slide"><img src="${this._escAttr(img.thumb_src)}" alt="${this._escAttr(img.alt || '')}" class="product-thumb" width="100" height="100" loading="lazy" /></div>`
            ).join('')));
        }

        this.placeKeptSlides(mainEl, keptMain);
        if (thumbsEl) this.placeKeptSlides(thumbsEl, keptThumbs);

        const hasMultiple = mainEl.querySelectorAll('.swiper-wrapper > .swiper-slide').length > 1;
        const prevBtn = mainEl.querySelector('.swiper-button-prev');
        const nextBtn = mainEl.querySelector('.swiper-button-next');
        if (prevBtn) prevBtn.style.display = hasMultiple ? '' : 'none';
        if (nextBtn) nextBtn.style.display = hasMultiple ? '' : 'none';
        if (thumbsEl) thumbsEl.style.display = hasMultiple ? '' : 'none';

        this.reinitSwipers(mainEl, thumbsEl, enableZoom);
    },

    restoreOriginalGallery(mainEl, thumbsEl, enableZoom) {
        const originalMain = mainEl._originalSlides ?? mainEl.dataset.originalSlides;
        if (!originalMain) return;

        const mainSwiper = mainEl._swiper;
        const thumbSwiper = thumbsEl?._swiper;
        const keptMain = this.captureKeptSlides(mainEl);
        const keptThumbs = this.captureKeptSlides(thumbsEl);

        if (mainSwiper) mainSwiper.destroy(true, true);
        if (thumbSwiper) thumbSwiper.destroy(true, true);

        mainEl.querySelector('.swiper-wrapper').replaceChildren(this.cloneOriginalSlides(originalMain));

        const originalThumbs = thumbsEl && (thumbsEl._originalSlides ?? thumbsEl.dataset.originalSlides);
        if (originalThumbs) {
            thumbsEl.querySelector('.swiper-wrapper').replaceChildren(this.cloneOriginalSlides(originalThumbs));
        }

        this.placeKeptSlides(mainEl, keptMain);
        if (thumbsEl) this.placeKeptSlides(thumbsEl, keptThumbs);

        const slideCount = mainEl.querySelectorAll('.swiper-wrapper > .swiper-slide').length;
        const prevBtn = mainEl.querySelector('.swiper-button-prev');
        const nextBtn = mainEl.querySelector('.swiper-button-next');
        if (prevBtn) prevBtn.style.display = slideCount > 1 ? '' : 'none';
        if (nextBtn) nextBtn.style.display = slideCount > 1 ? '' : 'none';
        if (thumbsEl) thumbsEl.style.display = slideCount > 1 ? '' : 'none';

        this.reinitSwipers(mainEl, thumbsEl, enableZoom);
    },

    /** String branch serves template overrides still snapshotting into data-original-slides. */
    cloneOriginalSlides(original) {
        let fragment;

        if (typeof original === 'string') {
            fragment = this.parseHtmlFragment(original);
        } else {
            fragment = document.createDocumentFragment();
            Array.from(original.children).forEach(node => fragment.appendChild(node.cloneNode(true)));
        }

        // Kept slides are live nodes re-inserted by placeKeptSlides(); a snapshot taken after one was added must not bring a copy back.
        fragment.querySelectorAll('[data-j2c-keep]').forEach(node => node.remove());

        return fragment;
    },

    reinitSwipers(mainEl, thumbsEl, enableZoom) {
        if (typeof Swiper === 'undefined') return;

        const galleryId = mainEl.closest('.product-gallery')?.id;

        let newThumbSwiper = null;
        if (thumbsEl && thumbsEl.querySelectorAll('.swiper-slide').length > 1) {
            newThumbSwiper = new Swiper('#' + thumbsEl.id, {
                initialSlide: this.firstPhotoIndex(thumbsEl),
                spaceBetween: 12,
                slidesPerView: 5,
                freeMode: true,
                watchSlidesProgress: true,
                breakpoints: {
                    0: { slidesPerView: 4, spaceBetween: 8 },
                    768: { slidesPerView: 5, spaceBetween: 12 }
                }
            });
            thumbsEl._swiper = newThumbSwiper;
        }

        const newMainSwiper = new Swiper('#' + mainEl.id, {
            initialSlide: this.firstPhotoIndex(mainEl),
            spaceBetween: 0,
            navigation: galleryId ? {
                nextEl: '#' + galleryId + ' .swiper-button-next',
                prevEl: '#' + galleryId + ' .swiper-button-prev'
            } : undefined,
            thumbs: newThumbSwiper ? { swiper: newThumbSwiper } : undefined
        });
        mainEl._swiper = newMainSwiper;

        if (enableZoom && typeof Zoom !== 'undefined') {
            mainEl.querySelectorAll('[data-action="zoom"]').forEach(img => new Zoom(img));
        }
    },

    // =========================================================================
    // FILTER FUNCTIONALITY
    // =========================================================================

    /**
     * Submit product filters form
     */
    submitFilters() {
        const loading = document.getElementById('j2commerce-product-loading');
        if (loading) loading.style.display = 'block';

        const form = document.getElementById('productsideFilters');
        if (form) form.submit();
    },

    /**
     * Reset brand filter
     * @param {string} inputId - Optional specific input ID to reset
     */
    resetBrandFilter(inputId) {
        const form = document.getElementById('productsideFilters');
        if (inputId && form) {
            const input = form.querySelector(`#${inputId}`);
            if (input) input.checked = false;
        } else {
            document.querySelectorAll('.j2commerce-brand-checkboxes').forEach(cb => {
                cb.checked = false;
            });
        }
    },

    /**
     * Reset vendor filter
     * @param {string} inputId - Optional specific input ID to reset
     */
    resetVendorFilter(inputId) {
        const form = document.getElementById('productsideFilters');
        if (inputId && form) {
            const input = form.querySelector(`#${inputId}`);
            if (input) input.checked = false;
        } else {
            document.querySelectorAll('.j2commerce-vendor-checkboxes').forEach(cb => {
                cb.checked = false;
            });
        }
    },

    /**
     * Reset product filter by class or input ID
     * @param {string} filterClass - Class name for filter checkboxes
     * @param {string} inputId - Optional specific input ID
     */
    resetProductFilter(filterClass, inputId) {
        if (filterClass) {
            document.querySelectorAll(`.${filterClass}`).forEach(cb => {
                cb.checked = false;
            });
        } else if (inputId) {
            const form = document.getElementById('productsideFilters');
            if (form) {
                const input = form.querySelector(`#${inputId}`);
                if (input) input.checked = false;
            }
        }
    },

    /**
     * Toggle price filter visibility
     */
    togglePriceFilter() {
        this.toggleElements([
            '#price-filter-icon-plus',
            '#price-filter-icon-minus',
            '#j2commerce-slider-range',
            '#j2commerce-slider-range-box'
        ]);
    },

    /**
     * Toggle category filter visibility
     */
    toggleCategoryFilter() {
        this.toggleElements([
            '#cat-filter-icon-plus',
            '#cat-filter-icon-minus',
            '#j2commerce_category'
        ]);
    },

    /**
     * Toggle brand filter visibility
     */
    toggleBrandFilter() {
        this.toggleElements([
            '#brand-filter-icon-plus',
            '#brand-filter-icon-minus',
            '#j2commerce-brand-filter-container'
        ]);
    },

    /**
     * Toggle vendor filter visibility
     */
    toggleVendorFilter() {
        this.toggleElements([
            '#vendor-filter-icon-plus',
            '#vendor-filter-icon-minus',
            '#j2commerce-vendor-filter-container'
        ]);
    },

    /**
     * Toggle product filter visibility by ID
     * @param {string} id - Filter ID suffix
     */
    toggleProductFilterById(id) {
        this.toggleElements([
            `#pf-filter-icon-plus-${id}`,
            `#pf-filter-icon-minus-${id}`,
            `#j2commerce-pf-filter-${id}`
        ]);
    },

    /**
     * Toggle visibility of multiple elements
     * @param {string[]} selectors - Array of CSS selectors
     */
    toggleElements(selectors) {
        selectors.forEach(selector => {
            const el = document.querySelector(selector);
            if (el) {
                el.style.display = el.style.display === 'none' ? 'block' : 'none';
            }
        });
    },

    // =========================================================================
    // EVENT HANDLING
    // =========================================================================

    /**
     * Bind all event listeners
     */
    bindEvents() {
        // Add to cart button clicks
        document.addEventListener('click', (e) => {
            const btn = e.target.closest('.j2commerce_add_to_cart_button');
            if (btn) {
                e.preventDefault();
                this.addToCartButton(btn);
            }
        });

        // "Continue shopping" when configured as the previous page. The URL-backed
        // variants are plain anchors; only this one needs script.
        document.addEventListener('click', (e) => {
            if (e.target.closest('[data-j2commerce-history-back]')) {
                e.preventDefault();
                window.history.back();
            }
        });

        // Add to cart form submissions (event delegation for AJAX-replaced content)
        document.addEventListener('submit', (e) => {
            const form = e.target.closest('.j2commerce-addtocart-form');
            if (form) {
                this.addToCartForm(form, e);
            }
        });

        // Additional image clicks/hovers
        document.addEventListener('click', (e) => {
            const thumbnail = e.target.closest('.j2commerce-item-additionalimage-preview');
            if (!thumbnail) return;

            e.preventDefault();
            const productId = thumbnail.dataset.productId;
            const enableZoom = thumbnail.dataset.enableZoom === '1';
            this.setMainPreview(thumbnail.id, productId, enableZoom);
        });

        document.addEventListener('mouseover', (e) => {
            const thumbnail = e.target.closest('.j2commerce-item-additionalimage-preview');
            if (!thumbnail) return;

            const productId = thumbnail.dataset.productId;
            const enableZoom = thumbnail.dataset.enableZoom === '1';
            this.setMainPreview(thumbnail.id, productId, enableZoom);
        });

        // Count input: increment button
        document.addEventListener('click', (e) => {
            const btn = e.target.closest('.count-input:not(.j2commerce-qty-controls) [data-increment]');
            if (!btn) return;
            const input = btn.parentNode.querySelector('input[type="number"], input[type="text"]');
            if (!input) return;
            const maxValue = parseInt(input.getAttribute('max')) || Infinity;
            if (parseInt(input.value) < maxValue) {
                input.value = parseInt(input.value) + 1;
                this.updateCountInputStates(input);
            }
        });

        // Count input: decrement button
        document.addEventListener('click', (e) => {
            const btn = e.target.closest('.count-input:not(.j2commerce-qty-controls) [data-decrement]');
            if (!btn) return;
            const input = btn.parentNode.querySelector('input[type="number"], input[type="text"]');
            if (!input) return;
            const minValue = parseInt(input.getAttribute('min')) || 1;
            if (parseInt(input.value) > minValue) {
                input.value = parseInt(input.value) - 1;
                this.updateCountInputStates(input);
            }
        });

        // Color option label update
        document.addEventListener('change', (e) => {
            const radio = e.target.closest('.j2commerce-color-options input[type="radio"]');
            if (!radio) return;
            const container = radio.closest('.j2commerce-color-options');
            const label = radio.nextElementSibling;
            const target = document.querySelector(container.dataset.bindedLabel);
            if (label && target) target.textContent = label.dataset.label || '';
        });

        // Radio option label update
        document.addEventListener('change', (e) => {
            const radio = e.target.closest('.j2commerce-radio-options input[type="radio"]');
            if (!radio) return;
            const container = radio.closest('.j2commerce-radio-options');
            const label = radio.nextElementSibling;
            const target = document.querySelector(container.dataset.bindedLabel);
            if (label && target) target.textContent = label.dataset.label || '';
        });
    },

    initColorOptionLabels() {
        document.querySelectorAll('.j2commerce-color-options').forEach(container => {
            const checked = container.querySelector('input[type="radio"]:checked');
            if (!checked) return;
            const label = checked.nextElementSibling;
            const target = document.querySelector(container.dataset.bindedLabel);
            if (label && target) target.textContent = label.dataset.label || '';
        });
    },

    initRadioOptionLabels() {
        document.querySelectorAll('.j2commerce-radio-options').forEach(container => {
            const checked = container.querySelector('input[type="radio"]:checked');
            if (!checked) return;
            const label = checked.nextElementSibling;
            const target = document.querySelector(container.dataset.bindedLabel);
            if (label && target) target.textContent = label.dataset.label || '';
        });
    },

    updateCountInputStates(input) {
        const parent = input.closest('.count-input');
        if (!parent) return;
        const decrementBtn = parent.querySelector('[data-decrement]');
        const incrementBtn = parent.querySelector('[data-increment]');
        const minValue = parseInt(input.getAttribute('min')) || 1;
        const maxValue = parseInt(input.getAttribute('max')) || Infinity;
        if (decrementBtn) decrementBtn.disabled = parseInt(input.value) <= minValue;
        if (incrementBtn) incrementBtn.disabled = parseInt(input.value) >= maxValue;
    },

    /**
     * Dispatch a custom event
     * @param {string} eventName - Event name
     * @param {Object} detail - Event detail data
     */
    dispatchEvent(eventName, detail = {}) {
        const event = new CustomEvent(`j2commerce:${eventName}`, {
            bubbles: true,
            detail
        });
        document.dispatchEvent(event);

        // Also dispatch with legacy naming for backwards compatibility
        const legacyName = eventName.replace(/([A-Z])/g, '_$1').toLowerCase();
        const legacyEvent = new CustomEvent(legacyName, { bubbles: true, detail });
        document.body.dispatchEvent(legacyEvent);
    },

    equalizeHeights() {
        const groups = {};
        document.querySelectorAll('[data-equal-height]').forEach(el => {
            el.style.minHeight = '';
            const key = el.dataset.equalHeight;
            (groups[key] = groups[key] || []).push(el);
        });
        Object.values(groups).forEach(els => {
            const max = Math.max(...els.map(el => el.offsetHeight));
            els.forEach(el => el.style.minHeight = max + 'px');
        });
    }
};

// =========================================================================
// GLOBAL FUNCTIONS (Backwards Compatibility)
// =========================================================================


function getCategoryFilterToggle() {
    J2Commerce.toggleCategoryFilter();
}

function getBrandFilterToggle() {
    J2Commerce.toggleBrandFilter();
}

function getVendorFilterToggle() {
    J2Commerce.toggleVendorFilter();
}

function getPFFilterToggle(id) {
    J2Commerce.toggleProductFilterById(id);
}

function get_matching_variant(variants, selected) {
    return J2Commerce.getMatchingVariant(variants, selected);
}

function doAjaxPrice(productId, elementId) {
    return J2Commerce.doAjaxPrice(productId, elementId);
}

function doAjaxFilter(povId, productId, poId, elementId) {
    return J2Commerce.doAjaxFilter(povId, productId, poId, elementId);
}

// =========================================================================
// INITIALIZATION
// =========================================================================

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => J2Commerce.init());
} else {
    J2Commerce.init();
}

if (typeof window !== 'undefined') {
    window.J2Commerce = J2Commerce;
}
