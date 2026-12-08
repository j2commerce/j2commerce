<?php

/**
 * @package     J2Commerce
 * @subpackage  mod_j2commerce_cart
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

defined('_JEXEC') or die;

use J2Commerce\Component\J2commerce\Administrator\Helper\CurrencyHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ImageHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Uri\Uri;
use Joomla\Registry\Registry;

$moduleId       = (int) $module->id;
$productCount   = (int) ($productCount ?? 0);
$formattedTotal = (string) ($formattedTotal ?? '');
$cartUrl        = (string) ($cartUrl ?? '');
$checkoutUrl    = (string) ($checkoutUrl ?? '');
$isAjax         = !empty($isAjax ?? false);
$items          = $items ?? [];
$title          = $params->get('cart_module_title', '');
$moduleClassSfx = htmlspecialchars($params->get('moduleclass_sfx', ''), ENT_QUOTES, 'UTF-8');

$showThumb    = (int) $params->get('show_thumbimage', 0);
$showQty      = (int) $params->get('show_product_qty', 0);
$showRemove   = (int) $params->get('show_cart_remove', 0);
$showCheckout = (int) $params->get('enable_checkout', 0);
$showViewCart = (int) $params->get('enable_view_cart', 0);

$hide = ((int) $params->get('check_empty', 0) === 1 && $productCount < 1);

$customCss = strip_tags((string) $params->get('custom_css', ''));

if (!empty($customCss)) {
    $doc = \Joomla\CMS\Factory::getApplication()->getDocument();
    $doc->getWebAssetManager()->addInlineStyle($customCss);
}

$platform = null;
try {
    $platform = J2CommerceHelper::platform();
} catch (\Throwable $e) {
}

$panelId = 'j2commerce-cart-detail-' . $moduleId;

$checkoutPriceDisplay = (int) J2CommerceHelper::config()->get('checkout_price_display_options', 0);
?>
<?php if (!$isAjax) : ?>
<div class="j2commerce-cart-module j2commerce-cart-module-<?php echo $moduleId; ?> <?php echo $moduleClassSfx; ?>">
<?php endif; ?>

<?php // Bare form.token shape: core's page cache rewrites this to the current visitor's
      // token on every cached-page replay. Re-rendered on every AJAX refresh too.?>
<?php echo HTMLHelper::_('form.token'); ?>

<?php if (!$hide) : ?>

    <?php if (!empty($title)) : ?>
        <h3 class="cart-module-title"><?php echo htmlspecialchars(Text::_($title), ENT_QUOTES, 'UTF-8'); ?></h3>
    <?php endif; ?>

    <div class="j2commerce-minicart-button uk-position-relative">
        <div class="j2commerce-cart-info">
            <button type="button" class="j2commerce-cart-toggle"
                    aria-expanded="false" aria-controls="<?php echo $panelId; ?>"
                    data-j2commerce-cart-toggle="<?php echo $panelId; ?>">
                <span class="j2commerce-cart-icon uk-margin-small-right" uk-icon="icon: cart" aria-hidden="true"></span>
                <?php if ($productCount > 0) : ?>
                    <span class="j2commerce-cart-text">
                        <?php echo htmlspecialchars(Text::sprintf('MOD_J2COMMERCE_CART_TOTAL', $productCount, $formattedTotal), ENT_QUOTES, 'UTF-8'); ?>
                    </span>
                <?php else : ?>
                    <span class="j2commerce-cart-empty"><?php echo Text::_('MOD_J2COMMERCE_CART_EMPTY'); ?></span>
                <?php endif; ?>
                <span class="uk-hidden-visually"><?php echo htmlspecialchars(Text::_('MOD_J2COMMERCE_CART_TOGGLE_LABEL'), ENT_QUOTES, 'UTF-8'); ?></span>
                <span class="j2commerce-cart-caret uk-margin-small-left" uk-icon="icon: chevron-down; ratio: 0.8" aria-hidden="true"></span>
            </button>
            <?php if ($productCount > 0 && $showViewCart && !empty($cartUrl)) : ?>
                <a class="j2commerce-view-cart-link uk-margin-small-left" href="<?php echo htmlspecialchars($cartUrl, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php echo Text::_('MOD_J2COMMERCE_CART_VIEW_CART'); ?>
                </a>
            <?php endif; ?>
        </div>

        <!-- Detail dropdown panel -->
        <div class="j2commerce-cart-detail-panel uk-card uk-card-default uk-box-shadow-medium" id="<?php echo $panelId; ?>"
             role="region"
             aria-label="<?php echo htmlspecialchars(Text::_('MOD_J2COMMERCE_CART_PANEL_LABEL'), ENT_QUOTES, 'UTF-8'); ?>"
             style="display:none;">
            <!-- Panel header -->
            <div class="uk-card-header uk-flex uk-flex-between uk-flex-middle">
                <div class="uk-text-bold">
                    <?php if ($productCount > 0) : ?>
                        <?php echo htmlspecialchars(Text::sprintf('MOD_J2COMMERCE_CART_TOTAL', $productCount, $formattedTotal), ENT_QUOTES, 'UTF-8'); ?>
                    <?php else : ?>
                        <?php echo Text::_('MOD_J2COMMERCE_CART_EMPTY'); ?>
                    <?php endif; ?>
                </div>
                <?php if (!$showViewCart && $productCount > 0 && !empty($cartUrl)) : ?>
                    <a href="<?php echo htmlspecialchars($cartUrl, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo Text::_('MOD_J2COMMERCE_CART_VIEW_CART'); ?>
                    </a>
                <?php endif; ?>
            </div>

            <?php if ($productCount > 0 && !empty($items)) : ?>
            <!-- Item list -->
            <ul class="uk-list uk-list-divider j2commerce-cart-item-list"
                aria-label="<?php echo htmlspecialchars(Text::_('MOD_J2COMMERCE_CART_ITEMS_LABEL'), ENT_QUOTES, 'UTF-8'); ?>">
                <?php foreach ($items as $item) :
                    $thumbImage = '';

                    if ($showThumb) {
                        $itemParams = new Registry($item->orderitem_params ?? '{}');
                        $rawThumbImage = ImageHelper::getLineItemImage((string) $itemParams->get('thumb_image', ''), (int) ($item->product_id ?? 0));

                        if ($rawThumbImage !== '') {
                            $thumbSource = $platform ? $platform->getImagePath($rawThumbImage) : $rawThumbImage;
                            $thumbImage = HTMLHelper::_('cleanImageURL', $thumbSource)->url;
                        }
                    }

                    $itemPrice  = (float) ($item->orderitem_final_price ?? $item->orderitem_price ?? 0);
                    $unitQty      = max(1, (int) ($item->orderitem_quantity ?? 1));
                    $discountInfo = ($order ?? null) && method_exists($order, 'get_lineitem_discount_info') ? $order->get_lineitem_discount_info($item, $checkoutPriceDisplay) : null;
                ?>
                <li class="j2c-minicart__item j2commerce-cart-hover-item">
                    <div class="uk-flex uk-flex-top uk-grid-small" uk-grid>
                        <?php if (!empty($thumbImage)) : ?>
                            <div class="j2commerce-cart-thumb uk-width-auto" style="width:60px;">
                                <img src="<?php echo htmlspecialchars($thumbImage, ENT_QUOTES, 'UTF-8'); ?>"
                                     alt="<?php echo htmlspecialchars($item->orderitem_name ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                     uk-border-rounded loading="lazy" style="max-width:100%;height:auto;" />
                            </div>
                        <?php endif; ?>

                        <div class="uk-width-expand">
                            <div class="uk-flex uk-flex-between">
                                <p class="uk-margin-remove-bottom uk-text-bold j2c-minicart__name">
                                    <?php echo htmlspecialchars($item->orderitem_name ?? '', ENT_QUOTES, 'UTF-8'); ?>
                                </p>
                                <?php if ($showRemove) : ?>
                                    <button type="button"
                                            class="uk-button uk-button-link uk-text-danger uk-margin-small-left uk-padding-remove-horizontal j2c-minicart__remove j2commerce-cart-hover-remove"
                                            data-cartitem-id="<?php echo (int) ($item->cartitem_id ?? $item->j2commerce_cartitem_id ?? $item->cart_item_id ?? 0); ?>"
                                            aria-label="<?php echo htmlspecialchars(Text::sprintf('MOD_J2COMMERCE_CART_REMOVE_ITEM', $item->orderitem_name ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                                        <span uk-icon="icon: close; ratio: 0.8" aria-hidden="true"></span>
                                    </button>
                                <?php endif; ?>
                            </div>

                            <?php echo J2CommerceHelper::plugin()->eventWithHtml('AfterDisplayLineItemTitle', [$item, $order ?? null, &$params]); ?>

                            <div class="uk-text-muted uk-text-small">
                                <?php if ($showQty) : ?>
                                    <span class="j2commerce-cart-item-qty"><?php echo (int) ($item->orderitem_quantity ?? 0); ?></span> &times;
                                <?php endif; ?>
                                <?php if ($discountInfo && $discountInfo->original_price > $discountInfo->final_price) : ?>
                                    <del class="uk-text-decoration-line-through"><?php echo CurrencyHelper::format($discountInfo->original_price / $unitQty); ?></del>
                                    <span class="j2c-minicart__price"><?php echo CurrencyHelper::format($discountInfo->final_price / $unitQty); ?></span>
                                <?php else : ?>
                                    <span class="j2c-minicart__price"><?php echo CurrencyHelper::format($itemPrice); ?></span>
                                <?php endif; ?>
                            </div>

                            <?php if (!empty($item->orderitemattributes)) : ?>
                                <div class="j2commerce-cart-item-options uk-text-small uk-text-muted uk-margin-small-top">
                                    <?php echo LayoutHelper::render('orderitem.attributes', [
                                        'attributes' => $item->orderitemattributes,
                                        'item'       => $item,
                                        'context'    => 'cart_module',
                                        'variant'    => 'compact',
                                        'framework'  => 'uikit',
                                    ], JPATH_ROOT . '/components/com_j2commerce/layouts'); ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>

            <?php
                $showCheckoutBtn = $showCheckout && !empty($checkoutUrl);
                $showViewCartBtn = $showViewCart && !empty($cartUrl);
            ?>
            <?php if ($showCheckoutBtn || $showViewCartBtn) : ?>
            <div class="uk-card-footer">
                <?php if ($showCheckoutBtn) : ?>
                    <a class="uk-button uk-button-primary uk-width-1-1 j2commerce-minicart-checkout-btn" href="<?php echo htmlspecialchars($checkoutUrl, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo Text::_('MOD_J2COMMERCE_CART_CHECKOUT'); ?>
                    </a>
                <?php endif; ?>
                <?php echo J2CommerceHelper::plugin()->eventWithHtml('AfterDisplayCheckoutButton', [$order ?? null]); ?>
                <?php if ($showViewCartBtn) : ?>
                    <a class="uk-button uk-button-default uk-width-1-1 uk-margin-small-top" href="<?php echo htmlspecialchars($cartUrl, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo Text::_('MOD_J2COMMERCE_CART_VIEW_CART'); ?>
                    </a>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php endif; ?>
        </div>
    </div>

<?php endif; ?>

<?php if (!$isAjax) : ?>
</div>
<?php else : ?>
    <?php \Joomla\CMS\Factory::getApplication()->setUserState('mod_j2commerce_mini_cart.isAjax', 0); ?>
<?php endif; ?>

<?php if (!$isAjax) : ?>
<?php
$wa = \Joomla\CMS\Factory::getApplication()->getDocument()->getWebAssetManager();
$wa->useScript('messages');
Text::script('JCLOSE');
Text::script('ERROR');
Text::script('COM_J2COMMERCE_CART_DELETE_ERROR');
?>
<style>
.j2commerce-minicart-button {
    display: inline-block;
}
.j2commerce-cart-hover-remove {
    min-width: 24px;
    min-height: 24px;
    line-height: 1;
}
.j2commerce-cart-hover-remove:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: 2px;
}
.j2commerce-cart-detail-panel {
    position: absolute;
    z-index: 1050;
    min-width: 350px;
    right: 0;
    top: 100%;
    max-height: 80vh;
    overflow-y: auto;
}
.j2commerce-cart-info {
    display: inline-flex;
    align-items: center;
}
.j2commerce-cart-toggle {
    display: inline-flex;
    align-items: center;
    padding: 0;
    border: 0;
    background: none;
    color: inherit;
    font: inherit;
    cursor: pointer;
    min-height: 24px;
}
.j2commerce-view-cart-link {
    display: inline-flex;
    align-items: center;
    min-height: 24px;
}
.j2commerce-cart-toggle:hover .j2commerce-cart-icon,
.j2commerce-cart-toggle:focus-visible .j2commerce-cart-icon {
    transform: scale(1.05);
}
.j2commerce-cart-icon {
    transition: transform 0.15s ease-in-out;
}
</style>
<script>
(() => {
    if (window.j2commerceCartHoverBound === true) {
        return;
    }
    window.j2commerceCartHoverBound = true;

    const panelFor = (trigger) => document.getElementById(trigger.getAttribute('data-j2commerce-cart-toggle'));
    const isOpen = (trigger) => {
        const panel = panelFor(trigger);
        return !!panel && panel.style.display !== 'none';
    };
    const setPanel = (trigger, open) => {
        const panel = panelFor(trigger);
        if (!panel) {
            return;
        }
        panel.style.display = open ? 'block' : 'none';
        trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
    };
    const triggerIn = (wrapper) => wrapper.querySelector('[data-j2commerce-cart-toggle]');
    const eachOpen = (fn) => document.querySelectorAll('.j2commerce-minicart-button').forEach((wrapper) => {
        const trigger = triggerIn(wrapper);
        if (trigger && isOpen(trigger)) {
            fn(wrapper, trigger);
        }
    });

    // Delegated from the document: the cart refresh replaces the trigger and its wrapper.
    document.addEventListener('click', (e) => {
        const trigger = e.target.closest('[data-j2commerce-cart-toggle]');

        if (trigger) {
            setPanel(trigger, !isOpen(trigger));
        }

        eachOpen((wrapper, open) => {
            if (!wrapper.contains(e.target)) {
                setPanel(open, false);
            }
        });
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            eachOpen((wrapper, open) => {
                const hadFocus = wrapper.contains(document.activeElement);
                setPanel(open, false);
                if (hadFocus) {
                    open.focus();
                }
            });
        }
    });

    // Keyboard users leaving the wrapper close its panel; a pointer still over it keeps it open.
    document.addEventListener('focusout', (e) => {
        const wrapper = e.target.closest('.j2commerce-minicart-button');
        const trigger = wrapper && triggerIn(wrapper);
        if (trigger && e.relatedTarget && !wrapper.contains(e.relatedTarget) && !(wrapper.matches(':hover') && window.matchMedia('(hover: hover)').matches)) {
            setPanel(trigger, false);
        }
    });

    // Mouse only: a tap's emulated hover would open the panel and its click would close it again.
    // relatedTarget keeps moves between the wrapper's own children from toggling the panel.
    const hover = (open) => (e) => {
        if (e.pointerType !== 'mouse') {
            return;
        }
        const wrapper = e.target.closest('.j2commerce-minicart-button');
        const trigger = wrapper && triggerIn(wrapper);
        if (trigger && !wrapper.contains(e.relatedTarget)) {
            setPanel(trigger, open);
        }
    };
    document.addEventListener('pointerover', hover(true));
    document.addEventListener('pointerout', hover(false));

    const removeUrl = <?php echo json_encode(rtrim(Uri::base(true), '/') . '/index.php', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

    // A hidden Joomla form-token input reproduces exactly the shape core's page cache
    // rewrites to the current visitor's token on every cached-page replay.
    const readFormToken = () =>
        (Array.from(document.querySelectorAll('input[type="hidden"][value="1"]'))
            .find((el) => /^[0-9a-f]{32}$/.test(el.name)) || {}).name || '';

    // renderMessages() throws on a template without the system message container.
    const showMessage = (type, text) => {
        if (text && typeof Joomla !== 'undefined' && Joomla.renderMessages
            && document.getElementById('system-message-container')) {
            Joomla.renderMessages({ [type]: [text] });
        }
    };

    document.addEventListener('click', (e) => {
        const btn = e.target.closest('.j2commerce-cart-hover-remove');
        if (!btn || !btn.dataset.cartitemId) {
            return;
        }

        e.preventDefault();
        if (btn.getAttribute('aria-disabled') === 'true') {
            return;
        }
        btn.setAttribute('aria-disabled', 'true');

        const fail = (text) => {
            btn.removeAttribute('aria-disabled');
            btn.focus();
            showMessage('error', text || Joomla.Text._('COM_J2COMMERCE_CART_DELETE_ERROR'));
        };

        const formData = new FormData();
        formData.append('option', 'com_j2commerce');
        formData.append('task', 'carts.removeAjax');
        formData.append('cartitem_id', btn.dataset.cartitemId);
        formData.append(readFormToken(), '1');

        fetch(removeUrl, { method: 'POST', body: formData, headers: { 'Cache-Control': 'no-cache' } })
            .then((response) => {
                if (!response.ok) {
                    throw new Error(response.statusText);
                }
                return response.json();
            })
            .then((data) => {
                if (data.success) {
                    document.dispatchEvent(new CustomEvent('j2commerce:cart:updated'));
                    showMessage('message', data.message);
                    return;
                }
                fail(data.message);
            })
            .catch(() => fail(''));
    });
})();
</script>
<?php endif; ?>
