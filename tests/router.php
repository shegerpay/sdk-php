<?php
/**
 * The pretend ShegerPay server for run.php. It writes down each request and
 * answers from the list below. It never talks to the real API.
 */
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$files = [];
foreach ($_FILES as $field => $file) {
    $files[$field] = ['name' => $file['name'], 'type' => $file['type'], 'sha1' => $file['error'] === 0 ? sha1_file($file['tmp_name']) : null];
}
file_put_contents(getenv('REQUEST_LOG'), json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
    'key' => $_SERVER['HTTP_X_API_KEY'] ?? null,
    'agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
    'type' => $_SERVER['CONTENT_TYPE'] ?? null,
    'body' => file_get_contents('php://input'),
    'form' => $_POST,
    'files' => $files,
]));

function answer(int $status, $body): void {
    http_response_code($status);
    header('Content-Type: application/json');
    if ($status !== 204) echo is_string($body) ? $body : json_encode($body);
    exit;
}

$sent = json_decode(file_get_contents('php://input'), true) ?: $_POST;
$number = $sent['transaction_id'] ?? '';
$confirmed = [
    'valid' => true, 'status' => 'verified', 'mode' => 'live', 'provider' => $sent['provider'] ?? 'cbe',
    'transaction_id' => $number ?: 'FT26062K7WMY', 'amount' => 500, 'sender' => 'A**** K*****',
    'receiver' => 'Selam Coffee PLC', 'reference_id' => 'VRF-7K2M9Q-62K7WM', 'saved' => true,
];
if (isset($sent['expected_sender_name'])) $confirmed['sender_name_match'] = true;

// Numbers that make this server answer something else.
if ($number === 'E400') answer(400, ['error' => true, 'error_code' => 'VAL_001', 'message' => 'Something is missing', 'suggestion' => '...']);
if ($number === 'E401') answer(401, ['error_code' => 'AUTH_REQUIRED', 'message' => 'This key is wrong']);
if ($number === 'E402') answer(402, ['detail' => ['error_code' => 'LIMIT', 'message' => 'No checks left']]);
if ($number === 'E403') answer(403, ['error' => 'insufficient_scope', 'required_scope' => 'webhooks:manage']);
if ($number === 'E422') answer(422, ['error_code' => 'VAL_INPUT', 'message' => 'Wrong form', 'fields' => ['body.amount']]);
if ($number === 'E429') { header('Retry-After: 17'); answer(429, ['detail' => 'Too many requests']); }
if ($number === 'E500') answer(500, '<html>broken</html>');
if ($number === 'E307') { header('Location: /elsewhere'); answer(307, ''); }
if ($number === 'NOTJSON') answer(200, '<html>hello</html>');
if ($number === 'SLOW') { sleep(3); answer(200, $confirmed); }
if ($number === 'REFUSED') answer(200, ['valid' => false, 'status' => 'failed', 'reason' => 'Paid to another account', 'wrong_account' => true, 'provider' => 'cbe']);
if ($number === 'AWASH') answer(200, ['valid' => false, 'status' => 'failed', 'reason' => 'Send the link', 'error_code' => 'AWASH_NUMERIC_TXNID_ONLY']);
if ($number === 'NONAME') answer(200, ['sender_name_match' => null] + $confirmed);
if ($number === 'WAIT') answer(202, ['valid' => false, 'status' => 'processing', 'reason' => 'The bank is slow', 'verification_job_id' => 'job_1']);

$link = [
    'id' => 'link_1', 'short_code' => 'q7Hs2mPz9LkT4vXa', 'payment_url' => 'https://pay.shegerpay.com/q7Hs2mPz9LkT4vXa',
    'status' => 'active', 'webhook_secret' => 'whsec_test_secret_for_sdk_checks',
];
$hook = ['id' => 'wh_1', 'url' => 'https://example.com/hook', 'events' => ['*'], 'status' => 'active', 'lastDelivery' => 'Never', 'lastStatus' => null, 'mode' => 'live'];
$secret = ['secret' => 'whsec_test_secret_for_sdk_checks'];
$api = '/api/v1';
$answers = [
    "POST $api/verify" => $confirmed,
    "POST $api/quick-verify" => $confirmed,
    "POST $api/verify-image" => $confirmed,
    "GET $api/verify/jobs/job_1" => ['id' => 'job_1', 'status' => 'completed', 'attempt' => 2, 'max_attempts' => 5, 'final_result' => $confirmed],
    "GET $api/providers" => ['providers' => [['id' => 'cbe', 'name' => 'Commercial Bank of Ethiopia']]],
    "GET $api/transactions/history" => [['external_id' => 'FT26062K7WMY', 'amount' => 500, 'status' => 'verified']],
    "POST $api/payment-links/" => $link,
    "GET $api/payment-links/" => ['links' => [$link]],
    "GET $api/payment-links/q7Hs2mPz9LkT4vXa" => $link,
    "GET $api/payment-links/q7Hs2mPz9LkT4vXa/status" => ['status' => 'paid', 'short_code' => 'q7Hs2mPz9LkT4vXa'],
    "GET $api/payment-links/q7Hs2mPz9LkT4vXa/orders/order_1/status" => ['status' => 'paid', 'order_id' => 'order_1'],
    "DELETE $api/payment-links/link_1" => ['success' => true],
    "PATCH $api/promo-codes/promo_1" => ['id' => 'promo_1'],
    "POST $api/webhooks" => $hook + $secret,
    "GET $api/webhooks" => [$hook],
    "POST $api/webhooks/test" => ['success' => true, 'status' => 'queued'],
    "POST $api/webhooks/wh_1/rotate-secret" => $hook + $secret,
    "DELETE $api/webhooks/wh_1" => ['success' => true],
];
if ("$_SERVER[REQUEST_METHOD] $path" === "DELETE $api/promo-codes/promo_1") answer(204, '');
$found = $answers["$_SERVER[REQUEST_METHOD] $path"] ?? null;
answer($found === null ? 404 : 200, $found ?? ['error_code' => 'NOT_FOUND', 'message' => 'Not here']);
