// npm install --no-save --package-lock=false --ignore-scripts jsdom@26.1.0
// node --test tests/file_input.test.cjs
const assert = require('node:assert/strict');
const test = require('node:test');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { JSDOM } = require('jsdom');

const read = file => readFileSync(join(__dirname, '..', 'src', 'modules', file), 'utf8');
const scripts = ['jquery.knob.js', 'jquery.iframe-transport.js', 'jquery.fileupload.js', 'file-upload.js'];

// FormItemFile renders the upload directory immediately before its widget.
function input(name) {
  return `<input type="hidden" name="tmp_upload_dir" value="${name}-dir">
    <div class="upload-files"><div class="drop"><a>Browse</a>
      <input type="file" name="${name}" multiple data-min_resolution="" data-max_resolution="">
    </div></div>`;
}

function fixture(t, body = '') {
  const { window } = new JSDOM(body, { runScripts: 'outside-only', url: 'https://example.invalid/node/' });
  t.after(() => window.close());
  const { document } = window;
  for (const file of ['jquery.min.js', 'jquery-ui.min.js', 'jquery.ui.widget.js']) {
    window.eval(read('jquery/assets/js/' + file));
  }
  const $ = window.jQuery;
  const pending = [];
  const requested = [];
  // Hold script delivery so refreshes can interleave with individual loads.
  document.head.appendChild = script => {
    const file = new URL(script.src).pathname.split('/').pop();
    requested.push(file);
    pending.push(ok => {
      if (ok) {
        window.eval(read('file/assets/js/' + file));
        script.onload();
      } else {
        script.onerror();
      }
    });
    return script;
  };
  function deliver() {
    while (pending.length) pending.shift()(true);
  }
  const refresh = () => $(document).trigger('refresh');
  const boot = () => window.eval(read('file/assets/js/file-input.js'));
  boot();
  return { window, $, requested, pending, deliver, refresh, boot };
}

test('an empty page loads no uploader, even across overlapping refreshes', t => {
  const { $, requested, pending, deliver, refresh, boot } = fixture(t);
  boot();
  refresh();
  assert.deepEqual(requested, []);
  $('body').append(input('outside'));
  refresh();
  pending.shift()(true);
  refresh();
  $('body').append('<div class="shadow-content">' + input('inside') + '</div>');
  refresh();
  deliver();
  const first = $('.upload-files').first().data('blueimp-fileupload');
  assert.equal(first.options.dropZone.length, 1);
  assert.notEqual(first, $('.upload-files').last().data('blueimp-fileupload'));
  $('body').append(input('later'));
  refresh();
  assert.ok($('.upload-files').last().data('blueimp-fileupload'));
  assert.equal(first, $('.upload-files').first().data('blueimp-fileupload'));
  assert.deepEqual(requested, scripts);
  let clicks = 0;
  $('input[type=file]').on('click', e => { e.preventDefault(); clicks++; });
  $('.drop a').first().trigger('click');
  assert.equal(clicks, 1);
});

test('retry starts at the failed dependency', t => {
  const { requested, pending, refresh, deliver } = fixture(t, input('a'));
  refresh();
  pending.shift()(true);
  pending.shift()(false);
  refresh();
  deliver();
  assert.deepEqual(requested, [scripts[0], scripts[1], ...scripts.slice(1)]);
});

test('Blueimp sends one local directory even without a form or with two widgets in one', t => {
  const { $, window, refresh, deliver } = fixture(t, input('bare') +
    '<form id="shared" action="/save"><input name="form_submit" value="1">' +
    input('first') + input('second') + '</form>');
  refresh();
  deliver();
  const requests = [];
  // Inspect the actual multipart payload after Blueimp has built it.
  $.ajax = options => {
    requests.push(options);
    const status = requests.length === 3 ? 'error' : 'success';
    return $.Deferred().resolve({ status }, 'success', {}).promise();
  };
  $('.upload-files').each(function () {
    $(this).fileupload('add', { files: [new window.File(['abc'], 'report.txt')] });
  });
  assert.equal(requests.length, 3);
  for (const [index, field] of ['bare', 'first', 'second'].entries()) {
    const { data, url } = requests[index];
    assert.equal(url, '/node/');
    assert.deepEqual([...data.keys()], ['tmp_upload_dir', field]);
    assert.equal(data.get('tmp_upload_dir'), field + '-dir');
    assert.equal(data.get(field).size, 3);
  }
  assert.equal($('form a[href^="/tmp/first-dir/"]').length, 1);
  assert.equal($('form input[name^="uploaded_file-first-"]').length, 1);
  assert.equal($('form input[name^="uploaded_file-second-"]').length, 0);
  assert.equal($('form .error').length, 1);
  assert.equal($('form .error a').length, 0);
});

test('an initial page upload is independent of a later Shadow save', async t => {
  const { $, window, deliver, refresh, requested } = fixture(t, input('page'));
  await new Promise(resolve => $(() => resolve()));
  deliver();
  $.ajax = () => $.Deferred().resolve({ status: 'success' }, 'success', {}).promise();
  $.fn.knob = function () { return this; }; // No canvas in jsdom.
  $.fn.load = function () { return this; }; // Skip the preview endpoint.
  $('.upload-files').fileupload('add', { files: [new window.File(['a'], 'page.txt')] });
  $('body').append('<div class="shadow-content"><form id="files">' + input('shadow') +
    '</form><ul class="list list-file_admin"></ul></div>');
  refresh();
  $('.shadow-content .upload-files').fileupload('add', { files: [new window.File(['b'], 'shadow.txt')] });
  const saved = [];
  window.document.addEventListener('fileSubmission', event => saved.push(...event.detail.files));
  $(window.document).trigger('shadow_save');
  assert.equal(saved.length, 1);
  assert.match(saved[0].name, /^shadow-\d+\.txt$/);
  assert.deepEqual(requested, scripts);
});
