<?php

/**
 * @package     J2Commerce
 * @subpackage  plg_j2commerce_payment_banktransfer
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\J2Commerce\PaymentBanktransfer\Extension;

use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2htmlHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderHistoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderPayGrantHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderPaymentHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderStatusHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\RedemptionHelper;
use J2Commerce\Component\J2commerce\Administrator\Library\Plugins\Base;
use J2Commerce\Component\J2commerce\Administrator\Library\Plugins\Payment;
use J2Commerce\Component\J2commerce\Administrator\Library\Plugins\PluginLayoutTrait;
use J2Commerce\Component\J2commerce\Site\Helper\CheckoutContextHelper;
use Joomla\CMS\Event\Model\PrepareFormEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

final class PaymentBanktransfer extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;
    use PluginLayoutTrait;

    protected $autoloadLanguage = true;

    protected $_element = 'payment_banktransfer';

    protected $_type = 'j2commerce';

    private ?Payment $payment = null;

    private ?Base $base = null;

    /** Stored for lazy init of Payment/Base helpers. */
    private DispatcherInterface $pluginDispatcher;
    private array $pluginConfig;

    public function __construct(
        DispatcherInterface $dispatcher,
        array $config,
        private Language $language,
        DatabaseInterface $db
    ) {
        parent::__construct($dispatcher, $config);

        $this->pluginDispatcher = $dispatcher;
        $this->pluginConfig     = $config;
        $this->setDatabase($db);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'onContentPrepareForm'                  => 'onContentPrepareForm',
            'onJ2CommerceAcceptSubscriptionPayment' => 'onAcceptSubscriptionPayment',
            'onJ2CommerceProcessRenewalPayment'     => 'onProcessRenewalPayment',
            'onJ2CommerceCalculateFees'             => 'onCalculateFees',
            'onJ2CommerceGetPaymentPlugins'         => 'onGetPaymentPlugins',
            'onJ2CommercePrePayment'                => 'onPrePayment',
            'onJ2CommercePostPayment'               => 'onPostPayment',
        ];
    }

    public function onAcceptSubscriptionPayment(Event $event): void
    {
        $element = $event->getArguments()[0] ?? null;

        if ($element !== $this->_element) {
            return;
        }

        $result   = $event->getArgument('result', []);
        $result[] = true;
        $event->setArgument('result', $result);
    }

    public function onProcessRenewalPayment(Event $event): void
    {
        // Bank transfer requires manual confirmation — no auto-renewal processing
    }

    public function onCalculateFees(Event $event): void
    {
        $args    = $event->getArguments();
        $element = $args[0] ?? null;
        $order   = $args[1] ?? null;

        if ($element !== $this->_element || $order === null) {
            return;
        }

        $paymentMethod = '';

        if (method_exists($order, 'get_payment_method')) {
            $paymentMethod = $order->get_payment_method();
        } elseif (isset($order->orderpayment_type)) {
            $paymentMethod = $order->orderpayment_type;
        }

        if ($paymentMethod !== $this->_element) {
            return;
        }

        // Inclusive prices already carry the shipping tax inside order_shipping.
        $isIncludingTax   = (int) J2CommerceHelper::config()->get('config_including_tax', 0);
        $total            = $order->order_subtotal + $order->order_shipping + ($isIncludingTax ? 0.0 : $order->order_shipping_tax);
        $surcharge        = 0.0;
        $surchargePercent = (float) $this->params->get('surcharge_percent', 0);
        $surchargeFixed   = (float) $this->params->get('surcharge_fixed', 0);

        if ($surchargePercent > 0) {
            $surcharge += ($total * $surchargePercent) / 100;
        }

        if ($surchargeFixed > 0) {
            $surcharge += $surchargeFixed;
        }

        if ($surcharge > 0) {
            $name       = $this->params->get('surcharge_name', Text::_('COM_J2COMMERCE_CART_SURCHARGE'));
            $taxClassId = $this->params->get('surcharge_tax_class_id', '');
            // PHP 8's number/non-numeric-string comparison rules make a bare `$taxClassId > 0`
            // true for an unset ('') tax class ('' casts the right side to "0" and "0" > "" by
            // string comparison), the opposite of "no tax class selected". !empty() first,
            // matching the payment_cash / payment_moneyorder plugins exactly.
            $taxable    = !empty($taxClassId) && (int) $taxClassId > 0;
            $order->add_fee($name, round($surcharge, 2), $taxable, $taxClassId);
        }
    }

    public function onGetPaymentPlugins(Event $event): void
    {
        $result   = $event->getArgument('result', []);
        $result[] = [
            'element' => $this->_element,
            'name'    => J2htmlHelper::translateKey($this->params->get('display_name', 'PLG_J2COMMERCE_PAYMENT_BANKTRANSFER')),
            'image'   => $this->params->get('display_image', ''),
        ];
        $event->setArgument('result', $result);
    }

    public function onPrePayment(Event $event): void
    {
        $args    = $event->getArguments();
        $element = $args[0] ?? '';
        $data    = $args[1] ?? [];

        if ($element !== $this->_element) {
            return;
        }

        $result   = $event->getArgument('result', []);
        $result[] = $this->prePayment($data);
        $event->setArgument('result', $result);
    }

    public function onPostPayment(Event $event): void
    {
        $args    = $event->getArguments();
        $element = $args[0] ?? '';
        $data    = $args[1] ?? [];

        if ($element !== $this->_element) {
            return;
        }

        $result   = $event->getArgument('result', []);
        $result[] = $this->postPayment((object) $data);
        $event->setArgument('result', $result);
    }

    private function getPayment(): Payment
    {
        if ($this->payment === null) {
            $this->payment           = new Payment($this->pluginDispatcher, $this->pluginConfig);
            $this->payment->_element = $this->_name;
        }

        return $this->payment;
    }

    private function getBase(): Base
    {
        if ($this->base === null) {
            $this->base = new Base($this->pluginDispatcher, $this->pluginConfig);
        }

        return $this->base;
    }

    private function createOrderTable(): object
    {
        return Factory::getApplication()
            ->bootComponent('com_j2commerce')
            ->getMVCFactory()
            ->createTable('Order', 'Administrator');
    }

    private function prePayment(array $data): string
    {
        $this->ensureLanguageLoaded();

        $vars                      = new \stdClass();
        $vars->order_id            = $data['order_id'];
        $vars->orderpayment_id     = $data['orderpayment_id'];
        $vars->orderpayment_amount = $data['orderpayment_amount'];
        $vars->orderpayment_type   = $this->_element;
        $vars->bank_information    = $this->params->get('bank_details', '');

        $vars->display_name         = J2htmlHelper::translateKey($this->params->get('display_name', 'PLG_J2COMMERCE_PAYMENT_BANKTRANSFER'));
        $vars->onbeforepayment_text = $this->params->get('onbeforepayment', '');
        $vars->button_text          = $this->params->get('button_text', Text::_('COM_J2COMMERCE_PLACE_ORDER'));

        $order = $this->createOrderTable();
        $order->load(['order_id' => $vars->order_id]);

        $vars->hash = $this->getPayment()->generateHash($order);

        return $this->resolvePluginLayout('prepayment', ['vars' => $vars]);
    }

    private function postPayment(object $data): string
    {
        $this->ensureLanguageLoaded();

        $app     = Factory::getApplication();
        $vars    = new \stdClass();
        $paction = $app->getInput()->getString('paction');

        return match ($paction) {
            'display' => $this->postPaymentDisplay($vars),
            'process' => $this->postPaymentProcess($data),
            default   => $this->postPaymentError($vars),
        };
    }

    private function postPaymentDisplay(\stdClass $vars): string
    {
        $vars->onafterpayment_text = $this->params->get('onafterpayment', '');
        $html                      = $this->resolvePluginLayout('postpayment', ['vars' => $vars]);
        $html .= $this->getBase()->_displayArticle();

        return $html;
    }

    private function postPaymentProcess(object $data): string
    {
        // The order is placed by the payment form's own post, the request the checkout's submit-time checks ran on.
        if (Factory::getApplication()->getInput()->getMethod() !== 'POST' || !Session::checkToken()) {
            return json_encode(['error' => Text::_('JINVALID_TOKEN')]);
        }

        return json_encode($this->processPayment((string) ($data->order_id ?? '')));
    }

    private function postPaymentError(\stdClass $vars): string
    {
        $vars->message = $this->params->get('onerrorpayment', Text::_('PLG_J2COMMERCE_PAYMENT_BANKTRANSFER_ORDER_NOT_FOUND'));

        return $this->resolvePluginLayout('message', ['vars' => $vars]);
    }

    /** Settles the order the checkout dispatched; a request naming another order is refused. */
    private function processPayment(string $orderId): array
    {
        $requested = Factory::getApplication()->getInput()->getString('order_id', '');
        $requested = \is_string($requested) ? trim($requested) : null;
        $json      = [];

        $order = $this->createOrderTable();

        if (
            $requested === null
            || $orderId === ''
            || !$order->load(['order_id' => $orderId])
            || ($requested !== ''
                && $requested !== (string) $order->order_id
                && $requested !== (string) $order->j2commerce_order_id)
        ) {
            $json['error'] = strip_tags(J2htmlHelper::translateKey($this->params->get('onerrorpayment', Text::_('PLG_J2COMMERCE_PAYMENT_BANKTRANSFER_ORDER_NOT_FOUND'))));

            return $json;
        }

        if ($order->orderpayment_type !== $this->_element || !$this->getPayment()->validateHash($order)) {
            $json['error'] = strip_tags(J2htmlHelper::translateKey($this->params->get('onerrorpayment', Text::_('PLG_J2COMMERCE_PAYMENT_BANKTRANSFER_ORDER_NOT_FOUND'))));

            return $json;
        }

        // A shopper's checkout settles an order still at New; a Take Payment context may settle
        // any order it allows to be paid. Anything else was settled already and stays as it is.
        $isNew = OrderStatusHelper::getType((int) $order->order_state_id) === OrderStatusHelper::TYPE_NEW;

        if (!$isNew && !(CheckoutContextHelper::isActivated() && OrderPayGrantHelper::isPayable($order))) {
            $json['error'] = strip_tags(J2htmlHelper::translateKey($this->params->get('onerrorpayment', Text::_('PLG_J2COMMERCE_PAYMENT_BANKTRANSFER_ORDER_NOT_FOUND'))));

            return $json;
        }

        // An order still at New is placed here, so its coupon and voucher limits are read again
        // under their locks, held until the order is stored.
        $locks = $isNew ? RedemptionHelper::acquireLocks(RedemptionHelper::lockKeys($orderId)) : [];

        if ($locks === null) {
            return ['error' => Text::_('COM_J2COMMERCE_ERR_REDEMPTION_BUSY')];
        }

        try {
            // Read again under the locks: a request that waited for them may find the order already placed.
            if (
                $isNew
                && (!$order->load(['order_id' => $orderId])
                    || $order->orderpayment_type !== $this->_element
                    || OrderStatusHelper::getType((int) $order->order_state_id) !== OrderStatusHelper::TYPE_NEW)
            ) {
                return ['error' => strip_tags(J2htmlHelper::translateKey($this->params->get('onerrorpayment', Text::_('PLG_J2COMMERCE_PAYMENT_BANKTRANSFER_ORDER_NOT_FOUND'))))];
            }

            if (($refusal = RedemptionHelper::blocksPlacement($order)) !== null) {
                return ['error' => $refusal];
            }

            return $this->storeOrder($order);
        } finally {
            RedemptionHelper::releaseLocks($locks);
        }
    }

    private function storeOrder(object $order): array
    {
        $json        = [];
        $bankDetails = J2htmlHelper::translateKey($this->params->get('bank_details', ''));

        if (\strlen($bankDetails) > 5) {
            // The parameter is filter="safehtml", and EmailHelper already carries this key
            // unencoded, so it is stored as the markup the merchant wrote.
            $html                   = $bankDetails;

            if ($this->params->get('enable_bank_transfer_strip_tags', 0)) {
                $html = strip_tags(preg_replace('#<br\s*/?>#i', "\n", $html));
            }

            // Instructions keep their own key rather than being appended to customer_note:
            // that column also carries shopper-typed text, so every render site escapes it.
            $array                  = json_decode($order->order_params ?? '{}', true) ?: [];
            $array[$this->_element] = $html;
            $order->order_params    = json_encode($array);
        }

        // Set status and save everything in a single store() call; 0 means no status resolved, so the order keeps its own.
        $orderStateId = OrderStatusHelper::resolveConfigured($this->params, 'payment_status', OrderStatusHelper::TYPE_OPEN);

        if ($orderStateId > 0) {
            $order->order_state_id = $orderStateId;
        }

        if (!$order->store()) {
            Log::add('Bank transfer order save failed: ' . $order->getError(), Log::ERROR, 'com_j2commerce');
            $json['error'] = Text::_('PLG_J2COMMERCE_PAYMENT_BANKTRANSFER_ORDER_NOT_FOUND');

            return $json;
        }

        // The line follows the payment evidence, not the status: an offline order is awaiting payment however it was stored.
        OrderHistoryHelper::add(
            orderId: $order->order_id,
            comment: Text::sprintf(
                OrderPaymentHelper::isPaid($order)
                    ? 'COM_J2COMMERCE_ORDER_HISTORY_PAYMENT_RECEIVED'
                    : 'PLG_J2COMMERCE_PAYMENT_BANKTRANSFER_HISTORY_AWAITING_PAYMENT',
                Text::_('PLG_J2COMMERCE_PAYMENT_BANKTRANSFER')
            ),
            orderStateId: (int) $order->order_state_id,
        );

        $json['success']  = strip_tags(J2htmlHelper::translateKey($this->params->get('onafterpayment', '')));
        $json['redirect'] = $this->getPayment()->getReturnUrl();

        return $json;
    }

    /** Warns on this plugin's own settings form when the saved status marks orders paid at checkout. */
    public function onContentPrepareForm(PrepareFormEvent $event): void
    {
        $form = $event->getForm();
        $data = (array) $event->getData();

        if (
            $form->getName() !== 'com_plugins.plugin'
            || ($data['folder'] ?? '') !== 'j2commerce'
            || ($data['element'] ?? '') !== $this->_name
        ) {
            return;
        }

        $params = $data['params'] ?? [];
        $params = $params instanceof Registry ? $params : new Registry($params);

        if (!OrderStatusHelper::isFinalized(OrderStatusHelper::getType((int) $params->get('payment_status', 0)))) {
            return;
        }

        $anchor = $form->getXml()->xpath('//field[@name="payment_status"]')[0] ?? null;

        if ($anchor === null) {
            return;
        }

        $anchorNode = dom_import_simplexml($anchor);
        $note       = $anchorNode->ownerDocument->importNode(
            dom_import_simplexml(new \SimpleXMLElement(
                '<field name="payment_status_warning" type="note" class="alert alert-warning"'
                . ' description="PLG_J2COMMERCE_PAYMENT_BANKTRANSFER_STATUS_WARNING"/>'
            )),
            true
        );

        $anchorNode->parentNode->insertBefore($note, $anchorNode->nextSibling);
    }

    private function ensureLanguageLoaded(): void
    {
        static $loaded = false;

        if (!$loaded) {
            $this->language->load('com_j2commerce', JPATH_ADMINISTRATOR);
            $loaded = true;
        }
    }
}
