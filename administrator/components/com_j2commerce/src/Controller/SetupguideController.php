<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Administrator\Controller;

\defined('_JEXEC') or die;

use J2Commerce\Component\J2commerce\Administrator\SetupGuide\Checks\AbstractMenuItemCheck;
use J2Commerce\Component\J2commerce\Administrator\SetupGuide\SetupGuideHelper;
use Joomla\CMS\Application\ApplicationHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Response\JsonResponse;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

class SetupguideController extends BaseController
{
    /** A menu row linking to this component with no query string beyond the option. */
    private const MENU_LINK_EXACT = 'index.php?option=com_j2commerce';

    /** Same, followed by further parameters. '!' escapes the literal underscore. */
    private const MENU_LINK_PREFIX = 'index.php?option=com!_j2commerce&%';

    private function getDb(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }

    private function jsonError(string $message, int $status = 400): void
    {
        $this->app->setHeader('Content-Type', 'application/json; charset=utf-8');
        $this->app->setHeader('status', (string) $status);
        echo new JsonResponse(null, $message, true);
        $this->app->close();
    }

    private function jsonSuccess(mixed $data, string $message = ''): void
    {
        $this->app->setHeader('Content-Type', 'application/json; charset=utf-8');
        echo new JsonResponse($data, $message);
        $this->app->close();
    }

    private function requireAdmin(): bool
    {
        if (!$this->app->getIdentity()->authorise('core.admin', 'com_j2commerce')) {
            $this->jsonError(Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 403);
            return false;
        }

        return true;
    }

    public function getStatus(): void
    {
        if (!$this->requireAdmin()) {
            return;
        }

        try {
            $data = SetupGuideHelper::getGroupedResults();
            $this->jsonSuccess($data);
        } catch (\Throwable $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->jsonError(Text::_('COM_J2COMMERCE_ERR_GENERIC'), 500);
        }
    }

    public function getDetail(): void
    {
        if (!$this->requireAdmin()) {
            return;
        }

        $checkId = $this->input->getString('checkId', '');

        if ($checkId === '') {
            $this->jsonError(Text::_('JGLOBAL_NO_ITEM_SELECTED'));
            return;
        }

        try {
            $check = SetupGuideHelper::findCheck($checkId);

            if ($check === null) {
                $this->jsonError(Text::_('JGLOBAL_NO_ITEM_SELECTED'), 404);
                return;
            }

            $this->jsonSuccess(['html' => $check->getDetailView()]);
        } catch (\Throwable $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->jsonError(Text::_('COM_J2COMMERCE_ERR_GENERIC'), 500);
        }
    }

    public function runAction(): void
    {
        if (!Session::checkToken()) {
            $this->jsonError(Text::_('JINVALID_TOKEN'), 403);
            return;
        }

        if (!$this->requireAdmin()) {
            return;
        }

        $checkId = $this->input->getString('checkId', '');
        $action  = $this->input->getString('action', '');
        $params  = json_decode($this->input->getRaw('params', '{}'), true) ?? [];

        try {
            match ($action) {
                'enable_plugin'         => $this->handleEnablePlugin($params['folder'] ?? '', $params['element'] ?? ''),
                'create_menu_item'      => $this->handleCreateMenuItem((string) ($params['link'] ?? '')),
                'publish_menu_item'     => $this->handlePublishMenuItem((int) ($params['menuItemId'] ?? 0)),
                'save_param'            => $this->handleSaveParam($params['param_name'] ?? '', $params['param_value'] ?? ''),
                'create_scheduled_task' => $this->handleCreateScheduledTask(),
                'enable_scheduled_task' => $this->handleEnableScheduledTask((int) ($params['taskId'] ?? 0)),
                default                 => throw new \InvalidArgumentException('Unknown action: ' . $action),
            };

            $this->jsonSuccess(null, Text::_('JLIB_APPLICATION_SAVE_SUCCESS'));
        } catch (\Throwable $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->jsonError(Text::_('COM_J2COMMERCE_ERR_GENERIC'), 500);
        }
    }

    public function dismiss(): void
    {
        if (!Session::checkToken()) {
            $this->jsonError(Text::_('JINVALID_TOKEN'), 403);
            return;
        }

        if (!$this->requireAdmin()) {
            return;
        }

        $checkId = $this->input->getString('checkId', '');

        if ($checkId === '') {
            $this->jsonError(Text::_('JGLOBAL_NO_ITEM_SELECTED'));
            return;
        }

        try {
            $check = SetupGuideHelper::findCheck($checkId);

            if ($check === null) {
                $this->jsonError(Text::_('JGLOBAL_NO_ITEM_SELECTED'), 404);
                return;
            }

            if (!$check->isDismissible()) {
                $this->jsonError(Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 403);
                return;
            }

            $db    = $this->getDb();
            $query = $db->getQuery(true)
                ->select([$db->quoteName('extension_id'), $db->quoteName('params')])
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('com_j2commerce'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('component'));

            $ext = $db->setQuery($query)->loadObject();

            if (!$ext) {
                $this->jsonError('Extension record not found', 500);
                return;
            }

            $params = new Registry($ext->params);
            $params->set('setup_dismissed_' . $checkId, true);
            $paramsJson = $params->toString();

            $updateQuery = $db->getQuery(true)
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('params') . ' = :params')
                ->where($db->quoteName('extension_id') . ' = :id')
                ->bind(':params', $paramsJson)
                ->bind(':id', $ext->extension_id, ParameterType::INTEGER);

            $db->setQuery($updateQuery)->execute();

            Factory::getApplication()->bootComponent('com_j2commerce');

            $this->jsonSuccess(null, Text::_('JLIB_APPLICATION_SAVE_SUCCESS'));
        } catch (\Throwable $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->jsonError(Text::_('COM_J2COMMERCE_ERR_GENERIC'), 500);
        }
    }

    private function handleEnablePlugin(string $folder, string $element): void
    {
        $allowed = [
            'system/j2commerce',
            'content/j2commerce',
        ];

        if (!\in_array($folder . '/' . $element, $allowed, true)) {
            throw new \InvalidArgumentException('Plugin not in allowlist: ' . $folder . '/' . $element);
        }

        $db    = $this->getDb();
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('enabled') . ' = 1')
            ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
            ->where($db->quoteName('folder') . ' = :folder')
            ->where($db->quoteName('element') . ' = :element')
            ->bind(':folder', $folder)
            ->bind(':element', $element);

        $db->setQuery($query)->execute();

        Factory::getCache()->clean('_system');
    }

    private function handleCreateMenuItem(string $link): void
    {
        $title = $this->offeredMenuTitle($link);

        if ($title === null) {
            throw new \InvalidArgumentException('Menu item link is not one the setup guide offers');
        }

        if (!$this->app->getIdentity()->authorise('core.create', 'com_menus')) {
            throw new \RuntimeException('Not permitted to create menu items');
        }

        $db = $this->getDb();

        // Find or create the j2commerce menu type
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__menu_types'))
            ->where($db->quoteName('menutype') . ' = ' . $db->quote('j2commerce'));

        $menuTypeId = $db->setQuery($query)->loadResult();

        if (!$menuTypeId) {
            $menuType              = new \stdClass();
            $menuType->menutype    = 'j2commerce';
            $menuType->title       = 'J2Commerce';
            $menuType->description = '';
            $menuType->client_id   = 0;
            $db->insertObject('#__menu_types', $menuType);
        }

        // Look up com_j2commerce extension_id
        $query = $db->getQuery(true)
            ->select($db->quoteName('extension_id'))
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_j2commerce'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'))
            ->where($db->quoteName('client_id') . ' = 1');

        $componentId = (int) $db->setQuery($query)->loadResult();

        $alias = ApplicationHelper::stringURLSafe($title);

        // If a menu item with this alias already exists at the same level, append -2
        $query = $db->getQuery(true)
            ->select('COUNT(*)')
            ->from($db->quoteName('#__menu'))
            ->where($db->quoteName('alias') . ' = ' . $db->quote($alias))
            ->where($db->quoteName('parent_id') . ' = 1')
            ->where($db->quoteName('client_id') . ' = 0')
            ->where($db->quoteName('language') . ' = ' . $db->quote('*'));

        if ((int) $db->setQuery($query)->loadResult() > 0) {
            $alias .= '-2';
        }

        $menuItem               = new \stdClass();
        $menuItem->menutype     = 'j2commerce';
        $menuItem->title        = $title;
        $menuItem->alias        = $alias;
        $menuItem->path         = $alias;
        $menuItem->link         = $link;
        $menuItem->type         = 'component';
        $menuItem->published    = 1;
        $menuItem->parent_id    = 1;
        $menuItem->level        = 1;
        $menuItem->component_id = $componentId;
        $menuItem->access       = 1;
        $menuItem->params       = '{}';
        $menuItem->img          = ' ';
        $menuItem->lft          = 0;
        $menuItem->rgt          = 0;
        $menuItem->home         = 0;
        $menuItem->language     = '*';
        $menuItem->client_id    = 0;

        $db->insertObject('#__menu', $menuItem);

        $table = Table::getInstance('Menu');
        $table->rebuild();
    }

    /** The title of the menu check offering exactly this com_j2commerce link, or null when none does. */
    private function offeredMenuTitle(string $link): ?string
    {
        if (!str_starts_with($link, self::MENU_LINK_EXACT . '&')) {
            return null;
        }

        foreach (SetupGuideHelper::getChecks() as $check) {
            if ($check instanceof AbstractMenuItemCheck && ($defaults = $check->getMenuItemDefaults())['link'] === $link) {
                return $defaults['title'];
            }
        }

        return null;
    }

    private function handleSaveParam(string $paramName, string $paramValue): void
    {
        $allowlist = ['downloadid'];

        if (!\in_array($paramName, $allowlist, true)) {
            throw new \InvalidArgumentException(Text::_('COM_J2COMMERCE_SETUP_GUIDE_PARAM_NOT_ALLOWED'));
        }

        $paramValue = trim($paramValue);
        $db         = $this->getDb();
        $query      = $db->getQuery(true)
            ->select([$db->quoteName('extension_id'), $db->quoteName('params')])
            ->from($db->quoteName('#__extensions'))
            ->where($db->quoteName('element') . ' = ' . $db->quote('com_j2commerce'))
            ->where($db->quoteName('type') . ' = ' . $db->quote('component'));

        $ext = $db->setQuery($query)->loadObject();

        if (!$ext) {
            throw new \RuntimeException('Extension record not found');
        }

        $params = new Registry($ext->params);
        $params->set($paramName, $paramValue);
        $paramsJson = $params->toString();

        $updateQuery = $db->getQuery(true)
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('params') . ' = :params')
            ->where($db->quoteName('extension_id') . ' = :id')
            ->bind(':params', $paramsJson)
            ->bind(':id', $ext->extension_id, ParameterType::INTEGER);

        $db->setQuery($updateQuery)->execute();

        Factory::getApplication()->bootComponent('com_j2commerce');
    }

    private function handlePublishMenuItem(int $menuItemId): void
    {
        if ($menuItemId <= 0) {
            throw new \InvalidArgumentException('Invalid menu item ID');
        }

        // Constrain the row this can touch. Without the link/client_id predicates the
        // id alone publishes ANY menu item on the site — including an administrator
        // menu row. Every id the setup guide hands out comes from a check that already
        // filtered on exactly these two conditions, so nothing legitimate is excluded.
        $linkExact  = self::MENU_LINK_EXACT;
        $linkPrefix = self::MENU_LINK_PREFIX;
        $siteClient = 0;

        $db = $this->getDb();

        $eligible = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__menu'))
            ->where($db->quoteName('id') . ' = :id')
            ->where($db->quoteName('client_id') . ' = :clientId')
            ->where($this->componentMenuLinkPredicate($db))
            ->bind(':id', $menuItemId, ParameterType::INTEGER)
            ->bind(':clientId', $siteClient, ParameterType::INTEGER)
            ->bind(':linkExact', $linkExact, ParameterType::STRING)
            ->bind(':linkPrefix', $linkPrefix, ParameterType::STRING);

        if (!$db->setQuery($eligible)->loadResult()) {
            throw new \RuntimeException(Text::_('COM_J2COMMERCE_SETUP_GUIDE_MENU_ITEM_NOT_ELIGIBLE'));
        }

        // The same predicates are repeated on the write so the row cannot change
        // identity between the check and the update.
        $query = $db->getQuery(true)
            ->update($db->quoteName('#__menu'))
            ->set($db->quoteName('published') . ' = 1')
            ->where($db->quoteName('id') . ' = :id')
            ->where($db->quoteName('client_id') . ' = :clientId')
            ->where($this->componentMenuLinkPredicate($db))
            ->bind(':id', $menuItemId, ParameterType::INTEGER)
            ->bind(':clientId', $siteClient, ParameterType::INTEGER)
            ->bind(':linkExact', $linkExact, ParameterType::STRING)
            ->bind(':linkPrefix', $linkPrefix, ParameterType::STRING);

        $db->setQuery($query)->execute();
    }

    /**
     * Matches only links whose option value terminates at com_j2commerce — either the
     * bare link or one followed by '&'. A floating '%option=com_j2commerce%' also matches
     * the sibling component com_j2commercemigrator and any custom-URL row that merely
     * contains the string. '_' is a LIKE wildcard, hence the ESCAPE clause.
     */
    private function componentMenuLinkPredicate(DatabaseInterface $db): string
    {
        return '(' . $db->quoteName('link') . ' = :linkExact'
            . ' OR ' . $db->quoteName('link') . ' LIKE :linkPrefix ESCAPE ' . $db->quote('!') . ')';
    }

    /**
     * Creates the "Clear Outdated Carts" scheduled task via com_scheduler's own TaskModel,
     * not a raw insert — that model builds cron_rules/next_execution and the asset row
     * correctly, which a hand-rolled INSERT would get wrong.
     */
    private function handleCreateScheduledTask(): void
    {
        // Repeated clicks must not stack duplicate rows: adopt whatever is already there.
        $existingId = $this->findCartCleanupTaskId();

        if ($existingId > 0) {
            $this->handleEnableScheduledTask($existingId);

            return;
        }

        $component = Factory::getApplication()->bootComponent('com_scheduler');
        $model     = $component->getMVCFactory()->createModel('Task', 'Administrator', ['ignore_request' => true]);

        $data = [
            'id'              => 0,
            'title'           => Text::_('COM_J2COMMERCE_SETUP_GUIDE_CART_CLEANUP_TASK_TITLE'),
            'type'            => 'j2commerce.clearOutdatedCarts',
            'state'           => 1,
            'execution_rules' => [
                'rule-type'     => 'interval-days',
                'interval-days' => '1',
                'exec-day'      => (string) min(28, (int) gmdate('j')),
                'exec-time'     => '03:00',
            ],
            // The routine defaults dry_run on, matching its sibling routines. A task the guide
            // creates to actually clear the backlog has to be live, or the check never goes green.
            'params'        => ['dry_run' => 0],
            'note'          => '',
            'priority'      => 0,
            'cli_exclusive' => 0,
        ];

        if (!$model->save($data)) {
            throw new \RuntimeException(implode(' ', $model->getErrors()));
        }
    }

    private function findCartCleanupTaskId(): int
    {
        $type = 'j2commerce.clearOutdatedCarts';
        $db   = $this->getDb();

        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__scheduler_tasks'))
            ->where($db->quoteName('type') . ' = :type')
            ->where($db->quoteName('state') . ' <> -2')
            ->order($db->quoteName('id') . ' ASC')
            ->bind(':type', $type);

        return (int) $db->setQuery($query, 0, 1)->loadResult();
    }

    private function handleEnableScheduledTask(int $taskId): void
    {
        if ($taskId <= 0) {
            throw new \InvalidArgumentException('Invalid task ID');
        }

        $type = 'j2commerce.clearOutdatedCarts';
        $db   = $this->getDb();

        $query = $db->getQuery(true)
            ->update($db->quoteName('#__scheduler_tasks'))
            ->set($db->quoteName('state') . ' = 1')
            ->where($db->quoteName('id') . ' = :id')
            ->where($db->quoteName('type') . ' = :type')
            ->bind(':id', $taskId, ParameterType::INTEGER)
            ->bind(':type', $type);

        $db->setQuery($query)->execute();
    }
}
