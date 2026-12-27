<?php

/**
 * Opt-in integration test. Creates fresh indices on a disposable loopback
 * instance only. Never uses the application's search URL or credentials.
 */

use Quanta\Common\SearchHttp;
use Quanta\Common\SearchIndex;
use Quanta\Common\SearchTransport;

require_once __DIR__ . '/../src/modules/search/classes/SearchIndex.php';

$url = (string) getenv('QUANTA_SEARCH_TEST_URL');
if ($url === '') {
    echo "SKIP: set QUANTA_SEARCH_TEST_URL for a disposable local node.\n";
    exit(0);
}
if (!preg_match('~^http://127\.0\.0\.1:[0-9]{1,5}$~D', $url)) {
    throw new InvalidArgumentException('Expected an IPv4 loopback origin.');
}

final class TestSearchNode implements SearchTransport
{
    private SearchHttp $http;
    private array $owned = [];

    public function __construct(string $url)
    {
        $this->http = new SearchHttp($url);
    }

    public function send(string $method, string $path, string $body = '', bool $bulk = false): array
    {
        $response = $this->http->send($method, $path, $body, $bulk);
        if ($method === 'PUT' && $response[0] === 200 && preg_match('/^quanta-[0-9a-f]{64}-(initial|[0-9a-f]{32})$/D', $path)) {
            $this->owned[$path] = true;
        }
        if ($method === 'DELETE' && $response[0] === 200) {
            unset($this->owned[$path]);
        }
        return $response;
    }

    public function clean(): void
    {
        foreach (array_keys($this->owned) as $name) {
            $this->http->send('DELETE', $name);
        }
    }
}

$checks = 0;
function expectSearch($actual, $expected, string $label): void
{
    global $checks;
    if ($actual !== $expected) {
        throw new RuntimeException("Unexpected $label.");
    }
    ++$checks;
}

$site = 'test-' . bin2hex(random_bytes(16));
$node = new TestSearchNode($url);
$index = new SearchIndex($node);
$items = [
    ['name' => 'red', 'section' => 'news', 'title' => 'River', 'year' => '2025', 'author' => 'a'],
    ['name' => 'blue', 'section' => 'work', 'title' => 'River', 'year' => '2025', 'author' => 'b'],
    ['name' => 'gold', 'section' => 'news', 'title' => 'Dunes', 'year' => '2024', 'author' => 'a'],
];
$find = static fn($q = '', $filters = []) => $index->search($site, 'en', $q, $filters, 500);
try {
    expectSearch($index->rebuild($site, 'en', $items), 3, 'first rebuild');
    expectSearch($find('River'), ['blue', 'red'], 'stable ties');
    expectSearch($find('River', ['section' => ['news', 'work'], 'author' => ['b']]), ['blue'], 'OR and AND');
    expectSearch($find('', ['year' => ['2024']]), ['gold'], 'year');
    $index->rebuild($site, 'fr', [['name' => 'river-fr', 'title' => 'Rivière']]);
    $index->rebuild("$site-other", 'en', [['name' => 'other', 'title' => 'River']]);
    expectSearch($index->search($site, 'fr', 'Rivière', [], 5), ['river-fr'], 'language');
    expectSearch($index->search("$site-other", 'en', 'River', [], 5), ['other'], 'site');
    expectSearch($find(), ['blue', 'gold', 'red'], 'unchanged original scope');

    // Duplicate ids make ES reject an individual create in an HTTP 200 bulk reply.
    $rejected = false;
    try {
        $index->rebuild($site, 'en', [$items[0], $items[0]]);
    } catch (RuntimeException $error) {
        $rejected = true;
    }
    expectSearch($rejected, true, 'duplicate failure');
    expectSearch($find(), ['blue', 'gold', 'red'], 'old generation after bulk failure');

    // Interleave two cron jobs, letting a later job publish while this one
    // already has a non-empty first batch in its private generation.
    $race = static function () use ($find, $index, $site) {
        for ($i = 0; $i < 251; ++$i) {
            yield ['name' => "pending-$i"];
        }
        expectSearch($find(), ['blue', 'gold', 'red'], 'partly written generation invisible');
        $index->rebuild($site, 'en', [['name' => 'winner']]);
        expectSearch($find(), ['winner'], 'nested rebuild');
    };
    $rejected = false;
    try {
        $index->rebuild($site, 'en', $race());
    } catch (RuntimeException $error) {
        $rejected = true;
    }
    expectSearch($rejected, true, 'stale publisher refused');
    expectSearch($find(), ['winner'], 'winner still active');
    expectSearch($index->rebuild($site, 'en', []), 0, 'empty rebuild');
    expectSearch($find(), [], 'last deletion');
    echo "PASS: $checks Elasticsearch checks.\n";
} finally {
    $node->clean();
}
