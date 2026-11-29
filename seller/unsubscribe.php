<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

$cronConfigPath = __DIR__ . '/../config/cron.local.php';
$cronConfig = is_file($cronConfigPath) ? require $cronConfigPath : [];
$secret = (string)(getenv('CHOOSERY_CRON_SECRET') ?: ($cronConfig['cron_secret'] ?? ''));
$userId = filter_input(INPUT_GET, 'u', FILTER_VALIDATE_INT);
$token = (string)($_GET['t'] ?? '');
$valid = false;

if ($secret !== '' && $userId && $userId > 0 && preg_match('/^[a-f0-9]{64}$/', $token)) {
    $expected = hash_hmac('sha256', 'engagement-unsubscribe:' . $userId, $secret);
    $valid = hash_equals($expected, $token);
}

if ($valid) {
    $q = $pdo->prepare('UPDATE users SET engagement_email_enabled = 0 WHERE id = ?');
    $q->execute([$userId]);
    $message = 'You have been unsubscribed from Choosery store reminder emails.';
} else {
    http_response_code(400);
    $message = 'This unsubscribe link is invalid. You can manage reminder preferences from your seller dashboard.';
}

$title = 'Email preferences';
require '../includes/header.php';
?>
<div class="card card-body mx-auto" style="max-width:640px">
    <h1 class="h4">Email preferences</h1>
    <p class="mb-0"><?= e($message) ?></p>
    <a class="btn btn-outline-success align-self-start mt-3" href="/auth/login.php">Seller login</a>
</div>
<?php require '../includes/footer.php'; ?>
