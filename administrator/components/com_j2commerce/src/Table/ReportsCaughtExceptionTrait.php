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

use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;

/** Exception text can carry SQL and schema details: it goes to the log, and callers get a generic error. */
trait ReportsCaughtExceptionTrait
{
    protected function fail(\Throwable $e): bool
    {
        // Log first: setError() throws when the table is set to use exceptions.
        Log::add((new \ReflectionClass($this))->getShortName() . ': ' . $e->getMessage(), Log::ERROR, 'com_j2commerce');
        $this->setError(Text::_('JERROR_AN_ERROR_HAS_OCCURRED'));

        return false;
    }
}
