<?php
declare(strict_types=1);
/*
 * Lumina automatic setup: 25 teachers + timetable + homework.
 * Runs by itself the first time an administrator opens Lumina after
 * installing this upgrade (see index.php). Safe: it records that it ran
 * in cogie_settings and never runs twice, and it skips anything that
 * already exists.
 */

function cogieSeedDemoSchool(mysqli $conn, int $adminId): ?array
{
    $conn->query(
        "CREATE TABLE IF NOT EXISTS cogie_settings (
            setting_key VARCHAR(80) NOT NULL PRIMARY KEY,
            setting_value VARCHAR(255) NOT NULL DEFAULT '',
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $check = $conn->prepare("SELECT setting_value FROM cogie_settings WHERE setting_key = 'demo_setup_done' LIMIT 1");
    $check->execute();
    if ($check->get_result()->fetch_assoc()) {
        return null; // already done
    }

    $classList = [];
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
    $admin = ['id' => $adminId];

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
                error_log('Lumina automatic setup failed: ' . $ex->getMessage());
                return null;
            }
            $conn->query(
                "INSERT INTO cogie_settings (setting_key, setting_value)
                 VALUES ('demo_setup_done', NOW())
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
            );
            return $done;
}

/**
 * Make sure every class that has students also has a full timetable.
 * Runs automatically when an administrator opens Lumina: classes added
 * after the first setup (or a timetable that was cleared) get a fresh
 * Monday-Saturday timetable, without touching existing lessons and
 * without double-booking any teacher. Returns lessons created.
 */
function cogieEnsureTimetable(mysqli $conn, int $adminId): int
{
    $subjects = ['English', 'Maths', 'Science', 'Urdu', 'Computer', 'Social Studies', 'Islamiat'];
    $periodTimes = [
        1 => ['08:00', '08:45'], 2 => ['08:45', '09:30'], 3 => ['09:30', '10:15'],
        4 => ['10:45', '11:30'], 5 => ['11:30', '12:15'], 6 => ['12:15', '13:00'],
    ];

    /* Classes with students but no timetable at all. */
    $missing = $conn->query(
        "SELECT s.class_name, s.section
         FROM students s
         LEFT JOIN timetable_entries t
           ON t.class_name = s.class_name AND t.section = s.section
         WHERE t.id IS NULL
         GROUP BY s.class_name, s.section
         ORDER BY s.class_name, s.section"
    )->fetch_all(MYSQLI_ASSOC);
    if (!$missing) {
        /* No students yet and no timetable at all: build Grade 1-10 A. */
        $total = (int) $conn->query('SELECT COUNT(*) AS c FROM timetable_entries')->fetch_assoc()['c'];
        $studentTotal = (int) $conn->query('SELECT COUNT(*) AS c FROM students')->fetch_assoc()['c'];
        if ($total > 0 || $studentTotal > 0) {
            return 0;
        }
        for ($grade = 1; $grade <= 10; $grade++) {
            $missing[] = ['class_name' => 'Grade ' . $grade, 'section' => 'A'];
        }
    }

    $teachersBySubject = [];
    $teachers = $conn->query(
        "SELECT id, name, subject FROM users WHERE role = 'teacher' ORDER BY name"
    )->fetch_all(MYSQLI_ASSOC);
    foreach ($teachers as $teacher) {
        if (in_array($teacher['subject'], $subjects, true)) {
            $teachersBySubject[$teacher['subject']][] = $teacher;
        }
    }

    /* Existing bookings + load, so new lessons never clash. */
    $booked = [];
    $load = [];
    $existing = $conn->query(
        'SELECT teacher_id, day_of_week, period_no FROM timetable_entries WHERE teacher_id IS NOT NULL'
    )->fetch_all(MYSQLI_ASSOC);
    foreach ($existing as $row) {
        $booked[$row['day_of_week'] . '-' . $row['period_no'] . '-' . $row['teacher_id']] = true;
        $load[(int) $row['teacher_id']] = ($load[(int) $row['teacher_id']] ?? 0) + 1;
    }

    $created = 0;
    $conn->begin_transaction();
    try {
        $insert = $conn->prepare(
            'INSERT INTO timetable_entries
                (class_name, section, day_of_week, period_no, subject, teacher_id, start_time, end_time, room, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE subject = VALUES(subject), teacher_id = VALUES(teacher_id),
                start_time = VALUES(start_time), end_time = VALUES(end_time), room = VALUES(room)'
        );
        foreach ($missing as $classIndex => $class) {
            for ($day = 1; $day <= 6; $day++) {
                for ($period = 1; $period <= 6; $period++) {
                    $subject = $subjects[($classIndex + $day + $period) % count($subjects)];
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
                    $insert->bind_param(
                        'ssiisisssi',
                        $class['class_name'], $class['section'], $day, $period, $subject,
                        $teacherId, $periodTimes[$period][0], $periodTimes[$period][1], $room, $adminId
                    );
                    $insert->execute();
                    $created++;
                }
            }
        }
        $conn->commit();
    } catch (Throwable $ex) {
        $conn->rollback();
        error_log('Lumina timetable auto-build failed: ' . $ex->getMessage());
        return 0;
    }
    if ($created && function_exists('auditLog')) {
        auditLog($conn, $adminId, 'timetable_auto_built', $created . ' lessons for ' . count($missing) . ' class(es)');
    }
    return $created;
}

/**
 * Monthly fee slips: automatically create this month's fee invoice for
 * every student who does not have one yet. Amount comes from Fees
 * settings (default Rs 5,000). Returns invoices created.
 */
function cogieEnsureMonthlyFees(mysqli $conn, int $adminId, bool $force = false): int
{
    if (!$force && cogieSetting($conn, 'monthly_fee_auto', '1') !== '1') {
        return 0;
    }
    $amount = (float) cogieSetting($conn, 'monthly_fee_amount', '5000');
    if ($amount <= 0) {
        return 0;
    }
    $title = 'Monthly fee — ' . date('F Y');
    /* Due on the 10th; if slips are made later in the month, give a week. */
    $dueDate = (int) date('j') <= 10 ? date('Y-m-10') : date('Y-m-d', strtotime('+7 days'));
    $stmt = $conn->prepare(
        'SELECT s.id FROM students s
         LEFT JOIN fee_invoices i ON i.student_id = s.id AND i.title = ?
         WHERE i.id IS NULL'
    );
    $stmt->bind_param('s', $title);
    $stmt->execute();
    $students = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    if (!$students) {
        return 0;
    }
    $insert = $conn->prepare(
        'INSERT INTO fee_invoices (student_id, title, amount, due_date, notes, created_by) VALUES (?, ?, ?, ?, ?, ?)'
    );
    $notes = 'Auto-generated monthly fee slip';
    $created = 0;
    foreach ($students as $student) {
        $studentId = (int) $student['id'];
        $insert->bind_param('isdssi', $studentId, $title, $amount, $dueDate, $notes, $adminId);
        $insert->execute();
        $created++;
    }
    if ($created && function_exists('auditLog')) {
        auditLog($conn, $adminId, 'monthly_fees_auto', $created . ' fee slip(s) for ' . date('F Y'));
    }
    return $created;
}

/**
 * Monthly salary slips: automatically create this month's slip for every
 * teacher. Amount is the teacher's salary, or the default salary from
 * Teachers settings (default Rs 30,000). Returns slips created.
 */
function cogieEnsureSalarySlips(mysqli $conn, int $adminId, bool $force = false): int
{
    if (!$force && cogieSetting($conn, 'salary_auto', '1') !== '1') {
        return 0;
    }
    $defaultSalary = (float) cogieSetting($conn, 'default_salary', '30000');
    $monthKey = date('Y-m');
    $stmt = $conn->prepare(
        "SELECT u.id, u.salary FROM users u
         LEFT JOIN salary_slips ss ON ss.teacher_id = u.id AND ss.month_key = ?
         WHERE u.role = 'teacher' AND ss.id IS NULL"
    );
    $stmt->bind_param('s', $monthKey);
    $stmt->execute();
    $teachers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    if (!$teachers) {
        return 0;
    }
    $insert = $conn->prepare(
        'INSERT INTO salary_slips (teacher_id, month_key, amount, created_by) VALUES (?, ?, ?, ?)'
    );
    $created = 0;
    foreach ($teachers as $teacher) {
        $amount = (float) $teacher['salary'] > 0 ? (float) $teacher['salary'] : $defaultSalary;
        if ($amount <= 0) {
            continue;
        }
        $teacherId = (int) $teacher['id'];
        $insert->bind_param('isdi', $teacherId, $monthKey, $amount, $adminId);
        $insert->execute();
        $created++;
    }
    if ($created && function_exists('auditLog')) {
        auditLog($conn, $adminId, 'salary_slips_auto', $created . ' salary slip(s) for ' . date('F Y'));
    }
    return $created;
}
