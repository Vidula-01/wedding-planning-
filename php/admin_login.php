<?php
declare(strict_types=1);

/* ==========================================================
   WEDORA - Admin Login Endpoint
   Validates dedicated administrator email & password against
   the `admins` table and establishes an isolated admin session.
   ========================================================== */

require __DIR__ . '/config.php';
require __DIR__ . '/admin_auth.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    admin_respond(405, ['success' => false, 'message' => 'Method not allowed.']);
}

$raw = file_get_contents('php://input');
$input = $raw ? json_decode($raw, true) : null;
$data = is_array($input) ? $input : $_POST;

$email    = strtolower(trim((string)($data['email'] ?? '')));
$password = (string)($data['password'] ?? '');

$errors = [];
if ($email === '') {
    $errors['email'] = 'Please enter your admin email address.';
} elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $errors['email'] = 'Enter a valid email address.';
}

if ($password === '') {
    $errors['password'] = 'Please enter your admin password.';
} elseif (strlen($password) < 6) {
    $errors['password'] = 'Password must be at least 6 characters.';
}

if ($errors) {
    admin_respond(422, [
        'success' => false,
        'message' => 'Please fix the highlighted fields.',
        'errors'  => $errors,
    ]);
}

try {
    $pdo = db();
    ensure_admin_schema($pdo);

    $stmt = $pdo->prepare(
        'SELECT id, full_name, email, role, password_hash, is_active FROM admins WHERE email = :email LIMIT 1'
    );
    $stmt->execute([':email' => $email]);
    $admin = $stmt->fetch();

    if (!$admin || !password_verify($password, (string)$admin['password_hash'])) {
        admin_respond(401, [
            'success' => false,
            'message' => 'Invalid admin email or password.',
        ]);
    }

    if ((int)$admin['is_active'] !== 1) {
        admin_respond(403, [
            'success' => false,
            'message' => 'This admin account is currently deactivated.',
        ]);
    }

    $pdo->prepare('UPDATE admins SET last_login_at = NOW() WHERE id = :id')
        ->execute([':id' => (int)$admin['id']]);

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }

    $_SESSION['admin_id']    = (int)$admin['id'];
    $_SESSION['admin_name']  = (string)$admin['full_name'];
    $_SESSION['admin_email'] = (string)$admin['email'];
    $_SESSION['admin_role']  = (string)$admin['role'];

    admin_respond(200, [
        'success' => true,
        'message' => 'Welcome, ' . $admin['full_name'] . '! Opening Admin Panel…',
        'admin'   => [
            'id'        => (int)$admin['id'],
            'full_name' => (string)$admin['full_name'],
            'email'     => (string)$admin['email'],
            'role'      => (string)$admin['role'],
        ],
    ]);
} catch (Throwable $e) {
    error_log('[WEDORA admin_login] ' . $e->getMessage());
    admin_respond(503, [
        'success' => false,
        'message' => 'Could not connect to the database. Make sure Apache and MySQL are running.',
    ]);
}
