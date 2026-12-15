<?php
/**
 * Database Migration Runner  (URL: /migrate.php)
 *
 * - Admin login required (role = Admin).
 * - Finds every db/migration_*.sql automatically: no list to maintain.
 * - Remembers what has been applied in the `schema_migrations` table, so each
 *   file runs once. Nothing runs unless you click a button.
 * - "Mark as applied" records a migration as done WITHOUT running it: use it for
 *   migrations that were already imported by hand (e.g. via phpMyAdmin) before this
 *   runner existed. Some old migrations (009) change attendance data and must not run twice.
 */
session_start();
date_default_timezone_set('Asia/Kolkata');

if (empty($_SESSION['user_logged_in']) || ($_SESSION['role'] ?? '') !== 'Admin') {
    header('Location: Admin/login.php');
    exit;
}

require 'Admin/dbconfig.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$conn->query("CREATE TABLE IF NOT EXISTS `schema_migrations` (
  `migration` VARCHAR(190) NOT NULL,
  `action` ENUM('run','marked') NOT NULL DEFAULT 'run',
  `applied_by` VARCHAR(100) NOT NULL DEFAULT '',
  `applied_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`migration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

if (empty($_SESSION['migrate_csrf'])) {
    $_SESSION['migrate_csrf'] = bin2hex(random_bytes(32));
}

function h($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

/** First comment lines of a migration file, used as its description. */
function migration_description($path)
{
    $lines = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
        if (strpos(ltrim($line), '--') !== 0) {
            if (trim($line) === '' && !$lines) continue;
            break;
        }
        $text = trim(ltrim(trim($line), '-'));
        if ($text !== '') $lines[] = $text;
        if (count($lines) >= 3) break;
    }
    return implode(' ', $lines);
}

/** Run a whole .sql file. Returns null on success or the error message. */
function run_sql_file(mysqli $conn, $path)
{
    $sql = file_get_contents($path);
    try {
        $conn->multi_query($sql);
        do {
            if ($res = $conn->store_result()) {
                $res->free();
            }
        } while ($conn->more_results() && $conn->next_result());
        return null;
    } catch (mysqli_sql_exception $e) {
        // Drain any remaining results so the connection is usable again.
        while ($conn->more_results()) {
            try { $conn->next_result(); } catch (mysqli_sql_exception $ignored) { break; }
        }
        return $e->getMessage();
    }
}

$dir = __DIR__ . '/db';
$files = glob($dir . '/migration_*.sql');
sort($files, SORT_NATURAL);
$names = array_map('basename', $files);

$message = '';
$messageType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['migrate_csrf'], (string) ($_POST['csrf'] ?? ''))) {
        $message = 'Session expired, please try again.';
        $messageType = 'danger';
    } else {
        $file = basename((string) ($_POST['file'] ?? ''));
        $action = $_POST['action'] ?? '';
        $by = (string) ($_SESSION['user_name'] ?? '');

        $check = $conn->prepare('SELECT 1 FROM schema_migrations WHERE migration = ?');
        $check->bind_param('s', $file);
        $check->execute();
        $already = (bool) $check->get_result()->fetch_row();
        $check->close();

        if (!in_array($file, $names, true)) {
            $message = 'Unknown migration file.';
            $messageType = 'danger';
        } elseif ($already) {
            $message = "$file is already applied.";
            $messageType = 'warning';
        } elseif ($action === 'run' || $action === 'mark') {
            $error = $action === 'run' ? run_sql_file($conn, $dir . '/' . $file) : null;
            if ($error === null) {
                $act = $action === 'run' ? 'run' : 'marked';
                $ins = $conn->prepare('INSERT INTO schema_migrations (migration, action, applied_by) VALUES (?, ?, ?)');
                $ins->bind_param('sss', $file, $act, $by);
                $ins->execute();
                $ins->close();
                $message = $action === 'run' ? "$file ran successfully." : "$file marked as already applied (not run).";
            } else {
                $message = "$file failed: $error";
                $messageType = 'danger';
            }
        }
    }
}

$applied = [];
$res = $conn->query('SELECT migration, action, applied_by, applied_at FROM schema_migrations');
while ($row = $res->fetch_assoc()) {
    $applied[$row['migration']] = $row;
}
$pending = count(array_diff($names, array_keys($applied)));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex,nofollow">
    <title>Database Migrations</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-4" style="max-width:1100px">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h3 class="mb-0">Database Migrations</h3>
        <a href="Admin/index.php" class="btn btn-outline-secondary btn-sm">&larr; Admin Panel</a>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-<?= $messageType ?>"><?= h($message) ?></div>
    <?php endif; ?>

    <div class="alert alert-info small">
        <strong><?= $pending ?></strong> pending migration<?= $pending == 1 ? '' : 's' ?>.
        Click <b>Run</b> to apply a new migration.
        If a migration was <b>already imported earlier</b> (for example via phpMyAdmin), click
        <b>Mark as applied</b> instead, so it is never run again.
    </div>

    <table class="table table-bordered bg-white align-middle">
        <thead class="table-dark">
            <tr><th>Migration</th><th>Description</th><th style="width:220px">Status</th><th style="width:230px">Action</th></tr>
        </thead>
        <tbody>
        <?php foreach ($files as $path):
            $name = basename($path);
            $done = $applied[$name] ?? null; ?>
            <tr class="<?= $done ? '' : 'table-warning' ?>">
                <td><code><?= h($name) ?></code></td>
                <td class="small"><?= h(migration_description($path)) ?></td>
                <td class="small">
                    <?php if ($done): ?>
                        <span class="badge bg-<?= $done['action'] === 'run' ? 'success' : 'secondary' ?>"><?= $done['action'] === 'run' ? 'Applied' : 'Marked applied' ?></span><br>
                        <?= h(date('d-m-Y h:i A', strtotime($done['applied_at']))) ?><?= $done['applied_by'] !== '' ? ' by ' . h($done['applied_by']) : '' ?>
                    <?php else: ?>
                        <span class="badge bg-warning text-dark">Pending</span>
                    <?php endif; ?>
                </td>
                <td>
                    <?php if (!$done): ?>
                        <form method="post" class="d-inline" onsubmit="return confirm('Run <?= h($name) ?> on the database now?');">
                            <input type="hidden" name="csrf" value="<?= h($_SESSION['migrate_csrf']) ?>">
                            <input type="hidden" name="file" value="<?= h($name) ?>">
                            <button name="action" value="run" class="btn btn-sm btn-primary">Run</button>
                        </form>
                        <form method="post" class="d-inline" onsubmit="return confirm('Mark <?= h($name) ?> as already applied WITHOUT running it?');">
                            <input type="hidden" name="csrf" value="<?= h($_SESSION['migrate_csrf']) ?>">
                            <input type="hidden" name="file" value="<?= h($name) ?>">
                            <button name="action" value="mark" class="btn btn-sm btn-outline-secondary">Mark as applied</button>
                        </form>
                    <?php else: ?>
                        <span class="text-muted small">&mdash;</span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
</body>
</html>
