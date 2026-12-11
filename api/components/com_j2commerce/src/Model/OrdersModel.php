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

use J2Commerce\Component\J2commerce\Administrator\Model\OrdersModel as AdminOrdersModel;
use Joomla\Database\QueryInterface;

/** The orders list as the API serves it: one row per order in a stable page order, with a modified_since filter. */
class OrdersModel extends AdminOrdersModel
{
    /**
     * Joined child tables that key on the order reference without a unique index: alias => [table, primary key].
     * The aliases are the ones the parent's getListQuery() joins under. Its `od` join carries
     * discount_type = 'coupon' in the ON clause, so the first-row pin for `od` repeats that predicate.
     */
    private const CHILD_JOINS = [
        'oi'  => ['#__j2commerce_orderinfos', 'j2commerce_orderinfo_id'],
        'osh' => ['#__j2commerce_ordershippings', 'j2commerce_ordershipping_id'],
        'od'  => ['#__j2commerce_orderdiscounts', 'j2commerce_orderdiscount_id'],
    ];

    protected function getListQuery(): QueryInterface
    {
        $db    = $this->getDatabase();
        $query = parent::getListQuery();
        $since = (string) $this->getState('filter.modified_since', '');

        if ($since !== '') {
            $query->where($db->quoteName('a.modified_on') . ' >= :modifiedSince')
                ->bind(':modifiedSince', $since);
        }

        // An order holding two rows in a joined child table would come back twice, and a client
        // paging by offset would count it as two orders. Each join is held to its first row.
        foreach (self::CHILD_JOINS as $alias => [$table, $key]) {
            $first = $db->getQuery(true)
                ->select('MIN(' . $db->quoteName('x.' . $key) . ')')
                ->from($db->quoteName($table, 'x'))
                ->where($db->quoteName('x.order_id') . ' = ' . $db->quoteName('a.order_id'));

            if ($alias === 'od') {
                // Same predicate as the parent's od join, or the pin could name a non-coupon row the join never returns.
                $couponType = 'coupon';
                $first->where($db->quoteName('x.discount_type') . ' = :couponType');
                $query->bind(':couponType', $couponType);
            }

            $column = $db->quoteName($alias . '.' . $key);
            $query->where('(' . $column . ' IS NULL OR ' . $column . ' = (' . $first . '))');
        }

        // created_on and modified_on repeat across orders, and rows that tie on the sort column
        // have no fixed order between two LIMIT/OFFSET pages; the primary key settles every tie.
        $direction = strtoupper((string) $this->getState('list.direction', 'DESC')) === 'ASC' ? 'ASC' : 'DESC';
        $query->order($db->quoteName('a.j2commerce_order_id') . ' ' . $direction);

        return $query;
    }
}
