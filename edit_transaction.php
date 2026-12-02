<?php
include 'config.php';
$user_id = (int)require_login();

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
$closeStatement = static function (mysqli_stmt $statement) use (&$openStatements): void {
    $statement->close();
    unset($openStatements[spl_object_id($statement)]);
};
$closeOpenStatements = static function () use (&$openStatements): void {
    foreach ($openStatements as $statement) {
        $statement->close();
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

if (
    !isset($_SESSION['edit_transaction_csrf_token']) ||
    !is_string($_SESSION['edit_transaction_csrf_token']) ||
    !preg_match('/^[a-f0-9]{64}$/', $_SESSION['edit_transaction_csrf_token'])
) {
    $_SESSION['edit_transaction_csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['edit_transaction_csrf_token'];

// ==========================================
// CHECK IF ID IS PROVIDED
// ==========================================
$requestedTransactionId = $_GET['id'] ?? null;
$transaction_id = is_string($requestedTransactionId)
    ? filter_var($requestedTransactionId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;

if ($transaction_id === false || $transaction_id === null) {
    header("Location: index.php");
    exit();
}

// ==========================================
// FETCH THE TRANSACTION TO EDIT
// ==========================================
try {
    $stmt = $prepareStatement("
        SELECT
            t.transaction_id,
            t.account_id,
            t.category_id,
            t.amount,
            t.transaction_date,
            t.payment_method,
            t.note,
            c.type AS category_type
        FROM transactions t
        JOIN categories c
            ON t.category_id = c.category_id
        JOIN accounts a
            ON t.account_id = a.account_id
        WHERE t.transaction_id = ?
        AND a.user_id = ?
        AND c.user_id = ?
    ");
    $bindStatement($stmt, "iii", $transaction_id, $user_id, $user_id);
    $executeStatement($stmt);
    $result = $stmt->get_result();
    if (!$result) {
        throw new RuntimeException($stmt->error);
    }
    $transaction = $result->fetch_assoc();
    $closeStatement($stmt);

    if (!$transaction) {
        header("Location: index.php");
        exit();
    }

    $accountStmt = $prepareStatement("
        SELECT account_id, account_name, current_balance
        FROM accounts
        WHERE user_id = ?
        ORDER BY account_name
    ");
    $bindStatement($accountStmt, "i", $user_id);
    $executeStatement($accountStmt);
    $accountResult = $accountStmt->get_result();
    if (!$accountResult) {
        throw new RuntimeException($accountStmt->error);
    }
    $accounts = $accountResult->fetch_all(MYSQLI_ASSOC);
    $closeStatement($accountStmt);

    $catStmt = $prepareStatement("
        SELECT category_id, category_name, type
        FROM categories
        WHERE user_id = ?
        ORDER BY type, category_name
    ");
    $bindStatement($catStmt, "i", $user_id);
    $executeStatement($catStmt);
    $catResult = $catStmt->get_result();
    if (!$catResult) {
        throw new RuntimeException($catStmt->error);
    }
    $categories = $catResult->fetch_all(MYSQLI_ASSOC);
    $closeStatement($catStmt);
} catch (Throwable $e) {
    $closeOpenStatements();
    error_log("Edit transaction load error: " . $e->getMessage());
    http_response_code(500);
    exit("Unable to load this transaction.");
}

$message = '';

// ==========================================
// HANDLE FORM SUBMISSION (UPDATE)
// ==========================================
if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $updateSucceeded = false;
    $transactionStarted = false;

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
        $new_date = $_POST['transaction_date'] ?? null;
        $methodInput = $_POST['payment_method'] ?? null;
        $noteInput = $_POST['note'] ?? '';

        $new_account_id = is_string($accountInput)
            ? filter_var($accountInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        $new_category_id = is_string($categoryInput)
            ? filter_var($categoryInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;

        if ($new_account_id === false || $new_category_id === false) {
            $message = "Please select a valid account and category.";
        } elseif (!is_string($amountInput) || !preg_match('/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/D', $amountInput)) {
            $message = "Enter a positive amount with no more than two decimal places.";
        } else {
            $amountParts = explode('.', $amountInput, 2);
            $wholePart = ltrim($amountParts[0], '0');
            $wholePart = $wholePart === '' ? '0' : $wholePart;
            if (strlen($wholePart) > 8) {
                $message = "The amount exceeds the allowed maximum.";
            } else {
                $fractionPart = str_pad($amountParts[1] ?? '', 2, '0');
                $new_amount = $wholePart . '.' . $fractionPart;
                $new_amount_cents = $decimalToCents($new_amount);
                if ($new_amount_cents <= 0) {
                    $message = "The amount must be greater than zero.";
                }
            }
        }

        if ($message === '') {
            if (
                !is_string($new_date) ||
                !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $new_date)
            ) {
                $message = "Please select a valid transaction date.";
            } else {
                $transactionDate = DateTimeImmutable::createFromFormat('!Y-m-d', $new_date);
                $dateErrors = DateTimeImmutable::getLastErrors();
                $hasDateErrors = $dateErrors !== false &&
                    ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0);
                if (
                    !$transactionDate ||
                    $hasDateErrors ||
                    $transactionDate->format('Y-m-d') !== $new_date ||
                    (int)$transactionDate->format('Y') < 1000
                ) {
                    $message = "Please select a valid transaction date.";
                }
            }
        }

        $allowedMethods = ['Cash', 'Card', 'Bank Transfer'];
        if ($message === '') {
            if (!is_string($methodInput) || !in_array(trim($methodInput), $allowedMethods, true)) {
                $message = "Please select a valid payment method.";
            } else {
                $new_method = trim($methodInput);
            }
        }

        if ($message === '') {
            if (!is_string($noteInput)) {
                $message = "Please enter a valid note.";
            } else {
                $new_note = trim($noteInput);
                if (strlen($new_note) > 65535) {
                    $message = "The note is too long.";
                }
            }
        }

        if ($message === '') {
            try {
                // Validate category ownership and determine its authoritative type.
                $categoryStmt = $prepareStatement("
                    SELECT type
                    FROM categories
                    WHERE category_id = ?
                    AND user_id = ?
                    LIMIT 1
                ");
                $bindStatement($categoryStmt, "ii", $new_category_id, $user_id);
                $executeStatement($categoryStmt);
                $categoryResult = $categoryStmt->get_result();
                if (!$categoryResult) {
                    throw new RuntimeException($categoryStmt->error);
                }
                $category = $categoryResult->fetch_assoc();
                $closeStatement($categoryStmt);

                if (!$category) {
                    throw new DomainException("The selected category is invalid.");
                }
                $new_category_type = $category['type'];

                // Validate account ownership before opening the financial transaction.
                $accountCheckStmt = $prepareStatement("
                    SELECT account_id
                    FROM accounts
                    WHERE account_id = ?
                    AND user_id = ?
                    LIMIT 1
                ");
                $bindStatement($accountCheckStmt, "ii", $new_account_id, $user_id);
                $executeStatement($accountCheckStmt);
                $accountCheckResult = $accountCheckStmt->get_result();
                if (!$accountCheckResult) {
                    throw new RuntimeException($accountCheckStmt->error);
                }
                $accountValid = $accountCheckResult->num_rows > 0;
                $closeStatement($accountCheckStmt);

                if (!$accountValid) {
                    throw new DomainException("The selected account is invalid.");
                }

                // Lock and re-read all financial records before calculating balances.
                if (!$conn->begin_transaction()) {
                    throw new RuntimeException($conn->error);
                }
                $transactionStarted = true;

                $currentTransactionStmt = $prepareStatement("
                    SELECT t.account_id, t.amount, c.type AS category_type
                    FROM transactions t
                    JOIN categories c
                        ON t.category_id = c.category_id
                    JOIN accounts a
                        ON t.account_id = a.account_id
                    WHERE t.transaction_id = ?
                    AND a.user_id = ?
                    AND c.user_id = ?
                    FOR UPDATE
                ");
                $bindStatement($currentTransactionStmt, "iii", $transaction_id, $user_id, $user_id);
                $executeStatement($currentTransactionStmt);
                $currentTransactionResult = $currentTransactionStmt->get_result();
                if (!$currentTransactionResult) {
                    throw new RuntimeException($currentTransactionStmt->error);
                }
                $currentTransaction = $currentTransactionResult->fetch_assoc();
                $closeStatement($currentTransactionStmt);

                if (!$currentTransaction) {
                    throw new DomainException("This transaction is no longer available.");
                }

                $old_account_id = (int)$currentTransaction['account_id'];
                $old_amount_cents = $decimalToCents((string)$currentTransaction['amount']);
                $old_category_type = $currentTransaction['category_type'];

                $selectedCategoryStmt = $prepareStatement("
                    SELECT type
                    FROM categories
                    WHERE category_id = ?
                    AND user_id = ?
                    FOR UPDATE
                ");
                $bindStatement($selectedCategoryStmt, "ii", $new_category_id, $user_id);
                $executeStatement($selectedCategoryStmt);
                $selectedCategoryResult = $selectedCategoryStmt->get_result();
                if (!$selectedCategoryResult) {
                    throw new RuntimeException($selectedCategoryStmt->error);
                }
                $selectedCategory = $selectedCategoryResult->fetch_assoc();
                $closeStatement($selectedCategoryStmt);
                if (!$selectedCategory) {
                    throw new DomainException("The selected category is no longer available.");
                }
                $new_category_type = $selectedCategory['type'];

                $accountLockStmt = $prepareStatement("
                    SELECT account_id, current_balance
                    FROM accounts
                    WHERE user_id = ?
                    AND account_id IN (?, ?)
                    ORDER BY account_id
                    FOR UPDATE
                ");
                $bindStatement($accountLockStmt, "iii", $user_id, $old_account_id, $new_account_id);
                $executeStatement($accountLockStmt);
                $accountLockResult = $accountLockStmt->get_result();
                if (!$accountLockResult) {
                    throw new RuntimeException($accountLockStmt->error);
                }
                $accountBalances = [];
                while ($lockedAccount = $accountLockResult->fetch_assoc()) {
                    $accountBalances[(int)$lockedAccount['account_id']] =
                        $decimalToCents((string)$lockedAccount['current_balance']);
                }
                $closeStatement($accountLockStmt);

                if (
                    !array_key_exists($old_account_id, $accountBalances) ||
                    !array_key_exists($new_account_id, $accountBalances)
                ) {
                    throw new DomainException("The selected account is no longer available.");
                }

                $balanceChanges = [
                    $old_account_id => $old_category_type === 'INCOME'
                        ? -$old_amount_cents
                        : $old_amount_cents
                ];
                $newBalanceChange = $new_category_type === 'INCOME'
                    ? $new_amount_cents
                    : -$new_amount_cents;
                if (array_key_exists($new_account_id, $balanceChanges)) {
                    $balanceChanges[$new_account_id] += $newBalanceChange;
                } else {
                    $balanceChanges[$new_account_id] = $newBalanceChange;
                }

                foreach ($balanceChanges as $accountId => $balanceChange) {
                    if ($accountBalances[$accountId] + $balanceChange < 0) {
                        throw new DomainException("This edit would leave an account with insufficient funds.");
                    }
                }

                $stmt = $prepareStatement("
                    UPDATE transactions t
                    JOIN accounts a
                        ON t.account_id = a.account_id
                    JOIN categories c
                        ON t.category_id = c.category_id
                    SET
                        t.account_id = ?,
                        t.category_id = ?,
                        t.amount = ?,
                        t.transaction_date = ?,
                        t.payment_method = ?,
                        t.note = ?
                    WHERE t.transaction_id = ?
                    AND a.user_id = ?
                    AND c.user_id = ?
                ");
                $bindStatement(
                    $stmt,
                    "iissssiii",
                    $new_account_id,
                    $new_category_id,
                    $new_amount,
                    $new_date,
                    $new_method,
                    $new_note,
                    $transaction_id,
                    $user_id,
                    $user_id
                );
                $executeStatement($stmt);
                $closeStatement($stmt);

                $balanceStmt = $prepareStatement("
                    UPDATE accounts
                    SET current_balance = current_balance + ?
                    WHERE account_id = ?
                    AND user_id = ?
                ");
                foreach ($balanceChanges as $accountId => $balanceChange) {
                    if ($balanceChange === 0) {
                        continue;
                    }

                    $accountId = (int)$accountId;
                    $balanceDecimal = $centsToDecimal($balanceChange);
                    $bindStatement($balanceStmt, "sii", $balanceDecimal, $accountId, $user_id);
                    $executeStatement($balanceStmt);
                    if ($balanceStmt->affected_rows !== 1) {
                        throw new RuntimeException("Account balance update did not affect exactly one row.");
                    }
                }
                $closeStatement($balanceStmt);

                if ($new_category_type === 'EXPENSE') {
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
                    ");
                    $bindStatement($budgetStmt, "iis", $user_id, $new_category_id, $currentMonth);
                    $executeStatement($budgetStmt);
                    $budgetResult = $budgetStmt->get_result();
                    if (!$budgetResult) {
                        throw new RuntimeException($budgetStmt->error);
                    }

                    $budget = $budgetResult->fetch_assoc();
                    $closeStatement($budgetStmt);

                    if ($budget) {
                        $limitCents = $decimalToCents((string)$budget['monthly_limit']);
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
                            AND t.transaction_date >= ?
                            AND t.transaction_date < ?
                        ");
                        $bindStatement(
                            $spentStmt,
                            "iiiss",
                            $user_id,
                            $user_id,
                            $new_category_id,
                            $currentMonth,
                            $nextMonth
                        );
                        $executeStatement($spentStmt);
                        $spentResult = $spentStmt->get_result();
                        if (!$spentResult) {
                            throw new RuntimeException($spentStmt->error);
                        }
                        $spentRow = $spentResult->fetch_assoc();
                        $closeStatement($spentStmt);

                        $totalSpentCents = $decimalToCents((string)$spentRow['total']);
                        $percentage = $limitCents > 0
                            ? ($totalSpentCents / $limitCents) * 100
                            : ($totalSpentCents > 0 ? 101 : 0);

                        if ($percentage > 100) {
                            $notifMsg = "You have EXCEEDED your '{$budget['category_name']}' budget! Spent LKR "
                                . number_format($totalSpentCents / 100, 2)
                                . " / LKR " . number_format($limitCents / 100, 2);
                            $notifTitle = '🚨 Budget Overspent';
                            $notifType = 'WARNING';
                        } elseif ($percentage > 80) {
                            $notifMsg = "You have used " . round($percentage)
                                . "% of your '{$budget['category_name']}' budget. Limit: LKR "
                                . number_format($limitCents / 100, 2);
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
                            $bindStatement($notifStmt, "isss", $user_id, $notifTitle, $notifMsg, $notifType);
                            $executeStatement($notifStmt);
                            $closeStatement($notifStmt);
                        }
                    }
                }

                if (!$conn->commit()) {
                    throw new RuntimeException($conn->error);
                }
                $transactionStarted = false;
                $updateSucceeded = true;
            } catch (DomainException $e) {
                $closeOpenStatements();
                if ($transactionStarted) {
                    try {
                        if (!$conn->rollback()) {
                            error_log("Edit transaction rollback returned false: " . $conn->error);
                        }
                    } catch (Throwable $rollbackError) {
                        error_log("Edit transaction rollback error: " . $rollbackError->getMessage());
                    }
                    $transactionStarted = false;
                }
                $message = $e->getMessage();
            } catch (Throwable $e) {
                $closeOpenStatements();
                if ($transactionStarted) {
                    try {
                        if (!$conn->rollback()) {
                            error_log("Edit transaction rollback returned false: " . $conn->error);
                        }
                    } catch (Throwable $rollbackError) {
                        error_log("Edit transaction rollback error: " . $rollbackError->getMessage());
                    }
                    $transactionStarted = false;
                }
                error_log("Edit transaction update error: " . $e->getMessage());
                $message = "Unable to update the transaction. Please try again.";
            }
        }
    }

    if ($updateSucceeded) {
        $_SESSION['edit_transaction_csrf_token'] = bin2hex(random_bytes(32));
        header("Location: index.php?success=1");
        exit();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Transaction</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <!-- External CSS -->
    <link rel="stylesheet" href="assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/assets/css/style.css'); ?>">
    <style>
        body { background: #f4f6f9; padding-bottom: 70px; }
        .form-label { font-weight: 600; }
        .card { border-radius: 15px; border: none; }
        .btn-primary { border-radius: 50px; padding: 12px; font-weight: 700; }
        .back-btn { border-radius: 50px; padding: 8px 20px; }
        .old-value { font-size: 12px; color: #6c757d; }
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
        <h5 class="fw-bold mb-0">✏️ Edit Transaction</h5>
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
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
                
                <!-- 1. ACCOUNT SELECTION -->
                <div class="mb-3">
                    <label class="form-label"><i class="bi bi-wallet2"></i> Select Account</label>
                    <select name="account_id" class="form-select" required>
                        <option value="">-- Choose Account --</option>
                        <?php foreach ($accounts as $acc):
                            $selected = ($acc['account_id'] == $transaction['account_id']) ? 'selected' : '';
                        ?>
                            <option value="<?php echo $acc['account_id']; ?>" <?php echo $selected; ?>>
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
                            <?php foreach ($categories as $cat):
                                if ($cat['type'] === 'INCOME'):
                                    $selected = ($cat['category_id'] == $transaction['category_id']) ? 'selected' : '';
                            ?>
                                <option value="<?php echo $cat['category_id']; ?>" <?php echo $selected; ?>>
                                    <?php echo htmlspecialchars($cat['category_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                                </option>
                            <?php endif; endforeach; ?>
                        </optgroup>
                        <optgroup label="💸 EXPENSE">
                            <?php foreach ($categories as $cat):
                                if ($cat['type'] === 'EXPENSE'):
                                    $selected = ($cat['category_id'] == $transaction['category_id']) ? 'selected' : '';
                            ?>
                                <option value="<?php echo $cat['category_id']; ?>" <?php echo $selected; ?>>
                                    <?php echo htmlspecialchars($cat['category_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
                                </option>
                            <?php endif; endforeach; ?>
                        </optgroup>
                    </select>
                </div>

                <!-- 3. AMOUNT -->
                <div class="mb-3">
                    <label class="form-label"><i class="bi bi-currency-rupee"></i> Amount (LKR)</label>
                    <input type="number" step="0.01" name="amount" class="form-control" value="<?php echo $transaction['amount']; ?>" min="0.01" required>
                    <small class="old-value">Old amount: LKR <?php echo number_format($transaction['amount'], 2); ?></small>
                </div>

                <!-- 4. DATE -->
                <div class="mb-3">
                    <label class="form-label"><i class="bi bi-calendar3"></i> Date</label>
                    <input type="date" name="transaction_date" class="form-control" value="<?php echo $transaction['transaction_date']; ?>" required>
                </div>

                <!-- 5. PAYMENT METHOD -->
                <div class="mb-3">
                    <label class="form-label"><i class="bi bi-credit-card"></i> Payment Method</label>
                    <select name="payment_method" class="form-select">
                        <option value="Cash" <?php echo ($transaction['payment_method'] == 'Cash') ? 'selected' : ''; ?>>💰 Cash</option>
                        <option value="Card" <?php echo ($transaction['payment_method'] == 'Card') ? 'selected' : ''; ?>>💳 Card</option>
                        <option value="Bank Transfer" <?php echo ($transaction['payment_method'] == 'Bank Transfer') ? 'selected' : ''; ?>>🏦 Bank Transfer</option>
                    </select>
                </div>

                <!-- 6. NOTE (Optional) -->
                <div class="mb-3">
                    <label class="form-label"><i class="bi bi-pencil"></i> Note (Optional)</label>
                    <input type="text" name="note" class="form-control" value="<?php echo htmlspecialchars($transaction['note'] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" placeholder="e.g., Lunch at canteen">
                </div>

                <!-- Submit Button -->
                <button type="submit" class="btn btn-primary w-100">
                    <i class="bi bi-check-circle"></i> Update Transaction
                </button>
            </form>
        </div>
    </div>

    <!-- Quick Tips -->
    <div class="alert alert-info mt-3" role="alert">
        <i class="bi bi-lightbulb"></i> <strong>How it works:</strong> 
        When you update, the old amount is reversed from the old account, and the new amount is applied to the new account. Balances update automatically!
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