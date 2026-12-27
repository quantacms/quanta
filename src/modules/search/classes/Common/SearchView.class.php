<?php

namespace Quanta\Common;

/** Shared query, filters and live visibility checks for [RESULTS] and [FACETS:field]. */
final class SearchView
{
    private const FIELDS = ['section', 'year', 'author'];
    private const CANDIDATES = 500;
    private const RESULTS = 20;
    private const SELECTIONS = 20;

    public static function render(Environment $env, ?string $facet = null): string
    {
        if ($facet !== null && !in_array($facet, self::FIELDS, true)) {
            return '';
        }
        try {
            $index = search_index($env);
            if (!$index) {
                return '';
            }
            $input = $env->query_params ?? [];
            $query = $input['q'] ?? '';
            $filters = self::filters($input['filter'] ?? []);
            if (!is_string($query) || !preg_match('/^[^\x00-\x1F\x7F]{0,200}$/uD', $query) || $filters === null) {
                return $facet === null ? '<p role="status">Invalid search or filters.</p>' : '';
            }

            $language = Localization::getLanguage($env);
            $pages = new SearchPages($env, $language);
            // A facet must also show alternatives to the current selection.
            $applied = $filters;
            if ($facet !== null) {
                unset($applied[$facet]);
            }
            $key = json_encode([$pages->site(), $language, $query, $applied], JSON_THROW_ON_ERROR);
            $names = Cache::get($env, 'search_candidates', $key);
            if ($names === false) {
                $names = $index->search($pages->site(), $language, $query, $applied, self::CANDIDATES);
                Cache::set($env, 'search_candidates', $key, $names);
            }

            $counts = [];
            $items = '';
            $prefix = Localization::getLanguageNegotiation($env) === Localization::LANGUAGE_NEGOTIATION_PREFIX
                ? "/$language/" : '/';
            $shown = 0;
            foreach (array_unique(array_slice($names, 0, self::CANDIDATES)) as $name) {
                $doc = $pages->lookup($name);
                if (!$doc) {
                    continue;
                }
                foreach ($applied as $field => $values) {
                    if (!in_array($doc[$field], $values, true)) {
                        continue 2;
                    }
                }
                if ($facet !== null) {
                    $value = $doc[$facet];
                    if ($value !== '') {
                        $counts[$value] = ($counts[$value] ?? 0) + 1;
                    }
                    continue;
                }
                $items .= '<li><a href="' . $prefix . $name . '/">' . self::escape($doc['title']) . '</a>';
                if ($doc['teaser'] !== '') {
                    $items .= '<p>' . self::escape($doc['teaser']) . '</p>';
                }
                $items .= '</li>';
                if (++$shown === self::RESULTS) {
                    break;
                }
            }

            if ($facet !== null) {
                return self::facet($facet, $counts, $query, $filters);
            }
            return self::form($query, $filters)
                . ($items ? '<ol class="search-results">' . $items . '</ol>' : '<p role="status">No results.</p>')
                . '<small>Showing up to ' . self::RESULTS . ' public results from the first '
                . self::CANDIDATES . ' matches.</small>';
        } catch (\Throwable $error) {
            return $facet === null ? '<p role="status">Search is temporarily unavailable.</p>' : '';
        }
    }

    private static function filters($input): ?array
    {
        if (!is_array($input)) {
            return null;
        }
        $filters = [];
        foreach ($input as $field => $values) {
            if (!in_array($field, self::FIELDS, true) || !is_array($values) || !$values
                || count($values) > self::SELECTIONS || !array_is_list($values)) {
                return null;
            }
            foreach ($values as $value) {
                $pattern = $field === 'year' ? '/^[0-9]{4}$/D' : '/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,254}$/D';
                if (!is_string($value) || !preg_match($pattern, $value)) {
                    return null;
                }
            }
            $filters[$field] = array_values(array_unique($values));
        }
        return $filters;
    }

    private static function form(string $query, array $filters): string
    {
        $form = '<form method="get" role="search"><label>Search <input type="search" name="q" maxlength="200" value="'
            . self::escape($query) . '"></label>';
        foreach ($filters as $field => $values) {
            foreach ($values as $value) {
                $form .= '<input type="hidden" name="filter[' . $field . '][]" value="' . self::escape($value) . '">';
            }
        }
        return $form . '<button type="submit">Search</button></form>';
    }

    private static function facet(string $field, array $counts, string $query, array $filters): string
    {
        $selected = $filters[$field] ?? [];
        // Even a stale filter with no visible matches must be removable.
        $counts += array_fill_keys($selected, 0);
        ksort($counts, SORT_NATURAL);
        $html = '<nav aria-label="Filter by ' . $field . '"><ul>';
        foreach ($counts as $value => $count) {
            $value = (string) $value;
            $active = in_array($value, $selected, true);
            if (!$active && count($selected) === self::SELECTIONS) {
                continue;
            }
            $next = $filters;
            $next[$field] = $active ? array_values(array_diff($selected, [$value])) : [...$selected, $value];
            if (!$next[$field]) {
                unset($next[$field]);
            }
            $url = http_build_query(['q' => $query, 'filter' => $next], '', '&', PHP_QUERY_RFC3986);
            $html .= '<li><a href="?' . self::escape($url) . '"' . ($active ? ' aria-current="true">Remove ' : '>')
                . self::escape($value) . ' (' . $count . ')</a></li>';
        }
        return $html . '</ul><small>Counts cover the first ' . self::CANDIDATES . ' matches.</small></nav>';
    }

    /** Quanta rescans rendered markup for nested Qtags after HTML substitution. */
    private static function escape(string $value): string
    {
        return strtr(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            ['[' => '&#91;', ']' => '&#93;', '{' => '&#123;', '}' => '&#125;']);
    }
}
