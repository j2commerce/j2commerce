<?php

/**
 * @package     J2Commerce
 * @subpackage  Plugin.J2Commerce.PaymentMoneyorder
 *
 * @copyright   Copyright (C) 2024-2026 J2Commerce, LLC. All rights reserved.
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\J2Commerce\PaymentMoneyorder\Extension;

use J2Commerce\Component\J2commerce\Administrator\Helper\J2CommerceHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\J2htmlHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderHistoryHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderPayGrantHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderPaymentHelper;
use J2Commerce\Component\J2commerce\Administrator\Helper\OrderStatusHelper;
use J2Commerce\Component\J2commerce\Administrator\Library\Plugins\Base;
use J2Commerce\Component\J2commerce\Administrator\Library\Plugins\Payment;
use J2Commerce\Component\J2commerce\Administrator\Library\Plugins\PluginLayoutTrait;
use J2Commerce\Component\J2commerce\Site\Helper\CheckoutContextHelper;
use Joomla\CMS\Event\Model\PrepareFormEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Session\Session;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Event\DispatcherInterface;
use Joomla\Event\Event;
use Joomla\Event\EventInterface;
use Joomla\Event\SubscriberInterface;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Money Order Payment Plugin for J2Commerce
 *
 * Provides money order/check payment method with custom payment instructions
 *
 * @since  6.0.0
 */
final class PaymentMoneyorder extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;
    use PluginLayoutTrait;

    protected $autoloadLanguage = true;

    /**
     * Plugin element name - no type declaration on inherited property
     */
    protected $_name = 'payment_moneyorder';

    /**
     * Plugin type - no type declaration on inherited property
     */
    protected $_type = 'j2commerce';

    private Language $language;

    private Payment $payment;

    private Base $base;

    public function __construct(
        DispatcherInterface $dispatcher,
        array $config,
        Language $language,
        DatabaseInterface $db
    ) {
        parent::__construct($dispatcher, $config);

        $this->language = $language;
        $this->setDatabase($db);

        $this->language->load('com_j2commerce', JPATH_ADMINISTRATOR);
        $this->payment           = new Payment($dispatcher, $config);
        $this->payment->_element = $this->_name;
        $this->base              = new Base($dispatcher, $config);
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'onContentPrepareForm'                  => 'onContentPrepareForm',
            'onJ2CommerceAcceptSubscriptionPayment' => 'onAcceptSubscriptionPayment',
            'onJ2CommerceCalculateFees'             => 'onCalculateFees',
            'onJ2CommerceGetPaymentOptions'         => 'onGetPaymentOptions',
            'onJ2CommerceGetPaymentPlugins'         => 'onGetPaymentPlugins',
            'onJ2CommercePrePayment'                => 'onPrePayment',
            'onJ2CommercePostPayment'               => 'onPostPayment',
        ];
    }

    public function onAcceptSubscriptionPayment(Event $event): void
    {
        if (!($event instanceof EventInterface)) {
            return;
        }

        $args    = $event->getArguments();
        $element = $args[0] ?? null;

        if ($element !== $this->_name) {
            return;
        }

        $event->setArgument('result', true);
    }

    public function onCalculateFees(Event $event): void
    {
        if (!($event instanceof EventInterface)) {
            return;
        }

        $args    = $event->getArguments();
        $element = $args[0] ?? null;
        $order   = $args[1] ?? null;

        if ($element !== $this->_name || $order === null) {
            return;
        }

        // Check if this plugin is the selected payment method
        $paymentMethod = '';

        if (method_exists($order, 'get_payment_method')) {
            $paymentMethod = $order->get_payment_method();
        } elseif (isset($order->orderpayment_type)) {
            $paymentMethod = $order->orderpayment_type;
        }

        if ($paymentMethod !== $this->_name) {
            return;
        }

        // Inclusive prices already carry the shipping tax inside order_shipping.
        $isIncludingTax   = (int) J2CommerceHelper::config()->get('config_including_tax', 0);
        $total            = $order->order_subtotal + $order->order_shipping + ($isIncludingTax ? 0.0 : $order->order_shipping_tax);
        $surcharge        = 0.0;
        $surchargePercent = (float) $this->params->get('surcharge_percent', 0);
        $surchargeFixed   = (float) $this->params->get('surcharge_fixed', 0);

        if ($surchargePercent > 0 || $surchargeFixed > 0) {
            if ($surchargePercent > 0) {
                $surcharge += ($total * $surchargePercent) / 100;
            }

            if ($surchargeFixed > 0) {
                $surcharge += $surchargeFixed;
            }

            $name       = $this->params->get('surcharge_name', Text::_('COM_J2COMMERCE_CART_SURCHARGE'));
            $taxClassId = $this->params->get('surcharge_tax_class_id', '');
            $taxable    = !empty($taxClassId) && (int) $taxClassId > 0;

            if ($surcharge > 0) {
                $order->add_fee($name, round($surcharge, 2), $taxable, $taxClassId);
            }
        }
    }

    public function onGetPaymentOptions(Event $event): void
    {
        if (!($event instanceof EventInterface)) {
            return;
        }

        $args    = $event->getArguments();
        $element = $args[0] ?? null;
        $order   = $args[1] ?? null;

        if ($element !== $this->_name || $order === null) {
            return;
        }

        $found = true;

        $order->setAddress();
        $address   = $order->getBillingAddress();
        $geozoneId = (int) $this->params->get('geozone_id', 0);

        if ($geozoneId > 0) {
            $found = $this->checkGeozone($geozoneId, $address);
        }

        $event->setArgument('result', $found);
    }

    /**
     * Return payment plugin metadata for checkout display.
     *
     * Joomla 6 dispatcher discards return values — must set result on Event object.
     */
    public function onGetPaymentPlugins(Event $event): void
    {
        $result   = $event->getArgument('result', []);
        $result[] = [
            'element' => $this->_name,
            'name'    => J2htmlHelper::translateKey($this->params->get('display_name', 'PLG_J2COMMERCE_PAYMENT_MONEYORDER')),
            'image'   => $this->params->get('display_image', ''),
        ];
        $event->setArgument('result', $result);
    }

    /**
     * Return payment form HTML for the confirm step.
     */
    public function onPrePayment(Event $event): void
    {
        $args    = $event->getArguments();
        $element = $args[0] ?? '';
        $data    = $args[1] ?? [];

        if ($element !== $this->_name) {
            return;
        }

        $result   = $event->getArgument('result', []);
        $result[] = $this->_prePayment($data);
        $event->setArgument('result', $result);
    }

    /**
     * Handle post-payment processing.
     */
    public function onPostPayment(Event $event): void
    {
        $args    = $event->getArguments();
        $element = $args[0] ?? '';
        $data    = $args[1] ?? [];

        if ($element !== $this->_name) {
            return;
        }

        $result   = $event->getArgument('result', []);
        $result[] = $this->_postPayment((object) $data);
        $event->setArgument('result', $result);
    }

    /**
     * Get the OrderModel via MVC factory.
     *
     * @return  object  The Order model instance.
     *
     * @since   6.0.0
     */
    private function getOrderModel(): object
    {
        return Factory::getApplication()
            ->bootComponent('com_j2commerce')
            ->getMVCFactory()
            ->createModel('Order', 'Administrator', ['ignore_request' => true]);
    }

    private function checkGeozone(int $geozoneId, array $address): bool
    {
        $db    = $this->getDatabase();
        $query = $db->getQuery(true);

        $countryId = (int) ($address['country_id'] ?? 0);
        $zoneId    = (int) ($address['zone_id'] ?? 0);

        $query->select($db->quoteName('gz.j2commerce_geozone_id'))
            ->from($db->quoteName('#__j2commerce_geozones', 'gz'))
            ->innerJoin(
                $db->quoteName('#__j2commerce_geozonerules', 'gzr')
                . ' ON ' . $db->quoteName('gzr.geozone_id') . ' = ' . $db->quoteName('gz.j2commerce_geozone_id')
            )
            ->where($db->quoteName('gz.j2commerce_geozone_id') . ' = :geozoneId')
            ->where($db->quoteName('gzr.country_id') . ' = :countryId')
            ->where('(' . $db->quoteName('gzr.zone_id') . ' = 0 OR ' . $db->quoteName('gzr.zone_id') . ' = :zoneId)')
            ->bind(':geozoneId', $geozoneId, ParameterType::INTEGER)
            ->bind(':countryId', $countryId, ParameterType::INTEGER)
            ->bind(':zoneId', $zoneId, ParameterType::INTEGER);

        $db->setQuery($query);
        $result = $db->loadResult();

        return !empty($result);
    }

    public function _prePayment(array $data): string
    {
        $vars = new \stdClass();

        $vars->order_id            = $data['order_id'];
        $vars->orderpayment_id     = $data['orderpayment_id'] ?? 0;
        $vars->orderpayment_amount = $data['orderpayment_amount'];
        $vars->orderpayment_type   = $this->_name;

        $vars->display_name           = J2htmlHelper::translateKey($this->params->get('display_name', 'PLG_J2COMMERCE_PAYMENT_MONEYORDER'));
        $vars->display_image          = $this->params->get('display_image', '');
        $vars->onbeforepayment_text   = $this->params->get('onbeforepayment', '');
        $vars->moneyorder_information = $this->params->get('moneyorder_information', '');
        $vars->button_text            = $this->params->get('button_text', Text::_('COM_J2COMMERCE_PLACE_ORDER'));

        // Load order via Table using the order_id string column (not the integer PK)
        $order = Factory::getApplication()
            ->bootComponent('com_j2commerce')
            ->getMVCFactory()
            ->createTable('Order', 'Administrator');
        $order->load(['order_id' => $vars->order_id]);

        $vars->hash = $this->payment->generateHash($order);

        return $this->_getLayout('prepayment', $vars);
    }

    public function _postPayment(object $data): string
    {
        $app     = Factory::getApplication();
        $vars    = new \stdClass();
        $paction = $app->input->getString('paction');
        $html    = '';

        switch ($paction) {
            case 'display':
                $vars->onafterpayment_text = $this->params->get('onafterpayment', '');
                $html                      = $this->_getLayout('postpayment', $vars);
                $html .= $this->base->_displayArticle();
                break;

            case 'process':
                // The order is placed by the payment form's own post, the request the checkout's submit-time checks ran on.
                if ($app->getInput()->getMethod() !== 'POST' || !Session::checkToken()) {
                    return json_encode(['error' => Text::_('JINVALID_TOKEN')]);
                }

                $result = $this->_process($data);

                // Return JSON for the controller to output and handle event dispatch
                return json_encode($result);

            default:
                $vars->message = $this->params->get('onerrorpayment', '');
                $html          = $this->_getLayout('message', $vars);
                break;
        }

        return $html;
    }

    /** Settles the order the checkout dispatched; a request naming another order is refused. */
    public function _process(object $data): array
    {
        $orderId   = (string) ($data->order_id ?? '');
        $requested = Factory::getApplication()->getInput()->getString('order_id', '');
        $requested = \is_string($requested) ? trim($requested) : null;
        $json      = [];

        // Load order via Table using the order_id string column (not the integer PK)
        $order = Factory::getApplication()
            ->bootComponent('com_j2commerce')
            ->getMVCFactory()
            ->createTable('Order', 'Administrator');

        if (
            $requested === null
            || $orderId === ''
            || !$order->load(['order_id' => $orderId])
            || ($requested !== ''
                && $requested !== (string) $order->order_id
                && $requested !== (string) $order->j2commerce_order_id)
        ) {
            $json['error'] = strip_tags(J2htmlHelper::translateKey($this->params->get('onerrorpayment', Text::_('PLG_J2COMMERCE_PAYMENT_MONEYORDER_ORDER_NOT_FOUND'))));
            return $json;
        }

        if ($order->orderpayment_type !== $this->_name || !$this->payment->validateHash($order)) {
            $json['error'] = strip_tags(J2htmlHelper::translateKey($this->params->get('onerrorpayment', Text::_('PLG_J2COMMERCE_PAYMENT_MONEYORDER_INVALID_REQUEST'))));
            return $json;
        }

        // A shopper's checkout settles an order still at New; a Take Payment context may settle
        // any order it allows to be paid. Anything else was settled already and stays as it is.
        $isNew = OrderStatusHelper::getType((int) $order->order_state_id) === OrderStatusHelper::TYPE_NEW;

        if (!$isNew && !(CheckoutContextHelper::isActivated() && OrderPayGrantHelper::isPayable($order))) {
            $json['error'] = strip_tags(J2htmlHelper::translateKey($this->params->get('onerrorpayment', Text::_('PLG_J2COMMERCE_PAYMENT_MONEYORDER_INVALID_REQUEST'))));

            return $json;
        }

        $moneyorderInformation = J2htmlHelper::translateKey($this->params->get('moneyorder_information', ''));

        if (\strlen($moneyorderInformation) > 5) {
            // Content only: the render sites supply their own heading.
            $html = $moneyorderInformation;

            if ($this->params->get('enable_strip_tags', 0)) {
                $html = strip_tags(preg_replace('#<br\s*/?>#i', "\n", $html));
            }

            // Instructions keep their own key rather than being appended to customer_note:
            // that column also carries shopper-typed text, so every render site escapes it.
            $array               = json_decode($order->order_params ?? '{}', true) ?: [];
            $array[$this->_name] = $html;
            $order->order_params = json_encode($array);
        }

        // 0 means no status resolved, so the order keeps its own.
        $orderStateId = OrderStatusHelper::resolveConfigured($this->params, 'payment_status', OrderStatusHelper::TYPE_OPEN);

        if ($orderStateId > 0) {
            $order->order_state_id = $orderStateId;
        }

        if ($order->store()) {
            // The line follows the payment evidence, not the status: an offline order is awaiting payment however it was stored.
            OrderHistoryHelper::add(
                orderId: $order->order_id,
                comment: Text::sprintf(
                    OrderPaymentHelper::isPaid($order)
                        ? 'COM_J2COMMERCE_ORDER_HISTORY_PAYMENT_RECEIVED'
                        : 'PLG_J2COMMERCE_PAYMENT_MONEYORDER_HISTORY_AWAITING_PAYMENT',
                    Text::_('PLG_J2COMMERCE_PAYMENT_MONEYORDER')
                ),
                orderStateId: (int) $order->order_state_id,
            );

            $json['success']  = strip_tags(J2htmlHelper::translateKey($this->params->get('onafterpayment', '')));
            $json['redirect'] = $this->payment->getReturnUrl();
        } else {
            $json['error'] = $order->getError();
        }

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
                . ' description="PLG_J2COMMERCE_PAYMENT_MONEYORDER_STATUS_WARNING"/>'
            )),
            true
        );

        $anchorNode->parentNode->insertBefore($note, $anchorNode->nextSibling);
    }

    public function _renderForm(array $data): string
    {
        $vars                   = new \stdClass();
        $vars->onselection_text = $this->params->get('onselection', '');
        return $this->_getLayout('form', $vars);
    }

    protected function _getLayout(string $layout, ?\stdClass $vars = null): string
    {
        return $this->resolvePluginLayout($layout, ['vars' => $vars]);
    }
}
