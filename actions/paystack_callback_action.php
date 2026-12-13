<?php
require_once __DIR__ . '/../core/cart_helpers.php';
require_once __DIR__ . '/../core/paystack_helpers.php';
require_once __DIR__ . '/../core/tracking_helpers.php';
require_once __DIR__ . '/../core/gift_card_helpers.php';

$referenceInput = $_GET['reference'] ?? ($_GET['trxref'] ?? '');
$reference = is_string($referenceInput) ? trim($referenceInput) : '';
if ($reference === '' || strlen($reference) > 191 || !preg_match('/\A[A-Za-z0-9._-]+\z/', $reference)) {
    $_SESSION['payment_failure'] = 'We could not identify this payment. Please contact us if you were charged.';
    redirect(app_url('views/payment_failed.php'));
}

$connection = null;
try {
    $connection = (new Database())->getConnection();
    $paymentLookup = $connection->prepare(
        'SELECT p.payment_id, p.order_id, p.amount, p.currency, p.payment_status,
            o.order_number, o.customer_id, o.order_status, o.payment_status
        FROM inri_payment p
        INNER JOIN inri_orders o ON o.order_id = p.order_id
        WHERE p.transaction_reference = ?
        LIMIT 1'
    );
    $paymentLookup->bind_param('s', $reference);
    $paymentLookup->execute();
    $paymentLookup->bind_result(
        $paymentId,
        $orderId,
        $amount,
        $currency,
        $paymentStatus,
        $orderNumber,
        $customerId,
        $orderStatus,
        $orderPaymentStatus
    );
    $found = $paymentLookup->fetch();
    $paymentLookup->close();
    if (!$found) {
        throw new RuntimeException('The payment reference was not found.');
    }

    if ($paymentStatus !== 'successful' && $orderPaymentStatus !== 'paid') {
        $secretKey = paystack_secret_key();
        $verification = paystack_verify_transaction($secretKey, $reference);
        $verifiedReference = $verification['reference'] ?? '';
        $verifiedAmount = $verification['amount'] ?? null;
        $verifiedCurrency = $verification['currency'] ?? '';
        if (
            !is_string($verifiedReference)
            || !hash_equals($reference, $verifiedReference)
            || !is_numeric($verifiedAmount)
            || (int) $verifiedAmount !== (int) round((float) $amount * 100)
            || !is_string($verifiedCurrency)
            || $verifiedCurrency !== $currency
        ) {
            error_log('INRI Paystack verification did not match local order ' . $orderNumber . '.');
            throw new RuntimeException('The payment details could not be verified.');
        }

        $gatewayResponse = json_encode([
            'status' => $verification['status'] ?? '',
            'gateway_response' => $verification['gateway_response'] ?? '',
            'transaction_id' => $verification['id'] ?? null,
        ]);
        if ($gatewayResponse === false) {
            $gatewayResponse = '{"status":"verification_response_unavailable"}';
        }

        $verifiedStatus = isset($verification['status']) && is_string($verification['status'])
            ? $verification['status']
            : '';
        if ($verifiedStatus !== 'success' && in_array($verifiedStatus, ['failed', 'abandoned', 'reversed'], true)) {
            paystack_mark_order_failed_and_release_stock(
                $connection,
                (int) $orderId,
                $reference,
                $gatewayResponse
            );
            $_SESSION['payment_failure'] = 'Payment was not completed. Your bag is still available; please try again.';
            unset($_SESSION['inri_pending_payment']);
            $connection->close();
            redirect(app_url('views/payment_failed.php'));
        }
        if ($verifiedStatus !== 'success') {
            throw new RuntimeException('The payment is still processing.');
        }

        if ($orderStatus !== 'pending' || $orderPaymentStatus === 'failed') {
            error_log('INRI Paystack reported success for a non-pending order ' . $orderNumber . '.');
            throw new RuntimeException('The order is no longer available for payment confirmation.');
        }

        $channel = isset($verification['channel']) && is_string($verification['channel'])
            ? substr($verification['channel'], 0, 50)
            : null;
        $connection->begin_transaction();
        try {
            $paymentUpdate = $connection->prepare(
                "UPDATE inri_payment
                SET payment_status = 'successful', payment_channel = ?, gateway_response = ?, paid_at = NOW()
                WHERE payment_id = ? AND order_id = ? AND payment_status <> 'successful'"
            );
            $paymentId = (int) $paymentId;
            $paymentUpdate->bind_param('ssii', $channel, $gatewayResponse, $paymentId, $orderId);
            $paymentUpdate->execute();
            $paymentUpdate->close();

            $orderUpdate = $connection->prepare(
                "UPDATE inri_orders
                SET payment_status = 'paid', order_status = 'processing'
                WHERE order_id = ? AND order_status = 'pending' AND payment_status <> 'paid'"
            );
            $orderId = (int) $orderId;
            $orderUpdate->bind_param('i', $orderId);
            $orderUpdate->execute();
            $orderUpdated = $orderUpdate->affected_rows === 1;
            $orderUpdate->close();
            if (!$orderUpdated) {
                throw new RuntimeException('The order could not be marked as paid.');
            }
            // Any gift card amount held for this order is now spent for good.
            gift_card_complete_for_order($connection, $orderId);
            $connection->commit();
        } catch (mysqli_sql_exception $exception) {
            $connection->rollback();
            throw $exception;
        } catch (RuntimeException $exception) {
            $connection->rollback();
            throw $exception;
        }

        // Tracking number, "Payment confirmed" step and the confirmation email.
        tracking_on_payment_confirmed($connection, (int) $orderId);

        try {
            paystack_remove_order_items_from_cart($connection, (int) $orderId, $customerId);
        } catch (mysqli_sql_exception $exception) {
            error_log('INRI paid order cart cleanup failed: ' . $exception->getMessage());
        }
        unset($_SESSION['checkout_delivery_draft'], $_SESSION['checkout_promo_code'], $_SESSION['checkout_gift_card']);
    }

    unset($_SESSION['inri_pending_payment']);
    $connection->close();
    redirect(app_url('views/payment_success.php?reference=' . rawurlencode($reference)));
} catch (RuntimeException $exception) {
    if ($connection !== null) {
        $connection->close();
    }
    error_log('INRI Paystack callback could not verify payment: ' . $exception->getMessage());
    $_SESSION['payment_failure'] = 'We could not confirm the payment yet. Please do not pay again; contact us with reference ' . $reference . '.';
    redirect(app_url('views/payment_failed.php?reference=' . rawurlencode($reference)));
} catch (mysqli_sql_exception $exception) {
    if ($connection !== null) {
        $connection->close();
    }
    error_log('INRI Paystack callback database error: ' . $exception->getMessage());
    $_SESSION['payment_failure'] = 'We could not confirm the payment yet. Please contact us with reference ' . $reference . '.';
    redirect(app_url('views/payment_failed.php?reference=' . rawurlencode($reference)));
}
