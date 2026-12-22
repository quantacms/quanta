<?php
/**
 * A path in shared memory that leaves the data root is not used.
 *
 * Whoever runs as the site's user can write to the segment, and what a process
 * reads there it joins to the root and then renames, writes to or deletes.
 */
require __DIR__ . '/_harness.php';

if (!qdb_daemon_mode()) {
    echo "PASSED - 0 ok, 0 failed (daemon-mode only)\n";
    exit(0);
}

$root = fresh_env();
seed_node($root, 'home', ['title' => 'Home']);
seed_node($root, 'home/child', ['title' => 'Child']);
QuantaDb::reindex();

$outside = $GLOBALS['__qdb_base'] . '-outside';
mkdir("$outside/dir", 0755, true);
file_put_contents("$outside/dir/data.json", '{"title":"Outside"}');
register_shutdown_function(function () use ($outside) {
    exec('rm -rf ' . escapeshellarg($outside));
});

/** One request to the daemon, as any process of this user can send. */
function daemon_request(array $msg): array
{
    $s = stream_socket_client('unix://' . ini_get('quanta_db.socket_path'), $no, $err, 5);
    $body = json_encode($msg);
    fwrite($s, pack('V', strlen($body)) . $body);
    $len = unpack('V', stream_get_contents($s, 4))[1];
    return json_decode(stream_get_contents($s, $len), true);
}

foreach (['absolute' => "$outside/dir", 'dots' => '../' . basename($outside) . '/dir'] as $kind => $rel) {
    daemon_request(['op' => 'upsert', 'name' => 'forged', 'rel_path' => $rel]);
    eq(QuantaDb::path('forged'), null, "$kind: the name does not resolve");
    try {
        QuantaDb::delete('forged');
    } catch (QuantaDbException $e) {
    }
    ok(is_file("$outside/dir/data.json"), "$kind: a delete leaves the directory alone");
}
eq(QuantaDb::path('child'), "$root/home/child", 'a node of the tree still resolves');

finish();
