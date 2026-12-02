# Personal Finance Manager

Database Systems (ICT 2308) mini project

## Project overview

Personal Finance Manager is an individual web application that helps a user track money,
accounts, categories, income, expenses, budgets, transfers, and savings goals. It uses
PHP, MySQL, HTML, CSS, JavaScript, Bootstrap, and prepared database statements.

## Submission contents

- `*.php` - application source code
- `assets/` - CSS and interface assets
- `src/` - included PHPMailer library
- `database_schema.sql` - exported MySQL database schema
- `migrations/` - additional database migration scripts
- `resources.txt` - software and dependency requirements
- `README.md` - setup and project documentation

## Database setup

1. Install XAMPP or a PHP/MySQL environment.
2. Start Apache and MySQL.
3. Create a database named `personal_finance_manager`.
4. Import `database_schema.sql`, or open the application and let `config.php` create missing tables.
5. For a custom database connection, create `.env` with `DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASS`, and `DB_NAME`.

The application is also prepared to use database settings from environment variables.

## Run the application

Place the project in `C:\xampp\htdocs\personal_finance_manager`, start Apache and MySQL,
and open:

http://localhost/personal_finance_manager/

## Login

There are no default or demo login credentials. Create your own account using the
registration page, then sign in with the username or email address and password you chose.
Do not add real passwords or account credentials to this README or other project files.

## CRUD coverage

| Data entity | Create | Read | Update | Delete |
|---|---|---|---|---|
| User | Registration | Login/profile | Profile | Not exposed |
| Account | Manage accounts | Dashboard/accounts list | Manage accounts | Manage accounts |
| Category | Manage categories | Category list/forms | Manage categories | Manage categories |
| Transaction | Add transaction | Dashboard/edit form | Edit transaction | Delete transaction |
| Transfer | Transfer money | Dashboard history | Account balance update | Account integrity protection |
| Budget | Set budget | Budget list/month view | Set budget | Remove monthly limit |
| Savings goal | Create goal | Dashboard/goals list | Edit/deposit | Manage goals |

Core financial records support create, read, update, and delete operations. Transaction
and account deletion logic protects linked data and reverses or preserves account balances.

## Database normalization

The database is in Third Normal Form (3NF):

- Entities are stored in separate tables.
- Repeating groups and multi-valued data are separated.
- Foreign keys identify users, accounts, categories, and transactions.
- Derived values such as account balances are not used as text descriptions.
- Budget and transfer records use foreign-key relationships instead of copied names.
- Lookup information such as category type and account type is stored in its parent entity.

Main tables:
`users`, `accounts`, `categories`, `transactions`, `budgets`, `notifications`,
`savings_goals`, `password_resets`, `transfers`, and `recurring_transactions` (10 tables).

Relationships include one-to-many user-to-account/category/transaction/budget/goal links,
one-to-many account-to-transfer links, transaction links to both account and category,
and recurring transaction links to a user, account, and category.

## Validation and security

- MySQL prepared statements and parameter binding are used for database operations.
- Passwords are hashed with `password_hash()` and verified with `password_verify()`.
- User-owned data is filtered with `user_id` restrictions.
- Form values are checked for required fields and valid numeric/date values.
- Output displayed in HTML is escaped with `htmlspecialchars()`.
- Session login checks protect private pages.
- Destructive actions use confirmation prompts.
- Foreign keys and cascade rules preserve referential integrity.

## Demonstration checklist

1. Register and log in.
2. Create, edit, and delete an account or category.
3. Add income and expense transactions.
4. Show the dashboard totals and account balance updates.
5. Create or update a monthly budget.
6. Create a savings goal and deposit funds.
7. Transfer money between accounts.
8. Explain the tables, primary keys, foreign keys, 3NF design, and CRUD operations.
