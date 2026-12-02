<?php
include 'config.php';
$user_id = (int)require_login();

$message = '';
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
                error_log('Budget alert statement close returned false: ' . $statement->error);
            }
        } catch (Throwable $e) {
            error_log('Budget alert statement close error: ' . $e->getMessage());
        }
    }
    $openStatements = [];
};
$escapeHtml = static function ($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$csrfSessionKey = 'budget_alert_csrf_token';
if (
    !isset($_SESSION[$csrfSessionKey]) ||
    !is_string($_SESSION[$csrfSessionKey]) ||
    !preg_match('/^[a-f0-9]{64}$/', $_SESSION[$csrfSessionKey])
) {
    $_SESSION[$csrfSessionKey] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION[$csrfSessionKey];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $postedCsrfToken = $_POST['csrf_token'] ?? null;
    if (!is_string($postedCsrfToken) || !hash_equals($csrfToken, $postedCsrfToken)) {
        $message = 'Your session could not be verified. Please reload the page and try again.';
    } elseif (!isset($_POST['clear_budget_alerts'])) {
        $message = 'Invalid budget alert request.';
    } else {
        $transactionStarted = false;
        $rollbackTransaction = static function () use ($conn, &$transactionStarted): void {
            if (!$transactionStarted) {
                return;
            }

            try {
                if ($conn->rollback()) {
                    $transactionStarted = false;
                } else {
                    error_log('Budget alert rollback returned false: ' . $conn->error);
                }
            } catch (Throwable $rollbackError) {
                error_log('Budget alert rollback error: ' . $rollbackError->getMessage());
            }
        };

        try {
            $newCsrfToken = bin2hex(random_bytes(32));
            if (!$conn->begin_transaction()) {
                throw new RuntimeException($conn->error);
            }
            $transactionStarted = true;

            $delStmt = $prepareStatement("
                DELETE FROM notifications
                WHERE user_id = ?
                AND (title LIKE '%Budget Alert' OR title LIKE '%Budget Overspent')
            ");
            $bindStatement($delStmt, 'i', $user_id);
            $executeStatement($delStmt);
            $closeStatement($delStmt);

            if (!$conn->commit()) {
                throw new RuntimeException($conn->error);
            }
            $transactionStarted = false;
            $_SESSION[$csrfSessionKey] = $newCsrfToken;
            $csrfToken = $newCsrfToken;
            $message = 'Budget alerts cleared.';
        } catch (Throwable $e) {
            $rollbackTransaction();
            $closeOpenStatements();
            error_log('Budget alert clear error: ' . $e->getMessage());
            if ($transactionStarted) {
                http_response_code(500);
                exit('Unable to safely clear budget alerts.');
            }
            $message = 'Unable to clear alerts. Please try again.';
        }
    }
}

try {
    $stmt = $prepareStatement("
        SELECT notification_id, title, message, type, is_read, created_at
        FROM notifications
        WHERE user_id = ?
        AND (title LIKE '%Budget Alert' OR title LIKE '%Budget Overspent')
        ORDER BY created_at DESC
    ");
    $bindStatement($stmt, 'i', $user_id);
    $executeStatement($stmt);
    $result = $getStatementResult($stmt);
    $alerts = $result->fetch_all(MYSQLI_ASSOC);
    $result->free();
    $closeStatement($stmt);
} catch (Throwable $e) {
    $closeOpenStatements();
    error_log('Budget alert load error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to load budget alerts.');
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Budget Alerts</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/assets/css/style.css'); ?>">
</head>
<body>
<?php include 'header_nav.php'; ?>
<div class="container mt-3">
    <div class="d-flex align-items-center mb-4">
        <a href="index.php" class="btn btn-outline-secondary me-3"><i class="bi bi-arrow-left"></i> Back</a>
        <h5 class="fw-bold mb-0"><i class="bi bi-bell-fill"></i> Budget Alerts</h5>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-info"><?php echo $escapeHtml($message); ?></div>
    <?php endif; ?>

    <?php if (count($alerts) === 0): ?>
        <div class="card shadow-sm">
            <div class="card-body text-center py-5">
                <i class="bi bi-check-circle text-success fs-1 mb-2"></i>
                <h6>No budget alerts</h6>
                <p class="text-muted">You're all caught up for your budgeting notifications.</p>
                <a href="set_budget.php" class="btn btn-primary">Manage Budgets</a>
            </div>
        </div>
    <?php else: ?>
        <div class="card shadow-sm">
            <div class="card-body">
                <form method="POST">
                    <input type="hidden" name="csrf_token" value="<?php echo $escapeHtml($csrfToken); ?>">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="mb-0">Recent Budget Alerts</h6>
                        <button type="submit" name="clear_budget_alerts" class="btn btn-sm btn-danger">Clear All Alerts</button>
                    </div>
                </form>
                <div class="list-group">
                    <?php foreach ($alerts as $a): ?>
                        <div class="list-group-item list-group-item-action <?php echo $a['is_read'] ? '' : 'list-group-item-warning'; ?>">
                            <div class="d-flex w-100 justify-content-between">
                                <h6 class="mb-1"><?php echo $escapeHtml($a['title']); ?></h6>
                                <small class="text-muted"><?php echo $escapeHtml($a['created_at']); ?></small>
                            </div>
                            <p class="mb-1"><?php echo $escapeHtml($a['message']); ?></p>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>

</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
