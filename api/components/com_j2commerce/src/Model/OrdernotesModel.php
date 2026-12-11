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

use J2Commerce\Component\J2commerce\Administrator\Helper\OrderHistoryHelper;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\Database\ParameterType;
use Joomla\Database\QueryInterface;

/** Reads the admin notes of one order: its order-history lines whose params carry type admin_note. */
class OrdernotesModel extends BaseDatabaseModel
{
    /** @return list<object>  Newest first: id, note, created_on, created_by. */
    public function getAdminNotes(string $orderId, int $offset, int $limit): array
    {
        $db    = $this->getDatabase();
        $query = $this->notesQuery($orderId)
            ->select($this->noteColumns())
            ->order($db->quoteName('j2commerce_orderhistory_id') . ' DESC');

        return $db->setQuery($query, $offset, $limit)->loadObjectList() ?: [];
    }

    public function countAdminNotes(string $orderId): int
    {
        return (int) $this->getDatabase()->setQuery($this->notesQuery($orderId)->select('COUNT(*)'))->loadResult();
    }

    /** One note of the order, or null when the id is not an admin note of that order. */
    public function getAdminNote(string $orderId, int $noteId): ?object
    {
        $db    = $this->getDatabase();
        $query = $this->notesQuery($orderId)
            ->select($this->noteColumns())
            ->where($db->quoteName('j2commerce_orderhistory_id') . ' = :noteId')
            ->bind(':noteId', $noteId, ParameterType::INTEGER);

        return $db->setQuery($query)->loadObject() ?: null;
    }

    /** @return list<string> */
    private function noteColumns(): array
    {
        $db = $this->getDatabase();

        return [
            $db->quoteName('j2commerce_orderhistory_id', 'id'),
            $db->quoteName('comment', 'note'),
            $db->quoteName('created_on'),
            $db->quoteName('created_by'),
        ];
    }

    private function notesQuery(string $orderId): QueryInterface
    {
        $db = $this->getDatabase();

        // The shape OrderModel::addAdminNote() and OrderHistoryHelper write, without its braces,
        // so a line that carries further params keys still matches; the admin delete matches the same.
        $marker = '%' . substr(OrderHistoryHelper::ADMIN_NOTE_PARAMS, 1, -1) . '%';

        return $db->getQuery(true)
            ->from($db->quoteName('#__j2commerce_orderhistories'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->where($db->quoteName('params') . ' LIKE :marker')
            ->bind(':orderId', $orderId)
            ->bind(':marker', $marker);
    }
}
