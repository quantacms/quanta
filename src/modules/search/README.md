# Faceted search

A Quanta site can opt into full-text search without moving page storage into Elasticsearch. Cron builds one searchable generation per site and enabled language. Quanta loads the current page for each hit and checks anonymous visibility again before displaying links or counting filters.

## Local demonstration

Use a disposable machine, a PHP 8.5 Quanta installation with cURL, and Docker Compose. Run from the repository root. The optional development service is unauthenticated and published only on the IPv4 loopback interface. Use it only with synthetic public content and trusted local users. Run the PHP commands on the host in this example.

```sh
docker compose -p quanta-search-dev -f src/modules/search/compose.yaml up -d --wait
export QUANTA_SEARCH_URL=http://127.0.0.1:19382
./doctor example.org class-map
./doctor example.org search-index
```

Replace `example.org` with the site's actual directory name. For a single enabled language, run `./doctor example.org search-index --language=en`. The module is discovered with the other Quanta modules. Provide the environment variable to the web process too. A host shell export does not update an already-running PHP-FPM worker.

Add these Qtags to a page. Use `search_exclude: true` in the page JSON if the search page itself should be omitted.

```text
[RESULTS]
[FACETS:section]
[FACETS:year]
[FACETS:author]
```

Search for a word, choose a section, select a year, then remove the section. The year and query stay selected. For example, `?q=Ocean&filter[section][]=news&filter[year][]=2025` requires both filters. Several values of one field are alternatives. Counts for a facet omit its own selection so other choices stay visible.

- Section is the top-level page slug. Year uses the UTC timestamp. Author uses the page's author slug. Only use this module where those fields may be public.
- Results show up to 20 public pages. Each result or facet query considers up to 500 ranked candidates. Counts on larger sites are limited to that window. A query accepts 200 characters and at most 20 selections per field.
- Each candidate is checked against current page data, ancestors and permissions. Title and teaser come from Quanta. Changes to text can affect relevance until the next rebuild. Missing translations do not silently display another language. Language-neutral content can appear in multiple languages.
- With the service disabled the module makes no network calls. A failed search returns a short availability message and no facet data.

Stop the local demonstration with `docker compose -p quanta-search-dev -f src/modules/search/compose.yaml down`.

## Running a scheduled index

Adapt [crontab.example](crontab.example) for the site owner. The example runs every 15 minutes. Schedule only one writer per site and language. Set `QUANTA_SEARCH_URL` for both processes to an HTTPS origin with a trusted certificate. Only loopback HTTP is accepted for development. Where authentication is required, supply `QUANTA_SEARCH_API_KEY` using the process secret manager. The value is the encoded key without the ApiKey prefix. Give the web process a read-only key and the indexer a separate key with the ability to create, write, refresh and retire generations and manage aliases for its own namespace. Keep the cluster private and restrict access to the namespace.

The alias is `quanta-` followed by the SHA-256 of PHP's JSON encoding of the pair [canonical site directory basename, language]. Independent installations with matching directory names and languages need separate clusters or namespaces. Do not reuse these generated names for other indices or attach other aliases to them.

Only titled public content under the site's pages directory is eligible. Mark a page or parent with `"search_exclude": true` to opt out. An index stores name, plain title, teaser, body, section, year and author. Never put confidential text in these fields. Quanta does not execute body Qtags during indexing. Old generations can contain stale content until rebuilt and retired.

Each rebuild streams bulk creates into a new generation in batches of up to 250 documents or 4 MiB. A row over that limit, duplicate name, failed item, unsuccessful refresh or broken input aborts publication. A single [alias update](https://www.elastic.co/docs/manage-data/data-store/aliases) removes the expected old binding with `must_exist` and adds the new binding. A late writer cannot overwrite the winner. An empty successful rebuild removes the last stale hit.

Allow space for at least two generations. If the swap response is lost, the writer leaves both generations alone. Inspect the alias and logs after a failure. Before retiring any leftover physical index, verify that all writers have stopped, that it belongs to this site and that no alias points to it. Avoid wildcard deletion.

## Tests

```sh
php tests/search_index_test.php
php tests/search_quanta_test.php
export QUANTA_SEARCH_TEST_URL=http://127.0.0.1:19382
php tests/search_elasticsearch_test.php
php tests/search_quanta_test.php
```

The first test uses a fake transport. One intentional cleanup warning covers an index that became bound to another alias. The Quanta test uses the QDB fixture, Doctor and Qtag rendering. It supports both a test transport and a real local node. The Elasticsearch test interleaves writers, tests a rejected bulk item, verifies site and language isolation, and rebuilds an empty site. The live tests use unique test scopes on an explicit disposable loopback endpoint. They do not use the production URL or credentials.
