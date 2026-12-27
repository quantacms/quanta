<?php

namespace Quanta\Common;
/**
 * Class UserFactory
 * This factory class is used for loading users, etc.
 */
class UserFactory {

  /**
   * Load an user, by checking access and running hooks.
   *
   * @param Environment $env
   *   The Environment.
   *
   * @param string $username
   *   The name of the user.
   *
   * @param string $language
   *   In which language to load the user.
   *
   * @return User
   *   The User.
   */
  public static function load(Environment $env, $username, $language = NULL) {
    if (empty($language)) {
      $language = Localization::getLanguage($env);
    }
    $user = new User($env, $username, NULL, $language);
    $vars = array('user' => &$user);
    $env->hook('user_open', $vars);
    return $user;
  }

  /**
   * Create an user with basic values.
   *
   * @param Environment $env
   *   The Environment.
   * @param string $name
   *   The user name.
   * @param array $vars
   *   An array of variables.
   *
   * @return User
   *   The constructed user object.
   */
  public static function buildUser(Environment $env, $name, array $vars = array()) {
    $user = new User($env, \Quanta\Common\Node::NODE_NEW);
    $user->setName($name);

    $uservars = array('first_name', 'last_name');
    foreach ($uservars as $k) {
      if (isset($vars[$k])) {
        $user->setData($k, $vars[$k]);
      }
    }
    if (isset($vars['email'])) {
      $user->setEmail($vars['email']);
    }
    if (isset($vars['title'])) {
      $user->setTitle($vars['title']);
    }

    // Without a password nobody can log in with one, until it is set.
    if (isset($vars['password']) && $vars['password'] !== '') {
      $user->setPassword(UserFactory::passwordEncrypt($vars['password']));
    }
    $user->roles = (isset($vars['roles'])) ? $vars['roles'] : array();
    $user->path = $env->dir['users'] . '/' . $name;
    $env->hook('user_presave', $vars);
    $user->save();
    return $user;
  }

  /**
   * Retrieves an User from a parameter.
   *
   * @param Environment $env
   *   The Environment.
   * @param string $field
   *   The name of the field.
   * @param string $value
   *   An value of the field.
   *
   * @return User
   *   The retrieved user object.
   */
  public static function getUserFromField(Environment $env, $field, $value) {
    // find() over the direct children of '_users' — the same scope as the grep
    // below, which stays for a reason that has nothing to do with which
    // implementation answers: the node database's `where` is equality only
    // (api-contract.md §Queries), where the grep is case-INSENSITIVE. So an
    // empty result here is a definitive "no exact match", not "could not tell",
    // and the grep is the widening, not the fallback.
    $names = $env->db()->find(
      array('father' => '_users', 'where' => array($field => $value)),
      array('return' => 'names', 'limit' => 1)
    );
    if (!empty($names)) {
      return reset($names);
    }

    // Build the search pattern, escaping properly for shell execution
    $searchPattern = escapeshellarg('"' . $field . '":"' . $value . '"');
    $directory = escapeshellarg($env->dir['users']);

    // Construct the grep command
    $command = "grep -r -i -o --include=*.json $searchPattern $directory";

    exec($command, $results);

    // Check if any results were found
    if (!empty($results)) {
        // Process the last result
        $explode = explode('/', array_pop($results));
        if (count($explode) > 2) {
            return $explode[count($explode) - 2];
        }
    }
    
    // Return NULL if no result
    return NULL;
}


  /**
   * Request performing an user action: login, logout, register, etc.
   *
   * @param Environment $env
   *   The Environment.
   * @param $action
   *   The Action.
   * @param FormState $form_state
   *  The Form State.
   *
   * @return string
   *  A Json representation of the user.
   */
  public static function requestAction(Environment $env, $action, FormState $form_state) {

    $response = new \stdClass();

    $user = new User($env, $form_state->getData('username'), '_users');

    $vars = array('user' => $user);
  
    $form_items = $form_state->data;

    // Check if the current user is allowed to perform the requested action.
    $access_check = UserAccess::check($env, $action, $vars);
    if ($access_check) {
      switch ($action) {
        case \Quanta\Common\User::USER_ACTION_REGISTER:
        case \Quanta\Common\User::USER_ACTION_EDIT:
        case \Quanta\Common\User::USER_ACTION_EDIT_OWN:

          // Create a default title for the user node, if it's not set.
          $user->setTitle($user->getFirstName() . ' ' . $user->getLastName());

          foreach ($form_items as $key => $value) {
            switch ($key) {
              case 'first_name':
                if (!empty($value)) {
                  $user->setFirstName(strip_tags($value));
                }
                break;
              case 'last_name':
                if (!empty($value)) {
                  $user->setLastName(strip_tags($value));
                }
              break;

              case 'email':
                if (!empty($value)) {
                  $user->setEmail($value);
                }
              break;

              case 'edit_title':
                if (!empty($value)) {
                  $user->setTitle(strip_tags($value));
                }
              break;
              
              default:
                // Other submitted fields are kept only on registration, as
                // extra data of the account being created. On an edit they
                // would let a user write arbitrary attributes, including ones
                // a site reads as flags or entitlements, into an existing
                // account. A site that edits more fields saves them in its own
                // form hooks.
                if ($action == \Quanta\Common\User::USER_ACTION_REGISTER && !in_array($key, \Quanta\Common\User::USER_IGNORE_FIELDS)) {
                  $user->setAttributeJSON($key, $value);
                }
                break;
            }
          }

          // Hook user presave.
          $env->hook('user_presave', $vars);

          // Set user's password.
          if (!empty($form_state->getData('password'))) {
            $user->setPassword(UserFactory::passwordEncrypt($form_state->getData('password')));
          }
          if (!$user->save()) {
            die("ERROR");
          }
          // A new registration logs the new account in. An edit never
          // switches the session to the edited account: save() already
          // refreshes the session when the edited account is the current user.
          if ($action == \Quanta\Common\User::USER_ACTION_REGISTER) {
            User::renewSession();
            $user->rebuildSession();
          }
      }
    }
    else {
      // Access denied.
      $response->redirect = '/403';
    }

    // Encode the response JSON code.
    $response_json = json_encode($response);
    return $response_json;
  }

  /**
   * Get the current navigating user.
   * @param $env
   * @param bool $reload
   * @return mixed|User
   */
  static function current(Environment $env, $reload = FALSE) {
    static $user;
    // If user has been created already, don't redo the logic.
    if (!empty($user) && !$reload) {
      return $user;
    }

    // Check if there is a logged in user in session.
    if (!isset($_SESSION['user'])) {
      $token = self::getBearerToken();
      if ($token) {
          $decodedData = self::verifyToken($env, $token);
          if ($decodedData && isset($decodedData['user_name'])) {
              $user = new User($env, $decodedData['user_name']);
          } else {
              $user = new User($env, \Quanta\Common\User::USER_ANONYMOUS); // Invalid token or expired
          }
      } else {
          $user = new User($env, \Quanta\Common\User::USER_ANONYMOUS); // No token provided
      }
    }
    else {
      $user = Api::unserialize_as($_SESSION['user'], User::class);
      if (!$user) {
        unset($_SESSION['user']);
        $user = new User($env, User::USER_ANONYMOUS);
      }
      // Sometimes there is a request to reload the user object.
      if ($reload) {
        $user = new User($env, $user->name);
      }
    }
    return $user;
  }

  /**
   * Renders an user edit form
   *
   * @deprecated from next Quanta version.
   *
   * @param Environment $env
   *   The Environment.
   * @param sring $context
   *   The current context.
   *
   * @return bool|string
   */
  public static function renderUserEditForm(Environment $env, $context) {
    $user_edit_form = file_get_contents($env->getModulePath('user') . '/tpl/user_edit.inc');
    return $user_edit_form;
  }


  /**
   * Renders a Login form.
   * @deprecated from next Quanta version.
   * TODO: refactor and move elsewhere.
   *
   * @return string
   */
  public static function renderLoginForm(Environment $env) {
    $login_form = file_get_contents($env->getModulePath('user') . '/tpl/user_login.inc');
    return $login_form;
  }

   /**
   * Renders a Login form.
   * @deprecated from next Quanta version.
   * TODO: refactor and move elsewhere.
   *
   * @return string
   */
  public static function renderResetPasswordForm(Environment $env) {
    $reset_form = file_get_contents($env->getModulePath('user') . '/tpl/user_reset_password.inc');
    return $reset_form;
  }

  /**
   * Hash a password, to be stored.
   *
   * Each call gives a different hash of the same password: compare a password
   * with checkPassword(), never by hashing it again.
   *
   * @param string $pass
   *   The non-encrypted password.
   *
   * @return string
   *   The encrypted password.
   */
  public static function passwordEncrypt($pass) {
    return password_hash((string) $pass, PASSWORD_DEFAULT);
  }

  /**
   * The hash passwords were stored with before password_hash().
   *
   * Only for checking an account that hasn't logged in since.
   *
   * @param string $pass
   *   The non-encrypted password.
   *
   * @return string
   *   The old hash.
   */
  protected static function legacyPasswordHash($pass) {
    return substr((md5(substr($pass, 0, 5) . 'ABC' . substr($pass, 5, 2) . 'nginE')) . md5($pass), 0, 50);
  }

  /**
   * Whether a user's stored password should be hashed again.
   *
   * @param Node $user
   *   The User Node.
   *
   * @return bool
   *   TRUE for a hash of the old kind, or weaker than those made now.
   */
  public static function passwordNeedsRehash($user) {
    return password_needs_rehash((string) $user->json->password, PASSWORD_DEFAULT);
  }

  /**
   * Check if the user entered a correct password.
   *
   * After too many wrong passwords no password is accepted for a while, the
   * right one included. The limit is kept here because sites check passwords
   * in their own login forms too.
   *
   * @param Node $user
   *   The User Node.
   * @param string $password
   *   The entered password.
   *
   * @return bool
   *   Return true if the user/pass combination matches.
   */
  public static function checkPassword($user, $password) {
    if (!is_string($password) || self::loginBlocked($user)) {
      return FALSE;
    }
    $stored = isset($user->json->password) ? (string) $user->json->password : '';
    if ($stored === '') {
      // As much work as for a real account, so the time taken doesn't tell
      // which accounts exist.
      self::passwordEncrypt($password);
      $matches = FALSE;
    }
    elseif (password_get_info($stored)['algoName'] === 'unknown') {
      $matches = hash_equals($stored, self::legacyPasswordHash($password));
      if (!$matches) {
        self::passwordEncrypt($password);
      }
    }
    else {
      $matches = password_verify($password, $stored);
    }
    self::recordLoginAttempt($user, $matches);
    return $matches;
  }

  /**
   * Whether too many wrong passwords were entered for a user.
   *
   * @param Node $user
   *   The User Node.
   *
   * @return bool
   *   TRUE if no password is accepted from this address for now.
   */
  public static function loginBlocked($user) {
    $file = self::loginAttemptsFile($user);
    $failures = is_file($file) ? json_decode((string) file_get_contents($file), TRUE) : NULL;
    return is_array($failures) && count(self::recentFailures($failures)) >= User::LOGIN_MAX_FAILURES;
  }

  /**
   * Remember a wrong password, or forget the earlier ones after a right one.
   *
   * @param Node $user
   *   The User Node.
   * @param bool $success
   *   Whether the password was right.
   */
  protected static function recordLoginAttempt($user, $success) {
    $file = self::loginAttemptsFile($user);
    if ($success) {
      if (is_file($file)) {
        file_put_contents($file, '[]', LOCK_EX);
      }
      return;
    }
    if (!is_dir(dirname($file))) {
      @mkdir(dirname($file), 0700, TRUE);
    }
    $handle = @fopen($file, 'c+');
    if (!$handle) {
      Logger::get()->error('Wrong passwords are not limited: the attempts could not be written.', array('file' => $file));
      return;
    }
    flock($handle, LOCK_EX);
    $failures = json_decode((string) stream_get_contents($handle), TRUE);
    $failures = self::recentFailures(is_array($failures) ? $failures : array());
    $failures[] = time();
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, json_encode(array_slice($failures, -User::LOGIN_MAX_FAILURES)));
    fclose($handle);
  }

  /**
   * The failures that still count.
   *
   * @param array $failures
   *   Times of wrong passwords.
   *
   * @return array
   *   Those recent enough.
   */
  protected static function recentFailures(array $failures) {
    $since = time() - User::LOGIN_FAILURES_PERIOD;
    return array_values(array_filter($failures, function ($time) use ($since) {
      return $time > $since;
    }));
  }

  /**
   * The file counting wrong passwords for a user, from the visitor's address.
   *
   * Counted per address, so that others can't lock a user out from theirs.
   * The name is cut short, so there is a limited number of files however many
   * names are tried.
   *
   * @param Node $user
   *   The User Node.
   *
   * @return string
   *   The file's path.
   */
  protected static function loginAttemptsFile($user) {
    $address = isset($_SERVER['REMOTE_ADDR']) ? (string) @inet_pton($_SERVER['REMOTE_ADDR']) : '';
    // One visitor has a whole /64 of IPv6 addresses.
    if (strlen($address) == 16) {
      $address = substr($address, 0, 8);
    }
    $key = hash('sha256', strtolower((string) $user->getName()) . '|' . bin2hex($address));
    return $user->getEnv()->dir['tmp'] . '/logins/' . substr($key, 0, 4) . '.json';
  }

  public static function generateToken(Environment $env, $user_name, $expiration_days = 30){
    $issuedAt = time();
    $expiration = $issuedAt + (60 * 60 * 24 * $expiration_days);
    $secret_key = $env->getData('JWT_SECRET_KEY');
    $payload = [
        'user_name' => $user_name,
        'iat' => $issuedAt,
        'exp' => $expiration
    ];

    return \Firebase\JWT\JWT::encode($payload, $secret_key, 'HS256');
  }

  /**
   * Check a token made with generateToken(), or by a system sharing the key.
   *
   * @param Environment $env
   *   The Environment.
   * @param string $token
   *   The token.
   *
   * @return array|null
   *   The token's content. NULL unless the token is signed with the site's key,
   *   has an expiry date still to come, and names an existing account.
   */
  public static function verifyToken($env, $token){
    if (empty($token) || !is_string($token) || substr_count($token, '.') !== 2) {
      return null;
    }
    $secret_key = $env->getData('JWT_SECRET_KEY');
    if (empty($secret_key)) {
      return null;
    }
    try {
        $decoded = \Firebase\JWT\JWT::decode($token, new \Firebase\JWT\Key($secret_key, 'HS256'));
        $payload = (array) $decoded;
    } catch (\Throwable $e) {
        return null; // Invalid token
    }
    // The decoder checks the expiry date only when there is one. A token
    // without it would stay a login for as long as the key is in use.
    if (empty($payload['exp']) || !self::isAccount($env, $payload['user_name'] ?? NULL)) {
      return null;
    }
    return $payload;
  }

  /**
   * Whether a name is that of an existing account.
   *
   * A User can be built on any name: without an account behind it, or on the
   * name of a page, it would still be given the role of a logged-in user.
   *
   * @param Environment $env
   *   The Environment.
   * @param mixed $user_name
   *   The name.
   *
   * @return bool
   *   TRUE if there is such an account.
   */
  protected static function isAccount(Environment $env, $user_name) {
    if (!is_string($user_name) || !preg_match('/^[^\/\\\\\x00]+$/', $user_name)) {
      return FALSE;
    }
    $user = new User($env, $user_name);
    return $user->exists && basename(dirname($user->path)) === basename($env->dir['users']);
  }

  public static function getBearerToken() {
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    if (isset($headers['Authorization'])) {
        $matches = [];
        if (preg_match('/Bearer\s(\S+)/', $headers['Authorization'], $matches)) {
            return $matches[1];
        }
    }
    return null;
}
}
