<?php

function logError(string $message, ?string $userId = null): void {
    $logFile = defined('LOG_FILE') ? LOG_FILE : __DIR__ . '/../logs/app.log';
    $dir = dirname($logFile);
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $ts  = date('Y-m-d H:i:s');
    $uid = $userId ?? '-';
    $ip  = $_SERVER['REMOTE_ADDR'] ?? '-';
    @file_put_contents($logFile, "[{$ts}] ip={$ip} user={$uid} {$message}\n", FILE_APPEND | LOCK_EX);
}
