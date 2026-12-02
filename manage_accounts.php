<?php
include 'config.php';
$user_id = require_login();

$message = '';
$messageType = '';
if (!empty($_SESSION['manage_accounts_update_success'])) {
    unset($_SESSION['manage_accounts_update_success']);
    $message = 'Account updated successfully.';
    $messageType = 'success';
}
$csrfSessionKey = 'manage_accounts_csrf_token';
if (
    !isset($_SESSION[$csrfSessionKey]) ||
    !is_string($_SESSION[$csrfSessionKey]) ||
    !preg_match('/^[a-f0-9]{64}$/', $_SESSION[$csrfSessionKey])
) {
    $_SESSION[$csrfSessionKey] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION[$csrfSessionKey];
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$csrfValid = true;
if ($isPost) {
    $postedCsrfToken = $_POST['csrf_token'] ?? null;
    $csrfValid = is_string($postedCsrfToken) && hash_equals($csrfToken, $postedCsrfToken);
    if (!$csrfValid) {
        $message = 'Your session could not be verified. Please reload the page and try again.';
        $messageType = 'danger';
    }
}

// ==========================================
// HANDLE ADD ACCOUNT
// ==========================================
if ($isPost && $csrfValid && isset($_POST['add_account'])) {
    $account_name = is_string($_POST['account_name'] ?? null) ? trim($_POST['account_name']) : '';
    $account_type = is_string($_POST['account_type'] ?? null) ? trim($_POST['account_type']) : '';
    $validAccountTypes = ['Cash', 'Savings', 'Bank', 'Wallet', 'Fixed Deposit', 'Other'];

    if ($account_name === '' || strlen($account_name) > 100 || !in_array($account_type, $validAccountTypes, true)) {
        $message = 'Enter a valid account name and type.';
        $messageType = "danger";
    } else {
        $stmt = null;
        try {
            $stmt = $conn->prepare("INSERT INTO accounts (user_id, account_name, account_type, current_balance) VALUES (?, ?, ?, 0.00)");
            if (!$stmt || !$stmt->bind_param("iss", $user_id, $account_name, $account_type) || !$stmt->execute()) {
                throw new RuntimeException($stmt ? $stmt->error : $conn->error);
            }
            $message = "✅ Account '{$account_name}' added successfully!";
            $messageType = "success";
        } catch (Throwable $e) {
            error_log('Account creation error: ' . $e->getMessage());
            $message = 'Unable to add the account. Please try again.';
            $messageType = "danger";
        } finally {
            if ($stmt instanceof mysqli_stmt) {
                $stmt->close();
            }
        }
    }
}

// ==========================================
// HANDLE EDIT ACCOUNT
// ==========================================
if ($isPost && $csrfValid && isset($_POST['edit_account'])) {
    $account_id = filter_var(
        $_POST['account_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );
    $account_name = is_string($_POST['account_name'] ?? null) ? trim($_POST['account_name']) : '';
    $account_type = is_string($_POST['account_type'] ?? null) ? trim($_POST['account_type']) : '';
    $validAccountTypes = ['Cash', 'Savings', 'Bank', 'Wallet', 'Fixed Deposit', 'Other'];

    if ($account_id === false || $account_name === '' || strlen($account_name) > 100 || !in_array($account_type, $validAccountTypes, true)) {
        $message = 'Enter a valid account, name, and type.';
        $messageType = "danger";
    } else {
        $stmt = null;
        $checkStmt = null;
        $updateSucceeded = false;
        try {
            $stmt = $conn->prepare("UPDATE accounts SET account_name = ?, account_type = ? WHERE account_id = ? AND user_id = ?");
            if (!$stmt || !$stmt->bind_param("ssii", $account_name, $account_type, $account_id, $user_id) || !$stmt->execute()) {
                throw new RuntimeException($stmt ? $stmt->error : $conn->error);
            }
            if ($stmt->affected_rows < 0 || $stmt->affected_rows > 1) {
                throw new RuntimeException('Account update affected an unexpected number of rows.');
            }

            if ($stmt->affected_rows === 0) {
                $stmt->close();
                $stmt = null;
                $checkStmt = $conn->prepare("SELECT account_id FROM accounts WHERE account_id = ? AND user_id = ?");
                if (!$checkStmt || !$checkStmt->bind_param("ii", $account_id, $user_id) || !$checkStmt->execute()) {
                    throw new RuntimeException($checkStmt ? $checkStmt->error : $conn->error);
                }
                $checkResult = $checkStmt->get_result();
                if (!$checkResult) {
                    throw new RuntimeException($checkStmt->error);
                }
                $updateSucceeded = $checkResult->num_rows === 1;
                $checkResult->free();
                $checkStmt->close();
                $checkStmt = null;
            } else {
                $updateSucceeded = true;
            }

            if (!$updateSucceeded) {
                $message = 'The account could not be found or is no longer available.';
                $messageType = 'danger';
            }
        } catch (Throwable $e) {
            error_log('Account update error: ' . $e->getMessage());
            $message = 'Unable to update the account. Please try again.';
            $messageType = "danger";
        } finally {
            if ($stmt instanceof mysqli_stmt) {
                $stmt->close();
            }
            if ($checkStmt instanceof mysqli_stmt) {
                $checkStmt->close();
            }
        }

        if ($updateSucceeded) {
            $_SESSION['manage_accounts_update_success'] = true;
            $_SESSION[$csrfSessionKey] = bin2hex(random_bytes(32));
            header('Location: manage_accounts.php');
            exit();
        }
    }
}

// ==========================================
// HANDLE DELETE ACCOUNT
// ==========================================
if ($isPost && $csrfValid && isset($_POST['delete_account'])) {
    $account_id = filter_var($_POST['delete_account'], FILTER_VALIDATE_INT);
    if (!$account_id) {
        $message = 'The account could not be found.';
        $messageType = 'danger';
    } else {
        $checkStmt = null;
        $deleteStmt = null;
        try {
            $checkStmt = $conn->prepare("
                SELECT
                    a.current_balance <> 0 AS has_balance,
                    (SELECT COUNT(*) FROM transactions t WHERE t.account_id = a.account_id) AS transaction_count,
                    (SELECT COUNT(*) FROM transfers tr
                     WHERE tr.from_account_id = a.account_id OR tr.to_account_id = a.account_id) AS transfer_count,
                    (SELECT COUNT(*) FROM recurring_transactions rt WHERE rt.account_id = a.account_id) AS recurring_count
                FROM accounts a
                WHERE a.account_id = ? AND a.user_id = ?
            ");
            if (!$checkStmt || !$checkStmt->bind_param('ii', $account_id, $user_id) || !$checkStmt->execute()) {
                throw new RuntimeException($checkStmt ? $checkStmt->error : $conn->error);
            }
            $checkResult = $checkStmt->get_result();
            if (!$checkResult) {
                throw new RuntimeException($checkStmt->error);
            }
            $references = $checkResult->fetch_assoc();
            $checkResult->free();
            $checkStmt->close();
            $checkStmt = null;

            if (!$references) {
                $message = 'The account could not be found or is not available.';
                $messageType = 'danger';
            } elseif (
                (int)$references['transaction_count'] > 0 ||
                (int)$references['transfer_count'] > 0 ||
                (int)$references['recurring_count'] > 0 ||
                (int)$references['has_balance'] === 1
            ) {
                $message = sprintf(
                    'Cannot delete this account because it has a balance or linked financial records (transactions: %d, transfers: %d, recurring: %d).',
                    $references['transaction_count'],
                    $references['transfer_count'],
                    $references['recurring_count']
                );
                $messageType = 'danger';
            } else {
                $deleteStmt = $conn->prepare("DELETE FROM accounts WHERE account_id = ? AND user_id = ?");
                if (!$deleteStmt || !$deleteStmt->bind_param('ii', $account_id, $user_id) || !$deleteStmt->execute()) {
                    throw new RuntimeException($deleteStmt ? $deleteStmt->error : $conn->error, $deleteStmt ? $deleteStmt->errno : 0);
                }
                if ($deleteStmt->affected_rows !== 1) {
                    $message = 'The account could not be found or is no longer available.';
                    $messageType = 'danger';
                } else {
                    $message = 'Account deleted successfully.';
                    $messageType = 'success';
                }
                $deleteStmt->close();
                $deleteStmt = null;
            }
        } catch (Throwable $e) {
            error_log('Account deletion error: ' . $e->getMessage());
            $message = (int)$e->getCode() === 1451
                ? 'Cannot delete this account because financial records still reference it.'
                : 'Unable to delete the account. Please try again.';
            $messageType = 'danger';
        } finally {
            if ($checkStmt instanceof mysqli_stmt) {
                $checkStmt->close();
            }
            if ($deleteStmt instanceof mysqli_stmt) {
                $deleteStmt->close();
            }
        }
    }
}

// ==========================================
// FETCH EDIT DATA (if edit parameter is set)
// ==========================================
$editData = null;
if (isset($_GET['edit'])) {
    $edit_id = (int)$_GET['edit'];
    $stmt = $conn->prepare("SELECT * FROM accounts WHERE account_id = ? AND user_id = ?");
    $stmt->bind_param("ii", $edit_id, $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result->num_rows > 0) {
        $editData = $result->fetch_assoc();
    }
    $stmt->close();
}

// ==========================================
// FETCH ALL ACCOUNTS FOR DISPLAY
// ==========================================
$accountsStmt = $conn->prepare("SELECT a.*,
                                (SELECT COUNT(*) FROM transactions t WHERE t.account_id = a.account_id) as transaction_count,
                                (SELECT COUNT(*) FROM transfers tr WHERE tr.from_account_id = a.account_id OR tr.to_account_id = a.account_id) as transfer_count,
                                (SELECT COUNT(*) FROM recurring_transactions rt WHERE rt.account_id = a.account_id) as recurring_count
                                FROM accounts a
                                WHERE a.user_id = ?
                                ORDER BY a.account_name");
$accountsStmt->bind_param("i", $user_id);
$accountsStmt->execute();
$accountsResult = $accountsStmt->get_result();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Accounts</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/assets/css/style.css'); ?>">
    <style>
        body { background: #f4f6f9; padding-bottom: 70px; }
        .card { border-radius: 15px; border: none; }
        .back-btn { border-radius: 50px; padding: 8px 20px; }
        .btn-sm { border-radius: 30px; }
        .table th { font-weight: 600; color: #495057; }
        .account-row:hover { background-color: #f8f9fa; }
        .badge-type { padding: 5px 12px; border-radius: 20px; font-size: 12px; }
        .badge-income { background: #d4edda; color: #155724; }
        .badge-expense { background: #f8d7da; color: #721c24; }
        .badge-neutral { background: #e9ecef; color: #495057; }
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
        <h5 class="fw-bold mb-0"><i class="bi bi-wallet2"></i> Manage Accounts</h5>
    </div>

    <!-- Alert Messages -->
    <?php if($message): ?>
        <div class="alert alert-<?php echo htmlspecialchars($messageType, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?> alert-dismissible fade show" role="alert">
        <?php echo htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- ========================================== -->
    <!-- ADD / EDIT ACCOUNT FORM -->
    <!-- ========================================== -->
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-white fw-bold">
            <?php echo $editData ? '✏️ Edit Account' : '➕ Add New Account'; ?>
        </div>
        <div class="card-body">
            <form method="POST" action="<?php echo $editData ? 'manage_accounts.php?edit=' . (int)$editData['account_id'] : 'manage_accounts.php'; ?>">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                <?php if($editData): ?>
                    <input type="hidden" name="account_id" value="<?php echo $editData['account_id']; ?>">
                <?php endif; ?>
                
                <div class="row g-3">
                    <div class="col-md-5">
                        <label class="form-label fw-bold">Account Name</label>
                        <input type="text" name="account_name" class="form-control" 
                               placeholder="e.g., Wallet, Fixed Deposit" 
                               value="<?php echo $editData ? htmlspecialchars($editData['account_name']) : ''; ?>" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-bold">Account Type</label>
                        <select name="account_type" class="form-select">
                            <option value="Cash" <?php echo ($editData && $editData['account_type'] == 'Cash') ? 'selected' : ''; ?>>Cash</option>
                            <option value="Savings" <?php echo ($editData && $editData['account_type'] == 'Savings') ? 'selected' : ''; ?>>Savings</option>
                            <option value="Bank" <?php echo ($editData && $editData['account_type'] == 'Bank') ? 'selected' : ''; ?>>Bank</option>
                            <option value="Wallet" <?php echo ($editData && $editData['account_type'] == 'Wallet') ? 'selected' : ''; ?>>Wallet (e-Wallet)</option>
                            <option value="Fixed Deposit" <?php echo ($editData && $editData['account_type'] == 'Fixed Deposit') ? 'selected' : ''; ?>>Fixed Deposit</option>
                            <option value="Other" <?php echo ($editData && $editData['account_type'] == 'Other') ? 'selected' : ''; ?>>Other</option>
                        </select>
                    </div>
                    <div class="col-md-3 d-flex align-items-end">
                        <?php if($editData): ?>
                            <button type="submit" name="edit_account" class="btn btn-primary w-100">
                                <i class="bi bi-check-circle"></i> Update Account
                            </button>
                            <a href="manage_accounts.php" class="btn btn-outline-secondary ms-2">
                                <i class="bi bi-x-circle"></i> Cancel
                            </a>
                        <?php else: ?>
                            <button type="submit" name="add_account" class="btn btn-success w-100">
                                <i class="bi bi-plus-circle"></i> Add Account
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- ========================================== -->
    <!-- ACCOUNT LIST -->
    <!-- ========================================== -->
    <div class="card shadow-sm">
        <div class="card-header bg-white fw-bold">
            <i class="bi bi-list-ul"></i> Your Accounts
            <span class="badge bg-secondary rounded-pill ms-2"><?php echo $accountsResult->num_rows; ?></span>
        </div>
        <div class="card-body p-0">
            <?php if ($accountsResult->num_rows > 0): ?>
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th>Account Name</th>
                                <th>Type</th>
                                <th>Balance</th>
                                <th>Transactions</th>
                                <th class="text-center">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            $count = 1;
                            while($acc = $accountsResult->fetch_assoc()):
                                $hasLinkedRecords = (int)$acc['transaction_count'] > 0
                                    || (int)$acc['transfer_count'] > 0
                                    || (int)$acc['recurring_count'] > 0
                                    || (float)$acc['current_balance'] != 0.0;
                                // Badge color for type
                                $typeBadge = 'badge-neutral';
                                if($acc['account_type'] == 'Savings' || $acc['account_type'] == 'Fixed Deposit') {
                                    $typeBadge = 'badge-income';
                                } elseif($acc['account_type'] == 'Bank' || $acc['account_type'] == 'Wallet') {
                                    $typeBadge = 'badge-neutral';
                                }
                            ?>
                                <tr class="account-row">
                                    <td><?php echo $count++; ?></td>
                                    <td class="fw-bold"><?php echo htmlspecialchars($acc['account_name']); ?></td>
                                    <td><span class="badge-type <?php echo $typeBadge; ?>"><?php echo htmlspecialchars($acc['account_type']); ?></span></td>
                                    <td class="fw-bold <?php echo ($acc['current_balance'] >= 0) ? 'text-success' : 'text-danger'; ?>">
                                        LKR <?php echo number_format($acc['current_balance'], 2); ?>
                                    </td>
                                    <td>
                                        <span class="badge <?php echo ($acc['transaction_count'] > 0) ? 'bg-primary' : 'bg-secondary'; ?>">
                                            <?php echo $acc['transaction_count']; ?>
                                        </span>
                                    </td>
                                    <td class="text-center">
                                        <!-- Edit Button -->
                                        <a href="manage_accounts.php?edit=<?php echo $acc['account_id']; ?>" class="btn btn-sm btn-outline-primary me-1" title="Edit Account">
                                            <i class="bi bi-pencil"></i>
                                        </a>
                                        <!-- Delete Button -->
                                        <?php if(!$hasLinkedRecords): ?>
                                            <form method="POST" action="manage_accounts.php" class="d-inline">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                                                <button type="submit" name="delete_account" value="<?php echo (int)$acc['account_id']; ?>" class="btn btn-sm btn-outline-danger"
                                                        data-confirm="Are you sure you want to delete this account?" title="Delete Account">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <button class="btn btn-sm btn-outline-secondary" disabled title="Cannot delete - has a balance or linked financial records">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endwhile; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="text-center text-muted py-4">
                    <i class="bi bi-wallet2 fs-1 d-block"></i>
                    <small>No accounts yet. Add your first account above!</small>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Quick Info -->
    <div class="alert alert-info mt-3" role="alert">
        <i class="bi bi-info-circle"></i> 
        <strong>Note:</strong> Accounts with a balance, transactions, transfers, or recurring transactions cannot be deleted.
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