<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$folder = sys_get_temp_dir() . '/pdf-api-auth-' . bin2hex(random_bytes(8));
mkdir($folder);
$source = file_get_contents($root . '/app/public/docMain/pdf-api.php');
$fixture = <<<'PHP'
class Auth {
    static function check(): bool { return $GLOBALS['scenario'] !== 'unauthenticated-view'; }
    static function impersonating(): bool { return false; }
}
class DocumentAccess {
    static function isAdministrator(): bool { return $GLOBALS['scenario'] === 'admin-upload'; }
    static function userId(): string { return 'user-7'; }
}
class Database {
    static function connect($name = '') { return 'docs'; }
}
class DocumentCreationAccess {
    static function allowed($db): bool { return $GLOBALS['scenario'] === 'permitted-generate'; }
}
define('SQLSRV_FETCH_ASSOC', 2);
function sqlsrv_query($db, $sql, $params) {
    if ($params !== ['doc-1', 'doc-1', 0, 'user-7']) throw new RuntimeException('Unexpected document authorization query');
    return ['row' => $GLOBALS['scenario'] === 'permitted-view' ? ['docs_id' => 1] : false];
}
function sqlsrv_fetch_array($statement, $mode) { return $statement['row']; }
function sqlsrv_free_stmt($statement) {}
function sqlsrv_close($db) {}
function safeCmp($expected, $provided) { return hash_equals($expected, $provided); }
PHP;
$source = str_replace("require_once dirname(__DIR__, 2) . '/src/bootstrap.php';", $fixture, $source);
file_put_contents($folder . '/endpoint.php', $source);
$runner = <<<'PHP'
<?php
$scenario = $argv[1];
$_GET = ['route' => str_contains($scenario, 'view') ? 'view' : (str_contains($scenario, 'generate') ? 'generate' : 'uploadTemplate')];
if (str_contains($scenario, 'view')) $_GET['docId'] = 'doc-1';
$_SERVER['REQUEST_METHOD'] = str_contains($scenario, 'view') ? 'GET' : 'POST';
$_SERVER['HTTP_X_CSRF_TOKEN'] = $scenario === 'csrf' ? 'wrong' : 'csrf-fixture';
$_SESSION = ['app_csrf' => 'csrf-fixture'];
register_shutdown_function(static function (): void {
    $body = ob_get_clean();
    echo json_encode(['status' => http_response_code() ?: 200, 'body' => json_decode($body, true)]);
});
ob_start();
include __DIR__ . '/endpoint.php';
PHP;
file_put_contents($folder . '/runner.php', $runner);

$cases = [
    'unauthenticated-view' => [401, 'กรุณาเข้าสู่ระบบ'],
    'forbidden-view' => [403, 'ไม่พบเอกสารหรือคุณไม่มีสิทธิ์เข้าถึง'],
    'permitted-view' => [503, 'PHP server ยังไม่เปิด cURL'],
    'csrf' => [403, 'CSRF token ไม่ถูกต้อง'],
    'no-creation-permission-generate' => [403, 'ไม่มีสิทธิ์สร้างเอกสาร'],
    'permitted-generate' => [503, 'PHP server ยังไม่เปิด cURL'],
    'nonadmin-upload' => [403, 'เฉพาะ admin ที่ไม่ได้สวมสิทธิ์เท่านั้น'],
    'admin-upload' => [503, 'PHP server ยังไม่เปิด cURL'],
];

$checks = 0;
try {
    foreach ($cases as $scenario => [$expectedStatus, $expectedMessage]) {
        $command = escapeshellarg(PHP_BINARY) . ' -n '
            . escapeshellarg($folder . '/runner.php') . ' '
            . escapeshellarg($scenario);
        $lines = [];
        $exitCode = 0;
        exec($command, $lines, $exitCode);
        $result = json_decode(implode("\n", $lines), true);
        if ($exitCode !== 0 || ($result['status'] ?? 0) !== $expectedStatus
            || ($result['body']['message'] ?? '') !== $expectedMessage) {
            throw new RuntimeException('Authorization scenario failed: ' . $scenario . ' ' . implode("\n", $lines));
        }
        $checks++;
    }
    echo "PASS: $checks PDF API authorization checks\n";
} finally {
    foreach (['endpoint.php', 'runner.php'] as $name) {
        $path = $folder . '/' . $name;
        if (is_file($path)) unlink($path);
    }
    rmdir($folder);
}
