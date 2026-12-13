<?php
/* Paystack sends the buyer back here after paying for a gift card. */
require_once __DIR__ . '/../core/gift_card_helpers.php';

$referenceInput = $_GET['reference'] ?? ($_GET['trxref'] ?? '');
$reference = is_string($referenceInput) ? trim($referenceInput) : '';
$failPage = static function ($message) {
    $_SESSION['gift_card_message'] = $message;
    $_SESSION['gift_card_message_type'] = 'error';
    redirect(app_url('views/gift_cards.php'));
};
if ($reference === '' || strlen($reference) > 191 || !preg_match('/\A[A-Za-z0-9._-]+\z/', $reference)) {
    $failPage('We could not identify this payment. Please contact us if you were charged.');
}

try {
    $connection = (new Database())->getConnection();
    if (!gift_card_ensure_schema($connection)) {
        throw new RuntimeException('Gift card tables are not available.');
    }
    $card = gift_card_find_by_reference($connection, $reference);
    if ($card === null) {
        throw new RuntimeException('Gift card payment reference not found.');
    }

    if ($card['status'] === 'pending') {
        $verification = paystack_verify_transaction(paystack_secret_key(), $reference);
        $verifiedStatus = isset($verification['status']) && is_string($verification['status']) ? $verification['status'] : '';
        if (
            !isset($verification['reference']) || !is_string($verification['reference'])
            || !hash_equals($reference, $verification['reference'])
            || !isset($verification['amount']) || !is_numeric($verification['amount'])
            || (int) $verification['amount'] !== (int) round($card['initial_amount'] * 100)
            || ($verification['currency'] ?? '') !== $card['currency']
        ) {
            error_log('INRI gift card verification did not match card ' . $card['gift_card_id'] . '.');
            throw new RuntimeException('The gift card payment could not be verified.');
        }
        if (in_array($verifiedStatus, ['failed', 'abandoned', 'reversed'], true)) {
            $id = $card['gift_card_id'];
            $failed = $connection->prepare("UPDATE inri_gift_cards SET status = 'failed' WHERE gift_card_id = ? AND status = 'pending'");
            $failed->bind_param('i', $id);
            $failed->execute();
            $failed->close();
            $connection->close();
            $failPage('Payment was not completed, so no gift card was created. Please try again.');
        }
        if ($verifiedStatus !== 'success') {
            throw new RuntimeException('The gift card payment is still processing.');
        }
        $channel = isset($verification['channel']) && is_string($verification['channel']) ? substr($verification['channel'], 0, 50) : null;
        $card = gift_card_activate($connection, $card['gift_card_id'], $channel);
        try {
            gift_card_send_emails($connection, $card);
        } catch (Throwable $mailException) {
            error_log('INRI gift card email failed: ' . $mailException->getMessage());
        }
    }
    $connection->close();

    if ($card['status'] !== 'active' && $card['status'] !== 'disabled') {
        $failPage('This gift card payment was not completed.');
    }
    $_SESSION['gift_card_last_reference'] = $reference;
    redirect(app_url('views/gift_card_success.php?reference=' . rawurlencode($reference)));
} catch (Throwable $exception) {
    error_log('INRI gift card callback failed: ' . $exception->getMessage());
    $failPage('We could not confirm your gift card payment yet. Please do not pay again; contact us with reference ' . $reference . '.');
}
