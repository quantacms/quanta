<?php

declare(strict_types=1);

use Behat\Behat\Context\Context;
use Behat\Hook\AfterScenario;
use Behat\Step\Given;
use Behat\Step\Then;
use Behat\Step\When;
use Quanta\Common\DirList;
use Quanta\Common\Environment;
use Quanta\Common\Localization;
use Quanta\Common\Node;
use Quanta\Common\NodeFactory;
use Quanta\Common\QtagFactory;
use Symfony\Component\DomCrawler\Crawler;

final class FeatureContext implements Context
{
    private Environment $env;
    private string $news;
    private string $featured;
    private string $article;
    private Node $requested;
    private Crawler $switcher;

    #[Given('an empty newsroom with News and Featured sections')]
    public function newsroom(): void
    {
        // The class map binds once per process. Give each scenario its own
        // subtree and globally unique node names, even when running a single tag.
        static $site;
        $this->env = $site ??= self::boot();
        $this->env->setData('language', Localization::LANGUAGE_NEUTRAL);
        $this->env->setData('fallback_language', Localization::LANGUAGE_NEUTRAL);
        $id = bin2hex(random_bytes(6));
        $this->news = "news-$id";
        $this->featured = "featured-$id";
        $this->article = "story-$id";
        $db = $this->env->dir['db'];
        seed($db, $this->news, ['title' => 'News']);
        seed($db, $this->featured, ['title' => 'Featured']);
    }

    private static function boot(): Environment
    {
        $root = dirname(__DIR__, 4);
        $previous = getenv('QUANTA_ROOT');
        $mode = getenv('QDB_MODE');
        $reporting = error_reporting();
        try {
            // Reuse the QDB test site's real module loader and shutdown cleanup.
            require_once $root . '/qdb/tests/quanta/_bootstrap.php';
            putenv("QUANTA_ROOT=$root");
            // A shell configured for QDB's daemon suite must not start a service here.
            putenv('QDB_MODE');
            [$env] = quanta_env('behat-' . bin2hex(random_bytes(12)));
            foreach (['en' => 'English', 'fr' => 'Français', 'it' => 'Italiano'] as $code => $title) {
                seed($env->dir['db'], "_languages/$code", [
                    'title' => $title,
                    'status' => Node::NODE_STATUS_PUBLISHED,
                    'permissions' => ['node_view' => 'anonymous'],
                ]);
            }
            return $env;
        } finally {
            putenv($previous === false ? 'QUANTA_ROOT' : "QUANTA_ROOT=$previous");
            putenv($mode === false ? 'QDB_MODE' : "QDB_MODE=$mode");
            error_reporting($reporting);
        }
    }

    #[AfterScenario('@cms')]
    public function cleanUp(): void
    {
        if (isset($this->featured, $this->news)) {
            $db = $this->env->dir['db'];
            rrmdir("$db/$this->featured");
            rrmdir("$db/$this->news");
            $this->env->setData('cached', []);
            $this->env->nodePath('', false, true);
        }
    }

    #[Given('a draft titled :title')]
    #[When('I save a draft titled :title with the body :body')]
    public function draft(string $title, string $body = ''): void
    {
        $article = new Node($this->env, $this->article, $this->news);
        $article->setTitle($title);
        $article->setBody($body);
        $article->setStatus(Node::NODE_STATUS_DRAFT);
        $this->save($article);
    }

    #[Given('a published article titled :title')]
    public function publishedArticle(string $title): void
    {
        $this->draft($title);
        $this->publish();
    }

    #[When('I publish the article')]
    public function publish(): void
    {
        $article = $this->load();
        $article->setStatus(Node::NODE_STATUS_PUBLISHED);
        $this->save($article);
    }

    #[When('I withdraw the article')]
    public function withdraw(): void
    {
        $article = $this->load();
        $article->setStatus(Node::NODE_STATUS_UNPUBLISHED);
        $this->save($article);
    }

    #[Then('/^the article should be (a draft|published|unpublished)$/')]
    public function checkStatus(string $state): void
    {
        $article = $this->load();
        $status = match ($state) {
            'a draft' => Node::NODE_STATUS_DRAFT,
            'published' => Node::NODE_STATUS_PUBLISHED,
            'unpublished' => Node::NODE_STATUS_UNPUBLISHED,
        };
        self::check($status, $article->getStatus(), 'Article status');
        self::check($state === 'published', $article->isPublished(), 'Publication flag');
    }

    #[When('I change the title to :title')]
    public function rename(string $title): void
    {
        $article = $this->load();
        $article->setTitle($title);
        $this->save($article);
    }

    #[Then('the saved title should be :title')]
    public function checkTitle(string $title): void
    {
        self::check($title, $this->load()->getTitle(), 'Original title');
    }

    #[Then('the saved body should be :body')]
    public function checkBody(string $body): void
    {
        self::check($body, $this->load()->getBody(), 'Article body');
    }

    #[Given('the article is featured')]
    public function feature(): void
    {
        NodeFactory::linkNodes($this->env, $this->article, $this->featured);
        $this->checkListing('Featured', $this->load()->getTitle());
    }

    #[When('I remove the article from Featured')]
    public function unfeature(): void
    {
        NodeFactory::unlinkNodes($this->env, $this->article, $this->featured);
    }

    #[Then('/^(News|Featured) should list only "([^"]+)"$/')]
    #[Then('/^(News|Featured) should be empty$/')]
    public function checkListing(string $section, ?string $title = null): void
    {
        $name = $section === 'News' ? $this->news : $this->featured;
        $list = new DirList($this->env, $name, null, [], 'list');
        $titles = [];
        foreach ($list->getItems() as $item) {
            $titles[] = $item->getTitle();
        }
        self::check($title === null ? [] : [$title], $titles, "$section headlines");
    }

    #[Given('/^an existing "([a-z]{2})" translation titled "([^"]+)"$/')]
    #[When('/^I save the "([a-z]{2})" translation as "([^"]+)"$/')]
    public function translate(string $language, string $title): void
    {
        // A first translation must be saved against the requested language,
        // even when the reader-facing factory would fall back to the source.
        $article = new Node($this->env, $this->article, null, $language);
        $article->setTitle($title);
        $this->save($article);
    }

    #[Then('the :language translation should be titled :title')]
    public function checkTranslation(string $language, string $title): void
    {
        $article = $this->load($language);
        self::check(true, $article->hasTranslation($language), "$language translation exists");
        self::check($title, $article->getTitle(), "$language title");
    }

    #[Given('the fallback language is :language')]
    public function fallback(string $language): void
    {
        $this->env->setData('fallback_language', $language);
    }

    #[When('a reader requests the article in :language')]
    public function request(string $language): void
    {
        $this->requested = $this->load($language);
    }

    #[Then('the reader should see the title :title')]
    public function checkReaderTitle(string $title): void
    {
        self::check($title, $this->requested->getTitle(), 'Reader title');
    }

    #[Then('the article should have no :language translation')]
    public function noTranslation(string $language): void
    {
        self::check(false, $this->requested->hasTranslation($language), "$language translation exists");
    }

    #[When('a reader opens the translation switcher on the English article')]
    public function switcher(): void
    {
        $this->env->setData('language', 'en');
        $this->env->request = ['', 'en', $this->article];
        $this->env->request_path = $this->article;
        $this->env->setContext(Node::NODE_ACTION_VIEW);
        NodeFactory::current($this->env, true);
        $html = QtagFactory::transformCodeTags($this->env, '[LANGUAGE_SWITCHER|has_translation=1]');
        $this->switcher = new Crawler($html, "https://example.test/en/$this->article/");
    }

    #[Then('the only language links should be :first and :second')]
    public function languageLinks(string $first, string $second): void
    {
        $labels = $this->switcher->filterXPath('//a[@href]')->each(fn(Crawler $a) => $a->text());
        $expected = [$first, $second];
        sort($labels);
        sort($expected);
        self::check($expected, $labels, 'Available editions');
    }

    #[Then(':label should link to this article in :language')]
    public function destination(string $label, string $language): void
    {
        $link = $this->switcher->selectLink($label)->link();
        self::check(
            "https://example.test/$language/$this->article/?update_language=$language",
            $link->getUri(),
            "$label destination"
        );
    }

    private function save(Node $article): void
    {
        $article->save();
        // Simulate a new request. NodeFactory caches mutable objects, so a
        // second lookup could otherwise return the edit even if it never saved.
        $this->env->setData('cached', []);
    }

    private function load(?string $language = null): Node
    {
        $article = NodeFactory::load($this->env, $this->article, $language);
        self::check(true, $article->exists, 'Saved article exists');
        return $article;
    }

    private static function check(mixed $expected, mixed $actual, string $label): void
    {
        if ($expected !== $actual) {
            throw new RuntimeException(sprintf(
                '%s expected %s, got %s',
                $label,
                var_export($expected, true),
                var_export($actual, true)
            ));
        }
    }
}
