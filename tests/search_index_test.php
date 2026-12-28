<?php

declare(strict_types=1);

/**
 * Offline contract checks. Run php tests/search_index_test.php without a site or Elasticsearch.
 */

use Quanta\Common\SearchHttp;
use Quanta\Common\SearchIndex;
use Quanta\Common\SearchTransport;

require_once __DIR__ . '/../src/modules/search/classes/SearchIndex.php';

final class RecordedSearchTransport implements SearchTransport
{
    public array $calls = [];
    public array $retirementAliases = [];

    public function __construct(public string $alias, private array $replies)
    {
    }

    public function send(string $method, string $path, string $body = '', bool $bulk = false): array
    {
        $this->calls[] = [$method . ' ' . $path, $body, $bulk];
        // Staged indices have a random suffix. Echo the physical name being checked.
        if ($method === 'GET' && str_ends_with($path, '/_alias') && $path !== $this->alias . '/_alias') {
            $index = substr($path, 0, -strlen('/_alias'));
            return [200, [$index => ['aliases' => $this->retirementAliases]]];
        }
        if ($method === 'DELETE') {
            return [200, ['acknowledged' => true]];
        }
        $reply = array_shift($this->replies);
        if ($reply instanceof Throwable) {
            throw $reply;
        }
        if ($reply === null) {
            throw new LogicException("Unexpected request $method $path");
        }
        return $reply;
    }

    public function routes(): array
    {
        return array_column($this->calls, 0);
    }

    public function json(int $offset): array
    {
        return json_decode($this->calls[$offset][1], true, 512, JSON_THROW_ON_ERROR);
    }
}

$checks = 0;
function verify(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) {
        throw new LogicException($message);
    }
    ++$checks;
}

function rejects(string $type, callable $call, string $label): void
{
    try {
        $call();
    } catch (Throwable $error) {
        verify($error instanceof $type, "$label threw " . $error::class . " instead of $type");
        return;
    }
    throw new LogicException("Expected $type for $label");
}

$site = 'example.test';
$lang = 'en';
$alias = 'quanta-' . hash('sha256', json_encode([$site, $lang], JSON_THROW_ON_ERROR));
$old = $alias . '-' . str_repeat('a', 32);
$owned = ['aliases' => [$alias => []]];
$lookup = [200, [$old => $owned]];
$ack = [200, ['acknowledged' => true]];
$shards = ['total' => 1, 'successful' => 1, 'failed' => 0];
$refresh = [200, ['_shards' => $shards]];
$item = ['create' => ['status' => 201, '_shards' => $shards]];
$bulk = [200, ['errors' => false, 'items' => [$item]]];
$document = [
    'name' => 'docs/übersicht', 'title' => 'Overview', 'teaser' => 'Short',
    'body' => "First\nSecond", 'section' => 'Docs', 'author' => 'Example', 'year' => '2026',
];
$rebuild = fn($http, $docs = []) => (new SearchIndex($http))->rebuild($site, $lang, $docs);

// Publish a strict projection. Input metadata must not change the action or the target index.
$http = new RecordedSearchTransport($alias, [$lookup, $ack, $bulk, $refresh, $ack]);
$input = $document + ['internal' => 'private-note', '_index' => 'other', '_id' => 'custom'];
verify($rebuild($http, [$input]) === 1, 'unexpected document count');
$next = substr($http->routes()[1], 4);
verify((bool) preg_match('/^' . $alias . '-[a-f0-9]{32}$/D', $next) && $next !== $old, 'generation name');
verify($http->routes() === [
    "GET $alias/_alias", "PUT $next", "POST $next/_bulk", "POST $next/_refresh", 'POST _aliases',
    "GET $old/_alias", "DELETE $old",
], 'must refresh before publishing and check retirement after publication');
$mapping = $http->json(1)['mappings'];
verify($mapping['dynamic'] === 'strict' && count($mapping['properties']) === 7, 'strict schema');
verify($mapping['properties']['year']['type'] === 'keyword', 'facets use exact terms');
[, $batch, $ndjson] = $http->calls[2];
$lines = explode("\n", $batch);
verify($ndjson && count($lines) === 3 && $lines[2] === '', 'one newline-terminated NDJSON pair');
verify(json_decode($lines[0], true) === ['create' => ['_id' => hash('sha256', $document['name'])]], 'action');
$indexed = json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR);
ksort($indexed);
ksort($document);
verify($indexed === $document, 'only public document fields sent');
verify($http->json(4)['actions'] === [
    ['remove' => ['index' => $old, 'alias' => $alias, 'must_exist' => true]],
    ['add' => ['index' => $next, 'alias' => $alias]],
], 'a stale builder must fail instead of adding a second alias target');

// One full batch plus one final row. The source can be a non-rewindable generator.
$stream = static function () {
    for ($i = 0; $i < 251; ++$i) {
        yield ['name' => "entry-$i"];
    }
};
$full = [200, ['errors' => false, 'items' => array_fill(0, 250, $item)]];
$http = new RecordedSearchTransport($alias, [$lookup, $ack, $full, $bulk, $refresh, $ack]);
verify($rebuild($http, $stream()) === 251, 'multi-batch count');
verify(substr_count($http->calls[2][1], "\n") === 500, '250 create/document pairs');
verify(substr_count($http->calls[3][1], "\n") === 2, 'flush one trailing pair');
verify(str_contains($http->calls[3][1], '"name":"entry-250"'), 'final row was not lost');

foreach ([
    'missing name' => [[], InvalidArgumentException::class],
    'structured input' => [['name' => 'bad', 'author' => ['private']], InvalidArgumentException::class],
    'oversize row' => [['name' => 'large', 'body' => str_repeat('x', 4 * 1024 * 1024)], RuntimeException::class],
] as $label => [$badDoc, $exception]) {
    $http = new RecordedSearchTransport($alias, [$lookup, $ack]);
    rejects($exception, fn() => $rebuild($http, [$badDoc]), $label);
    $next = substr($http->routes()[1], 4);
    verify($http->routes() === ["GET $alias/_alias", "PUT $next", "GET $next/_alias", "DELETE $next"], $label);
}

// A lost reply can mean that the swap succeeded. Never retry or delete either generation.
foreach ([
    'lost response' => new RuntimeException('connection closed'),
    'stale writer' => [409, ['error' => 'conflict']],
    'missing acknowledgement' => [200, []],
    'wrong acknowledgement type' => [200, ['acknowledged' => 'false']],
    'partial action failure' => [200, ['acknowledged' => true, 'errors' => true]],
] as $label => $reply) {
    $http = new RecordedSearchTransport($alias, [$lookup, $ack, $refresh, $reply]);
    rejects(RuntimeException::class, fn() => $rebuild($http), $label);
    $next = substr($http->routes()[1], 4);
    verify($http->routes() === ["GET $alias/_alias", "PUT $next", "POST $next/_refresh", 'POST _aliases'], $label);
}

foreach ([
    'foreign index' => ['unrelated' => $owned],
    'invalid suffix' => [$alias . '-old' => $owned],
    'multiple generations' => [$old => $owned, $alias . '-initial' => $owned],
    'shared index' => [$old => ['aliases' => [$alias => [], 'another' => []]]],
    'different binding' => [$old => ['aliases' => ['another' => []]]],
    'filtered alias' => [$old => ['aliases' => [$alias => ['filter' => ['term' => ['year' => '2026']]]]]],
] as $label => $indices) {
    $http = new RecordedSearchTransport($alias, [[200, $indices]]);
    rejects(RuntimeException::class, fn() => $rebuild($http), $label);
    verify($http->routes() === ["GET $alias/_alias"], "no write to $label");
}

$http = new RecordedSearchTransport($alias, [$lookup, $ack, $refresh, $ack]);
// This deliberately emits the cleanup warning for a generation still in use.
$http->retirementAliases = ['another' => []];
verify($rebuild($http) === 0, 'empty rebuild');
verify(array_slice($http->routes(), 4) === ["GET $old/_alias"], 'preserve an index rebound during publication');

$http = new RecordedSearchTransport($alias, [[404, []], $ack, $ack, $refresh, $ack]);
verify($rebuild($http) === 0, 'initial empty rebuild');
verify($http->routes()[1] === "PUT $alias-initial" && $http->json(1)['aliases'] === [$alias => []], 'bootstrap');
verify($http->json(4)['actions'][0]['remove']['index'] === "$alias-initial", 'replace bootstrap generation');

// Only an unpublished candidate may be cleaned up on a failed write or refresh.
$failed = ['total' => 2, 'successful' => 1, 'failed' => 1];
$none = ['total' => 1, 'successful' => 0, 'failed' => 0];
foreach ([
    'bulk error' => [[200, ['errors' => true, 'items' => [$item]]]],
    'non-array items' => [[200, ['errors' => false, 'items' => 'bad response']]],
    'missing item' => [[200, ['errors' => false, 'items' => []]]],
    'duplicate' => [[200, ['errors' => false, 'items' => [['create' => ['status' => 409]]]]]],
    'failed replica' => [[200, ['errors' => false, 'items' => [
        ['create' => ['status' => 201, '_shards' => $failed]],
    ]]]],
    'no indexed shards' => [[200, ['errors' => false, 'items' => [
        ['create' => ['status' => 201, '_shards' => $none]],
    ]]]],
    'refresh failure' => [$bulk, [200, ['_shards' => $failed]]],
    'no refreshed shards' => [$bulk, [200, ['_shards' => $none]]],
] as $label => $responses) {
    $http = new RecordedSearchTransport($alias, [$lookup, $ack, ...$responses]);
    rejects(RuntimeException::class, fn() => $rebuild($http, [$document]), $label);
    $next = substr($http->routes()[1], 4);
    $expected = ["GET $alias/_alias", "PUT $next", "POST $next/_bulk"];
    if (count($responses) === 2) {
        $expected[] = "POST $next/_refresh";
    }
    verify($http->routes() === [...$expected, "GET $next/_alias", "DELETE $next"], $label);
}

$hits = ['hits' => [['_source' => ['name' => 'docs', 'internal' => 'private-note']]]];
$reply = ['timed_out' => false, '_shards' => $shards, 'hits' => $hits];
$http = new RecordedSearchTransport($alias, [[200, $reply], [200, $reply]]);
$index = new SearchIndex($http);
$filters = ['section' => [4 => 'News', 9 => 'Docs'], 'year' => ['2026'], 'author' => []];
verify($index->search($site, $lang, 'a:b', $filters, 7) === ['docs'], 'return names only');
$request = $http->json(0);
verify($request['_source'] === ['name'] && $request['size'] === 7, 'limited source and hit count');
verify($request['query']['bool']['must'] === [['multi_match' => [
    'fields' => ['title^3', 'teaser^2', 'body'], 'query' => 'a:b',
]]], 'free text uses multi_match');
verify($request['query']['bool']['filter'] === [
    ['terms' => ['section' => ['News', 'Docs']]], ['terms' => ['year' => ['2026']]],
], 'OR within a facet, AND across facets, skip empty selections');
$index->search($site, 'fr', '  ', [], 1);
verify(!isset($http->json(1)['query']['bool']['must']), 'blank query has no text clause');
verify(
    $http->routes()[0] === "POST $alias/_search" && $http->routes()[1] !== $http->routes()[0],
    'language isolation'
);

foreach ([[['other' => ['x']], 1], [['year' => [2026]], 1], [['author' => 'a'], 1], [[], 0], [[], 501]] as [$f, $n]) {
    rejects(InvalidArgumentException::class, fn() => $index->search($site, $lang, '', $f, $n), 'filter or limit');
}
verify(count($http->calls) === 2, 'invalid request never reached the transport');
foreach ([
    [503, ['error' => 'unavailable']],
    [200, ['timed_out' => true] + $reply],
    [200, ['timed_out' => 0] + $reply],
    [200, ['_shards' => ['failed' => 0, 'successful' => '1']] + $reply],
    [200, ['_shards' => $failed] + $reply],
    [200, ['_shards' => $none] + $reply],
    [200, ['hits' => []] + $reply],
] as $response) {
    $index = new SearchIndex(new RecordedSearchTransport($alias, [$response]));
    rejects(RuntimeException::class, fn() => $index->search($site, $lang, '', [], 5), 'incomplete backend response');
}

// Construct only. No network connections or credentials are required.
foreach ([
    'https://search.example.test:9243/', 'http://localhost:9200', 'http://127.0.0.1', 'http://[::1]',
] as $origin) {
    new SearchHttp($origin);
}
foreach ([
    'http://search.example.test', 'http://localhost.example.test', 'https://user@search.example.test',
    'https://search.example.test/path', 'https://search.example.test?x', 'https://search.example.test#x',
    "https://search.example.test\r\n", 'file:///tmp/example',
] as $origin) {
    rejects(InvalidArgumentException::class, fn() => new SearchHttp($origin), 'unsafe origin');
}
rejects(
    InvalidArgumentException::class,
    fn() => new SearchHttp('https://search.example.test', "x\r\ny"),
    'invalid key'
);

echo "$checks search index checks passed.\n";
