// This small listener is in the normal asset bundle. Load the upload plugins
// only once a page, AJAX fragment or Shadow actually contains a file widget.
;(function ($) {
  if ($.data(document, 'quantaFileLoader')) return;
  $.data(document, 'quantaFileLoader', true);

  var scripts = ['jquery.knob.js', 'jquery.iframe-transport.js', 'jquery.fileupload.js', 'file-upload.js'];
  var loading = false;
  var index = 0;

  function load() {
    if (loading || !document.querySelector('.upload-files input[type="file"]')) return;
    loading = true;
    next();
  }

  function next() {
    if (index === scripts.length) {
      $(document).off('refresh', load).trigger('refresh.quantaFile');
      return;
    }
    var script = document.createElement('script');
    script.src = '/src/modules/file/assets/js/' + scripts[index];
    script.onload = function () {
      index++;
      next();
    };
    script.onerror = function () {
      // A later refresh may retry this script without re-running its predecessors.
      script.remove();
      loading = false;
    };
    document.head.appendChild(script);
  }

  $(document).on('refresh', load);
  $(load);
})(jQuery);
