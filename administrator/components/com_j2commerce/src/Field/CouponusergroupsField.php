<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Administrator\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Form\Field\UsergrouplistField;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;

/**
 * User group list for a coupon restriction, which also lists stored groups that no longer exist.
 *
 * @since  6.7.0
 */
class CouponusergroupsField extends UsergrouplistField
{
    protected $type = 'Couponusergroups';

    /**
     * Method to get the options to populate the list.
     *
     * @return  object[]  The field option objects.
     *
     * @since   6.7.0
     */
    protected function getOptions()
    {
        $options = parent::getOptions();

        // A stored group that has since been deleted stays listed, so that saving the form keeps the selection.
        $selected = \is_array($this->value) ? $this->value : explode(',', (string) $this->value);
        $selected = array_unique(array_filter(array_map('intval', $selected), static fn (int $id): bool => $id > 0));
        $listed   = array_map(static fn (object $option): int => (int) $option->value, $options);

        foreach (array_diff($selected, $listed) as $id) {
            $options[] = HTMLHelper::_('select.option', (string) $id, Text::sprintf('COM_J2COMMERCE_COUPON_USERGROUP_DELETED', $id));
        }

        return $options;
    }
}
