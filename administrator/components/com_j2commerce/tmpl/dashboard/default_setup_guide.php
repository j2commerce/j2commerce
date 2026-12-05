<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

?>
<div class="offcanvas offcanvas-end sidebar-wrapper" tabindex="-1" id="j2commerce-setup-guide"
     aria-labelledby="j2commerce-setup-guide-label" style="width: 400px;" data-bs-theme="dark">
    <div class="offcanvas-header">
        <button type="button" class="btn btn-sm btn-link p-0 me-2 d-none" data-setup-back
                aria-label="<?php echo Text::_('COM_J2COMMERCE_SETUP_GUIDE_BACK'); ?>">
            <span class="icon-chevron-left" aria-hidden="true"></span>
        </button>
        <h2 class="offcanvas-title d-flex align-items-center gap-2 fs-5" id="j2commerce-setup-guide-label">
            <span class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></span>
            <?php echo Text::_('COM_J2COMMERCE_SETUP_GUIDE'); ?>
        </h2>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="<?php echo Text::_('JCLOSE'); ?>"></button>
    </div>
    <div class="offcanvas-body p-0">
        <div class="setup-guide-container small">
            <!-- Progress bar -->
            <div class="setup-progress px-3 py-3 border-bottom">
                <div class="d-flex justify-content-between mb-1">
                    <small class="setup-progress-label"></small>
                    <small class="setup-progress-count"></small>
                </div>
                <div class="setup-progress-bar rounded-1">
                    <div class="setup-progress-fill rounded-1" style="width: 0%"></div>
                </div>
            </div>
            <?php if (!$this->wizardDisabled && $this->getCurrentUser()->authorise('core.admin', 'com_j2commerce')) : ?>
            <!-- Re-run onboarding link -->
            <div class="px-3 py-2 border-bottom">
                <form action="<?php echo Route::_('index.php?option=com_j2commerce&task=onboarding.rerun'); ?>" method="post">
                    <button type="submit" class="btn btn-sm btn-outline-light w-100">
                        <span class="fa-solid fa-wand-magic-sparkles me-1" aria-hidden="true"></span>
                        <?php echo Text::_('COM_J2COMMERCE_SETUP_GUIDE_RUN_ONBOARDING'); ?>
                    </button>
                    <?php echo HTMLHelper::_('form.token'); ?>
                </form>
            </div>
            <?php endif; ?>
            <!-- Loading spinner (shown while fetching) -->
            <div class="setup-loading text-center py-5">
                <div class="spinner-border text-secondary" role="status">
                    <span class="visually-hidden"><?php echo Text::_('COM_J2COMMERCE_LOADING'); ?></span>
                </div>
            </div>
            <!-- Check groups container (AJAX-loaded) -->
            <div class="setup-groups-list d-none"></div>
            <!-- Detail view container (hidden initially) -->
            <div class="setup-detail-view d-none px-3 py-3"></div>
        </div>
    </div>
</div>
