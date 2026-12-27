<?php
// php tests/blog_profile_test.php
use Quanta\Common\{Doctor, Environment, Localization, Node, NodeFactory, Page, Shadow, User, UserFactory};

if (!function_exists('getallheaders')) {
  function getallheaders() { return []; }
}
putenv('QUANTA_ROOT=' . dirname(__DIR__));
require dirname(__DIR__) . '/qdb/tests/quanta/_bootstrap.php';
[$env, $site, $db] = quanta_env();
if (session_status() !== PHP_SESSION_ACTIVE) {
  session_save_path($env->dir['tmp']);
  session_start();
}
$_SESSION['language'] = 'en';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh) AppleWebKit/537.36 Chrome/125.0.0.0 Safari/537.36';
seed($db, '_users/administrator', ['title' => 'Editor', 'roles' => [User::ROLE_ADMIN]]);
$env->setData('language', 'en');

$env->request = ['', 'en', 'home'];
$env->request_path = 'home';
$env->setContext(Node::NODE_ACTION_VIEW);
$env->sysdir('pages', 'pages');
$env->sysdir('system', '_system');
$env->tmpdir('thumbs', 'thumbs');
touch($env->dir['tmp'] . '/doctor_recipe.txt');
mkdir($env->dir['tmp_files'], 0755, TRUE);

// Exercise Doctor's profile selection, replacing only its shell copy with PHP.
$doctor = new class($env, 'setup', ['--profile=blog']) extends Doctor {
  public function execute($command) {
    $from = $this->env->dir['profiles'] . '/blog';
    $to = $this->env->dir['docroot'];
    eq($command, "cp -R $from/* $to", 'Doctor selects the blog directory');
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
      RecursiveIteratorIterator::SELF_FIRST);
    foreach ($entries as $entry) {
      $target = $to . substr($entry->getPathname(), strlen($from));
      if ($entry->isDir()) {
        if (!is_dir($target)) {
          mkdir($target, 0755, TRUE);
        }
      }
      else {
        copy($entry->getPathname(), $target);
      }
    }
    return [];
  }
};
Quanta\Common\localization_doctor_setup($env, ['doctor' => $doctor]);
Quanta\Common\page_doctor_setup($env, ['doctor' => $doctor]);
mkdir($env->dir['statuses'], 0755, TRUE);
Quanta\Common\workflow_doctor_setup($env, ['doctor' => $doctor]);
// A new request loads the site's modules and their language hook.
$env = new Environment(basename($site), NULL, dirname(__DIR__));
$env->load();
$env->sysdir('languages', Localization::$dir_languages);
$env->sysdir('translations', Localization::$dir_translations);
$env->sysdir('pages', 'pages');
$env->sysdir('system', '_system');
$env->tmpdir('thumbs', 'thumbs');
// On first boot the class map still predates the profile's site module.
$env->hook('load_includes');
$styles = [];
foreach ($env->getIncludes() as $file) {
  if ($file['type'] === 'css') {
    $styles[] = file_get_contents($file['path']);
  }
}
file_put_contents($env->dir['tmp_files'] . '/css.min.css', implode("\n", $styles));
$render = function ($name, $lang = 'en') use ($env) {
  $_SESSION['language'] = $lang;
  $env->setData('language', $lang);
  $env->request = ['', $lang, $name];
  $env->request_path = $name;
  $env->setData('cached', []);
  $env->setData('shadow', NULL);
  $env->setContext(Node::NODE_ACTION_VIEW);
  NodeFactory::current($env, TRUE);
  $page = new Page($env);
  $env->setData('page', $page);
  $page->loadIncludes();
  $page->buildHTML();
  return $page->render();
};
eq(Localization::getFallbackLanguage($env), 'en', 'the profile sets English as the default language');
foreach (['en', 'fr'] as $lang) {
  $other = $lang === 'en' ? 'fr' : 'en';
  unset($_SESSION['language']);
  $env->setData('language', NULL);
  $env->request = ['', $lang, 'river'];
  $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $other;
  Quanta\Common\localization_boot($env, []);
  Quanta\Common\tram_boot($env, []);
  eq(Localization::getLanguage($env), $lang, 'the shared URL takes precedence over the browser language');
  ok(Localization::hasEnabledLanguage($env, $lang), "$lang is enabled");
  $pages = [];
  foreach (['home', 'blog', 'about', 'river', 'canal', 'bakery'] as $name) {
    $html = $pages[$name] = $render($name, $lang);
    ok(str_contains($html, '<html lang="' . $lang . '"') &&
      str_contains($html, 'href="/' . $other . '/' . $name . '/?update_language=' . $other . '"') &&
      !str_contains($html, '[TRAM_'), "$lang/$name links to the other edition of this page");
  }
  ok(str_contains($pages['home'], '<div class="desk"></div>'), 'no guest editing tools');
  ok(str_contains($pages['river'], 'src="/river/river.svg"') &&
    str_contains($pages['river'], $lang === 'fr' ? 'Au milieu du pont' : 'Halfway across'), 'local cover and translated article');
  foreach (['home', 'blog'] as $name) {
    $first = strpos($pages[$name], 'href="/' . $lang . '/river/"');
    $second = strpos($pages[$name], 'href="/' . $lang . '/bakery/"');
    $third = strpos($pages[$name], 'href="/' . $lang . '/canal/"');
    ok($first !== FALSE && $first < $second && $second < $third, "$lang/$name lists the newest story first");
  }
  ok(str_contains($pages['blog'], 'href="#m-2025-08"') && str_contains($pages['blog'], 'id="m-2025-08"') &&
    str_contains($pages['blog'], $lang === 'fr' ? 'août 2025' : 'August 2025'), 'months are localized and linkable');
}

$open = function ($name, $lang) use ($env, $render) {
  $render($name, $lang);
  $env->setContext(Node::NODE_ACTION_EDIT);
  $env->setData('cached', []);
  NodeFactory::current($env, TRUE);
  $shadow = new Shadow($env, [
    'node' => $name, 'language' => $lang, 'widget' => 'tabs', 'context' => Node::NODE_ACTION_EDIT,
    'components' => ['node_edit', 'tram_date', 'file_form', 'node_status', 'node_form'],
  ]);
  $env->setData('shadow', $shadow);
  $env->setData('page', $shadow);
  $shadow->loadComponents();
  return $shadow;
};
ok(!$open('river', 'en')->getTabs(), 'guest cannot open the editor');
seed($db, '_users/blogadmin', ['title' => 'Editor', 'roles' => [User::ROLE_ADMIN]]);
$_SESSION['user'] = serialize(new User($env, 'blogadmin'));
$admin = UserFactory::current($env, TRUE);
ok($admin->hasRole(User::ROLE_ADMIN), 'test editor has the admin role');
$html = $render('river', 'fr');
ok(str_contains($html, '>New post</a>') && str_contains($html, '>Edit page</a>') &&
  str_contains($html, '>Edit English</a>') && str_contains($html, 'data-language="en"'), 'editor can choose the edition');
$shadow = $open('river', 'fr');
ob_start();
$form = $shadow->render();
ob_end_clean();
ok(str_contains($form, 'Le dernier tram sur le fleuve') &&
  str_contains($form, 'id="edit_date" type="date" value="2025-10-28"') &&
  str_contains($form, 'id="edit-save"') && str_contains($form, 'name="edit-status"'), 'the French editor has content, status and save');
$save = function ($name, $lang, $values, $action = Node::NODE_ACTION_EDIT) use ($env) {
  $env->setData('language', $lang);
  $env->setData('cached', []);
  $env->setData('shadow', NULL);
  $values += ['edit-path' => $name, 'language' => $lang, 'without_redirect' => '1'];
  $form = [];
  foreach ($values as $key => $value) {
    $form[$key] = (object) ['type' => 'hidden', 'required' => FALSE, 'value' => [$value]];
  }
  $response = json_decode(NodeFactory::requestAction($env, $action, $form));
  $title = $name === '' ? $values['edit-title'] : $name;
  eq($response->close ?? FALSE, TRUE, "$lang/$title saves");
};
$save('river', 'fr', ['edit-title' => 'La traversée', 'edit-content' => '<p>Les deux rives.</p>']);
ok(str_contains($render('home', 'fr'), 'La traversée') && str_contains($render('river', 'fr'), 'Les deux rives.'), 'published edits reach the French front page and article');
ok(str_contains($render('home'), 'The last tram over the river') && str_contains($render('river'), 'Halfway across'), 'English original is untouched');
$save('', 'en', [
  'edit-father' => 'blog', 'edit-title' => 'Red umbrella', 'edit-content' => '<p>A rainy morning.</p>',
  'edit-status' => Node::NODE_STATUS_DRAFT,
], Node::NODE_ACTION_ADD);
$archive = $render('blog');
ok(str_contains($archive, 'Unpublished stories') && str_contains($archive, 'Red umbrella') &&
  !str_contains($render('home'), 'Red umbrella'), 'editor can reopen the draft outside the published list');
$save('red-umbrella', 'en', ['edit-status' => Node::NODE_STATUS_PUBLISHED]);
$home = $render('home');
ok(str_contains($home, 'class="lead text-only"') && str_contains($home, 'href="/en/red-umbrella/"'), 'a post with no artwork can lead the front page');
ok(!str_contains($render('blog', 'fr'), 'Red umbrella'), 'an untranslated story is not listed through fallback');
$article = $render('red-umbrella');
ok(str_contains($article, 'A rainy morning.') && !str_contains($article, 'hreflang=') &&
  str_contains($article, '>Edit French</a>'), 'a new article inherits its template and only offers translation to editors');
$save('red-umbrella', 'fr', [
  'edit-title' => 'Un parapluie rouge', 'edit-content' => '<p>Un matin pluvieux.</p>',
  'edit-status' => Node::NODE_STATUS_DRAFT,
]);
ok(!str_contains($render('red-umbrella'), 'hreflang='), 'a translation draft has no public link');
$save('red-umbrella', 'fr', ['edit-status' => Node::NODE_STATUS_PUBLISHED]);
ok(str_contains($render('red-umbrella'), 'hreflang="fr"') &&
  str_contains($render('blog', 'fr'), 'Un parapluie rouge'), 'publishing the translation enables both routes');
$save('red-umbrella', 'fr', ['edit-date' => '2025-01-10', 'edit-time' => '12:15']);
ok(str_contains($render('blog', 'fr'), 'id="m-2025-01"') && !str_contains($render('blog'), 'id="m-2025-01"'),
  'date edits move just the translated article into another month');
$save('red-umbrella', 'fr', ['edit-status' => Node::NODE_STATUS_UNPUBLISHED]);

// Stage a local PNG in Quanta's per-session directory, as the upload widget does.
$render('blog', 'fr');
$directory = NodeFactory::buildEmptyNode($env, 'blog', 'fr')->getTmpFilesDir();
$stage = $env->dir['tmp_files'] . '/' . $directory;
mkdir($stage, 0755, TRUE);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
file_put_contents("$stage/pluie.png", $png);
$warnings = [];
set_error_handler(function ($level, $message) use (&$warnings) {
  if ($level & error_reporting()) {
    $warnings[] = $message;
  }
  return TRUE;
}, E_WARNING);
$save('', 'fr', [
  'edit-father' => 'blog', 'edit-title' => 'La pluie', 'edit-content' => '<p>Une rue.</p>',
  'edit-status' => Node::NODE_STATUS_PUBLISHED, 'tmp_files_dir' => $directory,
  'uploaded_file-files-pluie.png' => 'pluie.png',
], Node::NODE_ACTION_ADD);
restore_error_handler();
eq($warnings, [], 'first upload on a new post emits no warning into the AJAX response');
ok(str_contains($render('home', 'fr'), 'src="/la-pluie/pluie.png"') &&
  str_contains($render('la-pluie', 'fr'), 'src="/la-pluie/pluie.png"'), 'first upload is a working front page and article cover');
ok(!str_contains($render('blog'), 'La pluie'), 'a French original can stand alone');
unset($_SESSION['user']);
UserFactory::current($env, TRUE);
ok(!str_contains($render('red-umbrella'), 'hreflang=') && !str_contains($render('blog', 'fr'), 'Un parapluie rouge') &&
  str_contains($render('home'), 'Red umbrella'), 'withdrawing one edition leaves the other online');

ok(NodeFactory::load($env, 'red-umbrella', 'fr')->isForbidden(), 'a direct unpublished article request is forbidden to guests');
$private = ['status' => Node::NODE_STATUS_PUBLISHED, 'timestamp' => time() + 100, 'title' => 'Private notes',
  'permissions' => ['node_view' => 'admin']];
seed("$site/pages/blog", 'restricted', $private, 'fr');
seed("$site/pages/blog", 'restricted', ['permissions' => ['node_view' => 'anonymous'], 'title' => 'Public notes'] + $private, 'en');
ok(!str_contains($render('restricted'), 'hreflang=') && !str_contains($render('home', 'fr'), 'Private notes') &&
  !str_contains($render('blog', 'fr'), 'Private notes'), 'a public original cannot expose a private translation');
foreach (['a', 'b'] as $key => $name) {
  seed("$site/pages/blog", "late-$name", ['title' => "Late $name", 'status' => Node::NODE_STATUS_PUBLISHED,
    'timestamp' => strtotime("2025-10-1$key UTC")], 'en');
}
ok(!str_contains($render('home'), '/en/canal/') && str_contains($render('blog'), '/en/canal/'),
  'older posts stay available after they roll off the front page');
eq(substr_count($render('blog'), 'id="m-2025-10"'), 1, 'three stories share one month heading');
rename("$site/pages/blog/river/river.svg", "$site/pages/blog/river/removed.svg");
ok(!str_contains($render('river'), 'src="/river/river.svg"'), 'a missing cover leaves no broken image');
finish();
