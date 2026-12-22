<?php
namespace Quanta\Common;

/**
 * Implements hook_load_includes().
 *
 * @param Environment $env
 *   The Environment.
 * @param $vars
 *   An array of variables.
 */
function form_load_includes(Environment $env, array $vars) {
  $module_path = $env->getModulePath('form');
  $env->addInclude($module_path . '/assets/css/form.css');
  $env->addInclude($module_path . '/assets/js/form.js');
  $env->addInclude($module_path . '/addons/autocomplete/jquery.easy-autocomplete.min.js');
}

/**
 * Implements hook_boot().
 *
 * @param Environment $env
 *   The Environment.
 * @param $vars
 *   An array of variables.
 */
function form_boot(Environment $env, array $vars) {

  if(isset($_SERVER['REQUEST_URI'])){
    $url= $_SERVER['REQUEST_URI'];
    // Parse the URL
    $urlComponents = parse_url($url);
  
    // Extract and parse the query string parameters
    if (!empty($urlComponents['query'])) {
      parse_str($urlComponents['query'], $params);
    if(isset($params['async_submission'])){
     
      $form_state = \Quanta\Common\FormFactory::getFormState($env, $_REQUEST['form']);
      $check= $form_state->checkValidate(true);
      $validation_errors= $form_state->getData('validation_errors') ? $form_state->getData('validation_errors') : [];
      print json_encode($validation_errors);
      exit();
    }
    }
  }
  // Check if there is a submitted form, and generated its state.
  if (isset($_REQUEST['form'])) {
    $form_state = \Quanta\Common\FormFactory::getFormState($env, $_REQUEST['form']);
    $form_state->checkValidate();
  }
  // Autocomplete.
  // TODO: object oriented, using templates, etc. etc.
  if ($env->getRequestedPath() == 'autocomplete') {
    print _form_json_autocomplete_results($env, $vars);
    exit();
  }
  
}

/**
 * TODO: OO refactoring.
 *
 * Fetch autocomplete results for a form autocomplete field.
 *
 * What is searched comes from the form, signed when the field was rendered.
 * Only nodes the current user may view are returned.
 *
 * @param Environment $env
 *   The Environment.
 * @param $vars
 *   An array of variables.
 *
 * @return string
 *   The matching nodes, as JSON.
 */
function _form_json_autocomplete_results($env, $vars) {
  header("Content-type: application/json");
  $source = \Quanta\Common\FormFactory::readAutocompleteSource($env, isset($_REQUEST['source']) ? $_REQUEST['source'] : NULL);
  $search_string = isset($_REQUEST['search_string']) ? $_REQUEST['search_string'] : NULL;
  if ($source === NULL || !is_string($search_string) || trim($search_string) === '') {
    return json_encode(array());
  }
  list($search_node, $list_filter) = $source;

  $attributes = array();
  if ($list_filter !== '') {
    $attributes['list_filter'] = $list_filter;
  }
  $items = new \Quanta\Common\DirList($env, $search_node, NULL, $attributes);
  // A list of the site's root has no node of its own.
  $container = $items->getNode();
  if ($container !== NULL && $container->isForbidden()) {
    return json_encode(array());
  }
  $results = array();
  foreach ($items->getItems() as $node) {
    if ($node->isForbidden()) {
      continue;
    }
    if (strpos(strtolower((string) $node->getTitle()), strtolower($search_string)) !== FALSE) {
      $results[] = array(
        'name' => $node->getName(),
        'title' => $node->getTitle(),
      );
      if (count($results) >= \Quanta\Common\FormFactory::AUTOCOMPLETE_MAX_RESULTS) {
        break;
      }
    }
  }
  return json_encode($results);
}
