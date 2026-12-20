<?php
declare(strict_types=1);

/* School timezone (override with COGIE_TIMEZONE). Set before any date() call. */
$cogieTimezone = getenv('COGIE_TIMEZONE') ?: 'Asia/Karachi';
date_default_timezone_set(in_array($cogieTimezone, timezone_identifiers_list(), true) ? $cogieTimezone : 'Asia/Karachi');


/* Security headers (CSP allows Google Fonts + the local AI widget only). */
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), geolocation=(), microphone=(self)');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' https://fonts.googleapis.com 'unsafe-inline'; font-src https://fonts.gstatic.com; script-src 'self'; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'");

$theme = 'light'; // dark mode removed

$remember = $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['remember']);
session_set_cookie_params([
    'lifetime' => $remember ? 60 * 60 * 24 * 30 : 0,
    'path' => '/',
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

/* Sign out after 8 hours of inactivity, even with "remember me". */
if (isset($_SESSION['user_id'], $_SESSION['last_activity']) && time() - (int) $_SESSION['last_activity'] > 8 * 3600) {
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['flash'] = 'You were signed out after a period of inactivity. Please sign in again.';
}
if (isset($_SESSION['user_id'])) {
    $_SESSION['last_activity'] = time();
}

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function redirectTo(string $location): void
{
    header('Location: ' . $location);
    exit;
}

function signIn(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['user_name'] = $user['name'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['login_id'] = $user['login_id'];
    $_SESSION['role'] = $user['role'];
    $_SESSION['must_change_password'] = !empty($user['must_change_password']);
    $_SESSION['last_activity'] = time();
}

function csvSafe(string $value): string
{
    // Stop spreadsheet formula injection when a CSV is opened in Excel/Sheets.
    return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
}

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

$error = '';
$notice = (string) ($_SESSION['flash'] ?? '');
unset($_SESSION['flash']);
$databaseReady = false;
$accountCount = 0;
$studentCount = 0;
$teacherCount = 0;
$recentStudents = [];
$students = [];
$teachers = [];
$forgotMode = false;
$view = $_GET['view'] ?? 'overview';
if (!in_array($view, ['overview', 'students', 'teachers', 'attendance', 'fees', 'exams', 'timetable', 'homework', 'slips', 'activity', 'account'], true)) {
    $view = 'overview';
}
/* Professional upgrade: search / filters / analytics state */
$searchQ = trim((string) ($_GET['q'] ?? ''));
$filterClass = trim((string) ($_GET['class_name'] ?? ''));
$filterSection = trim((string) ($_GET['section'] ?? ''));
$sort = (string) ($_GET['sort'] ?? 'newest');
if (!in_array($sort, ['newest', 'oldest', 'name_asc', 'name_desc', 'class'], true)) {
    $sort = 'newest';
}
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$filteredStudentCount = 0;
$totalPages = 1;
$classOptions = [];
$sectionOptions = [];
$classStats = [];
$notices = [];
$activity = [];
$currentUser = null;
$addedThisWeek = 0;
$contactPercent = 0;
$missingGuardianPhone = 0;
$missingDob = 0;
$todayAttendance = ['present' => 0, 'absent' => 0, 'late' => 0, 'leave' => 0, 'marked' => 0];
$attendanceDate = (string) ($_GET['att_date'] ?? date('Y-m-d'));
$parsedAttDate = DateTimeImmutable::createFromFormat('!Y-m-d', $attendanceDate);
if (!$parsedAttDate || $parsedAttDate->format('Y-m-d') !== $attendanceDate || $attendanceDate > date('Y-m-d')) {
    $attendanceDate = date('Y-m-d');
}
$attendanceClass = trim((string) ($_GET['att_class'] ?? ''));
$attendanceSection = trim((string) ($_GET['att_section'] ?? ''));
$attendanceRows = [];
$attendanceSummary = ['present' => 0, 'absent' => 0, 'late' => 0, 'leave' => 0, 'unmarked' => 0];
/* Fees & exams state */
$feeSummary = ['billed' => 0.0, 'collected' => 0.0, 'outstanding' => 0.0, 'overdue_count' => 0, 'overdue_amount' => 0.0, 'collected_this_month' => 0.0];
$feeInvoices = [];
$recentPayments = [];
$feeStatusFilter = (string) ($_GET['fee_status'] ?? '');
if (!in_array($feeStatusFilter, ['', 'unpaid', 'partial', 'paid', 'overdue'], true)) {
    $feeStatusFilter = '';
}
$receipt = null;
$exams = [];
$selectedExam = null;
$examStudents = [];
$examStats = null;
$reportStudent = null;
$reportStudents = [];
$reportResults = [];
$upcomingExams = 0;
$nextExam = null;
/* Timetable & parent portal state */
$isParent = false;
$isStudent = false;
$isFamily = false;
$studentAccounts = [];
$childMonthlyAttendance = [];
$childSubjectAverages = [];
$attendanceTrend = [];
$subjectPerformance = [];
$assignments = [];
$assignmentSubmissions = [];
$selectedAssignment = null;
$loginSlips = [];
$attendanceWho = (($_GET['who'] ?? '') === 'teachers') ? 'teachers' : 'students';
$teacherAttendanceRows = [];
$teacherAttendanceSummary = ['present' => 0, 'absent' => 0, 'late' => 0, 'leave' => 0, 'unmarked' => 0];
$monthlyFeeAmount = 5000.0;
$monthlyFeeAuto = true;
$defaultSalary = 30000.0;
$salaryAuto = true;
$salarySlips = [];
$feeSlipMonth = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['fee_slips'] ?? '')) ? (string) $_GET['fee_slips'] : '';
$salarySlipMonth = preg_match('/^\d{4}-\d{2}$/', (string) ($_GET['salary_slips'] ?? '')) ? (string) $_GET['salary_slips'] : '';
$monthlyFeeSlips = [];
$teacherAttendanceToday = ['present' => 0, 'absent' => 0, 'marked' => 0];
$salaryUnpaid = ['count' => 0, 'amount' => 0.0];
$parentAccounts = [];
$children = [];
$selectedChild = null;
$childAttendance = ['present' => 0, 'absent' => 0, 'late' => 0, 'leave' => 0, 'total' => 0, 'percent' => null];
$childRecentAttendance = [];
$childInvoices = [];
$childFeeBalance = 0.0;
$childResults = [];
$timetableEntries = [];
$timetableClass = trim((string) ($_GET['tt_class'] ?? ''));
$timetableSection = trim((string) ($_GET['tt_section'] ?? ''));
$timetableMaxPeriod = 8;
$teacherOptions = [];
$myLessonsToday = [];

try {
    require __DIR__ . '/database.php';
    $databaseReady = true;
    $accountCount = (int) $conn->query('SELECT COUNT(*) AS total FROM users')->fetch_assoc()['total'];
    $forgotMode = $accountCount > 0 && ($_GET['mode'] ?? '') === 'forgot';

    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? '';
        $postedToken = $_POST['csrf_token'] ?? '';

        if (!is_string($postedToken) || !hash_equals($_SESSION['csrf_token'], $postedToken)) {
            $error = 'Your session expired. Please try again.';
        } elseif (!empty($_SESSION['must_change_password']) && isset($_SESSION['user_id']) && !in_array($action, ['change_password', 'update_profile', 'logout'], true)) {
            $error = 'Please set a new password first — your current one is temporary.';
            $view = 'account';
        } elseif (in_array(($_SESSION['role'] ?? ''), ['parent', 'student'], true) && !in_array($action, ['change_password', 'update_profile', 'logout', 'submit_homework'], true)) {
            $error = 'Parent and student accounts are view-only (students may submit homework).';
            $view = 'overview';
        } elseif ($action === 'logout') {
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            redirectTo('index.php');
        } elseif ($action === 'setup' && $accountCount === 0) {
            $name = trim((string) ($_POST['name'] ?? ''));
            $email = trim((string) ($_POST['email'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');

            if ($name === '' || strlen($name) > 100) {
                $error = 'Enter your name (up to 100 characters).';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
                $error = 'Enter a valid email address.';
            } elseif (strlen($password) < 8) {
                $error = 'Choose a password with at least 8 characters.';
            } else {
                $conn->begin_transaction();
                $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                $statement = $conn->prepare("INSERT INTO users (name, email, role, password_hash) VALUES (?, ?, 'admin', ?)");
                $statement->bind_param('sss', $name, $email, $passwordHash);
                $statement->execute();
                $userId = (int) $conn->insert_id;
                $loginId = 'ADM' . str_pad((string) $userId, 6, '0', STR_PAD_LEFT);
                $update = $conn->prepare('UPDATE users SET login_id = ? WHERE id = ?');
                $update->bind_param('si', $loginId, $userId);
                $update->execute();
                $conn->commit();

                signIn([
                    'id' => $userId,
                    'name' => $name,
                    'email' => $email,
                    'login_id' => $loginId,
                    'role' => 'admin',
                ]);
                $_SESSION['flash'] = 'School administrator account created. Your login ID is ' . $loginId . '.';
                redirectTo('index.php');
            }
        } elseif ($action === 'login') {
            $identity = trim((string) ($_POST['identity'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');

            if ($accountCount === 0) {
                $error = 'Set up the school administrator account first.';
            } elseif ($identity === '' || strlen($identity) > 254 || $password === '') {
                $error = 'Enter your login ID or email and password.';
            } else {
                $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
                $identityKey = mb_strtolower($identity);
                $attempts = $conn->prepare(
                    'SELECT COUNT(*) AS total FROM login_attempts WHERE identity = ? AND ip_address = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)'
                );
                $attempts->bind_param('ss', $identityKey, $ip);
                $attempts->execute();
                if ((int) $attempts->get_result()->fetch_assoc()['total'] >= 5) {
                    $error = 'Too many failed sign-in attempts. Please wait 15 minutes and try again.';
                } else {
                    $statement = $conn->prepare('SELECT id, name, email, login_id, role, password_hash, must_change_password FROM users WHERE login_id = ? OR email = ? LIMIT 1');
                    $statement->bind_param('ss', $identity, $identity);
                    $statement->execute();
                    $user = $statement->get_result()->fetch_assoc();

                    if ($user && password_verify($password, $user['password_hash'])) {
                        $clear = $conn->prepare('DELETE FROM login_attempts WHERE identity = ? AND ip_address = ?');
                        $clear->bind_param('ss', $identityKey, $ip);
                        $clear->execute();
                        $touch = $conn->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?');
                        $touch->bind_param('i', $user['id']);
                        $touch->execute();
                        signIn($user);
                        auditLog($conn, (int) $user['id'], 'login', $user['name'] . ' signed in');
                        redirectTo(!empty($user['must_change_password']) ? 'index.php?view=account' : 'index.php');
                    }

                    $record = $conn->prepare('INSERT INTO login_attempts (identity, ip_address) VALUES (?, ?)');
                    $record->bind_param('ss', $identityKey, $ip);
                    $record->execute();
                    $error = 'The login ID/email or password is incorrect.';
                }
            }
        } elseif ($action === 'add_student' && isset($_SESSION['user_id'])) {
            $fullName = trim((string) ($_POST['full_name'] ?? ''));
            $className = trim((string) ($_POST['class_name'] ?? ''));
            $section = trim((string) ($_POST['section'] ?? ''));
            $birthDate = trim((string) ($_POST['date_of_birth'] ?? ''));
            $guardianName = trim((string) ($_POST['guardian_name'] ?? ''));
            $guardianPhone = trim((string) ($_POST['guardian_phone'] ?? ''));

            $parsedBirthDate = $birthDate === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $birthDate);
            $validBirthDate = $birthDate === '' || (
                $parsedBirthDate instanceof DateTimeImmutable
                && $parsedBirthDate->format('Y-m-d') === $birthDate
            );

            if ($fullName === '' || strlen($fullName) > 120 || $className === '' || strlen($className) > 40 || $section === '' || strlen($section) > 20) {
                $error = 'Enter the student name, class, and section.';
            } elseif (!$validBirthDate) {
                $error = 'Enter a valid date of birth.';
            } elseif (strlen($guardianName) > 120 || strlen($guardianPhone) > 30) {
                $error = 'Check the guardian details and try again.';
            } else {
                $creatorId = (int) $_SESSION['user_id'];
                $birthDateValue = $birthDate === '' ? null : $birthDate;
                $statement = $conn->prepare(
                    'INSERT INTO students (full_name, class_name, section, date_of_birth, guardian_name, guardian_phone, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $statement->bind_param('ssssssi', $fullName, $className, $section, $birthDateValue, $guardianName, $guardianPhone, $creatorId);
                $statement->execute();
                $studentId = (int) $conn->insert_id;
                $studentCode = 'STU' . str_pad((string) $studentId, 6, '0', STR_PAD_LEFT);
                $update = $conn->prepare('UPDATE students SET student_code = ? WHERE id = ?');
                $update->bind_param('si', $studentCode, $studentId);
                $update->execute();
                auditLog($conn, $creatorId, 'student_added', $fullName . ' (' . $studentCode . ') ' . $className . ' ' . $section);
                $_SESSION['flash'] = 'Student added. Student ID: ' . $studentCode . '.';
                redirectTo('index.php?view=students');
            }
            $view = 'students';
        } elseif ($action === 'add_teacher' && ($_SESSION['role'] ?? '') === 'admin') {
            $name = trim((string) ($_POST['name'] ?? ''));
            $email = trim((string) ($_POST['email'] ?? ''));
            $subject = trim((string) ($_POST['subject'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');

            if ($name === '' || strlen($name) > 100) {
                $error = 'Enter the teacher’s name (up to 100 characters).';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
                $error = 'Enter a valid teacher email address.';
            } elseif (strlen($subject) > 120) {
                $error = 'The subject must be 120 characters or fewer.';
            } elseif (strlen($password) < 8) {
                $error = 'Set an initial password with at least 8 characters.';
            } else {
                $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                $statement = $conn->prepare("INSERT INTO users (name, email, role, subject, password_hash, must_change_password) VALUES (?, ?, 'teacher', ?, ?, 1)");
                $statement->bind_param('ssss', $name, $email, $subject, $passwordHash);
                try {
                    $statement->execute();
                    $teacherId = (int) $conn->insert_id;
                    $loginId = 'TCH' . str_pad((string) $teacherId, 6, '0', STR_PAD_LEFT);
                    $update = $conn->prepare('UPDATE users SET login_id = ? WHERE id = ?');
                    $update->bind_param('si', $loginId, $teacherId);
                    $update->execute();
                    auditLog($conn, (int) $_SESSION['user_id'], 'teacher_added', $name . ' (' . $loginId . ')');
                    $_SESSION['flash'] = 'Teacher added. Share login ID ' . $loginId . ' and the initial password with ' . $name . '. They will be asked to change it at first sign-in.';
                    redirectTo('index.php?view=teachers');
                } catch (mysqli_sql_exception $exception) {
                    if ($exception->getCode() === 1062) {
                        $error = 'A teacher account with that email already exists.';
                    } else {
                        throw $exception;
                    }
                }
            }
            $view = 'teachers';
        } elseif ($action === 'reset_teacher_password' && ($_SESSION['role'] ?? '') === 'admin') {
            $teacherId = filter_var($_POST['teacher_id'] ?? null, FILTER_VALIDATE_INT);
            $newPassword = (string) ($_POST['new_password'] ?? '');

            if (!$teacherId || $teacherId < 1) {
                $error = 'Select a valid teacher account.';
            } elseif (strlen($newPassword) < 8) {
                $error = 'Set a temporary password with at least 8 characters.';
            } else {
                $lookup = $conn->prepare("SELECT name, login_id, role FROM users WHERE id = ? AND role IN ('teacher', 'parent', 'student') LIMIT 1");
                $lookup->bind_param('i', $teacherId);
                $lookup->execute();
                $teacher = $lookup->get_result()->fetch_assoc();

                if (!$teacher) {
                    $error = 'That teacher account could not be found.';
                } else {
                    $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
                    $update = $conn->prepare("UPDATE users SET password_hash = ?, must_change_password = 1 WHERE id = ? AND role IN ('teacher', 'parent', 'student')");
                    $update->bind_param('si', $passwordHash, $teacherId);
                    $update->execute();
                    auditLog($conn, (int) $_SESSION['user_id'], 'teacher_password_reset', $teacher['name']);
                    $_SESSION['login_slips'] = [[
                        'kind' => ucfirst($teacher['role']), 'name' => $teacher['name'],
                        'login_id' => $teacher['login_id'], 'detail' => 'New temporary password',
                        'password' => $newPassword,
                    ]];
                    $_SESSION['flash'] = 'Temporary password updated for ' . $teacher['name'] . '. Print the login slip below.';
                    redirectTo('index.php?view=slips');
                }
            }
            $view = 'teachers';
        } elseif ($action === 'delete_student' && isset($_SESSION['user_id'])) {
            $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
            $deletedName = '';
            if ($studentId) {
                $lookup = $conn->prepare('SELECT full_name, student_code FROM students WHERE id = ? LIMIT 1');
                $lookup->bind_param('i', $studentId);
                $lookup->execute();
                $found = $lookup->get_result()->fetch_assoc();
                $deletedName = $found ? $found['full_name'] . ' (' . $found['student_code'] . ')' : '';
            }
            if (!$studentId || $studentId < 1) {
                $error = 'Select a valid student record.';
            } elseif (($_SESSION['role'] ?? '') === 'admin') {
                $statement = $conn->prepare('DELETE FROM students WHERE id = ?');
                $statement->bind_param('i', $studentId);
                $statement->execute();
                if ($statement->affected_rows) {
                    auditLog($conn, (int) $_SESSION['user_id'], 'student_deleted', $deletedName);
                }
                $_SESSION['flash'] = $statement->affected_rows ? 'Student record deleted.' : 'That student record was not found.';
                redirectTo('index.php?view=students');
            } else {
                $teacherId = (int) $_SESSION['user_id'];
                $statement = $conn->prepare('DELETE FROM students WHERE id = ? AND created_by = ?');
                $statement->bind_param('ii', $studentId, $teacherId);
                $statement->execute();
                if ($statement->affected_rows) {
                    auditLog($conn, (int) $_SESSION['user_id'], 'student_deleted', $deletedName);
                }
                $_SESSION['flash'] = $statement->affected_rows ? 'Student record deleted.' : 'You can only remove student records you added.';
                redirectTo('index.php?view=students');
            }
        } elseif ($action === 'update_student' && isset($_SESSION['user_id'])) {
            $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
            $fullName = trim((string) ($_POST['full_name'] ?? ''));
            $className = trim((string) ($_POST['class_name'] ?? ''));
            $section = trim((string) ($_POST['section'] ?? ''));
            $birthDate = trim((string) ($_POST['date_of_birth'] ?? ''));
            $guardianName = trim((string) ($_POST['guardian_name'] ?? ''));
            $guardianPhone = trim((string) ($_POST['guardian_phone'] ?? ''));
            $parsedBirthDate = $birthDate === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $birthDate);
            $validBirthDate = $birthDate === '' || (
                $parsedBirthDate instanceof DateTimeImmutable
                && $parsedBirthDate->format('Y-m-d') === $birthDate
                && $birthDate <= date('Y-m-d')
            );
            if (!$studentId || $fullName === '' || strlen($fullName) > 120 || $className === '' || strlen($className) > 40 || $section === '' || strlen($section) > 20) {
                $error = 'Enter the student name, class, and section.';
            } elseif (!$validBirthDate || strlen($guardianName) > 120 || strlen($guardianPhone) > 30) {
                $error = 'Check the date of birth and guardian details, then try again.';
            } else {
                $birthDateValue = $birthDate === '' ? null : $birthDate;
                if (($_SESSION['role'] ?? '') === 'admin') {
                    $statement = $conn->prepare(
                        'UPDATE students SET full_name = ?, class_name = ?, section = ?, date_of_birth = ?, guardian_name = ?, guardian_phone = ? WHERE id = ?'
                    );
                    $statement->bind_param('ssssssi', $fullName, $className, $section, $birthDateValue, $guardianName, $guardianPhone, $studentId);
                } else {
                    $teacherId = (int) $_SESSION['user_id'];
                    $statement = $conn->prepare(
                        'UPDATE students SET full_name = ?, class_name = ?, section = ?, date_of_birth = ?, guardian_name = ?, guardian_phone = ? WHERE id = ? AND created_by = ?'
                    );
                    $statement->bind_param('ssssssii', $fullName, $className, $section, $birthDateValue, $guardianName, $guardianPhone, $studentId, $teacherId);
                }
                $statement->execute();
                if ($statement->affected_rows > 0) {
                    auditLog($conn, (int) $_SESSION['user_id'], 'student_updated', $fullName . ' ' . $className . ' ' . $section);
                    $_SESSION['flash'] = 'Student record updated.';
                } else {
                    $_SESSION['flash'] = 'No changes were saved. You can only edit records you added (administrators can edit any record).';
                }
                redirectTo('index.php?view=students');
            }
            $view = 'students';
        } elseif ($action === 'import_students' && isset($_SESSION['user_id'])) {
            $view = 'students';
            $file = $_FILES['csv_file'] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string) ($file['tmp_name'] ?? ''))) {
                $error = 'Choose a CSV file to import.';
            } elseif ((int) ($file['size'] ?? 0) > 2 * 1024 * 1024) {
                $error = 'The CSV file must be 2 MB or smaller.';
            } elseif (!in_array(strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION)), ['csv', 'txt'], true)) {
                $error = 'Please upload a .csv file.';
            } else {
                $handle = fopen((string) $file['tmp_name'], 'rb');
                $header = $handle ? fgetcsv($handle) : false;
                if (!$handle || !is_array($header)) {
                    $error = 'That CSV file could not be read.';
                } else {
                    $aliases = [
                        'full_name' => ['full_name', 'name', 'student_name', 'student'],
                        'class_name' => ['class_name', 'class', 'grade'],
                        'section' => ['section'],
                        'date_of_birth' => ['date_of_birth', 'dob', 'birth_date'],
                        'guardian_name' => ['guardian_name', 'guardian', 'parent', 'parent_name'],
                        'guardian_phone' => ['guardian_phone', 'phone', 'guardian_contact', 'contact'],
                    ];
                    $columns = [];
                    foreach ($header as $index => $label) {
                        $key = strtolower(trim(preg_replace('/[^a-z0-9]+/', '_', (string) $label) ?? '', '_'));
                        foreach ($aliases as $field => $names) {
                            if (in_array($key, $names, true)) {
                                $columns[$field] = $index;
                            }
                        }
                    }
                    if (!isset($columns['full_name'], $columns['class_name'], $columns['section'])) {
                        $error = 'The CSV needs a header row with full_name, class_name and section columns.';
                    } else {
                        $imported = 0;
                        $skipped = 0;
                        $rowNumber = 1;
                        $creatorId = (int) $_SESSION['user_id'];
                        $insert = $conn->prepare(
                            'INSERT INTO students (full_name, class_name, section, date_of_birth, guardian_name, guardian_phone, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)'
                        );
                        $codeUpdate = $conn->prepare('UPDATE students SET student_code = ? WHERE id = ?');
                        $duplicate = $conn->prepare('SELECT id FROM students WHERE full_name = ? AND class_name = ? AND section = ? LIMIT 1');
                        while (($row = fgetcsv($handle)) !== false) {
                            $rowNumber++;
                            if ($rowNumber > 502) {
                                $skipped++;
                                continue;
                            }
                            $value = static function (string $field) use (&$row, $columns): string {
                                return isset($columns[$field]) ? trim((string) ($row[$columns[$field]] ?? '')) : '';
                            };
                            $fullName = $value('full_name');
                            $className = $value('class_name');
                            $section = $value('section');
                            if ($fullName === '' && $className === '' && $section === '') {
                                continue;
                            }
                            $birthDate = $value('date_of_birth');
                            $parsed = $birthDate === '' ? null : DateTimeImmutable::createFromFormat('!Y-m-d', $birthDate);
                            $validDate = $birthDate === '' || ($parsed instanceof DateTimeImmutable && $parsed->format('Y-m-d') === $birthDate && $birthDate <= date('Y-m-d'));
                            if ($fullName === '' || $className === '' || $section === '' || strlen($fullName) > 120 || strlen($className) > 40 || strlen($section) > 20 || !$validDate) {
                                $skipped++;
                                continue;
                            }
                            $duplicate->bind_param('sss', $fullName, $className, $section);
                            $duplicate->execute();
                            if ($duplicate->get_result()->fetch_assoc()) {
                                $skipped++;
                                continue;
                            }
                            $birthDateValue = $birthDate === '' ? null : $birthDate;
                            $guardianName = substr($value('guardian_name'), 0, 120);
                            $guardianPhone = substr($value('guardian_phone'), 0, 30);
                            $insert->bind_param('ssssssi', $fullName, $className, $section, $birthDateValue, $guardianName, $guardianPhone, $creatorId);
                            $insert->execute();
                            $newId = (int) $conn->insert_id;
                            $code = 'STU' . str_pad((string) $newId, 6, '0', STR_PAD_LEFT);
                            $codeUpdate->bind_param('si', $code, $newId);
                            $codeUpdate->execute();
                            $imported++;
                        }
                        fclose($handle);
                        auditLog($conn, $creatorId, 'students_imported', $imported . ' imported, ' . $skipped . ' skipped');
                        $_SESSION['flash'] = 'CSV import finished: ' . $imported . ' student(s) added'
                            . ($skipped ? ', ' . $skipped . ' row(s) skipped (duplicate or incomplete).' : '.');
                        redirectTo('index.php?view=students');
                    }
                }
            }
        } elseif ($action === 'save_attendance' && isset($_SESSION['user_id'])) {
            $view = 'attendance';
            $date = trim((string) ($_POST['attendance_date'] ?? ''));
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            $statuses = is_array($_POST['status'] ?? null) ? $_POST['status'] : [];
            if (!$parsed || $parsed->format('Y-m-d') !== $date || $date > date('Y-m-d')) {
                $error = 'Choose a valid attendance date (today or earlier).';
            } elseif (!$statuses) {
                $error = 'There are no students to mark for this selection.';
            } else {
                $statement = $conn->prepare(
                    'INSERT INTO attendance (student_id, attendance_date, status, marked_by) VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE status = VALUES(status), marked_by = VALUES(marked_by)'
                );
                $marked = 0;
                $markerId = (int) $_SESSION['user_id'];
                foreach ($statuses as $studentId => $status) {
                    $studentId = filter_var($studentId, FILTER_VALIDATE_INT);
                    if (!$studentId || !in_array($status, ['present', 'absent', 'late', 'leave'], true)) {
                        continue;
                    }
                    $statement->bind_param('issi', $studentId, $date, $status, $markerId);
                    try {
                        $statement->execute();
                        $marked++;
                    } catch (mysqli_sql_exception $exception) {
                        // Student was deleted between page load and save; skip that row.
                        if ($exception->getCode() !== 1452) {
                            throw $exception;
                        }
                    }
                }
                auditLog($conn, $markerId, 'attendance_saved', $marked . ' student(s) marked for ' . $date);
                $_SESSION['flash'] = 'Attendance saved for ' . $marked . ' student(s) on ' . date('F j, Y', strtotime($date)) . '.';
                $back = 'index.php?view=attendance&att_date=' . urlencode($date);
                if (trim((string) ($_POST['att_class'] ?? '')) !== '') {
                    $back .= '&att_class=' . urlencode(trim((string) $_POST['att_class']));
                }
                if (trim((string) ($_POST['att_section'] ?? '')) !== '') {
                    $back .= '&att_section=' . urlencode(trim((string) $_POST['att_section']));
                }
                redirectTo($back);
            }
        } elseif ($action === 'create_notice' && ($_SESSION['role'] ?? '') === 'admin') {
            $title = trim((string) ($_POST['title'] ?? ''));
            $body = trim((string) ($_POST['body'] ?? ''));
            $audience = (string) ($_POST['audience'] ?? 'all');
            if ($title === '' || strlen($title) > 160 || $body === '' || strlen($body) > 2000 || !in_array($audience, ['all', 'teachers', 'admins', 'parents', 'students'], true)) {
                $error = 'Enter a notice title and message (message up to 2,000 characters).';
            } else {
                $authorId = (int) $_SESSION['user_id'];
                $statement = $conn->prepare('INSERT INTO notices (title, body, audience, created_by) VALUES (?, ?, ?, ?)');
                $statement->bind_param('sssi', $title, $body, $audience, $authorId);
                $statement->execute();
                auditLog($conn, $authorId, 'notice_created', $title);
                $_SESSION['flash'] = 'Notice published.';
                redirectTo('index.php?view=overview');
            }
        } elseif ($action === 'delete_notice' && ($_SESSION['role'] ?? '') === 'admin') {
            $noticeId = filter_var($_POST['notice_id'] ?? null, FILTER_VALIDATE_INT);
            if ($noticeId) {
                $statement = $conn->prepare('DELETE FROM notices WHERE id = ?');
                $statement->bind_param('i', $noticeId);
                $statement->execute();
                auditLog($conn, (int) $_SESSION['user_id'], 'notice_deleted', 'Notice #' . $noticeId);
            }
            $_SESSION['flash'] = 'Notice removed.';
            redirectTo('index.php?view=overview');
        } elseif ($action === 'change_password' && isset($_SESSION['user_id'])) {
            $view = 'account';
            $currentPassword = (string) ($_POST['current_password'] ?? '');
            $newPassword = (string) ($_POST['new_password'] ?? '');
            $confirmPassword = (string) ($_POST['confirm_password'] ?? '');
            $userId = (int) $_SESSION['user_id'];
            $lookup = $conn->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
            $lookup->bind_param('i', $userId);
            $lookup->execute();
            $account = $lookup->get_result()->fetch_assoc();
            if (!$account || !password_verify($currentPassword, $account['password_hash'])) {
                $error = 'Your current password is incorrect.';
            } elseif (strlen($newPassword) < 10) {
                $error = 'Choose a new password with at least 10 characters.';
            } elseif ($newPassword !== $confirmPassword) {
                $error = 'The new passwords do not match.';
            } elseif (password_verify($newPassword, $account['password_hash'])) {
                $error = 'Choose a password that is different from your current one.';
            } else {
                $hash = password_hash($newPassword, PASSWORD_DEFAULT);
                $update = $conn->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?');
                $update->bind_param('si', $hash, $userId);
                $update->execute();
                $_SESSION['must_change_password'] = false;
                session_regenerate_id(true);
                auditLog($conn, $userId, 'password_changed', 'Password updated');
                $_SESSION['flash'] = 'Your password has been updated.';
                redirectTo('index.php?view=account');
            }
        } elseif ($action === 'update_profile' && isset($_SESSION['user_id'])) {
            $view = 'account';
            $name = trim((string) ($_POST['name'] ?? ''));
            if ($name === '' || strlen($name) > 100) {
                $error = 'Enter your name (up to 100 characters).';
            } else {
                $userId = (int) $_SESSION['user_id'];
                $update = $conn->prepare('UPDATE users SET name = ? WHERE id = ?');
                $update->bind_param('si', $name, $userId);
                $update->execute();
                $_SESSION['user_name'] = $name;
                $_SESSION['flash'] = 'Your profile has been updated.';
                redirectTo('index.php?view=account');
            }
        } elseif ($action === 'create_fee_invoices' && ($_SESSION['role'] ?? '') === 'admin') {
            $view = 'fees';
            $title = trim((string) ($_POST['title'] ?? ''));
            $amount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_FLOAT);
            $dueDate = trim((string) ($_POST['due_date'] ?? ''));
            $feeClass = trim((string) ($_POST['class_name'] ?? ''));
            $feeSection = trim((string) ($_POST['section'] ?? ''));
            $notes = trim((string) ($_POST['notes'] ?? ''));
            $parsedDue = DateTimeImmutable::createFromFormat('!Y-m-d', $dueDate);
            if ($title === '' || strlen($title) > 160) {
                $error = 'Enter a fee title, e.g. "Monthly fee — December 2026".';
            } elseif ($amount === false || $amount <= 0 || $amount > 10000000) {
                $error = 'Enter a valid fee amount greater than zero.';
            } elseif (!$parsedDue || $parsedDue->format('Y-m-d') !== $dueDate) {
                $error = 'Choose a valid due date.';
            } elseif (strlen($notes) > 300) {
                $error = 'Notes must be 300 characters or fewer.';
            } else {
                $sql = 'SELECT id, full_name FROM students';
                $conditions = [];
                $types = '';
                $values = [];
                if ($feeClass !== '') {
                    $conditions[] = 'class_name = ?';
                    $types .= 's';
                    $values[] = $feeClass;
                }
                if ($feeSection !== '') {
                    $conditions[] = 'section = ?';
                    $types .= 's';
                    $values[] = $feeSection;
                }
                if ($conditions) {
                    $sql .= ' WHERE ' . implode(' AND ', $conditions);
                }
                $stmt = $conn->prepare($sql . ' ORDER BY full_name LIMIT 1000');
                if ($values) {
                    $stmt->bind_param($types, ...$values);
                }
                $stmt->execute();
                $targets = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                if (!$targets) {
                    $error = 'No students match that class/section.';
                } else {
                    $creatorId = (int) $_SESSION['user_id'];
                    $exists = $conn->prepare('SELECT id FROM fee_invoices WHERE student_id = ? AND title = ? AND due_date = ? LIMIT 1');
                    $insert = $conn->prepare(
                        'INSERT INTO fee_invoices (student_id, title, amount, due_date, notes, created_by) VALUES (?, ?, ?, ?, ?, ?)'
                    );
                    $created = 0;
                    $skipped = 0;
                    foreach ($targets as $target) {
                        $studentId = (int) $target['id'];
                        $exists->bind_param('iss', $studentId, $title, $dueDate);
                        $exists->execute();
                        if ($exists->get_result()->fetch_assoc()) {
                            $skipped++;
                            continue;
                        }
                        $insert->bind_param('isdssi', $studentId, $title, $amount, $dueDate, $notes, $creatorId);
                        $insert->execute();
                        $created++;
                    }
                    auditLog($conn, $creatorId, 'fee_invoices_created', $title . ' — ' . $created . ' invoice(s) of ' . money((float) $amount));
                    $_SESSION['flash'] = 'Created ' . $created . ' fee invoice(s) for "' . $title . '"'
                        . ($skipped ? ' (' . $skipped . ' already existed and were skipped).' : '.');
                    redirectTo('index.php?view=fees');
                }
            }
        } elseif ($action === 'record_payment' && ($_SESSION['role'] ?? '') === 'admin') {
            $view = 'fees';
            $invoiceId = filter_var($_POST['invoice_id'] ?? null, FILTER_VALIDATE_INT);
            $amount = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_FLOAT);
            $method = (string) ($_POST['method'] ?? 'cash');
            $paidAt = trim((string) ($_POST['paid_at'] ?? date('Y-m-d')));
            $reference = trim((string) ($_POST['reference'] ?? ''));
            $parsedPaid = DateTimeImmutable::createFromFormat('!Y-m-d', $paidAt);
            if (!$invoiceId) {
                $error = 'Choose an invoice to pay.';
            } elseif ($amount === false || $amount <= 0 || $amount > 10000000) {
                $error = 'Enter a valid payment amount.';
            } elseif (!in_array($method, ['cash', 'bank', 'card', 'online', 'other'], true)) {
                $error = 'Choose a payment method.';
            } elseif (!$parsedPaid || $parsedPaid->format('Y-m-d') !== $paidAt || $paidAt > date('Y-m-d')) {
                $error = 'Choose a valid payment date (today or earlier).';
            } elseif (strlen($reference) > 120) {
                $error = 'The reference must be 120 characters or fewer.';
            } else {
                [, , $balance, $status] = refreshInvoiceStatus($conn, (int) $invoiceId);
                if ($status === 'paid') {
                    $error = 'That invoice is already fully paid.';
                } elseif ($status === 'waived') {
                    $error = 'That invoice was waived.';
                } elseif ($amount > $balance + 0.004) {
                    $error = 'That is more than the remaining balance of ' . money($balance) . '.';
                } else {
                    $receiverId = (int) $_SESSION['user_id'];
                    $stmt = $conn->prepare(
                        'INSERT INTO fee_payments (invoice_id, amount, method, paid_at, reference, received_by) VALUES (?, ?, ?, ?, ?, ?)'
                    );
                    $stmt->bind_param('idsssi', $invoiceId, $amount, $method, $paidAt, $reference, $receiverId);
                    $stmt->execute();
                    $paymentId = (int) $conn->insert_id;
                    [, , $newBalance, $newStatus] = refreshInvoiceStatus($conn, (int) $invoiceId);
                    auditLog($conn, $receiverId, 'fee_payment_recorded', money((float) $amount) . ' on invoice #' . $invoiceId . ' (' . $newStatus . ')');
                    $_SESSION['flash'] = 'Payment of ' . money((float) $amount) . ' recorded.'
                        . ($newBalance > 0 ? ' Remaining balance: ' . money($newBalance) . '.' : ' Invoice fully paid.');
                    redirectTo('index.php?view=fees&receipt=' . $paymentId);
                }
            }
        } elseif ($action === 'waive_invoice' && ($_SESSION['role'] ?? '') === 'admin') {
            $invoiceId = filter_var($_POST['invoice_id'] ?? null, FILTER_VALIDATE_INT);
            if ($invoiceId) {
                $stmt = $conn->prepare("UPDATE fee_invoices SET status = 'waived' WHERE id = ? AND status IN ('unpaid', 'partial')");
                $stmt->bind_param('i', $invoiceId);
                $stmt->execute();
                auditLog($conn, (int) $_SESSION['user_id'], 'fee_invoice_waived', 'Invoice #' . $invoiceId);
            }
            $_SESSION['flash'] = 'Invoice waived.';
            redirectTo('index.php?view=fees');
        } elseif ($action === 'delete_invoice' && ($_SESSION['role'] ?? '') === 'admin') {
            $invoiceId = filter_var($_POST['invoice_id'] ?? null, FILTER_VALIDATE_INT);
            if ($invoiceId) {
                $payments = $conn->prepare('SELECT COUNT(*) AS total FROM fee_payments WHERE invoice_id = ?');
                $payments->bind_param('i', $invoiceId);
                $payments->execute();
                if ((int) $payments->get_result()->fetch_assoc()['total'] > 0) {
                    $_SESSION['flash'] = 'That invoice has payments and cannot be deleted. Waive it instead if needed.';
                } else {
                    $stmt = $conn->prepare('DELETE FROM fee_invoices WHERE id = ?');
                    $stmt->bind_param('i', $invoiceId);
                    $stmt->execute();
                    auditLog($conn, (int) $_SESSION['user_id'], 'fee_invoice_deleted', 'Invoice #' . $invoiceId);
                    $_SESSION['flash'] = 'Invoice deleted.';
                }
            }
            redirectTo('index.php?view=fees');
        } elseif ($action === 'create_exam' && isset($_SESSION['user_id'])) {
            $view = 'exams';
            $title = trim((string) ($_POST['title'] ?? ''));
            $subject = trim((string) ($_POST['subject'] ?? ''));
            $examClass = trim((string) ($_POST['class_name'] ?? ''));
            $examSection = trim((string) ($_POST['section'] ?? ''));
            $examDate = trim((string) ($_POST['exam_date'] ?? ''));
            $totalMarks = filter_var($_POST['total_marks'] ?? null, FILTER_VALIDATE_FLOAT);
            $passPercent = filter_var($_POST['pass_percent'] ?? 40, FILTER_VALIDATE_INT);
            $parsedExam = DateTimeImmutable::createFromFormat('!Y-m-d', $examDate);
            if ($title === '' || strlen($title) > 160 || $subject === '' || strlen($subject) > 120 || $examClass === '' || strlen($examClass) > 40 || strlen($examSection) > 20) {
                $error = 'Enter the exam title, subject and class.';
            } elseif (!$parsedExam || $parsedExam->format('Y-m-d') !== $examDate) {
                $error = 'Choose a valid exam date.';
            } elseif ($totalMarks === false || $totalMarks <= 0 || $totalMarks > 10000) {
                $error = 'Enter valid total marks.';
            } elseif ($passPercent === false || $passPercent < 1 || $passPercent > 100) {
                $error = 'Pass percentage must be between 1 and 100.';
            } else {
                $creatorId = (int) $_SESSION['user_id'];
                $stmt = $conn->prepare(
                    'INSERT INTO exams (title, subject, class_name, section, exam_date, total_marks, pass_percent, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->bind_param('sssssdii', $title, $subject, $examClass, $examSection, $examDate, $totalMarks, $passPercent, $creatorId);
                $stmt->execute();
                $examId = (int) $conn->insert_id;
                auditLog($conn, $creatorId, 'exam_created', $title . ' — ' . $subject . ' ' . $examClass . ' ' . $examSection);
                $_SESSION['flash'] = 'Exam created. Now enter the marks.';
                redirectTo('index.php?view=exams&exam=' . $examId);
            }
        } elseif ($action === 'save_results' && isset($_SESSION['user_id'])) {
            $view = 'exams';
            $examId = filter_var($_POST['exam_id'] ?? null, FILTER_VALIDATE_INT);
            $marksInput = is_array($_POST['marks'] ?? null) ? $_POST['marks'] : [];
            $absentInput = is_array($_POST['absent'] ?? null) ? $_POST['absent'] : [];
            $exam = null;
            if ($examId) {
                $lookup = $conn->prepare('SELECT * FROM exams WHERE id = ? LIMIT 1');
                $lookup->bind_param('i', $examId);
                $lookup->execute();
                $exam = $lookup->get_result()->fetch_assoc();
            }
            if (!$exam) {
                $error = 'That exam could not be found.';
            } else {
                $stmt = $conn->prepare(
                    'INSERT INTO exam_results (exam_id, student_id, marks_obtained, is_absent, entered_by) VALUES (?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE marks_obtained = VALUES(marks_obtained), is_absent = VALUES(is_absent), entered_by = VALUES(entered_by)'
                );
                $saved = 0;
                $problems = 0;
                $enteredBy = (int) $_SESSION['user_id'];
                $studentIds = array_unique(array_merge(array_keys($marksInput), array_keys($absentInput)));
                foreach ($studentIds as $rawId) {
                    $studentId = filter_var($rawId, FILTER_VALIDATE_INT);
                    if (!$studentId) {
                        continue;
                    }
                    $isAbsent = !empty($absentInput[$rawId]) ? 1 : 0;
                    $rawMarks = trim((string) ($marksInput[$rawId] ?? ''));
                    if ($isAbsent) {
                        $marks = null;
                    } elseif ($rawMarks === '') {
                        continue; // not entered yet
                    } else {
                        $marks = filter_var($rawMarks, FILTER_VALIDATE_FLOAT);
                        if ($marks === false || $marks < 0 || $marks > (float) $exam['total_marks']) {
                            $problems++;
                            continue;
                        }
                    }
                    $stmt->bind_param('iidii', $examId, $studentId, $marks, $isAbsent, $enteredBy);
                    try {
                        $stmt->execute();
                        $saved++;
                    } catch (mysqli_sql_exception $exception) {
                        if ($exception->getCode() !== 1452) {
                            throw $exception;
                        }
                        $problems++;
                    }
                }
                auditLog($conn, $enteredBy, 'exam_results_saved', $exam['title'] . ' — ' . $saved . ' result(s)');
                $_SESSION['flash'] = 'Saved ' . $saved . ' result(s) for "' . $exam['title'] . '".'
                    . ($problems ? ' ' . $problems . ' row(s) were skipped (marks out of range).' : '');
                redirectTo('index.php?view=exams&exam=' . (int) $examId);
            }
        } elseif ($action === 'delete_exam' && isset($_SESSION['user_id'])) {
            $examId = filter_var($_POST['exam_id'] ?? null, FILTER_VALIDATE_INT);
            if ($examId) {
                if (($_SESSION['role'] ?? '') === 'admin') {
                    $stmt = $conn->prepare('DELETE FROM exams WHERE id = ?');
                    $stmt->bind_param('i', $examId);
                } else {
                    $creatorId = (int) $_SESSION['user_id'];
                    $stmt = $conn->prepare('DELETE FROM exams WHERE id = ? AND created_by = ?');
                    $stmt->bind_param('ii', $examId, $creatorId);
                }
                $stmt->execute();
                if ($stmt->affected_rows) {
                    auditLog($conn, (int) $_SESSION['user_id'], 'exam_deleted', 'Exam #' . $examId);
                    $_SESSION['flash'] = 'Exam and its results deleted.';
                } else {
                    $_SESSION['flash'] = 'You can only delete exams you created (administrators can delete any).';
                }
            }
            redirectTo('index.php?view=exams');
        } elseif ($action === 'add_timetable_entry' && ($_SESSION['role'] ?? '') === 'admin') {
            $view = 'timetable';
            $ttClass = trim((string) ($_POST['class_name'] ?? ''));
            $ttSection = trim((string) ($_POST['section'] ?? ''));
            $day = filter_var($_POST['day_of_week'] ?? null, FILTER_VALIDATE_INT);
            $period = filter_var($_POST['period_no'] ?? null, FILTER_VALIDATE_INT);
            $subject = trim((string) ($_POST['subject'] ?? ''));
            $teacherId = filter_var($_POST['teacher_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
            $startTime = trim((string) ($_POST['start_time'] ?? '')) ?: null;
            $endTime = trim((string) ($_POST['end_time'] ?? '')) ?: null;
            $room = trim((string) ($_POST['room'] ?? ''));
            $timeOk = static fn(?string $t): bool => $t === null || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) === 1;
            if ($ttClass === '' || strlen($ttClass) > 40 || strlen($ttSection) > 20 || $subject === '' || strlen($subject) > 120 || strlen($room) > 60) {
                $error = 'Enter the class and subject for this lesson.';
            } elseif (!$day || $day < 1 || $day > 6 || !$period || $period < 1 || $period > 12) {
                $error = 'Choose a day (Monday–Saturday) and period (1–12).';
            } elseif (!$timeOk($startTime) || !$timeOk($endTime) || ($startTime && $endTime && $endTime <= $startTime)) {
                $error = 'Check the lesson times — the end must be after the start.';
            } else {
                $conflict = null;
                if ($teacherId) {
                    $check = $conn->prepare(
                        'SELECT class_name, section FROM timetable_entries WHERE teacher_id = ? AND day_of_week = ? AND period_no = ? AND NOT (class_name = ? AND section = ?) LIMIT 1'
                    );
                    $check->bind_param('iiiss', $teacherId, $day, $period, $ttClass, $ttSection);
                    $check->execute();
                    $conflict = $check->get_result()->fetch_assoc();
                }
                if ($conflict) {
                    $error = 'That teacher already teaches ' . $conflict['class_name'] . ' ' . $conflict['section']
                        . ' in period ' . $period . ' on ' . dayName((int) $day) . '.';
                } else {
                    $creatorId = (int) $_SESSION['user_id'];
                    $stmt = $conn->prepare(
                        'INSERT INTO timetable_entries (class_name, section, day_of_week, period_no, subject, teacher_id, start_time, end_time, room, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                         ON DUPLICATE KEY UPDATE subject = VALUES(subject), teacher_id = VALUES(teacher_id),
                            start_time = VALUES(start_time), end_time = VALUES(end_time), room = VALUES(room)'
                    );
                    $stmt->bind_param('ssiisisssi', $ttClass, $ttSection, $day, $period, $subject, $teacherId, $startTime, $endTime, $room, $creatorId);
                    $stmt->execute();
                    auditLog($conn, $creatorId, 'timetable_entry_saved', $ttClass . ' ' . $ttSection . ' ' . dayName((int) $day) . ' P' . $period . ' ' . $subject);
                    $_SESSION['flash'] = 'Lesson saved: ' . $subject . ' for ' . $ttClass . ($ttSection !== '' ? ' ' . $ttSection : '')
                        . ' on ' . dayName((int) $day) . ', period ' . $period . '.';
                    redirectTo('index.php?view=timetable&tt_class=' . urlencode($ttClass) . '&tt_section=' . urlencode($ttSection));
                }
            }
        } elseif ($action === 'delete_timetable_entry' && ($_SESSION['role'] ?? '') === 'admin') {
            $entryId = filter_var($_POST['entry_id'] ?? null, FILTER_VALIDATE_INT);
            if ($entryId) {
                $lookup = $conn->prepare('SELECT class_name, section FROM timetable_entries WHERE id = ? LIMIT 1');
                $lookup->bind_param('i', $entryId);
                $lookup->execute();
                $entry = $lookup->get_result()->fetch_assoc();
                $stmt = $conn->prepare('DELETE FROM timetable_entries WHERE id = ?');
                $stmt->bind_param('i', $entryId);
                $stmt->execute();
                auditLog($conn, (int) $_SESSION['user_id'], 'timetable_entry_deleted', 'Entry #' . $entryId);
                $_SESSION['flash'] = 'Lesson removed from the timetable.';
                redirectTo('index.php?view=timetable'
                    . ($entry ? '&tt_class=' . urlencode($entry['class_name']) . '&tt_section=' . urlencode($entry['section']) : ''));
            }
            redirectTo('index.php?view=timetable');
        } elseif ($action === 'add_parent' && ($_SESSION['role'] ?? '') === 'admin') {
            $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
            $name = trim((string) ($_POST['name'] ?? ''));
            $email = trim((string) ($_POST['email'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $student = null;
            if ($studentId) {
                $lookup = $conn->prepare('SELECT id, full_name, student_code, guardian_name FROM students WHERE id = ? LIMIT 1');
                $lookup->bind_param('i', $studentId);
                $lookup->execute();
                $student = $lookup->get_result()->fetch_assoc();
            }
            if (!$student) {
                $error = 'That student could not be found.';
                $view = 'students';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
                $error = 'Enter a valid parent email address.';
                $view = 'students';
            } else {
                $existing = $conn->prepare('SELECT id, name, login_id, role FROM users WHERE email = ? LIMIT 1');
                $existing->bind_param('s', $email);
                $existing->execute();
                $parent = $existing->get_result()->fetch_assoc();
                if ($parent && $parent['role'] !== 'parent') {
                    $error = 'That email already belongs to a staff account.';
                    $view = 'students';
                } elseif ($parent) {
                    $link = $conn->prepare('INSERT IGNORE INTO parent_students (user_id, student_id) VALUES (?, ?)');
                    $link->bind_param('ii', $parent['id'], $studentId);
                    $link->execute();
                    auditLog($conn, (int) $_SESSION['user_id'], 'parent_linked', $parent['name'] . ' linked to ' . $student['full_name']);
                    $_SESSION['flash'] = $link->affected_rows
                        ? $parent['name'] . ' (' . $parent['login_id'] . ') can now also see ' . $student['full_name'] . '.'
                        : $parent['name'] . ' already has access to ' . $student['full_name'] . '.';
                    redirectTo('index.php?view=teachers');
                } elseif (strlen($password) < 8) {
                    $error = 'Choose a temporary password with at least 8 characters.';
                    $view = 'students';
                } else {
                    if ($name === '') {
                        $name = $student['guardian_name'] !== '' ? $student['guardian_name'] : 'Parent of ' . $student['full_name'];
                    }
                    $conn->begin_transaction();
                    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                    $stmt = $conn->prepare("INSERT INTO users (name, email, role, password_hash, must_change_password) VALUES (?, ?, 'parent', ?, 1)");
                    $stmt->bind_param('sss', $name, $email, $passwordHash);
                    $stmt->execute();
                    $parentId = (int) $conn->insert_id;
                    $loginId = 'PAR' . str_pad((string) $parentId, 6, '0', STR_PAD_LEFT);
                    $update = $conn->prepare('UPDATE users SET login_id = ? WHERE id = ?');
                    $update->bind_param('si', $loginId, $parentId);
                    $update->execute();
                    $link = $conn->prepare('INSERT INTO parent_students (user_id, student_id) VALUES (?, ?)');
                    $link->bind_param('ii', $parentId, $studentId);
                    $link->execute();
                    $conn->commit();
                    auditLog($conn, (int) $_SESSION['user_id'], 'parent_added', $name . ' (' . $loginId . ') for ' . $student['full_name']);
                    $_SESSION['login_slips'] = [[
                        'kind' => 'Parent', 'name' => $name, 'login_id' => $loginId,
                        'detail' => 'Child: ' . $student['full_name'] . ' (' . $student['student_code'] . ')',
                        'password' => $password,
                    ]];
                    $_SESSION['flash'] = 'Parent account created for ' . $name . '. Login ID: ' . $loginId
                        . ' — print the login slip below.';
                    redirectTo('index.php?view=slips');
                }
            }
        } elseif ($action === 'delete_parent' && ($_SESSION['role'] ?? '') === 'admin') {
            $parentId = filter_var($_POST['parent_id'] ?? null, FILTER_VALIDATE_INT);
            if ($parentId) {
                $stmt = $conn->prepare("DELETE FROM users WHERE id = ? AND role = 'parent'");
                $stmt->bind_param('i', $parentId);
                $stmt->execute();
                if ($stmt->affected_rows) {
                    auditLog($conn, (int) $_SESSION['user_id'], 'parent_deleted', 'Parent #' . $parentId);
                    $_SESSION['flash'] = 'Parent account deleted.';
                }
            }
            redirectTo('index.php?view=teachers');
        } elseif ($action === 'add_student_account' && ($_SESSION['role'] ?? '') === 'admin') {
            $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
            $email = trim((string) ($_POST['email'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $student = null;
            if ($studentId) {
                $lookup = $conn->prepare(
                    'SELECT s.id, s.full_name, s.student_code, su.user_id AS account_id
                     FROM students s LEFT JOIN student_users su ON su.student_id = s.id WHERE s.id = ? LIMIT 1'
                );
                $lookup->bind_param('i', $studentId);
                $lookup->execute();
                $student = $lookup->get_result()->fetch_assoc();
            }
            if (!$student) {
                $error = 'That student could not be found.';
                $view = 'students';
            } elseif ($student['account_id']) {
                $_SESSION['flash'] = $student['full_name'] . ' already has a student login: ' . $student['student_code'] . '. Reset it under Teachers if needed.';
                redirectTo('index.php?view=teachers');
            } elseif (strlen($password) < 8) {
                $error = 'Choose a temporary password with at least 8 characters.';
                $view = 'students';
            } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Enter a valid student email, or leave it empty.';
                $view = 'students';
            } else {
                if ($email === '') {
                    $email = strtolower((string) $student['student_code']) . '@student.lumina.local';
                }
                $existing = $conn->prepare('SELECT id FROM users WHERE email = ? OR login_id = ? LIMIT 1');
                $existing->bind_param('ss', $email, $student['student_code']);
                $existing->execute();
                if ($existing->get_result()->fetch_assoc()) {
                    $error = 'That email or student login ID is already in use.';
                    $view = 'students';
                } else {
                    $conn->begin_transaction();
                    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                    $stmt = $conn->prepare(
                        "INSERT INTO users (name, email, login_id, role, password_hash, must_change_password) VALUES (?, ?, ?, 'student', ?, 1)"
                    );
                    $stmt->bind_param('ssss', $student['full_name'], $email, $student['student_code'], $passwordHash);
                    $stmt->execute();
                    $userId = (int) $conn->insert_id;
                    $link = $conn->prepare('INSERT INTO student_users (user_id, student_id) VALUES (?, ?)');
                    $link->bind_param('ii', $userId, $studentId);
                    $link->execute();
                    $conn->commit();
                    auditLog($conn, (int) $_SESSION['user_id'], 'student_account_added', $student['full_name'] . ' (' . $student['student_code'] . ')');
                    $_SESSION['login_slips'] = [[
                        'kind' => 'Student', 'name' => $student['full_name'], 'login_id' => $student['student_code'],
                        'detail' => 'Student login', 'password' => $password,
                    ]];
                    $_SESSION['flash'] = 'Student login created for ' . $student['full_name'] . '. Login ID: ' . $student['student_code']
                        . ' — print the login slip below.';
                    redirectTo('index.php?view=slips');
                }
            }
        } elseif ($action === 'bulk_student_accounts' && ($_SESSION['role'] ?? '') === 'admin') {
            $bulkClass = trim((string) ($_POST['class_name'] ?? ''));
            $bulkSection = trim((string) ($_POST['section'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            if (strlen($password) < 8) {
                $error = 'Choose a temporary password with at least 8 characters.';
                $view = 'students';
            } else {
                $sql = 'SELECT s.id, s.full_name, s.student_code FROM students s
                        LEFT JOIN student_users su ON su.student_id = s.id WHERE su.user_id IS NULL';
                $types = '';
                $values = [];
                if ($bulkClass !== '') {
                    $sql .= ' AND s.class_name = ?';
                    $types .= 's';
                    $values[] = $bulkClass;
                }
                if ($bulkSection !== '') {
                    $sql .= ' AND s.section = ?';
                    $types .= 's';
                    $values[] = $bulkSection;
                }
                $stmt = $conn->prepare($sql . ' ORDER BY s.class_name, s.section, s.full_name LIMIT 1000');
                if ($values) {
                    $stmt->bind_param($types, ...$values);
                }
                $stmt->execute();
                $targets = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                $insert = $conn->prepare(
                    "INSERT INTO users (name, email, login_id, role, password_hash, must_change_password) VALUES (?, ?, ?, 'student', ?, 1)"
                );
                $link = $conn->prepare('INSERT INTO student_users (user_id, student_id) VALUES (?, ?)');
                $created = 0;
                $slips = [];
                foreach ($targets as $target) {
                    $email = strtolower((string) $target['student_code']) . '@student.lumina.local';
                    try {
                        $insert->bind_param('ssss', $target['full_name'], $email, $target['student_code'], $passwordHash);
                        $insert->execute();
                        $userId = (int) $conn->insert_id;
                        $link->bind_param('ii', $userId, $target['id']);
                        $link->execute();
                        $created++;
                        $slips[] = ['kind' => 'Student', 'name' => $target['full_name'], 'login_id' => $target['student_code'], 'detail' => 'Student login', 'password' => $password];
                    } catch (mysqli_sql_exception $exception) {
                        if ($exception->getCode() !== 1062) {
                            throw $exception;
                        }
                    }
                }
                auditLog($conn, (int) $_SESSION['user_id'], 'student_accounts_bulk_created', $created . ' student login(s)');
                $_SESSION['flash'] = $created
                    ? 'Created ' . $created . ' student login(s). Print the login slips below and give one to each student.'
                    : 'No new student logins were needed — those students already have accounts.';
                if ($created) {
                    $_SESSION['login_slips'] = $slips;
                    redirectTo('index.php?view=slips');
                }
                redirectTo('index.php?view=teachers');
            }
        } elseif ($action === 'delete_student_account' && ($_SESSION['role'] ?? '') === 'admin') {
            $accountId = filter_var($_POST['account_id'] ?? null, FILTER_VALIDATE_INT);
            if ($accountId) {
                $stmt = $conn->prepare("DELETE FROM users WHERE id = ? AND role = 'student'");
                $stmt->bind_param('i', $accountId);
                $stmt->execute();
                if ($stmt->affected_rows) {
                    auditLog($conn, (int) $_SESSION['user_id'], 'student_account_deleted', 'Student account #' . $accountId);
                    $_SESSION['flash'] = 'Student login deleted. The student record is unchanged.';
                }
            }
            redirectTo('index.php?view=teachers');
        } elseif ($action === 'create_assignment' && in_array(($_SESSION['role'] ?? ''), ['admin', 'teacher'], true)) {
            $title = trim((string) ($_POST['title'] ?? ''));
            $subject = trim((string) ($_POST['subject'] ?? ''));
            $hwClass = trim((string) ($_POST['class_name'] ?? ''));
            $hwSection = trim((string) ($_POST['section'] ?? ''));
            $description = trim((string) ($_POST['description'] ?? ''));
            $dueDate = trim((string) ($_POST['due_date'] ?? ''));
            $due = DateTimeImmutable::createFromFormat('Y-m-d', $dueDate);
            if ($title === '' || $hwClass === '' || $description === '' || !$due || $due->format('Y-m-d') !== $dueDate) {
                $error = 'Homework needs a title, class, instructions and a valid due date.';
                $view = 'homework';
            } else {
                $stmt = $conn->prepare(
                    'INSERT INTO assignments (title, subject, class_name, section, description, due_date, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $creatorId = (int) $_SESSION['user_id'];
                $stmt->bind_param('ssssssi', $title, $subject, $hwClass, $hwSection, $description, $dueDate, $creatorId);
                $stmt->execute();
                auditLog($conn, $creatorId, 'assignment_created', $title . ' for ' . $hwClass . ' ' . $hwSection . ' due ' . $dueDate);
                $_SESSION['flash'] = 'Homework set for ' . $hwClass . ($hwSection !== '' ? ' ' . $hwSection : '') . ', due ' . date('M j, Y', strtotime($dueDate)) . '. Students and parents can see it now.';
                redirectTo('index.php?view=homework');
            }
        } elseif ($action === 'delete_assignment' && in_array(($_SESSION['role'] ?? ''), ['admin', 'teacher'], true)) {
            $assignmentId = filter_var($_POST['assignment_id'] ?? null, FILTER_VALIDATE_INT);
            if ($assignmentId) {
                if (($_SESSION['role'] ?? '') === 'admin') {
                    $stmt = $conn->prepare('DELETE FROM assignments WHERE id = ?');
                    $stmt->bind_param('i', $assignmentId);
                } else {
                    $stmt = $conn->prepare('DELETE FROM assignments WHERE id = ? AND created_by = ?');
                    $uid = (int) $_SESSION['user_id'];
                    $stmt->bind_param('ii', $assignmentId, $uid);
                }
                $stmt->execute();
                if ($stmt->affected_rows) {
                    auditLog($conn, (int) $_SESSION['user_id'], 'assignment_deleted', 'Homework #' . $assignmentId);
                    $_SESSION['flash'] = 'Homework deleted, with its submissions.';
                }
            }
            redirectTo('index.php?view=homework');
        } elseif ($action === 'submit_homework' && ($_SESSION['role'] ?? '') === 'student') {
            $assignmentId = filter_var($_POST['assignment_id'] ?? null, FILTER_VALIDATE_INT);
            $answer = trim((string) ($_POST['answer'] ?? ''));
            $uid = (int) $_SESSION['user_id'];
            $lookup = $conn->prepare(
                'SELECT s.id, s.class_name, s.section FROM student_users su JOIN students s ON s.id = su.student_id WHERE su.user_id = ? LIMIT 1'
            );
            $lookup->bind_param('i', $uid);
            $lookup->execute();
            $meStudent = $lookup->get_result()->fetch_assoc();
            $assignment = null;
            if ($assignmentId && $meStudent) {
                $lookup = $conn->prepare(
                    "SELECT id, title FROM assignments WHERE id = ? AND class_name = ? AND (section = '' OR section = ?) LIMIT 1"
                );
                $lookup->bind_param('iss', $assignmentId, $meStudent['class_name'], $meStudent['section']);
                $lookup->execute();
                $assignment = $lookup->get_result()->fetch_assoc();
            }
            if (!$assignment) {
                $error = 'That homework is not for your class.';
                $view = 'homework';
            } elseif ($answer === '' || mb_strlen($answer) > 10000) {
                $error = 'Write your answer first (up to 10,000 characters).';
                $view = 'homework';
            } else {
                $stmt = $conn->prepare(
                    'INSERT INTO assignment_submissions (assignment_id, student_id, answer) VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE answer = VALUES(answer), submitted_at = CURRENT_TIMESTAMP, grade = \'\', feedback = \'\', graded_by = NULL, graded_at = NULL'
                );
                $stmt->bind_param('iis', $assignmentId, $meStudent['id'], $answer);
                $stmt->execute();
                auditLog($conn, $uid, 'homework_submitted', $assignment['title']);
                $_SESSION['flash'] = 'Homework submitted: ' . $assignment['title'] . '. Your teacher can see it now.';
                redirectTo('index.php?view=homework');
            }
        } elseif ($action === 'grade_submission' && in_array(($_SESSION['role'] ?? ''), ['admin', 'teacher'], true)) {
            $submissionId = filter_var($_POST['submission_id'] ?? null, FILTER_VALIDATE_INT);
            $grade = trim((string) ($_POST['grade'] ?? ''));
            $feedback = trim((string) ($_POST['feedback'] ?? ''));
            if (!$submissionId || $grade === '') {
                $error = 'Give a grade or mark first.';
                $view = 'homework';
            } else {
                $uid = (int) $_SESSION['user_id'];
                if (($_SESSION['role'] ?? '') === 'admin') {
                    $stmt = $conn->prepare(
                        'UPDATE assignment_submissions SET grade = ?, feedback = ?, graded_by = ?, graded_at = CURRENT_TIMESTAMP WHERE id = ?'
                    );
                    $stmt->bind_param('ssii', $grade, $feedback, $uid, $submissionId);
                } else {
                    $stmt = $conn->prepare(
                        'UPDATE assignment_submissions sub JOIN assignments a ON a.id = sub.assignment_id
                         SET sub.grade = ?, sub.feedback = ?, sub.graded_by = ?, sub.graded_at = CURRENT_TIMESTAMP
                         WHERE sub.id = ? AND a.created_by = ?'
                    );
                    $stmt->bind_param('ssiii', $grade, $feedback, $uid, $submissionId, $uid);
                }
                $stmt->execute();
                auditLog($conn, $uid, 'homework_graded', 'Submission #' . $submissionId . ' graded ' . $grade);
                $_SESSION['flash'] = 'Grade saved. The student and parent can see it.';
                $back = filter_var($_POST['assignment_id'] ?? null, FILTER_VALIDATE_INT);
                redirectTo('index.php?view=homework' . ($back ? '&assignment=' . $back : ''));
            }
        } elseif ($action === 'make_all_ids' && ($_SESSION['role'] ?? '') === 'admin') {
            /* IDs for everyone: create every missing student + parent login,
               then show printable slips for teachers, students and parents. */
            $resetAll = ($_POST['mode'] ?? '') === 'reset_all';
            $slips = [];
            $createdStudents = 0;
            $createdParents = 0;
            $genPassword = static fn(): string => 'Lumina-' . random_int(100000, 999999);
            $conn->begin_transaction();
            try {
                $students = $conn->query(
                    'SELECT s.id, s.full_name, s.student_code, s.class_name, s.section, s.guardian_name,
                            su.user_id AS student_account,
                            (SELECT ps.user_id FROM parent_students ps WHERE ps.student_id = s.id LIMIT 1) AS parent_account
                     FROM students s LEFT JOIN student_users su ON su.student_id = s.id
                     ORDER BY s.class_name, s.section, s.full_name LIMIT 2000'
                )->fetch_all(MYSQLI_ASSOC);
                foreach ($students as $student) {
                    if (!$student['student_account']) {
                        $password = $genPassword();
                        $email = strtolower((string) $student['student_code']) . '@student.lumina.local';
                        $stmt = $conn->prepare(
                            "INSERT INTO users (name, email, login_id, role, password_hash, must_change_password)
                             VALUES (?, ?, ?, 'student', ?, 1)
                             ON DUPLICATE KEY UPDATE name = VALUES(name)"
                        );
                        $hash = password_hash($password, PASSWORD_DEFAULT);
                        $stmt->bind_param('ssss', $student['full_name'], $email, $student['student_code'], $hash);
                        $stmt->execute();
                        $userId = (int) $conn->insert_id;
                        if (!$userId) {
                            $look = $conn->prepare('SELECT id FROM users WHERE login_id = ? LIMIT 1');
                            $look->bind_param('s', $student['student_code']);
                            $look->execute();
                            $userId = (int) ($look->get_result()->fetch_assoc()['id'] ?? 0);
                        }
                        if ($userId) {
                            $link = $conn->prepare('INSERT IGNORE INTO student_users (user_id, student_id) VALUES (?, ?)');
                            $link->bind_param('ii', $userId, $student['id']);
                            $link->execute();
                            $createdStudents++;
                            $slips[] = ['kind' => 'Student', 'name' => $student['full_name'], 'login_id' => $student['student_code'],
                                        'detail' => $student['class_name'] . ' ' . $student['section'], 'password' => $password];
                        }
                    }
                    if (!$student['parent_account']) {
                        $password = $genPassword();
                        $parentName = $student['guardian_name'] !== '' ? $student['guardian_name'] : 'Parent of ' . $student['full_name'];
                        $email = 'par-' . strtolower((string) $student['student_code']) . '@parent.lumina.local';
                        $stmt = $conn->prepare(
                            "INSERT INTO users (name, email, role, password_hash, must_change_password)
                             VALUES (?, ?, 'parent', ?, 1)
                             ON DUPLICATE KEY UPDATE name = VALUES(name)"
                        );
                        $hash = password_hash($password, PASSWORD_DEFAULT);
                        $stmt->bind_param('sss', $parentName, $email, $hash);
                        $stmt->execute();
                        $parentId = (int) $conn->insert_id;
                        if (!$parentId) {
                            $look = $conn->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
                            $look->bind_param('s', $email);
                            $look->execute();
                            $parentId = (int) ($look->get_result()->fetch_assoc()['id'] ?? 0);
                        }
                        if ($parentId) {
                            $loginId = 'PAR' . str_pad((string) $parentId, 6, '0', STR_PAD_LEFT);
                            $upd = $conn->prepare("UPDATE users SET login_id = ? WHERE id = ? AND (login_id IS NULL OR login_id = '')");
                            $upd->bind_param('si', $loginId, $parentId);
                            $upd->execute();
                            $look = $conn->prepare('SELECT login_id FROM users WHERE id = ? LIMIT 1');
                            $look->bind_param('i', $parentId);
                            $look->execute();
                            $loginId = (string) ($look->get_result()->fetch_assoc()['login_id'] ?? $loginId);
                            $link = $conn->prepare('INSERT IGNORE INTO parent_students (user_id, student_id) VALUES (?, ?)');
                            $link->bind_param('ii', $parentId, $student['id']);
                            $link->execute();
                            $createdParents++;
                            $slips[] = ['kind' => 'Parent', 'name' => $parentName, 'login_id' => $loginId,
                                        'detail' => 'Child: ' . $student['full_name'] . ' (' . $student['student_code'] . ')',
                                        'password' => $password];
                        }
                    }
                }
                if ($resetAll) {
                    /* Fresh temporary password for EVERY teacher, student and parent. */
                    $accounts = $conn->query(
                        "SELECT u.id, u.name, u.login_id, u.role, u.subject,
                                s.class_name, s.section,
                                (SELECT GROUP_CONCAT(st.full_name SEPARATOR ', ') FROM parent_students ps
                                 JOIN students st ON st.id = ps.student_id WHERE ps.user_id = u.id) AS children
                         FROM users u
                         LEFT JOIN student_users su ON su.user_id = u.id
                         LEFT JOIN students s ON s.id = su.student_id
                         WHERE u.role IN ('teacher', 'student', 'parent')
                         ORDER BY FIELD(u.role, 'teacher', 'student', 'parent'), u.name LIMIT 3000"
                    )->fetch_all(MYSQLI_ASSOC);
                    $slips = [];
                    $upd = $conn->prepare('UPDATE users SET password_hash = ?, must_change_password = 1 WHERE id = ?');
                    foreach ($accounts as $account) {
                        $password = $genPassword();
                        $hash = password_hash($password, PASSWORD_DEFAULT);
                        $upd->bind_param('si', $hash, $account['id']);
                        $upd->execute();
                        $detail = $account['role'] === 'teacher'
                            ? ($account['subject'] !== '' ? $account['subject'] : 'Teacher')
                            : ($account['role'] === 'student'
                                ? trim(($account['class_name'] ?? '') . ' ' . ($account['section'] ?? ''))
                                : 'Child: ' . ($account['children'] ?? ''));
                        $slips[] = ['kind' => ucfirst($account['role']), 'name' => $account['name'],
                                    'login_id' => $account['login_id'], 'detail' => $detail, 'password' => $password];
                    }
                } else {
                    /* Add ID-only slips for everyone who already had an account. */
                    $existing = $conn->query(
                        "SELECT 'Teacher' AS kind, name, login_id, subject AS detail FROM users WHERE role = 'teacher'
                         UNION ALL
                         SELECT 'Student', s.full_name, u.login_id, CONCAT(s.class_name, ' ', s.section)
                         FROM users u JOIN student_users su ON su.user_id = u.id JOIN students s ON s.id = su.student_id
                         WHERE u.role = 'student'
                         UNION ALL
                         SELECT 'Parent', u.name, u.login_id, CONCAT('Child: ', GROUP_CONCAT(s.full_name SEPARATOR ', '))
                         FROM users u JOIN parent_students ps ON ps.user_id = u.id JOIN students s ON s.id = ps.student_id
                         WHERE u.role = 'parent' GROUP BY u.id
                         ORDER BY kind, name LIMIT 3000"
                    )->fetch_all(MYSQLI_ASSOC);
                    $haveSlip = [];
                    foreach ($slips as $slip) {
                        $haveSlip[$slip['login_id']] = true;
                    }
                    foreach ($existing as $row) {
                        if (!isset($haveSlip[$row['login_id']])) {
                            $row['password'] = '';
                            $slips[] = $row;
                        }
                    }
                }
                $conn->commit();
            } catch (Throwable $ex) {
                $conn->rollback();
                throw $ex;
            }
            auditLog($conn, (int) $_SESSION['user_id'], $resetAll ? 'all_ids_reset' : 'all_ids_created',
                $createdStudents . ' student ID(s), ' . $createdParents . ' parent ID(s), ' . count($slips) . ' slip(s)');
            $_SESSION['login_slips'] = $slips;
            $_SESSION['flash'] = $resetAll
                ? 'New passwords made for everyone — ' . count($slips) . ' slips below. Print them and give one to each person. Old passwords no longer work.'
                : 'IDs ready for everyone: ' . $createdStudents . ' new student ID(s), ' . $createdParents
                    . ' new parent ID(s). Print the ' . count($slips) . ' slips below and give one to each person.';
            redirectTo('index.php?view=slips');
        } elseif ($action === 'save_monthly_settings' && ($_SESSION['role'] ?? '') === 'admin') {
            $feeAmount = filter_var($_POST['monthly_fee_amount'] ?? null, FILTER_VALIDATE_FLOAT);
            $salaryAmount = filter_var($_POST['default_salary'] ?? null, FILTER_VALIDATE_FLOAT);
            if ($feeAmount !== false && $feeAmount >= 0) {
                cogieSetSetting($conn, 'monthly_fee_amount', (string) $feeAmount);
            }
            if ($salaryAmount !== false && $salaryAmount >= 0) {
                cogieSetSetting($conn, 'default_salary', (string) $salaryAmount);
            }
            if ($feeAmount !== false && $feeAmount > 0) {
                /* Keep this month's unpaid fee slips at the new amount. */
                $title = 'Monthly fee — ' . date('F Y');
                $stmt = $conn->prepare(
                    "UPDATE fee_invoices SET amount = ? WHERE title = ? AND status = 'unpaid'"
                );
                $stmt->bind_param('ds', $feeAmount, $title);
                $stmt->execute();
            }
            if ($salaryAmount !== false && $salaryAmount > 0 && empty($_POST['apply_salary_to_all'])) {
                /* Teachers on the default salary follow the new default. */
                $monthKey = date('Y-m');
                $stmt = $conn->prepare(
                    "UPDATE salary_slips ss JOIN users u ON u.id = ss.teacher_id
                     SET ss.amount = ? WHERE ss.month_key = ? AND ss.status = 'unpaid' AND u.salary <= 0"
                );
                $stmt->bind_param('ds', $salaryAmount, $monthKey);
                $stmt->execute();
            }
            cogieSetSetting($conn, 'monthly_fee_auto', isset($_POST['monthly_fee_auto']) ? '1' : '0');
            cogieSetSetting($conn, 'salary_auto', isset($_POST['salary_auto']) ? '1' : '0');
            if (!empty($_POST['apply_salary_to_all']) && $salaryAmount !== false && $salaryAmount > 0) {
                $stmt = $conn->prepare("UPDATE users SET salary = ? WHERE role = 'teacher'");
                $stmt->bind_param('d', $salaryAmount);
                $stmt->execute();
                /* Refresh this month's unpaid salary slips to the new amount. */
                $monthKey = date('Y-m');
                $stmt = $conn->prepare("UPDATE salary_slips SET amount = ? WHERE month_key = ? AND status = 'unpaid'");
                $stmt->bind_param('ds', $salaryAmount, $monthKey);
                $stmt->execute();
            }
            auditLog($conn, (int) $_SESSION['user_id'], 'monthly_settings_saved', 'Fee/salary auto settings');
            $_SESSION['flash'] = 'Monthly fee and salary settings saved.';
            redirectTo('index.php?view=' . (($_POST['back'] ?? '') === 'teachers' ? 'teachers' : 'fees'));
        } elseif ($action === 'generate_monthly_now' && ($_SESSION['role'] ?? '') === 'admin') {
            require_once __DIR__ . '/seed-demo.php';
            $feesMade = cogieEnsureMonthlyFees($conn, (int) $_SESSION['user_id'], true);
            $salariesMade = cogieEnsureSalarySlips($conn, (int) $_SESSION['user_id'], true);
            $_SESSION['flash'] = 'Monthly slips for ' . date('F Y') . ': ' . $feesMade
                . ' new student fee slip(s), ' . $salariesMade . ' new teacher salary slip(s).';
            redirectTo('index.php?view=' . (($_POST['back'] ?? '') === 'teachers' ? 'teachers' : 'fees'));
        } elseif ($action === 'set_teacher_salary' && ($_SESSION['role'] ?? '') === 'admin') {
            $teacherId = filter_var($_POST['teacher_id'] ?? null, FILTER_VALIDATE_INT);
            $salary = filter_var($_POST['salary'] ?? null, FILTER_VALIDATE_FLOAT);
            if ($teacherId && $salary !== false && $salary >= 0) {
                $stmt = $conn->prepare("UPDATE users SET salary = ? WHERE id = ? AND role = 'teacher'");
                $stmt->bind_param('di', $salary, $teacherId);
                $stmt->execute();
                $monthKey = date('Y-m');
                $stmt = $conn->prepare(
                    "UPDATE salary_slips SET amount = ? WHERE teacher_id = ? AND month_key = ? AND status = 'unpaid'"
                );
                $stmt->bind_param('dis', $salary, $teacherId, $monthKey);
                $stmt->execute();
                $_SESSION['flash'] = 'Teacher salary saved: ' . money((float) $salary) . ' per month.';
            }
            redirectTo('index.php?view=teachers');
        } elseif ($action === 'mark_salary_paid' && ($_SESSION['role'] ?? '') === 'admin') {
            $slipId = filter_var($_POST['slip_id'] ?? null, FILTER_VALIDATE_INT);
            if ($slipId) {
                $stmt = $conn->prepare(
                    "UPDATE salary_slips SET status = IF(status = 'paid', 'unpaid', 'paid'),
                        paid_at = IF(status = 'paid', NULL, CURDATE()) WHERE id = ?"
                );
                $stmt->bind_param('i', $slipId);
                $stmt->execute();
                auditLog($conn, (int) $_SESSION['user_id'], 'salary_slip_toggled', 'Slip #' . $slipId);
            }
            redirectTo('index.php?view=teachers');
        } elseif ($action === 'save_teacher_attendance' && ($_SESSION['role'] ?? '') === 'admin') {
            $view = 'attendance';
            $date = trim((string) ($_POST['attendance_date'] ?? ''));
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            $statuses = is_array($_POST['tstatus'] ?? null) ? $_POST['tstatus'] : [];
            if (!$parsed || $parsed->format('Y-m-d') !== $date || $date > date('Y-m-d')) {
                $error = 'Choose a valid attendance date (today or earlier).';
            } elseif (!$statuses) {
                $error = 'There are no teachers to mark.';
            } else {
                $statement = $conn->prepare(
                    'INSERT INTO teacher_attendance (teacher_id, attendance_date, status, marked_by) VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE status = VALUES(status), marked_by = VALUES(marked_by)'
                );
                $marked = 0;
                $markerId = (int) $_SESSION['user_id'];
                foreach ($statuses as $teacherId => $status) {
                    $teacherId = filter_var($teacherId, FILTER_VALIDATE_INT);
                    if (!$teacherId || !in_array($status, ['present', 'absent', 'late', 'leave'], true)) {
                        continue;
                    }
                    $statement->bind_param('issi', $teacherId, $date, $status, $markerId);
                    try {
                        $statement->execute();
                        $marked++;
                    } catch (mysqli_sql_exception $exception) {
                        if ($exception->getCode() !== 1452) {
                            throw $exception;
                        }
                    }
                }
                auditLog($conn, $markerId, 'teacher_attendance_saved', $marked . ' teacher(s) marked for ' . $date);
                $_SESSION['flash'] = 'Teacher attendance saved for ' . $marked . ' teacher(s) on '
                    . date('F j, Y', strtotime($date)) . '.';
                redirectTo('index.php?view=attendance&who=teachers&att_date=' . urlencode($date));
            }
        } elseif ($action === 'clear_slips' && ($_SESSION['role'] ?? '') === 'admin') {
            unset($_SESSION['login_slips']);
            $_SESSION['flash'] = 'Login slips cleared from this browser session.';
            redirectTo('index.php?view=teachers');
        } else {
            $error = 'That request could not be completed. Please sign in and try again.';
        }
    }

    if (isset($_SESSION['user_id'])) {
        $currentUserId = (int) $_SESSION['user_id'];
        $currentUserStatement = $conn->prepare(
            'SELECT id, name, email, login_id, role, subject, last_login_at, must_change_password, created_at FROM users WHERE id = ? LIMIT 1'
        );
        $currentUserStatement->bind_param('i', $currentUserId);
        $currentUserStatement->execute();
        $currentUser = $currentUserStatement->get_result()->fetch_assoc();

        if (!$currentUser) {
            $_SESSION = [];
            session_regenerate_id(true);
            redirectTo('index.php');
        }

        $_SESSION['user_name'] = $currentUser['name'];
        $_SESSION['user_email'] = $currentUser['email'];
        $_SESSION['login_id'] = $currentUser['login_id'];
        $_SESSION['role'] = $currentUser['role'];
        $_SESSION['must_change_password'] = !empty($currentUser['must_change_password']);
        if (!empty($currentUser['must_change_password']) && $view !== 'account') {
            $view = 'account';
            if ($notice === '') {
                $notice = 'For security, please replace your temporary password.';
            }
        }

        $isAdmin = $currentUser['role'] === 'admin';

        /* Automatic setup (once): 25 teachers + timetable + homework.
           Runs by itself the first time an administrator opens Lumina
           after installing this upgrade — no extra page or click. */
        if ($isAdmin && empty($currentUser['must_change_password']) && is_file(__DIR__ . '/seed-demo.php')) {
            require_once __DIR__ . '/seed-demo.php';
            $seeded = cogieSeedDemoSchool($conn, (int) $currentUser['id']);
            if ($seeded) {
                if ($seeded['teachers_created']) {
                    $_SESSION['login_slips'] = array_map(static fn($t) => [
                        'kind' => 'Teacher', 'name' => $t['name'], 'login_id' => $t['login_id'],
                        'detail' => $t['subject'], 'password' => $t['password'],
                    ], $seeded['teachers_created']);
                }
                $notice = 'Done automatically: ' . count($seeded['teachers_created']) . ' teachers added, '
                    . $seeded['lessons'] . ' timetable lessons created, and '
                    . $seeded['homework_created'] . ' homework assignments given to students. '
                    . 'Teacher passwords are in Login slips — print them there.';
            }
            /* Timetable guarantee: any class with students but no timetable
               gets one automatically (new classes, cleared timetable). */
            $builtLessons = cogieEnsureTimetable($conn, (int) $currentUser['id']);
            if ($builtLessons > 0) {
                $notice = trim($notice . ' Timetable created automatically: ' . $builtLessons
                    . ' lessons (Monday-Saturday, 6 periods a day). Open Timetable to see it.');
            }
            /* Monthly slips: this month's fee slips + salary slips, automatically. */
            $feeSlipsMade = cogieEnsureMonthlyFees($conn, (int) $currentUser['id']);
            $salarySlipsMade = cogieEnsureSalarySlips($conn, (int) $currentUser['id']);
            if ($feeSlipsMade > 0 || $salarySlipsMade > 0) {
                $notice = trim($notice . ' Monthly slips ready for ' . date('F Y') . ': '
                    . $feeSlipsMade . ' student fee slip(s), ' . $salarySlipsMade
                    . ' teacher salary slip(s). Print them from Fees and Teachers.');
            }
        }

        /* Parent/student portal: own-child / own data only */
        $isParent = $currentUser['role'] === 'parent';
        $isStudent = $currentUser['role'] === 'student';
        $isFamily = $isParent || $isStudent;
        if ($isFamily) {
            if (!in_array($view, ['overview', 'timetable', 'homework', 'account'], true)) {
                $view = 'overview';
            }
            $stmt = $conn->prepare($isStudent
                ? 'SELECT s.id, s.student_code, s.full_name, s.class_name, s.section, s.date_of_birth, s.guardian_name
                   FROM student_users su JOIN students s ON s.id = su.student_id
                   WHERE su.user_id = ? ORDER BY s.full_name'
                : 'SELECT s.id, s.student_code, s.full_name, s.class_name, s.section, s.date_of_birth, s.guardian_name
                   FROM parent_students ps JOIN students s ON s.id = ps.student_id
                   WHERE ps.user_id = ? ORDER BY s.full_name');
            $stmt->bind_param('i', $currentUserId);
            $stmt->execute();
            $children = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $childId = filter_var($_GET['child'] ?? null, FILTER_VALIDATE_INT);
            foreach ($children as $child) {
                if ($childId && (int) $child['id'] === $childId) {
                    $selectedChild = $child;
                    break;
                }
            }
            $selectedChild ??= $children[0] ?? null;
            if ($selectedChild) {
                $sid = (int) $selectedChild['id'];
                $stmt = $conn->prepare(
                    'SELECT status, COUNT(*) AS total FROM attendance WHERE student_id = ? GROUP BY status'
                );
                $stmt->bind_param('i', $sid);
                $stmt->execute();
                foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                    $childAttendance[$row['status']] = (int) $row['total'];
                    $childAttendance['total'] += (int) $row['total'];
                }
                if ($childAttendance['total'] > 0) {
                    $attended = $childAttendance['present'] + $childAttendance['late'];
                    $childAttendance['percent'] = (int) round($attended / $childAttendance['total'] * 100);
                }
                $stmt = $conn->prepare(
                    'SELECT attendance_date, status FROM attendance WHERE student_id = ? ORDER BY attendance_date DESC LIMIT 10'
                );
                $stmt->bind_param('i', $sid);
                $stmt->execute();
                $childRecentAttendance = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

                $stmt = $conn->prepare(
                    'SELECT i.title, i.amount, i.due_date, i.status, COALESCE(p.paid, 0) AS paid
                     FROM fee_invoices i
                     LEFT JOIN (SELECT invoice_id, SUM(amount) AS paid FROM fee_payments GROUP BY invoice_id) p ON p.invoice_id = i.id
                     WHERE i.student_id = ? ORDER BY i.due_date DESC LIMIT 20'
                );
                $stmt->bind_param('i', $sid);
                $stmt->execute();
                $childInvoices = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                foreach ($childInvoices as $invoice) {
                    if ($invoice['status'] !== 'waived') {
                        $childFeeBalance += max(0.0, (float) $invoice['amount'] - (float) $invoice['paid']);
                    }
                }

                $stmt = $conn->prepare(
                    'SELECT e.title, e.subject, e.exam_date, e.total_marks, e.pass_percent, r.marks_obtained, r.is_absent
                     FROM exam_results r JOIN exams e ON e.id = r.exam_id
                     WHERE r.student_id = ? ORDER BY e.exam_date DESC LIMIT 20'
                );
                $stmt->bind_param('i', $sid);
                $stmt->execute();
                $childResults = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

                /* Graph data: attendance by month + average marks by subject */
                $stmt = $conn->prepare(
                    "SELECT DATE_FORMAT(attendance_date, '%Y-%m') AS month,
                            SUM(status IN ('present', 'late')) AS attended,
                            COUNT(*) AS total
                     FROM attendance WHERE student_id = ?
                     GROUP BY month ORDER BY month DESC LIMIT 6"
                );
                $stmt->bind_param('i', $sid);
                $stmt->execute();
                $childMonthlyAttendance = array_reverse($stmt->get_result()->fetch_all(MYSQLI_ASSOC));
                $stmt = $conn->prepare(
                    'SELECT e.subject,
                            AVG(r.marks_obtained / e.total_marks * 100) AS average_percent,
                            COUNT(*) AS exams
                     FROM exam_results r JOIN exams e ON e.id = r.exam_id
                     WHERE r.student_id = ? AND r.is_absent = 0 AND e.total_marks > 0
                     GROUP BY e.subject ORDER BY average_percent DESC'
                );
                $stmt->bind_param('i', $sid);
                $stmt->execute();
                $childSubjectAverages = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            }
        }

        $studentCount = (int) $conn->query('SELECT COUNT(*) AS total FROM students')->fetch_assoc()['total'];
        $teacherCount = (int) $conn->query("SELECT COUNT(*) AS total FROM users WHERE role = 'teacher'")->fetch_assoc()['total'];
        $addedThisWeek = (int) $conn->query(
            'SELECT COUNT(*) AS total FROM students WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)'
        )->fetch_assoc()['total'];
        $quality = $conn->query(
            "SELECT SUM(guardian_phone = '') AS no_phone, SUM(date_of_birth IS NULL) AS no_dob FROM students"
        )->fetch_assoc();
        $missingGuardianPhone = (int) ($quality['no_phone'] ?? 0);
        $missingDob = (int) ($quality['no_dob'] ?? 0);
        $contactPercent = $studentCount > 0 ? (int) round((($studentCount - $missingGuardianPhone) / $studentCount) * 100) : 100;

        $classResult = $conn->query(
            'SELECT class_name, section, COUNT(*) AS total FROM students GROUP BY class_name, section ORDER BY total DESC, class_name, section LIMIT 8'
        );
        while ($row = $classResult->fetch_assoc()) {
            $classStats[] = $row;
        }
        $optionResult = $conn->query('SELECT DISTINCT class_name FROM students ORDER BY class_name');
        while ($row = $optionResult->fetch_assoc()) {
            $classOptions[] = $row['class_name'];
        }
        $optionResult = $conn->query('SELECT DISTINCT section FROM students ORDER BY section');
        while ($row = $optionResult->fetch_assoc()) {
            $sectionOptions[] = $row['section'];
        }

        $noticeSql = "SELECT n.id, n.title, n.body, n.audience, n.created_at, u.name AS author_name
                      FROM notices n JOIN users u ON u.id = n.created_by";
        if ($isParent) {
            $noticeSql .= " WHERE n.audience IN ('all', 'parents')";
        } elseif ($isStudent) {
            $noticeSql .= " WHERE n.audience IN ('all', 'students')";
        } elseif (!$isAdmin) {
            $noticeSql .= " WHERE n.audience IN ('all', 'teachers')";
        }
        $noticeResult = $conn->query($noticeSql . ' ORDER BY n.created_at DESC LIMIT 5');
        while ($row = $noticeResult->fetch_assoc()) {
            $notices[] = $row;
        }

        $attResult = $conn->query(
            "SELECT status, COUNT(*) AS total FROM attendance WHERE attendance_date = CURDATE() GROUP BY status"
        );
        while ($row = $attResult->fetch_assoc()) {
            $todayAttendance[$row['status']] = (int) $row['total'];
            $todayAttendance['marked'] += (int) $row['total'];
        }

        /* Student search / filter / sort / pagination (also drives CSV export). */
        $where = [];
        $types = '';
        $values = [];
        $like = static fn(string $v): string => '%' . addcslashes($v, '%_\\') . '%';
        if ($searchQ !== '' && $view === 'students') {
            $where[] = '(s.full_name LIKE ? OR s.student_code LIKE ? OR s.guardian_name LIKE ? OR s.guardian_phone LIKE ?)';
            $types .= 'ssss';
            array_push($values, $like($searchQ), $like($searchQ), $like($searchQ), $like($searchQ));
        }
        if ($filterClass !== '') {
            $where[] = 's.class_name = ?';
            $types .= 's';
            $values[] = $filterClass;
        }
        if ($filterSection !== '') {
            $where[] = 's.section = ?';
            $types .= 's';
            $values[] = $filterSection;
        }
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $orderSql = match ($sort) {
            'oldest' => 's.created_at ASC, s.id ASC',
            'name_asc' => 's.full_name ASC',
            'name_desc' => 's.full_name DESC',
            'class' => 's.class_name ASC, s.section ASC, s.full_name ASC',
            default => 's.created_at DESC, s.id DESC',
        };

        /* CSV export (administrators only) */
        if (($_GET['export'] ?? '') === 'students') {
            if (!$isAdmin) {
                $error = 'Only administrators can export student records.';
            } else {
                $exportStmt = $conn->prepare(
                    'SELECT s.student_code, s.full_name, s.class_name, s.section, s.date_of_birth, s.guardian_name, s.guardian_phone, u.name AS added_by, s.created_at
                     FROM students s JOIN users u ON u.id = s.created_by' . $whereSql . ' ORDER BY ' . $orderSql
                );
                if ($values) {
                    $exportStmt->bind_param($types, ...$values);
                }
                $exportStmt->execute();
                $rows = $exportStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                auditLog($conn, $currentUserId, 'students_exported', count($rows) . ' record(s) exported to CSV');
                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="lumina-students-' . date('Y-m-d') . '.csv"');
                $out = fopen('php://output', 'wb');
                fwrite($out, "\xEF\xBB\xBF"); // Excel-friendly UTF-8 BOM
                fputcsv($out, ['student_code', 'full_name', 'class_name', 'section', 'date_of_birth', 'guardian_name', 'guardian_phone', 'added_by', 'created_at']);
                foreach ($rows as $row) {
                    fputcsv($out, array_map(static fn($v): string => csvSafe((string) ($v ?? '')), $row));
                }
                fclose($out);
                exit;
            }
        }

        $countStmt = $conn->prepare('SELECT COUNT(*) AS total FROM students s' . $whereSql);
        if ($values) {
            $countStmt->bind_param($types, ...$values);
        }
        $countStmt->execute();
        $filteredStudentCount = (int) $countStmt->get_result()->fetch_assoc()['total'];
        $totalPages = max(1, (int) ceil($filteredStudentCount / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $studentStmt = $conn->prepare(
            'SELECT s.id, s.student_code, s.full_name, s.class_name, s.section, s.date_of_birth, s.guardian_name, s.guardian_phone, s.created_by, s.created_at, u.name AS teacher_name
             FROM students s JOIN users u ON u.id = s.created_by' . $whereSql
            . ' ORDER BY ' . $orderSql . ' LIMIT ' . $perPage . ' OFFSET ' . $offset
        );
        if ($values) {
            $studentStmt->bind_param($types, ...$values);
        }
        $studentStmt->execute();
        $students = $studentStmt->get_result()->fetch_all(MYSQLI_ASSOC);

        $recentResult = $conn->query(
            'SELECT s.id, s.student_code, s.full_name, s.class_name, s.section, u.name AS teacher_name
             FROM students s JOIN users u ON u.id = s.created_by ORDER BY s.created_at DESC, s.id DESC LIMIT 5'
        );
        $recentStudents = $recentResult->fetch_all(MYSQLI_ASSOC);

        if ($isAdmin) {
            if ($searchQ !== '' && $view === 'teachers') {
                $teacherStmt = $conn->prepare(
                    "SELECT id, name, email, login_id, subject, salary, created_at, last_login_at FROM users
                     WHERE role = 'teacher' AND (name LIKE ? OR email LIKE ? OR subject LIKE ? OR login_id LIKE ?)
                     ORDER BY name ASC LIMIT 100"
                );
                $term = $like($searchQ);
                $teacherStmt->bind_param('ssss', $term, $term, $term, $term);
                $teacherStmt->execute();
                $teachers = $teacherStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            } else {
                $teachers = $conn->query(
                    "SELECT id, name, email, login_id, subject, salary, created_at, last_login_at FROM users WHERE role = 'teacher' ORDER BY name ASC LIMIT 100"
                )->fetch_all(MYSQLI_ASSOC);
            }
        } elseif (in_array($view, ['teachers', 'activity', 'fees'], true)) {
            $view = 'overview';
        }

        if ($view === 'attendance') {
            $attWhere = [];
            $attTypes = 's';
            $attValues = [$attendanceDate];
            if ($attendanceClass !== '') {
                $attWhere[] = 's.class_name = ?';
                $attTypes .= 's';
                $attValues[] = $attendanceClass;
            }
            if ($attendanceSection !== '') {
                $attWhere[] = 's.section = ?';
                $attTypes .= 's';
                $attValues[] = $attendanceSection;
            }
            $attStmt = $conn->prepare(
                'SELECT s.id, s.student_code, s.full_name, s.class_name, s.section, a.status
                 FROM students s LEFT JOIN attendance a ON a.student_id = s.id AND a.attendance_date = ?'
                . ($attWhere ? ' WHERE ' . implode(' AND ', $attWhere) : '')
                . ' ORDER BY s.class_name, s.section, s.full_name LIMIT 200'
            );
            $attStmt->bind_param($attTypes, ...$attValues);
            $attStmt->execute();
            $attendanceRows = $attStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            foreach ($attendanceRows as $row) {
                if ($row['status'] === null) {
                    $attendanceSummary['unmarked']++;
                } else {
                    $attendanceSummary[$row['status']]++;
                }
            }
        }


        /* Fees summary (dashboard + fees page, administrators) */
        if ($isAdmin) {
            $row = $conn->query(
                "SELECT COALESCE(SUM(amount), 0) AS billed FROM fee_invoices WHERE status <> 'waived'"
            )->fetch_assoc();
            $feeSummary['billed'] = (float) $row['billed'];
            $row = $conn->query('SELECT COALESCE(SUM(amount), 0) AS collected FROM fee_payments')->fetch_assoc();
            $feeSummary['collected'] = (float) $row['collected'];
            $feeSummary['outstanding'] = max(0.0, $feeSummary['billed'] - $feeSummary['collected']);
            $row = $conn->query(
                "SELECT COUNT(*) AS total, COALESCE(SUM(i.amount - COALESCE(p.paid, 0)), 0) AS amount
                 FROM fee_invoices i
                 LEFT JOIN (SELECT invoice_id, SUM(amount) AS paid FROM fee_payments GROUP BY invoice_id) p ON p.invoice_id = i.id
                 WHERE i.status IN ('unpaid', 'partial') AND i.due_date < CURDATE()"
            )->fetch_assoc();
            $feeSummary['overdue_count'] = (int) $row['total'];
            $feeSummary['overdue_amount'] = (float) $row['amount'];
            $row = $conn->query(
                "SELECT COALESCE(SUM(amount), 0) AS total FROM fee_payments
                 WHERE paid_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')"
            )->fetch_assoc();
            $feeSummary['collected_this_month'] = (float) $row['total'];
        }

        $upcomingExams = (int) $conn->query('SELECT COUNT(*) AS total FROM exams WHERE exam_date >= CURDATE()')->fetch_assoc()['total'];
        $nextExam = $conn->query(
            'SELECT title, subject, class_name, section, exam_date FROM exams WHERE exam_date >= CURDATE() ORDER BY exam_date ASC LIMIT 1'
        )->fetch_assoc() ?: null;

        if ($view === 'fees' && $isAdmin) {
            $feeWhere = [];
            $feeTypes = '';
            $feeValues = [];
            if ($searchQ !== '') {
                $feeWhere[] = '(s.full_name LIKE ? OR s.student_code LIKE ? OR i.title LIKE ?)';
                $feeTypes .= 'sss';
                $term = $like($searchQ);
                array_push($feeValues, $term, $term, $term);
            }
            if ($filterClass !== '') {
                $feeWhere[] = 's.class_name = ?';
                $feeTypes .= 's';
                $feeValues[] = $filterClass;
            }
            if ($feeStatusFilter === 'overdue') {
                $feeWhere[] = "i.status IN ('unpaid', 'partial') AND i.due_date < CURDATE()";
            } elseif ($feeStatusFilter !== '') {
                $feeWhere[] = 'i.status = ?';
                $feeTypes .= 's';
                $feeValues[] = $feeStatusFilter;
            }
            $feeStmt = $conn->prepare(
                'SELECT i.id, i.title, i.amount, i.due_date, i.status, i.notes,
                        s.full_name, s.student_code, s.class_name, s.section,
                        COALESCE(p.paid, 0) AS paid
                 FROM fee_invoices i
                 JOIN students s ON s.id = i.student_id
                 LEFT JOIN (SELECT invoice_id, SUM(amount) AS paid FROM fee_payments GROUP BY invoice_id) p ON p.invoice_id = i.id'
                . ($feeWhere ? ' WHERE ' . implode(' AND ', $feeWhere) : '')
                . ' ORDER BY (i.status IN (\'unpaid\', \'partial\')) DESC, i.due_date ASC, s.full_name ASC LIMIT 200'
            );
            if ($feeValues) {
                $feeStmt->bind_param($feeTypes, ...$feeValues);
            }
            $feeStmt->execute();
            $feeInvoices = $feeStmt->get_result()->fetch_all(MYSQLI_ASSOC);

            $recentPayments = $conn->query(
                'SELECT p.id, p.amount, p.method, p.paid_at, p.reference, i.title, s.full_name, s.student_code
                 FROM fee_payments p
                 JOIN fee_invoices i ON i.id = p.invoice_id
                 JOIN students s ON s.id = i.student_id
                 ORDER BY p.created_at DESC, p.id DESC LIMIT 10'
            )->fetch_all(MYSQLI_ASSOC);

            $receiptId = filter_var($_GET['receipt'] ?? null, FILTER_VALIDATE_INT);
            if ($receiptId) {
                $receiptStmt = $conn->prepare(
                    'SELECT p.id, p.amount, p.method, p.paid_at, p.reference,
                            i.id AS invoice_id, i.title, i.amount AS invoice_amount, i.due_date,
                            s.full_name, s.student_code, s.class_name, s.section, s.guardian_name,
                            u.name AS received_by_name
                     FROM fee_payments p
                     JOIN fee_invoices i ON i.id = p.invoice_id
                     JOIN students s ON s.id = i.student_id
                     JOIN users u ON u.id = p.received_by
                     WHERE p.id = ? LIMIT 1'
                );
                $receiptStmt->bind_param('i', $receiptId);
                $receiptStmt->execute();
                $receipt = $receiptStmt->get_result()->fetch_assoc() ?: null;
                if ($receipt) {
                    [, $receiptPaid, $receiptBalance] = refreshInvoiceStatus($conn, (int) $receipt['invoice_id']);
                    $receipt['paid_total'] = $receiptPaid;
                    $receipt['balance'] = $receiptBalance;
                }
            }
        }

        if ($view === 'exams') {
            $exams = $conn->query(
                'SELECT e.*, u.name AS creator_name,
                        COUNT(r.id) AS result_count,
                        AVG(CASE WHEN r.is_absent = 0 THEN r.marks_obtained END) AS average_marks
                 FROM exams e
                 JOIN users u ON u.id = e.created_by
                 LEFT JOIN exam_results r ON r.exam_id = e.id
                 GROUP BY e.id
                 ORDER BY e.exam_date DESC, e.id DESC LIMIT 100'
            )->fetch_all(MYSQLI_ASSOC);

            $examId = filter_var($_GET['exam'] ?? null, FILTER_VALIDATE_INT);
            if ($examId) {
                foreach ($exams as $examRow) {
                    if ((int) $examRow['id'] === $examId) {
                        $selectedExam = $examRow;
                        break;
                    }
                }
            }
            if ($selectedExam) {
                $examStmt = $conn->prepare(
                    'SELECT s.id, s.student_code, s.full_name, s.class_name, s.section,
                            r.marks_obtained, r.is_absent, r.remarks
                     FROM students s
                     LEFT JOIN exam_results r ON r.student_id = s.id AND r.exam_id = ?
                     WHERE s.class_name = ? AND (? = \'\' OR s.section = ?)
                     ORDER BY s.section, s.full_name LIMIT 300'
                );
                $examStmt->bind_param('isss', $selectedExam['id'], $selectedExam['class_name'], $selectedExam['section'], $selectedExam['section']);
                $examStmt->execute();
                $examStudents = $examStmt->get_result()->fetch_all(MYSQLI_ASSOC);

                $entered = array_filter($examStudents, static fn($r) => $r['marks_obtained'] !== null || !empty($r['is_absent']));
                $present = array_filter($entered, static fn($r) => empty($r['is_absent']));
                $marks = array_map(static fn($r) => (float) $r['marks_obtained'], $present);
                $passMark = (float) $selectedExam['total_marks'] * (int) $selectedExam['pass_percent'] / 100;
                $passed = count(array_filter($marks, static fn($m) => $m >= $passMark));
                $examStats = [
                    'students' => count($examStudents),
                    'entered' => count($entered),
                    'absent' => count($entered) - count($present),
                    'average' => $marks ? array_sum($marks) / count($marks) : null,
                    'highest' => $marks ? max($marks) : null,
                    'lowest' => $marks ? min($marks) : null,
                    'passed' => $passed,
                    'pass_percent_actual' => $marks ? (int) round($passed / count($marks) * 100) : null,
                ];
            }

            $reportStudents = $conn->query(
                'SELECT id, student_code, full_name, class_name, section FROM students ORDER BY class_name, section, full_name LIMIT 1000'
            )->fetch_all(MYSQLI_ASSOC);
            $reportId = filter_var($_GET['report_student'] ?? null, FILTER_VALIDATE_INT);
            if ($reportId) {
                $reportStmt = $conn->prepare(
                    'SELECT id, student_code, full_name, class_name, section, guardian_name FROM students WHERE id = ? LIMIT 1'
                );
                $reportStmt->bind_param('i', $reportId);
                $reportStmt->execute();
                $reportStudent = $reportStmt->get_result()->fetch_assoc() ?: null;
                if ($reportStudent) {
                    $resultsStmt = $conn->prepare(
                        'SELECT e.title, e.subject, e.exam_date, e.total_marks, e.pass_percent, r.marks_obtained, r.is_absent
                         FROM exam_results r JOIN exams e ON e.id = r.exam_id
                         WHERE r.student_id = ? ORDER BY e.exam_date DESC, e.subject ASC'
                    );
                    $resultsStmt->bind_param('i', $reportId);
                    $resultsStmt->execute();
                    $reportResults = $resultsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                }
            }
        }

/* Timetable */
        $teacherOptions = $conn->query(
            "SELECT id, name, subject FROM users WHERE role = 'teacher' ORDER BY name LIMIT 200"
        )->fetch_all(MYSQLI_ASSOC);
        if ($currentUser['role'] === 'teacher') {
            $stmt = $conn->prepare(
                'SELECT class_name, section, period_no, subject, start_time, end_time, room
                 FROM timetable_entries WHERE teacher_id = ? AND day_of_week = ?
                 ORDER BY period_no LIMIT 12'
            );
            $todayDow = (int) date('N');
            $stmt->bind_param('ii', $currentUserId, $todayDow);
            $stmt->execute();
            $myLessonsToday = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        }
        if ($view === 'timetable') {
            if ($isFamily && $selectedChild) {
                $timetableClass = $selectedChild['class_name'];
                $timetableSection = $selectedChild['section'];
            } elseif ($timetableClass === '' && $classOptions) {
                $timetableClass = $classOptions[0];
            }
            if ($timetableClass !== '') {
                $stmt = $conn->prepare(
                    'SELECT t.*, u.name AS teacher_name FROM timetable_entries t
                     LEFT JOIN users u ON u.id = t.teacher_id
                     WHERE t.class_name = ? AND t.section = ?
                     ORDER BY t.day_of_week, t.period_no'
                );
                $stmt->bind_param('ss', $timetableClass, $timetableSection);
                $stmt->execute();
                foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $entry) {
                    $timetableEntries[(int) $entry['day_of_week']][(int) $entry['period_no']] = $entry;
                    $timetableMaxPeriod = max($timetableMaxPeriod, (int) $entry['period_no']);
                }
            }
        }

        /* Parent + student accounts list (administrators) */
        if ($view === 'teachers' && $isAdmin) {
            $studentAccounts = $conn->query(
                "SELECT u.id, u.name, u.email, u.login_id, u.last_login_at,
                        s.full_name AS student_name, s.class_name, s.section
                 FROM users u
                 JOIN student_users su ON su.user_id = u.id
                 JOIN students s ON s.id = su.student_id
                 WHERE u.role = 'student'
                 ORDER BY s.class_name, s.section, s.full_name LIMIT 300"
            )->fetch_all(MYSQLI_ASSOC);
            $parentAccounts = $conn->query(
                "SELECT u.id, u.name, u.email, u.login_id, u.last_login_at,
                        GROUP_CONCAT(CONCAT(s.full_name, ' (', s.class_name, ' ', s.section, ')') ORDER BY s.full_name SEPARATOR ', ') AS children
                 FROM users u
                 LEFT JOIN parent_students ps ON ps.user_id = u.id
                 LEFT JOIN students s ON s.id = ps.student_id
                 WHERE u.role = 'parent'
                 GROUP BY u.id ORDER BY u.name LIMIT 200"
            )->fetch_all(MYSQLI_ASSOC);
        }

        /* Dashboard graph data (staff) */
        if (!$isFamily && $view === 'overview') {
            $attendanceTrend = array_reverse($conn->query(
                "SELECT attendance_date,
                        SUM(status IN ('present', 'late')) AS attended,
                        COUNT(*) AS total
                 FROM attendance
                 WHERE attendance_date >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
                 GROUP BY attendance_date ORDER BY attendance_date DESC LIMIT 7"
            )->fetch_all(MYSQLI_ASSOC));
            $subjectPerformance = $conn->query(
                'SELECT e.subject,
                        AVG(r.marks_obtained / e.total_marks * 100) AS average_percent,
                        COUNT(*) AS results
                 FROM exam_results r JOIN exams e ON e.id = r.exam_id
                 WHERE r.is_absent = 0 AND e.total_marks > 0
                 GROUP BY e.subject ORDER BY average_percent DESC LIMIT 8'
            )->fetch_all(MYSQLI_ASSOC);
        }

        /* Homework data */
        if ($view === 'homework') {
            if ($isFamily && $selectedChild) {
                $stmt = $conn->prepare(
                    'SELECT a.*, u.name AS teacher_name,
                            sub.id AS submission_id, sub.answer, sub.submitted_at, sub.grade, sub.feedback
                     FROM assignments a
                     LEFT JOIN users u ON u.id = a.created_by
                     LEFT JOIN assignment_submissions sub ON sub.assignment_id = a.id AND sub.student_id = ?
                     WHERE a.class_name = ? AND (a.section = \'\' OR a.section = ?)
                     ORDER BY a.due_date ASC, a.id DESC LIMIT 100'
                );
                $childIdValue = (int) $selectedChild['id'];
                $stmt->bind_param('iss', $childIdValue, $selectedChild['class_name'], $selectedChild['section']);
                $stmt->execute();
                $assignments = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            } elseif (!$isFamily) {
                $assignments = $conn->query(
                    'SELECT a.*, u.name AS teacher_name,
                            (SELECT COUNT(*) FROM assignment_submissions sub WHERE sub.assignment_id = a.id) AS submissions,
                            (SELECT COUNT(*) FROM students s WHERE s.class_name = a.class_name AND (a.section = \'\' OR s.section = a.section)) AS class_students
                     FROM assignments a LEFT JOIN users u ON u.id = a.created_by
                     ORDER BY a.due_date ASC, a.id DESC LIMIT 100'
                )->fetch_all(MYSQLI_ASSOC);
                $assignmentId = filter_var($_GET['assignment'] ?? null, FILTER_VALIDATE_INT);
                foreach ($assignments as $assignment) {
                    if ($assignmentId && (int) $assignment['id'] === $assignmentId) {
                        $selectedAssignment = $assignment;
                        break;
                    }
                }
                if ($selectedAssignment) {
                    $stmt = $conn->prepare(
                        'SELECT sub.*, s.full_name, s.student_code, s.class_name, s.section
                         FROM assignment_submissions sub JOIN students s ON s.id = sub.student_id
                         WHERE sub.assignment_id = ? ORDER BY s.full_name'
                    );
                    $stmt->bind_param('i', $assignmentId);
                    $stmt->execute();
                    $assignmentSubmissions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
                }
            }
        }

        /* Printable login slips (administrators) */
        if ($view === 'slips') {
            if (!$isAdmin) {
                $view = 'overview';
            } else {
                $loginSlips = $_SESSION['login_slips'] ?? [];
                if (!$loginSlips) {
                    /* ID-only slips for existing student + parent accounts */
                    $rows = $conn->query(
                        "SELECT 'Teacher' AS kind, name, login_id, subject AS detail
                         FROM users WHERE role = 'teacher'
                         UNION ALL
                         SELECT 'Student' AS kind, s.full_name AS name, u.login_id,
                                CONCAT(s.class_name, ' ', s.section) AS detail
                         FROM users u JOIN student_users su ON su.user_id = u.id JOIN students s ON s.id = su.student_id
                         WHERE u.role = 'student'
                         UNION ALL
                         SELECT 'Parent' AS kind, u.name, u.login_id,
                                CONCAT('Child: ', GROUP_CONCAT(s.full_name SEPARATOR ', ')) AS detail
                         FROM users u JOIN parent_students ps ON ps.user_id = u.id JOIN students s ON s.id = ps.student_id
                         WHERE u.role = 'parent' GROUP BY u.id
                         ORDER BY kind, name LIMIT 500"
                    )->fetch_all(MYSQLI_ASSOC);
                    foreach ($rows as $row) {
                        $row['password'] = '';
                        $loginSlips[] = $row;
                    }
                }
            }
        }

        if ($isAdmin && $view === 'overview') {
            $row = $conn->query(
                "SELECT SUM(status IN ('present', 'late')) AS present, SUM(status = 'absent') AS absent, COUNT(*) AS marked
                 FROM teacher_attendance WHERE attendance_date = CURDATE()"
            )->fetch_assoc();
            $teacherAttendanceToday = ['present' => (int) ($row['present'] ?? 0),
                                       'absent' => (int) ($row['absent'] ?? 0),
                                       'marked' => (int) ($row['marked'] ?? 0)];
            $monthKey = date('Y-m');
            $stmt = $conn->prepare(
                "SELECT COUNT(*) AS total, COALESCE(SUM(amount), 0) AS amount
                 FROM salary_slips WHERE month_key = ? AND status = 'unpaid'"
            );
            $stmt->bind_param('s', $monthKey);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $salaryUnpaid = ['count' => (int) $row['total'], 'amount' => (float) $row['amount']];
        }

        /* Monthly settings + slips + teacher attendance (administrators) */
        if ($isAdmin) {
            $monthlyFeeAmount = (float) cogieSetting($conn, 'monthly_fee_amount', '5000');
            $monthlyFeeAuto = cogieSetting($conn, 'monthly_fee_auto', '1') === '1';
            $defaultSalary = (float) cogieSetting($conn, 'default_salary', '30000');
            $salaryAuto = cogieSetting($conn, 'salary_auto', '1') === '1';
        }
        if ($view === 'attendance' && $attendanceWho === 'teachers' && $isAdmin) {
            $stmt = $conn->prepare(
                "SELECT u.id, u.name, u.login_id, u.subject, ta.status
                 FROM users u LEFT JOIN teacher_attendance ta
                   ON ta.teacher_id = u.id AND ta.attendance_date = ?
                 WHERE u.role = 'teacher' ORDER BY u.name LIMIT 300"
            );
            $stmt->bind_param('s', $attendanceDate);
            $stmt->execute();
            $teacherAttendanceRows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            foreach ($teacherAttendanceRows as $row) {
                if ($row['status'] === null) {
                    $teacherAttendanceSummary['unmarked']++;
                } else {
                    $teacherAttendanceSummary[$row['status']]++;
                }
            }
        }
        if ($view === 'teachers' && $isAdmin) {
            $monthKey = $salarySlipMonth !== '' ? $salarySlipMonth : date('Y-m');
            $stmt = $conn->prepare(
                "SELECT ss.id, ss.month_key, ss.amount, ss.status, ss.paid_at,
                        u.name, u.login_id, u.subject,
                        (SELECT COUNT(*) FROM teacher_attendance ta
                         WHERE ta.teacher_id = u.id AND ta.status IN ('present', 'late')
                           AND DATE_FORMAT(ta.attendance_date, '%Y-%m') = ss.month_key) AS days_present,
                        (SELECT COUNT(*) FROM teacher_attendance ta
                         WHERE ta.teacher_id = u.id AND ta.status = 'absent'
                           AND DATE_FORMAT(ta.attendance_date, '%Y-%m') = ss.month_key) AS days_absent
                 FROM salary_slips ss JOIN users u ON u.id = ss.teacher_id
                 WHERE ss.month_key = ? ORDER BY u.name LIMIT 300"
            );
            $stmt->bind_param('s', $monthKey);
            $stmt->execute();
            $salarySlips = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        }
        if ($view === 'fees' && $isAdmin && $feeSlipMonth !== '') {
            $title = 'Monthly fee — ' . date('F Y', strtotime($feeSlipMonth . '-01'));
            $stmt = $conn->prepare(
                'SELECT i.id, i.title, i.amount, i.due_date, i.status,
                        s.full_name, s.student_code, s.class_name, s.section, s.guardian_name,
                        COALESCE(p.paid, 0) AS paid
                 FROM fee_invoices i JOIN students s ON s.id = i.student_id
                 LEFT JOIN (SELECT invoice_id, SUM(amount) AS paid FROM fee_payments GROUP BY invoice_id) p
                   ON p.invoice_id = i.id
                 WHERE i.title = ? ORDER BY s.class_name, s.section, s.full_name LIMIT 1000'
            );
            $stmt->bind_param('s', $title);
            $stmt->execute();
            $monthlyFeeSlips = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        }

        if ($view === 'activity' && $isAdmin) {
            $activity = $conn->query(
                'SELECT a.action, a.details, a.ip_address, a.created_at, u.name AS user_name, u.login_id
                 FROM audit_log a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.created_at DESC, a.id DESC LIMIT 100'
            )->fetch_all(MYSQLI_ASSOC);
        }
    }
} catch (mysqli_sql_exception $exception) {
    error_log('School portal database error: ' . $exception->getMessage());
    $error = 'The database is unavailable. Check db-config.php against your hosting MySQL page and try again.';
}

$isSignedIn = isset($_SESSION['user_id']) && $databaseReady;
$isAdmin = $isSignedIn && ($_SESSION['role'] ?? '') === 'admin';
$needsSetup = $databaseReady && $accountCount === 0;
$nameValue = isset($_POST['name']) && is_string($_POST['name']) ? $_POST['name'] : '';
$emailValue = isset($_POST['email']) && is_string($_POST['email']) ? $_POST['email'] : '';
?>
<!doctype html>
<html lang="en" data-theme="<?= escape($theme) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#09090d">
    <meta name="description" content="Lumina school portal — student records, attendance, teachers, notices and an AI assistant.">
    <title><?= $isSignedIn ? 'School portal' : ($needsSetup ? 'Set up your school' : 'School sign in') ?> — Lumina</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Playfair+Display:wght@500;600&display=swap" rel="stylesheet">
    <link rel="icon" type="image/svg+xml" href="assets/favicon.svg?v=25">
    <link rel="icon" type="image/png" sizes="32x32" href="assets/favicon-32.png?v=25">
    <link rel="icon" type="image/png" sizes="192x192" href="assets/favicon.png?v=25">
    <link rel="apple-touch-icon" href="assets/apple-touch-icon.png?v=25">
    <link rel="stylesheet" href="styles.css?v=25">
    <link rel="stylesheet" href="ai-widget.css?v=25">
    <script src="script.js?v=25" defer></script>
    <script src="ai-widget.js?v=25" defer></script>
</head>
<body class="<?= ($feeSlipMonth !== '' || $salarySlipMonth !== '') ? 'printing-slips' : '' ?>">
<?php if (!$isSignedIn): ?>
    <main class="auth-page">
        <div class="auth-frame">
            <section class="auth-card" aria-label="Lumina school account">
                <aside class="art-panel">
                    <img class="art-image" src="assets/neon-waveform-reflection.jpg?v=25" alt="" fetchpriority="high" onerror="this.remove()">
                    <div class="art-shade"></div>
                    <div class="art-copy">
                        <div class="quote-label"><span></span>LUMINA SCHOOL PORTAL</div>
                        <div class="art-heading">Learn.<br>Grow.<br>Belong.</div>
                        <p>A brighter school day starts with a connected community.</p>
                    </div>
                </aside>
                <section class="auth-panel">
                    <a class="brand" href="index.php" aria-label="Lumina home">
                        <img class="brand-logo" src="assets/logo-icon.svg?v=25" alt="" aria-hidden="true">
                        <span>Lumina</span>
                    </a>
                    <div class="auth-content">
                        <div class="eyebrow"><?= $needsSetup ? 'FIRST-TIME SETUP' : 'SCHOOL PORTAL' ?></div>
                        <h1><?= $needsSetup ? 'Set Up Your School' : ($forgotMode ? 'Forgot password?' : 'Welcome Back') ?></h1>
                        <p class="auth-subtitle">
                            <?= $needsSetup
                                ? 'Create the administrator account to get your school started.'
                                : ($forgotMode
                                    ? 'Password resets are managed by your school administrator.'
                                    : 'Sign in with your teacher login ID or email address.') ?>
                        </p>

                        <?php if ($error !== ''): ?>
                            <div class="form-message error-message" role="alert"><?= escape($error) ?></div>
                        <?php endif; ?>
                        <?php if ($notice !== ''): ?>
                            <div class="form-message success-message" role="status"><?= escape($notice) ?></div>
                        <?php endif; ?>
                        <?php if (!$databaseReady && $error === ''): ?>
                            <div class="form-message error-message" role="alert">The database could not be reached. On InfinityFree, check the four values in db-config.php (host, username, password, database) match your MySQL Databases page, then reload.</div>
                        <?php endif; ?>

                        <?php if ($forgotMode): ?>
                            <div class="reset-help">
                                <p><strong>Teacher account?</strong> Contact your school administrator and share your teacher Login ID. They can set a temporary password from the Teachers section.</p>
                                <p><strong>Administrator account?</strong> Contact the person who manages your school portal to restore access.</p>
                            </div>
                            <a class="primary-button back-to-login" href="index.php">Back to sign in <span aria-hidden="true">→</span></a>
                        <?php else: ?>
                            <form method="post" class="auth-form">
                                <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                <input type="hidden" name="action" value="<?= $needsSetup ? 'setup' : 'login' ?>">

                                <?php if ($needsSetup): ?>
                                    <label class="field-label" for="name">Administrator name</label>
                                    <input class="text-input" id="name" name="name" type="text" autocomplete="name" placeholder="Your name" maxlength="100" value="<?= escape($nameValue) ?>" required>
                                    <label class="field-label" for="email">Email address</label>
                                    <input class="text-input" id="email" name="email" type="email" autocomplete="email" placeholder="you@school.edu" maxlength="254" value="<?= escape($emailValue) ?>" required>
                                <?php else: ?>
                                    <label class="field-label" for="identity">Login ID or email</label>
                                    <input class="text-input" id="identity" name="identity" type="text" autocomplete="username" placeholder="e.g. TCH000002 or you@school.edu" maxlength="254" required>
                                <?php endif; ?>

                                <div class="password-label-row">
                                    <label class="field-label" for="password"><?= $needsSetup ? 'Create password' : 'Password' ?></label>
                                    <?php if (!$needsSetup): ?>
                                        <a class="subtle-link" href="index.php?mode=forgot">Forgot password?</a>
                                    <?php endif; ?>
                                </div>
                                <div class="password-wrap">
                                    <input class="text-input" id="password" name="password" type="password" autocomplete="<?= $needsSetup ? 'new-password' : 'current-password' ?>" placeholder="<?= $needsSetup ? 'At least 8 characters' : 'Enter your password' ?>" <?= $needsSetup ? 'minlength="8"' : '' ?> required>
                                    <button class="password-toggle" type="button" aria-label="Show password" aria-pressed="false" data-password-toggle>
                                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2.5 12s3.4-6 9.5-6 9.5 6 9.5 6-3.4 6-9.5 6-9.5-6-9.5-6Z"/><circle cx="12" cy="12" r="2.5"/></svg>
                                    </button>
                                </div>
                                <?php if (!$needsSetup): ?>
                                    <div class="form-options">
                                        <label class="remember-option"><input type="checkbox" name="remember" value="1"><span class="custom-check"></span>Remember me</label>
                                        <span class="secure-note"><span class="secure-dot"></span>Secure login</span>
                                    </div>
                                <?php else: ?>
                                    <p class="password-hint">Use at least 8 characters. Your administrator login ID will be generated automatically.</p>
                                <?php endif; ?>
                                <button class="primary-button" type="submit" <?= !$databaseReady ? 'disabled' : '' ?>>
                                    <?= $needsSetup ? 'Create administrator' : 'Sign in' ?><span aria-hidden="true">→</span>
                                </button>
                            </form>
                            <p class="auth-footnote"><?= $needsSetup ? 'Teachers can be added securely from the administrator dashboard.' : 'Need access? Ask your school administrator for your teacher login ID.' ?></p>
                        <?php endif; ?>
                    </div>
                    <footer class="form-footer"><span>© <?= date('Y') ?> Lumina</span><span>School portal</span></footer>
                </section>
            </section>
        </div>
    </main>
<?php else: ?>
    <main class="portal-page">
        <div class="portal-shell">
            <aside class="portal-sidebar">
                <img class="sidebar-image" src="assets/neon-waveform-reflection.jpg?v=25" alt="" onerror="this.remove()">
                <div class="sidebar-shade"></div>
                <div class="sidebar-message">
                    <span class="sidebar-kicker">SCHOOL PORTAL</span>
                    <h2>Every student<br>has a story.</h2>
                    <p>Keep your school community connected, one record at a time.</p>
                </div>
                <nav class="portal-nav" aria-label="Main navigation">
                    <a class="nav-link <?= $view === 'overview' ? 'is-active' : '' ?>" href="index.php?view=overview">
                        <span class="nav-icon" aria-hidden="true">⌂</span><span>Overview</span>
                    </a>
                    <?php if (!$isFamily): ?>
                    <a class="nav-link <?= $view === 'students' ? 'is-active' : '' ?>" href="index.php?view=students">
                        <span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3"/><path d="M3.5 19v-1.5a5.5 5.5 0 0 1 11 0V19zM16 5.5a3 3 0 0 1 0 5.8M17 14a4.5 4.5 0 0 1 3.5 4.4V19"/></svg></span><span>Students</span>
                    </a>
                    <?php if ($isAdmin): ?>
                        <a class="nav-link <?= $view === 'teachers' ? 'is-active' : '' ?>" href="index.php?view=teachers">
                            <span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="7" r="4"/><path d="M4.5 21v-2a7.5 7.5 0 0 1 15 0v2M9 14l3 2 3-2"/></svg></span><span>Teachers</span>
                        </a>
                    <?php endif; ?>
                    <a class="nav-link <?= $view === 'attendance' ? 'is-active' : '' ?>" href="index.php?view=attendance">
                        <span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M8 2v4M16 2v4M3 9h18M8.5 15l2.5 2.5 4.5-4.5"/></svg></span><span>Attendance</span>
                    </a>
                    <?php if ($isAdmin): ?>
                        <a class="nav-link <?= $view === 'fees' ? 'is-active' : '' ?>" href="index.php?view=fees">
                            <span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 12h.01M18 12h.01"/></svg></span><span>Fees</span>
                        </a>
                    <?php endif; ?>
                    <a class="nav-link <?= $view === 'exams' ? 'is-active' : '' ?>" href="index.php?view=exams">
                        <span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 2 8l10 5 10-5-10-5Z"/><path d="M6 10.5V16c0 1.5 2.7 3 6 3s6-1.5 6-3v-5.5M22 8v6"/></svg></span><span>Exams</span>
                    </a>
                    <?php if ($isAdmin): ?>
                        <a class="nav-link <?= $view === 'activity' ? 'is-active' : '' ?>" href="index.php?view=activity">
                            <span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12h4l2.5-6 4 12L16 12h5"/></svg></span><span>Activity</span>
                        </a>
                    <?php endif; ?>
                    <?php endif; ?>
                    <a class="nav-link <?= $view === 'homework' ? 'is-active' : '' ?>" href="index.php?view=homework">
                        <span class="nav-icon" aria-hidden="true">✎</span><span>Homework</span>
                    </a>
                    <?php if ($isAdmin): ?>
                    <a class="nav-link <?= $view === 'slips' ? 'is-active' : '' ?>" href="index.php?view=slips">
                        <span class="nav-icon" aria-hidden="true">🖨</span><span>Login slips</span>
                    </a>
                    <?php endif; ?>
                    <a class="nav-link <?= $view === 'timetable' ? 'is-active' : '' ?>" href="index.php?view=timetable">
                        <span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></span><span>Timetable</span>
                    </a>
                    <a class="nav-link <?= $view === 'account' ? 'is-active' : '' ?>" href="index.php?view=account">
                        <span class="nav-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="8" r="4"/><path d="M4 21v-1a8 8 0 0 1 16 0v1"/></svg></span><span>My account</span>
                    </a>
                </nav>
                <div class="sidebar-user">
                    <div class="user-avatar"><?= escape(strtoupper(substr((string) $_SESSION['user_name'], 0, 1))) ?></div>
                    <div class="user-details">
                        <strong><?= escape((string) $_SESSION['user_name']) ?></strong>
                        <span><?= escape((string) $_SESSION['login_id']) ?></span>
                    </div>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                        <button class="signout-button" type="submit" name="action" value="logout" aria-label="Sign out" title="Sign out">↗</button>
                    </form>
                </div>
            </aside>

            <section class="portal-main">
                <header class="portal-header">
                    <div>
                        <span class="header-eyebrow"><?= $isAdmin ? 'ADMINISTRATOR' : ($isParent ? 'PARENT PORTAL' : ($isStudent ? 'STUDENT PORTAL' : 'TEACHER ACCOUNT')) ?></span>
                        <h1><?= match ($view) {
                            'students' => 'Student records',
                            'teachers' => 'Teacher accounts',
                            'attendance' => 'Attendance',
                            'fees' => 'Fees',
                            'exams' => 'Exams & results',
                            'timetable' => 'Timetable',
                            'homework' => 'Homework',
                            'slips' => 'Printable login slips',
                            'activity' => 'Activity log',
                            'account' => 'My account',
                            default => $isParent ? 'My child' : ($isStudent ? 'My progress' : 'School overview'),
                        } ?></h1>
                    </div>
                    <div class="header-meta">
                        <?php if (!$isFamily): ?>
                        <form class="global-search" method="get" action="index.php" role="search">
                            <input type="hidden" name="view" value="students">
                            <input id="global-search" type="search" name="q" placeholder="Search students…  ( / )" aria-label="Search students" value="<?= $view === 'students' ? escape($searchQ) : '' ?>">
                        </form>
                        <?php endif; ?>
                        <button class="icon-button" type="button" id="print-button" aria-label="Print this page" title="Print">⎙</button>
                        <span class="today-date"><?= date('l, F j') ?></span>
                        <span class="role-pill">
                            <?php if ($isAdmin): ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/></svg>Admin
                            <?php elseif ($isParent): ?>Parent
                            <?php elseif ($isStudent): ?>Student
                            <?php else: ?>
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="7" r="4"/><path d="M4.5 21v-2a7.5 7.5 0 0 1 15 0v2M9 14l3 2 3-2"/></svg>Teacher
                            <?php endif; ?>
                        </span>
                    </div>
                </header>

                <div class="portal-content">
                    <?php if ($error !== ''): ?>
                        <div class="form-message error-message portal-message" role="alert"><?= escape($error) ?></div>
                    <?php endif; ?>
                    <?php if ($notice !== ''): ?>
                        <div class="form-message success-message portal-message" role="status"><?= escape($notice) ?></div>
                    <?php endif; ?>

                    <?php if ($view === 'overview' && $isFamily): ?>
                        <section class="view-section overview-view">
                            <div class="welcome-row">
                                <div>
                                    <div class="eyebrow"><?= date('l, F j, Y') ?></div>
                                    <h2>Welcome, <?= escape((string) $_SESSION['user_name']) ?></h2>
                                    <p class="section-subtitle"><?= $isStudent ? 'Your attendance, marks, fees and school notices — with graphs.' : 'Your child\'s attendance, fees, results and school notices — with graphs.' ?></p>
                                </div>
                                <?php if (count($children) > 1): ?>
                                    <form method="get" class="child-picker">
                                        <input type="hidden" name="view" value="overview">
                                        <select name="child" class="form-select" aria-label="Choose child" id="child-picker-select">
                                            <?php foreach ($children as $child): ?>
                                                <option value="<?= (int) $child['id'] ?>" <?= $selectedChild && (int) $selectedChild['id'] === (int) $child['id'] ? 'selected' : '' ?>><?= escape($child['full_name']) ?> — <?= escape($child['class_name']) ?> <?= escape($child['section']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </form>
                                <?php endif; ?>
                            </div>
                            <?php if (!$selectedChild): ?>
                                <div class="empty-state"><strong>No child linked yet</strong><span>Please contact the school office to link your account to your child.</span></div>
                            <?php else: ?>
                                <div class="stats-grid">
                                    <article class="stat-card"><span class="stat-icon student-icon">◎</span><span class="stat-label"><?= $isStudent ? 'Student' : 'Child' ?></span><strong class="stat-name"><?= escape($selectedChild['full_name']) ?></strong><span class="stat-caption"><?= escape($selectedChild['class_name']) ?> · Section <?= escape($selectedChild['section']) ?> · <?= escape($selectedChild['student_code']) ?></span></article>
                                    <article class="stat-card"><span class="stat-icon attendance-icon">✓</span><span class="stat-label">Attendance</span><strong><?= $childAttendance['percent'] === null ? '—' : $childAttendance['percent'] . '%' ?></strong><span class="stat-caption"><?= $childAttendance['present'] ?> present · <?= $childAttendance['absent'] ?> absent · <?= $childAttendance['late'] ?> late</span></article>
                                    <article class="stat-card"><span class="stat-icon login-icon">Rs</span><span class="stat-label">Fees balance</span><strong><?= money($childFeeBalance) ?></strong><span class="stat-caption"><?= $childFeeBalance > 0 ? 'Please pay at the school office' : 'All fees are clear' ?></span></article>
                                    <article class="stat-card"><span class="stat-icon teacher-icon">★</span><span class="stat-label">Latest result</span><strong><?= $childResults ? escape($childResults[0]['subject']) : '—' ?></strong><span class="stat-caption"><?php if ($childResults): $latest = $childResults[0]; ?><?= $latest['is_absent'] ? 'Absent' : rtrim(rtrim(number_format((float) $latest['marks_obtained'], 2), '0'), '.') . ' / ' . rtrim(rtrim(number_format((float) $latest['total_marks'], 2), '0'), '.') ?> · <?= escape($latest['title']) ?><?php else: ?>No results yet<?php endif; ?></span></article>
                                </div>
                                <div class="overview-grid graphs-grid">
                                    <article class="data-card graph-card">
                                        <div class="card-heading"><div><h3>Attendance graph</h3><p>Overall and by month</p></div></div>
                                        <div class="donut-wrap">
                                            <div class="donut" style="--pct: <?= (int) ($childAttendance['percent'] ?? 0) ?>">
                                                <strong><?= $childAttendance['percent'] === null ? '—' : $childAttendance['percent'] . '%' ?></strong>
                                                <span>attended</span>
                                            </div>
                                            <ul class="donut-legend">
                                                <li><i class="dot dot-present"></i>Present <?= $childAttendance['present'] ?></li>
                                                <li><i class="dot dot-absent"></i>Absent <?= $childAttendance['absent'] ?></li>
                                                <li><i class="dot dot-late"></i>Late <?= $childAttendance['late'] ?></li>
                                                <li><i class="dot dot-leave"></i>Leave <?= $childAttendance['leave'] ?></li>
                                            </ul>
                                        </div>
                                        <?php if ($childMonthlyAttendance): ?>
                                            <div class="bar-list">
                                                <?php foreach ($childMonthlyAttendance as $month): $pct = (int) $month['total'] > 0 ? (int) round($month['attended'] / $month['total'] * 100) : 0; ?>
                                                    <div class="bar-row">
                                                        <span><?= escape(date('M Y', strtotime($month['month'] . '-01'))) ?></span>
                                                        <div class="bar-track"><div class="bar-fill bar-green" style="width: <?= $pct ?>%"></div></div>
                                                        <strong><?= $pct ?>%</strong>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </article>
                                    <article class="data-card graph-card">
                                        <div class="card-heading"><div><h3>Marks graph</h3><p>Average percentage by subject</p></div></div>
                                        <?php if ($childSubjectAverages): ?>
                                            <div class="bar-list">
                                                <?php foreach ($childSubjectAverages as $subject): $pct = (int) round((float) $subject['average_percent']); ?>
                                                    <div class="bar-row">
                                                        <span><?= escape($subject['subject']) ?></span>
                                                        <div class="bar-track"><div class="bar-fill <?= $pct >= 70 ? 'bar-green' : ($pct >= 40 ? 'bar-violet' : 'bar-red') ?>" style="width: <?= max(2, min(100, $pct)) ?>%"></div></div>
                                                        <strong><?= $pct ?>% · <?= gradeFor($pct) ?></strong>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                            <p class="insights-foot">Strongest: <strong><?= escape($childSubjectAverages[0]['subject']) ?></strong><?php if (count($childSubjectAverages) > 1): ?> · Needs work: <strong><?= escape($childSubjectAverages[count($childSubjectAverages) - 1]['subject']) ?></strong><?php endif; ?></p>
                                        <?php else: ?>
                                            <div class="empty-state"><strong>No marks yet</strong><span>The marks graph appears after the first exam results.</span></div>
                                        <?php endif; ?>
                                    </article>
                                </div>
                                <div class="overview-grid">
                                    <article class="data-card notice-card">
                                        <div class="card-heading"><div><h3>School notices</h3><p>Announcements for parents</p></div></div>
                                        <?php if ($notices): ?>
                                            <ul class="notice-list">
                                                <?php foreach ($notices as $notice): ?>
                                                    <li><strong><?= escape($notice['title']) ?></strong><p><?= escape($notice['body']) ?></p>
                                                    <small><?= escape($notice['author_name']) ?> · <?= escape(date('M j, Y', strtotime((string) $notice['created_at']))) ?></small></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php else: ?>
                                            <div class="empty-state"><strong>No notices</strong><span>School announcements will appear here.</span></div>
                                        <?php endif; ?>
                                    </article>
                                    <article class="data-card">
                                        <div class="card-heading"><div><h3>Recent attendance</h3><p>Latest school days</p></div><a href="index.php?view=timetable">Timetable <span aria-hidden="true">→</span></a></div>
                                        <?php if ($childRecentAttendance): ?>
                                            <ul class="mini-list attendance-mini">
                                                <?php foreach ($childRecentAttendance as $row): ?>
                                                    <li><?= escape(date('l, M j', strtotime((string) $row['attendance_date']))) ?> — <span class="status-pill status-<?= escape($row['status']) ?>"><?= escape($row['status']) ?></span></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php else: ?>
                                            <div class="empty-state"><strong>No attendance yet</strong><span>Attendance will appear here once marked.</span></div>
                                        <?php endif; ?>
                                    </article>
                                </div>
                                <div class="overview-grid">
                                    <article class="data-card">
                                        <div class="card-heading"><div><h3>Fees</h3><p>Invoices and payments</p></div></div>
                                        <?php if ($childInvoices): ?>
                                            <div class="table-wrap"><table>
                                                <thead><tr><th>Fee</th><th>Amount</th><th>Paid</th><th>Balance</th><th>Due</th><th>Status</th></tr></thead>
                                                <tbody>
                                                <?php foreach ($childInvoices as $invoice): $balance = max(0.0, (float) $invoice['amount'] - (float) $invoice['paid']); ?>
                                                    <tr><td><strong><?= escape($invoice['title']) ?></strong></td><td><?= money((float) $invoice['amount']) ?></td><td><?= money((float) $invoice['paid']) ?></td><td><strong><?= money($balance) ?></strong></td><td><?= escape(date('M j, Y', strtotime((string) $invoice['due_date']))) ?></td>
                                                    <td><span class="status-pill status-<?= $invoice['status'] === 'paid' ? 'present' : ($invoice['status'] === 'partial' ? 'late' : 'leave') ?>"><?= escape($invoice['status']) ?></span></td></tr>
                                                <?php endforeach; ?>
                                                </tbody></table></div>
                                        <?php else: ?>
                                            <div class="empty-state"><strong>No fee invoices</strong><span>Fee invoices will appear here.</span></div>
                                        <?php endif; ?>
                                    </article>
                                    <article class="data-card">
                                        <div class="card-heading"><div><h3>Exam results</h3><p>Marks and grades</p></div></div>
                                        <?php if ($childResults): ?>
                                            <div class="table-wrap"><table>
                                                <thead><tr><th>Exam</th><th>Subject</th><th>Marks</th><th>Grade</th></tr></thead>
                                                <tbody>
                                                <?php foreach ($childResults as $result): $percent = !$result['is_absent'] && (float) $result['total_marks'] > 0 ? (float) $result['marks_obtained'] / (float) $result['total_marks'] * 100 : null; ?>
                                                    <tr><td><strong><?= escape($result['title']) ?></strong><small><?= escape(date('M j, Y', strtotime((string) $result['exam_date']))) ?></small></td><td><?= escape($result['subject']) ?></td>
                                                    <td><?= $result['is_absent'] ? 'Absent' : rtrim(rtrim(number_format((float) $result['marks_obtained'], 2), '0'), '.') . ' / ' . rtrim(rtrim(number_format((float) $result['total_marks'], 2), '0'), '.') ?></td>
                                                    <td><?= $percent === null ? '—' : gradeFor($percent) . ' (' . number_format($percent, 0) . '%)' ?></td></tr>
                                                <?php endforeach; ?>
                                                </tbody></table></div>
                                        <?php else: ?>
                                            <div class="empty-state"><strong>No results yet</strong><span>Exam results will appear here.</span></div>
                                        <?php endif; ?>
                                    </article>
                                </div>
                            <?php endif; ?>
                        </section>
                    <?php elseif ($view === 'overview'): ?>
                        <section class="view-section overview-view">
                            <div class="welcome-row">
                                <div>
                                    <div class="eyebrow"><?= date('l, F j, Y') ?></div>
                                    <h2>Good <?= (int) date('G') < 12 ? 'morning' : ((int) date('G') < 18 ? 'afternoon' : 'evening') ?>, <?= escape((string) $_SESSION['user_name']) ?></h2>
                                    <p class="section-subtitle">Here’s a snapshot of your school community.</p>
                                </div>
                                <a class="small-action" href="index.php?view=students">Add a student <span aria-hidden="true">+</span></a>
                            </div>


                            <div class="stats-grid">
                                <article class="stat-card">
                                    <span class="stat-icon student-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3"/><path d="M3.5 19v-1.5a5.5 5.5 0 0 1 11 0V19zM16 5.5a3 3 0 0 1 0 5.8M17 14a4.5 4.5 0 0 1 3.5 4.4V19"/></svg></span>
                                    <span class="stat-label"><?= $isAdmin ? 'Total students' : 'School students' ?></span>
                                    <strong><?= number_format($studentCount) ?></strong>
                                    <span class="stat-caption"><?= number_format($addedThisWeek) ?> added this week</span>
                                </article>
                                <article class="stat-card">
                                    <span class="stat-icon teacher-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="7" r="4"/><path d="M4.5 21v-2a7.5 7.5 0 0 1 15 0v2M9 14l3 2 3-2"/></svg></span>
                                    <span class="stat-label">Teachers</span>
                                    <strong><?= number_format($teacherCount) ?></strong>
                                    <span class="stat-caption"><?= $isAdmin ? 'Active school accounts' : 'School team' ?></span>
                                </article>
                                <article class="stat-card">
                                    <span class="stat-icon attendance-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M8 2v4M16 2v4M3 9h18M8.5 15l2.5 2.5 4.5-4.5"/></svg></span>
                                    <span class="stat-label">Attendance today</span>
                                    <strong><?= $todayAttendance['marked'] ? number_format($todayAttendance['present'] + $todayAttendance['late']) . ' / ' . number_format($todayAttendance['marked']) : '—' ?></strong>
                                    <span class="stat-caption"><?= $todayAttendance['marked'] ? number_format($todayAttendance['absent']) . ' absent · ' . number_format($todayAttendance['late']) . ' late' : 'Not marked yet' ?></span>
                                </article>
                                <article class="stat-card login-stat">
                                    <span class="stat-icon login-icon">✳</span>
                                    <span class="stat-label">Your login ID</span>
                                    <strong class="login-id-value"><?= escape((string) $_SESSION['login_id']) ?></strong>
                                    <span class="stat-caption"><?= $isAdmin ? 'Administrator' : 'Keep this ID handy' ?></span>
                                </article>
                            </div>

                            <div class="overview-grid">
                                <article class="data-card">
                                    <div class="card-heading">
                                        <div><h3>Recently added students</h3><p>Latest records in your school</p></div>
                                        <a href="index.php?view=students">View all <span aria-hidden="true">→</span></a>
                                    </div>
                                    <?php if ($recentStudents): ?>
                                        <div class="table-wrap compact-table">
                                            <table>
                                                <thead><tr><th>Student</th><th>Class</th><th>Student ID</th></tr></thead>
                                                <tbody>
                                                <?php foreach ($recentStudents as $student): ?>
                                                    <tr>
                                                        <td><strong><?= escape($student['full_name']) ?></strong><small><?= escape($student['teacher_name']) ?></small></td>
                                                        <td><?= escape($student['class_name']) ?> · <?= escape($student['section']) ?></td>
                                                        <td><span class="code-chip"><?= escape((string) $student['student_code']) ?></span></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php else: ?>
                                        <div class="empty-state"><span class="empty-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3"/><path d="M3.5 19v-1.5a5.5 5.5 0 0 1 11 0V19zM16 5.5a3 3 0 0 1 0 5.8M17 14a4.5 4.5 0 0 1 3.5 4.4V19"/></svg></span><strong>No student records yet</strong><span>Add your first student to get started.</span><a href="index.php?view=students">Add a student <span aria-hidden="true">→</span></a></div>
                                    <?php endif; ?>
                                </article>
                                <article class="identity-card">
                                    <div class="identity-orb">✳</div>
                                    <span class="identity-label">YOUR SCHOOL LOGIN</span>
                                    <strong><?= escape((string) $_SESSION['login_id']) ?></strong>
                                    <span class="identity-name"><?= escape((string) $_SESSION['user_name']) ?></span>
                                    <p><?= $isAdmin ? 'Use the Teachers section to create individual teacher accounts.' : 'Use this unique ID the next time you sign in.' ?></p>
                                </article>
                            </div>
                            <div class="quick-grid">
                                <?php if ($isAdmin): ?>
                                    <a class="quick-card" href="index.php?view=fees">
                                        <span class="stat-label">Fees outstanding</span>
                                        <strong><?= money($feeSummary['outstanding']) ?></strong>
                                        <span class="stat-caption"><?= money($feeSummary['collected_this_month']) ?> collected this month<?= $feeSummary['overdue_count'] ? ' · ' . $feeSummary['overdue_count'] . ' overdue' : '' ?></span>
                                    </a>
                                <?php endif; ?>
                                <a class="quick-card" href="index.php?view=exams">
                                    <span class="stat-label">Upcoming exams</span>
                                    <strong><?= number_format($upcomingExams) ?></strong>
                                    <span class="stat-caption"><?= $nextExam ? escape($nextExam['subject']) . ' · ' . escape($nextExam['class_name']) . ' · ' . escape(date('M j', strtotime((string) $nextExam['exam_date']))) : 'No exams scheduled' ?></span>
                                </a>
                                <?php if ($isAdmin): ?>
                                <a class="quick-card" href="index.php?view=attendance&who=teachers">
                                    <span class="stat-label">Teacher attendance today</span>
                                    <strong><?= $teacherAttendanceToday['marked'] ? $teacherAttendanceToday['present'] . ' present' : 'Not marked' ?></strong>
                                    <span class="stat-caption"><?= $teacherAttendanceToday['marked'] ? $teacherAttendanceToday['absent'] . ' absent · ' . $teacherAttendanceToday['marked'] . ' marked' : 'Tap to mark teachers' ?></span>
                                </a>
                                <a class="quick-card" href="index.php?view=teachers">
                                    <span class="stat-label">Salaries to pay — <?= date('F') ?></span>
                                    <strong><?= money($salaryUnpaid['amount']) ?></strong>
                                    <span class="stat-caption"><?= $salaryUnpaid['count'] ?> teacher salary slip(s) unpaid</span>
                                </a>
                                <?php endif; ?>
                                <a class="quick-card" href="index.php?view=attendance">
                                    <span class="stat-label">Mark attendance</span>
                                    <strong><?= $todayAttendance['marked'] ? number_format($todayAttendance['marked']) . ' marked' : 'Not marked' ?></strong>
                                    <span class="stat-caption">For today, <?= date('F j') ?></span>
                                </a>
                            </div>
                            <?php if ($attendanceTrend || $subjectPerformance): ?>
                                <div class="overview-grid graphs-grid">
                                    <article class="data-card graph-card">
                                        <div class="card-heading"><div><h3>Attendance graph</h3><p>Last 7 school days</p></div><a href="index.php?view=attendance">Attendance <span aria-hidden="true">→</span></a></div>
                                        <?php if ($attendanceTrend): ?>
                                            <div class="bar-list">
                                                <?php foreach ($attendanceTrend as $day): $pct = (int) $day['total'] > 0 ? (int) round($day['attended'] / $day['total'] * 100) : 0; ?>
                                                    <div class="bar-row">
                                                        <span><?= escape(date('D, M j', strtotime((string) $day['attendance_date']))) ?></span>
                                                        <div class="bar-track"><div class="bar-fill bar-green" style="width: <?= $pct ?>%"></div></div>
                                                        <strong><?= $pct ?>%</strong>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php else: ?>
                                            <div class="empty-state"><strong>No attendance yet</strong><span>Mark attendance to see the graph.</span></div>
                                        <?php endif; ?>
                                    </article>
                                    <article class="data-card graph-card">
                                        <div class="card-heading"><div><h3>Marks graph</h3><p>Average percentage by subject</p></div><a href="index.php?view=exams">Exams <span aria-hidden="true">→</span></a></div>
                                        <?php if ($subjectPerformance): ?>
                                            <div class="bar-list">
                                                <?php foreach ($subjectPerformance as $subject): $pct = (int) round((float) $subject['average_percent']); ?>
                                                    <div class="bar-row">
                                                        <span><?= escape($subject['subject']) ?></span>
                                                        <div class="bar-track"><div class="bar-fill <?= $pct >= 70 ? 'bar-green' : ($pct >= 40 ? 'bar-violet' : 'bar-red') ?>" style="width: <?= max(2, min(100, $pct)) ?>%"></div></div>
                                                        <strong><?= $pct ?>%</strong>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php else: ?>
                                            <div class="empty-state"><strong>No results yet</strong><span>Enter exam marks to see subject performance.</span></div>
                                        <?php endif; ?>
                                    </article>
                                </div>
                            <?php endif; ?>
                            <div class="insights-grid">
                                <article class="data-card insights-card">
                                    <div class="card-heading"><div><h3>Students by class</h3><p>Largest classes first</p></div><a href="index.php?view=attendance">Attendance <span aria-hidden="true">→</span></a></div>
                                    <?php if ($classStats): ?>
                                        <div class="class-bars">
                                            <?php $maxClass = max(array_map(static fn($r) => (int) $r['total'], $classStats)); ?>
                                            <?php foreach ($classStats as $row): ?>
                                                <div class="class-bar-row">
                                                    <span><?= escape($row['class_name']) ?> · <?= escape($row['section']) ?></span>
                                                    <div class="class-bar"><i style="width: <?= $maxClass ? (int) round(((int) $row['total'] / $maxClass) * 100) : 0 ?>%"></i></div>
                                                    <strong><?= number_format((int) $row['total']) ?></strong>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                        <p class="insights-foot"><?= number_format($addedThisWeek) ?> student(s) added in the last 7 days · guardian phone on <?= $contactPercent ?>% of records<?php if ($missingDob): ?> · <?= number_format($missingDob) ?> missing date of birth<?php endif; ?>.</p>
                                    <?php else: ?>
                                        <div class="empty-state"><strong>No classes yet</strong><span>Class sizes will appear here once students are added.</span></div>
                                    <?php endif; ?>
                                </article>
                                <article class="data-card insights-card">
                                    <div class="card-heading"><div><h3>Notice board</h3><p>Announcements for the school team</p></div></div>
                                    <div class="notice-list">
                                        <?php if ($notices): ?>
                                            <?php foreach ($notices as $notice): ?>
                                                <article class="notice-item">
                                                    <div>
                                                        <strong><?= escape($notice['title']) ?></strong>
                                                        <p><?= nl2br(escape($notice['body'])) ?></p>
                                                        <small><?= escape($notice['author_name']) ?> · <?= escape(date('M j, Y', strtotime((string) $notice['created_at']))) ?><?= $notice['audience'] !== 'all' ? ' · ' . escape($notice['audience']) : '' ?></small>
                                                    </div>
                                                    <?php if ($isAdmin): ?>
                                                        <form method="post" data-confirm="Remove this notice?">
                                                            <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                                            <input type="hidden" name="action" value="delete_notice">
                                                            <input type="hidden" name="notice_id" value="<?= (int) $notice['id'] ?>">
                                                            <button class="delete-button" type="submit" aria-label="Remove notice" title="Remove notice">×</button>
                                                        </form>
                                                    <?php endif; ?>
                                                </article>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <p class="notice-empty">No notices yet.<?= $isAdmin ? ' Publish the first one below.' : '' ?></p>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($isAdmin): ?>
                                        <form method="post" class="notice-form">
                                            <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                            <input type="hidden" name="action" value="create_notice">
                                            <input name="title" maxlength="160" placeholder="Notice title" required>
                                            <textarea name="body" rows="2" maxlength="2000" placeholder="Write the announcement…" required></textarea>
                                            <div class="notice-form-row">
                                                <select name="audience" aria-label="Audience">
                                                    <option value="all">Everyone</option>
                                                    <option value="teachers">Teachers</option>
                                                    <option value="admins">Administrators</option>
                                                    <option value="parents">Parents</option>
                                                    <option value="students">Students</option>
                                                </select>
                                                <button class="primary-button compact-button" type="submit">Publish notice</button>
                                            </div>
                                        </form>
                                    <?php endif; ?>
                                </article>
                            </div>
                        </section>
                    <?php elseif ($view === 'students'): ?>
                        <section class="view-section workspace-view">
                            <div class="view-intro">
                                <div><h2>Student directory</h2><p><?= $isAdmin ? 'Manage student records for your school.' : 'View school students and manage the records you added.' ?></p></div>
                                <span class="count-pill"><?= number_format($filteredStudentCount) ?> shown · <?= number_format($studentCount) ?> total</span>
                            </div>
                            <form class="toolbar" method="get">
                                <input type="hidden" name="view" value="students">
                                <input type="search" name="q" placeholder="Search name, ID, guardian or phone…" value="<?= escape($searchQ) ?>" aria-label="Search students">
                                <select name="class_name" aria-label="Filter by class">
                                    <option value="">All classes</option>
                                    <?php foreach ($classOptions as $option): ?>
                                        <option value="<?= escape($option) ?>" <?= $filterClass === $option ? 'selected' : '' ?>><?= escape($option) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <select name="section" aria-label="Filter by section">
                                    <option value="">All sections</option>
                                    <?php foreach ($sectionOptions as $option): ?>
                                        <option value="<?= escape($option) ?>" <?= $filterSection === $option ? 'selected' : '' ?>>Section <?= escape($option) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <select name="sort" aria-label="Sort students">
                                    <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Newest first</option>
                                    <option value="oldest" <?= $sort === 'oldest' ? 'selected' : '' ?>>Oldest first</option>
                                    <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Name A–Z</option>
                                    <option value="name_desc" <?= $sort === 'name_desc' ? 'selected' : '' ?>>Name Z–A</option>
                                    <option value="class" <?= $sort === 'class' ? 'selected' : '' ?>>By class</option>
                                </select>
                                <button class="secondary-button toolbar-button" type="submit">Apply</button>
                                <?php if ($searchQ !== '' || $filterClass !== '' || $filterSection !== ''): ?>
                                    <a class="toolbar-link" href="index.php?view=students">Clear</a>
                                <?php endif; ?>
                                <?php if ($isAdmin): ?>
                                    <a class="secondary-button toolbar-button toolbar-export" href="index.php?view=students&export=students&q=<?= urlencode($searchQ) ?>&class_name=<?= urlencode($filterClass) ?>&section=<?= urlencode($filterSection) ?>&sort=<?= urlencode($sort) ?>">Export CSV</a>
                                <?php endif; ?>
                            </form>
                            <div class="workspace-grid">
                                <article class="entry-card">
                                    <div class="card-heading entry-heading"><div><h3>Add a student</h3><p>Student ID is assigned automatically.</p></div></div>
                                    <form method="post" class="record-form">
                                        <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                        <input type="hidden" name="action" value="add_student">
                                        <label for="student-name">Full name</label>
                                        <input id="student-name" name="full_name" type="text" maxlength="120" placeholder="Student’s full name" value="<?= escape(isset($_POST['full_name']) && is_string($_POST['full_name']) ? $_POST['full_name'] : '') ?>" required>
                                        <div class="field-pair">
                                            <div><label for="student-class">Class / grade</label><input id="student-class" name="class_name" type="text" maxlength="40" placeholder="e.g. Grade 8" value="<?= escape(isset($_POST['class_name']) && is_string($_POST['class_name']) ? $_POST['class_name'] : '') ?>" required></div>
                                            <div><label for="student-section">Section</label><input id="student-section" name="section" type="text" maxlength="20" placeholder="e.g. A" value="<?= escape(isset($_POST['section']) && is_string($_POST['section']) ? $_POST['section'] : '') ?>" required></div>
                                        </div>
                                        <label for="student-dob">Date of birth <span class="optional">(optional)</span></label>
                                        <input id="student-dob" name="date_of_birth" type="date" value="<?= escape(isset($_POST['date_of_birth']) && is_string($_POST['date_of_birth']) ? $_POST['date_of_birth'] : '') ?>">
                                        <label for="guardian-name">Parent / guardian <span class="optional">(optional)</span></label>
                                        <input id="guardian-name" name="guardian_name" type="text" maxlength="120" placeholder="Guardian’s full name" value="<?= escape(isset($_POST['guardian_name']) && is_string($_POST['guardian_name']) ? $_POST['guardian_name'] : '') ?>">
                                        <label for="guardian-phone">Guardian phone <span class="optional">(optional)</span></label>
                                        <input id="guardian-phone" name="guardian_phone" type="tel" maxlength="30" placeholder="Phone number" value="<?= escape(isset($_POST['guardian_phone']) && is_string($_POST['guardian_phone']) ? $_POST['guardian_phone'] : '') ?>">
                                        <button class="primary-button compact-button" type="submit">Save student <span aria-hidden="true">→</span></button>
                                    </form>
                                    <div class="import-box">
                                        <h4>Bulk import (CSV)</h4>
                                        <p>Header row: <code>full_name,class_name,section,date_of_birth,guardian_name,guardian_phone</code>. Duplicates are skipped. Max 500 rows.</p>
                                        <form method="post" enctype="multipart/form-data" class="import-form">
                                            <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                            <input type="hidden" name="action" value="import_students">
                                            <input type="file" name="csv_file" accept=".csv,text/csv" required aria-label="CSV file">
                                            <button class="secondary-button" type="submit">Import students</button>
                                        </form>
                                    </div>
                                    <?php if ($isAdmin): ?>
                                    <div class="import-box">
                                        <h4>Student logins (whole class)</h4>
                                        <p>Create STU-ID logins for every student who doesn't have one. They set a new password at first sign-in.</p>
                                        <form method="post" class="import-form">
                                            <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                            <input type="hidden" name="action" value="bulk_student_accounts">
                                            <select name="class_name" class="form-select" aria-label="Class for student logins">
                                                <option value="">All classes</option>
                                                <?php foreach ($classOptions as $option): ?><option value="<?= escape($option) ?>"><?= escape($option) ?></option><?php endforeach; ?>
                                            </select>
                                            <input type="password" name="password" minlength="8" placeholder="Temporary password for all" required aria-label="Temporary password">
                                            <button class="secondary-button" type="submit">Create student logins</button>
                                        </form>
                                    </div>
                                    <?php endif; ?>
                                </article>
                                <article class="data-card directory-card">
                                    <div class="card-heading"><div><h3>Student records</h3><p>Page <?= $page ?> of <?= $totalPages ?> · <?= number_format($filteredStudentCount) ?> matching</p></div></div>
                                    <?php if ($students): ?>
                                        <div class="table-wrap directory-table">
                                            <table>
                                                <thead><tr><th>Student</th><th>Class</th><th>Guardian</th><th>ID</th><th></th></tr></thead>
                                                <tbody>
                                                <?php foreach ($students as $student): ?>
                                                    <tr>
                                                        <td><strong><?= escape($student['full_name']) ?></strong><small><?= escape($student['teacher_name']) ?></small></td>
                                                        <td><?= escape($student['class_name']) ?><small>Section <?= escape($student['section']) ?></small></td>
                                                        <td><?= escape($student['guardian_name'] !== '' ? $student['guardian_name'] : '—') ?><small><?= escape($student['guardian_phone']) ?></small></td>
                                                        <td><span class="code-chip"><?= escape((string) $student['student_code']) ?></span></td>
                                                        <td>
                                                            <?php if ($isAdmin || (int) $student['created_by'] === (int) $_SESSION['user_id']): ?>
                                                                <span class="row-actions">
                                                                <?php if ($isAdmin): ?>
                                                                    <button class="edit-button" type="button" title="Parent portal account" aria-label="Parent account for <?= escape($student['full_name']) ?>"
                                                                        data-parent-open data-student-id="<?= (int) $student['id'] ?>" data-student-name="<?= escape($student['full_name']) ?>">⚑</button>
                                                                    <button class="edit-button" type="button" title="Student login" aria-label="Student login for <?= escape($student['full_name']) ?>"
                                                                        data-student-account-open data-student-id="<?= (int) $student['id'] ?>" data-student-name="<?= escape($student['full_name']) ?>">🎓</button>
                                                                <?php endif; ?>
                                                                <button class="edit-button" type="button" title="Edit record" aria-label="Edit <?= escape($student['full_name']) ?>"
                                                                    data-edit-open
                                                                    data-student-id="<?= (int) $student['id'] ?>"
                                                                    data-full-name="<?= escape($student['full_name']) ?>"
                                                                    data-class-name="<?= escape($student['class_name']) ?>"
                                                                    data-section="<?= escape($student['section']) ?>"
                                                                    data-date-of-birth="<?= escape((string) ($student['date_of_birth'] ?? '')) ?>"
                                                                    data-guardian-name="<?= escape($student['guardian_name']) ?>"
                                                                    data-guardian-phone="<?= escape($student['guardian_phone']) ?>">✎</button>
                                                                <form method="post" class="inline-form" data-confirm="Delete this student record?">
                                                                    <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                                                    <input type="hidden" name="action" value="delete_student">
                                                                    <input type="hidden" name="student_id" value="<?= (int) $student['id'] ?>">
                                                                    <button class="delete-button" type="submit" aria-label="Delete <?= escape($student['full_name']) ?>" title="Delete record">×</button>
                                                                </form>
                                                                </span>
                                                            <?php endif; ?>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php else: ?>
                                        <div class="empty-state"><span class="empty-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3"/><path d="M3.5 19v-1.5a5.5 5.5 0 0 1 11 0V19zM16 5.5a3 3 0 0 1 0 5.8M17 14a4.5 4.5 0 0 1 3.5 4.4V19"/></svg></span><strong>No matching students</strong><span>Try a different search, or add a student using the form.</span></div>
                                    <?php endif; ?>
                                    <?php if ($totalPages > 1): ?>
                                        <nav class="pagination" aria-label="Student pages">
                                            <?php $pageQuery = 'index.php?view=students&q=' . urlencode($searchQ) . '&class_name=' . urlencode($filterClass) . '&section=' . urlencode($filterSection) . '&sort=' . urlencode($sort); ?>
                                            <?php if ($page > 1): ?><a href="<?= $pageQuery ?>&page=<?= $page - 1 ?>">← Previous</a><?php endif; ?>
                                            <span>Page <?= $page ?> / <?= $totalPages ?></span>
                                            <?php if ($page < $totalPages): ?><a href="<?= $pageQuery ?>&page=<?= $page + 1 ?>">Next →</a><?php endif; ?>
                                        </nav>
                                    <?php endif; ?>
                                </article>
                            </div>
                            <dialog class="reset-dialog" id="edit-student-dialog" aria-labelledby="edit-student-title">
                                <form method="post" class="reset-dialog-form">
                                    <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                    <input type="hidden" name="action" value="update_student">
                                    <input type="hidden" name="student_id" id="edit-student-id">
                                    <h2 id="edit-student-title">Edit student</h2>
                                    <p>Update this record. The student ID stays the same.</p>
                                    <label for="edit-full-name">Full name</label>
                                    <input id="edit-full-name" name="full_name" maxlength="120" required>
                                    <div class="field-pair">
                                        <div><label for="edit-class-name">Class / grade</label><input id="edit-class-name" name="class_name" maxlength="40" required></div>
                                        <div><label for="edit-section">Section</label><input id="edit-section" name="section" maxlength="20" required></div>
                                    </div>
                                    <label for="edit-dob">Date of birth</label>
                                    <input id="edit-dob" name="date_of_birth" type="date">
                                    <label for="edit-guardian-name">Parent / guardian</label>
                                    <input id="edit-guardian-name" name="guardian_name" maxlength="120">
                                    <label for="edit-guardian-phone">Guardian phone</label>
                                    <input id="edit-guardian-phone" name="guardian_phone" type="tel" maxlength="30">
                                    <div class="dialog-actions">
                                        <button class="secondary-button" type="button" data-edit-close>Cancel</button>
                                        <button class="primary-button" type="submit">Save changes</button>
                                    </div>
                                </form>
                            </dialog>
                            <dialog class="reset-dialog" id="parent-dialog" aria-labelledby="parent-dialog-title">
                                <form method="post" class="reset-dialog-form">
                                    <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                    <input type="hidden" name="action" value="add_parent">
                                    <input type="hidden" name="student_id" id="parent-student-id">
                                    <h2 id="parent-dialog-title">Parent portal account</h2>
                                    <p>Give <strong id="parent-student-name">this student</strong>'s parent view-only access to attendance, fees, results, notices and the timetable. If the email already has a parent account, this child is linked to it.</p>
                                    <label for="parent-name">Parent name <span class="optional">(optional)</span></label>
                                    <input id="parent-name" name="name" maxlength="100" placeholder="Defaults to the guardian name">
                                    <label for="parent-email">Parent email</label>
                                    <input id="parent-email" name="email" type="email" maxlength="254" placeholder="parent@example.com" required>
                                    <label for="parent-password">Temporary password</label>
                                    <input id="parent-password" name="password" type="password" minlength="8" autocomplete="new-password" placeholder="At least 8 characters">
                                    <div class="dialog-actions">
                                        <button class="secondary-button" type="button" data-parent-close>Cancel</button>
                                        <button class="primary-button" type="submit">Create / link account</button>
                                    </div>
                                </form>
                            </dialog>
                            <dialog class="reset-dialog" id="student-account-dialog" aria-labelledby="student-account-title">
                                <form method="post" class="reset-dialog-form">
                                    <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                    <input type="hidden" name="action" value="add_student_account">
                                    <input type="hidden" name="student_id" id="student-account-id">
                                    <h2 id="student-account-title">Student login</h2>
                                    <p><strong id="student-account-name">This student</strong> will sign in with their <strong>STU ID</strong> and see only their own marks, attendance graphs, fees, notices and timetable.</p>
                                    <label for="student-account-email">Student email <span class="optional">(optional)</span></label>
                                    <input id="student-account-email" name="email" type="email" maxlength="254" placeholder="Leave empty if none">
                                    <label for="student-account-password">Temporary password</label>
                                    <input id="student-account-password" name="password" type="password" minlength="8" autocomplete="new-password" placeholder="At least 8 characters" required>
                                    <div class="dialog-actions">
                                        <button class="secondary-button" type="button" data-student-account-close>Cancel</button>
                                        <button class="primary-button" type="submit">Create student login</button>
                                    </div>
                                </form>
                            </dialog>
                        </section>
                    <?php elseif ($view === 'teachers' && $isAdmin): ?>
                        <section class="view-section workspace-view">
                            <div class="view-intro">
                                <div><h2>Teacher directory</h2><p>Create a secure account and unique login ID for each teacher.</p></div>
                                <span class="count-pill"><?= number_format($teacherCount) ?> teachers</span>
                            </div>
                            <form class="toolbar" method="get">
                                <input type="hidden" name="view" value="teachers">
                                <input type="search" name="q" placeholder="Search name, subject, email or login ID…" value="<?= escape($view === 'teachers' ? $searchQ : '') ?>" aria-label="Search teachers">
                                <button class="secondary-button toolbar-button" type="submit">Search</button>
                                <?php if ($searchQ !== ''): ?><a class="toolbar-link" href="index.php?view=teachers">Clear</a><?php endif; ?>
                            </form>
                            <div class="workspace-grid teacher-workspace">
                                <article class="entry-card">
                                    <div class="card-heading entry-heading"><div><h3>Add a teacher</h3><p>A unique login ID is generated automatically.</p></div></div>
                                    <form method="post" class="record-form">
                                        <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                        <input type="hidden" name="action" value="add_teacher">
                                        <label for="teacher-name">Full name</label>
                                        <input id="teacher-name" name="name" type="text" maxlength="100" placeholder="Teacher’s full name" value="<?= escape($nameValue) ?>" required>
                                        <label for="teacher-email">Email address</label>
                                        <input id="teacher-email" name="email" type="email" maxlength="254" placeholder="teacher@school.edu" value="<?= escape($emailValue) ?>" required>
                                        <label for="teacher-subject">Subject / department <span class="optional">(optional)</span></label>
                                        <input id="teacher-subject" name="subject" type="text" maxlength="120" placeholder="e.g. Mathematics">
                                        <label for="teacher-password">Initial password</label>
                                        <input id="teacher-password" name="password" type="password" minlength="8" placeholder="At least 8 characters" required>
                                        <p class="password-hint">Share the login ID and initial password securely. The teacher must change it at first sign-in.</p>
                                        <button class="primary-button compact-button" type="submit">Create teacher account <span aria-hidden="true">→</span></button>
                                    </form>
                                </article>
                                <article class="data-card directory-card">
                                    <div class="card-heading"><div><h3>Teacher accounts</h3><p>Each teacher has a separate sign-in ID.</p></div></div>
                                    <?php if ($teachers): ?>
                                        <div class="table-wrap directory-table">
                                            <table>
                                                <thead><tr><th>Teacher</th><th>Subject</th><th>Login ID</th><th>Monthly salary</th><th>Last sign-in</th><th>Access</th></tr></thead>
                                                <tbody>
                                                <?php foreach ($teachers as $teacher): ?>
                                                    <tr>
                                                        <td><strong><?= escape($teacher['name']) ?></strong><small>Teacher</small></td>
                                                        <td><?= escape($teacher['subject'] !== '' ? $teacher['subject'] : '—') ?></td>
                                                        <td><span class="code-chip"><?= escape((string) $teacher['login_id']) ?></span></td>
                                                        <td>
                                                            <form method="post" class="inline-form salary-inline">
                                                                <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                                                <input type="hidden" name="action" value="set_teacher_salary">
                                                                <input type="hidden" name="teacher_id" value="<?= (int) $teacher['id'] ?>">
                                                                <input type="number" name="salary" min="0" step="0.01" value="<?= escape(number_format((float) ($teacher['salary'] ?? 0), 2, '.', '')) ?>" class="salary-input" aria-label="Salary for <?= escape($teacher['name']) ?>">
                                                                <button class="secondary-button toolbar-button" type="submit">Save</button>
                                                            </form>
                                                            <small><?= escape($teacher['email']) ?></small>
                                                        </td>
                                                        <td><?= $teacher['last_login_at'] ? escape(date('M j, Y', strtotime((string) $teacher['last_login_at']))) : 'Never' ?></td>
                                                        <td><button class="reset-trigger" type="button" data-reset-open data-teacher-id="<?= (int) $teacher['id'] ?>" data-teacher-name="<?= escape($teacher['name']) ?>">Reset password</button></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php else: ?>
                                        <div class="empty-state"><span class="empty-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="7" r="4"/><path d="M4.5 21v-2a7.5 7.5 0 0 1 15 0v2M9 14l3 2 3-2"/></svg></span><strong>No teacher accounts yet</strong><span>Create your first teacher account to share access.</span></div>
                                    <?php endif; ?>
                                </article>
                            </div>
                            <article class="data-card directory-card parent-accounts salary-card">
                                <div class="card-heading"><div><h3>Teacher salary slips — <?= escape(date('F Y', strtotime(($salarySlipMonth !== '' ? $salarySlipMonth : date('Y-m')) . '-01'))) ?></h3><p>Made automatically every month. Print them and mark paid when you give the salary.</p></div></div>
                                <div class="card-pad">
                                    <form method="post" class="record-form no-print">
                                        <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                        <input type="hidden" name="action" value="save_monthly_settings">
                                        <input type="hidden" name="back" value="teachers">
                                        <div class="field-pair">
                                            <div><label for="default-salary">Default monthly salary (Rs)</label>
                                            <input id="default-salary" name="default_salary" type="number" min="0" step="0.01" value="<?= escape(number_format($defaultSalary, 2, '.', '')) ?>"></div>
                                            <div><label for="monthly-fee-teachers">Monthly student fee (Rs)</label>
                                            <input id="monthly-fee-teachers" name="monthly_fee_amount" type="number" min="0" step="0.01" value="<?= escape(number_format($monthlyFeeAmount, 2, '.', '')) ?>"></div>
                                        </div>
                                        <label class="check-row"><input type="checkbox" name="salary_auto" value="1" <?= $salaryAuto ? 'checked' : '' ?>> Auto-make salary slips every month</label>
                                        <label class="check-row"><input type="checkbox" name="monthly_fee_auto" value="1" <?= $monthlyFeeAuto ? 'checked' : '' ?>> Auto-make student fee slips every month</label>
                                        <label class="check-row"><input type="checkbox" name="apply_salary_to_all" value="1"> Set this salary for ALL teachers</label>
                                        <div class="row-actions action-row">
                                            <button class="primary-button compact-button" type="submit">Save salary settings</button>
                                        </div>
                                    </form>
                                    <div class="row-actions no-print action-row action-row-margin">
                                        <form method="post" class="inline-form">
                                            <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                            <input type="hidden" name="action" value="generate_monthly_now">
                                            <input type="hidden" name="back" value="teachers">
                                            <button class="secondary-button" type="submit">Make this month's slips now</button>
                                        </form>
                                        <a class="secondary-button" href="index.php?view=teachers&salary_slips=<?= date('Y-m') ?>">Print salary slips</a>
                                        <a class="secondary-button" href="index.php?view=attendance&who=teachers">Teacher attendance</a>
                                    </div>
                                    <?php if ($salarySlips): ?>
                                    <div class="table-wrap directory-table no-print">
                                        <table>
                                            <thead><tr><th>Teacher</th><th>Subject</th><th>Salary</th><th>Days present</th><th>Days absent</th><th>Status</th><th></th></tr></thead>
                                            <tbody>
                                            <?php foreach ($salarySlips as $slip): ?>
                                                <tr>
                                                    <td><strong><?= escape($slip['name']) ?></strong><small><?= escape((string) $slip['login_id']) ?></small></td>
                                                    <td><?= escape($slip['subject'] !== '' ? $slip['subject'] : '—') ?></td>
                                                    <td><strong><?= money((float) $slip['amount']) ?></strong></td>
                                                    <td><?= (int) $slip['days_present'] ?></td>
                                                    <td><?= (int) $slip['days_absent'] ?></td>
                                                    <td><span class="status-pill status-<?= $slip['status'] === 'paid' ? 'present' : 'leave' ?>"><?= escape(ucfirst($slip['status'])) ?><?= $slip['paid_at'] ? ' · ' . escape(date('M j', strtotime((string) $slip['paid_at']))) : '' ?></span></td>
                                                    <td>
                                                        <form method="post" class="inline-form">
                                                            <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                                            <input type="hidden" name="action" value="mark_salary_paid">
                                                            <input type="hidden" name="slip_id" value="<?= (int) $slip['id'] ?>">
                                                            <button class="secondary-button toolbar-button" type="submit"><?= $slip['status'] === 'paid' ? 'Mark unpaid' : 'Mark paid' ?></button>
                                                        </form>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                    <?php if ($salarySlipMonth !== ''): ?>
                                    <div class="no-print print-bar">
                                        <button class="primary-button compact-button" type="button" data-print>🖨 Print all salary slips</button>
                                        <a class="toolbar-link" href="index.php?view=teachers">Back to teachers</a>
                                    </div>
                                    <div class="slips-grid">
                                        <?php foreach ($salarySlips as $slip): ?>
                                            <article class="login-slip">
                                                <div class="slip-brand"><img class="slip-logo" src="assets/logo-icon.svg?v=25" alt=""> Lumina <small>SCHOOL</small></div>
                                                <h3>Salary slip — <?= escape(date('F Y', strtotime($slip['month_key'] . '-01'))) ?></h3>
                                                <dl>
                                                    <div><dt>Teacher</dt><dd><?= escape($slip['name']) ?> (<?= escape((string) $slip['login_id']) ?>)</dd></div>
                                                    <div><dt>Subject</dt><dd><?= escape($slip['subject'] !== '' ? $slip['subject'] : '—') ?></dd></div>
                                                    <div><dt>Days present</dt><dd><?= (int) $slip['days_present'] ?></dd></div>
                                                    <div><dt>Days absent</dt><dd><?= (int) $slip['days_absent'] ?></dd></div>
                                                    <div><dt>Salary amount</dt><dd class="slip-id"><?= money((float) $slip['amount']) ?></dd></div>
                                                    <div><dt>Status</dt><dd><?= escape(ucfirst($slip['status'])) ?><?= $slip['paid_at'] ? ' on ' . escape(date('F j, Y', strtotime((string) $slip['paid_at']))) : '' ?></dd></div>
                                                </dl>
                                                <p>Teacher signature: ____________________</p>
                                            </article>
                                        <?php endforeach; ?>
                                    </div>
                                    <?php endif; ?>
                                    <?php else: ?>
                                    <div class="empty-state"><strong>No salary slips yet</strong><span>Click “Make this month's slips now”.</span></div>
                                    <?php endif; ?>
                                </div>
                            </article>
                                                        <article class="data-card directory-card parent-accounts">
                                <div class="card-heading"><div><h3>Student logins</h3><p><?= number_format(count($studentAccounts)) ?> students · they sign in with their STU ID</p></div></div>
                                <?php if ($studentAccounts): ?>
                                    <div class="table-wrap directory-table">
                                        <table>
                                            <thead><tr><th>Student</th><th>Login ID</th><th>Class</th><th>Last sign-in</th><th></th></tr></thead>
                                            <tbody>
                                            <?php foreach ($studentAccounts as $account): ?>
                                                <tr>
                                                    <td><strong><?= escape($account['student_name']) ?></strong><small><?= escape($account['email']) ?></small></td>
                                                    <td><span class="code-chip"><?= escape((string) $account['login_id']) ?></span></td>
                                                    <td><?= escape($account['class_name']) ?> · <?= escape($account['section']) ?></td>
                                                    <td><?= $account['last_login_at'] ? escape(date('M j, Y g:i A', strtotime((string) $account['last_login_at']))) : 'Never' ?></td>
                                                    <td><span class="row-actions">
                                                        <button class="reset-trigger" type="button" data-reset-open data-teacher-id="<?= (int) $account['id'] ?>" data-teacher-name="<?= escape($account['student_name']) ?>">Reset password</button>
                                                        <form method="post" class="inline-form" data-confirm="Delete this student login? The student record stays.">
                                                            <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                                            <input type="hidden" name="action" value="delete_student_account">
                                                            <input type="hidden" name="account_id" value="<?= (int) $account['id'] ?>">
                                                            <button class="delete-button" type="submit" title="Delete student login" aria-label="Delete student login">×</button>
                                                        </form>
                                                    </span></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php else: ?>
                                    <div class="empty-state"><strong>No student logins yet</strong><span>Use the 🎓 button on a student's row, or create logins for a whole class in Students.</span></div>
                                <?php endif; ?>
                            </article>
                            <article class="data-card directory-card parent-accounts">
                                <div class="card-heading"><div><h3>Parent portal accounts</h3><p><?= number_format(count($parentAccounts)) ?> parents · create from a student's row in Students</p></div></div>
                                <?php if ($parentAccounts): ?>
                                    <div class="table-wrap directory-table">
                                        <table>
                                            <thead><tr><th>Parent</th><th>Login ID</th><th>Children</th><th>Last sign-in</th><th></th></tr></thead>
                                            <tbody>
                                            <?php foreach ($parentAccounts as $parent): ?>
                                                <tr>
                                                    <td><strong><?= escape($parent['name']) ?></strong><small><?= escape($parent['email']) ?></small></td>
                                                    <td><span class="code-chip"><?= escape((string) $parent['login_id']) ?></span></td>
                                                    <td><?= escape($parent['children'] ?? '—') ?></td>
                                                    <td><?= $parent['last_login_at'] ? escape(date('M j, Y g:i A', strtotime((string) $parent['last_login_at']))) : 'Never' ?></td>
                                                    <td><span class="row-actions">
                                                        <button class="reset-trigger" type="button" data-reset-open data-teacher-id="<?= (int) $parent['id'] ?>" data-teacher-name="<?= escape($parent['name']) ?>">Reset password</button>
                                                        <form method="post" class="inline-form" data-confirm="Delete this parent account?">
                                                            <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                                            <input type="hidden" name="action" value="delete_parent">
                                                            <input type="hidden" name="parent_id" value="<?= (int) $parent['id'] ?>">
                                                            <button class="delete-button" type="submit" title="Delete parent account" aria-label="Delete parent account">×</button>
                                                        </form>
                                                    </span></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php else: ?>
                                    <div class="empty-state"><strong>No parent accounts yet</strong><span>Open Students and use the parent button on a student's row.</span></div>
                                <?php endif; ?>
                            </article>
                            <dialog class="reset-dialog" id="reset-dialog" aria-labelledby="reset-dialog-title">
                                <form method="post" class="reset-dialog-form">
                                    <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                    <input type="hidden" name="action" value="reset_teacher_password">
                                    <input type="hidden" name="teacher_id" id="reset-teacher-id">
                                    <h2 id="reset-dialog-title">Reset teacher password</h2>
                                    <p>Set a temporary password for <strong id="reset-teacher-name">this teacher</strong>.</p>
                                    <label for="new-password">Temporary password</label>
                                    <input id="new-password" name="new_password" type="password" minlength="8" autocomplete="new-password" placeholder="At least 8 characters" required>
                                    <div class="dialog-actions">
                                        <button class="secondary-button" type="button" data-reset-close>Cancel</button>
                                        <button class="primary-button" type="submit">Save password</button>
                                    </div>
                                </form>
                            </dialog>
                        </section>
                    <?php elseif ($view === 'attendance'): ?>
                        <section class="view-section workspace-view">
                            <div class="view-intro">
                                <div><h2>Daily attendance</h2><p>Mark present, absent, late or on leave. Saving again updates the same day.</p></div>
                                <span class="count-pill"><?= $attendanceWho === 'teachers' ? number_format(count($teacherAttendanceRows)) . ' teachers' : number_format(count($attendanceRows)) . ' students' ?></span>
                            </div>
                            <?php if ($isAdmin): ?>
                            <div class="row-actions no-print action-row action-row-bottom">
                                <a class="<?= $attendanceWho === 'students' ? 'primary-button compact-button' : 'secondary-button' ?>" href="index.php?view=attendance&who=students&att_date=<?= escape($attendanceDate) ?>">Students</a>
                                <a class="<?= $attendanceWho === 'teachers' ? 'primary-button compact-button' : 'secondary-button' ?>" href="index.php?view=attendance&who=teachers&att_date=<?= escape($attendanceDate) ?>">Teachers</a>
                            </div>
                            <?php endif; ?>
                            <?php if ($attendanceWho === 'teachers' && $isAdmin): ?>
                            <form class="toolbar" method="get">
                                <input type="hidden" name="view" value="attendance">
                                <input type="hidden" name="who" value="teachers">
                                <input type="date" name="att_date" value="<?= escape($attendanceDate) ?>" max="<?= date('Y-m-d') ?>" aria-label="Attendance date">
                                <button class="secondary-button toolbar-button" type="submit">Load</button>
                                <span class="attendance-summary">
                                    <span class="status-pill status-present"><?= $teacherAttendanceSummary['present'] ?> present</span>
                                    <span class="status-pill status-absent"><?= $teacherAttendanceSummary['absent'] ?> absent</span>
                                    <span class="status-pill status-late"><?= $teacherAttendanceSummary['late'] ?> late</span>
                                    <span class="status-pill status-leave"><?= $teacherAttendanceSummary['leave'] ?> leave</span>
                                    <span class="status-pill"><?= $teacherAttendanceSummary['unmarked'] ?> unmarked</span>
                                </span>
                            </form>
                            <article class="data-card directory-card attendance-card">
                                <?php if ($teacherAttendanceRows): ?>
                                    <form method="post">
                                        <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                        <input type="hidden" name="action" value="save_teacher_attendance">
                                        <input type="hidden" name="attendance_date" value="<?= escape($attendanceDate) ?>">
                                        <div class="card-heading">
                                            <div><h3>Teacher attendance — <?= escape(date('l, F j, Y', strtotime($attendanceDate))) ?></h3><p>Mark every teacher, then save.</p></div>
                                            <button class="primary-button compact-button attendance-save" type="submit">Save teacher attendance</button>
                                        </div>
                                        <div class="table-wrap directory-table">
                                            <table>
                                                <thead><tr><th>Teacher</th><th>Subject</th><th>ID</th><th>Status</th></tr></thead>
                                                <tbody>
                                                <?php foreach ($teacherAttendanceRows as $row): ?>
                                                    <tr>
                                                        <td><strong><?= escape($row['name']) ?></strong></td>
                                                        <td><?= escape($row['subject'] !== '' ? $row['subject'] : '—') ?></td>
                                                        <td><span class="code-chip"><?= escape((string) $row['login_id']) ?></span></td>
                                                        <td>
                                                            <select class="status-select" name="tstatus[<?= (int) $row['id'] ?>]" aria-label="Status for <?= escape($row['name']) ?>">
                                                                <?php foreach (['present' => 'Present', 'absent' => 'Absent', 'late' => 'Late', 'leave' => 'Leave'] as $value => $label): ?>
                                                                    <option value="<?= $value ?>" <?= ($row['status'] ?? 'present') === $value ? 'selected' : '' ?>><?= $label ?></option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </form>
                                <?php else: ?>
                                    <div class="empty-state"><strong>No teachers yet</strong><span>Add teachers first.</span></div>
                                <?php endif; ?>
                            </article>
                            <?php else: ?>
                            <form class="toolbar" method="get">
                                <input type="hidden" name="view" value="attendance">
                                <input type="date" name="att_date" value="<?= escape($attendanceDate) ?>" max="<?= date('Y-m-d') ?>" aria-label="Attendance date">
                                <select name="att_class" aria-label="Filter by class">
                                    <option value="">All classes</option>
                                    <?php foreach ($classOptions as $option): ?>
                                        <option value="<?= escape($option) ?>" <?= $attendanceClass === $option ? 'selected' : '' ?>><?= escape($option) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <select name="att_section" aria-label="Filter by section">
                                    <option value="">All sections</option>
                                    <?php foreach ($sectionOptions as $option): ?>
                                        <option value="<?= escape($option) ?>" <?= $attendanceSection === $option ? 'selected' : '' ?>>Section <?= escape($option) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <button class="secondary-button toolbar-button" type="submit">Load</button>
                                <span class="attendance-summary">
                                    <span class="status-pill status-present"><?= $attendanceSummary['present'] ?> present</span>
                                    <span class="status-pill status-absent"><?= $attendanceSummary['absent'] ?> absent</span>
                                    <span class="status-pill status-late"><?= $attendanceSummary['late'] ?> late</span>
                                    <span class="status-pill status-leave"><?= $attendanceSummary['leave'] ?> leave</span>
                                    <span class="status-pill"><?= $attendanceSummary['unmarked'] ?> unmarked</span>
                                </span>
                            </form>
                            <article class="data-card directory-card attendance-card">
                                <?php if ($attendanceRows): ?>
                                    <form method="post">
                                        <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                        <input type="hidden" name="action" value="save_attendance">
                                        <input type="hidden" name="attendance_date" value="<?= escape($attendanceDate) ?>">
                                        <input type="hidden" name="att_class" value="<?= escape($attendanceClass) ?>">
                                        <input type="hidden" name="att_section" value="<?= escape($attendanceSection) ?>">
                                        <div class="card-heading">
                                            <div><h3><?= escape(date('l, F j, Y', strtotime($attendanceDate))) ?></h3><p>Tip: ask the AI “mark Grade 8 A present, Sara absent”.</p></div>
                                            <span class="row-actions">
                                                <button class="secondary-button toolbar-button" type="button" id="mark-all-present">Mark all present</button>
                                                <button class="primary-button compact-button attendance-save" type="submit">Save attendance</button>
                                            </span>
                                        </div>
                                        <div class="table-wrap directory-table">
                                            <table>
                                                <thead><tr><th>Student</th><th>Class</th><th>ID</th><th>Status</th></tr></thead>
                                                <tbody>
                                                <?php foreach ($attendanceRows as $row): ?>
                                                    <tr>
                                                        <td><strong><?= escape($row['full_name']) ?></strong></td>
                                                        <td><?= escape($row['class_name']) ?> · <?= escape($row['section']) ?></td>
                                                        <td><span class="code-chip"><?= escape((string) $row['student_code']) ?></span></td>
                                                        <td>
                                                            <select class="status-select" name="status[<?= (int) $row['id'] ?>]" aria-label="Status for <?= escape($row['full_name']) ?>">
                                                                <?php foreach (['present' => 'Present', 'absent' => 'Absent', 'late' => 'Late', 'leave' => 'Leave'] as $value => $label): ?>
                                                                    <option value="<?= $value ?>" <?= ($row['status'] ?? 'present') === $value ? 'selected' : '' ?>><?= $label ?></option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </form>
                                <?php else: ?>
                                    <div class="empty-state"><strong>No students found</strong><span>Add students first, or choose a different class.</span><a href="index.php?view=students">Go to students <span aria-hidden="true">→</span></a></div>
                                <?php endif; ?>
                            </article>
                            <?php endif; ?>
                        </section>
                    <?php elseif ($view === 'fees' && $isAdmin): ?>
                        <section class="view-section workspace-view">
                            <div class="view-intro">
                                <div><h2>Fee management</h2><p>Create invoices for a class, record payments, print receipts.</p></div>
                                <span class="count-pill"><?= money($feeSummary['outstanding']) ?> outstanding</span>
                            </div>
                            <div class="stats-grid fee-stats">
                                <article class="stat-card"><span class="stat-icon attendance-icon">Rs</span><span class="stat-label">Total billed</span><strong><?= money($feeSummary['billed']) ?></strong><span class="stat-caption">Excluding waived</span></article>
                                <article class="stat-card"><span class="stat-icon teacher-icon">✓</span><span class="stat-label">Collected</span><strong><?= money($feeSummary['collected']) ?></strong><span class="stat-caption"><?= money($feeSummary['collected_this_month']) ?> this month</span></article>
                                <article class="stat-card"><span class="stat-icon login-icon">!</span><span class="stat-label">Outstanding</span><strong><?= money($feeSummary['outstanding']) ?></strong><span class="stat-caption">Still to collect</span></article>
                                <article class="stat-card"><span class="stat-icon">◷</span><span class="stat-label">Overdue</span><strong><?= number_format($feeSummary['overdue_count']) ?></strong><span class="stat-caption"><?= money($feeSummary['overdue_amount']) ?> past due date</span></article>
                            </div>
                            <article class="data-card no-print settings-card">
                                <h3 class="card-title-top">Monthly fee slips — automatic</h3>
                                <p>Every month Lumina makes a fee slip for every student by itself (due on the 10th). Set the monthly fee amount here.</p>
                                <form method="post" class="record-form">
                                    <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                    <input type="hidden" name="action" value="save_monthly_settings">
                                    <input type="hidden" name="back" value="fees">
                                    <div class="field-pair">
                                        <div><label for="monthly-fee-amount">Monthly fee for each student (Rs)</label>
                                        <input id="monthly-fee-amount" name="monthly_fee_amount" type="number" min="0" step="0.01" value="<?= escape(number_format($monthlyFeeAmount, 2, '.', '')) ?>"></div>
                                        <div><label for="default-salary-fees">Default teacher salary (Rs)</label>
                                        <input id="default-salary-fees" name="default_salary" type="number" min="0" step="0.01" value="<?= escape(number_format($defaultSalary, 2, '.', '')) ?>"></div>
                                    </div>
                                    <label class="check-row"><input type="checkbox" name="monthly_fee_auto" value="1" <?= $monthlyFeeAuto ? 'checked' : '' ?>> Auto-make fee slips every month</label>
                                    <label class="check-row"><input type="checkbox" name="salary_auto" value="1" <?= $salaryAuto ? 'checked' : '' ?>> Auto-make teacher salary slips every month</label>
                                    <div class="row-actions action-row">
                                        <button class="primary-button compact-button" type="submit">Save amounts</button>
                                    </div>
                                </form>
                                <div class="row-actions action-row action-row-top">
                                    <form method="post" class="inline-form">
                                        <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                        <input type="hidden" name="action" value="generate_monthly_now">
                                        <input type="hidden" name="back" value="fees">
                                        <button class="secondary-button" type="submit">Make this month's slips now</button>
                                    </form>
                                    <a class="secondary-button" href="index.php?view=fees&fee_slips=<?= date('Y-m') ?>">Print fee slips — <?= date('F Y') ?></a>
                                </div>
                            </article>
                            <?php if ($feeSlipMonth !== ''): ?>
                            <div class="no-print print-bar">
                                <button class="primary-button compact-button" type="button" data-print>🖨 Print all fee slips</button>
                                <a class="toolbar-link" href="index.php?view=fees">Back to fees</a>
                            </div>
                            <?php if ($monthlyFeeSlips): ?>
                            <div class="slips-grid">
                                <?php foreach ($monthlyFeeSlips as $slip): $balance = max(0.0, (float) $slip['amount'] - (float) $slip['paid']); ?>
                                    <article class="login-slip">
                                        <div class="slip-brand"><img class="slip-logo" src="assets/logo-icon.svg?v=25" alt=""> Lumina <small>SCHOOL</small></div>
                                        <h3>Fee slip — <?= escape(date('F Y', strtotime($feeSlipMonth . '-01'))) ?></h3>
                                        <dl>
                                            <div><dt>Student</dt><dd><?= escape($slip['full_name']) ?> (<?= escape($slip['student_code']) ?>)</dd></div>
                                            <div><dt>Class</dt><dd><?= escape($slip['class_name']) ?> · <?= escape($slip['section']) ?></dd></div>
                                            <?php if ($slip['guardian_name'] !== ''): ?><div><dt>Guardian</dt><dd><?= escape($slip['guardian_name']) ?></dd></div><?php endif; ?>
                                            <div><dt>Fee amount</dt><dd class="slip-id"><?= money((float) $slip['amount']) ?></dd></div>
                                            <div><dt>Paid</dt><dd><?= money((float) $slip['paid']) ?></dd></div>
                                            <div><dt>Balance to pay</dt><dd><strong><?= money($balance) ?></strong></dd></div>
                                            <div><dt>Due date</dt><dd><?= escape(date('F j, Y', strtotime((string) $slip['due_date']))) ?></dd></div>
                                            <div><dt>Status</dt><dd><?= escape(ucfirst($slip['status'])) ?></dd></div>
                                        </dl>
                                        <p>Please pay the balance by the due date. Thank you.</p>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                            <?php else: ?>
                            <div class="empty-state"><strong>No fee slips for this month yet</strong><span>Click “Make this month's slips now” above.</span></div>
                            <?php endif; ?>
                            <?php endif; ?>
                            <?php if ($receipt): ?>
                                <article class="data-card receipt-card" id="receipt">
                                    <div class="receipt-head">
                                        <div><span class="eyebrow">LUMINA SCHOOL</span><h3>Fee receipt #<?= (int) $receipt['id'] ?></h3></div>
                                        <button class="secondary-button toolbar-button" type="button" id="print-receipt">Print receipt</button>
                                    </div>
                                    <dl class="receipt-grid">
                                        <div><dt>Student</dt><dd><?= escape($receipt['full_name']) ?> (<?= escape($receipt['student_code']) ?>)</dd></div>
                                        <div><dt>Class</dt><dd><?= escape($receipt['class_name']) ?> · <?= escape($receipt['section']) ?></dd></div>
                                        <div><dt>Fee</dt><dd><?= escape($receipt['title']) ?></dd></div>
                                        <div><dt>Invoice amount</dt><dd><?= money((float) $receipt['invoice_amount']) ?></dd></div>
                                        <div><dt>Paid now</dt><dd><strong><?= money((float) $receipt['amount']) ?></strong> via <?= escape($receipt['method']) ?><?= $receipt['reference'] !== '' ? ' · ' . escape($receipt['reference']) : '' ?></dd></div>
                                        <div><dt>Date</dt><dd><?= escape(date('F j, Y', strtotime((string) $receipt['paid_at']))) ?></dd></div>
                                        <div><dt>Total paid</dt><dd><?= money((float) $receipt['paid_total']) ?></dd></div>
                                        <div><dt>Balance remaining</dt><dd><?= money((float) $receipt['balance']) ?></dd></div>
                                        <div><dt>Received by</dt><dd><?= escape($receipt['received_by_name']) ?></dd></div>
                                    </dl>
                                </article>
                            <?php endif; ?>
                            <form class="toolbar" method="get">
                                <input type="hidden" name="view" value="fees">
                                <input type="search" name="q" placeholder="Search student, ID or fee title…" value="<?= escape($searchQ) ?>" aria-label="Search invoices">
                                <select name="class_name" aria-label="Filter by class">
                                    <option value="">All classes</option>
                                    <?php foreach ($classOptions as $option): ?>
                                        <option value="<?= escape($option) ?>" <?= $filterClass === $option ? 'selected' : '' ?>><?= escape($option) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <select name="fee_status" aria-label="Filter by status">
                                    <option value="" <?= $feeStatusFilter === '' ? 'selected' : '' ?>>All statuses</option>
                                    <option value="unpaid" <?= $feeStatusFilter === 'unpaid' ? 'selected' : '' ?>>Unpaid</option>
                                    <option value="partial" <?= $feeStatusFilter === 'partial' ? 'selected' : '' ?>>Partially paid</option>
                                    <option value="paid" <?= $feeStatusFilter === 'paid' ? 'selected' : '' ?>>Paid</option>
                                    <option value="overdue" <?= $feeStatusFilter === 'overdue' ? 'selected' : '' ?>>Overdue</option>
                                </select>
                                <button class="secondary-button toolbar-button" type="submit">Apply</button>
                                <?php if ($searchQ !== '' || $filterClass !== '' || $feeStatusFilter !== ''): ?>
                                    <a class="toolbar-link" href="index.php?view=fees">Clear</a>
                                <?php endif; ?>
                            </form>
                            <div class="workspace-grid">
                                <article class="entry-card">
                                    <div class="card-heading entry-heading"><div><h3>Create fee invoices</h3><p>One invoice per student in the class. Duplicates are skipped.</p></div></div>
                                    <form method="post" class="record-form">
                                        <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                        <input type="hidden" name="action" value="create_fee_invoices">
                                        <label for="fee-title">Fee title</label>
                                        <input id="fee-title" name="title" maxlength="160" placeholder="e.g. Monthly fee — <?= date('F Y') ?>" value="Monthly fee — <?= date('F Y') ?>" required>
                                        <div class="field-pair">
                                            <div><label for="fee-amount">Amount (Rs)</label><input id="fee-amount" name="amount" type="number" min="1" step="0.01" placeholder="5000" required></div>
                                            <div><label for="fee-due">Due date</label><input id="fee-due" name="due_date" type="date" value="<?= date('Y-m-d', strtotime('+10 days')) ?>" required></div>
                                        </div>
                                        <div class="field-pair">
                                            <div><label for="fee-class">Class</label>
                                                <select id="fee-class" name="class_name" class="form-select">
                                                    <option value="">All classes</option>
                                                    <?php foreach ($classOptions as $option): ?><option value="<?= escape($option) ?>"><?= escape($option) ?></option><?php endforeach; ?>
                                                </select>
                                            </div>
                                            <div><label for="fee-section">Section</label>
                                                <select id="fee-section" name="section" class="form-select">
                                                    <option value="">All sections</option>
                                                    <?php foreach ($sectionOptions as $option): ?><option value="<?= escape($option) ?>">Section <?= escape($option) ?></option><?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>
                                        <label for="fee-notes">Notes <span class="optional">(optional)</span></label>
                                        <input id="fee-notes" name="notes" maxlength="300" placeholder="e.g. Includes transport">
                                        <button class="primary-button compact-button" type="submit">Generate invoices <span aria-hidden="true">→</span></button>
                                    </form>
                                    <?php if ($recentPayments): ?>
                                        <div class="import-box">
                                            <h4>Recent payments</h4>
                                            <ul class="mini-list">
                                                <?php foreach ($recentPayments as $payment): ?>
                                                    <li><a href="index.php?view=fees&receipt=<?= (int) $payment['id'] ?>"><?= escape($payment['full_name']) ?></a> — <?= money((float) $payment['amount']) ?> <small><?= escape(date('M j', strtotime((string) $payment['paid_at']))) ?> · <?= escape($payment['method']) ?></small></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        </div>
                                    <?php endif; ?>
                                </article>
                                <article class="data-card directory-card">
                                    <div class="card-heading"><div><h3>Invoices</h3><p><?= number_format(count($feeInvoices)) ?> shown · unpaid first</p></div></div>
                                    <?php if ($feeInvoices): ?>
                                        <div class="table-wrap directory-table">
                                            <table>
                                                <thead><tr><th>Student</th><th>Fee</th><th>Amount</th><th>Paid</th><th>Balance</th><th>Due</th><th>Status</th><th></th></tr></thead>
                                                <tbody>
                                                <?php foreach ($feeInvoices as $invoice): ?>
                                                    <?php $balance = max(0.0, (float) $invoice['amount'] - (float) $invoice['paid']);
                                                          $isOverdue = in_array($invoice['status'], ['unpaid', 'partial'], true) && $invoice['due_date'] < date('Y-m-d'); ?>
                                                    <tr>
                                                        <td><strong><?= escape($invoice['full_name']) ?></strong><small><?= escape($invoice['class_name']) ?> · <?= escape($invoice['section']) ?> · <?= escape($invoice['student_code']) ?></small></td>
                                                        <td><?= escape($invoice['title']) ?></td>
                                                        <td><?= money((float) $invoice['amount']) ?></td>
                                                        <td><?= money((float) $invoice['paid']) ?></td>
                                                        <td><strong><?= money($balance) ?></strong></td>
                                                        <td><?= escape(date('M j, Y', strtotime((string) $invoice['due_date']))) ?></td>
                                                        <td><span class="status-pill status-<?= $isOverdue ? 'absent' : ($invoice['status'] === 'paid' ? 'present' : ($invoice['status'] === 'partial' ? 'late' : 'leave')) ?>"><?= $isOverdue ? 'overdue' : escape($invoice['status']) ?></span></td>
                                                        <td>
                                                            <span class="row-actions">
                                                            <?php if (in_array($invoice['status'], ['unpaid', 'partial'], true)): ?>
                                                                <button class="reset-trigger" type="button" data-pay-open
                                                                    data-invoice-id="<?= (int) $invoice['id'] ?>"
                                                                    data-student="<?= escape($invoice['full_name']) ?>"
                                                                    data-title="<?= escape($invoice['title']) ?>"
                                                                    data-balance="<?= number_format($balance, 2, '.', '') ?>">Record payment</button>
                                                                <form method="post" class="inline-form" data-confirm="Waive this invoice? The balance will no longer be collected.">
                                                                    <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                                                    <input type="hidden" name="action" value="waive_invoice">
                                                                    <input type="hidden" name="invoice_id" value="<?= (int) $invoice['id'] ?>">
                                                                    <button class="edit-button" type="submit" title="Waive invoice" aria-label="Waive invoice">⊘</button>
                                                                </form>
                                                            <?php endif; ?>
                                                            <?php if ((float) $invoice['paid'] <= 0): ?>
                                                                <form method="post" class="inline-form" data-confirm="Delete this invoice?">
                                                                    <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                                                    <input type="hidden" name="action" value="delete_invoice">
                                                                    <input type="hidden" name="invoice_id" value="<?= (int) $invoice['id'] ?>">
                                                                    <button class="delete-button" type="submit" title="Delete invoice" aria-label="Delete invoice">×</button>
                                                                </form>
                                                            <?php endif; ?>
                                                            </span>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php else: ?>
                                        <div class="empty-state"><strong>No invoices found</strong><span>Create invoices for a class using the form, or clear the filters.</span></div>
                                    <?php endif; ?>
                                </article>
                            </div>
                            <dialog class="reset-dialog" id="pay-dialog" aria-labelledby="pay-dialog-title">
                                <form method="post" class="reset-dialog-form">
                                    <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                    <input type="hidden" name="action" value="record_payment">
                                    <input type="hidden" name="invoice_id" id="pay-invoice-id">
                                    <h2 id="pay-dialog-title">Record payment</h2>
                                    <p id="pay-summary">Payment</p>
                                    <label for="pay-amount">Amount (Rs)</label>
                                    <input id="pay-amount" name="amount" type="number" min="1" step="0.01" required>
                                    <div class="field-pair">
                                        <div><label for="pay-method">Method</label>
                                            <select id="pay-method" name="method" class="form-select">
                                                <option value="cash">Cash</option><option value="bank">Bank transfer</option>
                                                <option value="card">Card</option><option value="online">Online</option><option value="other">Other</option>
                                            </select>
                                        </div>
                                        <div><label for="pay-date">Date</label><input id="pay-date" name="paid_at" type="date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></div>
                                    </div>
                                    <label for="pay-reference">Reference <span class="optional">(optional)</span></label>
                                    <input id="pay-reference" name="reference" maxlength="120" placeholder="e.g. bank transaction ID">
                                    <div class="dialog-actions">
                                        <button class="secondary-button" type="button" data-pay-close>Cancel</button>
                                        <button class="primary-button" type="submit">Save payment</button>
                                    </div>
                                </form>
                            </dialog>
                        </section>
                    <?php elseif ($view === 'exams'): ?>
                        <section class="view-section workspace-view">
                            <div class="view-intro">
                                <div><h2>Exams &amp; results</h2><p>Create exams, enter marks, see class statistics and report cards.</p></div>
                                <span class="count-pill"><?= number_format($upcomingExams) ?> upcoming</span>
                            </div>
                            <?php if ($reportStudent): ?>
                                <article class="data-card receipt-card" id="report-card">
                                    <div class="receipt-head">
                                        <div><span class="eyebrow">LUMINA SCHOOL · REPORT CARD</span><h3><?= escape($reportStudent['full_name']) ?></h3>
                                        <p class="section-subtitle"><?= escape($reportStudent['class_name']) ?> · Section <?= escape($reportStudent['section']) ?> · <?= escape($reportStudent['student_code']) ?><?= $reportStudent['guardian_name'] !== '' ? ' · Guardian: ' . escape($reportStudent['guardian_name']) : '' ?></p></div>
                                        <button class="secondary-button toolbar-button" type="button" id="print-report">Print report</button>
                                    </div>
                                    <?php if ($reportResults): ?>
                                        <div class="table-wrap">
                                            <table>
                                                <thead><tr><th>Exam</th><th>Subject</th><th>Date</th><th>Marks</th><th>Percent</th><th>Grade</th><th>Result</th></tr></thead>
                                                <tbody>
                                                <?php $totalObtained = 0.0; $totalPossible = 0.0; ?>
                                                <?php foreach ($reportResults as $result): ?>
                                                    <?php $percent = !$result['is_absent'] && (float) $result['total_marks'] > 0
                                                        ? (float) $result['marks_obtained'] / (float) $result['total_marks'] * 100 : null;
                                                          if ($percent !== null) { $totalObtained += (float) $result['marks_obtained']; $totalPossible += (float) $result['total_marks']; } ?>
                                                    <tr>
                                                        <td><strong><?= escape($result['title']) ?></strong></td>
                                                        <td><?= escape($result['subject']) ?></td>
                                                        <td><?= escape(date('M j, Y', strtotime((string) $result['exam_date']))) ?></td>
                                                        <td><?= $result['is_absent'] ? 'Absent' : rtrim(rtrim(number_format((float) $result['marks_obtained'], 2), '0'), '.') . ' / ' . rtrim(rtrim(number_format((float) $result['total_marks'], 2), '0'), '.') ?></td>
                                                        <td><?= $percent === null ? '—' : number_format($percent, 1) . '%' ?></td>
                                                        <td><?= $percent === null ? '—' : gradeFor($percent) ?></td>
                                                        <td><?= $percent === null ? '—' : ($percent >= (int) $result['pass_percent'] ? '<span class="status-pill status-present">Pass</span>' : '<span class="status-pill status-absent">Fail</span>') ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                        <?php if ($totalPossible > 0): ?>
                                            <p class="insights-foot">Overall: <strong><?= number_format($totalObtained / $totalPossible * 100, 1) ?>%</strong> (<?= gradeFor($totalObtained / $totalPossible * 100) ?>) across <?= count($reportResults) ?> exam(s).</p>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <div class="empty-state"><strong>No results yet</strong><span>Results will appear here once marks are entered.</span></div>
                                    <?php endif; ?>
                                </article>
                            <?php endif; ?>
                            <div class="workspace-grid">
                                <article class="entry-card">
                                    <div class="card-heading entry-heading"><div><h3>Create an exam</h3><p>Then enter marks for the class.</p></div></div>
                                    <form method="post" class="record-form">
                                        <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                        <input type="hidden" name="action" value="create_exam">
                                        <label for="exam-title">Exam title</label>
                                        <input id="exam-title" name="title" maxlength="160" placeholder="e.g. Mid-term exam" required>
                                        <label for="exam-subject">Subject</label>
                                        <input id="exam-subject" name="subject" maxlength="120" placeholder="e.g. Mathematics" required>
                                        <div class="field-pair">
                                            <div><label for="exam-class">Class</label>
                                                <select id="exam-class" name="class_name" class="form-select" required>
                                                    <option value="">Choose class</option>
                                                    <?php foreach ($classOptions as $option): ?><option value="<?= escape($option) ?>"><?= escape($option) ?></option><?php endforeach; ?>
                                                </select>
                                            </div>
                                            <div><label for="exam-section">Section</label>
                                                <select id="exam-section" name="section" class="form-select">
                                                    <option value="">All sections</option>
                                                    <?php foreach ($sectionOptions as $option): ?><option value="<?= escape($option) ?>">Section <?= escape($option) ?></option><?php endforeach; ?>
                                                </select>
                                            </div>
                                        </div>
                                        <label for="exam-date">Exam date</label>
                                        <input id="exam-date" name="exam_date" type="date" value="<?= date('Y-m-d') ?>" required>
                                        <div class="field-pair">
                                            <div><label for="exam-total">Total marks</label><input id="exam-total" name="total_marks" type="number" min="1" step="0.5" value="100" required></div>
                                            <div><label for="exam-pass">Pass %</label><input id="exam-pass" name="pass_percent" type="number" min="1" max="100" value="40" required></div>
                                        </div>
                                        <button class="primary-button compact-button" type="submit">Create exam <span aria-hidden="true">→</span></button>
                                    </form>
                                    <div class="import-box report-picker">
                                        <h4>Student report card</h4>
                                        <p>Choose a student to open their report card. You can print it from the card.</p>
                                        <form method="get" class="report-picker-form">
                                            <input type="hidden" name="view" value="exams">
                                            <label for="report-student">Student</label>
                                            <select id="report-student" name="report_student" class="form-select" required>
                                                <option value="">Choose student</option>
                                                <?php foreach ($reportStudents as $rs): ?>
                                                    <option value="<?= (int) $rs['id'] ?>" <?= $reportStudent && (int) $reportStudent['id'] === (int) $rs['id'] ? 'selected' : '' ?>><?= escape($rs['full_name']) ?> — <?= escape($rs['class_name']) ?> <?= escape($rs['section']) ?> (<?= escape((string) $rs['student_code']) ?>)</option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button class="primary-button compact-button" type="submit">View report card</button>
                                        </form>
                                    </div>
                                </article>
                                <div class="exam-main">
                                    <article class="data-card directory-card">
                                        <div class="card-heading"><div><h3>Exams</h3><p>Select an exam to enter or review marks</p></div></div>
                                        <?php if ($exams): ?>
                                            <div class="table-wrap directory-table">
                                                <table>
                                                    <thead><tr><th>Exam</th><th>Class</th><th>Date</th><th>Total</th><th>Results</th><th>Average</th><th></th></tr></thead>
                                                    <tbody>
                                                    <?php foreach ($exams as $exam): ?>
                                                        <tr class="<?= $selectedExam && (int) $selectedExam['id'] === (int) $exam['id'] ? 'is-selected' : '' ?>">
                                                            <td><strong><?= escape($exam['title']) ?></strong><small><?= escape($exam['subject']) ?> · by <?= escape($exam['creator_name']) ?></small></td>
                                                            <td><?= escape($exam['class_name']) ?><?= $exam['section'] !== '' ? ' · ' . escape($exam['section']) : '' ?></td>
                                                            <td><?= escape(date('M j, Y', strtotime((string) $exam['exam_date']))) ?></td>
                                                            <td><?= rtrim(rtrim(number_format((float) $exam['total_marks'], 2), '0'), '.') ?></td>
                                                            <td><?= number_format((int) $exam['result_count']) ?></td>
                                                            <td><?= $exam['average_marks'] === null ? '—' : number_format((float) $exam['average_marks'], 1) ?></td>
                                                            <td><span class="row-actions">
                                                                <a class="reset-trigger" href="index.php?view=exams&exam=<?= (int) $exam['id'] ?>">Marks</a>
                                                                <?php if ($isAdmin || (int) $exam['created_by'] === (int) $_SESSION['user_id']): ?>
                                                                    <form method="post" class="inline-form" data-confirm="Delete this exam and all its results?">
                                                                        <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                                                        <input type="hidden" name="action" value="delete_exam">
                                                                        <input type="hidden" name="exam_id" value="<?= (int) $exam['id'] ?>">
                                                                        <button class="delete-button" type="submit" title="Delete exam" aria-label="Delete exam">×</button>
                                                                    </form>
                                                                <?php endif; ?>
                                                            </span></td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                        <?php else: ?>
                                            <div class="empty-state"><strong>No exams yet</strong><span>Create your first exam using the form.</span></div>
                                        <?php endif; ?>
                                    </article>
                                    <?php if ($selectedExam): ?>
                                        <article class="data-card directory-card marks-card">
                                            <form method="post">
                                                <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                                <input type="hidden" name="action" value="save_results">
                                                <input type="hidden" name="exam_id" value="<?= (int) $selectedExam['id'] ?>">
                                                <div class="card-heading">
                                                    <div><h3><?= escape($selectedExam['title']) ?> — <?= escape($selectedExam['subject']) ?></h3>
                                                    <p><?= escape($selectedExam['class_name']) ?><?= $selectedExam['section'] !== '' ? ' · Section ' . escape($selectedExam['section']) : '' ?> · out of <?= rtrim(rtrim(number_format((float) $selectedExam['total_marks'], 2), '0'), '.') ?> · pass at <?= (int) $selectedExam['pass_percent'] ?>%
                                                    <?php if ($examStats && $examStats['average'] !== null): ?> · average <?= number_format($examStats['average'], 1) ?> · highest <?= rtrim(rtrim(number_format($examStats['highest'], 2), '0'), '.') ?> · <?= $examStats['pass_percent_actual'] ?>% passed<?php endif; ?></p></div>
                                                    <button class="primary-button compact-button attendance-save" type="submit">Save marks</button>
                                                </div>
                                                <?php if ($examStudents): ?>
                                                    <div class="table-wrap directory-table">
                                                        <table>
                                                            <thead><tr><th>Student</th><th>ID</th><th>Marks</th><th>Absent</th><th>Grade</th><th>Report</th></tr></thead>
                                                            <tbody>
                                                            <?php foreach ($examStudents as $student): ?>
                                                                <?php $percent = $student['marks_obtained'] !== null && empty($student['is_absent']) && (float) $selectedExam['total_marks'] > 0
                                                                    ? (float) $student['marks_obtained'] / (float) $selectedExam['total_marks'] * 100 : null; ?>
                                                                <tr>
                                                                    <td><strong><?= escape($student['full_name']) ?></strong><small><?= escape($student['class_name']) ?> · <?= escape($student['section']) ?></small></td>
                                                                    <td><span class="code-chip"><?= escape((string) $student['student_code']) ?></span></td>
                                                                    <td><input class="marks-input" type="number" min="0" max="<?= escape((string) $selectedExam['total_marks']) ?>" step="0.5"
                                                                        name="marks[<?= (int) $student['id'] ?>]"
                                                                        value="<?= $student['marks_obtained'] === null ? '' : escape(rtrim(rtrim(number_format((float) $student['marks_obtained'], 2), '0'), '.')) ?>"
                                                                        aria-label="Marks for <?= escape($student['full_name']) ?>"></td>
                                                                    <td><input type="checkbox" name="absent[<?= (int) $student['id'] ?>]" value="1" <?= !empty($student['is_absent']) ? 'checked' : '' ?> aria-label="Absent: <?= escape($student['full_name']) ?>"></td>
                                                                    <td><?= $percent === null ? '—' : gradeFor($percent) . ' (' . number_format($percent, 0) . '%)' ?></td>
                                                                    <td><a class="reset-trigger" href="index.php?view=exams&report_student=<?= (int) $student['id'] ?>">Report</a></td>
                                                                </tr>
                                                            <?php endforeach; ?>
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                <?php else: ?>
                                                    <div class="empty-state"><strong>No students in this class</strong><span>Add students to <?= escape($selectedExam['class_name']) ?> first.</span></div>
                                                <?php endif; ?>
                                            </form>
                                        </article>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </section>
                    <?php elseif ($view === 'homework'): ?>
                        <section class="content-section">
                            <div class="section-heading">
                                <div>
                                    <p class="section-kicker">HOMEWORK</p>
                                    <h2><?= $isFamily ? 'Homework & assignments' : 'Set and mark homework' ?></h2>
                                    <p class="section-subtitle"><?= $isStudent ? 'Read the task, write your answer, and submit before the due date.' : ($isParent ? 'Your child\'s homework, submissions and teacher grades.' : 'Students submit answers online; parents see progress and grades.') ?></p>
                                </div>
                            </div>
                            <?php if (!$isFamily): ?>
                                <div class="students-layout">
                                    <article class="data-card entry-card">
                                        <div class="card-heading"><div><h3>New homework</h3><p>For a class or one section</p></div></div>
                                        <form method="post" class="entry-form">
                                            <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                            <input type="hidden" name="action" value="create_assignment">
                                            <label for="hw-title">Title</label>
                                            <input id="hw-title" name="title" type="text" maxlength="200" placeholder="e.g. Fractions worksheet" required>
                                            <label for="hw-subject">Subject</label>
                                            <input id="hw-subject" name="subject" type="text" maxlength="120" placeholder="e.g. Maths">
                                            <label for="hw-class">Class</label>
                                            <input id="hw-class" name="class_name" type="text" maxlength="80" placeholder="e.g. Grade 8" required>
                                            <label for="hw-section">Section <span class="optional">(blank = all sections)</span></label>
                                            <input id="hw-section" name="section" type="text" maxlength="20" placeholder="e.g. A">
                                            <label for="hw-due">Due date</label>
                                            <input id="hw-due" name="due_date" type="date" value="<?= escape(date('Y-m-d', strtotime('+1 day'))) ?>" required>
                                            <label for="hw-desc">Instructions</label>
                                            <textarea id="hw-desc" name="description" rows="5" placeholder="What should students do?" required></textarea>
                                            <button class="primary-button compact-button" type="submit">Set homework <span aria-hidden="true">→</span></button>
                                        </form>
                                    </article>
                                    <article class="data-card directory-card">
                                        <div class="card-heading"><div><h3>Homework list</h3><p>Click one to see submissions</p></div></div>
                                        <?php if ($assignments): ?>
                                            <div class="notice-list">
                                                <?php foreach ($assignments as $assignment): ?>
                                                    <article class="notice-item">
                                                        <div class="notice-meta">
                                                            <span class="status-pill <?= $assignment['due_date'] < date('Y-m-d') ? 'pill-absent' : 'pill-present' ?>"><?= $assignment['due_date'] < date('Y-m-d') ? 'Past due' : 'Due ' . escape(date('M j', strtotime((string) $assignment['due_date']))) ?></span>
                                                            <span><?= escape($assignment['subject'] !== '' ? $assignment['subject'] . ' · ' : '') ?><?= escape($assignment['class_name']) ?><?= $assignment['section'] !== '' ? ' ' . escape($assignment['section']) : '' ?> · <?= (int) $assignment['submissions'] ?>/<?= (int) $assignment['class_students'] ?> submitted</span>
                                                        </div>
                                                        <h4><a href="index.php?view=homework&assignment=<?= (int) $assignment['id'] ?>"><?= escape($assignment['title']) ?></a></h4>
                                                        <p><?= nl2br(escape($assignment['description'])) ?></p>
                                                        <?php if ($isAdmin || (int) $assignment['created_by'] === (int) $_SESSION['user_id']): ?>
                                                            <form method="post" class="inline-form" data-confirm="Delete this homework and its submissions?">
                                                                <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                                                <input type="hidden" name="action" value="delete_assignment">
                                                                <input type="hidden" name="assignment_id" value="<?= (int) $assignment['id'] ?>">
                                                                <button class="delete-button" type="submit">Delete</button>
                                                            </form>
                                                        <?php endif; ?>
                                                    </article>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php else: ?>
                                            <div class="empty-state"><strong>No homework yet</strong><span>Set the first assignment with the form.</span></div>
                                        <?php endif; ?>
                                    </article>
                                </div>
                                <?php if ($selectedAssignment): ?>
                                    <article class="data-card directory-card">
                                        <div class="card-heading"><div><h3>Submissions — <?= escape($selectedAssignment['title']) ?></h3><p><?= count($assignmentSubmissions) ?> submitted</p></div></div>
                                        <?php if ($assignmentSubmissions): ?>
                                            <div class="notice-list">
                                                <?php foreach ($assignmentSubmissions as $submission): ?>
                                                    <article class="notice-item">
                                                        <div class="notice-meta">
                                                            <strong><?= escape($submission['full_name']) ?></strong>
                                                            <span><?= escape((string) $submission['student_code']) ?> · <?= escape(date('M j, g:i A', strtotime((string) $submission['submitted_at']))) ?></span>
                                                            <?php if ($submission['grade'] !== ''): ?><span class="status-pill pill-present">Grade: <?= escape($submission['grade']) ?></span><?php endif; ?>
                                                        </div>
                                                        <p><?= nl2br(escape($submission['answer'])) ?></p>
                                                        <form method="post" class="grade-form">
                                                            <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                                            <input type="hidden" name="action" value="grade_submission">
                                                            <input type="hidden" name="submission_id" value="<?= (int) $submission['id'] ?>">
                                                            <input type="hidden" name="assignment_id" value="<?= (int) $selectedAssignment['id'] ?>">
                                                            <input type="text" name="grade" maxlength="20" placeholder="Grade / marks" value="<?= escape($submission['grade']) ?>" required aria-label="Grade">
                                                            <input type="text" name="feedback" maxlength="500" placeholder="Feedback (optional)" value="<?= escape($submission['feedback']) ?>" aria-label="Feedback">
                                                            <button class="secondary-button" type="submit">Save grade</button>
                                                        </form>
                                                    </article>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php else: ?>
                                            <div class="empty-state"><strong>No submissions yet</strong><span>Students submit from their STU-ID login.</span></div>
                                        <?php endif; ?>
                                    </article>
                                <?php endif; ?>
                            <?php else: ?>
                                <?php if ($assignments): ?>
                                    <div class="notice-list">
                                        <?php foreach ($assignments as $assignment): $overdue = $assignment['due_date'] < date('Y-m-d') && empty($assignment['submission_id']); ?>
                                            <article class="data-card notice-item homework-item">
                                                <div class="notice-meta">
                                                    <span class="status-pill <?= ($assignment['grade'] ?? '') !== '' ? 'pill-present' : ($overdue ? 'pill-absent' : 'pill-late') ?>">
                                                        <?= ($assignment['grade'] ?? '') !== '' ? 'Graded: ' . escape((string) $assignment['grade']) : (!empty($assignment['submission_id']) ? 'Submitted' : ($overdue ? 'Overdue' : 'To do')) ?>
                                                    </span>
                                                    <span><?= escape($assignment['subject'] !== '' ? $assignment['subject'] . ' · ' : '') ?>Due <?= escape(date('M j, Y', strtotime((string) $assignment['due_date']))) ?><?= $assignment['teacher_name'] ? ' · ' . escape($assignment['teacher_name']) : '' ?></span>
                                                </div>
                                                <h4><?= escape($assignment['title']) ?></h4>
                                                <p><?= nl2br(escape($assignment['description'])) ?></p>
                                                <?php if (($assignment['feedback'] ?? '') !== ''): ?><p><strong>Teacher feedback:</strong> <?= escape((string) $assignment['feedback']) ?></p><?php endif; ?>
                                                <?php if ($isStudent): ?>
                                                    <form method="post" class="entry-form homework-submit">
                                                        <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                                        <input type="hidden" name="action" value="submit_homework">
                                                        <input type="hidden" name="assignment_id" value="<?= (int) $assignment['id'] ?>">
                                                        <label for="answer-<?= (int) $assignment['id'] ?>">Your answer</label>
                                                        <textarea id="answer-<?= (int) $assignment['id'] ?>" name="answer" rows="4" maxlength="10000" placeholder="Write your answer here…" required><?= escape((string) ($assignment['answer'] ?? '')) ?></textarea>
                                                        <button class="primary-button compact-button" type="submit"><?= !empty($assignment['submission_id']) ? 'Update submission' : 'Submit homework' ?></button>
                                                    </form>
                                                <?php elseif (!empty($assignment['submission_id'])): ?>
                                                    <p><strong>Submitted answer:</strong></p>
                                                    <p><?= nl2br(escape((string) $assignment['answer'])) ?></p>
                                                <?php endif; ?>
                                            </article>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <div class="empty-state"><strong>No homework yet</strong><span>New assignments for <?= $isStudent ? 'your class' : 'your child\'s class' ?> will appear here.</span></div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </section>
                    <?php elseif ($view === 'slips' && $isAdmin): ?>
                        <section class="content-section slips-section">
                            <div class="section-heading no-print">
                                <div>
                                    <p class="section-kicker">LOGIN SLIPS</p>
                                    <h2>Printable login slips</h2>
                                    <p class="section-subtitle">Cut along the lines and give one slip to each student or parent. Passwords show only right after creating/resetting an account.</p>
                                </div>
                                <div class="heading-actions">
                                    <button class="primary-button compact-button" type="button" data-print>🖨 Print slips</button>
                                    <?php if (!empty($_SESSION['login_slips'])): ?>
                                        <form method="post" class="inline-form">
                                            <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                            <input type="hidden" name="action" value="clear_slips">
                                            <button class="secondary-button" type="submit">Clear passwords</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="data-card no-print settings-card">
                                <h3 class="card-title-top">IDs for everyone</h3>
                                <p>One click makes every missing student ID and parent ID, then shows printable slips for <strong>teachers, students and parents</strong> — print them and give one to each person.</p>
                                <div class="row-actions action-row">
                                    <form method="post" class="inline-form">
                                        <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                        <input type="hidden" name="action" value="make_all_ids">
                                        <button class="primary-button compact-button" type="submit">Make IDs for everyone</button>
                                    </form>
                                    <form method="post" class="inline-form" data-confirm="Make a NEW password for every teacher, student and parent? Old passwords will stop working. Print the new slips and give them out.">
                                        <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                        <input type="hidden" name="action" value="make_all_ids">
                                        <input type="hidden" name="mode" value="reset_all">
                                        <button class="secondary-button" type="submit">New passwords for everyone + print</button>
                                    </form>
                                </div>
                            </div>
                            <?php if ($loginSlips): ?>
                                <div class="slips-grid">
                                    <?php foreach ($loginSlips as $slip): ?>
                                        <article class="login-slip">
                                            <div class="slip-brand"><img class="slip-logo" src="assets/logo-icon.svg?v=25" alt=""> Lumina <small>SCHOOL PORTAL</small></div>
                                            <h3><?= escape($slip['kind']) ?> login</h3>
                                            <dl>
                                                <div><dt>Name</dt><dd><?= escape($slip['name']) ?></dd></div>
                                                <?php if (($slip['detail'] ?? '') !== ''): ?><div><dt>Class / child</dt><dd><?= escape($slip['detail']) ?></dd></div><?php endif; ?>
                                                <div><dt>Login ID</dt><dd class="slip-id"><?= escape((string) $slip['login_id']) ?></dd></div>
                                                <div><dt>Temporary password</dt><dd class="slip-password"><?= ($slip['password'] ?? '') !== '' ? escape($slip['password']) : '________________________' ?></dd></div>
                                            </dl>
                                            <p>Sign in to Lumina with this Login ID. You must set a new password at first sign-in. Keep this slip private.</p>
                                        </article>
                                    <?php endforeach; ?>
                                </div>
                            <?php else: ?>
                                <div class="empty-state"><strong>No accounts yet</strong><span>Create student logins (🎓) or parent accounts (⚑) in Students, then print their slips here.</span></div>
                            <?php endif; ?>
                        </section>
                    <?php elseif ($view === 'timetable'): ?>
                        <section class="view-section workspace-view">
                            <div class="view-intro">
                                <div><h2><?= $isFamily ? 'Class timetable' : 'Timetable' ?></h2>
                                <p><?= $isFamily && $selectedChild ? escape($selectedChild['full_name']) . ' · ' . escape($selectedChild['class_name']) . ' ' . escape($selectedChild['section']) : 'Weekly lessons by class. Today is highlighted.' ?></p></div>
                                <?php if (!$isFamily): ?>
                                    <form method="get" class="toolbar timetable-picker">
                                        <input type="hidden" name="view" value="timetable">
                                        <select name="tt_class" aria-label="Class">
                                            <?php foreach ($classOptions as $option): ?>
                                                <option value="<?= escape($option) ?>" <?= $timetableClass === $option ? 'selected' : '' ?>><?= escape($option) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <select name="tt_section" aria-label="Section">
                                            <option value="" <?= $timetableSection === '' ? 'selected' : '' ?>>All sections</option>
                                            <?php foreach ($sectionOptions as $option): ?>
                                                <option value="<?= escape($option) ?>" <?= $timetableSection === $option ? 'selected' : '' ?>>Section <?= escape($option) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button class="secondary-button toolbar-button" type="submit">Show</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                            <?php if ($myLessonsToday): ?>
                                <article class="data-card receipt-card">
                                    <div class="card-heading"><div><h3>Your lessons today</h3><p><?= date('l, F j') ?></p></div></div>
                                    <ul class="mini-list">
                                        <?php foreach ($myLessonsToday as $lesson): ?>
                                            <li><strong>Period <?= (int) $lesson['period_no'] ?></strong> — <?= escape($lesson['subject']) ?> · <?= escape($lesson['class_name']) ?> <?= escape($lesson['section']) ?><?= $lesson['start_time'] ? ' · ' . escape(substr((string) $lesson['start_time'], 0, 5)) . ($lesson['end_time'] ? '–' . escape(substr((string) $lesson['end_time'], 0, 5)) : '') : '' ?><?= $lesson['room'] !== '' ? ' · Room ' . escape($lesson['room']) : '' ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                </article>
                            <?php endif; ?>
                            <div class="<?= $isAdmin ? 'workspace-grid' : '' ?>">
                                <?php if ($isAdmin): ?>
                                    <article class="entry-card">
                                        <div class="card-heading entry-heading"><div><h3>Add a lesson</h3><p>Saving over an existing slot replaces it. Teacher clashes are blocked.</p></div></div>
                                        <form method="post" class="record-form">
                                            <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                            <input type="hidden" name="action" value="add_timetable_entry">
                                            <div class="field-pair">
                                                <div><label for="tt-class">Class</label>
                                                    <select id="tt-class" name="class_name" class="form-select" required>
                                                        <?php foreach ($classOptions as $option): ?><option value="<?= escape($option) ?>" <?= $timetableClass === $option ? 'selected' : '' ?>><?= escape($option) ?></option><?php endforeach; ?>
                                                    </select></div>
                                                <div><label for="tt-section">Section</label>
                                                    <select id="tt-section" name="section" class="form-select">
                                                        <option value="">All sections</option>
                                                        <?php foreach ($sectionOptions as $option): ?><option value="<?= escape($option) ?>" <?= $timetableSection === $option ? 'selected' : '' ?>>Section <?= escape($option) ?></option><?php endforeach; ?>
                                                    </select></div>
                                            </div>
                                            <div class="field-pair">
                                                <div><label for="tt-day">Day</label>
                                                    <select id="tt-day" name="day_of_week" class="form-select" required>
                                                        <?php for ($d = 1; $d <= 6; $d++): ?><option value="<?= $d ?>" <?= (int) date('N') === $d ? 'selected' : '' ?>><?= dayName($d) ?></option><?php endfor; ?>
                                                    </select></div>
                                                <div><label for="tt-period">Period</label><input id="tt-period" name="period_no" type="number" min="1" max="12" value="1" required></div>
                                            </div>
                                            <label for="tt-subject">Subject</label>
                                            <input id="tt-subject" name="subject" maxlength="120" placeholder="e.g. Mathematics" required>
                                            <label for="tt-teacher">Teacher <span class="optional">(optional)</span></label>
                                            <select id="tt-teacher" name="teacher_id" class="form-select">
                                                <option value="">No teacher assigned</option>
                                                <?php foreach ($teacherOptions as $teacher): ?>
                                                    <option value="<?= (int) $teacher['id'] ?>"><?= escape($teacher['name']) ?><?= $teacher['subject'] !== '' ? ' — ' . escape($teacher['subject']) : '' ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <div class="field-pair">
                                                <div><label for="tt-start">Start <span class="optional">(optional)</span></label><input id="tt-start" name="start_time" type="time"></div>
                                                <div><label for="tt-end">End <span class="optional">(optional)</span></label><input id="tt-end" name="end_time" type="time"></div>
                                            </div>
                                            <label for="tt-room">Room <span class="optional">(optional)</span></label>
                                            <input id="tt-room" name="room" maxlength="60" placeholder="e.g. Room 12">
                                            <button class="primary-button compact-button" type="submit">Save lesson <span aria-hidden="true">→</span></button>
                                        </form>
                                    </article>
                                <?php endif; ?>
                                <article class="data-card directory-card">
                                    <div class="card-heading"><div><h3><?= escape($timetableClass !== '' ? $timetableClass : 'Timetable') ?><?= $timetableSection !== '' ? ' · Section ' . escape($timetableSection) : '' ?></h3><p>Monday to Saturday</p></div></div>
                                    <?php if ($timetableEntries): ?>
                                        <div class="table-wrap timetable-wrap">
                                            <table class="timetable-table">
                                                <thead><tr><th>Day</th><?php for ($period = 1; $period <= $timetableMaxPeriod; $period++): ?><th>Period <?= $period ?></th><?php endfor; ?></tr></thead>
                                                <tbody>
                                                <?php for ($day = 1; $day <= 6; $day++): ?>
                                                    <tr class="<?= (int) date('N') === $day ? 'is-today' : '' ?>">
                                                        <th><?= dayName($day) ?><?= (int) date('N') === $day ? '<small>Today</small>' : '' ?></th>
                                                        <?php for ($period = 1; $period <= $timetableMaxPeriod; $period++): $entry = $timetableEntries[$day][$period] ?? null; ?>
                                                            <td>
                                                                <?php if ($entry): ?>
                                                                    <strong><?= escape($entry['subject']) ?></strong>
                                                                    <?php if (!empty($entry['teacher_name'])): ?><small><?= escape($entry['teacher_name']) ?></small><?php endif; ?>
                                                                    <?php if ($entry['start_time']): ?><small><?= escape(substr((string) $entry['start_time'], 0, 5)) ?><?= $entry['end_time'] ? '–' . escape(substr((string) $entry['end_time'], 0, 5)) : '' ?></small><?php endif; ?>
                                                                    <?php if ($entry['room'] !== ''): ?><small>Room <?= escape($entry['room']) ?></small><?php endif; ?>
                                                                    <?php if ($isAdmin): ?>
                                                                        <form method="post" class="inline-form" data-confirm="Remove this lesson?">
                                                                            <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                                                            <input type="hidden" name="action" value="delete_timetable_entry">
                                                                            <input type="hidden" name="entry_id" value="<?= (int) $entry['id'] ?>">
                                                                            <button class="delete-button" type="submit" title="Remove lesson" aria-label="Remove lesson">×</button>
                                                                        </form>
                                                                    <?php endif; ?>
                                                                <?php else: ?>
                                                                    <span class="tt-empty">—</span>
                                                                <?php endif; ?>
                                                            </td>
                                                        <?php endfor; ?>
                                                    </tr>
                                                <?php endfor; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php else: ?>
                                        <div class="empty-state"><strong>No timetable yet</strong><span><?= $isAdmin ? 'Add the first lesson using the form.' : 'The school has not published this timetable yet.' ?></span></div>
                                    <?php endif; ?>
                                </article>
                            </div>
                        </section>
                    <?php elseif ($view === 'activity' && $isAdmin): ?>
                        <section class="view-section workspace-view">
                            <div class="view-intro">
                                <div><h2>Activity log</h2><p>Who changed what, including AI-confirmed actions. Latest 100 events.</p></div>
                                <span class="count-pill"><?= number_format(count($activity)) ?> events</span>
                            </div>
                            <article class="data-card directory-card">
                                <?php if ($activity): ?>
                                    <div class="table-wrap directory-table">
                                        <table>
                                            <thead><tr><th>When</th><th>User</th><th>Action</th><th>Details</th><th>IP</th></tr></thead>
                                            <tbody>
                                            <?php foreach ($activity as $event): ?>
                                                <tr>
                                                    <td><?= escape(date('M j, g:i a', strtotime((string) $event['created_at']))) ?></td>
                                                    <td><strong><?= escape($event['user_name'] ?? 'System') ?></strong><small><?= escape($event['login_id'] ?? '') ?></small></td>
                                                    <td><span class="code-chip"><?= escape(str_replace('_', ' ', $event['action'])) ?></span></td>
                                                    <td class="activity-details"><?= escape($event['details']) ?></td>
                                                    <td><?= escape($event['ip_address']) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php else: ?>
                                    <div class="empty-state"><strong>No activity yet</strong><span>Sign-ins and record changes will appear here.</span></div>
                                <?php endif; ?>
                            </article>
                        </section>
                    <?php elseif ($view === 'account'): ?>
                        <section class="view-section workspace-view">
                            <div class="view-intro">
                                <div><h2>My account</h2><p>Your profile and password.</p></div>
                                <span class="count-pill"><?= escape((string) $_SESSION['login_id']) ?></span>
                            </div>
                            <?php if (!empty($_SESSION['must_change_password'])): ?>
                                <div class="form-message error-message portal-message" role="alert">Your password is temporary. Set a new password below to continue using Lumina.</div>
                            <?php endif; ?>
                            <div class="workspace-grid account-grid">
                                <article class="entry-card">
                                    <div class="card-heading entry-heading"><div><h3>Profile</h3><p><?= $isAdmin ? 'Administrator' : 'Teacher' ?><?= $currentUser && $currentUser['subject'] !== '' ? ' · ' . escape($currentUser['subject']) : '' ?></p></div></div>
                                    <form method="post" class="record-form">
                                        <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                        <input type="hidden" name="action" value="update_profile">
                                        <label for="profile-name">Full name</label>
                                        <input id="profile-name" name="name" maxlength="100" value="<?= escape((string) $_SESSION['user_name']) ?>" required>
                                        <label>Email</label>
                                        <input value="<?= escape((string) $_SESSION['user_email']) ?>" disabled>
                                        <label>Login ID</label>
                                        <input value="<?= escape((string) $_SESSION['login_id']) ?>" disabled>
                                        <?php if ($currentUser && $currentUser['last_login_at']): ?>
                                            <p class="password-hint">Last sign-in: <?= escape(date('F j, Y, g:i a', strtotime((string) $currentUser['last_login_at']))) ?></p>
                                        <?php endif; ?>
                                        <button class="primary-button compact-button" type="submit">Save profile</button>
                                    </form>
                                </article>
                                <article class="entry-card">
                                    <div class="card-heading entry-heading"><div><h3>Change password</h3><p>At least 10 characters. Use a phrase you will remember.</p></div></div>
                                    <form method="post" class="record-form">
                                        <input type="hidden" name="csrf_token" value="<?= escape((string) ($_SESSION['csrf_token'] ?? '')) ?>">
                                        <input type="hidden" name="action" value="change_password">
                                        <label for="current-password">Current password</label>
                                        <input id="current-password" name="current_password" type="password" autocomplete="current-password" required>
                                        <label for="account-new-password">New password</label>
                                        <input id="account-new-password" name="new_password" type="password" autocomplete="new-password" minlength="10" data-password-strength required>
                                        <div class="strength-meter" aria-hidden="true"><i id="strength-bar"></i></div>
                                        <p class="password-hint" id="strength-label">Password strength</p>
                                        <label for="confirm-password">Confirm new password</label>
                                        <input id="confirm-password" name="confirm_password" type="password" autocomplete="new-password" minlength="10" required>
                                        <button class="primary-button compact-button" type="submit">Update password</button>
                                    </form>
                                </article>
                            </div>
                        </section>
                    <?php endif; ?>
                </div>
            </section>
        </div>
    </main>
    <?php include __DIR__ . '/ai-widget.php'; ?>
<?php endif; ?>
</body>
</html>
