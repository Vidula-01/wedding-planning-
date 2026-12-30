<?php
declare(strict_types=1);

/* ==========================================================
   WEDORA - home page data endpoint
   Returns the live number of registered couples, visitor name,
   and admin-managed home page content (features, FAQs, settings).
   ========================================================== */

require __DIR__ . '/config.php';
require __DIR__ . '/admin_auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

define('REGISTRATIONS_FILE', __DIR__ . '/../database/registrations.csv');

$user = null;
if (!empty($_SESSION['user_email'])) {
    $name  = (string)($_SESSION['user_name'] ?? 'there');
    $parts = preg_split('/\s+/u', trim($name)) ?: ['there'];
    $user  = [
        'first_name' => $parts[0],
        'email'      => (string)$_SESSION['user_email'],
    ];
}

$couples      = 0;
$source       = 'file';
$siteSettings = null;
$features     = null;
$faqs         = null;

try {
    $pdo = db();
    ensure_site_content_schema($pdo);

    $couples = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $source  = 'database';

    $siteSettings = [];
    foreach ($pdo->query('SELECT setting_key, setting_value FROM site_settings')->fetchAll() as $row) {
        $siteSettings[$row['setting_key']] = (string)($row['setting_value'] ?? '');
    }

    $features = $pdo->query("SELECT id, title, description FROM site_items WHERE section_type = 'feature' ORDER BY sort_order ASC, id ASC")->fetchAll();
    $faqs     = $pdo->query("SELECT id, title, description FROM site_items WHERE section_type = 'faq' ORDER BY sort_order ASC, id ASC")->fetchAll();
} catch (Throwable $e) {
    // MySQL not running — count the rows in the CSV backup instead.
    if (is_readable(REGISTRATIONS_FILE)) {
        $fp = fopen(REGISTRATIONS_FILE, 'r');
        if ($fp) {
            $first = true;
            while (($row = fgetcsv($fp)) !== false) {
                if ($first) { $first = false; continue; }
                if ($row !== [null] && count(array_filter($row)) > 0) {
                    $couples++;
                }
            }
            fclose($fp);
        }
    }
}

echo json_encode([
    'success'       => true,
    'source'        => $source,
    'user'          => $user,
    'stats'         => [
        'couples' => $couples,
        'tools'   => 4,
    ],
    'site_settings' => $siteSettings,
    'features'      => $features,
    'faqs'          => $faqs,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
