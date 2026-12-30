<?php
declare(strict_types=1);

/* ==========================================================
   WEDORA - Admin Authentication & Schema Guard
   Separate session namespace (`admin_id`, `admin_email`, etc.)
   so administrator sessions never mix with couple sessions.
   ========================================================== */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

const DEFAULT_ADMIN_NAME  = 'Wedora Administrator';
const DEFAULT_ADMIN_EMAIL = 'admin@wedora.lk';
const DEFAULT_ADMIN_PASS  = 'Admin@2026';

function admin_respond(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function admin_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t'
    );
    $stmt->execute([':t' => $table]);
    return (int)$stmt->fetchColumn() > 0;
}

function ensure_site_content_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS site_settings (
            setting_key   VARCHAR(80) NOT NULL,
            setting_value TEXT NULL,
            updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (setting_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS site_items (
            id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
            section_type ENUM('feature','faq') NOT NULL DEFAULT 'faq',
            title        VARCHAR(255) NOT NULL,
            description  TEXT NOT NULL,
            sort_order   INT NOT NULL DEFAULT 0,
            created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_site_items_type (section_type, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $settingsCount = (int)$pdo->query('SELECT COUNT(*) FROM site_settings')->fetchColumn();
    if ($settingsCount === 0) {
        $defaults = [
            'hero_subtitle'     => 'The all-in-one wedding planning app for Sri Lankan couples. Track tasks, manage your budget, handle guests and connect with vendors – all in one place.',
            'announcement_text' => '',
            'contact_email'     => 'hello@wedora.lk',
            'contact_phone'     => '+94 11 234 5678',
            'office_location'   => 'Kandy, Sri Lanka',
            'office_hours'      => 'Weekdays, 9am – 6pm',
        ];
        $ins = $pdo->prepare('INSERT IGNORE INTO site_settings (setting_key, setting_value) VALUES (:k, :v)');
        foreach ($defaults as $k => $v) {
            $ins->execute([':k' => $k, ':v' => $v]);
        }
    }

    $itemsCount = (int)$pdo->query('SELECT COUNT(*) FROM site_items')->fetchColumn();
    if ($itemsCount === 0) {
        $seedItems = [
            ['feature', 'Checklists that know your timeline', 'Tasks appear month by month from engagement to homecoming, so you always know what needs attention this week.', 1],
            ['feature', 'A budget in rupees, not guesses', 'Set a total, split it across hall, catering, photography and dresses, and watch every advance payment update the balance instantly.', 2],
            ['feature', 'Guest lists and seating', 'Collect RSVPs, record dietary needs, group families by table and export a clean list for the hall manager.', 3],
            ['feature', 'Vendors kept together', 'Hotels, dancers, salons, photographers and poruwa decorators – with quotes, phone numbers and contract dates beside each name.', 4],
            ['feature', 'One shared calendar', 'Fittings, tastings, nekath times and payment deadlines sit on a single calendar both partners can see.', 5],
            ['feature', 'Plan together, from anywhere', 'Invite your partner or your family to the same plan. Changes show up for everyone, so nobody books the same thing twice.', 6],
            ['faq', 'Does WEDORA cost anything?', 'No. Creating an account and using the task, budget, guest and vendor tools is free. If we add paid extras later, everything you have already built stays yours and stays free.', 1],
            ['faq', 'Can my partner and I use the same plan?', 'Yes. Invite your partner by email and you share one plan. Both of you see the same tasks, the same budget and the same guest list, updated live.', 2],
            ['faq', 'Does it handle two ceremonies?', 'It does. Keep separate guest lists, budgets and timelines for the wedding day and the homecoming, and view the combined cost whenever you need it.', 3],
            ['faq', 'Where is my information stored?', 'In our own database. Passwords are hashed and never stored as plain text, and your plan is visible only to the people you invite.'],
            ['faq', 'I have already started on a spreadsheet. Can I move it across?', 'Yes. Paste your guest list straight into the guest page and it fills the table for you. Budget lines can be added the same way.', 5],
            ['faq', 'Does it work on a phone?', 'WEDORA runs in any modern browser and is built for small screens first, so you can check a vendor quote while you are standing in the hall.', 6],
        ];
        // Fix index 9 which omitted sort_order 4 above
        $seedItems[9][3] = 4;
        $insItem = $pdo->prepare('INSERT INTO site_items (section_type, title, description, sort_order) VALUES (?, ?, ?, ?)');
        foreach ($seedItems as $row) {
            $insItem->execute([$row[0], $row[1], $row[2], (int)$row[3]]);
        }
    }
}

function ensure_admin_schema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS admins (
            id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
            full_name     VARCHAR(100) NOT NULL,
            email         VARCHAR(150) NOT NULL,
            role          ENUM('Super Admin','Moderator') NOT NULL DEFAULT 'Super Admin',
            password_hash VARCHAR(255) NOT NULL,
            is_active     TINYINT(1) NOT NULL DEFAULT 1,
            last_login_at DATETIME NULL,
            created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_admins_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $count = (int)$pdo->query('SELECT COUNT(*) FROM admins')->fetchColumn();
    if ($count === 0) {
        $hash = password_hash(DEFAULT_ADMIN_PASS, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare(
            'INSERT INTO admins (full_name, email, role, password_hash, is_active) VALUES (:name, :email, :role, :hash, 1)'
        );
        $stmt->execute([
            ':name'  => DEFAULT_ADMIN_NAME,
            ':email' => DEFAULT_ADMIN_EMAIL,
            ':role'  => 'Super Admin',
            ':hash'  => $hash,
        ]);
    }

    ensure_site_content_schema($pdo);
}

function require_admin_json(): int
{
    if (empty($_SESSION['admin_id'])) {
        admin_respond(401, [
            'success' => false,
            'message' => 'Admin authentication required. Please log in.',
        ]);
    }
    return (int)$_SESSION['admin_id'];
}
