<?php
declare(strict_types=1);

/* ==========================================================
   WEDORA - Admin Management REST API
   Full Add / Edit / Delete control across every website page
   and planning module. Protected by require_admin_json().
   ========================================================== */

require __DIR__ . '/config.php';
require __DIR__ . '/admin_auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

const ADMIN_VENDOR_CATEGORIES = [
    'Photography',
    'Videography',
    'Venue',
    'Catering',
    'Decorations',
    'Florist',
    'Others',
];

function read_body(): array
{
    $raw = file_get_contents('php://input');
    $decoded = $raw ? json_decode($raw, true) : null;
    return is_array($decoded) ? $decoded : $_POST;
}

function money_val($v): float
{
    return max(0.0, round((float)$v, 2));
}

function sync_user_spent_budget(PDO $pdo, int $uid): void
{
    if ($uid <= 0 || !admin_table_exists($pdo, 'budget_items') || !admin_table_exists($pdo, 'wedding_details')) {
        return;
    }
    $s = $pdo->prepare('SELECT COALESCE(SUM(actual), 0) FROM budget_items WHERE user_id = :uid');
    $s->execute([':uid' => $uid]);
    $spent = (float)$s->fetchColumn();

    $chk = $pdo->prepare('SELECT id FROM wedding_details WHERE user_id = :uid LIMIT 1');
    $chk->execute([':uid' => $uid]);
    if ($chk->fetch()) {
        $pdo->prepare('UPDATE wedding_details SET spent_budget = :spent WHERE user_id = :uid')
            ->execute([':spent' => $spent, ':uid' => $uid]);
    } else {
        $pdo->prepare('INSERT INTO wedding_details (user_id, spent_budget) VALUES (:uid, :spent)')
            ->execute([':uid' => $uid, ':spent' => $spent]);
    }
}

try {
    $adminId = require_admin_json();
    $pdo = db();
    ensure_admin_schema($pdo);

    /* Verify current admin account is still active */
    $admStmt = $pdo->prepare('SELECT id, full_name, email, role, is_active, last_login_at, created_at FROM admins WHERE id = :id LIMIT 1');
    $admStmt->execute([':id' => $adminId]);
    $currentAdmin = $admStmt->fetch();

    if (!$currentAdmin || (int)$currentAdmin['is_active'] !== 1) {
        unset($_SESSION['admin_id'], $_SESSION['admin_name'], $_SESSION['admin_email'], $_SESSION['admin_role']);
        admin_respond(401, ['success' => false, 'message' => 'Admin session expired or inactive.']);
    }

    $action = trim((string)($_GET['action'] ?? $_POST['action'] ?? 'overview'));
    $method = $_SERVER['REQUEST_METHOD'];

    $postActions = [
        'save_site_settings', 'save_site_item', 'delete_site_item',
        'create_couple', 'update_couple', 'delete_couple',
        'save_vendor', 'delete_vendor',
        'save_task', 'update_task_status', 'delete_task',
        'save_guest', 'delete_guest',
        'save_budget_item', 'delete_budget_item',
        'save_payment', 'update_payment_status', 'delete_payment',
        'add_subscriber', 'delete_subscriber',
        'update_admin_profile', 'change_admin_password', 'create_admin', 'toggle_admin_status', 'delete_admin',
    ];
    if (in_array($action, $postActions, true) && $method !== 'POST') {
        admin_respond(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    /* ======================================================
       1. OVERVIEW
       ====================================================== */
    if ($action === 'overview') {
        $hasUsers       = admin_table_exists($pdo, 'users');
        $hasWd          = admin_table_exists($pdo, 'wedding_details');
        $hasTasks       = admin_table_exists($pdo, 'tasks');
        $hasBudget      = admin_table_exists($pdo, 'budget_items');
        $hasGuests      = admin_table_exists($pdo, 'guests');
        $hasVendors     = admin_table_exists($pdo, 'vendors');
        $hasPayments    = admin_table_exists($pdo, 'payments');
        $hasSubscribers = admin_table_exists($pdo, 'newsletter_subscribers');

        $totalCouples = $hasUsers ? (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() : 0;
        $newCouples30 = $hasUsers ? (int)$pdo->query('SELECT COUNT(*) FROM users WHERE created_at >= (NOW() - INTERVAL 30 DAY)')->fetchColumn() : 0;

        $upcomingWeddingsCount = 0;
        $configuredWeddings    = 0;
        $plannedBudget         = 0.0;
        $spentBudget           = 0.0;
        if ($hasWd) {
            $upcomingWeddingsCount = (int)$pdo->query('SELECT COUNT(*) FROM wedding_details WHERE wedding_date IS NOT NULL AND wedding_date >= CURDATE()')->fetchColumn();
            $configuredWeddings    = (int)$pdo->query('SELECT COUNT(*) FROM wedding_details WHERE wedding_date IS NOT NULL')->fetchColumn();
            $bRow = $pdo->query('SELECT COALESCE(SUM(total_budget),0) total_b, COALESCE(SUM(spent_budget),0) spent_b FROM wedding_details')->fetch();
            $plannedBudget = (float)($bRow['total_b'] ?? 0);
            $spentBudget   = (float)($bRow['spent_b'] ?? 0);
        }
        if ($hasBudget) {
            $biRow = $pdo->query('SELECT COALESCE(SUM(estimated),0) est, COALESCE(SUM(actual),0) act FROM budget_items')->fetch();
            if ($plannedBudget <= 0) {
                $plannedBudget = (float)($biRow['est'] ?? 0);
            }
            $actualFromItems = (float)($biRow['act'] ?? 0);
            if ($actualFromItems > $spentBudget) {
                $spentBudget = $actualFromItems;
            }
        }

        $totalVendors     = $hasVendors ? (int)$pdo->query('SELECT COUNT(*) FROM vendors')->fetchColumn() : 0;
        $totalSubscribers = $hasSubscribers ? (int)$pdo->query('SELECT COUNT(*) FROM newsletter_subscribers')->fetchColumn() : 0;

        $tasksStats = ['total' => 0, 'completed' => 0, 'in_progress' => 0, 'todo' => 0];
        if ($hasTasks) {
            $tr = $pdo->query("
                SELECT
                    COUNT(*) AS total,
                    COALESCE(SUM(status = 'Completed'), 0) AS completed,
                    COALESCE(SUM(status = 'In Progress'), 0) AS in_progress,
                    COALESCE(SUM(status = 'To Do'), 0) AS todo
                FROM tasks
            ")->fetch();
            $tasksStats = [
                'total'       => (int)($tr['total'] ?? 0),
                'completed'   => (int)($tr['completed'] ?? 0),
                'in_progress' => (int)($tr['in_progress'] ?? 0),
                'todo'        => (int)($tr['todo'] ?? 0),
            ];
        }

        $guestStats = ['total' => 0, 'confirmed' => 0, 'pending' => 0, 'not_attending' => 0];
        if ($hasGuests) {
            $gr = $pdo->query("
                SELECT
                    COUNT(*) AS total,
                    COALESCE(SUM(rsvp = 'Confirmed'), 0) AS confirmed,
                    COALESCE(SUM(rsvp = 'Pending'), 0) AS pending,
                    COALESCE(SUM(rsvp = 'Not Attending'), 0) AS not_attending
                FROM guests
            ")->fetch();
            $guestStats = [
                'total'         => (int)($gr['total'] ?? 0),
                'confirmed'     => (int)($gr['confirmed'] ?? 0),
                'pending'       => (int)($gr['pending'] ?? 0),
                'not_attending' => (int)($gr['not_attending'] ?? 0),
            ];
        }

        $paymentStats = [
            'upcoming_count' => 0, 'upcoming_amount' => 0.0,
            'overdue_count'  => 0, 'overdue_amount'  => 0.0,
            'paid_count'     => 0, 'paid_amount'     => 0.0,
        ];
        if ($hasPayments) {
            $pdo->exec("UPDATE payments SET status = 'overdue' WHERE status = 'upcoming' AND due_date IS NOT NULL AND due_date < CURDATE()");
            $pr = $pdo->query("
                SELECT
                    COALESCE(SUM(status = 'upcoming'), 0) AS up_c,
                    COALESCE(SUM(CASE WHEN status = 'upcoming' THEN amount ELSE 0 END), 0) AS up_a,
                    COALESCE(SUM(status = 'overdue'), 0) AS ov_c,
                    COALESCE(SUM(CASE WHEN status = 'overdue' THEN amount ELSE 0 END), 0) AS ov_a,
                    COALESCE(SUM(status = 'paid'), 0) AS pd_c,
                    COALESCE(SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END), 0) AS pd_a
                FROM payments
            ")->fetch();
            $paymentStats = [
                'upcoming_count'  => (int)($pr['up_c'] ?? 0),
                'upcoming_amount' => (float)($pr['up_a'] ?? 0),
                'overdue_count'   => (int)($pr['ov_c'] ?? 0),
                'overdue_amount'  => (float)($pr['ov_a'] ?? 0),
                'paid_count'      => (int)($pr['pd_c'] ?? 0),
                'paid_amount'     => (float)($pr['pd_a'] ?? 0),
            ];
        }

        $recentCouples = [];
        if ($hasUsers) {
            $sql = $hasWd
                ? "SELECT u.id, u.full_name, u.email, u.phone, u.created_at,
                          wd.bride_name, wd.groom_name, wd.wedding_date, wd.wedding_venue, wd.total_budget
                   FROM users u
                   LEFT JOIN wedding_details wd ON wd.user_id = u.id
                   ORDER BY u.created_at DESC, u.id DESC
                   LIMIT 6"
                : "SELECT id, full_name, email, phone, created_at FROM users ORDER BY created_at DESC, id DESC LIMIT 6";
            $recentCouples = $pdo->query($sql)->fetchAll();
        }

        $upcomingWeddings = [];
        if ($hasUsers && $hasWd) {
            $upcomingWeddings = $pdo->query("
                SELECT u.id, u.full_name, wd.bride_name, wd.groom_name, wd.partner_name,
                       wd.wedding_date, wd.wedding_venue, wd.wedding_type,
                       DATEDIFF(wd.wedding_date, CURDATE()) AS days_left
                FROM wedding_details wd
                INNER JOIN users u ON u.id = wd.user_id
                WHERE wd.wedding_date IS NOT NULL AND wd.wedding_date >= CURDATE()
                ORDER BY wd.wedding_date ASC
                LIMIT 5
            ")->fetchAll();
        }

        $vendorCategories = [];
        if ($hasVendors) {
            $vendorCategories = $pdo->query("
                SELECT category, COUNT(*) AS count, COALESCE(AVG(price), 0) AS avg_price
                FROM vendors
                GROUP BY category
                ORDER BY count DESC, category ASC
            ")->fetchAll();
        }

        admin_respond(200, [
            'success' => true,
            'admin'   => $currentAdmin,
            'stats'   => [
                'total_couples'       => $totalCouples,
                'new_couples_30d'     => $newCouples30,
                'upcoming_weddings'   => $upcomingWeddingsCount,
                'configured_weddings' => $configuredWeddings,
                'planned_budget'      => $plannedBudget,
                'spent_budget'        => $spentBudget,
                'total_vendors'       => $totalVendors,
                'total_subscribers'   => $totalSubscribers,
                'tasks'               => $tasksStats,
                'guests'              => $guestStats,
                'payments'            => $paymentStats,
            ],
            'recent_couples'    => $recentCouples,
            'upcoming_weddings' => $upcomingWeddings,
            'vendor_categories' => $vendorCategories,
        ]);
    }

    /* ======================================================
       2. WEBSITE CONTENT (HOME PAGE: index.html)
       ====================================================== */
    if ($action === 'site_content') {
        $rows = $pdo->query('SELECT setting_key, setting_value FROM site_settings')->fetchAll();
        $settings = [];
        foreach ($rows as $r) {
            $settings[$r['setting_key']] = (string)($r['setting_value'] ?? '');
        }
        $features = $pdo->query("SELECT id, section_type, title, description, sort_order FROM site_items WHERE section_type = 'feature' ORDER BY sort_order ASC, id ASC")->fetchAll();
        $faqs     = $pdo->query("SELECT id, section_type, title, description, sort_order FROM site_items WHERE section_type = 'faq' ORDER BY sort_order ASC, id ASC")->fetchAll();

        admin_respond(200, [
            'success'  => true,
            'settings' => $settings,
            'features' => $features,
            'faqs'     => $faqs,
        ]);
    }

    if ($action === 'save_site_settings') {
        $b = read_body();
        $allowedKeys = ['hero_subtitle', 'announcement_text', 'contact_email', 'contact_phone', 'office_location', 'office_hours'];
        $stmt = $pdo->prepare('INSERT INTO site_settings (setting_key, setting_value) VALUES (:k, :v) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ($allowedKeys as $k) {
            if (array_key_exists($k, $b)) {
                $stmt->execute([':k' => $k, ':v' => trim((string)$b[$k])]);
            }
        }
        admin_respond(200, ['success' => true, 'message' => 'Home page settings saved!']);
    }

    if ($action === 'save_site_item') {
        $b     = read_body();
        $id    = (int)($b['id'] ?? 0);
        $type  = (string)($b['section_type'] ?? 'faq');
        $title = trim((string)($b['title'] ?? ''));
        $desc  = trim((string)($b['description'] ?? ''));
        $order = (int)($b['sort_order'] ?? 0);

        if (!in_array($type, ['feature', 'faq'], true)) {
            admin_respond(422, ['success' => false, 'message' => 'Invalid content section type.']);
        }
        if ($title === '' || mb_strlen($title) > 255) {
            admin_respond(422, ['success' => false, 'message' => 'Title / Question is required (max 255 chars).']);
        }
        if ($desc === '') {
            admin_respond(422, ['success' => false, 'message' => 'Description / Answer is required.']);
        }

        if ($id > 0) {
            $pdo->prepare('UPDATE site_items SET section_type = :type, title = :title, description = :desc, sort_order = :ord WHERE id = :id')
                ->execute([':type' => $type, ':title' => $title, ':desc' => $desc, ':ord' => $order, ':id' => $id]);
            admin_respond(200, ['success' => true, 'message' => 'Home page item updated.']);
        } else {
            $pdo->prepare('INSERT INTO site_items (section_type, title, description, sort_order) VALUES (:type, :title, :desc, :ord)')
                ->execute([':type' => $type, ':title' => $title, ':desc' => $desc, ':ord' => $order]);
            admin_respond(201, ['success' => true, 'message' => 'Home page item added.']);
        }
    }

    if ($action === 'delete_site_item') {
        $b  = read_body();
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            admin_respond(422, ['success' => false, 'message' => 'Valid item ID is required.']);
        }
        $stmt = $pdo->prepare('DELETE FROM site_items WHERE id = :id');
        $stmt->execute([':id' => $id]);
        if ($stmt->rowCount() === 0) {
            admin_respond(404, ['success' => false, 'message' => 'Item not found.']);
        }
        admin_respond(200, ['success' => true, 'message' => 'Item deleted from home page.']);
    }

    /* ======================================================
       3. COUPLES / USERS & WEDDING DETAILS
       ====================================================== */
    if ($action === 'couples') {
        $q = trim((string)($_GET['q'] ?? ''));
        $hasWd      = admin_table_exists($pdo, 'wedding_details');
        $hasTasks   = admin_table_exists($pdo, 'tasks');
        $hasGuests  = admin_table_exists($pdo, 'guests');
        $hasVendors = admin_table_exists($pdo, 'vendors');

        $select = "u.id, u.full_name, u.email, u.phone, u.address, u.created_at";
        $joins  = "";

        if ($hasWd) {
            $select .= ", wd.bride_name, wd.groom_name, wd.partner_name, wd.wedding_date, wd.wedding_type, wd.wedding_venue, wd.expected_guests, wd.total_budget, wd.spent_budget, wd.theme_notes";
            $joins  .= " LEFT JOIN wedding_details wd ON wd.user_id = u.id";
        }
        $select .= $hasTasks   ? ", (SELECT COUNT(*) FROM tasks t WHERE t.user_id = u.id) AS tasks_total, (SELECT COUNT(*) FROM tasks t WHERE t.user_id = u.id AND t.status = 'Completed') AS tasks_done" : ", 0 AS tasks_total, 0 AS tasks_done";
        $select .= $hasGuests  ? ", (SELECT COUNT(*) FROM guests g WHERE g.user_id = u.id) AS guests_total, (SELECT COUNT(*) FROM guests g WHERE g.user_id = u.id AND g.rsvp = 'Confirmed') AS guests_confirmed" : ", 0 AS guests_total, 0 AS guests_confirmed";
        $select .= $hasVendors ? ", (SELECT COUNT(*) FROM vendors v WHERE v.user_id = u.id) AS vendors_total" : ", 0 AS vendors_total";

        $where  = "";
        $params = [];
        if ($q !== '') {
            $where = $hasWd
                ? "WHERE (u.full_name LIKE :q OR u.email LIKE :q OR u.phone LIKE :q OR wd.wedding_venue LIKE :q OR wd.bride_name LIKE :q OR wd.groom_name LIKE :q)"
                : "WHERE (u.full_name LIKE :q OR u.email LIKE :q OR u.phone LIKE :q)";
            $params[':q'] = '%' . $q . '%';
        }

        $stmt = $pdo->prepare("SELECT $select FROM users u $joins $where ORDER BY u.created_at DESC, u.id DESC");
        $stmt->execute($params);

        admin_respond(200, [
            'success' => true,
            'couples' => $stmt->fetchAll(),
        ]);
    }

    if ($action === 'couple_detail') {
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            admin_respond(422, ['success' => false, 'message' => 'Valid couple ID is required.']);
        }

        $stmt = $pdo->prepare('SELECT id, full_name, email, phone, address, date_of_birth, created_at FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $user = $stmt->fetch();
        if (!$user) {
            admin_respond(404, ['success' => false, 'message' => 'Couple account not found.']);
        }

        $wd = null;
        if (admin_table_exists($pdo, 'wedding_details')) {
            $w = $pdo->prepare('SELECT * FROM wedding_details WHERE user_id = :uid LIMIT 1');
            $w->execute([':uid' => $id]);
            $wd = $w->fetch() ?: null;
        }

        $tasks = [];
        if (admin_table_exists($pdo, 'tasks')) {
            $ts = $pdo->prepare('SELECT id, title, category, due_date, priority, status FROM tasks WHERE user_id = :uid ORDER BY due_date IS NULL ASC, due_date ASC LIMIT 10');
            $ts->execute([':uid' => $id]);
            $tasks = $ts->fetchAll();
        }

        $payments = [];
        if (admin_table_exists($pdo, 'payments')) {
            $ps = $pdo->prepare('SELECT id, payment_name, amount, due_date, status FROM payments WHERE user_id = :uid ORDER BY due_date IS NULL ASC, due_date ASC LIMIT 10');
            $ps->execute([':uid' => $id]);
            $payments = $ps->fetchAll();
        }

        $guestsSummary = ['total' => 0, 'confirmed' => 0, 'pending' => 0];
        if (admin_table_exists($pdo, 'guests')) {
            $gs = $pdo->prepare("SELECT COUNT(*) total, COALESCE(SUM(rsvp='Confirmed'),0) confirmed, COALESCE(SUM(rsvp='Pending'),0) pending FROM guests WHERE user_id = :uid");
            $gs->execute([':uid' => $id]);
            $guestsSummary = $gs->fetch() ?: $guestsSummary;
        }

        admin_respond(200, [
            'success'         => true,
            'user'            => $user,
            'wedding_details' => $wd,
            'tasks'           => $tasks,
            'payments'        => $payments,
            'guests_summary'  => $guestsSummary,
        ]);
    }

    if ($action === 'create_couple') {
        $b        = read_body();
        $fullName = preg_replace('/\s+/u', ' ', trim((string)($b['full_name'] ?? '')));
        $email    = strtolower(trim((string)($b['email'] ?? '')));
        $phone    = preg_replace('/[\s\-()]/', '', trim((string)($b['phone'] ?? '')));
        $address  = trim((string)($b['address'] ?? ''));
        $password = (string)($b['new_password'] ?? $b['password'] ?? '');

        if ($fullName === '' || mb_strlen($fullName) < 2) {
            admin_respond(422, ['success' => false, 'message' => 'Full name must be at least 2 characters.']);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            admin_respond(422, ['success' => false, 'message' => 'Please enter a valid email address.']);
        }
        if ($phone === '' || !preg_match('/^\+?\d{9,15}$/', $phone)) {
            admin_respond(422, ['success' => false, 'message' => 'Enter a valid phone number (9-15 digits).']);
        }
        if (strlen($password) < 8 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            admin_respond(422, ['success' => false, 'message' => 'Password must be 8+ chars with at least one letter and one number.']);
        }

        $dup = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $dup->execute([':email' => $email]);
        if ($dup->fetch()) {
            admin_respond(409, ['success' => false, 'message' => 'A couple with this email already exists.']);
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $pdo->prepare('INSERT INTO users (full_name, email, phone, address, password_hash) VALUES (:name, :email, :phone, :addr, :hash)')
            ->execute([
                ':name'  => $fullName,
                ':email' => $email,
                ':phone' => $phone,
                ':addr'  => $address !== '' ? $address : null,
                ':hash'  => $hash,
            ]);
        $newUid = (int)$pdo->lastInsertId();

        if (admin_table_exists($pdo, 'wedding_details')) {
            $bride  = trim((string)($b['bride_name'] ?? ''));
            $groom  = trim((string)($b['groom_name'] ?? ''));
            $wDate  = trim((string)($b['wedding_date'] ?? ''));
            $wVenue = trim((string)($b['wedding_venue'] ?? ''));
            $wType  = trim((string)($b['wedding_type'] ?? ''));
            $expG   = max(0, (int)($b['expected_guests'] ?? 0));
            $wTotal = money_val($b['total_budget'] ?? 0);
            $notes  = trim((string)($b['theme_notes'] ?? ''));

            $pdo->prepare('INSERT INTO wedding_details (user_id, bride_name, groom_name, wedding_date, wedding_type, wedding_venue, expected_guests, total_budget, estimated_budget, theme_notes) VALUES (:uid, :bride, :groom, :wd, :wt, :wv, :eg, :tb, :eb, :notes)')
                ->execute([
                    ':uid'   => $newUid,
                    ':bride' => $bride !== '' ? $bride : null,
                    ':groom' => $groom !== '' ? $groom : null,
                    ':wd'    => $wDate !== '' ? $wDate : null,
                    ':wt'    => $wType !== '' ? $wType : null,
                    ':wv'    => $wVenue !== '' ? $wVenue : null,
                    ':eg'    => $expG,
                    ':tb'    => $wTotal,
                    ':eb'    => $wTotal,
                    ':notes' => $notes !== '' ? $notes : null,
                ]);
        }

        admin_respond(201, ['success' => true, 'message' => 'New couple account created successfully.', 'id' => $newUid]);
    }

    if ($action === 'update_couple') {
        $b = read_body();
        $id       = (int)($b['id'] ?? 0);
        $fullName = preg_replace('/\s+/u', ' ', trim((string)($b['full_name'] ?? '')));
        $email    = strtolower(trim((string)($b['email'] ?? '')));
        $phone    = preg_replace('/[\s\-()]/', '', trim((string)($b['phone'] ?? '')));
        $address  = trim((string)($b['address'] ?? ''));
        $newPass  = (string)($b['new_password'] ?? '');

        if ($id <= 0) {
            admin_respond(422, ['success' => false, 'message' => 'Invalid couple ID.']);
        }
        if ($fullName === '' || mb_strlen($fullName) < 2) {
            admin_respond(422, ['success' => false, 'message' => 'Full name must be at least 2 characters.']);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            admin_respond(422, ['success' => false, 'message' => 'Please enter a valid email address.']);
        }
        if ($phone === '' || !preg_match('/^\+?\d{9,15}$/', $phone)) {
            admin_respond(422, ['success' => false, 'message' => 'Enter a valid phone number (9-15 digits).']);
        }

        $dup = $pdo->prepare('SELECT id FROM users WHERE email = :email AND id <> :id LIMIT 1');
        $dup->execute([':email' => $email, ':id' => $id]);
        if ($dup->fetch()) {
            admin_respond(409, ['success' => false, 'message' => 'Another account already uses this email.']);
        }

        if ($newPass !== '') {
            if (strlen($newPass) < 8 || !preg_match('/[A-Za-z]/', $newPass) || !preg_match('/\d/', $newPass)) {
                admin_respond(422, ['success' => false, 'message' => 'New password must be 8+ chars with a letter and a number.']);
            }
            $hash = password_hash($newPass, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare('UPDATE users SET full_name = :name, email = :email, phone = :phone, address = :addr, password_hash = :hash WHERE id = :id');
            $stmt->execute([
                ':name'  => $fullName,
                ':email' => $email,
                ':phone' => $phone,
                ':addr'  => $address !== '' ? $address : null,
                ':hash'  => $hash,
                ':id'    => $id,
            ]);
        } else {
            $stmt = $pdo->prepare('UPDATE users SET full_name = :name, email = :email, phone = :phone, address = :addr WHERE id = :id');
            $stmt->execute([
                ':name'  => $fullName,
                ':email' => $email,
                ':phone' => $phone,
                ':addr'  => $address !== '' ? $address : null,
                ':id'    => $id,
            ]);
        }

        if (admin_table_exists($pdo, 'wedding_details')) {
            $bride  = trim((string)($b['bride_name'] ?? ''));
            $groom  = trim((string)($b['groom_name'] ?? ''));
            $wDate  = trim((string)($b['wedding_date'] ?? ''));
            $wVenue = trim((string)($b['wedding_venue'] ?? ''));
            $wType  = trim((string)($b['wedding_type'] ?? ''));
            $expG   = max(0, (int)($b['expected_guests'] ?? 0));
            $wTotal = money_val($b['total_budget'] ?? 0);
            $notes  = trim((string)($b['theme_notes'] ?? ''));

            $chk = $pdo->prepare('SELECT id FROM wedding_details WHERE user_id = :uid LIMIT 1');
            $chk->execute([':uid' => $id]);
            if ($chk->fetch()) {
                $pdo->prepare('UPDATE wedding_details SET bride_name = :bride, groom_name = :groom, wedding_date = :wd, wedding_venue = :wv, wedding_type = :wt, expected_guests = :eg, total_budget = :tb, estimated_budget = :eb, theme_notes = :notes WHERE user_id = :uid')
                    ->execute([
                        ':bride' => $bride !== '' ? $bride : null,
                        ':groom' => $groom !== '' ? $groom : null,
                        ':wd'    => $wDate !== '' ? $wDate : null,
                        ':wv'    => $wVenue !== '' ? $wVenue : null,
                        ':wt'    => $wType !== '' ? $wType : null,
                        ':eg'    => $expG,
                        ':tb'    => $wTotal,
                        ':eb'    => $wTotal,
                        ':notes' => $notes !== '' ? $notes : null,
                        ':uid'   => $id,
                    ]);
            } else {
                $pdo->prepare('INSERT INTO wedding_details (user_id, bride_name, groom_name, wedding_date, wedding_type, wedding_venue, expected_guests, total_budget, estimated_budget, theme_notes) VALUES (:uid, :bride, :groom, :wd, :wt, :wv, :eg, :tb, :eb, :notes)')
                    ->execute([
                        ':uid'   => $id,
                        ':bride' => $bride !== '' ? $bride : null,
                        ':groom' => $groom !== '' ? $groom : null,
                        ':wd'    => $wDate !== '' ? $wDate : null,
                        ':wt'    => $wType !== '' ? $wType : null,
                        ':wv'    => $wVenue !== '' ? $wVenue : null,
                        ':eg'    => $expG,
                        ':tb'    => $wTotal,
                        ':eb'    => $wTotal,
                        ':notes' => $notes !== '' ? $notes : null,
                    ]);
            }
        }

        admin_respond(200, ['success' => true, 'message' => 'Couple account updated successfully.']);
    }

    if ($action === 'delete_couple') {
        $b  = read_body();
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            admin_respond(422, ['success' => false, 'message' => 'Valid couple ID is required.']);
        }
        $stmt = $pdo->prepare('DELETE FROM users WHERE id = :id');
        $stmt->execute([':id' => $id]);
        if ($stmt->rowCount() === 0) {
            admin_respond(404, ['success' => false, 'message' => 'Couple account not found.']);
        }
        admin_respond(200, ['success' => true, 'message' => 'Couple account and associated data removed.']);
    }

    /* ======================================================
       4. VENDORS (vendors.html)
       ====================================================== */
    if ($action === 'vendors') {
        $cat = trim((string)($_GET['category'] ?? 'All'));
        $q   = trim((string)($_GET['q'] ?? ''));

        $where  = [];
        $params = [];
        if ($cat !== '' && $cat !== 'All') {
            $where[] = 'v.category = :cat';
            $params[':cat'] = $cat;
        }
        if ($q !== '') {
            $where[] = '(v.name LIKE :q OR v.category LIKE :q OR v.contact LIKE :q OR u.full_name LIKE :q)';
            $params[':q'] = '%' . $q . '%';
        }
        $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

        $vendors = [];
        if (admin_table_exists($pdo, 'vendors')) {
            $stmt = $pdo->prepare("
                SELECT v.id, v.name, v.category, v.contact, v.price, v.notes, v.user_id, v.created_at,
                       u.full_name AS owner_name, u.email AS owner_email
                FROM vendors v
                LEFT JOIN users u ON u.id = v.user_id
                $whereSql
                ORDER BY v.created_at DESC, v.id DESC
            ");
            $stmt->execute($params);
            $vendors = $stmt->fetchAll();
        }

        $usersList = admin_table_exists($pdo, 'users')
            ? $pdo->query('SELECT id, full_name, email FROM users ORDER BY full_name ASC')->fetchAll()
            : [];

        admin_respond(200, [
            'success' => true,
            'vendors' => $vendors,
            'users'   => $usersList,
        ]);
    }

    if ($action === 'save_vendor') {
        $b       = read_body();
        $id      = (int)($b['id'] ?? 0);
        $name    = trim((string)($b['name'] ?? ''));
        $cat     = trim((string)($b['category'] ?? ''));
        $contact = trim((string)($b['contact'] ?? ''));
        $price   = $b['price'] ?? '';
        $notes   = trim((string)($b['notes'] ?? ''));
        $userId  = isset($b['user_id']) && $b['user_id'] !== '' ? (int)$b['user_id'] : null;

        if ($name === '' || mb_strlen($name) > 150) {
            admin_respond(422, ['success' => false, 'message' => 'Enter a valid vendor name (max 150 chars).']);
        }
        if (!in_array($cat, ADMIN_VENDOR_CATEGORIES, true)) {
            admin_respond(422, ['success' => false, 'message' => 'Please choose a valid vendor category.']);
        }
        if ($contact === '' || mb_strlen($contact) > 30) {
            admin_respond(422, ['success' => false, 'message' => 'Enter a valid contact number.']);
        }
        if ($price === '' || !is_numeric($price) || (float)$price < 0) {
            admin_respond(422, ['success' => false, 'message' => 'Enter a valid non-negative price.']);
        }

        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE vendors SET name = :name, category = :cat, contact = :contact, price = :price, notes = :notes, user_id = :uid WHERE id = :id');
            $stmt->execute([
                ':name'    => $name,
                ':cat'     => $cat,
                ':contact' => $contact,
                ':price'   => money_val($price),
                ':notes'   => $notes !== '' ? mb_substr($notes, 0, 255) : null,
                ':uid'     => $userId,
                ':id'      => $id,
            ]);
            admin_respond(200, ['success' => true, 'message' => 'Vendor updated successfully.']);
        } else {
            $stmt = $pdo->prepare('INSERT INTO vendors (name, category, contact, price, notes, user_id) VALUES (:name, :cat, :contact, :price, :notes, :uid)');
            $stmt->execute([
                ':name'    => $name,
                ':cat'     => $cat,
                ':contact' => $contact,
                ':price'   => money_val($price),
                ':notes'   => $notes !== '' ? mb_substr($notes, 0, 255) : null,
                ':uid'     => $userId,
            ]);
            admin_respond(201, ['success' => true, 'message' => 'Vendor added successfully.', 'id' => (int)$pdo->lastInsertId()]);
        }
    }

    if ($action === 'delete_vendor') {
        $b  = read_body();
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            admin_respond(422, ['success' => false, 'message' => 'Valid vendor ID is required.']);
        }
        $stmt = $pdo->prepare('DELETE FROM vendors WHERE id = :id');
        $stmt->execute([':id' => $id]);
        if ($stmt->rowCount() === 0) {
            admin_respond(404, ['success' => false, 'message' => 'Vendor not found.']);
        }
        admin_respond(200, ['success' => true, 'message' => 'Vendor deleted successfully.']);
    }

    /* ======================================================
       5. TASKS (tasks.html)
       ====================================================== */
    if ($action === 'tasks') {
        $status   = trim((string)($_GET['status'] ?? 'All'));
        $priority = trim((string)($_GET['priority'] ?? 'All'));
        $q        = trim((string)($_GET['q'] ?? ''));

        $tasks = [];
        if (admin_table_exists($pdo, 'tasks')) {
            $where  = [];
            $params = [];
            if ($status !== '' && $status !== 'All') {
                $where[] = 't.status = :status';
                $params[':status'] = $status;
            }
            if ($priority !== '' && $priority !== 'All') {
                $where[] = 't.priority = :priority';
                $params[':priority'] = $priority;
            }
            if ($q !== '') {
                $where[] = '(t.title LIKE :q OR t.category LIKE :q OR u.full_name LIKE :q)';
                $params[':q'] = '%' . $q . '%';
            }
            $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

            $stmt = $pdo->prepare("
                SELECT t.id, t.user_id, t.title, t.category, t.due_date, t.priority, t.status, t.notes, t.created_at,
                       u.full_name AS couple_name, u.email AS couple_email
                FROM tasks t
                LEFT JOIN users u ON u.id = t.user_id
                $whereSql
                ORDER BY t.due_date IS NULL ASC, t.due_date ASC, t.id DESC
            ");
            $stmt->execute($params);
            $tasks = $stmt->fetchAll();
        }

        $usersList = admin_table_exists($pdo, 'users')
            ? $pdo->query('SELECT id, full_name, email FROM users ORDER BY full_name ASC')->fetchAll()
            : [];

        admin_respond(200, ['success' => true, 'tasks' => $tasks, 'users' => $usersList]);
    }

    if ($action === 'save_task') {
        $b        = read_body();
        $id       = (int)($b['id'] ?? 0);
        $userId   = (int)($b['user_id'] ?? 0);
        $title    = trim((string)($b['title'] ?? ''));
        $cat      = trim((string)($b['category'] ?? 'General')) ?: 'General';
        $due      = trim((string)($b['due_date'] ?? ''));
        $priority = (string)($b['priority'] ?? 'Medium');
        $status   = (string)($b['status'] ?? 'To Do');
        $notes    = trim((string)($b['notes'] ?? ''));

        if ($userId <= 0) {
            admin_respond(422, ['success' => false, 'message' => 'Please select a couple account for this task.']);
        }
        if ($title === '' || mb_strlen($title) > 200) {
            admin_respond(422, ['success' => false, 'message' => 'Task title is required (max 200 chars).']);
        }
        if (!in_array($priority, ['Low', 'Medium', 'High'], true)) {
            $priority = 'Medium';
        }
        if (!in_array($status, ['To Do', 'In Progress', 'Completed'], true)) {
            $status = 'To Do';
        }

        if ($id > 0) {
            $pdo->prepare('UPDATE tasks SET user_id = :uid, title = :title, category = :cat, due_date = :due, priority = :prio, status = :status, notes = :notes WHERE id = :id')
                ->execute([
                    ':uid'    => $userId,
                    ':title'  => $title,
                    ':cat'    => $cat,
                    ':due'    => $due !== '' ? $due : null,
                    ':prio'   => $priority,
                    ':status' => $status,
                    ':notes'  => $notes !== '' ? $notes : null,
                    ':id'     => $id,
                ]);
            admin_respond(200, ['success' => true, 'message' => 'Task updated successfully.']);
        } else {
            $pdo->prepare('INSERT INTO tasks (user_id, title, category, due_date, priority, status, notes) VALUES (:uid, :title, :cat, :due, :prio, :status, :notes)')
                ->execute([
                    ':uid'    => $userId,
                    ':title'  => $title,
                    ':cat'    => $cat,
                    ':due'    => $due !== '' ? $due : null,
                    ':prio'   => $priority,
                    ':status' => $status,
                    ':notes'  => $notes !== '' ? $notes : null,
                ]);
            admin_respond(201, ['success' => true, 'message' => 'Task added successfully.']);
        }
    }

    if ($action === 'update_task_status') {
        $b      = read_body();
        $id     = (int)($b['id'] ?? 0);
        $status = (string)($b['status'] ?? '');
        if ($id <= 0 || !in_array($status, ['To Do', 'In Progress', 'Completed'], true)) {
            admin_respond(422, ['success' => false, 'message' => 'Valid task ID and status are required.']);
        }
        $stmt = $pdo->prepare('UPDATE tasks SET status = :status WHERE id = :id');
        $stmt->execute([':status' => $status, ':id' => $id]);
        admin_respond(200, ['success' => true, 'message' => 'Task status updated.']);
    }

    if ($action === 'delete_task') {
        $b  = read_body();
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            admin_respond(422, ['success' => false, 'message' => 'Valid task ID is required.']);
        }
        $stmt = $pdo->prepare('DELETE FROM tasks WHERE id = :id');
        $stmt->execute([':id' => $id]);
        admin_respond(200, ['success' => true, 'message' => 'Task deleted.']);
    }

    /* ======================================================
       6. GUESTS (guests.html)
       ====================================================== */
    if ($action === 'guests') {
        $side     = trim((string)($_GET['side'] ?? 'All'));
        $rsvp     = trim((string)($_GET['rsvp'] ?? 'All'));
        $category = trim((string)($_GET['category'] ?? 'All'));
        $q        = trim((string)($_GET['q'] ?? ''));

        $guests = [];
        $counts = ['total' => 0, 'confirmed' => 0, 'pending' => 0, 'not_attending' => 0];

        if (admin_table_exists($pdo, 'guests')) {
            $cRow = $pdo->query("
                SELECT COUNT(*) AS total,
                       COALESCE(SUM(rsvp = 'Confirmed'), 0) AS confirmed,
                       COALESCE(SUM(rsvp = 'Pending'), 0) AS pending,
                       COALESCE(SUM(rsvp = 'Not Attending'), 0) AS not_attending
                FROM guests
            ")->fetch();
            $counts = [
                'total'         => (int)($cRow['total'] ?? 0),
                'confirmed'     => (int)($cRow['confirmed'] ?? 0),
                'pending'       => (int)($cRow['pending'] ?? 0),
                'not_attending' => (int)($cRow['not_attending'] ?? 0),
            ];

            $where  = [];
            $params = [];
            if ($side !== '' && $side !== 'All') {
                $where[] = 'g.side = :side';
                $params[':side'] = $side;
            }
            if ($rsvp !== '' && $rsvp !== 'All') {
                $where[] = 'g.rsvp = :rsvp';
                $params[':rsvp'] = $rsvp;
            }
            if ($category !== '' && $category !== 'All') {
                $where[] = 'g.category = :cat';
                $params[':cat'] = $category;
            }
            if ($q !== '') {
                $where[] = '(g.name LIKE :q OR g.email LIKE :q OR g.phone LIKE :q OR u.full_name LIKE :q)';
                $params[':q'] = '%' . $q . '%';
            }
            $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

            $stmt = $pdo->prepare("
                SELECT g.id, g.user_id, g.name, g.side, g.category, g.invitation, g.rsvp, g.phone, g.email, g.notes, g.created_at,
                       u.full_name AS couple_name, u.email AS couple_email
                FROM guests g
                LEFT JOIN users u ON u.id = g.user_id
                $whereSql
                ORDER BY g.created_at DESC, g.id DESC
            ");
            $stmt->execute($params);
            $guests = $stmt->fetchAll();
        }

        $usersList = admin_table_exists($pdo, 'users')
            ? $pdo->query('SELECT id, full_name, email FROM users ORDER BY full_name ASC')->fetchAll()
            : [];

        admin_respond(200, ['success' => true, 'guests' => $guests, 'counts' => $counts, 'users' => $usersList]);
    }

    if ($action === 'save_guest') {
        $b          = read_body();
        $id         = (int)($b['id'] ?? 0);
        $userId     = (int)($b['user_id'] ?? 0);
        $name       = trim((string)($b['name'] ?? ''));
        $side       = (string)($b['side'] ?? 'Bride Side');
        $category   = (string)($b['category'] ?? 'Family');
        $invitation = (string)($b['invitation'] ?? 'Not Sent');
        $rsvp       = (string)($b['rsvp'] ?? 'Pending');
        $phone      = trim((string)($b['phone'] ?? ''));
        $email      = trim((string)($b['email'] ?? ''));
        $notes      = trim((string)($b['notes'] ?? ''));

        if ($userId <= 0) {
            admin_respond(422, ['success' => false, 'message' => 'Please select a couple account for this guest.']);
        }
        if ($name === '' || mb_strlen($name) > 150) {
            admin_respond(422, ['success' => false, 'message' => 'Guest name is required (max 150 chars).']);
        }
        if (!in_array($side, ['Bride Side', 'Groom Side', 'Both'], true)) $side = 'Bride Side';
        if (!in_array($category, ['Family', 'Friend', 'Colleague', 'Other'], true)) $category = 'Family';
        if (!in_array($invitation, ['Sent', 'Not Sent'], true)) $invitation = 'Not Sent';
        if (!in_array($rsvp, ['Confirmed', 'Pending', 'Not Attending'], true)) $rsvp = 'Pending';

        if ($id > 0) {
            $pdo->prepare('UPDATE guests SET user_id = :uid, name = :name, side = :side, category = :cat, invitation = :inv, rsvp = :rsvp, phone = :phone, email = :email, notes = :notes WHERE id = :id')
                ->execute([
                    ':uid'   => $userId,
                    ':name'  => $name,
                    ':side'  => $side,
                    ':cat'   => $category,
                    ':inv'   => $invitation,
                    ':rsvp'  => $rsvp,
                    ':phone' => $phone !== '' ? $phone : null,
                    ':email' => $email !== '' ? $email : null,
                    ':notes' => $notes !== '' ? $notes : null,
                    ':id'    => $id,
                ]);
            admin_respond(200, ['success' => true, 'message' => 'Guest updated successfully.']);
        } else {
            $pdo->prepare('INSERT INTO guests (user_id, name, side, category, invitation, rsvp, phone, email, notes) VALUES (:uid, :name, :side, :cat, :inv, :rsvp, :phone, :email, :notes)')
                ->execute([
                    ':uid'   => $userId,
                    ':name'  => $name,
                    ':side'  => $side,
                    ':cat'   => $category,
                    ':inv'   => $invitation,
                    ':rsvp'  => $rsvp,
                    ':phone' => $phone !== '' ? $phone : null,
                    ':email' => $email !== '' ? $email : null,
                    ':notes' => $notes !== '' ? $notes : null,
                ]);
            admin_respond(201, ['success' => true, 'message' => 'Guest added successfully.']);
        }
    }

    if ($action === 'delete_guest') {
        $b  = read_body();
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            admin_respond(422, ['success' => false, 'message' => 'Valid guest ID is required.']);
        }
        $pdo->prepare('DELETE FROM guests WHERE id = :id')->execute([':id' => $id]);
        admin_respond(200, ['success' => true, 'message' => 'Guest deleted successfully.']);
    }

    /* ======================================================
       7. BUDGET ITEMS & PAYMENTS (budget.html)
       ====================================================== */
    if ($action === 'budget_items') {
        $q = trim((string)($_GET['q'] ?? ''));
        $items = [];
        $summary = ['total_estimated' => 0.0, 'total_actual' => 0.0, 'paid_count' => 0];

        if (admin_table_exists($pdo, 'budget_items')) {
            $sRow = $pdo->query('SELECT COALESCE(SUM(estimated),0) est, COALESCE(SUM(actual),0) act, COALESCE(SUM(is_paid = 1),0) paid_c FROM budget_items')->fetch();
            $summary = [
                'total_estimated' => (float)($sRow['est'] ?? 0),
                'total_actual'    => (float)($sRow['act'] ?? 0),
                'paid_count'      => (int)($sRow['paid_c'] ?? 0),
            ];

            $where  = $q !== '' ? 'WHERE (bi.category LIKE :q OR u.full_name LIKE :q OR u.email LIKE :q)' : '';
            $params = $q !== '' ? [':q' => '%' . $q . '%'] : [];
            $stmt = $pdo->prepare("
                SELECT bi.id, bi.user_id, bi.category, bi.estimated, bi.actual, bi.is_paid, bi.created_at,
                       u.full_name AS couple_name, u.email AS couple_email
                FROM budget_items bi
                LEFT JOIN users u ON u.id = bi.user_id
                $where
                ORDER BY bi.id DESC
            ");
            $stmt->execute($params);
            $items = $stmt->fetchAll();
        }

        $usersList = admin_table_exists($pdo, 'users')
            ? $pdo->query('SELECT id, full_name, email FROM users ORDER BY full_name ASC')->fetchAll()
            : [];

        admin_respond(200, ['success' => true, 'items' => $items, 'summary' => $summary, 'users' => $usersList]);
    }

    if ($action === 'save_budget_item') {
        $b         = read_body();
        $id        = (int)($b['id'] ?? 0);
        $userId    = (int)($b['user_id'] ?? 0);
        $category  = trim((string)($b['category'] ?? ''));
        $estimated = money_val($b['estimated'] ?? 0);
        $actual    = money_val($b['actual'] ?? 0);
        $isPaid    = !empty($b['is_paid']) && $b['is_paid'] !== '0' ? 1 : 0;

        if ($userId <= 0) {
            admin_respond(422, ['success' => false, 'message' => 'Please select a couple account for this expense.']);
        }
        if ($category === '' || mb_strlen($category) > 100) {
            admin_respond(422, ['success' => false, 'message' => 'Category is required (max 100 chars).']);
        }

        if ($id > 0) {
            $oldStmt = $pdo->prepare('SELECT user_id FROM budget_items WHERE id = :id LIMIT 1');
            $oldStmt->execute([':id' => $id]);
            $oldUid = (int)($oldStmt->fetchColumn() ?: 0);

            $pdo->prepare('UPDATE budget_items SET user_id = :uid, category = :cat, estimated = :est, actual = :act, is_paid = :paid WHERE id = :id')
                ->execute([
                    ':uid'  => $userId,
                    ':cat'  => $category,
                    ':est'  => $estimated,
                    ':act'  => $actual,
                    ':paid' => $isPaid,
                    ':id'   => $id,
                ]);
            if ($oldUid > 0 && $oldUid !== $userId) sync_user_spent_budget($pdo, $oldUid);
            sync_user_spent_budget($pdo, $userId);
            admin_respond(200, ['success' => true, 'message' => 'Budget expense updated.']);
        } else {
            $pdo->prepare('INSERT INTO budget_items (user_id, category, estimated, actual, is_paid) VALUES (:uid, :cat, :est, :act, :paid)')
                ->execute([
                    ':uid'  => $userId,
                    ':cat'  => $category,
                    ':est'  => $estimated,
                    ':act'  => $actual,
                    ':paid' => $isPaid,
                ]);
            sync_user_spent_budget($pdo, $userId);
            admin_respond(201, ['success' => true, 'message' => 'Budget expense added.']);
        }
    }

    if ($action === 'delete_budget_item') {
        $b  = read_body();
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            admin_respond(422, ['success' => false, 'message' => 'Valid budget item ID is required.']);
        }
        $oldStmt = $pdo->prepare('SELECT user_id FROM budget_items WHERE id = :id LIMIT 1');
        $oldStmt->execute([':id' => $id]);
        $uid = (int)($oldStmt->fetchColumn() ?: 0);

        $pdo->prepare('DELETE FROM budget_items WHERE id = :id')->execute([':id' => $id]);
        if ($uid > 0) sync_user_spent_budget($pdo, $uid);
        admin_respond(200, ['success' => true, 'message' => 'Budget expense deleted.']);
    }

    if ($action === 'payments') {
        $status = trim((string)($_GET['status'] ?? 'All'));
        $q      = trim((string)($_GET['q'] ?? ''));

        $payments = [];
        $summary  = ['upcoming' => 0.0, 'paid' => 0.0, 'overdue' => 0.0];

        if (admin_table_exists($pdo, 'payments')) {
            $pdo->exec("UPDATE payments SET status = 'overdue' WHERE status = 'upcoming' AND due_date IS NOT NULL AND due_date < CURDATE()");

            $sumRow = $pdo->query("
                SELECT
                    COALESCE(SUM(CASE WHEN status = 'upcoming' THEN amount ELSE 0 END), 0) AS upcoming,
                    COALESCE(SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END), 0) AS paid,
                    COALESCE(SUM(CASE WHEN status = 'overdue' THEN amount ELSE 0 END), 0) AS overdue
                FROM payments
            ")->fetch();
            $summary = [
                'upcoming' => (float)($sumRow['upcoming'] ?? 0),
                'paid'     => (float)($sumRow['paid'] ?? 0),
                'overdue'  => (float)($sumRow['overdue'] ?? 0),
            ];

            $where  = [];
            $params = [];
            if ($status !== '' && $status !== 'All') {
                $where[] = 'p.status = :status';
                $params[':status'] = $status;
            }
            if ($q !== '') {
                $where[] = '(p.payment_name LIKE :q OR u.full_name LIKE :q OR u.email LIKE :q)';
                $params[':q'] = '%' . $q . '%';
            }
            $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

            $stmt = $pdo->prepare("
                SELECT p.id, p.user_id, p.payment_name, p.amount, p.due_date, p.status, p.notes, p.created_at,
                       u.full_name AS couple_name, u.email AS couple_email
                FROM payments p
                LEFT JOIN users u ON u.id = p.user_id
                $whereSql
                ORDER BY CASE p.status WHEN 'overdue' THEN 1 WHEN 'upcoming' THEN 2 ELSE 3 END,
                         p.due_date IS NULL ASC, p.due_date ASC, p.id DESC
            ");
            $stmt->execute($params);
            $payments = $stmt->fetchAll();
        }

        $usersList = admin_table_exists($pdo, 'users')
            ? $pdo->query('SELECT id, full_name, email FROM users ORDER BY full_name ASC')->fetchAll()
            : [];

        admin_respond(200, [
            'success'  => true,
            'payments' => $payments,
            'summary'  => $summary,
            'users'    => $usersList,
        ]);
    }

    if ($action === 'save_payment') {
        $b      = read_body();
        $id     = (int)($b['id'] ?? 0);
        $userId = (int)($b['user_id'] ?? 0);
        $name   = trim((string)($b['payment_name'] ?? ''));
        $amount = money_val($b['amount'] ?? 0);
        $due    = trim((string)($b['due_date'] ?? ''));
        $status = (string)($b['status'] ?? 'upcoming');
        $notes  = trim((string)($b['notes'] ?? ''));

        if ($userId <= 0) {
            admin_respond(422, ['success' => false, 'message' => 'Please select a couple account for this payment.']);
        }
        if ($name === '' || mb_strlen($name) > 200) {
            admin_respond(422, ['success' => false, 'message' => 'Payment name is required (max 200 chars).']);
        }
        if (!in_array($status, ['upcoming', 'paid', 'overdue'], true)) {
            $status = 'upcoming';
        }

        if ($id > 0) {
            $pdo->prepare('UPDATE payments SET user_id = :uid, payment_name = :name, amount = :amount, due_date = :due, status = :status, notes = :notes WHERE id = :id')
                ->execute([
                    ':uid'    => $userId,
                    ':name'   => $name,
                    ':amount' => $amount,
                    ':due'    => $due !== '' ? $due : null,
                    ':status' => $status,
                    ':notes'  => $notes !== '' ? $notes : null,
                    ':id'     => $id,
                ]);
            admin_respond(200, ['success' => true, 'message' => 'Payment updated successfully.']);
        } else {
            $pdo->prepare('INSERT INTO payments (user_id, payment_name, amount, due_date, status, notes) VALUES (:uid, :name, :amount, :due, :status, :notes)')
                ->execute([
                    ':uid'    => $userId,
                    ':name'   => $name,
                    ':amount' => $amount,
                    ':due'    => $due !== '' ? $due : null,
                    ':status' => $status,
                    ':notes'  => $notes !== '' ? $notes : null,
                ]);
            admin_respond(201, ['success' => true, 'message' => 'Payment added successfully.']);
        }
    }

    if ($action === 'update_payment_status') {
        $b      = read_body();
        $id     = (int)($b['id'] ?? 0);
        $status = (string)($b['status'] ?? '');
        if ($id <= 0 || !in_array($status, ['upcoming', 'paid', 'overdue'], true)) {
            admin_respond(422, ['success' => false, 'message' => 'Valid payment ID and status are required.']);
        }
        $stmt = $pdo->prepare('UPDATE payments SET status = :status WHERE id = :id');
        $stmt->execute([':status' => $status, ':id' => $id]);
        admin_respond(200, ['success' => true, 'message' => 'Payment status updated.']);
    }

    if ($action === 'delete_payment') {
        $b  = read_body();
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            admin_respond(422, ['success' => false, 'message' => 'Valid payment ID is required.']);
        }
        $stmt = $pdo->prepare('DELETE FROM payments WHERE id = :id');
        $stmt->execute([':id' => $id]);
        admin_respond(200, ['success' => true, 'message' => 'Payment deleted.']);
    }

    /* ======================================================
       8. NEWSLETTER SUBSCRIBERS
       ====================================================== */
    if ($action === 'subscribers') {
        $q = trim((string)($_GET['q'] ?? ''));
        $subscribers = [];
        if (admin_table_exists($pdo, 'newsletter_subscribers')) {
            $where  = $q !== '' ? 'WHERE email LIKE :q' : '';
            $params = $q !== '' ? [':q' => '%' . $q . '%'] : [];
            $stmt   = $pdo->prepare("SELECT id, email, ip_address, subscribed_at FROM newsletter_subscribers $where ORDER BY subscribed_at DESC, id DESC");
            $stmt->execute($params);
            $subscribers = $stmt->fetchAll();
        }
        admin_respond(200, ['success' => true, 'subscribers' => $subscribers]);
    }

    if ($action === 'add_subscriber') {
        $b     = read_body();
        $email = strtolower(trim((string)($b['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            admin_respond(422, ['success' => false, 'message' => 'Enter a valid subscriber email address.']);
        }
        $dup = $pdo->prepare('SELECT id FROM newsletter_subscribers WHERE email = :email LIMIT 1');
        $dup->execute([':email' => $email]);
        if ($dup->fetch()) {
            admin_respond(409, ['success' => false, 'message' => 'This email is already subscribed.']);
        }
        $pdo->prepare('INSERT INTO newsletter_subscribers (email, ip_address) VALUES (:email, :ip)')
            ->execute([':email' => $email, ':ip' => 'Added by Admin']);
        admin_respond(201, ['success' => true, 'message' => 'Subscriber added.']);
    }

    if ($action === 'delete_subscriber') {
        $b  = read_body();
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            admin_respond(422, ['success' => false, 'message' => 'Valid subscriber ID is required.']);
        }
        $stmt = $pdo->prepare('DELETE FROM newsletter_subscribers WHERE id = :id');
        $stmt->execute([':id' => $id]);
        admin_respond(200, ['success' => true, 'message' => 'Subscriber removed.']);
    }

    /* ======================================================
       9. ADMIN ACCOUNTS & SECURITY
       ====================================================== */
    if ($action === 'admins') {
        $list = $pdo->query('SELECT id, full_name, email, role, is_active, last_login_at, created_at FROM admins ORDER BY id ASC')->fetchAll();
        admin_respond(200, [
            'success'       => true,
            'current_admin' => $currentAdmin,
            'admins'        => $list,
        ]);
    }

    if ($action === 'update_admin_profile') {
        $b        = read_body();
        $fullName = preg_replace('/\s+/u', ' ', trim((string)($b['full_name'] ?? '')));
        $email    = strtolower(trim((string)($b['email'] ?? '')));

        if ($fullName === '' || mb_strlen($fullName) < 2) {
            admin_respond(422, ['success' => false, 'message' => 'Name must be at least 2 characters.']);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            admin_respond(422, ['success' => false, 'message' => 'Enter a valid email address.']);
        }

        $dup = $pdo->prepare('SELECT id FROM admins WHERE email = :email AND id <> :id LIMIT 1');
        $dup->execute([':email' => $email, ':id' => $adminId]);
        if ($dup->fetch()) {
            admin_respond(409, ['success' => false, 'message' => 'This admin email is already in use.']);
        }

        $pdo->prepare('UPDATE admins SET full_name = :name, email = :email WHERE id = :id')
            ->execute([':name' => $fullName, ':email' => $email, ':id' => $adminId]);

        $_SESSION['admin_name']  = $fullName;
        $_SESSION['admin_email'] = $email;

        admin_respond(200, ['success' => true, 'message' => 'Admin profile updated.']);
    }

    if ($action === 'change_admin_password') {
        $b       = read_body();
        $current = (string)($b['current_password'] ?? '');
        $newPass = (string)($b['new_password'] ?? '');
        $confirm = (string)($b['confirm_password'] ?? '');

        if ($current === '' || $newPass === '' || $confirm === '') {
            admin_respond(422, ['success' => false, 'message' => 'All password fields are required.']);
        }
        if (strlen($newPass) < 8 || !preg_match('/[A-Za-z]/', $newPass) || !preg_match('/\d/', $newPass)) {
            admin_respond(422, ['success' => false, 'message' => 'New password must be 8+ characters with a letter and a number.']);
        }
        if ($newPass !== $confirm) {
            admin_respond(422, ['success' => false, 'message' => 'New password and confirmation do not match.']);
        }

        $stmt = $pdo->prepare('SELECT password_hash FROM admins WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $adminId]);
        $row = $stmt->fetch();

        if (!$row || !password_verify($current, (string)$row['password_hash'])) {
            admin_respond(401, ['success' => false, 'message' => 'Current password is incorrect.']);
        }

        $hash = password_hash($newPass, PASSWORD_DEFAULT);
        $pdo->prepare('UPDATE admins SET password_hash = :hash WHERE id = :id')
            ->execute([':hash' => $hash, ':id' => $adminId]);

        admin_respond(200, ['success' => true, 'message' => 'Admin password updated successfully.']);
    }

    if ($action === 'create_admin') {
        if ($currentAdmin['role'] !== 'Super Admin') {
            admin_respond(403, ['success' => false, 'message' => 'Only a Super Admin can add new administrators.']);
        }
        $b        = read_body();
        $fullName = preg_replace('/\s+/u', ' ', trim((string)($b['full_name'] ?? '')));
        $email    = strtolower(trim((string)($b['email'] ?? '')));
        $role     = (string)($b['role'] ?? 'Moderator');
        $password = (string)($b['password'] ?? '');

        if ($fullName === '' || mb_strlen($fullName) < 2) {
            admin_respond(422, ['success' => false, 'message' => 'Enter a valid full name.']);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
            admin_respond(422, ['success' => false, 'message' => 'Enter a valid email address.']);
        }
        if (!in_array($role, ['Super Admin', 'Moderator'], true)) {
            $role = 'Moderator';
        }
        if (strlen($password) < 8 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            admin_respond(422, ['success' => false, 'message' => 'Password must be 8+ characters with at least one letter and one number.']);
        }

        $dup = $pdo->prepare('SELECT id FROM admins WHERE email = :email LIMIT 1');
        $dup->execute([':email' => $email]);
        if ($dup->fetch()) {
            admin_respond(409, ['success' => false, 'message' => 'An admin with this email already exists.']);
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $pdo->prepare('INSERT INTO admins (full_name, email, role, password_hash, is_active) VALUES (:name, :email, :role, :hash, 1)')
            ->execute([':name' => $fullName, ':email' => $email, ':role' => $role, ':hash' => $hash]);

        admin_respond(201, ['success' => true, 'message' => 'New admin account created successfully.']);
    }

    if ($action === 'toggle_admin_status') {
        if ($currentAdmin['role'] !== 'Super Admin') {
            admin_respond(403, ['success' => false, 'message' => 'Only a Super Admin can change admin statuses.']);
        }
        $b  = read_body();
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            admin_respond(422, ['success' => false, 'message' => 'Valid admin ID is required.']);
        }
        if ($id === $adminId) {
            admin_respond(422, ['success' => false, 'message' => 'You cannot deactivate your own active admin account.']);
        }
        $pdo->prepare('UPDATE admins SET is_active = IF(is_active = 1, 0, 1) WHERE id = :id')->execute([':id' => $id]);
        admin_respond(200, ['success' => true, 'message' => 'Admin account status updated.']);
    }

    if ($action === 'delete_admin') {
        if ($currentAdmin['role'] !== 'Super Admin') {
            admin_respond(403, ['success' => false, 'message' => 'Only a Super Admin can delete administrators.']);
        }
        $b  = read_body();
        $id = (int)($b['id'] ?? 0);
        if ($id <= 0) {
            admin_respond(422, ['success' => false, 'message' => 'Valid admin ID is required.']);
        }
        if ($id === $adminId) {
            admin_respond(422, ['success' => false, 'message' => 'You cannot delete your own active admin account.']);
        }
        $pdo->prepare('DELETE FROM admins WHERE id = :id')->execute([':id' => $id]);
        admin_respond(200, ['success' => true, 'message' => 'Admin account deleted.']);
    }

    admin_respond(400, ['success' => false, 'message' => 'Unknown action.']);
} catch (Throwable $e) {
    error_log('[WEDORA admin_api] ' . $e->getMessage());
    admin_respond(500, ['success' => false, 'message' => 'Server error while processing admin request.']);
}
