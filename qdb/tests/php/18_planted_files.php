<?php
/**
 * What stands in place of a document or a lock file does not stop anybody.
 *
 * Whoever can write to the tree can put a FIFO there, and opening one waits for
 * its other end: in a worker, in the daemon, in a root process at start-up.
 */
require __DIR__ . '/_harness.php';

$root = fresh_env();
seed_node($root, 'home', ['title' => 'Home']);
seed_node($root, 'pipe', ['title' => 'Pipe']);
seed_node($root, 'device', ['title' => 'Device']);
unlink("$root/pipe/data.json");
posix_mkfifo("$root/pipe/data.json", 0644);
unlink("$root/device/data.json");
symlink('/dev/zero', "$root/device/data.json");

// Opened by the daemon as well, which would then answer nobody.
QuantaDb::reindex();
foreach (['pipe', 'device'] as $name) {
    try {
        $doc = QuantaDb::get($name);
    } catch (QuantaDbException $e) {
        $doc = null;
    }
    eq($doc, null, "$name: there is no document");
}
eq(QuantaDb::get('home')['title'], 'Home', 'the others are served');

// A lock is a file named after the node.
$outside = $GLOBALS['__qdb_base'] . '-outside';
try {
    QuantaDb::link("../../" . basename($outside), 'home');
} catch (QuantaDbException $e) {
}
ok(!file_exists("$outside.lock"), 'a link to a name with a path in it makes no file there');

finish();
