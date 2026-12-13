<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Administrator\Table;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\ParameterType;

/**
 * Voucher table class.
 *
 * @since  6.0.6
 */
class VoucherTable extends Table
{
    use ReportsCaughtExceptionTrait;

    public function __construct(DatabaseDriver $db)
    {
        parent::__construct('#__j2commerce_vouchers', 'j2commerce_voucher_id', $db);

        // CRITICAL: J2Commerce uses 'enabled' column instead of Joomla's standard 'published'
        $this->setColumnAlias('published', 'enabled');
    }

    public function check(): bool
    {
        try {
            parent::check();
        } catch (\Exception $e) {
            return $this->fail($e);
        }

        // Validate voucher code
        if (empty($this->voucher_code)) {
            $this->setError(Text::sprintf('COM_J2COMMERCE_ERR_FIELD_REQUIRED', Text::_('COM_J2COMMERCE_FIELD_VOUCHER_CODE')));
            return false;
        }

        // The voucher_code UNIQUE index stays the terminal guard; this reports the collision the
        // way OptionTable and FiltergroupTable already report theirs, instead of letting the
        // driver's message reach the merchant through JLIB_APPLICATION_ERROR_SAVE_FAILED.
        if (!$this->isVoucherCodeAvailable()) {
            $this->setError(Text::_('COM_J2COMMERCE_ERR_VOUCHER_CODE_EXISTS'));
            return false;
        }

        // Set default ordering for new records
        if (empty($this->ordering)) {
            $this->ordering = 0;
        }

        // Set default enabled state for new records
        if (!isset($this->enabled) || $this->enabled === '') {
            $this->enabled = 1;
        }

        // Set default voucher_type if empty
        if (empty($this->voucher_type)) {
            $this->voucher_type = 'giftcard';
        }

        // Set default voucher_value if empty
        if (!isset($this->voucher_value) || $this->voucher_value === '') {
            $this->voucher_value = 0.00000000;
        }

        // Set default empty strings for required NOT NULL fields if empty
        if (!isset($this->order_id)) {
            $this->order_id = '';
        }

        if (!isset($this->email_to)) {
            $this->email_to = '';
        }

        if (!isset($this->subject)) {
            $this->subject = '';
        }

        if (!isset($this->email_body)) {
            $this->email_body = '';
        }

        // user_id is nullable — 0/'' from the user field means "no owner"
        $this->user_id = empty($this->user_id) ? null : (int) $this->user_id;

        return true;
    }

    /**
     * Override store method to ensure NULL values are stored in database
     * instead of '0000-00-00 00:00:00'
     *
     * @param   boolean  $updateNulls  True to update fields even if they are null
     *
     * @return  boolean  True on success
     */
    public function store($updateNulls = false)
    {
        $date = Factory::getDate()->toSql();
        $user = Factory::getApplication()->getIdentity();

        if (empty($this->j2commerce_voucher_id)) {
            if (empty($this->created_on) || $this->created_on === '0000-00-00 00:00:00') {
                $this->created_on = $date;
            }

            if (empty($this->created_by)) {
                $this->created_by = (int) $user->id;
            }
        }

        $this->modified_on = $date;
        $this->modified_by = (int) $user->id;

        $nullDate = $this->getDatabase()->getNullDate();

        // Convert '0000-00-00 00:00:00' to null before storing
        if (isset($this->valid_from) && ($this->valid_from === $nullDate || $this->valid_from === '0000-00-00 00:00:00' || empty($this->valid_from))) {
            $this->valid_from = null;
        }
        if (isset($this->valid_to) && ($this->valid_to === $nullDate || $this->valid_to === '0000-00-00 00:00:00' || empty($this->valid_to))) {
            $this->valid_to = null;
        }

        // Force update nulls to true so NULL values are actually stored
        return parent::store(true);
    }

    /** False when another row already holds this code. Mirrors OptionTable::validateUniqueAlias(). */
    protected function isVoucherCodeAvailable(): bool
    {
        $code = (string) $this->voucher_code;
        $id   = (int) $this->j2commerce_voucher_id;

        $db    = $this->getDbo();
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__j2commerce_vouchers'))
            ->where($db->quoteName('voucher_code') . ' = :code')
            ->bind(':code', $code, ParameterType::STRING);

        if ($id > 0) {
            $query->where($db->quoteName('j2commerce_voucher_id') . ' != :id')
                ->bind(':id', $id, ParameterType::INTEGER);
        }

        $db->setQuery($query);

        try {
            return (int) $db->loadResult() === 0;
        } catch (\RuntimeException $e) {
            return false;
        }
    }
}
