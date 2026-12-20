// The initial page, openAjax and Shadow all signal newly rendered content with refresh.
;(function () {
  var assets = ['jquery.knob.js', 'jquery.iframe-transport.js', 'jquery.fileupload.js', 'file-upload.js'];

  function loadNext() {
    var script = document.createElement('script');
    script.src = '/src/modules/file/assets/js/' + assets[0];
    script.onload = function () {
      assets.shift();
      if (assets.length) loadNext();
    };
    // Retry just the failed dependency on the next refresh.
    script.onerror = function () {
      script.remove();
      $(document).on('refresh', loadUploader);
    };
    document.head.appendChild(script);
  }

  function loadUploader() {
    if (!$('.upload-files input[type="file"]').length) return;
    $(document).off('refresh', loadUploader);
    loadNext();
  }

  $(document).on('refresh', loadUploader);
})();
