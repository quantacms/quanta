<?php
namespace Quanta\Common;

/**
 * Implements hook_shadow_FORMID_form().
 *
 * @param Environment $env
 *   The Environment.
 * @param array $vars
 *   An array of variables.
 */
function file_shadow_file_form(Environment $env, array $vars) {
  /** @var Shadow $shadow */
  $shadow = $vars['shadow'];
  if ($shadow->mayManageNode()) {
    $vars['shadow']->addTab('manage files', file_get_contents($env->getModulePath('file') . '/tpl/upload_form.html'), 2);
  }
}

function file_shadow_simple_file_form(Environment $env, array $vars) {
  /** @var Shadow $shadow */
  $shadow = $vars['shadow'];
  if ($shadow->mayManageNode()) {
    $vars['shadow']->addTab('manage files', file_get_contents($env->getModulePath('file') . '/tpl/simple_upload_form.html'), 2);
    $vars['shadow']->setTitle('[RESOLUTION_MESSAGE|min={SHADOW:min_resolution}|max={SHADOW:max_resolution}]');
  }
}

/**
 * Inline editors can change only these file slots. TRUE means an ordered list.
 */
const INLINE_FILE_FIELDS = ['thumbnail' => FALSE, 'avatar' => FALSE, 'gallery' => TRUE, 'files' => TRUE];

/**
 * A single-panel EDIT link, paired with node_form for the normal save action.
 * [EDIT|widget=single|components=inline_file_form,node_form|file_field=avatar|title=Replace avatar:home]
 * Use thumbnail for a cover image, or gallery for several ordered attachments.
 */
function file_shadow_inline_file_form(Environment $env, array $vars) {
  $shadow = $vars['shadow'];
  $field = $shadow->getData('file_field');
  if (!is_string($field) || !isset(INLINE_FILE_FIELDS[$field]) || !$shadow->mayManageNode(Node::NODE_ACTION_EDIT)) {
    return;
  }
  $options = INLINE_FILE_FIELDS[$field] ? '' : '|single';
  if ($field !== 'thumbnail') {
    $options .= '|not-thumbnail';
  }
  $form = file_get_contents($env->getModulePath('file') . '/tpl/inline_upload_form.html');
  $shadow->setData('without_redirect', '1');
  $shadow->setTitle(INLINE_FILE_FIELDS[$field] ? '[TEXT:Manage files]' : '[TEXT:Replace file]');
  $shadow->addTab('manage files', str_replace('{FILE_OPTIONS}', $options, $form), 2);
}

/**
 * Save only confirmed uploads from this node's staging directory. Existing rows
 * express the requested order, so appending them all again duplicates a gallery.
 */
function file_save_inline_field(Environment $env, Node $node, array $data) {
  // A different editor of the same node may have files in this staging area.
  $node->setData('inline_uploads', []);
  $field = $data['inline_file_field'];
  if (!is_string($field) || !isset(INLINE_FILE_FIELDS[$field])) {
    return;
  }
  $multiple = INLINE_FILE_FIELDS[$field];
  $previous = (array) $node->getAttributeJSON($field, FALSE);
  $directory = $node->getData('tmp_files_dir');
  $path = FileObject::uploadDirIsFor($env, $directory, $node) && FileObject::canUploadTo($env, $directory)
    ? FileObject::uploadDirPath($env, $directory) : NULL;
  $prefix = 'uploaded_file-' . $field . '-';
  $ordered = [];
  $uploads = [];
  foreach (array_keys($data) as $key) {
    if (!str_starts_with($key, $prefix)) {
      continue;
    }
    $file = substr($key, strlen($prefix));
    if ($multiple && in_array($file, $previous, TRUE)) {
      $ordered[] = $file;
    }
    elseif ($path !== NULL && !is_link($path) && $file !== '' && basename($file) === $file &&
      is_file($path . '/' . $file) && !is_link($path . '/' . $file)) {
      $uploads[] = $file;
      $ordered[] = Api::normalizeFilePath($file);
    }
  }
  if (!$ordered) {
    return;
  }
  $node->setData('inline_uploads', $multiple ? $uploads : array_slice($uploads, -1));
  if ($multiple) {
    // A file absent from the view (e.g. not available for preview) is not a deletion.
    $node->setAttributeJSON($field, array_values(array_unique(array_merge($ordered, $previous))));
  }
  elseif ($field === 'thumbnail') {
    $node->setThumbnail(end($ordered));
  }
  else {
    $node->setAttributeJSON($field, end($ordered));
  }
}

/**
 * Implements hook_load_includes().
 *
 * @param Environment $env
 *   The Environment.
 * @param array $vars
 *   An array of variables.
 */
function file_load_includes(Environment $env, array $vars) {
  $module_path = $env->getModulePath('file');
  $env->addInclude($module_path . '/assets/css/file.css');
}

/**
 * Implements hook_init().
 *
 * @param Environment $env
 *   The Environment.
 * @param array $vars
 *   An array of variables.
 */
function file_init(Environment $env, array $vars) {
  // There is a request to upload a file.
  // TODO: move in actions / factory?
  if (!empty($_FILES)) {
    FileObject::checkUploads($env);
    exit();
  }

  // There is a request to delete a file.
  // TODO: move in actions / factory?
  if (isset($_REQUEST[\Quanta\Common\Node::NODE_ACTION_DELETE_FILE])) {
    // It deletes, so only a POST sent as an XMLHttpRequest: a page on another
    // site can send neither without a CORS preflight that is never granted.
    $xhr = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';
    if ($_SERVER['REQUEST_METHOD'] != 'POST' || !$xhr) {
      http_response_code(405);
      header('Allow: POST');
      exit();
    }
    $node = NodeFactory::current($env);
    $file_name = $_REQUEST[\Quanta\Common\Node::NODE_ACTION_DELETE_FILE];
    if (is_string($file_name)) {
      $split_file_to_delete = explode('/', $file_name);
      $file_name = $split_file_to_delete[count($split_file_to_delete) - 1];
    }
    if (!FileObject::isDeletableFileName($file_name)) {
      http_response_code(400);
      exit();
    }
    // A file of the node.
    if ($node->exists && is_file($node->path . '/' . $file_name)) {
      if (!FileObject::deleteFile($node, $file_name)) {
        http_response_code(403);
      }
      exit();
    }
    // A file still waiting in the form's upload directory. A new node's form
    // names it: the new node has no page to ask from.
    $tmp_dir_name = isset($_REQUEST['tmp_upload_dir']) ? $_REQUEST['tmp_upload_dir'] : $node->getTmpFilesDir();
    $tmp_dir = FileObject::uploadDirPath($env, $tmp_dir_name);
    if ($tmp_dir === NULL || !is_file($tmp_dir . '/' . $file_name)) {
      http_response_code(404);
    }
    elseif (!FileObject::canUploadTo($env, $tmp_dir_name)) {
      http_response_code(403);
    }
    else {
      unlink($tmp_dir . '/' . $file_name);
    }
    exit();
  }
}

/**
 * Implements hook_node_presave().
 *
 * Saves all files uploaded on the node.
 *
 * @param Environment $env
 *   The Environment.
 * @param $vars
 *   An array of variables.
 */
function file_node_presave(Environment $env, array $vars) {
  /** @var Node $node */
  $node = $vars['node'];
  $data = $vars['data'];
  if (isset($data['inline_file_field'])) {
    file_save_inline_field($env, $node, $data);
    return;
  }
  $set_auto_thumbnail = isset($data['set_auto_thumbnail']) && $data['set_auto_thumbnail'] ? true : false;

  $uploaded_files = [];
  $isMultiple= !isset($data['single_file']) || (isset($data['single_file']) && empty($data['single_file']->value));
  $setAsThumbnail = !$isMultiple && $data['set_as_thumbnail']->value;
  // Walk through uploaded files.
  foreach ($data as $label => $name) {
    $exp = explode('-', $label);
    if (array_shift($exp) == 'uploaded_file') {
      $form_name = array_shift($exp);
      $file = implode('-', $exp);
      $uploaded_files[$form_name][] = Api::normalizeFilePath($file);
    }
  }

  //
  foreach ($uploaded_files as $form_name => $uploaded_file_list) {
    if($isMultiple){
      $old_files = $node->json->{$form_name};
      if(!empty($old_files)){
        $old_files = is_array( $old_files ) ? $old_files : [$old_files];
        $uploaded_file_list = array_merge($old_files, $uploaded_file_list);
      }
    }
    // Save list of uploaded files for this file field in json.
    $node->json->{$form_name} = $isMultiple ? $uploaded_file_list : $uploaded_file_list[count($uploaded_file_list) - 1];
    if($setAsThumbnail){
      $node->setThumbnail($uploaded_file_list[count($uploaded_file_list) - 1]);
    }
  }
   // set thumbnail in case multiple files and no thumbnail
   if ($set_auto_thumbnail && $isMultiple && empty($node->json->thumbnail) && !empty($uploaded_file_list[0])) {
    $node->setThumbnail($uploaded_file_list[0]);
  }
}

/**
 * Implements hook_node_save().
 *
 * Saves all files uploaded on the node.
 *
 * @param Environment $env
 *   The Environment.
 * @param $vars
 *   An array of variables.
 */
function file_node_after_save(Environment $env, array &$vars) {
  // TODO: move in File or create FileFactory module.
  /** @var Node $node */
  $node = $vars['node'];
  $uploaded_files = array();
  // Only a directory this session was issued for this node, and only for a
  // user who may still upload to it: a save is not always an authorized
  // add or edit of the node, and the files get published in it.
  $tmp_dir_name = $node->getData('tmp_files_dir');
  if (FileObject::uploadDirIsFor($env, $tmp_dir_name, $node) && FileObject::canUploadTo($env, $tmp_dir_name)) {
  $tmp_dir = FileObject::uploadDirPath($env, $tmp_dir_name);
  if (is_dir($tmp_dir) && !is_link($tmp_dir)) {
    $tmp_files = $env->scanDirectory($tmp_dir);
    $selected = $node->getData('inline_uploads');
    if (is_array($selected)) {
      $tmp_files = array_intersect($tmp_files, $selected);
    }
    foreach ($tmp_files as $file) {
      $tmp_file_path = $tmp_dir . '/' . $file;

      $fileobj = new FileObject($env, $tmp_file_path, $node);
      // Check that uploaded files are valid.
      if (!$fileobj->isPublic()) {
        new Message($env, t('The file <b>@file</b> has an invalid name and could not be uploaded. Please use a different name.', array('@file' => $file)), \Quanta\Common\Message::MESSAGE_WARNING);
      }
      elseif (is_file($tmp_file_path) && !is_link($tmp_file_path)) {
        $normalize_file_path = Api::normalizeFilePath($file);
        copy($tmp_file_path, $node->path . '/' . $normalize_file_path);
        $uploaded_files []= $normalize_file_path;
        unlink($tmp_file_path);
        
      }
      else {
        new Message($env, t('The file <b>@file</b> is invalid and could not be uploaded.', array('@file' => $file)), \Quanta\Common\Message::MESSAGE_WARNING);
      }
    }
    $vars['uploaded_files'] = $uploaded_files;
    if (!is_array($selected) || !$env->scanDirectory($tmp_dir)) {
      rmdir($tmp_dir);
    }
  }
  }
}

/**
 * Implements hook_page_init().
 *
 * @param Environment $env
 *   The Environment.
 * @param array $vars
 *   An array of variables.
 */
function file_page_init(Environment $env, array $vars) {
  // If a Shadow is open, initialize file upload libraries.
	if (Shadow::isOpen($env)) {
    /** @var Page $page */
    $page = $vars['page'];
    // TODO: print is not a good approach.
    $attributes = array('file_inline' => TRUE, 'refresh' => TRUE, 'module' => 'file');
    print new \Quanta\Qtags\Js($env, $attributes, '/assets/js/jquery.knob.js');
    print new \Quanta\Qtags\Js($env, $attributes, '/assets/js/jquery.iframe-transport.js');
    print new \Quanta\Qtags\Js($env, $attributes, '/assets/js/jquery.fileupload.js');
    print new \Quanta\Qtags\Js($env, $attributes, '/assets/js/file-upload.js');
  }
}


function file_shadow_preview_img($env, $vars) {
  // The image's node, as the FILE_OPERATIONS tag that opens this requires.
  $img_node_name = $vars['shadow']->getData('img_node');
  $img_node = (is_string($img_node_name) && $img_node_name !== '') ? NodeFactory::load($env, $img_node_name) : NULL;
  $can_edit = $img_node !== NULL && $img_node->exists && !UserFactory::current($env)->isAnonymous()
    && NodeAccess::check($env, Node::NODE_ACTION_EDIT, array('node' => $img_node));
  if (!$can_edit) {
    return;
  }
	$vars['shadow']->addTab('Preview', file_get_contents($env->getModulePath('file') . '/tpl/preview_img.inc'), 2);
	$vars['shadow']->addButton('set_as_thumbnail', t('Imposta come principale'));
	$vars['shadow']->addButton('delete_img', t('Elimina'));
  $vars['shadow']->setTitle('[TEXT|tag=file-operations:Operazioni sulle immagini]');
}

function file_file_operations_form_after_submit($env, $vars){
	$response = new \stdClass();
	$success = true;
	$errors = array();
	http_response_code(200);
  $form_state = $vars['form_state'];
	$action = $form_state->getData('action_type');
	$node_name = $form_state->getData('img_node');
	$img_name = $form_state->getData('img');
	$img_key = $form_state->getData('img_key');
	$current_url = $form_state->getData('current_url');
  $refuse = function ($code, $message) use ($action, $img_name) {
    http_response_code($code);
    exit(json_encode(array(
      'success' => FALSE,
      'img' => $img_name,
      'action_type' => $action,
      'shadowErrors' => json_encode(array('error-message' => $message)),
    )));
  };
  // It changes a node and deletes its files, so only a POST sent as an
  // XMLHttpRequest, as the form's script sends it: a page on another site
  // can send neither without a CORS preflight that is never granted.
  $xhr = isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';
  if ($_SERVER['REQUEST_METHOD'] != 'POST' || !$xhr) {
    header('Allow: POST');
    $refuse(405, 'Method not allowed');
  }
  // Only a logged-in editor of the node, as the FILE_OPERATIONS tag that
  // offers these actions requires. The node is saved in the neutral
  // language, so it is loaded in it too, without falling back to a
  // translation that would then be written over the neutral record.
  $node = (is_string($node_name) && $node_name !== '') ? NodeFactory::load($env, $node_name, Localization::LANGUAGE_NEUTRAL, TRUE, 'Node', FALSE) : NULL;
  $can_edit = $node !== NULL && $node->exists && !$node->isForbidden() && !UserFactory::current($env)->isAnonymous()
    && NodeAccess::check($env, Node::NODE_ACTION_EDIT, array('node' => $node));
  if (!$can_edit) {
    $refuse(403, 'Forbidden');
  }
  // And only on one of its attachments: never a path, the node's record,
  // a template, code or a hidden file.
  if (!FileObject::isDeletableFileName($img_name) || !is_file($node->getPath() . '/' . $img_name)) {
    $refuse(400, 'Image file does not exist on the server');
  }
	$img_path = $node->getPath() . '/' . $img_name;
	$node_files = !empty($node->getAttributeJSON('files')) ? $node->getAttributeJSON('files') : array();
	$node_files = !is_array($node_files) ? array($node_files) : $node_files;

	switch ($action) {
		case 'set_as_thumbnail':
				$node->setThumbnail($img_name);
				$node->setLanguage(\Quanta\Common\Localization::LANGUAGE_NEUTRAL);
				$node->save();
			break;

		case 'delete_img':
			if (file_exists($img_path)) {
				// Attempt to delete the file
				if (unlink($img_path)) {
					if(in_array($img_name,$node_files)){
						  // Remove the image from the array
						$node_files = array_filter($node_files, function($file) use ($img_name) {
							return $file !== $img_name;
						});
						// Re-index the array to remove any gaps in the numeric keys
						$node_files = array_values($node_files);
						$node->setAttributeJSON('files', $node_files);
					}
					if($node->getThumbnail() == $img_name){
						$node->setThumbnail(null);
					}
          // The form may name the field that holds the image, as a name or
          // a list of names. Only this image is taken out of it: a field that
          // holds anything else, such as the node's permissions, is kept.
          $img_field = (is_string($img_key) && $img_key !== '' && isset($node->json->{$img_key})) ? $node->json->{$img_key} : NULL;
          if ($img_field === $img_name) {
            $node->removeAttributeJSON($img_key);
          } elseif (is_array($img_field) && in_array($img_name, $img_field, TRUE)) {
            $img_field = array_values(array_filter($img_field, function ($file) use ($img_name) {
              return $file !== $img_name;
            }));
            if (empty($img_field)) {
              $node->removeAttributeJSON($img_key);
            } else {
              $node->setAttributeJSON($img_key, $img_field);
            }
          }
					$node->setLanguage(\Quanta\Common\Localization::LANGUAGE_NEUTRAL);
					$node->save();
				} else {
					$success = false;
					$errors['error-message'] = 'Failed to delete the image file from the server';
				}
			} else {
				$success = false;
				$errors['error-message'] = 'Image file does not exist on the server';
			}
			break;
		
		default:
			$success = false;
			$errors ['error-message']= 'Invalid action type';
			break;
	}
  $response->success = $success;
  $response->img = $img_name;
  $response->action_type = $action;
	if(!$success){
		http_response_code(400);
		$response->shadowErrors = json_encode($errors);
	}
	$response_json = json_encode($response);
	exit($response_json);
}

/**
 * Implements hook_qtag_request().
 *
 * GET /qtag/file-preview/?file=<name>&node=<node> previews a file of a node
 * in the node's edit form, so it needs edit access to the node.
 * GET /qtag/file-preview/?file=<name>&tmp_path=<dir> previews one just
 * uploaded into the form's temporary upload directory.
 *
 * @param Environment $env
 *   The Environment.
 * @param array $vars
 *   The request: 'endpoint', and 'handled' to set when answering it.
 */
function file_qtag_request(Environment $env, array &$vars) {
  if ($vars['endpoint'] != 'file-preview') {
    return;
  }
  $vars['handled'] = TRUE;
  $params = $env->query_params;
  // A file name or a directory name: one plain name, never a path.
  $plain = function ($name) {
    return is_string($name) && $name !== '' && $name[0] !== '.'
      && !preg_match('/[\/\\\\\x00-\x1f\x7f]/', $name);
  };
  if (!$plain(isset($params['file']) ? $params['file'] : NULL)) {
    http_response_code(404);
    return;
  }
  $attributes = array();
  if (isset($params['node']) && is_string($params['node']) && $params['node'] !== '') {
    $node = NodeFactory::load($env, $params['node']);
    if (!$node->exists || !NodeAccess::check($env, Node::NODE_ACTION_EDIT, array('node' => $node))) {
      http_response_code(403);
      return;
    }
    $attributes['node'] = $node->getName();
  } elseif (isset($params['tmp_path']) && $plain($params['tmp_path']) && is_dir($env->dir['tmp_files'] . '/' . $params['tmp_path'])) {
    $attributes['tmp_path'] = $params['tmp_path'];
  } else {
    http_response_code(404);
    return;
  }
  header('Content-Type: text/html; charset=utf-8');
  // Rendered once: its output is not evaluated as markup again.
  print new \Quanta\Qtags\FilePreview($env, $attributes, $params['file'], 'FILE_PREVIEW');
}
