<?php

require_once __DIR__ . '/../app/Services/ExternalEmployeeSyncService.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$logPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'PayrollBenefits-CoreHR-sync.log';
$lockPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'PayrollBenefits-CoreHR-sync.lock';
$lock = fopen($lockPath, 'c');
if ($lock === false) {
    throw new RuntimeException('Could not open the Core HR sync lock file.');
}

$writeLog = static function (string $message) use ($logPath): void {
    $line = sprintf("[%s] %s%s", gmdate('c'), $message, PHP_EOL);
    if (file_put_contents($logPath, $line, FILE_APPEND | LOCK_EX) === false) {
        throw new RuntimeException('Could not write to the Core HR sync log.');
    }
};

if (!flock($lock, LOCK_EX | LOCK_NB)) {
    $writeLog('Skipped: another sync is still running.');
    fclose($lock);
    exit(0);
}

try {
    $result = (new ExternalEmployeeSyncService())->sync();
    $writeLog(sprintf(
        'Completed: %d employees synchronized; %d employees marked inactive.',
        $result['upserted'],
        $result['inactive']
    ));
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL);
} catch (Throwable $exception) {
    $writeLog('Failed: ' . $exception->getMessage());
    fwrite(STDERR, 'Core HR sync failed: ' . $exception->getMessage() . PHP_EOL);
    flock($lock, LOCK_UN);
    fclose($lock);
    exit(1);
}

flock($lock, LOCK_UN);
fclose($lock);
