<?php

/**
 * @package     J2Commerce
 * @subpackage  com_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Component\J2commerce\Site\Controller;

\defined('_JEXEC') or die;

use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ProductHelper;
use J2Commerce\Component\J2commerce\Administrator\Service\ProductService;
use J2Commerce\Component\J2commerce\Site\Helper\ProductVisibilityHelper;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Language\LanguageFactoryInterface;
use Joomla\CMS\Language\LanguageHelper;
use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Uri\Uri;

class ProductController extends BaseController
{
    public function update(): void
    {
        $app       = Factory::getApplication();
        $productId = $app->getInput()->getInt('product_id', 0);

        header('Content-Type: application/json; charset=utf-8');

        self::matchLanguageToReferer($app);

        // A product the visitor may not see reports as missing, never as forbidden.
        if (!$productId || !ProductVisibilityHelper::isViewable($productId)) {
            echo json_encode(['error' => Text::_('COM_J2COMMERCE_ERROR_PRODUCT_NOT_FOUND')]);
            $app->close();
            return;
        }

        $product = ProductHelper::getFullProduct($productId);

        if (!$product) {
            echo json_encode(['error' => Text::_('COM_J2COMMERCE_ERROR_PRODUCT_NOT_FOUND')]);
            $app->close();
            return;
        }

        $service  = new ProductService();
        $behavior = $service->getBehavior($product->product_type);

        $model = $app->bootComponent('com_j2commerce')
            ->getMVCFactory()
            ->createModel('Products', 'Administrator', ['ignore_request' => true]);

        $result = $behavior->onUpdateProduct($model, $product);

        // The rendered layouts already hold price output to canShowPrice(); this response is the last surface that did not.
        if (\is_array($result) && !ProductHelper::canShowPrice(J2CommerceHelper::config()->getParams())) {
            unset($result['pricing'], $result['price'], $result['afterDisplayPrice']);
        }

        echo json_encode($result);
        $app->close();
    }

    /**
     * Core scripts send "lang" with this AJAX request, which the language filter
     * resolves itself. Other callers (third-party or cached older scripts) send
     * none, so the language filter can resolve them to the site's default
     * language rather than the one the visitor is actually browsing in.
     * For those, the calling page's own URL — its "return" field, or the Referer
     * header when that's absent — normally carries the language, as a path segment
     * or a "lang" parameter, so use it to switch the active language before any
     * Text:: string is produced. This never touches the request's own URL, so it
     * cannot trigger the SEF router's redirect logic.
     */
    private static function matchLanguageToReferer(CMSApplicationInterface $app): void
    {
        if (!$app instanceof SiteApplication || !Multilanguage::isEnabled()) {
            return;
        }

        $return = (string) $app->getInput()->get('return', '', 'base64');
        $url    = $return !== '' ? (string) base64_decode($return) : $app->getInput()->server->getString('HTTP_REFERER', '');

        // A "lang" query parameter is how the language travels with SEF off, and wins over the path with SEF on.
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $segment = \is_string($query['lang'] ?? null) ? $query['lang'] : '';

        if ($segment === '') {
            // The language segment follows the site's subfolder (if any), and index.php when URL rewriting is off.
            $path     = (string) parse_url($url, PHP_URL_PATH);
            $basePath = Uri::root(true) . '/';

            // The appended slash also matches the bare subfolder URL.
            if (str_starts_with($path . '/', $basePath)) {
                $path = substr($path, \strlen($basePath));
            }

            $path    = (string) preg_replace('#^index\.php(/|$)#', '', ltrim($path, '/'));
            $segment = strtok($path, '/') ?: '';
        }

        // Usually the URL code ("fr"), but "lang" may also hold the full tag ("fr-FR").
        $match = LanguageHelper::getLanguages('sef')[strtolower($segment)]
            ?? LanguageHelper::getLanguages('lang_code')[$segment]
            ?? null;

        if ($match === null) {
            return;
        }

        $tag = $match->lang_code;

        if ($tag === $app->getLanguage()->getTag()) {
            return;
        }

        $language = Factory::getContainer()->get(LanguageFactoryInterface::class)
            ->createLanguage($tag, (bool) $app->get('debug_lang'));

        $folders = [];

        foreach ($app->getLanguage()->getPaths() as $extension => $files) {
            [$type, $group, $element] = array_pad(explode('_', $extension, 3), 3, '');

            // A component or plugin may hold this language only in its own folder, which is not
            // among the loaded files when the global folder satisfied the first load.
            $own = match ($type) {
                'com'   => [JPATH_SITE . '/components/' . $extension],
                'plg'   => [JPATH_PLUGINS . '/' . $group . '/' . $element],
                default => [],
            };

            // Each loaded file sits three levels below its base folder. Later folders win.
            $folders[$extension] = [...$own, ...array_map(static fn (string $file): string => \dirname($file, 3), array_keys($files))];
        }

        // All the en-GB fallbacks go first, so one folder's English cannot overwrite another's translation.
        $tags = $app->get('debug_lang') ? [$tag] : ['en-GB', $tag];

        foreach ($tags as $loadTag) {
            foreach ($folders as $extension => $bases) {
                foreach ($bases as $base) {
                    $language->load($extension, $base, $loadTag);
                }
            }
        }

        // Text:: reads Factory::$language, not the application's language object.
        Factory::$language = $language;
        $app->loadLanguage($language);
    }
}
