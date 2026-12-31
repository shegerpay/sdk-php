<?php
/**
 * Tests of the PHP SDK. No framework and no real API: php tests/run.php
 */
error_reporting(E_ALL);
set_error_handler(function ($level, $text, $file, $line) {
    if (!(error_reporting() & $level)) return false; // silenced with @
    throw new ErrorException($text, 0, $level, $file, $line);
});
require __DIR__ . '/../ShegerPay.php';

use ShegerPay\AuthenticationException;
use ShegerPay\ShegerPay;
use ShegerPay\ShegerPayException;
use ShegerPay\ValidationException;

$passed = 0;
$failed = 0;
function same(string $what, $expected, $got): void {
    global $passed, $failed;
    if ($expected === $got) { $passed++; return; }
    $failed++;
    echo "FAIL  $what\n      expected " . var_export($expected, true) . "\n      got      " . var_export($got, true) . "\n";
}
function thrown(callable $call): ?Throwable {
    try { $call(); } catch (Throwable $e) { return $e; }
    return null;
}

// ---- Signatures, with the values every ShegerPay SDK shares ----
$secret = 'whsec_test_secret_for_sdk_checks';
$body = '{"event":"payment.verified","id":"9f2c4b7a1e3d5c80","timestamp":"2026-12-29T10:30:00Z","data":{"provider":"cbe","external_id":"FT26062K7WMY","amount":500,"status":"verified","mode":"live"}}';
$old = 'sha256=998ed8d9cf3266477260c365c89baa4dec453391e91f61387d201f3035881c39';
$v1 = 'edce8f90c63e8541eff141bd109eeb5a8dd13a1b0e9645218f9f3f927e59a365';
$sign = function (int $time) use ($body, $secret): string {
    return "t=$time,v1=" . hash_hmac('sha256', "$time.$body", $secret);
};
$check = function ($signature, ?string $text = null, ?string $with = null) use ($body, $secret): bool {
    return ShegerPay::verifyWebhookSignature($text ?? $body, $signature, $with ?? $secret);
};
same('old header', true, $check($old));
same('old header, changed body', false, $check($old, $body . ' '));
same('shared v2 is too old', false, $check("t=1798540200,v1=$v1"));
same('shared v1 is what we compute', "t=1798540200,v1=$v1", $sign(1798540200));
same('v2 now', true, $check($sign(time())));
same('v2 now, changed body', false, $check($sign(time()), $body . ' '));
same('v2 now, other secret', false, $check($sign(time()), null, 'whsec_other'));
same('v2 4 minutes old', true, $check($sign(time() - 240)));
same('v2 6 minutes old', false, $check($sign(time() - 360)));
same('v2 6 minutes ahead', false, $check($sign(time() + 360)));
same('v2 with a changed time', false, $check('t=' . time() . ",v1=$v1"));
foreach (['', null, 'x', 'sha256=', "sha256=$v1", 't=,v1=', 't=abc,v1=' . $v1, "v1=$v1", 't=' . time(), ['a']] as $broken) {
    same('broken signature ' . json_encode($broken), false, $check($broken));
}
same('empty secret', false, $check('sha256=' . hash_hmac('sha256', $body, ''), null, ''));

$return = ['status' => 'paid', 'short_code' => 'q7Hs2mPz9LkT4vXa', 'transaction_id' => 'DHQ56AE0I7', 'amount_paid' => '1500.0', 'currency' => 'ETB'];
$sig = '2289e0429d45940649024eca5e5bc71db7950a541418ba560f5ffbc64bf140fb';
same('return address', true, ShegerPay::verifyRedirectSignature($return, $sig, $secret));
same('return address, changed amount', false, ShegerPay::verifyRedirectSignature(['amount_paid' => '1.0'] + $return, $sig, $secret));
same('return address, no signature', false, ShegerPay::verifyRedirectSignature($return, null, $secret));
same('return address, a list as value', false, ShegerPay::verifyRedirectSignature(['status' => ['paid']] + $return, $sig, $secret));
same('return address, empty secret', false, ShegerPay::verifyRedirectSignature([], hash_hmac('sha256', '||||', ''), ''));

// ---- The pretend server ----
$log = tempnam(sys_get_temp_dir(), 'sheger');
$free = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($free, false);
fclose($free);
$server = proc_open(
    [PHP_BINARY, '-S', $address, __DIR__ . '/router.php'],
    [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
    $pipes, null, ['REQUEST_LOG' => $log] + getenv()
);
register_shutdown_function(function () use ($server, $log) { proc_terminate($server); @unlink($log); });
for ($i = 0; $i < 100 && !($up = @fsockopen('127.0.0.1', (int) substr(strrchr($address, ':'), 1))); $i++) usleep(50000);
if (!$up) { echo "The pretend server did not start\n"; exit(1); }
fclose($up);

$client = new ShegerPay('sk_test_EXAMPLE', ['base_url' => "http://$address"]);
$last = function () use ($log): array { return json_decode(file_get_contents($log), true); };
/** Checks method and address, then the JSON body when one is given. */
$asked = function (string $request, ?array $json = null) use ($last): void {
    $got = $last();
    same("request $request", $request, "$got[method] $got[uri]");
    if ($json !== null) {
        same("$request is JSON", 'application/json', $got['type']);
        same("$request body", $json, json_decode($got['body'], true));
    }
};

// ---- Checking a receipt ----
$result = $client->verify(['provider' => 'cbe', 'transaction_id' => 'FT26062K7WMY', 'amount' => 500]);
$asked('POST /api/v1/verify', ['provider' => 'cbe', 'transaction_id' => 'FT26062K7WMY', 'amount' => 500]);
same('key', 'sk_test_EXAMPLE', $last()['key']);
same('user agent', 'ShegerPay-PHP/2.4.0', $last()['agent']);
same('result', [true, 'verified', 'cbe', 'FT26062K7WMY', 500.0, 'live', 'VRF-7K2M9Q-62K7WM', null, null, null, false, 'Selam Coffee PLC'], [
    $result->valid, $result->status, $result->provider, $result->transactionId, $result->amount, $result->mode,
    $result->referenceId, $result->senderNameMatch, $result->reason, $result->errorCode, $result->wrongAccount, $result->raw['receiver'],
]);

$all = [
    'provider' => 'cbebirr', 'transaction_id' => 'DHQ56AE0I7', 'amount' => 1500, 'sender_account' => '1000', 'phone_number' => '+251900000000',
    'expected_sender_name' => 'Abebe Kebede', 'merchant_name' => 'Selam Coffee PLC', 'lookup_only' => true,
];
same('name match', true, $client->verify($all)->senderNameMatch);
$asked('POST /api/v1/verify', $all);
same('no name from the bank', null, $client->verify(['provider' => 'cbe', 'transaction_id' => 'NONAME'])->senderNameMatch);

$client->verify(['transaction_id' => 'https://cs.bankofabyssinia.com/slip/?trx=FT26062K7WMY']);
same('BOA link needs no provider', 'boa', json_decode($last()['body'], true)['provider']);

$refused = $client->verify(['provider' => 'cbe', 'transaction_id' => 'REFUSED', 'amount' => 500]);
same('refused is an answer, not an error', [false, 'failed', 'Paid to another account', true], [$refused->valid, $refused->status, $refused->reason, $refused->wrongAccount]);
same('bank error code', 'AWASH_NUMERIC_TXNID_ONLY', $client->verify(['provider' => 'awash', 'transaction_id' => 'AWASH'])->errorCode);

$client->quickVerify('FT26062K7WMY', 500);
$asked('POST /api/v1/quick-verify', ['transaction_id' => 'FT26062K7WMY', 'amount' => 500]);
$quick = ['transaction_id' => 'DHQ56AE0I7', 'amount' => 500, 'expected_provider' => 'telebirr', 'sender_account' => '1000', 'expected_sender_name' => 'Abebe'];
$client->quickVerify('DHQ56AE0I7', 500, 'telebirr', '1000', 'Abebe');
$asked('POST /api/v1/quick-verify', $quick);
$client->quickVerify('DHQ56AE0I7', 500, ['expected_provider' => 'telebirr', 'sender_account' => '1000', 'expected_sender_name' => 'Abebe']);
$asked('POST /api/v1/quick-verify', $quick);
$waiting = $client->quickVerify('WAIT', 500);
same('waiting', [false, 'processing', 'job_1'], [$waiting->valid, $waiting->status, $waiting->verificationJobId]);
same('job', true, $client->getVerificationJob('job_1')['final_result']['valid']);
$asked('GET /api/v1/verify/jobs/job_1');
same('providers', 'cbe', $client->getProviders()['providers'][0]['id']);
$asked('GET /api/v1/providers');
same('history', 'FT26062K7WMY', $client->getHistory(10)[0]['external_id']);
$asked('GET /api/v1/transactions/history?limit=10');

// ---- With a picture ----
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$picture = tempnam(sys_get_temp_dir(), 'sheger');
file_put_contents($picture, $png);
$sent = ['screenshot' => ['name' => 'receipt.png', 'type' => 'image/png', 'sha1' => sha1($png)]];
same('picture', true, $client->verifyImage([
    'screenshot' => $picture, 'amount' => 500, 'provider' => 'cbe', 'sender_account' => '1000',
    'expected_sender_name' => 'Abebe', 'merchant_name' => 'Selam Coffee PLC', 'lookup_only' => false,
])->valid);
$asked('POST /api/v1/verify-image');
same('picture is a form', 0, strpos($last()['type'], 'multipart/form-data; boundary='));
same('picture file', $sent, $last()['files']);
same('picture fields', [
    'amount' => '500', 'provider' => 'cbe', 'merchant_name' => 'Selam Coffee PLC', 'sender_account' => '1000',
    'expected_sender_name' => 'Abebe', 'lookup_only' => 'false',
], $last()['form']);
$before = glob(sys_get_temp_dir() . '/shegerpay*');
$client->verifyImage(['screenshot_bytes' => $png, 'amount' => 500]);
same('picture as bytes', $sent, $last()['files']);
same('no temporary file stays', $before, glob(sys_get_temp_dir() . '/shegerpay*'));
unlink($picture);
same('no picture', ValidationException::class, get_class(thrown(function () use ($client) { $client->verifyImage([]); })));
same('picture is gone', ValidationException::class, get_class(thrown(function () use ($client, $picture) { $client->verifyImage(['screenshot' => $picture]); })));

// ---- Payment links ----
$link = $client->createPaymentLink(['title' => 'Order 42', 'amount' => 1500, 'currency' => 'ETB', 'description' => null, 'require_payer_phone' => true]);
$asked('POST /api/v1/payment-links/', ['title' => 'Order 42', 'amount' => 1500, 'currency' => 'ETB', 'require_payer_phone' => true]);
same('payment_url', 'https://pay.shegerpay.com/q7Hs2mPz9LkT4vXa', $link['payment_url']);
same('links', 'link_1', $client->listPaymentLinks()['links'][0]['id']);
$asked('GET /api/v1/payment-links/');
$client->listPaymentLinks(true);
$asked('GET /api/v1/payment-links/?include_archived=true');
$client->getPaymentLink('q7Hs2mPz9LkT4vXa');
$asked('GET /api/v1/payment-links/q7Hs2mPz9LkT4vXa');
same('link status', 'paid', $client->getPaymentLinkStatus('q7Hs2mPz9LkT4vXa')['status']);
$asked('GET /api/v1/payment-links/q7Hs2mPz9LkT4vXa/status');
$client->getPaymentLinkStatus('q7Hs2mPz9LkT4vXa', 'order_1');
$asked('GET /api/v1/payment-links/q7Hs2mPz9LkT4vXa/orders/order_1/status');
$client->deletePaymentLink('link_1');
$asked('DELETE /api/v1/payment-links/link_1');
$client->updatePromoCode('promo_1', ['active' => false]);
$asked('PATCH /api/v1/promo-codes/promo_1', ['active' => false]);
same('204 is an empty answer', [], $client->deletePromoCode('promo_1'));

// ---- Webhooks ----
same('webhook secret', $secret, $client->createWebhook('https://example.com/hook', ['*'])['secret']);
$asked('POST /api/v1/webhooks', ['url' => 'https://example.com/hook', 'events' => ['*']]);
same('webhooks', 'wh_1', $client->listWebhooks()[0]['id']);
$asked('GET /api/v1/webhooks');
$client->testWebhook('wh_1', 'link.paid');
$asked('POST /api/v1/webhooks/test?webhook_id=wh_1&event_type=link.paid');
same('new secret', $secret, $client->rotateWebhookSecret('wh_1')['secret']);
$asked('POST /api/v1/webhooks/wh_1/rotate-secret');
$client->deleteWebhook('wh_1');
$asked('DELETE /api/v1/webhooks/wh_1');

// ---- Errors ----
$errors = [
    'E400' => [ValidationException::class, 400, 'VAL_001', 'Something is missing', null],
    'E401' => [AuthenticationException::class, 401, 'AUTH_REQUIRED', 'This key is wrong', null],
    'E402' => [ShegerPayException::class, 402, 'LIMIT', 'No checks left', null],
    'E403' => [ShegerPayException::class, 403, 'insufficient_scope', 'insufficient_scope', null],
    'E422' => [ValidationException::class, 422, 'VAL_INPUT', 'Wrong form', null],
    'E429' => [ShegerPayException::class, 429, null, 'Too many requests', 17],
    'E500' => [ShegerPayException::class, 500, null, 'ShegerPay answered HTTP 500', null],
    'E307' => [ShegerPayException::class, 307, null, 'ShegerPay answered HTTP 307', null],
    'NOTJSON' => [ShegerPayException::class, 200, null, 'The answer of ShegerPay could not be read', null],
];
foreach ($errors as $number => $expected) {
    $e = thrown(function () use ($client, $number) { $client->verify(['provider' => 'cbe', 'transaction_id' => $number]); });
    same("error $number", $expected, $e instanceof ShegerPayException
        ? [get_class($e), $e->getStatusCode(), $e->getErrorCode(), $e->getMessage(), $e->getRetryAfter()] : $e);
}
$e = thrown(function () use ($client) { $client->getVerificationJob('no/such job'); });
same('404', [404, 'NOT_FOUND', 'NOT_FOUND'], [$e->getStatusCode(), $e->getErrorCode(), $e->getResponse()['error_code']]);
same('path is encoded', '/api/v1/verify/jobs/no%2Fsuch%20job', $last()['uri']);
foreach ([[], ['transaction_id' => 'FT26062K7WMY']] as $missing) {
    same('missing field', ValidationException::class, get_class(thrown(function () use ($client, $missing) { $client->verify($missing); })));
}
foreach (['', 'pk_live_x'] as $key) {
    same('bad key', AuthenticationException::class, get_class(thrown(function () use ($key) { new ShegerPay($key); })));
}
$quickClient = new ShegerPay('sk_test_EXAMPLE', ['base_url' => "http://$address", 'timeout' => 1]);
$e = thrown(function () use ($quickClient) { $quickClient->verify(['provider' => 'cbe', 'transaction_id' => 'SLOW']); });
same('time is up', [ShegerPayException::class, 0], [get_class($e), $e->getCode()]);
$timeout = new ReflectionProperty(ShegerPay::class, 'timeout');
if (PHP_VERSION_ID < 80100) $timeout->setAccessible(true);
same('60 seconds unless set', 60, $timeout->getValue($client));

echo "PHP " . PHP_VERSION . ": $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
