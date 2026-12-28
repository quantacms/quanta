<?php

namespace Quanta\Common;

interface SearchTransport
{
    /** @return array{int, array} HTTP status and decoded Elasticsearch response. */
    public function send(string $method, string $path, string $body = '', bool $bulk = false): array;
}
