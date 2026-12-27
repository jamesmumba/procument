<?php
/**
 * Send queued notification emails. Needs MAIL_TRANSPORT to be "mail" or "log".
 * Crontab: * * * * * php /path/to/procurement/cron/send_emails.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../config/config.php';

$transport = appConfig('MAIL_TRANSPORT', 'off');
if ($transport !== 'mail' && $transport !== 'log') {
    echo "Email is off.\n";
    exit(0);
}
// Only one run at a time, so nothing is sent twice.
if (!dbValue("SELECT GET_LOCK('procurement_emails', 0)")) {
    exit(0);
}

$from = str_replace(["\r", "\n"], '', appConfig('MAIL_FROM', 'procurement@example.com'));
$sent = 0;
foreach (dbAll("SELECT q.*, u.email FROM email_queue q JOIN users u ON u.id = q.user_id AND u.is_active = 1 WHERE q.status = 'pending' ORDER BY q.id LIMIT 50") as $email) {
    $subject = APP_NAME . ': ' . str_replace(["\r", "\n"], ' ', $email['subject']);
    if ($transport === 'log') {
        $file = appConfig('MAIL_LOG', '') ?: sys_get_temp_dir() . '/procurement-mail.log';
        $ok = file_put_contents($file, "To: {$email['email']}\nSubject: $subject\n\n{$email['body']}\n\n", FILE_APPEND) !== false;
    } else {
        $ok = mail($email['email'], mb_encode_mimeheader($subject, 'UTF-8'), $email['body'], "From: $from\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8");
    }
    $attempts = $email['attempts'] + 1;
    dbUpdate('email_queue', $email['id'], $ok
        ? ['status' => 'sent', 'attempts' => $attempts, 'sent_at' => date('Y-m-d H:i:s')]
        : ['status' => $attempts >= 5 ? 'failed' : 'pending', 'attempts' => $attempts]);
    $sent += $ok ? 1 : 0;
}
echo "Sent $sent email(s).\n";
