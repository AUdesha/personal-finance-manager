<?php
include 'config.php';
$user_id = (int)require_login();

$csrfSessionKey = 'transaction_delete_csrf_token';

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
    if (!$statement->close()) {
        throw new RuntimeException($statement->error);
    }
    unset($openStatements[spl_object_id($statement)]);
};
$closeOpenStatements = static function () use (&$openStatements): void {
    foreach ($openStatements as $statement) {
        try {
            if (!$statement->close()) {
                error_log('Transaction deletion statement close returned false: ' . $statement->error);
            }
        } catch (Throwable $e) {
            error_log('Transaction deletion statement close error: ' . $e->getMessage());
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
$redirectWithError = static function (string $message): void {
    $_SESSION['transaction_delete_error'] = $message;
    header('Location: index.php');
    exit();
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $redirectWithError('Please submit the delete action from the transaction list.');
}

$sessionCsrfToken = $_SESSION[$csrfSessionKey] ?? null;
$postedCsrfToken = $_POST['csrf_token'] ?? null;
if (
    !is_string($sessionCsrfToken) ||
    !preg_match('/^[a-f0-9]{64}$/', $sessionCsrfToken) ||
    !is_string($postedCsrfToken) ||
    !hash_equals($sessionCsrfToken, $postedCsrfToken)
) {
    $redirectWithError('Your session could not be verified. Please reload the page and try again.');
}

$transactionIdInput = $_POST['transaction_id'] ?? null;
$transaction_id = is_string($transactionIdInput)
    ? filter_var($transactionIdInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
    : false;
if ($transaction_id === false || $transaction_id === null) {
    $redirectWithError('The selected transaction is invalid.');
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
            error_log('Transaction deletion rollback returned false: ' . $conn->error);
        }
    } catch (Throwable $rollbackError) {
        error_log('Transaction deletion rollback error: ' . $rollbackError->getMessage());
    }
};

try {
    if (!$conn->begin_transaction()) {
        throw new RuntimeException($conn->error);
    }
    $transactionStarted = true;

    $transactionStmt = $prepareStatement("
        SELECT
            t.account_id,
            t.amount,
            c.type AS category_type
        FROM transactions t
        JOIN accounts a
            ON t.account_id = a.account_id
        JOIN categories c
            ON t.category_id = c.category_id
        WHERE t.transaction_id = ?
        AND a.user_id = ?
        AND c.user_id = ?
        FOR UPDATE
    ");
    $bindStatement($transactionStmt, 'iii', $transaction_id, $user_id, $user_id);
    $executeStatement($transactionStmt);
    $transactionResult = $transactionStmt->get_result();
    if (!$transactionResult) {
        throw new RuntimeException($transactionStmt->error);
    }
    $transaction = $transactionResult->fetch_assoc();
    $closeStatement($transactionStmt);

    if (!$transaction) {
        throw new DomainException('The transaction was not found or is not available.');
    }

    $account_id = (int)$transaction['account_id'];
    $amountCents = $decimalToCents((string)$transaction['amount']);
    $category_type = $transaction['category_type'];
    if ($amountCents <= 0 || !in_array($category_type, ['INCOME', 'EXPENSE'], true)) {
        throw new RuntimeException('The stored transaction data is invalid.');
    }

    $accountStmt = $prepareStatement("
        SELECT current_balance
        FROM accounts
        WHERE account_id = ?
        AND user_id = ?
        FOR UPDATE
    ");
    $bindStatement($accountStmt, 'ii', $account_id, $user_id);
    $executeStatement($accountStmt);
    $accountResult = $accountStmt->get_result();
    if (!$accountResult) {
        throw new RuntimeException($accountStmt->error);
    }
    $account = $accountResult->fetch_assoc();
    $closeStatement($accountStmt);

    if (!$account) {
        throw new DomainException('The transaction account is no longer available.');
    }

    $currentBalanceCents = $decimalToCents((string)$account['current_balance']);
    $balanceChangeCents = $category_type === 'INCOME' ? -$amountCents : $amountCents;
    $resultingBalanceCents = $currentBalanceCents + $balanceChangeCents;
    if ($resultingBalanceCents < 0) {
        throw new DomainException('This transaction cannot be deleted because it would make the account balance negative.');
    }

    $balanceStmt = $prepareStatement("
        UPDATE accounts
        SET current_balance = current_balance + ?
        WHERE account_id = ?
        AND user_id = ?
    ");
    $balanceChange = $centsToDecimal($balanceChangeCents);
    $bindStatement($balanceStmt, 'sii', $balanceChange, $account_id, $user_id);
    $executeStatement($balanceStmt);
    if ($balanceStmt->affected_rows !== 1) {
        throw new RuntimeException('Account balance update did not affect exactly one row.');
    }
    $closeStatement($balanceStmt);

    $deleteStmt = $prepareStatement("
        DELETE t
        FROM transactions t
        JOIN accounts a
            ON t.account_id = a.account_id
        JOIN categories c
            ON t.category_id = c.category_id
        WHERE t.transaction_id = ?
        AND a.user_id = ?
        AND c.user_id = ?
    ");
    $bindStatement($deleteStmt, 'iii', $transaction_id, $user_id, $user_id);
    $executeStatement($deleteStmt);
    if ($deleteStmt->affected_rows !== 1) {
        throw new DomainException('The transaction was not found or is no longer available.');
    }
    $closeStatement($deleteStmt);

    if (!$conn->commit()) {
        throw new RuntimeException($conn->error);
    }
    $transactionStarted = false;
    $conn->close();
    header('Location: index.php?success=deleted');
    exit();
} catch (DomainException $e) {
    $rollbackTransaction();
    $closeOpenStatements();
    $redirectWithError($e->getMessage());
} catch (Throwable $e) {
    $rollbackTransaction();
    $closeOpenStatements();
    error_log('Transaction deletion error: ' . $e->getMessage());
    $redirectWithError('The transaction could not be deleted. Please try again.');
}
