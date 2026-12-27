// npm install --no-save --package-lock=false --ignore-scripts jsdom@26.1.0
// node --test tests/inline_files.test.cjs
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const test = require('node:test');
const { JSDOM } = require('jsdom');

const source = path => readFileSync(join(__dirname, '../src/modules', path), 'utf8');

async function fixture(t, field = 'avatar') {
  const multiple = field === 'gallery';
  const panel = source('file/tpl/inline_upload_form.html')
    .replace(/\[FORM\|[\s\S]*?\n    \]/, `<form id="${field}">
      <input type="hidden" name="tmp_upload_dir" value="stage">
      <div class="upload-files"><input type="file" name="${field}" ${multiple ? 'multiple' : ''}
         thumbnail="${field === 'thumbnail'}"></div>
      <input type="hidden" name="inline_file_field" value="${field}">
    </form>`)
    .replace(/\[FILES_ADMIN\|[^\]]+\]/, `<ul class="list list-file_admin just-view">
      <li class="list-item-file_admin"><span class="file-preview"></span>
      <a class="file-link" data-filename="old.jpg">old.jpg</a></li></ul>`);
  const { window } = new JSDOM(`<div id="shadow-outside"><div id="shadow-item">
    <input type="hidden" name="tmp_files_dir" id="tmp_files_dir" value="stage">
    <div class="shadow-content">${panel}</div><button class="shadow-submit">Save</button>
  </div></div>`, { runScripts: 'outside-only' });
  t.after(() => window.close());
  for (const path of ['jquery/assets/js/jquery.min.js', 'jquery/assets/js/jquery-ui.min.js',
    'shadow/assets/js/shadow.js', 'file/assets/js/jquery.fileupload.js', 'file/assets/js/file-upload.js']) {
    window.eval(source(path));
  }
  const $ = window.jQuery;
  $.fn.knob = $.fn.load = function () { return this; }; // No canvas dial or preview requests.
  window.shadow = { context: 'node_edit' };
  await new Promise(resolve => $(() => resolve()));
  const refresh = () => $(window.document).trigger('refresh');
  refresh();
  const widget = $('.upload-files');
  const send = (event, data) => widget.fileupload('option', event).call(widget[0], null, data);
  const add = async name => {
    const data = {
      files: [new window.File(['text'], name)], loaded: 4, total: 4,
      submit() {} // The network is the only part of the upload we substitute.
    };
    await send('add', data);
    if (data.context) send('progress', data);
    return data;
  };
  const save = () => {
    let payload;
    window.action = data => { payload = JSON.parse(data); };
    $('.shadow-submit').trigger('click');
    return payload;
  };
  return { $, window, add, send, save, refresh };
}

test('100% progress keeps the old file and blocks Save until PHP accepts the new one', async t => {
  const { $, add, send, save } = await fixture(t);
  const data = await add('new-avatar.png');
  assert.equal($('.working').length, 1);
  assert.notEqual($('.list-item-file_admin').first().css('display'), 'none');
  assert.equal(save(), undefined);
  assert.equal((await add('other.jpg')).context, undefined);
  data.result = '{"status":"success"}';
  send('done', data);
  const name = data.files[0].name;
  assert.equal($('.file-link').length, 1);
  assert.equal($('.file-link').text(), name);
  const payload = save();
  assert.deepEqual(payload.inline_file_field.value, ['avatar']);
  assert.deepEqual(payload['uploaded_file-avatar-' + name].value, [name]);
  assert.equal(payload['uploaded_file-avatar-old.jpg'], undefined);
});

test('rejection, malformed replies and connection errors all allow retry without losing the previous file', async t => {
  const { $, add, send, save, window } = await fixture(t, 'thumbnail');
  const submitted = [];
  window.document.addEventListener('fileSubmission', e => submitted.push(...e.detail.files));
  for (const result of [{ status: 'error' }, 'incomplete', null]) {
    const data = await add('attempt.jpg');
    data.result = result;
    send(result ? 'done' : 'fail', data);
    assert.equal($('.file-link').text(), 'old.jpg');
    assert.equal($('.inline-file-error').prop('hidden'), false);
    assert.equal($('.inline-file-wait').prop('hidden'), true);
  }
  const retry = await add('retry.jpg');
  retry.result = { status: 'success' };
  send('done', retry);
  assert.equal($('.inline-file-error').prop('hidden'), true);
  assert.ok(save()['uploaded_file-thumbnail-' + retry.files[0].name]);
  assert.deepEqual(submitted, [retry.files[0]]);
});

test('reversed completions and repeated refreshes preserve gallery order and one key per file', async t => {
  const { $, add, send, save, refresh } = await fixture(t, 'gallery');
  const first = await add('first.jpg');
  const last = await add('last.jpg');
  last.result = first.result = { status: 'success' };
  send('done', last);
  refresh();
  assert.equal(save(), undefined);
  send('done', first);
  refresh();
  const list = $('.list-file_admin');
  assert.equal(list.sortable('option', 'handle'), '.sort-handle');
  assert.equal(list.find('.sort-handle').length, 2);
  assert.deepEqual(Array.from(list.find('.file-link'), a => a.textContent),
    ['old.jpg', first.files[0].name, last.files[0].name]);
  // jsdom has no drag geometry. Move a completed row as a drag would.
  list.prepend(last.context);
  const payload = save();
  const keys = Object.keys(payload).filter(key => key.startsWith('uploaded_file-'));
  const names = [last.files[0].name, 'old.jpg', first.files[0].name];
  assert.deepEqual(keys, names.map(name => 'uploaded_file-gallery-' + name));
  keys.forEach((key, i) => assert.deepEqual(payload[key].value, [names[i]]));
});
