<?php
declare(strict_types=1);

function notificationSettings(PDO $db): array {
    $db->exec('CREATE TABLE IF NOT EXISTS notification_settings (
        id INTEGER PRIMARY KEY CHECK (id=1), recipient TEXT NOT NULL, sender TEXT NOT NULL,
        host TEXT NOT NULL, port INTEGER NOT NULL, username TEXT NOT NULL, password TEXT NOT NULL
    )');
    return $db->query('SELECT * FROM notification_settings WHERE id=1')->fetch() ?: [];
}

/**
 * Otel panelinde Microsoft 365 (OAuth) gönderimi açıksa onun ayarı; değilse null.
 * Panel httpdocs/panel altında; ayar dosyası panel/data/eposta.php (tarayıcıdan açılamaz).
 */
function graphMailSettings(): ?array {
    $panel = dirname(__DIR__) . '/panel';
    $f = $panel . '/data/eposta.php';
    if (!is_file($f) || !is_file($panel . '/lib/m365.php')) return null;
    $s = include $f;
    if (!is_array($s) || ($s['method'] ?? '') !== 'graph') return null;
    foreach (['user', 'tenant', 'client_id', 'secret'] as $k) if (empty($s[$k])) return null;
    if (!defined('LX_M365')) define('LX_M365', 1);
    require_once $panel . '/lib/m365.php';
    return $s + ['token_file' => $panel . '/data/m365-jeton.php'];
}

function sendNotification(array $settings, string $subject, string $message): void {
    $recipients = array_values(array_filter(preg_split('/[\s,;]+/', (string)$settings['recipient'], -1, PREG_SPLIT_NO_EMPTY),
        fn($a) => (bool)filter_var($a, FILTER_VALIDATE_EMAIL)));
    // Şifresiz yol: Microsoft 365 OAuth (Graph). Hesap şifresi değişse de çalışır.
    $graph = graphMailSettings();
    if ($graph) {
        m365_send($graph, $graph['user'], $recipients, [], $subject, '', $message, null, $graph['token_file']);
        return;
    }
    foreach (['Exception','SMTP','PHPMailer'] as $file) {
        require_once __DIR__ . '/mail-lib/' . $file . '.php';
    }
    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    require_once __DIR__ . '/hosting-smtp.php';
    $mail->setSMTPInstance(new LuxHostingSMTP());
    $mail->isSMTP();
    $mail->Host = $settings['host'];
    $mail->Port = (int)$settings['port'];
    $mail->SMTPAuth = true;
    $mail->Username = $settings['username'];
    $mail->Password = $settings['password'];
    $mail->SMTPSecure = $mail->Port === 465 ? 'ssl' : 'tls';
    $mail->Timeout = 5;
    $mail->Timelimit = 5;
    $mail->CharSet = 'UTF-8';
    $mail->setFrom($settings['sender'], 'Lux Locations');
    // Birden fazla alıcı: otel panelinden (Talepler → Yeni talep bildirimi) virgülle girilir
    foreach (preg_split('/[\s,;]+/', (string)$settings['recipient'], -1, PREG_SPLIT_NO_EMPTY) as $to) {
        if (filter_var($to, FILTER_VALIDATE_EMAIL)) $mail->addAddress($to);
    }
    $mail->Subject = $subject;
    $mail->Body = $message;
    $mail->send();
}

function notifyNewRequest(PDO $db, string $id, string $category): void {
    try {
        $settings = notificationSettings($db);
        if (!$settings) return;
        $row = $db->prepare('SELECT name, phone, email, travel_date, message FROM requests WHERE id=?');
        $row->execute([$id]);
        $r = $row->fetch() ?: [];
        $msg = (string)($r['message'] ?? '');
        if (function_exists('mb_strimwidth')) $msg = mb_strimwidth($msg, 0, 600, '…', 'UTF-8');
        sendNotification($settings, 'Yeni talep · ' . CATEGORIES[$category] . (!empty($r['name']) ? ' · ' . $r['name'] : ''),
            "Siteye yeni bir talep geldi.\n\nHizmet: " . CATEGORIES[$category] .
            (!empty($r['name']) ? "\nAd: " . $r['name'] : '') .
            (!empty($r['phone']) ? "\nTelefon: " . $r['phone'] : '') .
            (!empty($r['email']) ? "\nE-posta: " . $r['email'] : '') .
            (!empty($r['travel_date']) ? "\nTarih: " . $r['travel_date'] : '') .
            ($msg !== '' ? "\n\n" . $msg : '') .
            "\n\nPanelde aç: https://luxlocationstours.com/panel/#/talepler?q=" . $id);
    } catch (Throwable $exception) {
        error_log('Lux email notification failed for request ' . $id . ': ' . get_class($exception));
    }
}
