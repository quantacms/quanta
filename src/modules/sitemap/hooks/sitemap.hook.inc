<?php
namespace Quanta\Common;

/**
 * How long a generated sitemap is served before it is built again, in seconds.
 */
const SITEMAP_MAX_AGE = 3600;

/**
 * Stands for the site's address in the stored sitemap: a site can be reached
 * under several, and they share the file.
 */
const SITEMAP_BASE_URL = '%%BASE_URL%%';

/**
 * Implements hook_boot().
 *
 * @param Environment $env
 *   The Environment.
 * @param array $vars
 *   An array of variables.
 */
function sitemap_boot(Environment $env, array $vars) {
  // The whole address, not its last part only: any other address ending the
  // same way would be one more copy for a cache in front of the site to miss.
  if (trim((string) $env->request_uri, '/') !== 'google_sitemap') {
    return;
  }
  $sitemap = sitemap_get($env);
  header("Content-type: text/xml");
  print str_replace(SITEMAP_BASE_URL, htmlspecialchars($env->getBaseUrl(), ENT_XML1 | ENT_QUOTES, 'UTF-8'), $sitemap);
  exit();
}

/**
 * Get the sitemap, building it if there is none or it is too old.
 *
 * Building one loads every page of the site, so it is done by one request at a
 * time, and not again for SITEMAP_MAX_AGE.
 *
 * @param Environment $env
 *   The Environment.
 *
 * @return string
 *   The sitemap, with SITEMAP_BASE_URL in place of the site's address.
 */
function sitemap_get(Environment $env) {
  $file = $env->dir['tmp'] . '/sitemap.xml';
  $fresh = function () use ($file) {
    clearstatcache(TRUE, $file);
    return is_file($file) && filemtime($file) > time() - SITEMAP_MAX_AGE;
  };
  if ($fresh()) {
    return (string) file_get_contents($file);
  }

  $lock = @fopen($file . '.lock', 'c');
  if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
    // Another request is building it: the old one will do. Without an old one,
    // wait for the new.
    if (is_file($file)) {
      return (string) file_get_contents($file);
    }
    flock($lock, LOCK_EX);
  }
  if ($fresh()) {
    return (string) file_get_contents($file);
  }

  $sitemap = sitemap_build($env);
  $new = $file . '.' . getmypid();
  if (@file_put_contents($new, $sitemap) === strlen($sitemap)) {
    rename($new, $file);
  }
  else {
    @unlink($new);
    Logger::get()->error('The sitemap could not be stored: it is built again at each request.', array('file' => $file));
  }
  if ($lock) {
    flock($lock, LOCK_UN);
  }
  return $sitemap;
}

/**
 * Build the sitemap: the published pages that a visitor without login may see.
 *
 * It is the same whoever asks for it, as it is stored for all.
 *
 * @param Environment $env
 *   The Environment.
 *
 * @return string
 *   The sitemap, with SITEMAP_BASE_URL in place of the site's address.
 */
function sitemap_build(Environment $env) {
  // TODO: refactor with object oriented approach, using templates, etc. etc.
  $sitemap = "<?xml version=\"1.0\" encoding=\"utf-8\" ?>\n";
  $sitemap .= "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
  $site_pages = $env->scanDirectoryDeep($env->dir['docroot'], '', array(), array(
    'exclude_dirs' => \Quanta\Common\Environment::DIR_INACTIVE,
    'symlinks' => FALSE,
    \Quanta\Common\Environment::DIR_ALL,
    'level' => 'tree'
  ));

  $anonymous = new User($env, User::USER_ANONYMOUS);
  $already_done = array();
  foreach ($site_pages as $item) {
    if (isset($already_done[$item['name']])) {
      continue;
    }
    $already_done[$item['name']] = TRUE;
    // The walk already knows where the page is. Looking each one up by name
    // would, without an index, use up the time a request may search for, and
    // leave the pages after that out.
    $path = preg_replace('#/+#', '/', $item['path']);
    Cache::storeNodePath($env, $path, TRUE);
    $node = NodeFactory::load($env, $item['name'], Localization::LANGUAGE_NEUTRAL);
    if (!$node->exists || !$node->isPublished() || $node->getAttributeJSON('sitemap_exclude')
      || !NodeAccess::check($env, Node::NODE_ACTION_VIEW, array('node' => $node, 'user' => $anonymous))) {
      continue;
    }

    // meta()['mtime'] is the node's modification time — tracked by the index
    // where there is one, which saves a stat per page on a walk of the whole
    // site, and the same filemtime() this used to do inline where there is
    // not.
    $meta = $env->db()->meta($item['name'], array('at' => $path));
    $modtime = is_array($meta) ? $meta['mtime'] : 0;
    $priority = ($item['name'] == '') ? 1 : 0.7;
    $freq = ($item['name'] == '' ? 'daily' : 'weekly');

    $sitemap .= "<url>\n";
    $sitemap .= "<loc>" . SITEMAP_BASE_URL . "/" . htmlspecialchars($item['name'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</loc>";
    $sitemap .= "<lastmod>" . date('Y-m-d', $modtime) . "</lastmod>\n";
    $sitemap .= "<changefreq>" . $freq . "</changefreq>\n";
    $sitemap .= "<priority>" . $priority . "</priority>\n";
    $sitemap .= "</url>\n";
  }
  return $sitemap . "</urlset>\n";
}
