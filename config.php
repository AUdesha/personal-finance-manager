<?php
session_start();

function loadDotEnv(string $path): void
{
    if (!file_exists($path)) {
        return;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        error_log('Unable to read the application environment file.');
        return;
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) {
            continue;
        }

        $name = trim($parts[0]);
        $value = trim($parts[1]);

        if ($name === '' || getenv($name) !== false) {
            continue;
        }

        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}

loadDotEnv(__DIR__ . '/.env');

// Database connection settings: allow overrides via environment (.env)
$host = getenv('DB_HOST');
$host = ($host === false || trim($host) === '') ? 'localhost' : trim($host);
$portValue = getenv('DB_PORT');
$port = ($portValue === false || trim($portValue) === '') ? 3307 : filter_var($portValue, FILTER_VALIDATE_INT);

if (preg_match('/^([^:]+):(\d+)$/', $host, $hostParts)) {
    $host = $hostParts[1];
    if ($portValue === false || trim($portValue) === '') {
        $port = filter_var($hostParts[2], FILTER_VALIDATE_INT);
    }
}

$username = getenv('DB_USER');
$password = getenv('DB_PASS');
$database = getenv('DB_NAME');
$database = ($database === false || trim($database) === '') ? 'personal_finance_manager' : trim($database);

if (
    $username === false ||
    trim($username) === '' ||
    $port === false ||
    $port < 1 ||
    $port > 65535
) {
    error_log('Database configuration is incomplete or invalid; check DB_USER and DB_PORT.');
    http_response_code(500);
    exit('Database configuration is unavailable.');
}

try {
    $conn = new mysqli($host, trim($username), $password === false ? '' : $password, $database, (int)$port);
    if (!$conn->set_charset('utf8mb4')) {
        throw new RuntimeException($conn->error);
    }
} catch (Throwable $e) {
    error_log('Database connection error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to connect to the application database.');
}

$runSchemaQuery = static function (string $table, string $sql) use ($conn): void {
    try {
        if (!$conn->query($sql)) {
            throw new RuntimeException($conn->error);
        }
    } catch (Throwable $e) {
        error_log('Database schema initialization failed for ' . $table . ': ' . $e->getMessage());
        http_response_code(500);
        exit('Application database setup is unavailable.');
    }
};

// CREATE TABLE IF NOT EXISTS only initializes missing tables; it does not migrate existing ones.
$runSchemaQuery('users', "CREATE TABLE IF NOT EXISTS users (
    user_id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL,
    email VARCHAR(100) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    profile_picture VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

$runSchemaQuery('accounts', "CREATE TABLE IF NOT EXISTS accounts (
    account_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    account_name VARCHAR(100) NOT NULL,
    account_type VARCHAR(50) NOT NULL DEFAULT 'Other',
    current_balance DECIMAL(12,2) DEFAULT 0.00,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_accounts_user_id (user_id),
    CONSTRAINT fk_accounts_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

$runSchemaQuery('categories', "CREATE TABLE IF NOT EXISTS categories (
    category_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    category_name VARCHAR(100) NOT NULL,
    type ENUM('INCOME','EXPENSE') NOT NULL DEFAULT 'EXPENSE',
    icon VARCHAR(100) DEFAULT NULL,
    color VARCHAR(30) DEFAULT NULL,
    description TEXT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_categories_user_id (user_id),
    CONSTRAINT fk_categories_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

$runSchemaQuery('transactions', "CREATE TABLE IF NOT EXISTS transactions (
    transaction_id INT AUTO_INCREMENT PRIMARY KEY,
    account_id INT NOT NULL,
    category_id INT NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    transaction_date DATE NOT NULL,
    payment_method VARCHAR(100) DEFAULT NULL,
    note TEXT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_transactions_account_id (account_id),
    INDEX idx_transactions_category_id (category_id),
    CONSTRAINT fk_transactions_account FOREIGN KEY (account_id) REFERENCES accounts(account_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_transactions_category FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

$runSchemaQuery('budgets', "CREATE TABLE IF NOT EXISTS budgets (
    budget_id INT AUTO_INCREMENT PRIMARY KEY,
    category_id INT NOT NULL,
    monthly_limit DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    month_year DATE NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_budgets_category_month (category_id, month_year),
    CONSTRAINT fk_budgets_category FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

$runSchemaQuery('notifications', "CREATE TABLE IF NOT EXISTS notifications (
    notification_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    title VARCHAR(255) NOT NULL,
    message TEXT NOT NULL,
    type VARCHAR(50) DEFAULT 'INFO',
    is_read TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_notifications_user_id (user_id),
    CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

$runSchemaQuery('savings_goals', "CREATE TABLE IF NOT EXISTS savings_goals (
    goal_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    goal_name VARCHAR(150) NOT NULL,
    target_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    current_amount DECIMAL(12,2) DEFAULT 0.00,
    target_date DATE NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_savings_goals_user_id (user_id),
    CONSTRAINT fk_savings_goals_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

$runSchemaQuery('password_resets', "CREATE TABLE IF NOT EXISTS password_resets (
    reset_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    token_hash VARCHAR(255) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_password_resets_user_id (user_id),
    CONSTRAINT fk_password_resets_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

$runSchemaQuery('recurring_transactions', "CREATE TABLE IF NOT EXISTS recurring_transactions (
    recurring_id INT AUTO_INCREMENT PRIMARY KEY,
    category_id INT NOT NULL,
    account_id INT NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    description VARCHAR(100) NOT NULL,
    frequency VARCHAR(20) DEFAULT 'MONTHLY',
    next_due_date DATE NOT NULL,
    is_active TINYINT(1) DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_recurring_transactions_category_id (category_id),
    INDEX idx_recurring_transactions_account_id (account_id),
    CONSTRAINT fk_recurring_transactions_category FOREIGN KEY (category_id) REFERENCES categories(category_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_recurring_transactions_account FOREIGN KEY (account_id) REFERENCES accounts(account_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

$runSchemaQuery('transfers', "CREATE TABLE IF NOT EXISTS transfers (
    transfer_id INT AUTO_INCREMENT PRIMARY KEY,
    from_account_id INT NOT NULL,
    to_account_id INT NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    transfer_date DATE NOT NULL,
    note TEXT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_transfers_from_account (from_account_id),
    INDEX idx_transfers_to_account (to_account_id),
    CONSTRAINT fk_transfers_from_account FOREIGN KEY (from_account_id) REFERENCES accounts(account_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_transfers_to_account FOREIGN KEY (to_account_id) REFERENCES accounts(account_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

// Existing tables are not migrated automatically; require the profile column from the schema.
try {
    $profilePictureColumnCheck = $conn->query("SHOW COLUMNS FROM users LIKE 'profile_picture'");
    if (!$profilePictureColumnCheck) {
        throw new RuntimeException($conn->error);
    }
    if ($profilePictureColumnCheck->num_rows === 0) {
        $profilePictureColumnCheck->free();
        error_log('Database schema is missing users.profile_picture; apply the required schema migration.');
        http_response_code(500);
        exit('Application database schema is outdated.');
    }
    $profilePictureColumnCheck->free();
} catch (Throwable $e) {
    error_log('Profile-picture schema check failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Application database setup is unavailable.');
}

function require_login(): int
{
    if (!isset($_SESSION['user_id'])) {
        header("Location: login.php");
        exit();
    }

    return (int)$_SESSION['user_id'];
}
?>