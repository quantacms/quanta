<?php

// Git starts pre-push in the working tree, which can be a sites/* repository.
// __DIR__ resolves the shared hook even when .git/hooks is a symlink.
function gitOutput(string ...$args): string
{
    $command = proc_open(['git', ...$args], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    if (!$command) {
        throw new RuntimeException('Could not start Git');
    }
    $data = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($command) !== 0 || $data === false) {
        throw new RuntimeException("git $args[0] failed. Fetch the destination before retrying.");
    }
    return $data;
}

function isObjectId(string $oid): bool
{
    return (bool) preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/D', $oid);
}

function changedFiles(string $old, string $tip, string $remote): array
{
    if (trim($old, '0') !== '') {
        $paths = gitOutput('diff', '--no-ext-diff', '--no-renames', '--name-only', '-z', $old, $tip, '--');
    } else {
        // On a new ref there is no old tree. Walk only the outgoing history.
        // Keep merge resolutions without spawning Git once per commit.
        $args = ['log', '--format=', '--name-only', '-z', '--no-renames', '--root', '-m', $tip];
        if (preg_match('~^[a-zA-Z0-9_.-]+$~D', $remote)) {
            $args[] = '--not';
            $args[] = "--remotes=$remote";
        }
        $args[] = '--';
        $paths = gitOutput(...$args);
        if ($paths === '') {
            // A new ref can point at an old, already reachable commit.
            // It may introduce a broken tip even after a fix landed on main.
            $paths = gitOutput('diff-tree', '--root', '-rm', '--no-commit-id', '--name-only', '--no-renames', '-z', $tip);
        }
    }
    return array_fill_keys(preg_grep('/\.(php|inc)$/iD', explode("\0", $paths)), true);
}

function checkFile(string $project, string $path, string $oid): void
{
    $checker = "$project/vendor/bin/phpcs";
    if (!is_file($checker)) {
        throw new RuntimeException('PHP_CodeSniffer is required. Run composer install with dev dependencies in Quanta.');
    }

    // Never check out the branch or use a Git path as a temporary filename.
    $input = tmpfile();
    if (!$input) {
        throw new RuntimeException('Cannot create temporary stream');
    }
    try {
        $read = proc_open(['git', 'cat-file', 'blob', $oid], [1 => $input, 2 => STDERR], $pipes);
        if (!$read || proc_close($read) !== 0 || !rewind($input)) {
            throw new RuntimeException("Cannot read committed content of $path");
        }
        $args = [PHP_BINARY, $checker, "--standard=$project/.phpcs.xml", "--stdin-path=$path", '-'];
        $lint = proc_open($args, [0 => $input, 1 => STDOUT, 2 => STDERR], $pipes);
        if (!$lint || proc_close($lint) !== 0) {
            throw new RuntimeException("PHPCS failed on committed file: $path");
        }
    } finally {
        fclose($input);
    }
}

try {
    $checked = [];
    while (($line = fgets(STDIN)) !== false) {
        $fields = explode(' ', trim($line));
        if (count($fields) !== 4 || !isObjectId($fields[1]) || !isObjectId($fields[3])) {
            throw new RuntimeException('Invalid pre-push input');
        }
        [, $tip, , $old] = $fields;
        if (trim($tip, '0') === '') {
            continue; // Ref deletion.
        }
        $changed = changedFiles($old, $tip, $argv[1] ?? '');
        if (!$changed) {
            continue;
        }

        // Only regular files surviving at this tip count. Parse Git's NUL
        // records to preserve spaces, tabs and literal pathspec characters.
        $tree = gitOutput('ls-tree', '--full-tree', '-rz', $tip);
        foreach (explode("\0", $tree) as $record) {
            if (!preg_match('/^100[0-7]{3} blob ([a-f0-9]+)\t(.*)$/sD', $record, $match)) {
                continue;
            }
            [, $oid, $path] = $match;
            if (!isset($changed[$path]) || isset($checked[$path][$oid])) {
                continue;
            }
            checkFile(dirname(__DIR__), $path, $oid);
            $checked[$path][$oid] = true;
        }
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Quanta pre-push: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
