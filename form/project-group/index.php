<?php
/*
 * Public form: student project group registration.
 * URL: /form/project-group/
 *
 * Saves into project_groups + project_group_members
 * (see db/migration_012_create_project_groups.sql).
 * All text is stored in CAPITALS; the browser converts as the student types and
 * the server converts again before saving.
 */
session_start();
require_once __DIR__ . '/../../Admin/dbconfig.php';
// Throw on DB errors so a failed insert rolls the whole group back.
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

const MAX_MEMBERS = 7;
const MIN_MEMBERS = 1;

if (empty($_SESSION['pg_csrf'])) {
    $_SESSION['pg_csrf'] = bin2hex(random_bytes(32));
}

function pg_upper($value)
{
    $value = preg_replace('/\s+/u', ' ', trim((string) $value));
    return function_exists('mb_strtoupper') ? mb_strtoupper($value, 'UTF-8') : strtoupper($value);
}

function e($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$errors = [];
$old = ['project_title' => '', 'members' => [['enrollment_no' => '', 'student_name' => '', 'batch' => '']]];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['pg_csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $errors[] = 'Your session expired. Please submit the form again.';
    }
    // Honeypot: real users never fill this hidden field.
    if (!empty($_POST['website'])) {
        $errors[] = 'Submission rejected.';
    }

    $title = pg_upper($_POST['project_title'] ?? '');
    $enrolls = (array) ($_POST['enrollment_no'] ?? []);
    $names = (array) ($_POST['student_name'] ?? []);
    $batches = (array) ($_POST['batch'] ?? []);

    $members = [];
    $count = max(count($enrolls), count($names), count($batches));
    for ($i = 0; $i < $count; $i++) {
        $m = [
            'enrollment_no' => pg_upper($enrolls[$i] ?? ''),
            'student_name' => pg_upper($names[$i] ?? ''),
            'batch' => pg_upper($batches[$i] ?? ''),
        ];
        // Skip rows left completely empty.
        if ($m['enrollment_no'] === '' && $m['student_name'] === '' && $m['batch'] === '') {
            continue;
        }
        $members[] = $m;
    }

    $old = ['project_title' => $title, 'members' => $members ?: $old['members']];

    if ($title === '' || mb_strlen($title) < 3) {
        $errors[] = 'Please enter the project title.';
    } elseif (mb_strlen($title) > 255) {
        $errors[] = 'Project title must be at most 255 characters.';
    }

    if (count($members) < MIN_MEMBERS) {
        $errors[] = 'Please add at least one team member.';
    } elseif (count($members) > MAX_MEMBERS) {
        $errors[] = 'A team can have at most ' . MAX_MEMBERS . ' members.';
    }

    $seen = [];
    foreach ($members as $i => $m) {
        $n = $i + 1;
        if (!preg_match('/^[A-Z0-9]{5,20}$/', $m['enrollment_no'])) {
            $errors[] = "Member $n: enter a valid enrollment number (letters/digits only, 5 to 20 characters).";
        } elseif (isset($seen[$m['enrollment_no']])) {
            $errors[] = "Member $n: enrollment number {$m['enrollment_no']} is entered twice.";
        }
        $seen[$m['enrollment_no']] = true;

        if (!preg_match("/^[A-Z][A-Z .'-]{1,99}$/u", $m['student_name'])) {
            $errors[] = "Member $n: enter the student's full name (letters only).";
        }
        if (!in_array($m['batch'], ['A', 'B'], true)) {
            $errors[] = "Member $n: select batch A or B.";
        }
    }

    // Is any student already registered in another group?
    if (!$errors && $seen) {
        $list = array_keys($seen);
        $marks = implode(',', array_fill(0, count($list), '?'));
        $stmt = $conn->prepare(
            "SELECT m.enrollment_no, m.group_id, g.project_title
             FROM project_group_members m
             JOIN project_groups g ON g.id = m.group_id
             WHERE m.enrollment_no IN ($marks)"
        );
        $stmt->bind_param(str_repeat('s', count($list)), ...$list);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $errors[] = 'Enrollment ' . $row['enrollment_no'] . ' is already registered in group G-'
                . str_pad($row['group_id'], 3, '0', STR_PAD_LEFT) . ' (' . $row['project_title']
                . '). Contact your faculty if this is a mistake.';
        }
        $stmt->close();
    }

    if (!$errors) {
        $conn->begin_transaction();
        try {
            $size = count($members);
            $ip = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
            $stmt = $conn->prepare('INSERT INTO project_groups (project_title, team_size, submitted_ip) VALUES (?, ?, ?)');
            $stmt->bind_param('sis', $title, $size, $ip);
            $stmt->execute();
            $groupId = $conn->insert_id;
            $stmt->close();

            $stmt = $conn->prepare(
                'INSERT INTO project_group_members (group_id, member_no, enrollment_no, student_name, batch) VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($members as $i => $m) {
                $no = $i + 1;
                $stmt->bind_param('iisss', $groupId, $no, $m['enrollment_no'], $m['student_name'], $m['batch']);
                $stmt->execute();
            }
            $stmt->close();
            $conn->commit();

            $_SESSION['pg_done'] = ['id' => $groupId, 'title' => $title, 'members' => $members];
            $_SESSION['pg_csrf'] = bin2hex(random_bytes(32));
            header('Location: ./?done=1');
            exit;
        } catch (mysqli_sql_exception $ex) {
            $conn->rollback();
            $errors[] = $ex->getCode() == 1062
                ? 'One of these enrollment numbers was just registered in another group. Please check and try again.'
                : 'Could not save the form. Please try again later.';
        }
    }
}

$done = null;
if (isset($_GET['done']) && !empty($_SESSION['pg_done'])) {
    $done = $_SESSION['pg_done'];
    unset($_SESSION['pg_done']);
}

$college = 'K.D. POLYTECHNIC, PATAN';
$cd = $conn->query('SELECT college_name FROM college_details LIMIT 1');
if ($cd && ($row = $cd->fetch_assoc()) && !empty($row['college_name'])) {
    $college = $row['college_name'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Project Group Registration - <?= e($college) ?></title>
    <link rel="icon" type="image/png" sizes="32x32" href="../../assets/favicon/favicon-32x32.png">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { background: #eef2f7; }
        .form-wrap { max-width: 960px; margin: 2rem auto; }
        .form-head { background: #1e3a8a; color: #fff; border-radius: 10px 10px 0 0; padding: 1.25rem 1.5rem; }
        .form-head h1 { font-size: 1.35rem; margin: 0; }
        .form-head p { margin: .25rem 0 0; opacity: .85; font-size: .95rem; }
        .form-body { background: #fff; border-radius: 0 0 10px 10px; padding: 1.5rem; box-shadow: 0 4px 14px rgba(0,0,0,.07); }
        .upper { text-transform: uppercase; }
        .upper::placeholder { text-transform: none; }
        #membersTable td { vertical-align: middle; }
        #membersTable .sr { width: 48px; text-align: center; font-weight: 600; }
        #membersTable .act { width: 52px; text-align: center; }
        .leader-tag { font-size: .7rem; }
        .hp { position: absolute; left: -9999px; }
        @media (max-width: 640px) {
            #membersTable thead { display: none; }
            #membersTable tr { display: block; border: 1px solid #dee2e6; border-radius: 8px; margin-bottom: .75rem; padding: .5rem; }
            #membersTable td { display: block; border: 0; width: 100% !important; text-align: left !important; padding: .25rem; }
        }
    </style>
</head>
<body>
<div class="form-wrap px-2">
    <div class="form-head">
        <h1><i class="fas fa-users me-2"></i>Student Project Group Registration</h1>
        <p><?= e($college) ?></p>
    </div>
    <div class="form-body">

    <?php if ($done): ?>
        <div class="alert alert-success">
            <h5 class="alert-heading"><i class="fas fa-check-circle me-1"></i>Your group has been registered.</h5>
            Group No: <strong>G-<?= str_pad($done['id'], 3, '0', STR_PAD_LEFT) ?></strong><br>
            Project Title: <strong><?= e($done['title']) ?></strong>
        </div>
        <table class="table table-bordered table-sm">
            <thead class="table-light"><tr><th>#</th><th>Enrollment No</th><th>Name</th><th>Batch</th></tr></thead>
            <tbody>
            <?php foreach ($done['members'] as $i => $m): ?>
                <tr><td><?= $i + 1 ?></td><td><?= e($m['enrollment_no']) ?></td><td><?= e($m['student_name']) ?></td><td><?= e($m['batch']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p class="text-muted small mb-3">Take a screenshot of this page for your records. To change anything, contact your faculty.</p>
        <a href="./" class="btn btn-outline-primary"><i class="fas fa-plus me-1"></i>Register another group</a>
    <?php else: ?>

        <?php if ($errors): ?>
            <div class="alert alert-danger">
                <strong>Please fix the following:</strong>
                <ul class="mb-0 mt-1"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>

        <form method="post" id="groupForm" autocomplete="off" novalidate>
            <input type="hidden" name="csrf" value="<?= e($_SESSION['pg_csrf']) ?>">
            <input type="text" name="website" class="hp" tabindex="-1" aria-hidden="true">

            <div class="mb-4">
                <label class="form-label fw-semibold" for="project_title">Project Title <span class="text-danger">*</span></label>
                <input type="text" class="form-control upper" id="project_title" name="project_title"
                       maxlength="255" required value="<?= e($old['project_title']) ?>" placeholder="Enter project title">
            </div>

            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="mb-0 fw-semibold">Team Members <span class="text-muted fw-normal">(maximum <?= MAX_MEMBERS ?>)</span></h6>
                <span class="badge bg-primary" id="countBadge"></span>
            </div>

            <div class="table-responsive-md">
            <table class="table table-bordered" id="membersTable">
                <thead class="table-light">
                    <tr><th class="sr">#</th><th>Enrollment No *</th><th>Student Name *</th><th style="width:130px">Batch *</th><th class="act"></th></tr>
                </thead>
                <tbody>
                <?php foreach ($old['members'] as $m): ?>
                    <tr>
                        <td class="sr"></td>
                        <td><input type="text" class="form-control upper" name="enrollment_no[]" maxlength="20" required
                                   inputmode="numeric" value="<?= e($m['enrollment_no']) ?>" placeholder="Enrollment no"></td>
                        <td><input type="text" class="form-control upper" name="student_name[]" maxlength="100" required
                                   value="<?= e($m['student_name']) ?>" placeholder="Full name"></td>
                        <td>
                            <select class="form-select" name="batch[]" required>
                                <option value="">Select</option>
                                <option value="A" <?= $m['batch'] === 'A' ? 'selected' : '' ?>>A</option>
                                <option value="B" <?= $m['batch'] === 'B' ? 'selected' : '' ?>>B</option>
                            </select>
                        </td>
                        <td class="act"><button type="button" class="btn btn-sm btn-outline-danger remove-row" title="Remove"><i class="fas fa-times"></i></button></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>

            <button type="button" class="btn btn-outline-primary btn-sm mb-4" id="addRow"><i class="fas fa-user-plus me-1"></i>Add Member</button>
            <p class="small text-muted">Member 1 is the group leader. Each student can be in only one group.</p>

            <div class="text-end">
                <button type="submit" class="btn btn-success px-4"><i class="fas fa-paper-plane me-1"></i>Submit</button>
            </div>
        </form>
    <?php endif; ?>
    </div>
</div>

<script>
(function () {
    var MAX = <?= MAX_MEMBERS ?>;
    var form = document.getElementById('groupForm');
    if (!form) return;
    var tbody = document.querySelector('#membersTable tbody');
    var addBtn = document.getElementById('addRow');
    var badge = document.getElementById('countBadge');

    // Convert whatever is typed (or pasted) to CAPITALS, keeping the cursor in place.
    form.addEventListener('input', function (e) {
        var el = e.target;
        if (!el.classList || !el.classList.contains('upper')) return;
        var start = el.selectionStart, end = el.selectionEnd;
        var up = el.value.toUpperCase();
        if (up !== el.value) {
            el.value = up;
            try { el.setSelectionRange(start, end); } catch (err) {}
        }
    });

    function refresh() {
        var rows = tbody.querySelectorAll('tr');
        rows.forEach(function (tr, i) {
            tr.querySelector('.sr').innerHTML = (i + 1) + (i === 0 ? '<br><span class="badge bg-warning text-dark leader-tag">LEADER</span>' : '');
            tr.querySelector('.remove-row').style.visibility = rows.length > 1 ? 'visible' : 'hidden';
        });
        addBtn.disabled = rows.length >= MAX;
        addBtn.innerHTML = rows.length >= MAX
            ? '<i class="fas fa-ban me-1"></i>Maximum ' + MAX + ' members reached'
            : '<i class="fas fa-user-plus me-1"></i>Add Member';
        badge.textContent = rows.length + ' / ' + MAX;
    }

    addBtn.addEventListener('click', function () {
        if (tbody.querySelectorAll('tr').length >= MAX) return;
        var tr = tbody.querySelector('tr').cloneNode(true);
        tr.querySelectorAll('input').forEach(function (i) { i.value = ''; i.classList.remove('is-invalid'); });
        tr.querySelectorAll('select').forEach(function (s) { s.value = ''; s.classList.remove('is-invalid'); });
        tbody.appendChild(tr);
        refresh();
        tr.querySelector('input').focus();
    });

    tbody.addEventListener('click', function (e) {
        var btn = e.target.closest('.remove-row');
        if (!btn || tbody.querySelectorAll('tr').length <= 1) return;
        btn.closest('tr').remove();
        refresh();
    });

    form.addEventListener('submit', function (e) {
        var ok = true, seen = {};
        form.querySelectorAll('input[required], select[required]').forEach(function (el) {
            var bad = el.value.trim() === '';
            if (!bad && el.name === 'enrollment_no[]') {
                var v = el.value.trim().toUpperCase();
                bad = !/^[A-Z0-9]{5,20}$/.test(v) || seen[v];
                seen[v] = true;
            }
            el.classList.toggle('is-invalid', bad);
            if (bad) ok = false;
        });
        if (!ok) {
            e.preventDefault();
            alert('Please fill all fields correctly. Enrollment numbers must be unique (letters/digits, 5-20 characters).');
        }
    });

    refresh();
})();
</script>
</body>
</html>
