<?php
declare(strict_types=1);

date_default_timezone_set('Africa/Lagos');
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/email.php';

$cronConfigPath = __DIR__ . '/../config/cron.local.php';
$cronConfig = is_file($cronConfigPath) ? require $cronConfigPath : [];
$expectedSecret = (string)(getenv('CHOOSERY_CRON_SECRET') ?: ($cronConfig['cron_secret'] ?? ''));
$authorization = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
$providedSecret = '';

if (preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)) {
    $providedSecret = trim($matches[1]);
}

if ($expectedSecret === '' || $providedSecret === '' || !hash_equals($expectedSecret, $providedSecret)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Forbidden']);
    exit;
}

// Run on Monday, Wednesday and Friday only: no more than three reminders per week.
$weekday = (int)date('N');
$campaigns = [
    1 => [
        'key' => 'weekly-store-checkin',
        'subject' => 'A quick Choosery store check-in',
        'intro' => 'Your Choosery store is ready for your attention this week.',
        'tip' => 'Review your product photos, prices and availability. Small updates help keep your catalogue useful to potential customers.',
    ],
    3 => [
        'key' => 'share-your-store',
        'subject' => 'Help more customers find your Choosery store',
        'intro' => 'Have you shared your store link recently?',
        'tip' => 'Share your store on WhatsApp or your social pages so people can browse your products and contact you.',
    ],
    5 => [
        'key' => 'invite-a-seller',
        'subject' => 'Grow with other businesses on Choosery',
        'intro' => 'Know another business owner who could use an online store?',
        'tip' => 'Invite them to Choosery using your personal referral link. You can also share your own store link again this weekend.',
    ],
];

if (!isset($campaigns[$weekday])) {
    echo json_encode(['ok' => true, 'message' => 'No reminder scheduled today.', 'sent' => 0, 'skipped' => 0]);
    exit;
}

if (!function_exists('curl_init')) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'PHP cURL is required to send email.']);
    exit;
}

$campaign = $campaigns[$weekday];
$scheduledDate = date('Y-m-d');
$baseUrl = app_url();
$sent = 0;
$skipped = 0;
$failed = 0;

$sql = "SELECT u.id, u.name, u.email, s.name AS store_name, s.slug,
               COUNT(p.id) AS product_count,
               SUM(CASE WHEN p.available = 1 AND p.moderation_status = 'approved' THEN 1 ELSE 0 END) AS approved_count
        FROM users u
        JOIN stores s ON s.user_id = u.id
        LEFT JOIN products p ON p.store_id = s.id
        WHERE u.role = 'seller'
          AND u.account_status = 'active'
          AND u.engagement_email_enabled = 1
        GROUP BY u.id, s.id";
$users = $pdo->query($sql)->fetchAll();

foreach ($users as $seller) {
    // Only remind sellers who have created a store and at least one product listing.
    if ((int)$seller['product_count'] < 1) {
        $skipped++;
        continue;
    }

    $claim = $pdo->prepare(
        "INSERT IGNORE INTO seller_engagement_email_log
         (user_id, scheduled_date, campaign_key, status, attempts)
         VALUES (?, ?, ?, 'pending', 1)"
    );
    $claim->execute([(int)$seller['id'], $scheduledDate, $campaign['key']]);

    if ($claim->rowCount() === 0) {
        $existing = $pdo->prepare(
            'SELECT status FROM seller_engagement_email_log WHERE user_id = ? AND scheduled_date = ?'
        );
        $existing->execute([(int)$seller['id'], $scheduledDate]);
        $status = $existing->fetchColumn();

        if ($status !== 'failed') {
            $skipped++;
            continue;
        }

        $retry = $pdo->prepare(
            "UPDATE seller_engagement_email_log
             SET status = 'pending', attempts = attempts + 1, last_error = NULL, campaign_key = ?
             WHERE user_id = ? AND scheduled_date = ? AND status = 'failed'"
        );
        $retry->execute([$campaign['key'], (int)$seller['id'], $scheduledDate]);
        if ($retry->rowCount() === 0) {
            $skipped++;
            continue;
        }
    }

    try {
        $referralCode = ensure_referral_code((int)$seller['id']);
        $storeUrl = $baseUrl . '/public/store.php?slug=' . rawurlencode($seller['slug']);
        $referralUrl = referral_url($referralCode);
        $safeName = htmlspecialchars((string)$seller['name'], ENT_QUOTES, 'UTF-8');
        $safeStoreName = htmlspecialchars((string)$seller['store_name'], ENT_QUOTES, 'UTF-8');
        $safeStoreUrl = htmlspecialchars($storeUrl, ENT_QUOTES, 'UTF-8');
        $safeReferralUrl = htmlspecialchars($referralUrl, ENT_QUOTES, 'UTF-8');

        if ((int)$seller['approved_count'] > 0) {
            $listingNote = 'Your store currently has ' . (int)$seller['approved_count'] .
                ' approved product listing(s). Check that their prices and availability are up to date.';
        } else {
            $listingNote = 'You have submitted product listing(s). Check your Products page for their review status and make sure your catalogue is ready for customers.';
        }

        $html = '<p>Hello ' . $safeName . ',</p>'
            . '<p>' . htmlspecialchars($campaign['intro'], ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p>' . htmlspecialchars($campaign['tip'], ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p>' . htmlspecialchars($listingNote, ENT_QUOTES, 'UTF-8') . '</p>'
            . '<p><strong>' . $safeStoreName . '</strong><br><a href="' . $safeStoreUrl . '">Visit your Choosery store</a></p>'
            . '<p><a href="' . $safeStoreUrl . '">Share your store link</a></p>'
            . '<p>Invite another seller: <a href="' . $safeReferralUrl . '">' . $safeReferralUrl . '</a></p>'
            . '<hr><p style="font-size:12px;color:#666">You are receiving these optional Choosery store reminders because you enabled them in your seller dashboard. '
            . '<a href="' . htmlspecialchars($baseUrl . '/seller/unsubscribe.php?u=' . (int)$seller['id'] . '&t=' . hash_hmac('sha256', 'engagement-unsubscribe:' . (int)$seller['id'], $expectedSecret), ENT_QUOTES, 'UTF-8') . '">Unsubscribe from reminders</a>.</p>';

        $text = "Hello " . $seller['name'] . ",\n\n"
            . $campaign['intro'] . "\n" . $campaign['tip'] . "\n\n"
            . $listingNote . "\n\nYour store: " . $storeUrl
            . "\nInvite another seller: " . $referralUrl
            . "\n\nUnsubscribe: " . $baseUrl . '/seller/unsubscribe.php?u=' . (int)$seller['id']
            . '&t=' . hash_hmac('sha256', 'engagement-unsubscribe:' . (int)$seller['id'], $expectedSecret);

        $ok = send_choosery_engagement_email(
            (string)$seller['email'],
            (string)$seller['name'],
            $campaign['subject'],
            $html,
            $text
        );

        if ($ok) {
            $update = $pdo->prepare(
                "UPDATE seller_engagement_email_log
                 SET status = 'sent', sent_at = NOW(), last_error = NULL
                 WHERE user_id = ? AND scheduled_date = ?"
            );
            $update->execute([(int)$seller['id'], $scheduledDate]);
            $sent++;
        } else {
            $update = $pdo->prepare(
                "UPDATE seller_engagement_email_log
                 SET status = 'failed', last_error = 'Email provider rejected or could not send the message'
                 WHERE user_id = ? AND scheduled_date = ?"
            );
            $update->execute([(int)$seller['id'], $scheduledDate]);
            $failed++;
        }
    } catch (Throwable $error) {
        error_log('Choosery seller engagement reminder failed for user ' . (int)$seller['id'] . ': ' . $error->getMessage());
        $update = $pdo->prepare(
            "UPDATE seller_engagement_email_log
             SET status = 'failed', last_error = 'Unexpected processing error'
             WHERE user_id = ? AND scheduled_date = ?"
        );
        $update->execute([(int)$seller['id'], $scheduledDate]);
        $failed++;
    }
}

echo json_encode([
    'ok' => true,
    'date' => $scheduledDate,
    'campaign' => $campaign['key'],
    'sent' => $sent,
    'skipped' => $skipped,
    'failed' => $failed,
]);
