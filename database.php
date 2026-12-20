<?php
declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

/* Local settings live in db-config.php (copy db-config.example.php to create
   it). Upgrade zips never contain db-config.php or ai-config.php, so
   installing an update over this folder cannot overwrite your database
   password, AI model, or API key. Environment variables still win. */
$cogieLocalConfig = is_file(__DIR__ . '/db-config.php') ? require __DIR__ . '/db-config.php' : [];
if (!is_array($cogieLocalConfig)) {
    $cogieLocalConfig = [];
}

/* School timezone: keeps "today", attendance and timestamps correct.
   Override with COGIE_TIMEZONE (e.g. Asia/Karachi, Europe/London). */
$cogieTimezone = getenv('COGIE_TIMEZONE') ?: (string) ($cogieLocalConfig['timezone'] ?? 'Asia/Karachi');
if (!in_array($cogieTimezone, timezone_identifiers_list(), true)) {
    $cogieTimezone = 'Asia/Karachi';
}
date_default_timezone_set($cogieTimezone);

$host = getenv('COGIE_DB_HOST') !== false ? getenv('COGIE_DB_HOST') : (string) ($cogieLocalConfig['host'] ?? '127.0.0.1');
$username = getenv('COGIE_DB_USER') !== false ? getenv('COGIE_DB_USER') : (string) ($cogieLocalConfig['username'] ?? $cogieLocalConfig['user'] ?? 'root');
$password = getenv('COGIE_DB_PASSWORD') !== false ? getenv('COGIE_DB_PASSWORD') : (string) ($cogieLocalConfig['password'] ?? '');
$database = getenv('COGIE_DB_NAME') !== false ? getenv('COGIE_DB_NAME') : (string) ($cogieLocalConfig['database'] ?? $cogieLocalConfig['name'] ?? 'cogie_login');
if (!preg_match('/^[A-Za-z0-9_]+$/', $database)) {
    throw new mysqli_sql_exception('Database name in db-config.php may only contain letters, numbers and underscores.');
}
$portValue = getenv('COGIE_DB_PORT');
if ($portValue === false && isset($cogieLocalConfig['port'])) {
    $portValue = (string) $cogieLocalConfig['port'];
}
$port = filter_var(
    $portValue === false || $portValue === '' ? '3306' : $portValue,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1, 'max_range' => 65535]]
);
if ($port === false) {
    throw new mysqli_sql_exception('COGIE_DB_PORT must be a valid TCP port.');
}

/* InfinityFree note: the database must already exist (create it in the
   control panel under MySQL Databases); free hosting does not let PHP
   create databases. So connect straight to it first, and only try
   CREATE DATABASE as a local-XAMPP fallback when it is missing. */
if (preg_match('/PASTE_|YOUR_/', $host . $username . $password . $database)) {
    $requestHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if (preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $requestHost)) {
        // XAMPP on your own computer: use the standard local settings
        // automatically, so Lumina works with no editing at all.
        $host = '127.0.0.1';
        $username = 'root';
        $password = '';
        $database = 'cogie_login';
        $port = 3306;
    } else {
        throw new mysqli_sql_exception('db-config.php still contains placeholder values. Fill in the MySQL host, username, password and database name from your hosting control panel.');
    }
}
try {
    $conn = new mysqli($host, $username, $password, $database, $port);
} catch (mysqli_sql_exception $connectError) {
    if ($connectError->getCode() !== 1049) { // 1049 = unknown database
        throw $connectError;
    }
    $setupConnection = new mysqli($host, $username, $password, '', $port);
    $setupConnection->set_charset('utf8mb4');
    $setupConnection->query("CREATE DATABASE IF NOT EXISTS `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $setupConnection->close();
    $conn = new mysqli($host, $username, $password, $database, $port);
}
$conn->set_charset('utf8mb4');
$cogieOffset = (new DateTimeImmutable('now', new DateTimeZone($cogieTimezone)))->format('P');
if (preg_match('/^[+-]\d{2}:\d{2}$/', $cogieOffset)) {
    $conn->query("SET time_zone = '$cogieOffset'");
}
$conn->query(
    "CREATE TABLE IF NOT EXISTS users (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(100) NOT NULL,
        email VARCHAR(254) NOT NULL UNIQUE,
        login_id VARCHAR(24) NULL UNIQUE,
        role ENUM('admin', 'teacher') NOT NULL DEFAULT 'teacher',
        subject VARCHAR(120) NOT NULL DEFAULT '',
        password_hash VARCHAR(255) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

$userColumns = [];
$columnResult = $conn->query('SHOW COLUMNS FROM users');
while ($column = $columnResult->fetch_assoc()) {
    $userColumns[$column['Field']] = true;
}

if (!isset($userColumns['login_id'])) {
    $conn->query('ALTER TABLE users ADD COLUMN login_id VARCHAR(24) NULL UNIQUE AFTER email');
}
if (!isset($userColumns['role'])) {
    $conn->query("ALTER TABLE users ADD COLUMN role ENUM('admin', 'teacher') NOT NULL DEFAULT 'teacher' AFTER login_id");
}
if (!isset($userColumns['subject'])) {
    $conn->query("ALTER TABLE users ADD COLUMN subject VARCHAR(120) NOT NULL DEFAULT '' AFTER role");
}

$usersWithoutLoginId = $conn->query("SELECT id, role FROM users WHERE login_id IS NULL OR login_id = ''");
while ($user = $usersWithoutLoginId->fetch_assoc()) {
    $prefix = $user['role'] === 'admin' ? 'ADM' : ($user['role'] === 'parent' ? 'PAR' : 'TCH');
    $loginId = $prefix . str_pad((string) $user['id'], 6, '0', STR_PAD_LEFT);
    $statement = $conn->prepare('UPDATE users SET login_id = ? WHERE id = ?');
    $statement->bind_param('si', $loginId, $user['id']);
    $statement->execute();
}

$conn->query(
    "CREATE TABLE IF NOT EXISTS students (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        student_code VARCHAR(24) NULL UNIQUE,
        full_name VARCHAR(120) NOT NULL,
        class_name VARCHAR(40) NOT NULL,
        section VARCHAR(20) NOT NULL,
        date_of_birth DATE NULL,
        guardian_name VARCHAR(120) NOT NULL DEFAULT '',
        guardian_phone VARCHAR(30) NOT NULL DEFAULT '',
        created_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_students_created_by (created_by),
        CONSTRAINT fk_students_teacher FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

$usersExist = $conn->query('SELECT id FROM users LIMIT 1')->fetch_assoc();
$adminExists = $conn->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1")->fetch_assoc();
if ($usersExist && !$adminExists) {
    $conn->query("UPDATE users SET role = 'admin', login_id = CONCAT('ADM', LPAD(id, 6, '0')) WHERE id = " . (int) $usersExist['id']);
}


/* ---------- Professional upgrade: extra tables & columns (auto-migrating) ---------- */

// Users: last sign-in + forced password change for temporary passwords.
$userColumns = [];
$columnResult = $conn->query('SHOW COLUMNS FROM users');
while ($column = $columnResult->fetch_assoc()) {
    $userColumns[$column['Field']] = true;
}
if (!isset($userColumns['last_login_at'])) {
    $conn->query('ALTER TABLE users ADD COLUMN last_login_at TIMESTAMP NULL DEFAULT NULL AFTER created_at');
}
if (!isset($userColumns['must_change_password'])) {
    $conn->query('ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0 AFTER last_login_at');
}

// Students: track edits.
$studentColumns = [];
$columnResult = $conn->query('SHOW COLUMNS FROM students');
while ($column = $columnResult->fetch_assoc()) {
    $studentColumns[$column['Field']] = true;
}
if (!isset($studentColumns['updated_at'])) {
    $conn->query('ALTER TABLE students ADD COLUMN updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP AFTER created_at');
}

// Helpful indexes for search / class filters (MySQL + MariaDB safe).
$existingIndexes = [];
$indexResult = $conn->query(
    "SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'students'"
);
while ($row = $indexResult->fetch_assoc()) {
    $existingIndexes[$row['INDEX_NAME']] = true;
}
if (!isset($existingIndexes['idx_students_class'])) {
    $conn->query('CREATE INDEX idx_students_class ON students (class_name, section)');
}
if (!isset($existingIndexes['idx_students_name'])) {
    $conn->query('CREATE INDEX idx_students_name ON students (full_name)');
}

$conn->query(
    "CREATE TABLE IF NOT EXISTS attendance (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        student_id BIGINT UNSIGNED NOT NULL,
        attendance_date DATE NOT NULL,
        status ENUM('present', 'absent', 'late', 'leave') NOT NULL DEFAULT 'present',
        marked_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_attendance_student_date (student_id, attendance_date),
        INDEX idx_attendance_date (attendance_date),
        CONSTRAINT fk_attendance_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
        CONSTRAINT fk_attendance_marker FOREIGN KEY (marked_by) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

$conn->query(
    "CREATE TABLE IF NOT EXISTS notices (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(160) NOT NULL,
        body TEXT NOT NULL,
        audience ENUM('all', 'teachers', 'admins') NOT NULL DEFAULT 'all',
        created_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_notices_author FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

$conn->query(
    "CREATE TABLE IF NOT EXISTS audit_log (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NULL,
        action VARCHAR(80) NOT NULL,
        details VARCHAR(500) NOT NULL DEFAULT '',
        ip_address VARCHAR(45) NOT NULL DEFAULT '',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_audit_created (created_at),
        INDEX idx_audit_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

$conn->query(
    "CREATE TABLE IF NOT EXISTS login_attempts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        identity VARCHAR(254) NOT NULL,
        ip_address VARCHAR(45) NOT NULL DEFAULT '',
        attempted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_login_attempts_lookup (identity, ip_address, attempted_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

if (!function_exists('auditLog')) {
    /** Record who did what. Never let logging break the main action. */
    function auditLog(mysqli $conn, ?int $userId, string $action, string $details = ''): void
    {
        try {
            $stmt = $conn->prepare('INSERT INTO audit_log (user_id, action, details, ip_address) VALUES (?, ?, ?, ?)');
            $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
            $details = mb_substr($details, 0, 500);
            $stmt->bind_param('isss', $userId, $action, $details, $ip);
            $stmt->execute();
        } catch (Throwable $e) {
            error_log('Audit log failed: ' . $e->getMessage());
        }
    }
}

/* ---------- Fees & exams ---------- */

$conn->query(
    "CREATE TABLE IF NOT EXISTS fee_invoices (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        student_id BIGINT UNSIGNED NOT NULL,
        title VARCHAR(160) NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        due_date DATE NOT NULL,
        status ENUM('unpaid', 'partial', 'paid', 'waived') NOT NULL DEFAULT 'unpaid',
        notes VARCHAR(300) NOT NULL DEFAULT '',
        created_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_fee_student (student_id),
        INDEX idx_fee_status_due (status, due_date),
        CONSTRAINT fk_fee_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
        CONSTRAINT fk_fee_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

$conn->query(
    "CREATE TABLE IF NOT EXISTS fee_payments (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        invoice_id BIGINT UNSIGNED NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        method ENUM('cash', 'bank', 'card', 'online', 'other') NOT NULL DEFAULT 'cash',
        paid_at DATE NOT NULL,
        reference VARCHAR(120) NOT NULL DEFAULT '',
        received_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_payment_invoice (invoice_id),
        INDEX idx_payment_date (paid_at),
        CONSTRAINT fk_payment_invoice FOREIGN KEY (invoice_id) REFERENCES fee_invoices(id) ON DELETE CASCADE,
        CONSTRAINT fk_payment_receiver FOREIGN KEY (received_by) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

$conn->query(
    "CREATE TABLE IF NOT EXISTS exams (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(160) NOT NULL,
        subject VARCHAR(120) NOT NULL,
        class_name VARCHAR(40) NOT NULL,
        section VARCHAR(20) NOT NULL DEFAULT '',
        exam_date DATE NOT NULL,
        total_marks DECIMAL(8,2) NOT NULL DEFAULT 100,
        pass_percent TINYINT UNSIGNED NOT NULL DEFAULT 40,
        created_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_exams_class_date (class_name, exam_date),
        CONSTRAINT fk_exams_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

$conn->query(
    "CREATE TABLE IF NOT EXISTS exam_results (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        exam_id BIGINT UNSIGNED NOT NULL,
        student_id BIGINT UNSIGNED NOT NULL,
        marks_obtained DECIMAL(8,2) NULL,
        is_absent TINYINT(1) NOT NULL DEFAULT 0,
        remarks VARCHAR(200) NOT NULL DEFAULT '',
        entered_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_result_exam_student (exam_id, student_id),
        INDEX idx_result_student (student_id),
        CONSTRAINT fk_result_exam FOREIGN KEY (exam_id) REFERENCES exams(id) ON DELETE CASCADE,
        CONSTRAINT fk_result_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
        CONSTRAINT fk_result_entered_by FOREIGN KEY (entered_by) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

if (!function_exists('money')) {
    /** Format an amount as Pakistani rupees, e.g. Rs 5,000 or Rs 5,000.50 */
    function money(float $amount): string
    {
        $decimals = abs($amount - round($amount)) > 0.004 ? 2 : 0;
        return 'Rs ' . number_format($amount, $decimals);
    }
}

if (!function_exists('gradeFor')) {
    /** Letter grade for a percentage. */
    function gradeFor(float $percent): string
    {
        return match (true) {
            $percent >= 90 => 'A+',
            $percent >= 80 => 'A',
            $percent >= 70 => 'B',
            $percent >= 60 => 'C',
            $percent >= 50 => 'D',
            $percent >= 40 => 'E',
            default => 'F',
        };
    }
}

if (!function_exists('refreshInvoiceStatus')) {
    /** Recompute an invoice status from its payments. Returns [amount, paid, balance, status]. */
    function refreshInvoiceStatus(mysqli $conn, int $invoiceId): array
    {
        $stmt = $conn->prepare(
            'SELECT i.amount, i.status, COALESCE(SUM(p.amount), 0) AS paid
             FROM fee_invoices i LEFT JOIN fee_payments p ON p.invoice_id = i.id
             WHERE i.id = ? GROUP BY i.id, i.amount, i.status'
        );
        $stmt->bind_param('i', $invoiceId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if (!$row) {
            return [0.0, 0.0, 0.0, 'unpaid'];
        }
        $amount = (float) $row['amount'];
        $paid = (float) $row['paid'];
        $status = $row['status'] === 'waived' ? 'waived'
            : ($paid >= $amount - 0.004 ? 'paid' : ($paid > 0 ? 'partial' : 'unpaid'));
        if ($status !== $row['status']) {
            $update = $conn->prepare('UPDATE fee_invoices SET status = ? WHERE id = ?');
            $update->bind_param('si', $status, $invoiceId);
            $update->execute();
        }
        return [$amount, $paid, max(0.0, $amount - $paid), $status];
    }
}

/* ---------- Timetable & parent portal ---------- */

/* Add the parent role and parents notice audience to existing installs. */
$roleColumn = $conn->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch_assoc();
if ($roleColumn && strpos((string) $roleColumn['Type'], "'parent'") === false) {
    $conn->query("ALTER TABLE users MODIFY role ENUM('admin', 'teacher', 'parent') NOT NULL DEFAULT 'teacher'");
}
$audienceColumn = $conn->query("SHOW COLUMNS FROM notices LIKE 'audience'")->fetch_assoc();
if ($audienceColumn && strpos((string) $audienceColumn['Type'], "'parents'") === false) {
    $conn->query("ALTER TABLE notices MODIFY audience ENUM('all', 'teachers', 'admins', 'parents') NOT NULL DEFAULT 'all'");
}

$conn->query(
    "CREATE TABLE IF NOT EXISTS parent_students (
        user_id BIGINT UNSIGNED NOT NULL,
        student_id BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, student_id),
        INDEX idx_parent_student (student_id),
        CONSTRAINT fk_parent_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_parent_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

$conn->query(
    "CREATE TABLE IF NOT EXISTS timetable_entries (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        class_name VARCHAR(40) NOT NULL,
        section VARCHAR(20) NOT NULL DEFAULT '',
        day_of_week TINYINT UNSIGNED NOT NULL,
        period_no TINYINT UNSIGNED NOT NULL,
        subject VARCHAR(120) NOT NULL,
        teacher_id BIGINT UNSIGNED NULL,
        start_time TIME NULL,
        end_time TIME NULL,
        room VARCHAR(60) NOT NULL DEFAULT '',
        created_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_timetable_slot (class_name, section, day_of_week, period_no),
        INDEX idx_timetable_teacher (teacher_id, day_of_week, period_no),
        CONSTRAINT fk_timetable_teacher FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE SET NULL,
        CONSTRAINT fk_timetable_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

if (!function_exists('dayName')) {
    function dayName(int $day): string
    {
        return [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'][$day] ?? 'Day ' . $day;
    }
}

/* ---------- Student portal accounts ---------- */
$roleColumn = $conn->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch_assoc();
if ($roleColumn && strpos((string) $roleColumn['Type'], "'student'") === false) {
    $conn->query("ALTER TABLE users MODIFY role ENUM('admin', 'teacher', 'parent', 'student') NOT NULL DEFAULT 'teacher'");
}
$audienceColumn = $conn->query("SHOW COLUMNS FROM notices LIKE 'audience'")->fetch_assoc();
if ($audienceColumn && strpos((string) $audienceColumn['Type'], "'students'") === false) {
    $conn->query("ALTER TABLE notices MODIFY audience ENUM('all', 'teachers', 'admins', 'parents', 'students') NOT NULL DEFAULT 'all'");
}
$conn->query(
    "CREATE TABLE IF NOT EXISTS student_users (
        user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        student_id BIGINT UNSIGNED NOT NULL UNIQUE,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_student_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_student_user_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

/* ---------- Homework / assignments ---------- */
$conn->query(
    "CREATE TABLE IF NOT EXISTS assignments (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(200) NOT NULL,
        subject VARCHAR(120) NOT NULL DEFAULT '',
        class_name VARCHAR(80) NOT NULL,
        section VARCHAR(20) NOT NULL DEFAULT '',
        description TEXT NOT NULL,
        due_date DATE NOT NULL,
        created_by BIGINT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_assignments_class (class_name, section, due_date),
        CONSTRAINT fk_assignment_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
$conn->query(
    "CREATE TABLE IF NOT EXISTS assignment_submissions (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        assignment_id BIGINT UNSIGNED NOT NULL,
        student_id BIGINT UNSIGNED NOT NULL,
        answer TEXT NOT NULL,
        submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        grade VARCHAR(20) NOT NULL DEFAULT '',
        feedback VARCHAR(500) NOT NULL DEFAULT '',
        graded_by BIGINT UNSIGNED NULL,
        graded_at TIMESTAMP NULL,
        UNIQUE KEY uq_submission (assignment_id, student_id),
        CONSTRAINT fk_submission_assignment FOREIGN KEY (assignment_id) REFERENCES assignments(id) ON DELETE CASCADE,
        CONSTRAINT fk_submission_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
        CONSTRAINT fk_submission_grader FOREIGN KEY (graded_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);

/* ---------- IDs for everyone, monthly fee/salary slips, teacher attendance ---------- */
$conn->query(
    "CREATE TABLE IF NOT EXISTS cogie_settings (
        setting_key VARCHAR(80) NOT NULL PRIMARY KEY,
        setting_value VARCHAR(255) NOT NULL DEFAULT '',
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
$userColumns = [];
$columnResult = $conn->query('SHOW COLUMNS FROM users');
while ($column = $columnResult->fetch_assoc()) {
    $userColumns[$column['Field']] = true;
}
if (!isset($userColumns['salary'])) {
    $conn->query('ALTER TABLE users ADD COLUMN salary DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER subject');
}
$conn->query(
    "CREATE TABLE IF NOT EXISTS teacher_attendance (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        teacher_id BIGINT UNSIGNED NOT NULL,
        attendance_date DATE NOT NULL,
        status ENUM('present', 'absent', 'late', 'leave') NOT NULL DEFAULT 'present',
        marked_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_teacher_attendance (teacher_id, attendance_date),
        INDEX idx_teacher_attendance_date (attendance_date),
        CONSTRAINT fk_teacher_attendance_teacher FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_teacher_attendance_marker FOREIGN KEY (marked_by) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
$conn->query(
    "CREATE TABLE IF NOT EXISTS salary_slips (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        teacher_id BIGINT UNSIGNED NOT NULL,
        month_key CHAR(7) NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        status ENUM('unpaid', 'paid') NOT NULL DEFAULT 'unpaid',
        paid_at DATE NULL,
        created_by BIGINT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_salary_slip (teacher_id, month_key),
        INDEX idx_salary_month (month_key),
        CONSTRAINT fk_salary_teacher FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_salary_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
);
if (!function_exists('cogieSetting')) {
    function cogieSetting(mysqli $conn, string $key, string $default = ''): string
    {
        $stmt = $conn->prepare('SELECT setting_value FROM cogie_settings WHERE setting_key = ? LIMIT 1');
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        return $row ? (string) $row['setting_value'] : $default;
    }
    function cogieSetSetting(mysqli $conn, string $key, string $value): void
    {
        $stmt = $conn->prepare(
            'INSERT INTO cogie_settings (setting_key, setting_value) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        $stmt->bind_param('ss', $key, $value);
        $stmt->execute();
    }
}
