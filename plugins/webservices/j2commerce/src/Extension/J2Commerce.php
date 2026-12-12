<?php

/**
 * @package     J2Commerce
 * @subpackage  plg_webservices_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\WebServices\J2Commerce\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Event\Application\BeforeApiRouteEvent;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\ApiRouter;
use Joomla\Event\SubscriberInterface;
use Joomla\Router\Route;

final class J2Commerce extends CMSPlugin implements SubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            'onBeforeApiRoute' => 'onBeforeApiRoute',
        ];
    }

    public function onBeforeApiRoute(BeforeApiRouteEvent $event): void
    {
        $router    = $event->getRouter();
        $component = ['component' => 'com_j2commerce'];

        // Products — authenticated (createCRUDRoutes defaults $publicGets to false)
        $router->createCRUDRoutes('v1/j2commerce/products', 'products', $component);

        // Orders — authenticated
        $router->createCRUDRoutes('v1/j2commerce/orders', 'orders', $component);

        // Customers — authenticated
        $router->createCRUDRoutes('v1/j2commerce/customers', 'customers', $component);

        // Inventory — authenticated
        $router->createCRUDRoutes('v1/j2commerce/inventory', 'inventory', $component);

        // Coupons — authenticated CRUD
        $router->createCRUDRoutes('v1/j2commerce/coupons', 'coupons', $component);

        // Vouchers — authenticated CRUD
        $router->createCRUDRoutes('v1/j2commerce/vouchers', 'vouchers', $component);

        // Catalog reference data — authenticated
        $router->createCRUDRoutes('v1/j2commerce/manufacturers', 'manufacturers', $component);
        $router->createCRUDRoutes('v1/j2commerce/currencies', 'currencies', $component);
        $router->createCRUDRoutes('v1/j2commerce/countries', 'countries', $component);
        $router->createCRUDRoutes('v1/j2commerce/zones', 'zones', $component);

        // Product filters — authenticated, read only
        $router->addRoutes([
            new Route(['GET'], 'v1/j2commerce/filters', 'filters.displayList', [], array_merge(['public' => false], $component)),
            new Route(['GET'], 'v1/j2commerce/filters/:id', 'filters.displayItem', ['id' => '(\d+)'], array_merge(['public' => false], $component)),
        ]);

        // Shipping & Payment — authenticated
        $router->createCRUDRoutes('v1/j2commerce/shippingmethods', 'shippingmethods', $component);
        $router->createCRUDRoutes('v1/j2commerce/paymentmethods', 'paymentmethods', $component);

        // Tax — authenticated
        $router->createCRUDRoutes('v1/j2commerce/taxprofiles', 'taxprofiles', $component);
        $router->createCRUDRoutes('v1/j2commerce/taxrates', 'taxrates', $component);

        // Order statuses — authenticated
        $router->createCRUDRoutes('v1/j2commerce/orderstatuses', 'orderstatuses', $component);

        // Nested & custom routes
        $this->createNestedRoutes($router, $component);
        $this->createReportRoutes($router, $component);
        $this->createConfigRoutes($router, $component);
    }

    private function createNestedRoutes(ApiRouter $router, array $defaults): void
    {
        $private = array_merge(['public' => false], $defaults);

        $router->addRoutes([
            // Voucher balance adjustment + own gift cards (issue #1299 T5.2/T5.3)
            new Route(['POST'], 'v1/j2commerce/vouchers/:id/adjust', 'vouchers.adjust', ['id' => '(\d+)'], $private),
            new Route(['GET'], 'v1/j2commerce/vouchers/mine', 'vouchers.mine', [], $private),

            // Order items
            new Route(['GET'], 'v1/j2commerce/orders/:id/items', 'orderitems.displayList', ['id' => '(\d+)'], $private),

            // Order history — read only. The POST twin resolved an Orderhistory model that
            // has never existed (only OrderhistoriesModel does), so it 500'd after passing
            // every gate. Status changes that write history go through orders/:id/status.
            new Route(['GET'], 'v1/j2commerce/orders/:id/history', 'orderhistories.displayList', ['id' => '(\d+)'], $private),

            // Admin notes — the admin_note history lines, read and add
            new Route(['GET'], 'v1/j2commerce/orders/:id/notes', 'ordernotes.displayList', ['id' => '\d+'], $private),
            new Route(['POST'], 'v1/j2commerce/orders/:id/notes', 'ordernotes.add', ['id' => '\d+'], $private),

            // Fulfilment (issue #1187) — ship-to detail + event-safe status + tracking write + label
            new Route(['GET'], 'v1/j2commerce/orders/:id/fulfilment', 'orderfulfilment.displayItem', ['id' => '(\d+)'], $private),
            new Route(['POST'], 'v1/j2commerce/orders/:id/status', 'orderfulfilment.changeStatus', ['id' => '(\d+)'], $private),
            new Route(['POST'], 'v1/j2commerce/orders/:id/tracking', 'orderfulfilment.saveTracking', ['id' => '(\d+)'], $private),
            new Route(['POST'], 'v1/j2commerce/orders/:id/label', 'orderfulfilment.createLabel', ['id' => '(\d+)'], $private),

            // Product variants: the list stays on the variants resource; writes go through the
            // product's type handler and answer with the product, whose `variants` block carries the ids.
            // Rules are bare patterns: Route wraps each in its own capture group, so a '(\d+)' rule
            // doubles the group and the second var of a route reads the first var's inner match.
            new Route(['GET'], 'v1/j2commerce/products/:id/variants', 'variants.displayList', ['id' => '(\d+)'], $private),
            new Route(['POST'], 'v1/j2commerce/products/:id/variants', 'products.createVariant', ['id' => '\d+'], $private),
            new Route(['PATCH'], 'v1/j2commerce/products/:id/variants/:vid', 'products.updateVariant', ['id' => '\d+', 'vid' => '\d+'], $private),
            new Route(['DELETE'], 'v1/j2commerce/products/:id/variants/:vid', 'products.deleteVariant', ['id' => '\d+', 'vid' => '\d+'], $private),

            // Product duplicate and type change: the admin Duplicate and Change Product Type, answering with the product
            new Route(['POST'], 'v1/j2commerce/products/:id/duplicate', 'products.duplicate', ['id' => '\d+'], $private),
            new Route(['POST'], 'v1/j2commerce/products/:id/type', 'products.changeType', ['id' => '\d+'], $private),

            // Customer addresses
            new Route(['GET'], 'v1/j2commerce/customers/:id/addresses', 'addresses.displayList', ['id' => '(\d+)'], $private),

            // Customer orders
            new Route(['GET'], 'v1/j2commerce/customers/:id/orders', 'customerorders.displayList', ['id' => '(\d+)'], $private),

            // Country zones
            new Route(['GET'], 'v1/j2commerce/countries/:id/zones', 'zones.displayList', ['id' => '(\d+)'], $private),
        ]);
    }

    private function createReportRoutes(ApiRouter $router, array $defaults): void
    {
        $private = array_merge(['public' => false], $defaults);

        $router->addRoutes([
            new Route(['GET'], 'v1/j2commerce/reports/sales', 'reports.displayList', [], array_merge($private, ['report_type' => 'sales'])),
            new Route(['GET'], 'v1/j2commerce/reports/products', 'reports.displayList', [], array_merge($private, ['report_type' => 'products'])),
            new Route(['GET'], 'v1/j2commerce/reports/customers', 'reports.displayList', [], array_merge($private, ['report_type' => 'customers'])),
            new Route(['GET'], 'v1/j2commerce/reports/inventory', 'reports.displayList', [], array_merge($private, ['report_type' => 'inventory'])),
        ]);
    }

    private function createConfigRoutes(ApiRouter $router, array $defaults): void
    {
        $private = array_merge(['public' => false], $defaults);

        $router->addRoutes([
            new Route(['GET'], 'v1/j2commerce/config', 'config.displayList', [], $private),
        ]);
    }
}
