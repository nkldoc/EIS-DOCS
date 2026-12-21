<?php
declare(strict_types=1);
// Read-only readiness check. No SQL, AI or SMTP requests, and no credential output.
require_once dirname(__DIR__) . '/app/src/AssistantEmail.php';
if (PHP_SAPI !== 'cli') exit;
$failed = false;
function assistantReady(string $name, bool $ok): void {
    global $failed;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
    if (!$ok) $failed = true;
}
try {
    $config = DocumentAssistant::config();
    assistantReady('AI API key configured', !empty($config['api_key']));
    assistantReady('AI model configured', !empty($config['model']));
    assistantReady('SMTP host/from configured', AssistantEmail::ready($config));
    assistantReady('SMTP TLS configured', in_array($config['smtp_security'] ?? '', ['starttls','tls'], true));
    assistantReady('PHP cURL enabled', function_exists('curl_version'));
    $protocols = function_exists('curl_version') ? curl_version()['protocols'] : [];
    assistantReady('cURL HTTPS support', in_array('https', $protocols, true));
    assistantReady('cURL SMTP support', in_array('smtp', $protocols, true));
    assistantReady('SQL Server extension loaded', extension_loaded('sqlsrv'));
    $directory = $config['state_directory'];
    while (!is_dir($directory) && dirname($directory) !== $directory) $directory = dirname($directory);
    assistantReady('Private state directory/parent writable by CLI account', is_dir($directory) && is_writable($directory));
    echo 'CLI checks do not prove IIS/PHP account access, network reachability, provider quota or mail delivery.' . PHP_EOL;
} catch (Throwable $e) { echo 'FAIL assistant configuration (verify private config file and state path)' . PHP_EOL; $failed = true; }
exit($failed ? 1 : 0);
