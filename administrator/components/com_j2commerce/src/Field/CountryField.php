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

use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\ListField;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;

/**
 * Country field - provides a dropdown of enabled countries from the database.
 * The saved country is listed even when it is disabled, so saving the form keeps it.
 *
 * @since  6.0.7
 */
class CountryField extends ListField
{
    protected $type = 'Country';

    public function getOptions(): array
    {
        $options  = parent::getOptions();
        $savedIds = array_values(array_filter(array_map('intval', (array) $this->value), static fn (int $id): bool => $id > 0));

        try {
            $db = Factory::getContainer()->get(DatabaseInterface::class);

            $query = $db->getQuery(true)
                ->select([
                    $db->quoteName('j2commerce_country_id', 'value'),
                    $db->quoteName('country_name', 'text'),
                ])
                ->from($db->quoteName('#__j2commerce_countries'))
                ->order($db->quoteName('country_name') . ' ASC');

            $visible = $db->quoteName('enabled') . ' = 1';

            if ($savedIds) {
                $visible = '(' . $visible . ' OR ' . $db->quoteName('j2commerce_country_id')
                    . ' IN (' . implode(',', $query->bindArray($savedIds)) . '))';
            }

            $query->where($visible);

            $db->setQuery($query);
            $countries = $db->loadObjectList();

            if ($countries) {
                foreach ($countries as $country) {
                    $options[] = HTMLHelper::_('select.option', $country->value, $country->text);
                }
            }
        } catch (\Exception $e) {
            Log::add('Failed to load countries: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            Factory::getApplication()->enqueueMessage(
                Text::sprintf('COM_J2COMMERCE_ERROR_LOADING_COUNTRIES', Text::_('JERROR_AN_ERROR_HAS_OCCURRED')),
                'error'
            );
        }

        return $options;
    }
}
