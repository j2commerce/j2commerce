<?php
/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

defined('_JEXEC') or die;

use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2htmlHelper;
use Joomla\CMS\Filter\InputFilter;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Registry\Registry;

/** @var \J2Commerce\Component\J2commerce\Administrator\View\Reports\HtmlView $this */

J2CommerceHelper::strapper()->addCSS();

$wa = $this->getDocument()->getWebAssetManager();
$wa->useScript('table.columns')
    ->useScript('multiselect')
    ->useScript('core');

$style = '#reportList .j2commerce-report-image {width: 140px;}';
$wa->addInlineStyle($style, [], []);

$user      = $this->getCurrentUser();
$userId    = $user->id;
$listOrder = $this->escape($this->state->get('list.ordering'));
$listDirn  = $this->escape($this->state->get('list.direction'));
$saveOrder = $listOrder == 'a.ordering';

if ($saveOrder && !empty($this->items)) {
    $saveOrderingUrl = 'index.php?option=com_j2commerce&task=reports.saveOrderAjax&tmpl=component&' . Session::getFormToken() . '=1';
    HTMLHelper::_('draggablelist.draggable');
}

HTMLHelper::_('bootstrap.tooltip', '[data-bs-toggle="tooltip"]', ['placement' => 'top']);
// Rows link to com_plugins, which requires core.manage to reach and core.edit to open the form.
$canEditPlugin = $user->authorise('core.manage', 'com_plugins') && $user->authorise('core.edit', 'com_plugins');

?>

<?php echo $this->navbar; ?>


<form action="<?php echo Route::_('index.php?option=com_j2commerce&view=reports'); ?>" method="post" name="adminForm" id="adminForm">
    <div class="row">
        <div class="col-md-12">
            <div id="j-main-container" class="j-main-container">
                <?php echo LayoutHelper::render('joomla.searchtools.default', ['view' => $this]); ?>

                <?php if (empty($this->items)) : ?>
                    <div class="alert alert-info">
                        <span class="fa fa-info-circle" aria-hidden="true"></span><span class="visually-hidden"><?php echo Text::_('INFO'); ?></span>
                        <?php echo Text::_('JGLOBAL_NO_MATCHING_RESULTS'); ?>
                    </div>
                <?php else : ?>
                    <table class="table align-middle" id="reportList">
                        <caption class="visually-hidden">
                            <?php echo Text::_('COM_J2COMMERCE_REPORTS_TABLE_CAPTION'); ?>,
                            <span id="orderedBy"><?php echo Text::_('JGLOBAL_SORTED_BY'); ?> </span>,
                            <span id="filteredBy"><?php echo Text::_('JGLOBAL_FILTERED_BY'); ?></span>
                        </caption>
                        <thead>
                            <tr>
                                <td style="width:1%" class="text-center">
                                    <?php echo HTMLHelper::_('grid.checkall'); ?>
                                </td>
                                <th scope="col" style="width:1%" class="text-center d-none d-md-table-cell">
                                    <?php echo HTMLHelper::_('searchtools.sort', '', 'a.ordering', $listDirn, $listOrder, null, 'asc', 'JGRID_HEADING_ORDERING', 'icon-sort'); ?>
                                </th>
                                <th scope="col" style="width:1%" class="text-center">
                                    <?php echo HTMLHelper::_('searchtools.sort', 'JSTATUS', 'a.enabled', $listDirn, $listOrder); ?>
                                </th>
                                <th scope="col">
                                    <?php echo HTMLHelper::_('searchtools.sort', 'COM_J2COMMERCE_REPORT_NAME', 'a.name', $listDirn, $listOrder); ?>
                                </th>
                                <th scope="col" style="width:8%" class="text-center">
                                    <?php echo Text::_('COM_J2COMMERCE_REPORT_VIEW'); ?>
                                </th>
                                <th scope="col" style="width:10%" class="d-none d-md-table-cell">
                                    <?php echo Text::_('COM_J2COMMERCE_REPORT_VERSION'); ?>
                                </th>
                                <th scope="col" style="width:5%" class="d-none d-md-table-cell">
                                    <?php echo HTMLHelper::_('searchtools.sort', 'JGRID_HEADING_ID', 'a.extension_id', $listDirn, $listOrder); ?>
                                </th>
                            </tr>
                        </thead>
                        <tbody <?php if ($saveOrder) : ?> class="js-draggable" data-url="<?php echo $saveOrderingUrl; ?>" data-direction="<?php echo strtolower($listDirn); ?>" data-nested="true"<?php endif; ?>>
                        <?php $returnUrl = base64_encode('index.php?option=com_j2commerce&view=reports'); ?>
                        <?php foreach ($this->items as $i => $item) :
                            $ordering   = ($listOrder == 'a.ordering');
                            $canCheckin = $user->authorise('core.manage', 'com_checkin') || $item->checked_out == $userId || is_null($item->checked_out);
                            $canChange  = $user->authorise('core.edit.state', 'com_j2commerce.report.' . $item->extension_id) && $canCheckin;

                            // Check for report image
                            $imageExtensions = ['jpg', 'png', 'webp', 'gif'];
                            $imagePath = '';

                            foreach ($imageExtensions as $extension) {
                                $path = JPATH_SITE . '/media/plg_j2commerce_'.$item->element.'/images/' . $item->element . '.' . $extension;
                                if (file_exists($path)) {
                                    $imagePath = Uri::root(true) . '/media/plg_j2commerce_' . $item->element . '/images/' . $item->element . '.' . $extension;
                                    break;
                                }
                            }

                            // Fallback to j2commerce plugin folder
                            if (!$imagePath) {
                                foreach ($imageExtensions as $extension) {
                                    $path = JPATH_SITE . '/plugins/j2commerce/' . $item->element . '/images/' . $item->element . '.' . $extension;
                                    if (file_exists($path)) {
                                        $imagePath = Uri::root(true) . '/plugins/j2commerce/' . $item->element . '/images/' . $item->element . '.' . $extension;
                                        break;
                                    }
                                }
                            }

                            // Fallback to default plugin image
                            if (!$imagePath) {
                                $imagePath = Uri::root(true) . '/media/com_j2commerce/images/default_app_j2commerce.webp';
                            }

                            $params = new Registry($item->manifest_cache);
                            $desc = InputFilter::getInstance([], [], InputFilter::ONLY_BLOCK_DEFINED_TAGS, InputFilter::ONLY_BLOCK_DEFINED_ATTRIBUTES)->clean(Text::_($params->get('description', '')), 'html');
                            $version = $item->version ?: 'N/A';
                            ?>
                            <tr class="row<?php echo $i % 2; ?><?php echo !$item->files_exist ? ' table-warning' : ''; ?>" data-draggable-group="none">
                                <td class="text-center">
                                    <?php echo HTMLHelper::_('grid.id', $i, $item->extension_id, false, 'cid', 'cb', Text::_($item->name)); ?>
                                </td>
                                <td class="order text-center d-none d-md-table-cell">
                                    <?php
                                    $iconClass = '';
                                    if (!$canChange) {
                                        $iconClass = ' inactive';
                                    } elseif (!$saveOrder) {
                                        $iconClass = ' inactive" title="' . Text::_('JORDERINGDISABLED');
                                    }
                                    ?>
                                    <span class="sortable-handler<?php echo $iconClass; ?>">
                                        <span class="icon-ellipsis-v" aria-hidden="true"></span>
                                    </span>
                                    <?php if ($canChange && $saveOrder) : ?>
                                        <input type="text" name="order[]" size="5" value="<?php echo $item->ordering; ?>" class="width-20 text-area-order hidden" />
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php
                                    $options = [
                                        'task_prefix' => 'reports.',
                                        'disabled' => !$canChange,
                                        'id' => 'state-' . $item->extension_id
                                    ];
                                    echo (new \Joomla\CMS\Button\PublishedButton())->render((int) $item->enabled, $i, $options);
                                    ?>
                                </td>
                                <th scope="row">
                                    <div class="d-block d-lg-flex">
                                        <div class="flex-shrink-0">
                                            <?php if ($canEditPlugin) : ?>
                                                <a href="<?php echo Route::_('index.php?option=com_plugins&task=plugin.edit&extension_id=' . $item->extension_id . '&return=' . $returnUrl); ?>" class="d-none d-lg-inline-block d-md-block">
                                            <?php else : ?>
                                                <span class="d-none d-lg-inline-block d-md-block">
                                            <?php endif; ?>
                                                <img src="<?php echo $this->escape($imagePath); ?>" class="img-fluid j2commerce-report-image" alt="<?php echo $this->escape(Text::_($item->name)); ?>"/>
                                            <?php if ($canEditPlugin) : ?>
                                                </a>
                                            <?php else : ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="flex-grow-1 ms-lg-3 mt-0 mt-lg-0">
                                            <div>
                                                <?php if (!empty($item->checked_out)) : ?>
                                                    <?php echo J2htmlHelper::checkedOut($i, $item->editor, $item->checked_out_time, 'reports.', $canCheckin); ?>
                                                <?php endif; ?>
                                                <?php if ($canEditPlugin) : ?>
                                                    <a href="<?php echo Route::_('index.php?option=com_plugins&task=plugin.edit&extension_id=' . $item->extension_id . '&return=' . $returnUrl); ?>">
                                                        <?php echo $this->escape(Text::_($item->name)); ?>
                                                    </a>
                                                <?php else : ?>
                                                    <span><?php echo $this->escape(Text::_($item->name)); ?></span>
                                                <?php endif; ?>
                                            </div>
                                            <?php if ($desc) : ?>
                                                <div class="small d-none d-md-block"><?php echo $desc; ?></div>
                                            <?php endif; ?>
                                            <?php if (!$item->files_exist) : ?>
                                                <div class="small text-danger">
                                                    <span class="icon-warning" aria-hidden="true"></span>
                                                    <?php echo Text::_('COM_J2COMMERCE_REPORT_FILES_MISSING'); ?>
                                                </div>
                                            <?php endif; ?>
                                            <div class="small d-block d-md-none"><b><?php echo Text::_('COM_J2COMMERCE_REPORT_VERSION'); ?>:</b> <?php echo $this->escape($version); ?></div>
                                        </div>
                                    </div>
                                </th>
                                <td class="text-center">
                                    <?php if ($item->enabled && $item->files_exist) : ?>
                                        <a href="<?php echo Route::_('index.php?option=com_j2commerce&view=reports&task=reports.view&id=' . $item->extension_id); ?>" class="btn btn-sm btn-primary" title="<?php echo Text::_('COM_J2COMMERCE_REPORT_VIEW'); ?>">
                                            <span class="icon-eye" aria-hidden="true"></span>
                                            <?php echo Text::_('COM_J2COMMERCE_REPORT_VIEW'); ?>
                                        </a>
                                    <?php else : ?>
                                        <span class="text-body-secondary">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="d-none d-md-table-cell">
                                    <?php echo $this->escape($version); ?>
                                </td>
                                <td class="d-none d-md-table-cell">
                                    <?php echo $item->extension_id; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>

                    <?php // Load the pagination. ?>
                    <?php echo $this->pagination->getListFooter(); ?>

                <?php endif; ?>

                <input type="hidden" name="task" value="" />
                <input type="hidden" name="boxchecked" value="0" />
                <?php echo HTMLHelper::_('form.token'); ?>
            </div>
        </div>
    </div>
</form>

<?php echo $this->reportCards; ?>

<?php echo $this->footer ?? ''; ?>
