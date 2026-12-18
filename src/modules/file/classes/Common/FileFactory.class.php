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
      // FALSE (no such node) / NULL (unusable name) must not concatenate into
      // an absolute path rooted at '/', which is what the old string-append
      // did whenever the cache lookup missed.
      $nodepath = $env->nodePath($dir);
      $file = is_string($nodepath) ? ($nodepath . '/' . urldecode($filename)) : '';
      if ($file !== '' && is_file($file)) {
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
   * Check if the current request is for download pdf.
   */
  public static function downloadPdf(Environment $env){
    if (!empty($env->request_path) && $env->request_path == 'download-pdf') {
      // Extract query parameters
      $file_path = $env->query_params['file-name'];
      $target = $env->query_params['target'];
      // Load the target node
      $node = \Quanta\Common\NodeFactory::load($env, $target);
      if($node->exists){
        // Create a file object and download the file
        $file = new  \Quanta\Common\FileObject($env,$file_path,$node);
        if($file->exists){
          $file->download();
        }
      }
      
    } 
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
