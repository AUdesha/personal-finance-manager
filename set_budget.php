<?php
include 'config.php';
$user_id = require_login();

$budgetIcons = [
    'bi-wallet2' => 'Wallet',
    'bi-egg-fried' => 'Food',
    'bi-bus-front' => 'Transport',
    'bi-book' => 'Academics',
    'bi-film' => 'Entertainment',
    'bi-phone' => 'Bills',
    'bi-house' => 'Housing',
    'bi-cart' => 'Shopping',
    'bi-heart' => 'Health',
    'bi-cash' => 'Cash',
    'bi-credit-card' => 'Card',
    'bi-gift' => 'Gift'
];

$message = '';
$messageType = '';
$openStatements = [];
$prepareStatement = static function (string $sql) use ($conn, &$openStatements): mysqli_stmt {
    $statement = $conn->prepare($sql);
    if (!$statement) {
        throw new RuntimeException($conn->error);
    }

    $openStatements[spl_object_id($statement)] = $statement;
    return $statement;
};
$bindStatement = static function (mysqli_stmt $statement, string $types, &...$values): void {
    if (!$statement->bind_param($types, ...$values)) {
        throw new RuntimeException($statement->error);
    }
};
$executeStatement = static function (mysqli_stmt $statement): void {
    if (!$statement->execute()) {
        throw new RuntimeException($statement->error);
    }
};
$getStatementResult = static function (mysqli_stmt $statement): mysqli_result {
    $result = $statement->get_result();
    if (!$result) {
        throw new RuntimeException($statement->error);
    }
    return $result;
};
$closeStatement = static function (mysqli_stmt $statement) use (&$openStatements): void {
    if (!$statement->close()) {
        throw new RuntimeException($statement->error);
    }
    unset($openStatements[spl_object_id($statement)]);
};
$closeOpenStatements = static function () use (&$openStatements): void {
    foreach ($openStatements as $statement) {
        try {
            if (!$statement->close()) {
                error_log('Budget statement close returned false: ' . $statement->error);
            }
        } catch (Throwable $e) {
            error_log('Budget statement close error: ' . $e->getMessage());
        }
    }
    $openStatements = [];
};
$validMonth = static function ($value): bool {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-01$/D', $value)) {
        return false;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();
    return $date !== false &&
        ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) &&
        $date->format('Y-m-d') === $value &&
        (int)$date->format('Y') >= 1000;
};
$parseBudgetAmount = static function ($value): ?string {
    if (!is_string($value) || !preg_match('/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/D', $value)) {
        return null;
    }

    $parts = explode('.', $value, 2);
    $whole = ltrim($parts[0], '0');
    $whole = $whole === '' ? '0' : $whole;
    $fraction = str_pad($parts[1] ?? '', 2, '0');
    return $whole . '.' . $fraction;
};
$escapeHtml = static function ($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$csrfSessionKey = 'set_budget_csrf_token';
if (
    !isset($_SESSION[$csrfSessionKey]) ||
    !is_string($_SESSION[$csrfSessionKey]) ||
    !preg_match('/^[a-f0-9]{64}$/', $_SESSION[$csrfSessionKey])
) {
    $_SESSION[$csrfSessionKey] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION[$csrfSessionKey];

$currentMonth = date('Y-m-01');
$selectedMonthInput = $_GET['month'] ?? null;
$selected_month = $validMonth($selectedMonthInput) ? $selectedMonthInput : $currentMonth;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $updateError = '';
    $postedCsrfToken = $_POST['csrf_token'] ?? null;
    if (
        !is_string($postedCsrfToken) ||
        !hash_equals($csrfToken, $postedCsrfToken)
    ) {
        $updateError = 'Your session could not be verified. Please reload the page and try again.';
    }

    $month_year = $_POST['month_year'] ?? null;
    if ($updateError === '' && !$validMonth($month_year)) {
        $updateError = 'Invalid budget month.';
    }

    $isAddingBudget = isset($_POST['add_budget']);
    $isClearingBudgets = isset($_POST['clear_all_budgets']);
    $isUpdatingBudgets = isset($_POST['update_budgets']);
    $operationCount = (int)$isAddingBudget + (int)$isClearingBudgets + (int)$isUpdatingBudgets;
    if ($updateError === '' && $operationCount !== 1) {
        $updateError = 'Invalid budget request.';
    }

    $budgetInputs = $_POST['budget'] ?? [];
    $iconInputs = $_POST['budget_icon'] ?? [];
    $colorInputs = $_POST['budget_color'] ?? [];
    $nameInputs = $_POST['budget_name'] ?? [];
    if (
        $updateError === '' &&
        (!$isAddingBudget && !$isClearingBudgets) &&
        (!is_array($budgetInputs) || !is_array($iconInputs) || !is_array($colorInputs) || !is_array($nameInputs))
    ) {
        $updateError = 'Invalid budget form data.';
    }

    $newCategoryName = null;
    $newCategoryLimit = null;
    $newCategoryIcon = 'bi-wallet2';
    if ($updateError === '' && $isAddingBudget) {
        $newCategoryNameInput = $_POST['new_category_name'] ?? null;
        $newCategoryName = is_string($newCategoryNameInput) ? trim($newCategoryNameInput) : '';
        if ($newCategoryName === '' || strlen($newCategoryName) > 100) {
            $updateError = 'Enter a category name between 1 and 100 characters.';
        }

        $newCategoryLimit = $parseBudgetAmount($_POST['new_limit'] ?? null);
        if ($updateError === '' && ($newCategoryLimit === null || $newCategoryLimit === '0.00')) {
            $updateError = 'Enter a positive budget limit with no more than two decimal places.';
        }

        $newCategoryIconInput = $_POST['new_category_icon'] ?? 'bi-wallet2';
        if (!is_string($newCategoryIconInput) || !array_key_exists($newCategoryIconInput, $budgetIcons)) {
            $updateError = 'Select a valid category icon.';
        } else {
            $newCategoryIcon = $newCategoryIconInput;
        }
    }

    $transactionStarted = false;
    $rollbackTransaction = static function () use ($conn, &$transactionStarted): void {
        if (!$transactionStarted) {
            return;
        }

        try {
            if ($conn->rollback()) {
                $transactionStarted = false;
            } else {
                error_log('Budget rollback returned false: ' . $conn->error);
            }
        } catch (Throwable $rollbackError) {
            error_log('Budget rollback error: ' . $rollbackError->getMessage());
        }
    };

    if ($updateError === '') {
        try {
            if (!$conn->begin_transaction()) {
                throw new RuntimeException($conn->error);
            }
            $transactionStarted = true;

            if ($isAddingBudget) {
                $newCategoryStmt = $prepareStatement("
                    SELECT category_id
                    FROM categories
                    WHERE user_id = ?
                    AND type = 'EXPENSE'
                    AND category_name = ?
                    LIMIT 1
                    FOR UPDATE
                ");
                $bindStatement($newCategoryStmt, "is", $user_id, $newCategoryName);
                $executeStatement($newCategoryStmt);
                $newCategoryResult = $getStatementResult($newCategoryStmt);
                $existingCategory = $newCategoryResult->fetch_assoc();
                $newCategoryResult->free();
                $closeStatement($newCategoryStmt);

                if ($existingCategory) {
                    $newCategoryId = (int)$existingCategory['category_id'];
                } else {
                    $defaultColor = '#1464ff';
                    $defaultDescription = 'User-created budget category';
                    $newCategoryStmt = $prepareStatement("
                        INSERT INTO categories (user_id, category_name, type, icon, color, description)
                        VALUES (?, ?, 'EXPENSE', ?, ?, ?)
                    ");
                    $bindStatement(
                        $newCategoryStmt,
                        "issss",
                        $user_id,
                        $newCategoryName,
                        $newCategoryIcon,
                        $defaultColor,
                        $defaultDescription
                    );
                    $executeStatement($newCategoryStmt);
                    if ($newCategoryStmt->affected_rows !== 1) {
                        throw new RuntimeException('Expense category insert did not affect exactly one row.');
                    }
                    $newCategoryId = (int)$conn->insert_id;
                    $closeStatement($newCategoryStmt);
                }

                $budgetInputs = [$newCategoryId => $newCategoryLimit];
            }

            if ($isClearingBudgets) {
                $deleteBudgetsStmt = $prepareStatement("
                    DELETE b
                    FROM budgets b
                    JOIN categories c
                        ON c.category_id = b.category_id
                    WHERE c.user_id = ?
                    AND c.type = 'EXPENSE'
                    AND b.month_year = ?
                ");
                $bindStatement($deleteBudgetsStmt, "is", $user_id, $month_year);
                $executeStatement($deleteBudgetsStmt);
                $closeStatement($deleteBudgetsStmt);
            } else {
                if (!is_array($budgetInputs) || !is_array($iconInputs) || !is_array($colorInputs) || !is_array($nameInputs)) {
                    throw new DomainException('Invalid budget form data.');
                }

                $categoryCheckStmt = $prepareStatement("
                    SELECT category_id
                    FROM categories
                    WHERE category_id = ?
                    AND user_id = ?
                    AND type = 'EXPENSE'
                    FOR UPDATE
                ");

                foreach ($budgetInputs as $categoryKey => $rawLimit) {
                    $category_id = filter_var((string)$categoryKey, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                    if ($category_id === false) {
                        throw new DomainException('Invalid expense category.');
                    }
                    if (!is_string($rawLimit)) {
                        throw new DomainException('Budget limits must be zero or positive amounts with no more than two decimal places.');
                    }

                    $category_id = (int)$category_id;
                    $bindStatement($categoryCheckStmt, "ii", $category_id, $user_id);
                    $executeStatement($categoryCheckStmt);
                    $categoryResult = $getStatementResult($categoryCheckStmt);
                    $categoryExists = $categoryResult->num_rows > 0;
                    $categoryResult->free();
                    if (!$categoryExists) {
                        throw new DomainException('Invalid expense category.');
                    }

                    if (array_key_exists($category_id, $nameInputs)) {
                        if (!is_string($nameInputs[$category_id])) {
                            throw new DomainException('Invalid category name.');
                        }
                        $categoryName = trim($nameInputs[$category_id]);
                        if ($categoryName === '' || strlen($categoryName) > 100) {
                            throw new DomainException('Budget category names must be 1 to 100 characters.');
                        }
                        $nameUpdateStmt = $prepareStatement("
                            UPDATE categories
                            SET category_name = ?
                            WHERE category_id = ? AND user_id = ? AND type = 'EXPENSE'
                        ");
                        $bindStatement($nameUpdateStmt, "sii", $categoryName, $category_id, $user_id);
                        $executeStatement($nameUpdateStmt);
                        $closeStatement($nameUpdateStmt);
                    }

                    if (array_key_exists($category_id, $iconInputs)) {
                        $selectedIcon = $iconInputs[$category_id];
                        if (!is_string($selectedIcon) || !array_key_exists($selectedIcon, $budgetIcons)) {
                            throw new DomainException('Invalid category icon.');
                        }
                        $iconUpdateStmt = $prepareStatement("
                            UPDATE categories
                            SET icon = ?
                            WHERE category_id = ? AND user_id = ? AND type = 'EXPENSE'
                        ");
                        $bindStatement($iconUpdateStmt, "sii", $selectedIcon, $category_id, $user_id);
                        $executeStatement($iconUpdateStmt);
                        $closeStatement($iconUpdateStmt);
                    }

                    if (array_key_exists($category_id, $colorInputs)) {
                        if (!is_string($colorInputs[$category_id])) {
                            throw new DomainException('Invalid color value for a category.');
                        }
                        $rawColor = trim($colorInputs[$category_id]);
                        if (!preg_match('/^#([a-fA-F0-9]{3}|[a-fA-F0-9]{6})$/D', $rawColor)) {
                            throw new DomainException('Invalid color value for a category.');
                        }
                        $colorUpdateStmt = $prepareStatement("
                            UPDATE categories
                            SET color = ?
                            WHERE category_id = ? AND user_id = ? AND type = 'EXPENSE'
                        ");
                        $bindStatement($colorUpdateStmt, "sii", $rawColor, $category_id, $user_id);
                        $executeStatement($colorUpdateStmt);
                        $closeStatement($colorUpdateStmt);
                    }

                    if ($rawLimit === '') {
                        $limit = '0.00';
                    } else {
                        $limit = $parseBudgetAmount($rawLimit);
                        if ($limit === null) {
                            throw new DomainException('Budget limits must be zero or positive amounts with no more than two decimal places.');
                        }
                    }

                    if ($limit !== '0.00') {
                        $upsertStmt = $prepareStatement("
                            INSERT INTO budgets (category_id, monthly_limit, month_year)
                            VALUES (?, ?, ?)
                            ON DUPLICATE KEY UPDATE monthly_limit = VALUES(monthly_limit)
                        ");
                        $bindStatement($upsertStmt, "iss", $category_id, $limit, $month_year);
                        $executeStatement($upsertStmt);
                        $closeStatement($upsertStmt);
                    } else {
                        $deleteStmt = $prepareStatement("
                            DELETE b
                            FROM budgets b
                            JOIN categories c
                                ON c.category_id = b.category_id
                            WHERE c.user_id = ?
                            AND c.category_id = ?
                            AND c.type = 'EXPENSE'
                            AND b.month_year = ?
                        ");
                        $bindStatement($deleteStmt, "iis", $user_id, $category_id, $month_year);
                        $executeStatement($deleteStmt);
                        $closeStatement($deleteStmt);
                    }
                }
                $closeStatement($categoryCheckStmt);
            }

            $clearAlertsStmt = $prepareStatement("
                DELETE FROM notifications
                WHERE user_id = ?
                AND (title LIKE '%Budget Alert' OR title LIKE '%Budget Overspent')
            ");
            $bindStatement($clearAlertsStmt, "i", $user_id);
            $executeStatement($clearAlertsStmt);
            $closeStatement($clearAlertsStmt);

            $currentMonth = date('Y-m-01');
            $nextMonth = date('Y-m-01', strtotime($currentMonth . ' +1 month'));
            $currentBudgetsStmt = $prepareStatement("
                SELECT
                    b.category_id,
                    b.monthly_limit,
                    c.category_name,
                    COALESCE(SUM(CASE WHEN a.account_id IS NOT NULL THEN t.amount ELSE 0 END), 0) AS actual
                FROM budgets b
                JOIN categories c
                    ON c.category_id = b.category_id
                LEFT JOIN transactions t
                    ON t.category_id = c.category_id
                    AND t.transaction_date >= ?
                    AND t.transaction_date < ?
                LEFT JOIN accounts a
                    ON a.account_id = t.account_id
                    AND a.user_id = c.user_id
                WHERE c.user_id = ?
                AND c.type = 'EXPENSE'
                AND b.month_year = ?
                GROUP BY b.category_id, b.monthly_limit, c.category_name
            ");
            $bindStatement($currentBudgetsStmt, "ssis", $currentMonth, $nextMonth, $user_id, $currentMonth);
            $executeStatement($currentBudgetsStmt);
            $currentBudgetsResult = $getStatementResult($currentBudgetsStmt);
            $currentBudgets = $currentBudgetsResult->fetch_all(MYSQLI_ASSOC);
            $currentBudgetsResult->free();
            $closeStatement($currentBudgetsStmt);

            foreach ($currentBudgets as $currentBudget) {
                $actual = (float)$currentBudget['actual'];
                $limit = (float)$currentBudget['monthly_limit'];
                $percentage = $limit > 0 ? ($actual / $limit) * 100 : ($actual > 0 ? 101 : 0);
                if ($percentage <= 80) {
                    continue;
                }

                $alertTitle = $percentage > 100 ? 'Budget Overspent' : 'Budget Alert';
                $alertMessage = $percentage > 100
                    ? "You have exceeded your '{$currentBudget['category_name']}' budget. Spent LKR "
                        . number_format($actual, 2) . " / LKR " . number_format($limit, 2)
                    : "You have used " . round($percentage) . "% of your '{$currentBudget['category_name']}' budget. Limit: LKR "
                        . number_format($limit, 2);
                $alertStmt = $prepareStatement("
                    INSERT INTO notifications (user_id, title, message, type)
                    VALUES (?, ?, ?, 'WARNING')
                ");
                $bindStatement($alertStmt, "iss", $user_id, $alertTitle, $alertMessage);
                $executeStatement($alertStmt);
                if ($alertStmt->affected_rows !== 1) {
                    throw new RuntimeException('Budget notification insert did not affect exactly one row.');
                }
                $closeStatement($alertStmt);
            }

            $newCsrfToken = bin2hex(random_bytes(32));
            if (!$conn->commit()) {
                throw new RuntimeException($conn->error);
            }
            $transactionStarted = false;
            $_SESSION[$csrfSessionKey] = $newCsrfToken;
            header("Location: set_budget.php?month=" . urlencode($month_year) . "&success=1");
            exit();
        } catch (DomainException $e) {
            $rollbackTransaction();
            $closeOpenStatements();
            if ($transactionStarted) {
                http_response_code(500);
                exit('Unable to safely update budgets.');
            }
            $message = $e->getMessage();
            $messageType = "danger";
        } catch (Throwable $e) {
            $rollbackTransaction();
            $closeOpenStatements();
            error_log('Budget update error: ' . $e->getMessage());
            if ($transactionStarted) {
                http_response_code(500);
                exit('Unable to safely update budgets.');
            }
            $message = 'Unable to update budgets. Please try again.';
            $messageType = "danger";
        }
    } else {
        $message = $updateError;
        $messageType = "danger";
    }
}

try {
    $catStmt = $prepareStatement("
        SELECT category_id, category_name, type, icon, color
        FROM categories
        WHERE user_id = ? AND type = 'EXPENSE'
        ORDER BY category_name
    ");
    $bindStatement($catStmt, "i", $user_id);
    $executeStatement($catStmt);
    $catResult = $getStatementResult($catStmt);
    $expenseCategories = $catResult->fetch_all(MYSQLI_ASSOC);
    $catResult->free();
    $closeStatement($catStmt);

    $budgetMap = [];
    $budgetStmt = $prepareStatement("
        SELECT b.category_id, b.monthly_limit
        FROM budgets b
        JOIN categories c
            ON c.category_id = b.category_id
        WHERE c.user_id = ?
        AND c.type = 'EXPENSE'
        AND b.month_year = ?
    ");
    $bindStatement($budgetStmt, "is", $user_id, $selected_month);
    $executeStatement($budgetStmt);
    $budgetResult = $getStatementResult($budgetStmt);
    while ($budget = $budgetResult->fetch_assoc()) {
        $budgetMap[(int)$budget['category_id']] = $budget['monthly_limit'];
    }
    $budgetResult->free();
    $closeStatement($budgetStmt);
} catch (Throwable $e) {
    $closeOpenStatements();
    error_log('Budget page load error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load budgets.');
}

$selectedMonthDate = DateTimeImmutable::createFromFormat('!Y-m-d', $selected_month);
$prevMonth = $selectedMonthDate->modify('-1 month')->format('Y-m-01');
$nextMonth = $selectedMonthDate->modify('+1 month')->format('Y-m-01');
if (
    ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' &&
    $message === '' &&
    isset($_GET['success']) &&
    $_GET['success'] === '1'
) {
    $message = "✅ Budgets updated successfully!";
    $messageType = "success";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Set Budgets</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/assets/css/style.css'); ?>">
    <style>
        body { background: #f4f6f9; padding-bottom: 70px; }
        .card { border-radius: 15px; border: none; }
        .back-btn { border-radius: 50px; padding: 8px 20px; }
        .budget-input { max-width: 140px; display: inline-block; }
        .budget-action-cell { min-width: 170px; white-space: nowrap; }
        .table th { font-weight: 600; color: #495057; }
        .category-row:hover { background-color: #f8f9fa; }
        .month-nav-btn {
            border-radius: 50px;
            padding: 5px 15px;
            font-size: 14px;
        }
        .current-month-badge {
            background: #e9ecef;
            padding: 5px 15px;
            border-radius: 50px;
            font-size: 14px;
            font-weight: 600;
        }
        .icon-preview { font-size: 20px; }
        .budget-summary {
            background: #f8f9fa;
            border-radius: 10px;
            padding: 10px 15px;
        }
        .color-dot {
            display: inline-block;
            width: 12px;
            height: 12px;
            border-radius: 50%;
            margin-right: 8px;
        }
        .empty-state { padding: 60px 20px; }
    </style>
</head>
<body>
<?php include 'header_nav.php'; ?>

<div class="container mt-3">
    <!-- Header -->
    <div class="d-flex align-items-center mb-4">
        <a href="index.php" class="btn btn-outline-secondary back-btn me-3">
            <i class="bi bi-arrow-left"></i> Back
        </a>
        <h5 class="fw-bold mb-0"><i class="bi bi-wallet2"></i> Set Monthly Budgets</h5>
    </div>

    <!-- Alert Messages -->
    <?php if($message): ?>
        <div class="alert alert-<?php echo $escapeHtml($messageType); ?> alert-dismissible fade show" role="alert">
            <?php echo $escapeHtml($message); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- ========================================== -->
    <!-- MONTH NAVIGATION -->
    <!-- ========================================== -->
    <div class="card shadow-sm mb-4">
        <div class="card-body d-flex justify-content-between align-items-center flex-wrap">
            <div>
                <a href="set_budget.php?month=<?php echo $escapeHtml($prevMonth); ?>" class="btn btn-outline-secondary month-nav-btn">
                    <i class="bi bi-chevron-left"></i> Previous
                </a>
                <span class="current-month-badge ms-2 me-2">
                    <i class="bi bi-calendar3"></i> <?php echo $escapeHtml(date('F Y', strtotime($selected_month))); ?>
                </span>
                <?php if($selected_month < $currentMonth): ?>
                    <span class="badge bg-warning text-dark">Past Month</span>
                <?php elseif($selected_month == $currentMonth): ?>
                    <span class="badge bg-success">Current Month</span>
                <?php else: ?>
                    <span class="badge bg-info">Future Month</span>
                <?php endif; ?>
                <a href="set_budget.php?month=<?php echo $escapeHtml($nextMonth); ?>" class="btn btn-outline-secondary month-nav-btn ms-2">
                    Next <i class="bi bi-chevron-right"></i>
                </a>
            </div>
            <div class="mt-2 mt-sm-0">
                <a href="set_budget.php" class="btn btn-outline-primary btn-sm">
                    <i class="bi bi-arrow-clockwise"></i> Go to Current Month
                </a>
            </div>
        </div>
    </div>

    <!-- ========================================== -->
    <!-- BUDGET FORM -->
    <!-- ========================================== -->
    <?php if (count($expenseCategories) > 0): ?>
        <div class="card shadow-sm mb-4">
            <div class="card-header bg-white fw-bold">
                <i class="bi bi-plus-circle"></i> Add New Budget
            </div>
            <div class="card-body">
                <form method="POST" action="set_budget.php?month=<?php echo urlencode($selected_month); ?>">
                    <input type="hidden" name="csrf_token" value="<?php echo $escapeHtml($csrfToken); ?>">
                    <input type="hidden" name="month_year" value="<?php echo $escapeHtml($selected_month); ?>">
                    <div class="row g-3 align-items-end">
                    <div class="col-md-4">
                        <label for="newBudgetCategory" class="form-label">New Budget Name</label>
                        <input type="text" id="newBudgetCategory" name="new_category_name" class="form-control" placeholder="e.g. Emergency Fund" maxlength="100" required>
                    </div>
                    <div class="col-md-3">
                        <label for="newBudgetIcon" class="form-label">Symbol</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-wallet2" data-new-budget-icon-preview></i></span>
                            <select id="newBudgetIcon" name="new_category_icon" class="form-select">
                                <?php foreach ($budgetIcons as $iconClass => $iconLabel): ?>
                                    <option value="<?php echo $escapeHtml($iconClass); ?>"><?php echo $escapeHtml($iconLabel); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <label for="newBudgetLimit" class="form-label">Monthly Limit (LKR)</label>
                        <input type="number" id="newBudgetLimit" name="new_limit" class="form-control" min="0.01" step="0.01" placeholder="Enter amount" required>
                    </div>
                    <div class="col-md-2 d-grid">
                        <button type="submit" name="add_budget" class="btn btn-primary">
                            <i class="bi bi-plus-lg"></i> Add Budget
                        </button>
                    </div>
                    </div>
                </form>
                <small class="text-muted">Enter a new budget name and amount. It will be saved immediately as an expense category.</small>
            </div>
        </div>
        <div class="card shadow-sm">
            <div class="card-header bg-white fw-bold d-flex justify-content-between align-items-center">
                <span><i class="bi bi-pencil"></i> Set Spending Limits</span>
                <span class="text-muted" style="font-size: 13px; font-weight: normal;">
                    Enter 0 or leave empty to remove the budget
                </span>
            </div>
            <div class="card-body">
                <form method="POST" action="set_budget.php?month=<?php echo urlencode($selected_month); ?>" id="budgetForm">
                    <input type="hidden" name="csrf_token" value="<?php echo $escapeHtml($csrfToken); ?>">
                    <input type="hidden" name="month_year" value="<?php echo $escapeHtml($selected_month); ?>">
                    
                    <div class="table-responsive">
                        <table class="table table-hover align-middle">
                            <thead class="table-light">
                                <tr>
                                    <th style="width: 50px;">#</th>
                                    <th>Icon</th>
                                    <th>Category</th>
                                    <th>Color</th>
                                    <th style="width: 200px;">Monthly Limit (LKR)</th>
                                    <th style="width: 170px; min-width: 170px;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php 
                                $count = 1;
                                foreach($expenseCategories as $cat):
                                    $currentLimit = isset($budgetMap[$cat['category_id']]) ? $budgetMap[$cat['category_id']] : '';
                                    $categoryIcon = isset($budgetIcons[$cat['icon'] ?? '']) ? $cat['icon'] : 'bi-wallet2';
                                    $categoryColor = is_string($cat['color']) && preg_match('/^#([a-fA-F0-9]{3}|[a-fA-F0-9]{6})$/D', $cat['color'])
                                        ? $cat['color']
                                        : '#1464ff';
                                ?>
                                    <tr class="category-row">
                                        <td><?php echo $count++; ?></td>
                                        <td>
                                            <div class="input-group input-group-sm">
                                                <span class="input-group-text"><i class="bi <?php echo $escapeHtml($categoryIcon); ?>" data-budget-icon-preview="<?php echo (int)$cat['category_id']; ?>"></i></span>
                                                <select name="budget_icon[<?php echo (int)$cat['category_id']; ?>]" class="form-select budget-icon-select d-none" data-budget-icon-select="<?php echo (int)$cat['category_id']; ?>" aria-label="Select icon for <?php echo $escapeHtml($cat['category_name']); ?>" <?php echo $currentLimit > 0 ? 'disabled' : ''; ?>>
                                                    <?php foreach ($budgetIcons as $iconClass => $iconLabel): ?>
                                                                        <option value="<?php echo $escapeHtml($iconClass); ?>" <?php echo $categoryIcon === $iconClass ? 'selected' : ''; ?>><?php echo $escapeHtml($iconLabel); ?></option>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                        </td>
                                        <td>
                                            <input type="text" name="budget_name[<?php echo (int)$cat['category_id']; ?>]" class="form-control-plaintext fw-bold budget-name-input" data-budget-name="<?php echo (int)$cat['category_id']; ?>" value="<?php echo $escapeHtml($cat['category_name']); ?>" readonly maxlength="100">
                                        </td>
                                        <td>
                                            <div class="d-flex align-items-center gap-2">
                                                <input type="color" name="budget_color[<?php echo (int)$cat['category_id']; ?>]" value="<?php echo $escapeHtml($categoryColor); ?>" id="color_<?php echo (int)$cat['category_id']; ?>" class="form-control form-control-color" style="width:48px; padding:2px; height:36px;">
                                                <span class="color-dot" id="color_dot_<?php echo (int)$cat['category_id']; ?>" style="background-color: <?php echo $escapeHtml($categoryColor); ?>;"></span>
                                                <small class="text-muted" id="color_text_<?php echo (int)$cat['category_id']; ?>"><?php echo $escapeHtml($categoryColor); ?></small>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="input-group">
                                                <span class="input-group-text">LKR</span>
                                                                <input type="number" step="0.01" name="budget[<?php echo (int)$cat['category_id']; ?>]"
                                                                         class="form-control budget-input"
                                                                         placeholder="0.00" min="0"
                                                                         id="budget_<?php echo (int)$cat['category_id']; ?>"
                                                                         readonly
                                                                         value="<?php echo $escapeHtml((string)$currentLimit); ?>">
                                            </div>
                                        </td>
                                        <td class="budget-action-cell">
                                            <?php if($currentLimit > 0): ?>
                                                <span class="badge bg-success"><i class="bi bi-check-circle"></i> Set</span>
                                            <?php else: ?>
                                                <span class="badge bg-secondary"><i class="bi bi-dash-circle"></i> Not Set</span>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-sm btn-outline-primary ms-1" data-budget-row-edit="<?php echo (int)$cat['category_id']; ?>" title="Edit budget" aria-label="Edit <?php echo $escapeHtml($cat['category_name']); ?> budget">
                                                <i class="bi bi-pencil"></i>
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    
                    <!-- Submit Button -->
                    <div class="d-grid gap-2 d-md-flex justify-content-md-end mt-3">
                        <button type="submit" name="update_budgets" class="btn btn-success btn-lg px-5 rounded-pill">
                            <i class="bi bi-save"></i> Save All Budgets
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Budget Summary -->
        <div class="budget-summary mt-3 d-flex justify-content-between align-items-center flex-wrap">
            <div>
                <i class="bi bi-info-circle"></i> 
                    <strong>Total Categories:</strong> <?php echo count($expenseCategories); ?> 
                <span class="ms-3"><strong>With Budgets Set:</strong> 
                    <?php 
                    $setCount = 0;
                    foreach($budgetMap as $limit) {
                        if($limit > 0) $setCount++;
                    }
                    echo $setCount;
                    ?>
                </span>
            </div>
            <div>
                <button type="submit" form="budgetForm" name="clear_all_budgets" value="1" data-confirm="Set all budgets to 0? This will remove all budget limits for this month." class="btn btn-link text-danger p-0" style="font-size: 13px;">
                    <i class="bi bi-arrow-counterclockwise"></i> Clear all budgets (set to 0)
                </button>
            </div>
        </div>

    <?php else: ?>
        <!-- No Expense Categories -->
        <div class="card shadow-sm">
            <div class="card-body text-center py-5 empty-state">
                <i class="bi bi-tags fs-1 text-muted d-block mb-3"></i>
                <h6>No Expense Categories Found!</h6>
                <p class="text-muted">You need to create at least one <strong>EXPENSE</strong> category before setting budgets.</p>
                <a href="manage_categories.php" class="btn btn-primary">
                    <i class="bi bi-plus-circle"></i> Manage Categories
                </a>
            </div>
        </div>
    <?php endif; ?>

    <!-- Quick Info -->
    <div class="alert alert-info mt-3" role="alert">
        <i class="bi bi-lightbulb"></i> 
        <strong>How it works:</strong> 
        Once you set a budget, the system will <strong>automatically generate alerts</strong> when you spend <strong>80%</strong> and <strong>100%</strong> of your limit. 
        These alerts will appear on your dashboard!
    </div>
</div>

<!-- Bottom Navigation -->
<div class="bottom-nav">
    <?php $currentPage = basename($_SERVER['PHP_SELF']); ?>
    <div class="nav-container">
        <a href="index.php" class="nav-item <?php echo $currentPage === 'index.php' ? 'active' : ''; ?>"><i class="bi bi-house-fill"></i><span>Home</span></a>
        <a href="add_transaction.php" class="nav-item <?php echo in_array($currentPage, ['add_transaction.php', 'edit_transaction.php'], true) ? 'active' : ''; ?>"><i class="bi bi-plus-circle-fill"></i><span>Add</span></a>
        <a href="transfer.php" class="nav-item <?php echo $currentPage === 'transfer.php' ? 'active' : ''; ?>"><i class="bi bi-arrow-left-right"></i><span>Transfer</span></a>
        <a href="manage_accounts.php" class="nav-item <?php echo $currentPage === 'manage_accounts.php' ? 'active' : ''; ?>"><i class="bi bi-wallet-fill"></i><span>Accounts</span></a>
        <a href="set_budget.php" class="nav-item <?php echo $currentPage === 'set_budget.php' ? 'active' : ''; ?>"><i class="bi bi-wallet2"></i><span>Budget</span></a>
        <a href="savings_goals.php" class="nav-item <?php echo $currentPage === 'savings_goals.php' ? 'active' : ''; ?>"><i class="bi bi-graph-up-arrow"></i><span>Goals</span></a>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/js/bootstrap.bundle.min.js"></script>
<script src="app.js"></script>
</body>
</html>