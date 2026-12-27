// From the repository root, with Node 22:
// npm install --no-save --package-lock=false --ignore-scripts jsdom@26.1.0
// node --test tests/manage_files.test.cjs
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const test = require('node:test');
const { JSDOM } = require('jsdom');

const source = path => readFileSync(join(__dirname, '../src/modules', path), 'utf8');
const files = ['photo.jpg', 'read-me.pdf', 'notes.csv'];

function row(name) {
  const content = source('list/tpl/file_admin.tpl.php')
    .replaceAll('[FILE_ATTRIBUTE|name=name|node={LISTNODE}:{LISTITEM}]', name)
    .replaceAll('{LISTNODE}', 'home');
  return '<li class="file-list-item list-item-file_admin">' + content + '</li>';
}

function fixture(t) {
  // Stand in for the server-side Qtags. Use the shipped file rows and client scripts.
  const panel = source('file/tpl/upload_form.html')
    .replace(/\[FORM\|name=files:[\s\S]+?\n\]/, `<form id="files">
      <div class="upload-files"><input type="file" multiple name="files"></div>
      <input type="hidden" id="edit_thumbnail" name="edit-thumbnail" value="photo.jpg">
    </form>`)
    .replace('[FILES_ADMIN|file_field=files|sort=weight]',
      `<ul class="list file_admin list-file_admin" data-node="home">${files.map(row).join('')}</ul>`)
    .replace(/\[TEXT:([^\]]+)\]/g, '$1');
  const { window } = new JSDOM(`<div id="shadow-outside">
    <div id="shadow-item"><div class="shadow-content">${panel}</div></div>
  </div>`, { runScripts: 'outside-only' });
  t.after(() => window.close());
  for (const path of ['jquery/assets/js/jquery.min.js', 'jquery/assets/js/jquery-ui.min.js',
    'shadow/assets/js/shadow.js', 'file/assets/js/jquery.fileupload.js', 'file/assets/js/file-upload.js']) {
    window.eval(source(path));
  }
  const $ = window.jQuery;
  $('<style>').text(source('file/assets/css/file.css')).appendTo('head');
  $.fn.load = function () { return this.html('<span class="file-preview-item"></span>'); };
  window.shadow = { context: 'edit' };
  const refresh = () => $(window.document).trigger('refresh');
  const save = () => {
    let payload;
    window.action = data => { payload = JSON.parse(data); };
    window.submitShadow();
    return payload;
  };
  refresh();
  return { window, $, refresh, save };
}

test('retained rows contribute one value each to the Shadow save after repeated refreshes', t => {
  const { $, refresh, save } = fixture(t);
  assert.equal($('.file-name').length, 3);
  refresh();
  refresh();
  const payload = save();
  for (const name of files) {
    assert.deepEqual(payload['uploaded_file-files-' + name].value, [name]);
  }
  assert.equal($('.file-name').length, 3);
});

test('the same sortable rows, previews and thumbnail survive both layout changes', t => {
  const { window, $, refresh, save } = fixture(t);
  const list = $('.list-file_admin');
  const rows = list.children().toArray();
  const preview = $('.file-preview-item')[0];
  const controls = $('.file-view-switch button');
  assert.equal(controls.length, 2);
  assert.equal(controls.filter('[type="button"]').length, 2);
  assert.equal(controls.filter('[aria-pressed="true"]').data('layout'), 'list');
  $('[data-layout="grid"] svg')[0].dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
  assert.equal(controls.filter('[aria-pressed="true"]').data('layout'), 'grid');
  assert.equal(list.css('display'), 'grid');
  assert.equal(list.sortable('instance').floating, true);
  assert.equal($('.file-preview-item')[0], preview);
  // Emulate the resulting DOM order of a drag. jsdom has no pointer geometry.
  list.prepend(rows[2]);
  refresh();
  refresh();
  assert.equal(list.css('display'), 'grid');
  controls.filter('[data-layout="list"]').trigger('click');
  assert.equal(list.css('display'), 'block');
  assert.equal(list.sortable('instance').floating, false);
  const order = list.children();
  assert.equal(order[0], rows[2]);
  assert.equal(order[1], rows[0]);
  assert.equal(order[2], rows[1]);
  const payload = save();
  assert.deepEqual(Object.keys(payload).filter(key => key.startsWith('uploaded_file-')),
    ['notes.csv', 'photo.jpg', 'read-me.pdf'].map(name => 'uploaded_file-files-' + name));
  assert.deepEqual(payload['edit-thumbnail'].value, ['photo.jpg']);
});

test('finishing an upload in grid view adds a sortable file exactly once', async t => {
  const { window, $, refresh, save } = fixture(t);
  await new Promise(resolve => $(() => resolve()));
  $('[data-layout="grid"]').trigger('click');
  $.fn.knob = function () { return this; }; // Canvas progress dial.
  const widget = $('.upload-files');
  const data = {
    files: [new window.File(['text'], 'new.txt')],
    loaded: 4, total: 4,
    submit() {} // No network.
  };
  await widget.fileupload('option', 'add').call(widget[0], null, data);
  widget.fileupload('option', 'progress').call(widget[0], null, data);
  refresh();
  assert.equal($('.file-grid .sort-handle').length, 4);
  const name = data.files[0].name;
  assert.deepEqual(save()['uploaded_file-files-' + name].value, [name]);
  assert.equal($('.file-name').length, 4);
});
