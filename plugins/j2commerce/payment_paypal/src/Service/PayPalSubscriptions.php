<?php

/**
 * @package     J2Commerce
 * @subpackage  plg_j2commerce_payment_paypal
 *
 * @copyright   (C)2024-2026 J2Commerce, LLC <https://www.j2commerce.com>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\J2Commerce\PaymentPaypal\Service;

use J2Commerce\Component\J2commerce\Administrator\Helper\CurrencyHelper;
use J2Commerce\Plugin\J2Commerce\PaymentPaypal\Helper\PayPalCurrencyHelper;

\defined('_JEXEC') or die;


/**
 * PayPal Billing v1 / Catalogs v1 / Subscriptions v1 wrapper.
 *
 * Provides REST-only subscription primitives backed by the existing
 * PayPalClient (OAuth + retry transport). All methods return arrays
 * shaped like {success: bool, ...} so the calling extension can map
 * directly to the J2Commerce renewal-event outcome contract.
 *
 * @since  6.1.0
 */
final class PayPalSubscriptions
{
    public function __construct(
        private readonly PayPalClient $client
    ) {
    }

    /**
     * Resolve or create a Catalogs Product representing this J2Commerce product.
     *
     * @param  array{product_name?: string, catalog_prefix?: string}  $context
     */
    public function getOrCreateCatalogProduct(object $subscription, array $context = []): string
    {
        $name        = (string) ($context['product_name'] ?? 'Subscription');
        $localId     = (int) ($subscription->product_id ?? 0);
        $prefix      = (string) ($context['catalog_prefix'] ?? 'j2c');
        $referenceId = $prefix . '-product-' . $localId;

        $existing = $this->client->request('GET', '/v1/catalogs/products/' . urlencode($referenceId));

        if (($existing['status'] ?? 0) === 200 && !empty($existing['body']['id'])) {
            return (string) $existing['body']['id'];
        }

        $body = [
            'id'          => $referenceId,
            'name'        => substr($name, 0, 127),
            'description' => 'J2Commerce subscription product #' . $localId,
            'type'        => 'SERVICE',
            'category'    => 'SOFTWARE',
        ];

        $created = $this->client->requestWithRetry('POST', '/v1/catalogs/products', $body);

        if (($created['status'] ?? 0) >= 300) {
            throw new \RuntimeException(
                'PayPal catalog product create failed: HTTP ' . ($created['status'] ?? 0)
                . ' — ' . ($created['body']['message'] ?? 'unknown error')
            );
        }

        return (string) ($created['body']['id'] ?? $referenceId);
    }

    /**
     * Create a Billing Plan derived from a J2Commerce subscription record.
     *
     * Required context keys: brand_name, product_name, currency_code.
     * Optional: plan_name_template, catalog_prefix.
     *
     * @param  array{brand_name: string, product_name: string, currency_code: string, plan_name_template?: string, catalog_prefix?: string}  $context
     */
    public function createBillingPlan(object $subscription, object $order, array $context): string
    {
        $productId = $this->getOrCreateCatalogProduct($subscription, $context);

        $period       = strtoupper((string) ($subscription->period ?? 'MONTH'));
        $intervalUnit = match ($period) {
            'DAY', 'D'  => 'DAY',
            'WEEK', 'W' => 'WEEK',
            'YEAR', 'Y' => 'YEAR',
            default     => 'MONTH',
        };

        $intervalCount = max(1, (int) ($subscription->period_units ?? 1));
        // total_cycles=0 means "infinite" per PayPal. That matches J2Commerce's
        // convention for open-ended subscriptions. NOTE: if a future change adds
        // trial/setup-fee cycles, PayPal requires infinite cycles to be the LAST
        // entry in billing_cycles[] — extend this array accordingly.
        $totalCycles   = max(0, (int) ($subscription->subscription_length ?? 0));
        $renewalAmount = PayPalCurrencyHelper::format(
            CurrencyHelper::convertForOrder((float) ($context['recurring_total'] ?? $order->order_total ?? $subscription->renewal_amount ?? 0), $order),
            (string) $context['currency_code']
        );
        $sitename      = (string) $context['brand_name'];
        $productName   = (string) $context['product_name'];

        $planName = !empty($context['plan_name_template'])
            ? strtr((string) $context['plan_name_template'], [
                '{site}'         => $sitename,
                '{product_name}' => $productName,
            ])
            : ($sitename . ' — ' . $productName);

        $body = [
            'product_id'     => $productId,
            'name'           => substr($planName, 0, 127),
            'description'    => 'J2Commerce subscription #' . (int) ($subscription->id ?? 0),
            'status'         => 'ACTIVE',
            'billing_cycles' => [
                [
                    'frequency' => [
                        'interval_unit'  => $intervalUnit,
                        'interval_count' => $intervalCount,
                    ],
                    'tenure_type'    => 'REGULAR',
                    'sequence'       => 1,
                    'total_cycles'   => $totalCycles,
                    'pricing_scheme' => [
                        'fixed_price' => [
                            'value'         => $renewalAmount,
                            'currency_code' => strtoupper((string) $context['currency_code']),
                        ],
                    ],
                ],
            ],
            'payment_preferences' => [
                'auto_bill_outstanding'     => true,
                'setup_fee_failure_action'  => 'CONTINUE',
                'payment_failure_threshold' => 3,
            ],
        ];

        // A plan on a store-set schedule bills this order once as the setup fee, then the full
        // price from the subscription's start_time.
        if (isset($context['recurring_total'])) {
            $body['payment_preferences']['setup_fee_failure_action'] = 'CANCEL';
            $body['payment_preferences']['setup_fee']                = [
                'value'         => PayPalCurrencyHelper::format(CurrencyHelper::convertForOrder((float) ($order->order_total ?? 0), $order), (string) $context['currency_code']),
                'currency_code' => strtoupper((string) $context['currency_code']),
            ];
        }

        $response = $this->client->requestWithRetry('POST', '/v1/billing/plans', $body);

        if (($response['status'] ?? 0) >= 300) {
            throw new \RuntimeException(
                'PayPal billing plan create failed: HTTP ' . ($response['status'] ?? 0)
                . ' — ' . ($response['body']['message'] ?? 'unknown error')
            );
        }

        return (string) ($response['body']['id'] ?? '');
    }

    /**
     * Create a Subscription against an existing Plan.
     *
     * Required context keys: subscriber_given_name, subscriber_surname, subscriber_email,
     * brand_name, return_url, cancel_url.
     *
     * @param  array{subscriber_given_name: string, subscriber_surname: string, subscriber_email: string, brand_name: string, return_url: string, cancel_url: string}  $context
     */
    public function createSubscription(string $planId, object $subscription, array $context): array
    {
        $given   = trim((string) $context['subscriber_given_name']);
        $surname = trim((string) $context['subscriber_surname']);
        $email   = trim((string) $context['subscriber_email']);

        if ($given === '' || $surname === '' || $email === '') {
            return [
                'success' => false,
                'error'   => 'PayPal subscription create failed: subscriber name and email are required',
            ];
        }

        $body = [
            'plan_id'    => $planId,
            'subscriber' => [
                'name' => [
                    'given_name' => $given,
                    'surname'    => $surname,
                ],
                'email_address' => $email,
            ],
            'application_context' => [
                'brand_name'          => substr((string) $context['brand_name'], 0, 127),
                'locale'              => 'en-US',
                'shipping_preference' => 'NO_SHIPPING',
                'user_action'         => 'SUBSCRIBE_NOW',
                'payment_method'      => [
                    'payer_selected'  => 'PAYPAL',
                    'payee_preferred' => 'IMMEDIATE_PAYMENT_REQUIRED',
                ],
                'return_url' => (string) $context['return_url'],
                'cancel_url' => (string) $context['cancel_url'],
            ],
            'custom_id' => 'j2c-sub-' . (int) ($subscription->id ?? 0),
        ];

        if (!empty($context['start_time'])) {
            $body['start_time'] = (string) $context['start_time'];
        }

        $response = $this->client->requestWithRetry('POST', '/v1/billing/subscriptions', $body);

        if (($response['status'] ?? 0) >= 300) {
            return [
                'success' => false,
                'error'   => 'PayPal subscription create failed: HTTP ' . ($response['status'] ?? 0)
                    . ' — ' . ($response['body']['message'] ?? 'unknown error'),
            ];
        }

        $approveUrl = '';

        foreach ($response['body']['links'] ?? [] as $link) {
            if (($link['rel'] ?? '') === 'approve') {
                $approveUrl = (string) ($link['href'] ?? '');
                break;
            }
        }

        return [
            'success'     => true,
            'id'          => (string) ($response['body']['id'] ?? ''),
            'status'      => (string) ($response['body']['status'] ?? ''),
            'approve_url' => $approveUrl,
        ];
    }

    /**
     * Charge the next billing cycle on a stored subscription.
     *
     * PayPal exposes /v1/billing/subscriptions/{id}/capture for on-demand
     * charges against an active subscription. Returns one of:
     *   ['status' => 'success',     'gateway_response' => …]
     *   ['status' => 'failed',      'gateway_response' => …, 'error' => …]
     *   ['status' => 'no_response', 'gateway_response' => …, 'error' => …]
     */
    /**
     * Charge the next billing cycle on a stored subscription.
     *
     * NOTE: PayPal's preferred renewal path is its own auto-billing schedule
     * (PAYMENT.SALE.COMPLETED webhooks drive renewal state via the PayPalWebhooks
     * handlers). This synchronous capture is for cron/debug flows and takes two
     * separate HTTP calls (GET then POST) — there is a small race window where
     * PayPal could cancel/suspend the subscription between the two. Acceptable
     * for the cron path; documented here so callers know the trade-off.
     */
    public function captureRenewalPayment(object $subscription, object $order, string $paypalSubscriptionId): array
    {
        // Reading the subscription charges nothing, so a busy or failing answer is asked for again first.
        $details = $this->client->requestWithRetry('GET', '/v1/billing/subscriptions/' . urlencode($paypalSubscriptionId));

        $lookup = (int) ($details['status'] ?? 0);

        // Nothing has been sent yet: an answer that is no verdict on the subscription holds the renewal.
        if ($lookup < 200 || ($lookup >= 300 && $lookup < 400) || \in_array($lookup, [408, 409, 429], true) || $lookup >= 500) {
            return [
                'status'           => 'no_response',
                'gateway_response' => $details['body'] ?? [],
                'error'            => 'PayPal subscription lookup unreachable',
            ];
        }

        if (($details['status'] ?? 0) >= 300) {
            return [
                'status'           => 'failed',
                'gateway_response' => $details['body'] ?? [],
                'error'            => $details['body']['message'] ?? 'PayPal subscription lookup failed',
            ];
        }

        $remoteStatus = strtoupper((string) ($details['body']['status'] ?? ''));

        if ($remoteStatus !== 'ACTIVE') {
            return [
                'status'           => 'failed',
                'gateway_response' => $details['body'] ?? [],
                'error'            => 'PayPal subscription not active (status: ' . $remoteStatus . ')',
            ];
        }

        $currency = PayPalCurrencyHelper::orderCurrency($order);
        $amount   = PayPalCurrencyHelper::format(CurrencyHelper::convertForOrder((float) ($order->order_total ?? $subscription->renewal_amount ?? 0), $order), $currency);
        $body     = [
            'note'         => 'J2Commerce renewal — Order #' . ($order->order_id ?? ''),
            'capture_type' => 'OUTSTANDING_BALANCE',
            'amount'       => [
                'value'         => $amount,
                'currency_code' => $currency,
            ],
        ];

        $captured = $this->client->requestWithRetry(
            'POST',
            '/v1/billing/subscriptions/' . urlencode($paypalSubscriptionId) . '/capture',
            $body
        );

        $statusCode = (int) ($captured['status'] ?? 0);

        $saleId     = (string) ($captured['body']['id'] ?? '');
        $saleStatus = strtoupper((string) ($captured['body']['status'] ?? ''));

        // No answer, or an answer that is not PayPal's verdict on the payment: the money may have
        // moved, so the renewal is held and never counted as refused.
        if (
            $statusCode < 200
            || ($statusCode >= 300 && $statusCode < 400)
            || \in_array($statusCode, [408, 409, 429], true)
            || $statusCode >= 500
            || !empty($captured['uncertain'])
        ) {
            return [
                'status'           => 'no_response',
                'gateway_response' => $captured['body'] ?? [],
                'error'            => 'PayPal capture has no final answer',
            ];
        }

        if ($statusCode < 300 && $saleStatus === 'DECLINED') {
            return [
                'status'           => 'failed',
                'gateway_response' => $captured['body'] ?? [],
                'error'            => 'PayPal capture declined',
            ];
        }

        // Accepted, but not a completed payment PayPal names yet: the renewal is held, never
        // counted as paid or refused on this answer.
        if ($statusCode < 300 && ($saleId === '' || $saleStatus !== 'COMPLETED')) {
            return [
                'status'           => 'no_response',
                'gateway_response' => $captured['body'] ?? [],
                'transaction_id'   => $saleId,
                'accepted'         => true,
                'error'            => 'PayPal capture accepted without a completed payment',
            ];
        }

        if ($statusCode >= 200 && $statusCode < 300) {
            return [
                'status'           => 'success',
                'gateway_response' => $captured['body'] ?? [],
                'transaction_id'   => $saleId,
            ];
        }

        return [
            'status'           => 'failed',
            'gateway_response' => $captured['body'] ?? [],
            'error'            => $captured['body']['message'] ?? 'PayPal capture failed',
        ];
    }

    public function cancelSubscription(string $paypalSubscriptionId, string $reason): bool
    {
        $response = $this->client->request(
            'POST',
            '/v1/billing/subscriptions/' . urlencode($paypalSubscriptionId) . '/cancel',
            ['reason' => substr($reason, 0, 127)]
        );

        $status = (int) ($response['status'] ?? 0);

        if ($status >= 200 && $status < 300) {
            return true;
        }

        // PayPal returns 422 SUBSCRIPTION_STATUS_INVALID when the subscription is already
        // in a terminal state. That is the desired outcome — treat as idempotent success.
        if ($status === 422) {
            $details = $this->getSubscriptionDetails($paypalSubscriptionId);
            $remote  = strtoupper((string) ($details['body']['status'] ?? ''));

            if (\in_array($remote, ['CANCELLED', 'EXPIRED'], true)) {
                return true;
            }
        }

        return false;
    }

    public function suspendSubscription(string $paypalSubscriptionId, string $reason): bool
    {
        $response = $this->client->request(
            'POST',
            '/v1/billing/subscriptions/' . urlencode($paypalSubscriptionId) . '/suspend',
            ['reason' => substr($reason, 0, 127)]
        );

        return ($response['status'] ?? 0) >= 200 && ($response['status'] ?? 0) < 300;
    }

    /** Resumes billing on a suspended subscription: PayPal bills from its own schedule again. */
    public function activateSubscription(string $paypalSubscriptionId, string $reason): bool
    {
        $response = $this->client->request(
            'POST',
            '/v1/billing/subscriptions/' . urlencode($paypalSubscriptionId) . '/activate',
            ['reason' => substr($reason, 0, 127)]
        );

        return ($response['status'] ?? 0) >= 200 && ($response['status'] ?? 0) < 300;
    }

    /** Sales billed on the subscription since $from (a Unix time; the last day when 0). Null when PayPal did not return the list. */
    public function listTransactions(string $paypalSubscriptionId, int $from = 0): ?array
    {
        $response = $this->client->request(
            'GET',
            '/v1/billing/subscriptions/' . urlencode($paypalSubscriptionId) . '/transactions?start_time='
            . rawurlencode(gmdate('Y-m-d\TH:i:s\Z', $from > 0 ? $from - 300 : time() - 86400))
            . '&end_time=' . rawurlencode(gmdate('Y-m-d\TH:i:s\Z', time() + 3600))
        );

        return (int) ($response['status'] ?? 0) === 200 ? (array) ($response['body']['transactions'] ?? []) : null;
    }

    public function getSubscriptionDetails(string $paypalSubscriptionId): array
    {
        $response = $this->client->request(
            'GET',
            '/v1/billing/subscriptions/' . urlencode($paypalSubscriptionId)
        );

        return [
            'status' => (int) ($response['status'] ?? 0),
            'body'   => $response['body'] ?? [],
        ];
    }
}
