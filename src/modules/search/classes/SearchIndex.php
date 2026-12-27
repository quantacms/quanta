<?php

namespace Quanta\Common;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/SearchHttp.php';

final class SearchIndex
{
    private const FACETS = ['section', 'year', 'author'];
    private const FIELDS = ['name', 'title', 'teaser', 'body', 'section', 'year', 'author'];

    public function __construct(private SearchTransport $http)
    {
    }

    public static function fromEnvironment(Environment $env): ?self
    {
        $url = getenv('QUANTA_SEARCH_URL');
        if (!$url) {
            return null;
        }
        return new self(new SearchHttp($url, (string) getenv('QUANTA_SEARCH_API_KEY')));
    }

    private function alias(string $site, string $language): string
    {
        if ($site === '' || $language === '') {
            throw new InvalidArgumentException('Search needs a site and language.');
        }
        return 'quanta-' . hash('sha256', json_encode([$site, $language], JSON_THROW_ON_ERROR));
    }

    private function request(string $method, string $path, array $payload = []): array
    {
        $body = $payload ? json_encode($payload, JSON_THROW_ON_ERROR) : '';
        [$status, $data] = $this->http->send($method, $path, $body);
        if ($status !== 200 || isset($data['error'])) {
            throw new RuntimeException("Elasticsearch returned HTTP $status.");
        }
        return $data;
    }

    private function mappings(): array
    {
        $properties = [];
        foreach (self::FIELDS as $field) {
            $properties[$field] = ['type' => in_array($field, ['title', 'teaser', 'body'], true) ? 'text' : 'keyword'];
        }
        return ['dynamic' => 'strict', 'properties' => $properties];
    }

    private function current(string $alias): string
    {
        // Resolve the alias in the index position so additional aliases are visible.
        [$status, $indices] = $this->http->send('GET', $alias . '/_alias');
        if ($status === 404) {
            // Reserve a deterministic empty first generation. Concurrent first
            // builders cannot publish two different indices under the same alias.
            $result = $this->request('PUT', $alias . '-initial', [
                'mappings' => $this->mappings(),
                'aliases' => [$alias => (object) []],
            ]);
            if (($result['acknowledged'] ?? false) !== true) {
                throw new RuntimeException('Initial search generation was not acknowledged.');
            }
            return $alias . '-initial';
        }
        $name = array_key_first($indices);
        if (
            $status !== 200 || count($indices) !== 1 || !is_string($name)
            || !preg_match('/^' . $alias . '-(?:initial|[a-f0-9]{32})$/D', $name)
            || ($indices[$name]['aliases'] ?? null) !== [$alias => []]
        ) {
            throw new RuntimeException('Unexpected search alias binding.');
        }
        return $name;
    }

    private static function shardsSucceeded(array $result): bool
    {
        $success = $result['_shards']['successful'] ?? null;
        return is_int($success) && $success > 0 && ($result['_shards']['failed'] ?? null) === 0;
    }

    private function flush(string $index, string $batch, int $expected): void
    {
        [$status, $reply] = $this->http->send('POST', $index . '/_bulk', $batch, true);
        if (
            $status !== 200 || ($reply['errors'] ?? true) !== false
            || !is_array($reply['items'] ?? null) || count($reply['items']) !== $expected
        ) {
            throw new RuntimeException('Search bulk indexing failed.');
        }
        foreach ($reply['items'] as $item) {
            if (
                ($item['create']['status'] ?? null) !== 201
                || !self::shardsSucceeded($item['create'])
            ) {
                throw new RuntimeException('Elasticsearch rejected a document.');
            }
        }
    }

    private function write(string $index, iterable $documents): int
    {
        $count = $pending = 0;
        $batch = '';
        foreach ($documents as $source) {
            $doc = [];
            foreach (self::FIELDS as $field) {
                $value = $source[$field] ?? '';
                if (!is_string($value) || ($field === 'name' && $value === '')) {
                    throw new InvalidArgumentException('Invalid search document field.');
                }
                $doc[$field] = $value;
            }
            $row = json_encode(['create' => ['_id' => hash('sha256', $doc['name'])]], JSON_THROW_ON_ERROR)
                . "\n" . json_encode($doc, JSON_THROW_ON_ERROR) . "\n";
            if (strlen($row) > 4 * 1024 * 1024) {
                throw new RuntimeException('Search document exceeds the bulk limit.');
            }
            if ($pending && ($pending === 250 || strlen($batch) + strlen($row) > 4 * 1024 * 1024)) {
                $this->flush($index, $batch, $pending);
                $batch = '';
                $pending = 0;
            }
            $batch .= $row;
            ++$pending;
            ++$count;
        }
        if ($pending) {
            $this->flush($index, $batch, $pending);
        }
        return $count;
    }

    private function retire(string $name): void
    {
        try {
            $bindings = $this->request('GET', $name . '/_alias');
            if ($bindings !== [$name => ['aliases' => []]]) {
                throw new RuntimeException('An index still in use must not be retired.');
            }
            $this->request('DELETE', $name);
        } catch (Throwable $error) {
            error_log('Quanta search could not remove unused generation ' . $name);
        }
    }

    public function rebuild(string $site, string $language, iterable $documents): int
    {
        $alias = $this->alias($site, $language);
        $previous = $this->current($alias);
        $next = $alias . '-' . bin2hex(random_bytes(16));
        $created = $this->request('PUT', $next, ['mappings' => $this->mappings()]);
        if (($created['acknowledged'] ?? false) !== true) {
            throw new RuntimeException('Search generation creation was not acknowledged.');
        }
        try {
            $count = $this->write($next, $documents);
            $refresh = $this->request('POST', $next . '/_refresh');
            if (!self::shardsSucceeded($refresh)) {
                throw new RuntimeException('Search refresh failed.');
            }
        } catch (Throwable $error) {
            $this->retire($next);
            throw $error;
        }

        // Treat a lost response as an uncertain commit. Deleting either
        // generation here could remove the live index. Never guess or retry.
        $swap = $this->request('POST', '_aliases', [
            'actions' => [
                ['remove' => ['index' => $previous, 'alias' => $alias, 'must_exist' => true]],
                ['add' => ['index' => $next, 'alias' => $alias]],
            ],
        ]);
        if (($swap['acknowledged'] ?? false) !== true || ($swap['errors'] ?? false) !== false) {
            throw new RuntimeException('Search generation change was not acknowledged.');
        }
        $this->retire($previous);
        return $count;
    }

    public function search(string $site, string $language, string $query, array $filters, int $limit): array
    {
        if ($limit < 1 || $limit > 500) {
            throw new InvalidArgumentException('Invalid result limit.');
        }
        $bool = ['filter' => []];
        if (trim($query) !== '') {
            $bool['must'] = [['multi_match' => [
                'fields' => ['title^3', 'teaser^2', 'body'],
                'query' => $query,
            ]]];
        }
        foreach ($filters as $field => $values) {
            if (!in_array($field, self::FACETS, true) || !is_array($values)) {
                throw new InvalidArgumentException('Invalid search facet.');
            }
            if ($values) {
                foreach ($values as $value) {
                    if (!is_string($value)) {
                        throw new InvalidArgumentException('Invalid facet value.');
                    }
                }
                $bool['filter'][] = ['terms' => [$field => array_values($values)]];
            }
        }
        $reply = $this->request('POST', $this->alias($site, $language) . '/_search', [
            '_source' => ['name'],
            'size' => $limit,
            'query' => ['bool' => $bool],
            'sort' => [['_score' => 'desc'], ['name' => 'asc']],
        ]);
        if (
            ($reply['timed_out'] ?? null) !== false || !self::shardsSucceeded($reply)
            || !is_array($reply['hits']['hits'] ?? null)
        ) {
            throw new RuntimeException('Incomplete Elasticsearch response.');
        }
        $names = [];
        foreach ($reply['hits']['hits'] as $hit) {
            $name = $hit['_source']['name'] ?? null;
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }
        return $names;
    }
}
