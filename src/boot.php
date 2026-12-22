<?php
  require_once('modules/environment/classes/Common/DataContainer.class.php');
  require_once('modules/environment/classes/Common/Environment.class.php');
  // Loaded directly rather than through the class map: the map is only rebuilt
  // when missing, so on an existing site it would not know about the logger.
  require_once('modules/environment/classes/Common/Logger.class.php');
  // PHP's own warnings and fatal errors go to the same JSON log as the app's.
  \Quanta\Common\Logger::registerErrorHandlers();
  require_once('modules/user/classes/Common/UserFactory.class.php');
// Create a new Environment.

  $env = new \Quanta\Common\Environment(
    empty($host) ? NULL : $host,
    empty($request_uri) ? NULL : $request_uri,
    empty($docroot) ? NULL : $docroot);
  $vars = array();

  // Include the class autoloader.
  require_once('autoload.php');

  // Load the environment.
  $env->load();
  // If classes are not mapped yet (i.e. in a fresh install), we need to manually include Environment, so it can
  // produce the class map using its API functions.
  if (!file_exists(CLASS_MAP_FILE)) {
    $env->mapClasses();
  }

  // Start the user session.
  $env->startSession();

  // Refuse changes requested by another site, before anything acts on them.
  $env->checkOrigin();

  // Check if the current request is a file rendering request.
  \Quanta\Common\FileFactory::checkFile($env);

  // Check if the current request is a download pdf.
  \Quanta\Common\FileFactory::downloadPdf($env);

  // Run the boot hook.
  $env->hook('boot');

  // Check if there is an AJAX request in progress. TODO: move in ajax module.
  if (!isset($_REQUEST['ajax'])) {
    $env->hook('load_includes',$vars);
  }

  // Initialize doctor, if there is a request to do so. TODO: move in doctor as static.
  if (isset($doctor_cmd)) {
    $doctor = new \Quanta\Common\Doctor($env, $doctor_cmd, $doctor_args);
    $doctor->cure();
    $doctor->goHome();
    exit;
  }

  // Check if there is any requested action.
  $env->checkActions();

  // Run the init hook.
  $env->hook('init', $vars);

  // Release the session lock before the (read-only) page render, so concurrent
  // requests from the same logged-in user don't serialize on the session file.
  $env->closeSession();

  // Render the page.
  print $env->getData('page')->render();

  // Run the complete hook.
  $env->hook('complete');

  // Complete the boot process.
  exit();


  /**
   * Renders a translatable string.
   * TODO: move elsewhere.
   *
   * @param $string
   *   The string.
   * @param array $replace
   *   Replacement tokens.
   *
   * @return string
   *   The translated string.
   */
  function t($string, $replace = array()) {
    return \Quanta\Common\Localization::t($string, $replace);
  }

