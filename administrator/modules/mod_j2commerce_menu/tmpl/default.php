<?php
/**
 * @package     J2Commerce
 * @subpackage  mod_j2commerce_menu
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

$esc  = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$href = static fn (mixed $link): string => \is_string($link) && str_starts_with($link, 'index.php') ? Route::_($link) : '#';

$hideLinks = $app->getInput()->getBool('hidemainmenu');

if ($hideLinks || empty($menuItems)) {
    return;
}

// Detect active section for auto-expand
$activeSection = null;
foreach ($menuItems as $idx => $item) {
    if (!empty($item['children'])) {
        foreach ($item['children'] as $child) {
            if (($child['view'] ?? '') === $currentView) {
                $activeSection = $idx;
                break 2;
            }
        }
    }
}

$wa = $app->getDocument()->getWebAssetManager();

$wa->registerAndUseStyle(
    'mod_j2commerce_menu',
    'media/com_j2commerce/css/administrator/mod-menu.css'
);

$wa->registerAndUseScript(
    'mod_j2commerce_menu',
    'media/com_j2commerce/js/administrator/mod-menu.js',
    [],
    ['defer' => true],
    ['metismenujs']
);
?>

<div class="header-item-content header-profile">
    <button class="d-flex align-items-center ps-0 py-0 border-0 bg-transparent j2commerce-offcanvas-toggle"
            data-bs-toggle="offcanvas"
            type="button"
            title="<?php echo $esc(Text::_('COM_J2COMMERCE')); ?>">
        <div class="header-item-icon">
            <span class="fa-solid fa-cart-shopping" aria-hidden="true"></span>
        </div>
        <div class="header-item-text">
            <?php echo $esc(Text::_('COM_J2COMMERCE')); ?>
        </div>
    </button>
</div>

<div class="offcanvas offcanvas-end sidebar-wrapper j2commerce-offcanvas" tabindex="-1"
     aria-label="<?php echo $esc(Text::_('COM_J2COMMERCE')); ?>">
    <div class="offcanvas-header">
        <h5 class="offcanvas-title d-flex align-items-center gap-2">
            <span class="fa-solid fa-cart-shopping" aria-hidden="true"></span>
            <?php echo $esc(Text::_('COM_J2COMMERCE')); ?>
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="<?php echo $esc(Text::_('JCLOSE')); ?>"></button>
    </div>
    <div class="offcanvas-body p-0">
        <ul class="nav flex-column j2c-nav j2commerce-nav">
            <?php foreach ($menuItems as $idx => $item) : ?>
                <?php if (!empty($item['children'])) : ?>
                    <?php $isExpanded = ($activeSection === $idx); ?>
                    <li class="item item-level-1 parent<?php echo $isExpanded ? ' mm-active' : ''; ?>">
                        <a class="has-arrow" href="#">
                            <?php if (!empty($item['icon'])) : ?>
                                <span class="<?php echo $esc($item['icon']); ?> fa-fw" aria-hidden="true"></span>
                            <?php endif; ?>
                            <span class="sidebar-item-title"><?php echo $esc(Text::_($item['title'])); ?></span>
                        </a>
                        <ul class="collapse-level-1 mm-collapse">
                            <?php foreach ($item['children'] as $child) : ?>
                                <?php $isActive = (($child['view'] ?? '') === $currentView); ?>
                                <li class="item item-level-2">
                                    <a class="no-dropdown<?php echo $isActive ? ' mm-active' : ''; ?>"
                                       href="<?php echo $href($child['link']); ?>">
                                        <?php if (!empty($child['icon'])) : ?>
                                            <span class="<?php echo $esc($child['icon']); ?> fa-fw" aria-hidden="true"></span>
                                        <?php endif; ?>
                                        <span class="sidebar-item-title"><?php echo $esc(Text::_($child['title'])); ?></span>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </li>
                <?php else : ?>
                    <?php $isActive = (($item['view'] ?? '') === $currentView); ?>
                    <li class="item item-level-1">
                        <a class="no-dropdown<?php echo $isActive ? ' mm-active' : ''; ?>"
                           href="<?php echo $href($item['link']); ?>">
                            <?php if (!empty($item['icon'])) : ?>
                                <span class="<?php echo $esc($item['icon']); ?> fa-fw" aria-hidden="true"></span>
                            <?php endif; ?>
                            <span class="sidebar-item-title"><?php echo $esc(Text::_($item['title'])); ?></span>
                        </a>
                    </li>
                <?php endif; ?>
            <?php endforeach; ?>
        </ul>
    </div>
</div>
