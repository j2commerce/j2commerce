<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace J2Commerce\Component\J2commerce\Administrator\Table;

\defined('_JEXEC') or die;

use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

/**
 * Option Table
 *
 * @since  6.0.0
 */
class OptionTable extends Table
{
    /**
     * Constructor
     *
     * @param   DatabaseDriver  $db  Database connector object
     *
     * @since  6.0.0
     */
    public function __construct(DatabaseDriver $db)
    {
        $this->typeAlias = 'com_j2commerce.option';

        // Set up the table for publish/unpublish functionality
        $this->_columnAlias = ['published' => 'enabled'];

        parent::__construct('#__j2commerce_options', 'j2commerce_option_id', $db);
    }

    /**
     * Method to bind an associative array or object to the Table instance.
     *
     * @param   array|object  $src     An associative array or object to bind to the Table instance.
     * @param   array|string  $ignore  An optional array or space separated list of properties to ignore while binding.
     *
     * @return  boolean  True on success.
     *
     * @since  6.0.0
     */
    public function bind($src, $ignore = [])
    {
        if (\is_array($src)) {
            // Handle complex array fields that need JSON conversion
            $complexFields = ['option_params', 'option_values'];

            foreach ($complexFields as $field) {
                if (isset($src[$field]) && \is_array($src[$field])) {
                    // Use Registry to handle complex data structure
                    $registry    = new Registry($src[$field]);
                    $src[$field] = $registry->toString();
                } elseif (isset($src[$field]) && \is_string($src[$field]) && $src[$field] !== '') {
                    // A value encoded more than once parses cleanly but decodes to a string,
                    // so peel those layers before validating - otherwise check() rejects a row
                    // that only needs normalising, and the merchant cannot save it at all.
                    $src[$field] = J2CommerceHelper::platform()->getRegistry($src[$field])->toString();

                    if (!$this->isValidJson($src[$field])) {
                        $src[$field] = '{}';
                    }
                }
            }
        }

        return parent::bind($src, $ignore);
    }

    /**
     * Method to perform sanity checks on the Table instance properties to ensure
     * they are safe to store in the database.
     *
     * @return  boolean  True if the instance is sane and able to be stored in the database.
     *
     * @since  6.0.0
     */
    public function check()
    {
        try {
            parent::check();
        } catch (\Exception $e) {
            Log::add('OptionTable: ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');

            throw new \Exception(Text::_('JERROR_AN_ERROR_HAS_OCCURRED'));
        }

        // Check required fields
        if (empty($this->option_name)) {
            throw new \Exception(Text::_('COM_J2COMMERCE_OPTION_ERROR_NAME_REQUIRED'));
        }

        if (empty($this->type)) {
            throw new \Exception(Text::_('COM_J2COMMERCE_OPTION_ERROR_TYPE_REQUIRED'));
        }

        // Generate unique name if not provided
        if (empty($this->option_unique_name)) {
            $this->option_unique_name = $this->generateUniqueAlias($this->option_name);
        }

        // Validate unique name uniqueness
        if (!$this->validateUniqueAlias($this->option_unique_name)) {
            throw new \Exception(Text::_('COM_J2COMMERCE_OPTION_ERROR_UNIQUE_NAME_EXISTS'));
        }

        // Validate type against the registered option types (core + plugin-provided via onJ2CommerceGetOptionTypes).
        $optionModel  = Factory::getApplication()
            ->bootComponent('com_j2commerce')
            ->getMVCFactory()
            ->createModel('Option', 'Administrator', ['ignore_request' => true]);
        $allowedTypes = $optionModel ? array_keys($optionModel->getOptionTypes()) : [];

        if (!\in_array($this->type, $allowedTypes, true)) {
            throw new \Exception(Text::_('COM_J2COMMERCE_OPTION_ERROR_INVALID_TYPE'));
        }

        // Ensure option_params is valid JSON if provided
        if (!empty($this->option_params)) {
            if (!$this->isValidJson($this->option_params)) {
                throw new \Exception(Text::_('COM_J2COMMERCE_OPTION_ERROR_INVALID_PARAMS'));
            }
        } else {
            $this->option_params = '{}';
        }

        return true;
    }

    /**
     * Method to store a row in the database from the Table instance properties.
     *
     * @param   boolean  $updateNulls  True to update fields even if they are null.
     *
     * @return  boolean  True on success.
     *
     * @since  6.0.0
     */
    public function store($updateNulls = true)
    {
        $date = Factory::getDate()->toSql();
        $user = Factory::getApplication()->getIdentity();

        if (!(int) $this->j2commerce_option_id) {
            if (empty($this->created_on) || $this->created_on === '0000-00-00 00:00:00') {
                $this->created_on = $date;
            }

            if (empty($this->created_by)) {
                $this->created_by = (int) $user->id;
            }

            // Set default enabled value for new records
            if (!isset($this->enabled)) {
                $this->enabled = 1;
            }

            // Set default ordering value for new records
            if (!isset($this->ordering)) {
                $this->ordering = $this->getNextOrder();
            }
        }

        $this->modified_on = $date;
        $this->modified_by = (int) $user->id;

        // Ensure option_params is set
        if (!isset($this->option_params) || $this->option_params === '') {
            $this->option_params = '{}';
        }

        return parent::store($updateNulls);
    }

    /**
     * Method to delete a row from the database table.
     *
     * @param   mixed  $pk  An optional primary key value to delete.
     *
     * @return  boolean  True on success.
     *
     * @since  6.0.0
     */
    public function delete($pk = null)
    {
        // Load the record to get the option_id before deleting
        if ($pk) {
            $this->load($pk);
        }

        $optionId = (int) ($this->j2commerce_option_id ?? 0);

        if ($optionId > 0) {
            $db = $this->getDbo();

            // Two-step: select the intermediate ids, then delete by them. A shortcut join here
            // is the defect fixed in #2059.
            $productoptionIds = array_map('intval', (array) $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName('j2commerce_productoption_id'))
                    ->from($db->quoteName('#__j2commerce_product_options'))
                    ->where($db->quoteName('option_id') . ' = :option_id')
                    ->bind(':option_id', $optionId, ParameterType::INTEGER)
            )->loadColumn());

            if ($productoptionIds !== []) {
                $db->setQuery(
                    $db->getQuery(true)
                        ->delete($db->quoteName('#__j2commerce_product_optionvalues'))
                        ->whereIn($db->quoteName('productoption_id'), $productoptionIds)
                )->execute();

                $db->setQuery(
                    $db->getQuery(true)
                        ->delete($db->quoteName('#__j2commerce_product_options'))
                        ->whereIn($db->quoteName('j2commerce_productoption_id'), $productoptionIds)
                )->execute();
            }

            $db->setQuery(
                $db->getQuery(true)
                    ->delete($db->quoteName('#__j2commerce_optionvalues'))
                    ->where($db->quoteName('option_id') . ' = :option_id')
                    ->bind(':option_id', $optionId, ParameterType::INTEGER)
            )->execute();
        }

        return parent::delete($pk);
    }

    /**
     * Generate a unique alias from a name
     *
     * @param   string  $name  The name to generate alias from
     *
     * @return  string  The generated alias
     *
     * @since  6.0.0
     */
    protected function generateUniqueAlias($name)
    {
        // Convert to lowercase and replace spaces/special chars with underscores
        $alias = preg_replace('/[^a-z0-9_]/i', '_', strtolower(trim($name)));
        $alias = preg_replace('/_+/', '_', $alias);
        $alias = trim($alias, '_');

        // Ensure it's not empty
        if (empty($alias)) {
            $alias = 'option_' . time();
        }

        // Make it unique by adding a number if necessary
        $originalAlias = $alias;
        $counter       = 1;

        while (!$this->validateUniqueAlias($alias)) {
            $alias = $originalAlias . '_' . $counter;
            $counter++;

            // Prevent infinite loop
            if ($counter > 100) {
                $alias = 'option_' . time() . '_' . rand(1, 999);
                break;
            }
        }

        return $alias;
    }

    /**
     * Validate that the unique alias is actually unique
     *
     * @param   string  $alias  The alias to validate
     *
     * @return  boolean  True if unique, false otherwise
     *
     * @since  6.0.0
     */
    protected function validateUniqueAlias($alias)
    {
        $db    = $this->getDbo();
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_options'))
            ->where($db->quoteName('option_unique_name') . ' = :alias')
            ->bind(':alias', $alias, ParameterType::STRING);

        // If this is an update, exclude the current record
        if ($this->j2commerce_option_id > 0) {
            $query->where($db->quoteName('j2commerce_option_id') . ' != :id')
                ->bind(':id', $this->j2commerce_option_id, ParameterType::INTEGER);
        }

        $db->setQuery($query);

        try {
            $count = (int) $db->loadResult();
            return $count === 0;
        } catch (\RuntimeException $e) {
            return false;
        }
    }

    /**
     * Check that a string decodes to a JSON object or array.
     *
     * Parseability alone is not enough: a doubly-encoded value such as
     * "{\"a\":1}" parses cleanly but decodes to a string, which then yields an
     * empty Registry and silently loses every key. Requiring a structured
     * result is what stops that shape being written back on re-save.
     *
     * @param   string  $string  The string to check
     *
     * @return  boolean
     *
     * @since  6.0.0
     */
    protected function isValidJson($string)
    {
        $decoded = json_decode($string, true);

        return json_last_error() === JSON_ERROR_NONE && \is_array($decoded);
    }

    /**
     * Method to get the next ordering value in the sequence.
     *
     * @param   string  $where  An optional WHERE clause to add to the query.
     *
     * @return  integer  The next ordering value.
     *
     * @since  6.0.0
     */
    public function getNextOrder($where = '')
    {
        // Get the database
        $db = $this->getDbo();

        // Build the query
        $query = $db->getQuery(true)
            ->select('MAX(' . $db->quoteName('ordering') . ')')
            ->from($db->quoteName('#__j2commerce_options'));

        if ($where) {
            $query->where($where);
        }

        $db->setQuery($query);
        $max = (int) $db->loadResult();

        return $max + 1;
    }
}
