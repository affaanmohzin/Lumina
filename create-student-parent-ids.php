<?php
declare(strict_types=1);
/*
 * Lumina — create ONE student ID + ONE parent ID for the same child.
 * 1. Put this file in your Lumina folder in htdocs (same folder as index.php).
 * 2. Sign in to Lumina as administrator in the same browser.
 * 3. Open create-student-parent-ids.php, pick the child, type the parent's
 *    email, click Create. Passwords are made for you if left empty.
 * 4. Print both login slips, then delete this helper file.
 * Only a signed-in administrator can use this page.
 */
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');
session_set_cookie_params([
    'lifetime' => 0, 'path' => '/',
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true, 'samesite' => 'Lax',
]);
session_start();
function e(string $v): string { return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function makePassword(): string { return 'Lumina-' . random_int(100000, 999999); }

$error = '';
$slips = [];
$notes = [];
$deleted = false;
$students = [];
$admin = null;

try {
    require __DIR__ . '/database.php'; // provides $conn and auditLog()

    /* Make sure student accounts exist even on an older Lumina copy. */
    $roleCol = $conn->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch_assoc();
    if ($roleCol && strpos((string) $roleCol['Type'], "'student'") === false) {
        $conn->query("ALTER TABLE users MODIFY role ENUM('admin','teacher','parent','student') NOT NULL DEFAULT 'teacher'");
    }
    $conn->query("CREATE TABLE IF NOT EXISTS student_users (
        user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        student_id BIGINT UNSIGNED NOT NULL UNIQUE,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_su_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_su_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $conn->query("CREATE TABLE IF NOT EXISTS parent_students (
        user_id BIGINT UNSIGNED NOT NULL,
        student_id BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, student_id),
        CONSTRAINT fk_ps_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_ps_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    if (!isset($_SESSION['cogie_helper_csrf'])) {
        $_SESSION['cogie_helper_csrf'] = bin2hex(random_bytes(32));
    }
    $csrf = (string) $_SESSION['cogie_helper_csrf'];

    $sessionUserId = (int) ($_SESSION['user_id'] ?? 0);
    if ($sessionUserId > 0) {
        $stmt = $conn->prepare("SELECT id, name, must_change_password FROM users WHERE id = ? AND role = 'admin' LIMIT 1");
        $stmt->bind_param('i', $sessionUserId);
        $stmt->execute();
        $admin = $stmt->get_result()->fetch_assoc() ?: null;
    }

    if ($admin && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $posted = $_POST['csrf_token'] ?? '';
        if (!is_string($posted) || !hash_equals($csrf, $posted)) {
            $error = 'Your session expired. Refresh this page and try again.';
        } elseif (!empty($admin['must_change_password'])) {
            $error = 'Please set your own new password in Lumina first, then come back here.';
        } elseif (($_POST['action'] ?? '') === 'delete_helper') {
            $deleted = @unlink(__FILE__);
            if (!$deleted) {
                $error = 'Could not delete automatically — please delete create-student-parent-ids.php yourself.';
            }
        } elseif (($_POST['action'] ?? '') === 'create_both') {
            $studentId = filter_var($_POST['student_id'] ?? null, FILTER_VALIDATE_INT);
            $parentName = trim((string) ($_POST['parent_name'] ?? ''));
            $parentEmail = trim((string) ($_POST['parent_email'] ?? ''));
            $studentPassword = (string) ($_POST['student_password'] ?? '');
            $parentPassword = (string) ($_POST['parent_password'] ?? '');
            if ($studentPassword === '') $studentPassword = makePassword();
            if ($parentPassword === '') $parentPassword = makePassword();

            $student = null;
            if ($studentId) {
                $stmt = $conn->prepare(
                    'SELECT s.id, s.full_name, s.student_code, s.class_name, s.section, s.guardian_name,
                            su.user_id AS student_account_id
                     FROM students s LEFT JOIN student_users su ON su.student_id = s.id
                     WHERE s.id = ? LIMIT 1'
                );
                $stmt->bind_param('i', $studentId);
                $stmt->execute();
                $student = $stmt->get_result()->fetch_assoc();
            }
            if (!$student) {
                $error = 'Please choose a student.';
            } elseif (!filter_var($parentEmail, FILTER_VALIDATE_EMAIL)) {
                $error = 'Enter a valid parent email address.';
            } elseif (strlen($studentPassword) < 8 || strlen($parentPassword) < 8) {
                $error = 'Passwords need at least 8 characters (or leave empty to auto-make them).';
            } else {
                $existing = $conn->prepare('SELECT id, name, login_id, role FROM users WHERE email = ? LIMIT 1');
                $existing->bind_param('s', $parentEmail);
                $existing->execute();
                $parent = $existing->get_result()->fetch_assoc();
                if ($parent && $parent['role'] !== 'parent') {
                    $error = 'That email already belongs to a staff/student account. Use a different parent email.';
                } else {
                    $conn->begin_transaction();
                    try {
                        /* Student ID */
                        if ($student['student_account_id']) {
                            $notes[] = $student['full_name'] . ' already had a student login (' . $student['student_code'] . ') — kept as is.';
                            $slips[] = ['kind' => 'Student', 'name' => $student['full_name'],
                                        'detail' => $student['class_name'] . ' ' . $student['section'],
                                        'login_id' => $student['student_code'], 'password' => '(existing password)'];
                        } else {
                            $email = strtolower((string) $student['student_code']) . '@student.lumina.local';
                            $hash = password_hash($studentPassword, PASSWORD_DEFAULT);
                            $stmt = $conn->prepare(
                                "INSERT INTO users (name, email, login_id, role, password_hash, must_change_password)
                                 VALUES (?, ?, ?, 'student', ?, 1)"
                            );
                            $stmt->bind_param('ssss', $student['full_name'], $email, $student['student_code'], $hash);
                            $stmt->execute();
                            $userId = (int) $conn->insert_id;
                            $link = $conn->prepare('INSERT INTO student_users (user_id, student_id) VALUES (?, ?)');
                            $link->bind_param('ii', $userId, $studentId);
                            $link->execute();
                            $slips[] = ['kind' => 'Student', 'name' => $student['full_name'],
                                        'detail' => $student['class_name'] . ' ' . $student['section'],
                                        'login_id' => $student['student_code'], 'password' => $studentPassword];
                        }
                        /* Parent ID */
                        if ($parent) {
                            $link = $conn->prepare('INSERT IGNORE INTO parent_students (user_id, student_id) VALUES (?, ?)');
                            $link->bind_param('ii', $parent['id'], $studentId);
                            $link->execute();
                            $notes[] = $parent['name'] . ' already had a parent account (' . $parent['login_id'] . ') — now linked to ' . $student['full_name'] . '. Password unchanged.';
                            $slips[] = ['kind' => 'Parent', 'name' => $parent['name'],
                                        'detail' => 'Child: ' . $student['full_name'],
                                        'login_id' => $parent['login_id'], 'password' => '(existing password)'];
                        } else {
                            if ($parentName === '') {
                                $parentName = $student['guardian_name'] !== '' ? $student['guardian_name'] : 'Parent of ' . $student['full_name'];
                            }
                            $hash = password_hash($parentPassword, PASSWORD_DEFAULT);
                            $stmt = $conn->prepare(
                                "INSERT INTO users (name, email, role, password_hash, must_change_password)
                                 VALUES (?, ?, 'parent', ?, 1)"
                            );
                            $stmt->bind_param('sss', $parentName, $parentEmail, $hash);
                            $stmt->execute();
                            $parentId = (int) $conn->insert_id;
                            $loginId = 'PAR' . str_pad((string) $parentId, 6, '0', STR_PAD_LEFT);
                            $update = $conn->prepare('UPDATE users SET login_id = ? WHERE id = ?');
                            $update->bind_param('si', $loginId, $parentId);
                            $update->execute();
                            $link = $conn->prepare('INSERT INTO parent_students (user_id, student_id) VALUES (?, ?)');
                            $link->bind_param('ii', $parentId, $studentId);
                            $link->execute();
                            $slips[] = ['kind' => 'Parent', 'name' => $parentName,
                                        'detail' => 'Child: ' . $student['full_name'] . ' (' . $student['student_code'] . ')',
                                        'login_id' => $loginId, 'password' => $parentPassword];
                        }
                        $conn->commit();
                        if (function_exists('auditLog')) {
                            auditLog($conn, (int) $admin['id'], 'student_parent_ids_created',
                                $student['full_name'] . ' (' . $student['student_code'] . ') + parent ' . $parentEmail);
                        }
                    } catch (Throwable $ex) {
                        $conn->rollback();
                        $slips = [];
                        $error = 'Could not create the accounts: ' . $ex->getMessage();
                    }
                }
            }
        }
    }

    if ($admin && !$slips) {
        $students = $conn->query(
            'SELECT s.id, s.full_name, s.student_code, s.class_name, s.section,
                    su.user_id AS student_account_id
             FROM students s LEFT JOIN student_users su ON su.student_id = s.id
             ORDER BY s.class_name, s.section, s.full_name LIMIT 1000'
        )->fetch_all(MYSQLI_ASSOC);
    }
} catch (Throwable $ex) {
    $error = 'Could not connect to the Lumina database. Make sure this file is in your Lumina folder in htdocs and MySQL is running in XAMPP. (' . $ex->getMessage() . ')';
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Lumina — create student + parent IDs</title>
<style>
body{font-family:system-ui,Arial,sans-serif;background:#f4f4f8;color:#17171d;margin:0;padding:24px}
.card{max-width:640px;margin:0 auto;background:#fff;border-radius:16px;padding:24px;box-shadow:0 8px 30px rgba(0,0,0,.08)}
label{display:block;font-weight:600;margin:14px 0 6px}
input,select{width:100%;padding:11px;border:1px solid #d8d8e2;border-radius:10px;font-size:15px;box-sizing:border-box}
button{background:#7948f4;color:#fff;border:0;border-radius:10px;padding:12px 18px;font-size:15px;font-weight:700;cursor:pointer;margin-top:18px}
button.secondary{background:#eee;color:#17171d}
.error{background:#ffecec;border:1px solid #f3b3b3;padding:12px;border-radius:10px}
.note{background:#eef7f1;border:1px solid #bfe3cd;padding:12px;border-radius:10px}
.slips{display:grid;grid-template-columns:1fr 1fr;gap:14px;max-width:760px;margin:18px auto}
.slip{border:1.5px dashed #b9b9c6;border-radius:14px;padding:18px;background:#fff;break-inside:avoid}
.slip h3{margin:6px 0 12px}.slip dl{display:grid;gap:8px;margin:0 0 12px}
.slip dl div{display:flex;justify-content:space-between;gap:12px;border-bottom:1px solid #efeff4;padding-bottom:6px}
.slip dt{color:#777}.slip dd{margin:0;font-weight:700;text-align:right}
.id{font-size:19px}.pw{font-family:ui-monospace,monospace}
@media(max-width:640px){.slips{grid-template-columns:1fr}}
@media print{body{background:#fff;padding:0}.card,.no-print{display:none!important}.slips{margin:0}}
</style>
</head>
<body>
<?php if ($slips): ?>
    <div class="card no-print">
        <h1>✅ Student + parent IDs created</h1>
        <?php foreach ($notes as $note): ?><p class="note"><?= e($note) ?></p><?php endforeach; ?>
        <p>Print both slips and give one to the student and one to the parent. They must set a new password at first sign-in.</p>
        <button type="button" onclick="window.print()">🖨 Print both slips</button>
        <form method="post" style="display:inline">
            <input type="hidden" name="csrf_token" value="<?= e($csrf ?? '') ?>">
            <input type="hidden" name="action" value="delete_helper">
            <button class="secondary" type="submit">Delete this helper file</button>
        </form>
    </div>
    <div class="slips">
        <?php foreach ($slips as $slip): ?>
            <article class="slip">
                <strong>Lumina</strong> <small>SCHOOL PORTAL</small>
                <h3><?= e($slip['kind']) ?> login</h3>
                <dl>
                    <div><dt>Name</dt><dd><?= e($slip['name']) ?></dd></div>
                    <div><dt>Class / child</dt><dd><?= e($slip['detail']) ?></dd></div>
                    <div><dt>Login ID</dt><dd class="id"><?= e($slip['login_id']) ?></dd></div>
                    <div><dt>Temporary password</dt><dd class="pw"><?= e($slip['password']) ?></dd></div>
                </dl>
                <p>Sign in to Lumina with this Login ID. Set a new password at first sign-in. Keep this slip private.</p>
            </article>
        <?php endforeach; ?>
    </div>
<?php elseif ($deleted): ?>
    <div class="card"><h1>Helper deleted ✅</h1><p>You can close this page and go back to Lumina.</p></div>
<?php elseif (!$admin): ?>
    <div class="card">
        <h1>Create student + parent IDs</h1>
        <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
        <p>Please sign in to <strong>Lumina as administrator</strong> first (same browser), then refresh this page.</p>
        <p><a href="index.php">Open Lumina sign-in →</a></p>
    </div>
<?php else: ?>
    <div class="card">
        <h1>Create student + parent IDs</h1>
        <p>One click makes <strong>both</strong>: the student's STU login and the parent's PAR login for the same child.</p>
        <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
        <?php if (!$students): ?>
            <p class="note">No students found yet. Add the student in Lumina → Students first, then come back here.</p>
        <?php else: ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e($csrf ?? '') ?>">
            <input type="hidden" name="action" value="create_both">
            <label for="student_id">Child</label>
            <select id="student_id" name="student_id" required>
                <option value="">Choose student…</option>
                <?php foreach ($students as $s): ?>
                    <option value="<?= (int) $s['id'] ?>">
                        <?= e($s['full_name']) ?> — <?= e($s['class_name']) ?> <?= e($s['section']) ?> (<?= e((string) $s['student_code']) ?>)<?= $s['student_account_id'] ? ' · student login exists' : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <label for="parent_email">Parent email</label>
            <input id="parent_email" name="parent_email" type="email" required placeholder="parent@example.com">
            <label for="parent_name">Parent name <span style="color:#888">(optional)</span></label>
            <input id="parent_name" name="parent_name" type="text" placeholder="Leave empty to use guardian name">
            <label for="student_password">Student temporary password <span style="color:#888">(optional)</span></label>
            <input id="student_password" name="student_password" type="text" placeholder="Leave empty — made for you">
            <label for="parent_password">Parent temporary password <span style="color:#888">(optional)</span></label>
            <input id="parent_password" name="parent_password" type="text" placeholder="Leave empty — made for you">
            <button type="submit">Create student + parent IDs</button>
        </form>
        <?php endif; ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e($csrf ?? '') ?>">
            <input type="hidden" name="action" value="delete_helper">
            <button class="secondary" type="submit">Delete this helper file</button>
        </form>
    </div>
<?php endif; ?>
</body>
</html>
