<?php
require_once __DIR__ . '/core.php';
if (is_file(__DIR__ . '/paystack_config.php')) {
    require_once __DIR__ . '/paystack_config.php';
}

/**
 * Reads a setting from the server environment first, then from paystack_config.php.
 */
function paystack_setting($name)
{
    $value = getenv($name);
    if (is_string($value) && trim($value) !== '') {
        return trim($value);
    }

    $constant = $name . '_VALUE';
    if (defined($constant) && is_string(constant($constant))) {
        return trim(constant($constant));
    }

    return '';
}

function paystack_secret_key()
{
    $secretKey = paystack_setting('PAYSTACK_SECRET_KEY');
    if ($secretKey === '' || !preg_match('/\Ask_(test|live)_[A-Za-z0-9]+\z/', $secretKey)) {
        throw new RuntimeException('Paystack is not configured.');
    }

    return $secretKey;
}

function paystack_is_test_mode()
{
    return strpos(paystack_setting('PAYSTACK_SECRET_KEY'), 'sk_test_') === 0;
}

function paystack_is_configured()
{
    try {
        paystack_secret_key();
        return true;
    } catch (RuntimeException $exception) {
        return false;
    }
}

function paystack_callback_url()
{
    $callbackUrl = getenv('PAYSTACK_CALLBACK_URL');
    if (is_string($callbackUrl) && trim($callbackUrl) !== '') {
        $callbackUrl = trim($callbackUrl);
        if (
            filter_var($callbackUrl, FILTER_VALIDATE_URL) === false
            || !in_array(strtolower((string) parse_url($callbackUrl, PHP_URL_SCHEME)), ['http', 'https'], true)
        ) {
            throw new RuntimeException('The Paystack callback URL is invalid.');
        }
        if (
            strtolower((string) parse_url($callbackUrl, PHP_URL_SCHEME)) !== 'https'
            && !in_array(strtolower((string) parse_url($callbackUrl, PHP_URL_HOST)), ['localhost', '127.0.0.1'], true)
            && !paystack_is_test_mode()
        ) {
            throw new RuntimeException('Use HTTPS for the Paystack callback URL.');
        }

        return $callbackUrl;
    }

    $baseUrl = paystack_setting('APP_BASE_URL');
    $requestHost = $_SERVER['HTTP_HOST'] ?? '';
    if (is_string($requestHost) && preg_match('/\A(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?\z/i', $requestHost)) {
        // Running on XAMPP: send Paystack back to this machine, not the live server.
        $baseUrl = '';
    }
    if ($baseUrl === '') {
        $host = $requestHost;
        if (
            !is_string($host)
            || !preg_match('/\A(?:localhost|127\.0\.0\.1)(?::[0-9]{1,5})?\z/i', $host)
        ) {
            throw new RuntimeException('Set APP_BASE_URL before accepting Paystack payments.');
        }

        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $baseUrl = $scheme . '://' . $host . rtrim(app_url(), '/');
    }

    $baseUrl = rtrim(trim($baseUrl), '/');
    if (
        filter_var($baseUrl, FILTER_VALIDATE_URL) === false
        || !in_array(strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME)), ['http', 'https'], true)
    ) {
        throw new RuntimeException('The application base URL is invalid.');
    }
    if (
        strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME)) !== 'https'
        && !in_array(strtolower((string) parse_url($baseUrl, PHP_URL_HOST)), ['localhost', '127.0.0.1'], true)
        && !paystack_is_test_mode()
    ) {
        throw new RuntimeException('Use HTTPS for the Paystack callback URL.');
    }

    return $baseUrl . '/actions/paystack_callback_action.php';
}

function paystack_request($secretKey, $method, $path, ?array $payload = null)
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP cURL extension is required for Paystack payments.');
    }

    $curl = curl_init('https://api.paystack.co' . $path);
    if ($curl === false) {
        throw new RuntimeException('Paystack could not be reached.');
    }

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $secretKey,
            'Accept: application/json',
        ],
    ];

    if ($payload !== null) {
        $payloadJson = json_encode($payload);
        if ($payloadJson === false) {
            curl_close($curl);
            throw new RuntimeException('Paystack request data could not be encoded.');
        }
        $options[CURLOPT_POSTFIELDS] = $payloadJson;
        $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
    }

    curl_setopt_array($curl, $options);
    $responseBody = curl_exec($curl);
    $httpStatus = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);

    if ($responseBody === false) {
        error_log('INRI Paystack request failed: ' . $curlError);
        throw new RuntimeException('Paystack could not be reached.');
    }

    $response = json_decode($responseBody, true);
    if (
        $httpStatus < 200
        || $httpStatus >= 300
        || !is_array($response)
        || ($response['status'] ?? false) !== true
        || !isset($response['data'])
        || !is_array($response['data'])
    ) {
        error_log('INRI Paystack request returned HTTP ' . $httpStatus . '.');
        throw new RuntimeException('Paystack could not complete the request.');
    }

    return $response['data'];
}

function paystack_initialize_transaction($secretKey, $email, $amountPesewas, $reference, $callbackUrl, array $metadata)
{
    $data = paystack_request($secretKey, 'POST', '/transaction/initialize', [
        'email' => $email,
        'amount' => (int) $amountPesewas,
        'currency' => 'GHS',
        'reference' => $reference,
        'callback_url' => $callbackUrl,
        'metadata' => $metadata,
    ]);

    if (
        !isset($data['authorization_url'])
        || !is_string($data['authorization_url'])
        || filter_var($data['authorization_url'], FILTER_VALIDATE_URL) === false
        || parse_url($data['authorization_url'], PHP_URL_SCHEME) !== 'https'
        || parse_url($data['authorization_url'], PHP_URL_HOST) !== 'checkout.paystack.com'
        || !isset($data['reference'])
        || !is_string($data['reference'])
        || !hash_equals($reference, $data['reference'])
    ) {
        throw new RuntimeException('Paystack returned an invalid payment link.');
    }

    return $data['authorization_url'];
}

function paystack_verify_transaction($secretKey, $reference)
{
    return paystack_request(
        $secretKey,
        'GET',
        '/transaction/verify/' . rawurlencode($reference)
    );
}

function paystack_mark_order_failed_and_release_stock($connection, $orderId, $reference, $gatewayResponse)
{
    $connection->begin_transaction();
    try {
        $orderLookup = $connection->prepare(
            'SELECT order_status, payment_status FROM inri_orders WHERE order_id = ? FOR UPDATE'
        );
        $orderLookup->bind_param('i', $orderId);
        $orderLookup->execute();
        $orderLookup->bind_result($orderStatus, $orderPaymentStatus);
        $found = $orderLookup->fetch();
        $orderLookup->close();

        if ($found && $orderStatus === 'pending' && $orderPaymentStatus !== 'paid') {
            $failOrder = $connection->prepare(
                "UPDATE inri_orders SET order_status = 'cancelled', payment_status = 'failed'
                WHERE order_id = ? AND order_status = 'pending' AND payment_status <> 'paid'"
            );
            $failOrder->bind_param('i', $orderId);
            $failOrder->execute();
            $shouldReleaseStock = $failOrder->affected_rows === 1;
            $failOrder->close();

            if ($shouldReleaseStock) {
                $details = $connection->prepare(
                    'SELECT product_id, SUM(quantity) FROM inri_orderdetails
                    WHERE order_id = ? AND product_id IS NOT NULL
                    GROUP BY product_id'
                );
                $details->bind_param('i', $orderId);
                $details->execute();
                $details->bind_result($productId, $quantity);
                $stockReleases = [];
                while ($details->fetch()) {
                    $stockReleases[] = [
                        'product_id' => (int) $productId,
                        'quantity' => (int) $quantity,
                    ];
                }
                $details->close();
                $stockUpdate = $connection->prepare(
                    'UPDATE inri_products SET stock_quantity = stock_quantity + ? WHERE product_id = ?'
                );
                foreach ($stockReleases as $release) {
                    $productId = $release['product_id'];
                    $quantity = $release['quantity'];
                    $stockUpdate->bind_param('ii', $quantity, $productId);
                    $stockUpdate->execute();
                }
                $stockUpdate->close();
                // Give back any gift card amount that was held for this order.
                if (function_exists('gift_card_release_for_order')) {
                    gift_card_release_for_order($connection, $orderId);
                }
            }
        }

        $paymentUpdate = $connection->prepare(
            "UPDATE inri_payment SET payment_status = 'failed', gateway_response = ?
            WHERE transaction_reference = ? AND payment_status <> 'successful'"
        );
        $paymentUpdate->bind_param('ss', $gatewayResponse, $reference);
        $paymentUpdate->execute();
        $paymentUpdate->close();
        $connection->commit();
    } catch (mysqli_sql_exception $exception) {
        $connection->rollback();
        throw $exception;
    }
}
