<?php
/*
 * Admin: view, delete and export student project groups
 * submitted from /form/project-group/.
 * Export (?export=1) streams a formatted .xlsx using PhpSpreadsheet from attendance/vendor.
 */
// session_check.php / dbconfig.php emit stray newlines; buffer them so the
// Excel download is not corrupted (they are discarded before streaming).
ob_start();
date_default_timezone_set('Asia/Kolkata');
include 'session_check.php';
include 'dbconfig.php';

$message = '';
$messageType = 'success';

/* -------------------------
   DELETE GROUP (members cascade)
------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_group'])) {
    $id = intval($_POST['delete_group']);
    $stmt = $conn->prepare('DELETE FROM project_groups WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();
    header('Location: manage_project_groups.php?deleted=1');
    exit;
}
if (isset($_GET['deleted'])) {
    $message = 'Group deleted.';
}

/* -------------------------
   LOAD GROUPS (with filters)
------------------------- */
$q = trim($_GET['q'] ?? '');
$batch = in_array($_GET['batch'] ?? '', ['A', 'B'], true) ? $_GET['batch'] : '';

$where = [];
$types = '';
$params = [];
if ($q !== '') {
    $like = '%' . $q . '%';
    $where[] = '(g.project_title LIKE ? OR g.id IN (SELECT group_id FROM project_group_members WHERE enrollment_no LIKE ? OR student_name LIKE ?))';
    $types .= 'sss';
    array_push($params, $like, $like, $like);
}
if ($batch !== '') {
    $where[] = 'g.id IN (SELECT group_id FROM project_group_members WHERE batch = ?)';
    $types .= 's';
    $params[] = $batch;
}

$sql = 'SELECT g.id, g.project_title, g.team_size, g.created_at,
               m.member_no, m.enrollment_no, m.student_name, m.batch
        FROM project_groups g
        LEFT JOIN project_group_members m ON m.group_id = g.id'
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
    . ' ORDER BY g.id ASC, m.member_no ASC';

$stmt = $conn->prepare($sql);
if ($params) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$res = $stmt->get_result();

$groups = [];
while ($r = $res->fetch_assoc()) {
    $gid = (int) $r['id'];
    if (!isset($groups[$gid])) {
        $groups[$gid] = [
            'id' => $gid,
            'code' => 'G-' . str_pad($gid, 3, '0', STR_PAD_LEFT),
            'title' => $r['project_title'],
            'created_at' => $r['created_at'],
            'members' => [],
        ];
    }
    if ($r['enrollment_no'] !== null) {
        $groups[$gid]['members'][] = $r;
    }
}
$stmt->close();

$totalStudents = 0;
$batchCount = ['A' => 0, 'B' => 0];
foreach ($groups as $g) {
    foreach ($g['members'] as $m) {
        $totalStudents++;
        $batchCount[$m['batch']]++;
    }
}

/* -------------------------
   EXCEL EXPORT
------------------------- */
if (isset($_GET['export'])) {
    require_once __DIR__ . '/../attendance/vendor/autoload.php';

    $college = 'K.D. POLYTECHNIC, PATAN';
    $cd = $conn->query('SELECT college_name FROM college_details LIMIT 1');
    if ($cd && ($row = $cd->fetch_assoc()) && !empty($row['college_name'])) {
        $college = strtoupper($row['college_name']);
    }

    $ss = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $thin = \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN;
    $solid = \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID;
    $center = \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER;
    $vcenter = \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER;
    $str = \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING;

    $filterText = [];
    if ($q !== '') $filterText[] = 'Search: ' . $q;
    if ($batch !== '') $filterText[] = 'Batch: ' . $batch;
    $subtitle = 'Generated on ' . date('d-m-Y h:i A')
        . ' | Groups: ' . count($groups) . ' | Students: ' . $totalStudents
        . ($filterText ? ' | ' . implode(', ', $filterText) : '');

    $headStyle = [
        'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
        'fill' => ['fillType' => $solid, 'startColor' => ['rgb' => '1E3A8A']],
        'alignment' => ['horizontal' => $center, 'vertical' => $vcenter, 'wrapText' => true],
        'borders' => ['allBorders' => ['borderStyle' => $thin]],
    ];

    $writeTitle = function ($sheet, $lastCol, $heading) use ($college, $subtitle, $center) {
        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->mergeCells("A2:{$lastCol}2");
        $sheet->mergeCells("A3:{$lastCol}3");
        $sheet->setCellValue('A1', $college);
        $sheet->setCellValue('A2', $heading);
        $sheet->setCellValue('A3', $subtitle);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A2')->getFont()->setBold(true)->setSize(12);
        $sheet->getStyle('A3')->getFont()->setItalic(true)->setSize(9);
        $sheet->getStyle("A1:{$lastCol}3")->getAlignment()->setHorizontal($center);
    };

    /* ---- Sheet 1: grouped, merged cells per group ---- */
    $sheet = $ss->getActiveSheet();
    $sheet->setTitle('Project Groups');
    $writeTitle($sheet, 'H', 'STUDENT PROJECT GROUPS');

    $headers = ['GROUP NO', 'PROJECT TITLE', 'SR', 'ENROLLMENT NO', 'STUDENT NAME', 'BATCH', 'TEAM SIZE', 'SUBMITTED ON'];
    $sheet->fromArray($headers, null, 'A5');
    $sheet->getStyle('A5:H5')->applyFromArray($headStyle);
    $sheet->getRowDimension(5)->setRowHeight(22);

    $row = 6;
    $shade = false;
    foreach ($groups as $g) {
        $members = $g['members'] ?: [['member_no' => '', 'enrollment_no' => '', 'student_name' => '', 'batch' => '']];
        $start = $row;
        foreach ($members as $i => $m) {
            $sheet->setCellValue("C$row", $i + 1);
            $sheet->setCellValueExplicit("D$row", $m['enrollment_no'], $str);
            $sheet->setCellValue("E$row", $m['student_name'] . ($i === 0 ? ' (L)' : ''));
            $sheet->setCellValue("F$row", $m['batch']);
            $row++;
        }
        $end = $row - 1;
        $sheet->setCellValue("A$start", $g['code']);
        $sheet->setCellValue("B$start", $g['title']);
        $sheet->setCellValue("G$start", count($g['members']));
        $sheet->setCellValue("H$start", date('d-m-Y', strtotime($g['created_at'])));
        if ($end > $start) {
            foreach (['A', 'B', 'G', 'H'] as $col) {
                $sheet->mergeCells("{$col}{$start}:{$col}{$end}");
            }
        }
        $range = "A{$start}:H{$end}";
        $sheet->getStyle($range)->getBorders()->getAllBorders()->setBorderStyle($thin);
        $sheet->getStyle($range)->getBorders()->getOutline()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_MEDIUM);
        if ($shade) {
            $sheet->getStyle($range)->getFill()->setFillType($solid)->getStartColor()->setRGB('EEF2FF');
        }
        $shade = !$shade;
    }
    $lastRow = max(6, $row - 1);
    $sheet->getStyle("A6:H$lastRow")->getAlignment()->setVertical($vcenter);
    $sheet->getStyle("B6:B$lastRow")->getAlignment()->setWrapText(true);
    foreach (['A', 'C', 'D', 'F', 'G', 'H'] as $col) {
        $sheet->getStyle("{$col}6:{$col}$lastRow")->getAlignment()->setHorizontal($center);
    }
    $sheet->getStyle("A6:A$lastRow")->getFont()->setBold(true);
    $widths = ['A' => 11, 'B' => 45, 'C' => 5, 'D' => 18, 'E' => 34, 'F' => 8, 'G' => 10, 'H' => 14];
    foreach ($widths as $col => $w) {
        $sheet->getColumnDimension($col)->setWidth($w);
    }
    $sheet->freezePane('A6');
    $sheet->setCellValue('A' . ($lastRow + 2), '(L) = Group Leader');
    $sheet->getStyle('A' . ($lastRow + 2))->getFont()->setItalic(true)->setSize(9);
    $sheet->getPageSetup()
        ->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE)
        ->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A4)
        ->setFitToWidth(1)->setFitToHeight(0)
        ->setRowsToRepeatAtTopByStartAndEnd(5, 5);
    $sheet->getPageMargins()->setLeft(0.4)->setRight(0.4)->setTop(0.5)->setBottom(0.5);

    /* ---- Sheet 2: flat list, one row per student (easy to sort/filter) ---- */
    $flat = $ss->createSheet();
    $flat->setTitle('All Students');
    $writeTitle($flat, 'G', 'ALL STUDENTS - PROJECT GROUP WISE');
    $flat->fromArray(['SR', 'ENROLLMENT NO', 'STUDENT NAME', 'BATCH', 'GROUP NO', 'PROJECT TITLE', 'ROLE'], null, 'A5');
    $flat->getStyle('A5:G5')->applyFromArray($headStyle);
    $r = 6;
    $sr = 1;
    foreach ($groups as $g) {
        foreach ($g['members'] as $i => $m) {
            $flat->setCellValue("A$r", $sr++);
            $flat->setCellValueExplicit("B$r", $m['enrollment_no'], $str);
            $flat->setCellValue("C$r", $m['student_name']);
            $flat->setCellValue("D$r", $m['batch']);
            $flat->setCellValue("E$r", $g['code']);
            $flat->setCellValue("F$r", $g['title']);
            $flat->setCellValue("G$r", $i === 0 ? 'LEADER' : 'MEMBER');
            $r++;
        }
    }
    $flatLast = max(6, $r - 1);
    $flat->getStyle("A6:G$flatLast")->getBorders()->getAllBorders()->setBorderStyle($thin);
    foreach (['A', 'B', 'D', 'E', 'G'] as $col) {
        $flat->getStyle("{$col}6:{$col}$flatLast")->getAlignment()->setHorizontal($center);
    }
    foreach (['A' => 6, 'B' => 18, 'C' => 34, 'D' => 8, 'E' => 11, 'F' => 50, 'G' => 10] as $col => $w) {
        $flat->getColumnDimension($col)->setWidth($w);
    }
    $flat->setAutoFilter("A5:G$flatLast");
    $flat->freezePane('A6');
    $flat->getPageSetup()
        ->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE)
        ->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A4)
        ->setFitToWidth(1)->setFitToHeight(0);

    $ss->setActiveSheetIndex(0);

    $filename = 'Project_Groups' . ($batch ? '_Batch_' . $batch : '') . '_' . date('d-m-Y') . '.xlsx';
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment;filename="' . $filename . '"');
    header('Cache-Control: max-age=0');
    (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($ss))->save('php://output');
    exit;
}

$exportQuery = http_build_query(array_filter(['q' => $q, 'batch' => $batch, 'export' => 1], 'strlen'));
?>
<!DOCTYPE html>
<html lang="en">
<?php include 'head.php'; ?>
<style>
    .form-card{background:#fff;padding:1.5rem;border-radius:8px;box-shadow:0 2px 4px rgba(0,0,0,0.1)}
    .stat{background:#fff;border-radius:8px;padding:1rem 1.25rem;box-shadow:0 2px 4px rgba(0,0,0,0.08)}
    .stat .num{font-size:1.6rem;font-weight:700;line-height:1}
    .stat .lbl{font-size:.8rem;color:#6c757d;text-transform:uppercase}
    #groupTable td{vertical-align:middle}
    #groupTable tbody.grp:nth-of-type(even) td{background:#f5f7ff}
    #groupTable tbody.grp{border-top:2px solid #adb5bd}
</style>
<body>

<?php include 'sidebar.php'; ?>
<?php include 'header.php'; ?>

<main class="main-content" id="mainContent">

    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <h2 class="h4 mb-0"><i class="fas fa-users me-2"></i>Student Project Groups</h2>
        <div class="d-flex gap-2">
            <a href="../form/project-group/" target="_blank" class="btn btn-outline-secondary"><i class="fas fa-external-link-alt me-1"></i>Open Form</a>
            <a href="manage_project_groups.php?<?= htmlspecialchars($exportQuery) ?>" class="btn btn-success"><i class="fas fa-file-excel me-1"></i>Download Excel</a>
        </div>
    </div>

    <?php if ($message): ?>
    <div class="alert alert-<?= $messageType ?> alert-dismissible fade show">
        <?= htmlspecialchars($message) ?>
        <button class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php endif; ?>

    <div class="row g-3 mb-3">
        <div class="col-6 col-md-3"><div class="stat"><div class="num text-primary"><?= count($groups) ?></div><div class="lbl">Groups</div></div></div>
        <div class="col-6 col-md-3"><div class="stat"><div class="num text-success"><?= $totalStudents ?></div><div class="lbl">Students</div></div></div>
        <div class="col-6 col-md-3"><div class="stat"><div class="num text-info"><?= $batchCount['A'] ?></div><div class="lbl">Batch A</div></div></div>
        <div class="col-6 col-md-3"><div class="stat"><div class="num text-warning"><?= $batchCount['B'] ?></div><div class="lbl">Batch B</div></div></div>
    </div>

    <div class="form-card">
        <form class="row g-2 mb-3" method="get">
            <div class="col-md-6">
                <input type="text" name="q" class="form-control" placeholder="Search title, enrollment no or name" value="<?= htmlspecialchars($q) ?>">
            </div>
            <div class="col-md-3">
                <select name="batch" class="form-select">
                    <option value="">All batches</option>
                    <option value="A" <?= $batch === 'A' ? 'selected' : '' ?>>Groups with Batch A students</option>
                    <option value="B" <?= $batch === 'B' ? 'selected' : '' ?>>Groups with Batch B students</option>
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button class="btn btn-primary flex-fill"><i class="fas fa-filter me-1"></i>Filter</button>
                <a href="manage_project_groups.php" class="btn btn-outline-secondary">Reset</a>
            </div>
        </form>

        <div class="table-responsive">
        <table class="table table-bordered align-middle mb-0" id="groupTable">
            <thead class="table-dark">
                <tr class="text-center">
                    <th width="80">Group</th>
                    <th>Project Title</th>
                    <th width="40">#</th>
                    <th>Enrollment No</th>
                    <th>Student Name</th>
                    <th width="60">Batch</th>
                    <th width="110">Submitted</th>
                    <th width="70">Action</th>
                </tr>
            </thead>
            <?php if (!$groups): ?>
                <tbody><tr><td colspan="8" class="text-center text-muted py-4">No groups found.</td></tr></tbody>
            <?php endif; ?>
            <?php foreach ($groups as $g):
                $n = max(1, count($g['members'])); ?>
            <tbody class="grp">
                <?php foreach ($g['members'] ?: [null] as $i => $m): ?>
                <tr>
                    <?php if ($i === 0): ?>
                        <td rowspan="<?= $n ?>" class="text-center fw-bold"><?= $g['code'] ?><div class="small text-muted fw-normal"><?= count($g['members']) ?> member<?= count($g['members']) == 1 ? '' : 's' ?></div></td>
                        <td rowspan="<?= $n ?>"><?= htmlspecialchars($g['title']) ?></td>
                    <?php endif; ?>
                    <?php if ($m): ?>
                        <td class="text-center"><?= $i + 1 ?></td>
                        <td class="text-center"><?= htmlspecialchars($m['enrollment_no']) ?></td>
                        <td><?= htmlspecialchars($m['student_name']) ?><?= $i === 0 ? ' <span class="badge bg-warning text-dark">Leader</span>' : '' ?></td>
                        <td class="text-center"><?= htmlspecialchars($m['batch']) ?></td>
                    <?php else: ?>
                        <td colspan="4" class="text-muted text-center">No members</td>
                    <?php endif; ?>
                    <?php if ($i === 0): ?>
                        <td rowspan="<?= $n ?>" class="text-center small"><?= date('d-m-Y', strtotime($g['created_at'])) ?><br><?= date('h:i A', strtotime($g['created_at'])) ?></td>
                        <td rowspan="<?= $n ?>" class="text-center">
                            <form method="post" onsubmit="return confirm('Delete group <?= $g['code'] ?> and all its members?');">
                                <input type="hidden" name="delete_group" value="<?= $g['id'] ?>">
                                <button class="btn btn-sm btn-danger" title="Delete"><i class="fas fa-trash"></i></button>
                            </form>
                        </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
            </tbody>
            <?php endforeach; ?>
        </table>
        </div>
    </div>

</main>

<?php include 'footer.php'; ?>
</body>
</html>
