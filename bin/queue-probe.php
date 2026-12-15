#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Minimal hardened Postfix queue summary probe designed to run via lunvex-queue-probe.service
 * (User=postfix, Group=lunvex, SupplementaryGroups=postdrop, NoNewPrivileges=true).
 *
 * Strictly invokes hardcoded `postqueue -j`, extracts only aggregate queue count & oldest age
 * (discarding all queue IDs, email addresses, and message subjects), and atomically writes
 * readable-by-lunvex JSON metadata without accessing application secrets or databases.
 */
$options = getopt('', ['output::', 'help']);
if (array_key_exists('help', $options)) {
    fwrite(STDOUT, "Usage: php bin/queue-probe.php [--output=/run/lunvex-mail/postfix-queue.json]\n");
    exit(0);
}

$outputPath = isset($options['output']) && is_string($options['output']) && trim($options['output']) !== ''
    ? trim($options['output'])
    : (string) ($_SERVER['LUNVEX_QUEUE_PROBE_PATH'] ?? $_ENV['LUNVEX_QUEUE_PROBE_PATH'] ?? getenv('LUNVEX_QUEUE_PROBE_PATH') ?: '/run/lunvex-mail/postfix-queue.json');

$postqueueBin = is_executable('/usr/sbin/postqueue')
    ? '/usr/sbin/postqueue'
    : (is_executable('/usr/bin/postqueue') ? '/usr/bin/postqueue' : 'postqueue');

$writeAtomically = static function (string $target, array $payload): bool {
    $dir = dirname($target);
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        return false;
    }
    $tmp = $target . '.tmp.' . bin2hex(random_bytes(6));
    $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($encoded === false) {
        return false;
    }
    $written = @file_put_contents($tmp, $encoded . "\n", LOCK_EX);
    if ($written === false) {
        @unlink($tmp);
        return false;
    }
    if (DIRECTORY_SEPARATOR === '/') {
        @chmod($tmp, 0640);
    }
    if (!@rename($tmp, $target)) {
        @unlink($tmp);
        return false;
    }
    return true;
};

$nowUtc = gmdate('Y-m-d\TH:i:s\Z');
$pipes = [];
$proc = @proc_open([$postqueueBin, '-j'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
if (!is_resource($proc)) {
    $writeAtomically($outputPath, [
        'status' => 'error',
        'count' => null,
        'oldestAgeSeconds' => null,
        'collectedAtUtc' => $nowUtc,
        'error' => 'Failed to execute postqueue binary.',
    ]);
    exit(1);
}

fclose($pipes[0]);
stream_set_blocking($pipes[1], false);
stream_set_blocking($pipes[2], false);
$stdout = '';
$stderr = '';
$reapedExitCode = null;
$timedOut = false;
$deadline = microtime(true) + 5.0;
while (microtime(true) < $deadline) {
    $status = proc_get_status($proc);
    $stdout .= (string) stream_get_contents($pipes[1]);
    $stderr .= (string) stream_get_contents($pipes[2]);
    if (!$status['running']) {
        $reapedExitCode = (int) $status['exitcode'];
        break;
    }
    usleep(20_000);
}
if ($reapedExitCode === null) {
    $status = proc_get_status($proc);
    $timedOut = $status['running'];
    if ($timedOut) {
        proc_terminate($proc);
    } elseif ($status['exitcode'] !== -1) {
        $reapedExitCode = (int) $status['exitcode'];
    }
}
$stdout .= (string) stream_get_contents($pipes[1]);
$stderr .= (string) stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$closeCode = proc_close($proc);
$exitCode = ($reapedExitCode !== null && $reapedExitCode !== -1) ? $reapedExitCode : $closeCode;

if ($timedOut || $exitCode !== 0) {
    $rawErr = trim($stderr) !== '' ? trim($stderr) : ($timedOut ? 'postqueue timed out' : sprintf('postqueue exited with code %d', $exitCode));
    // Sanitize: keep only generic Postfix error line without ever leaking queue IDs or email-like strings
    $sanitized = preg_replace('/[a-zA-Z0-9._%+\-]+@[a-zA-Z0-9.\-]+/', '[redacted]', $rawErr) ?? 'postqueue probe failed';
    $safeErr = function_exists('mb_substr') ? mb_substr($sanitized, 0, 220) : substr($sanitized, 0, 220);
    $writeAtomically($outputPath, [
        'status' => 'error',
        'count' => null,
        'oldestAgeSeconds' => null,
        'collectedAtUtc' => $nowUtc,
        'error' => $safeErr,
    ]);
    exit(1);
}

$count = 0;
$oldestArrival = null;
foreach (preg_split('/\R+/', trim($stdout)) ?: [] as $line) {
    $line = trim($line);
    if ($line === '') {
        continue;
    }
    $obj = json_decode($line, true);
    if (!is_array($obj)) {
        continue;
    }
    $count++;
    if (isset($obj['arrival_time']) && is_numeric($obj['arrival_time'])) {
        $ts = (int) $obj['arrival_time'];
        if ($oldestArrival === null || $ts < $oldestArrival) {
            $oldestArrival = $ts;
        }
    }
}

$age = $oldestArrival !== null ? max(0, time() - $oldestArrival) : null;
$okWrite = $writeAtomically($outputPath, [
    'status' => $count > 0 ? 'queued' : 'empty',
    'count' => $count,
    'oldestAgeSeconds' => $age,
    'collectedAtUtc' => $nowUtc,
    'error' => null,
]);
if (!$okWrite) {
    fwrite(STDERR, sprintf("Failed writing queue probe output to \"%s\".\n", $outputPath));
    exit(1);
}

exit(0);
