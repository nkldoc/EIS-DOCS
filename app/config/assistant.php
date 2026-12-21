<?php
declare(strict_types=1);

// Paths/settings may be versioned. Credentials are supplied only by the server.
$runtime = require __DIR__ . '/runtime.php';
return [
    'api_key' => getenv('GEMINI_API_KEY') ?: '',
    'model' => getenv('EIS_DOCS_AI_MODEL') ?: '',
    'pdf_url' => 'http://127.0.0.1:8080/eis-docs/api/pdf/view',
    'state_directory' => dirname(__DIR__, 2) . '/storage/assistant/' . $runtime['environment'],
    'max_pdf_bytes' => 10 * 1024 * 1024,
    'smtp_host' => getenv('EIS_DOCS_SMTP_HOST') ?: '',
    'smtp_port' => (int)(getenv('EIS_DOCS_SMTP_PORT') ?: 587),
    'smtp_user' => getenv('EIS_DOCS_SMTP_USER') ?: '',
    'smtp_password' => getenv('EIS_DOCS_SMTP_PASSWORD') ?: '',
    'smtp_security' => getenv('EIS_DOCS_SMTP_SECURITY') ?: 'starttls',
    'mail_from' => getenv('EIS_DOCS_MAIL_FROM') ?: '',
];
