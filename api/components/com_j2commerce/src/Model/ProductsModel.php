<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Api\Model;

\defined('_JEXEC') or die;

use J2Commerce\Component\J2commerce\Administrator\Model\ProductsModel as AdminProductsModel;

/** The products list as the API serves it: the admin list in a stable page order, with a modified_since filter. */
class ProductsModel extends AdminProductsModel
{
    protected function getListQuery()
    {
        $db    = $this->getDatabase();
        $query = parent::getListQuery();
        $since = (string) $this->getState('filter.modified_since', '');

        if ($since !== '') {
            $query->where($db->quoteName('a.modified_on') . ' >= :modifiedSince')
                ->bind(':modifiedSince', $since);
        }

        // modified_on and the other sort columns repeat across products, and rows that tie on the
        // sort column have no fixed order between two LIMIT/OFFSET pages; the primary key settles every tie.
        $direction = strtoupper((string) $this->getState('list.direction', 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
        $query->order($db->quoteName('a.j2commerce_product_id') . ' ' . $direction);

        return $query;
    }
}
