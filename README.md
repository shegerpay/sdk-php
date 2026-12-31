# ShegerPay for PHP

<p align="center"><img src="logo.png" alt="ShegerPay" width="160" /></p>

Check if the money on an Ethiopian bank or Telebirr receipt really came, from your PHP server.

Version 2.4.0. Full guide: https://shegerpay.com/docs

## Install

You need PHP 7.4 or newer with the `curl` and `json` extensions.

With Composer, tell it where the package is in your `composer.json`:

```json
{
  "repositories": [
    { "type": "vcs", "url": "https://github.com/shegerpay/sdk-php" }
  ]
}
```

Then:

```bash
composer require shegerpay/shegerpay-php:^2.4
```

Without Composer, copy `ShegerPay.php` into your project and load it:

```php
require_once 'ShegerPay.php';
```

## Check a receipt

Make a key on the API keys page of your dashboard. Keep it on your server: never put it in a web page or an app.

```php
use ShegerPay\ShegerPay;

$sheger = new ShegerPay(getenv('SHEGERPAY_KEY'));

$result = $sheger->verify([
    'provider' => 'cbe',
    'transaction_id' => 'FT26062K7WMY',
    'amount' => 500,
]);

if ($result->valid) {
    echo 'Paid. Reference: ' . $result->referenceId;
} else {
    echo 'Not confirmed: ' . $result->reason;
}
```

Always send the `amount`. Without it, a smaller payment also passes.

`verify` also takes `sender_account`, `phone_number`, `expected_sender_name`, `merchant_name` and `lookup_only`. With `lookup_only` set to `true` nothing is saved, and the receipt can still be used later.

## Read the answer

Look at `valid` first. A refused receipt is a normal answer, not an error.

| `status` | What to do |
|---|---|
| `verified` | The money came. Deliver. |
| `failed` | Do not deliver. `reason` says why. `wrongAccount` is `true` when it was paid to somebody else. |
| `already_verified` | This receipt was used before. Do not deliver a second time. |
| `service_unavailable` | The bank did not answer. The receipt can still be good: keep the order waiting and ask again. |
| `pending_email_verification` | Still waiting. Ask again later. |
| `processing` | Only from `quickVerify`. Ask for the job later. |

The result has `valid`, `status`, `provider`, `transactionId`, `amount`, `referenceId`, `senderNameMatch`, `reason`, `mode`, `errorCode`, `wrongAccount` and `verificationJobId`. The whole answer is in `raw`. Save `referenceId` with the order: with it we can find the check.

## With a picture

A screenshot, a photo or a PDF of the receipt, up to 12 MB. We find the bank and the number.

```php
$result = $sheger->verifyImage([
    'screenshot' => 'receipt.jpg',
    'amount' => 500,
]);

echo $result->valid ? 'Paid' : 'Not confirmed: ' . $result->reason;
```

If you have the picture in memory, send `screenshot_bytes` instead of `screenshot`:

```php
$result = $sheger->verifyImage([
    'screenshot_bytes' => file_get_contents('receipt.jpg'),
    'amount' => 500,
]);
```

## When you do not know the bank

```php
$result = $sheger->quickVerify('FT26062K7WMY', 500);

if ($result->verificationJobId !== null) {
    // It takes long. Save this id and ask again later.
    $job = $sheger->getVerificationJob($result->verificationJobId);
    echo $job['status'];
}
```

We do not try Telebirr by ourselves, so say it when you can guess it:

```php
$result = $sheger->quickVerify('DHQ56AE0I7', 500, ['expected_provider' => 'telebirr']);
```

The array also takes `sender_account` and `expected_sender_name`. With a test key `quickVerify` asks no bank either: it follows the same test rules as `verify`.

`$sheger->getProviders()` lists the banks.

## Who paid?

Send the payer's name to refuse a receipt that another person paid. A first name is enough.

```php
$result = $sheger->verify([
    'provider' => 'telebirr',
    'transaction_id' => 'DHQ56AE0I7',
    'amount' => 500,
    'expected_sender_name' => 'Abebe Kebede',
]);

if ($result->valid && $result->senderNameMatch === null) {
    echo 'Paid, but the bank gave no name.';
}
```

## Payment links

```php
$link = $sheger->createPaymentLink([
    'title' => 'Order 42',
    'amount' => 1500,
    'currency' => 'ETB',
    'redirect_url' => 'https://example.com/thanks',
]);

// Send the customer here. Save short_code, id and webhook_secret with the order.
echo $link['payment_url'];

$answer = $sheger->getPaymentLinkStatus($link['short_code']);
if ($answer['status'] === 'paid') {
    echo 'Paid';
}
```

A link works for one payment and never ends, unless you send `link_type` as `reusable` or set `expires_in_hours`. For one order on a reusable link: `getPaymentLinkStatus($shortCode, $orderId)`. An order is paid when its `status` is `paid`, `completed` or `verified`.

`listPaymentLinks()` gives your newest 50 links in `links`, `getPaymentLink($shortCode)` reads one, and `deletePaymentLink($link['id'])` deletes one. Delete takes the `id`, not the short code.

When the customer comes back to your `redirect_url`, check that nobody changed the address:

```php
$linkSecret = getenv('LINK_SECRET'); // the webhook_secret you saved with the order

if (ShegerPay::verifyRedirectSignature($_GET, $_GET['signature'] ?? null, $linkSecret)) {
    echo 'Thank you';
}
```

## Webhooks

We send your server a message when something happens. The key needs the webhook right: tick it under More options when you make the key.

```php
$webhook = $sheger->createWebhook('https://example.com/shegerpay', ['payment.verified', 'link.paid']);

// Save it now. It is shown only this one time.
$secret = $webhook['secret'];

$sheger->testWebhook($webhook['id'], 'payment.verified');
```

At that address, check the signature with the body exactly as it came:

```php
use ShegerPay\ShegerPay;

$body = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_SHEGERPAY_SIGNATURE_V2'] ?? null;

if (!ShegerPay::verifyWebhookSignature($body, $signature, getenv('SHEGERPAY_WEBHOOK_SECRET'))) {
    http_response_code(400);
    exit;
}

$message = json_decode($body, true);

// The same message can come twice. Skip it when you already had its id.
// Here the ids are files; in your shop, use your database.
$seen = sys_get_temp_dir() . '/shegerpay-' . hash('sha256', $message['id']);
if (!file_exists($seen)) {
    touch($seen);
    if ($message['event'] === 'payment.verified') {
        $number = $message['data']['external_id'] ?? $message['data']['transaction_id'];
        error_log('Paid: ' . $number);
    }
}

http_response_code(200);
```

A message older than 5 minutes is refused. `listWebhooks()`, `rotateWebhookSecret($id)` and `deleteWebhook($id)` do the rest. After `rotateWebhookSecret` the old secret stops at once.

## Errors

When the check could not even start, you get an exception.

```php
use ShegerPay\ShegerPayException;

try {
    $result = $sheger->verify([
        'provider' => 'cbe',
        'transaction_id' => 'FT26062K7WMY',
        'amount' => 500,
    ]);
} catch (ShegerPayException $e) {
    error_log($e->getStatusCode() . ' ' . $e->getErrorCode() . ' ' . $e->getMessage());
}
```

| `getStatusCode()` | Why |
|---|---|
| 0 | No answer came: no network, or the time was up. Also when something is missing before we send. |
| 400, 422 | Something is missing or written wrong. This is a `ValidationException`. |
| 401 | The key is missing, wrong or removed. This is an `AuthenticationException`. |
| 402 | Your plan has no checks or links left. |
| 403 | This key may not do this, or not from this server. |
| 413 | The picture is bigger than 12 MB. |
| 429 | Too many requests. Wait `getRetryAfter()` seconds. |
| 503 | We cannot read pictures right now. Try again, or send the number. |

Use the number and `getErrorCode()` in your code, not the words. `getResponse()` has the whole answer.

A request stops after 60 seconds. To change that:

```php
$sheger = new ShegerPay(getenv('SHEGERPAY_KEY'), ['timeout' => 30]);
```

## Test keys

With a key that starts with `sk_test_` no bank is asked and no check is used. The number decides the answer of `verify`:

| Number | Answer |
|---|---|
| `ABC123`, or any other | Confirmed |
| `FAIL123`, with FAIL in it | Refused |
| `PENDING123`, with PENDING in it | Waiting: `status` is `pending` |

Before you go live, add your bank accounts in the dashboard. Only then do we look if the money came to you, and not to someone else.

## What each bank needs

| Bank | `provider` | What to send as `transaction_id` |
|---|---|---|
| CBE | `cbe` | The number (`FT...`) or the receipt link from the SMS. For the number alone, first add your CBE account in the dashboard. |
| Telebirr | `telebirr` | The transaction number, 8 to 12 letters and numbers. |
| Bank of Abyssinia | `boa` | The number (`FT...`) or the receipt link. Always also `sender_account`, the payer's account number. |
| Awash | `awash` | The whole receipt link from the SMS. The number alone is refused. |
| CBE Birr | `cbebirr` | The receipt link, or the number together with the payer's `phone_number`. |
| eBirr Kaafi | `ebirr_kaafi` | The whole receipt link from the SMS. The number alone is refused. |
| eBirr Coop | `ebirr_coop` | The whole receipt link from the SMS. The number alone is refused. |

## Help

- Guide: https://shegerpay.com/docs
- Email: support@shegerpay.com
- Telegram: https://t.me/shegerpay_0

MIT license.
