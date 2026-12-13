<?php
require_once __DIR__ . '/../../core/core.php';
require_once __DIR__ . '/../../core/gift_card_helpers.php';
require_admin();

if (empty($_SESSION['auth_csrf_token'])) {
    $_SESSION['auth_csrf_token'] = bin2hex(random_bytes(32));
}

$pageTitle = 'Gift cards — INRI Admin';
$bodyClass = 'interior-page admin-page';
$adminSection = 'giftcards';
$loadError = false;
$stats = ['sold' => 0, 'sold_value' => 0.0, 'issued' => 0, 'outstanding' => 0.0, 'spent' => 0.0];
$cards = [];
$selected = null;
$transactions = [];
$search = isset($_GET['q']) && is_string($_GET['q']) ? substr(trim($_GET['q']), 0, 100) : '';
$statusFilter = isset($_GET['status']) && is_string($_GET['status']) ? $_GET['status'] : 'paid';
$statusFilters = [
    'paid' => 'Paid & issued',
    'active' => 'Active',
    'disabled' => 'Disabled',
    'pending' => 'Awaiting payment',
    'failed' => 'Payment failed',
    'all' => 'Everything',
];
if (!isset($statusFilters[$statusFilter])) {
    $statusFilter = 'paid';
}
$selectedId = isset($_GET['card']) ? (int) $_GET['card'] : 0;

try {
    $connection = (new Database())->getConnection();
    if (!gift_card_ensure_schema($connection)) {
        throw new RuntimeException('Gift card tables are not available.');
    }

    $result = $connection->query(
        "SELECT
            SUM(source = 'purchase' AND status IN ('active','disabled')),
            COALESCE(SUM(CASE WHEN source = 'purchase' AND status IN ('active','disabled') THEN initial_amount ELSE 0 END), 0),
            SUM(source = 'admin' AND status IN ('active','disabled')),
            COALESCE(SUM(CASE WHEN status = 'active' AND (expires_at IS NULL OR expires_at >= CURDATE()) THEN balance ELSE 0 END), 0)
        FROM inri_gift_cards"
    );
    $row = $result->fetch_row();
    $result->free();
    $stats['sold'] = (int) $row[0];
    $stats['sold_value'] = (float) $row[1];
    $stats['issued'] = (int) $row[2];
    $stats['outstanding'] = (float) $row[3];
    $result = $connection->query(
        "SELECT COALESCE(-SUM(amount), 0) FROM inri_gift_card_transactions WHERE type = 'redeem' AND status IN ('held','completed')"
    );
    $stats['spent'] = (float) $result->fetch_row()[0];
    $result->free();

    $where = [];
    $types = '';
    $params = [];
    if ($statusFilter === 'paid') {
        $where[] = "status IN ('active','disabled')";
    } elseif ($statusFilter !== 'all') {
        $where[] = 'status = ?';
        $types .= 's';
        $params[] = $statusFilter;
    }
    if ($search !== '') {
        $normalised = gift_card_normalise_code($search);
        $like = '%' . $search . '%';
        $where[] = '(code = ? OR code LIKE ? OR recipient_email LIKE ? OR purchaser_email LIKE ? OR recipient_name LIKE ? OR purchaser_name LIKE ? OR payment_reference = ?)';
        $types .= 'sssssss';
        array_push($params, (string) $normalised, $like, $like, $like, $like, $like, $search);
    }
    $statement = $connection->prepare(
        'SELECT ' . GIFT_CARD_COLUMNS . ' FROM inri_gift_cards'
        . (count($where) > 0 ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY created_at DESC, gift_card_id DESC LIMIT 200'
    );
    if ($types !== '') {
        $statement->bind_param($types, ...$params);
    }
    $cards = gift_card_fetch_rows($statement);

    if ($selectedId > 0) {
        $selected = gift_card_find_by_id($connection, $selectedId);
        if ($selected !== null) {
            $statement = $connection->prepare(
                'SELECT t.amount, t.type, t.status, t.note, t.created_at, o.order_number
                FROM inri_gift_card_transactions t
                LEFT JOIN inri_orders o ON o.order_id = t.order_id
                WHERE t.gift_card_id = ?
                ORDER BY t.created_at DESC, t.transaction_id DESC'
            );
            $statement->bind_param('i', $selectedId);
            $statement->execute();
            $statement->bind_result($txAmount, $txType, $txStatus, $txNote, $txDate, $txOrder);
            while ($statement->fetch()) {
                $transactions[] = [
                    'amount' => (float) $txAmount,
                    'type' => $txType,
                    'status' => $txStatus,
                    'note' => (string) $txNote,
                    'created_at' => $txDate,
                    'order_number' => $txOrder,
                ];
            }
            $statement->close();
        }
    }
    $connection->close();
} catch (Throwable $exception) {
    error_log('INRI gift card admin page failed: ' . $exception->getMessage());
    http_response_code(503);
    $loadError = true;
}

$adminMessage = $_SESSION['admin_message'] ?? '';
$adminMessageType = $_SESSION['admin_message_type'] ?? 'error';
unset($_SESSION['admin_message'], $_SESSION['admin_message_type']);
$issueRestore = isset($_SESSION['gift_card_admin_issue']) && is_array($_SESSION['gift_card_admin_issue']) ? $_SESSION['gift_card_admin_issue'] : [];
unset($_SESSION['gift_card_admin_issue']);
$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$formatDate = static function ($value, $withTime = false) {
    $time = $value ? strtotime((string) $value) : false;
    return $time ? date($withTime ? 'M j, Y g:i A' : 'M j, Y', $time) : '—';
};
$money = static function ($value) {
    return 'GHS ' . number_format((float) $value, 2);
};
$statusClass = static function (array $card) {
    $label = gift_card_status_label($card);
    return strtolower(str_replace([' ', '&'], ['-', ''], $label));
};
$csrf = $_SESSION['auth_csrf_token'];
$actionUrl = app_url('actions/gift_card_admin_action.php');
$pageUrl = app_url('views/admin/gift_cards.php');

include __DIR__ . '/../layout/header.php';
?>

<main class="admin-main">
    <header class="admin-heading">
        <p class="eyebrow">INRI / ADMINISTRATION</p>
        <h1>GIFT CARDS</h1>
        <p>Every gift card bought on the website or issued by you, with its code, balance and where it was spent.</p>
    </header>

    <?php include __DIR__ . '/admin_navigation.php'; ?>

    <?php if ($adminMessage !== ''): ?>
        <p class="admin-message admin-message--<?php echo $escape($adminMessageType); ?>" role="status"><?php echo $escape($adminMessage); ?></p>
    <?php endif; ?>

    <?php if ($loadError): ?>
        <div class="admin-message admin-message--error" role="alert">Gift cards could not be loaded. Check the database connection, or run database/gift_cards_migration.sql in phpMyAdmin.</div>
    <?php else: ?>
        <?php if (!inri_mail_is_configured()): ?>
            <p class="admin-message admin-message--error">Email is not set up, so gift card codes cannot be emailed. Fill in core/mail_config.php.</p>
        <?php endif; ?>

        <section class="admin-stats" aria-label="Gift card overview">
            <article><span>CARDS SOLD</span><strong><?php echo number_format($stats['sold']); ?></strong></article>
            <article><span>VALUE SOLD</span><strong><?php echo $escape($money($stats['sold_value'])); ?></strong></article>
            <article><span>SPENT IN STORE</span><strong><?php echo $escape($money($stats['spent'])); ?></strong></article>
            <article><span>BALANCE STILL OUT</span><strong><?php echo $escape($money($stats['outstanding'])); ?></strong></article>
        </section>
        <?php if ($stats['issued'] > 0): ?>
            <p class="newsletter-admin-note">Plus <?php echo number_format($stats['issued']); ?> card<?php echo $stats['issued'] === 1 ? '' : 's'; ?> issued free from this page (not counted as sold).</p>
        <?php endif; ?>

        <?php if ($selected !== null): ?>
            <section class="admin-panel gift-admin-card" id="card">
                <div class="admin-section-heading">
                    <h2><?php echo $escape($selected['code'] !== null ? $selected['code'] : 'Unpaid gift card #' . $selected['gift_card_id']); ?></h2>
                    <a class="admin-button admin-button--light" href="<?php echo $escape($pageUrl); ?>">CLOSE</a>
                </div>
                <dl class="gift-admin-facts">
                    <div><dt>Status</dt><dd><span class="gift-status gift-status--<?php echo $escape($statusClass($selected)); ?>"><?php echo $escape(strtoupper(gift_card_status_label($selected))); ?></span></dd></div>
                    <div><dt>Balance</dt><dd><strong><?php echo $escape($money($selected['balance'])); ?></strong> of <?php echo $escape($money($selected['initial_amount'])); ?></dd></div>
                    <div><dt>Type</dt><dd><?php echo $selected['source'] === 'admin' ? 'Issued by admin' : 'Bought online'; ?><?php echo $selected['send_to'] === 'someone' ? ' · gift' : ' · for themselves'; ?></dd></div>
                    <div><dt>Bought by</dt><dd><?php echo $escape(trim($selected['purchaser_name'] . ' ' . '<' . $selected['purchaser_email'] . '>')); ?></dd></div>
                    <div><dt>Sent to</dt><dd><?php echo $escape(trim($selected['recipient_name'] . ' ' . '<' . $selected['recipient_email'] . '>')); ?></dd></div>
                    <?php if ($selected['sender_name'] !== ''): ?>
                        <div><dt>From (shown in email)</dt><dd><?php echo $escape($selected['sender_name']); ?></dd></div>
                    <?php endif; ?>
                    <?php if ($selected['message'] !== ''): ?>
                        <div class="gift-admin-facts-wide"><dt>Message</dt><dd>“<?php echo $escape($selected['message']); ?>”</dd></div>
                    <?php endif; ?>
                    <div><dt>Paystack reference</dt><dd><?php echo $escape($selected['payment_reference'] ?? '—'); ?><?php echo $selected['payment_channel'] ? ' · ' . $escape($selected['payment_channel']) : ''; ?></dd></div>
                    <div><dt>Paid / issued</dt><dd><?php echo $escape($formatDate($selected['paid_at'], true)); ?></dd></div>
                    <div><dt>Expires</dt><dd><?php echo $escape($formatDate($selected['expires_at'])); ?></dd></div>
                    <div><dt>Code emailed</dt><dd><?php echo $escape($formatDate($selected['email_sent_at'], true)); ?></dd></div>
                </dl>

                <?php if ($selected['status'] === 'active' || $selected['status'] === 'disabled'): ?>
                    <div class="gift-admin-actions">
                        <?php if ($selected['status'] === 'active'): ?>
                            <form method="post" action="<?php echo $escape($actionUrl); ?>" data-confirm="Email this gift card code to <?php echo $escape($selected['recipient_email']); ?> again?">
                                <input type="hidden" name="csrf_token" value="<?php echo $escape($csrf); ?>">
                                <input type="hidden" name="intent" value="resend">
                                <input type="hidden" name="gift_card_id" value="<?php echo (int) $selected['gift_card_id']; ?>">
                                <button class="admin-button" type="submit">RESEND EMAIL</button>
                            </form>
                            <form method="post" action="<?php echo $escape($actionUrl); ?>" data-confirm="Disable this gift card? It cannot be used until you enable it again.">
                                <input type="hidden" name="csrf_token" value="<?php echo $escape($csrf); ?>">
                                <input type="hidden" name="intent" value="disable">
                                <input type="hidden" name="gift_card_id" value="<?php echo (int) $selected['gift_card_id']; ?>">
                                <button class="admin-button admin-button--light" type="submit">DISABLE</button>
                            </form>
                        <?php else: ?>
                            <form method="post" action="<?php echo $escape($actionUrl); ?>">
                                <input type="hidden" name="csrf_token" value="<?php echo $escape($csrf); ?>">
                                <input type="hidden" name="intent" value="enable">
                                <input type="hidden" name="gift_card_id" value="<?php echo (int) $selected['gift_card_id']; ?>">
                                <button class="admin-button" type="submit">ENABLE AGAIN</button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <form class="gift-admin-adjust" method="post" action="<?php echo $escape($actionUrl); ?>" data-confirm="Change this gift card's balance?">
                        <input type="hidden" name="csrf_token" value="<?php echo $escape($csrf); ?>">
                        <input type="hidden" name="intent" value="adjust">
                        <input type="hidden" name="gift_card_id" value="<?php echo (int) $selected['gift_card_id']; ?>">
                        <label>
                            <span>Change balance (GHS)</span>
                            <input type="text" name="amount" inputmode="decimal" required placeholder="50 to add, -50 to take off" pattern="-?[0-9]{1,6}(\.[0-9]{1,2})?">
                        </label>
                        <label>
                            <span>Reason (optional)</span>
                            <input type="text" name="note" maxlength="255" placeholder="e.g. refund for returned item">
                        </label>
                        <button class="admin-button admin-button--light" type="submit">UPDATE BALANCE</button>
                    </form>
                <?php endif; ?>

                <h3 class="gift-admin-subheading">HISTORY</h3>
                <?php if (count($transactions) === 0): ?>
                    <p class="admin-empty">This gift card has not been used yet.</p>
                <?php else: ?>
                    <div class="admin-table-wrap">
                        <table class="admin-data-table">
                            <thead>
                                <tr><th scope="col">DATE</th><th scope="col">WHAT</th><th scope="col">AMOUNT</th><th scope="col">STATUS</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($transactions as $tx): ?>
                                    <tr>
                                        <td><?php echo $escape($formatDate($tx['created_at'], true)); ?></td>
                                        <td>
                                            <?php if ($tx['type'] === 'redeem' && $tx['order_number'] !== null): ?>
                                                Order <a href="<?php echo $escape(app_url('views/admin/order_details.php?order=' . rawurlencode($tx['order_number']))); ?>"><?php echo $escape($tx['order_number']); ?></a>
                                            <?php elseif ($tx['type'] === 'redeem'): ?>
                                                Order (deleted)
                                            <?php else: ?>
                                                Balance change<?php echo $tx['note'] !== '' ? ': ' . $escape($tx['note']) : ''; ?>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo $tx['amount'] < 0 ? '− ' : '+ '; ?><?php echo $escape($money(abs($tx['amount']))); ?></td>
                                        <td>
                                            <?php
                                            $txLabels = ['held' => 'Waiting for Paystack', 'completed' => 'Done', 'reversed' => 'Given back (payment failed)'];
                                            echo $escape($txLabels[$tx['status']] ?? $tx['status']);
                                            ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <section class="admin-section" id="cards">
            <div class="admin-section-heading">
                <h2>GIFT CARDS <span>(<?php echo count($cards); ?>)</span></h2>
            </div>
            <form class="admin-customer-search gift-admin-search" method="get" action="<?php echo $escape($pageUrl); ?>">
                <input type="search" name="q" value="<?php echo $escape($search); ?>" placeholder="Search code, name or email" aria-label="Search gift cards">
                <select name="status" aria-label="Show">
                    <?php foreach ($statusFilters as $value => $label): ?>
                        <option value="<?php echo $escape($value); ?>" <?php echo $statusFilter === $value ? 'selected' : ''; ?>><?php echo $escape($label); ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="admin-button admin-button--light" type="submit">SEARCH</button>
            </form>
            <?php if (count($cards) === 0): ?>
                <p class="admin-empty"><?php echo $search !== '' || $statusFilter !== 'paid' ? 'No gift cards match that search.' : 'No gift cards yet. Cards bought on the Gift Cards page appear here once paid.'; ?></p>
            <?php else: ?>
                <div class="admin-table-wrap">
                    <table class="admin-data-table">
                        <thead>
                            <tr>
                                <th scope="col">CODE</th>
                                <th scope="col">STATUS</th>
                                <th scope="col">BALANCE</th>
                                <th scope="col">BOUGHT BY</th>
                                <th scope="col">SENT TO</th>
                                <th scope="col">DATE</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($cards as $card): ?>
                                <tr<?php echo $selected !== null && $selected['gift_card_id'] === $card['gift_card_id'] ? ' class="is-selected"' : ''; ?>>
                                    <td>
                                        <a class="gift-admin-code" href="<?php echo $escape(app_url('views/admin/gift_cards.php?card=' . $card['gift_card_id'] . ($search !== '' ? '&q=' . rawurlencode($search) : '') . ($statusFilter !== 'paid' ? '&status=' . rawurlencode($statusFilter) : '') . '#card')); ?>">
                                            <?php echo $escape($card['code'] !== null ? $card['code'] : '#' . $card['gift_card_id'] . ' (no code yet)'); ?>
                                        </a>
                                        <?php if ($card['source'] === 'admin'): ?><small>Issued by admin</small><?php endif; ?>
                                    </td>
                                    <td><span class="gift-status gift-status--<?php echo $escape($statusClass($card)); ?>"><?php echo $escape(strtoupper(gift_card_status_label($card))); ?></span></td>
                                    <td><?php echo $escape($money($card['balance'])); ?> <small>of <?php echo $escape(number_format($card['initial_amount'], 2)); ?></small></td>
                                    <td><?php echo $escape($card['purchaser_name'] !== '' ? $card['purchaser_name'] : $card['purchaser_email']); ?><small><?php echo $escape($card['purchaser_email']); ?></small></td>
                                    <td><?php echo $escape($card['recipient_name'] !== '' ? $card['recipient_name'] : $card['recipient_email']); ?><small><?php echo $escape($card['recipient_email']); ?></small></td>
                                    <td><?php echo $escape($formatDate($card['paid_at'] ?? $card['created_at'])); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (count($cards) === 200): ?>
                    <p class="admin-empty">Showing the latest 200. Search to find older cards.</p>
                <?php endif; ?>
            <?php endif; ?>
        </section>

        <section class="admin-panel" id="issue">
            <h2>ISSUE A GIFT CARD</h2>
            <p class="newsletter-admin-note">Give someone a free gift card (a giveaway, a refund or an apology). It is active straight away and the code is emailed to them.</p>
            <form class="gift-admin-issue" method="post" action="<?php echo $escape($actionUrl); ?>" data-confirm="Create this gift card and email the code?">
                <input type="hidden" name="csrf_token" value="<?php echo $escape($csrf); ?>">
                <input type="hidden" name="intent" value="issue">
                <label>
                    <span>Amount (GHS)</span>
                    <input type="text" name="amount" inputmode="decimal" required pattern="[0-9]{1,6}(\.[0-9]{1,2})?" value="<?php echo $escape($issueRestore['amount'] ?? ''); ?>" placeholder="200">
                </label>
                <label>
                    <span>Their name</span>
                    <input type="text" name="recipient_name" maxlength="200" required value="<?php echo $escape($issueRestore['recipient_name'] ?? ''); ?>">
                </label>
                <label>
                    <span>Their email</span>
                    <input type="email" name="recipient_email" maxlength="191" required value="<?php echo $escape($issueRestore['recipient_email'] ?? ''); ?>">
                </label>
                <label>
                    <span>From (shown in the email)</span>
                    <input type="text" name="sender_name" maxlength="100" value="<?php echo $escape($issueRestore['sender_name'] ?? '1NRI'); ?>">
                </label>
                <label class="gift-admin-issue-wide">
                    <span>Message (optional)</span>
                    <textarea name="message" maxlength="500" rows="3"><?php echo $escape($issueRestore['message'] ?? ''); ?></textarea>
                </label>
                <button class="admin-button" type="submit">CREATE &amp; EMAIL GIFT CARD</button>
            </form>
        </section>
    <?php endif; ?>
</main>

<?php include __DIR__ . '/../layout/footer.php'; ?>
