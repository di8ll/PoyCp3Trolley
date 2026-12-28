<?php
/**
 * Daemon loop untuk sync:packing-report
 * Dijalankan sebagai Windows Service via NSSM, BUKAN via Task Scheduler.
 */

$projectPath = __DIR__;
$phpBinary   = 'C:\\laragon\\bin\\php\\php-8.3.6-nts-Win32-vs16-x64\\php.exe';
$logFile     = $projectPath . '\\storage\\logs\\sync-daemon.log';

function logMsg($logFile, $msg)
{
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
    file_put_contents($logFile, $line, FILE_APPEND);
    echo $line;
}

logMsg($logFile, '=== Sync Daemon Started ===');
logMsg($logFile, 'Project path: ' . $projectPath);
logMsg($logFile, 'PHP binary exists: ' . (file_exists($phpBinary) ? 'YES' : 'NO'));
logMsg($logFile, 'Artisan exists: ' . (file_exists($projectPath . '\\artisan') ? 'YES' : 'NO'));

while (true) {
    $command = sprintf(
        'cd /d %s && %s artisan sync:packing-report 2>&1',
        escapeshellarg($projectPath),
        escapeshellarg($phpBinary)
    );

    logMsg($logFile, 'Running: ' . $command);

    $output   = [];
    $exitCode = 0;
    exec($command, $output, $exitCode);

    $outputText = !empty($output) ? implode(PHP_EOL, $output) : '(output kosong)';

    logMsg($logFile, 'Exit code: ' . $exitCode . ' | Output: ' . $outputText);

    sleep(60);
}