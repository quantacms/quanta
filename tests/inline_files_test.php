<?php
// From the repository root: php tests/inline_files_test.php
use Quanta\Common\{Api, FileObject, Node, NodeFactory, QtagFactory, Shadow, User};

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
$env->request = ['', 'home'];
$env->request_path = 'home';
$env->setContext(Node::NODE_ACTION_EDIT);
touch($env->dir['tmp'] . '/doctor_recipe.txt');
$home = seed($db, 'home', [
  'title' => 'Materials', 'avatar' => 'portrait.png', 'thumbnail' => 'old.jpg',
  'gallery' => ['b.jpg', 'a.jpg'],
  'permissions' => [Node::NODE_ACTION_EDIT => [User::ROLE_ANONYMOUS]],
]);
seed($db, 'private', ['title' => 'Private']);
foreach (['a.jpg', 'b.jpg', 'portrait.png', 'old.jpg'] as $file) {
  file_put_contents("$home/$file", $file);
}
$node = NodeFactory::current($env, TRUE);
$dir = $node->getTmpFilesDir();
$path = FileObject::uploadDirPath($env, $dir);
$editor = function ($field, $name = 'home') use ($env) {
  $shadow = new Shadow($env, [
    'node' => $name, 'widget' => 'single', 'file_field' => $field,
    'components' => ['inline_file_form', 'node_form'],
  ]);
  $env->setData('shadow', $shadow);
  $shadow->loadComponents();
  return $shadow;
};
$link = QtagFactory::transformCodeTags($env, '[EDIT|widget=single|components=inline_file_form,node_form|file_field=avatar|title=Replace avatar:home]');
ok(str_contains($link, 'data-file_field="avatar"'), 'EDIT forwards the requested slot');
ok(!isset($editor('title')->getTabs()[2]), 'unrelated fields are not editable here');
ok(!isset($editor('avatar', 'private')->getTabs()[2]), 'respects edit access');
foreach (['avatar', 'thumbnail', 'gallery'] as $field) {
  // Each Shadow opens in a separate request, with a fresh Qtag cache.
  $env->setData('cached', []);
  $shadow = $editor($field);
  // The page hook can print inline JS directly.
  ob_start();
  $html = $shadow->render();
  ob_end_clean();
  ok(str_contains($html, 'id="edit-save"'), "$field uses the normal node save");
  ok(str_contains($html, 'value="' . $field . '" name="inline_file_field"'), "$field hidden marker");
  preg_match('/<input type="file"[^>]*>/', $html, $matches);
  $input = $matches[0] ?? '';
  ok(str_contains($input, 'name="' . $field . '"'), "$field input");
  eq(str_contains($input, ' multiple '), $field === 'gallery', "$field multiplicity");
  eq(str_contains($input, 'thumbnail=true'), $field === 'thumbnail', "$field thumbnail behavior");
  preg_match_all('/data-filename="([^"]+)"/', $html, $names);
  eq($names[1], (array) $node->json->{$field}, "$field shows its existing files in saved order");
}

$save = function ($field, $rows, $staged = []) use ($env, $dir, $path, $home) {
  foreach ($staged as $file) {
    if (!is_dir($path)) {
      mkdir($path, 0755, TRUE);
    }
    file_put_contents("$path/$file", "contents of $file");
  }
  $values = [
    'edit-path' => 'home', 'tmp_files_dir' => $dir, 'without_redirect' => '1',
    'inline_file_field' => $field,
  ];
  foreach ($rows as $name) {
    $values["uploaded_file-$field-$name"] = $name;
  }
  $form = array_map(fn($value) => (object) [
    'type' => 'hidden', 'required' => FALSE, 'value' => [$value],
  ], $values);
  $response = json_decode(NodeFactory::requestAction($env, Node::NODE_ACTION_EDIT, $form));
  eq($response->close ?? FALSE, TRUE, "$field closes without redirect");
  return json_decode(file_get_contents("$home/data.json"));
};
$saved = $save('avatar', ['portrait.png', 'missing.jpg']);
eq($saved->avatar, 'portrait.png', 'failed upload keeps the previous avatar');
$saved = $save('avatar', ['New-portrait.png'], ['New-portrait.png', 'other-editor.png']);
ok(!is_file("$home/other-editor.png") && is_file("$path/other-editor.png"), 'other staged uploads stay private');
eq($saved->avatar, Api::normalizeFilePath('New-portrait.png'), 'only the selected avatar changes');
eq(file_get_contents("$home/$saved->avatar"), 'contents of New-portrait.png', 'the avatar is published');
eq($saved->thumbnail, 'old.jpg', 'avatar does not change the thumbnail');
eq(file_get_contents("$home/portrait.png"), 'portrait.png', 'prior file remains available elsewhere');
$saved = $save('thumbnail', ['cover-new.jpg'], ['cover-new.jpg']);
eq($saved->thumbnail, 'cover-new.jpg', 'the thumbnail persists after node serialization');
$saved = $save('gallery', ['a.jpg', 'new-title.jpg', 'b.jpg'], ['new-title.jpg']);
eq($saved->gallery, ['a.jpg', 'new-title.jpg', 'b.jpg'], 'reorder, add and save without duplicates');
$saved = $save('gallery', ['a.jpg', 'new-title.jpg']);
eq($saved->gallery, ['a.jpg', 'new-title.jpg', 'b.jpg'], 'a missing preview is not a deletion');
eq($saved->thumbnail, 'cover-new.jpg', 'a gallery leaves the thumbnail alone');
finish();
