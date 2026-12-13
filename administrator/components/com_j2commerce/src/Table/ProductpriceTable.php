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

use J2Commerce\Component\J2commerce\Administrator\Api\ProductApiSchema;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseDriver;

/**
 * Product Price Table
 *
 * @since  6.0.0
 */
class ProductpriceTable extends Table
{
    use ReportsCaughtExceptionTrait;

    /**
     * Constructor
     *
     * @param   DatabaseDriver  $db  Database connector object
     *
     * @since  6.0.0
     */
    public function __construct(DatabaseDriver $db)
    {
        $this->typeAlias = 'com_j2commerce.productprice';

        parent::__construct('#__j2commerce_product_prices', 'j2commerce_productprice_id', $db);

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
            return $this->fail($e);
        }

        $price = (float) $this->price;

        if (!is_finite($price) || $price < 0 || $price > ProductApiSchema::PRICE_MAX) {
            $this->setError(Text::_('COM_J2COMMERCE_ERROR_INVALID_PRICE'));
            return false;
        }

        return true;
    }

    /** Nulls are written by default, so an emptied date range clears the stored one. */
    public function store($updateNulls = true)
    {
        return parent::store($updateNulls);
    }

}
