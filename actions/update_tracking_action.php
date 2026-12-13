<?php
require_once __DIR__ . '/../core/admin_helpers.php';
require_once __DIR__ . '/../core/tracking_helpers.php';

$orderNumber = isset($_POST['order_number']) && is_string($_POST['order_number'])
    ? trim($_POST['order_number'])
    : '';
$destination = preg_match('/\A[A-Za-z0-9._-]{1,50}\z/', $orderNumber)
    ? 'views/admin/order_details.php?order=' . rawurlencode($orderNumber) . '#tracking'
    : 'views/admin/orders.php';
// The order page saves the courier form in the background (fetch) and asks
// for JSON, so the other form on the page keeps whatever was typed in it.
$wantsJson = isset($_SERVER['HTTP_ACCEPT']) && stripos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false;
$respond = static function ($message, $type, array $extra = []) use ($wantsJson, $destination) {
    if ($wantsJson) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode(['ok' => $type === 'success', 'type' => $type, 'message' => $message] + $extra);
        exit;
    }
    admin_redirect_message($message, $type, $destination);
};

if ($wantsJson) {
    if (!is_admin()) {
        http_response_code(403);
        $respond('Please sign in as admin again, then save once more.', 'error');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        $respond('That request is not allowed.', 'error');
    }
    $submittedToken = isset($_POST['csrf_token']) && is_string($_POST['csrf_token']) ? $_POST['csrf_token'] : '';
    if (!isset($_SESSION['auth_csrf_token']) || !hash_equals($_SESSION['auth_csrf_token'], $submittedToken)) {
        $respond('Your session expired. Refresh the page and try again.', 'error');
    }
} else {
    admin_require_post($destination);
}

$intent = isset($_POST['intent']) && is_string($_POST['intent']) ? $_POST['intent'] : '';
if (!in_array($intent, ['add_event', 'courier', 'resend_confirmation'], true)) {
    $respond('That tracking action is not valid.', 'error');
}

$readText = static function ($name, $maxLength) {
    $value = isset($_POST[$name]) && is_string($_POST[$name]) ? trim($_POST[$name]) : '';
    $value = preg_replace('/[^\P{C}\n]/u', '', $value);
    if (strlen($value) > $maxLength) {
        throw new InvalidArgumentException('One of the tracking fields is too long.');
    }
    return $value;
};

$connection = null;
$transactionStarted = false;
try {
    $connection = (new Database())->getConnection();
    if (!tracking_ensure_schema($connection)) {
        throw new InvalidArgumentException('Tracking is not set up in the database yet. Run database/order_tracking_migration.sql in phpMyAdmin.');
    }

    $lookup = $connection->prepare('SELECT order_id, payment_status, courier_name FROM inri_orders WHERE order_number = ? LIMIT 1');
    $lookup->bind_param('s', $orderNumber);
    $lookup->execute();
    $lookup->bind_result($orderId, $paymentStatus, $savedCourierName);
    $found = $lookup->fetch();
    $lookup->close();
    if (!$found) {
        throw new InvalidArgumentException('That order could not be found.');
    }
    if ($paymentStatus !== 'paid') {
        throw new InvalidArgumentException('Tracking updates are only available for paid orders.');
    }
    $orderId = (int) $orderId;
    tracking_assign_number($connection, $orderId);

    if ($intent === 'resend_confirmation') {
        $sent = tracking_send_confirmation_email($connection, $orderId);
        $connection->close();
        admin_redirect_message(
            $sent ? 'Order confirmation email sent to the customer.' : 'The email could not be sent. Check the email settings in core/mail_config.php.',
            $sent ? 'success' : 'error',
            $destination
        );
    }

    if ($intent === 'courier') {
        $courierName = $readText('courier_name', 100);
        $courierNumber = $readText('courier_tracking_number', 30);
        $estimated = $readText('estimated_delivery', 10);
        if ($courierName !== ''
            && !isset(tracking_couriers()[$courierName])
            && $courierName !== (string) $savedCourierName
        ) {
            throw new InvalidArgumentException('Choose a courier from the list.');
        }
        if ($courierNumber !== '' && !preg_match('/\A\+?[0-9(][0-9 ()-]{5,28}\z/', $courierNumber)) {
            throw new InvalidArgumentException('Enter a valid phone number, e.g. 024 123 4567 or +233 24 123 4567.');
        }
        if ($estimated !== '') {
            $date = DateTime::createFromFormat('Y-m-d', $estimated);
            if ($date === false || $date->format('Y-m-d') !== $estimated) {
                throw new InvalidArgumentException('Enter a valid estimated delivery date.');
            }
        }
        $courierName = $courierName === '' ? null : $courierName;
        $courierNumber = $courierNumber === '' ? null : $courierNumber;
        $estimated = $estimated === '' ? null : $estimated;

        // Tracking links are not used for now, so any old link is cleared.
        $update = $connection->prepare(
            'UPDATE inri_orders
            SET courier_name = ?, courier_tracking_number = ?, courier_tracking_url = NULL, estimated_delivery = ?
            WHERE order_id = ?'
        );
        $update->bind_param('sssi', $courierName, $courierNumber, $estimated, $orderId);
        $update->execute();
        $update->close();
        $connection->close();
        $respond('Delivery details saved.', 'success', [
            'courier_name' => (string) $courierName,
            'courier_tracking_number' => (string) $courierNumber,
            'estimated_delivery' => (string) $estimated,
        ]);
    }

    // intent === 'add_event'
    $stage = isset($_POST['stage']) && is_string($_POST['stage']) ? $_POST['stage'] : '';
    if (!isset(tracking_stages()[$stage])) {
        throw new InvalidArgumentException('Choose a tracking stage.');
    }
    $location = $readText('location', 150);
    $note = $readText('note', 2000);
    $title = $readText('title', 150);
    if ($stage === 'update' && $note === '' && $title === '') {
        throw new InvalidArgumentException('Add a title or note for a general update.');
    }
    $notify = isset($_POST['notify_customer']) && $_POST['notify_customer'] === '1';
    $adminId = isset($_SESSION['customer_id']) ? (int) $_SESSION['customer_id'] : null;

    $connection->begin_transaction();
    $transactionStarted = true;
    $eventId = tracking_add_event($connection, $orderId, $stage, $location, $note, $adminId, $title);
    $connection->commit();
    $transactionStarted = false;

    $message = 'Tracking updated: ' . (tracking_stages()[$stage]['label']) . '.';
    $type = 'success';
    if ($notify) {
        if (tracking_send_update_email($connection, $orderId, $eventId)) {
            $message .= ' The customer has been emailed.';
        } else {
            $message .= ' The email could not be sent; check core/mail_config.php.';
            $type = 'error';
        }
    }
    $connection->close();
    admin_redirect_message($message, $type, $destination);
} catch (InvalidArgumentException $exception) {
    if ($transactionStarted && $connection instanceof mysqli) {
        $connection->rollback();
    }
    $respond($exception->getMessage(), 'error');
} catch (mysqli_sql_exception $exception) {
    if ($transactionStarted && $connection instanceof mysqli) {
        $connection->rollback();
    }
    error_log('INRI tracking update failed: ' . $exception->getMessage());
    $respond('The tracking update could not be saved. Please try again.', 'error');
} catch (RuntimeException $exception) {
    if ($transactionStarted && $connection instanceof mysqli) {
        $connection->rollback();
    }
    error_log('INRI tracking update failed: ' . $exception->getMessage());
    $respond('The tracking update could not be saved. Please try again.', 'error');
}
