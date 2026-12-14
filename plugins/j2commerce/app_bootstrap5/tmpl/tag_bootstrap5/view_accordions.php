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

use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

/** @var \J2Commerce\Component\J2commerce\Site\View\Product\HtmlView $this */

$wa = Factory::getApplication()->getDocument()->getWebAssetManager();
$wa->useScript('bootstrap.collapse');

$hasShortDesc = $this->params->get('item_show_sdesc', 1) && !empty(trim(strip_tags($this->product->product_short_desc ?? '')));
$hasLongDesc  = $this->params->get('item_show_ldesc', 1) && !empty(trim(strip_tags($this->product->product_long_desc ?? '')));
$hasDescription = $hasShortDesc || $hasLongDesc;
$set_specification_active = !$hasDescription;
// One level below the product title, or h2 when the title is hidden.
$titleLevel = $this->params->get('item_show_title', 1) ? max(1, (int) $this->params->get('item_title_headertag', 2)) : 1;
$headingTag = 'h' . min(6, $titleLevel + 1);
?>
<?php echo J2CommerceHelper::plugin()->eventWithHtml('BeforeProductContent', [$this->product, J2CommerceHelper::utilities()->getContext('view_content')])->getArgument('html', ''); ?>
<div class="accordion mt-5" id="j2CommerceAccordion">
    <?php if($hasDescription):?>
        <div class="accordion-item border-0 mb-2">
            <<?php echo $headingTag; ?> class="accordion-header fs-4 lh-base" id="headingDescription">
                <button type="button" class="accordion-button" data-bs-toggle="collapse" data-bs-target="#description" aria-expanded="true" aria-controls="description">
                    <span class="underline-effect text-capitalize me-2 fs-6 fw-bold"><?php echo Text::_('COM_J2COMMERCE_PRODUCT_DESCRIPTION')?></span>
                </button>
            </<?php echo $headingTag; ?>>
            <div class="accordion-collapse collapse show" id="description" aria-labelledby="headingDescription" data-bs-parent="#j2CommerceAccordion">
                <div class="accordion-body pt-4 px-1 fs-sm">
                    <?php echo $this->loadTemplate('ldesc'); ?>
                </div>
            </div>
        </div>
    <?php endif;?>
    <?php if($this->params->get('item_show_product_specification', 0)):?>
        <div class="accordion-item border-0 mb-2">
            <<?php echo $headingTag; ?> class="accordion-header fs-4 lh-base" id="headingSpecs">
                <button type="button" class="accordion-button<?php echo $set_specification_active ? '' : ' collapsed'; ?>" data-bs-toggle="collapse" data-bs-target="#specs" aria-expanded="<?php echo $set_specification_active ? 'true' : 'false'; ?>" aria-controls="specs">
                    <span class="underline-effect text-capitalize me-2 fs-6 fw-bold"><?php echo Text::_('COM_J2COMMERCE_PRODUCT_SPECIFICATIONS')?></span>
                </button>
            </<?php echo $headingTag; ?>>
            <div class="accordion-collapse collapse <?php echo isset($set_specification_active) && $set_specification_active ? 'show' : '';?>" id="specs" aria-labelledby="headingSpecs" data-bs-parent="#j2CommerceAccordion">
                <div class="accordion-body pt-4 px-1 fs-sm">
                    <?php echo $this->loadTemplate('specs'); ?>
                </div>
            </div>
        </div>
    <?php endif;?>
    <?php if($this->params->get('item_show_product_filters') && !empty($productfilters)):?>
        <div class="accordion-item border-0">
            <<?php echo $headingTag; ?> class="accordion-header fs-4 lh-base" id="headingFilters">
                <button type="button" class="accordion-button collapsed" data-bs-toggle="collapse" data-bs-target="#filters" aria-expanded="false" aria-controls="filters">
                    <span class="underline-effect text-capitalize me-2 fs-6 fw-bold"><?php echo Text::_('COM_J2COMMERCE_PRODUCT_FILTERS')?></span>
                </button>
            </<?php echo $headingTag; ?>>
            <div class="accordion-collapse collapse" id="filters" aria-labelledby="headingFilters" data-bs-parent="#j2CommerceAccordion">
                <div class="accordion-body pt-4 px-1">
                    <?php foreach ($productfilters as $group) : ?>
                        <div class="mb-3">
                            <h6 class="fw-bold mb-2"><?php echo htmlspecialchars($group['group_name'], ENT_QUOTES, 'UTF-8'); ?></h6>
                            <div class="d-flex flex-wrap gap-2">
                                <?php foreach ($group['filters'] as $filter) : ?>
                                    <span class="badge bg-light text-dark border"><?php echo htmlspecialchars($filter->filter_name, ENT_QUOTES, 'UTF-8'); ?></span>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php endif;?>
    <?php echo J2CommerceHelper::plugin()->eventWithHtml('AfterRenderingTab', [$this->product, $this->context]); ?>
</div>

