<?php
/**
 * S.I.T.A QA System — Mailer
 *
 * Tries SMTP first (fsockopen, no Composer needed).
 * Falls back to PHP's built-in mail() if SMTP is not configured or fails.
 *
 * Configure credentials in mail/config.php.
 */

require_once __DIR__ . '/config.php';

/**
 * Send an email.
 * Returns true on success, false on failure.
 * On failure the error is written to PHP's error_log AND stored in
 * $GLOBALS['qa_mail_last_error'] so callers can surface it to the user.
 */
function qa_send_mail($to, string $subject, string $html, string $plain = ''): bool
{
    if (!MAIL_ENABLED) return true;

    $GLOBALS['qa_mail_last_error'] = '';

    if (empty($plain)) {
        $plain = strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $html));
        $plain = preg_replace("/\n{3,}/", "\n\n", $plain);
    }

    // Normalise $to -> array of [email, name]
    if (is_string($to)) {
        $recipients = [[$to, '']];
    } elseif (isset($to['email'])) {
        $recipients = [[$to['email'], $to['name'] ?? '']];
    } else {
        $recipients = [];
        foreach ($to as $email => $name) {
            $recipients[] = is_int($email) ? [$name, ''] : [$email, $name];
        }
    }

    // Try SMTP only when credentials look configured
    $smtp_configured = (
        defined('SMTP_USER') && SMTP_USER !== '' && SMTP_USER !== 'your_email@gmail.com' &&
        defined('SMTP_PASS') && SMTP_PASS !== '' && SMTP_PASS !== 'your_app_password_here'
    );

    if ($smtp_configured) {
        $ok = _qa_smtp_send($recipients, $subject, $html, $plain);
        if ($ok) return true;
        $smtp_err = $GLOBALS['qa_mail_last_error'] ?? 'SMTP failed';
        error_log("QA Mailer: SMTP failed ({$smtp_err}), NOT falling back to mail()");
        // Do NOT fall back to mail() — on localhost mail() is not configured.
        // Return false so the caller knows the email failed.
        $GLOBALS['qa_mail_last_error'] = "SMTP Error: {$smtp_err}";
        return false;
    }

    // Fallback: PHP mail() — only reached if SMTP is not configured at all
    return _qa_native_send($recipients, $subject, $html, $plain);
}

function _qa_smtp_send(array $recipients, string $subject, string $html, string $plain): bool
{
    $boundary = '=_Part_' . md5(microtime());
    $msg_id   = '<' . microtime(true) . '.' . rand(100000, 999999) . '@' . (gethostname() ?: 'localhost') . '>';
    $date     = date('r');
    $to_hdr   = implode(', ', array_map(function($r) { return $r[1] ? "\"{$r[1]}\" <{$r[0]}>" : $r[0]; }, $recipients));

    $msg  = "Date: $date\r\n";
    $msg .= "From: " . MAIL_FROM_NAME . " <" . MAIL_FROM . ">\r\n";
    $msg .= "To: $to_hdr\r\n";
    $msg .= "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n";
    $msg .= "Message-ID: $msg_id\r\n";
    $msg .= "MIME-Version: 1.0\r\n";
    $msg .= "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n\r\n";
    $msg .= "--$boundary\r\n";
    $msg .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $msg .= "Content-Transfer-Encoding: quoted-printable\r\n\r\n";
    $msg .= quoted_printable_encode($plain) . "\r\n\r\n";
    $msg .= "--$boundary\r\n";
    $msg .= "Content-Type: text/html; charset=UTF-8\r\n";
    $msg .= "Content-Transfer-Encoding: quoted-printable\r\n\r\n";
    $msg .= quoted_printable_encode($html) . "\r\n\r\n";
    $msg .= "--$boundary--\r\n";

    $host    = SMTP_HOST;
    $port    = SMTP_PORT;
    $timeout = 60;
    $errno = 0; $errstr = '';

    $stream = (SMTP_SECURE === 'ssl')
        ? @fsockopen("ssl://$host", $port, $errno, $errstr, $timeout)
        : @fsockopen($host, $port, $errno, $errstr, $timeout);

    if ($stream) { stream_set_timeout($stream, 60); }

    if (!$stream) {
        $err = "Cannot connect to SMTP {$host}:{$port} — {$errstr} ({$errno})";
        error_log("QA Mailer: $err");
        $GLOBALS['qa_mail_last_error'] = $err;
        return false;
    }

    try {
        _smtp_expect($stream, '220');
        _smtp_cmd($stream, "EHLO " . (gethostname() ?: 'localhost'));
        _smtp_read_full($stream);

        if (SMTP_SECURE === 'tls') {
            _smtp_cmd($stream, "STARTTLS");
            _smtp_expect($stream, '220');
            if (!stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new \RuntimeException("STARTTLS negotiation failed");
            }
            _smtp_cmd($stream, "EHLO " . (gethostname() ?: 'localhost'));
            _smtp_read_full($stream);
        }

        if (SMTP_AUTH) {
            _smtp_cmd($stream, "AUTH LOGIN");
            _smtp_expect($stream, '334');
            _smtp_cmd($stream, base64_encode(SMTP_USER));
            _smtp_expect($stream, '334');
            _smtp_cmd($stream, base64_encode(SMTP_PASS));
            _smtp_expect($stream, '235');
        }

        _smtp_cmd($stream, "MAIL FROM:<" . MAIL_FROM . ">");
        _smtp_expect($stream, '250');

        foreach ($recipients as [$addr, $_]) {
            _smtp_cmd($stream, "RCPT TO:<$addr>");
            _smtp_expect($stream, '250');
        }

        _smtp_cmd($stream, "DATA");
        _smtp_expect($stream, '354');

        foreach (explode("\r\n", $msg) as $line) {
            if (strlen($line) > 0 && $line[0] === '.') $line = '.' . $line;
            fwrite($stream, $line . "\r\n");
        }
        _smtp_cmd($stream, ".");
        _smtp_expect($stream, '250');
        _smtp_cmd($stream, "QUIT");

    } catch (\Throwable $e) {
        $err = $e->getMessage();
        error_log("QA Mailer SMTP: $err");
        $GLOBALS['qa_mail_last_error'] = $err;
        fclose($stream);
        return false;
    }

    fclose($stream);
    return true;
}

function _qa_native_send(array $recipients, string $subject, string $html, string $plain): bool
{
    $boundary = '=_Part_' . md5(microtime());
    $to_str   = implode(', ', array_map(function($r) { return $r[1] ? "\"{$r[1]}\" <{$r[0]}>" : $r[0]; }, $recipients));

    $headers  = "From: " . MAIL_FROM_NAME . " <" . MAIL_FROM . ">\r\n";
    $headers .= "Reply-To: " . MAIL_FROM . "\r\n";
    $headers .= "MIME-Version: 1.0\r\n";
    $headers .= "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n";
    $headers .= "X-Mailer: QA-System-PHP\r\n";

    $body  = "--$boundary\r\n";
    $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $body .= "Content-Transfer-Encoding: quoted-printable\r\n\r\n";
    $body .= quoted_printable_encode($plain) . "\r\n\r\n";
    $body .= "--$boundary\r\n";
    $body .= "Content-Type: text/html; charset=UTF-8\r\n";
    $body .= "Content-Transfer-Encoding: quoted-printable\r\n\r\n";
    $body .= quoted_printable_encode($html) . "\r\n\r\n";
    $body .= "--$boundary--\r\n";

    $ok = @mail($to_str, "=?UTF-8?B?" . base64_encode($subject) . "?=", $body, $headers);
    if (!$ok) {
        $err = "PHP mail() returned false — check server sendmail/postfix config.";
        error_log("QA Mailer: $err");
        $GLOBALS['qa_mail_last_error'] = $err;
    }
    return (bool)$ok;
}

// SMTP low-level helpers
function _smtp_cmd($stream, string $cmd): void  { fwrite($stream, $cmd . "\r\n"); }

function _smtp_expect($stream, string $code): string
{
    $response = _smtp_read_full($stream);
    if (substr(trim($response), 0, 3) !== $code) {
        throw new \RuntimeException("SMTP expected $code, got: " . trim($response));
    }
    return $response;
}

function _smtp_read_full($stream): string
{
    $data = '';
    while (!feof($stream)) {
        $line  = fgets($stream, 515);
        $data .= $line;
        if (strlen($line) >= 4 && $line[3] === ' ') break;
        if (strlen($line) < 4) break;
    }
    return $data;
}

/* ─────────────────────────────────────────────────────────────
   TEMPLATE HELPERS
───────────────────────────────────────────────────────────── */

function qa_email_template(string $title, string $content, string $footer = ''): string
{
    $app    = APP_NAME;
    $year   = date('Y');
    $color  = '#1a3a5c';
    $accent = '#e8a020';
    if (!$footer) {
        $footer = "This is an automated message from $app. Please do not reply.";
    }
    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>$title</title></head>
<body style="margin:0;padding:0;background:#f0f4f9;font-family:'Segoe UI',Arial,sans-serif;">
  <table width="100%" cellpadding="0" cellspacing="0" style="background:#f0f4f9;padding:40px 20px;">
    <tr><td align="center">
      <table width="100%" style="max-width:560px;background:#ffffff;border-radius:16px;overflow:hidden;box-shadow:0 4px 20px rgba(0,0,0,0.08);">
        <tr><td style="background:$color;padding:32px 40px;text-align:center;">
          <div style="display:inline-block;background:$accent;border-radius:12px;padding:10px 14px;margin-bottom:16px;">
            <span style="color:white;font-size:22px;font-weight:bold;letter-spacing:2px;">S.I.T.A</span>
          </div>
          <div style="color:rgba(255,255,255,0.7);font-size:12px;letter-spacing:1px;text-transform:uppercase;margin-top:4px;">Quality Assurance Management System</div>
        </td></tr>
        <tr><td style="padding:40px;">
          <h2 style="margin:0 0 20px;color:$color;font-size:22px;font-weight:700;">$title</h2>
          $content
        </td></tr>
        <tr><td style="background:#f8f9fc;padding:20px 40px;border-top:1px solid #e8edf5;text-align:center;">
          <p style="margin:0;color:#8a94a6;font-size:12px;line-height:1.6;">$footer</p>
          <p style="margin:8px 0 0;color:#b0b9c6;font-size:11px;">&copy; $year $app. All rights reserved.</p>
        </td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
HTML;
}

function qa_email_btn(string $url, string $label, string $color = '#2563a8'): string
{
    return "<div style=\"text-align:center;margin:28px 0;\">
        <a href=\"$url\" style=\"display:inline-block;background:$color;color:white;text-decoration:none;padding:14px 32px;border-radius:10px;font-weight:600;font-size:15px;letter-spacing:.3px;\">$label</a>
        <br><span style=\"font-size:11px;color:#8a94a6;margin-top:8px;display:block;\">Or copy: <span style='font-family:monospace;'>$url</span></span>
    </div>";
}

function qa_email_box(string $content, string $bg = '#e8f0fb', string $border = '#2563a8'): string
{
    return "<div style=\"background:$bg;border-left:4px solid $border;border-radius:0 8px 8px 0;padding:16px 20px;margin:20px 0;font-size:15px;color:#1e2a3a;line-height:1.6;\">$content</div>";
}

function qa_email_otp(string $otp, int $minutes = 10): string
{
    return "<div style=\"text-align:center;margin:28px 0;\">
        <div style=\"display:inline-block;background:#1a3a5c;border-radius:12px;padding:20px 36px;\">
            <div style=\"font-size:36px;font-weight:800;letter-spacing:10px;color:#e8a020;font-family:monospace;\">$otp</div>
            <div style=\"font-size:12px;color:rgba(255,255,255,.6);margin-top:6px;\">Expires in $minutes minutes</div>
        </div>
    </div>";
}