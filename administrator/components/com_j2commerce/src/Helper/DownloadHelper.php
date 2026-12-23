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

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

final class DownloadHelper
{
    /**
     * Create orderdownload records for each downloadable item in an order.
     * Called after order is saved. Records are created with NULL access_granted
     * — downloads are not yet available until order status changes to an allowed status.
     */
    public static function createOrderDownloads(string $orderId, int $userId, string $userEmail): void
    {
        if (empty($orderId)) {
            return;
        }

        $db = Factory::getContainer()->get(DatabaseInterface::class);

        // Every item in the order, not only the ones whose own product_type says
        // 'downloadable'. A composite type keeps its downloadable children in params,
        // so its order row names the container; the product type itself is the only
        // thing that can resolve those children, and it does so off the event below.
        $query = $db->getQuery(true)
            ->select($db->quoteName(['product_id', 'product_type']))
            ->from($db->quoteName('#__j2commerce_orderitems'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':orderId', $orderId);

        $db->setQuery($query);
        $items = $db->loadObjectList();

        if (empty($items)) {
            return;
        }

        $nullDate = $db->getNullDate();
        $order    = (object) [
            'order_id'   => $orderId,
            'user_id'    => $userId,
            'user_email' => $userEmail,
        ];

        foreach ($items as $item) {
            $productId = (int) $item->product_id;

            if ($item->product_type === 'downloadable') {
                // Skip if record already exists (order resume scenario)
                $existsQuery = $db->getQuery(true)
                    ->select('COUNT(*)')
                    ->from($db->quoteName('#__j2commerce_orderdownloads'))
                    ->where($db->quoteName('order_id') . ' = :orderId')
                    ->where($db->quoteName('product_id') . ' = :productId')
                    ->bind(':orderId', $orderId)
                    ->bind(':productId', $productId, ParameterType::INTEGER);

                $db->setQuery($existsQuery);

                if ((int) $db->loadResult() === 0) {
                    $columns = ['order_id', 'product_id', 'user_email', 'user_id', 'limit_count', 'access_granted', 'access_expires'];
                    $values  = [
                        $db->quote($orderId),
                        $productId,
                        $db->quote($userEmail),
                        $userId,
                        0,
                        $db->quote($nullDate),
                        $db->quote($nullDate),
                    ];

                    $insertQuery = $db->getQuery(true)
                        ->insert($db->quoteName('#__j2commerce_orderdownloads'))
                        ->columns($db->quoteName($columns))
                        ->values(implode(',', $values));

                    $db->setQuery($insertQuery);
                    $db->execute();
                }
            }

            J2CommerceHelper::plugin()->event('SaveOrderFiles', [$order, &$item]);
        }
    }

    /**
     * Grant download access for an order — set access_granted and calculate access_expires.
     * Called when order status changes to an allowed download status.
     */
    public static function grantDownloads(string $orderId): void
    {
        if (empty($orderId)) {
            return;
        }

        $db       = Factory::getContainer()->get(DatabaseInterface::class);
        $nullDate = $db->getNullDate();

        // Load download records that haven't been granted yet
        // Check for SQL NULL, null date string, or '0000-00-00 00:00:00'
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_orderdownloads'))
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->where('(' . $db->quoteName('access_granted') . ' IS NULL OR '
                . $db->quoteName('access_granted') . ' = :nullDate OR '
                . $db->quoteName('access_granted') . ' = ' . $db->quote('0000-00-00 00:00:00') . ')')
            ->bind(':orderId', $orderId)
            ->bind(':nullDate', $nullDate);

        $db->setQuery($query);
        $downloads = $db->loadObjectList();

        if (empty($downloads)) {
            return;
        }

        $now    = Factory::getDate();
        $nowSql = $now->toSql();

        foreach ($downloads as $download) {
            $accessExpires = $nullDate;

            // Load product params to get download_expiry (days)
            $productId  = (int) $download->product_id;
            $paramQuery = $db->getQuery(true)
                ->select($db->quoteName('params'))
                ->from($db->quoteName('#__j2commerce_products'))
                ->where($db->quoteName('j2commerce_product_id') . ' = :pid')
                ->bind(':pid', $productId, ParameterType::INTEGER);

            $db->setQuery($paramQuery);
            $rawParams = $db->loadResult();

            if (!empty($rawParams)) {
                $registry   = new Registry($rawParams);
                $expiryDays = (int) $registry->get('download_expiry', 0);

                if ($expiryDays > 0) {
                    $accessExpires = Factory::getDate('+' . $expiryDays . ' days')->toSql();
                }
            }

            $downloadId  = (int) $download->j2commerce_orderdownload_id;
            $updateQuery = $db->getQuery(true)
                ->update($db->quoteName('#__j2commerce_orderdownloads'))
                ->set($db->quoteName('access_granted') . ' = :granted')
                ->set($db->quoteName('access_expires') . ' = :expires')
                ->where($db->quoteName('j2commerce_orderdownload_id') . ' = :id')
                ->bind(':granted', $nowSql)
                ->bind(':expires', $accessExpires)
                ->bind(':id', $downloadId, ParameterType::INTEGER);

            $db->setQuery($updateQuery);
            $db->execute();
        }

        OrderHistoryHelper::add(
            orderId: $orderId,
            comment: OrderHistoryHelper::text('COM_J2COMMERCE_ORDER_DOWNLOAD_PERMISSION_GRANTED'),
        );
    }

    /** Grants orders already sitting in one of the given statuses; a status change is the only other trigger. */
    public static function grantPendingDownloads(array $statusIds): int
    {
        $statusIds = array_filter(array_map('intval', $statusIds), static fn (int $id): bool => $id > 0);
        // An order is created in a New-type status before its download rows exist, so the status path never grants there.
        $statusIds = array_values(array_unique(array_diff($statusIds, OrderStatusHelper::idsOfType(OrderStatusHelper::TYPE_NEW))));

        if ($statusIds === []) {
            return 0;
        }

        $db       = Factory::getContainer()->get(DatabaseInterface::class);
        $nullDate = $db->getNullDate();

        $query = $db->getQuery(true)
            ->select('DISTINCT ' . $db->quoteName('d.order_id'))
            ->from($db->quoteName('#__j2commerce_orderdownloads', 'd'))
            ->join('INNER', $db->quoteName('#__j2commerce_orders', 'o'), $db->quoteName('o.order_id') . ' = ' . $db->quoteName('d.order_id'))
            ->where('(' . $db->quoteName('d.access_granted') . ' IS NULL OR '
                . $db->quoteName('d.access_granted') . ' = :nullDate OR '
                . $db->quoteName('d.access_granted') . ' = ' . $db->quote('0000-00-00 00:00:00') . ')')
            ->whereIn($db->quoteName('o.order_state_id'), $statusIds)
            // The core New row is left out by name as well, for a store where its type was never set.
            ->where($db->quoteName('o.order_state_id') . ' NOT IN (SELECT ' . $db->quoteName('j2commerce_orderstatus_id')
                . ' FROM ' . $db->quoteName('#__j2commerce_orderstatuses')
                . ' WHERE ' . $db->quoteName('orderstatus_name') . ' = ' . $db->quote('J2COMMERCE_NEW') . ')')
            ->bind(':nullDate', $nullDate);

        $orderIds = $db->setQuery($query)->loadColumn();
        $deadline = microtime(true) + 10;
        $granted  = 0;

        foreach ($orderIds as $orderId) {
            // ponytail: 10 s budget; granted rows leave the query, so the next options save resumes.
            if (microtime(true) >= $deadline) {
                Log::add(
                    \sprintf('Pending download grant paused: %d of %d orders done; save the J2Commerce options to continue.', $granted, \count($orderIds)),
                    Log::ERROR,
                    'com_j2commerce'
                );

                break;
            }

            self::grantDownloads((string) $orderId);
            $granted++;
        }

        return $granted;
    }

    /**
     * Reset download limits (limit_count = 0) for all downloads in an order.
     */
    public static function resetDownloadLimits(string $orderId): void
    {
        if (empty($orderId)) {
            return;
        }

        $db   = Factory::getContainer()->get(DatabaseInterface::class);
        $zero = 0;

        $query = $db->getQuery(true)
            ->update($db->quoteName('#__j2commerce_orderdownloads'))
            ->set($db->quoteName('limit_count') . ' = :zero')
            ->where($db->quoteName('order_id') . ' = :orderId')
            ->bind(':zero', $zero, ParameterType::INTEGER)
            ->bind(':orderId', $orderId);

        $db->setQuery($query);
        $db->execute();

        OrderHistoryHelper::add(
            orderId: $orderId,
            comment: OrderHistoryHelper::text('COM_J2COMMERCE_ORDER_DOWNLOAD_LIMIT_RESET'),
        );
    }

    /**
     * One row per downloadable file in an order, carrying the same availability rules the
     * download endpoint enforces. Every surface that offers a link reads them from here, so
     * an offered link and the endpoint that answers it can never disagree. The order-state
     * half of that promise comes from allowedDownloadStatuses(), which the endpoint reads
     * through isOrderStatusAllowed().
     *
     * @return  list<object>
     */
    public static function getOrderDownloads(string $orderId): array
    {
        if ($orderId === '') {
            return [];
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true)
            ->select($db->quoteName([
                'd.j2commerce_orderdownload_id',
                'd.order_id',
                'd.product_id',
                'd.limit_count',
                'd.access_granted',
                'd.access_expires',
                'f.j2commerce_productfile_id',
                'f.product_file_display_name',
                'f.product_file_save_name',
            ]))
            ->select($db->quoteName('p.params', 'product_params'))
            ->from($db->quoteName('#__j2commerce_orderdownloads', 'd'))
            ->join('INNER', $db->quoteName('#__j2commerce_productfiles', 'f')
                . ' ON ' . $db->quoteName('f.product_id') . ' = ' . $db->quoteName('d.product_id'))
            ->join('INNER', $db->quoteName('#__j2commerce_orders', 'o')
                . ' ON ' . $db->quoteName('o.order_id') . ' = ' . $db->quoteName('d.order_id'))
            ->join('LEFT', $db->quoteName('#__j2commerce_products', 'p')
                . ' ON ' . $db->quoteName('p.j2commerce_product_id') . ' = ' . $db->quoteName('d.product_id'))
            ->where($db->quoteName('d.order_id') . ' = :orderId')
            ->bind(':orderId', $orderId)
            ->order($db->quoteName('f.j2commerce_productfile_id') . ' ASC');

        // Same order-status gate the account Downloads list applies, so a link is never
        // offered for an order the endpoint would refuse to serve.
        $statusIds = self::allowedDownloadStatuses();

        if ($statusIds !== []) {
            $placeholders = [];

            // bind() takes its value by reference, so each placeholder must name its own
            // array slot rather than a loop variable every iteration would overwrite.
            foreach (array_keys($statusIds) as $i) {
                $placeholders[] = ':dlStatus' . $i;
                $query->bind(':dlStatus' . $i, $statusIds[$i], ParameterType::INTEGER);
            }

            $query->where($db->quoteName('o.order_state_id') . ' IN (' . implode(',', $placeholders) . ')');
        }

        $db->setQuery($query);
        $rows = $db->loadObjectList() ?: [];

        $nullDate = $db->getNullDate();
        $now      = time();

        foreach ($rows as $row) {
            $granted = (string) ($row->access_granted ?? '');
            $expires = (string) ($row->access_expires ?? '');

            $row->pending = $granted === '' || $granted === $nullDate || $granted === '0000-00-00 00:00:00';
            $row->expired = !$row->pending
                && $expires !== '' && $expires !== $nullDate && $expires !== '0000-00-00 00:00:00'
                && strtotime($expires) < $now;

            $limit      = empty($row->product_params)
                ? 0
                : (int) (new Registry($row->product_params))->get('download_limit', 0);
            $limitCount = (int) ($row->limit_count ?? 0);

            $row->limit_reached = $limit > 0 && $limitCount >= $limit;
            $row->remaining     = $limit > 0 ? max(0, $limit - $limitCount) : -1;
            $row->can_download  = !$row->pending && !$row->expired && !$row->limit_reached
                && !empty($row->product_file_save_name);
        }

        return $rows;
    }

    /**
     * Whether an order in this state is inside the `download_orderstatuses` window.
     * The download endpoint asks this before serving so it applies the same predicate
     * getOrderDownloads() filters the listing on.
     */
    public static function isOrderStatusAllowed(int $orderStateId): bool
    {
        $statusIds = self::allowedDownloadStatuses();

        return $statusIds === [] || \in_array($orderStateId, $statusIds, true);
    }

    /**
     * Order states downloads are released in, from `download_orderstatuses`.
     * An empty list means the setting places no restriction.
     *
     * @return  list<int>
     */
    private static function allowedDownloadStatuses(): array
    {
        $configured = ComponentHelper::getParams('com_j2commerce')->get('download_orderstatuses', '');

        if (empty($configured)) {
            return [];
        }

        $statusIds = \is_array($configured)
            ? array_map('intval', $configured)
            : array_map('intval', explode(',', (string) $configured));

        return array_values(array_filter($statusIds, static fn (int $id): bool => $id > 0));
    }

    /**
     * Get the download limit for a product from its params.
     * Returns 0 for unlimited, >0 for limited.
     */
    public static function getDownloadLimit(int $productId): int
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        $query = $db->getQuery(true)
            ->select($db->quoteName('params'))
            ->from($db->quoteName('#__j2commerce_products'))
            ->where($db->quoteName('j2commerce_product_id') . ' = :pid')
            ->bind(':pid', $productId, ParameterType::INTEGER);

        $db->setQuery($query);
        $rawParams = $db->loadResult();

        if (empty($rawParams)) {
            return 0;
        }

        return (int) (new Registry($rawParams))->get('download_limit', 0);
    }

    /**
     * Allowed local roots for downloadable-product files: the configured attachments
     * folder plus every directory configured under image_directories (the same roots the
     * Files tab's own upload picker offers). Absolute (native separators, unresolved).
     *
     * @return  list<string>
     */
    public static function allowedDownloadRoots(): array
    {
        $roots = [];

        // Read through ConfigHelper so this reader normalises the value the way the installer
        // and the upload paths do. Reading it raw meant a Windows-typed 'files\com_j2commerce'
        // named one literal directory here, whose realpath() fails on Linux and dropped the
        // attachment root from the union without a word.
        $attach = self::sanitizeRootSegment(ConfigHelper::getAttachmentPath())
            ?? AttachmentDenyFileHelper::defaultPath();

        $candidates = array_merge([$attach], ConfigHelper::getImageDirectoryPaths());

        foreach (array_unique($candidates) as $candidate) {
            $root = self::sanitizeRootSegment($candidate);

            // Absolute roots are not servable by the download endpoint, which always
            // resolves stored paths against JPATH_SITE.
            if ($root === null || $root === '' || preg_match('#^(?:/|[a-zA-Z]:)#', $root)) {
                continue;
            }

            $roots[] = JPATH_SITE . '/' . $root;
        }

        return $roots;
    }

    /**
     * Segment scan, not a whole-string compare: 'files/../..' passed a whole-string test
     * intact and resolved to the site's parent, at which point the prefix test in
     * isAllowedResolvedPath() accepted everything beneath it. A '.' segment carries no
     * traversal, so it is dropped rather than treated as hostile — rejecting it would send
     * a working 'files/./x' to the caller's fallback and break its downloads.
     *
     * @return  string|null  Null when the path is empty or carries a '..' segment.
     */
    private static function sanitizeRootSegment(string $path): ?string
    {
        $segments = array_filter(
            explode('/', $path),
            static fn (string $segment): bool => $segment !== '' && $segment !== '.'
        );

        if ($segments === [] || \in_array('..', $segments, true)) {
            return null;
        }

        return implode('/', $segments);
    }

    /** Save-side validation: the path must resolve inside an allowed root. */
    public static function isAllowedLocalPath(string $path): bool
    {
        $normalized = str_replace('\\', '/', $path);

        if (str_starts_with($normalized, '/') || preg_match('#^[a-zA-Z]:#', $normalized)) {
            return false;
        }

        if (preg_match('#(?:^|/)\.\.(?:/|$)#', $normalized) || preg_match('#(?:^|/)\.[^/]#', $normalized)) {
            return false;
        }

        if (basename($normalized) === 'configuration.php') {
            return false;
        }

        $sitePrefix = rtrim(str_replace('\\', '/', JPATH_SITE), '/') . '/';

        foreach (self::allowedDownloadRoots() as $root) {
            $root = rtrim(str_replace('\\', '/', $root), '/') . '/';

            // Express the root site-relative: stored paths are site-relative.
            if (str_starts_with($root, $sitePrefix)) {
                $root = substr($root, \strlen($sitePrefix));
            } elseif (preg_match('#^(?:/|[a-zA-Z]:)#', $root)) {
                // Root outside the site — a relative path can never point into it.
                continue;
            }

            if ($root !== '' && str_starts_with($normalized, $root)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sink-side validation of a realpath-resolved product file: must resolve inside
     * an allowed root and not be configuration.php. Dotfile segments are checked by
     * the caller against the stored relative path (the server prefix may legitimately
     * contain dot-leading segments on some hosts).
     */
    public static function isAllowedResolvedPath(string $realPath): bool
    {
        if (basename($realPath) === 'configuration.php') {
            return false;
        }

        foreach (self::allowedDownloadRoots() as $root) {
            $resolved = @realpath($root);

            if ($resolved !== false && str_starts_with($realPath, $resolved . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Deny direct web access to stored downloadable files, one rule set per directory.
     *
     * The attachment root is denied wholesale by the installer, but 'images' is an allowed
     * download root too, and the Files tab defaults its upload folder to the first
     * configured image directory — so a download routinely lands in the very directory the
     * storefront serves its product images from. The rules therefore name the files
     * individually rather than denying the tree, which is what lets a shared directory be
     * covered at all. Reads are unaffected: the endpoint streams the file through PHP and
     * never over HTTP.
     *
     * @param   list<string>  $storedPaths  Site-relative stored paths.
     *
     * @since  6.6.0
     */
    public static function protectStoredFiles(array $storedPaths, ?callable $trace = null): void
    {
        self::withRulesLock(static fn () => self::writeProtectedFiles($storedPaths, $trace));
    }

    /**
     * Serialises the read-merge-write of the per-file rules: two uploads landing together
     * would otherwise each write "recorded + itself" and the later one drop the other's name.
     * A blocking file lock in the site's temp folder serialises every writer on this host (it
     * has no timeout); the database lock taken after it covers writers on other web nodes.
     * Both are always taken in that order, so the two cannot deadlock against each other.
     */
    private static function withRulesLock(callable $write): void
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $scope = substr(md5(JPATH_SITE . '.' . $db->getPrefix()), 0, 8);
        $name  = 'j2c' . $scope . ':downloadrules';
        $held  = false;

        try {
            $tmp = (string) Factory::getApplication()->get('tmp_path', '');
        } catch (\Throwable) {
            $tmp = '';
        }

        $tmp  = rtrim($tmp !== '' && is_dir($tmp) ? $tmp : sys_get_temp_dir(), '/\\');
        $file = @fopen($tmp . '/j2c' . $scope . '-downloadrules.lock', 'c');

        if ($file === false || !flock($file, LOCK_EX)) {
            Log::add('Download rule file lock failed: ' . $tmp, Log::WARNING, 'com_j2commerce');
        }

        try {
            $query = $db->getQuery(true)->select('GET_LOCK(:name, 10)')->bind(':name', $name);
            $held  = (int) $db->setQuery($query)->loadResult() === 1;
        } catch (\Throwable $e) {
            Log::add('Download rule lock failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
        }

        try {
            $write();
        } finally {
            if ($held) {
                try {
                    $db->setQuery($db->getQuery(true)->select('RELEASE_LOCK(:name)')->bind(':name', $name))->loadResult();
                } catch (\Throwable $e) {
                    Log::add('Download rule lock release failed: ' . $e->getMessage(), Log::WARNING, 'com_j2commerce');
                }
            }

            if (\is_resource($file)) {
                flock($file, LOCK_UN);
                fclose($file);
            }
        }
    }

    /** @param  list<string>  $storedPaths */
    private static function writeProtectedFiles(array $storedPaths, ?callable $trace): void
    {
        $byDir = [];

        foreach ($storedPaths as $storedPath) {
            if ($resolved = self::resolveStoredFile((string) $storedPath)) {
                $byDir[$resolved[0]][$resolved[1]] = $resolved[1];
            }
        }

        if ($byDir === []) {
            return;
        }

        $recorded = self::recordedFilePaths();

        if ($recorded === null) {
            AttachmentDenyFileHelper::warn(
                $trace,
                'left the existing rules in place: the recorded file list could not be read',
                'The list of stored downloadable files could not be read, so the rules in '
                    . implode(', ', array_keys($byDir)) . ' were left as they are. Rewriting them from '
                    . 'this save alone would have dropped the other downloads they name.'
            );

            return;
        }

        // A rule file names every downloadable file in its directory, so one built from
        // this save alone would drop the siblings already recorded beside them.
        foreach ($recorded as $recordedPath) {
            $resolved = self::resolveStoredFile($recordedPath);

            if ($resolved !== null && isset($byDir[$resolved[0]])) {
                $byDir[$resolved[0]][$resolved[1]] = $resolved[1];
            }
        }

        foreach ($byDir as $dir => $names) {
            // A file denied at upload is not recorded until its product is saved; a write never drops it.
            foreach (self::stillDenied($dir) as $name) {
                $names[$name] = $name;
            }

            AttachmentDenyFileHelper::writeDownloadFileDeny($dir, array_values($names), $trace);
        }
    }

    /**
     * Names the directory's rules already deny whose file is still on disk.
     *
     * @return  list<string>
     */
    private static function stillDenied(string $dir): array
    {
        return array_values(array_filter(
            AttachmentDenyFileHelper::deniedDownloadNames($dir),
            static fn (string $name): bool => is_file($dir . \DIRECTORY_SEPARATOR . $name)
        ));
    }

    /**
     * Cover every file already recorded, for directories that predate the save-side write.
     *
     * @since  6.6.0
     */
    public static function protectRecordedFiles(?callable $trace = null): void
    {
        $recorded = self::recordedFilePaths();

        if ($recorded === null) {
            AttachmentDenyFileHelper::warn(
                $trace,
                'stored downloadable files were not checked: the recorded file list could not be read',
                'The list of stored downloadable files could not be read, so this run did not check that '
                    . 'they are denied direct web access.'
            );

            return;
        }

        self::protectStoredFiles($recorded, $trace);
    }

    /**
     * Rebuild the rules of the directories rows just deleted were stored in, so a name the
     * component no longer records stops being named in them, and a directory left holding no
     * recorded download loses the rule files this component put there rather than keeping
     * them for good.
     *
     * A removed row does not remove the file from disk, so a name dropped here is a file
     * that goes back to being served — the same outcome the next save in that directory
     * already produced, arrived at when the row went rather than whenever something else
     * happened to rewrite it.
     *
     * @param   list<string>  $removedPaths  Site-relative stored paths of the rows just deleted.
     *
     * @since  6.6.0
     */
    public static function releaseStoredFiles(array $removedPaths, ?callable $trace = null): void
    {
        self::withRulesLock(static fn () => self::writeReleasedFiles($removedPaths, $trace));
    }

    /** @param  list<string>  $removedPaths */
    private static function writeReleasedFiles(array $removedPaths, ?callable $trace): void
    {
        $dirs    = [];
        $removed = [];

        foreach ($removedPaths as $removedPath) {
            if ($dir = self::resolveStoredDir((string) $removedPath)) {
                $dirs[$dir]                                                             = $dir;
                $removed[$dir][basename(str_replace('\\', '/', (string) $removedPath))] = true;
            }
        }

        if ($dirs === []) {
            return;
        }

        $recorded = self::recordedFilePaths();

        if ($recorded === null) {
            AttachmentDenyFileHelper::warn(
                $trace,
                'left the existing rules in place: the recorded file list could not be read',
                'The list of stored downloadable files could not be read, so the rules in '
                    . implode(', ', $dirs) . ' still name a file that is no longer stored.'
            );

            return;
        }

        $byDir = [];

        foreach ($recorded as $recordedPath) {
            if ($resolved = self::resolveStoredFile($recordedPath)) {
                $byDir[$resolved[0]][$resolved[1]] = $resolved[1];
            }
        }

        foreach ($dirs as $dir) {
            // Only the removed rows' names are released; an upload not yet saved to a product stays denied.
            foreach (self::stillDenied($dir) as $name) {
                if (!isset($removed[$dir][$name])) {
                    $byDir[$dir][$name] = $name;
                }
            }

            if (isset($byDir[$dir])) {
                AttachmentDenyFileHelper::writeDownloadFileDeny($dir, array_values($byDir[$dir]), $trace);

                continue;
            }

            AttachmentDenyFileHelper::removeDownloadFileDeny($dir, $trace);
        }
    }

    /**
     * The directory of a stored path, for a row whose file may already be gone.
     *
     * @return  string|null  Absolute directory, or null when it sits under no allowed root.
     */
    private static function resolveStoredDir(string $storedPath): ?string
    {
        if ($storedPath === '' || preg_match('#^[a-z][a-z0-9+.-]*://#i', $storedPath)) {
            return null;
        }

        $dir = @realpath(\dirname(JPATH_SITE . '/' . str_replace('\\', '/', $storedPath)));

        if ($dir === false || !is_dir($dir)) {
            return null;
        }

        // isAllowedResolvedPath() judges a file inside a root, so it is asked about the rule
        // file this directory would carry rather than about the directory itself.
        return self::isAllowedResolvedPath($dir . \DIRECTORY_SEPARATOR . '.htaccess') ? $dir : null;
    }

    /**
     * @return  array{0: string, 1: string}|null  Absolute directory and file name, or null
     *                                            when the path names no local file under an allowed root.
     */
    private static function resolveStoredFile(string $storedPath): ?array
    {
        // A scheme URI is delivered by a plugin, not read off local disk.
        if ($storedPath === '' || preg_match('#^[a-z][a-z0-9+.-]*://#i', $storedPath)) {
            return null;
        }

        $realFile = @realpath(JPATH_SITE . '/' . str_replace('\\', '/', $storedPath));

        if ($realFile === false || !is_file($realFile) || !self::isAllowedResolvedPath($realFile)) {
            return null;
        }

        return [\dirname($realFile), basename($realFile)];
    }

    /**
     * @return  list<string>|null  Null when the rows could not be read, which is not the
     *                             same answer as none being recorded: a rule file names
     *                             every download in its directory, so an empty list read
     *                             off a failure would rewrite a wide ruleset as a narrow one.
     */
    private static function recordedFilePaths(): ?array
    {
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        try {
            $query = $db->getQuery(true)
                ->select('DISTINCT ' . $db->quoteName('product_file_save_name'))
                ->from($db->quoteName('#__j2commerce_productfiles'));

            $db->setQuery($query);

            return array_map('strval', $db->loadColumn() ?: []);
        } catch (\Throwable) {
            // The table does not exist yet during a first install, and no caller may die here.
            return null;
        }
    }
}
