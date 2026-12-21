<?php
declare(strict_types=1);
// Default: read model metadata only. --generate: one synthetic "Reply OK" request.
// No documents, prompts from users, API keys or raw Google responses are printed.
if (PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__) . '/app/src/DocumentAssistant.php';
try {
    $config = DocumentAssistant::config();
    if (empty($config['api_key']) || empty($config['model'])) throw new AssistantException('ยังไม่ได้ตั้งค่า API key/model', 503);
    if (!function_exists('curl_init')) throw new AssistantException('PHP ยังไม่เปิด cURL', 503);
    if (!preg_match('/^[a-zA-Z0-9._-]+$/D', $config['model'])) throw new AssistantException('กรอก model ID โดยไม่มี models/ หรือ URL', 503);
    $generate = in_array('--generate', $argv, true);
    $curl = curl_init('https://generativelanguage.googleapis.com/v1beta/models/' . $config['model'] . ($generate ? ':generateContent' : ''));
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>60,
        CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json', 'x-goog-api-key: ' . $config['api_key']]]);
    if ($generate) curl_setopt_array($curl, [CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>json_encode(['contents'=>[['role'=>'user','parts'=>[['text'=>'Reply OK.']]]], 'generationConfig'=>['maxOutputTokens'=>128]])]);
    $raw = curl_exec($curl); $errno = curl_errno($curl); $http = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE); curl_close($curl);
    if ($raw === false || $http < 200 || $http >= 300) {
        echo 'FAIL ' . DocumentAssistant::failureCode($errno, $http, $raw === false ? '' : $raw) . PHP_EOL;
        if ($errno === 60) echo 'Certificate trust/CA failure. Do not disable TLS verification.' . PHP_EOL;
        exit(1);
    }
    $data = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    echo 'PASS curl=0, HTTP=' . $http . ($generate ? '; synthetic generation request accepted' : '; model metadata accessible') . PHP_EOL;
    if (!$generate) echo 'This does not test generation quota/billing. Use --generate for one small test request.' . PHP_EOL;
    else {
        $finish = $data['candidates'][0]['finishReason'] ?? 'NO_CANDIDATE';
        if (is_string($finish) && preg_match('/^[A-Z_]{1,64}$/D', $finish)) echo 'Finish status: ' . $finish . PHP_EOL;
    }
    echo 'CLI success does not prove IIS is using the same configuration.' . PHP_EOL;
} catch (AssistantException $e) { echo 'FAIL ' . $e->getMessage() . PHP_EOL; exit(1); }
catch (Throwable $e) { echo 'FAIL diagnostic could not complete; verify PHP/private config. No credentials printed.' . PHP_EOL; exit(1); }
