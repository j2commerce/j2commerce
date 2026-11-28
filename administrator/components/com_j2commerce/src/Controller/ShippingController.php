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

use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\ShipperHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Session\Session;

class ShippingController extends BaseController
{
    private const MAX_PREVIEW_LINES = 50;

    private const MAX_PREVIEW_QTY = 500;

    public function previewPacking(): void
    {
        if (!Session::checkToken()) {
            $this->sendJson(['success' => false, 'error' => Text::_('JINVALID_TOKEN')]);
            return;
        }

        $user = $this->app->getIdentity();

        if (!$user || $user->guest || !J2CommerceHelper::canAccess('j2commerce.editsetup')) {
            $this->sendJson(['success' => false, 'error' => Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN')]);
            return;
        }

        $testItems   = json_decode($this->input->post->getString('test_items', '[]'), true) ?: [];
        $customBoxes = json_decode($this->input->post->getString('custom_boxes', '[]'), true) ?: [];

        // The packer places every unit one at a time, so the preview is bounded to a test-sized order.
        $testItems   = \is_array($testItems) ? \array_slice($testItems, 0, self::MAX_PREVIEW_LINES) : [];
        $customBoxes = \is_array($customBoxes) ? \array_slice($customBoxes, 0, self::MAX_PREVIEW_LINES) : [];

        $testItems = array_values(array_map(
            static fn (array $item): array => ['qty' => min(self::MAX_PREVIEW_QTY, max(1, (int) ($item['qty'] ?? 1)))] + $item,
            array_filter($testItems, 'is_array')
        ));

        if (empty($testItems)) {
            $this->sendJson(['success' => false, 'error' => Text::_('COM_J2COMMERCE_ERR_NO_TEST_ITEMS')]);
            return;
        }

        $options = [
            'weight_unit_id' => $this->input->post->getInt('weight_unit_id', 1),
            'length_unit_id' => $this->input->post->getInt('length_unit_id', 1),
        ];

        try {
            $result = ShipperHelper::previewPacking($customBoxes, $testItems, $options);
            $this->sendJson($result);
        } catch (\Throwable $e) {
            Log::add($e->getMessage(), Log::ERROR, 'com_j2commerce');
            $this->sendJson(['success' => false, 'error' => Text::_('COM_J2COMMERCE_ERR_GENERIC')]);
        }
    }

    private function sendJson(array $data): void
    {
        $app = Factory::getApplication();
        $app->setHeader('Content-Type', 'application/json; charset=utf-8');
        $app->sendHeaders();
        echo json_encode($data);
        $app->close();
    }
}
