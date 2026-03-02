<?php
session_start();
include '../database/db_connect.php';
include '../auth.php';
require_login(['qa_director', 'qa_staff']);

$active_nav = 'departments';
$active_tab = in_array($_GET['tab'] ?? '', ['colleges','departments','programs','areas','levels']) ? $_GET['tab'] : 'colleges';

// ── POST → Redirect ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['form_action'] ?? '';
    $redirect = "departments.php?tab=$active_tab";

    if ($act === 'create_college') {
        $name = $conn->real_escape_string(trim($_POST['college_name'] ?? ''));
        $code = $conn->real_escape_string(trim($_POST['college_code'] ?? ''));
        if ($name && $code) {
            $r = $conn->query("INSERT INTO colleges (college_code, college_name) VALUES ('$code','$name')");
            $msg = $r ? 'College added successfully.' : 'Error: '.$conn->error;
            $typ = $r ? 's' : 'e';
        } else { $msg = 'Code and name are required.'; $typ = 'e'; }
        header("Location: departments.php?tab=colleges&msg=".urlencode($msg)."&typ=$typ"); exit;

    } elseif ($act === 'edit_college') {
        $id   = (int)$_POST['college_id'];
        $name = $conn->real_escape_string(trim($_POST['college_name'] ?? ''));
        $code = $conn->real_escape_string(trim($_POST['college_code'] ?? ''));
        $stat = in_array($_POST['status']??'', ['active','inactive']) ? $_POST['status'] : 'active';
        $conn->query("UPDATE colleges SET college_code='$code', college_name='$name', status='$stat' WHERE id=$id");
        header("Location: departments.php?tab=colleges&msg=".urlencode('College updated.')."&typ=s"); exit;

    } elseif ($act === 'delete_college') {
        $id = (int)$_POST['college_id'];
        // Safety: check for active documents in any program under this college's departments
        $doc_cnt = (int)$conn->query("
            SELECT COUNT(*) c FROM documents d
            JOIN programs p ON p.id = d.program_id
            JOIN departments dp ON dp.id = p.department_id
            WHERE dp.college_id = $id AND d.deleted_at IS NULL
        ")->fetch_assoc()['c'];
        if ($doc_cnt > 0) {
            header("Location: departments.php?tab=colleges&msg=".urlencode("Cannot delete: this college has $doc_cnt active document(s). Remove or reassign them first.")."&typ=e"); exit;
        }
        // Cascade-delete: programs -> departments -> college
        $dept_res = $conn->query("SELECT id FROM departments WHERE college_id=$id");
        if ($dept_res && $dept_res->num_rows > 0) {
            $dept_ids = [];
            while ($row = $dept_res->fetch_assoc()) { $dept_ids[] = $row['id']; }
            $dept_ids_str = implode(',', $dept_ids);
            // Delete all programs belonging to those departments
            $conn->query("DELETE FROM programs WHERE department_id IN ($dept_ids_str)");
            // Delete all departments in this college
            $conn->query("DELETE FROM departments WHERE college_id=$id");
        }
        $conn->query("DELETE FROM colleges WHERE id=$id");
        header("Location: departments.php?tab=colleges&msg=".urlencode('College and all its departments and programs have been deleted.')."&typ=s"); exit;

    } elseif ($act === 'create_dept') {
        $name = $conn->real_escape_string(trim($_POST['department_name'] ?? ''));
        $code = $conn->real_escape_string(trim($_POST['department_code'] ?? ''));
        $cid  = (int)($_POST['college_id'] ?? 0);
        if ($name && $code && $cid) {
            $r = $conn->query("INSERT INTO departments (department_code, department_name, college_id) VALUES ('$code','$name',$cid)");
            $msg = $r ? 'Department added.' : 'Error: '.$conn->error;
            $typ = $r ? 's' : 'e';
        } else { $msg = 'All fields required.'; $typ = 'e'; }
        header("Location: departments.php?tab=departments&msg=".urlencode($msg)."&typ=$typ"); exit;

    } elseif ($act === 'edit_dept') {
        $id   = (int)$_POST['dept_id'];
        $name = $conn->real_escape_string(trim($_POST['department_name'] ?? ''));
        $code = $conn->real_escape_string(trim($_POST['department_code'] ?? ''));
        $cid  = (int)($_POST['college_id'] ?? 0);
        $stat = in_array($_POST['status']??'', ['active','inactive']) ? $_POST['status'] : 'active';
        $conn->query("UPDATE departments SET department_code='$code', department_name='$name', college_id=$cid, status='$stat' WHERE id=$id");
        header("Location: departments.php?tab=departments&msg=".urlencode('Department updated.')."&typ=s"); exit;

    } elseif ($act === 'delete_dept') {
        $id  = (int)$_POST['dept_id'];
        // Safety: check for documents in programs under this department
        $doc_cnt = (int)$conn->query("
            SELECT COUNT(*) c FROM documents d
            JOIN programs p ON p.id = d.program_id
            WHERE p.department_id = $id AND d.deleted_at IS NULL
        ")->fetch_assoc()['c'];
        if ($doc_cnt > 0) {
            header("Location: departments.php?tab=departments&msg=".urlencode("Cannot delete: this department has $doc_cnt active document(s). Remove or reassign them first.")."&typ=e"); exit;
        }
        // Cascade-delete: programs -> department
        $conn->query("DELETE FROM programs WHERE department_id=$id");
        $conn->query("DELETE FROM departments WHERE id=$id");
        header("Location: departments.php?tab=departments&msg=".urlencode('Department and all its programs have been deleted.')."&typ=s"); exit;

    } elseif ($act === 'create_program') {
        $name = $conn->real_escape_string(trim($_POST['program_name'] ?? ''));
        $code = $conn->real_escape_string(trim($_POST['program_code'] ?? ''));
        $maj  = $conn->real_escape_string(trim($_POST['major'] ?? ''));
        $did  = (int)($_POST['department_id'] ?? 0);
        if ($name && $code && $did) {
            $r = $conn->query("INSERT INTO programs (program_code, program_name, major, department_id) VALUES ('$code','$name','$maj',$did)");
            $msg = $r ? 'Program added.' : 'Error: '.$conn->error;
            $typ = $r ? 's' : 'e';
        } else { $msg = 'Code, name and department required.'; $typ = 'e'; }
        header("Location: departments.php?tab=programs&msg=".urlencode($msg)."&typ=$typ"); exit;

    } elseif ($act === 'edit_program') {
        $id   = (int)$_POST['prog_id'];
        $name = $conn->real_escape_string(trim($_POST['program_name'] ?? ''));
        $code = $conn->real_escape_string(trim($_POST['program_code'] ?? ''));
        $maj  = $conn->real_escape_string(trim($_POST['major'] ?? ''));
        $did  = (int)($_POST['department_id'] ?? 0);
        $stat = in_array($_POST['status']??'', ['active','inactive']) ? $_POST['status'] : 'active';
        $conn->query("UPDATE programs SET program_code='$code', program_name='$name', major='$maj', department_id=$did, status='$stat' WHERE id=$id");
        header("Location: departments.php?tab=programs&msg=".urlencode('Program updated.')."&typ=s"); exit;

    } elseif ($act === 'delete_program') {
        $id  = (int)$_POST['prog_id'];
        $cnt = (int)$conn->query("SELECT COUNT(*) c FROM documents WHERE program_id=$id AND deleted_at IS NULL")->fetch_assoc()['c'];
        if ($cnt > 0) { header("Location: departments.php?tab=programs&msg=".urlencode('Cannot delete: program has active documents.')."&typ=e"); exit; }
        $conn->query("DELETE FROM programs WHERE id=$id");
        header("Location: departments.php?tab=programs&msg=".urlencode('Program deleted.')."&typ=s"); exit;

    } elseif ($act === 'create_area') {
        $name = $conn->real_escape_string(trim($_POST['area_name'] ?? ''));
        $code = $conn->real_escape_string(trim($_POST['area_code'] ?? ''));
        $desc = $conn->real_escape_string(trim($_POST['description'] ?? ''));
        $sort = (int)($_POST['sort_order'] ?? 0);
        if ($name) {
            $r = $conn->query("INSERT INTO areas (area_name, area_code, description, sort_order) VALUES ('$name', " . ($code ? "'$code'" : 'NULL') . ", " . ($desc ? "'$desc'" : 'NULL') . ", $sort)");
            $msg = $r ? 'Area added successfully.' : 'Error: ' . $conn->error;
            $typ = $r ? 's' : 'e';
        } else { $msg = 'Area name is required.'; $typ = 'e'; }
        header("Location: departments.php?tab=areas&msg=".urlencode($msg)."&typ=$typ"); exit;

    } elseif ($act === 'edit_area') {
        $id   = (int)$_POST['area_id'];
        $name = $conn->real_escape_string(trim($_POST['area_name'] ?? ''));
        $code = $conn->real_escape_string(trim($_POST['area_code'] ?? ''));
        $desc = $conn->real_escape_string(trim($_POST['description'] ?? ''));
        $sort = (int)($_POST['sort_order'] ?? 0);
        $conn->query("UPDATE areas SET area_name='$name', area_code=" . ($code ? "'$code'" : 'NULL') . ", description=" . ($desc ? "'$desc'" : 'NULL') . ", sort_order=$sort WHERE id=$id");
        header("Location: departments.php?tab=areas&msg=".urlencode('Area updated.')."&typ=s"); exit;

    } elseif ($act === 'delete_area') {
        $id  = (int)$_POST['area_id'];
        $cnt = (int)$conn->query("SELECT COUNT(*) c FROM documents WHERE area_id=$id AND deleted_at IS NULL")->fetch_assoc()['c'];
        if ($cnt > 0) { header("Location: departments.php?tab=areas&msg=".urlencode('Cannot delete: area has documents.')."&typ=e"); exit; }
        $conn->query("DELETE FROM areas WHERE id=$id");
        header("Location: departments.php?tab=areas&msg=".urlencode('Area deleted.')."&typ=s"); exit;

    } elseif ($act === 'create_level') {
        $name  = $conn->real_escape_string(trim($_POST['level_name'] ?? ''));
        $order = (int)($_POST['level_order'] ?? 1);
        $desc  = $conn->real_escape_string(trim($_POST['description'] ?? ''));
        if ($name) {
            $r = $conn->query("INSERT INTO accreditation_levels (level_name, level_order, description) VALUES ('$name', $order, " . ($desc ? "'$desc'" : 'NULL') . ")");
            $msg = $r ? 'Level added successfully.' : 'Error: ' . $conn->error;
            $typ = $r ? 's' : 'e';
        } else { $msg = 'Level name is required.'; $typ = 'e'; }
        header("Location: departments.php?tab=levels&msg=".urlencode($msg)."&typ=$typ"); exit;

    } elseif ($act === 'edit_level') {
        $id    = (int)$_POST['level_id'];
        $name  = $conn->real_escape_string(trim($_POST['level_name'] ?? ''));
        $order = (int)($_POST['level_order'] ?? 1);
        $desc  = $conn->real_escape_string(trim($_POST['description'] ?? ''));
        $conn->query("UPDATE accreditation_levels SET level_name='$name', level_order=$order, description=" . ($desc ? "'$desc'" : 'NULL') . " WHERE id=$id");
        header("Location: departments.php?tab=levels&msg=".urlencode('Level updated.')."&typ=s"); exit;

    } elseif ($act === 'delete_level') {
        $id  = (int)$_POST['level_id'];
        $cnt = (int)$conn->query("SELECT COUNT(*) c FROM documents WHERE accreditation_level_id=$id AND deleted_at IS NULL")->fetch_assoc()['c'];
        if ($cnt > 0) { header("Location: departments.php?tab=levels&msg=".urlencode('Cannot delete: level is used by documents.')."&typ=e"); exit; }
        $conn->query("DELETE FROM accreditation_levels WHERE id=$id");
        header("Location: departments.php?tab=levels&msg=".urlencode('Level deleted.')."&typ=s"); exit;
    }
    header("Location: departments.php?tab=$active_tab"); exit;
}

// Flash from redirect
$message  = htmlspecialchars(urldecode($_GET['msg'] ?? ''));
$msg_type = ($_GET['typ'] ?? '') === 'e' ? 'error' : 'success';

$colleges = $conn->query("SELECT * FROM colleges ORDER BY college_name");
$depts    = $conn->query("SELECT d.*, c.college_name FROM departments d JOIN colleges c ON c.id=d.college_id ORDER BY c.college_name, d.department_name");
$programs = $conn->query("SELECT p.*, d.department_name, c.college_name FROM programs p JOIN departments d ON d.id=p.department_id JOIN colleges c ON c.id=d.college_id ORDER BY c.college_name, p.program_name");
$areas    = $conn->query("SELECT * FROM areas ORDER BY sort_order, area_name");
$levels   = $conn->query("SELECT * FROM accreditation_levels ORDER BY level_order, level_name");

$uid         = (int)$_SESSION['user_id'];
$notif_count = (int)$conn->query("SELECT COUNT(*) c FROM notifications WHERE user_id=$uid AND is_read=0")->fetch_assoc()['c'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <title>Programs, Areas &amp; Colleges — QA System</title>
    <?php include 'head.php'; ?>
    <style>
    .tab-btn { padding:8px 18px;border-radius:8px;font-family:inherit;font-size:.85rem;color:var(--muted);cursor:pointer;transition:all .2s;text-decoration:none;display:inline-block;border:none;background:none; }
    .tab-btn.active { background:var(--primary);color:white; }
    .tab-btn:hover:not(.active) { background:var(--primary-xlight);color:var(--primary); }
    </style>
</head>
<body>
<?php include 'sidebar.php'; ?>

<div class="main-content">
    <div class="topbar">
        <button class="sidebar-toggle" id="sidebar-toggle" aria-label="Toggle menu">
                <svg viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M3 5a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zM3 10a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zM3 15a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1z" clip-rule="evenodd"/></svg>
            </button>
            <div class="topbar-title">Programs, Areas &amp; Colleges</div>
        <div class="topbar-right">
            <a href="notifications.php" class="notif-btn">
                <svg viewBox="0 0 20 20" fill="currentColor"><path d="M10 2a6 6 0 00-6 6v3.586l-.707.707A1 1 0 004 14h12a1 1 0 00.707-1.707L16 11.586V8a6 6 0 00-6-6zM10 18a3 3 0 01-3-3h6a3 3 0 01-3 3z"/></svg>
                <?php if ($notif_count > 0): ?><span class="notif-badge"><?= $notif_count ?></span><?php endif; ?>
            </a>
        </div>
    </div>

    <div class="page-body">
        <?php if ($message): ?>
        <div class="alert alert-<?= $msg_type ?>">
            <svg viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
            <?= $message ?>
        </div>
        <?php endif; ?>

        <div class="page-header">
            <h1 class="page-heading">Programs, Areas &amp; Colleges</h1>
        </div>

        <div style="display:flex;gap:4px;background:white;padding:6px;border-radius:12px;border:1px solid var(--border);margin-bottom:24px;width:fit-content;">
            <a href="?tab=colleges"    class="tab-btn <?= $active_tab==='colleges'?'active':'' ?>">
                Colleges
                <span style="font-size:.72rem;opacity:.7;">(<?= $colleges->num_rows ?>)</span>
            </a>
            <a href="?tab=departments" class="tab-btn <?= $active_tab==='departments'?'active':'' ?>">
                Departments
                <span style="font-size:.72rem;opacity:.7;">(<?= $depts->num_rows ?>)</span>
            </a>
            <a href="?tab=programs"    class="tab-btn <?= $active_tab==='programs'?'active':'' ?>">
                Programs
                <span style="font-size:.72rem;opacity:.7;">(<?= $programs->num_rows ?>)</span>
            </a>
            <a href="?tab=areas"       class="tab-btn <?= $active_tab==='areas'?'active':'' ?>">
                Areas
                <span style="font-size:.72rem;opacity:.7;">(<?= $areas->num_rows ?>)</span>
            </a>
            <a href="?tab=levels"      class="tab-btn <?= $active_tab==='levels'?'active':'' ?>">
                Accreditation Levels
                <span style="font-size:.72rem;opacity:.7;">(<?= $levels->num_rows ?>)</span>
            </a>
        </div>

        <?php if ($active_tab === 'colleges'): ?>
        <!-- ══ COLLEGES ══ -->
        <div style="display:grid;grid-template-columns:1fr 360px;gap:20px;">
            <div class="card">
                <div class="card-header"><span class="card-title">Colleges</span>
                    <span class="text-sm text-muted"><?= $colleges->num_rows ?> records</span>
                </div>
                <div class="table-wrapper">
                    <table>
                        <thead><tr><th>Code</th><th>Name</th><th>Status</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php $colleges->data_seek(0); while ($c = $colleges->fetch_assoc()): ?>
                        <tr>
                            <td class="text-sm"><strong><?= htmlspecialchars($c['college_code']) ?></strong></td>
                            <td><?= htmlspecialchars($c['college_name']) ?></td>
                            <td><span class="badge badge-<?= $c['status'] ?>"><?= ucfirst($c['status']) ?></span></td>
                            <td>
                                <button class="btn btn-ghost btn-sm" onclick='openEditCollege(<?= json_encode($c) ?>)'>Edit</button>
                                <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this college?')">
                                    <input type="hidden" name="form_action" value="delete_college">
                                    <input type="hidden" name="college_id" value="<?= $c['id'] ?>">
                                    <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                </form>
                            </td>
                        </tr>
                        <?php endwhile; ?>
                        <?php if ($colleges->num_rows === 0): ?>
                        <tr><td colspan="4"><div class="empty-state"><p>No colleges yet.</p></div></td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card">
                <div class="card-header"><span class="card-title">Add College</span></div>
                <div class="card-body">
                    <form method="POST">
                        <input type="hidden" name="form_action" value="create_college">
                        <div class="field" style="margin-bottom:12px;"><label>College Code *</label><input type="text" name="college_code" required placeholder="e.g. CAS" maxlength="20"></div>
                        <div class="field" style="margin-bottom:16px;"><label>College Name *</label><input type="text" name="college_name" required placeholder="e.g. College of Arts and Sciences"></div>
                        <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center;">Add College</button>
                    </form>
                </div>
            </div>
        </div>

        <?php elseif ($active_tab === 'departments'): ?>
        <!-- ══ DEPARTMENTS ══ -->
        <div style="display:grid;grid-template-columns:1fr 380px;gap:20px;">
            <div class="card">
                <div class="card-header"><span class="card-title">Departments</span>
                    <span class="text-sm text-muted"><?= $depts->num_rows ?> records</span>
                </div>
                <div class="table-wrapper">
                    <table>
                        <thead><tr><th>Code</th><th>Name</th><th>College</th><th>Status</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php $depts->data_seek(0); while ($d = $depts->fetch_assoc()): ?>
                        <tr>
                            <td class="text-sm"><strong><?= htmlspecialchars($d['department_code']) ?></strong></td>
                            <td><?= htmlspecialchars($d['department_name']) ?></td>
                            <td class="text-sm"><?= htmlspecialchars($d['college_name']) ?></td>
                            <td><span class="badge badge-<?= $d['status'] ?>"><?= ucfirst($d['status']) ?></span></td>
                            <td>
                                <button class="btn btn-ghost btn-sm" onclick='openEditDept(<?= json_encode($d) ?>)'>Edit</button>
                                <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this department?')">
                                    <input type="hidden" name="form_action" value="delete_dept">
                                    <input type="hidden" name="dept_id" value="<?= $d['id'] ?>">
                                    <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                </form>
                            </td>
                        </tr>
                        <?php endwhile; ?>
                        <?php if ($depts->num_rows === 0): ?>
                        <tr><td colspan="5"><div class="empty-state"><p>No departments yet.</p></div></td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card">
                <div class="card-header"><span class="card-title">Add Department</span></div>
                <div class="card-body">
                    <form method="POST">
                        <input type="hidden" name="form_action" value="create_dept">
                        <div class="field" style="margin-bottom:12px;">
                            <label>College *</label>
                            <select name="college_id" required>
                                <option value="">Select college…</option>
                                <?php $colleges->data_seek(0); while ($c = $colleges->fetch_assoc()): ?>
                                <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['college_name']) ?></option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        <div class="field" style="margin-bottom:12px;"><label>Dept. Code *</label><input type="text" name="department_code" required placeholder="e.g. CS-DEPT" maxlength="20"></div>
                        <div class="field" style="margin-bottom:16px;"><label>Dept. Name *</label><input type="text" name="department_name" required></div>
                        <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center;">Add Department</button>
                    </form>
                </div>
            </div>
        </div>

        <?php elseif ($active_tab === 'programs'): ?>
        <!-- ══ PROGRAMS ══ -->
        <div style="display:grid;grid-template-columns:1fr 380px;gap:20px;">
            <div class="card">
                <div class="card-header"><span class="card-title">Programs</span>
                    <span class="text-sm text-muted"><?= $programs->num_rows ?> records</span>
                </div>
                <div class="table-wrapper">
                    <table>
                        <thead><tr><th>Code</th><th>Program Name</th><th>Department</th><th>Status</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php $programs->data_seek(0); while ($p = $programs->fetch_assoc()): ?>
                        <tr>
                            <td class="text-sm"><strong><?= htmlspecialchars($p['program_code']) ?></strong></td>
                            <td>
                                <div><?= htmlspecialchars($p['program_name']) ?></div>
                                <?php if ($p['major']): ?><div class="text-sm text-muted">Major: <?= htmlspecialchars($p['major']) ?></div><?php endif; ?>
                            </td>
                            <td class="text-sm"><?= htmlspecialchars($p['department_name']) ?></td>
                            <td><span class="badge badge-<?= $p['status'] ?>"><?= ucfirst($p['status']) ?></span></td>
                            <td>
                                <button class="btn btn-ghost btn-sm" onclick='openEditProg(<?= json_encode($p) ?>)'>Edit</button>
                                <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this program?')">
                                    <input type="hidden" name="form_action" value="delete_program">
                                    <input type="hidden" name="prog_id" value="<?= $p['id'] ?>">
                                    <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                </form>
                            </td>
                        </tr>
                        <?php endwhile; ?>
                        <?php if ($programs->num_rows === 0): ?>
                        <tr><td colspan="5"><div class="empty-state"><p>No programs yet.</p></div></td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card">
                <div class="card-header"><span class="card-title">Add Program</span></div>
                <div class="card-body">
                    <form method="POST">
                        <input type="hidden" name="form_action" value="create_program">
                        <div class="field" style="margin-bottom:12px;">
                            <label>Department *</label>
                            <select name="department_id" required>
                                <option value="">Select department…</option>
                                <?php $depts->data_seek(0); while ($d = $depts->fetch_assoc()): ?>
                                <option value="<?= $d['id'] ?>"><?= htmlspecialchars($d['college_name'].' — '.$d['department_name']) ?></option>
                                <?php endwhile; ?>
                            </select>
                        </div>
                        <div class="field" style="margin-bottom:12px;"><label>Program Code *</label><input type="text" name="program_code" required placeholder="e.g. BSCS" maxlength="30"></div>
                        <div class="field" style="margin-bottom:12px;"><label>Program Name *</label><input type="text" name="program_name" required></div>
                        <div class="field" style="margin-bottom:16px;"><label>Major (optional)</label><input type="text" name="major" placeholder="e.g. Software Engineering"></div>
                        <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center;">Add Program</button>
                    </form>
                </div>
            </div>
        </div>

        <?php elseif ($active_tab === 'areas'): ?>
        <!-- ══ AREAS ══ -->
        <div style="display:grid;grid-template-columns:1fr 380px;gap:20px;">
            <div class="card">
                <div class="card-header">
                    <span class="card-title">Accreditation Areas</span>
                    <span class="text-sm text-muted"><?= $areas->num_rows ?> areas</span>
                </div>
                <div class="table-wrapper">
                    <table>
                        <thead><tr><th>Order</th><th>Code</th><th>Area Name</th><th>Description</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php $areas->data_seek(0); while ($a = $areas->fetch_assoc()): ?>
                        <tr>
                            <td class="text-sm text-muted"><?= $a['sort_order'] ?></td>
                            <td><span style="font-family:monospace;font-size:.8rem;background:var(--bg);border:1px solid var(--border);border-radius:4px;padding:2px 8px;"><?= htmlspecialchars($a['area_code'] ?? '—') ?></span></td>
                            <td style="font-weight:600;font-size:.88rem;"><?= htmlspecialchars($a['area_name']) ?></td>
                            <td class="text-sm text-muted"><?= htmlspecialchars(mb_substr($a['description'] ?? '',0,60)) ?></td>
                            <td>
                                <div style="display:flex;gap:6px;">
                                    <button class="btn btn-ghost btn-sm" onclick='openEditArea(<?= json_encode($a) ?>)'>Edit</button>
                                    <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this area?')">
                                        <input type="hidden" name="form_action" value="delete_area">
                                        <input type="hidden" name="area_id" value="<?= $a['id'] ?>">
                                        <button class="btn btn-danger btn-sm" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <?php endwhile; ?>
                        <?php if ($areas->num_rows === 0): ?>
                        <tr><td colspan="5"><div class="empty-state"><p>No areas yet.</p></div></td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card">
                <div class="card-header"><span class="card-title">Add Area</span></div>
                <div class="card-body">
                    <form method="POST">
                        <input type="hidden" name="form_action" value="create_area">
                        <div class="field" style="margin-bottom:12px;"><label>Area Name *</label><input type="text" name="area_name" required placeholder="e.g. Governance and Management"></div>
                        <div class="field" style="margin-bottom:12px;"><label>Area Code</label><input type="text" name="area_code" placeholder="e.g. A1" maxlength="30"></div>
                        <div class="field" style="margin-bottom:12px;"><label>Description</label><textarea name="description" rows="2" placeholder="Brief description…"></textarea></div>
                        <div class="field" style="margin-bottom:16px;"><label>Sort Order</label><input type="number" name="sort_order" value="0" min="0"></div>
                        <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center;">Add Area</button>
                    </form>
                </div>
            </div>
        </div>

        <?php elseif ($active_tab === 'levels'): ?>
        <!-- ══ ACCREDITATION LEVELS ══ -->
        <div style="display:grid;grid-template-columns:1fr 380px;gap:20px;">
            <div class="card">
                <div class="card-header">
                    <span class="card-title">Accreditation Levels</span>
                    <span class="text-sm text-muted"><?= $levels->num_rows ?> levels</span>
                </div>
                <div class="table-wrapper">
                    <table>
                        <thead><tr><th>Order</th><th>Level Name</th><th>Description</th><th>Actions</th></tr></thead>
                        <tbody>
                        <?php $levels->data_seek(0); while ($lv = $levels->fetch_assoc()): ?>
                        <tr>
                            <td><span style="font-family:monospace;font-size:.8rem;font-weight:700;color:var(--primary);"><?= $lv['level_order'] ?></span></td>
                            <td style="font-weight:600;font-size:.88rem;"><?= htmlspecialchars($lv['level_name']) ?></td>
                            <td class="text-sm text-muted"><?= htmlspecialchars(mb_substr($lv['description'] ?? '',0,80)) ?></td>
                            <td>
                                <div style="display:flex;gap:6px;">
                                    <button class="btn btn-ghost btn-sm" onclick='openEditLevel(<?= json_encode($lv) ?>)'>Edit</button>
                                    <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this level?')">
                                        <input type="hidden" name="form_action" value="delete_level">
                                        <input type="hidden" name="level_id" value="<?= $lv['id'] ?>">
                                        <button class="btn btn-danger btn-sm" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <?php endwhile; ?>
                        <?php if ($levels->num_rows === 0): ?>
                        <tr><td colspan="4"><div class="empty-state"><p>No accreditation levels yet.</p></div></td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card">
                <div class="card-header"><span class="card-title">Add Accreditation Level</span></div>
                <div class="card-body">
                    <form method="POST">
                        <input type="hidden" name="form_action" value="create_level">
                        <div class="field" style="margin-bottom:12px;"><label>Level Name *</label><input type="text" name="level_name" required placeholder="e.g. Level I Candidate Status"></div>
                        <div class="field" style="margin-bottom:12px;"><label>Order</label><input type="number" name="level_order" value="<?= $levels->num_rows + 1 ?>" min="1"></div>
                        <div class="field" style="margin-bottom:16px;"><label>Description</label><textarea name="description" rows="3" placeholder="Brief description of this accreditation level…"></textarea></div>
                        <button type="submit" class="btn btn-primary" style="width:100%;justify-content:center;">Add Level</button>
                    </form>
                </div>
            </div>
        </div>

        <?php endif; ?>
    </div>
</div>

<!-- Edit College Modal -->
<div class="modal-overlay" id="editCollegeModal">
    <div class="modal" style="max-width:440px;">
        <div class="modal-header">
            <span class="modal-title">Edit College</span>
            <button type="button" class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button>
        </div>
        <form method="POST">
            <div class="modal-body">
                <input type="hidden" name="form_action" value="edit_college">
                <input type="hidden" name="college_id" id="ec_id">
                <div class="form-row cols-2">
                    <div class="field"><label>Code *</label><input type="text" name="college_code" id="ec_code" required maxlength="20"></div>
                    <div class="field"><label>Status</label>
                        <select name="status" id="ec_status">
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </div>
                </div>
                <div class="form-row">
                    <div class="field"><label>College Name *</label><input type="text" name="college_name" id="ec_name" required></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="this.closest('.modal-overlay').classList.remove('open')">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Department Modal -->
<div class="modal-overlay" id="editDeptModal">
    <div class="modal" style="max-width:480px;">
        <div class="modal-header">
            <span class="modal-title">Edit Department</span>
            <button type="button" class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button>
        </div>
        <form method="POST">
            <div class="modal-body">
                <input type="hidden" name="form_action" value="edit_dept">
                <input type="hidden" name="dept_id" id="ed_id">
                <div class="form-row cols-2">
                    <div class="field"><label>Code *</label><input type="text" name="department_code" id="ed_code" required maxlength="20"></div>
                    <div class="field"><label>Status</label>
                        <select name="status" id="ed_status">
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </div>
                </div>
                <div class="form-row">
                    <div class="field"><label>Department Name *</label><input type="text" name="department_name" id="ed_name" required></div>
                </div>
                <div class="form-row">
                    <div class="field"><label>College *</label>
                        <select name="college_id" id="ed_college" required>
                            <?php $colleges->data_seek(0); while ($c = $colleges->fetch_assoc()): ?>
                            <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['college_name']) ?></option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="this.closest('.modal-overlay').classList.remove('open')">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Program Modal -->
<div class="modal-overlay" id="editProgModal">
    <div class="modal" style="max-width:500px;">
        <div class="modal-header">
            <span class="modal-title">Edit Program</span>
            <button type="button" class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button>
        </div>
        <form method="POST">
            <div class="modal-body">
                <input type="hidden" name="form_action" value="edit_program">
                <input type="hidden" name="prog_id" id="ep_id">
                <div class="form-row cols-2">
                    <div class="field"><label>Code *</label><input type="text" name="program_code" id="ep_code" required maxlength="30"></div>
                    <div class="field"><label>Status</label>
                        <select name="status" id="ep_status">
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </div>
                </div>
                <div class="form-row">
                    <div class="field"><label>Program Name *</label><input type="text" name="program_name" id="ep_name" required></div>
                </div>
                <div class="form-row cols-2">
                    <div class="field"><label>Major</label><input type="text" name="major" id="ep_major"></div>
                    <div class="field"><label>Department *</label>
                        <select name="department_id" id="ep_dept" required>
                            <?php $depts->data_seek(0); while ($d = $depts->fetch_assoc()): ?>
                            <option value="<?= $d['id'] ?>"><?= htmlspecialchars($d['department_name']) ?></option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="this.closest('.modal-overlay').classList.remove('open')">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<script>
function openEditCollege(c) {
    document.getElementById('ec_id').value     = c.id;
    document.getElementById('ec_code').value   = c.college_code;
    document.getElementById('ec_name').value   = c.college_name;
    document.getElementById('ec_status').value = c.status;
    document.getElementById('editCollegeModal').classList.add('open');
}
function openEditDept(d) {
    document.getElementById('ed_id').value      = d.id;
    document.getElementById('ed_code').value    = d.department_code;
    document.getElementById('ed_name').value    = d.department_name;
    document.getElementById('ed_college').value = d.college_id;
    document.getElementById('ed_status').value  = d.status;
    document.getElementById('editDeptModal').classList.add('open');
}
function openEditProg(p) {
    document.getElementById('ep_id').value     = p.id;
    document.getElementById('ep_code').value   = p.program_code;
    document.getElementById('ep_name').value   = p.program_name;
    document.getElementById('ep_major').value  = p.major || '';
    document.getElementById('ep_dept').value   = p.department_id;
    document.getElementById('ep_status').value = p.status;
    document.getElementById('editProgModal').classList.add('open');
}
function openEditArea(a) {
    document.getElementById('ea_id').value   = a.id;
    document.getElementById('ea_code').value = a.area_code || '';
    document.getElementById('ea_name').value = a.area_name;
    document.getElementById('ea_desc').value = a.description || '';
    document.getElementById('ea_sort').value = a.sort_order || 0;
    document.getElementById('editAreaModal').classList.add('open');
}
function openEditLevel(lv) {
    document.getElementById('el_id').value    = lv.id;
    document.getElementById('el_name').value  = lv.level_name;
    document.getElementById('el_order').value = lv.level_order;
    document.getElementById('el_desc').value  = lv.description || '';
    document.getElementById('editLevelModal').classList.add('open');
}
</script>

<!-- Edit Area Modal -->
<div class="modal-overlay" id="editAreaModal">
    <div class="modal" style="max-width:480px;">
        <div class="modal-header">
            <span class="modal-title">Edit Area</span>
            <button type="button" class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button>
        </div>
        <form method="POST">
            <div class="modal-body">
                <input type="hidden" name="form_action" value="edit_area">
                <input type="hidden" name="area_id" id="ea_id">
                <div class="form-row"><div class="field"><label>Area Name *</label><input type="text" name="area_name" id="ea_name" required></div></div>
                <div class="form-row cols-2">
                    <div class="field"><label>Area Code</label><input type="text" name="area_code" id="ea_code" maxlength="30"></div>
                    <div class="field"><label>Sort Order</label><input type="number" name="sort_order" id="ea_sort" min="0"></div>
                </div>
                <div class="form-row"><div class="field"><label>Description</label><textarea name="description" id="ea_desc" rows="3"></textarea></div></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="this.closest('.modal-overlay').classList.remove('open')">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Edit Level Modal -->
<div class="modal-overlay" id="editLevelModal">
    <div class="modal" style="max-width:480px;">
        <div class="modal-header">
            <span class="modal-title">Edit Accreditation Level</span>
            <button type="button" class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button>
        </div>
        <form method="POST">
            <div class="modal-body">
                <input type="hidden" name="form_action" value="edit_level">
                <input type="hidden" name="level_id" id="el_id">
                <div class="form-row"><div class="field"><label>Level Name *</label><input type="text" name="level_name" id="el_name" required></div></div>
                <div class="form-row"><div class="field"><label>Order</label><input type="number" name="level_order" id="el_order" min="1"></div></div>
                <div class="form-row"><div class="field"><label>Description</label><textarea name="description" id="el_desc" rows="3"></textarea></div></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="this.closest('.modal-overlay').classList.remove('open')">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>
</body>
</html>
