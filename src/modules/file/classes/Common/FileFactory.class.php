<?php
namespace Quanta\Common;
/**
 * Class FileFactory
 *
 * This Factory class contains static methods for loading, manipulating, saving
 * and deleting Nodes. Also serves as a rendering tool for loading and
 * applying Node Templates.
 *
 */
class FileFactory {
  /**
   * Check if the current request is for a file.
   */
  public static function checkFile(Environment $env) {
    // Support for letsencript https certificates.
    if (!empty($env->request_path) && $env->request_path == 'acme-challenge') {
      readfile('/' . trim($env->dir['docroot'] . implode('/', $env->request), '/'));
      die();
    }
    // TODO: redo the whole shit.
    if (strpos($env->request[count($env->request) - 1], '.') > 0) {
      $filename = $env->request[count($env->request) - 1];

      $dir = $env->request[count($env->request) - 2];
      // Resolve the node properly instead of reading the shard symlink
      // directly. getStoredNodePath() only answers for a name some earlier
      // request happened to cache, and Environment::nodePath() stopped writing
      // that cache once the qdb index became authoritative (it answers
      // from a hash probe, so the symlink layer is pure syscall overhead there).
      // Reading the shard directly therefore meant file URLs stopped resolving
      // on a cold tmp/cache — a fresh deploy or a Cache::clear() — until some
      // other code path repopulated it. nodePath() has every lookup layer
      // behind it, so it answers warm or cold.
      $file = self::nodeFilePath($env, $dir, urldecode($filename));
      if ($file !== NULL) {
        // This runs before any page access check, so it makes its own: a
        // node's files are as private as the node.
        if (self::viewableNode($env, $dir) === NULL) {
          http_response_code(403);
          exit('403 - Forbidden.');
        }
        // Request for a file download.
        if (isset($_GET['download'])) {
          header('Pragma: public');
          header('Expires: 0');
          header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
          header('Content-Type: ' . self::servedContentType($file));
          header('Cache-Control: private', false); // required for certain browsers
          header('Content-Disposition: attachment; filename="'. basename($file) . '";');
          header('Content-Transfer-Encoding: binary');
          header('Content-Length: ' . filesize($file));
        }
        else {
          header('Content-Type: ' . self::servedContentType($file));
        }
        // A node's file is content, never a page of the site: opened
        // directly, nothing in it may run script in the site's origin. Under
        // nosniff most types can't; one a browser renders as a page is
        // sandboxed. A PDF must not be: browsers won't show one then.
        header('X-Content-Type-Options: nosniff');
        if (in_array(self::servedContentType($file), array('image/svg+xml', 'text/html', 'application/xml'))) {
          header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox");
        }
        // TODO: support for xsendfile.
        // apache_get_modules() only exists on the Apache SAPI — under php-fpm
        // (the Docker image) calling it unguarded is a fatal error.
        $mods = function_exists('apache_get_modules') ? array_flip(apache_get_modules()) : array();
        if (isset($mods['mod_xsendfile'])) {
          // readfile($file);
        }
        else {
          //TODO : slow, insecure...
          // Render a file.
          readfile($file);
        }
        exit();
      }
      elseif ($filename == 'favicon.ico') {
        die("No favicon available.");
      }
    }
  }

  /**
   * Resolve a file a request may read from a node's directory.
   *
   * The request names a node and a file name. Only a plain file directly in
   * that node's own directory qualifies: the name may not climb out of it
   * (REQUEST_URI is split on raw '/' before it is decoded, so an encoded
   * '%2f' arrives here as a real '/'), and the directory must hold a node
   * record, since names resolve to any directory under the site, not only
   * to nodes. A node's record and code files are never served.
   *
   * @param Environment $env
   *   The Environment.
   * @param string $node_name
   *   The name of the node the file belongs to.
   * @param string $filename
   *   The decoded file name.
   *
   * @return string|null
   *   The real path of the file, or NULL when it may not be served.
   */
  public static function nodeFilePath(Environment $env, $node_name, $filename) {
    if (!self::isServableFileName($filename)) {
      return NULL;
    }
    // FALSE (no such node) / NULL (unusable name) must not concatenate into
    // an absolute path rooted at '/'.
    $nodepath = $env->nodePath($node_name);
    $dir = is_string($nodepath) && $nodepath !== '' ? realpath($nodepath) : FALSE;
    if ($dir === FALSE || !is_dir($dir) || !self::isNodeDir($dir)) {
      return NULL;
    }
    $file = realpath($dir . '/' . $filename);
    if ($file === FALSE || dirname($file) !== $dir || !is_file($file)) {
      return NULL;
    }
    // The name is checked again on the resolved file: a link in the node's
    // directory may carry a harmless name and point at its record.
    return self::isServableFileName(basename($file)) ? $file : NULL;
  }

  /**
   * Check that a requested file name is one a node's directory may serve.
   *
   * @param string $filename
   *   The decoded file name.
   *
   * @return bool
   *   TRUE for a single, plain file name that is not a record or code file.
   */
  public static function isServableFileName($filename) {
    if (!is_string($filename) || $filename === '' || $filename[0] === '.') {
      return FALSE;
    }
    // One name, not a path: no separators, NUL or other control characters.
    if (preg_match('/[\/\\\\\x00-\x1f\x7f]/', $filename)) {
      return FALSE;
    }
    // The node's records (data.json, data_<lang>.json, and the copies written
    // beside them, such as data.json.tmp.<pid> during a save), its server-side
    // templates (tpl.html and variants) and anything PHP would include.
    $private = array(
      '/^data(_[^.]*)?\.json/i',
      '/^tpl.*\.html$/i',
      '/\.(php\d?|phtml|phar|inc)$/i',
    );
    foreach ($private as $pattern) {
      if (preg_match($pattern, $filename)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Check that a directory holds a node record.
   *
   * @param string $dir
   *   The directory.
   *
   * @return bool
   *   TRUE if the directory has a data.json or a data_<lang>.json.
   */
  protected static function isNodeDir($dir) {
    if (is_file($dir . '/data.json')) {
      return TRUE;
    }
    foreach (scandir($dir) ?: array() as $entry) {
      if (preg_match('/^data_[^.]*\.json$/', $entry) && is_file($dir . '/' . $entry)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Load a node the current user may view.
   *
   * Callable from boot.php before the boot hook, as the file routes are:
   * loading a node reads it in the current language, and the language
   * directories are otherwise only registered by localization_boot().
   *
   * @param Environment $env
   *   The Environment.
   * @param string $node_name
   *   The node's name.
   *
   * @return Node|null
   *   The node, or NULL if the current user may not view it.
   */
  protected static function viewableNode(Environment $env, $node_name) {
    $env->sysdir('languages', Localization::$dir_languages);
    $env->sysdir('translations', Localization::$dir_translations);
    $node = NodeFactory::load($env, $node_name);
    if (!$node->exists || !NodeAccess::check($env, Node::NODE_ACTION_VIEW, array('node' => $node))) {
      return NULL;
    }
    return $node;
  }

  /**
   * Check if the current request is for download pdf.
   *
   * /download-pdf/?file-name=<file>&target=<node> sends a PDF attached to a
   * node as a download. Like a file URL, it is answered only for a PDF
   * directly in that node's own directory, and only to a user who may view
   * the node. Anything else goes on to the normal page handling, as a
   * missing file always has.
   */
  public static function downloadPdf(Environment $env) {
    if (empty($env->request_path) || $env->request_path != 'download-pdf') {
      return;
    }
    $file_name = isset($env->query_params['file-name']) ? $env->query_params['file-name'] : NULL;
    $target = isset($env->query_params['target']) ? $env->query_params['target'] : NULL;
    if (!is_string($file_name) || !is_string($target) || $target === '') {
      return;
    }
    // Only a PDF, as the route says, and only one a file URL could serve.
    $is_pdf = strtolower(pathinfo($file_name, PATHINFO_EXTENSION)) === 'pdf';
    if (!$is_pdf || self::nodeFilePath($env, $target, $file_name) === NULL) {
      return;
    }
    $node = self::viewableNode($env, $target);
    if ($node === NULL) {
      http_response_code(403);
      exit('403 - Forbidden.');
    }
    $file = new FileObject($env, $file_name, $node);
    $file->download();
  }

  /**
   * The Content-Type a node's file is served with.
   *
   * It follows the file's extension, never its content: sniffing serves an
   * HTML or SVG body uploaded under a harmless extension as a page.
   *
   * @param string $file
   *   The file's path.
   *
   * @return string
   *   The MIME type; application/octet-stream for an unknown extension.
   */
  public static function servedContentType($file) {
    static $types = array(
      'avif' => 'image/avif',
      'bmp' => 'image/bmp',
      'gif' => 'image/gif',
      'ico' => 'image/x-icon',
      'jpeg' => 'image/jpeg',
      'jpg' => 'image/jpeg',
      'png' => 'image/png',
      'svg' => 'image/svg+xml',
      'tif' => 'image/tiff',
      'tiff' => 'image/tiff',
      'webp' => 'image/webp',
      'm4a' => 'audio/mp4',
      'mp3' => 'audio/mpeg',
      'oga' => 'audio/ogg',
      'ogg' => 'audio/ogg',
      'wav' => 'audio/wav',
      'wma' => 'audio/x-ms-wma',
      'm4u' => 'video/vnd.mpegurl',
      'm4v' => 'video/mp4',
      'mov' => 'video/quicktime',
      'mp4' => 'video/mp4',
      'ogv' => 'video/ogg',
      'webm' => 'video/webm',
      'css' => 'text/css',
      'csv' => 'text/csv',
      'htm' => 'text/html',
      'html' => 'text/html',
      'js' => 'text/javascript',
      'md' => 'text/markdown',
      'txt' => 'text/plain',
      'xml' => 'application/xml',
      'json' => 'application/json',
      'pdf' => 'application/pdf',
      'rtf' => 'application/rtf',
      'doc' => 'application/msword',
      'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
      'odp' => 'application/vnd.oasis.opendocument.presentation',
      'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
      'odt' => 'application/vnd.oasis.opendocument.text',
      'ppt' => 'application/vnd.ms-powerpoint',
      'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
      'xls' => 'application/vnd.ms-excel',
      'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
      'gz' => 'application/gzip',
      'zip' => 'application/zip',
      'otf' => 'font/otf',
      'ttf' => 'font/ttf',
      'woff' => 'font/woff',
      'woff2' => 'font/woff2',
    );
    $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    return isset($types[$extension]) ? $types[$extension] : 'application/octet-stream';
  }
}
