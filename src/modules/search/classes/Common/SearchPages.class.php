<?php

namespace Quanta\Common;

use InvalidArgumentException;
use RuntimeException;

/**
 * One projection for both indexing and display. Elasticsearch supplies
 * candidate names only, never permissions, result markup or facet counts.
 */
final class SearchPages
{
    private string $root;
    private User $anonymous;

    public function __construct(private Environment $env, private string $language)
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,35}$/D', $language)
            || !in_array($language, Localization::getEnabledLanguages($env), true)) {
            throw new InvalidArgumentException('Select an enabled language.');
        }
        $this->root = $env->dir['docroot'] . '/pages';
        if (!is_dir($this->root) || is_link($this->root)) {
            throw new RuntimeException('Pages directory unavailable.');
        }
        $this->anonymous = new User($env, User::USER_ANONYMOUS);
    }

    public function site(): string
    {
        return basename(dirname(realpath($this->root)));
    }

    private static function slug(string $name): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,254}$/D', $name);
    }

    /** Stream the site, never following a category link or scanning users and configuration. */
    public function documents(): iterable
    {
        $tree = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            static fn($entry) => !$entry->isLink() && $entry->isDir() && self::slug($entry->getFilename())
        );
        foreach (new \RecursiveIteratorIterator($tree, \RecursiveIteratorIterator::SELF_FIRST) as $entry) {
            $document = $this->document($entry->getPathname());
            if ($document !== null) {
                yield $document;
            }
        }
    }

    public function lookup(string $name): ?array
    {
        if (!self::slug($name)) {
            return null;
        }
        $path = $this->env->nodePath($name);
        if (!$path || basename($path) !== $name || !is_dir($path)) {
            return null;
        }
        return $this->document(rtrim($path, '/'));
    }

    /**
     * NodeAccess memoizes by name and actor. Recheck the current documents
     * (including ancestors) even when an earlier check granted access.
     * A broken source document must abort a rebuild, not publish a partial site.
     */
    private function visible(string $path, string $suffix): bool
    {
        $file = "$path/data$suffix.json";
        if (is_link($file)) {
            return false;
        }
        if (!file_exists($file)) {
            return true;
        }
        $raw = is_file($file) ? file_get_contents($file) : false;
        if ($raw === false || !is_object($data = json_decode($raw, false, 512, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Cannot read page data.');
        }
        if (!empty($data->search_exclude) || isset($data->roles) || isset($data->password)
            || (property_exists($data, 'status') && $data->status !== Node::NODE_STATUS_PUBLISHED)) {
            return false;
        }
        if (!property_exists($data, 'permissions')) {
            return true;
        }
        if (!is_object($data->permissions)) {
            return false;
        }
        $action = Node::NODE_ACTION_VIEW;
        if (!property_exists($data->permissions, $action)) {
            return true;
        }
        $grant = $data->permissions->$action;
        return $grant === Node::NODE_PERMISSION_INHERIT || $grant === User::ROLE_ANONYMOUS
            || (is_array($grant) && in_array(User::ROLE_ANONYMOUS, $grant, true));
    }

    private function document(string $path): ?array
    {
        if (!str_starts_with($path, $this->root . '/')) {
            return null;
        }
        $segments = explode('/', substr($path, strlen($this->root) + 1));
        $suffix = '_' . $this->language;
        $dir = $this->root;
        foreach (array_merge([''], $segments) as $name) {
            if ($name !== '') {
                if (!self::slug($name)) {
                    return null;
                }
                $dir .= '/' . $name;
            }
            if (is_link($dir) || !$this->visible($dir, '') || !$this->visible($dir, $suffix)) {
                return null;
            }
        }
        if (!is_file("$path/data$suffix.json") && !is_file("$path/data.json")) {
            return null;
        }

        $node = NodeFactory::loadFromRealPath($this->env, $path . '/', $this->language);
        if (!$node->exists || !$node->isPublished() || $node->isForbidden()
            || !NodeAccess::check($this->env, Node::NODE_ACTION_VIEW, ['node' => $node, 'user' => $this->anonymous])) {
            return null;
        }
        $data = $node->json;
        $title = self::text($data->title ?? '');
        if ($title === '') {
            return null;
        }
        $author = $data->author ?? '';
        $timestamp = $data->timestamp ?? null;
        return [
            'name' => basename($path),
            'title' => $title,
            'teaser' => self::text($data->teaser ?? ''),
            'body' => self::text($data->body ?? ''),
            'section' => $segments[0],
            'author' => is_string($author) && self::slug($author) ? $author : '',
            'year' => is_numeric($timestamp) && $timestamp > 0 ? gmdate('Y', (int) $timestamp) : '',
        ];
    }

    /** Index plain text. Do not run content Qtags with the cron user's privileges. */
    private static function text($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = preg_replace('~<(script|style|template)\b[^>]*>.*?</\1\s*>~is', ' ', $value);
        // Separate blocks before stripping markup, but keep words such as <em>sea</em>side intact.
        $value = preg_replace(
            '~</?(?:address|article|aside|blockquote|br|caption|dd|details|div|dl|dt|fieldset|figcaption|figure'
            . '|footer|form|h[1-6]|header|hgroup|hr|legend|li|main|menu|nav|ol|p|pre|section|summary'
            . '|table|tbody|td|tfoot|th|thead|tr|ul)(?=[\s/>])~i',
            ' $0',
            (string) $value
        );
        $value = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('/\[[^\]]*\]|\{[^}]*\}/s', ' ', $value);
        return trim((string) preg_replace('/\s+/u', ' ', (string) $value));
    }
}
