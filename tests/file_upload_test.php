<?php
// After composer install, run php -S 127.0.0.1:8080 from the repository root
// and open /tests/file_upload_test.php in a browser. No files are sent.
if (PHP_SAPI !== 'cli-server') {
    exit;
}

use Quanta\Common\Page;
use Quanta\Qtags\FormItemFile;

putenv('QUANTA_ROOT=' . dirname(__DIR__));
require __DIR__ . '/../qdb/tests/quanta/_bootstrap.php';
[$env] = quanta_env();
$page = new Page($env);
$env->setData('page', $page);
if (isset($_GET['fragment'])) {
    if ($_GET['fragment'] === 'shadow') {
        $env->setData('shadow', true);
        // Let the legacy page hook render its inline assets on a fresh fixture.
        touch($env->dir['tmp'] . '/doctor_recipe.txt');
    }
    if (function_exists('Quanta\Common\file_page_init')) {
        Quanta\Common\file_page_init($env, ['page' => $page]);
    }
    echo (new FormItemFile($env, ['name' => 'files']))->render();
    exit;
}

Quanta\Common\file_load_includes($env, []);
?>
<!doctype html>
<title>File input regression</title>
<script src="/src/modules/jquery/assets/js/jquery.min.js"></script>
<script src="/src/modules/jquery/assets/js/jquery-ui.min.js"></script>
<script src="/src/modules/jquery/assets/js/jquery.ui.widget.js"></script>
<?php foreach ($env->getIncludes() as $asset) {
    if ($asset['type'] === 'js' && str_contains($asset['path'], '/modules/file/')) {
        echo '<script src="/src/modules/file/assets/js/' . basename($asset['path']) . '"></script>';
    }
} ?>
<pre id="result">Running…</pre>
<form id="outside"></form>
<ul class="list list-file_admin"></ul>
<div class="shadow-content"></div>
<script>
function check(condition, message) {
  if (!condition) throw new Error(message);
}

async function testUploads() {
  $(document).trigger('refresh');
  check(!$.fn.fileupload, 'No uploader needed on an empty page');

  const fragment = await $.get('?fragment=ajax');
  $('#outside').html(fragment);
  $(document).trigger('refresh').trigger('refresh');
  for (let i = 0; i < 100 && !$('.upload-files').data('blueimp-fileupload'); i++) {
    await new Promise(resolve => setTimeout(resolve, 50));
  }
  const first = $('.upload-files').data('blueimp-fileupload');
  check(first, 'AJAX file input outside Shadow was not initialized');
  const plugin = $.fn.fileupload;
  $('.shadow-content').html('<form id="inside">' + await $.get('?fragment=shadow') + '</form>');
  $(document).trigger('refresh').trigger('refresh');
  check($.fn.fileupload === plugin, 'Opening Shadow reloaded the plugin');
  check($('.upload-files').first().data('blueimp-fileupload') === first, 'Original widget was replaced');
  const second = $('.shadow-content .upload-files').data('blueimp-fileupload');
  check(second && second !== first, 'New Shadow input was not initialized');
  check(first.options.dropZone.length === 1 && second.options.dropZone.length === 1,
    'Each uploader must listen only to its own drop zone');
  $('#outside input[name=tmp_upload_dir]').val('outside-dir');
  let submitted = 0;
  await first.options.add.call(first.element[0], null, {
    files: [new File(['test'], 'sample.txt')],
    submit() { submitted++; }
  });
  const link = $('#outside + ul .file-link');
  check(submitted === 1 && link.length === 1 && link.attr('href').startsWith('/tmp/outside-dir/'),
    'Outside upload did not use its own list and temporary directory');
  let clicks = 0;
  $('#outside input[type=file]').on('click', event => { event.preventDefault(); clicks++; });
  $('#outside .drop a').trigger('click');
  check(clicks === 1, 'Refresh duplicated the file picker handler');
}
testUploads().then(() => $('#result').text('PASS'), error => $('#result').text('FAIL: ' + error.message));
</script>
