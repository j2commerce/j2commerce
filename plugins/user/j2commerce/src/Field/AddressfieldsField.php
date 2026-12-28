<?php

/**
 * @package     J2Commerce
 * @subpackage  plg_user_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\User\J2Commerce\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Form\Form;
use Joomla\CMS\Form\FormField;

/** Prints the prepared address markup as is; a note field would pass it through Text::_(). */
final class AddressfieldsField extends FormField
{
    protected $type = 'Addressfields';

    protected $hiddenLabel = true;

    /** @var \WeakMap<Form, string>|null */
    private static ?\WeakMap $markup = null;

    public static function setMarkup(Form $form, string $html): void
    {
        self::$markup ??= new \WeakMap();
        self::$markup[$form] = $html;
    }

    protected function getLabel(): string
    {
        return '';
    }

    protected function getInput(): string
    {
        return self::$markup[$this->form] ?? '';
    }
}
