<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Administrator\Helper;

\defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\Database\ParameterType;

class J2htmlHelper
{
    /**
     * Cached badge style preference ('atum' or 'j2commerce').
     */
    private static ?string $badgeStyle = null;

    /**
     * Transforms a badge CSS class string to match the configured
     * badge style. When set to "atum" the helper strips the `text-`
     * prefix from `text-bg-*` classes, leaving plain `bg-*`. When set
     * to "j2commerce" the classes are returned unchanged.
     */
    public static function badgeClass(string $classes): string
    {
        if (self::$badgeStyle === null) {
            $params           = ComponentHelper::getParams('com_j2commerce');
            self::$badgeStyle = (string) $params->get('badge_style', 'atum');
        }

        if (self::$badgeStyle === 'atum') {
            return preg_replace('/\btext-bg-/', 'bg-', $classes);
        }

        return $classes;
    }

    /**
     * Translates only a bare language key. Free text never reaches Text::_(), which would
     * rewrite its backslashes and run sprintf over a comma-separated sentence.
     */
    public static function translateKey(?string $text): string
    {
        $text = trim((string) $text);

        return preg_match('/^[A-Z][A-Z0-9_]*$/', $text) ? Text::_($text) : $text;
    }

    /** Whether HTML has something to show: text, or a picture, video, embed or script-filled widget without text. */
    public static function hasContent(?string $html): bool
    {
        $html ??= '';

        return trim(strip_tags($html, '<img><picture><svg><iframe><video><audio><object><embed><canvas>')) !== ''
            || preg_match('~<div\b[^<>]*\sdata-~i', $html) === 1;
    }

    /** Merchant-authored plugin text (safehtml params): markup is kept, plain text keeps its line breaks. */
    public static function merchantText(?string $text): string
    {
        $text = self::translateKey($text);

        return $text === strip_tags($text) ? nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')) : $text;
    }

    // Browsers read a backslash as a slash and drop tabs and newlines, so a link holding
    // either, or any control character or space, is refused before the prefix check.
    public static function allowedLink(string $link): string
    {
        if (preg_match('/[\x00-\x20\x7F\\\\]/', $link) === 1) {
            return '';
        }

        $allowed = str_starts_with($link, 'index.php')
            || (str_starts_with($link, '/') && !str_starts_with($link, '//'))
            || str_starts_with($link, '#')
            || str_starts_with($link, 'http://')
            || str_starts_with($link, 'https://');

        return $allowed ? $link : '';
    }

    /**
     * Same markup as jgrid.checkedout, with the tooltip timestamp rendered
     * in the component's configured date and time format. The escape-then-
     * html_entity_decode pair below is copied verbatim from core
     * JGrid::checkedout() (libraries/src/HTML/Helpers/JGrid.php) and is kept
     * deliberately, so this helper stays in step with core. Change it here
     * only, never at a call site.
     */
    public static function checkedOut(int $i, ?string $editorName, ?string $time, string $prefix = '', bool $enabled = false): string
    {
        $params = ComponentHelper::getParams('com_j2commerce');
        $format = $params->get('date_format', 'Y-m-d') . ' ' . $params->get('time_format', 'H:i:s');

        $text          = $editorName . '<br>' . HTMLHelper::_('date', $time, $format);
        $activeTitle   = HTMLHelper::_('tooltipText', Text::_('JLIB_HTML_CHECKIN'), $text, 0);
        $inactiveTitle = HTMLHelper::_('tooltipText', Text::_('JLIB_HTML_CHECKED_OUT'), $text, 0);

        return HTMLHelper::_(
            'jgrid.action',
            $i,
            'checkin',
            $prefix,
            html_entity_decode($activeTitle, ENT_QUOTES, 'UTF-8'),
            html_entity_decode($inactiveTitle, ENT_QUOTES, 'UTF-8'),
            true,
            'checkedout',
            'checkedout',
            $enabled,
            false
        );
    }

    public static function getOrderStatusHtml(int $id): string
    {
        if ($id <= 0) {
            return '';
        }

        $db    = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select([$db->quoteName('orderstatus_name'), $db->quoteName('orderstatus_cssclass')])
            ->from($db->quoteName('#__j2commerce_orderstatuses'))
            ->where($db->quoteName('j2commerce_orderstatus_id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        $db->setQuery($query);
        $item = $db->loadObject();

        if (!$item) {
            return '';
        }

        $cssClass = $item->orderstatus_cssclass;

        if ($cssClass === 'badge-important') {
            $cssClass = 'badge text-bg-dark';
        }

        $cssClass = self::badgeClass($cssClass);

        return '<span class="' . htmlspecialchars($cssClass, ENT_QUOTES, 'UTF-8') . '">'
            . htmlspecialchars(Text::_($item->orderstatus_name), ENT_QUOTES, 'UTF-8') . '</span>';
    }

    public static function getUserGroupName($id): string
    {
        if (empty($id) || !is_numeric($id)) {
            return '';
        }

        $id = (int) $id;

        $db    = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select($db->quoteName('title'))
            ->from($db->quoteName('#__usergroups'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        $db->setQuery($query);

        return $db->loadResult() ?: '';
    }
}
