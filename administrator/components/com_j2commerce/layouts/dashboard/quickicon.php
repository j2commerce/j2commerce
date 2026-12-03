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

use J2Commerce\Component\J2commerce\Administrator\Helper\J2htmlHelper;
use Joomla\CMS\Language\Text;

// Plugins also render this layout directly, so the link check runs here as well as in the view.
foreach (['link', 'linkadd', 'ajaxurl'] as $key) {
    if (isset($displayData[$key])) {
        $displayData[$key] = J2htmlHelper::allowedLink((string) $displayData[$key]);

        if ($displayData[$key] === '') {
            unset($displayData[$key]);
        }
    }
}

if (!isset($displayData['link'])) {
    return;
}

$id      = empty($displayData['id']) ? '' : (' id="' . $this->escape($displayData['id']) . '"');
$target  = empty($displayData['target']) ? '' : (' target="' . $this->escape($displayData['target']) . '"');

// Plugin links may come from Route::_(), which already encodes &, so never double-encode.
$escapeUrl = static fn ($url): string => htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8', false);

$dataUrl = isset($displayData['ajaxurl']) ? 'data-url="' . $escapeUrl($displayData['ajaxurl']) . '"' : '';

// The title for the link (a11y)
$title = empty($displayData['title']) ? '' : (' title="' . $this->escape($displayData['title']) . '"');

// The information. Escaped: plugins pass an admin-entered label straight through here.
$text = empty($displayData['text']) ? '' : ('<span class="j-links-link">' . $this->escape($displayData['text']) . '</span>');

// Make the class string
$class = empty($displayData['class']) ? '' : (' class="alert-' . $this->escape($displayData['class']) . '"');

?>
<?php // If it is a button with two links: make it a list
if (isset($displayData['linkadd'])) : ?>
<li class="quickicon-group">
    <ul class="list-unstyled d-flex w-100">
        <li class="quickicon border-0">
            <?php else : ?>
        <li class="quickicon quickicon-single border-0">
            <?php endif; ?>

            <a <?php echo $id . $class; ?> href="<?php echo $escapeUrl($displayData['link']); ?>"<?php echo $target . $title; ?>>
                <div class="quickicon-info">
                    <?php if (isset($displayData['image'])) : ?>
                        <div class="quickicon-icon">
                            <div class="<?php echo $this->escape($displayData['image']); ?>" aria-hidden="true"></div>
                        </div>
                    <?php endif; ?>
                    <?php if (isset($displayData['ajaxurl'])) : ?>
                        <div class="quickicon-amount" <?php echo $dataUrl ?> aria-hidden="true">
                            <span class="icon-spinner" aria-hidden="true"></span>
                        </div>
                        <div class="quickicon-sr-desc visually-hidden"></div>
                    <?php endif; ?>
                </div>
                <?php // Name indicates the component
                if (isset($displayData['name'])) : ?>
                    <div class="quickicon-name d-flex align-items-end" <?php echo isset($displayData['ajaxurl']) ? ' aria-hidden="true"' : ''; ?>>
                        <?php echo htmlspecialchars(Text::_($displayData['name']), ENT_QUOTES, 'UTF-8', false); ?>
                        <?php if (!empty($displayData['badge'])) : ?>
                            <span class="<?php echo J2htmlHelper::badgeClass('badge text-bg-' . $this->escape($displayData['class'] ?? 'secondary')); ?> ms-2"><?php echo $this->escape($displayData['badge']); ?></span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <?php // Information or action from plugins
                if (isset($displayData['text'])) : ?>
                    <div class="quickicon-name d-flex align-items-center">
                        <?php echo $text; ?>
                        <?php if (!empty($displayData['badge'])) : ?>
                            <span class="<?php echo J2htmlHelper::badgeClass('badge text-bg-' . $this->escape($displayData['class'] ?? 'secondary')); ?> ms-2"><?php echo $this->escape($displayData['badge']); ?></span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </a>
        </li>
        <?php // Add the link to the edit-form
        if (isset($displayData['linkadd'])) : ?>
        <li class="quickicon-linkadd j-links-link d-flex">
            <a class="d-flex" href="<?php echo $escapeUrl($displayData['linkadd']); ?>" title="<?php echo $this->escape(Text::_($displayData['name'] . '_ADD')); ?>">
                <span class="icon-plus" aria-hidden="true"></span>
            </a>
        </li>
    </ul>
</li>
<?php endif; ?>
