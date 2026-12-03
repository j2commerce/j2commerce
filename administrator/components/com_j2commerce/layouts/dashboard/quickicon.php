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
use Joomla\CMS\Factory;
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

// Labels may be a language key or an admin-entered label; translateKey() keeps free text intact.
$label = static fn ($value): string => htmlspecialchars(J2htmlHelper::translateKey((string) $value), ENT_QUOTES, 'UTF-8', false);

// The information. Escaped: plugins pass an admin-entered label straight through here.
$text = empty($displayData['text']) ? '' : ('<span class="j-links-link">' . $label($displayData['text']) . '</span>');

// Make the class string
$class = empty($displayData['class']) ? '' : (' class="alert-' . $this->escape($displayData['class']) . '"');

// The counter hides the visible label blocks from screen readers. Core's quickicon script fills
// this description; until it does, or if the request fails, it repeats everything those blocks show.
$srLabel = '';

if (isset($displayData['ajaxurl'])) {
    $srLabel = implode(' ', array_filter([
        isset($displayData['name']) ? $label($displayData['name']) : '',
        isset($displayData['text']) ? $label($displayData['text']) : '',
        empty($displayData['badge']) ? '' : $this->escape($displayData['badge']),
    ]));
    Factory::getApplication()->getDocument()->getWebAssetManager()->useScript('core')
        ->registerAndUseScript('mod_quickicon', 'mod_quickicon/quickicon.min.js', ['relative' => true, 'version' => 'auto'], ['type' => 'module']);
}

$hideLabel = isset($displayData['ajaxurl']) ? ' aria-hidden="true"' : '';

// The dashboard script writes the ajaxUrl count into this badge and recolours the -wrap tile.
// The badge sits outside the label blocks whenever those are hidden, so its count is still read.
$ajaxBadge = '';
$wrapId    = '';

if (!empty($displayData['ajaxUrl']) && !empty($displayData['id'])) {
    $ajaxBadge = '<span id="' . $this->escape($displayData['id']) . '-badge" class="' . J2htmlHelper::badgeClass('badge text-bg-secondary') . ' ms-2"></span>';
    $wrapId    = ' id="' . $this->escape($displayData['id']) . '-wrap"';
}

$labelBadge = $hideLabel === '' ? $ajaxBadge : '';

// The add link has only an icon, so it needs a translated name: the tile's <key>_ADD string when
// it exists, core's "Create" otherwise, never a raw language key.
$addKey   = (string) ($displayData['name'] ?? $displayData['text'] ?? '') . '_ADD';
$addLabel = Factory::getApplication()->getLanguage()->hasKey($addKey) ? Text::_($addKey) : Text::_('JACTION_CREATE');

?>
<?php // If it is a button with two links: make it a list
if (isset($displayData['linkadd'])) : ?>
<li class="quickicon-group"<?php echo $wrapId; ?>>
    <ul class="list-unstyled d-flex w-100">
        <li class="quickicon border-0">
            <?php else : ?>
        <li class="quickicon quickicon-single border-0"<?php echo $wrapId; ?>>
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
                        <div class="quickicon-sr-desc visually-hidden"><?php echo $srLabel; ?></div>
                        <?php echo $ajaxBadge; ?>
                    <?php endif; ?>
                </div>
                <?php // Name indicates the component
                if (isset($displayData['name'])) : ?>
                    <div class="quickicon-name d-flex align-items-end"<?php echo $hideLabel; ?>>
                        <?php echo $label($displayData['name']); ?>
                        <?php if (!empty($displayData['badge'])) : ?>
                            <span class="<?php echo J2htmlHelper::badgeClass('badge text-bg-' . $this->escape($displayData['class'] ?? 'secondary')); ?> ms-2"><?php echo $this->escape($displayData['badge']); ?></span>
                        <?php endif; ?>
                        <?php echo $labelBadge; ?>
                    </div>
                <?php endif; ?>
                <?php // Information or action from plugins
                if (isset($displayData['text'])) : ?>
                    <div class="quickicon-name d-flex align-items-center"<?php echo $hideLabel; ?>>
                        <?php echo $text; ?>
                        <?php if (!empty($displayData['badge'])) : ?>
                            <span class="<?php echo J2htmlHelper::badgeClass('badge text-bg-' . $this->escape($displayData['class'] ?? 'secondary')); ?> ms-2"><?php echo $this->escape($displayData['badge']); ?></span>
                        <?php endif; ?>
                        <?php echo isset($displayData['name']) ? '' : $labelBadge; ?>
                    </div>
                <?php endif; ?>
            </a>
        </li>
        <?php // Add the link to the edit-form
        if (isset($displayData['linkadd'])) : ?>
        <li class="quickicon-linkadd j-links-link d-flex">
            <a class="d-flex" href="<?php echo $escapeUrl($displayData['linkadd']); ?>" title="<?php echo $this->escape($addLabel); ?>">
                <span class="icon-plus" aria-hidden="true"></span>
                <span class="visually-hidden"><?php echo $this->escape($addLabel); ?></span>
            </a>
        </li>
    </ul>
</li>
<?php endif; ?>
