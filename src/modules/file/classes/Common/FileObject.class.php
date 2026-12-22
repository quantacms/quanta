<?php
namespace Quanta\Common;

/**
 * Class File
 *
 * This class represents a File (of any type).
 */
class FileObject extends DataContainer {
  const FILE_RENDER_NAME = 'file_render_text';
  const FILE_RENDER_LINK = 'file_render_link';
  const FILE_RENDER_PATH = 'file_render_path';
  // Session key of the upload directories issued to this session.
  const UPLOAD_DIRS_SESSION_KEY = 'file_upload_dirs';
  // How many upload directories a session keeps; the oldest are forgotten.
  const UPLOAD_DIRS_MAX = 50;
  /** @var string $name */
  public $name;
  /** @var string $filename */
  public $filename;
  /** @var string $path */
  public $path;
  /** @var string $extension */
  public $extension;
  /** @var string $type */
  public $type;
  /** @var boolean $exists */
  public $exists;
  /** @var double $size */
  public $size;
  /** @var Node $node */
  public $node;
  /** @var string $external */
  public $external = FALSE;



  /**
   * File object constructor.
   *
   * @param Environment $env
   *   The Environment.
   *
   * @param string $file_path
   *   The file path.
   *
   * @param Node $node
   *   The node containing the file.
   *
   * @param string $name
   *   An optional custom name to assign to the file.
   */
  public function __construct(&$env, $file_path, $node = NULL, $name = NULL) {
    $this->env = $env;
    // Check for external file.
    if (($file_path != NULL) && (strpos($file_path, '/') !== FALSE)) {
      $this->external = TRUE;
      $this->setNode(NodeFactory::current($env));

    }
    elseif (empty($node)) {
      $this->setNode(NodeFactory::current($env));
    }
    else {
      $this->setNode($node);
    }
    $this->setFileName($name);
    $this->setPath($file_path);
    if ($file_path == NULL) {
      $this->exists = FALSE;
    }
    else {
      $exp = explode('.', $file_path);
      $this->setExtension(strtolower($exp[count($exp) - 1]));
      $this->setName (($name == NULL) ? $file_path : $name);
      $this->setType(FileObject::getFileType($this->extension));
      $this->exists = is_file($this->getRealPath());
    }
  }
  /**
   * Check if the file is public (meaning it can be viewed / downloaded).
   *
   * @return bool
   *   Returns true if the file can be viewed / downloaded.
   */
  public function isPublic() {
    // TODO: implement real "public" check for the files.
    $is_public =
      ($this->getType() != 'swap') &&
      ($this->extension != 'html') &&
      ($this->extension != 'json') &&
      ($this->name != '');
    return $is_public;
  }


  /**
   * Get the file's size.
   *
   * @return float
   *   The file's size.
   */
  public function getFileSize() {
    $this->size = filesize($this->path);
    return $this->size;
  }

  /**
   * Gets the file's type.
   *
   * @return string
   *   The file's type.
   */
  public function getType() {
    return $this->type;
  }

  /**
   * Sets the file's type.
   *
   * @param string $file_type
   *   The file's type.
   */
  public function setType($file_type) {
    $this->type = $file_type;
  }

  /**
   * Gets the file's path.
   *
   * @return string
   *   The file's path.
   */
  public function getPath() {
    return $this->path;
  }

  /**
   * Sets the file's path.
   *
   * @param string $path
   *   The file's path.
   */
  public function setPath($path) {
    $this->path = $path;
  }

  /**
   * Get the file's "real" system path.
   *
   * @return string
   *   The file full system path.
   */
  public function getRealPath() {
    return ($this->external) ? $this->path : ($this->node->path . '/' . $this->getPath());
  }

  /**
   * Gets the file's relative system path.
   *
   * @return string
   *   The full file's relative system path..
   */
  public function getRelativePath() {
	  return str_replace($this->env->dir['src'], '', $this->getRealPath());
	}

  /**
   * Gets the file's extension.
   *
   * @return string
   *   The file's extension.
   */
  public function getExtension() {
    return $this->extension;
  }

  /**
   * Sets the file's extension.
   *
   * @param string $extension
   *   The file's extension.
   */
  public function setExtension($extension) {
    $this->extension = $extension;
  }

  /**
   * Determine the file "type" from its extension.
   *
   * @param string $extension
   *   The file's extension.
   *
   * @return string
   *   The file type.
   */
  static function getFileType($extension) {
    switch ($extension) {
      case 'jpg':
      case 'png':
      case 'svg':
      case 'bmp':
      case 'gif':
      case 'jpeg':
      case 'ico':
      case 'raw':
      case 'webp':
        $type = 'image';
        break;

      case 'mp3':
      case 'wav':
      case 'm4a':
      case 'wma':
        $type = 'audio';
        break;

      case 'avi':
      case 'mov':
      case 'mp4':
      case 'mpg':
      case 'mpeg':
        $type = 'video';
        break;

      case 'html':
      case 'htm':
        $type = 'html';
        break;

      case 'doc':
      case 'odt':
      case 'docx':
      case 'txt':
      case 'rtf':
        $type = 'document';
        break;

      case 'pdf':
        $type = 'pdf';
        break;

      case 'xls':
      case 'xlsx':
      case 'xml':
        $type = 'sheet';
        break;

      case 'zip':
      case 'tex':
      case 'rar':
      case 'gz':
      case 'tar':
      case '7z':
        $type = 'archive';
        break;

      case 'swp':
        $type = 'swap';
        break;

      case 'csv':
        $type = 'csv';
        break;

      default:
        $type = 'data';
        break;
    }
    return $type;
  }

  /**
   * Renders the file as HTML.
   *
   * @param string $mode
   *   The rendering mode.
   *
   * @return string
   *   The rendered HTML version of the file.
   */
  public function render($mode = self::FILE_RENDER_LINK) {
    switch ($mode) {

      case self::FILE_RENDER_PATH:
        $render = $this->getPath();
        break;

      case self::FILE_RENDER_NAME:
        $render = $this->getName();
      break;

      case self::FILE_RENDER_LINK:
      default:
        $render = '<a href="' . $this->path . '">' . $this->getName() . '</a>';
        break;
    }
    return $render;
  }

  /**
   * Gets the file's name.
   *
   * @return string
   *   The file's name.
   */
  public function getName() {
    return $this->name;
  }

  /**
   * Sets the file's name.
   *
   * @param string $name
   *   The file's name.
   */
  public function setName($name) {
    $this->name = $name;
  }

  /**
   * The upload directory for a node's form, in this session.
   *
   * A form's uploads wait in a temporary directory until the node is saved.
   * The server names it, at random, for one node and the session that was
   * shown the node's form, and remembers that in the session. A request then
   * names it only by that name, which other sessions can neither guess nor
   * use, never by a path.
   *
   * @param Environment $env
   *   The Environment.
   * @param Node $node
   *   The node being edited, or the new node being added.
   *
   * @return string|null
   *   The directory's name, or NULL without a session.
   */
  public static function uploadDirFor(Environment $env, Node $node) {
    if (session_status() !== PHP_SESSION_ACTIVE) {
      return NULL;
    }
    // A new node has no name yet: its uploads belong to where it is added.
    $father = $node->getFather();
    $owner = $node->isNew()
      ? array('father' => ($father instanceof Node) ? $father->getName() : NULL)
      : array('node' => $node->getName());
    $issued = self::issuedUploadDirs();
    $name = array_search($owner, $issued, TRUE);
    if ($name !== FALSE) {
      return (string) $name;
    }
    $name = bin2hex(random_bytes(16));
    $issued[$name] = $owner;
    $_SESSION[self::UPLOAD_DIRS_SESSION_KEY] = array_slice($issued, -self::UPLOAD_DIRS_MAX, NULL, TRUE);
    return $name;
  }

  /**
   * The path of an upload directory this session was issued.
   *
   * @param Environment $env
   *   The Environment.
   * @param mixed $name
   *   The directory's name, as a request gave it.
   *
   * @return string|null
   *   The directory's path, or NULL if this session wasn't issued that name.
   */
  public static function uploadDirPath(Environment $env, $name) {
    if (!is_string($name) || !preg_match('/^[0-9a-f]{32}$/', $name) || !isset(self::issuedUploadDirs()[$name])) {
      return NULL;
    }
    return $env->dir['tmp_files'] . '/' . $name;
  }

  /**
   * Whether an upload directory this session was issued is a node's.
   *
   * @param Environment $env
   *   The Environment.
   * @param mixed $name
   *   The directory's name, as a request gave it.
   * @param Node $node
   *   The node being saved.
   *
   * @return bool
   *   TRUE if it was issued for the node's form, or for adding a node where
   *   this one is.
   */
  public static function uploadDirIsFor(Environment $env, $name, Node $node) {
    if (self::uploadDirPath($env, $name) === NULL) {
      return FALSE;
    }
    $owner = self::issuedUploadDirs()[$name];
    if (!empty($owner['node'])) {
      return $owner['node'] === $node->getName();
    }
    $father = $node->getFather();
    return !empty($owner['father']) && ($father instanceof Node) && $owner['father'] === $father->getName();
  }

  /**
   * Whether the current user may put files in an upload directory.
   *
   * Checked again on every upload, not only when the form was shown: access
   * can change, and the form is not the only way to send a request.
   *
   * @param Environment $env
   *   The Environment.
   * @param string $name
   *   The directory's name.
   *
   * @return bool
   *   TRUE with edit access to its node, or add access where a new node is
   *   being added.
   */
  public static function canUploadTo(Environment $env, $name) {
    if (self::uploadDirPath($env, $name) === NULL) {
      return FALSE;
    }
    $owner = self::issuedUploadDirs()[$name];
    if (!empty($owner['node'])) {
      $node = NodeFactory::load($env, $owner['node']);
      return $node->exists && NodeAccess::check($env, Node::NODE_ACTION_EDIT, array('node' => $node));
    }
    if (!empty($owner['father'])) {
      $father = NodeFactory::load($env, $owner['father']);
      return $father->exists && NodeAccess::check($env, Node::NODE_ACTION_ADD, array('node' => $father));
    }
    return FALSE;
  }

  /**
   * The upload directories this session was issued.
   *
   * @return array
   *   Owners, keyed by directory name.
   */
  protected static function issuedUploadDirs() {
    $issued = isset($_SESSION[self::UPLOAD_DIRS_SESSION_KEY]) ? $_SESSION[self::UPLOAD_DIRS_SESSION_KEY] : NULL;
    return is_array($issued) ? $issued : array();
  }

  /**
   * Check the uploads being made to a node.
   *
   * @param Environment $env
   *   The Environment.
   */
  public static function checkUploads($env) {
    $allowed = array(
      'png',
      'jpg',
      'jpeg',
      'gif',
      'zip',
      'pdf',
      'mov',
      'rtf',
      'doc',
      'docx',
      'gz',
      'mp3',
      'mp4',
      'mov',
      'm4a',
      'm4u',
      'wma',
      'txt',
      'xls',
      'xlsx',
      'csv',
      'wav',
      'svg',
      'webp'
    );

    $dir_name = isset($_REQUEST['tmp_upload_dir']) ? $_REQUEST['tmp_upload_dir'] : NULL;
    if (!self::canUploadTo($env, $dir_name)) {
      http_response_code(403);
      echo '{"status":"error"}';
      exit;
    }
    $upload_dir = self::uploadDirPath($env, $dir_name);
    if (!is_dir($upload_dir)) {
      mkdir($upload_dir, 0755, TRUE);
    }

    foreach ($_FILES as $uploaded_file_name => $uploaded_file) {
      // Check all the uploaded files.
      if ($uploaded_file['error'] == 0) {
        $filename = pathinfo($uploaded_file['name'], PATHINFO_FILENAME);
        $extension = pathinfo($uploaded_file['name'], PATHINFO_EXTENSION);
        if (!in_array(strtolower($extension), $allowed)) {
          echo '{"status":"error"}';
          exit;
        }
        // An upload never replaces a file: not one already waiting here.
        $target = $upload_dir . '/' . $filename . '.' . $extension;
        if ($filename === '' || file_exists($target)) {
          echo '{"status":"error"}';
          exit;
        }
        // Move the uploaded file to the temporary directory..
        if (move_uploaded_file($uploaded_file['tmp_name'], $target)) {
          echo '{"status":"success"}';
          exit;
        }
      }
    }

    echo '{"status":"error"}';
    exit;
  }

  /**
   * Gets the File name.
   *
   * @return string
   *   The file name.
   */
  public function getFileName() {
    return $this->filename;
  }

  /**
   * Sets the File name.
   *
   * @param $filename
   *   The file name.
   */
  public function setFileName($filename) {
    $this->filename = $filename;
  }

  /**
   * Gets the Node containing the file.
   *
   * @return Node
   *   The node.
   */
  public function getNode() {
    return $this->node;
  }

  /**
   * Sets the Node containing the file.
   *
   * @param Node $node
   *   The node.
   */
  public function setNode(Node $node) {
    $this->node = $node;
  }

  /**
   * Whether a name may be deleted from a node's directory.
   *
   * Only a node's attachments: never its record, its templates or code, nor
   * a hidden file, and only a plain name, never a path.
   *
   * @param mixed $name
   *   The file's name, as a request gave it.
   *
   * @return bool
   *   TRUE if it names an attachment.
   */
  public static function isDeletableFileName($name) {
    if (!is_string($name) || $name === '' || $name[0] === '.' || preg_match('/[\/\\\\\x00-\x1f\x7f]/', $name)) {
      return FALSE;
    }
    foreach (array('/^data(_[^.]*)?\.json/i', '/^tpl.*\.html$/i', '/\.(php\d?|phtml|phar|inc)$/i') as $kept) {
      if (preg_match($kept, $name)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Delete one of a node's attachments.
   *
   * @param Node $node
   *   The node.
   * @param string $file
   *   The file's name.
   *
   * @return bool
   *   TRUE if it was deleted; FALSE if the name is not an attachment, the
   *   file is missing, or the current user may not edit the node.
   */
  public static function deleteFile($node, $file) {
    if (!$node->exists || !self::isDeletableFileName($file) || !is_file($node->path . '/' . $file)) {
      return FALSE;
    }
    if (!NodeAccess::check($node->env, Node::NODE_ACTION_EDIT, array('node' => $node))) {
      new Message($node->env, t('Error: you have no permissions to delete files in this node'), Message::MESSAGE_ERROR);
      return FALSE;
    }
    return unlink($node->path . '/' . $file);
  }

   /**
   * Download the file.
   *
   */
  public function download(){
    // Read the very file the constructor checked. An external file is a path
    // that came from elsewhere, not a node's attachment: never hand it out.
    if ($this->external || !$this->exists) {
      return FALSE;
    }
    $file = $this->getRealPath();
    header('Pragma: public');
    header('Expires: 0');
    header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
    header('Content-Type: ' . mime_content_type($file));
    header('Cache-Control: private', false); // required for certain browsers
    header('Content-Disposition: attachment; filename="'. basename($file) . '";');
    header('Content-Transfer-Encoding: binary');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit();
  }

}
