<?php
/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Language\Text;
use J2Commerce\Component\J2commerce\Administrator\Helper\ConfigHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ProductHelper;

extract($displayData);

$productHelper = J2CommerceHelper::product();

if (!$showStock) {
    return;
}

$variant = $product->variant ?? null;
if (!$variant || !is_object($variant)) {
    return;
}

$manageStock = $productHelper->managing_stock($variant);
$inStock = !$manageStock || !empty($variant->availability);
$stockClass = $inStock ? 'in-stock' : 'out-of-stock';

if (!$inStock) {
    $stockText = Text::_('COM_J2COMMERCE_OUT_OF_STOCK');
} elseif ($manageStock) {
    $componentParams = ComponentHelper::getParams('com_j2commerce');
    $stockText = ProductHelper::displayStock($variant, $componentParams);
} elseif (\in_array(ConfigHelper::getStockDisplayFormat(), ['low_stock', 'no_display'], true)) {
    $stockText = '';
} else {
    $stockText = Text::_('COM_J2COMMERCE_IN_STOCK');
}

// Variant products keep an empty label (hidden by CSS :empty, so no whitespace inside) for a variant switch to fill.
if ($stockText === '' && !\in_array($product->product_type ?? '', ProductHelper::getVariableProductTypes(), true)) {
    return;
}
$show = $productHelper->validateVariableProduct($product);
?>
<div class="j2commerce-product-stock uk-text-small uk-padding-small uk-text-center <?php echo $stockClass; ?><?php echo !$show && ($showCart ?? false) ? ' uk-invisible' : ''; ?>"><?php echo htmlspecialchars($stockText, ENT_QUOTES, 'UTF-8'); ?></div>
