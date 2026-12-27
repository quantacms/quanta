<?php
// php tests/portfolio_media_test.php
use Quanta\Common\{Doctor, FileFactory, Node, NodeFactory, Page, Shadow, User, UserFactory};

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
$env->setData('fallback_language', 'en');
$env->request = ['', 'en', 'home'];
$env->request_path = 'home';
$env->setContext(Node::NODE_ACTION_VIEW);
$env->sysdir('pages', 'pages');
$env->sysdir('system', '_system');
$env->tmpdir('thumbs', 'thumbs');
touch($env->dir['tmp'] . '/doctor_recipe.txt');
mkdir($env->dir['tmp_files'], 0755, TRUE);

// Exercise Doctor's profile selection, replacing only its shell copy with PHP.
$doctor = new class($env, 'setup', ['--profile=portfolio']) extends Doctor {
  public function execute($command) {
    $from = $this->env->dir['profiles'] . '/portfolio';
    $to = $this->env->dir['docroot'];
    eq($command, "cp -R $from/* $to", 'Doctor selects the portfolio directory');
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
Quanta\Common\page_doctor_setup($env, ['doctor' => $doctor]);
$env->setData('doctor', NULL);
$env->load();
// On first boot the class map still predates the profile's site module.
$env->hook('load_includes');
$styles = [];
foreach ($env->getIncludes() as $file) {
  if ($file['type'] === 'css') {
    $styles[] = file_get_contents($file['path']);
  }
}
file_put_contents($env->dir['tmp_files'] . '/css.min.css', implode("\n", $styles));
$render = function ($name) use ($env) {
  $env->request = ['', 'en', $name];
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
$pages = [];
foreach (['home', 'about', 'work', 'partners', 'services', 'blog', 'contact', 'current', 'windward', 'storyboards', 'silence'] as $slug) {
  $html = $pages[$slug] = $render($slug);
  ok(substr_count($html, '<h1>') === 1 && !preg_match('/\[[A-Z_]+[|:\]]/', $html), "$slug renders");
  ok(!preg_match('/<a [^>]*(?:edit-link|add-link)/', $html), "$slug hides guest editing");
}
$home = $pages['home'];
ok(str_contains($home, 'class="grid premiere"') && str_contains($home, 'scheme-harbor'), 'Quanta Grid and the initial palette');
ok(str_contains($pages['blog'], '/en/storyboards') && str_contains($pages['blog'], '/en/silence'), 'Journal links to both articles');
ok(str_contains($pages['windward'], '/windward/windward.svg') && !str_contains($pages['windward'], '<video'), 'still project has no empty player');
ok(str_contains($pages['work'], '/current/current.jpg') && !str_contains($pages['work'], '<video'), 'Work loads posters only');
foreach (['home', 'current'] as $name) {
  $html = $pages[$name];
  ok(str_contains($html, 'controls playsinline preload="none"') && !str_contains($html, 'autoplay'), "$name requires user playback");
  ok(str_contains($html, 'poster="/current/current.jpg"') && str_contains($html, 'src="/current/current.mp4"'), "$name serves a local film and poster");
  preg_match('/data:text\/vtt;base64,([^"]+)/', $html, $track);
  eq(base64_decode($track[1] ?? ''), file_get_contents("$site/pages/work/current/current.vtt"), "$name uses the English track");
}
$open = function ($name, $component) use ($env) {
  $env->request_path = $name;
  $env->request = ['', 'en', $name];
  $env->setData('cached', []);
  $env->setContext(Node::NODE_ACTION_EDIT);
  NodeFactory::current($env, TRUE);
  $shadow = new Shadow($env, [
    'node' => $name, 'widget' => 'single', 'language' => 'en',
    'components' => [$component, 'node_form'],
  ]);
  $env->setData('shadow', $shadow);
  $shadow->loadComponents();
  return $shadow;
};
ok(!$open('current', 'reel_form')->getTabs(), 'guests cannot open the media editor');
ok(!$open('palette', 'palette_form')->getTabs(), 'guests cannot change the palette');
seed($db, '_users/filmadmin', ['title' => 'Editor', 'roles' => [User::ROLE_ADMIN]]);
$_SESSION['user'] = serialize(new User($env, 'filmadmin'));
$admin = UserFactory::current($env, TRUE);
ok($admin->hasRole(User::ROLE_ADMIN), 'test editor has the admin role');
$html = $render('current');
foreach (['Edit page', 'Manage project media', 'New project', 'New post', 'Site colors'] as $action) {
  ok(str_contains($html, ">$action</a>"), "admin sees $action");
}
$palette = $open('palette', 'palette_form');
ok(str_contains($palette->getTabs()[2][Node::NODE_ACTION_EDIT]['content'] ?? '', 'value="harbor" selected'), 'current palette is selected');
$media = $open('windward', 'reel_form');
ob_start();
$form = $media->render();
ob_end_clean();
ok(str_contains($form, 'id="screening-media"') && str_contains($form, 'id="edit-save"'), 'Shadow has a media input and save action');
ok(str_contains($form, 'data-max_file_size="25165824"') && str_contains($form, 'video/mp4'), 'a film can exceed the default 400 KiB client limit');
$save = function ($name, $values, $action = Node::NODE_ACTION_EDIT) use ($env) {
  $values += ['edit-path' => $name, 'language' => 'en', 'without_redirect' => '1'];
  $form = [];
  foreach ($values as $key => $value) {
    $form[$key] = (object) [
      'type' => $key === 'edit-teaser' ? 'select-one' : 'hidden',
      'required' => FALSE, 'value' => [$value],
    ];
  }
  $response = json_decode(NodeFactory::requestAction($env, $action, $form));
  $title = $name === '' ? $values['edit-title'] : $name;
  eq($response->close ?? FALSE, TRUE, "$title saves");
};
$save('palette', ['edit-teaser' => 'plum']);
$directory = NodeFactory::current($env)->getTmpFilesDir();
$path = FileFactory::nodeFilePath($env, 'current', 'current.mp4');
$temp = $env->dir['tmp_files'] . '/' . $directory;
if (!is_dir($temp)) {
  mkdir($temp, 0755, TRUE);
}
ok($path && filesize($path) > 409600, 'the starter film exceeds the ordinary client upload limit');
copy($path, "$temp/review-1700000000000.mp4");
file_put_contents("$temp/review-1700000000001.txt", "WEBVTT\n\n00:00:00.000 --> 00:00:01.000\nSea\n");
$save('windward', [
  'tmp_files_dir' => $directory,
  'uploaded_file-files-review-1700000000000.mp4' => 'review-1700000000000.mp4',
  'uploaded_file-files-review-1700000000001.txt' => 'review-1700000000001.txt',
]);
$new = NodeFactory::buildEmptyNode($env, 'work', 'en');
$newDirectory = $new->getTmpFilesDir();
$staging = $env->dir['tmp_files'] . '/' . $newDirectory;
mkdir($staging, 0755, TRUE);
copy($path, "$staging/first-cut.mp4");
// Capture the warning the first file would otherwise emit in an AJAX save.
$warnings = [];
set_error_handler(function ($level, $message) use (&$warnings) {
  if ($level & error_reporting()) {
    $warnings[] = $message;
  }
  return TRUE;
}, E_WARNING);
$save('', [
  'tmp_files_dir' => $newDirectory, 'uploaded_file-files-first-cut.mp4' => 'first-cut.mp4',
  'edit-father' => 'work', 'edit-title' => 'Test film', 'edit-content' => '<p>First cut</p>',
  'edit-status' => Node::NODE_STATUS_DRAFT,
], Node::NODE_ACTION_ADD);
restore_error_handler();
eq($warnings, [], 'first media upload returns a clean response');
ok(!str_contains($render('work'), 'Test film'), 'the draft stays out of the index');
$save('test-film', ['edit-status' => Node::NODE_STATUS_PUBLISHED]);
ok(str_contains($render('work'), 'Test film'), 'a newly published project appears in Work');
$screening = $render('home');
ok(str_contains($screening, 'Test film'), 'the newest project is featured');
ok(str_contains($screening, 'src="/test-film/first-cut.mp4"'), 'new projects accept films without a poster');
ok(!str_contains($screening, '<track '), 'a different film never inherits the starter captions');
$save('test-film', ['edit-status' => Node::NODE_STATUS_UNPUBLISHED]);
ok(!str_contains($render('work'), 'Test film'), 'withdrawing the project removes it from Work');
unset($_SESSION['user']);
UserFactory::current($env, TRUE);
$html = $render('windward');
ok(str_contains($html, 'scheme-plum'), 'a guest sees the new color scheme');
ok(str_contains($html, '/windward/review-1700000000000.mp4'), 'the uploaded clip is playable on the project');
ok(str_contains($html, 'data:text/vtt;base64,'), 'the matching .txt is paired despite different upload timestamps');
ok(str_contains($html, 'poster="/windward/windward.svg"'), 'the original poster stays in use');
ok(str_contains($render('home'), '/current/current.mp4'), 'withdrawing the latest project restores the previous one');
$clock = time() + 300;
seed("$site/pages/work", 'secret-film', [
  'title' => 'Private film', 'permissions' => ['node_view' => 'admin'], 'timestamp' => $clock,
  'status' => Node::NODE_STATUS_PUBLISHED,
], 'en');
ok(!str_contains($render('work'), 'Private film'), 'inaccessible projects are absent from Work');
ok(!str_contains($render('home'), 'Private film'), 'an inaccessible project cannot take the featured slot');
$movie = "$site/pages/work/windward/review-1700000000000.mp4";
rename($movie, "$movie.offline");
$still = $render('windward');
ok(!str_contains($still, '<video') && str_contains($still, '/windward/windward.svg'), 'missing film falls back to the intact poster');
finish();
