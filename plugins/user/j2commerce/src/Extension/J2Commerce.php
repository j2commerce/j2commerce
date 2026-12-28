<?php

/**
 * @package     J2Commerce
 * @subpackage  plg_user_j2commerce
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\User\J2Commerce\Extension;

\defined('_JEXEC') or die;

use J2Commerce\Component\J2commerce\Administrator\Helper\CustomFieldHelper;
use J2Commerce\Plugin\User\J2Commerce\Field\AddressfieldsField;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Factory;
use Joomla\CMS\Filter\InputFilter;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\ParameterType;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;

class J2Commerce extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onContentPrepareForm' => 'onContentPrepareForm',
            'onUserAfterSave'      => 'onUserAfterSave',
            'onAjaxJ2commerce'     => 'onAjaxJ2commerce',
        ];
    }

    /** AJAX validation of address fields during user registration. */
    public function onAjaxJ2commerce(Event $event): void
    {
        $app = $this->getApplication();

        // Registration is open to guests, so the token is the only caller check
        // available here — every com_j2commerce AJAX surface carries one.
        if (!Session::checkToken('request')) {
            $event->setArgument('result', json_encode(['error' => ['token' => Text::_('JINVALID_TOKEN')]]));

            return;
        }

        $post = $this->cleanFieldMap($app->getInput()->get('j2reg', [], 'ARRAY'));

        $app->getSession()->set('j2commerce.userregister', $post);

        $disableName = (int) $this->params->get('disable_name', 0);

        $fields = CustomFieldHelper::getFieldsByArea('register', 'address');
        $errors = CustomFieldHelper::validateFields($fields, $post);

        // Never require email here -- Joomla handles that on the registration form
        unset($errors['email']);

        if ($disableName) {
            unset($errors['first_name'], $errors['last_name']);
        }

        $json = $errors ? ['error' => $errors] : ['success' => 1];

        $event->setArgument('result', json_encode($json));
    }

    /**
     * The ARRAY input filter is a bare cast, so its elements arrive uncleaned.
     * Every other address-write path in the component reads through getString().
     */
    private function cleanFieldMap(array $raw): array
    {
        $filter = InputFilter::getInstance();
        $clean  = [];

        foreach ($raw as $key => $value) {
            if (\is_array($value)) {
                $clean[$key] = array_map(
                    static fn ($item): string => \is_scalar($item) ? $filter->clean((string) $item, 'string') : '',
                    $value
                );

                continue;
            }

            $clean[$key] = \is_scalar($value) ? $filter->clean((string) $value, 'string') : '';
        }

        return $clean;
    }

    public function onContentPrepareForm(Event $event): void
    {
        [$form, $data] = array_values($event->getArguments());

        if (!($form instanceof Form)) {
            return;
        }

        if (!ComponentHelper::isEnabled('com_j2commerce')) {
            return;
        }

        $formName           = $form->getName();
        $showAddressFields  = (int) $this->params->get('show_address_fields', 1);

        if (\in_array($formName, ['com_users.registration', 'com_users.user'], true) && $showAddressFields) {
            $this->injectAddressFields($form, $data);
        }
    }

    public function onUserAfterSave(Event $event): void
    {
        [$data, $isNew, $result, $error] = array_values($event->getArguments());

        $userId = (int) ($data['id'] ?? 0);
        if (!$userId || !$result) {
            return;
        }

        $showAddressFields = (int) $this->params->get('show_address_fields', 1);
        if (!$showAddressFields) {
            return;
        }

        $app = $this->getApplication();

        // Admin: only the user edit form carries the address. Site: only on new registration.
        if ($app->isClient('administrator') ? !$this->isUserFormSave($userId, (bool) $isNew) : !$isNew) {
            return;
        }

        $j2Fields = $this->cleanFieldMap($app->getInput()->get('j2reg', [], 'ARRAY'));

        if (empty($j2Fields)) {
            return;
        }

        $disableName = (int) $this->params->get('disable_name', 0);
        if ($disableName) {
            $j2Fields = $this->inferNameFromUser($j2Fields, $data);
        }

        $this->saveAddress($j2Fields, $userId);
    }

    /** True when the request is the com_users user form saving this very user, by someone who may do so. */
    private function isUserFormSave(int $userId, bool $isNew): bool
    {
        $app   = $this->getApplication();
        $input = $app->getInput();
        $actor = $app->getIdentity();

        // The dispatcher has already split "user.apply" into controller and task.
        if (
            !$actor
            || $input->getCmd('option') !== 'com_users'
            || $input->getCmd('controller') !== 'user'
            || !\in_array($input->getCmd('task'), ['apply', 'save', 'save2new'], true)
            || !$input->get('jform', [], 'ARRAY')
            || $input->getInt('id', 0) !== ($isNew ? 0 : $userId)
        ) {
            return false;
        }

        if ($isNew) {
            return $actor->authorise('core.create', 'com_users');
        }

        // com_users lets everyone edit their own account.
        return (int) $actor->id === $userId || $actor->authorise('core.edit', 'com_users');
    }

    private function injectAddressFields(Form $form, mixed $data): void
    {
        // Load frontend language so custom field labels resolve
        $this->getApplication()->getLanguage()->load('com_j2commerce', JPATH_SITE);

        $fields = CustomFieldHelper::getFieldsByArea('register', 'address');
        if (empty($fields)) {
            return;
        }

        $disableName = (int) $this->params->get('disable_name', 0);
        $fieldHtml   = (string) $this->params->get('field_html', '');

        $address     = null;
        $sessionData = [];

        $app = $this->getApplication();

        if ($app->isClient('administrator')) {
            $userId = $app->getInput()->getInt('id', 0);

            if ($userId > 0) {
                if (!$this->canEditUser($userId)) {
                    return;
                }

                $address = $this->loadAddressByUser($userId);
            }
        } else {
            // Only registration reads the values onAjaxJ2commerce() stored
            $sessionData = $app->getSession()->get('j2commerce.userregister', []);
        }

        // Build the HTML using CustomFieldHelper
        $html = $this->buildFieldsHtml($fields, $address, $sessionData, $fieldHtml, $disableName);

        // Inject as a custom XML field into the form
        $xml      = new \SimpleXMLElement('<form></form>');
        $fieldset = $xml->addChild('fields');
        $fieldset->addAttribute('name', 'j2commerce_address');
        $fs = $fieldset->addChild('fieldset');
        $fs->addAttribute('name', 'j2commerce_address');
        $fs->addAttribute('label', 'PLG_USER_J2COMMERCE_ADDRESS_FIELDS');

        $field = $fs->addChild('field');
        $field->addAttribute('name', 'j2commerce_address_html');
        $field->addAttribute('type', 'Addressfields');
        $field->addAttribute('addfieldprefix', 'J2Commerce\\Plugin\\User\\J2Commerce\\Field');
        $field->addAttribute('label', '');

        AddressfieldsField::setMarkup($form, $html);
        $form->load($xml->asXML());
    }

    private function buildFieldsHtml(
        array $fields,
        ?object $address,
        array $sessionData,
        string $fieldHtml,
        int $disableName
    ): string {
        $skip     = $disableName ? ['email', 'first_name', 'last_name'] : ['email'];
        $rendered = [];

        foreach ($fields as $field) {
            $namekey = $field->field_namekey;

            if (\in_array($namekey, $skip, true)) {
                continue;
            }

            $value              = $sessionData[$namekey] ?? ($address?->$namekey ?? '');
            $rendered[$namekey] = $this->wrapFieldNames(
                CustomFieldHelper::renderField($field, \is_scalar($value) ? (string) $value : '', ['id' => $namekey]),
                $namekey
            );
        }

        // One pass over the custom layout, so rendered fields are never searched for placeholders.
        $html = \strlen($fieldHtml) >= 5
            ? preg_replace_callback('/\[(\w+)\]/', static fn (array $match): string => $rendered[$match[1]] ?? '', $fieldHtml)
            : '<div class="row">' . implode('', $rendered) . '</div>';

        // Wrap in container with address ID hidden field. The data attributes drive the shared
        // country/zone cascade in media/com_j2commerce/js/site/j2commerce-countryzone.js.
        $addressId = $address ? (int) $address->j2commerce_address_id : 0;
        $html      = '<div id="billing-new" data-j2c-countryzone'
            . ' data-country-name="j2reg[country_id]"'
            . ' data-zone-name="j2reg[zone_id]"'
            . ' data-base-url="' . htmlspecialchars($this->countryZoneBaseUrl(), ENT_QUOTES, 'UTF-8') . '">'
            . $html
            . '<input type="hidden" name="j2reg[j2commerce_address_id]" value="' . $addressId . '">'
            . '</div>';

        $this->loadCountryZoneAssets();

        return $html;
    }

    /** The AJAX endpoints live in the site application, so admin forms need an absolute site URL. */
    private function countryZoneBaseUrl(): string
    {
        return $this->getApplication()->isClient('administrator')
            ? Uri::root(true) . '/index.php?option=com_j2commerce'
            : Route::_('index.php?option=com_j2commerce', false);
    }

    /** Register the shared country/zone cascade script and the strings it renders. */
    private function loadCountryZoneAssets(): void
    {
        $app      = $this->getApplication();
        $document = $app->getDocument();

        if (!$document instanceof HtmlDocument) {
            return;
        }

        $app->getLanguage()->load('com_j2commerce', JPATH_SITE);

        $wa = $document->getWebAssetManager();
        // core carries Joomla.Text, which the cascade reads its placeholder strings from.
        $wa->useScript('core');
        $wa->registerAndUseScript('com_j2commerce.dom', 'media/com_j2commerce/js/site/j2commerce-dom.js', [], ['defer' => true]);
        $wa->registerAndUseScript(
            'com_j2commerce.countryzone',
            'media/com_j2commerce/js/site/j2commerce-countryzone.js',
            [],
            ['defer' => true],
            ['com_j2commerce.dom']
        );

        Text::script('COM_J2COMMERCE_LOADING');
        Text::script('COM_J2COMMERCE_SELECT_ZONE');
    }

    /** Rewrite name="field_name" to name="j2reg[field_name]" for form submission. */
    private function wrapFieldNames(string $html, string $namekey): string
    {
        return str_replace(
            'name="' . $namekey . '"',
            'name="j2reg[' . $namekey . ']"',
            $html
        );
    }

    /** Infer first/last name from the saved user's name when disable_name is on. */
    private function inferNameFromUser(array $j2Fields, array $user): array
    {
        $name  = trim($this->cleanFieldMap(['name' => $user['name'] ?? ($user['username'] ?? '')])['name']);
        $parts = explode(' ', $name, 2);

        $j2Fields['first_name'] = $parts[0] ?: $name;
        $j2Fields['last_name']  = $parts[1] ?? ($parts[0] ?: $name);

        return $j2Fields;
    }

    private function saveAddress(array $data, int $userId): bool
    {
        try {
            $app       = $this->getApplication();
            $db        = $this->getDatabase();
            $addressId = (int) ($data['j2commerce_address_id'] ?? 0);
            $isUpdate  = false;

            $fields = CustomFieldHelper::getFieldsByArea('register', 'address');
            $errors = CustomFieldHelper::validateFields($fields, $data);

            // Never require email here -- Joomla handles that on the registration form
            unset($errors['email']);

            if ((int) $this->params->get('disable_name', 0)) {
                unset($errors['first_name'], $errors['last_name']);
            }

            if ($errors) {
                foreach ($errors as $message) {
                    $app->enqueueMessage($message, 'warning');
                }

                return false;
            }

            // Same pair the checkout and My Profile writers use, so a row created
            // here carries the strip and length rules the field set declares.
            $values = CustomFieldHelper::collectAddressData($fields, $data) + $data;

            // Only the user's own billing row is updated. Shipping and vendor rows share this table.
            if ($addressId > 0) {
                $type  = 'billing';
                $query = $db->getQuery(true)
                    ->select($db->quoteName('user_id'))
                    ->from($db->quoteName('#__j2commerce_addresses'))
                    ->where($db->quoteName('j2commerce_address_id') . ' = :id')
                    ->where($db->quoteName('type') . ' = :type')
                    ->bind(':id', $addressId, ParameterType::INTEGER)
                    ->bind(':type', $type);

                $db->setQuery($query);
                $ownerUserId = (int) $db->loadResult();

                if ($ownerUserId === $userId) {
                    $isUpdate = true;
                } else {
                    $addressId = 0;
                }
            }

            // Get user email
            $userFactory = Factory::getContainer()->get(UserFactoryInterface::class);
            $user        = $userFactory->loadUserById($userId);

            // Build address record
            $address             = new \stdClass();
            $address->user_id    = $userId;
            $address->email      = $user->email;
            $address->type       = 'billing';

            $columns = [
                'first_name', 'last_name', 'address_1', 'address_2', 'city', 'zip', 'zone_id', 'country_id',
                'phone_1', 'phone_2', 'company', 'tax_number',
            ];

            foreach ($columns as $column) {
                // An update leaves any of these columns the form did not submit as it is.
                if (!$isUpdate || isset($data[$column])) {
                    $address->$column = $values[$column] ?? '';
                }
            }

            // A zone belongs to its country, so it does not outlive a change of country.
            if ($isUpdate && isset($data['country_id']) && !isset($data['zone_id'])) {
                $stored = \J2Commerce\Component\J2commerce\Administrator\Helper\UserHelper::getCustomerAddress($addressId);

                if ((string) $values['country_id'] !== (string) $stored?->country_id) {
                    $address->zone_id = '';
                }
            }

            if ($isUpdate) {
                $address->j2commerce_address_id = $addressId;
                $db->updateObject('#__j2commerce_addresses', $address, 'j2commerce_address_id');
            } else {
                $db->insertObject('#__j2commerce_addresses', $address, 'j2commerce_address_id');
            }

            // Clear session data
            $app->getSession()->clear('j2commerce.userregister');

            return true;
        } catch (\Throwable $e) {
            $reason = preg_replace('/\s+/', ' ', $e->getMessage());
            Log::add('plg_user_j2commerce address save failed for user ' . $userId . ': ' . $reason, Log::ERROR, 'com_j2commerce');

            return false;
        }
    }

    /** Same rule as the com_users user form: your own account, or core.edit, and only a Super User edits a Super User. */
    private function canEditUser(int $userId): bool
    {
        $actor = $this->getApplication()->getIdentity();

        if (!$actor) {
            return false;
        }

        $user = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($userId);

        if ($user->authorise('core.admin') && !$actor->authorise('core.admin')) {
            return false;
        }

        return (int) $actor->id === $userId || $actor->authorise('core.edit', 'com_users');
    }

    private function loadAddressByUser(int $userId): ?object
    {
        $type  = 'billing';
        $db    = $this->getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_addresses'))
            ->where($db->quoteName('user_id') . ' = :uid')
            ->where($db->quoteName('type') . ' = :type')
            ->bind(':uid', $userId, ParameterType::INTEGER)
            ->bind(':type', $type)
            ->order($db->quoteName('j2commerce_address_id') . ' ASC')
            ->setLimit(1);

        $db->setQuery($query);

        return $db->loadObject() ?: null;
    }
}
