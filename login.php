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
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<main class="auth-shell">
    <div class="auth-card">
        <div class="auth-brand"><i class="bi bi-wallet2"></i></div>
        <div class="auth-heading">
            <p>PERSONAL FINANCE MANAGER</p>
            <h1>Welcome back</h1>
            <span>Sign in to view and manage your money.</span>
        </div>
        <div>
            <?php if (isset($_GET['registered'])): ?><div class="alert alert-success">Registration successful. Please log in.</div><?php endif; ?>
            <?php if (isset($_GET['reset'])): ?><div class="alert alert-success">Password reset successfully. Please log in.</div><?php endif; ?>
            <?php if ($message): ?><div class="alert alert-danger"><?php echo htmlspecialchars($message); ?></div><?php endif; ?>
            <form method="POST" id="loginForm" autocomplete="off">
                <div class="mb-3"><label class="form-label">Username or email</label><input type="text" name="login" id="loginUsername" class="form-control" placeholder="Enter your username or email" value="" autocomplete="username" required autofocus></div>
                <div class="mb-3"><label class="form-label">Password</label><input type="password" name="password" id="loginPassword" class="form-control" placeholder="Enter your password" value="" autocomplete="current-password" required></div>
                <button class="btn btn-primary w-100 auth-submit"><i class="bi bi-box-arrow-in-right"></i> Sign in</button>
            </form>
            <div class="auth-links"><a href="forgot_password.php">Forgot password?</a><a href="register.php">Create an account</a></div>
        </div>
    </div>
</main>
<script src="app.js"></script>
</body>
</html>