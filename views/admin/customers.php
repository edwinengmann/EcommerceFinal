<?php
require_once __DIR__ . '/../../core/core.php';
require_admin();

$pageTitle = 'Customers — INRI Admin';
$bodyClass = 'interior-page admin-page';
$adminSection = 'customers';
$searchQuery = isset($_GET['q']) && is_string($_GET['q']) ? substr(trim($_GET['q']), 0, 100) : '';
$pageInput = isset($_GET['page']) && is_string($_GET['page']) ? $_GET['page'] : '1';
$requestedPage = filter_var($pageInput, FILTER_VALIDATE_INT);
$currentPage = $requestedPage !== false && $requestedPage > 0 ? $requestedPage : 1;
$pageSize = 25;
$customerCount = 0;
$customers = [];
$loadError = false;

try {
    $connection = (new Database())->getConnection();

    if ($searchQuery !== '') {
        $countStatement = $connection->prepare(
            "SELECT COUNT(*) FROM inri_customer
            WHERE role = 'customer'
            AND (first_name LIKE ? OR last_name LIKE ? OR email LIKE ? OR phone LIKE ?)"
        );
        $term = '%' . $searchQuery . '%';
        $countStatement->bind_param('ssss', $term, $term, $term, $term);
    } else {
        $countStatement = $connection->prepare("SELECT COUNT(*) FROM inri_customer WHERE role = 'customer'");
    }

    $countStatement->execute();
    $countStatement->bind_result($customerCount);
    $countStatement->fetch();
    $countStatement->close();
    $customerCount = (int) $customerCount;
    $pageCount = max(1, (int) ceil($customerCount / $pageSize));
    $currentPage = min($currentPage, $pageCount);
    $offset = ($currentPage - 1) * $pageSize;

    $customerSql = "SELECT first_name, last_name, email, phone, created_at
        FROM inri_customer WHERE role = 'customer'";
    if ($searchQuery !== '') {
        $customerSql .= ' AND (first_name LIKE ? OR last_name LIKE ? OR email LIKE ? OR phone LIKE ?)';
        $customerSql .= ' ORDER BY created_at DESC LIMIT ? OFFSET ?';
        $customerStatement = $connection->prepare($customerSql);
        $customerStatement->bind_param('ssssii', $term, $term, $term, $term, $pageSize, $offset);
    } else {
        $customerSql .= ' ORDER BY created_at DESC LIMIT ? OFFSET ?';
        $customerStatement = $connection->prepare($customerSql);
        $customerStatement->bind_param('ii', $pageSize, $offset);
    }

    $customerStatement->execute();
    $customerStatement->bind_result($firstName, $lastName, $email, $phone, $createdAt);
    while ($customerStatement->fetch()) {
        $customers[] = [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => $email,
            'phone' => $phone,
            'created_at' => $createdAt,
        ];
    }
    $customerStatement->close();
} catch (mysqli_sql_exception $exception) {
    error_log('INRI admin customer list failed: ' . $exception->getMessage());
    http_response_code(503);
    $loadError = true;
    $pageCount = 1;
}

$escape = static function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$pageUrl = static function ($page) use ($searchQuery) {
    $path = 'views/admin/customers.php?page=' . (int) $page;
    if ($searchQuery !== '') {
        $path .= '&q=' . rawurlencode($searchQuery);
    }
    return app_url($path);
};

include __DIR__ . '/../layout/header.php';
?>

<main class="admin-main">
    <header class="admin-heading">
        <p class="eyebrow">INRI / ADMINISTRATION</p>
        <h1>CUSTOMERS</h1>
        <p>View customer accounts and the contact details provided at sign-up.</p>
    </header>

    <?php include __DIR__ . '/admin_navigation.php'; ?>

    <?php if ($loadError): ?>
        <div class="admin-message admin-message--error" role="alert">Customer accounts could not be loaded. Check the database connection.</div>
    <?php else: ?>
        <section class="admin-customer-toolbar" aria-label="Customer list controls">
            <div class="admin-customer-count">
                <span>TOTAL CUSTOMERS</span>
                <strong><?php echo number_format($customerCount); ?></strong>
            </div>
            <form class="admin-customer-search" method="get" action="<?php echo $escape(app_url('views/admin/customers.php')); ?>">
                <label class="visually-hidden" for="customer-search">Search customers</label>
                <input id="customer-search" name="q" type="search" maxlength="100" value="<?php echo $escape($searchQuery); ?>" placeholder="SEARCH NAME, EMAIL OR PHONE">
                <button type="submit">SEARCH</button>
            </form>
        </section>

        <?php if (count($customers) === 0): ?>
            <p class="admin-empty">
                <?php echo $searchQuery === '' ? 'No customer accounts yet.' : 'No customers match that search.'; ?>
            </p>
        <?php else: ?>
            <div class="admin-table-wrap">
                <table class="admin-data-table">
                    <thead>
                        <tr>
                            <th scope="col">CUSTOMER</th>
                            <th scope="col">EMAIL</th>
                            <th scope="col">PHONE</th>
                            <th scope="col">JOINED</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($customers as $customer): ?>
                            <?php
                            $joinedTimestamp = strtotime($customer['created_at']);
                            $joinedDate = $joinedTimestamp === false ? '' : date('M j, Y', $joinedTimestamp);
                            ?>
                            <tr>
                                <td><?php echo $escape(trim($customer['first_name'] . ' ' . $customer['last_name'])); ?></td>
                                <td><a href="mailto:<?php echo $escape($customer['email']); ?>"><?php echo $escape($customer['email']); ?></a></td>
                                <td><?php echo $escape($customer['phone'] !== null && $customer['phone'] !== '' ? $customer['phone'] : 'Not provided'); ?></td>
                                <td><?php echo $escape($joinedDate); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <nav class="admin-pagination" aria-label="Customer list pages">
                <span>PAGE <?php echo $currentPage; ?> OF <?php echo $pageCount; ?></span>
                <div>
                    <?php if ($currentPage > 1): ?>
                        <a href="<?php echo $escape($pageUrl($currentPage - 1)); ?>">PREVIOUS</a>
                    <?php endif; ?>
                    <?php if ($currentPage < $pageCount): ?>
                        <a href="<?php echo $escape($pageUrl($currentPage + 1)); ?>">NEXT</a>
                    <?php endif; ?>
                </div>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</main>

<?php include __DIR__ . '/../layout/footer.php'; ?>
