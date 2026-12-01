<?php
include 'config.php';

if (isset($_SESSION['user_id'])) {
    header("Location: index.php");
    exit();
}

$message = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $login = trim($_POST['login'] ?? '');
    $password = $_POST['password'] ?? '';

    $stmt = $conn->prepare("SELECT user_id, username, email, password_hash, profile_picture FROM users WHERE username = ? OR email = ? LIMIT 1");
    $stmt->bind_param("ss", $login, $login);
    $stmt->execute();
    $result = $stmt->get_result();
    $user = $result->fetch_assoc();
    $stmt->close();

    if ($user && password_verify($password, $user['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$user['user_id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['email'] = $user['email'];
        $_SESSION['profile_picture'] = $user['profile_picture'];
        header("Location: index.php");
        exit();
    }

    $message = 'Invalid username/email or password.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="assets/css/style.css?v=<?php echo filemtime(__DIR__ . '/assets/css/style.css'); ?>">
</head>
<body>
<main class="auth-shell">
    <section class="auth-card">
        <aside class="auth-aside">
            <a class="auth-brand" href="index.php" aria-label="Personal Finance Manager home"><i class="bi bi-wallet2"></i></a>
            <p class="auth-aside-kicker">PERSONAL FINANCE MANAGER</p>
            <h2>Your money,<br>in focus.</h2>
            <p class="auth-aside-copy">A clearer view of your everyday finances starts here.</p>
            <ul class="auth-benefits">
                <li><i class="bi bi-check-circle"></i> Keep spending organized</li>
                <li><i class="bi bi-check-circle"></i> Make progress toward goals</li>
                <li><i class="bi bi-check-circle"></i> Your account stays personal</li>
            </ul>
        </aside>
        <section class="auth-content" aria-labelledby="authTitle">
            <div class="auth-heading">
                <p>WELCOME BACK</p>
                <h1 id="authTitle">Sign in</h1>
                <span>Enter your account details to continue.</span>
            </div>
            <?php if (isset($_GET['registered'])): ?><div class="alert alert-success" role="status">Your account is ready. Sign in to continue.</div><?php endif; ?>
            <?php if (isset($_GET['reset'])): ?><div class="alert alert-success" role="status">Your password was reset. Sign in with your new password.</div><?php endif; ?>
            <?php if ($message): ?><div class="alert alert-danger" role="alert"><?php echo htmlspecialchars($message); ?></div><?php endif; ?>
            <form method="POST" id="loginForm" autocomplete="on">
                <div class="auth-field">
                    <label class="form-label" for="loginUsername">Username or email</label>
                    <input type="text" name="login" id="loginUsername" class="form-control" placeholder="e.g. alex or alex@example.com" autocomplete="username" required autofocus>
                </div>
                <div class="auth-field">
                    <label class="form-label" for="loginPassword">Password</label>
                    <div class="auth-password-field">
                        <input type="password" name="password" id="loginPassword" class="form-control" placeholder="Enter your password" autocomplete="current-password" required>
                        <button class="password-visibility" type="button" data-password-toggle="loginPassword" aria-label="Show password" aria-pressed="false"><i class="bi bi-eye"></i></button>
                    </div>
                </div>
                <button class="btn btn-primary w-100 auth-submit" type="submit"><i class="bi bi-box-arrow-in-right"></i> Sign in</button>
            </form>
            <div class="auth-links"><a href="forgot_password.php">Forgot password?</a><span>New here? <a href="register.php">Create an account</a></span></div>
            <p class="auth-privacy"><i class="bi bi-shield-lock"></i> Sign in securely to your personal account.</p>
        </section>
    </section>
</main>
<script src="app.js"></script>
</body>
</html>