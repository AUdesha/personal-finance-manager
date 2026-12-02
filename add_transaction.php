<?php
include 'config.php';
$user_id = (int)require_login();

$csrfSessionKey = 'add_transaction_csrf_token';
if (
    !isset($_SESSION[$csrfSessionKey]) ||
    !is_string($_SESSION[$csrfSessionKey]) ||
    !preg_match('/^[a-f0-9]{64}$/', $_SESSION[$csrfSessionKey])
) {
    $_SESSION[$csrfSessionKey] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION[$csrfSessionKey];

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
                error_log('Add transaction statement close returned false: ' . $statement->error);
            }
        } catch (Throwable $e) {
            error_log('Add transaction statement close error: ' . $e->getMessage());
        }
    }
    $openStatements = [];
};
$decimalToCents = static function (string $value): int {
    if (!preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/D', $value, $matches)) {
        throw new RuntimeException('Invalid decimal value in database.');
    }

    $fraction = str_pad(isset($matches[3]) ? $matches[3] : '', 2, '0');
    $cents = (int)$matches[2] * 100 + (int)$fraction;
    return isset($matches[1]) && $matches[1] === '-' ? -$cents : $cents;
};
$centsToDecimal = static function (int $cents): string {
    $absoluteCents = abs($cents);
    $decimal = intdiv($absoluteCents, 100) . '.' . str_pad((string)($absoluteCents % 100), 2, '0', STR_PAD_LEFT);
    return $cents < 0 ? '-' . $decimal : $decimal;
};

$message = '';
$accounts = [];
$categories = [];

try {
    $categoryCountStmt = $prepareStatement("SELECT COUNT(*) AS total FROM categories WHERE user_id = ?");
    $bindStatement($categoryCountStmt, "i", $user_id);
    $executeStatement($categoryCountStmt);
    $categoryCountResult = $getStatementResult($categoryCountStmt);
    $categoryCountRow = $categoryCountResult->fetch_assoc();
    $categoryCountResult->free();
    $closeStatement($categoryCountStmt);
    $categoryCount = (int)($categoryCountRow['total'] ?? 0);

    if ($categoryCount === 0) {
        $defaultCategories = [
            ['Salary', 'INCOME', 'bi-briefcase', '#159f6e', 'Regular income'],
            ['Other income', 'INCOME', 'bi-cash', '#20c997', 'Additional income'],
            ['Food', 'EXPENSE', 'bi-egg-fried', '#e34d5f', 'Meals and groceries'],
            ['Transport', 'EXPENSE', 'bi-bus-front', '#f08c46', 'Travel and transport'],
            ['Bills', 'EXPENSE', 'bi-phone', '#8f5cff', 'Utilities and subscriptions'],
            ['Shopping', 'EXPENSE', 'bi-cart', '#1464ff', 'Personal and household shopping']
        ];
        $defaultCategoryStmt = $prepareStatement("
            INSERT INTO categories (user_id, category_name, type, icon, color, description)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        foreach ($defaultCategories as $defaultCategory) {
            $bindStatement(
                $defaultCategoryStmt,
                "isssss",
                $user_id,
                $defaultCategory[0],
                $defaultCategory[1],
                $defaultCategory[2],
                $defaultCategory[3],
                $defaultCategory[4]
            );
            $executeStatement($defaultCategoryStmt);
        }
        $closeStatement($defaultCategoryStmt);
    }

    $accountStmt = $prepareStatement("
        SELECT account_id, account_name, current_balance
        FROM accounts
        WHERE user_id = ?
        ORDER BY account_name
    ");
    $bindStatement($accountStmt, "i", $user_id);
    $executeStatement($accountStmt);
    $accountResult = $getStatementResult($accountStmt);
    $accounts = $accountResult->fetch_all(MYSQLI_ASSOC);
    $accountResult->free();
    $closeStatement($accountStmt);

    $catStmt = $prepareStatement("
        SELECT category_id, category_name, type
        FROM categories
        WHERE user_id = ?
        ORDER BY type, category_name
    ");
    $bindStatement($catStmt, "i", $user_id);
    $executeStatement($catStmt);
    $catResult = $getStatementResult($catStmt);
    $categories = $catResult->fetch_all(MYSQLI_ASSOC);
    $catResult->free();
    $closeStatement($catStmt);
} catch (Throwable $e) {
    $closeOpenStatements();
    error_log('Add transaction form load error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load the transaction form.');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $postedCsrfToken = $_POST['csrf_token'] ?? null;
    if (
        !is_string($postedCsrfToken) ||
        !hash_equals($csrfToken, $postedCsrfToken)
    ) {
        $message = "Your session could not be verified. Please reload the form and try again.";
    } else {
        $accountInput = $_POST['account_id'] ?? null;
        $categoryInput = $_POST['category_id'] ?? null;
        $amountInput = $_POST['amount'] ?? null;
        $dateInput = $_POST['transaction_date'] ?? null;
        $methodInput = $_POST['payment_method'] ?? null;
        $noteInput = $_POST['note'] ?? '';

        $account_id = is_string($accountInput)
            ? filter_var($accountInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        $category_id = is_string($categoryInput)
            ? filter_var($categoryInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;

        if ($account_id === false || $category_id === false) {
            $message = "Please select a valid account and category.";
        } elseif (
            !is_string($amountInput) ||
            !preg_match('/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/D', $amountInput)
        ) {
            $message = "Enter a positive amount with no more than two decimal places.";
        } else {
            $amountParts = explode('.', $amountInput, 2);
            $wholePart = ltrim($amountParts[0], '0');
            $wholePart = $wholePart === '' ? '0' : $wholePart;
            $fractionPart = str_pad($amountParts[1] ?? '', 2, '0');
            $amount = $wholePart . '.' . $fractionPart;
            $amountCents = $decimalToCents($amount);
            if ($amountCents <= 0) {
                $message = "The amount must be greater than zero.";
            }
        }

        if ($message === '') {
            if (!is_string($dateInput) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $dateInput)) {
                $message = "Please select a valid transaction date.";
            } else {
                $transactionDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dateInput);
                $dateErrors = DateTimeImmutable::getLastErrors();
                $hasDateErrors = $dateErrors !== false &&
                    ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0);
                if (
                    !$transactionDate ||
                    $hasDateErrors ||
                    $transactionDate->format('Y-m-d') !== $dateInput ||
                    (int)$transactionDate->format('Y') < 1000
                ) {
                    $message = "Please select a valid transaction date.";
                } else {
                    $date = $dateInput;
                }
            }
        }

        $allowedMethods = ['Cash', 'Card', 'Bank Transfer'];
        if ($message === '') {
            if (!is_string($methodInput) || !in_array(trim($methodInput), $allowedMethods, true)) {
                $message = "Please select a valid payment method.";
            } else {
                $method = trim($methodInput);
            }
        }

        if ($message === '') {
            if (!is_string($noteInput)) {
                $message = "Please enter a valid note.";
            } else {
                $note = trim($noteInput);
                if (strlen($note) > 65535) {
                    $message = "The note is too long.";
                }
            }
        }

        if ($message === '') {
            $transactionStarted = false;
            $rollbackTransaction = static function () use ($conn, &$transactionStarted): void {
                if (!$transactionStarted) {
                    return;
                }

                try {
                    if ($conn->rollback()) {
                        $transactionStarted = false;
                    } else {
                        error_log('Add transaction rollback returned false: ' . $conn->error);
                    }
                } catch (Throwable $rollbackError) {
                    error_log('Add transaction rollback error: ' . $rollbackError->getMessage());
                }
            };

            try {
                if (!$conn->begin_transaction()) {
                    throw new RuntimeException($conn->error);
                }
                $transactionStarted = true;

                $accountCheckStmt = $prepareStatement("
                    SELECT current_balance
                    FROM accounts
                    WHERE account_id = ?
                    AND user_id = ?
                    FOR UPDATE
                ");
                $bindStatement($accountCheckStmt, "ii", $account_id, $user_id);
                $executeStatement($accountCheckStmt);
                $accountResult = $getStatementResult($accountCheckStmt);
                $account = $accountResult->fetch_assoc();
                $accountResult->free();
                $closeStatement($accountCheckStmt);

                if (!$account) {
                    throw new DomainException("The selected account is invalid.");
                }

                $categoryCheckStmt = $prepareStatement("
                    SELECT type
                    FROM categories
                    WHERE category_id = ?
                    AND user_id = ?
                    FOR UPDATE
                ");
                $bindStatement($categoryCheckStmt, "ii", $category_id, $user_id);
                $executeStatement($categoryCheckStmt);
                $categoryResult = $getStatementResult($categoryCheckStmt);
                $category = $categoryResult->fetch_assoc();
                $categoryResult->free();
                $closeStatement($categoryCheckStmt);

                if (!$category || !in_array($category['type'], ['INCOME', 'EXPENSE'], true)) {
                    throw new DomainException("The selected category is invalid.");
                }

                $categoryType = $category['type'];
                $accountBalanceCents = $decimalToCents((string)$account['current_balance']);
                if ($categoryType === 'EXPENSE' && $amountCents > $accountBalanceCents) {
                    $availableBalance = $centsToDecimal($accountBalanceCents);
                    throw new DomainException(
                        "Insufficient funds. Available balance: LKR " .
                        number_format((float)$availableBalance, 2) . "."
                    );
                }

                $transactionStmt = $prepareStatement("
                    INSERT INTO transactions
                    (account_id, category_id, amount, transaction_date, payment_method, note)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $bindStatement(
                    $transactionStmt,
                    "iissss",
                    $account_id,
                    $category_id,
                    $amount,
                    $date,
                    $method,
                    $note
                );
                $executeStatement($transactionStmt);
                if ($transactionStmt->affected_rows !== 1) {
                    throw new RuntimeException('Transaction insert did not affect exactly one row.');
                }
                $closeStatement($transactionStmt);

                $balanceChangeCents = $categoryType === 'INCOME' ? $amountCents : -$amountCents;
                $balanceChange = $centsToDecimal($balanceChangeCents);
                $balanceStmt = $prepareStatement("
                    UPDATE accounts
                    SET current_balance = current_balance + ?
                    WHERE account_id = ?
                    AND user_id = ?
                ");
                $bindStatement($balanceStmt, "sii", $balanceChange, $account_id, $user_id);
                $executeStatement($balanceStmt);
                if ($balanceStmt->affected_rows !== 1) {
                    throw new RuntimeException('Account balance update did not affect exactly one row.');
                }
                $closeStatement($balanceStmt);

                if ($categoryType === 'EXPENSE') {
                    $currentMonth = $transactionDate->modify('first day of this month')->format('Y-m-d');
                    $nextMonth = $transactionDate->modify('first day of next month')->format('Y-m-d');
                    $budgetStmt = $prepareStatement("
                        SELECT b.monthly_limit, c.category_name
                        FROM budgets b
                        JOIN categories c
                            ON b.category_id = c.category_id
                        WHERE c.user_id = ?
                        AND b.category_id = ?
                        AND b.month_year = ?
                        AND c.type = 'EXPENSE'
                        LIMIT 1
                    ");
                    $bindStatement($budgetStmt, "iis", $user_id, $category_id, $currentMonth);
                    $executeStatement($budgetStmt);
                    $budgetResult = $getStatementResult($budgetStmt);
                    $budget = $budgetResult->fetch_assoc();
                    $budgetResult->free();
                    $closeStatement($budgetStmt);

                    if ($budget) {
                        $spentStmt = $prepareStatement("
                            SELECT COALESCE(SUM(t.amount), 0) AS total
                            FROM transactions t
                            JOIN accounts a
                                ON a.account_id = t.account_id
                            JOIN categories c
                                ON c.category_id = t.category_id
                            WHERE a.user_id = ?
                            AND c.user_id = ?
                            AND c.category_id = ?
                            AND c.type = 'EXPENSE'
                            AND t.transaction_date >= ?
                            AND t.transaction_date < ?
                        ");
                        $bindStatement(
                            $spentStmt,
                            "iiiss",
                            $user_id,
                            $user_id,
                            $category_id,
                            $currentMonth,
                            $nextMonth
                        );
                        $executeStatement($spentStmt);
                        $spentResult = $getStatementResult($spentStmt);
                        $spentRow = $spentResult->fetch_assoc();
                        $spentResult->free();
                        $closeStatement($spentStmt);

                        $totalSpent = (float)($spentRow['total'] ?? 0);
                        $limit = (float)$budget['monthly_limit'];
                        $percentage = $limit > 0
                            ? ($totalSpent / $limit) * 100
                            : ($totalSpent > 0 ? 101 : 0);

                        if ($percentage > 100) {
                            $notifMsg = "You have EXCEEDED your '{$budget['category_name']}' budget! Spent LKR "
                                . number_format($totalSpent, 2)
                                . " / LKR " . number_format($limit, 2);
                            $notifTitle = '🚨 Budget Overspent';
                            $notifType = 'WARNING';
                        } elseif ($percentage > 80) {
                            $notifMsg = "You have used " . round($percentage)
                                . "% of your '{$budget['category_name']}' budget. Limit: LKR "
                                . number_format($limit, 2);
                            $notifTitle = '⚠️ Budget Alert';
                            $notifType = 'WARNING';
                        } else {
                            $notifMsg = '';
                        }

                        if ($notifMsg !== '') {
                            $notifStmt = $prepareStatement("
                                INSERT INTO notifications (user_id, title, message, type)
                                VALUES (?, ?, ?, ?)
                            ");
                            $bindStatement(
                                $notifStmt,
                                "isss",
                                $user_id,
                                $notifTitle,
                                $notifMsg,
                                $notifType
                            );
                            $executeStatement($notifStmt);
                            if ($notifStmt->affected_rows !== 1) {
                                throw new RuntimeException('Budget notification insert did not affect exactly one row.');
                            }
                            $closeStatement($notifStmt);
                        }
                    }
                }

                $newCsrfToken = bin2hex(random_bytes(32));
                if (!$conn->commit()) {
                    throw new RuntimeException($conn->error);
                }
                $transactionStarted = false;

                $_SESSION[$csrfSessionKey] = $newCsrfToken;
                header("Location: index.php?success=1");
                exit();
            } catch (DomainException $e) {
                $rollbackTransaction();
                $closeOpenStatements();
                $message = $e->getMessage();
            } catch (Throwable $e) {
                $rollbackTransaction();
                $closeOpenStatements();
                error_log('Add transaction save error: ' . $e->getMessage());
                $message = "Unable to save the transaction. Please try again.";
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add New Income and Expense</title>
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/css/bootstrap.min.css" rel="stylesheet">
    
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- External CSS -->
    <link rel="stylesheet" href="assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/assets/css/style.css'); ?>">
    
    <style>
        body { background: #f4f6f9; padding-bottom: 70px; }
        .form-label { font-weight: 600; }
        .card { border-radius: 15px; border: none; }
        .btn-success { border-radius: 50px; padding: 12px; font-weight: 700; }
        .back-btn { border-radius: 50px; padding: 8px 20px; }
    </style>
</head>
<body>
<?php include 'header_nav.php'; ?>

<div class="container mt-3">
    <!-- Header with Back Button -->
    <div class="d-flex align-items-center mb-4">
        <a href="index.php" class="btn btn-outline-secondary back-btn me-3">
            <i class="bi bi-arrow-left"></i> Back
        </a>
        <h5 class="fw-bold mb-0">➕ Add New Income and Expense</h5>
    </div>

    <!-- Error Messages -->
    <?php if($message): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="bi bi-exclamation-circle-fill"></i> <?php echo htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- Form Card -->
    <div class="card shadow-sm">
        <div class="card-body">
            <form method="POST" id="transactionForm">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                
                <!-- 1. ACCOUNT SELECTION -->
                <div class="mb-3">
                    <label class="form-label"><i class="bi bi-wallet2"></i> Select Account</label>
                    <select name="account_id" class="form-select" required>
                        <option value="">-- Choose Account --</option>
                        <?php foreach ($accounts as $acc): ?>
                            <option value="<?php echo (int)$acc['account_id']; ?>">
                                <?php echo htmlspecialchars($acc['account_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                                (LKR <?php echo number_format($acc['current_balance'], 2); ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <small class="text-muted">Which account did this transaction use?</small>
                </div>

                <!-- 2. CATEGORY SELECTION -->
                <div class="mb-3">
                    <label class="form-label"><i class="bi bi-tags"></i> Category</label>
                    <select name="category_id" class="form-select" required>
                        <option value="">-- Select Category --</option>
                        <optgroup label="💰 INCOME">
                            <?php foreach ($categories as $cat): ?>
                                <?php if ($cat['type'] === 'INCOME'): ?>
                                    <option value="<?php echo (int)$cat['category_id']; ?>">
                                        <?php echo htmlspecialchars($cat['category_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                                    </option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </optgroup>
                        <optgroup label="💸 EXPENSE">
                            <?php foreach ($categories as $cat): ?>
                                <?php if ($cat['type'] === 'EXPENSE'): ?>
                                    <option value="<?php echo (int)$cat['category_id']; ?>">
                                        <?php echo htmlspecialchars($cat['category_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                                    </option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </optgroup>
                    </select>
                </div>

                <!-- 3. AMOUNT -->
                <div class="mb-3">
                    <label class="form-label"><i class="bi bi-currency-rupee"></i> Amount (LKR)</label>
                    <input type="number" step="0.01" name="amount" class="form-control" placeholder="0.00" min="0.01" required>
                </div>

                <!-- 4. DATE -->
                <div class="mb-3">
                    <label class="form-label"><i class="bi bi-calendar3"></i> Date</label>
                    <input type="date" name="transaction_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                </div>

                <!-- 5. PAYMENT METHOD -->
                <div class="mb-3">
                    <label class="form-label"><i class="bi bi-credit-card"></i> Payment Method</label>
                    <select name="payment_method" class="form-select">
                        <option value="Cash">💰 Cash</option>
                        <option value="Card">💳 Card</option>
                        <option value="Bank Transfer">🏦 Bank Transfer</option>
                    </select>
                </div>

                <!-- 6. NOTE (Optional) -->
                <div class="mb-3">
                    <label class="form-label"><i class="bi bi-pencil"></i> Note (Optional)</label>
                    <input type="text" name="note" class="form-control" placeholder="e.g., Lunch at canteen, Bus fare">
                </div>

                <!-- Submit Button -->
                <button type="submit" class="btn btn-success w-100">
                    <i class="bi bi-check-circle"></i> Save Transaction
                </button>
            </form>
        </div>
    </div>

    <!-- Quick Tips -->
    <div class="alert alert-info mt-3" role="alert">
        <i class="bi bi-lightbulb"></i> <strong>Pro Tip:</strong> 
        When you select an account, its balance will update automatically when you save a transaction!
    </div>
</div>

<!-- ========================================== -->
<!-- BOTTOM NAVIGATION (FIXED - Same as Home Page) -->
<!-- ========================================== -->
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