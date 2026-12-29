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

use J2Commerce\Component\J2commerce\Administrator\Helper\ComponentParamsHelper;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\Database\ParameterType;

/**
 * AJAX controller for J2Commerce.
 *
 * Handles AJAX requests for dynamic form field population.
 *
 * @since  6.0.7
 */
class AjaxController extends BaseController
{
    /**
     * AJAX: Get zones for a given country.
     *
     * Returns JSON when asked for it, HTML <option> elements otherwise. The
     * geozone, manufacturer and vendor copies were folded into this one.
     * OrderController::ajaxGetZones() remains separate — it is POST-only and
     * gated on the order edit permission rather than this one.
     *
     * @return  void
     *
     * @since   6.0.7
     */
    public function getZones(): void
    {
        $app  = Factory::getApplication();
        $user = $app->getIdentity();

        // Feeds the create and edit forms, so it answers to the same permissions those forms do.
        if (
            !$user
            || $user->guest
            || (!$user->authorise('core.edit', 'com_j2commerce') && !$user->authorise('core.create', 'com_j2commerce'))
        ) {
            $app->setHeader('status', 403, true);
            $this->sendJsonResponse(false, Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), null);
            return;
        }

        // Get country ID from request
        $countryId      = $app->getInput()->getInt('country_id', 0);
        $selectedZoneId = $app->getInput()->getInt('zone_id', 0);

        $placeholder = Text::sprintf('COM_J2COMMERCE_SELECT_PLACEHOLDER', Text::_('COM_J2COMMERCE_ZONE'));
        $zones       = [];

        if ($countryId > 0) {
            $db    = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true);

            $query->select($db->quoteName(['j2commerce_zone_id', 'zone_name']))
                ->from($db->quoteName('#__j2commerce_zones'))
                ->where($db->quoteName('country_id') . ' = :country_id')
                // The saved zone stays selectable when it is disabled, so an edit form keeps it.
                ->where('(' . $db->quoteName('enabled') . ' = 1 OR ' . $db->quoteName('j2commerce_zone_id') . ' = :zone_id)')
                ->bind(':country_id', $countryId, ParameterType::INTEGER)
                ->bind(':zone_id', $selectedZoneId, ParameterType::INTEGER)
                ->order($db->quoteName('zone_name') . ' ASC');

            $db->setQuery($query);
            $zones = $db->loadObjectList() ?: [];
        }

        // Callers that build their own options ask for the data. The markup
        // branch below stays for anything still populating a select directly.
        // Not keyed on `format`, which is Joomla's own document-type switch.
        if ($app->getInput()->getWord('response', '') === 'json') {
            $app->setHeader('Content-Type', 'application/json', true);
            $app->setHeader('X-Content-Type-Options', 'nosniff', true);
            $app->sendHeaders();

            echo json_encode([
                'placeholder' => $placeholder,
                'selected'    => $selectedZoneId,
                'zones'       => array_map(
                    static fn (object $zone): array => [
                        'id'   => (int) $zone->j2commerce_zone_id,
                        'name' => $zone->zone_name,
                    ],
                    $zones
                ),
            ]);

            $app->close();
        }

        $html = '<option value="">' . $placeholder . '</option>';

        foreach ($zones as $zone) {
            $selected = ($zone->j2commerce_zone_id == $selectedZoneId) ? ' selected="selected"' : '';
            $html .= '<option value="' . (int) $zone->j2commerce_zone_id . '"' . $selected . '>'
                . htmlspecialchars($zone->zone_name, ENT_QUOTES, 'UTF-8')
                . '</option>';
        }

        echo $html;
        $app->close();
    }

    /**
     * AJAX: Get countries list.
     *
     * Returns HTML <option> elements for the country dropdown.
     *
     * @return  void
     *
     * @since   6.0.7
     */
    public function getCountries(): void
    {
        $app  = Factory::getApplication();
        $user = $app->getIdentity();

        // Feeds the create and edit forms, so it answers to the same permissions those forms do.
        if (
            !$user
            || $user->guest
            || (!$user->authorise('core.edit', 'com_j2commerce') && !$user->authorise('core.create', 'com_j2commerce'))
        ) {
            $app->setHeader('status', 403, true);
            $this->sendJsonResponse(false, Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), null);
            return;
        }

        // Get selected country ID from request
        $selectedCountryId = $app->getInput()->getInt('country_id', 0);

        // Build country options HTML
        $html = '<option value="">' . Text::sprintf('COM_J2COMMERCE_SELECT_PLACEHOLDER', Text::_('COM_J2COMMERCE_COUNTRY')) . '</option>';

        try {
            $db    = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true);

            $query->select($db->quoteName(['j2commerce_country_id', 'country_name']))
                ->from($db->quoteName('#__j2commerce_countries'))
                ->where($db->quoteName('enabled') . ' = 1')
                ->order($db->quoteName('country_name') . ' ASC');

            $db->setQuery($query);
            $countries = $db->loadObjectList();
        } catch (\Exception $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $countries = [];
        }

        if ($countries) {
            foreach ($countries as $country) {
                $selected = ($country->j2commerce_country_id == $selectedCountryId) ? ' selected="selected"' : '';
                $html .= '<option value="' . (int) $country->j2commerce_country_id . '"' . $selected . '>'
                    . htmlspecialchars($country->country_name, ENT_QUOTES, 'UTF-8')
                    . '</option>';
            }
        }

        // Output raw HTML (not JSON) for direct select population
        echo $html;
        $app->close();
    }

    /**
     * AJAX: Regenerate the queue key.
     *
     * Generates a new queue key and saves it to the component params.
     * Returns JSON response with the new key.
     *
     * @return  void
     *
     * @since   6.0.7
     */
    public function regenerateQueuekey(): void
    {
        $app = Factory::getApplication();

        // Check for CSRF token
        if (!$this->checkToken('post', false)) {
            $this->sendJsonResponse(false, Text::_('JINVALID_TOKEN'), null);
            return;
        }

        // Requires the component-configuration capability: core.options or core.admin, either of which com_config admits on the Options form.
        $user = $app->getIdentity();

        if (
            !$user
            || $user->guest
            || (!$user->authorise('core.options', 'com_j2commerce') && !$user->authorise('core.admin', 'com_j2commerce'))
        ) {
            $this->sendJsonResponse(false, Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), null);
            return;
        }

        try {
            // Generate new queue key
            $siteName    = $app->get('sitename', 'J2Commerce');
            $queueString = $siteName . time() . bin2hex(random_bytes(8));
            $queueKey    = md5($queueString);

            if (!ComponentParamsHelper::set('queue_key', $queueKey)) {
                $this->sendJsonResponse(false, Text::_('COM_J2COMMERCE_ERROR_REGENERATING_QUEUE_KEY'), null);

                return;
            }

            $this->sendJsonResponse(true, Text::_('COM_J2COMMERCE_QUEUE_KEY_REGENERATED'), ['queue_key' => $queueKey]);
        } catch (\Exception $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJsonResponse(false, Text::_('COM_J2COMMERCE_ERROR_REGENERATING_QUEUE_KEY'), null);
        }
    }

    /**
     * AJAX: report the checked-out state of a batch of com_content articles.
     *
     * Answers one request for a whole screen so a view with many product rows does not
     * make one call per row.
     */
    public function articleCheckedOutState(): void
    {
        if (!$this->checkToken('post', false)) {
            $this->sendJsonResponse(false, Text::_('JINVALID_TOKEN'), null);
            return;
        }

        if (!$this->authoriseArticleCheckout()) {
            $this->sendJsonResponse(false, Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), null);
            return;
        }

        $ids = $this->requestedArticleIds();

        if ($ids === []) {
            $this->sendJsonResponse(true, '', ['articles' => []]);
            return;
        }

        $user             = Factory::getApplication()->getIdentity();
        $userId           = (int) $user->id;
        $canManageCheckin = $user->authorise('core.manage', 'com_checkin');

        // Kept apart so the sentence that reports them can put its own word between the two;
        // the formats themselves are the component's, the same pair J2htmlHelper::checkedOut() reads.
        $params     = ComponentHelper::getParams('com_j2commerce');
        $dateFormat = (string) $params->get('date_format', 'Y-m-d');
        $timeFormat = (string) $params->get('time_format', 'H:i:s');

        $db    = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select([
                $db->quoteName('c.id'),
                $db->quoteName('c.checked_out'),
                $db->quoteName('c.checked_out_time'),
                $db->quoteName('u.name', 'editor'),
            ])
            ->from($db->quoteName('#__content', 'c'))
            ->join('LEFT', $db->quoteName('#__users', 'u') . ' ON ' . $db->quoteName('u.id') . ' = ' . $db->quoteName('c.checked_out'))
            ->whereIn($db->quoteName('c.id'), $ids, ParameterType::INTEGER)
            ->where($db->quoteName('c.checked_out') . ' > 0')
            ->where($db->quoteName('c.id') . ' IN (' . $this->productArticleQuery($db) . ')');

        $db->setQuery($query);

        $articles = [];

        foreach ($db->loadObjectList() ?: [] as $row) {
            $articles[] = [
                'id'          => (int) $row->id,
                'editor'      => (string) ($row->editor ?? ''),
                'date'        => $row->checked_out_time ? HTMLHelper::_('date', $row->checked_out_time, $dateFormat) : '',
                'time'        => $row->checked_out_time ? HTMLHelper::_('date', $row->checked_out_time, $timeFormat) : '',
                'can_checkin' => $canManageCheckin || (int) $row->checked_out === $userId,
            ];
        }

        $this->sendJsonResponse(true, '', ['articles' => $articles]);
    }

    /**
     * AJAX: release a single com_content article held by a check-out.
     *
     * The id is read from the request, but it only reaches the update after the same test
     * ProductsController::checkin() applies has confirmed this caller may release that row.
     */
    public function checkinArticle(): void
    {
        if (!$this->checkToken('post', false)) {
            $this->sendJsonResponse(false, Text::_('JINVALID_TOKEN'), null);
            return;
        }

        if (!$this->authoriseArticleCheckout()) {
            $this->sendJsonResponse(false, Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), null);
            return;
        }

        $app       = Factory::getApplication();
        $articleId = $app->getInput()->getInt('article_id', 0);

        if ($articleId < 1) {
            $this->sendJsonResponse(false, Text::_('COM_J2COMMERCE_NO_ITEM_SELECTED'), null);
            return;
        }

        $user   = $app->getIdentity();
        $userId = (int) $user->id;

        $db    = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('id') . ' = :articleId')
            ->where($db->quoteName('checked_out') . ' > 0')
            ->where($db->quoteName('id') . ' IN (' . $this->productArticleQuery($db) . ')')
            ->bind(':articleId', $articleId, ParameterType::INTEGER);

        if (!$user->authorise('core.manage', 'com_checkin')) {
            $query->where($db->quoteName('checked_out') . ' = :userId')
                ->bind(':userId', $userId, ParameterType::INTEGER);
        }

        $db->setQuery($query);

        if ((int) $db->loadResult() !== $articleId) {
            $this->sendJsonResponse(false, Text::_('JLIB_APPLICATION_ERROR_CHECKIN_USER_MISMATCH'), null);
            return;
        }

        $update = $db->getQuery(true)
            ->update($db->quoteName('#__content'))
            ->set($db->quoteName('checked_out') . ' = NULL')
            ->set($db->quoteName('checked_out_time') . ' = NULL')
            ->where($db->quoteName('id') . ' = :articleId')
            ->bind(':articleId', $articleId, ParameterType::INTEGER);

        $db->setQuery($update);
        $db->execute();

        $this->sendJsonResponse(true, Text::plural('COM_J2COMMERCE_N_ITEMS_CHECKED_IN', 1), null);
    }

    /**
     * The article ids J2Commerce products are built from. Both endpoints confine themselves to
     * this set, so neither answers for an article the component has no business speaking about.
     * Literal source value — a bound parameter here would collide with the outer query's names.
     */
    private function productArticleQuery($db): string
    {
        return (string) $db->getQuery(true)
            ->select($db->quoteName('product_source_id'))
            ->from($db->quoteName('#__j2commerce_products'))
            ->where($db->quoteName('product_source') . ' = ' . $db->quote('com_content'))
            ->where($db->quoteName('product_source_id') . ' > 0');
    }

    /** Both article endpoints answer to whoever may be in the J2Commerce backend at all. */
    private function authoriseArticleCheckout(): bool
    {
        $user = Factory::getApplication()->getIdentity();

        return $user && !$user->guest && $user->authorise('core.manage', 'com_j2commerce');
    }

    /** The article ids this request asks about, de-duplicated and capped. */
    private function requestedArticleIds(): array
    {
        $raw = (array) Factory::getApplication()->getInput()->post->get('article_ids', [], 'array');

        $ids = array_values(array_unique(array_filter(array_map('intval', $raw))));

        return \array_slice($ids, 0, 500);
    }

    /**
     * Send a JSON response and close the application.
     *
     * @param   bool         $success  Whether the operation was successful.
     * @param   string       $message  The response message.
     * @param   array|null   $data     Optional data to include in the response.
     *
     * @return  void
     *
     * @since   6.0.7
     */
    private function sendJsonResponse(bool $success, string $message, ?array $data): void
    {
        $app = Factory::getApplication();

        $response = [
            'success' => $success,
            'message' => $message,
        ];

        if ($data !== null) {
            $response['data'] = $data;
        }

        $app->setHeader('Content-Type', 'application/json; charset=utf-8');

        // close() is exit(), so the stored headers have to be flushed here or the
        // caller reads a 200 and its response.ok check never trips.
        $app->sendHeaders();

        echo json_encode($response);
        $app->close();
    }
}
