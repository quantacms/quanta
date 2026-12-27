<?php

declare(strict_types=1);

// Git runs pre-push in the repository being pushed. The tools and rules
// belong to the Quanta checkout even when that repository is a nested site.
const ROOT = __DIR__ . '/..';

function runCommand(array $args, string $input = '', array $allowed = [0]): string
{
    $process = proc_open($args, [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException("Cannot start $args[0]");
    }
    $written = fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    if (!in_array($status, $allowed, true) || $written !== strlen($input) || $output === false) {
        throw new RuntimeException("$args[0] failed (exit $status)");
    }
    return $output;
}

function branchBase(string $remote, string $tip): string
{
    // A new branch has no old tip. Prefer a known fork point to linting
    // every file inherited from the default branch on the first push.
    foreach (['HEAD', 'master', 'main'] as $name) {
        $ref = "refs/remotes/$remote/$name";
        $oid = trim(runCommand(['git', 'rev-parse', '--quiet', '--verify', '--end-of-options', $ref], '', [0, 1]));
        if ($oid !== '') {
            $base = trim(runCommand(['git', 'merge-base', $tip, $oid], '', [0, 1]));
            if ($base !== '') {
                return $base;
            }
        }
    }
    return trim(runCommand(['git', 'hash-object', '-t', 'tree', '--stdin']));
}

function diagnostics(string $path, string $oid, bool $checkSyntax): array
{
    $phpcs = ROOT . '/vendor/bin/phpcs';
    if (!is_file($phpcs)) {
        throw new RuntimeException('Install Quanta development dependencies with composer install before pushing PHP.');
    }
    $source = runCommand(['git', 'cat-file', 'blob', $oid]);
    if ($checkSyntax) {
        token_get_all($source, TOKEN_PARSE);
    }
    if ($source === '') {
        return [];
    }
    // PHPCS matches file extensions case-sensitively, even on stdin.
    $json = runCommand([
        PHP_BINARY, $phpcs, '--standard=' . ROOT . '/.phpcs.xml', '-q', '--report=json',
        '--extensions=' . pathinfo($path, PATHINFO_EXTENSION), "--stdin-path=$path", '-',
    ], $source, [0, 1, 2, 3]);
    $report = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    if (!isset($report['totals']['errors'], $report['files'])) {
        throw new RuntimeException('Incomplete PHPCS report');
    }
    $lines = explode("\n", $source);
    $errors = [];
    foreach ($report['files'] as $file) {
        foreach ($file['messages'] as $message) {
            if ($message['type'] !== 'ERROR') {
                continue;
            }
            // Line numbers change when someone inserts a clean line above a
            // legacy error. Match its text and diagnostic, retaining duplicates.
            $key = serialize([
                $message['source'], $message['message'], $message['column'], $lines[$message['line'] - 1] ?? '',
            ]);
            $errors[] = [$key, $message];
        }
    }
    if (count($errors) !== $report['totals']['errors']) {
        throw new RuntimeException('PHPCS error count does not match its diagnostics');
    }
    return $errors;
}

function checkUpdate(string $base, string $tip, string $ref): bool
{
    $diff = runCommand([
        'git', 'diff-tree', '-r', '--no-commit-id', '--raw', '--no-abbrev', '--no-renames', '-z', $base, $tip,
    ]);
    $entries = explode("\0", $diff);
    $clean = true;
    for ($i = 0; $i < count($entries) - 1; $i += 2) {
        [$oldMode, $mode, $old, $new] = explode(' ', $entries[$i]);
        $path = $entries[$i + 1];
        if (!str_starts_with($mode, '100') || !preg_match('/\.(php|inc)$/iD', $path)) {
            continue;
        }
        if (preg_match('#(^|/)(vendor|node_modules|tests)/#', $path)) {
            continue;
        }
        try {
            $errors = diagnostics($path, $new, true);
            if (!$errors) {
                continue;
            }
            $existing = str_starts_with($oldMode, ':100') ? diagnostics($path, $old, false) : [];
            $remaining = array_count_values(array_column($existing, 0));
            foreach ($errors as [$key, $error]) {
                if (($remaining[$key] ?? 0) > 0) {
                    --$remaining[$key];
                    continue;
                }
                $clean = false;
                fprintf(STDERR, "%s %s:%d %s [%s]\n", $ref, $path, $error['line'], $error['message'], $error['source']);
            }
        } catch (Throwable $e) {
            throw new RuntimeException("$ref $path: " . $e->getMessage(), previous: $e);
        }
    }
    return $clean;
}

try {
    $clean = true;
    while (($line = fgets(STDIN)) !== false) {
        [$local, $tip, $ref, $base] = explode(' ', trim($line));
        if (trim($tip, '0') === '' || !str_starts_with($ref, 'refs/heads/')) {
            continue;
        }
        if (trim($base, '0') === '') {
            $base = branchBase($argv[1] ?? 'origin', $tip);
        }
        if (!checkUpdate($base, $tip, $ref)) {
            $clean = false;
        }
    }
    exit($clean ? 0 : 1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Cannot check pushed files: ' . $e->getMessage() . "\n");
    exit(1);
}
