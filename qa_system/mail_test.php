<?php
// TEMPORARY DIAGNOSTIC — DELETE THIS FILE AFTER USE
session_start();
require_once __DIR__ . '/mail/config.php';

$results = [];
$results['SMTP_USER'] = SMTP_USER;
$results['SMTP_PASS'] = str_repeat('*', strlen(SMTP_PASS)) . ' (' . strlen(SMTP_PASS) . ' chars)';

// Test full SMTP send sequence manually
if (isset($_GET['send'])) {
    require_once __DIR__ . '/mail/mailer.php';
    $to = trim($_GET['to'] ?? SMTP_USER);
    $ok = qa_send_mail($to, 'OTP Test - ' . date('H:i:s'), '<p>Your test OTP is: <b>123456</b></p>');
    $err = $GLOBALS['qa_mail_last_error'] ?? '';
    $results['SEND_RESULT'] = $ok ? '✅ SUCCESS — email sent to ' . $to : '❌ FAILED: ' . $err;
}

// Manual SMTP step-by-step
$errno = 0; $errstr = '';
$stream = @fsockopen('smtp.gmail.com', 587, $errno, $errstr, 60);
if ($stream) {
    stream_set_timeout($stream, 60);
    $results['1_CONNECT']  = '✅ ' . trim(fgets($stream, 512));
    fwrite($stream, "EHLO localhost\r\n");
    $ehlo = ''; while (!feof($stream)) { $l = fgets($stream, 512); $ehlo .= $l; if (strlen($l) >= 4 && $l[3] === ' ') break; }
    $results['2_EHLO'] = '✅ OK';
    fwrite($stream, "STARTTLS\r\n");
    $tls = fgets($stream, 512);
    if (strpos($tls, '220') !== false && stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
        $results['3_STARTTLS'] = '✅ TLS negotiated';
        fwrite($stream, "EHLO localhost\r\n");
        while (!feof($stream)) { $l = fgets($stream, 512); if (strlen($l) >= 4 && $l[3] === ' ') break; }
        fwrite($stream, "AUTH LOGIN\r\n"); $r = fgets($stream, 512);
        fwrite($stream, base64_encode(SMTP_USER) . "\r\n"); $r = fgets($stream, 512);
        fwrite($stream, base64_encode(SMTP_PASS) . "\r\n"); $r = fgets($stream, 512);
        if (strpos($r, '235') !== false) {
            $results['4_AUTH'] = '✅ Authenticated';
            // Try sending
            $boundary = 'b' . md5(microtime());
            $to_addr = SMTP_USER;
            $msg  = "Date: " . date('r') . "\r\n";
            $msg .= "From: " . MAIL_FROM_NAME . " <" . MAIL_FROM . ">\r\n";
            $msg .= "To: $to_addr\r\n";
            $msg .= "Subject: OTP Test\r\n";
            $msg .= "MIME-Version: 1.0\r\n";
            $msg .= "Content-Type: text/plain\r\n\r\n";
            $msg .= "Your test OTP is 123456\r\n";
            fwrite($stream, "MAIL FROM:<" . MAIL_FROM . ">\r\n"); $r = fgets($stream, 512);
            $results['5_MAILFROM'] = strpos($r,'250')!==false ? '✅ '.trim($r) : '❌ '.trim($r);
            fwrite($stream, "RCPT TO:<$to_addr>\r\n"); $r = fgets($stream, 512);
            $results['6_RCPTTO'] = strpos($r,'250')!==false ? '✅ '.trim($r) : '❌ '.trim($r);
            fwrite($stream, "DATA\r\n"); $r = fgets($stream, 512);
            $results['7_DATA'] = strpos($r,'354')!==false ? '✅ '.trim($r) : '❌ '.trim($r);
            if (strpos($r,'354')!==false) {
                foreach (explode("\r\n", $msg) as $line) {
                    if (strlen($line) > 0 && $line[0] === '.') $line = '.' . $line;
                    fwrite($stream, $line . "\r\n");
                }
                fwrite($stream, ".\r\n"); $r = fgets($stream, 512);
                $results['8_SENT'] = strpos($r,'250')!==false ? '✅ EMAIL DELIVERED: '.trim($r) : '❌ REJECTED: '.trim($r);
            }
        } else {
            $results['4_AUTH'] = '❌ Auth failed: ' . trim($r);
        }
    } else {
        $results['3_STARTTLS'] = '❌ TLS failed: ' . trim($tls);
    }
    fwrite($stream, "QUIT\r\n");
    fclose($stream);
} else {
    $results['1_CONNECT'] = "❌ Cannot connect: $errstr ($errno)";
}
?>
<!DOCTYPE html><html><head><title>Mail Diagnostic</title>
<style>
body{font-family:monospace;padding:30px;background:#0f172a;color:#e2e8f0;max-width:800px;margin:0 auto;}
h2{color:#f8fafc;}
table{width:100%;border-collapse:collapse;margin-bottom:30px;}
td{padding:10px 14px;border-bottom:1px solid #1e293b;vertical-align:top;}
td:first-child{color:#94a3b8;width:160px;}
.warn{background:#7c2d12;padding:12px 16px;border-radius:6px;margin-bottom:20px;}
.send-form{background:#1e293b;padding:20px;border-radius:8px;}
.send-form input{padding:8px 12px;background:#0f172a;border:1px solid #334155;color:white;border-radius:4px;width:280px;}
.send-form button{padding:8px 20px;background:#2563eb;color:white;border:none;border-radius:4px;cursor:pointer;margin-left:10px;}
</style></head><body>
<h2>🔍 Mail Diagnostic v2</h2>
<div class="warn">⚠️ DELETE mail_test.php after debugging.</div>
<table>
<?php foreach($results as $k=>$v): ?>
<tr><td><?=htmlspecialchars($k)?></td><td><?=htmlspecialchars($v)?></td></tr>
<?php endforeach; ?>
</table>
<div class="send-form">
    <strong>Test via mailer.php:</strong><br><br>
    <form method="GET">
        <input name="to" value="<?=htmlspecialchars($_GET['to']??SMTP_USER)?>">
        <input type="hidden" name="send" value="1">
        <button type="submit">Send via qa_send_mail()</button>
    </form>
</div>
</body></html>