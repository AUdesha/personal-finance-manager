-- Personal Finance Manager schema
-- In phpMyAdmin, create and select an empty database before importing this file.
-- Use utf8mb4_general_ci for the database. Example setup (adjust the database name):
-- CREATE DATABASE `personal_finance_manager` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
-- USE `personal_finance_manager`;
--
-- All tables use InnoDB so foreign keys and application transactions are supported.

-- User-owned accounts. Other financial records derive their owner from these accounts
-- or from the directly user-owned categories table.
CREATE TABLE `users` (
    `user_id` INT NOT NULL AUTO_INCREMENT,
    `username` VARCHAR(50) NOT NULL,
    `email` VARCHAR(100) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `profile_picture` VARCHAR(255) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`),
    UNIQUE KEY `uq_users_username` (`username`),
    UNIQUE KEY `uq_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Accounts belong directly to users. Transactions and transfers inherit ownership
-- through the account relationships rather than storing another user_id.
CREATE TABLE `accounts` (
    `account_id` INT NOT NULL AUTO_INCREMENT,
    `user_id` INT NOT NULL,
    `account_name` VARCHAR(100) NOT NULL,
    `account_type` VARCHAR(50) NOT NULL DEFAULT 'Other',
    `current_balance` DECIMAL(12,2) DEFAULT 0.00,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`account_id`),
    KEY `idx_accounts_user_id` (`user_id`),
    CONSTRAINT `fk_accounts_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Categories belong directly to users. Transaction and budget ownership is derived
-- through category_id; transaction writes also validate that account and category
-- owners match.
CREATE TABLE `categories` (
    `category_id` INT NOT NULL AUTO_INCREMENT,
    `user_id` INT NOT NULL,
    `category_name` VARCHAR(100) NOT NULL,
    `type` ENUM('INCOME', 'EXPENSE') NOT NULL DEFAULT 'EXPENSE',
    `icon` VARCHAR(100) DEFAULT NULL,
    `color` VARCHAR(30) DEFAULT NULL,
    `description` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`category_id`),
    KEY `idx_categories_user_id` (`user_id`),
    CONSTRAINT `fk_categories_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A transaction belongs to the owner of its account and category. The application
-- verifies both owners match the logged-in user.
CREATE TABLE `transactions` (
    `transaction_id` INT NOT NULL AUTO_INCREMENT,
    `account_id` INT NOT NULL,
    `category_id` INT NOT NULL,
    `amount` DECIMAL(12,2) NOT NULL,
    `transaction_date` DATE NOT NULL,
    `payment_method` VARCHAR(100) DEFAULT NULL,
    `note` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`transaction_id`),
    KEY `idx_transactions_account_id` (`account_id`),
    KEY `idx_transactions_category_id` (`category_id`),
    CONSTRAINT `fk_transactions_account`
        FOREIGN KEY (`account_id`) REFERENCES `accounts` (`account_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT `fk_transactions_category`
        FOREIGN KEY (`category_id`) REFERENCES `categories` (`category_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- One budget is allowed for each category and month. Ownership is derived from the
-- referenced user-owned category.
CREATE TABLE `budgets` (
    `budget_id` INT NOT NULL AUTO_INCREMENT,
    `category_id` INT NOT NULL,
    `monthly_limit` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `month_year` DATE NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`budget_id`),
    UNIQUE KEY `uq_budgets_category_month` (`category_id`, `month_year`),
    CONSTRAINT `fk_budgets_category`
        FOREIGN KEY (`category_id`) REFERENCES `categories` (`category_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Notifications belong directly to users.
CREATE TABLE `notifications` (
    `notification_id` INT NOT NULL AUTO_INCREMENT,
    `user_id` INT NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `message` TEXT NOT NULL,
    `type` VARCHAR(50) DEFAULT 'INFO',
    `is_read` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`notification_id`),
    KEY `idx_notifications_user_id` (`user_id`),
    CONSTRAINT `fk_notifications_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Savings goals belong directly to users.
CREATE TABLE `savings_goals` (
    `goal_id` INT NOT NULL AUTO_INCREMENT,
    `user_id` INT NOT NULL,
    `goal_name` VARCHAR(150) NOT NULL,
    `target_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    `current_amount` DECIMAL(12,2) DEFAULT 0.00,
    `target_date` DATE NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`goal_id`),
    KEY `idx_savings_goals_user_id` (`user_id`),
    CONSTRAINT `fk_savings_goals_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Password-reset tokens belong directly to users.
CREATE TABLE `password_resets` (
    `reset_id` INT NOT NULL AUTO_INCREMENT,
    `user_id` INT NOT NULL,
    `token_hash` VARCHAR(255) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `used_at` DATETIME DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`reset_id`),
    KEY `idx_password_resets_user_id` (`user_id`),
    CONSTRAINT `fk_password_resets_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A recurring transaction belongs to its account and category. user_id is omitted
-- because account_id determines the account owner; application logic must ensure
-- the category belongs to that same owner.
CREATE TABLE `recurring_transactions` (
    `recurring_id` INT NOT NULL AUTO_INCREMENT,
    `category_id` INT NOT NULL,
    `account_id` INT NOT NULL,
    `amount` DECIMAL(12,2) NOT NULL,
    `description` VARCHAR(100) NOT NULL,
    `frequency` VARCHAR(20) DEFAULT 'MONTHLY',
    `next_due_date` DATE NOT NULL,
    `is_active` TINYINT(1) DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`recurring_id`),
    KEY `idx_recurring_transactions_category_id` (`category_id`),
    KEY `idx_recurring_transactions_account_id` (`account_id`),
    CONSTRAINT `fk_recurring_transactions_category`
        FOREIGN KEY (`category_id`) REFERENCES `categories` (`category_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT `fk_recurring_transactions_account`
        FOREIGN KEY (`account_id`) REFERENCES `accounts` (`account_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- A transfer has a source and destination account. Application logic verifies both
-- accounts belong to the logged-in user and prevents self-transfers.
CREATE TABLE `transfers` (
    `transfer_id` INT NOT NULL AUTO_INCREMENT,
    `from_account_id` INT NOT NULL,
    `to_account_id` INT NOT NULL,
    `amount` DECIMAL(12,2) NOT NULL,
    `transfer_date` DATE NOT NULL,
    `note` TEXT DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`transfer_id`),
    KEY `idx_transfers_from_account` (`from_account_id`),
    KEY `idx_transfers_to_account` (`to_account_id`),
    CONSTRAINT `fk_transfers_from_account`
        FOREIGN KEY (`from_account_id`) REFERENCES `accounts` (`account_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT `fk_transfers_to_account`
        FOREIGN KEY (`to_account_id`) REFERENCES `accounts` (`account_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
