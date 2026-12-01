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
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<main class="auth-shell">
    <div class="auth-card">
        <div class="auth-brand"><i class="bi bi-person-plus"></i></div>
        <div class="auth-heading">
            <p>PERSONAL FINANCE MANAGER</p>
            <h1>Create account</h1>
            <span>Start tracking your money in a few simple steps.</span>
        </div>
        <div>
            <?php if ($message): ?><div class="alert alert-<?php echo $messageType; ?>"><?php echo htmlspecialchars($message); ?></div><?php endif; ?>
            <form method="POST" id="registerForm" autocomplete="off">
                <div class="mb-3"><label class="form-label">Username</label><input type="text" name="username" id="registerUsername" class="form-control" placeholder="Choose a username" value="" autocomplete="username" maxlength="50" required></div>
                <div class="mb-3"><label class="form-label">Email</label><input type="email" name="email" id="registerEmail" class="form-control" placeholder="you@example.com" value="" autocomplete="email" maxlength="100" required></div>
                <div class="mb-3"><label class="form-label">Password</label><input type="password" name="password" id="registerPassword" class="form-control" placeholder="At least 8 characters" value="" autocomplete="new-password" minlength="8" required></div>
                <div class="mb-3"><label class="form-label">Confirm password</label><input type="password" name="confirm_password" id="registerConfirmPassword" class="form-control" placeholder="Repeat your password" value="" autocomplete="new-password" minlength="8" required></div>
                <button class="btn btn-primary w-100 auth-submit"><i class="bi bi-person-plus"></i> Create account</button>
            </form>
            <p class="text-center mt-3 mb-0">Already registered? <a href="login.php">Login</a></p>
        </div>
    </main>
</div>
<script src="app.js"></script>
</body>
</html>