<?php
// php tests/search_quanta_test.php. Set QUANTA_SEARCH_TEST_URL for a local Elasticsearch instance.

use Quanta\Common\{Doctor, Localization, Node, Page, QtagFactory, SearchHttp, SearchIndex, SearchPages, SearchTransport};

putenv('QUANTA_ROOT=' . dirname(__DIR__));
putenv('QUANTA_SEARCH_URL');
putenv('QUANTA_SEARCH_API_KEY');
require dirname(__DIR__) . '/qdb/tests/quanta/_bootstrap.php';
require dirname(__DIR__) . '/src/modules/search/classes/SearchIndex.php';
[$env, $site, $db] = quanta_env();
$_SESSION['language'] = 'en';
$env->setData('language', 'en');
$env->setData('fallback_language', 'en');
$env->setData('enabled_languages', ['en', 'fr']);
$env->request = ['', 'en', 'home'];
$env->request_path = 'home';
$env->setContext(Node::NODE_ACTION_VIEW);
$env->sysdir('pages', 'pages');
$env->setData('page', new Page($env));

$public = ['status' => Node::NODE_STATUS_PUBLISHED, 'permissions' => ['node_view' => 'anonymous']];
$private = ['permissions' => ['node_view' => 'admin']];
seed($site, 'pages', $public);
seed($site, 'pages/home', ['title' => 'Home'] + $public);
seed($site, 'pages/news', $public);
seed($site, 'pages/work', $public);
$story = [
    'title' => 'Ocean &amp; Sky', 'teaser' => '<b>Blue water</b>',
    'body' => '<p>Ocean</p><script>SECRET</script>[NODE:SECRET]{TITLE:SECRET}',
    'author' => 'ida', 'timestamp' => 1735689600, 'internal' => 'SECRET',
] + $public;
$article = '<h2>Halfway across</h2><p class="intro">From the <em>sea</em>side</p>'
    . '<p>Paris<BR/>Lyon</p><ul><li>Rivers</li><li>Forests</li></ul>'
    . '<table><tr><th>Coast</th><td>Harbour</td></tr></table>';
seed($site, 'pages/news/story', ['body' => $story['body'] . $article] + $story, 'en');
seed($site, 'pages/news/story', ['title' => 'Mer Bleue'] + $public, 'fr');
seed($site, 'pages/work/map', ['title' => 'Ocean map', 'author' => 'sam'] + $story, 'en');
seed($site, 'pages/news/archive', ['title' => 'Ocean archive', 'timestamp' => 1704067200] + $story, 'en');
seed($site, 'pages/news/draft', ['status' => Node::NODE_STATUS_DRAFT, 'title' => 'SECRET']);
seed($site, 'pages/news/members', ['title' => 'SECRET'] + $private);
seed($site, 'pages/news/members/subpage', ['title' => 'SECRET'] + $public);
seed($site, 'pages/news/malformed', ['title' => 'SECRET', 'permissions' => false]);
seed($site, 'pages/news/ignored', ['title' => 'SECRET', 'search_exclude' => true] + $public);
seed($site, 'pages/news/_hidden', ['title' => 'SECRET'] + $public);
seed($site, 'pages/news/account', ['title' => 'SECRET', 'password' => 'SECRET'] + $public);
seed($db, '_users/privateuser', ['title' => 'SECRET'] + $public);

$render = static function (string $markup, array $input = []) use ($env): string {
    $env->setData('cached', []);
    $env->query_params = $input;
    return QtagFactory::transformCodeTags($env, $markup);
};

eq($render('[RESULTS][FACETS:year]'), '', 'Search is inert without configuration');
$en = new SearchPages($env, 'en');
eq($en->site(), basename($site), 'Site identity comes from the booted site');
$documents = array_column(iterator_to_array($en->documents()), null, 'name');
ksort($documents);
eq(array_keys($documents), ['archive', 'home', 'map', 'story'], 'Private, hidden, account, inherited and draft content excluded');
eq($documents['story'] ?? [], [
    'name' => 'story', 'title' => 'Ocean & Sky', 'teaser' => 'Blue water',
    'body' => 'Ocean Halfway across From the seaside Paris Lyon Rivers Forests Coast Harbour',
    'section' => 'news', 'author' => 'ida', 'year' => '2025',
], 'Public fields only, markup and Qtags stripped');
eq($en->lookup('../privateuser'), null, 'Reject non-slug and out-of-tree hits');
eq($en->lookup('privateuser'), null, 'Never display database records');
$fr = new SearchPages($env, 'fr');
eq($fr->lookup('story')['title'] ?? null, 'Mer Bleue', 'Exact translation');
eq($fr->lookup('archive'), null, 'No fallback into another language');

/**
 * Default to an offline transport. With a test URL exercise the same command
 * and Qtags against the real service, recording only our own created indices.
 */
final class SearchFixture implements SearchTransport
{
    private array $indices = [];
    private array $docs = [];
    public int $queries = 0;
    public bool $offline = false;

    public function __construct(private ?SearchHttp $http)
    {
    }

    public function send(string $method, string $path, string $body = '', bool $bulk = false): array
    {
        if ($this->offline) {
            throw new RuntimeException('SECRET');
        }
        $resource = explode('/', $path)[0];
        if (str_ends_with($path, '/_search')) {
            ++$this->queries;
        }
        if ($this->http) {
            $reply = $this->http->send($method, $path, $body, $bulk);
            if ($reply[0] === 200 && $method === 'PUT' && $reply[1]['acknowledged'] === true) {
                $this->indices[$path] = true;
            }
            if ($reply[0] === 200 && $method === 'DELETE') {
                unset($this->indices[$path]);
            }
            return $reply;
        }

        if ($method === 'GET') {
            return strlen($resource) > 71 ? [200, [$resource => ['aliases' => []]]] : [404, []];
        }
        if ($bulk) {
            $alias = substr($resource, 0, -33);
            $items = [];
            foreach (array_chunk(explode("\n", trim($body)), 2) as [$action, $record]) {
                $this->docs[$alias][] = json_decode($record, true);
                $items[] = ['create' => ['status' => 201, '_shards' => ['failed' => 0, 'successful' => 1]]];
            }
            return [200, ['errors' => false, 'items' => $items]];
        }
        $shards = ['failed' => 0, 'successful' => 1];
        if (str_ends_with($path, '/_search')) {
            // Return all candidates, including stale and out-of-scope names.
            // The presentation layer still has to apply every filter locally.
            $hits = array_map(fn($doc) => ['_source' => $doc], $this->docs[$resource] ?? []);
            foreach (['privateuser', '../story', 'draft', 'story', 'nonexistent'] as $name) {
                $hits[] = ['_source' => ['name' => $name, 'title' => 'SECRET']];
            }
            return [200, ['timed_out' => false, '_shards' => $shards, 'hits' => ['hits' => $hits]]];
        }
        return [200, ['acknowledged' => true, '_shards' => $shards]];
    }

    public function cleanup(): void
    {
        foreach (array_keys($this->indices) as $index) {
            if (preg_match('/^quanta-[0-9a-f]{64}-(initial|[0-9a-f]{32})$/D', $index)) {
                $this->http->send('DELETE', $index);
            }
        }
    }
}

$url = getenv('QUANTA_SEARCH_TEST_URL');
if ($url && !preg_match('~^http://127\.0\.0\.1:[0-9]{1,5}$~D', $url)) {
    throw new RuntimeException('Use a disposable loopback Elasticsearch server.');
}
$fixture = new SearchFixture($url ? new SearchHttp($url) : null);
register_shutdown_function([$fixture, 'cleanup']);
$index = new SearchIndex($fixture);
$env->setData('search_index', $index);
for ($i = 0; $i < 22; ++$i) {
    seed($site, "pages/zextra/zitem$i", ['title' => "Extra $i"] + $public, 'en');
}
$doctor = new Doctor($env, 'search-index');
$doctor->cure();
$env->setData('doctor', null);
$all = $render('[RESULTS]');
eq(substr_count($all, '<li>'), 20, 'Bound the result list');
ok(str_contains($all, 'first 500 matches'), 'Disclose the candidate cap');
if ($url) {
    // Only the real analyzer tokenizes the body. The offline fixture returns every candidate.
    foreach (['across', 'From', 'seaside', 'Paris', 'Lyon', 'Rivers', 'Forests', 'Coast', 'Harbour'] as $word) {
        $html = $render('[RESULTS]', ['q' => $word]);
        ok(str_contains($html, 'href="/en/story/"'), "Search the article body for $word");
    }
    ok(!str_contains($render('[RESULTS]', ['q' => 'acrossFrom']), '/en/story/'), 'No joined heading and paragraph');
}

$input = ['q' => 'Ocean', 'filter' => ['section' => ['news'], 'year' => ['2025']]];
$html = $render('[RESULTS]', $input);
ok(str_contains($html, 'href="/en/story/">Ocean &amp; Sky</a><p>Blue water</p>'), 'Current page title, link and teaser');
ok(!str_contains($html, '/archive/') && !str_contains($html, '/map/') && !str_contains($html, 'SECRET'),
    'Intersect filters and reject stale hits');
ok(str_contains($html, 'name="filter[section][]" value="news"') && str_contains($html, 'name="q"'),
    'Search form preserves selected filters');
$sections = $render('[FACETS:section]', $input);
ok(str_contains($sections, 'Remove news (1)') && str_contains($sections, 'work (1)'),
    'Counts include alternatives in the selected facet');
preg_match_all('/href="\?([^"]+)"/', $sections, $links);
$queries = [];
foreach ($links[1] as $link) {
    parse_str(html_entity_decode($link), $params);
    $queries[] = $params;
}
eq($queries[0] ?? null, ['q' => 'Ocean', 'filter' => ['year' => ['2025']]], 'Removal preserves query and other fields');
$input['filter']['section'][] = 'work';
eq($queries[1] ?? null, $input, 'Adding an alternative leaves previous selections intact');
eq(substr_count($render('[RESULTS]', $input), '<li>'), 2, 'OR within a facet, AND across facets');
ok(str_contains($render('[FACETS:year]', $input), '2024 (1)'), 'Year counts ignore own selection');
ok(str_contains($render('[FACETS:author]', $input), 'ida (1)'), 'Author facet uses public slugs');
$env->setData('language', 'fr');
$html = $render('[RESULTS]');
ok(str_contains($html, '/fr/story/">Mer Bleue') && !str_contains($html, '/archive/'), 'French alias and language links');
$env->setData('language', 'en');
$env->setData('language_negotiation', Localization::LANGUAGE_NEGOTIATION_SESSION);
ok(str_contains($render('[RESULTS]', $input), 'href="/story/"'), 'Session negotiation omits language prefix');
$env->setData('language_negotiation', Localization::LANGUAGE_NEGOTIATION_PREFIX);

$before = $fixture->queries;
$render('[FACETS:year][FACETS:section][RESULTS]');
eq($fixture->queries - $before, 1, 'Identical candidate requests share one request-scoped lookup');
$before = $fixture->queries;
eq($render('[FACETS:password]'), '', 'No arbitrary facet fields');
foreach ([['q' => ['bad']], ['q' => str_repeat('a', 201)], ['filter' => ['year' => [['2025']]]],
    ['filter' => ['title' => ['Ocean']]], ['filter' => ['year' => ['<b>']]]] as $bad) {
    ok(str_contains($render('[RESULTS]', $bad), 'Invalid'), 'Reject malformed input before querying');
}
eq($fixture->queries, $before, 'No HTTP calls for invalid requests');
$html = $render('[RESULTS]', ['q' => '"><b>[TITLE:home]{TITLE:home}']);
ok(str_contains($html, '&quot;&gt;&lt;b&gt;&#91;TITLE:home&#93;&#123;TITLE:home&#125;'), 'HTML and nested Qtag injection escaped');

seed($site, 'pages/news/story', ['title' => 'Updated'] + $story, 'en');
ok(str_contains($render('[RESULTS]', $input), 'Updated'), 'Show current text while the index is stale');
file_put_contents("$site/pages/work/map/data_en.json", '{');
$aborted = false;
try {
    $index->rebuild($en->site(), 'en', $en->documents());
} catch (JsonException $error) {
    $aborted = true;
}
ok($aborted, 'Malformed source aborts the replacement generation');
seed($site, 'pages/work/map', ['title' => 'Ocean map', 'author' => 'sam'] + $story, 'en');
ok(str_contains($render('[RESULTS]', $input), 'Updated'), 'Last good generation remains readable after a source failure');
seed($site, 'pages/news/story', $private + $story, 'en');
seed($site, 'pages/news/archive', ['status' => Node::NODE_STATUS_UNPUBLISHED] + $story, 'en');
unlink("$site/pages/work/map/data_en.json");
$html = $render('[RESULTS][FACETS:section]');
ok(!str_contains($html, 'Updated') && !str_contains($html, '/archive/') && !str_contains($html, '/map/'),
    'A permission change, withdrawal and deletion hide stale links');
ok(!str_contains($html, 'news (') && !str_contains($html, 'work ('), 'Hidden hits do not leak through facet counts');
$fixture->offline = true;
$html = $render('[RESULTS][FACETS:year]');
ok(str_contains($html, 'temporarily unavailable') && !str_contains($html, 'SECRET'), 'An outage does not expose transport details');
finish();
