# Lumina — School Portal (InfinityFree-ready final)

## Put Lumina on your InfinityFree domain (do this once)

1. InfinityFree control panel -> **MySQL Databases** -> create a database
   named `lumina`. Note the 4 values shown there: MySQL Hostname, Username,
   Password, Database Name.
2. In the file manager open your domain's **`htdocs`** folder, upload
   `lumina-infinityfree-final.zip`, and **Extract** it there (leave the
   extract-to folder empty). You should see `index.php`, `ai.php`,
   `assets/` and the other files directly inside `htdocs` — not inside
   another folder.
3. Edit **`db-config.php`** in `htdocs`: replace the 4 `PASTE_...` words
   with your MySQL values from step 1. Save.
4. Get a free AI key at https://console.groq.com/keys, then edit
   **`ai-config.php`** and paste the key on the `api_key` line. Save.
   (The AI model is already set: `openai/gpt-oss-120b`, with
   `openai/gpt-oss-20b` as automatic backup.)
5. Open your domain, create the administrator account, and sign in.
   The first admin visit automatically adds the 25 teachers, the
   Mon-Sat timetable, homework and this month's fee/salary slips;
   teacher passwords appear under **Login slips**.
6. Test the AI: ask "how many students?" (instant) and
   "make a study plan for Grade 8 Maths" (cloud AI). Or tap the
   **mic button** in the AI chat and speak — tap **EN / اردو** to
   switch voice language between English and Urdu. Words appear in
   the box first so you can check them, then press Send. Voice
   typing needs Chrome/Edge on the https domain.

> **Important:** after steps 3-4, never upload/extract this zip over
> Lumina again — it contains blank `db-config.php` / `ai-config.php`
> placeholders and would erase your filled-in settings. Future updates
> will leave those two files out. Never share those two files or send
> your password/key to anyone (screenshots: hide them).

The neon artwork is on the **left side** of the sign-in page (top banner
on phones) and in the sidebar; it ships inside `assets/`, so nothing
extra to upload. Free Groq limits apply (about 30 AI requests/minute);
if you see a "free AI limit" message, wait about a minute. Instant
answers still work without the key.

---

A PHP + MySQL school portal with student records, teacher accounts, daily
attendance, **fees**, **exams & report cards**, a **timetable**, a
**parent and student portals with marks/attendance graphs**, a notice board, an activity
log, and an AI assistant that can add/edit records, mark attendance, manage
fees and results, and draft school documents — always with a
confirmation card before anything is saved.

## What's new in this upgrade

**Portal**
- **Timetable** — weekly grid (Monday–Saturday) per class/section with
  subject, teacher, times and room; teacher double-booking is blocked;
  teachers see "your lessons today"; today is highlighted.
- **Parent portal** — administrators create a parent account from any
  student's row in **Students** (⚑ button). Parents sign in with their
  `PAR…` login ID and see only their own child(ren): attendance, fee
  balance/invoices, exam results, parent notices and the class timetable.
  View-only; one account can be linked to several children; parents cannot
  see other students. Manage/reset/delete parent accounts under **Teachers**.
  Notices can be addressed to Parents or Students.
- **Student logins + graphs** — administrators create a student login from any
  student's row in **Students** (🎓 button), or for a whole class at once
  ("Student logins (whole class)"). Students sign in with their **STU ID**
  (e.g. `STU000012`) and see only their own **marks graph** (average % by
  subject, strongest/weakest), **attendance graph** (donut + month-by-month),
  fee balance, notices and timetable. Parents see the same graphs for their
  child. Staff dashboard also shows attendance (last 7 days) and subject
  marks graphs.
- **Homework & assignments** — teachers/admins set homework per class/section
  with a due date (**Homework** in the menu, or ask the AI: "Set Maths
  homework for Grade 8 A due Friday: …"). Students submit answers online from
  their STU-ID login; teachers grade with feedback; parents see homework,
  submission status and grades. Overdue work is highlighted.
- **Printable login slips** — creating a student/parent account (or resetting
  a password, or bulk-creating student logins) opens **Login slips** with
  ready-to-print slips showing name, class/child, Login ID and temporary
  password. Print, cut, and hand one to each student/parent. The slips page
  also lists ID-only slips for existing accounts (write the password in).
- **Fees** (administrators) — generate invoices for a whole class/section or
  the school, record full/partial payments (cash/bank/card/online), waive or
  delete invoices, overdue tracking, dashboard totals and printable receipts.
- **Exams & results** — create exams per class/subject, enter marks in bulk
  (with absentees), class statistics (average, highest, pass %), grades
  (A+–F) and printable student report cards with overall percentage.
- **Attendance** — mark present/absent/late/leave by class and date, with daily
  summaries on the dashboard.
- **Student directory** — search (name, ID, guardian, phone), filter by class /
  section, sort, pagination, **edit records**, **CSV bulk import** (duplicates
  skipped) and **CSV export** (administrators).
- **Dashboard insights** — attendance today, students added this week, class
  sizes, guardian-contact completeness.
- **Notice board** — administrators publish announcements for everyone,
  teachers, administrators, parents, or students.
- **Activity log** (administrators) — sign-ins and every record change,
  including AI-confirmed actions.
- **Accounts & security** — change your own password, forced password change
  for temporary teacher passwords, login throttling (5 failures → 15-minute
  pause), last sign-in times, 8-hour idle sign-out, security headers.
- **Usability** — dark mode, print-friendly pages, larger readable text,
  global student search (press `/`), teacher search.

**AI assistant**
- New tools: fees (summary, invoice search, generate invoices, record
  payments), exams (create, enter marks, report cards), edit students,
  mark attendance (whole class + exceptions),
  publish notices, class sizes, attendance summaries, record-quality checks,
  teacher search and recent activity.
- **Instant answers** for common questions ("how many students?", "find Sara",
  "today's attendance") straight from the database — they work even if the
  model is offline.
- Also drafts guardian messages, notices, lessons, quizzes and report
  comments; replies in English/Urdu/mix.
- Widget: model status indicator, expandable panel, copy button, retry,
  stop button, voice input (supported browsers), follow-up suggestions,
  Ctrl+K to open, Esc to close.
- Works with **local Ollama** (default, private) or any **OpenAI-compatible
  cloud API**, with an optional fallback model and automatic retry.

## Setup (XAMPP)

1. Copy this folder into `htdocs` (the neon background image is included
   in `assets/`). For InfinityFree use the steps at the top of this file;
   that first-install zip contains blank config placeholders, so do not
   extract it over a Lumina that already has your settings filled in.
2. Start **Apache** and **MySQL** in XAMPP.
3. Open `http://localhost/<folder>/index.php` and sign in as administrator.
   New tables (attendance, fees, exams, timetable, homework, salary slips,
   teacher attendance, settings) are created automatically — your existing
   students and accounts are kept. The first admin visit also creates the
   25 teachers, timetable, homework, and this month's fee/salary slips.
4. For the AI, install [Ollama](https://ollama.com), run
   `ollama pull llama3.2`, and keep it running. The defaults work with no
   config file; to change the model or use a cloud API, copy
   `ai-config.example.php` to `ai-config.php` and edit that copy.

If your MySQL is not the XAMPP default (root, empty password, database
`cogie_login`), copy `db-config.example.php` to `db-config.php` and put your
settings there — updates will never overwrite that file. Database settings
can also be overridden with environment variables
`COGIE_DB_HOST`, `COGIE_DB_USER`, `COGIE_DB_PASSWORD`, `COGIE_DB_NAME`,
`COGIE_DB_PORT` (useful on a real server instead of XAMPP defaults).
The school timezone defaults to `Asia/Karachi`; set `COGIE_TIMEZONE`
(e.g. `Europe/London`) if your school is elsewhere, so attendance dates and
timestamps are correct.

## AI configuration (`ai-config.php`)

| Setting | Meaning |
|---|---|
| `base_url` | `http://127.0.0.1:11434` for local Ollama, or a cloud API base |
| `model` | e.g. `llama3.2:latest` (a bigger model such as `qwen2.5:7b` follows tool instructions better) |
| `fallback_model` | Optional second model if the first fails |
| `api_key` | Only for cloud APIs; leave empty for Ollama |
| `temperature` | `0.2` = accurate with records |
| `rate_limit` | Chat messages per user per 10 minutes |

> **Privacy:** with local Ollama, student data never leaves your computer.
> With a cloud API, chat text and looked-up records are sent to that provider.
> `ai-config.php` is in `.gitignore` — never commit an API key.

## Quick setup: 25 teachers + timetable + homework

This now happens **automatically**: the first time an administrator opens
Lumina after installing this upgrade, it adds 25 teachers with TCH login
IDs (passwords appear under **Login slips**), builds a Monday–Saturday
timetable for your classes (no teacher double-booked), and assigns
homework in every subject. It runs only once.
(`add-teachers-timetable-homework.php` remains as a manual re-run page.)
`create-student-parent-ids.php` similarly creates one student + parent ID.

## CSV import format

```csv
full_name,class_name,section,date_of_birth,guardian_name,guardian_phone
Sara Khan,Grade 8,B,2012-03-14,Ali Khan,0300-1234567
```

`full_name`, `class_name` and `section` are required; dates are `YYYY-MM-DD`.
A sample file (`sample-students.csv`) is included. Max 500 rows per import.

## Try asking the AI

- "Add Sara Khan, Grade 8 B, guardian Ali Khan 0300-1234567"
- "Mark Grade 8 A present today, Sara Khan absent, Ali Raza late"
- "Move STU000012 to Grade 9 A"
- "Generate December fee invoices of Rs 5,000 for Grade 8, due Dec 20"
- "Record a Rs 5,000 cash payment for Sara Khan's December fee" (search first)
- "Create a Maths mid-term for Grade 8 on Friday, out of 100"
- "Enter marks: Sara 85, Ali 72, Fatima absent" · "Show Sara's report card"
- "Show the Grade 8 B timetable" · "Add Maths for Grade 8 B on Monday period 1 with Miss Zara"
- "How many students in each class?" · "Check record quality"
- "Draft a message to parents about Friday's parent-teacher meeting"
- "Make a 10-question quiz on fractions for Grade 6"
- **Strong AI analysis:** "School analytics" · "Which class is weakest in Maths?"
  · "Attendance risk" · "Fee defaulters" · "Top performers" ·
  "Analyse Sara Khan and make an improvement plan"
- "Teacher attendance" · "Salary slips" · "Monthly fee slips"
- **Parents/students:** "How is my progress?" · "Make a study plan" ·
  "Explain fractions simply, then quiz me"

For the strongest AI, pull a bigger Ollama model (`ollama pull qwen2.5:14b`)
and set it as `model` in `ai-config.php` — see the notes in that file.


## IDs for everyone, monthly slips, teacher attendance

- **Login slips → Make IDs for everyone**: creates every missing student
  and parent login in one click and shows printable slips for teachers,
  students and parents. **New passwords for everyone + print** resets
  every teacher/student/parent password and prints fresh slips.
- **Monthly fee slips (automatic)**: each month every student gets a
  "Monthly fee" invoice (default Rs 5,000, due on the 10th — or a week
  after creation if made later in the month). Change the
  amount in Fees, and print slips from **Fees → Print fee slips**.
- **Teacher salary slips (automatic)**: each month every teacher gets a
  salary slip (default Rs 30,000, or their own salary set in Teachers).
  Print from **Teachers → Print salary slips**, mark paid when given.
- **Teacher attendance**: Attendance → Teachers tab (admin). Days
  present/absent show on the salary slip.
- **Phone mode**: normal scrolling, swipeable menu with big tap targets,
  stacked cards, tables scroll sideways.
- The timetable makes itself for any class that does not have one.


## 🎬 Guide Video

Watch the AI guide video explaining the aim of this website, its main features and how to use it: `Lumina-guide.mp4` (attached in the repository Releases / guide video file).
