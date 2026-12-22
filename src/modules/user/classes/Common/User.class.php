<?php
namespace Quanta\Common;
/**
 * This class represents an user in the system.
 *
 * Users in Quanta CMS are just extensions of Node objects.
 */
class User extends Node {
  const USER_ANONYMOUS = "anonymous";
  const ROLE_ANONYMOUS = "anonymous";
  const ROLE_ADMIN = "admin";
  const ROLE_LOGGED = "logged";

  // TODO: seems arbitrary. Use a hook instead...
  const USER_PASSWORD_MIN_LENGTH = 8;
  const USER_MIN_NAME_LENGTH = 4;
  // Wrong passwords accepted for one user from one address, and for how long
  // (in seconds) each of them counts.
  const LOGIN_MAX_FAILURES = 10;
  const LOGIN_FAILURES_PERIOD = 900;
  const USER_ACTION_LOGIN = "user_login";
  const USER_ACTION_EDIT = "user_edit";
  const USER_ACTION_EDIT_OWN = "user_edit_own";
  const USER_ACTION_REGISTER = "user_register";
  const USER_VALIDATE = "user_validate";

  /**
   * Submitted fields never copied into a user's JSON as extra attributes.
   *
   * old_password would be stored in clear text. permissions is read by
   * Node::getPermissions(), so storing it would let the submitter set the
   * access rules of their own user node and of everything below it.
   */
  const USER_IGNORE_FIELDS = [
    'form_submit',
    'form',
    'form_type',
    'password_rp',
    'old_password',
    'after_validate',
    'permissions',
    'validation_errors',
  ];

  /**
   * What the account is, whatever language its page is read in.
   */
  const USER_ACCOUNT_FIELDS = ['password', 'roles'];

  /** @var array $roles */
  public $roles = array();

  /**
   * Load the user object.
   *
   * This overrides Node::load() completely and never calls the parent, so it
   * keeps no loaded-signature and always reloads: $force is accepted for
   * signature compatibility and has nothing here to skip.
   *
   * @param bool $force
   *   Unused. @see Node::load()
   */
  public function load($force = FALSE) {

    if ($this->exists && (strlen($this->name) > 0)) {
      $this->loadJSON();
      $this->completeTranslation();
      if (isset($this->json->roles)) {
        $this->roles = (array)$this->json->roles;
      }
      if (isset($this->json->password)) {
        $this->setPassword($this->json->password);
      }
      if (isset($this->json->email)) {
        $this->setEmail($this->json->email);
      }
      if (isset($this->json->first_name)) {
        $this->setFirstName($this->json->first_name);
      }
      if (isset($this->json->last_name)) {
        $this->setLastName($this->json->last_name);
      }
    }

    $vars = array('user' => &$this);
    $this->env->hook('user_load', $vars);
  }

  /**
   * Take what a translation doesn't have from the main document.
   *
   * The account is kept there, and so is what is stored about the user after
   * the translation was made.
   */
  private function completeTranslation() {
    if (empty($this->jsonpath) || basename($this->jsonpath) == 'data.json') {
      return;
    }
    $main = new Node($this->env, $this->name, NULL, Localization::LANGUAGE_NEUTRAL, $this->path);
    foreach (get_object_vars($main->json) as $field => $value) {
      if (!isset($this->json->{$field})) {
        $this->json->{$field} = $value;
      }
    }
  }

  /**
   * Keep the account fields out of a new translation of a user's node.
   *
   * A translation starts as a copy of the main document. With a password in it,
   * it would go on accepting that one after it is changed in the main document.
   *
   * @param Environment $env
   *   The Environment.
   * @param Node $node
   *   The node about to be saved.
   */
  public static function keepAccountInMainDocument(Environment $env, $node) {
    $language = $node->getLanguage();
    if (empty($language) || $language == Localization::LANGUAGE_NEUTRAL
      || dirname($node->path) != $env->dir['users']
      || is_file($node->path . '/data_' . $language . '.json')) {
      return;
    }
    foreach (self::USER_ACCOUNT_FIELDS as $field) {
      $node->removeAttributeJSON($field);
    }
  }

  /**
   * Check if the user is anonymous / guest user.
   *
   * @return bool
   *   Returns true if the current user is Anonymous.
   */
  public function isAnonymous() {
    return $this->name == self::USER_ANONYMOUS;
  }

  /**
   * Check if the user has a role.
   *
   * @param $role
   *   The role to check.
   *
   * @return bool
   *   Returns true, if the user has a certain role.
   */
  public function hasRole($role) {
    $has_role = FALSE;
    foreach ($this->roles as $k => $user_role) {
      if (trim($user_role) == trim($role)) {
        $has_role = TRUE;
        break;
      }
    }
    return $has_role;
  }

  /**
   * Returns all the roles of the user.
   *
   * @return array
   *   All the User's roles.
   */
  public function getRoles() {
    if (empty($this->roles)) {
      return array(self::USER_ANONYMOUS);
    }
    else {
      return $this->roles;
    }
  }

  /**
   * Sets all the roles of the user.
   *
   * @param array
   *   All the User's roles.
   */
  public function setRoles($roles) {
    $this->roles = $roles;
  }

  /**
   * Add role to the user.
   *
   * @param array
   *   All the User's roles.
   */
  public function addRole($role) {
    if (!($this->hasRole($role))) {
      // TODO: check that the role is a real existing one!
      // TODO: create Role entity.
      $this->roles[] = $role;
    }
  }

  /**
   * Remove a role from the user.
   *
   * @param array
   *   All the User's roles.
   */
  public function removeRole($role) {
    foreach ($this->roles as $k => $user_role) {
      if (trim($user_role) == trim($role)) {
        unset($this->roles[$k]);
        break;
      }
    }
    sort($this->roles);
  }

  /**
   * Log out the user.
   *
   * @return mixed $response_json
   *   The JSON-encoded response to the logout action.
   */
  public function logOut($message = 'You logged out', $show_message = true) {
    if($show_message){
      new Message($this->env,
        t($message),
        \Quanta\Common\Message::MESSAGE_CONFIRM,
        \Quanta\Common\Message::MESSAGE_TYPE_SCREEN
      );
      new Message($this->env,
        t('User !user logged out', array('!user' => $this->name)),
        \Quanta\Common\Message::MESSAGE_CONFIRM,
        \Quanta\Common\Message::MESSAGE_TYPE_LOG
      );
    }
    self::renewSession();
    $this->env->hook('user_logout');
    // TODO: adapt cookies.
    $response = new \stdClass();
    $response->redirect = '/' . $this->env->getRequestedPath();
    $response_json = json_encode($response);
    return $response_json;
  }

  /**
   * Give the visitor a new session ID, with no user in it.
   *
   * Whoever knew the ID before a login or a logout must not share the session
   * after it. The old session is left behind without a user, not deleted, so
   * requests still using it don't replace the new cookie.
   */
  public static function renewSession() {
    unset($_SESSION['user']);
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
      session_regenerate_id(FALSE);
    }
  }

  /**
   * Perform a login action on an user object.
   *
   * @param string $password
   *   The password inserted by the user.
   *
   * @param string $success_message
   *   A custom success message to show.
   *
   * @param bool $force_login
   *   If true, bypass login/password check.
   *
   * @return string
   *   A JSON encrypted response to the login action.
   */
  public function logIn($password, $success_message = NULL, $force_login = FALSE) {

    $vars = array('user' => $this);
    // The same answer for an unknown user as for a wrong password.
    if (!($this->exists)) {
      UserFactory::checkPassword($this, $password);
      $this->showLoginError();
      new Message($this->env, 'Someone tried to login with wrong username: ' . $this->name, \Quanta\Common\Message::MESSAGE_WARNING, \Quanta\Common\Message::MESSAGE_TYPE_LOG);
    }

    else {
      if ($force_login || UserFactory::checkPassword($this, $password)) {
        // The password is known only now: store it the current way.
        if (!$force_login && UserFactory::passwordNeedsRehash($this)) {
          $this->setPassword(UserFactory::passwordEncrypt($password));
        }
				if (!empty($success_message)) {
          new Message($this->env,
            $success_message,
            \Quanta\Common\Message::MESSAGE_CONFIRM,
            \Quanta\Common\Message::MESSAGE_TYPE_SCREEN
          );
        }
        if(!$force_login){
          new Message($this->env,
            t('User !user logged in', array('!user' => $this->getName())),
            \Quanta\Common\Message::MESSAGE_CONFIRM,
            \Quanta\Common\Message::MESSAGE_TYPE_LOG
          );
        }
        self::addRole(self::ROLE_LOGGED);
        $last_login = !empty($this->getAttributeJSON('last_login')) ? (array)$this->getAttributeJSON('last_login') : [];

        $timestamp = time();
        array_unshift($last_login, "{$timestamp}"); // Insert the new timestamp at the beginning

        if (count($last_login) > 10) {
            array_pop($last_login); // Remove the oldest entry if the array exceeds 10 elements
        }
        $this->setAttributeJSON('last_login', $last_login);
        $this->setLanguage(\Quanta\Common\Localization::LANGUAGE_NEUTRAL);
        $this->save();
        self::renewSession();
        $_SESSION['user'] = $this->serializeForSession();
        $this->env->hook('user_login', $vars);

      }
      else {
          $this->env->hook('user_wrong_login', $vars);

        $this->showLoginError();

        // Create a log entry.
        new Message($this->env,
          t('User !name tried to login with wrong username or password', array('!name' => $this->name)),
            \Quanta\Common\Message::MESSAGE_WARNING,
            \Quanta\Common\Message::MESSAGE_TYPE_LOG
          );
      }
    }
    // TODO: use a response object.
    $response = new \stdClass();
    $response->redirect = '/' . $this->env->getRequestedPath();
    $response_json = json_encode($response);
    return $response_json;
	}

  /**
   * Tell the visitor that the login failed.
   */
  protected function showLoginError() {
    $message = UserFactory::loginBlocked($this)
      ? t('Too many wrong attempts. Please try again later')
      : t('Wrong username or password. Please try again');
    new Message($this->env, $message, \Quanta\Common\Message::MESSAGE_WARNING, \Quanta\Common\Message::MESSAGE_TYPE_SCREEN);
  }

  /**
   * Checks if the user is the current user.
   *
   * @return bool
   *   Returns true if the user object is the same as the current user.
   */
  public function isCurrent() {
    $curr_user = UserFactory::current($this->env);
    return ($curr_user->getName() == $this->getName());
  }

  /**
   * Save the user object.
   *
   * @return bool
   *   Returns true if the save action was completed without errors.
   */
  public function save(array $ignore = array()) {
    if (empty($this->path)) {
      $this->path = $this->env->dir['users'] . '/' . $this->getName();
    }
    $vars = array('user' => $this);
    $this->env->hook('user_save', $vars);
    $this->env->hook($this->env->getContext(), $vars);

    // Reload the node JSON.
    $this->updateJSON();
    // Save the node json (excluding some fields such as path.)
    $this->saveJSON($ignore);
    // Clear the node path cache so it's not cached as missing.
    $this->env->nodePath($this->getName(), FALSE, TRUE);
    // Cache the new path to avoid an expensive docroot search later.
    Cache::storeNodePath($this->env, $this->path, true);
    $this->env->hook('user_after_save', $vars);

    // If the currently logged in user was modified, reload it in the session.
    if ($this->isCurrent()) {
      $this->rebuildSession();
    }
    return TRUE;
  }

  /**
   * Gets the email for this user
   *
   * @return string
   *   The email of this user.
   */
  public function getEmail() {
    return $this->getData('email');
  }

  /**
   * Sets the email for this user.
   *
   * @param $email
   *   The email to be set.
   */
  public function setEmail($email) {
    $this->setData('email', $email);
  }

  /**
   * Gets the last name for this user
   *
   * @return string
   *   The last name of this user.
   */
  public function getLastName() {
    return $this->getData('last_name');
  }

  /**
   * Sets the last name for this user.
   *
   * @param $last_name
   *   The last name to be set.
   */
  public function setLastName($last_name) {
    $this->setData('last_name', $last_name);
  }


  /**
   * Gets the first name for this user
   *
   * @return string
   *   The first name of this user.
   */
  public function getFirstName() {
    return $this->getData('first_name');
  }

  /**
   * Sets the first name for this user.
   *
   * @param $first_name
   *   The first name to be set.
   */
  public function setFirstName($first_name) {
    $this->setData('first_name', $first_name);
  }

  /**
   * Gets the password for this user
   *
   * @return string
   *   The encrypted password of this user.
   */
  public function getPassword() {
    return $this->getData('password');
  }

  /**
   * Sets the password for this user.
   *
   * @param $password
   *   The encrypted password to be set.
   */
  public function setPassword($password) {
    $this->setData('password', $password);
  }

  /**
   * Rebuild the User object in session, based on current user.
   */
  public function rebuildSession() {
    // TODO: always appropriate to set logged when rebuilding a session?
    self::addRole(self::ROLE_LOGGED);
    $_SESSION['user'] = $this->serializeForSession();
  }

  /**
   * Update the user's json attributes.
   *
   * @param array $ignore
   *   Fields to be ignored
   */
  public function updateJSON(array $ignore = array()) {
    $this->json->email = $this->getEmail();
    $this->json->first_name = $this->getData('first_name');
    $this->json->last_name = $this->getData('last_name');
    $this->json->password = $this->getPassword();
    $this->json->roles = $this->getRoles();

    // Run all Node-related json.
    parent::updateJSON($ignore);
  }

  /**
   * Serialize the user data to be saved in the Session.
   *
   * @return string
   */
  public function serializeForSession() {
    $serialized = clone($this);
    unset($serialized->father);
    unset($serialized->env);
    return serialize($serialized);
  }
}
