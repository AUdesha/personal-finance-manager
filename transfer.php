<?php
include 'config.php';
$user_id = (int)require_login();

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
                error_log('Transfer statement close returned false: ' . $statement->error);
            }
        } catch (Throwable $e) {
            error_log('Transfer statement close error: ' . $e->getMessage());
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
$escapeHtml = static function ($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$csrfSessionKey = 'transfer_csrf_token';
if (
    !isset($_SESSION[$csrfSessionKey]) ||
    !is_string($_SESSION[$csrfSessionKey]) ||
    !preg_match('/^[a-f0-9]{64}$/', $_SESSION[$csrfSessionKey])
) {
    $_SESSION[$csrfSessionKey] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION[$csrfSessionKey];

try {
    $createTransfersStmt = $prepareStatement("
        CREATE TABLE IF NOT EXISTS transfers (
            transfer_id INT AUTO_INCREMENT PRIMARY KEY,
            from_account_id INT NOT NULL,
            to_account_id INT NOT NULL,
            amount DECIMAL(12, 2) NOT NULL,
            transfer_date DATE NOT NULL,
            note TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_transfers_from_account (from_account_id),
            INDEX idx_transfers_to_account (to_account_id),
            CONSTRAINT fk_transfers_from_account FOREIGN KEY (from_account_id) REFERENCES accounts(account_id) ON DELETE RESTRICT,
            CONSTRAINT fk_transfers_to_account FOREIGN KEY (to_account_id) REFERENCES accounts(account_id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");
    $executeStatement($createTransfersStmt);
    $closeStatement($createTransfersStmt);
} catch (Throwable $e) {
    $closeOpenStatements();
    error_log('Transfer table setup error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to prepare transfer service.');
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $postedCsrfToken = $_POST['csrf_token'] ?? null;
    if (!is_string($postedCsrfToken) || !hash_equals($csrfToken, $postedCsrfToken)) {
        $message = 'Your session could not be verified. Please reload the form and try again.';
        $messageType = 'danger';
    } else {
        $fromAccountInput = $_POST['from_account_id'] ?? null;
        $toAccountInput = $_POST['to_account_id'] ?? null;
        $amountInput = $_POST['amount'] ?? null;
        $dateInput = $_POST['transfer_date'] ?? null;
        $noteInput = $_POST['note'] ?? '';

        $from_account_id = is_string($fromAccountInput)
            ? filter_var($fromAccountInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        $to_account_id = is_string($toAccountInput)
            ? filter_var($toAccountInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;

        if ($from_account_id === false || $to_account_id === false) {
            $message = 'Please select valid source and destination accounts.';
        } elseif ($from_account_id === $to_account_id) {
            $message = 'Please choose different source and destination accounts.';
        }

        if ($message === '' && (
            !is_string($amountInput) ||
            !preg_match('/^(?:0|[1-9]\d{0,7})(?:\.\d{1,2})?$/D', $amountInput)
        )) {
            $message = 'Enter a positive amount with no more than two decimal places.';
        } elseif ($message === '') {
            $amountParts = explode('.', $amountInput, 2);
            $wholePart = ltrim($amountParts[0], '0');
            $wholePart = $wholePart === '' ? '0' : $wholePart;
            $amount = $wholePart . '.' . str_pad($amountParts[1] ?? '', 2, '0');
            $amountCents = $decimalToCents($amount);
            if ($amountCents <= 0) {
                $message = 'Amount must be greater than 0.';
            }
        }

        if ($message === '') {
            if (!is_string($dateInput) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $dateInput)) {
                $message = 'Please select a valid transfer date.';
            } else {
                $transferDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dateInput);
                $dateErrors = DateTimeImmutable::getLastErrors();
                $hasDateErrors = $dateErrors !== false &&
                    ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0);
                if (
                    !$transferDate ||
                    $hasDateErrors ||
                    $transferDate->format('Y-m-d') !== $dateInput ||
                    (int)$transferDate->format('Y') < 1000
                ) {
                    $message = 'Please select a valid transfer date.';
                } else {
                    $transfer_date = $dateInput;
                }
            }
        }

        if ($message === '') {
            if (!is_string($noteInput)) {
                $message = 'Please enter a valid note.';
            } else {
                $note = trim($noteInput);
                if (strlen($note) > 255) {
                    $message = 'Transfer notes must be 255 characters or fewer.';
                }
            }
        }

        if ($message === '') {
            $transactionStarted = false;
            $rollbackTransfer = static function () use ($conn, &$transactionStarted): void {
                if (!$transactionStarted) {
                    return;
                }

                try {
                    if ($conn->rollback()) {
                        $transactionStarted = false;
                    } else {
                        error_log('Transfer rollback returned false: ' . $conn->error);
                    }
                } catch (Throwable $rollbackError) {
                    error_log('Transfer rollback error: ' . $rollbackError->getMessage());
                }
            };

            try {
                if (!$conn->begin_transaction()) {
                    throw new RuntimeException($conn->error);
                }
                $transactionStarted = true;

                $accountIds = [$from_account_id, $to_account_id];
                sort($accountIds, SORT_NUMERIC);
                $accountsStmt = $prepareStatement("
                    SELECT account_id, current_balance
                    FROM accounts
                    WHERE account_id = ?
                    AND user_id = ?
                    FOR UPDATE
                ");
                $accounts = [];
                foreach ($accountIds as $accountId) {
                    $bindStatement($accountsStmt, 'ii', $accountId, $user_id);
                    $executeStatement($accountsStmt);
                    $accountsResult = $getStatementResult($accountsStmt);
                    $account = $accountsResult->fetch_assoc();
                    if ($account) {
                        $accounts[(int)$account['account_id']] = $account;
                    }
                    $accountsResult->free();
                }
                $closeStatement($accountsStmt);

                if (
                    count($accounts) !== 2 ||
                    !isset($accounts[$from_account_id], $accounts[$to_account_id])
                ) {
                    throw new DomainException('Both accounts must belong to you.');
                }

                $sourceBalanceCents = $decimalToCents((string)$accounts[$from_account_id]['current_balance']);
                if ($amountCents > $sourceBalanceCents) {
                    throw new DomainException('The source account does not have enough money for this transfer.');
                }

                $amountDecimal = $centsToDecimal($amountCents);
                $debitStmt = $prepareStatement("
                    UPDATE accounts
                    SET current_balance = current_balance - ?
                    WHERE account_id = ?
                    AND user_id = ?
                    AND current_balance >= ?
                ");
                $bindStatement($debitStmt, 'siis', $amountDecimal, $from_account_id, $user_id, $amountDecimal);
                $executeStatement($debitStmt);
                if ($debitStmt->affected_rows !== 1) {
                    throw new RuntimeException('Source account debit did not affect exactly one row.');
                }
                $closeStatement($debitStmt);

                $creditStmt = $prepareStatement("
                    UPDATE accounts
                    SET current_balance = current_balance + ?
                    WHERE account_id = ?
                    AND user_id = ?
                ");
                $bindStatement($creditStmt, 'sii', $amountDecimal, $to_account_id, $user_id);
                $executeStatement($creditStmt);
                if ($creditStmt->affected_rows !== 1) {
                    throw new RuntimeException('Destination account credit did not affect exactly one row.');
                }
                $closeStatement($creditStmt);

                $transferStmt = $prepareStatement("
                    INSERT INTO transfers (from_account_id, to_account_id, amount, transfer_date, note)
                    VALUES (?, ?, ?, ?, ?)
                ");
                $bindStatement(
                    $transferStmt,
                    'iisss',
                    $from_account_id,
                    $to_account_id,
                    $amountDecimal,
                    $transfer_date,
                    $note
                );
                $executeStatement($transferStmt);
                if ($transferStmt->affected_rows !== 1) {
                    throw new RuntimeException('Transfer insert did not affect exactly one row.');
                }
                $closeStatement($transferStmt);

                $newCsrfToken = bin2hex(random_bytes(32));
                if (!$conn->commit()) {
                    throw new RuntimeException($conn->error);
                }
                $transactionStarted = false;
                $_SESSION[$csrfSessionKey] = $newCsrfToken;
                header('Location: index.php?success=transfer');
                exit();
            } catch (DomainException $e) {
                $rollbackTransfer();
                $closeOpenStatements();
                if ($transactionStarted) {
                    http_response_code(500);
                    exit('Unable to safely complete the transfer.');
                }
                $message = $e->getMessage();
                $messageType = 'danger';
            } catch (Throwable $e) {
                $rollbackTransfer();
                $closeOpenStatements();
                error_log('Transfer error: ' . $e->getMessage());
                if ($transactionStarted) {
                    http_response_code(500);
                    exit('Unable to safely complete the transfer.');
                }
                $message = 'Unable to complete the transfer. No account balances were changed.';
                $messageType = 'danger';
            }
        }
    }
}

$accountsList = [];
try {
    $accountsStmt = $prepareStatement("
        SELECT account_id, account_name, account_type, current_balance
        FROM accounts
        WHERE user_id = ?
        ORDER BY account_name
    ");
    $bindStatement($accountsStmt, 'i', $user_id);
    $executeStatement($accountsStmt);
    $accountsResult = $getStatementResult($accountsStmt);
    $accountsList = $accountsResult->fetch_all(MYSQLI_ASSOC);
    $accountsResult->free();
    $closeStatement($accountsStmt);
} catch (Throwable $e) {
    $closeOpenStatements();
    error_log('Transfer account list load error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load transfer accounts.');
}

if (
    ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' &&
    $message === '' &&
    isset($_GET['success']) &&
    $_GET['success'] === 'transfer'
) {
    $message = "Transfer completed successfully.";
    $messageType = "success";
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Transfer Money</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/assets/css/style.css'); ?>">
    <style>
        body { background: #f4f6f9; padding-bottom: 70px; }
        .card { border-radius: 15px; border: none; }
        .back-btn { border-radius: 50px; padding: 8px 20px; }
        .transfer-icon { font-size: 2rem; color: #1464ff; }
    </style>
</head>
<body>
<?php include 'header_nav.php'; ?>
<div class="container mt-3">
    <div class="d-flex align-items-center mb-4">
        <a href="index.php" class="btn btn-outline-secondary back-btn me-3">
            <i class="bi bi-arrow-left"></i> Back
        </a>
        <h5 class="fw-bold mb-0"><i class="bi bi-arrow-left-right"></i> Transfer Money</h5>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-<?php echo $escapeHtml($messageType); ?> alert-dismissible fade show" role="alert">
            <i class="bi <?php echo $messageType === 'success' ? 'bi-check-circle-fill' : 'bi-exclamation-circle-fill'; ?>"></i>
            <?php echo $escapeHtml($message); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="card shadow-sm">
        <div class="card-body">
            <div class="text-center mb-3">
                <i class="bi bi-arrow-left-right transfer-icon"></i>
                <p class="text-muted mb-0">Move money between your accounts without changing income or expense totals.</p>
            </div>
            <?php if (count($accountsList) < 2): ?>
                <div class="alert alert-info mb-0">Add at least two accounts before making a transfer.</div>
            <?php else: ?>
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo $escapeHtml($csrfToken); ?>">
                    <div class="mb-3">
                        <label class="form-label" for="from_account_id"><i class="bi bi-box-arrow-right"></i> From account</label>
                        <select name="from_account_id" id="from_account_id" class="form-select" required>
                            <option value="">-- Choose source account --</option>
                            <?php foreach ($accountsList as $account): ?>
                                <option value="<?php echo (int)$account['account_id']; ?>">
                                    <?php echo $escapeHtml($account['account_name']); ?>
                                    (LKR <?php echo number_format($account['current_balance'], 2); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div id="fromAccountBalance" class="mb-3">
                        <div class="fw-semibold">Balance: <span id="fromAccountBalanceValue">-</span></div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="to_account_id"><i class="bi bi-box-arrow-in-left"></i> To account</label>
                        <select name="to_account_id" id="to_account_id" class="form-select" required>
                            <option value="">-- Choose destination account --</option>
                            <?php foreach ($accountsList as $account): ?>
                                <option value="<?php echo (int)$account['account_id']; ?>">
                                    <?php echo $escapeHtml($account['account_name']); ?>
                                    (LKR <?php echo number_format($account['current_balance'], 2); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="amount"><i class="bi bi-currency-exchange"></i> Amount (LKR)</label>
                        <input type="number" step="0.01" min="0.01" name="amount" id="amount" class="form-control" placeholder="0.00" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="transfer_date"><i class="bi bi-calendar3"></i> Date</label>
                        <input type="date" name="transfer_date" id="transfer_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                    </div>

                    <div class="mb-3">
                        <label class="form-label" for="note"><i class="bi bi-pencil"></i> Note (Optional)</label>
                        <textarea name="note" id="note" class="form-control" rows="2" maxlength="255" placeholder="e.g. Bank withdrawal"></textarea>
                    </div>

                    <button type="submit" class="btn btn-primary w-100 rounded-pill">
                        <i class="bi bi-arrow-left-right"></i> Complete Transfer
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>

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
<script>
    // Update displayed balance when the source account changes. Reads balance from the option text.
    (function(){
        function updateFromBalance(){
            var sel = document.getElementById('from_account_id');
            var out = document.getElementById('fromAccountBalanceValue');
            if(!sel || !out) return;
            var opt = sel.options[sel.selectedIndex];
            if(!opt) { out.textContent = '-'; return; }
            var txt = opt.textContent || opt.innerText || '';
            var m = txt.match(/\(LKR\s*([^\)]+)\)/i);
            if(m) {
                out.textContent = m[1].trim();
            } else {
                out.textContent = '-';
            }
        }
        document.addEventListener('DOMContentLoaded', function(){
            updateFromBalance();
            var sel = document.getElementById('from_account_id');
            if(sel) sel.addEventListener('change', updateFromBalance);
        });
    })();
</script>
</body>
</html>
