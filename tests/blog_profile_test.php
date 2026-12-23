<?php
/**
 * php tests/blog_profile_test.php [path/to/rendered-site]
 *
 * Optional offline export: index.html, {blog,about,<post>}/index.html, thumbs/.
 * Use the bundled English content from a fresh Doctor install of the blog profile.
 */
use Dom\HTMLDocument;

if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}

function check($ok, $label) {
  if (!$ok) {
    fwrite(STDERR, "FAIL: $label\n");
    exit(1);
  }
}

function data($node) {
  $path = __DIR__ . "/../profiles/blog/pages/$node/data_en.json";
  check(is_file($path), "Missing $node data");
  $item = json_decode(file_get_contents($path), TRUE, flags: JSON_THROW_ON_ERROR);
  check(!empty($item['title']) && $item['status'] === 'node-status-published', $node);
  return $item;
}

function page($root, $slug, $heading) {
  $file = $slug === '' ? "$root/index.html" : "$root/$slug/index.html";
  check(is_file($file), "Missing $slug/index.html");
  $dom = HTMLDocument::createFromString(file_get_contents($file), LIBXML_NOERROR);
  check($dom->querySelector('main h1')?->textContent === $heading, "$slug heading");
  foreach (['home', 'blog', 'about'] as $target) {
    check($dom->querySelector("nav a[href='/en/$target']"), "$slug navigation to $target");
  }
  return $dom->querySelector('main');
}

function thumbnail($root, $element, $slug, $post) {
  $src = $element->querySelector('img')?->getAttribute('src') ?? '';
  check($src === '/thumbs/' . basename($src) && str_ends_with($src, '-' . $post['thumbnail'])
    && is_file($root . $src), "$slug rendered thumbnail");
}

$profile = json_decode(file_get_contents(__DIR__ . '/../profiles/blog/_profile_info/data.json'), TRUE, flags: JSON_THROW_ON_ERROR);
check(!empty($profile['title']) && !empty($profile['teaser']), 'Doctor profile description');
$home = data('home');
$blog = data('blog');
$about = data('about');
$posts = [];
foreach (glob(__DIR__ . '/../profiles/blog/pages/blog/*', GLOB_ONLYDIR) as $dir) {
  $slug = basename($dir);
  $post = data("blog/$slug");
  check(is_int($post['timestamp']) && !empty($post['body']) && !empty($post['teaser']), "$slug fields");
  check(!empty($post['thumbnail']) && is_file("$dir/" . $post['thumbnail']), "$slug source image");
  $posts[$slug] = $post;
}
check(count($posts) >= 4, 'Expected at least four sample articles');
uasort($posts, fn($a, $b) => $b['timestamp'] <=> $a['timestamp']);
echo "Blog profile data passed.\n";
if (!isset($argv[1])) {
  exit(0);
}

$root = realpath($argv[1]);
check($root && is_dir($root), 'Expected a local export directory');
page($root, 'about', $about['title']);
foreach (['' => $home['teaser'], 'blog' => $blog['title']] as $route => $heading) {
  $cards = page($root, $route, $heading)->querySelectorAll('article');
  $expected = $route === '' ? array_slice($posts, 0, 4, TRUE) : $posts;
  check($cards->length === count($expected), "/$route article count");
  $slugs = array_keys($expected);
  foreach ($cards as $i => $card) {
    $slug = $slugs[$i];
    $link = $card->querySelector("a[href='/en/$slug']");
    check($link?->textContent === $posts[$slug]['title'], "/$route article $i should link to $slug");
    thumbnail($root, $card, $slug, $posts[$slug]);
  }
}
foreach ($posts as $slug => $post) {
  $main = page($root, $slug, $post['title']);
  check(str_contains($main->textContent, $post['teaser']), "$slug teaser");
  check(str_contains($main->textContent, strip_tags($post['body'])), "$slug body");
  check($main->querySelector("a[href='/en/blog']"), "$slug archive link");
  thumbnail($root, $main, $slug, $post);
}
echo "Rendered blog profile passed.\n";
