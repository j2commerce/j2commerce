<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Api\Controller;

\defined('_JEXEC') or die;

use J2Commerce\Component\J2commerce\Api\Model\OrdernotesModel;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\Exception\ResourceNotFound;
use Joomla\CMS\MVC\Controller\Exception\Save;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Tobscure\JsonApi\AbstractSerializer;
use Tobscure\JsonApi\Collection;
use Tobscure\JsonApi\Exception\InvalidParameterException;
use Tobscure\JsonApi\Resource;

/**
 * Admin notes of one order: the order-history lines the admin order screen writes with
 * params type admin_note, which the shopper's own order view never shows.
 */
class OrdernotesController extends J2CommerceApiController
{
    private const NOTE_MAX_LENGTH = 2000;

    private const PAGE_SIZE = 100;

    protected $contentType = 'ordernotes';

    protected $default_view = 'ordernotes';

    protected string $readAction = 'j2commerce.vieworders';

    protected string $writeAction = 'j2commerce.editorders';

    /** GET orders/:id/notes, newest first; page[limit] (at most 100) and page[offset] apply. */
    public function displayList()
    {
        $this->assertAllowed($this->readAction);

        $order  = $this->routeOrder();
        $page   = $this->input->get('page', [], 'array');
        $limit  = min(max((int) ($page['limit'] ?? self::PAGE_SIZE), 1), self::PAGE_SIZE);
        $offset = max((int) ($page['offset'] ?? 0), 0);

        $model = $this->notesModel();
        $total = $model->countAdminNotes($order->order_id);

        $this->app->getDocument()->setData(new Collection($model->getAdminNotes($order->order_id, $offset, $limit), $this->serializer()));
        $this->addPaging($total, $offset, $limit);

        return $this;
    }

    /** POST orders/:id/notes with {"note": "..."}; answers 201 with the note as stored. */
    public function add()
    {
        // The admin twin (OrderController::ajaxAddNote()) asks for core.edit and editorders.
        $this->assertAllowed($this->readAction);
        $this->assertAllowed($this->writeAction, 'core.edit');

        $order = $this->routeOrder();
        $note  = $this->postedNote();

        if (!$this->getModel('Order')->addAdminNote($order->order_id, (int) $order->order_state_id, $note)) {
            throw new Save(Text::_('COM_J2COMMERCE_API_NOTE_NOT_SAVED'), 500);
        }

        $stored = $this->notesModel()->getAdminNote($order->order_id, (int) $this->db()->insertid());

        if (!$stored) {
            throw new Save(Text::_('COM_J2COMMERCE_API_NOTE_NOT_SAVED'), 500);
        }

        $this->app->setHeader('status', 201);
        $this->app->getDocument()->setData(new Resource($stored, $this->serializer()));

        return $this;
    }

    /**
     * The order the route names, or 404. Its varchar order_id is what the history table keys on.
     * ApiApplication puts the :id route var in input->post on a POST, so post is read first: the
     * merged input would let a ?id= query string choose the order instead of the URL segment.
     */
    private function routeOrder(): object
    {
        $pk = $this->input->post->getInt('id', 0) ?: $this->input->getInt('id', 0);

        if ($pk <= 0) {
            throw new ResourceNotFound('JGLOBAL_RESOURCE_NOT_FOUND', 404);
        }

        $db    = $this->db();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['order_id', 'order_state_id']))
            ->from($db->quoteName('#__j2commerce_orders'))
            ->where($db->quoteName('j2commerce_order_id') . ' = :pk')
            ->bind(':pk', $pk, ParameterType::INTEGER);

        $order = $db->setQuery($query)->loadObject();

        if (!$order || (string) $order->order_id === '') {
            throw new ResourceNotFound('JGLOBAL_RESOURCE_NOT_FOUND', 404);
        }

        return $order;
    }

    /** @throws InvalidParameterException  400 unless `note` is text of 1 to 2000 characters once tags are stripped. */
    private function postedNote(): string
    {
        $body = json_decode((string) $this->input->json->getRaw(), true);
        $note = \is_array($body) ? ($body['note'] ?? null) : null;

        if (!\is_string($note) || !mb_check_encoding($note, 'UTF-8')) {
            throw new InvalidParameterException(Text::_('COM_J2COMMERCE_API_NOTE_REQUIRED'), 400, null, 'note');
        }

        $note = trim(strip_tags($note));

        if ($note === '') {
            throw new InvalidParameterException(Text::_('COM_J2COMMERCE_API_NOTE_EMPTY'), 400, null, 'note');
        }

        if (mb_strlen($note) > self::NOTE_MAX_LENGTH) {
            throw new InvalidParameterException(Text::sprintf('COM_J2COMMERCE_API_NOTE_TOO_LONG', self::NOTE_MAX_LENGTH), 400, null, 'note');
        }

        return $note;
    }

    /**
     * meta total and total-pages plus the self/first/previous/next/last links, named and encoded as
     * JsonApiView::displayList() writes them for the sibling list routes; every link carries the
     * page size actually served.
     */
    private function addPaging(int $total, int $offset, int $limit): void
    {
        $self     = Uri::getInstance();
        $pages    = (int) ceil($total / $limit);
        $document = $this->app->getDocument()
            ->addMeta('total', $total)
            ->addMeta('total-pages', $pages)
            ->addLink('self', (string) $self);

        $link = static function (int $to) use ($self, $limit): string {
            $uri = clone $self;
            $uri->setVar('page', ['offset' => $to, 'limit' => $limit]);

            return str_replace(['[', ']'], ['%5B', '%5D'], (string) $uri);
        };

        if ($offset > 0) {
            $document->addLink('first', $link(0))
                ->addLink('previous', $link(max($offset - $limit, 0)));
        }

        if ($offset + $limit < $total) {
            $document->addLink('next', $link($offset + $limit))
                ->addLink('last', $link(($pages - 1) * $limit));
        }
    }

    private function notesModel(): OrdernotesModel
    {
        $model = $this->getModel('Ordernotes', 'Api', ['ignore_request' => true]);

        if (!$model instanceof OrdernotesModel) {
            throw new \RuntimeException('Ordernotes model is not available.');
        }

        return $model;
    }

    private function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }

    private function serializer(): AbstractSerializer
    {
        return new class () extends AbstractSerializer {
            protected $type = 'ordernotes';

            public function getAttributes($model, ?array $fields = null): array
            {
                return [
                    'id'         => (int) $model->id,
                    'note'       => (string) $model->note,
                    'created_on' => (string) $model->created_on,
                    'created_by' => (int) $model->created_by,
                ];
            }
        };
    }
}
