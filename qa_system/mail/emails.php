<?php
/**
 * S.I.T.A QA System — All Email Senders
 *
 * One function per email type. Each returns true/false.
 * Include this file wherever you need to send mail.
 */

require_once __DIR__ . '/mailer.php';

/* ═══════════════════════════════════════════════════════════
   1. LOGIN OTP (2FA)
═══════════════════════════════════════════════════════════ */
function mail_otp(string $email, string $name, string $otp): bool
{
    $subject = 'Your Login Verification Code — '.APP_NAME;
    $minutes = OTP_EXPIRY_MINUTES;

    $body = "<p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 8px;'>Hi <strong>$name</strong>,</p>
    <p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 20px;'>
        Use the one-time verification code below to complete your login.
        Do not share this code with anyone.
    </p>"
    .qa_email_otp($otp, $minutes).
    "<p style='color:#8a94a6;font-size:13px;text-align:center;'>
        If you did not attempt to log in, please contact your administrator immediately.
    </p>";

    $html = qa_email_template('Login Verification Code', $body);
    return qa_send_mail($email, $subject, $html);
}

/* ═══════════════════════════════════════════════════════════
   2. FORGOT PASSWORD — reset link
═══════════════════════════════════════════════════════════ */
function mail_password_reset(string $email, string $name, string $token): bool
{
    $url     = APP_URL.'/forgot_password.php?token='.urlencode($token);
    $minutes = RESET_TOKEN_EXPIRY_MINUTES;
    $subject = 'Password Reset Request — '.APP_NAME;

    $body = "<p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 8px;'>Hi <strong>$name</strong>,</p>
    <p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 4px;'>
        We received a request to reset your password. Click the button below to choose a new password.
    </p>
    <p style='color:#8a94a6;font-size:13px;margin:0 0 20px;'>This link expires in <strong>$minutes minutes</strong>.</p>"
    .qa_email_btn($url, 'Reset My Password').
    qa_email_box('<strong>⚠ Did not request this?</strong><br>If you did not request a password reset, you can safely ignore this email. Your password will not change.', '#fffbeb', '#d97706');

    $html = qa_email_template('Password Reset Request', $body);
    return qa_send_mail($email, $subject, $html);
}

/* ═══════════════════════════════════════════════════════════
   3. ADMIN-RESET PASSWORD NOTIFICATION
═══════════════════════════════════════════════════════════ */
function mail_admin_reset_password(string $email, string $name, string $new_password): bool
{
    $url     = APP_URL.'/login.php';
    $subject = 'Your Password Has Been Reset — '.APP_NAME;

    $body = "<p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 8px;'>Hi <strong>$name</strong>,</p>
    <p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 20px;'>
        An administrator has reset your password. Your new temporary password is:
    </p>"
    .qa_email_box("<strong style='font-size:20px;font-family:monospace;letter-spacing:2px;'>$new_password</strong>", '#f0f4ff', '#2563a8').
    "<p style='color:#8a94a6;font-size:13px;margin:0 0 20px;text-align:center;'>
        Please log in and change your password immediately.
    </p>"
    .qa_email_btn($url, 'Login Now').
    qa_email_box('For your security, do not share your password with anyone. You can change it from your profile after logging in.', '#ecfdf5', '#059669');

    $html = qa_email_template('Password Reset Notification', $body);
    return qa_send_mail($email, $subject, $html);
}

/* ═══════════════════════════════════════════════════════════
   4. WELCOME — new account created by admin
═══════════════════════════════════════════════════════════ */
function mail_welcome(string $email, string $name, string $role, string $temp_password): bool
{
    $url     = APP_URL.'/login.php';
    $subject = 'Welcome to '.APP_NAME;

    $body = "<p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 8px;'>Hi <strong>$name</strong>,</p>
    <p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 20px;'>
        Your account has been created on <strong>".APP_NAME."</strong>.
        You have been assigned the role of <strong>$role</strong>.
    </p>"
    .qa_email_box(
        "<strong>Your login credentials:</strong><br><br>
        📧 <strong>Email:</strong> $email<br>
        🔑 <strong>Temporary Password:</strong> <span style='font-family:monospace;font-size:16px;'>$temp_password</span>",
        '#e8f0fb', '#2563a8'
    ).
    "<p style='color:#8a94a6;font-size:13px;text-align:center;margin:0 0 20px;'>
        Please log in and change your password as soon as possible.
    </p>"
    .qa_email_btn($url, 'Login to QA System').
    qa_email_box('Keep your credentials safe. Do not share your password with anyone.', '#ecfdf5', '#059669');

    $html = qa_email_template('Welcome to '.APP_NAME, $body);
    return qa_send_mail($email, $subject, $html);
}

/* ═══════════════════════════════════════════════════════════
   5. DOCUMENT REVIEW DECISION (to uploader)
═══════════════════════════════════════════════════════════ */
function mail_review_decision(string $email, string $name, string $doc_title, string $decision, string $comments = ''): bool
{
    $url = APP_URL.'/user/my_documents.php';

    $labels  = ['approved'=>'Approved ✓','revision_requested'=>'Revision Requested ↩','rejected'=>'Rejected ✗'];
    $colors  = ['approved'=>'#059669','revision_requested'=>'#d97706','rejected'=>'#dc2626'];
    $label   = $labels[$decision]  ?? ucwords(str_replace('_',' ',$decision));
    $color   = $colors[$decision]  ?? '#2563a8';
    $subject = "Document $label: ".APP_NAME;

    $action_note_map = [
        'approved'           => 'No further action is required for this document.',
        'revision_requested' => 'Please review the comments, make the necessary revisions, and resubmit your document.',
        'rejected'           => 'Please contact the QA team if you need further clarification.',
    ];
    $action_note = $action_note_map[$decision] ?? '';

    $body = "<p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 8px;'>Hi <strong>$name</strong>,</p>
    <p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 20px;'>
        Your document has been reviewed. Here is the decision:
    </p>"
    .qa_email_box(
        "<strong>Document:</strong> ".htmlspecialchars($doc_title)."<br>
        <strong>Decision:</strong> <span style='color:$color;font-weight:700;'>$label</span>",
        '#f8f9fc', $color
    );

    if ($comments) {
        $body .= qa_email_box(
            "<strong>Reviewer Comments:</strong><br><br>".nl2br(htmlspecialchars($comments)),
            '#fffbeb', '#d97706'
        );
    }

    $body .= "<p style='color:#444;font-size:14px;margin:12px 0 20px;'>$action_note</p>"
    .qa_email_btn($url, 'View My Documents');

    $html = qa_email_template('Document Review Decision', $body);
    return qa_send_mail($email, $subject, $html);
}

/* ═══════════════════════════════════════════════════════════
   6. DEADLINE SET (to uploader)
═══════════════════════════════════════════════════════════ */
function mail_deadline_set(string $email, string $name, string $doc_title, string $deadline_date): bool
{
    $url     = APP_URL.'/user/my_documents.php';
    $subject = 'Submission Deadline Set — '.APP_NAME;
    $dl_fmt  = date('F d, Y', strtotime($deadline_date));
    $days    = (int)ceil((strtotime($deadline_date) - time()) / 86400);
    $urgency = $days <= 3 ? 'This deadline is very soon!' : ($days <= 7 ? "Only $days days remaining." : "$days days remaining.");

    $body = "<p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 8px;'>Hi <strong>$name</strong>,</p>
    <p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 20px;'>
        The QA team has set a submission deadline for one of your documents.
    </p>"
    .qa_email_box(
        "<strong>Document:</strong> ".htmlspecialchars($doc_title)."<br>
        <strong>Deadline:</strong> <span style='color:#d97706;font-weight:700;font-size:16px;'>$dl_fmt</span><br>
        <strong>Status:</strong> $urgency",
        '#fffbeb', '#d97706'
    ).
    "<p style='color:#444;font-size:14px;margin:12px 0 20px;'>Please ensure your document is submitted before the deadline.</p>"
    .qa_email_btn($url, 'View My Documents');

    $html = qa_email_template('Submission Deadline Set', $body);
    return qa_send_mail($email, $subject, $html);
}

/* ═══════════════════════════════════════════════════════════
   7. DOCUMENT SUBMITTED (to QA staff)
═══════════════════════════════════════════════════════════ */
function mail_document_submitted(string $email, string $qa_name, string $doc_title, string $uploader_name, string $program = ''): bool
{
    $url     = APP_URL.'/admin/documents.php';
    $subject = 'New Document Submitted for Review — '.APP_NAME;

    $body = "<p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 8px;'>Hi <strong>$qa_name</strong>,</p>
    <p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 20px;'>
        A new document has been submitted for your review.
    </p>"
    .qa_email_box(
        "<strong>Document:</strong> ".htmlspecialchars($doc_title)."<br>
        <strong>Submitted by:</strong> ".htmlspecialchars($uploader_name).
        ($program ? "<br><strong>Program:</strong> ".htmlspecialchars($program) : ''),
        '#e8f0fb', '#2563a8'
    )
    .qa_email_btn($url, 'Review Document');

    $html = qa_email_template('New Document for Review', $body);
    return qa_send_mail($email, $subject, $html);
}

/* ═══════════════════════════════════════════════════════════
   8. DOCUMENT RESUBMITTED AFTER REVISION (to QA staff)
═══════════════════════════════════════════════════════════ */
function mail_document_resubmitted(string $email, string $qa_name, string $doc_title, string $uploader_name): bool
{
    $url     = APP_URL.'/admin/documents.php';
    $subject = 'Revised Document Resubmitted — '.APP_NAME;

    $body = "<p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 8px;'>Hi <strong>$qa_name</strong>,</p>
    <p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 20px;'>
        A revised document has been resubmitted and is ready for your review.
    </p>"
    .qa_email_box(
        "<strong>Document:</strong> ".htmlspecialchars($doc_title)."<br>
        <strong>Resubmitted by:</strong> ".htmlspecialchars($uploader_name),
        '#fffbeb', '#d97706'
    )
    .qa_email_btn($url, 'Review Revised Document');

    $html = qa_email_template('Revised Document Resubmitted', $body);
    return qa_send_mail($email, $subject, $html);
}

/* ═══════════════════════════════════════════════════════════
   9. ACCOUNT STATUS CHANGED (to user)
═══════════════════════════════════════════════════════════ */
function mail_account_status(string $email, string $name, string $status): bool
{
    $subject = 'Account Status Update — '.APP_NAME;
    $color   = $status === 'active' ? '#059669' : '#dc2626';
    $label   = ucfirst($status);

    $body = "<p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 8px;'>Hi <strong>$name</strong>,</p>
    <p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 20px;'>
        Your account status on <strong>".APP_NAME."</strong> has been updated.
    </p>"
    .qa_email_box(
        "<strong>New Status:</strong> <span style='color:$color;font-weight:700;'>$label</span>",
        '#f8f9fc', $color
    ).
    "<p style='color:#8a94a6;font-size:13px;text-align:center;'>If you believe this is an error, please contact your administrator.</p>";

    $html = qa_email_template('Account Status Update', $body);
    return qa_send_mail($email, $subject, $html);
}

/* ═══════════════════════════════════════════════════════════
   10. ACCOUNT ACCESS REQUEST (to QA Director — from login page)
═══════════════════════════════════════════════════════════ */
function mail_account_access_request(string $dir_email, string $dir_name, string $user_name, string $user_email, string $status, string $ip = ''): bool
{
    $url     = APP_URL.'/admin/users.php?search='.urlencode($user_email);
    $subject = 'Account Access Request — '.APP_NAME;
    $label   = ucfirst($status === 'suspended' ? 'Suspended' : 'Deactivated');
    $color   = '#d97706';

    $body = "<p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 8px;'>Hi <strong>$dir_name</strong>,</p>
    <p style='color:#444;font-size:15px;line-height:1.7;margin:0 0 20px;'>
        A user with a <strong style='color:$color;'>$label</strong> account has requested access restoration via the login page.
    </p>"
    .qa_email_box(
        "<strong>User Name:</strong> ".htmlspecialchars($user_name)."<br>
        <strong>Email:</strong> ".htmlspecialchars($user_email)."<br>
        <strong>Account Status:</strong> <span style='color:$color;font-weight:700;'>$label</span>".
        ($ip ? "<br><strong>IP Address:</strong> ".htmlspecialchars($ip) : ''),
        '#fffbeb', $color
    ).
    "<p style='color:#444;font-size:14px;margin:12px 0 20px;'>
        Please review this user's account in the User Management panel and decide whether to reactivate or keep it $label.
    </p>"
    .qa_email_btn($url, 'Review User Account').
    qa_email_box('If you did not expect this request or believe it may be unauthorized, you can safely ignore it.', '#f8f9fc', '#94a3b8');

    $html = qa_email_template('Account Access Request', $body);
    return qa_send_mail($dir_email, $subject, $html);
}
