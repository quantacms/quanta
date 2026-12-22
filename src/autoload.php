<?php
/**
 * Quanta's autoloader.
 *
 * Quanta is using a custom autoloader, as PSR-4 doesn't seem to fit our needs.
 *
 * Ideas and contributions welcome at https://www.github.com/quantacms/quanta
 */
define("CLASS_MAP_FILE", $env->dir['tmp'] . '/class_map.dat');
define("CLASS_FILES_ROOT", $env->dir['quanta']);

/**
 * Whether a file named by the class map is in the classes of a module.
 *
 * The map is in a directory the web server writes to, and what it names is run:
 * only code may be, not something uploaded.
 *
 * @param mixed $file
 *   The path.
 *
 * @return bool
 *   TRUE for a PHP file of a module of Quanta, or of a site on this server.
 */
function quanta_is_class_file($file) {
  static $pattern;
  if (!$pattern) {
    $roots = preg_quote(CLASS_FILES_ROOT, '#') . '|' . preg_quote(dirname(__DIR__), '#');
    $pattern = '#^(' . $roots . ')/(src/modules|sites/[^/]+/_modules)/[^/]+/classes/[^/]+/[^/]+\.php$#D';
  }
  if (!is_string($file)) {
    return FALSE;
  }
  // The map may have been built under another path to the same directory.
  return preg_match($pattern, $file) === 1 || preg_match($pattern, (string) realpath($file)) === 1;
}

/**
 * Each class in Quanta has a file counterpart.
 * The autoloader lets us include the class file only when the class is actually needed.
 * Classes are mapped in the static/tmp/YOURSITE/class_map.dat file.
 *
 * @param $class_name
 *   The class being loaded.
 */
spl_autoload_register(function($class_name) {
    static $class_map;
    $split = explode('\\', $class_name);
    // Quanta's map is keyed Vendor\Namespace\Class. Anything shallower is not
    // ours — a global class like an extension's, or a two-part vendor class —
    // and reading $split[1]/$split[2] for it emitted "Undefined array key"
    // warnings straight into the response body.
    if (count($split) < 3) {
      return;
    }
    if (!$class_map) {
      $class_map = @unserialize((string) file_get_contents(CLASS_MAP_FILE), array('allowed_classes' => FALSE));
      if (!is_array($class_map)) {
        // Not a map: remove it, so that the next request builds a new one.
        error_log('The class map is not readable, and is built again: ' . CLASS_MAP_FILE);
        @unlink(CLASS_MAP_FILE);
        $class_map = array();
      }
    }
    $namespace = $split[1];
    $tagname = $split[2];
    if (isset($class_map[$namespace][$tagname])) {
      $class_file = $class_map[$namespace][$tagname];
      if (quanta_is_class_file($class_file) && file_exists($class_file)) {
        require $class_file;
      }
    }
  }
);

  require_once $env->dir['quanta'] . '/vendor/autoload.php';

