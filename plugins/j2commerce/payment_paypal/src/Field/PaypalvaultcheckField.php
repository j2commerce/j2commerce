<?php

/**
 * @package     J2Commerce
 * @subpackage  plg_j2commerce_payment_paypal
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\J2Commerce\PaymentPaypal\Field;

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;

/** Asks PayPal whether the connected account may save payment methods, which subscription products need. */
class PaypalvaultcheckField extends FormField
{
    protected $type = 'Paypalvaultcheck';

    protected function getInput(): string
    {
        Text::script('PLG_J2COMMERCE_PAYMENT_PAYPAL_VAULT_CHECK_RUNNING');
        Text::script('PLG_J2COMMERCE_PAYMENT_PAYPAL_VAULT_CHECK_ERROR');

        Factory::getApplication()->getDocument()->getWebAssetManager()->registerAndUseScript(
            'plg_j2commerce_payment_paypal.vault-check',
            'media/plg_j2commerce_payment_paypal/js/paypal-vault-check.js',
            [],
            ['defer' => true],
            ['core']
        );

        $id  = htmlspecialchars($this->id, ENT_QUOTES, 'UTF-8');
        $url = Uri::base() . 'index.php?option=com_ajax&group=j2commerce&plugin=payment_paypal&format=json&task=checkVaultAccess';

        // The core renderfield layout prints the description as {id}-desc; a custom getInput() has to link it itself.
        $describedBy = $this->description ? ' aria-describedby="' . $id . '-desc"' : '';

        // The field id sits on the group, not the button: the form's <label for> would otherwise replace
        // the button's visible text as its accessible name.
        return '<div id="' . $id . '" role="group" aria-labelledby="' . $id . '-lbl" data-paypal-vault-check data-url="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8')
            . '" data-token="' . htmlspecialchars(Session::getFormToken(), ENT_QUOTES, 'UTF-8') . '">'
            . '<button type="button" class="btn btn-secondary"' . $describedBy . '>'
            . htmlspecialchars(Text::_('PLG_J2COMMERCE_PAYMENT_PAYPAL_VAULT_CHECK_BUTTON'), ENT_QUOTES, 'UTF-8')
            . '</button>'
            . '<div class="mt-2" role="status" data-paypal-vault-result></div>'
            . '</div>';
    }
}
