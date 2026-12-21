<?php
declare(strict_types=1);
// Authenticate and issue NOOP only. Never sends mail or prints credentials/transcripts.
if (PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__) . '/app/src/AssistantEmail.php';
try {
    $config = DocumentAssistant::config();
    if (!AssistantEmail::ready($config) || empty($config['smtp_user']) || empty($config['smtp_password'])) throw new RuntimeException('SMTP settings unavailable to this PHP process');
    $host = (string)$config['smtp_host']; $port = (int)($config['smtp_port'] ?? 587); $security = $config['smtp_security'] ?? 'starttls';
    if (!preg_match('/^[a-zA-Z0-9.-]+$/D', $host) || $port<1 || $port>65535 || !in_array($security,['starttls','tls'],true)) throw new RuntimeException('Invalid SMTP host/port/TLS configuration');
    if (!function_exists('curl_init')) throw new RuntimeException('PHP cURL missing');
    $curl = curl_init(($security === 'tls' ? 'smtps://' : 'smtp://') . $host . ':' . $port);
    curl_setopt_array($curl, [CURLOPT_USERNAME=>$config['smtp_user'],CURLOPT_PASSWORD=>$config['smtp_password'],
        CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,CURLOPT_USE_SSL=>CURLUSESSL_ALL,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CUSTOMREQUEST=>'NOOP',
        CURLOPT_NOBODY=>true,CURLOPT_RETURNTRANSFER=>true]);
    $ok = curl_exec($curl); $errno = curl_errno($curl); $smtp = (int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE); curl_close($curl);
    echo 'SMTP host: '.$host.PHP_EOL.'Port: '.$port.PHP_EOL.'cURL code: '.$errno.PHP_EOL.'SMTP code: '.$smtp.PHP_EOL;
    if ($ok !== false && $errno === 0 && $smtp >= 200 && $smtp < 300) {
        echo "PASS TLS/authentication/NOOP; no email sent. IIS may use different settings.\n"; exit(0);
    }
    echo match($errno) {
        6 => "DNS resolution failed\n", 7 => "Connection failed\n", 28 => "Connection/SMTP timeout\n",
        35 => "TLS negotiation failed\n", 60 => "Certificate trust/CA failure; do not disable verification\n",
        67 => "Authentication rejected; verify account and new Google App Password\n",
        default => "SMTP request failed; report only these numeric codes\n",
    };
    exit(1);
} catch (Throwable $e) {
    echo 'FAIL: SMTP diagnostic could not start. Check PHP cURL and private configuration; no credentials printed.'.PHP_EOL;
    exit(1);
}
