<?php
include 'config.php';

if (isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

$message = '';
$messageType = 'danger';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (!preg_match('/^[A-Za-z0-9_]{3,50}$/', $username)) {
        $message = 'Username must be 3-50 characters and use only letters, numbers, or underscores.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $message = 'Enter a valid email address.';
    } elseif (strlen($password) < 8) {
        $message = 'Password must be at least 8 characters.';
    } elseif ($password !== $confirmPassword) {
        $message = 'Passwords do not match.';
    } else {
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $conn->prepare("INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)");
        $stmt->bind_param("sss", $username, $email, $passwordHash);

        if ($stmt->execute()) {
            $stmt->close();
            header("Location: login.php?registered=1");
            exit();
        }

        $message = $stmt->errno === 1062 ? 'Username or email is already registered.' : 'Registration failed. Please try again.';
        $stmt->close();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/assets/css/style.css'); ?>">
</head>
<body>
<main class="auth-shell">
    <section class="auth-card auth-card-register">
        <aside class="auth-aside">
            <a class="auth-brand" href="index.php" aria-label="Personal Finance Manager home"><i class="bi bi-wallet2"></i></a>
            <p class="auth-aside-kicker">PERSONAL FINANCE MANAGER</p>
            <h2>Start with a<br>clear picture.</h2>
            <p class="auth-aside-copy">Build better money habits one simple step at a time.</p>
            <ul class="auth-benefits">
                <li><i class="bi bi-check-circle"></i> Track income and expenses</li>
                <li><i class="bi bi-check-circle"></i> Plan budgets that work for you</li>
                <li><i class="bi bi-check-circle"></i> Save toward what matters</li>
            </ul>
        </aside>
        <section class="auth-content" aria-labelledby="authTitle">
            <div class="auth-heading">
                <p>GET STARTED</p>
                <h1 id="authTitle">Create your account</h1>
                <span>It only takes a moment to get set up.</span>
            </div>
            <?php if ($message): ?><div class="alert alert-<?php echo $messageType; ?>" role="alert"><?php echo htmlspecialchars($message); ?></div><?php endif; ?>
            <form method="POST" id="registerForm" autocomplete="on">
                <div class="auth-field">
                    <label class="form-label" for="registerUsername">Username</label>
                    <input type="text" name="username" id="registerUsername" class="form-control" placeholder="Choose a username" autocomplete="username" minlength="3" maxlength="50" aria-describedby="usernameHint" required>
                    <small class="auth-hint" id="usernameHint">Use 3-50 letters, numbers, or underscores.</small>
                </div>
                <div class="auth-field">
                    <label class="form-label" for="registerEmail">Email address</label>
                    <input type="email" name="email" id="registerEmail" class="form-control" placeholder="you@example.com" autocomplete="email" maxlength="100" required>
                </div>
                <div class="auth-field">
                    <label class="form-label" for="registerPassword">Password</label>
                    <div class="auth-password-field">
                        <input type="password" name="password" id="registerPassword" class="form-control" placeholder="Create a password" autocomplete="new-password" minlength="8" aria-describedby="passwordHint" required>
                        <button class="password-visibility" type="button" data-password-toggle="registerPassword" aria-label="Show password" aria-pressed="false"><i class="bi bi-eye"></i></button>
                    </div>
                    <small class="auth-hint" id="passwordHint">Use at least 8 characters.</small>
                </div>
                <div class="auth-field">
                    <label class="form-label" for="registerConfirmPassword">Confirm password</label>
                    <div class="auth-password-field">
                        <input type="password" name="confirm_password" id="registerConfirmPassword" class="form-control" placeholder="Enter the same password again" autocomplete="new-password" minlength="8" required>
                        <button class="password-visibility" type="button" data-password-toggle="registerConfirmPassword" aria-label="Show password" aria-pressed="false"><i class="bi bi-eye"></i></button>
                    </div>
                </div>
                <button class="btn btn-primary w-100 auth-submit" type="submit"><i class="bi bi-person-plus"></i> Create account</button>
            </form>
            <p class="auth-account-link">Already have an account? <a href="login.php">Sign in</a></p>
            <p class="auth-privacy"><i class="bi bi-shield-lock"></i> Your password is stored securely.</p>
        </section>
    </section>
</main>
<script src="app.js"></script>
</body>
</html>