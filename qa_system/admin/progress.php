<?php
session_start();
include '../database/db_connect.php';
include '../auth.php';
require_login(['qa_director','qa_staff']);
$active_nav = 'progress';

// ── Filters ───────────────────────────────────────────────────
// KEY FIX: Use a sentinel to distinguish "page first load" (no GET param at all)
// from "user explicitly chose All Years" (GET param present but empty string).
// Without this, the page always snaps back to the latest year even after choosing "All Years".
$year_param_sent = array_key_exists('year', $_GET);
$year_f_raw      = $year_param_sent ? trim($_GET['year']) : '__FIRST_LOAD__';
$coll_f          = (int)($_GET['college'] ?? 0);

// Available academic years from actual documents
$years_q = $conn->query("SELECT DISTINCT academic_year FROM documents WHERE academic_year IS NOT NULL AND academic_year!='' ORDER BY academic_year DESC");
$years   = [];
while ($y = $years_q->fetch_assoc()) $years[] = $y['academic_year'];

// On first load (no year param), default to most recent year for a useful default view
if ($year_f_raw === '__FIRST_LOAD__') {
    $year_f = !empty($years) ? $years[0] : '';
} else {
    // User explicitly chose something — respect it (even if empty = All Years)
    $year_f = $year_f_raw;
}
$year_f_safe = $conn->real_escape_string($year_f);

// SQL fragments
$year_sql  = ($year_f !== '') ? "AND d.academic_year='$year_f_safe'" : '';
$coll_and  = $coll_f ? "AND c.id=$coll_f" : '';
$coll_where= $coll_f ? "WHERE id=$coll_f" : '';

// ── Colleges list (for dropdown) ──────────────────────────────
$colleges_q = $conn->query("SELECT id, college_name, college_code FROM colleges ORDER BY college_name");

// ── All accreditation areas ────────────────────────────────────
$areas_q = $conn->query("SELECT id, area_code, area_name, sort_order FROM areas ORDER BY sort_order, area_name");
$areas = [];
while ($a = $areas_q->fetch_assoc()) $areas[] = $a;
$total_areas = count($areas);

// ── Coverage data: docs per (college, dept, area) ─────────────
// FIX: Restructure SQL so year filter is in WHERE, not embedded in JOIN ON,
// and college filter is applied cleanly. This avoids the broken WHERE-after-JOIN-ON pattern.
$coverage_where = "d.deleted_at IS NULL $year_sql $coll_and";
$coverage_sql = "
    SELECT
        c.id  AS college_id,
        dp.id AS dept_id,
        dp.department_name,
        dp.department_code,
        d.area_id,
        COUNT(d.id) AS total,
        SUM(CASE WHEN d.status NOT IN ('draft','archived')                                           THEN 1 ELSE 0 END) AS submitted,
        SUM(CASE WHEN d.status = 'approved'                                                          THEN 1 ELSE 0 END) AS approved,
        SUM(CASE WHEN d.status = 'revision_requested'                                                THEN 1 ELSE 0 END) AS needs_revision,
        SUM(CASE WHEN d.status IN ('submitted','under_review')                                       THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN d.deadline < CURDATE() AND d.status NOT IN ('approved','archived','rejected')  THEN 1 ELSE 0 END) AS overdue
    FROM documents d
    JOIN programs p     ON p.id   = d.program_id
    JOIN departments dp ON dp.id  = p.department_id
    JOIN colleges c     ON c.id   = dp.college_id
    WHERE $coverage_where
    GROUP BY c.id, dp.id, dp.department_name, dp.department_code, d.area_id
";
$cov_q = $conn->query($coverage_sql);
// FIX: safe guard — don't use ArrayObject (it has no fetch_assoc), just use empty array
$cov_rows = [];
if ($cov_q) {
    while ($row = $cov_q->fetch_assoc()) $cov_rows[] = $row;
}

// ── Build lookup arrays ───────────────────────────────────────
$cov_data     = [];  // [cid][did][aid] => stats
$dept_info    = [];  // [cid][did] => {department_name, department_code}
$college_info = [];  // [cid] => {college_name, college_code}

// Load colleges (filtered if needed)
$cq2 = $conn->query("SELECT id, college_name, college_code FROM colleges $coll_where ORDER BY college_name");
while ($cr = $cq2->fetch_assoc()) {
    $cid = (int)$cr['id'];
    $college_info[$cid] = $cr;
    $cov_data[$cid]     = [];
}

// Load all departments (we always load all so empty depts still show in the dept_info map)
$dept_where = $coll_f ? "WHERE d.college_id=$coll_f" : '';
$dq = $conn->query("SELECT d.id, d.department_name, d.department_code, d.college_id FROM departments d $dept_where ORDER BY d.department_name");
while ($dr = $dq->fetch_assoc()) {
    $dept_info[(int)$dr['college_id']][(int)$dr['id']] = [
        'id'              => (int)$dr['id'],
        'department_name' => $dr['department_name'],
        'department_code' => $dr['department_code'] ?? '',
    ];
}

foreach ($cov_rows as $row) {
    $cid = (int)$row['college_id'];
    $did = (int)$row['dept_id'];
    $aid = (int)$row['area_id'];
    if (!isset($cov_data[$cid][$did])) $cov_data[$cid][$did] = [];
    $cov_data[$cid][$did][$aid] = [
        'total'          => (int)$row['total'],
        'submitted'      => (int)$row['submitted'],
        'approved'       => (int)$row['approved'],
        'needs_revision' => (int)$row['needs_revision'],
        'pending'        => (int)$row['pending'],
        'overdue'        => (int)$row['overdue'],
    ];
}

function areas_covered(array $area_map): int {
    $n = 0;
    foreach ($area_map as $s) { if ((int)($s['approved'] ?? 0) > 0) $n++; }
    return $n;
}
function areas_submitted(array $area_map): int {
    $n = 0;
    foreach ($area_map as $s) {
        if ((int)($s['submitted'] ?? 0) > 0 || (int)($s['approved'] ?? 0) > 0) $n++;
    }
    return $n;
}

$college_area_map = [];
foreach ($cov_data as $cid => $depts) {
    $college_area_map[$cid] = [];
    foreach ($depts as $did => $areas_d) {
        foreach ($areas_d as $aid => $s) {
            if (!isset($college_area_map[$cid][$aid])) {
                $college_area_map[$cid][$aid] = ['total'=>0,'submitted'=>0,'approved'=>0,'needs_revision'=>0,'pending'=>0,'overdue'=>0];
            }
            foreach ($s as $k => $v) $college_area_map[$cid][$aid][$k] += $v;
        }
    }
}

// ── Global (system-wide) area map ────────────────────────────
$global_area_map = [];
foreach ($college_area_map as $amap) {
    foreach ($amap as $aid => $s) {
        if (!isset($global_area_map[$aid])) $global_area_map[$aid] = ['approved'=>0,'submitted'=>0,'total'=>0,'overdue'=>0,'pending'=>0,'needs_revision'=>0];
        foreach ($s as $k => $v) $global_area_map[$aid][$k] += $v;
    }
}
$global_areas_covered   = areas_covered($global_area_map);
$global_areas_submitted = areas_submitted($global_area_map);

// ── Summary stat queries — FIX: apply BOTH year AND college filters ──
// For college filter we need to join through programs/departments
$stat_join  = $coll_f
    ? "JOIN programs p ON p.id=d.program_id JOIN departments dp ON dp.id=p.department_id JOIN colleges c ON c.id=dp.college_id"
    : '';
$stat_where = "d.deleted_at IS NULL $year_sql" . ($coll_f ? " AND c.id=$coll_f" : '');

$total_docs    = (int)$conn->query("SELECT COUNT(*) c FROM documents d $stat_join WHERE $stat_where")->fetch_assoc()['c'];
$approved_docs = (int)$conn->query("SELECT COUNT(*) c FROM documents d $stat_join WHERE d.status='approved' AND $stat_where")->fetch_assoc()['c'];
$submitted_docs= (int)$conn->query("SELECT COUNT(*) c FROM documents d $stat_join WHERE d.status NOT IN ('draft','archived') AND $stat_where")->fetch_assoc()['c'];
$pending_review= (int)$conn->query("SELECT COUNT(*) c FROM documents d $stat_join WHERE d.status IN ('submitted','under_review') AND $stat_where")->fetch_assoc()['c'];
$overdue_docs  = (int)$conn->query("SELECT COUNT(*) c FROM documents d $stat_join WHERE d.deadline < CURDATE() AND d.status NOT IN ('approved','archived','rejected') AND $stat_where")->fetch_assoc()['c'];

$uid         = (int)$_SESSION['user_id'];
$notif_count = (int)$conn->query("SELECT COUNT(*) c FROM notifications WHERE user_id=$uid AND is_read=0")->fetch_assoc()['c'];

// ── Export URL params — FIX: export_files.php uses college_ids[], not college ──
$export_qs = 'type=csv';
if ($year_f !== '') $export_qs_year = '&year='.urlencode($year_f); else $export_qs_year = '';
if ($coll_f)        $export_qs_coll = '&college_ids[]='.$coll_f;   else $export_qs_coll = '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<title>Progress Tracking — QA System</title>
<?php include 'head.php'; ?>
<style>
.prog-cell { text-align:center; padding:8px 6px; min-width:72px; }
.area-th   { font-size:.7rem; max-width:80px; word-break:break-word; text-align:center; padding:8px 4px; line-height:1.3; }
.college-head { background:var(--primary); color:white; padding:14px 20px; border-radius:10px 10px 0 0; display:flex; align-items:center; justify-content:space-between; }
.dept-row td  { font-size:.8rem; padding:9px 12px; }
/* Heatmap: no docs / has docs not approved / approved */
.heat-0 { background:#f8f9fc; }
.heat-1 { background:#dbeafe; }
.heat-5 { background:#22c55e; color:white; }
.scard-prog { background:white; border:1.5px solid var(--border); border-radius:12px; padding:16px 20px; }
.scard-prog .n { font-size:1.8rem; font-weight:700; }
.scard-prog .l { font-size:.72rem; color:var(--muted); text-transform:uppercase; letter-spacing:.8px; margin-top:2px; }
.stat-tooltip { position:relative; cursor:default; }
.stat-tooltip:hover::after {
    content:attr(data-tip);
    position:absolute; bottom:calc(100% + 6px); left:50%; transform:translateX(-50%);
    background:#1e293b; color:white; padding:4px 10px; border-radius:6px;
    font-size:.72rem; white-space:nowrap; z-index:10; pointer-events:none;
}
@media print { .sidebar,.topbar { display:none !important; } .main-content { margin:0 !important; } }
</style>
</head>
<body>
<?php include 'sidebar.php'; ?>
<div class="main-content">
  <div class="topbar">
    <button class="sidebar-toggle" id="sidebar-toggle" aria-label="Toggle menu">
                <svg viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M3 5a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zM3 10a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zM3 15a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1z" clip-rule="evenodd"/></svg>
            </button>
            <div class="topbar-title">Progress Tracking</div>
    <div class="topbar-right">
      <button onclick="window.print()" class="btn btn-outline btn-sm">
        <svg viewBox="0 0 20 20" fill="currentColor" style="width:14px;height:14px;"><path fill-rule="evenodd" d="M5 4v3H4a2 2 0 00-2 2v3a2 2 0 002 2h1v2a1 1 0 001 1h8a1 1 0 001-1v-2h1a2 2 0 002-2V9a2 2 0 00-2-2h-1V4a1 1 0 00-1-1H6a1 1 0 00-1 1zm2 0h6v3H7V4zm-1 9v-1h8v1H6zm9-4a1 1 0 11-2 0 1 1 0 012 0z" clip-rule="evenodd"/></svg>
        Print
      </button>
      <a href="export_files.php?type=csv<?=$export_qs_year?><?=$export_qs_coll?>" class="btn btn-outline btn-sm">
        <svg viewBox="0 0 20 20" fill="currentColor" style="width:14px;height:14px;"><path fill-rule="evenodd" d="M3 17a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zm3.293-7.707a1 1 0 011.414 0L9 10.586V3a1 1 0 112 0v7.586l1.293-1.293a1 1 0 111.414 1.414l-3 3a1 1 0 01-1.414 0l-3-3a1 1 0 010-1.414z" clip-rule="evenodd"/></svg>
        Export CSV
      </a>
      <a href="export_files.php?type=zip<?=$export_qs_year?><?=$export_qs_coll?>" class="btn btn-outline btn-sm">
        <svg viewBox="0 0 20 20" fill="currentColor" style="width:14px;height:14px;"><path fill-rule="evenodd" d="M4 4a2 2 0 012-2h4.586A2 2 0 0112 2.586L15.414 6A2 2 0 0116 7.414V16a2 2 0 01-2 2H6a2 2 0 01-2-2V4z" clip-rule="evenodd"/></svg>
        Export ZIP
      </a>
      <a href="notifications.php" class="notif-btn">
        <svg viewBox="0 0 20 20" fill="currentColor"><path d="M10 2a6 6 0 00-6 6v3.586l-.707.707A1 1 0 004 14h12a1 1 0 00.707-1.707L16 11.586V8a6 6 0 00-6-6zM10 18a3 3 0 01-3-3h6a3 3 0 01-3 3z"/></svg>
        <?php if ($notif_count > 0): ?><span class="notif-badge"><?=$notif_count?></span><?php endif; ?>
      </a>
    </div>
  </div>

  <div class="page-body">
    <div class="page-header">
      <div>
        <h1 class="page-heading">Accreditation Progress</h1>
        <p class="page-subheading">
          College-level document completion tracking —
          <?= $year_f !== '' ? htmlspecialchars($year_f) : 'All Years' ?>
          <?= $coll_f ? ' · ' . htmlspecialchars($college_info[$coll_f]['college_name'] ?? '') : '' ?>
        </p>
      </div>
      <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
        <form method="GET" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">

          <!-- Year dropdown -->
          <!-- FIX: value="" for All Years; selected is checked strictly.
               The form always submits the year param so the sentinel logic above
               correctly knows the user made an explicit choice. -->
          <select name="year" onchange="this.form.submit()"
                  style="padding:8px 12px;border:1.5px solid var(--border);border-radius:8px;font-size:.85rem;font-family:inherit;">
            <option value=""<?= $year_f === '' ? ' selected' : '' ?>>All Years</option>
            <?php foreach ($years as $y): ?>
            <option value="<?= htmlspecialchars($y) ?>"<?= $year_f === $y ? ' selected' : '' ?>><?= htmlspecialchars($y) ?></option>
            <?php endforeach; ?>
          </select>

          <!-- College dropdown -->
          <select name="college" onchange="this.form.submit()"
                  style="padding:8px 12px;border:1.5px solid var(--border);border-radius:8px;font-size:.85rem;font-family:inherit;">
            <option value="">All Colleges</option>
            <?php $colleges_q->data_seek(0); while ($c = $colleges_q->fetch_assoc()): ?>
            <option value="<?= $c['id'] ?>"<?= $coll_f == $c['id'] ? ' selected' : '' ?>><?= htmlspecialchars($c['college_name']) ?></option>
            <?php endwhile; ?>
          </select>

          <?php if ($year_f !== '' || $coll_f): ?>
          <a href="progress.php" class="btn btn-ghost btn-sm" style="white-space:nowrap;">✕ Clear filters</a>
          <?php endif; ?>

        </form>
      </div>
    </div>

    <?php
    $overall_area_pct = $total_areas > 0 ? round($global_areas_covered  / $total_areas * 100) : 0;
    $submit_area_pct  = $total_areas > 0 ? round($global_areas_submitted / $total_areas * 100) : 0;
    ?>

    <!-- Summary stat cards -->
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:14px;margin-bottom:24px;">
      <div class="scard-prog" style="border-color:var(--primary-light);">
        <div class="n" style="color:var(--primary);"><?= $total_areas ?></div>
        <div class="l">Defined Accreditation Areas</div>
      </div>
      <div class="scard-prog">
        <div class="n" style="color:var(--primary-light);"><?= $global_areas_submitted ?>/<?= $total_areas ?></div>
        <div class="l">Areas with Submissions<br><span style="color:var(--muted);font-size:.7rem;"><?= $submit_area_pct ?>% covered</span></div>
      </div>
      <div class="scard-prog">
        <div class="n" style="color:#d97706;"><?= $pending_review ?></div>
        <div class="l">Docs Pending Review</div>
      </div>
      <div class="scard-prog">
        <div class="n" style="color:var(--status-approved);"><?= $global_areas_covered ?>/<?= $total_areas ?></div>
        <div class="l">Areas Approved<br><span style="color:var(--muted);font-size:.7rem;"><?= $overall_area_pct ?>% complete</span></div>
      </div>
      <div class="scard-prog" style="border-color:<?= $overdue_docs > 0 ? '#fca5a5' : 'var(--border)' ?>;">
        <div class="n" style="color:<?= $overdue_docs > 0 ? '#dc2626' : 'var(--muted)' ?>;"><?= $overdue_docs ?></div>
        <div class="l">Overdue Docs</div>
      </div>
    </div>

    <!-- Overall progress bar -->
    <div class="card" style="padding:20px 24px;margin-bottom:24px;">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
        <span style="font-weight:600;font-size:.9rem;">
          Overall Area Coverage — <?= $year_f !== '' ? htmlspecialchars($year_f) : 'All Years' ?>
        </span>
        <span style="font-weight:700;font-size:1.1rem;color:<?= $overall_area_pct >= 80 ? 'var(--status-approved)' : ($overall_area_pct >= 50 ? 'var(--accent)' : '#dc2626') ?>">
          <?= $global_areas_covered ?> / <?= $total_areas ?> areas (<?= $overall_area_pct ?>%)
        </span>
      </div>
      <div style="height:14px;border-radius:7px;background:#e2e8f0;overflow:hidden;position:relative;">
        <div style="position:absolute;left:0;top:0;height:100%;border-radius:7px;background:#bfdbfe;width:<?= $submit_area_pct ?>%;"></div>
        <div style="position:absolute;left:0;top:0;height:100%;border-radius:7px;background:var(--status-approved);width:<?= $overall_area_pct ?>%;transition:width .8s;"></div>
      </div>
      <div style="display:flex;gap:20px;margin-top:12px;font-size:.78rem;color:var(--muted);flex-wrap:wrap;">
        <span>■ <span style="color:var(--status-approved);">Areas w/ Approved Doc (<?= $global_areas_covered ?>)</span></span>
        <span>■ <span style="color:#93c5fd;">Areas w/ Any Submission (<?= $global_areas_submitted ?>)</span></span>
        <span>■ <span style="color:#cbd5e1;">Not Started (<?= $total_areas - $global_areas_submitted ?>)</span></span>
      </div>
      <div style="margin-top:10px;font-size:.78rem;color:var(--muted);">
        Total documents: <?= $total_docs ?> &middot;
        Approved: <?= $approved_docs ?> &middot;
        Submitted (all): <?= $submitted_docs ?> &middot;
        Pending review: <?= $pending_review ?>
      </div>
    </div>

    <!-- Heatmap legend -->
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:16px;font-size:.78rem;color:var(--muted);">
      <strong style="color:var(--text);">Cell = area coverage:</strong>
      <span class="heat-0" style="padding:3px 10px;border-radius:4px;border:1px solid var(--border);">No docs</span>
      <span class="heat-1" style="padding:3px 10px;border-radius:4px;">Has docs, none approved yet</span>
      <span class="heat-5" style="padding:3px 10px;border-radius:4px;">✓ Approved</span>
      <span style="margin-left:4px;">· Total column = areas approved / <?= $total_areas ?> defined</span>
    </div>

    <?php if (empty($college_info)): ?>
    <div class="card">
      <div class="empty-state" style="padding:60px 24px;">
        <p>No data found. Upload and submit documents to see progress here.</p>
      </div>
    </div>

    <?php else: foreach ($college_info as $cid => $col_inf):
      $c_area_map  = $college_area_map[$cid] ?? [];
      $c_covered   = areas_covered($c_area_map);
      $c_submitted = areas_submitted($c_area_map);
      $c_pct       = $total_areas > 0 ? round($c_covered  / $total_areas * 100) : 0;
      $c_sub_pct   = $total_areas > 0 ? round($c_submitted / $total_areas * 100) : 0;
      $c_depts     = $dept_info[$cid] ?? [];

      // Skip colleges with no document data unless we're filtering to just that college
      $has_data = !empty($cov_data[$cid]) && array_sum(
          array_map(function($d) { return array_sum(array_column($d, 'total')); }, $cov_data[$cid])
      ) > 0;
      if (!$has_data && !$coll_f) continue;
    ?>
    <div style="margin-bottom:28px;border-radius:12px;overflow:hidden;border:1.5px solid var(--border);">

      <!-- College header -->
      <div class="college-head">
        <div>
          <div style="font-weight:700;font-size:1rem;"><?= htmlspecialchars($col_inf['college_name']) ?></div>
          <?php if (!empty($col_inf['college_code'])): ?>
          <div style="font-size:.78rem;opacity:.75;"><?= htmlspecialchars($col_inf['college_code']) ?></div>
          <?php endif; ?>
        </div>
        <div style="display:flex;gap:24px;align-items:center;">
          <div style="text-align:right;">
            <div style="font-size:1.4rem;font-weight:700;color:var(--accent);"><?= $c_pct ?>%</div>
            <div style="font-size:.7rem;opacity:.7;">Complete</div>
          </div>
          <div style="text-align:right;">
            <div style="font-size:1.4rem;font-weight:700;"><?= $c_covered ?>/<?= $total_areas ?></div>
            <div style="font-size:.7rem;opacity:.7;">Areas Approved</div>
          </div>
          <div style="text-align:right;">
            <div style="font-size:1.4rem;font-weight:700;color:#86efac;"><?= $c_submitted ?>/<?= $total_areas ?></div>
            <div style="font-size:.7rem;opacity:.7;">Areas Submitted</div>
          </div>
        </div>
      </div>

      <!-- College-level progress bar -->
      <div style="background:white;padding:10px 16px;border-bottom:1px solid var(--border);">
        <div style="height:8px;border-radius:4px;background:#e2e8f0;overflow:hidden;position:relative;">
          <div style="position:absolute;left:0;top:0;height:100%;background:#bfdbfe;width:<?= $c_sub_pct ?>%;border-radius:4px;"></div>
          <div style="position:absolute;left:0;top:0;height:100%;background:var(--status-approved);width:<?= $c_pct ?>%;border-radius:4px;"></div>
        </div>
      </div>

      <!-- Area heatmap table -->
      <?php if (!empty($areas)): ?>
      <div style="overflow-x:auto;background:white;">
        <table style="border-collapse:collapse;width:100%;min-width:600px;">
          <thead>
            <tr style="background:var(--bg);">
              <th style="text-align:left;padding:10px 14px;font-size:.78rem;font-weight:600;border-bottom:1px solid var(--border);min-width:180px;position:sticky;left:0;background:var(--bg);z-index:1;">
                Department
              </th>
              <?php foreach ($areas as $area): ?>
              <th class="area-th" style="border-bottom:1px solid var(--border);border-left:1px solid var(--border);"
                  title="<?= htmlspecialchars($area['area_name']) ?>">
                <?php if ($area['area_code']): ?>
                <div style="color:var(--primary-light);margin-bottom:2px;"><?= htmlspecialchars($area['area_code']) ?></div>
                <?php endif; ?>
                <?= htmlspecialchars(mb_substr($area['area_name'], 0, 18)) ?><?= mb_strlen($area['area_name']) > 18 ? '…' : '' ?>
              </th>
              <?php endforeach; ?>
              <th class="area-th" style="border-bottom:1px solid var(--border);border-left:2px solid var(--primary-light);white-space:nowrap;">
                Covered<br><span style="font-weight:400;color:var(--muted);">/ <?= $total_areas ?></span>
              </th>
            </tr>
          </thead>
          <tbody>

            <!-- College totals row -->
            <tr style="background:#f0f4f9;">
              <td style="padding:9px 14px;font-size:.78rem;font-weight:600;border-bottom:1px solid var(--border);color:var(--primary);position:sticky;left:0;background:#f0f4f9;z-index:1;">
                ∑ All Departments
              </td>
              <?php foreach ($areas as $area):
                $ad      = $c_area_map[(int)$area['id']] ?? ['total'=>0,'approved'=>0,'submitted'=>0,'overdue'=>0,'needs_revision'=>0];
                $covered = $ad['approved'] > 0;
                $has_sub = $ad['submitted'] > 0 || $ad['approved'] > 0;
                $heat    = !$has_sub ? 'heat-0' : ($covered ? 'heat-5' : 'heat-1');
                $tip     = $ad['total'] > 0
                    ? "Approved:{$ad['approved']}  Submitted:{$ad['submitted']}  Total:{$ad['total']}" . ($ad['overdue'] > 0 ? "  ⚠{$ad['overdue']} overdue" : '')
                    : 'No documents';
              ?>
              <td class="prog-cell <?= $heat ?> stat-tooltip"
                  data-tip="<?= htmlspecialchars($tip) ?>"
                  style="border-left:1px solid var(--border);border-bottom:1px solid var(--border);">
                <?php if ($covered): ?>
                  <div style="font-size:.85rem;font-weight:700;">✓</div>
                <?php elseif ($has_sub): ?>
                  <div style="font-size:.65rem;color:var(--primary);">in progress</div>
                <?php else: ?>
                  <span style="font-size:.7rem;color:#cbd5e1;">—</span>
                <?php endif; ?>
              </td>
              <?php endforeach; ?>
              <td class="prog-cell" style="border-left:2px solid var(--primary-light);border-bottom:1px solid var(--border);font-weight:700;">
                <div style="font-size:.9rem;"><?= $c_covered ?>/<?= $total_areas ?></div>
                <div style="font-size:.72rem;font-weight:700;color:<?= $c_pct >= 80 ? 'var(--status-approved)' : ($c_pct >= 50 ? 'var(--accent)' : '#dc2626') ?>;"><?= $c_pct ?>%</div>
              </td>
            </tr>

            <!-- Per-department rows -->
            <?php foreach ($c_depts as $dep):
              $dep_area_map = $cov_data[$cid][$dep['id']] ?? [];
              $d_covered    = areas_covered($dep_area_map);
              $d_submitted  = areas_submitted($dep_area_map);
              $d_pct        = $total_areas > 0 ? round($d_covered / $total_areas * 100) : 0;
              $d_total_docs = array_sum(array_column($dep_area_map, 'total'));
              if ($d_total_docs === 0) continue; // hide depts with zero docs
            ?>
            <tr class="dept-row" style="border-bottom:1px solid var(--border);">
              <td style="border-bottom:1px solid var(--border);position:sticky;left:0;background:white;z-index:1;">
                <div style="font-weight:500;"><?= htmlspecialchars($dep['department_name']) ?></div>
                <?php if (!empty($dep['department_code'])): ?>
                <div style="font-size:.7rem;color:var(--muted);"><?= htmlspecialchars($dep['department_code']) ?></div>
                <?php endif; ?>
                <div style="font-size:.68rem;color:var(--muted);margin-top:2px;"><?= $d_covered ?>/<?= $total_areas ?> covered</div>
              </td>
              <?php foreach ($areas as $area3):
                $ad3  = $dep_area_map[(int)$area3['id']] ?? ['total'=>0,'approved'=>0,'submitted'=>0,'overdue'=>0,'needs_revision'=>0];
                $cov3 = $ad3['approved'] > 0;
                $sub3 = $ad3['submitted'] > 0 || $ad3['approved'] > 0;
                $h3   = !$sub3 ? 'heat-0' : ($cov3 ? 'heat-5' : 'heat-1');
                $tip3 = $ad3['total'] > 0
                    ? "Approved:{$ad3['approved']}  Submitted:{$ad3['submitted']}  Total:{$ad3['total']}" .
                      ($ad3['overdue']       > 0 ? "  ⚠{$ad3['overdue']} overdue" : '') .
                      ($ad3['needs_revision'] > 0 ? "  ↩{$ad3['needs_revision']} for revision" : '')
                    : 'No documents';
              ?>
              <td class="prog-cell <?= $h3 ?> stat-tooltip"
                  data-tip="<?= htmlspecialchars($tip3) ?>"
                  style="border-left:1px solid var(--border);">
                <?php if ($cov3): ?>
                  <div style="font-size:.85rem;font-weight:700;">✓</div>
                <?php elseif ($sub3): ?>
                  <div style="font-size:.65rem;color:var(--primary);">pending</div>
                <?php else: ?>
                  <span style="font-size:.7rem;color:#cbd5e1;">—</span>
                <?php endif; ?>
              </td>
              <?php endforeach; ?>
              <td class="prog-cell" style="border-left:2px solid var(--primary-light);">
                <div style="font-size:.9rem;font-weight:700;"><?= $d_covered ?>/<?= $total_areas ?></div>
                <div style="font-size:.65rem;font-weight:700;color:<?= $d_pct >= 80 ? 'var(--status-approved)' : ($d_pct >= 50 ? 'var(--accent)' : '#dc2626') ?>;"><?= $d_pct ?>%</div>
              </td>
            </tr>
            <?php endforeach; ?>

          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
    <?php endforeach; endif; ?>

  </div>
</div>
</body>
</html>
