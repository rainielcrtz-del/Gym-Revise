<?php
session_start();
require '../auth.php';
require '../connection.php';

if (!isset($_SESSION['role']) || $_SESSION['role'] !== 'admin') {
    header("Location: ../login.php");
    exit;
}

$search = trim((string)($_GET['search'] ?? ''));
$source = trim((string)($_GET['source'] ?? ''));

$archivePage = max(1, (int)($_GET['archive_page'] ?? 1));
$limit = 25;

$archiveWhere = [];
$archiveBind = [];
if ($source !== '') {
    $archiveWhere[] = "source_table = ?";
    $archiveBind[] = $source;
}
if ($search !== '') {
    $archiveWhere[] = "(payload::text ILIKE ? OR COALESCE(original_pk,'') ILIKE ?)";
    $archiveBind[] = '%' . $search . '%';
    $archiveBind[] = '%' . $search . '%';
}
$archiveWhereSql = $archiveWhere ? ('WHERE ' . implode(' AND ', $archiveWhere)) : '';

$archiveCountStmt = $pdo->prepare("SELECT COUNT(*) FROM data_archive {$archiveWhereSql}");
$archiveCountStmt->execute($archiveBind);
$archiveTotal = (int)$archiveCountStmt->fetchColumn();
$archivePages = max(1, (int)ceil($archiveTotal / $limit));
$archivePage = min($archivePage, $archivePages);
$archiveOffset = ($archivePage - 1) * $limit;

$archiveDataSql = "
    SELECT id, source_table, original_pk, event_at, archived_at, payload::text AS payload_text
    FROM data_archive
    {$archiveWhereSql}
    ORDER BY archived_at DESC
    LIMIT {$limit} OFFSET {$archiveOffset}
";
$archiveDataStmt = $pdo->prepare($archiveDataSql);
$archiveDataStmt->execute($archiveBind);
$archiveRows = $archiveDataStmt->fetchAll(PDO::FETCH_ASSOC);

$sourceRows = $pdo->query("SELECT DISTINCT source_table FROM data_archive ORDER BY source_table ASC")->fetchAll(PDO::FETCH_COLUMN);

// --- COLD BACKUP LOGIC ---
$backupDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'local_backups';
$backups = [];
if (is_dir($backupDir)) {
    $files = glob($backupDir . DIRECTORY_SEPARATOR . 'GymBackup *.json');
    if ($files) {
        foreach ($files as $f) {
            $backups[] = [
                'name' => basename($f),
                'size' => round(filesize($f) / 1024, 2) . ' KB',
                'date' => date('M d, Y H:i', filemtime($f)),
                'path' => $f
            ];
        }
    }
}
usort($backups, function($a, $b) { return filemtime($b['path']) <=> filemtime($a['path']); });

// Handle Download
if (isset($_GET['download_backup'])) {
    $file = basename($_GET['download_backup']);
    $fullPath = $backupDir . DIRECTORY_SEPARATOR . $file;
    if (is_file($fullPath)) {
        header('Content-Description: File Transfer');
        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename="' . $file . '"');
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . filesize($fullPath));
        readfile($fullPath);
        exit;
    }
}

function formatArchivePayload($source, $json) {
    $data = json_decode($json, true);
    if (!$data) return htmlspecialchars($json);

    $out = "";
    switch ($source) {
        case 'attendance':
            $u = $data['user_id'] ?? 'N/A';
            $d = $data['date'] ?? 'N/A';
            $t = $data['time_in'] ?? 'N/A';
            $v = !empty($data['visitor_name']) ? " (Visitor: " . htmlspecialchars($data['visitor_name']) . ")" : "";
            $out = "Attendance: User #<strong>$u</strong> on <strong>$d</strong> at <strong>$t</strong>$v";
            break;

        case 'activity_log':
            $act = htmlspecialchars($data['action'] ?? 'Action');
            $u = $data['user_id'] ?? 'N/A';
            $det = !empty($data['details']) ? " <span class='text-muted'>(" . htmlspecialchars(is_array($data['details']) ? json_encode($data['details']) : $data['details']) . ")</span>" : "";
            $out = "Activity: <strong>$act</strong> by User #<strong>$u</strong>$det";
            break;

        case 'walk_ins':
            $n = htmlspecialchars($data['name'] ?? 'Unknown');
            $d = $data['visit_date'] ?? 'N/A';
            $out = "Walk-in: <strong>$n</strong> visited on <strong>$d</strong>";
            break;

        case 'ip_login_attempts':
            $ip = htmlspecialchars($data['ip_address'] ?? 'Unknown IP');
            $att = $data['attempts'] ?? '0';
            $out = "Security: <strong>$att</strong> failed attempts from <strong>$ip</strong>";
            break;

        case 'users':
            $e = htmlspecialchars($data['email'] ?? 'N/A');
            $r = htmlspecialchars($data['role'] ?? 'member');
            $out = "User Purge: <strong>$r</strong> account <strong>$e</strong> (Unverified)";
            break;

        default:
            $summary = [];
            foreach (array_slice($data, 0, 3) as $k => $v) {
                if (is_array($v)) $v = json_encode($v);
                $summary[] = "$k: " . htmlspecialchars((string)$v);
            }
            $out = implode(', ', $summary) . (count($data) > 3 ? '...' : '');
    }
    return $out;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Archive Logs | Arts Gym</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        :root { --sidebar-width: 260px; }
        body { background: #f8f9fa; }
        #main { margin-left: var(--sidebar-width); min-height: 100vh; }
        .top-header { background: #fff; border-bottom: 1px solid #eee; padding: 14px 20px; position: sticky; top: 0; z-index: 1000; }
        .card-box { background: #fff; border: 1px solid #eee; border-radius: 12px; padding: 18px; }
        .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-size: .72rem; white-space: pre-wrap; max-height: 180px; overflow: auto; background: #f8f9fa; border: 1px solid #eee; border-radius: 6px; padding: 8px; margin-top: 8px; display: none; }
        .payload-summary { font-size: 0.88rem; line-height: 1.4; color: #333; }
        .btn-toggle-json { font-size: 0.7rem; padding: 2px 8px; margin-top: 4px; border-radius: 4px; text-transform: uppercase; letter-spacing: 0.02em; }
        @media (max-width: 991.98px) { #main { margin-left: 0 !important; } }
    </style>
</head>
<body>
<?php include __DIR__ . '/_sidebar.php'; ?>
<script>
function toggleJson(id) {
    const el = document.getElementById('json-' + id);
    const btn = document.getElementById('btn-' + id);
    if (el.style.display === 'none' || el.style.display === '') {
        el.style.display = 'block';
        btn.innerText = 'Hide Raw Data';
    } else {
        el.style.display = 'none';
        btn.innerText = 'Show Raw Data';
    }
}
</script>
<div id="main">
    <header class="top-header d-flex justify-content-between align-items-center">
        <div class="d-flex align-items-center gap-3">
            <button class="btn btn-light d-lg-none" onclick="toggleSidebar()"><i class="bi bi-list"></i></button>
            <div>
                <h5 class="mb-0 fw-bold">Archive & Cold Backup</h5>
                <small class="text-muted">Admin-only access</small>
            </div>
        </div>
        <?php include '../global_clock.php'; ?>
    </header>

    <div class="container-fluid p-4">
        <div class="card-box mb-3">
            <form class="row g-2" method="GET">
                <div class="col-12 col-md-4">
                    <input type="text" name="search" class="form-control" placeholder="Search payload or primary key" value="<?= htmlspecialchars($search) ?>">
                </div>
                <div class="col-12 col-md-3">
                    <select name="source" class="form-select">
                        <option value="">All source tables</option>
                        <?php foreach ($sourceRows as $s): ?>
                            <option value="<?= htmlspecialchars($s) ?>" <?= $source === $s ? 'selected' : '' ?>><?= htmlspecialchars($s) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-2">
                    <button class="btn btn-dark w-100">Apply</button>
                </div>
            </form>
        </div>

        <div class="card-box mb-3">
            <h6 class="mb-3 fw-bold"><i class="bi bi-cloud-download me-2"></i>Daily Cold Backups</h6>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-light"><tr><th>Backup File</th><th>Size</th><th>Created</th><th class="text-end">Action</th></tr></thead>
                    <tbody>
                    <?php if (!$backups): ?>
                        <tr><td colspan="4" class="text-center text-muted py-3">No cold backups found.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($backups as $b): ?>
                        <tr>
                            <td class="fw-semibold small"><?= htmlspecialchars($b['name']) ?></td>
                            <td><small><?= $b['size'] ?></small></td>
                            <td><small><?= $b['date'] ?></small></td>
                            <td class="text-end">
                                <a href="?download_backup=<?= urlencode($b['name']) ?>" class="btn btn-sm btn-dark">
                                    <i class="bi bi-download me-1"></i>Download
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <small class="text-muted mt-2 d-block">These are full system snapshots saved automatically every 24 hours.</small>
        </div>

        <div class="card-box">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="mb-0 fw-bold">Archive Records</h6>
                <span class="text-muted small"><?= $archiveTotal ?> total</span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle">
                    <thead><tr><th>ID</th><th>Source</th><th>Original PK</th><th>Event Time</th><th>Archived</th><th>Payload</th></tr></thead>
                    <tbody>
                    <?php if (!$archiveRows): ?>
                        <tr><td colspan="6" class="text-center text-muted py-4">No archive records.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($archiveRows as $row): ?>
                        <tr>
                            <td>#<?= (int)$row['id'] ?></td>
                            <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($row['source_table']) ?></span></td>
                            <td><code><?= htmlspecialchars((string)$row['original_pk']) ?></code></td>
                            <td><small><?= date('M d, Y H:i', strtotime((string)$row['event_at'])) ?></small></td>
                            <td><small><?= date('M d, Y H:i', strtotime((string)$row['archived_at'])) ?></small></td>
                            <td style="min-width:320px;">
                                <div class="payload-summary">
                                    <?= formatArchivePayload($row['source_table'], $row['payload_text']) ?>
                                </div>
                                <button class="btn btn-outline-secondary btn-toggle-json" id="btn-<?= $row['id'] ?>" onclick="toggleJson(<?= $row['id'] ?>)">
                                    Show Raw Data
                                </button>
                                <div class="mono" id="json-<?= $row['id'] ?>"><?= htmlspecialchars((string)$row['payload_text']) ?></div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
</body>
</html>
