var hasMultipleAttribute= true;
function bindFileInput() {
  var widget = $(this);
  if (widget.data('blueimp-fileupload')) return;

  var files = [];
  widget.data('shadowUploads', files);
  widget.find('.drop a').on('click', function () {
    widget.find('input[type="file"]').trigger('click');
  });
  widget.fileupload({
    dropZone: widget.find('.drop'),
    dataType: 'json',

    // This function is called when a file is added to the queue;
    // either via the browse button, or via drag/drop:
    add: async function (e, data) {
      const timestamp = new Date().getTime();
      data.files = data.files.map(file => {
        const nameParts = file.name.split('.');
        if (nameParts.length > 1) {
          const ext = nameParts.pop();
          const baseName = nameParts.join('.');
          const newName = `${baseName}-${timestamp}.${ext}`;
          return new File([file], newName, { type: file.type });
        } else {
          // Fallback in case there's no extension
          const newName = `${file.name}-${timestamp}`;
          return new File([file], newName, { type: file.type });
        }
      });
      // The default transport serializes the whole form. A bare INPUT has
      // no form, and a shared form can have several different directories.
      var tmp_files_dir = widget.prev('input[name="tmp_upload_dir"]').val();
      if (!tmp_files_dir && widget.closest('.shadow-content').length) {
        tmp_files_dir = $('#tmp_files_dir').val();
      }
      data.formData = [{name: 'tmp_upload_dir', value: tmp_files_dir}];
      data.url = window.location.pathname;
      // Access the file input element
      var fileInputElement = $(this).find('input[type="file"]').get(0);
      // Check if the file input has the 'multiple' attribute
      const hasMultipleAttribute = fileInputElement.hasAttribute('multiple');
      
      var file = data.files[0];
      // Check max_file_size attribute (or default 12 MB)
      var maxFileSizeAttr = fileInputElement ? fileInputElement.getAttribute('data-max_file_size') : null;
      var maxSizeBytes = maxFileSizeAttr ? parseInt(maxFileSizeAttr, 10) : (400 * 1024);
      if (file.size > maxSizeBytes) {
        if ($('#max-size-error-message').length) {
          $('#max-size-error-message').show();
        } else {
          var maxSizeKb = Math.round(maxSizeBytes / 1024);
          alert('Il file supera la dimensione massima consentita di ' + (maxSizeKb >= 1024 ? (maxSizeKb / 1024) + ' MB' : maxSizeKb + ' KB') + '.');
        }
        return;
      }
      var minResolutionAttr = fileInputElement.getAttribute('data-min_resolution');
      
      var maxResolutionAttr = fileInputElement.getAttribute('data-max_resolution');      
      
      $('#min-resolution-error-message').hide();
      $('#max-resolution-error-message').hide();
      $('#max-size-error-message').hide();
      if (minResolutionAttr || maxResolutionAttr) {
        var [minWidth, minHeight] = minResolutionAttr.split('*').map(Number);
        var [maxWidth, maxHeight] = maxResolutionAttr.split('*').map(Number);

        // Create an image element to check dimensions
        var img = new Image();
        img.src = URL.createObjectURL(file);
        const elementContext = $(this);
        img.onload = function () {
          if (minResolutionAttr && (img.width < minWidth || img.height < minHeight)) {
            $('#min-resolution-error-message').show();
            return;
          }          
          if (maxResolutionAttr &&(img.width > maxWidth || img.height > maxHeight)) {
            $('#max-resolution-error-message').show();
            return;
          }          
          // If resolution is valid, proceed to handle the file upload
          handleFileUpload(data, tmp_files_dir, hasMultipleAttribute, elementContext);
        };
      } else {
        handleFileUpload(data, tmp_files_dir, hasMultipleAttribute, $(this));
      }
    },

    progress: function (e, data) {
      var progress = parseInt(data.loaded / data.total * 100, 10);
      if (data.context.hasClass('page-upload')) {
        data.context.find('progress').val(progress);
        return;
      }
      var red = 200 - (progress * 2);
      var green = (progress * 2);
      data.context.find('input').val(progress).css('width', progress + '%').css('background', 'rgb(' + red + ',' + green + ',0)').change();

      if (progress == 100) {
        data.context.removeClass('working');
        data.context.find('.progress-wrapper').hide();
        $(document).trigger('refresh');
      }
    },

    fail: function (e, data) {
      data.context.addClass('error');
    }

  });

  function handleFileUpload(data, tmp_files_dir, hasMultipleAttribute, elementContext) {
    if (!elementContext.closest('.shadow-content').length) {
      submitPageUpload(data, tmp_files_dir, hasMultipleAttribute);
      return;
    }

    // TODO: should use a normal QTAG.
    var tpl = $('' +
      '<li class="working file-list-item list-item-file_admin">' +
      '<span class="file-link-item">' +
      '<span class="file-preview"></span>' +
      '<a class="file-link" target="_blank" data-filenew="true" data-filename="' + (data.files[0].name) + '" href="/tmp/' + tmp_files_dir + '/' + (data.files[0].name) + '">' + (data.files[0].name) + "</a>" +
      '</span>' +
      '<span class="progress-wrapper">' +
      '<input type="text" value="0" data-width="20" data-height="20" />' +
      '</span>' +
      '<span class="file-qtag"></span>' +
      '</li>');

    var ul = $(elementContext).closest('.shadow-content').find('ul.list');

    if (!hasMultipleAttribute) {
      ul.children().hide();
    }
    data.context = tpl.appendTo(ul);
    tpl.find('input').knob();

    tpl.find('.progress').click(function () {
      if (tpl.hasClass('working')) {
        jqXHR.abort();
      }
      tpl.fadeOut(function () {
        tpl.remove();
      });
    });

    if (data.files?.length) {
      files.push(data.files[data.files.length - 1]);
    }

    var jqXHR = data.submit();
  }

  // A plain INPUT needs neither a Shadow nor a separate FILES_ADMIN list.
  function submitPageUpload(data, directory, multiple) {
    var list = widget.next('ul.upload-results');
    if (!list.length) {
      list = $('<ul>', {class: 'upload-results', 'aria-live': 'polite'}).insertAfter(widget);
    }
    if (!multiple) list.empty();
    var name = data.files[0].name;
    var row = $('<li>', {class: 'page-upload', text: name}).appendTo(list);
    $('<progress>', {max: 100, value: 0}).appendTo(row);
    data.context = row;

    function failed() {
      row.addClass('error').text(name + ' (upload failed)');
    }

    // FileObject::checkUploads can report a rejected file with HTTP 200.
    data.submit().done(function (result) {
      if (!result || result.status !== 'success') return failed();
      row.empty();
      $('<a>', {
        href: '/tmp/' + encodeURIComponent(directory) + '/' + encodeURIComponent(name),
        text: name, target: '_blank', rel: 'noopener'
      }).appendTo(row);
      var field = widget.find('input[type="file"]').attr('name') || widget.closest('form').attr('id');
      $('<input>', {type: 'hidden', name: 'uploaded_file-' + field + '-' + name, value: name}).appendTo(row);
    }).fail(failed);
  }
}

$(document).on('drop dragover', function (e) {
  e.preventDefault();
});


// Initialize button events for file table admin.
var refreshFileActions = function (fileElement, justView = false, deleteAction = true, thumbnailAction = true) {
  var filename = fileElement.find('.file-link').data('filename');
  var formname = fileElement.closest('.shadow-content').find('form').attr('id');
  var inputFileInsideForm = fileElement.closest('.shadow-content').find('form').find('input[type="file"]');
  // Check if inputFileInsideForm has the 'multiple' attribute
  hasMultipleAttribute= inputFileInsideForm.attr('multiple') !== undefined;
 
  if (fileElement.find('.file-preview').length) {
    fileElement.prepend('<input type="hidden" class="file-name" name="uploaded_file' + '-' + formname + '-' + filename + '" value="' + filename + '" >');
  }
  if(!justView){
     /**
   * Open manage file settings form on mouse enter.
   */
  fileElement.on('mouseenter', function () {
    if ($(this).hasClass('is-editing')) {
      return;
    }
    $(this).addClass('is-editing');

    // Create file actions.
    if (!$(this).find('.file-actions').length) {
      var actionsButtons= '<div class="file-actions">';
      if(thumbnailAction && hasMultipleAttribute && inputFileInsideForm.attr('thumbnail') !== 'false'){
        actionsButtons += '<input type="button" class="set-thumbnail" data-filename="' + filename + '" value="" />';
      }
      if(deleteAction){
        actionsButtons += '<input type="button" class="delete-file" value="delete file" />';
      }
      actionsButtons +='</div>';
      // Append file actions to manage files.
      $(this).append(actionsButtons);
      
    }

    // Initialize set thumbnail buttons.
    $('.set-thumbnail').on('click', function () {
      if (!($(this).hasClass('selected-thumbnail'))) {
        $('#edit_thumbnail').val($(this).data('filename'));
      }
      else {
        $('#edit_thumbnail').val('');
      }
      refreshThumbnail();
      return false;
    });

    // Initialize file delete buttons.
    $('.delete-file').on('click', function () {
      var filelink = $(this).parents('li').find('.file-link');
      var filepath = filelink.data('filename');
      var parent = $(this).closest('li');
      if (confirm('Are you sure you want to delete this file? \n' + filepath)) {        
        var node_name = ($(this).closest('.list').data('node'));
        var delete_url = "/" + node_name + "/?file_delete=" + filepath;
        // A file not saved yet waits in the form's upload directory.
        if (filelink.data('filenew') != undefined) {
          delete_url += '&tmp_upload_dir=' + encodeURIComponent($('#tmp_files_dir').val());
        }

        $.ajax({
          url: delete_url,
          type: 'POST',
          success: function () {
            parent.fadeOut('slow');
          },
          error: function () {
            alert("Error while deleting file. Aborting.");
          }
        });
      }
      return false;
    });

    refreshThumbnail();
  }).on('mouseleave', function () {
    $(this).removeClass('is-editing');
    $(this).find('.file-actions').remove();
  });
  }

};


var refreshThumbnail = function () {

  var thumb_href = $('#edit_thumbnail').val();

  $('.set-thumbnail').val('set as thumbnail');
  $('.selected-thumbnail').removeClass('selected-thumbnail');
  $('a[data-filename="' + thumb_href + '"]').addClass('selected-thumbnail').closest('.list-item-file_admin').find('.set-thumbnail').val('unset as thumbnail').addClass('selected-thumbnail');
}


$(document).on('refresh.quantaFile', function () {
  $('.upload-files').has('input[type="file"]').each(bindFileInput);
  $('.list-item-file_admin').each(function () {
        refreshFileActions($(this),$(this).parent().hasClass('just-view'), $(this).parent().hasClass('delete-action'), $(this).parent().hasClass('thumbnail-action'));
        refreshThumbnail();
    
});

  $('.list-file_admin').each(function () {
    $(this).sortable({
      handle: '.sort-handle',
      update: function (e) {
      },
      start: function (e) {
      },
      stop: function (e) {
      }
    });
  });

  var node_name = $('#edit_path').val();
  var tmp_files_dir = ($('#tmp_files_dir').val());

  $('.file-preview').each(function () {
    var filelink = $(this).parent().find('.file-link');
    var filename = filelink.data('filename');
    var params = (filelink.data('filenew') != undefined) ? {tmp_path: tmp_files_dir} : {node: node_name};
    params.file = filename;
    $(this).load('/qtag/file-preview/?' + $.param(params));
    $(this).off('click').click(imageToggleZoom);
  });

  //TODO: I don't know what the purpose of [FILE_QTAG_SUGGESTION|] is It only displays incorrect data, but the name is displayed correctly elsewhere
  //TODO: remove this 
  // $('.file-qtag').each(function () {
  //   var filelink = $(this).parent().find('.file-link');
  //   var filename = filelink.data('filename');
  //   var tag_attr = (filelink.data('filenew') != undefined) ? ('tmp_path=' + tmp_files_dir) : ('node=' + node_name);
  //   var qtag_suggestion = '/qtag/[FILE_QTAG_SUGGESTION|' + tag_attr + ':' + encodeURIComponent(filename) + ']';
  //   $(this).load(qtag_suggestion);
  // });
});
function imageToggleZoom() {
  const image = $(this).find('img');
  if (!image.length) return;
  if (image.hasClass('zoomed')) {
    // Trigger zoom-out animation
    image.addClass('removing').removeClass('zoomed');
    
    // Reset after the animation to avoid stacking animations
    setTimeout(() => image.removeClass('removing'), 400);
  } else {
    // Trigger zoom-in animation
    image.addClass('zoomed');
  }
}
$(document).bind('shadow_save', function () {
  $('.progressBar').each(function () {
    if ($(this).val() != 100) {
      shadowConfirmClose = confirm('Upload of files still in progress. Are you sure you want to save?');
    }
  });
  var files = $('.shadow-content .upload-files').map(function () {
    return $(this).data('shadowUploads');
  }).get();
  if(files.length){
     // Dispatch a custom event when the form submission
    var event = new CustomEvent('fileSubmission', {
      detail: {
          files: files
      }
    });
    document.dispatchEvent(event);
  }
});
