<?php

require_once __DIR__ . '/../app/Services/ExternalAttendanceSyncService.php';
require_once __DIR__ . '/../app/Services/ExternalPayrollSourceSyncService.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$logPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'PayrollBenefits-Payroll-sync.log';
$lockPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'PayrollBenefits-Payroll-sync.lock';
$lock = fopen($lockPath, 'c');
if ($lock === false) {
    throw new RuntimeException('Could not open the payroll sync lock file.');
}

$writeLog = static function (string $message) use ($logPath): void {
    $line = sprintf("[%s] %s%s", date(DATE_ATOM), $message, PHP_EOL);
    if (file_put_contents($logPath, $line, FILE_APPEND | LOCK_EX) === false) {
        throw new RuntimeException('Could not write to the attendance sync log.');
    }
};

if (!flock($lock, LOCK_EX | LOCK_NB)) {
    $writeLog('Skipped: another payroll source sync is still running.');
    fclose($lock);
    exit(0);
}

$from = date('Y-m-01');
$to = date('Y-m-d');
try {
    $arguments = array_slice($argv, 1);
    if ($arguments !== []) {
        if (count($arguments) !== 2) {
            throw new InvalidArgumentException('Usage: php scripts/sync_payroll_sources.php [YYYY-MM-DD YYYY-MM-DD]');
        }
        [$from, $to] = $arguments;
    }

    $syncs = [
        'attendance' => static fn (): array => (new ExternalAttendanceSyncService())->sync($from, $to),
        'leave' => static fn (): array => (new ExternalPayrollSourceSyncService())->sync('leave', $from, $to, null),
        'overtime' => static fn (): array => (new ExternalPayrollSourceSyncService())->sync('overtime', $from, $to, null),
    ];
    $failures = [];
    foreach ($syncs as $source => $sync) {
        try {
            $result = $sync();
            $summary = sprintf(
                '%s completed: %d source record(s), %d new, %d updated, %d unmatched employee code(s), range %s to %s.',
                ucfirst($source),
                $result['source_count'],
                $result['inserted'],
                $result['updated'],
                count($result['unmatched_employee_codes']),
                $from,
                $to
            );
            $writeLog($summary);
            fwrite(STDOUT, $summary . PHP_EOL);
        } catch (Throwable $exception) {
            $message = ucfirst($source) . ' failed: ' . $exception->getMessage();
            $writeLog($message);
            fwrite(STDERR, $message . PHP_EOL);
            $failures[] = $source;
        }
    }

    if ($failures !== []) {
        flock($lock, LOCK_UN);
        fclose($lock);
        exit(1);
    }
} catch (Throwable $exception) {
    $message = 'Failed: ' . $exception->getMessage();
    $writeLog($message);
    fwrite(STDERR, 'Payroll source sync failed: ' . $exception->getMessage() . PHP_EOL);
    flock($lock, LOCK_UN);
    fclose($lock);
    exit(1);
}

flock($lock, LOCK_UN);
fclose($lock);
