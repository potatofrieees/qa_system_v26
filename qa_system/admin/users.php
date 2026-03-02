<?php
session_start();
include '../database/db_connect.php';
include '../auth.php';
require_login(['qa_director']);
require_once '../mail/emails.php';
$active_nav = 'users';

/* ── POST → Redirect (PRG pattern) ─────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act    = $_POST['form_action'] ?? '';
    $uid_p  = (int)($_POST['user_id'] ?? 0);
    $name   = $conn->real_escape_string(trim($_POST['name']        ?? ''));
    $email  = $conn->real_escape_string(trim($_POST['email']       ?? ''));
    $emp_id = $conn->real_escape_string(trim($_POST['employee_id'] ?? ''));
    $rid    = (int)($_POST['role_id']       ?? 0);
    $did    = (int)($_POST['department_id'] ?? 0);
    $cid    = (int)($_POST['college_id']    ?? 0);
    $ds     = $did ? $did : 'NULL';
    $cs     = $cid ? $cid : 'NULL';

    if ($act === 'create') {
        $pw = $_POST['password'] ?? '';
        if (!$name || !$email || !$rid || strlen($pw) < 6) {
            $m='Name, email, role and password (min 6 chars) required.'; $t='e';
        } else {
            $dup = $conn->query("SELECT id FROM users WHERE email='$email' AND deleted_at IS NULL");
            if ($dup && $dup->num_rows > 0) { $m='Email already in use.'; $t='e'; }
            else {
                $h = $conn->real_escape_string(password_hash($pw, PASSWORD_BCRYPT));
                $r = $conn->query("INSERT INTO users (employee_id,name,email,password,role_id,department_id,college_id,status)
                                   VALUES ('$emp_id','$name','$email','$h',$rid,$ds,$cs,'active')");
                if ($r) {
                    // Capture insert_id immediately before any further DB calls
                    $new_uid = $conn->insert_id;
                    $rl = $conn->query("SELECT role_label FROM roles WHERE id=$rid")->fetch_assoc()['role_label']??'';
                    mail_welcome($email, $name, $rl, $pw);
                    $_ip2 = $conn->real_escape_string($_SERVER['REMOTE_ADDR']??'');
                    $conn->query("INSERT INTO audit_logs (user_id,action,entity_type,entity_id,description,ip_address) VALUES (".(int)$_SESSION['user_id'].",'USER_CREATED','users',$new_uid,'Created user: $name ($email)','$_ip2')");
                    $m = 'User created and welcome email sent.'; $t = 's';
                } else { $m = 'DB Error: '.$conn->error; $t = 'e'; }
            }
        }
    } elseif ($act === 'update') {
        $stat = in_array($_POST['status']??'',['active','inactive','suspended'])?$_POST['status']:'active';
        if (!$uid_p||!$name||!$email||!$rid) { $m='Name, email and role required.'; $t='e'; }
        else {
            $dup = $conn->query("SELECT id FROM users WHERE email='$email' AND id!=$uid_p AND deleted_at IS NULL");
            if ($dup && $dup->num_rows > 0) { $m='Another user already has that email.'; $t='e'; }
            else {
                $old_row = $conn->query("SELECT status FROM users WHERE id=$uid_p")->fetch_assoc();
                $conn->query("UPDATE users SET employee_id='$emp_id',name='$name',email='$email',
                              role_id=$rid,department_id=$ds,college_id=$cs,status='$stat' WHERE id=$uid_p");
                // Notify if status changed
                if ($old_row && $old_row['status'] !== $stat) {
                    $actor = $conn->real_escape_string($_SESSION['name'] ?? 'Administrator');
                    $status_messages = [
                        'active'     => "Your account has been activated by $actor. You can now log in to the system.",
                        'inactive'   => "Your account has been deactivated by $actor. You will not be able to log in until your account is reactivated. Contact your administrator if you believe this is an error.",
                        'suspended'  => "Your account has been suspended by $actor. Access to the system has been temporarily blocked. Contact your administrator for more information.",
                    ];
                    $status_titles = [
                        'active'    => 'Account Activated',
                        'inactive'  => 'Account Deactivated',
                        'suspended' => 'Account Suspended',
                    ];
                    $status_priority = [
                        'active'    => 'high',
                        'inactive'  => 'urgent',
                        'suspended' => 'urgent',
                    ];
                    $notif_msg_raw = $status_messages[$stat] ?? "Your account status has been changed to: " . ucfirst($stat) . " by $actor.";
                    $notif_msg   = $conn->real_escape_string($notif_msg_raw);
                    $notif_title = $conn->real_escape_string($status_titles[$stat] ?? 'Account Status Changed');
                    $notif_pri   = $status_priority[$stat] ?? 'high';
                    $conn->query("INSERT INTO notifications (user_id, type, title, message, priority, created_at)
                                  VALUES ($uid_p, 'system', '$notif_title', '$notif_msg', '$notif_pri', NOW())");
                    mail_account_status($email, $name, $stat);
                }
                $_ip3 = $conn->real_escape_string($_SERVER['REMOTE_ADDR']??'');
                $conn->query("INSERT INTO audit_logs (user_id,action,entity_type,entity_id,description,ip_address) VALUES (".(int)$_SESSION['user_id'].",'USER_UPDATED','users',$uid_p,'Updated user #$uid_p: $name','$_ip3')");
                $m='User updated successfully.'; $t='s';
            }
        }
    } elseif ($act === 'reset_password') {
        $pw = $_POST['new_password'] ?? '';
        if (!$uid_p||strlen($pw)<6) { $m='Password must be at least 6 characters.'; $t='e'; }
        else {
            $h = $conn->real_escape_string(password_hash($pw, PASSWORD_BCRYPT));
            $conn->query("UPDATE users SET password='$h', failed_attempts=0 WHERE id=$uid_p");
            // Notify the user about the reset
            $ur = $conn->query("SELECT email, name FROM users WHERE id=$uid_p")->fetch_assoc();
            if ($ur) { mail_admin_reset_password($ur['email'], $ur['name'], $pw); }
            $m='Password reset and notification email sent.'; $t='s';
        }
    } elseif ($act === 'deactivate') {
        if ($uid_p === (int)$_SESSION['user_id']) { $m='You cannot deactivate your own account.'; $t='e'; }
        else {
            $target = $conn->query("SELECT name, email, status FROM users WHERE id=$uid_p AND deleted_at IS NULL")->fetch_assoc();
            if (!$target) { $m='User not found.'; $t='e'; }
            elseif ($target['status'] === 'inactive') { $m='Account is already deactivated.'; $t='e'; }
            else {
                $conn->query("UPDATE users SET status='inactive' WHERE id=$uid_p");
                $actor = $conn->real_escape_string($_SESSION['name'] ?? 'Administrator');
                $notif_msg = $conn->real_escape_string("Your account has been deactivated by $actor. You will not be able to log in until your account is reactivated. Contact your administrator if you believe this is an error.");
                $conn->query("INSERT INTO notifications (user_id, type, title, message, priority, created_at) VALUES ($uid_p, 'system', 'Account Deactivated', '$notif_msg', 'urgent', NOW())");
                mail_account_status($target['email'], $target['name'], 'inactive');
                $_ip4 = $conn->real_escape_string($_SERVER['REMOTE_ADDR']??'');
                $conn->query("INSERT INTO audit_logs (user_id,action,entity_type,entity_id,description,ip_address) VALUES (".(int)$_SESSION['user_id'].",'USER_DEACTIVATED','users',$uid_p,'Deactivated account of: ".addslashes($target['name'])."','$_ip4')");
                $m='User account deactivated. They have been notified.'; $t='s';
            }
        }
    } elseif ($act === 'reactivate') {
        if ($uid_p === (int)$_SESSION['user_id']) { $m='Cannot change your own status here.'; $t='e'; }
        else {
            $target = $conn->query("SELECT name, email FROM users WHERE id=$uid_p AND deleted_at IS NULL")->fetch_assoc();
            if (!$target) { $m='User not found.'; $t='e'; }
            else {
                $conn->query("UPDATE users SET status='active', failed_attempts=0, locked_until=NULL WHERE id=$uid_p");
                $actor = $conn->real_escape_string($_SESSION['name'] ?? 'Administrator');
                $notif_msg = $conn->real_escape_string("Your account has been reactivated by $actor. You can now log in to the system.");
                $conn->query("INSERT INTO notifications (user_id, type, title, message, priority, created_at) VALUES ($uid_p, 'system', 'Account Reactivated', '$notif_msg', 'high', NOW())");
                mail_account_status($target['email'], $target['name'], 'active');
                $_ip4 = $conn->real_escape_string($_SERVER['REMOTE_ADDR']??'');
                $conn->query("INSERT INTO audit_logs (user_id,action,entity_type,entity_id,description,ip_address) VALUES (".(int)$_SESSION['user_id'].",'USER_REACTIVATED','users',$uid_p,'Reactivated account of: ".addslashes($target['name'])."','$_ip4')");
                $m='User account reactivated successfully.'; $t='s';
            }
        }
    } else { $m='Unknown action.'; $t='e'; }

    header('Location: users.php?msg='.urlencode($m).'&typ='.$t); exit;
}

/* ── Flash ───────────────────────────────────────────────────  */
$message  = htmlspecialchars(urldecode($_GET['msg'] ?? ''));
$msg_type = ($_GET['typ']??'')==='e' ? 'error' : 'success';

/* ── Filters ─────────────────────────────────────────────────  */
$su  = $conn->real_escape_string(trim($_GET['search']??''));
$rf  = (int)($_GET['role']??0);
$sw  = "u.deleted_at IS NULL";
if ($su) $sw .= " AND (u.name LIKE '%$su%' OR u.email LIKE '%$su%' OR u.employee_id LIKE '%$su%')";
if ($rf) $sw .= " AND u.role_id=$rf";

$users = $conn->query("SELECT u.*,r.role_label,d.department_name,c.college_name
    FROM users u
    LEFT JOIN roles r ON r.id=u.role_id
    LEFT JOIN departments d ON d.id=u.department_id
    LEFT JOIN colleges c ON c.id=u.college_id
    WHERE $sw ORDER BY r.level,u.name ASC");

$roles    = $conn->query("SELECT id,role_label,role_key FROM roles ORDER BY level");
$depts    = $conn->query("SELECT d.id,d.department_name,c.college_name FROM departments d JOIN colleges c ON c.id=d.college_id WHERE d.status='active' ORDER BY c.college_name,d.department_name");
$colleges = $conn->query("SELECT id,college_name FROM colleges WHERE status='active' ORDER BY college_name");
$total    = (int)$conn->query("SELECT COUNT(*) c FROM users WHERE deleted_at IS NULL")->fetch_assoc()['c'];

$me          = (int)$_SESSION['user_id'];
$notif_count = (int)$conn->query("SELECT COUNT(*) c FROM notifications WHERE user_id=$me AND is_read=0")->fetch_assoc()['c'];
?>
<!DOCTYPE html><html lang="en"><head><title>Users — QA System</title><?php include 'head.php'; ?></head>
<body><?php include 'sidebar.php'; ?>
<div class="main-content">
  <div class="topbar">
    <button class="sidebar-toggle" id="sidebar-toggle" aria-label="Toggle menu">
                <svg viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M3 5a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zM3 10a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zM3 15a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1z" clip-rule="evenodd"/></svg>
            </button>
            <div class="topbar-title">User Management</div>
    <div class="topbar-right">
      <a href="notifications.php" class="notif-btn">
        <svg viewBox="0 0 20 20" fill="currentColor"><path d="M10 2a6 6 0 00-6 6v3.586l-.707.707A1 1 0 004 14h12a1 1 0 00.707-1.707L16 11.586V8a6 6 0 00-6-6zM10 18a3 3 0 01-3-3h6a3 3 0 01-3 3z"/></svg>
        <?php if($notif_count>0):?><span class="notif-badge"><?=$notif_count?></span><?php endif;?>
      </a>
    </div>
  </div>
  <div class="page-body">
    <?php if($message):?>
    <div class="alert alert-<?=$msg_type?>">
      <svg viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
      <?=$message?>
    </div>
    <?php endif;?>
    <?php
    $access_req_notifs = $conn->query("SELECT n.*, n.message as req_msg FROM notifications n
        WHERE n.type='account_access_request' AND n.is_read=0
        ORDER BY n.created_at DESC LIMIT 10");
    $access_req_count = $access_req_notifs ? $access_req_notifs->num_rows : 0;
    if ($access_req_count > 0):
    ?>
    <div class="alert alert-warning" style="display:flex;flex-direction:column;gap:10px;align-items:flex-start;margin-bottom:16px;">
      <div style="display:flex;align-items:center;gap:8px;font-weight:700;font-size:.9rem;width:100%;justify-content:space-between;">
        <span>⚠️ <?= $access_req_count ?> Account Access Request<?= $access_req_count > 1 ? 's' : '' ?> Pending</span>
      </div>
      <?php $access_req_notifs->data_seek(0); while($req = $access_req_notifs->fetch_assoc()): ?>
      <div style="width:100%;background:rgba(255,255,255,.6);border-radius:8px;padding:10px 14px;font-size:.83rem;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
        <span style="flex:1;"><?= htmlspecialchars($req['req_msg']) ?></span>
        <span style="color:var(--muted);font-size:.75rem;white-space:nowrap;"><?= date('M d, g:i A', strtotime($req['created_at'])) ?></span>
        <form method="POST" action="../admin/notifications.php" style="display:inline;">
          <input type="hidden" name="mark_id" value="<?= $req['id'] ?>">
          <button type="submit" class="btn btn-sm btn-outline" style="white-space:nowrap;">Mark Seen</button>
        </form>
      </div>
      <?php endwhile; ?>
    </div>
    <?php endif; ?>

    <div class="page-header">
      <div><h1 class="page-heading">Users</h1><p class="page-subheading"><?=$total?> total accounts</p></div>
      <button class="btn btn-primary" onclick="openCreate()">
        <svg viewBox="0 0 20 20" fill="currentColor"><path d="M8 9a3 3 0 100-6 3 3 0 000 6zM8 11a6 6 0 016 6H2a6 6 0 016-6zM16 7a1 1 0 10-2 0v1h-1a1 1 0 100 2h1v1a1 1 0 102 0v-1h1a1 1 0 100-2h-1V7z"/></svg>
        Add User
      </button>
    </div>

    <div class="card" style="margin-bottom:0;border-bottom-left-radius:0;border-bottom-right-radius:0;">
      <div class="filter-bar">
        <input type="text" class="search-input" id="uSearch" placeholder="Search name, email, employee ID…" value="<?=htmlspecialchars($su)?>">
        <select id="uRole">
          <option value="0">All Roles</option>
          <?php $roles->data_seek(0); while($r=$roles->fetch_assoc()):?>
          <option value="<?=$r['id']?>" <?=$rf==$r['id']?'selected':''?>><?=htmlspecialchars($r['role_label'])?></option>
          <?php endwhile;?>
        </select>
        <button class="btn btn-outline btn-sm" onclick="applyFilter()">Filter</button>
      </div>
    </div>

    <div class="card" style="border-top:none;border-top-left-radius:0;border-top-right-radius:0;margin-top:0;">
      <div class="table-wrapper">
        <table>
          <thead><tr><th>Employee ID</th><th>Name</th><th>Email</th><th>Role</th><th>Department</th><th>Status</th><th>Last Login</th><th>Actions</th></tr></thead>
          <tbody>
          <?php if(!$users||$users->num_rows===0):?>
          <tr><td colspan="8"><div class="empty-state"><p>No users found.</p></div></td></tr>
          <?php else: while($u=$users->fetch_assoc()):?>
          <tr>
            <td class="text-sm text-muted"><?=htmlspecialchars($u['employee_id']?:'—')?></td>
            <td style="font-weight:500;"><?=htmlspecialchars($u['name'])?></td>
            <td class="text-sm"><?=htmlspecialchars($u['email'])?></td>
            <td><span class="badge badge-submitted" style="font-size:.72rem;"><?=htmlspecialchars($u['role_label']??'—')?></span></td>
            <td class="text-sm"><?=htmlspecialchars($u['department_name']??$u['college_name']??'—')?></td>
            <td><span class="badge badge-<?=$u['status']==='active'?'approved':($u['status']==='suspended'?'under_review':'rejected')?>"><?=ucfirst($u['status'])?></span></td>
            <td class="text-sm text-muted"><?=$u['last_login_at']?date('M d, Y',strtotime($u['last_login_at'])):'Never'?></td>
            <td>
              <div style="display:flex;gap:5px;flex-wrap:wrap;">
                <button class="btn btn-ghost btn-sm" onclick='openEdit(<?=json_encode(['id'=>$u['id'],'name'=>$u['name'],'email'=>$u['email'],'employee_id'=>$u['employee_id'],'role_id'=>$u['role_id'],'college_id'=>$u['college_id'],'department_id'=>$u['department_id'],'status'=>$u['status']])?>)'>Edit</button>
                <button class="btn btn-ghost btn-sm" onclick='openReset(<?=$u['id']?>,<?=json_encode($u['name'])?>)'>Reset PW</button>
                <?php if($u['id']!=$me):?>
                  <?php if($u['status']==='active'||$u['status']==='suspended'):?>
                  <form method="POST" onsubmit="return confirm('Deactivate this user? They will not be able to log in.')">
                    <input type="hidden" name="form_action" value="deactivate">
                    <input type="hidden" name="user_id" value="<?=$u['id']?>">
                    <button type="submit" class="btn btn-danger btn-sm">Deactivate</button>
                  </form>
                  <?php else:?>
                  <form method="POST" onsubmit="return confirm('Reactivate this user?')">
                    <input type="hidden" name="form_action" value="reactivate">
                    <input type="hidden" name="user_id" value="<?=$u['id']?>">
                    <button type="submit" class="btn btn-sm" style="background:#059669;color:white;">Reactivate</button>
                  </form>
                  <?php endif;?>
                <?php endif;?>
              </div>
            </td>
          </tr>
          <?php endwhile; endif;?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<!-- CREATE MODAL -->
<div class="modal-overlay" id="createModal">
  <div class="modal" style="max-width:620px;">
    <div class="modal-header"><span class="modal-title">Add New User</span>
      <button type="button" class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button>
    </div>
    <form method="POST"><input type="hidden" name="form_action" value="create">
      <div class="modal-body">
        <div class="form-row cols-2">
          <div class="field"><label>Employee ID</label><input type="text" name="employee_id" placeholder="Optional"></div>
          <div class="field"><label>Full Name *</label><input type="text" name="name" required></div>
        </div>
        <div class="form-row cols-2">
          <div class="field"><label>Email *</label><input type="email" name="email" required></div>
          <div class="field"><label>Password * (min 6 chars)</label><input type="password" name="password" required minlength="6"></div>
        </div>
        <div class="form-row cols-2">
          <div class="field"><label>Role *</label>
            <select name="role_id" required><option value="">Select role…</option>
              <?php $roles->data_seek(0); while($r=$roles->fetch_assoc()):?>
              <option value="<?=$r['id']?>"><?=htmlspecialchars($r['role_label'])?></option>
              <?php endwhile;?>
            </select>
          </div>
          <div class="field"><label>College</label>
            <select name="college_id"><option value="0">None</option>
              <?php $colleges->data_seek(0); while($c=$colleges->fetch_assoc()):?>
              <option value="<?=$c['id']?>"><?=htmlspecialchars($c['college_name'])?></option>
              <?php endwhile;?>
            </select>
          </div>
        </div>
        <div class="form-row"><div class="field"><label>Department</label>
          <select name="department_id"><option value="0">None</option>
            <?php $depts->data_seek(0); while($d=$depts->fetch_assoc()):?>
            <option value="<?=$d['id']?>"><?=htmlspecialchars($d['college_name'].' — '.$d['department_name'])?></option>
            <?php endwhile;?>
          </select>
        </div></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="this.closest('.modal-overlay').classList.remove('open')">Cancel</button>
        <button type="submit" class="btn btn-primary">Create User</button>
      </div>
    </form>
  </div>
</div>

<!-- EDIT MODAL -->
<div class="modal-overlay" id="editModal">
  <div class="modal" style="max-width:620px;">
    <div class="modal-header"><span class="modal-title">Edit User</span>
      <button type="button" class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button>
    </div>
    <form method="POST"><input type="hidden" name="form_action" value="update"><input type="hidden" name="user_id" id="eu_id">
      <div class="modal-body">
        <div class="form-row cols-2">
          <div class="field"><label>Employee ID</label><input type="text" name="employee_id" id="eu_emp"></div>
          <div class="field"><label>Full Name *</label><input type="text" name="name" id="eu_name" required></div>
        </div>
        <div class="form-row cols-2">
          <div class="field"><label>Email *</label><input type="email" name="email" id="eu_email" required></div>
          <div class="field"><label>Status</label>
            <select name="status" id="eu_status">
              <option value="active">Active</option><option value="inactive">Inactive</option><option value="suspended">Suspended</option>
            </select>
          </div>
        </div>
        <div class="form-row cols-2">
          <div class="field"><label>Role *</label>
            <select name="role_id" id="eu_role" required><option value="">Select…</option>
              <?php $roles->data_seek(0); while($r=$roles->fetch_assoc()):?>
              <option value="<?=$r['id']?>"><?=htmlspecialchars($r['role_label'])?></option>
              <?php endwhile;?>
            </select>
          </div>
          <div class="field"><label>College</label>
            <select name="college_id" id="eu_college"><option value="0">None</option>
              <?php $colleges->data_seek(0); while($c=$colleges->fetch_assoc()):?>
              <option value="<?=$c['id']?>"><?=htmlspecialchars($c['college_name'])?></option>
              <?php endwhile;?>
            </select>
          </div>
        </div>
        <div class="form-row"><div class="field"><label>Department</label>
          <select name="department_id" id="eu_dept"><option value="0">None</option>
            <?php $depts->data_seek(0); while($d=$depts->fetch_assoc()):?>
            <option value="<?=$d['id']?>"><?=htmlspecialchars($d['college_name'].' — '.$d['department_name'])?></option>
            <?php endwhile;?>
          </select>
        </div></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="this.closest('.modal-overlay').classList.remove('open')">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<!-- RESET PASSWORD MODAL -->
<div class="modal-overlay" id="resetModal">
  <div class="modal" style="max-width:420px;">
    <div class="modal-header"><span class="modal-title">Reset Password</span>
      <button type="button" class="modal-close" onclick="this.closest('.modal-overlay').classList.remove('open')">✕</button>
    </div>
    <form method="POST"><input type="hidden" name="form_action" value="reset_password"><input type="hidden" name="user_id" id="rp_id">
      <div class="modal-body">
        <p class="text-sm text-muted" id="rp_name" style="margin-bottom:16px;"></p>
        <div class="field"><label>New Password * (min 6 chars)</label>
          <input type="password" name="new_password" required minlength="6" placeholder="Enter new password">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline" onclick="this.closest('.modal-overlay').classList.remove('open')">Cancel</button>
        <button type="submit" class="btn btn-primary">Reset Password</button>
      </div>
    </form>
  </div>
</div>

<script>
function applyFilter(){
  window.location.href='users.php?search='+encodeURIComponent(document.getElementById('uSearch').value)+'&role='+document.getElementById('uRole').value;
}
document.getElementById('uSearch').addEventListener('keydown',e=>{if(e.key==='Enter')applyFilter();});
function openCreate(){document.getElementById('createModal').classList.add('open');}
function openEdit(u){
  document.getElementById('eu_id').value=u.id;
  document.getElementById('eu_emp').value=u.employee_id||'';
  document.getElementById('eu_name').value=u.name;
  document.getElementById('eu_email').value=u.email;
  document.getElementById('eu_role').value=u.role_id||'';
  document.getElementById('eu_college').value=u.college_id||'0';
  document.getElementById('eu_dept').value=u.department_id||'0';
  document.getElementById('eu_status').value=u.status||'active';
  document.getElementById('editModal').classList.add('open');
}
function openReset(id,name){
  document.getElementById('rp_id').value=id;
  document.getElementById('rp_name').textContent='Resetting password for: '+name;
  document.getElementById('resetModal').classList.add('open');
}
</script>
</body></html>
