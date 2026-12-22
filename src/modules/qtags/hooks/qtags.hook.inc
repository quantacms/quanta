<?php
namespace Quanta\Common;

/**
 * Implements hook_qtag_preload()
 * Allows for setting up dynamically attributes to a qtag
 * by loading their key values pair from the json of a given
 * node.
 *
 * @param Environment $env
 *   The Environment.
 * @param array $vars
 *   An array of variables.
 */
function qtags_qtag_preload(Environment $env, array $vars) {
  if (isset($vars['qtag']->attributes['attributes'])) {
    // Try loading the node that will contain the attributes to embed in the qtag.
    $attributes_node = \Quanta\Common\NodeFactory::load($env, $vars['qtag']->attributes['attributes']);
    if ($attributes_node->exists) {
      // Assign the attributes to the Qtag.
      foreach ($attributes_node->json as $key => $value) {
        $vars['qtag']->attributes[$key] = $value;
      }

    }
  }
}

/**
 * Implements hook_page_complete()
 *
 * @param Environment $env
 *   The Environment.
 * @param array $vars
 *   An array of variables.
 */
function qtags_page_complete(Environment $env, array $vars) {
  $html = str_replace("\n", "", $vars['page']->html);
  $html = QtagFactory::transformCodeTags($env, $html);
  $html = QtagFactory::transformCodeTags($env, $html, array('runlast' => TRUE));
  $vars['page']->html = $html;
}

/**
 * Implements hook_boot().
 *
 * /qtag/<endpoint>/ answers the few requests a page's own scripts make for a
 * Qtag's output. Each endpoint is a hook_qtag_request() implementation that
 * takes plain parameters and checks access itself; one that doesn't exist is
 * a 404.
 *
 * Markup from the request is never evaluated. Qtags run with the server's
 * full privileges and mostly check no access of their own, so evaluating
 * /qtag/<markup> and /q/<tag>/<attributes> handed the whole template language
 * to anyone: files, .env values, user records and private nodes.
 *
 * @param Environment $env
 *   The Environment.
 *
 * @param $vars
 *   An array of variables.
 */
function qtags_boot(Environment $env, array $vars) {
  if (!isset($env->request[1]) || ($env->request[1] != 'qtag' && $env->request[1] != 'q')) {
    return;
  }
  $env->setContext('qtag');
  $request = array(
    'endpoint' => ($env->request[1] == 'qtag' && isset($env->request[2])) ? $env->request[2] : '',
    'handled' => FALSE,
  );
  if ($request['endpoint'] !== '') {
    $env->hook('qtag_request', $request);
  }
  if (!$request['handled']) {
    http_response_code(404);
  }
  exit;
}

/**
 * Implements hook_load_includes().
 *
 * @param Environment $env
 *   The Environment.
 * @param array $vars
 *   An array of variables.
 */
function qtags_load_includes(Environment $env, array $vars) {
  $module_path = $env->getModulePath('qtags');
  $env->addInclude($module_path . '/assets/css/qtags.css');
}
