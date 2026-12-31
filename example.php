<?php
/**
 * ShegerPay for PHP: examples.
 *
 *   SHEGERPAY_KEY=sk_test_YOUR_KEY php php_example.php
 *
 * With a test key no bank is asked. Webhooks need a key with the webhook right.
 */

require_once is_file(__DIR__ . '/ShegerPay.php') ? __DIR__ . '/ShegerPay.php' : __DIR__ . '/../php/ShegerPay.php';

use ShegerPay\ShegerPay;
use ShegerPay\ShegerPayException;

$sheger = new ShegerPay(getenv('SHEGERPAY_KEY') ?: 'sk_test_YOUR_KEY');

try {
    // 1. Check a receipt by its number. Always send the amount.
    $result = $sheger->verify([
        'provider' => 'cbe',
        'transaction_id' => 'FT26062K7WMY',
        'amount' => 500,
    ]);
    echo $result->valid ? "Paid. Reference: {$result->referenceId}\n" : "Not confirmed: {$result->reason}\n";

    // 2. Refuse a receipt that another person paid.
    $result = $sheger->verify([
        'provider' => 'telebirr',
        'transaction_id' => 'DHQ56AE0I7',
        'amount' => 500,
        'expected_sender_name' => 'Abebe Kebede',
    ]);
    echo $result->valid ? "Paid\n" : "Not confirmed: {$result->reason}\n";

    // 3. Check a picture. We find the bank and the number.
    if (is_file('receipt.jpg')) {
        $result = $sheger->verifyImage(['screenshot' => 'receipt.jpg', 'amount' => 500]);
        echo $result->valid ? "Paid\n" : "Not confirmed: {$result->reason}\n";
    }

    // 4. You do not know the bank. Use a live key for this one.
    if (strpos((string) getenv('SHEGERPAY_KEY'), 'sk_live_') === 0) {
        $result = $sheger->quickVerify('FT26062K7WMY', 500);
        if ($result->verificationJobId !== null) {
            $job = $sheger->getVerificationJob($result->verificationJobId);
            echo "Waiting: {$job['status']}\n";
        }
    }

    // 5. Make a payment link, ask for its status, delete it by its id.
    $link = $sheger->createPaymentLink(['title' => 'Order 42', 'amount' => 1500, 'currency' => 'ETB']);
    echo "Send the customer to {$link['payment_url']}\n";
    echo "Status: {$sheger->getPaymentLinkStatus($link['short_code'])['status']}\n";
    foreach ($sheger->listPaymentLinks()['links'] as $one) {
        echo "{$one['id']} {$one['payment_url']}\n";
    }
    $sheger->deletePaymentLink($link['id']);

    // 6. Add a webhook. Its secret is shown only this one time.
    $webhook = $sheger->createWebhook('https://example.com/shegerpay', ['payment.verified', 'payment.failed']);
    $secret = $webhook['secret'];
    $sheger->testWebhook($webhook['id'], 'payment.verified');
    $sheger->deleteWebhook($webhook['id']);

    // 7. Your last 10 transactions.
    foreach ($sheger->getHistory(10) as $row) {
        echo "{$row['external_id']} {$row['amount']} {$row['status']}\n";
    }
} catch (ShegerPayException $e) {
    echo "Error {$e->getStatusCode()} {$e->getErrorCode()}: {$e->getMessage()}\n";
}

/**
 * 8. For the address that takes your webhooks: the message, or null when it is not from us.
 * Call it with file_get_contents('php://input') and $_SERVER['HTTP_X_SHEGERPAY_SIGNATURE_V2'] ?? null.
 */
function read_shegerpay_message(string $rawBody, ?string $signature, string $secret): ?array
{
    if (!ShegerPay::verifyWebhookSignature($rawBody, $signature, $secret)) {
        return null;
    }
    // Skip a message whose "id" you already had: the same one can come twice.
    return json_decode($rawBody, true);
}
