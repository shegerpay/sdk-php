<?php
/**
 * ShegerPay PHP SDK v2.4.0
 * Official PHP SDK for ShegerPay Payment Verification Gateway
 *
 * @package ShegerPay
 * @version 2.4.0
 * @author ShegerPay <support@shegerpay.com>
 * @license MIT
 */

namespace ShegerPay;

/**
 * Every error of this SDK. getStatusCode() is the HTTP number, or 0 when no
 * answer came (no network, or the time was up).
 */
class ShegerPayException extends \Exception {
    private ?string $errorCode;
    private array $response;
    private ?int $retryAfter;

    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, ?string $errorCode = null, array $response = [], ?int $retryAfter = null) {
        parent::__construct($message, $code, $previous);
        $this->errorCode = $errorCode;
        $this->response = $response;
        $this->retryAfter = $retryAfter;
    }

    /** The HTTP number. The same as getCode(). */
    public function getStatusCode(): int { return (int) $this->getCode(); }

    /** The API's error_code, or null. Use this in your code, not the words. */
    public function getErrorCode(): ?string { return $this->errorCode; }

    /** The whole answer of the API. */
    public function getResponse(): array { return $this->response; }

    /** After a 429: how many seconds to wait, or null. */
    public function getRetryAfter(): ?int { return $this->retryAfter; }
}
/** No key, a wrong key, or HTTP 401. */
class AuthenticationException extends ShegerPayException {}
/** Something is missing or wrong in what you sent, or HTTP 400 or 422. */
class ValidationException extends ShegerPayException {}

/**
 * The answer of a check. Look at $valid first.
 */
class VerificationResult {
    public bool $valid;
    public string $status;
    public ?string $provider;
    public ?string $transactionId;
    public ?float $amount;
    public ?string $reason;
    public ?string $mode;
    /** Save it with the order: with it ShegerPay can find the check. */
    public ?string $referenceId;
    /** true, false, or null when the bank gave no name or you did not ask. */
    public ?bool $senderNameMatch;
    public ?string $errorCode;
    /** true when the money went to somebody else. */
    public bool $wrongAccount;
    /** Set when quickVerify() is still waiting. See getVerificationJob(). */
    public ?string $verificationJobId;
    /** The whole answer, as it came. */
    public array $raw;

    public function __construct(array $data) {
        $text = static function (string $key) use ($data): ?string {
            return isset($data[$key]) && is_scalar($data[$key]) ? (string) $data[$key] : null;
        };
        $this->valid = ($data['valid'] ?? false) === true;
        $this->status = $text('status') ?? 'unknown';
        $this->provider = $text('provider');
        $this->transactionId = $text('transaction_id');
        $this->amount = is_numeric($data['amount'] ?? null) ? (float) $data['amount'] : null;
        $this->reason = $text('reason');
        $this->mode = $text('mode');
        $this->referenceId = $text('reference_id');
        $this->senderNameMatch = is_bool($data['sender_name_match'] ?? null) ? $data['sender_name_match'] : null;
        $this->errorCode = $text('error_code');
        $this->wrongAccount = ($data['wrong_account'] ?? false) === true;
        $this->verificationJobId = $text('verification_job_id');
        $this->raw = $data;
    }
}

/**
 * ShegerPay Payment Verification Client
 */
class ShegerPay {
    private string $apiKey;
    private string $baseUrl;
    private int $timeout;
    private string $mode;

    const VERSION = '2.4.0';
    const DEFAULT_BASE_URL = 'https://api.shegerpay.com';

    /**
     * @param string $apiKey  sk_test_... or sk_live_... Keep it on your server.
     * @param array  $options timeout (seconds, 60 unless set), base_url.
     */
    public function __construct(string $apiKey, array $options = []) {
        if (empty($apiKey)) {
            throw new AuthenticationException('API key is required');
        }

        if (strncmp($apiKey, 'sk_test_', 8) !== 0 && strncmp($apiKey, 'sk_live_', 8) !== 0) {
            throw new AuthenticationException('Invalid API key format');
        }

        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($options['base_url'] ?? self::DEFAULT_BASE_URL, '/');
        $this->timeout = $options['timeout'] ?? 60;
        $this->mode = strncmp($apiKey, 'sk_test_', 8) === 0 ? 'test' : 'live';
    }

    // ============================================
    // ETHIOPIAN VERIFICATION
    // ============================================

    /**
     * Check a receipt by its number or link.
     *
     * @param array $params Required: provider (cbe, telebirr, boa, awash, cbebirr,
     *                      ebirr_kaafi, ebirr_coop) and transaction_id.
     *                      Always send amount: without it a smaller payment also passes.
     *                      Optional: sender_account, phone_number, expected_sender_name,
     *                      merchant_name, lookup_only (true saves nothing).
     */
    public function verify(array $params): VerificationResult {
        $transactionId = $params['transaction_id'] ?? null;
        $provider = $params['provider'] ?? null;

        if (!$transactionId) throw new ValidationException('transaction_id is required');

        if (!$provider) {
            $provider = stripos($transactionId, 'cs.bankofabyssinia.com/slip/?trx=') !== false ? 'boa' : null;
        }
        if (!$provider) {
            throw new ValidationException('provider is required for ambiguous transaction references. Pass provider explicitly or use quickVerify().');
        }

        $data = ['provider' => $provider, 'transaction_id' => $transactionId] + $this->pick($params, [
            'amount', 'sender_account', 'phone_number', 'expected_sender_name',
            'merchant_name', 'lookup_only', 'sub_provider',
        ]);
        return new VerificationResult($this->requestJson('POST', '/api/v1/verify', $data));
    }

    /**
     * Check a receipt when you do not know the bank. The API needs the amount.
     *
     * When it takes long, status is "processing" and verificationJobId is set:
     * ask getVerificationJob() later.
     *
     * @param string|array|null $expectedProvider The bank you guess, or an array with
     *        expected_provider, sender_account and expected_sender_name.
     */
    public function quickVerify(string $transactionId, ?float $amount = null, $expectedProvider = null, ?string $senderAccount = null, ?string $expectedSenderName = null): VerificationResult {
        $options = is_array($expectedProvider) ? $expectedProvider : ['expected_provider' => $expectedProvider];
        $options += ['sender_account' => $senderAccount, 'expected_sender_name' => $expectedSenderName];
        $payload = ['transaction_id' => $transactionId] + $this->pick(['amount' => $amount] + $options, [
            'amount', 'expected_provider', 'sender_account', 'expected_sender_name',
        ]);
        return new VerificationResult($this->requestJson('POST', '/api/v1/quick-verify', $payload));
    }

    /**
     * See how a waiting check ended. final_result holds the answer when it is ready.
     */
    public function getVerificationJob(string $jobId): array {
        return $this->request('GET', '/api/v1/verify/jobs/' . rawurlencode($jobId));
    }

    /** List the banks. */
    public function getProviders(): array {
        return $this->request('GET', '/api/v1/providers');
    }

    /**
     * Check a receipt from a picture, up to 12 MB. The bank and the number are
     * found in the picture.
     *
     * @param array $params Required: screenshot (path of the file) or
     *                      screenshot_bytes (the picture itself).
     *                      Always send amount. Optional: provider, sender_account,
     *                      expected_sender_name, merchant_name, transaction_id,
     *                      phone_number, lookup_only.
     */
    public function verifyImage(array $params): VerificationResult {
        $path = $params['screenshot'] ?? null;
        $bytes = $params['screenshot_bytes'] ?? null;
        if (!$path && !$bytes) {
            throw new ValidationException('screenshot is required (path to an image/PDF file), or screenshot_bytes');
        }

        $fields = [];
        foreach ($this->pick($params, [
            'amount', 'provider', 'transaction_id', 'merchant_name', 'sender_account',
            'phone_number', 'expected_sender_name', 'lookup_only',
        ]) as $key => $value) {
            $fields[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        $temporary = null;
        try {
            if (!$path) {
                // curl sends a file from the disk, so the bytes go there for a moment.
                $temporary = tempnam(sys_get_temp_dir(), 'shegerpay');
                if ($temporary === false || file_put_contents($temporary, $bytes) !== strlen($bytes)) {
                    throw new ShegerPayException('Could not write the picture to a temporary file');
                }
                $path = $temporary;
            }
            if (!is_file($path) || !is_readable($path)) {
                throw new ValidationException('The picture cannot be read: ' . $path);
            }
            [$type, $name] = self::pictureType($path);
            $fields['screenshot'] = new \CURLFile($path, $type, $name);
            // An array with a CURLFile makes curl send multipart/form-data and write
            // the Content-Type with its boundary itself.
            return new VerificationResult($this->send('POST', '/api/v1/verify-image', $fields));
        } finally {
            if ($temporary) @unlink($temporary);
        }
    }

    /** The kind of file, read from its first bytes. */
    private static function pictureType(string $path): array {
        $start = (string) file_get_contents($path, false, null, 0, 12);
        if (strncmp($start, "\xFF\xD8\xFF", 3) === 0) return ['image/jpeg', 'receipt.jpg'];
        if (strncmp($start, "\x89PNG", 4) === 0) return ['image/png', 'receipt.png'];
        if (strncmp($start, 'RIFF', 4) === 0 && substr($start, 8, 4) === 'WEBP') return ['image/webp', 'receipt.webp'];
        if (strncmp($start, '%PDF', 4) === 0) return ['application/pdf', 'receipt.pdf'];
        return ['application/octet-stream', basename($path)];
    }

    public function getHistory(int $limit = 50): array {
        return $this->request('GET', '/api/v1/transactions/history?' . http_build_query(['limit' => $limit]));
    }

    // ============================================
    // CRYPTO
    // ============================================

    public function getCryptoPrices(?string $symbol = null): array {
        if ($symbol) {
            return $this->request('GET', '/api/v1/crypto/rate/' . strtoupper($symbol));
        }
        return $this->request('GET', '/api/v1/crypto/rates');
    }

    public function createCryptoPayment(array $params): array {
        return $this->requestJson('POST', '/api/v1/crypto/generate-intent', [
            'amount_usd' => $params['amount_usd'],
            'currency' => strtoupper($params['currency']),
            'wallet_address' => $params['wallet_address'],
            'chain' => $params['chain'] ?? 'TRON',
        ]);
    }

    public function verifyCryptoPayment(string $referenceId, ?string $txHash = null): array {
        return $this->requestJson('POST', '/api/v1/crypto/verify-reference', [
            'reference_id' => $referenceId,
            'transaction_hash' => $txHash,
        ]);
    }

    // ============================================
    // PAYPAL — not available: the API answers 404. Kept so existing code does not break.
    // ============================================

    /** @deprecated PayPal is not available; the API answers 404. */
    public function paypalCreateOrder(array $params): array {
        return $this->requestJson('POST', '/api/v1/paypal/create-order', [
            'amount' => $params['amount'],
            'currency' => $params['currency'] ?? 'USD',
            'description' => $params['description'] ?? null,
        ]);
    }

    /** @deprecated PayPal is not available; the API answers 404. */
    public function paypalCaptureOrder(string $orderId): array {
        return $this->requestJson('POST', '/api/v1/paypal/capture-order', ['order_id' => $orderId]);
    }

    /** @deprecated PayPal is not available; the API answers 404. */
    public function paypalRefund(array $params): array {
        return $this->requestJson('POST', '/api/v1/paypal/refund', $params);
    }

    // ============================================
    // PAYMENT LINKS
    // ============================================

    /**
     * Make a payment link. Send the customer to payment_url in the answer, and keep
     * webhook_secret: verifyRedirectSignature() needs it.
     *
     * @param array $params Required: title. Usual: amount, currency (ETB unless set),
     *                      link_type (one_time or reusable), amount_mode,
     *                      selected_account_ids, expires_in_hours (never ends unless
     *                      set), redirect_url, webhook_url, require_payer_phone.
     *                      Every other field of the API is passed on too.
     */
    public function createPaymentLink(array $params): array {
        if (empty($params['title'])) throw new ValidationException('title is required');
        return $this->requestJson('POST', '/api/v1/payment-links/', $this->pick($params, array_keys($params)));
    }

    /** The newest 50, in "links". */
    public function listPaymentLinks(bool $includeArchived = false): array {
        return $this->request('GET', '/api/v1/payment-links/' . ($includeArchived ? '?include_archived=true' : ''));
    }

    /** Read one link by its short code. */
    public function getPaymentLink(string $shortCode): array {
        return $this->request('GET', '/api/v1/payment-links/' . rawurlencode($shortCode));
    }

    /**
     * See if a link is paid: status is "paid". For a link that is used many times, also
     * give the order. An order is paid when status is paid, completed or verified.
     */
    public function getPaymentLinkStatus(string $shortCode, ?string $orderId = null): array {
        if ($orderId !== null && $orderId !== '') {
            return $this->getPaymentLinkOrderStatus($shortCode, $orderId);
        }
        return $this->request('GET', '/api/v1/payment-links/' . rawurlencode($shortCode) . '/status');
    }

    public function getPaymentLinkOrderStatus(string $shortCode, string $orderId): array {
        return $this->request('GET', '/api/v1/payment-links/' . rawurlencode($shortCode) . '/orders/' . rawurlencode($orderId) . '/status');
    }

    /** Takes the link's id, not its short code. */
    public function deletePaymentLink(string $linkId): array {
        return $this->request('DELETE', '/api/v1/payment-links/' . rawurlencode($linkId));
    }

    public function createPromoCode(array $params): array {
        return $this->requestJson('POST', '/api/v1/promo-codes/', $this->promoPayload($params));
    }

    public function listPromoCodes(): array {
        return $this->request('GET', '/api/v1/promo-codes/');
    }

    public function updatePromoCode(string $codeId, array $params): array {
        // Only what you send is changed: no "percent" filled in over a fixed discount.
        $payload = $this->promoPayload($params);
        if (!isset($params['discount_type'])) unset($payload['discount_type']);
        return $this->requestJson('PATCH', '/api/v1/promo-codes/' . rawurlencode($codeId), $payload);
    }

    public function deletePromoCode(string $codeId): array {
        return $this->request('DELETE', '/api/v1/promo-codes/' . rawurlencode($codeId));
    }

    public function validatePromoCode(array $params): array {
        return $this->requestJson('POST', '/api/v1/promo-codes/validate', [
            'code' => $params['code'],
            'amount' => $params['amount'],
            'link_id' => $params['link_id'] ?? null,
            'provider' => $params['provider'] ?? null,
            'customer_identifier' => $params['customer_identifier'] ?? null,
        ]);
    }

    public function redeemPromoCode(array $params): array {
        return $this->requestJson('POST', '/api/v1/promo-codes/redeem', [
            'code' => $params['code'],
            'amount' => $params['amount'],
            'link_id' => $params['link_id'] ?? null,
            'provider' => $params['provider'] ?? null,
            'customer_identifier' => $params['customer_identifier'] ?? null,
            'transaction_id' => $params['transaction_id'],
            'order_id' => $params['order_id'] ?? null,
            'idempotency_key' => $params['idempotency_key'] ?? null,
        ]);
    }

    public function applyPaymentLinkCoupon(string $shortCode, string $code, ?float $amount = null, int $quantity = 1, ?string $provider = null, ?string $customerIdentifier = null): array {
        return $this->requestJson('POST', '/api/v1/payment-links/' . rawurlencode($shortCode) . '/apply-coupon', [
            'code' => $code,
            'amount' => $amount,
            'quantity' => $quantity,
            'provider' => $provider,
            'customer_identifier' => $customerIdentifier,
        ]);
    }

    private function promoPayload(array $params): array {
        return array_filter([
            'code' => $params['code'] ?? null,
            'discount_type' => $params['discount_type'] ?? 'percent',
            'discount_value' => $params['discount_value'] ?? ($params['discount_percent'] ?? null),
            'discount_percent' => $params['discount_percent'] ?? null,
            'max_discount_amount' => $params['max_discount_amount'] ?? null,
            'min_order_amount' => $params['min_order_amount'] ?? null,
            'max_uses' => $params['max_uses'] ?? null,
            'max_uses_per_customer' => $params['max_uses_per_customer'] ?? null,
            'starts_at' => $params['starts_at'] ?? null,
            'expires_at' => $params['expires_at'] ?? null,
            'active' => $params['active'] ?? null,
            'applies_to_link_ids' => $params['applies_to_link_ids'] ?? null,
            'allowed_providers' => $params['allowed_providers'] ?? null,
            'metadata' => $params['metadata'] ?? null,
        ], fn($value) => $value !== null);
    }

    // ============================================
    // WEBHOOKS
    // ============================================

    /** The answer has the secret. It is shown only this one time. Use ['*'] for all events. */
    public function createWebhook(string $url, array $events): array {
        return $this->requestJson('POST', '/api/v1/webhooks', ['url' => $url, 'events' => $events]);
    }

    public function listWebhooks(): array {
        return $this->request('GET', '/api/v1/webhooks');
    }

    /** Send yourself a test message. Both values go in the address. */
    public function testWebhook(string $webhookId, string $eventType = 'payment_link.order.verified'): array {
        return $this->request('POST', '/api/v1/webhooks/test?webhook_id=' . urlencode($webhookId) . '&event_type=' . urlencode($eventType));
    }

    public function getWebhookEvents(): array {
        return $this->request('GET', '/api/v1/webhooks/events');
    }

    public function getWebhookLogs(?string $webhookId = null, ?string $status = null, int $limit = 50): array {
        $query = array_filter([
            'webhook_id' => $webhookId,
            'status' => $status,
            'limit' => $limit,
        ], fn($value) => $value !== null && $value !== '');
        return $this->request('GET', '/api/v1/webhooks/logs?' . http_build_query($query));
    }

    public function deleteWebhook(string $webhookId): array {
        return $this->request('DELETE', '/api/v1/webhooks/' . rawurlencode($webhookId));
    }

    /** Get a new secret. The old one stops at once. */
    public function rotateWebhookSecret(string $webhookId): array {
        return $this->request('POST', '/api/v1/webhooks/' . rawurlencode($webhookId) . '/rotate-secret');
    }

    // ============================================
    // WALLETS
    // ============================================

    /** @deprecated Calls the PayPal API, which is not available; the API answers 404. */
    public function getWalletBalance(): array {
        return $this->request('GET', '/api/v1/paypal/wallet/balance');
    }

    public function convertCurrency(string $from, string $to, float $amount): array {
        throw new ShegerPayException('Currency conversion is private/assisted and is not exposed in the public SDK.');
    }

    // ============================================
    // REFUNDS
    // ============================================

    public function createRefund(string $transactionId, ?float $amount = null, ?string $reason = null): array {
        // Backend contract: POST /api/v1/refunds/request with a RefundRequest
        // body — transaction_id, reason (enum, required), optional
        // reason_details and partial_amount (for partial refunds).
        $payload = [
            'transaction_id' => $transactionId,
            'reason' => $reason ?? 'other',
        ];
        if ($amount !== null) {
            $payload['partial_amount'] = $amount;
        }
        return $this->requestJson('POST', '/api/v1/refunds/request', $payload);
    }

    public function listRefunds(?string $status = null): array {
        $path = '/api/v1/refunds';
        if ($status) $path .= '?status=' . $status;
        return $this->request('GET', $path);
    }

    // ============================================
    // DISPUTES
    // ============================================

    public function listDisputes(?string $status = null): array {
        $path = '/api/v1/disputes';
        if ($status) $path .= '?status=' . $status;
        return $this->request('GET', $path);
    }

    public function respondToDispute(string $disputeId, string $message, ?array $evidenceUrls = null): array {
        return $this->requestJson('POST', "/api/v1/disputes/{$disputeId}/respond", [
            'message' => $message,
            'evidence_urls' => $evidenceUrls,
        ]);
    }

    // ============================================
    // PAYOUTS
    // ============================================

    /** @deprecated Calls the PayPal API, which is not available; the API answers 404. */
    public function requestPayout(float $amount, string $currency, string $method = 'bank_transfer', ?string $destinationId = null): array {
        return $this->requestJson('POST', '/api/v1/paypal/payouts/request', [
            'amount' => $amount,
            'currency' => $currency,
            'recipient_email' => $destinationId,
        ]);
    }

    /** @deprecated Calls the PayPal API, which is not available; the API answers 404. */
    public function listPayouts(?string $status = null): array {
        return $this->request('GET', '/api/v1/paypal/payouts');
    }

    // ============================================
    // INTERNATIONAL
    // ============================================

    public function addWiseAccount(string $email, ?string $label = null): array {
        throw new ShegerPayException('Wise account setup is private/assisted and is not exposed in the public SDK.');
    }

    public function addPayoneerAccount(string $email, ?string $label = null): array {
        throw new ShegerPayException('Payoneer account setup is private/assisted and is not exposed in the public SDK.');
    }

    public function getGmailStatus(): array {
        return $this->request('GET', '/api/v1/international/gmail/status');
    }

    // ============================================
    // 2FA
    // ============================================

    public function setup2FA(): array {
        // POST /api/v1/two-factor/enable takes no request body; it returns the
        // TOTP secret, otpauth:// URI and QR code. Complete setup with verify2FA().
        return $this->requestJson('POST', '/api/v1/two-factor/enable', []);
    }

    public function verify2FA(string $code): array {
        // Completes 2FA setup: POST /api/v1/two-factor/verify-setup {code}.
        return $this->requestJson('POST', '/api/v1/two-factor/verify-setup', ['code' => $code]);
    }

    public function get2FAStatus(): array {
        return $this->request('GET', '/api/v1/two-factor/status');
    }

    public function disable2FA(string $code): array {
        return $this->requestJson('POST', '/api/v1/two-factor/disable', ['code' => $code]);
    }

    // ============================================
    // PASSKEYS
    // ============================================

    public function listPasskeys(): array {
        return $this->request('GET', '/api/v1/passkeys/list');
    }

    public function deletePasskey(string $passkeyId): array {
        return $this->request('DELETE', '/api/v1/passkeys/' . $passkeyId);
    }

    // ============================================
    // TRANSACTIONS & SUBSCRIPTIONS
    // ============================================

    public function listTransactions(array $filters = []): array {
        $query = http_build_query($filters);
        return $this->request('GET', '/api/v1/transactions/history' . ($query ? '?' . $query : ''));
    }

    public function getSubscription(): array {
        return $this->request('GET', '/api/v1/subscriptions/status');
    }

    public function getUsage(): array {
        return $this->request('GET', '/api/v1/analytics/api-usage');
    }

    // ============================================
    // INTERNAL METHODS
    // ============================================

    /** Only the named values, without the empty ones. */
    private function pick(array $params, array $names): array {
        $picked = [];
        foreach ($names as $name) {
            if (isset($params[$name]) && $params[$name] !== '') $picked[$name] = $params[$name];
        }
        return $picked;
    }

    private function request(string $method, string $path, array $data = []): array {
        $body = $method === 'POST' ? http_build_query($data) : null;
        return $this->send($method, $path, $body, 'application/x-www-form-urlencoded');
    }

    private function requestJson(string $method, string $path, array $data): array {
        $body = json_encode($data);
        if ($body === false) throw new ValidationException('Could not write this as JSON: ' . json_last_error_msg());
        return $this->send($method, $path, $body, 'application/json');
    }

    /**
     * @param string|array|null $body Text, or the fields of a multipart form.
     */
    private function send(string $method, string $path, $body = null, ?string $contentType = null): array {
        $headers = [
            'X-API-Key: ' . $this->apiKey,
            'Accept: application/json',
            'User-Agent: ShegerPay-PHP/' . self::VERSION,
        ];
        if ($contentType !== null) $headers[] = 'Content-Type: ' . $contentType;

        $retryAfter = null;
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $this->baseUrl . $path);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $line) use (&$retryAfter): int {
            if (preg_match('/\Aretry-after:\s*([0-9]+)/i', $line, $found)) $retryAfter = (int) $found[1];
            return strlen($line);
        });

        $response = curl_exec($ch);
        if ($response === false) {
            throw new ShegerPayException('No answer from ShegerPay: ' . curl_error($ch));
        }
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $answer = json_decode($response, true);

        if ($statusCode < 200 || $statusCode > 299) {
            throw self::errorFrom($statusCode, is_array($answer) ? $answer : [], $retryAfter);
        }
        if (!is_array($answer) && trim($response) !== '') {
            throw new ShegerPayException('The answer of ShegerPay could not be read', $statusCode);
        }
        return $answer ?? [];
    }

    private static function errorFrom(int $statusCode, array $answer, ?int $retryAfter): ShegerPayException {
        // {error_code, message}, {detail: "..."} or {detail: {error_code, message}}.
        $error = is_array($answer['detail'] ?? null) ? $answer['detail'] + $answer : $answer;
        $code = null;
        foreach (['error_code', 'error'] as $key) {
            if ($code === null && is_string($error[$key] ?? null)) $code = $error[$key];
        }
        $message = $statusCode === 401 ? 'Invalid API key' : 'ShegerPay answered HTTP ' . $statusCode;
        foreach (['message', 'detail', 'error'] as $key) {
            if (is_string($error[$key] ?? null) && $error[$key] !== '') {
                $message = $error[$key];
                break;
            }
        }
        $class = ShegerPayException::class;
        if ($statusCode === 401) $class = AuthenticationException::class;
        if ($statusCode === 400 || $statusCode === 422) $class = ValidationException::class;
        return new $class($message, $statusCode, null, $code, $answer, $retryAfter);
    }

    /**
     * Check that a webhook message is from ShegerPay.
     *
     * Pass the body exactly as it came, and the X-ShegerPay-Signature-V2 header: it also
     * covers the time, so an old message sent again is refused after 5 minutes. The older
     * X-ShegerPay-Signature still works, without that protection.
     *
     * A missing or broken signature answers false.
     *
     * @param string|null $signature
     */
    public static function verifyWebhookSignature(string $payload, $signature, ?string $secret): bool {
        if (!is_string($signature) || $secret === null || $secret === '') return false;
        if (preg_match('/\At=([0-9]{1,12}),v1=([0-9a-f]{64})\z/', $signature, $v2)) {
            if (abs(time() - (int) $v2[1]) > 300) return false;
            $payload = $v2[1] . '.' . $payload;
            $signature = 'sha256=' . $v2[2];
        }
        $expected = 'sha256=' . hash_hmac('sha256', $payload, $secret);
        return hash_equals($expected, $signature);
    }

    /**
     * Verify a signed payment-link redirect (return URL).
     *
     * The backend signs redirects with an HMAC-SHA256 hex digest over
     * "status|short_code|transaction_id|amount_paid|currency" using the
     * payment link's secret, and appends it as the `signature` query param.
     * Pass the redirect query params (e.g. $_GET) exactly as received —
     * the signed values are the raw strings from the query string.
     *
     * @param array  $params    Redirect query params: status, short_code,
     *                          transaction_id, amount_paid, currency.
     * @param string|null $signature Value of the `signature` query param (hex).
     * @param string $secret    The link's webhook_secret, from createPaymentLink().
     * @return bool
     */
    public static function verifyRedirectSignature(array $params, $signature, ?string $secret): bool {
        if (!is_string($signature) || $secret === null || $secret === '') return false;
        $values = [];
        foreach (['status', 'short_code', 'transaction_id', 'amount_paid', 'currency'] as $name) {
            $value = $params[$name] ?? '';
            if (!is_scalar($value)) return false;
            $values[] = (string) $value;
        }
        $expected = hash_hmac('sha256', implode('|', $values), $secret);
        return hash_equals($expected, $signature);
    }
}
