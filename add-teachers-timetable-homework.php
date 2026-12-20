<?php
declare(strict_types=1);
/*
 * Lumina — one click: add 25 teachers, build the timetable, assign homework.
 * 1. This file sits in your Lumina folder in htdocs (same folder as index.php).
 * 2. Sign in to Lumina as administrator in the same browser.
 * 3. Open add-teachers-timetable-homework.php and click the big button.
 * Safe to run again: existing demo teachers/homework are skipped, and the
 * timetable slots are refreshed without double-booking any teacher.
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

$error = '';
$done = null;
$deleted = false;
$admin = null;
$classList = [];

$teacherData = [
    ['Ayesha Khan', 'English'], ['Bilal Ahmed', 'Maths'], ['Fatima Noor', 'Science'],
    ['Hassan Raza', 'Urdu'], ['Maryam Iqbal', 'English'], ['Usman Tariq', 'Maths'],
    ['Zainab Ali', 'Science'], ['Ali Hamza', 'Computer'], ['Hira Shahid', 'Social Studies'],
    ['Omar Farooq', 'Islamiat'], ['Noor Fatima', 'English'], ['Ahmed Sheikh', 'Maths'],
    ['Iqra Bibi', 'Science'], ['Hamza Malik', 'Computer'], ['Sana Tariq', 'Urdu'],
    ['Danish Iqbal', 'Social Studies'], ['Mahnoor Aslam', 'English'], ['Shahzaib Khan', 'Maths'],
    ['Amna Zahid', 'Science'], ['Faisal Mahmood', 'Islamiat'], ['Khadija Noor', 'Computer'],
    ['Talha Rehman', 'Urdu'], ['Rabia Anwar', 'Social Studies'], ['Waqas Akram', 'Maths'],
    ['Eman Fatima', 'English'],
];
$subjects = ['English', 'Maths', 'Science', 'Urdu', 'Computer', 'Social Studies', 'Islamiat'];
$homeworkBank = [
    'English' => ['Reading comprehension', 'Read the story on page 24 and answer questions 1-5 in your notebook.'],
    'Maths' => ['Practice sums', 'Solve exercise 4.2, questions 1-10. Show your working neatly.'],
    'Science' => ['Chapter notes', 'Write short notes on today\'s chapter and draw one labelled diagram.'],
    'Urdu' => ['Khushkhati practice', 'Write one page of neat handwriting from the lesson and learn 10 new words.'],
    'Computer' => ['Computer basics', 'Write 10 lines on uses of a computer in daily life.'],
    'Social Studies' => ['Map work', 'Draw and label the map from today\'s lesson in your notebook.'],
    'Islamiat' => ['Lesson revision', 'Revise today\'s lesson and write its main points in 8-10 lines.'],
];

try {
    require __DIR__ . '/database.php'; // provides $conn, auditLog(), and all tables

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

    if ($admin) {
        $rows = $conn->query(
            "SELECT class_name, section, COUNT(*) AS students FROM students
             GROUP BY class_name, section ORDER BY class_name, section"
        )->fetch_all(MYSQLI_ASSOC);
        foreach ($rows as $row) {
            $classList[] = ['class_name' => $row['class_name'], 'section' => $row['section'],
                            'students' => (int) $row['students']];
        }
        if (!$classList) {
            for ($grade = 1; $grade <= 10; $grade++) {
                $classList[] = ['class_name' => 'Grade ' . $grade, 'section' => 'A', 'students' => 0];
            }
        }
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
                $error = 'Could not delete automatically — please delete add-teachers-timetable-homework.php yourself.';
            }
        } elseif (($_POST['action'] ?? '') === 'run_setup') {
            $conn->begin_transaction();
            try {
                /* ---------- 1) 25 teachers ---------- */
                $teachersBySubject = [];
                $createdTeachers = [];
                $existingTeachers = 0;
                foreach ($teacherData as $i => [$name, $subject]) {
                    $email = 'teacher' . str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT) . '@lumina.school';
                    $stmt = $conn->prepare('SELECT id, name, login_id, subject FROM users WHERE email = ? LIMIT 1');
                    $stmt->bind_param('s', $email);
                    $stmt->execute();
                    $found = $stmt->get_result()->fetch_assoc();
                    if ($found) {
                        $existingTeachers++;
                        $teachersBySubject[$found['subject']][] = $found;
                        continue;
                    }
                    $password = 'Lumina-' . random_int(100000, 999999);
                    $hash = password_hash($password, PASSWORD_DEFAULT);
                    $stmt = $conn->prepare(
                        "INSERT INTO users (name, email, role, subject, password_hash, must_change_password)
                         VALUES (?, ?, 'teacher', ?, ?, 1)"
                    );
                    $stmt->bind_param('ssss', $name, $email, $subject, $hash);
                    $stmt->execute();
                    $teacherId = (int) $conn->insert_id;
                    $loginId = 'TCH' . str_pad((string) $teacherId, 6, '0', STR_PAD_LEFT);
                    $update = $conn->prepare('UPDATE users SET login_id = ? WHERE id = ?');
                    $update->bind_param('si', $loginId, $teacherId);
                    $update->execute();
                    $teacher = ['id' => $teacherId, 'name' => $name, 'login_id' => $loginId, 'subject' => $subject];
                    $teachersBySubject[$subject][] = $teacher;
                    $createdTeachers[] = $teacher + ['password' => $password, 'email' => $email];
                }
                /* Also use any other existing teachers for timetable slots. */
                $others = $conn->query(
                    "SELECT id, name, login_id, subject FROM users WHERE role = 'teacher'
                     AND email NOT LIKE 'teacher%@lumina.school'"
                )->fetch_all(MYSQLI_ASSOC);
                foreach ($others as $teacher) {
                    if (in_array($teacher['subject'], $subjects, true)) {
                        $teachersBySubject[$teacher['subject']][] = $teacher;
                    }
                }

                /* ---------- 2) Timetable Mon-Sat, 6 periods, no double-booking ---------- */
                $periodTimes = [
                    1 => ['08:00', '08:45'], 2 => ['08:45', '09:30'], 3 => ['09:30', '10:15'],
                    4 => ['10:45', '11:30'], 5 => ['11:30', '12:15'], 6 => ['12:15', '13:00'],
                ];
                $booked = []; // "day-period-teacherId" => true
                $load = [];   // teacherId => lessons assigned (for fair sharing)
                $lessonCount = 0;
                $upsert = $conn->prepare(
                    'INSERT INTO timetable_entries
                        (class_name, section, day_of_week, period_no, subject, teacher_id, start_time, end_time, room, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE subject = VALUES(subject), teacher_id = VALUES(teacher_id),
                        start_time = VALUES(start_time), end_time = VALUES(end_time), room = VALUES(room)'
                );
                foreach ($classList as $classIndex => $class) {
                    for ($day = 1; $day <= 6; $day++) {
                        for ($period = 1; $period <= 6; $period++) {
                            /* Rotate subjects so every class gets a balanced week. */
                            $subject = $subjects[($classIndex + $day + $period) % count($subjects)];
                            /* Pick the free teacher of this subject with the lightest load. */
                            $teacherId = null;
                            $bestLoad = PHP_INT_MAX;
                            foreach ($teachersBySubject[$subject] ?? [] as $candidate) {
                                $key = $day . '-' . $period . '-' . $candidate['id'];
                                $candidateLoad = $load[(int) $candidate['id']] ?? 0;
                                if (!isset($booked[$key]) && $candidateLoad < $bestLoad) {
                                    $bestLoad = $candidateLoad;
                                    $teacherId = (int) $candidate['id'];
                                }
                            }
                            if ($teacherId === null) {
                                /* Fall back to any free teacher so the lesson still has one. */
                                foreach ($teachersBySubject as $pool) {
                                    foreach ($pool as $candidate) {
                                        $key = $day . '-' . $period . '-' . $candidate['id'];
                                        $candidateLoad = $load[(int) $candidate['id']] ?? 0;
                                        if (!isset($booked[$key]) && $candidateLoad < $bestLoad) {
                                            $bestLoad = $candidateLoad;
                                            $teacherId = (int) $candidate['id'];
                                        }
                                    }
                                }
                            }
                            if ($teacherId !== null) {
                                $booked[$day . '-' . $period . '-' . $teacherId] = true;
                                $load[$teacherId] = ($load[$teacherId] ?? 0) + 1;
                            }
                            $room = 'Room ' . (101 + $classIndex);
                            $adminId = (int) $admin['id'];
                            $upsert->bind_param(
                                'ssiisisssi',
                                $class['class_name'], $class['section'], $day, $period, $subject,
                                $teacherId, $periodTimes[$period][0], $periodTimes[$period][1], $room, $adminId
                            );
                            $upsert->execute();
                            $lessonCount++;
                        }
                    }
                }

                /* ---------- 3) Homework for every class ---------- */
                $homeworkCreated = 0;
                $homeworkSkipped = 0;
                $insertHw = $conn->prepare(
                    'INSERT INTO assignments (title, subject, class_name, section, description, due_date, created_by)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $existsHw = $conn->prepare(
                    'SELECT id FROM assignments WHERE title = ? AND class_name = ? AND section = ? AND due_date = ? LIMIT 1'
                );
                foreach ($classList as $classIndex => $class) {
                    foreach ($subjects as $subjectIndex => $subject) {
                        [$title, $description] = $homeworkBank[$subject];
                        $fullTitle = $subject . ': ' . $title;
                        $dueDate = date('Y-m-d', strtotime('+' . (1 + (($classIndex + $subjectIndex) % 5)) . ' days'));
                        $existsHw->bind_param('ssss', $fullTitle, $class['class_name'], $class['section'], $dueDate);
                        $existsHw->execute();
                        if ($existsHw->get_result()->fetch_assoc()) {
                            $homeworkSkipped++;
                            continue;
                        }
                        /* Homework is set by a teacher of that subject when possible. */
                        $creatorId = (int) ($teachersBySubject[$subject][0]['id'] ?? $admin['id']);
                        $insertHw->bind_param(
                            'ssssssi', $fullTitle, $subject, $class['class_name'], $class['section'],
                            $description, $dueDate, $creatorId
                        );
                        $insertHw->execute();
                        $homeworkCreated++;
                    }
                }

                $conn->commit();
                if (function_exists('auditLog')) {
                    auditLog($conn, (int) $admin['id'], 'demo_setup_run',
                        count($createdTeachers) . ' teachers, ' . $lessonCount . ' lessons, ' . $homeworkCreated . ' homework');
                }
                $done = [
                    'teachers_created' => $createdTeachers,
                    'teachers_existing' => $existingTeachers,
                    'lessons' => $lessonCount,
                    'classes' => $classList,
                    'homework_created' => $homeworkCreated,
                    'homework_skipped' => $homeworkSkipped,
                ];
            } catch (Throwable $ex) {
                $conn->rollback();
                $error = 'Something went wrong, nothing was saved: ' . $ex->getMessage();
            }
        }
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
<title>Lumina — teachers, timetable & homework setup</title>
<style>
body{font-family:system-ui,Arial,sans-serif;background:#f4f4f8;color:#17171d;margin:0;padding:24px}
.card{max-width:760px;margin:0 auto 16px;background:#fff;border-radius:16px;padding:24px;box-shadow:0 8px 30px rgba(0,0,0,.08)}
button{background:#7948f4;color:#fff;border:0;border-radius:10px;padding:13px 20px;font-size:16px;font-weight:700;cursor:pointer;margin-top:14px}
button.secondary{background:#eee;color:#17171d;font-size:14px}
.error{background:#ffecec;border:1px solid #f3b3b3;padding:12px;border-radius:10px}
.note{background:#eef7f1;border:1px solid #bfe3cd;padding:12px;border-radius:10px}
table{width:100%;border-collapse:collapse;font-size:14px}
th,td{text-align:left;padding:8px;border-bottom:1px solid #efeff4}
.mono{font-family:ui-monospace,monospace}
@media print{body{background:#fff;padding:0}.no-print{display:none!important}.card{box-shadow:none}}
</style>
</head>
<body>
<?php if ($done): ?>
    <div class="card">
        <h1>✅ Done!</h1>
        <p class="note">
            <strong><?= count($done['teachers_created']) ?> teachers added</strong>
            <?php if ($done['teachers_existing']): ?>(<?= $done['teachers_existing'] ?> already existed)<?php endif; ?> ·
            <strong><?= $done['lessons'] ?> timetable lessons</strong> for <?= count($done['classes']) ?> class(es), Monday–Saturday ·
            <strong><?= $done['homework_created'] ?> homework assignments</strong> given to students
            <?php if ($done['homework_skipped']): ?>(<?= $done['homework_skipped'] ?> already existed)<?php endif; ?>.
        </p>
        <p>See them in Lumina: <strong>Teachers</strong>, <strong>Timetable</strong> and <strong>Homework</strong>. Students and parents can already see their timetable and homework.</p>
        <?php if ($done['teachers_created']): ?>
            <h2>New teacher logins — print this page</h2>
            <table>
                <tr><th>Teacher</th><th>Subject</th><th>Login ID</th><th>Temporary password</th></tr>
                <?php foreach ($done['teachers_created'] as $t): ?>
                    <tr>
                        <td><?= e($t['name']) ?></td><td><?= e($t['subject']) ?></td>
                        <td class="mono"><?= e($t['login_id']) ?></td><td class="mono"><?= e($t['password']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </table>
            <p>Each teacher must set a new password at first sign-in.</p>
        <?php endif; ?>
        <div class="no-print">
            <button type="button" onclick="window.print()">🖨 Print teacher logins</button>
            <form method="post" style="display:inline">
                <input type="hidden" name="csrf_token" value="<?= e($csrf ?? '') ?>">
                <input type="hidden" name="action" value="delete_helper">
                <button class="secondary" type="submit">Delete this helper file</button>
            </form>
            <p><a href="index.php?view=timetable">Open timetable →</a> · <a href="index.php?view=homework">Open homework →</a></p>
        </div>
    </div>
<?php elseif ($deleted): ?>
    <div class="card"><h1>Helper deleted ✅</h1><p>Go back to Lumina — teachers, timetable and homework are ready.</p></div>
<?php elseif (!$admin): ?>
    <div class="card">
        <h1>Teachers, timetable & homework</h1>
        <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
        <p>Please sign in to <strong>Lumina as administrator</strong> first (same browser), then refresh this page.</p>
        <p><a href="index.php">Open Lumina sign-in →</a></p>
    </div>
<?php else: ?>
    <div class="card">
        <h1>Add 25 teachers, timetable & homework</h1>
        <?php if ($error): ?><p class="error"><?= e($error) ?></p><?php endif; ?>
        <p>One click will:</p>
        <ul>
            <li>Add <strong>25 teachers</strong> (English, Maths, Science, Urdu, Computer, Social Studies, Islamiat) with TCH login IDs</li>
            <li>Build a <strong>Monday–Saturday timetable</strong> (6 periods a day) for
                <?= count($classList) ?> class(es):
                <?= e(implode(', ', array_map(static fn($c) => $c['class_name'] . ' ' . $c['section'], $classList))) ?>
                — no teacher is double-booked</li>
            <li>Assign <strong>homework in every subject</strong> to each class, due over the next few days</li>
        </ul>
        <p>Safe to run again — nothing gets duplicated.</p>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e($csrf ?? '') ?>">
            <input type="hidden" name="action" value="run_setup">
            <button type="submit">▶ Add teachers, timetable & homework</button>
        </form>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= e($csrf ?? '') ?>">
            <input type="hidden" name="action" value="delete_helper">
            <button class="secondary" type="submit">Delete this helper file</button>
        </form>
    </div>
<?php endif; ?>
</body>
</html>
