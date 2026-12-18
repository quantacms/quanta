<?php
/**
 * Run php tests/portfolio_profile_test.php from the repository root.
 * To also inspect rendered pages, pass the directory of an anonymous HTML
 * export with index.html, en/<slug>/index.html and thumbs/ from a fresh install.
 */
use Dom\HTMLDocument;

if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}

function expectPortfolio(bool $condition, string $message): void {
  if (!$condition) {
    fwrite(STDERR, "FAIL: $message\n");
    exit(1);
  }
}

$profile = __DIR__ . '/../profiles/portfolio';
$pages = "$profile/pages";
$sections = ['home', 'work', 'about', 'services', 'partners', 'blog', 'contact'];
$metadata = json_decode(file_get_contents("$profile/_profile_info/data.json"), TRUE, flags: JSON_THROW_ON_ERROR);
expectPortfolio($metadata['title'] === 'Portfolio' && !empty($metadata['teaser']), 'Doctor profile');
$nodes = [];
$groups = [];
foreach ([$pages, "$pages/work", "$pages/blog"] as $parent) {
  foreach (glob("$parent/*/data_en.json") as $file) {
    $slug = basename(dirname($file));
    expectPortfolio(!isset($nodes[$slug]), "Duplicate node name: $slug");
    $node = json_decode(file_get_contents($file), TRUE, flags: JSON_THROW_ON_ERROR);
    expectPortfolio(!empty($node['title']) && $node['status'] === 'node-status-published', "$slug content");
    $role = $slug === 'appearance' ? 'admin' : 'anonymous';
    expectPortfolio($node['permissions']['node_view'] === $role, "$slug read access");
    foreach (['node_edit', 'node_add', 'node_delete'] as $operation) {
      expectPortfolio($node['permissions'][$operation] === 'admin', "$slug $operation");
    }
    if ($slug === 'appearance') {
      expectPortfolio($node['teaser'] === 'paper', 'Default theme');
      continue;
    }
    $nodes[$slug] = $node;
    if ($parent === $pages) {
      continue;
    }
    $groups[basename($parent)][$slug] = $node['timestamp'];
    if ($parent === "$pages/work") {
      $image = $node['thumbnail'];
      expectPortfolio($image && in_array($image, $node['files'], TRUE), "$slug thumbnail reference");
      $path = dirname($file) . '/' . $image;
      expectPortfolio(is_file($path) && getimagesize($path) !== FALSE, "$slug source image");
    }
  }
}
expectPortfolio(is_file("$pages/appearance/data_en.json"), 'Missing appearance settings');
expectPortfolio(!array_diff($sections, array_keys($nodes)), 'Missing section');
expectPortfolio(count($groups['work'] ?? []) === 4 && count($groups['blog'] ?? []) === 2, 'Starter content');
echo "Portfolio profile data passed.\n";

if (!isset($argv[1])) {
  exit(0);
}
$root = realpath($argv[1]);
expectPortfolio($root && is_dir($root), 'Expected an export directory');
foreach (['' => $nodes['home']] + $nodes as $slug => $node) {
  $file = $slug === '' ? "$root/index.html" : "$root/en/$slug/index.html";
  expectPortfolio(is_file($file), "Missing $file");
  $page = HTMLDocument::createFromString(file_get_contents($file), LIBXML_NOERROR, 'UTF-8');
  expectPortfolio(!$page->querySelector('#editor-tools, .add-link, .edit-link'), "/$slug private controls");
  expectPortfolio((bool) $page->querySelector('footer .login-link'), "/$slug login");
  foreach ($sections as $target) {
    expectPortfolio((bool) $page->querySelector("header a[href='/en/$target']"), "/$slug link to $target");
  }
  $front = $slug === '' || $slug === 'home';
  $heading = $front ? $node['teaser'] : $node['title'];
  expectPortfolio($page->querySelector('main h1')?->textContent === $heading, "/$slug heading");
  $group = $front ? 'work' : $slug;
  if (isset($groups[$group])) {
    $sorted = $groups[$group];
    arsort($sorted);
    $links = $page->querySelectorAll('main .blog-title a');
    expectPortfolio($links->length === count($sorted), "/$slug count");
    foreach (array_keys($sorted) as $i => $key) {
      expectPortfolio($links->item($i)->getAttribute('href') === "/en/$key", "/$slug position $i");
    }
  }
  if (isset($groups['work'][$slug])) {
    $src = $page->querySelector('main .art img')?->getAttribute('src') ?? '';
    expectPortfolio(str_ends_with($src, '-' . $node['thumbnail']) && is_file($root . $src), "$slug cover");
    expectPortfolio((bool) $page->querySelector("main a[href='/en/work']"), "$slug back to work");
  }
}
echo "Rendered portfolio pages passed.\n";

// Optionally pass the saved #editor-tools element from an admin visit to /en/work/
// as the second argument. No account or session data is needed.
if (isset($argv[2])) {
  $admin = HTMLDocument::createFromString(file_get_contents($argv[2]), LIBXML_NOERROR, 'UTF-8');
  foreach (['add-link' => ['work', 'blog'], 'edit-link' => ['work', 'appearance']] as $class => $targets) {
    foreach ($targets as $target) {
      $link = $admin->querySelector("#editor-tools a.{$class}[data-rel='$target']");
      // Without data-language the editor saves data.json instead of data_en.json.
      expectPortfolio($link?->getAttribute('data-language') === 'en', "$class $target language");
      if ($target === 'appearance') {
        continue;
      }
      expectPortfolio($link->getAttribute('data-widget') === 'tabs', "$class $target tabs");
      expectPortfolio($link->getAttribute('data-set_auto_thumbnail') === 'true', "$class $target auto cover");
      // The file input sets flags that must already have been read from node_form.
      $components = explode(',', $link->getAttribute('data-components') ?? '');
      $form = array_search('node_form', $components, TRUE);
      $files = array_search('simple_file_form', $components, TRUE);
      expectPortfolio($form !== FALSE && $files !== FALSE && $form < $files, "$class $target form order");
    }
  }
  echo "Rendered portfolio editor passed.\n";
}
