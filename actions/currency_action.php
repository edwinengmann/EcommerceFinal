<?php
require_once __DIR__ . '/../core/currency_helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function currency_action_respond($statusCode, array $response)
{
    http_response_code($statusCode);
    echo json_encode($response, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    currency_action_respond(405, ['error' => 'Use POST to change the selected currency.']);
}

$requestedCurrency = $_POST['currency'] ?? null;
if (!is_string($requestedCurrency)) {
    currency_action_respond(422, ['error' => 'Choose a supported currency.']);
}

$currencyCode = strtoupper(trim($requestedCurrency));
$options = currency_options();
if (!isset($options[$currencyCode])) {
    currency_action_respond(422, ['error' => 'Choose a supported currency.']);
}

$rate = currency_exchange_rate($currencyCode);
if ($rate === null) {
    currency_action_respond(503, ['error' => 'Exchange rates are unavailable. Please try again.']);
}

$_SESSION['inri_currency'] = $currencyCode;
$display = currency_display_config($currencyCode);

currency_action_respond(200, [
    'currency' => $currencyCode,
    'country' => $options[$currencyCode]['country'],
    'symbol' => $options[$currencyCode]['symbol'],
    'rate' => $display['rate'],
    'prefix' => $display['prefix'],
    'suffix' => $display['suffix'],
    'rateStatus' => currency_rate_status($currencyCode),
]);
