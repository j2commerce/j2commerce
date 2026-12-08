<?php

/**
 * @package     J2Commerce
 * @subpackage  mod_j2commerce_cart
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

\defined('_JEXEC') or die;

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
$order          = $order ?? null;
$linkType       = $params->get('link_type', 'link');
$title          = $params->get('cart_module_title', '');
$moduleClassSfx = htmlspecialchars($params->get('moduleclass_sfx', ''), ENT_QUOTES, 'UTF-8');

$showThumb    = (int) $params->get('show_thumbimage', 0);
$showQty      = (int) $params->get('show_product_qty', 0);
$showRemove   = (int) $params->get('show_cart_remove', 0);
$showCheckout = (int) $params->get('enable_checkout', 0);
$showViewCart = (int) $params->get('enable_view_cart', 0);

$checkoutPriceDisplay = 0;
try {
    $checkoutPriceDisplay = (int) J2CommerceHelper::config()->get('checkout_price_display_options', 0);
} catch (\Throwable $e) {
}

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

    <?php if ($productCount > 0 && !empty($items)) : ?>

        <div class="j2commerce-cart-summary uk-margin-small-bottom">
            <span class="j2commerce-cart-text uk-text-bold">
                <?php echo htmlspecialchars(Text::sprintf('MOD_J2COMMERCE_CART_TOTAL', $productCount, $formattedTotal), ENT_QUOTES, 'UTF-8'); ?>
            </span>
        </div>

        <ul class="uk-list uk-list-divider j2commerce-cart-item-list uk-margin-small-bottom">
            <?php foreach ($items as $item) :
                $thumbImage = '';
                if ($showThumb) {
                    $itemParams = $platform
                        ? $platform->getRegistry($item->orderitem_params ?? '{}')
                        : new Registry($item->orderitem_params ?? '{}');
                    $rawThumbImage = ImageHelper::getLineItemImage((string) $itemParams->get('thumb_image', ''), (int) ($item->product_id ?? 0));

                    if ($rawThumbImage !== '') {
                        $thumbSource = $platform ? $platform->getImagePath($rawThumbImage) : $rawThumbImage;
                        $thumbImage  = HTMLHelper::_('cleanImageURL', $thumbSource)->url;
                    }
                }

                $cartitemId = $item->cartitem_id ?? $item->j2commerce_cartitem_id ?? 0;
                $itemQty    = (int) ($item->orderitem_quantity ?? 0);

                $unitPrice = 0.0;
                $lineTotal = 0.0;
                $discountInfo = null;
                if ($order && method_exists($order, 'get_formatted_lineitem_price')) {
                    $unitPrice = $order->get_formatted_lineitem_price($item, $checkoutPriceDisplay);
                    $lineTotal = $order->get_formatted_lineitem_total($item, $checkoutPriceDisplay);
                    $discountInfo = method_exists($order, 'get_lineitem_discount_info') ? $order->get_lineitem_discount_info($item, $checkoutPriceDisplay) : null;
                } else {
                    $unitPrice = (float) ($item->orderitem_price ?? 0);
                    $lineTotal = (float) ($item->orderitem_final_price ?? $unitPrice * $itemQty);
                }
                ?>
            <li class="j2c-minicart__item j2commerce-minicart-item uk-padding-remove-horizontal" data-cartitem-id="<?php echo (int) $cartitemId; ?>">
                <div class="uk-flex uk-flex-top uk-grid-small" uk-grid>
                    <?php if (!empty($thumbImage)) : ?>
                        <div class="j2commerce-cart-thumb uk-width-auto" style="width:60px;">
                            <img src="<?php echo htmlspecialchars($thumbImage, ENT_QUOTES, 'UTF-8'); ?>"
                                 alt="<?php echo htmlspecialchars($item->orderitem_name ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                 uk-border-rounded loading="lazy" style="max-width:100%;height:auto;" />
                        </div>
                    <?php endif; ?>

                    <div class="uk-width-expand">
                        <div class="uk-flex uk-flex-between uk-flex-top">
                            <span class="cart-product-name uk-text-bold j2c-minicart__name">
                                <?php echo htmlspecialchars($item->orderitem_name ?? '', ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                            <?php if ($showRemove) : ?>
                                <button type="button"
                                        class="uk-button uk-button-link uk-text-danger uk-margin-small-left uk-padding-remove-horizontal j2c-minicart__remove j2commerce-minicart-remove"
                                        data-cartitem-id="<?php echo (int) $cartitemId; ?>"
                                        aria-label="<?php echo htmlspecialchars(Text::sprintf('MOD_J2COMMERCE_CART_REMOVE_ITEM', $item->orderitem_name ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                                    <span uk-icon="icon: close; ratio: 0.8" aria-hidden="true"></span>
                                </button>
                            <?php endif; ?>
                        </div>

                        <?php echo J2CommerceHelper::plugin()->eventWithHtml('AfterDisplayLineItemTitle', [$item, $order, &$params]); ?>

                        <?php if (!empty($item->orderitemattributes)) : ?>
                            <div class="cart-item-options uk-margin-small-top">
                                <?php echo LayoutHelper::render('orderitem.attributes', [
                                        'attributes' => $item->orderitemattributes,
                                        'item'       => $item,
                                        'context'    => 'cart_module',
                                        'variant'    => 'compact',
                                        'framework'  => 'uikit',
                                    ], JPATH_ROOT . '/components/com_j2commerce/layouts'); ?>
                            </div>
                        <?php endif; ?>

                        <div class="uk-flex uk-flex-between uk-flex-middle uk-margin-small-top">
                            <span class="uk-text-muted uk-text-small">
                                <?php if ($showQty) : ?>
                                    <span class="j2commerce-cart-item-qty"><?php echo $itemQty; ?></span> &times;
                                    <?php echo CurrencyHelper::format($unitPrice); ?>
                                <?php else : ?>
                                    <?php echo CurrencyHelper::format($unitPrice); ?>
                                <?php endif; ?>
                            </span>
                            <span class="uk-text-bold uk-text-right">
                                <?php if ($discountInfo && $discountInfo->original_price > $discountInfo->final_price) : ?>
                                    <del class="uk-display-block uk-text-small uk-text-normal uk-text-decoration-line-through"><?php echo CurrencyHelper::format($discountInfo->original_price); ?></del>
                                    <span class="uk-display-block j2c-minicart__price"><?php echo CurrencyHelper::format($discountInfo->final_price); ?></span>
                                <?php else : ?>
                                    <span class="j2c-minicart__price"><?php echo CurrencyHelper::format($lineTotal); ?></span>
                                <?php endif; ?>
                            </span>
                        </div>
                    </div>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>

        <?php if ($order && method_exists($order, 'get_formatted_order_totals')) : ?>
            <?php $totals = $order->get_formatted_order_totals(); ?>
            <?php if (!empty($totals)) : ?>
                <table class="uk-table uk-table-small uk-table-justify uk-margin-small-bottom">
                    <?php foreach ($totals as $total) : ?>
                        <tr>
                            <th scope="row" class="uk-text-muted uk-text-small">
                                <?php echo htmlspecialchars($total['label'], ENT_QUOTES, 'UTF-8'); ?>
                                <?php echo $total['after_title'] ?? ''; ?>
                            </th>
                            <td class="uk-text-right uk-text-bold"><?php echo $total['value']; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>
        <?php endif; ?>

    <?php else : ?>
        <span class="j2commerce-cart-empty"><?php echo Text::_('MOD_J2COMMERCE_CART_EMPTY'); ?></span>
    <?php endif; ?>

    <?php
        $showCheckoutBtn = $showCheckout && !empty($checkoutUrl);
$showViewCartBtn         = $showViewCart && !empty($cartUrl);
?>
    <?php if ($productCount > 0 && ($showCheckoutBtn || $showViewCartBtn)) : ?>
        <div class="j2commerce-minicart-button uk-margin-small-top">
            <?php if ($showCheckoutBtn) : ?>
                <a class="uk-button uk-button-primary uk-width-1-1 j2commerce-minicart-checkout-btn"
                   href="<?php echo htmlspecialchars($checkoutUrl, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php echo Text::_('MOD_J2COMMERCE_CART_CHECKOUT'); ?>
                </a>
            <?php endif; ?>
            <?php echo J2CommerceHelper::plugin()->eventWithHtml('AfterDisplayCheckoutButton', [$order ?? null]); ?>
            <?php if ($showViewCartBtn) : ?>
                <?php if ($linkType === 'link') : ?>
                    <a class="j2commerce-view-cart-link uk-display-block uk-text-center uk-margin-small-top"
                       href="<?php echo htmlspecialchars($cartUrl, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo Text::_('MOD_J2COMMERCE_CART_VIEW_CART'); ?>
                    </a>
                <?php else : ?>
                    <a class="uk-button uk-button-default uk-width-1-1 uk-margin-small-top"
                       href="<?php echo htmlspecialchars($cartUrl, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo Text::_('MOD_J2COMMERCE_CART_VIEW_CART'); ?>
                    </a>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    <?php elseif ($productCount > 0 && !empty($cartUrl)) : ?>
        <div class="j2commerce-minicart-button uk-margin-small-top">
            <?php if ($linkType === 'link') : ?>
                <a class="j2commerce-view-cart-link"
                   href="<?php echo htmlspecialchars($cartUrl, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php echo Text::_('MOD_J2COMMERCE_CART_VIEW_CART'); ?>
                </a>
            <?php else : ?>
                <a class="uk-button uk-button-primary j2commerce-view-cart-btn"
                   href="<?php echo htmlspecialchars($cartUrl, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php echo Text::_('MOD_J2COMMERCE_CART_VIEW_CART'); ?>
                </a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

<?php endif; ?>

<?php if (!$isAjax) : ?>
</div>
<?php else : ?>
    <?php \Joomla\CMS\Factory::getApplication()->setUserState('mod_j2commerce_mini_cart.isAjax', 0); ?>
<?php endif; ?>

<?php if (!$isAjax) : ?>
<?php
// Joomla.renderMessages() lives in the core `messages` asset, which a site template is not
// required to request, and this module renders on pages that never load com_j2commerce's
// own assets. Core asset, so useScript() rather than the project's registerAndUseScript()
// rule. JCLOSE and ERROR name the alert's close button and its visually-hidden heading.
$wa = \Joomla\CMS\Factory::getApplication()->getDocument()->getWebAssetManager();
$wa->useScript('messages');
Text::script('JCLOSE');
Text::script('ERROR');
Text::script('COM_J2COMMERCE_CART_DELETE_ERROR');
?>
<style>
.j2commerce-minicart-remove {
    min-width: 24px;
    min-height: 24px;
    line-height: 1;
}
.j2commerce-minicart-remove:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: 2px;
}
</style>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var baseUrl = <?php echo json_encode(rtrim(Uri::base(true), '/') . '/index.php', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;

    // A hidden Joomla form-token input reproduces exactly the shape core's page cache
    // rewrites to the current visitor's token on every cached-page replay, unlike a
    // token baked into inline JS via json_encode() at first render.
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

    // Several cart modules on one page share this listener, so each click posts once.
    if (window.j2commerceMiniCartRemoveBound === true) {
        return;
    }
    window.j2commerceMiniCartRemoveBound = true;

    document.addEventListener('click', function (e) {
        const btn = e.target.closest('.j2commerce-minicart-remove');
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

        fetch(baseUrl, { method: 'POST', body: formData, headers: { 'Cache-Control': 'no-cache' } })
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
});
</script>
<?php endif; ?>
