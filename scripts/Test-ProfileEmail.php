<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
// Email saves now open their own cross-database transaction. The previous
// harness's outer live dc_emp transaction is replaced by isolated SQL stubs.
require __DIR__ . '/Test-ProfileEmailLock.php';