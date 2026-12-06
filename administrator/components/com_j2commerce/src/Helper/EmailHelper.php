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

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Filter\InputFilter;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Language\LanguageHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Layout\FileLayout;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Mail\Mail;
use Joomla\CMS\Mail\MailerFactoryInterface;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Database\QueryInterface;
use Joomla\Registry\Registry;

// No direct access
\defined('_JEXEC') or die;

/**
 * Email Helper class for J2Commerce
 *
 * Provides email template loading, processing, and sending functionality
 * for order-related emails. This class handles:
 * - Loading email templates from database
 * - Processing template tags with order data
 * - Handling inline images in emails
 * - Sending emails to customers and administrators
 *
 * @since  6.0.0
 */
class EmailHelper
{
    /** Site directories an inline image reference may resolve within, relative to JPATH_ROOT. */
    private const INLINE_IMAGE_ROOTS = ['images', 'media'];

    /** Extension-params key: the site root a store manager last opened the backend at. */
    private const ADMIN_SITE_ROOT_KEY = 'email_admin_site_root';

    /** Nesting depth [IF:]/[IFNOT:] blocks are resolved to — one pass per level. */
    private const MAX_CONDITIONAL_PASSES = 10;

    /**
     * Per-order row caches. A send renders subject, body and totals off the same order, and a
     * bulk status change renders one order per recipient; the rows do not change under either.
     *
     * @var array<string, list<object>>
     */
    private array $discountCache = [];

    /** @var array<string, object> */
    private array $shippingCache = [];

    /**
     * Tags the escaping loop in `processTags()` skips. Everything absent from this list is
     * HTML-encoded there, so a tag added later is escaped by default.
     *
     * Members are of two kinds, and each kind earns its place differently:
     *   1. Markup by design — server-generated tables and merchant-authored config HTML.
     *      Encoding them would print their tags instead of rendering them.
     *   2. Scalars substituted into a quoted HTML attribute — colours, a pixel height, URLs
     *      used as `src`/`href`. These carry no markup; they are listed here only so the URL
     *      tags are not double-encoded on their way into an attribute. What keeps them safe
     *      is a constraint applied by their producer in `getTags()`, not this list. Anything
     *      added under kind 2 must arrive already constrained.
     *
     * @var   string[]
     * @since 6.3.0
     */
    private const RAW_HTML_TAGS = [
        // Kind 1 — markup by design.
        "\\n",
        '[ITEMS]',
        '[PACKING_ITEMS]',
        '[TOTALS]',
        '[TAX_LINES]',
        '[DISCOUNT_LINES]',
        '[ORDER_EXTRA_ROWS]',
        '[DOWNLOAD_LINKS]',
        // Escaped at assignment, before nl2br() adds the only markup it carries.
        '[CUSTOMER_NOTE]',
        '[BANK_TRANSFER_INFORMATION]',
        '[PAYMENT_INSTRUCTIONS]',
        '[FOOTER_TEXT]',
        // Kind 2 — attribute values, constrained by their producer in getTags().
        // Built server-side from the site root and the router. The root prefers the `live_site`
        // configuration value, which is core.admin-writable and never request-derived; with no
        // Live Site configured it falls back to Uri::root(), which IS derived from the request.
        '[SITEURL]',
        '[INVOICE_URL]',
        '[MYPROFILE_URL]',
        '[GUEST_ORDER_URL]',
        // Config-derived: escaped for an attribute position at the producer.
        '[STORE_LOGO_URL]',
        '[SOCIAL_FACEBOOK]',
        '[SOCIAL_INSTAGRAM]',
        '[SOCIAL_TWITTER]',
        // Config-derived: cast to an integer at the producer.
        '[LOGO_MAX_HEIGHT]',
        // Config-derived: validated as a hex colour at the producer, default on a mismatch.
        '[ACCENT_COLOR]',
        '[HEADER_BG_COLOR]',
        '[EMAIL_BG_COLOR]',
        '[TEXT_COLOR]',
        '[accent_color]',
        '[header_bg_color]',
        '[email_bg_color]',
        '[text_color]',
    ];

    /**
     * Database instance
     *
     * @var   DatabaseInterface|null
     * @since 6.0.0
     */
    private static ?DatabaseInterface $db = null;

    /**
     * Singleton instance
     *
     * @var   EmailHelper|null
     * @since 6.0.0
     */
    private static ?EmailHelper $instance = null;

    /**
     * Flag indicating if template is from file
     *
     * @var   bool
     * @since 6.0.0
     */
    protected bool $isTemplateFile = false;

    /**
     * Constructor
     *
     * @param   array<string, mixed>  $config  Optional configuration array
     *
     * @since   6.0.0
     */
    public function __construct(array $config = [])
    {
        // Initialize any configuration if needed
    }

    /**
     * Get the database instance
     *
     * @return  DatabaseInterface
     *
     * @since   6.0.0
     */
    private static function getDatabase(): DatabaseInterface
    {
        if (self::$db === null) {
            self::$db = Factory::getContainer()->get(DatabaseInterface::class);
        }

        return self::$db;
    }

    /**
     * Get singleton instance
     *
     * @param   array<string, mixed>  $config  Optional configuration array
     *
     * @return  EmailHelper
     *
     * @since   6.0.0
     */
    public static function getInstance(array $config = []): EmailHelper
    {
        if (self::$instance === null) {
            self::$instance = new self($config);
        }

        return self::$instance;
    }

    /**
     * Sample order for email preview/test. A stored order is used only where the caller
     * already holds the order-viewing level; everyone else renders the synthetic row.
     */
    public function getSampleOrderData(): object
    {
        $user = Factory::getApplication()->getIdentity();

        if ($user && $user->authorise('j2commerce.vieworders', 'com_j2commerce')) {
            $db = Factory::getContainer()->get(DatabaseInterface::class);

            $query = $db->getQuery(true)
                ->select('*')
                ->from($db->quoteName('#__j2commerce_orders'))
                ->order($db->quoteName('j2commerce_order_id') . ' DESC');
            $db->setQuery($query, 0, 1);
            $order = $db->loadObject();

            if ($order) {
                return $order;
            }
        }

        // Synthetic sample data
        return (object) [
            'j2commerce_order_id' => 0,
            'order_id'            => 'J2C-1001',
            'user_id'             => 0,
            'user_email'          => 'customer@example.com',
            'order_state_id'      => 1,
            'order_total'         => 149.99,
            'order_subtotal'      => 129.99,
            'order_tax'           => 10.00,
            'order_shipping'      => 10.00,
            'order_discount'      => 0.00,
            'currency_code'       => 'USD',
            'currency_value'      => 1.00,
            'customer_note'       => 'Please gift wrap this order.',
            'token'               => 'sample-token-12345',
            'created_on'          => date('Y-m-d H:i:s'),
            'orderpayment_type'   => 'Credit Card',
            'order_params'        => '{}',
        ];
    }

    /**
     * Get all order emails for sending
     *
     * 1. Get order emails by type
     * 2. Filter by language and process each mail template
     * 3. Prepare the mailer for each template
     * 4. Set the receivers (customer emails / admins)
     * 5. Return the array
     *
     * @param   object  $order         The order object
     * @param   string  $receiverType  The receiver type ('customer', 'admin', or '*')
     *
     * @return  array<int, object>  Array of email templates with mailer instances
     *
     * @since   6.0.0
     */
    public function getOrderEmails(object $order, string $receiverType = '*'): array
    {
        // 1. Get all mail templates related to this order
        $mailTemplates = $this->getEmailTemplates($order, $receiverType);

        // 2. Group the recipients by the locale each of them reads in
        $groups = $this->resolveRenderLanguages($order, $receiverType);

        // Nothing addressable (no customer email, no configured admin address, or the '*'
        // receiver type) still renders one set of templates, as it did before recipients
        // were resolved per locale — callers read the mailer, not the recipient list.
        if ($groups === []) {
            $groups = [$this->orderLanguageTag($order) => []];
        }

        $result = [];

        foreach ($groups as $tag => $addresses) {
            $tag = (string) $tag;

            // Legacy `.php` presets under layouts/ resolve their own strings through Text::_(),
            // so the loaded language still has to carry this group's locale.
            $this->loadLanguageOverrides($order, $tag);

            foreach ($this->filterByLanguage($order, $mailTemplates, $tag) as $template) {
                // One row can be rendered once per locale group, so each group gets its own
                // copy — sharing the row would hand every group the last group's mailer.
                $template         = clone $template;
                $template->mailer = $this->processTemplate($order, $template, $receiverType, $tag);

                // Set a default in case none is set
                if (!isset($template->receiver_type) || empty($template->receiver_type)) {
                    $template->receiver_type = '*';
                }

                if ($template->mailer !== false && $addresses !== []) {
                    if ($receiverType === 'customer' && \in_array($template->receiver_type, ['customer', '*'], true)) {
                        $template->mailer->addRecipient($addresses);
                    } elseif ($receiverType === 'admin' && \in_array($template->receiver_type, ['admin', '*'], true)) {
                        $template->mailer->addRecipient($addresses);

                        if (isset($order->user_email) && !empty($order->user_email)) {
                            $template->mailer->addReplyTo($order->user_email);
                        }
                    }
                }

                $result[] = $template;
            }
        }

        return $result;
    }

    /**
     * Recipients of this send, grouped by the locale their copy is rendered in.
     *
     * A customer reads the order back in the language they placed it in. An admin address is a
     * standing recipient of every order regardless of who bought, so it reads in its own admin
     * language — the buyer's locale says nothing about what the store's staff read.
     *
     * @return  array<string, list<string>>  Language tag => recipient addresses
     *
     * @since   6.4.0
     */
    private function resolveRenderLanguages(object $order, string $receiverType): array
    {
        if ($receiverType === 'admin') {
            $addresses = array_values(array_unique(array_filter(array_map(
                'trim',
                explode(',', (string) ComponentHelper::getParams('com_j2commerce')->get('admin_email', ''))
            ))));

            return $addresses === [] ? [] : $this->groupAddressesByAdminLanguage($addresses);
        }

        $email = (string) ($order->user_email ?? '');

        return $email === '' ? [] : [$this->orderLanguageTag($order) => [$email]];
    }

    /**
     * Group admin addresses by the `admin_language` of the account that owns each one.
     *
     * `admin_email` is a free-text list, so an address need not belong to an account at all
     * (a shared mailbox, a helpdesk alias). Anything that cannot be resolved to a single
     * account with an installed preference reads in the site-wide admin default, which is
     * also what Joomla itself falls back to for an admin who set none.
     *
     * @param   list<string>  $addresses
     *
     * @return  array<string, list<string>>
     *
     * @since   6.4.0
     */
    private function groupAddressesByAdminLanguage(array $addresses): array
    {
        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->select([$db->quoteName('email'), $db->quoteName('params')])
            ->from($db->quoteName('#__users'))
            ->whereIn($db->quoteName('email'), $addresses, ParameterType::STRING);

        $rows = $db->setQuery($query)->loadObjectList() ?: [];

        /** @var array<string, string|null> $preference */
        $preference = [];

        foreach ($rows as $row) {
            $key = strtolower((string) $row->email);

            // An address more than one account claims has no single preference — default it.
            if (\array_key_exists($key, $preference)) {
                $preference[$key] = null;
                continue;
            }

            $tag              = (string) (new Registry($row->params))->get('admin_language', '');
            $preference[$key] = ($tag !== '' && isset(LanguageHelper::getInstalledLanguages(1)[$tag])) ? $tag : null;
        }

        $default = self::adminDefaultLanguage();
        $groups  = [];

        foreach ($addresses as $address) {
            $groups[$preference[strtolower($address)] ?? $default][] = $address;
        }

        return $groups;
    }

    /**
     * Locale an order's customer-facing output is rendered in: the language the order was
     * placed in, falling back to the site default rather than whatever the current request
     * happens to be — a cron run or an admin status change is not the customer.
     *
     * @since   6.4.0
     */
    public function orderLanguageTag(object $order): string
    {
        $tag = (string) ($order->customer_language ?? '');

        return ($tag !== '' && $tag !== '*' && isset(LanguageHelper::getInstalledLanguages(0)[$tag]))
            ? $tag
            : self::siteDefaultLanguage();
    }

    /** Site default locale, resolved the way SiteApplication resolves it. */
    public static function siteDefaultLanguage(): string
    {
        return self::defaultLanguage('site');
    }

    /** Site-wide admin default locale — Joomla's chain minus the per-user `admin_language` step. */
    public static function adminDefaultLanguage(): string
    {
        return self::defaultLanguage('administrator');
    }

    private static function defaultLanguage(string $clientParam): string
    {
        $installed = LanguageHelper::getInstalledLanguages($clientParam === 'administrator' ? 1 : 0);
        $tag       = (string) ComponentHelper::getParams('com_languages')->get($clientParam, '');

        if ($tag === '' || !isset($installed[$tag])) {
            $tag = (string) Factory::getApplication()->get('language', 'en-GB');
        }

        return isset($installed[$tag]) ? $tag : 'en-GB';
    }

    /**
     * Filter email templates by language preference
     *
     * @param   object              $order          The order object
     * @param   array<int, object>  $mailTemplates  Array of mail templates
     *
     * @return  array<int, object>  Filtered mail templates
     *
     * @since   6.0.0
     */
    protected function filterByLanguage(object $order, array $mailTemplates, ?string $tag = null): array
    {
        $filteredTemplates    = [];
        $defaultTemplateGroup = [];
        $allLangTemplates     = [];
        $params               = ComponentHelper::getParams('com_j2commerce');

        // Look for desired languages
        $languages = [
            $tag ?? $this->orderLanguageTag($order),
            self::siteDefaultLanguage(),
            'en-GB',
        ];

        if (\count($mailTemplates)) {
            // Pass 1 - Give match scores to each template
            foreach ($mailTemplates as $idx => $template) {
                $myLang = $template->language ?? '*';

                // All language templates need not be filtered
                if ($myLang === '*') {
                    $allLangTemplates[] = $template;
                }

                // Make sure the language matches one of our desired languages
                $langPos = array_search($myLang, $languages, true);

                if ($langPos === false) {
                    continue;
                }

                $langScore                       = \count($languages) - $langPos;
                $template->lang_score            = $langScore;
                $filteredTemplates[$langScore][] = $template;
            }
        } else {
            // No templates found, use standard template
            $standardLanguage = $this->getLanguageForTag($languages[0]);
            $standardTemplate = (object) [
                'j2commerce_emailtemplate_id' => 0,
                'email_type'                  => '',
                'receiver_type'               => '*',
                'orderstatus_id'              => '*',
                'group_id'                    => '',
                'paymentmethod'               => '*',
                'subject'                     => $standardLanguage->_('COM_J2COMMERCE_ORDER_EMAIL_TEMPLATE_STANDARD_SUBJECT'),
                'body'                        => $standardLanguage->_('COM_J2COMMERCE_ORDER_EMAIL_TEMPLATE_STANDARD_BODY'),
                'body_source'                 => 'html',
                'body_source_file'            => '',
                'language'                    => '*',
                'enabled'                     => 1,
                'ordering'                    => 1,
                'lang_score'                  => 1,
            ];


            if ($params->get('send_default_email_template', 0) == 1) {
                $defaultTemplateGroup[] = $standardTemplate;
            }
        }

        // Sort by language preference
        krsort($filteredTemplates);

        $result = $defaultTemplateGroup;

        if (\count($filteredTemplates) > 0) {
            foreach ($filteredTemplates as $templateGroup) {
                if (\count($templateGroup) === 0) {
                    continue;
                }

                $result = $templateGroup;
                break;
            }
        }

        // An all-languages row is the fallback for a locale nothing else covers, not an extra
        // send: merging it alongside a matched row mails the customer the same order twice —
        // once translated, once not — the moment a store adds its first per-locale template.
        if ($result === []) {
            $result = $allLangTemplates;
        }

        return $result;
    }

    /**
     * Process an email template with order data
     *
     * @param   object  $order         The order object
     * @param   object  $template      The email template
     * @param   string  $receiverType  The receiver type
     *
     * @return  Mail|false  The configured mailer or false on failure
     *
     * @since   6.0.0
     */
    protected function processTemplate(object $order, object $template, string $receiverType = '*', ?string $tag = null): Mail|false
    {
        if (!isset($order->order_id) || empty($order->order_id)) {
            return false;
        }

        if (\is_array($template)) {
            $template = (object) $template;
        }

        $extras   = [];
        $tag    ??= $this->orderLanguageTag($order);
        $language = $this->getLanguageForTag($tag);

        if (isset($template->body_source) && $template->body_source === 'file') {
            $templateText         = $this->getTemplateFromFile($template, $order, $tag);
            $this->isTemplateFile = true;
        } else {
            $templateText = $template->body ?? '';
        }

        // HTML body sink — opt in to tag encoding.
        $templateText = $this->processTags($templateText, $order, $extras, $receiverType, true, $language, true);
        // The subject is a plain-text header — entity encoding would be shown literally.
        $subject      = $this->processTags($template->subject ?? '', $order, $extras, $receiverType, false, $language);

        return $this->assembleMail($templateText, $subject, $template, $language);
    }

    /** For a message that is not about a placed order: $data stands in as the order; $htmlExtras must arrive already encoded, $textExtras stay plain for the subject. */
    public function buildMailFromTemplate(object $template, object $data, array $htmlExtras, array $textExtras): Mail
    {
        $tag      = $this->orderLanguageTag($data);
        $language = $this->getLanguageForTag($tag);

        return $this->assembleMail(
            $this->processTagsForHtml($this->getTemplateFromFile($template, $data, $tag), $data, $htmlExtras, 'customer', $language),
            $this->processTags((string) ($template->subject ?? ''), $data, $textExtras, 'customer', false, $language),
            $template,
            $language
        );
    }

    private function assembleMail(string $templateText, string $subject, object $template, Language $language): Mail
    {
        $config = Factory::getApplication()->getConfig();

        // An image that cannot be embedded is emitted as this root plus its relative path, so the
        // subpath has to stay on: a host-only root drops the subdirectory of a site installed in one.
        $imageUrl = self::emailSiteRoots()[0] . '/';

        $isHTML = true;

        // Get the mailer
        $mailer = $this->getMailer($isHTML);

        $mailfrom = $config->get('mailfrom');
        $fromname = $config->get('fromname');

        // Third element false leaves PHPMailer's Sender empty, so mail() is called
        // without a -f envelope-sender argument, mirroring core's MailTemplate.
        $mailer->setSender([$mailfrom, $fromname, false]);

        // Set encoding information
        $mailer->CharSet  = 'utf-8';
        $mailer->Encoding = 'base64';

        $mailer->setSubject($subject);

        // Process inline images
        $templateText = $this->processInlineImagesInternal($templateText, $mailer, $imageUrl);

        // Language and direction follow the locale this copy is rendered in, not the locale of whoever
        // triggered the send — an RTL customer's order can be confirmed from an LTR backend.
        $htmlExtra = ' lang="' . htmlspecialchars($language->getTag(), ENT_QUOTES, 'UTF-8') . '"' . ($language->isRTL() ? ' dir="rtl"' : '');

        // Inject custom CSS into <head>. The '<' strip matches the preview and test-send
        // paths, so what a test send renders is what the customer receives. The template's
        // own blocks go in ahead of it, so custom CSS still has the last word.
        [$templateText, $headStyles] = self::splitStyleBlocks($templateText);

        $customCss = trim(str_replace('<', '', $template->custom_css ?? ''));
        if ($customCss !== '') {
            $headStyles .= '<style type="text/css">' . $customCss . '</style>';
        }

        $body = '<html' . $htmlExtra . '><head>'
            . '<meta http-equiv="Content-Type" content="text/html; charset=' . $mailer->CharSet . '">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . $headStyles
            . '</head><body>' . $templateText . '</body></html>';

        $mailer->setBody($body);
        $mailer->AltBody = $this->textVersion($body);

        return $mailer;
    }

    /**
     * processTags() for a caller whose result becomes an HTML body.
     *
     * Same processing, with $escapeHtml already set. That flag cannot default to true --
     * a caller rendering a mail SUBJECT wants the unencoded form, and several do -- so the
     * safe path for an HTML sink is this name rather than remembering a fifth argument.
     * Prefer this over processTags(..., true) in new code.
     *
     * @since 6.6.0
     */
    public function processTagsForHtml(
        string $text,
        object $order,
        array $extras = [],
        string $receiverType = '*',
        ?Language $language = null,
        bool $appendDownloadLinks = false
    ): string {
        return $this->processTags($text, $order, $extras, $receiverType, true, $language, $appendDownloadLinks);
    }

    /**
     * Reduce a stored template body to a fragment plus the <style> blocks to put in <head>.
     *
     * The visual editor's inliner returns a whole-document shape -- the fragment wrapped in
     * <body>, with the rules it cannot inline appended after the closing </body> -- so a body
     * saved before that was corrected carries both. Nested inside the message's own <body> the
     * trailing block sits outside every container, which is how those rules reached recipients
     * as text at the foot of the mail. The editor no longer writes that shape; this keeps the
     * bodies already stored in it rendering correctly.
     *
     * @return array{0: string, 1: string} the body as a fragment, then the <style> blocks
     */
    public static function splitStyleBlocks(string $html): array
    {
        if (stripos($html, '<style') === false && stripos($html, '<body') === false) {
            return [$html, ''];
        }

        $styles = '';
        $body   = preg_replace_callback(
            '#<style\b[^>]*>.*?</style\s*>#is',
            static function (array $matches) use (&$styles): string {
                $styles .= $matches[0];

                return '';
            },
            $html
        );

        if ($body === null) {
            return [$html, ''];
        }

        $body = preg_replace('#^\s*<body\b[^>]*>#i', '', $body) ?? $body;
        $body = preg_replace('#</body\s*>\s*$#i', '', $body) ?? $body;

        return [$body, $styles];
    }

    /**
     * Resolve [LANG:KEY] tokens against a locale.
     *
     * Shared by the send-time pipeline and by the admin screens, which show a template's subject
     * as the wording it will actually send rather than as the token it is stored as. Both have to
     * read the token the same way or the preview stops predicting the email.
     */
    public static function resolveLangTokens(string $text, ?Language $language = null): string
    {
        if (!str_contains($text, '[LANG:')) {
            return $text;
        }

        $language ??= Factory::getApplication()->getLanguage();

        return preg_replace_callback(
            '/\[LANG:([A-Z][A-Z0-9_]*)\]/',
            static fn (array $m): string => $language->_($m[1]),
            $text
        ) ?? $text;
    }

    /**
     * True when the whole string is a single [LANG:KEY] token, which is how the shipped presets
     * store a translatable subject. A subject the merchant typed as literal text is not one, and
     * stays plainly editable.
     */
    public static function isLangToken(string $text): bool
    {
        return (bool) preg_match('/^\[LANG:([A-Z][A-Z0-9_]*)\]$/', trim($text));
    }

    /**
     * The bare key inside a single [LANG:KEY] subject, or an empty string when it is not one.
     */
    public static function extractLangKey(string $text): string
    {
        return preg_match('/^\[LANG:([A-Z][A-Z0-9_]*)\]$/', trim($text), $m) ? $m[1] : '';
    }

    /**
     * The wording every [LANG:KEY] token in a body resolves to, keyed by the bare key.
     *
     * Display only - what a save writes back is always the token, which is the thing every locale
     * shares. Read by the template editors, whose canvas would otherwise show bracket text, and by
     * the controllers that serve a freshly loaded design.
     *
     * The wording is decoded, so it is NOT markup-safe: a consumer must escape it (textContent,
     * escapeHtml) rather than render it as HTML. A store value can survive its filter
     * double-encoded, and the decode below then revives one level of that.
     *
     * @return array<string, string>
     */
    public static function collectLangStrings(string $body): array
    {
        if (!preg_match_all('/\[LANG:([A-Z][A-Z0-9_]*)\]/', $body, $matches)) {
            return [];
        }

        $strings = [];

        foreach (array_unique($matches[1]) as $key) {
            // The GrapesJS canvas prints this wording via textContent/escapeHtml(), so a
            // language value authored as an HTML fragment (&nbsp;, &bull;, &lt;) would show
            // its literal entities. Decode here for display only — the editor always exports
            // the [LANG:KEY] token, never this resolved text, so nothing is written back.
            //
            // ENT_HTML401 deliberately, matching InputFilter::cleanString(): decoding against a
            // wider table than the sanitiser used would revive markup it left inert. Every
            // entity the shipped presets carry decodes the same under either table; the cost is
            // that an HTML5-only named entity a merchant types (&apos;, &colon;) stays literal.
            $strings[$key] = html_entity_decode(
                self::resolveLangTokens('[LANG:' . $key . ']'),
                \ENT_QUOTES | \ENT_HTML401,
                'UTF-8'
            );
        }

        return $strings;
    }

    /**
     * Process template tags and replace with order data
     *
     * @param   string               $text          The template text
     * @param   object               $order         The order object
     * @param   array<string, mixed> $extras        Additional tag replacements
     * @param   string               $receiverType  The receiver type
     * @param   bool                 $escapeHtml    True when the result is rendered as HTML,
     *                                              which encodes every customer-derived tag
     *                                              value. Defaults to false so existing
     *                                              third-party callers — several of which
     *                                              build mail SUBJECTS, where entity encoding
     *                                              would be shown literally in the inbox —
     *                                              keep their current output. Every core
     *                                              HTML sink opts in explicitly. Encoding is all
     *                                              this flag decides.
     * @param   Language|null        $language      Locale this copy is rendered in. Defaults to
     *                                              the order's own, which is what every
     *                                              customer-facing sink wants; the admin copy
     *                                              passes the recipient's admin language.
     * @param   bool                 $appendDownloadLinks  True for a mail body, whose template may
     *                                              predate [DOWNLOAD_LINKS] and so carry no
     *                                              placeholder for it. Defaults to false: an
     *                                              invoice, a packing slip and an admin preview
     *                                              all render the same order without being a
     *                                              delivery mechanism for its files, and each
     *                                              template says for itself whether it wants the
     *                                              block by carrying the tag.
     *
     * @return  string  The processed text
     *
     * @since   6.0.0
     */
    public function processTags(
        string $text,
        object $order,
        array $extras = [],
        string $receiverType = '*',
        bool $escapeHtml = false,
        ?Language $language = null,
        bool $appendDownloadLinks = false
    ): string {
        $params    = ComponentHelper::getParams('com_j2commerce');
        $config    = Factory::getApplication()->getConfig();
        $sitename  = $config->get('sitename');
        $language ??= $this->getLanguageForOrder($order);

        // A message that is not about a placed order (a cart reminder) supplies its own lines. It has
        // no order rows to look up, and the order-summary, after-process and positional-hook events
        // are written against a real order, so none of them run for it.
        $standIn = \is_array($order->email_items ?? null);

        // Site URL roots — resolve to the frontend even when this helper is invoked from the
        // admin app, the scheduler or the console.
        [$siteRoot, $subpathURL] = self::emailSiteRoots();
        $baseURL                 = $siteRoot . '/';

        // Invoice URL — links to myprofile order view (no token; unauthenticated users get login redirect)
        $orderId       = $order->order_id ?? '';
        $invoiceURL    = $this->buildSiteUrl(
            'index.php?option=com_j2commerce&view=myprofile&layout=order&order_id=' . urlencode((string) $orderId),
            $siteRoot,
            $subpathURL
        );

        // Guest order URL — deep link carrying the order token, so no login or lookup form is needed
        $orderToken     = (string) ($order->token ?? '');
        $orderEmail     = (string) ($order->user_email ?? '');
        $linkToConfirm  = $params->get('order_email_link_target', 'confirmation') === 'confirmation';

        // The confirmation target links the order's confirmation page directly with its token, which
        // ConfirmationModel::isAuthorised() accepts, so the link routes through the Confirmation menu item.
        $guestOrderURL = $this->buildSiteUrl(
            $linkToConfirm
                ? 'index.php?option=com_j2commerce&view=confirmation'
                    . '&order_id=' . urlencode((string) $orderId)
                    . '&token=' . urlencode($orderToken)
                : 'index.php?option=com_j2commerce&view=myprofile&layout=order'
                    . '&order_id=' . urlencode((string) $orderId)
                    . '&order_token=' . urlencode($orderToken)
                    . '&order_email=' . urlencode($orderEmail),
            $siteRoot,
            $subpathURL
        );

        // The order token and the address it is paired with are what MyprofileController::validateOrderAccess()
        // accepts in place of a session, so every tag carrying that pair answers to one rule rather than to
        // whichever tag the template happened to use. [DOWNLOAD_LINKS] below already states it.
        $isAdminCopy = $receiverType === 'admin';

        // The stock order templates link their View Order button through [INVOICE_URL], so the
        // link-target setting has to reach it too — held to the same admin rule as [GUEST_ORDER_URL].
        $invoiceTagURL = $linkToConfirm && !$isAdminCopy ? $guestOrderURL : $invoiceURL;

        // Bare myprofile URL — landing page with guest-login form
        $myprofileURL = $this->buildSiteUrl(
            'index.php?option=com_j2commerce&view=myprofile',
            $siteRoot,
            $subpathURL
        );

        // Order date. DateHelper carries the store timezone and this copy's language, so the
        // day and month names land in the same language as the status and country beside them.
        $orderDate = DateHelper::format($order->created_on ?? 'now', null, $language);

        // Get order info
        $orderInfo   = $standIn ? new \stdClass() : $this->getOrderInfo($order);
        $shipping    = $standIn ? new \stdClass() : $this->getOrderShipping($order);
        $orderCoupon = $this->getOrderCoupons($order);
        $status      = $this->getOrderStatus((int) ($order->order_state_id ?? 0));

        $couponCode = '';
        if (!empty($orderCoupon)) {
            $couponCode = $orderCoupon[0]->discount_code ?? '';
        }

        // Every discount carries its own title (`Vendor Discount (Gold - 15%)`, a coupon name,
        // a bulk-discount label); only coupons also carry a code. Checkout's confirmation view
        // and the admin order view both label the row from the title, so the email does too.
        // Sourced only when order_discount is what the order was actually built from: a row can
        // outlive the discount it recorded, and a labelled row the customer was never charged
        // for reads as money taken off.
        $discountRows = ((float) ($order->order_discount ?? 0)) > 0
            ? array_values(array_filter(
                $this->getOrderDiscountRows($order),
                static fn (object $row): bool => (float) ($row->discount_amount ?? 0) > 0
            ))
            : [];

        // One discount that accounts for the whole reduction can be named on the single summary
        // line; two cannot, because [DISCOUNT_AMOUNT] beside it is their sum — naming one of them
        // credits it with the other's money. Multi-discount orders fall back to the templates'
        // generic label, or use [DISCOUNT_LINES] for a row each.
        $discountLabel = \count($discountRows) === 1
            ? (string) ($discountRows[0]->discount_title ?: ($discountRows[0]->discount_code ?? ''))
            : '';

        // A named method with no charge (pickup, free shipping) is still a method the customer
        // chose: the row is present whenever the order carries one, priced at zero if that is
        // what it cost. Gating on the amount alone drops the method from the email entirely.
        $shippingName   = trim((string) ($shipping->ordershipping_name ?? ''));
        $shippingAmount = (float) ($order->order_shipping ?? 0);

        // [SURCHARGE_AMOUNT]/[TAX_AMOUNT] below are scalar tags a custom (editor-built) invoice
        // template can use in place of the [TOTALS] block buildTotalsTable() renders — they need
        // the same bare-fee / tax-inclusive-of-fee convention, or a hand-built template showing
        // both ends up with the surcharge's tax folded into neither, or both, row depending on
        // which tag an admin picked.
        $tagFeeRows     = $this->getOrderFeeRows($order);
        $tagFeeBare     = array_sum(array_map(static fn (object $f): float => max(0.0, (float) $f->amount), $tagFeeRows));
        $tagFeeTax      = array_sum(array_map(static fn (object $f): float => (float) $f->tax, $tagFeeRows));
        $tagSurcharge   = empty($tagFeeRows) ? (float) ($order->order_surcharge ?? 0) : $tagFeeBare;
        $tagTaxTotal    = (float) ($order->order_tax ?? 0) + (float) ($order->order_shipping_tax ?? 0) + $tagFeeTax;

        // Get invoice number
        $invoiceNumber = InvoiceHelper::getInvoiceNumber($order);

        // Get order items as HTML
        $items = $standIn ? '' : $this->loadItemsTemplate($order, $receiverType, $language);

        // Get country/zone names
        $billingCountryName  = $this->getCountryName((int) ($orderInfo->billing_country_id ?? 0));
        $shippingCountryName = $this->getCountryName((int) ($orderInfo->shipping_country_id ?? 0));
        $billingZoneName     = $this->getZoneName((int) ($orderInfo->billing_zone_id ?? 0));
        $shippingZoneName    = $this->getZoneName((int) ($orderInfo->shipping_zone_id ?? 0));

        // [BANK_TRANSFER_INFORMATION] stays pinned to that one plugin for templates already
        // using it; [PAYMENT_INSTRUCTIONS] carries whichever plugin took the order.
        // Both are substituted as HTML, so they pass the same safe-HTML filter the plugin
        // parameter they come from is saved through.
        $safeHtml = InputFilter::getInstance(
            [],
            [],
            InputFilter::ONLY_BLOCK_DEFINED_TAGS,
            InputFilter::ONLY_BLOCK_DEFINED_ATTRIBUTES
        );
        $paymentInstructions = $safeHtml->clean(J2CommerceHelper::getPaymentInstructions($order), 'html');
        $bankTransferInfo    = $safeHtml->clean(J2CommerceHelper::getPaymentInstructions($order, 'payment_banktransfer'), 'html');

        // Format currency
        $formattedTotal = CurrencyHelper::format(
            (float) ($order->order_total ?? 0),
            $order->currency_code ?? '',
            (float) ($order->currency_value ?? 1)
        );

        // Plugin-contributed extra order summary rows
        $orderExtraRows = $standIn ? [] : $this->getOrderSummaryExtraRows($order);
        $extraRowsHtml  = '';
        foreach ($orderExtraRows as $extraRow) {
            $extraRowsHtml .= '<div class="j2c-order-extra-row"><strong>'
                . self::encodeTagDelimiters(htmlspecialchars((string) $extraRow['label'], ENT_QUOTES, 'UTF-8')) . ':</strong> '
                . self::encodeTagDelimiters(htmlspecialchars((string) $extraRow['value'], ENT_QUOTES, 'UTF-8')) . '</div>';
        }

        $tags = [
            "\\n"                         => "\n",
            '[SITENAME]'                  => $sitename,
            '[SITEURL]'                   => $baseURL,
            '[INVOICE_URL]'               => $invoiceTagURL,
            '[ORDERID]'                   => $order->order_id ?? '',
            '[INVOICENO]'                 => $invoiceNumber,
            '[ORDERDATE]'                 => $orderDate,
            '[ORDERSTATUS]'               => $language->_($status->orderstatus_name ?? ''),
            '[ORDERAMOUNT]'               => $formattedTotal,
            '[CUSTOMER_NAME]'             => ($orderInfo->billing_first_name ?? '') . ' ' . ($orderInfo->billing_last_name ?? ''),
            '[BILLING_FIRSTNAME]'         => $orderInfo->billing_first_name ?? '',
            '[BILLING_LASTNAME]'          => $orderInfo->billing_last_name ?? '',
            '[BILLING_EMAIL]'             => $order->user_email ?? '',
            '[BILLING_ADDRESS_1]'         => $orderInfo->billing_address_1 ?? '',
            '[BILLING_ADDRESS_2]'         => $orderInfo->billing_address_2 ?? '',
            '[BILLING_CITY]'              => $orderInfo->billing_city ?? '',
            '[BILLING_ZIP]'               => $orderInfo->billing_zip ?? '',
            '[BILLING_COUNTRY]'           => $language->_($billingCountryName),
            '[BILLING_STATE]'             => $language->_($billingZoneName),
            '[BILLING_COMPANY]'           => $orderInfo->billing_company ?? '',
            '[BILLING_VATID]'             => $orderInfo->billing_tax_number ?? '',
            '[BILLING_PHONE]'             => $orderInfo->billing_phone_1 ?? '',
            '[BILLING_MOBILE]'            => $orderInfo->billing_phone_2 ?? '',
            '[SHIPPING_FIRSTNAME]'        => $orderInfo->shipping_first_name ?? '',
            '[SHIPPING_LASTNAME]'         => $orderInfo->shipping_last_name ?? '',
            '[SHIPPING_ADDRESS_1]'        => $orderInfo->shipping_address_1 ?? '',
            '[SHIPPING_ADDRESS_2]'        => $orderInfo->shipping_address_2 ?? '',
            '[SHIPPING_CITY]'             => $orderInfo->shipping_city ?? '',
            '[SHIPPING_ZIP]'              => $orderInfo->shipping_zip ?? '',
            '[SHIPPING_COUNTRY]'          => $language->_($shippingCountryName),
            '[SHIPPING_STATE]'            => $language->_($shippingZoneName),
            '[SHIPPING_COMPANY]'          => $orderInfo->shipping_company ?? '',
            '[SHIPPING_VATID]'            => $orderInfo->shipping_tax_number ?? '',
            '[SHIPPING_PHONE]'            => $orderInfo->shipping_phone_1 ?? '',
            '[SHIPPING_MOBILE]'           => $orderInfo->shipping_phone_2 ?? '',
            '[SHIPPING_METHOD]'           => self::translateKey($shipping->ordershipping_name ?? '', $language),
            '[SHIPPING_TYPE]'             => self::translateKey($shipping->ordershipping_name ?? '', $language),
            '[SHIPPING_TRACKING_ID]'      => $shipping->ordershipping_tracking_id ?? '',
            '[CUSTOMER_NOTE]'             => self::encodeTagDelimiters(nl2br(htmlspecialchars((string) ($order->customer_note ?? ''), ENT_QUOTES, 'UTF-8'))),
            '[PAYMENT_TYPE]'              => $this->getPaymentMethodTitle($order->orderpayment_type ?? '', $language),
            '[ORDER_TOKEN]'               => $isAdminCopy ? '' : $orderToken,
            '[TOKEN]'                     => $isAdminCopy ? '' : $orderToken,
            '[MYPROFILE_URL]'             => $myprofileURL,
            '[GUEST_ORDER_URL]'           => $isAdminCopy ? $invoiceURL : $guestOrderURL,
            '[COUPON_CODE]'               => $couponCode,
            '[DISCOUNT_LABEL]'            => $language->_($discountLabel),
            '[BANK_TRANSFER_INFORMATION]' => $bankTransferInfo,
            '[PAYMENT_INSTRUCTIONS]'      => $paymentInstructions,
            '[SHIPPING_TOTAL_WEIGHT]'     => $standIn ? '' : $this->getTotalShippingWeight($order),
            '[SHIPPING_AMOUNT]'           => ($shippingName !== '' || $shippingAmount > 0) ? CurrencyHelper::format($shippingAmount, $order->currency_code ?? '', (float) ($order->currency_value ?? 1)) : '',
            '[DISCOUNT_AMOUNT]'           => ((float) ($order->order_discount ?? 0)) > 0 ? CurrencyHelper::format((float) $order->order_discount, $order->currency_code ?? '', (float) ($order->currency_value ?? 1)) : '',
            '[TAX_AMOUNT]'                => $tagTaxTotal > 0 ? CurrencyHelper::format($tagTaxTotal, $order->currency_code ?? '', (float) ($order->currency_value ?? 1)) : '',
            '[SURCHARGE_AMOUNT]'          => $tagSurcharge > 0 ? CurrencyHelper::format($tagSurcharge, $order->currency_code ?? '', (float) ($order->currency_value ?? 1)) : '',
            '[SUBTOTAL]'                  => CurrencyHelper::format((float) ($order->order_subtotal ?? 0), $order->currency_code ?? '', (float) ($order->currency_value ?? 1)),
            '[ORDER_EXTRA_ROWS]'          => $extraRowsHtml,
            '[TOTALS]'                    => !$standIn && str_contains($text, '[TOTALS]') ? $this->buildTotalsTable($order, $orderExtraRows, $language) : '',
            '[CURRENT_YEAR]'              => DateHelper::currentYear($language),
            '[PRINT_DATE]'                => DateHelper::format('now', null, $language),
            '[ITEMS]'                     => $items,
            '[PACKING_ITEMS]'             => $standIn ? '' : $this->loadPackingItemsTemplate($order, $language),
        ];

        // Get customer user groups
        if (isset($order->user_id) && $order->user_id > 0) {
            $groupNames                = $this->getUserGroupNames((int) $order->user_id);
            $tags['[CUSTOMER_GROUPS]'] = trim(implode(',', $groupNames), ',');
        }

        // Brand configuration shortcodes. These are RAW_HTML_TAGS members of kind 2: the
        // escaping loop skips them so the URL tags survive an href position unencoded, which
        // means the constraint has to come from here. [LOGO_MAX_HEIGHT]'s int cast is the
        // model — a producer-side guarantee holds whichever attribute a template uses.
        // $attr pairs htmlspecialchars() with encodeTagDelimiters() for the same reason the
        // escaping loop does: htmlspecialchars() leaves [ ] { } alone, and the substitution
        // loop, processCustomFields(), processPositionalHooks() and the unmatched-tag sweep
        // all read those as template syntax. An HTML parser decodes the entities back, so the
        // URL the browser resolves is unchanged.
        $attr  = static fn (string $value): string => self::encodeTagDelimiters(
            htmlspecialchars($value, ENT_QUOTES, 'UTF-8')
        );
        $color = static function (string $key, string $default) use ($params): string {
            $value = (string) $params->get($key, $default);

            return preg_match('/^#[0-9A-Fa-f]{3,8}$/', $value) === 1 ? $value : $default;
        };

        $logoRaw = $params->get('email_logo_url', '');
        $logoUrl = '';
        if (!empty($logoRaw)) {
            $logoUrl = HTMLHelper::cleanImageURL($logoRaw)->url;
            if (!str_starts_with($logoUrl, 'http')) {
                $logoUrl = rtrim($baseURL, '/') . '/' . ltrim($logoUrl, '/');
            }
            $logoUrl = self::encodeUrlPath($logoUrl);
        }
        // The width that holds the logo's aspect ratio at the configured height. An email client
        // is not required to honour CSS, so the intrinsic width has to reach the markup as an
        // attribute or the header logo stretches. Read from the raw value: cleanImageURL() has
        // already dropped the #joomlaImage:// fragment the dimensions live in. Empty when they
        // cannot be read, which leaves the template's own sizing in charge.
        $logoHeight = (int) $params->get('email_logo_max_height', 60);
        $logoWidth  = !empty($logoRaw) ? ImageHelper::scaleToHeight((string) $logoRaw, $logoHeight)['width'] : 0;

        $tags['[STORE_LOGO_URL]']   = $attr($logoUrl);
        $tags['[LOGO_MAX_HEIGHT]']  = (string) $logoHeight;
        $tags['[LOGO_WIDTH]']       = $logoWidth > 0 ? (string) $logoWidth : '';
        $tags['[ACCENT_COLOR]']     = $color('email_accent_color', '#2563EB');
        $tags['[HEADER_BG_COLOR]']  = $color('email_header_bg', '#FFFFFF');
        $tags['[EMAIL_BG_COLOR]']   = $color('email_bg_color', '#F8FAFC');
        $tags['[TEXT_COLOR]']       = $color('email_text_color', '#334155');
        $tags['[FOOTER_TEXT]']      = $params->get('email_footer_text', '');
        $tags['[SOCIAL_FACEBOOK]']  = $attr((string) $params->get('email_social_facebook', ''));
        $tags['[SOCIAL_INSTAGRAM]'] = $attr((string) $params->get('email_social_instagram', ''));
        $tags['[SOCIAL_TWITTER]']   = $attr((string) $params->get('email_social_twitter', ''));

        // Text on an accent-filled button: the first of white, slate, black that keeps 4.5:1 on the accent.
        $tags['[ACCENT_TEXT_COLOR]'] = self::readableTextOn($tags['[ACCENT_COLOR]']);

        // With no width to emit, take the attribute out with its tag. Sweeping ' width=""' from
        // the finished body would also take a merchant's own empty width attribute with it.
        if ($tags['[LOGO_WIDTH]'] === '') {
            $text = str_replace(' width="[LOGO_WIDTH]"', '', $text);
        }

        // Store info shortcodes
        $tags['[STORE_NAME]']      = $params->get('store_name', '');
        $tags['[STORE_ADDRESS_1]'] = $params->get('store_address_1', '');
        $tags['[STORE_ADDRESS_2]'] = $params->get('store_address_2', '');
        $tags['[STORE_CITY]']      = $params->get('store_city', '');
        $tags['[STORE_ZIP]']       = $params->get('store_zip', '');
        $tags['[STORE_PHONE]']     = $params->get('store_phone', '');
        $tags['[STORE_EMAIL]']     = $params->get('admin_email', '');
        $tags['[STORE_COUNTRY]']   = $this->getCountryName((int) $params->get('country_id', 0));
        $tags['[STORE_STATE]']     = $this->getZoneName((int) $params->get('zone_id', 0));

        // Lowercase aliases for brand shortcodes (TinyMCE/GrapesJS may lowercase them)
        $tags['[accent_color]']    = $tags['[ACCENT_COLOR]'];
        $tags['[header_bg_color]'] = $tags['[HEADER_BG_COLOR]'];
        $tags['[email_bg_color]']  = $tags['[EMAIL_BG_COLOR]'];
        $tags['[text_color]']      = $tags['[TEXT_COLOR]'];

        // Tax line items with profile names (from ordertaxes table)
        $tags['[TAX_LINES]'] = $this->buildTaxLines($order, $language);

        // Download links for the order's digital files
        $downloadLinks           = $isAdminCopy
            ? ''
            : $this->buildDownloadLinks($order, $siteRoot, $subpathURL, $language);
        $tags['[DOWNLOAD_LINKS]'] = $downloadLinks;

        // Templates saved before this tag existed carry no placeholder for it, so a store that
        // sells downloads would still mail an order with no way to reach the files. Append the
        // block only when the caller asked for it and the template did not place it itself.
        // Case-insensitive, and curly braces too: both forms are normalised to the canonical
        // tag further down, so testing only the canonical spelling here would append a second
        // copy to a template that does carry the tag.
        $appendDownloadLinks = $appendDownloadLinks
            && $downloadLinks !== ''
            && !preg_match('/[\[{]DOWNLOAD_LINKS[\]}]/i', $text);

        // Discount line items with their own titles (from orderdiscounts table)
        $tags['[DISCOUNT_LINES]'] = $this->buildDiscountLines($order, $discountRows, $language);

        // Encode every tag value that is not deliberately HTML; a tag added later is escaped by default.
        // The delimiters go with it: htmlspecialchars() leaves [ and ] alone, and the replacement
        // loop below plus processCustomFields(), processPositionalHooks() and the unmatched-tag
        // sweep all read them, so a value carrying either one would be read as template syntax by
        // whichever pass reached it next. Encoded, it still displays as typed.
        if ($escapeHtml) {
            foreach ($tags as $tagKey => $tagValue) {
                if (\in_array($tagKey, self::RAW_HTML_TAGS, true) || !\is_scalar($tagValue)) {
                    continue;
                }

                $tags[$tagKey] = self::encodeTagDelimiters(
                    htmlspecialchars((string) $tagValue, ENT_QUOTES, 'UTF-8')
                );
            }
        }

        // Plugin- and caller-supplied extras stay raw: they are authored server-side
        // and several payment plugins deliberately contribute markup.
        $tags = array_merge($tags, $extras);

        // Clean up GrapesJS data-j2c-src placeholders (may be persisted in DB from earlier saves)
        if (str_contains($text, 'data-j2c-src')) {
            $text = preg_replace_callback(
                '/<img([^>]*?)data-j2c-src="(\[[A-Z_]+\])"([^>]*?)>/i',
                static function (array $m): string {
                    $attrs = preg_replace('/\ssrc="[^"]*"/i', '', $m[1] . $m[3]);
                    return '<img' . $attrs . ' src="' . $m[2] . '">';
                },
                $text
            );
        }

        // Unwrap comment-carried structural markers: <!--[ITEMS_LOOP]--> → [ITEMS_LOOP].
        //
        // A loop or conditional marker has to sit in table element context — between </tr> and
        // <tr> — but HTML5 foster parenting moves character data found there out of the table
        // entirely (§13.2.6.4.9 "in table"), so a bare [ITEMS_LOOP] is relocated on every editor
        // round-trip: the markers collapse together outside the table and the row they delimited
        // is left unguarded. Comment tokens are inserted in place by that same insertion mode, so
        // carrying the marker inside a comment is what keeps it where the template put it.
        //
        // Both spellings are accepted for as long as saved templates carry either: the shipped
        // presets use the comment form, templates written before it stay on the bare form.
        $text = preg_replace(
            '/<!--\s*(\[\/?[A-Za-z][A-Za-z0-9_]*(?::[A-Za-z][A-Za-z0-9_]*)?\])\s*-->/',
            '$1',
            $text
        ) ?? $text;

        // Normalize curly-brace shortcodes {TAG} → [TAG] (TinyMCE sometimes converts brackets)
        $text = preg_replace_callback('/\{([A-Z][A-Z0-9_]*)\}/', static function (array $m) use ($tags): string {
            $bracket = '[' . $m[1] . ']';
            return isset($tags[$bracket]) ? $bracket : $m[0];
        }, $text);

        // Normalize lowercase shortcodes → UPPERCASE (GrapesJS lowercases attribute-like text)
        // Matches any [tag], [/tag], [PREFIX:tag] pattern containing at least one lowercase letter
        $text = preg_replace_callback('/\[(\/?[a-zA-Z][a-zA-Z0-9_]*(?::[a-zA-Z][a-zA-Z0-9_]*)?)\]/', static function (array $m): string {
            return '[' . strtoupper($m[1]) . ']';
        }, $text);

        // [LANG:KEY] — any language key, resolved in this copy's locale. This is what lets one
        // template serve every locale: the shipped presets carry their wording as keys instead
        // of literal text, and a store can add its own through a Joomla language override.
        //
        // Resolved ahead of the conditional and tag passes so a translated string can carry its
        // own [SHORTCODE]s and [IF:] blocks. That matters for grammar: languages order a
        // sentence differently, so "your order", [ORDERID] and "has shipped" have to be one
        // translatable string rather than three fragments pinned around a fixed placeholder.
        //
        // Not HTML-encoded, for the same reason [FOOTER_TEXT] is not: the value is authored by
        // the merchant or the translator, in the same trust position as the template body it is
        // substituted into, and it carries deliberate markup and entities (&copy;, &bull;).
        $text = self::resolveLangTokens($text, $language);

        // Process conditional blocks BEFORE tag replacement
        $text = $this->processConditionalBlocks($text, $tags);

        // Replace tags
        foreach ($tags as $key => $value) {
            if (!empty($key) && $value !== null && !empty($text)) {
                $text = str_replace($key, (string) $value, $text);
            }
        }

        // Process [ITEMS_LOOP]...[/ITEMS_LOOP] custom item rendering
        $text = $this->processItemsLoop($text, $order);

        // Process custom fields
        $text = $this->processCustomFields($orderInfo, 'billing', $text, $language);
        $text = $this->processCustomFields($orderInfo, 'shipping', $text, $language);
        $text = $this->processCustomFields($orderInfo, 'payment', $text, $language);

        if (!$standIn) {
            // Dispatch plugin event for custom tag processing
            Factory::getApplication()->getDispatcher()->dispatch(
                'onJ2CommerceAfterProcessTags',
                new \Joomla\CMS\Event\GenericEvent('onJ2CommerceAfterProcessTags', [
                    'text'  => &$text,
                    'order' => $order,
                    'tags'  => $tags,
                ])
            );

            // Process positional hook shortcodes via plugin events
            $text = $this->processPositionalHooks($text, $order, $receiverType);
        }

        // Remove any unprocessed tags. Conditional-comment keywords are not tags: keep every
        // token that opens a conditional ([if mso], [if !mso], [if gte mso 9], [if IE]) or
        // closes one ([endif]), or the branch the author wrote is left as broken markup.
        preg_match_all("^\[(.*?)\]^", $text, $removeFields, PREG_PATTERN_ORDER);

        if (\count($removeFields[1]) > 0) {
            foreach ($removeFields[1] as $fieldName) {
                if (!preg_match('/^(?:if\s|endif$)/i', $fieldName)) {
                    $text = str_replace('[' . $fieldName . ']', '', $text);
                }
            }
        }

        // Collapse consecutive <br> tags separated only by whitespace (leftover from removed conditionals)
        $text = preg_replace('/(<br\s*\/?>)(\s*<br\s*\/?>)+/', '$1', $text);

        if ($appendDownloadLinks) {
            $text .= $downloadLinks;
        }

        return $text;
    }

    /**
     * Process [IF:TAG]...[/IF:TAG] and [IFNOT:TAG]...[/IFNOT:TAG] conditional blocks.
     *
     * A single pass only resolves the outermost level: preg_replace_callback resumes scanning
     * after the text the callback returned, so a nested block inside a kept outer block is never
     * evaluated and survives to the unprocessed-tag sweep, which strips the markers and leaves
     * the inner content unconditionally (`Discount ()` for an empty [COUPON_CODE]). Repeat until
     * the text stops changing so each nesting level is resolved in turn.
     */
    private function processConditionalBlocks(string $text, array $tags): string
    {
        for ($pass = 0; $pass < self::MAX_CONDITIONAL_PASSES; $pass++) {
            $processed = $this->processConditionalPass($text, $tags);

            if ($processed === $text) {
                return $text;
            }

            $text = $processed;
        }

        // Anything still nested deeper than this falls through to the unprocessed-tag sweep,
        // which strips the markers and keeps the content unconditionally — say so, or a template
        // nested that deep is just quietly wrong.
        if ($this->processConditionalPass($text, $tags) !== $text) {
            Log::add(
                'Email template conditionals nested deeper than ' . self::MAX_CONDITIONAL_PASSES . ' levels were left unresolved.',
                Log::WARNING,
                'com_j2commerce'
            );
        }

        return $text;
    }

    /** Resolve one nesting level of [IF:TAG] / [IFNOT:TAG] blocks. */
    private function processConditionalPass(string $text, array $tags): string
    {
        // Process [IF:TAG] — keep content if tag value is non-empty, remove if empty
        // Skip ITEM_* tags — those are per-item tags processed inside processItemsLoop
        $text = preg_replace_callback(
            '/\[IF:([A-Z0-9_]+)\](.*?)\[\/IF:\1\]/s',
            function (array $m) use ($tags): string {
                if (str_starts_with($m[1], 'ITEM_')) {
                    return $m[0];
                }
                $tagKey = '[' . $m[1] . ']';
                return !empty($tags[$tagKey]) ? $m[2] : '';
            },
            $text
        );

        // Process [IFNOT:TAG] — keep content if tag value is empty, remove if non-empty
        $text = preg_replace_callback(
            '/\[IFNOT:([A-Z0-9_]+)\](.*?)\[\/IFNOT:\1\]/s',
            function (array $m) use ($tags): string {
                if (str_starts_with($m[1], 'ITEM_')) {
                    return $m[0];
                }
                $tagKey = '[' . $m[1] . ']';
                return empty($tags[$tagKey]) ? $m[2] : '';
            },
            $text
        );

        return $text;
    }

    /** Process [ITEMS_LOOP]...[/ITEMS_LOOP] with per-item shortcodes. */
    private function processItemsLoop(string $text, object $order): string
    {
        // [ITEM_NAME] alone is enough to enter: the repair below runs on templates whose loop
        // markers the editor has already carried off, so there may be no [ITEMS_LOOP] left to
        // recognise the template by.
        if (!str_contains($text, '[ITEMS_LOOP]') && !str_contains($text, '[ITEM_NAME]')) {
            return $text;
        }

        // Repair editor-mangled templates, where foster parenting has moved the loop markers out
        // of the table and left the item row unguarded. The markers land wherever the table's
        // parent was, so they can come back collapsed together, split by other content, or with
        // one of the pair dropped altogether — testing only for the collapsed spelling left the
        // rest unrepaired, and an unrepaired row reaches the unprocessed-tag sweep, which strips
        // every [ITEM_*] marker and renders one blank row in place of the order's items.
        //
        // The condition is the outcome rather than any one mangling: an item row that no marker
        // pair encloses. The row may contain nested tables (the IFNOT:ITEM_IMAGE fallback) whose
        // inner </tr> defeats a plain regex, so the rewrap walks <tr> nesting.
        // Gated on [ITEM_NAME] because that is what wrapItemRowInLoop() locates the row by: a loop
        // whose row names no item leaves the markers it still has alone rather than stripping them.
        if (str_contains($text, '[ITEM_NAME]') && !$this->itemRowIsInsideLoop($text)) {
            $text = preg_replace('/\[\/?ITEMS_LOOP\]/', '', $text) ?? $text;
            $text = $this->wrapItemRowInLoop($text);
        }

        if (!str_contains($text, '[ITEMS_LOOP]')) {
            return $text;
        }

        $baseURL = self::emailSiteRoots()[0] . '/';

        return preg_replace_callback(
            '/\[ITEMS_LOOP\](.*?)\[\/ITEMS_LOOP\]/s',
            function (array $m) use ($order, $baseURL): string {
                $template = $m[1];

                // A message about something that is not an order yet (a cart reminder) hands its
                // lines in already shaped as order items.
                $supplied = \is_array($order->email_items ?? null);

                if ($supplied) {
                    $items = $order->email_items;
                } else {
                    $db      = self::getDatabase();
                    $orderId = $order->order_id ?? '';
                    $query   = $db->getQuery(true)
                        ->select('*')
                        ->from($db->quoteName('#__j2commerce_orderitems'))
                        ->where($db->quoteName('order_id') . ' = :order_id')
                        ->bind(':order_id', $orderId);
                    $db->setQuery($query);
                    $items = $db->loadObjectList() ?: [];
                }

                if (empty($items)) {
                    return '';
                }

                $currencyCode   = $order->currency_code ?? '';
                $currencyValue  = (float) ($order->currency_value ?? 1);
                $params         = ComponentHelper::getParams('com_j2commerce');
                $showThumbnails = ConfigHelper::showEmailThumbnails();
                $attributeRows  = $this->loadOrderItemAttributeRows($items);
                $result         = '';

                foreach ($items as $item) {
                    $optionText = $this->decodeOrderItemAttributes($item, $attributeRows);

                    // Look up product image via ImageHelper for optimal size. An empty tag is the
                    // off-switch: [IF:ITEM_IMAGE] drops its block and [IFNOT:ITEM_IMAGE] keeps its
                    // fallback, so the template collapses its own markup.
                    $imageUrl = $showThumbnails
                        ? $this->getProductImageForEmail((int) ($item->product_id ?? 0), $baseURL)
                        : '';

                    // AfterDisplayLineItemTitle subscribers are written against a placed order.
                    $annotations = $supplied
                        ? ''
                        : (string) J2CommerceHelper::plugin()->eventWithHtml('AfterDisplayLineItemTitle', [$item, $order, &$params]);

                    $itemTags = [
                        '[ITEM_NAME]'        => self::encodeTagDelimiters(htmlspecialchars($item->orderitem_name ?? '')),
                        '[ITEM_SKU]'         => self::encodeTagDelimiters(htmlspecialchars($item->orderitem_sku ?? '')),
                        '[ITEM_QTY]'         => (string) (int) ($item->orderitem_quantity ?? 0),
                        '[ITEM_PRICE]'       => CurrencyHelper::format((float) ($item->orderitem_price ?? 0), $currencyCode, $currencyValue),
                        '[ITEM_TOTAL]'       => CurrencyHelper::format((float) ($item->orderitem_finalprice ?? 0), $currencyCode, $currencyValue),
                        '[ITEM_IMAGE]'       => htmlspecialchars($imageUrl),
                        '[ITEM_OPTIONS]'     => $optionText,
                        '[ITEM_WEIGHT]'      => (string) (float) ($item->orderitem_weight ?? 0),
                        '[ITEM_ANNOTATIONS]' => $annotations,
                    ];

                    // Process per-item [IF:ITEM_*] and [IFNOT:ITEM_*] conditionals
                    $row = $this->processItemConditionals($template, $itemTags);

                    // Replace per-item tags
                    foreach ($itemTags as $key => $value) {
                        $row = str_replace($key, $value, $row);
                    }
                    $result .= $row;
                }

                return $result;
            },
            $text
        );
    }

    /** Process [IF:ITEM_*] and [IFNOT:ITEM_*] conditional blocks within a single item row. */
    private function processItemConditionals(string $text, array $itemTags): string
    {
        $text = preg_replace_callback(
            '/\[IF:(ITEM_[A-Z_]+)\](.*?)\[\/IF:\1\]/s',
            function (array $m) use ($itemTags): string {
                $tagKey = '[' . $m[1] . ']';
                return !empty($itemTags[$tagKey]) ? $m[2] : '';
            },
            $text
        );

        $text = preg_replace_callback(
            '/\[IFNOT:(ITEM_[A-Z_]+)\](.*?)\[\/IFNOT:\1\]/s',
            function (array $m) use ($itemTags): string {
                $tagKey = '[' . $m[1] . ']';
                return empty($itemTags[$tagKey]) ? $m[2] : '';
            },
            $text
        );

        return $text;
    }

    /** True when a surviving [ITEMS_LOOP]…[/ITEMS_LOOP] pair encloses an [ITEM_NAME]. */
    private function itemRowIsInsideLoop(string $text): bool
    {
        // === 1 rather than a bool cast: preg_match returns false on a backtrack-limit abort, and
        // "the check failed" is not "no pair encloses it" — that would strip markers on a template
        // too large to scan, which is the one case where they are most likely still correct.
        return preg_match('/\[ITEMS_LOOP\](?:(?!\[ITEMS_LOOP\]).)*?\[ITEM_NAME\].*?\[\/ITEMS_LOOP\]/s', $text) === 1;
    }

    /** Find the outer <tr> containing [ITEM_NAME] using nesting-aware search and wrap in ITEMS_LOOP. */
    private function wrapItemRowInLoop(string $text): string
    {
        $itemPos = strpos($text, '[ITEM_NAME]');
        if ($itemPos === false) {
            return $text;
        }

        // Collect all <tr> and </tr> positions before [ITEM_NAME]
        $before = substr($text, 0, $itemPos);
        preg_match_all('/<(\/?)tr\b[^>]*>/i', $before, $matches, PREG_OFFSET_CAPTURE);

        // Walk forward tracking nesting — unmatched <tr> tags remain on the stack
        $stack = [];
        foreach ($matches[0] as $i => $match) {
            if ($matches[1][$i][0] !== '/') {
                $stack[] = $match[1]; // push <tr> position
            } elseif (!empty($stack)) {
                array_pop($stack); // matched </tr> closes a <tr>
            }
        }

        // $stack holds positions of unmatched <tr> opens before [ITEM_NAME].
        // The item row is always the innermost (last) unmatched <tr> on the stack.
        if (empty($stack)) {
            return $text;
        }

        $idx          = \count($stack) - 1;
        $outerTrStart = $stack[$idx];
        $openCount    = \count($stack) - $idx; // nesting depth from chosen <tr> inward

        // Walk forward from [ITEM_NAME] to find the matching </tr> for the outermost <tr>
        $after = substr($text, $itemPos);
        preg_match_all('/<(\/?)tr\b[^>]*>/i', $after, $matches, PREG_OFFSET_CAPTURE);

        $depth      = $openCount;
        $outerTrEnd = null;
        foreach ($matches[0] as $i => $match) {
            if ($matches[1][$i][0] !== '/') {
                $depth++;
            } else {
                $depth--;
                if ($depth === 0) {
                    $outerTrEnd = $itemPos + $match[1] + \strlen($match[0]);
                    break;
                }
            }
        }

        if ($outerTrEnd === null) {
            return $text;
        }

        return substr($text, 0, $outerTrStart)
            . '[ITEMS_LOOP]'
            . substr($text, $outerTrStart, $outerTrEnd - $outerTrStart)
            . '[/ITEMS_LOOP]'
            . substr($text, $outerTrEnd);
    }

    /** Attribute rows keyed by orderitem_id — the store admin-added lines write their options to. */
    private function loadOrderItemAttributeRows(array $items): array
    {
        $itemIds = array_values(array_filter(array_map(
            static fn (object $item): int => (int) ($item->j2commerce_orderitem_id ?? 0),
            $items
        )));

        if ($itemIds === []) {
            return [];
        }

        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->select($db->quoteName(['orderitem_id', 'orderitemattribute_name', 'orderitemattribute_value', 'orderitemattribute_type']))
            ->from($db->quoteName('#__j2commerce_orderitemattributes'))
            ->whereIn($db->quoteName('orderitem_id'), $itemIds);
        $db->setQuery($query);

        $rows = [];

        foreach ($db->loadObjectList() ?: [] as $row) {
            $rows[(int) $row->orderitem_id][] = $row;
        }

        return $rows;
    }

    /**
     * "Option: Value" HTML text for one line, read the way the order views read it: the attribute
     * rows when the line has them, else the column resolved against the line's product.
     */
    private function decodeOrderItemAttributes(object $item, array $attributeRows): string
    {
        $attributes = $attributeRows[(int) ($item->j2commerce_orderitem_id ?? 0)]
            ?? OrderItemAttributeHelper::parseRawAttributes(
                (string) ($item->orderitem_attributes ?? ''),
                (int) ($item->product_id ?? 0)
            );

        return empty($attributes) ? '' : OrderItemAttributeHelper::formatForEmail($attributes);
    }

    /** J2htmlHelper::translateKey() in the recipient's language: a bare language key is translated, stored text is kept. */
    private static function translateKey(?string $text, Language $language): string
    {
        $text = trim((string) $text);

        return preg_match('/^[A-Z][A-Z0-9_]*$/', $text) ? $language->_($text) : $text;
    }

    /** Build nested table for tax line items with profile name and amount. */
    private function buildTaxLines(object $order, Language $language): string
    {
        $orderId = $order->order_id ?? '';
        if ($orderId === '') {
            return '';
        }

        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->select([$db->quoteName('ordertax_title'), $db->quoteName('ordertax_percent'), $db->quoteName('ordertax_amount')])
            ->from($db->quoteName('#__j2commerce_ordertaxes'))
            ->where($db->quoteName('order_id') . ' = :order_id')
            ->bind(':order_id', $orderId);
        $taxes = $db->setQuery($query)->loadObjectList() ?: [];

        if (empty($taxes)) {
            return '';
        }

        $currencyCode  = $order->currency_code ?? '';
        $currencyValue = (float) ($order->currency_value ?? 1);
        $rows          = '';
        $profileSum    = 0.0;

        $line = static function (string $label, float $amount) use ($currencyCode, $currencyValue): string {
            return '<tr>'
                . '<td style="padding: 6px 20px; font-size: 13px; color: #6b7280;">' . $label . '</td>'
                . '<td style="padding: 6px 20px; font-size: 13px; color: #6b7280; text-align: right;">'
                . CurrencyHelper::format($amount, $currencyCode, $currencyValue) . '</td>'
                . '</tr>';
        };

        foreach ($taxes as $tax) {
            $profileSum += (float) $tax->ordertax_amount;

            if ((float) $tax->ordertax_amount <= 0) {
                continue;
            }
            $title   = self::encodeTagDelimiters(htmlspecialchars($tax->ordertax_title));
            $percent = (float) $tax->ordertax_percent;
            $label   = $title . ($percent > 0 ? ' (' . rtrim(rtrim(number_format($percent, 2), '0'), '.') . '%)' : '');
            $rows .= $line($label, (float) $tax->ordertax_amount);
        }

        // Shipping tax sits outside these rows whenever the store shows it on its own line —
        // without this the tag reports less tax than the order was charged.
        $remainder = round(
            (float) ($order->order_tax ?? 0) + (float) ($order->order_shipping_tax ?? 0) - $profileSum,
            CurrencyHelper::getDecimalPlace($currencyCode)
        );

        if ($remainder > 0) {
            $rows .= $line($language->_('COM_J2COMMERCE_FIELD_SHIPPING_TAX'), $remainder);
        }

        if ($rows === '') {
            return '';
        }

        return '<table width="100%" cellpadding="0" cellspacing="0" border="0">' . $rows . '</table>';
    }

    /**
     * Build nested table for discount line items, each labelled with its own title.
     *
     * @param   list<object>  $discountRows  From getOrderDiscountRows().
     */
    private function buildDiscountLines(object $order, array $discountRows, Language $language): string
    {
        if (empty($discountRows)) {
            return '';
        }

        $currencyCode  = $order->currency_code ?? '';
        $currencyValue = (float) ($order->currency_value ?? 1);
        $rows          = '';

        foreach ($discountRows as $discount) {
            $amount = (float) $discount->discount_amount;
            $label  = (string) ($discount->discount_title ?: ($discount->discount_code ?? ''));
            $label  = $label === '' ? $language->_('COM_J2COMMERCE_CART_DISCOUNT') : $language->_($label);

            $rows .= '<tr>'
                . '<td style="padding: 6px 20px; font-size: 13px; color: #059669;">' . self::encodeTagDelimiters(htmlspecialchars($label, ENT_QUOTES, 'UTF-8')) . '</td>'
                . '<td style="padding: 6px 20px; font-size: 13px; color: #059669; text-align: right;">-'
                . htmlspecialchars(CurrencyHelper::format($amount, $currencyCode, $currencyValue), ENT_QUOTES, 'UTF-8') . '</td>'
                . '</tr>';
        }

        return $rows === '' ? '' : '<table width="100%" cellpadding="0" cellspacing="0" border="0">' . $rows . '</table>';
    }

    /**
     * Download block for an order's digital files. Each link carries the order's own token so it
     * resolves for the recipient of this email, who is reading it in a browser that never went
     * through checkout and so holds none of the session the account pages rely on.
     */
    private function buildDownloadLinks(object $order, string $siteRoot, string $subpathURL, Language $language): string
    {
        $downloads = DownloadHelper::getOrderDownloads((string) ($order->order_id ?? ''));

        if ($downloads === []) {
            return '';
        }

        $orderToken = (string) ($order->token ?? '');
        $orderEmail = (string) ($order->user_email ?? '');
        $rows       = '';

        foreach ($downloads as $download) {
            if (empty($download->can_download)) {
                continue;
            }

            $url = $this->buildSiteUrl(
                'index.php?option=com_j2commerce&task=myprofile.download'
                    . '&order_id=' . urlencode((string) $download->order_id)
                    . '&fid=' . (int) $download->j2commerce_productfile_id
                    . '&order_token=' . urlencode($orderToken)
                    . '&order_email=' . urlencode($orderEmail),
                $siteRoot,
                $subpathURL
            );

            $name = (string) ($download->product_file_display_name ?? '');
            $name = $name === '' ? $language->_('COM_J2COMMERCE_DOWNLOAD') : $name;

            $rows .= '<tr>'
                . '<td style="padding: 6px 20px; font-size: 13px;">'
                . self::encodeTagDelimiters(htmlspecialchars($name, ENT_QUOTES, 'UTF-8'))
                . '</td>'
                . '<td style="padding: 6px 20px; font-size: 13px; text-align: right;">'
                . '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars($language->_('COM_J2COMMERCE_DOWNLOAD'), ENT_QUOTES, 'UTF-8')
                . '</a></td>'
                . '</tr>';
        }

        if ($rows === '') {
            return '';
        }

        return '<table width="100%" cellpadding="0" cellspacing="0" border="0">'
            . '<tr><td colspan="2" style="padding: 12px 20px 6px; font-size: 14px; font-weight: bold;">'
            . htmlspecialchars($language->_('COM_J2COMMERCE_MYPROFILE_DOWNLOADS'), ENT_QUOTES, 'UTF-8')
            . '</td></tr>'
            . $rows
            . '</table>';
    }

    /**
     * Fee/surcharge rows contributed by plugins via onJ2CommerceGetOrderSummaryExtraRows($order),
     * each returning ['label' => ..., 'value' => ...]. Feeds [ORDER_EXTRA_ROWS] and buildTotalsTable().
     *
     * @return list<array{label: string, value: string}>
     */
    private function getOrderSummaryExtraRows(object $order): array
    {
        $rows = [];
        foreach (J2CommerceHelper::plugin()->eventWithArray('GetOrderSummaryExtraRows', [$order]) as $extraRow) {
            if (\is_array($extraRow) && isset($extraRow['label'], $extraRow['value'])) {
                $rows[] = $extraRow;
            }
        }

        return $rows;
    }

    /**
     * Order's #__j2commerce_ordertaxes rows (same source checkout's tax rows use — includes
     * shipping tax and multi-rate/stacked tax lines, unlike the order_tax column). Empty
     * when the order predates itemized tax rows.
     *
     * @return list<object>
     */
    private function getOrderTaxRows(object $order): array
    {
        $orderId = $order->order_id ?? '';
        if ($orderId === '') {
            return [];
        }

        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->select([$db->quoteName('ordertax_title'), $db->quoteName('ordertax_percent'), $db->quoteName('ordertax_amount')])
            ->from($db->quoteName('#__j2commerce_ordertaxes'))
            ->where($db->quoteName('order_id') . ' = :order_id')
            ->bind(':order_id', $orderId);

        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    /**
     * Order's #__j2commerce_orderfees rows (amount, tax split apart — unlike the blended
     * order_surcharge/order_fees columns). Empty on a legacy order that predates fee rows,
     * which still carries its surcharge+tax blended in those columns.
     *
     * @return list<object>
     */
    private function getOrderFeeRows(object $order): array
    {
        $orderId = $order->order_id ?? '';
        if ($orderId === '') {
            return [];
        }

        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->select([$db->quoteName('name'), $db->quoteName('amount'), $db->quoteName('tax')])
            ->from($db->quoteName('#__j2commerce_orderfees'))
            ->where($db->quoteName('order_id') . ' = :order_id')
            ->bind(':order_id', $orderId);

        return $db->setQuery($query)->loadObjectList() ?: [];
    }

    /**
     * Build the full order totals block (subtotal, shipping, surcharge, fees, discount,
     * tax, plugin extra rows, grand total) as a single well-formed table, matching
     * checkout's labels and currency formatting; tax rows are always labelled as added on.
     * Zero/absent rows are suppressed the same way the scalar tags are.
     *
     * @param   list<array{label: string, value: string}>  $extraRows  From getOrderSummaryExtraRows().
     */
    private function buildTotalsTable(object $order, array $extraRows, Language $language): string
    {
        $currencyCode   = $order->currency_code ?? '';
        $currencyValue  = (float) ($order->currency_value ?? 1);
        $decimals       = CurrencyHelper::getDecimalPlace($currencyCode);
        $fmt            = static fn (float $amount): string => CurrencyHelper::format($amount, $currencyCode, $currencyValue);
        $isIncludingTax = (int) ($order->is_including_tax ?? 0) === 1;
        $lines          = [];
        $taxLines       = [];

        // The fee rows are the only place a taxable payment-method surcharge's tax is ever
        // recorded apart from the blended order_surcharge/order_fees columns — read here so the
        // fee can be printed bare (matching the Shipping row, and OrderHelper::
        // getFormattedOrderTotals()'s order-confirmation/order-view rows) with its tax folded
        // into the Tax row below instead of hidden inside the fee amount. Pre-fee-rows legacy
        // orders have no rows to read and keep the blended column, same as the fallback in
        // OrderHelper::getFormattedOrderTotals().
        $feeRows            = $this->getOrderFeeRows($order);
        $feeBareAmount      = array_sum(array_map(static fn (object $f): float => max(0.0, (float) $f->amount), $feeRows));
        $feeTaxAmount       = array_sum(array_map(static fn (object $f): float => (float) $f->tax, $feeRows));

        // order_tax / order_shipping_tax are what order_total was actually built from
        // (recalculateOrderTotals(): total = subtotal + itemTax(if exclusive) + shipping
        // + shippingTax + surcharge + fees - discount). #__j2commerce_ordertaxes is NOT a
        // reliable substitute — it doesn't always fold in shipping tax, depending on which
        // tax engine created the order — so it is used below for LABELS only.
        $itemTaxAmount     = (float) ($order->order_tax ?? 0);
        $shippingTaxAmount = (float) ($order->order_shipping_tax ?? 0);
        $taxTotal          = $itemTaxAmount + $shippingTaxAmount + $feeTaxAmount;

        // Tax-inclusive stores bake item tax into order_subtotal — print the ex-tax
        // column so this row plus the Tax row(s) below don't double-count it.
        $subtotal = $isIncludingTax
            ? (float) ($order->order_subtotal_ex_tax ?? ((float) ($order->order_subtotal ?? 0) - $itemTaxAmount))
            : (float) ($order->order_subtotal ?? 0);

        $shippingAmount = (float) ($order->order_shipping ?? 0);
        // Bare fee total where rows exist (its tax already folded into $taxTotal above);
        // otherwise the blended legacy column, which cannot be split after the fact.
        $surchargeAmount = empty($feeRows) ? (float) ($order->order_surcharge ?? 0) : 0.0;
        $feesAmount      = empty($feeRows) ? (float) ($order->order_fees ?? 0) : $feeBareAmount;
        $discountAmount  = (float) ($order->order_discount ?? 0);
        // recalculateOrderTotals() subtracts order_credit when it builds order_total, so this
        // has to as well or the reconciliation below fails on any credited order and throws
        // away the per-profile tax breakdown in favour of a derived Tax row that quietly
        // absorbs the credit.
        $creditAmount    = (float) ($order->order_credit ?? 0);
        $grandTotal      = (float) ($order->order_total ?? 0);
        $nonTaxTotal     = $subtotal + $shippingAmount + $surchargeAmount + $feesAmount - $discountAmount - $creditAmount;

        // Per-profile rows (title + percent) for labeling only — never trusted blind.
        $taxProfileRows = $this->getOrderTaxRows($order);
        $profileSum     = array_sum(array_map(static fn (object $t): float => (float) $t->ordertax_amount, $taxProfileRows));
        $remainder      = round($taxTotal - $profileSum, $decimals);

        if (!empty($taxProfileRows) && $remainder >= 0) {
            foreach ($taxProfileRows as $tax) {
                $amount = (float) $tax->ordertax_amount;
                if ($amount <= 0) {
                    continue;
                }

                $percent = (float) $tax->ordertax_percent;
                $title   = self::translateKey($tax->ordertax_title, $language);
                // The Subtotal row never includes the tax listed here (a tax-inclusive order has
                // it taken out), so this row is added on and must not read "included".
                $label = $percent > 0
                    ? \sprintf($language->_('COM_J2COMMERCE_CART_TAX_EXCLUDED_TITLE'), $title, $percent . '%')
                    : $title;
                $taxLines[] = [$label, $amount];
            }

            if ($remainder > 0) {
                // $taxTotal exceeds what #__j2commerce_ordertaxes accounts for — shipping tax
                // computed outside the itemized tax engine, a taxable surcharge whose tax
                // predates CartOrder::buildDisplayTaxRates() folding it into that table, or
                // both. Generic label rather than naming one specific source.
                $taxLines[] = [$language->_('COM_J2COMMERCE_CART_TAX'), $remainder];
            }
        } elseif ($taxTotal > 0) {
            $taxLines[] = [$language->_('COM_J2COMMERCE_CART_TAX'), $taxTotal];
        }

        // Self-check: the monetary rows above (excluding plugin-contributed extra rows,
        // which are informational — checkout renders them the same way, outside any
        // total-reconciliation contract) must foot to order_total at the currency's
        // display precision. If they don't, ship a single derived Tax row rather than a
        // silently wrong invoice — a block that always balances beats a per-profile
        // breakdown that sometimes doesn't.
        if (round($nonTaxTotal + $taxTotal, $decimals) !== round($grandTotal, $decimals)) {
            $derivedTax = round($grandTotal - $nonTaxTotal, $decimals);
            $taxLines   = $derivedTax > 0 ? [[$language->_('COM_J2COMMERCE_CART_TAX'), $derivedTax]] : [];
        }

        $lines[] = [$language->_('COM_J2COMMERCE_CART_SUBTOTAL'), $subtotal];

        // A zero-priced named method (pickup, free shipping) still gets a row — the customer
        // chose it, and checkout's confirmation view lists it the same way.
        $shippingName = trim((string) ($this->getOrderShipping($order)->ordershipping_name ?? ''));

        if ($shippingAmount > 0 || $shippingName !== '') {
            $shippingLabel = $shippingName === ''
                ? $language->_('COM_J2COMMERCE_CART_SHIPPING')
                : $language->_('COM_J2COMMERCE_CART_SHIPPING') . ' (' . self::translateKey($shippingName, $language) . ')';

            $lines[] = [$shippingLabel, $shippingAmount];
        }

        if ($surchargeAmount > 0) {
            $lines[] = [$language->_('COM_J2COMMERCE_CART_SURCHARGE'), $surchargeAmount];
        }

        if ($feesAmount > 0) {
            $lines[] = [$language->_('COM_J2COMMERCE_FEES'), $feesAmount];
        }

        if ($discountAmount > 0) {
            // Per-discount rows carry their own titles, but only when they foot to the column
            // order_total was built from — otherwise a single reconciled row beats an itemised
            // breakdown that leaves the block failing to sum.
            // Summed over the rows that will actually be printed — a row excluded from the
            // output but counted in the guard passes reconciliation and then prints a block
            // that no longer foots.
            $discountRows = array_values(array_filter(
                $this->getOrderDiscountRows($order),
                static fn (object $row): bool => (float) ($row->discount_amount ?? 0) > 0
            ));
            $discountSum  = array_sum(array_map(
                static fn (object $row): float => (float) $row->discount_amount,
                $discountRows
            ));

            if (!empty($discountRows) && round($discountSum, $decimals) === round($discountAmount, $decimals)) {
                foreach ($discountRows as $discount) {
                    $label   = (string) ($discount->discount_title ?: ($discount->discount_code ?? ''));
                    $lines[] = [
                        $label === '' ? $language->_('COM_J2COMMERCE_CART_DISCOUNT') : $language->_($label),
                        -(float) $discount->discount_amount,
                    ];
                }
            } else {
                $lines[] = [$language->_('COM_J2COMMERCE_CART_DISCOUNT'), -$discountAmount];
            }
        }

        // Printed as well as subtracted above: a credit that reduces the grand total without
        // appearing as a row leaves the visible rows failing to foot to it.
        if ($creditAmount > 0) {
            $lines[] = [$language->_('COM_J2COMMERCE_CART_CREDIT'), -$creditAmount];
        }

        // Rows are footed together so the converted figures add up to the converted Total.
        $footed = CurrencyHelper::footConverted(
            array_column([...$lines, ...$taxLines], 1),
            $grandTotal,
            CurrencyHelper::effectiveRate($currencyValue, $currencyCode),
            $decimals
        );
        $rows = '';

        foreach ([...$lines, ...$taxLines] as $index => [$label]) {
            $rows .= $this->totalsRow(
                $label,
                ($footed[$index] < 0 ? '-' : '') . CurrencyHelper::format(abs($footed[$index]), $currencyCode, 1.0)
            );
        }

        foreach ($extraRows as $extraRow) {
            $rows .= $this->totalsRow((string) $extraRow['label'], (string) $extraRow['value']);
        }

        // Emphasis is expressed relatively — bold, a rule, and an em-relative size — so it reads
        // the same at any base size. Font family, absolute size and colour are left to cascade from
        // the cell the tag sits in, letting the block adopt each template's own typography rather
        // than stamping one fixed look over every design.
        $rows .= '<tr>'
            . '<td style="padding:12px 0 4px 0; font-size:1.15em; font-weight:bold; border-top:1px solid #e5e7eb;">' . htmlspecialchars($language->_('COM_J2COMMERCE_CART_GRANDTOTAL'), ENT_QUOTES, 'UTF-8') . '</td>'
            . '<td style="padding:12px 0 4px 0; font-size:1.15em; text-align:right; font-weight:bold; border-top:1px solid #e5e7eb;">' . htmlspecialchars($fmt($grandTotal), ENT_QUOTES, 'UTF-8') . '</td>'
            . '</tr>';

        return '<table width="100%" cellpadding="0" cellspacing="0" border="0" style="width:100%; border-collapse:collapse;"><tbody>' . $rows . '</tbody></table>';
    }

    private function totalsRow(string $label, string $value): string
    {
        return '<tr>'
            . '<td style="padding:4px 0;">' . self::encodeTagDelimiters(htmlspecialchars($label, ENT_QUOTES, 'UTF-8')) . '</td>'
            . '<td style="padding:4px 0; text-align:right;">' . self::encodeTagDelimiters(htmlspecialchars($value, ENT_QUOTES, 'UTF-8')) . '</td>'
            . '</tr>';
    }

    /**
     * Percent-encode the path segments of a URL built from a raw filesystem path.
     *
     * ImageHelper::getImageUrl() and HTMLHelper::cleanImageURL() never encode the filename they
     * append -- a storefront page renders fine regardless, because a browser silently encodes an
     * unescaped space itself when it fetches the src. A mail client's HTML sanitiser or image
     * proxy is frequently stricter: a raw space is not a legal URI character, and the fetch is
     * dropped rather than corrected, which is why an item photo named with a space never arrives.
     * A '%' already present means some segment is pre-encoded (a CDN URL passed through as-is);
     * encoding again would corrupt it, so the whole URL is left alone rather than guessed at.
     *
     * @since 6.6.5
     */
    private static function encodeUrlPath(string $url): string
    {
        if ($url === '' || str_contains($url, '%')) {
            return $url;
        }

        $prefix = '';
        $rest   = $url;

        if (preg_match('#^(https?://[^/]+)(/.*)?$#i', $url, $m)) {
            $prefix = $m[1];
            $rest   = $m[2] ?? '';
        }

        if ($rest === '') {
            return $url;
        }

        // A stored local path never carries one, but strip a query/fragment before encoding
        // rather than assume -- rawurlencode()'ing a bare '?' or '#' would corrupt either.
        $path = $rest;
        $tail = '';

        if (preg_match('~^([^?#]*)([?#].*)?$~', $rest, $pm)) {
            $path = $pm[1];
            $tail = $pm[2] ?? '';
        }

        return $prefix . implode('/', array_map('rawurlencode', explode('/', $path))) . $tail;
    }

    /** Get product thumbnail image URL for email, using ImageHelper for optimal sizing. */
    private function getProductImageForEmail(int $productId, string $baseURL): string
    {
        if ($productId <= 0) {
            return '';
        }

        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->select([$db->quoteName('thumb_image'), $db->quoteName('main_image')])
            ->from($db->quoteName('#__j2commerce_productimages'))
            ->where($db->quoteName('product_id') . ' = :product_id')
            ->bind(':product_id', $productId, ParameterType::INTEGER);
        $db->setQuery($query, 0, 1);
        $row = $db->loadObject();

        if (!$row) {
            return '';
        }

        // Prefer thumb_image, fall back to main_image
        $imagePath = !empty($row->thumb_image) ? $row->thumb_image : ($row->main_image ?? '');
        if (empty($imagePath)) {
            return '';
        }

        // Use ImageHelper to resolve optimal size and strip #joomlaImage metadata
        $url = ImageHelper::getProductImage($imagePath, 80, 'raw');
        if (empty($url)) {
            return '';
        }

        // ImageHelper roots the URL on the current request; an email takes its root from $baseURL,
        // which is the configured site URL whenever one is set.
        $requestRoot = rtrim(Uri::root(), '/') . '/';

        if (str_starts_with($url, $requestRoot)) {
            $url = substr($url, \strlen($requestRoot));
        }

        // Make absolute URL for email
        if (!str_starts_with($url, 'http')) {
            $url = rtrim($baseURL, '/') . '/' . ltrim($url, '/');
        }

        return self::encodeUrlPath($url);
    }

    /** Process [HOOK:POSITION] shortcodes by dispatching positional plugin events. */
    private function processPositionalHooks(string $text, object $order, string $receiverType): string
    {
        $hookMap = [
            'AFTER_HEADER'    => 'onJ2CommerceEmailAfterHeader',
            'BEFORE_ITEMS'    => 'onJ2CommerceEmailBeforeItems',
            'AFTER_ITEMS'     => 'onJ2CommerceEmailAfterItems',
            'BEFORE_SHIPPING' => 'onJ2CommerceEmailBeforeShipping',
            'AFTER_PAYMENT'   => 'onJ2CommerceEmailAfterPayment',
            'BEFORE_FOOTER'   => 'onJ2CommerceEmailBeforeFooter',
        ];

        $dispatcher = Factory::getApplication()->getDispatcher();

        foreach ($hookMap as $position => $eventName) {
            $shortcode = '[HOOK:' . $position . ']';
            if (str_contains($text, $shortcode)) {
                $event = new \Joomla\CMS\Event\GenericEvent($eventName, [
                    'order'        => $order,
                    'receiverType' => $receiverType,
                    'result'       => '',
                ]);
                $dispatcher->dispatch($eventName, $event);
                $hookHtml = $event->getArgument('result') ?: '';
                $text     = str_replace($shortcode, $hookHtml, $text);
            }
        }

        return $text;
    }

    /**
     * Get email templates matching order criteria
     *
     * @param   object  $order         The order object
     * @param   string  $receiverType  The receiver type
     *
     * @return  array<int, object>  Array of email templates
     *
     * @since   6.0.0
     */
    public function getEmailTemplates(object $order, string $receiverType = '*'): array
    {
        $db    = self::getDatabase();
        $query = $db->getQuery(true);

        $orderStateId  = (int) ($order->order_state_id ?? 0);
        $paymentType   = $order->orderpayment_type ?? '';
        $customerGroup = $order->customer_group ?? '';

        $query->select('*')
            ->from($db->quoteName('#__j2commerce_emailtemplates'))
            ->where($db->quoteName('enabled') . ' = 1')
            ->where($db->quoteName('email_type') . ' = ' . $db->quote('transactional'));

        // Order status filter with CASE statement
        $this->whereExactOrWildcard(
            $query,
            'orderstatus_id',
            ['orderstatus_id' => $orderStateId],
            ParameterType::INTEGER
        );

        // Customer group filter — parse to integers to prevent SQL injection
        if (!empty($customerGroup)) {
            $groupIds = array_values(array_filter(
                array_map('intval', explode(',', $customerGroup)),
                fn ($id) => $id > 0
            ));

            if (!empty($groupIds)) {
                $inList = implode(',', $groupIds);
                $query->where(
                    'CASE WHEN ' . $db->quoteName('group_id') . ' IN (' . $inList . ')'
                    . ' THEN ' . $db->quoteName('group_id') . ' IN (' . $inList . ')'
                    . ' ELSE ' . $db->quoteName('group_id') . ' = ' . $db->quote('*')
                    . ' OR ' . $db->quoteName('group_id') . ' = ' . $db->quote('1')
                    . ' OR ' . $db->quoteName('group_id') . ' = ' . $db->quote('')
                    . ' OR ' . $db->quoteName('group_id') . ' = ' . $db->quote('0')
                    . ' END'
                );
            }
        }

        // Payment method filter
        $this->whereExactOrWildcard($query, 'paymentmethod', ['paymentmethod' => $paymentType]);

        // Shipping method filter. ShippingmethodsField emits a mixed option list -- a sub-method
        // name for the plugins backed by #__j2commerce_shippingmethods, a plugin element for the
        // rest -- so the stored value is matched against both columns of the order's shipping row.
        $shipping     = $this->getOrderShipping($order);
        $shippingType = $shipping->ordershipping_type ?? '';
        $shippingName = $shipping->ordershipping_name ?? '';

        $this->whereExactOrWildcard(
            $query,
            'shippingmethod',
            ['shippingtype' => $shippingType, 'shippingname' => $shippingName]
        );

        // Receiver type filter
        $this->whereExactOrWildcard($query, 'receiver_type', ['receiver_type' => $receiverType]);

        $db->setQuery($query);

        try {
            $allTemplates = $db->loadObjectList() ?: [];
        } catch (\Exception $e) {
            $allTemplates = [];
        }

        // Issue #893: when no template matches the order's status / receiver / payment / group,
        // fall back to the store-owner-pinned default template so order-status notifications
        // are not silently dropped. Issue #2523: that substitution is what the Email Template
        // Mode option chooses between, so it only applies in "Use Default Template" mode. In
        // "Only When Configured" the empty list stands, and a status with no template of its
        // own sends nothing.
        if (empty($allTemplates) && ConfigHelper::getEmailTemplateMode() === 1) {
            $fallback = $db->getQuery(true)
                ->select('*')
                ->from($db->quoteName('#__j2commerce_emailtemplates'))
                ->where($db->quoteName('is_default') . ' = 1')
                ->where($db->quoteName('enabled') . ' = 1')
                ->where($db->quoteName('email_type') . ' = ' . $db->quote('transactional'));

            // The pinned row still has to be addressed to this pass's audience; without it a
            // row typed for one receiver is handed to the other.
            $this->whereExactOrWildcard(
                $fallback,
                'receiver_type',
                ['fallback_receiver_type' => $receiverType]
            );

            $db->setQuery($fallback);

            try {
                $allTemplates = $db->loadObjectList() ?: [];
            } catch (\Exception $e) {
                $allTemplates = [];
            }
        }

        return $allTemplates;
    }

    /** THEN restates the WHEN comparison under a second placeholder set — bind() cannot reuse one. */
    private function whereExactOrWildcard(
        QueryInterface $query,
        string $column,
        array $params,
        string $type = ParameterType::STRING
    ): void {
        $db   = self::getDatabase();
        $col  = $db->quoteName($column);
        $keys = array_keys($params);

        $compare = static fn (string $suffix): string => \count($keys) === 1
            ? $col . ' = :' . $keys[0] . $suffix
            : $col . ' IN (:' . implode($suffix . ', :', $keys) . $suffix . ')';

        $query->where(
            'CASE WHEN ' . $compare('')
            . ' THEN ' . $compare('2')
            . ' ELSE ' . $col . ' = ' . $db->quote('*')
            . ' OR ' . $col . ' = ' . $db->quote('')
            . ' END'
        );

        foreach ($keys as $name) {
            // bind() takes its value by reference, so it must reach a variable that outlives
            // this loop — the array element, never the foreach value.
            $query->bind(':' . $name, $params[$name], $type)
                ->bind(':' . $name . '2', $params[$name], $type);
        }
    }

    /**
     * Get configured mailer instance
     *
     * @param   bool  $isHTML  Whether to send HTML email
     *
     * @return  Mail  The mailer instance
     *
     * @since   6.0.0
     */
    private function getMailer(bool $isHTML = true): Mail
    {
        $mailer = Factory::getContainer()->get(MailerFactoryInterface::class)->createMailer();
        $mailer->IsHTML($isHTML);
        $mailer->CharSet = 'UTF-8';

        return $mailer;
    }

    /**
     * Initialize mailer with default settings
     *
     * @return  Mail  The configured mailer
     *
     * @since   6.0.0
     */
    private function initMailer(): Mail
    {
        $config   = Factory::getApplication()->getConfig();
        $mailer   = $this->getMailer();
        $mailfrom = $config->get('mailfrom');
        $fromname = $config->get('fromname');
        $mailer->setSender([$mailfrom, $fromname, false]);

        return $mailer;
    }

    /**
     * Get pre-loaded email for an order
     *
     * @param   object  $order  The order object
     *
     * @return  Mail|false  The configured mailer or false on failure
     *
     * @since   6.0.0
     */
    public function getEmail(object $order): Mail|false
    {
        if (!isset($order->order_id) || empty($order->order_id)) {
            return false;
        }

        $this->getOrderEmails($order);

        [$isHTML, $subject, $templateText, $loadLanguage] = $this->loadEmailTemplate($order);

        // Nothing to send: no template matched the order and no substitution applied. Reached
        // both when the list is empty outside "Use Default Template" mode and when the matched
        // rows all carry a language outside the preference list. The Mail|false contract says
        // false here -- without this the caller receives a mailer with a blank subject and body.
        if ($subject === '' && $templateText === '') {
            return false;
        }

        // Load language overrides
        $this->loadLanguageOverrides($order);

        $extras       = [];
        $templateText = $this->processTags($templateText, $order, $extras, '*', true, null, true);
        $subject      = $this->processTags($subject, $order, $extras, '*', false);

        $baseURL = self::emailSiteRoots()[0] . '/';

        // Get the mailer
        $mailer = $this->getMailer($isHTML);
        $mailer->setSubject($subject);

        // Process inline images
        $templateText = $this->processInlineImagesInternal($templateText, $mailer, $baseURL);

        $htmlExtra = '';
        $lang      = Factory::getLanguage();

        if ($lang->isRTL()) {
            $htmlExtra = ' dir="rtl"';
        }

        $body = '<html' . $htmlExtra . '><head>'
            . '<meta http-equiv="Content-Type" content="text/html; charset=' . $mailer->CharSet . '">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '</head><body>' . $templateText . '</body></html>';

        $mailer->setBody($body);
        $mailer->AltBody = $this->textVersion($body);

        return $mailer;
    }

    /**
     * Load email template for an order
     *
     * @param   object  $order  The order object
     *
     * @return  array{0: bool, 1: string, 2: string, 3: string|null}  [isHTML, subject, templateText, loadLanguage]
     *
     * @since   6.0.0
     */
    protected function loadEmailTemplate(object $order): array
    {
        $templateText = '';
        $subject      = '';
        $loadLanguage = null;
        $isHTML       = false;

        // Look for desired languages
        $jLang     = Factory::getLanguage();
        $userLang  = $order->customer_language ?? '';
        $languages = [
            $userLang,
            $jLang->getTag(),
            $jLang->getDefault(),
            'en-GB',
            '*',
        ];

        $allTemplates = $this->getEmailTemplates($order);

        if (\count($allTemplates)) {
            $preferredScore = 0;

            foreach ($allTemplates as $template) {
                $myLang = $template->language ?? '*';

                $langPos = array_search($myLang, $languages, true);

                if ($langPos === false) {
                    continue;
                }

                $langScore = (5 - $langPos);
                $score     = $langScore;

                if ($score > $preferredScore) {
                    $loadLanguage = $myLang;
                    $subject      = $template->subject ?? '';

                    if (isset($template->body_source) && $template->body_source === 'file') {
                        $templateText         = $this->getTemplateFromFile($template, $order);
                        $this->isTemplateFile = true;
                    } else {
                        $templateText = $template->body ?? '';
                    }

                    $preferredScore = $score;
                    $isHTML         = true;
                }
            }
        } elseif (ConfigHelper::getEmailTemplateMode() === 1) {
            // The third of the three places that substitute a template for an empty list, and
            // the last still doing it unconditionally (issues #2523, #2530). In "Only When
            // Configured" the empty list stands here too, so this method returns empty content.
            $isHTML       = true;
            $templateText = Text::_('COM_J2COMMERCE_ORDER_EMAIL_TEMPLATE_STANDARD_BODY');
            $subject      = Text::_('COM_J2COMMERCE_ORDER_EMAIL_TEMPLATE_STANDARD_SUBJECT');
        }

        return [$isHTML, $subject, $templateText, $loadLanguage];
    }

    /**
     * Get template content from file
     *
     * @param   object  $template  The template object
     * @param   object  $order     The order object
     *
     * @return  string  The template content
     *
     * @since   6.0.0
     */
    public function getTemplateFromFile(object $template, object $order, ?string $tag = null): string
    {
        if (!isset($template->body_source) || $template->body_source !== 'file') {
            return $template->body ?? '';
        }

        if (empty($template->body_source_file)) {
            return $template->body ?? '';
        }

        $fileName = $template->body_source_file;

        // Plugin-prefixed path: "plg:<group>.<name>:<relative/path.html>"
        // Resolves to: JPATH_PLUGINS/<group>/<name>/tmpl/email/<relative/path.html>
        if (str_starts_with($fileName, 'plg:')) {
            $rest                  = substr($fileName, 4);
            [$pluginRef, $relPath] = array_pad(explode(':', $rest, 2), 2, '');
            [$group, $name]        = array_pad(explode('.', $pluginRef, 2), 2, '');

            if (!preg_match('/^[A-Za-z0-9_-]+$/', $group) || !preg_match('/^[A-Za-z0-9_-]+$/', $name) || $relPath === '') {
                return $template->body ?? '';
            }

            $root    = JPATH_PLUGINS . '/' . $group . '/' . $name . '/tmpl/email';
            $relFile = $relPath;
        } else {
            // Standard path: resolves under component layouts/templates/email/
            $root    = JPATH_ADMINISTRATOR . '/components/com_j2commerce/layouts/templates/email';
            $relFile = $fileName;
        }

        // A preset may ship a per-locale sibling (`modern.de-DE.html`); the unsuffixed file is
        // the fallback, so a preset that was never localised keeps resolving exactly as before.
        foreach ($this->localisedFileCandidates($relFile, $tag ?? $this->orderLanguageTag($order)) as $candidate) {
            $filePath = TemplatePathHelper::confine($root, $candidate);

            if ($filePath !== null && is_readable($filePath)) {
                return $this->getLayout($filePath, $order);
            }
        }

        return $template->body ?? '';
    }

    /**
     * `dir/modern.html` + `de-DE` => `dir/modern.de-DE.html`, `dir/modern.<site default>.html`,
     * `dir/modern.html`.
     *
     * @return  list<string>
     *
     * @since   6.4.0
     */
    private function localisedFileCandidates(string $relFile, string $tag): array
    {
        $dot = strrpos($relFile, '.');

        if ($dot === false) {
            return [$relFile];
        }

        $stem       = substr($relFile, 0, $dot);
        $extension  = substr($relFile, $dot);
        $candidates = [];

        foreach (array_unique([$tag, self::siteDefaultLanguage()]) as $langTag) {
            $candidates[] = $stem . '.' . $langTag . $extension;
        }

        $candidates[] = $relFile;

        return $candidates;
    }

    /**
     * Get parsed layout file content
     *
     * @param   string  $layout  The layout file path
     * @param   object  $order   The order object
     *
     * @return  string  The parsed layout content
     *
     * @since   6.0.0
     */
    protected function getLayout(string $layout, object $order): string
    {
        ob_start();
        $this->loadLanguageOverrides($order);
        include $layout;
        $html = ob_get_contents();
        ob_end_clean();

        return $html ?: '';
    }

    /**
     * Load language overrides for order language
     *
     * @param   object  $order  The order object
     *
     * @return  void
     *
     * @since   6.0.0
     */
    public function loadLanguageOverrides(object $order, ?string $tag = null): void
    {
        $extension = 'com_j2commerce';
        $jlang     = Factory::getLanguage();

        // Least specific first — each load merges over the previous, so the render locale wins.
        // The current request's own locale is deliberately absent: merging it is what let an
        // admin's language decide the wording of a customer's copy.
        $tags = array_unique(['en-GB', self::siteDefaultLanguage(), $tag ?? $this->orderLanguageTag($order)]);

        foreach ($tags as $langTag) {
            foreach ([JPATH_ADMINISTRATOR, JPATH_SITE] as $basePath) {
                $jlang->load($extension, $basePath, $langTag, true)
                    || $jlang->load($extension, $basePath . '/components/' . $extension, $langTag, true);
                $jlang->load($extension . '.override', $basePath, $langTag, true);
            }
        }
    }

    /**
     * Send error notification emails
     *
     * @param   string       $receiver  The recipient email address
     * @param   string       $subject   The email subject
     * @param   string       $body      The email body
     * @param   string|null  $cc        CC recipient(s)
     * @param   string|null  $bcc       BCC recipient(s)
     *
     * @return  bool  True on success, false on failure
     *
     * @since   6.0.0
     */
    public function sendErrorEmails(
        string $receiver,
        string $subject,
        string $body,
        ?string $cc = null,
        ?string $bcc = null
    ): bool {
        if (empty($receiver)) {
            return false;
        }

        $mailer = $this->initMailer();
        $mailer->addRecipient($receiver);
        $mailer->setSubject($subject);
        $mailer->setBody($body);

        if (!empty($cc)) {
            $mailer->addCC($cc);
        }

        if (!empty($bcc)) {
            $mailer->addBCC($bcc);
        }

        return $mailer->Send();
    }

    /** Log an email send attempt to the j2commerce_email_log table. */
    public function logEmailSend(
        int|string $orderId,
        string $receiverType,
        string $subject,
        array $recipients,
        bool $success,
        string $errorMessage = ''
    ): void {
        try {
            $db                 = Factory::getContainer()->get(DatabaseInterface::class);
            $log                = new \stdClass();
            $log->order_id      = $orderId;
            $log->receiver_type = $receiverType;
            $log->subject       = mb_substr($subject, 0, 255);
            $log->recipients    = implode(', ', $recipients);
            $log->success       = $success ? 1 : 0;
            $log->error_message = $errorMessage;
            $log->sent_on       = Factory::getDate()->toSql();
            $log->sent_by       = Factory::getApplication()->getIdentity()?->id ?? 0;

            $db->insertObject('#__j2commerce_email_log', $log);
        } catch (\Throwable $e) {
            // Logging failure should never break the email flow
        }
    }

    /**
     * Process inline images in template text
     *
     * @param   string  $templateText  The template text
     * @param   Mail    $mailer        The mailer instance
     *
     * @return  string  The template text with local image sources rewritten to cid: references
     *
     * @since   6.0.0
     */
    public function processInlineImages(string $templateText, Mail &$mailer): string
    {
        $baseURL = self::emailSiteRoots()[0] . '/';

        return $this->processInlineImagesInternal($templateText, $mailer, $baseURL);
    }

    /**
     * Internal method to process inline images
     *
     * @param   string  $templateText  The template text
     * @param   Mail    $mailer        The mailer instance
     * @param   string  $baseURL       The base URL for images
     *
     * @return  string  The processed template text
     *
     * @since   6.0.0
     */
    protected function processInlineImagesInternal(string $templateText, Mail &$mailer, string $baseURL): string
    {
        $pattern         = '/(src)=\"([^"]*)\"/i';
        $numberOfMatches = preg_match_all($pattern, $templateText, $matches, PREG_OFFSET_CAPTURE);

        if ($numberOfMatches > 0) {
            $substitutions = $matches[2];
            $lastPosition  = 0;
            $temp          = '';
            $imgIdx        = 0;
            $imageSubs     = [];

            foreach ($substitutions as &$entry) {
                // Copy unchanged part
                if ($entry[1] > 0) {
                    $temp .= substr($templateText, $lastPosition, $entry[1] - $lastPosition);
                }

                $url = $entry[0];

                if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
                    // External link, skip
                    $temp .= $url;
                } else {
                    $imagePath = $this->resolveInlineImage($url);

                    if ($imagePath === null) {
                        // Nothing to embed — carry the reference as an absolute URL
                        $temp .= $baseURL . ltrim($url, '/');
                    } else {
                        if (!\array_key_exists($imagePath, $imageSubs)) {
                            $imgIdx++;
                            $mailer->AddEmbeddedImage($imagePath, 'img' . $imgIdx, basename($imagePath));
                            $imageSubs[$imagePath] = $imgIdx;
                        }

                        $temp .= 'cid:img' . $imageSubs[$imagePath];
                    }
                }

                $lastPosition = $entry[1] + \strlen($entry[0]);
            }

            // Copy remaining part
            if ($lastPosition < \strlen($templateText)) {
                $temp .= substr($templateText, $lastPosition);
            }

            $templateText = $temp;
        }

        return $templateText;
    }

    /**
     * Resolve an inline image reference to a path under a directory the site owns.
     *
     * @param   string  $reference  The stored `src` value, relative to the site root
     *
     * @return  string|null  The resolved absolute path, or null when the reference is not an
     *                       embeddable image beneath the site image roots
     *
     * @since   6.0.0
     */
    private function resolveInlineImage(string $reference): ?string
    {
        $imagePath = TemplatePathHelper::confine(JPATH_ROOT, $reference, TemplatePathHelper::IMAGE_EXTENSIONS);

        if ($imagePath === null) {
            return null;
        }

        foreach (self::INLINE_IMAGE_ROOTS as $dir) {
            $root = realpath(JPATH_ROOT . '/' . $dir);

            if ($root !== false && str_starts_with($imagePath, $root . \DIRECTORY_SEPARATOR)) {
                return $imagePath;
            }
        }

        return null;
    }

    /**
     * Convert HTML to plain text version
     *
     * @param   string  $html  The HTML content
     *
     * @return  string  The plain text version
     *
     * @since   6.0.0
     */
    public function textVersion(string $html): string
    {
        $html = preg_replace('# +#', ' ', $html);
        $html = str_replace(["\n", "\r", "\t"], '', $html);

        $removeScript           = "#< *script(?:(?!< */ *script *>).)*< */ *script *>#isU";
        $removeStyle            = "#< *style(?:(?!< */ *style *>).)*< */ *style *>#isU";
        $removeStrikeTags       = '#< *strike(?:(?!< */ *strike *>).)*< */ *strike *>#iU';
        $replaceByTwoReturnChar = '#< *(h1|h2)[^>]*>#Ui';
        $replaceByStars         = '#< *li[^>]*>#Ui';
        $replaceByReturnChar1   = '#< */ *(li|td|tr|div|p)[^>]*> *< *(li|td|tr|div|p)[^>]*>#Ui';
        $replaceByReturnChar    = '#< */? *(br|p|h1|h2|h3|li|ul|h4|h5|h6|tr|td|div)[^>]*>#Ui';
        $replaceLinks           = '/< *a[^>]*href *= *"([^"]*)"[^>]*>(.*)< *\/ *a *>/Uis';

        $text = preg_replace(
            [
                $removeScript,
                $removeStyle,
                $removeStrikeTags,
                $replaceByTwoReturnChar,
                $replaceByStars,
                $replaceByReturnChar1,
                $replaceByReturnChar,
                $replaceLinks,
            ],
            ['', '', '', "\n\n", "\n* ", "\n", "\n", '${2} ( ${1} )'],
            $html
        );

        // Decode entities first so entity-encoded markup becomes real tags that
        // strip_tags() can remove (same ordering fix as the JSON-LD schema output).
        $text = @html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        $text = trim(str_replace([" ", "\xC2\xA0"], ' ', strip_tags($text)));
        $text = preg_replace('# +#', ' ', $text);
        $text = preg_replace('#\n *\n\s+#', "\n\n", $text);

        return $text;
    }

    /**
     * Process custom fields in template text
     *
     * @param   object    $row       The order info object
     * @param   string    $type      The field type ('billing', 'shipping', 'payment')
     * @param   string    $text      The template text
     * @param   Language  $language  The language instance
     *
     * @return  string  The processed text
     *
     * @since   6.0.0
     */
    protected function processCustomFields(object $row, string $type, string $text, Language $language): string
    {
        $field = match ($type) {
            'billing'  => 'all_billing',
            'shipping' => 'all_shipping',
            'payment'  => 'all_payment',
            default    => ''
        };

        if (empty($field)) {
            return $text;
        }

        $fields = [];

        if (!empty($row->$field) && \strlen($row->$field) > 0) {
            $customFields = $this->getDecodedFields($row->$field);

            if (!empty($customFields)) {
                $definitions = $this->getCustomFieldDefinitions($type);

                foreach ($customFields as $namekey => $fieldData) {
                    if (
                        !property_exists($row, $type . '_' . $namekey)
                        && !property_exists($row, 'user_' . $namekey)
                        && !\in_array($namekey, ['country_id', 'zone_id', 'option', 'task', 'view'])
                    ) {
                        if (!\is_array($fieldData)) {
                            $fieldData = $this->describeCustomField((string) $namekey, $fieldData, $definitions);
                        }

                        if (\is_array($fieldData['value'] ?? null)) {
                            $fieldData['value'] = implode(',', $fieldData['value']);
                        }

                        $fields[$namekey] = $fieldData;
                    }
                }
            }
        }

        // Dispatch plugin event
        Factory::getApplication()->getDispatcher()->dispatch(
            'onJ2CommerceBeforeReplaceCustomFields',
            new \Joomla\CMS\Event\GenericEvent('onJ2CommerceBeforeReplaceCustomFields', [
                'fields' => &$fields,
                'text'   => &$text,
                'type'   => $type,
            ])
        );

        if (!empty($fields)) {
            foreach ($fields as $namekey => $fieldData) {
                $string = '';
                $value  = $fieldData['value'] ?? '';

                if (\is_array($value)) {
                    foreach ($value as $val) {
                        $string .= '-' . $this->renderCustomFieldValue($language, $val) . '\n';
                    }
                } elseif (\is_object($value)) {
                    $objArray = (array) $value;
                    $string .= '\n';

                    foreach ($objArray as $val) {
                        $string .= '- ' . $this->renderCustomFieldValue($language, $val) . '\n';
                    }
                } elseif (\is_string($value) && $this->isJson(stripcslashes($value))) {
                    $jsonValues = json_decode(stripcslashes($value));

                    if (\is_array($jsonValues)) {
                        foreach ($jsonValues as $val) {
                            $string .= '-' . $this->renderCustomFieldValue($language, $val) . '\n';
                        }
                    } else {
                        $string .= $this->renderCustomFieldValue($language, $value);
                    }
                } else {
                    $string = $this->renderCustomFieldValue($language, $value);
                }

                // Handle zone/country type fields
                if (isset($fieldData['zone_type']) && !empty($value)) {
                    if ($fieldData['zone_type'] === 'zone') {
                        $string = $this->renderCustomFieldValue($language, $this->getZoneName((int) $value));
                    } elseif ($fieldData['zone_type'] === 'country') {
                        $string = $this->renderCustomFieldValue($language, $this->getCountryName((int) $value));
                    }
                }

                $formattedValue = $this->renderCustomFieldValue($language, $fieldData['label'] ?? '')
                    . ' : ' . $string;
                $tagValue       = '[CUSTOM_' . strtoupper($type) . '_FIELD:' . strtoupper((string) $namekey) . ']';
                $text           = str_replace($tagValue, $formattedValue, $text);
            }
        }

        return $text;
    }

    /**
     * Encodes the tag delimiters in an already-escaped value. htmlspecialchars() leaves [ ] { }
     * alone, and every pass that runs after a value is in $text reads them - processTags()
     * normalises {TAG} into [TAG] before the substitution passes - so a value carrying either
     * family would be taken for template syntax. Encoded, it still displays as typed.
     */
    public static function encodeTagDelimiters(string $value): string
    {
        return str_replace(['[', ']', '{', '}'], ['&#91;', '&#93;', '&#123;', '&#125;'], $value);
    }

    /**
     * Translates one stored value and encodes it as it is emitted. The JSON branch
     * of the render loop runs stripcslashes(), which undoes an encode applied
     * before it, so emission is the only point where the encode holds. It does not
     * take the caller's escapeHtml flag: callers that render an HTML body without
     * passing one would otherwise receive these values unencoded.
     */
    private function renderCustomFieldValue(Language $language, mixed $value): string
    {
        if (!\is_scalar($value) && $value !== null) {
            return '';
        }

        // Same delimiter encode the tag map applies, for the same reason: this renderer emits
        // into $text after the tag loop but before the hook pass and the unmatched-tag sweep.
        return self::encodeTagDelimiters(
            nl2br(htmlspecialchars($language->_((string) $value), ENT_QUOTES, 'UTF-8'))
        );
    }

    /** Keyed by field_namekey so a stored value can be paired with its label. */
    private function getCustomFieldDefinitions(string $area): array
    {
        $definitions = [];

        // Labels for values already on the order, so a field whose type plugin is off still prints.
        foreach (CustomFieldHelper::getFieldsByArea($area, 'address', true) as $definition) {
            $definitions[$definition->field_namekey] = $definition;
        }

        return $definitions;
    }

    /**
     * all_billing/all_shipping/all_payment hold a flat namekey => value map, while
     * the tag renderer and the onJ2CommerceBeforeReplaceCustomFields event both
     * expect a value/label pair.
     */
    private function describeCustomField(string $namekey, mixed $value, array $definitions): array
    {
        $definition = $definitions[$namekey] ?? null;
        $entry      = [
            'value' => $value,
            'label' => $definition->field_name ?? $namekey,
        ];

        if (($definition->field_type ?? '') === 'zone') {
            $options = json_decode((string) ($definition->field_options ?? ''), true);

            if (\is_array($options) && !empty($options['zone_type'])) {
                $entry['zone_type'] = $options['zone_type'];
            }
        }

        return $entry;
    }

    /**
     * Decode JSON fields to array
     *
     * @param   string  $json  The JSON string
     *
     * @return  array<string, mixed>  The decoded array
     *
     * @since   6.0.0
     */
    protected function getDecodedFields(string $json): array
    {
        if (empty($json)) {
            return [];
        }

        $registry = new Registry($json);

        return $registry->toArray();
    }

    /**
     * Check if string is valid JSON
     *
     * @param   string  $string  The string to check
     *
     * @return  bool  True if valid JSON
     *
     * @since   6.0.0
     */
    protected function isJson(string $string): bool
    {
        json_decode($string);

        return json_last_error() === JSON_ERROR_NONE;
    }

    /**
     * Get order information record
     *
     * @param   object  $order  The order object
     *
     * @return  object  The order info object
     *
     * @since   6.0.0
     */
    protected function getOrderInfo(object $order): object
    {
        $db    = self::getDatabase();
        $query = $db->getQuery(true);

        $orderId = $order->order_id ?? '';

        $query->select('*')
            ->from($db->quoteName('#__j2commerce_orderinfos'))
            ->where($db->quoteName('order_id') . ' = :order_id')
            ->bind(':order_id', $orderId);

        $db->setQuery($query);

        return $db->loadObject() ?: new \stdClass();
    }

    /**
     * Get order shipping record
     *
     * @param   object  $order  The order object
     *
     * @return  object  The order shipping object
     *
     * @since   6.0.0
     */
    protected function getOrderShipping(object $order): object
    {
        $orderId = $order->order_id ?? '';

        if (isset($this->shippingCache[$orderId])) {
            return $this->shippingCache[$orderId];
        }

        $db    = self::getDatabase();
        $query = $db->getQuery(true);

        $query->select('*')
            ->from($db->quoteName('#__j2commerce_ordershippings'))
            ->where($db->quoteName('order_id') . ' = :order_id')
            ->bind(':order_id', $orderId);

        $db->setQuery($query);

        return $this->shippingCache[$orderId] = $db->loadObject() ?: new \stdClass();
    }

    /**
     * Get order coupons/discounts
     *
     * @param   object  $order  The order object
     *
     * @return  array<int, object>  Array of discount records
     *
     * @since   6.0.0
     */
    protected function getOrderCoupons(object $order): array
    {
        return array_values(array_filter(
            $this->getOrderDiscountRows($order),
            static fn (object $row): bool => ($row->discount_type ?? '') === 'coupon'
        ));
    }

    /**
     * Every discount on the order, whatever applied it — coupon, voucher, cart discount,
     * bulk discount, a plugin's own. Each row carries the title the other order surfaces label
     * their discount rows with.
     *
     * @return list<object>
     */
    protected function getOrderDiscountRows(object $order): array
    {
        $orderId = $order->order_id ?? '';

        if ($orderId === '') {
            return [];
        }

        if (isset($this->discountCache[$orderId])) {
            return $this->discountCache[$orderId];
        }

        $db    = self::getDatabase();
        $query = $db->getQuery(true)
            ->select('*')
            ->from($db->quoteName('#__j2commerce_orderdiscounts'))
            ->where($db->quoteName('order_id') . ' = :order_id')
            ->bind(':order_id', $orderId);

        return $this->discountCache[$orderId] = $db->setQuery($query)->loadObjectList() ?: [];
    }

    /**
     * Get order status by ID
     *
     * @param   int  $orderStatusId  The order status ID
     *
     * @return  object  The order status object
     *
     * @since   6.0.0
     */
    protected function getOrderStatus(int $orderStatusId): object
    {
        $db    = self::getDatabase();
        $query = $db->getQuery(true);

        $query->select('*')
            ->from($db->quoteName('#__j2commerce_orderstatuses'))
            ->where($db->quoteName('j2commerce_orderstatus_id') . ' = :id')
            ->bind(':id', $orderStatusId, ParameterType::INTEGER);

        $db->setQuery($query);

        return $db->loadObject() ?: new \stdClass();
    }

    /**
     * Get country name by ID
     *
     * @param   int  $countryId  The country ID
     *
     * @return  string  The country name
     *
     * @since   6.0.0
     */
    public function getCountryName(int $countryId): string
    {
        return CustomFieldHelper::getZoneOrCountryName('country', $countryId);
    }

    /**
     * Get zone name by ID
     *
     * @param   int  $zoneId  The zone ID
     *
     * @return  string  The zone name
     *
     * @since   6.0.0
     */
    public function getZoneName(int $zoneId): string
    {
        return CustomFieldHelper::getZoneOrCountryName('zone', $zoneId);
    }

    /**
     * Get country by ID (returns full object)
     *
     * @param   int  $countryId  The country ID
     *
     * @return  object  The country object
     *
     * @since   6.0.0
     */
    public function getCountryById(int $countryId): object
    {
        $db    = self::getDatabase();
        $query = $db->getQuery(true);

        $query->select('*')
            ->from($db->quoteName('#__j2commerce_countries'))
            ->where($db->quoteName('j2commerce_country_id') . ' = :id')
            ->bind(':id', $countryId, ParameterType::INTEGER);

        $db->setQuery($query);

        return $db->loadObject() ?: new \stdClass();
    }

    /**
     * Get zone by ID (returns full object)
     *
     * @param   int  $zoneId  The zone ID
     *
     * @return  object  The zone object
     *
     * @since   6.0.0
     */
    public function getZoneById(int $zoneId): object
    {
        $db    = self::getDatabase();
        $query = $db->getQuery(true);

        $query->select('*')
            ->from($db->quoteName('#__j2commerce_zones'))
            ->where($db->quoteName('j2commerce_zone_id') . ' = :id')
            ->bind(':id', $zoneId, ParameterType::INTEGER);

        $db->setQuery($query);

        return $db->loadObject() ?: new \stdClass();
    }

    /** Get human-readable payment method title from plugin element name. */
    private function getPaymentMethodTitle(string $element, Language $language): string
    {
        return J2CommerceHelper::getPaymentDisplayName($element);
    }

    /**
     * Get user group names
     *
     * @param   int  $userId  The user ID
     *
     * @return  array<int, string>  Array of group names
     *
     * @since   6.0.0
     */
    protected function getUserGroupNames(int $userId): array
    {
        $db    = self::getDatabase();
        $query = $db->getQuery(true);

        $query->select($db->quoteName('g.title'))
            ->from($db->quoteName('#__usergroups', 'g'))
            ->join(
                'INNER',
                $db->quoteName('#__user_usergroup_map', 'm')
                . ' ON ' . $db->quoteName('g.id') . ' = ' . $db->quoteName('m.group_id')
            )
            ->where($db->quoteName('m.user_id') . ' = :user_id')
            ->bind(':user_id', $userId, ParameterType::INTEGER);

        $db->setQuery($query);

        return $db->loadColumn() ?: [];
    }

    /**
     * Get total shipping weight for order
     *
     * @param   object  $order  The order object
     *
     * @return  string  The total weight
     *
     * @since   6.0.0
     */
    protected function getTotalShippingWeight(object $order): string
    {
        $db    = self::getDatabase();
        $query = $db->getQuery(true);

        $orderId = $order->order_id ?? '';

        $query->select('SUM(' . $db->quoteName('orderitem_weight') . ') AS total_weight')
            ->from($db->quoteName('#__j2commerce_orderitems'))
            ->where($db->quoteName('order_id') . ' = :order_id')
            ->bind(':order_id', $orderId);

        $db->setQuery($query);
        $weight = $db->loadResult();

        return $weight ? (string) $weight : '0';
    }

    /**
     * Get language instance for order
     *
     * @param   object  $order  The order object
     *
     * @return  Language  The language instance
     *
     * @since   6.0.0
     */
    protected function getLanguageForOrder(object $order): Language
    {
        return $this->getLanguageForTag($this->orderLanguageTag($order));
    }

    /**
     * Language instance for an arbitrary tag, carrying the component's strings from both
     * clients: an email quotes admin-side wording (order statuses, totals labels) and
     * site-side wording (checkout-facing strings) in the same body.
     *
     * @since   6.4.0
     */
    protected function getLanguageForTag(string $tag): Language
    {
        $language = Language::getInstance($tag, (bool) Factory::getApplication()->getConfig()->get('debug_lang'));

        foreach ([JPATH_ADMINISTRATOR, JPATH_SITE] as $basePath) {
            // The mirror under {basePath}/language/{tag} is written at install time and may be
            // absent, so fall back to the component's own language dir exactly as
            // ComponentDispatcher::loadLanguage() does. Without this the email-only keys, which
            // live solely in the admin component dir, resolve to their raw key names.
            $language->load('com_j2commerce', $basePath)
                || $language->load('com_j2commerce', $basePath . '/components/com_j2commerce');
            $language->load('com_j2commerce.override', $basePath);
        }

        return $language;
    }

    /**
     * Load order items as HTML template
     *
     * @param   object  $order         The order object
     * @param   string  $receiverType  The receiver type
     *
     * @return  string  The HTML template for order items
     *
     * @since   6.0.0
     */
    protected function loadPackingItemsTemplate(object $order, ?Language $language = null): string
    {
        $language ??= $this->getLanguageForOrder($order);

        $db      = self::getDatabase();
        $query   = $db->getQuery(true);
        $orderId = $order->order_id ?? '';

        $query->select('*')
            ->from($db->quoteName('#__j2commerce_orderitems'))
            ->where($db->quoteName('order_id') . ' = :order_id')
            ->bind(':order_id', $orderId);

        $db->setQuery($query);
        $items = $db->loadObjectList() ?: [];

        if (empty($items)) {
            return '';
        }

        $attributeRows = $this->loadOrderItemAttributeRows($items);
        $rows          = [];

        foreach ($items as $item) {
            $rows[] = [
                'item'     => $item,
                'name'     => self::encodeTagDelimiters(htmlspecialchars($item->orderitem_name ?? '')),
                'sku'      => self::encodeTagDelimiters(htmlspecialchars($item->orderitem_sku ?? '')),
                'options'  => $this->decodeOrderItemAttributes($item, $attributeRows),
                'quantity' => (int) ($item->orderitem_quantity ?? 0),
                'weight'   => (float) ($item->orderitem_weight ?? 0),
            ];
        }

        return $this->renderEmailLayout('email.packing_items', ['language' => $language, 'rows' => $rows]);
    }

    protected function loadItemsTemplate(object $order, string $receiverType = '*', ?Language $language = null): string
    {
        $language ??= $this->getLanguageForOrder($order);

        $db    = self::getDatabase();
        $query = $db->getQuery(true);

        $orderId = $order->order_id ?? '';

        $query->select('*')
            ->from($db->quoteName('#__j2commerce_orderitems'))
            ->where($db->quoteName('order_id') . ' = :order_id')
            ->bind(':order_id', $orderId);

        $db->setQuery($query);
        $items = $db->loadObjectList() ?: [];

        if (empty($items)) {
            return '';
        }

        $attributeRows  = $this->loadOrderItemAttributeRows($items);
        $baseURL        = self::emailSiteRoots()[0] . '/';
        $currencyCode   = $order->currency_code ?? '';
        $currencyValue  = (float) ($order->currency_value ?? 1);
        $showThumbnails = ConfigHelper::showEmailThumbnails();
        $rows           = [];

        foreach ($items as $item) {
            $imageUrl = $showThumbnails
                ? $this->getProductImageForEmail((int) ($item->product_id ?? 0), $baseURL)
                : '';

            $rows[] = [
                'item'     => $item,
                'imageUrl' => htmlspecialchars((string) $imageUrl),
                'name'     => self::encodeTagDelimiters(htmlspecialchars($item->orderitem_name ?? '')),
                'sku'      => self::encodeTagDelimiters(htmlspecialchars($item->orderitem_sku ?? '')),
                'options'  => $this->decodeOrderItemAttributes($item, $attributeRows),
                'quantity' => (int) ($item->orderitem_quantity ?? 0),
                'price'    => CurrencyHelper::format((float) ($item->orderitem_price ?? 0), $currencyCode, $currencyValue),
                'total'    => CurrencyHelper::format((float) ($item->orderitem_finalprice ?? 0), $currencyCode, $currencyValue),
            ];
        }

        return $this->renderEmailLayout('email.items', ['language' => $language, 'rows' => $rows]);
    }

    /** Explicit search path: FileLayout's default depends on the request's client and component, and a basePath would outrank every override. */
    private function renderEmailLayout(string $layoutId, array $displayData): string
    {
        $coreDir     = JPATH_ADMINISTRATOR . '/components/com_j2commerce/layouts';
        $bufferLevel = ob_get_level();

        foreach ([[...self::emailLayoutOverrideDirs(), $coreDir], [$coreDir]] as $paths) {
            try {
                $html = trim((new FileLayout($layoutId))->setIncludePaths($paths)->render($displayData));

                if ($html !== '') {
                    return $html;
                }

                $failure = 'rendered nothing';
            } catch (\Throwable $e) {
                // FileLayout leaves its output buffer open when the included file throws.
                while (ob_get_level() > $bufferLevel) {
                    ob_end_clean();
                }

                $failure = \sprintf('%s in %s:%d', $e->getMessage(), $e->getFile(), $e->getLine());
            }

            Log::add(\sprintf('Email layout %s failed: %s', $layoutId, $failure), Log::ERROR, 'com_j2commerce');
        }

        return '';
    }

    /** @return string[] Override folders of the default site template, then its parent. */
    private static function emailLayoutOverrideDirs(): array
    {
        static $dirs = null;

        if ($dirs !== null) {
            return $dirs;
        }

        $db    = self::getDatabase();
        $home  = '1';
        $query = $db->getQuery(true)
            ->select($db->quoteName(['template', 'parent']))
            ->from($db->quoteName('#__template_styles'))
            ->where($db->quoteName('client_id') . ' = 0')
            ->where($db->quoteName('home') . ' = :home')
            ->bind(':home', $home);
        $style = $db->setQuery($query)->loadObject();
        $dirs  = [];

        foreach (array_filter([$style->template ?? '', $style->parent ?? '']) as $template) {
            $dirs[] = JPATH_SITE . '/templates/' . $template . '/html/layouts/com_j2commerce';
        }

        return $dirs;
    }

    /**
     * Get all registered email types from core and plugins.
     *
     * @return  array  Email type definitions
     *
     * @since   6.1.0
     */
    public static function getEmailTypes(): array
    {
        static $types = null;

        if ($types !== null) {
            return $types;
        }

        $types = self::getEmailTypeRegistry()->getTypes();

        return $types;
    }

    /**
     * Get available tags for an email type.
     *
     * @param   string  $emailType  The email type
     *
     * @return  array  Tag definitions grouped by category
     *
     * @since   6.1.0
     */
    public static function getTagsForType(string $emailType): array
    {
        return self::getEmailTypeRegistry()->getGroupedTagsForType($emailType);
    }

    /**
     * Get available contexts for an email type.
     *
     * @param   string  $emailType  The email type
     *
     * @return  array  Context definitions
     *
     * @since   6.1.0
     */
    public static function getContextsForType(string $emailType): array
    {
        return self::getEmailTypeRegistry()->getContextsForType($emailType);
    }

    private static function getEmailTypeRegistry(): \J2Commerce\Component\J2commerce\Administrator\Service\EmailTypeRegistry
    {
        static $registry = null;

        if ($registry === null) {
            $db       = Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
            $registry = new \J2Commerce\Component\J2commerce\Administrator\Service\EmailTypeRegistry($db);
        }

        return $registry;
    }

    /**
     * Get template by type and context.
     *
     * @param   string  $emailType   The email type
     * @param   string  $context     The context (optional)
     * @param   string  $language    Language code (default: current)
     *
     * @return  object|null
     *
     * @since   6.1.0
     */
    public static function getTemplateByType(string $emailType, string $context = '', string $language = ''): ?object
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $db->getQuery(true);

        $query->select('*')
            ->from($db->quoteName('#__j2commerce_emailtemplates'))
            ->where($db->quoteName('email_type') . ' = :emailType')
            ->where($db->quoteName('enabled') . ' = 1')
            ->bind(':emailType', $emailType);

        if ($context !== '') {
            $query->where($db->quoteName('context') . ' = :context')
                ->bind(':context', $context);
        }

        $langAll = '*';

        if ($language !== '') {
            $query->where($db->quoteName('language') . ' IN (:language, :languageAll)')
                ->bind(':language', $language)
                ->bind(':languageAll', $langAll);
        } else {
            $query->where($db->quoteName('language') . ' = :languageAll')
                ->bind(':languageAll', $langAll);
        }

        $query->order($db->quoteName('ordering') . ' ASC');

        $db->setQuery($query);

        return $db->loadObject() ?: null;
    }

    public static function processTypeTags(string $emailType, string $context, object $data, string $body): string
    {
        // Attach j2commerce subscribers — this path (admin preview/test) has no checkout flow
        // to import the group, so without this the event reaches zero handlers and plugin tags
        // get stripped to empty by processTags() below.
        \Joomla\CMS\Plugin\PluginHelper::importPlugin('j2commerce');

        // Plugin event first — type-specific tags replaced before core strips unknown brackets
        try {
            $app   = Factory::getApplication();
            $event = new \Joomla\Event\Event('onJ2CommerceProcessEmailTags', [
                'emailType' => $emailType,
                'context'   => $context,
                'data'      => $data,
                'body'      => $body,
            ]);

            $app->getDispatcher()->dispatch('onJ2CommerceProcessEmailTags', $event);
            $result = $event->getArgument('body');

            if ($result !== null) {
                $body = $result;
            }
        } catch (\Exception $e) {
            // Continue with original body
        }

        // Core chrome tags (conditionals, site name, colour substitutions, unknown-tag strip)
        if (isset($data->order_id) || isset($data->j2commerce_order_id)) {
            $body = self::getInstance()->processTags($body, $data, [], '*', true);
        }

        return $body;
    }

    /**
     * Check if an email type is registered.
     *
     * @param   string  $emailType  The email type to check
     *
     * @return  bool
     *
     * @since   6.1.0
     */
    public static function hasEmailType(string $emailType): bool
    {
        $registry = Factory::getContainer()->get(\J2Commerce\Component\J2commerce\Administrator\Service\EmailTypeRegistry::class);
        return $registry->hasType($emailType);
    }

    /**
     * Absolute and path-only site roots for a URL that leaves in an email, each without a
     * trailing slash and without an /administrator suffix.
     *
     * Uri::root() is derived from the request, and these mails are also built by the scheduler,
     * the console and queued sends, where there is no request: the root is then assembled from
     * the running script's own path and names a host that resolves nowhere, so every link and
     * every relative image in the message is dead. The configured Live Site URL, else the Email
     * Site URL option, is the one value that holds in that context, so it wins whenever the
     * merchant has set one.
     *
     * @return  array{0: string, 1: string}
     */
    public static function emailSiteRoots(): array
    {
        $configured = self::configuredSiteRoot();

        // Uri::base() upgrades a configured http:// live site to https:// on an SSL request
        // (libraries/src/Uri/Uri.php). Reading live_site directly skips that, which would mail
        // cleartext links from an HTTPS store whose Live Site was saved as http://. There is no
        // request in the scheduler/console case, so there is nothing to upgrade against.
        if ($configured !== '' && !empty($_SERVER['HTTP_HOST']) && Uri::getInstance()->isSsl()) {
            $configured = str_replace('http://', 'https://', $configured);
        }

        // Unconfigured, the request's Host header is not a trusted link base: use the root a store
        // manager last opened the backend at (rememberAdminSiteRoot()), so mail links follow the
        // store's real host; Uri::root() is left only for a store whose backend was never opened.
        if ($configured === '') {
            $configured = trim((string) ComponentHelper::getParams('com_j2commerce')->get(self::ADMIN_SITE_ROOT_KEY, ''));
        }

        $uri        = $configured !== '' ? Uri::getInstance($configured) : null;
        $root       = $uri !== null
            ? rtrim($uri->toString(['scheme', 'host', 'port', 'path']), '/')
            : rtrim(Uri::root(), '/');
        $subpath    = $uri !== null ? rtrim((string) $uri->getPath(), '/') : rtrim(Uri::root(true), '/');

        return [
            (string) preg_replace('#/administrator$#', '', $root),
            (string) preg_replace('#/administrator$#', '', $subpath),
        ];
    }

    /** Text color for a validated hex background: white, else slate, else black, the first to meet WCAG 4.5:1. */
    private static function readableTextOn(string $hex): string
    {
        $lum = static function (string $h): float {
            $h   = ltrim($h, '#');
            $h   = \strlen($h) < 6 ? $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2] : substr($h, 0, 6);
            $l   = 0.0;

            foreach ([0.2126, 0.7152, 0.0722] as $i => $weight) {
                $c  = hexdec(substr($h, $i * 2, 2)) / 255;
                $l += $weight * ($c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4);
            }

            return $l;
        };

        $bg = $lum($hex);

        // Slate misses 4.5:1 on mid-tone accents white also misses (luminance ~0.18-0.21); black covers that band.
        foreach (['#FFFFFF', '#0F172A'] as $text) {
            $fg = $lum($text);

            if ((max($bg, $fg) + 0.05) / (min($bg, $fg) + 0.05) >= 4.5) {
                return $text;
            }
        }

        return '#000000';
    }

    /** Joomla's live_site, else the Email Site URL option; '' when neither is set. */
    public static function configuredSiteRoot(): string
    {
        $liveSite = trim((string) Factory::getApplication()->get('live_site', ''));

        return $liveSite !== '' ? $liveSite : trim((string) ComponentHelper::getParams('com_j2commerce')->get('email_site_url', ''));
    }

    /**
     * Record the site root of an authenticated backend request as the mail-link base for a store
     * with no Live Site and no Email Site URL. Local and IP-address hosts are not recorded, and the
     * value is written only when it changes.
     */
    public static function rememberAdminSiteRoot(): void
    {
        $app = Factory::getApplication();

        if (!$app->isClient('administrator') || self::configuredSiteRoot() !== ''
            || !$app->getIdentity()?->authorise('core.admin', 'com_j2commerce')) {
            return;
        }

        $root = (string) preg_replace('#/administrator/?$#', '', rtrim(Uri::root(), '/'));
        $host = strtolower((string) Uri::getInstance($root)->getHost());

        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')
            || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false
            || $root === trim((string) ComponentHelper::getParams('com_j2commerce')->get(self::ADMIN_SITE_ROOT_KEY, ''))) {
            return;
        }

        ComponentParamsHelper::set(self::ADMIN_SITE_ROOT_KEY, $root);
    }

    /** Absolute frontend URL for a link that leaves in an email, built the same way from any app. */
    public function siteLink(string $url): string
    {
        [$siteRoot, $subpathURL] = self::emailSiteRoots();

        return $this->buildSiteUrl($url, $siteRoot, $subpathURL);
    }

    /**
     * Build an absolute frontend URL through the site router, regardless of
     * which app (site/admin/CLI) is currently rendering the email. Falls back
     * to the absolute raw URL if the site router cannot be resolved.
     */
    private function buildSiteUrl(string $url, string $siteRoot, string $subpathURL): string
    {
        try {
            $routed = Route::link('site', $url, false);
        } catch (\Throwable) {
            return rtrim($siteRoot, '/') . '/' . ltrim($url, '/');
        }

        $routed = str_replace(['&amp;', '/administrator'], ['&', ''], $routed);
        $routed = ltrim($routed, '/');

        $subpath = ltrim($subpathURL, '/');
        if ($subpath !== '' && str_starts_with($routed, $subpath . '/')) {
            $routed = substr($routed, \strlen($subpath) + 1);
        }

        return rtrim($siteRoot, '/') . '/' . ltrim($routed, '/');
    }
}
