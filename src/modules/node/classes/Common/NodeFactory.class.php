<?php

  namespace Quanta\Common;

  use stdClass;

  /**
   * Class NodeFactory
   *
   * This Factory class contains static methods for loading, manipulating, saving
   * and deleting Nodes. Also serves as a rendering tool for loading and
   * applying Node Templates.
   *
   */
  class NodeFactory
  {
    /**
     * JSON attributes that decide how a node can be logged into, which roles
     * it grants and who may access it. A change-author payload never sets
     * them; they change only through the user and access code that
     * authorizes such changes.
     */
    private const PROTECTED_ATTRIBUTES = array('password', 'roles', 'permissions', 'email');

    /**
     * JSON attributes a duplicate never takes from its source. A copy is new
     * content, not a second login with the source's password or roles: login
     * finds a user by node name anywhere in the tree.
     */
    private const UNCOPIED_ATTRIBUTES = array('password', 'roles');

    /**
     * The node whose direct children are the user accounts. UserFactory
     * resolves a user from an email among them.
     */
    private const USERS_CONTAINER = '_users';

    /**
     * Load a node, by checking access and running hooks.
     *
     * @param Environment $env
     *   The Environment.
     * @param $node_name
     *   The name of the node to be loaded.
     * @param string $language
     *   The language in which to load the node.
     *
     * @return Node
     *   The built node object.
     */
    public static function load(Environment $env, $node_name, $language = NULL, $force_reload = TRUE, $classname = 'Node', $use_fallback_language = true)
    {
      static $loaded_nodes;


      // Allow static caching of nodes. The factory doesn't load the same node two times.
      if (!$force_reload && !empty($loaded_nodes[$node_name])) {
        return $loaded_nodes[$node_name];
      }

      if (empty($language)) {
        $language = Localization::getLanguage($env);
      }


      $cache_tag = NodeFactory::cacheTag($node_name, $language);
      $cached = Cache::get($env, 'node', $cache_tag);
      if ($cached) {
        $node = $cached;
        $vars = array('node' => &$node);
        $env->setData(STATS_NODE_LOADED_CACHE, ($env->getData(STATS_NODE_LOADED_CACHE, 0) + 1));

        $node->built = TRUE;
        $node->exists = TRUE;

      } else {
        $node = new Node($env, $node_name, NULL, $language);
        $node->load();
        if (!($node->hasTranslation($language)) && $use_fallback_language) {
          $fallback = Localization::getFallbackLanguage($env);
          $node->setLanguage($fallback);
          $node->load();
        }
        $vars = array('node' => &$node);
        $env->hook('node_open', $vars);
        $loaded_nodes[$node_name] = $node;
        Cache::set($env, 'node', $cache_tag, $node);
      }
      return $node;

    }

    public static function cacheTag($node_name, $node_language)
    {
      return 'node_' . $node_name . '_' . $node_language;
    }

    /**
     * Helper function, loading a node if its name is not empty, returning the current
     * node otherwise.
     *
     * @param Environment $env
     *   The Environment.
     * @param $node_name
     *   The name of the node to be loaded.
     * @param string $language
     *   The language in which to load the node.
     *
     * @return Node
     *   The built node object.
     */
    public static function loadOrCurrent($env, $node, $language = NULL, $use_fallback_language = TRUE)
    {
      return empty($node) ? NodeFactory::current($env) : NodeFactory::load($env, $node, $language, true, 'Node', $use_fallback_language);
    }

    /**
     * Create a "Forbidden" empty node.
     *
     * @param $env
     *   The Environment.
     *
     * @return Node
     *   A "forbidden" Node.
     */
    public static function buildForbiddenNode($env)
    {
      $node = new Node($env, NULL);
      $node->forbidden = TRUE;
      $node->exists = TRUE;
      $node->setBody(t('Forbidden'));
      return $node;
    }

    /**
     * Load a node from its path.
     *
     * @param Environment $env
     *   The Environment.
     * @param $path
     *   The real system path of the node.
     *
     * @return Node
     *   The built node object.
     */
    public static function loadFromRealPath(Environment $env, $path, $language = NULL)
    {
      $exp = explode('/', $path);
      $node_name = $exp[count($exp) - 2];
      if (empty($language)) {
        $language = Localization::getLanguage($env);
      }
      $node = new Node($env, $node_name, NULL, $language, $path);

      $vars = array('node' => &$node);
      $env->hook('node_open', $vars);
      return $node;

    }

    /**
     * Fast load a node from its path, bypassing hooks and access checks.
     * Use with caution, only for performance-critical backoffice lists.
     *
     * @param Environment $env
     *   The Environment.
     * @param $path
     *   The real system path of the node.
     *
     * @return Node
     *   The built node object.
     */
    public static function fastLoadFromRealPath(Environment $env, $path, $language = NULL)
    {
      $node_name = basename($path);
      if (empty($language)) {
        $language = Localization::getLanguage($env);
      }
      $node = new Node($env, $node_name, NULL, $language, $path);
      // Explicitly mark as not forbidden to bypass access hook
      $node->forbidden = FALSE;
      // Cache the node path to prevent expensive nodePath lookups later
      Cache::storeNodePath($env, $path, true);
      return $node;
    }

    /**
     * Create an empty node.
     *
     * @param $env
     *   The Environment.
     * @param $father
     *   The node father (where the new empty node will be created).
     *
     * @return Node
     *   The node object.
     */
    public static function buildEmptyNode($env, $father, $lang = null)
    {
      $node = new Node($env, Node::NODE_NEW, $father, $lang);
      return $node;
    }

    /**
     * Remove an existing symlink between nodes.
     *
     * @param Environment $env
     *   The Environment.
     * @param $symlink_name
     *   The name of the symlink to be removed.
     * @param $symlink_folder
     *   The Folder (node) where the symlink is located.
     * @param $vars
     *  Mixed variables.
     */
    public static function unlinkNodes($env, $symlink_name, $symlink_folder, $vars = array())
    {
      // Set the behavior to adopt if the symlink does not exist.
      $if_not_exists = isset($vars['if_not_exists']) ? $vars['if_not_exists'] : 'error';

      // The container's own existence is checked here rather than left to
      // unlink(): the two failures read differently to a user, and the node
      // database has one code for "there is nothing to unlink" either way.
      if (!$env->db()->exists($symlink_folder)) {
        new Message($env,
          t('Error: could not unlink !symlink_name from !symlink_folder. !symlink_folder doesn\'t exist',
            array('!symlink_name' => $symlink_name, '!symlink_folder' => $symlink_folder)
          ),
          Message::MESSAGE_ERROR
        );
        return;
      }

      // Always 'ignore', never 'error': the database raises the same code for
      // "there was no such link" and "the removal failed", so asking it to
      // throw would collapse two messages into one. The return says which —
      // FALSE is "nothing to remove" — and an exception is then unambiguously
      // the second.
      try {
        $unlinked = $env->db()->unlink($symlink_name, $symlink_folder, array(
          'name' => $symlink_name,
          'if_not_exists' => 'ignore',
        ));
      }
      catch (\Quanta\Common\FilesDbException $e) {
        new Message($env,
          'Error: could not unlink ' . $symlink_name . ' from ' . $symlink_folder,
          Message::MESSAGE_ERROR
        );
        return;
      }

      if (!$unlinked && $if_not_exists === 'error') {
        new Message($env,
          t('Error: could not unlink !symlink_name from !symlink_folder. !symlink_folder/!symlink_name doesn\'t exist',
            array('!symlink_name' => $symlink_name, '!symlink_folder' => $symlink_folder)
          ),
          Message::MESSAGE_ERROR
        );
      }
    }

    /**
     * Create a symlink to a node inside a specified folder.
     *
     * @param Environment $env
     *   The Environment.
     *
     * @param $source_node
     *   The source node.
     *
     * @param $symlink_folder
     *   The folder to link to.
     *
     * @param array $vars
     *   Mixed variables
     *
     * @return bool
     *   True if the linking process was OK.
     */
    public static function linkNodes($env, $source_node, $symlink_folder, $vars = array())
    {
      // If no name is set for the symlink, use the source node name as default.
      $symlink_name = isset($vars['symlink_name']) ? $vars['symlink_name'] : $source_node;

      // Set the behavior to adopt if the symlink already exists.
      $if_exists = isset($vars['if_exists']) ? $vars['if_exists'] : 'error';

      // Both existence checks stay here: they are the two distinct messages a
      // user gets, and link() cannot tell them apart in its return.
      $db = $env->db();
      if (!$db->exists($source_node)) {
        new Message($env, 'Error: could not link ' . $source_node . ' into ' . $symlink_folder . '. ' . $source_node . ' doesn\'t exist', Message::MESSAGE_ERROR);
        return FALSE;
      }
      if (!$db->exists($symlink_folder)) {
        new Message($env, 'Error: could not link ' . $source_node . ' into ' . $symlink_folder . '. ' . $symlink_folder . ' doesn\'t exist', Message::MESSAGE_ERROR);
        return FALSE;
      }

      try {
        // 'override' is "make this link exist and point at the source", which
        // is how Doctor::checkBrokenLinks repairs a dangling one; both
        // implementations do a real unlink + link for it, because treating the
        // broken entry as present would leave it broken.
        return (bool) $db->link($source_node, $symlink_folder, array(
          'name' => $symlink_name,
          'if_exists' => $if_exists,
        ));
      }
      catch (\Quanta\Common\FilesDbException $e) {
        if ($e->getCode() == \Quanta\Common\FilesDbException::EXISTS) {
          new Message($env, 'Error: could not link ' . $source_node . ' into ' . $symlink_folder . '. ' . $symlink_folder . '/' . $symlink_name . ' already exists.', Message::MESSAGE_ERROR);
          return FALSE;
        }
        new Message($env, 'Error: could not link ' . $source_node . ' to ' . $symlink_folder, Message::MESSAGE_ERROR);
        return FALSE;
      }
    }

    /**
     * Updates a tpl file.
     *
     * @param Environment $env
     *   The environment.
     *
     * @param string $tpl_file
     *   The path of the tpl.
     *
     * @param string $tpl_contents
     *   The content of the tpl.
     */
    public static function updateTemplate($env, $tpl_file, $tpl_contents)
    {
      // Check if the template file exists. Throw a message if it doesn't.
      if (!is_file($tpl_file)) {
        new Message($env, 'Warning: trying to update a non-existing template: ' . $tpl_file, Message::MESSAGE_ERROR);
      } else {
        // Write the tpl file.
        $f = fopen($tpl_file, 'w');
        fwrite($f, $tpl_contents);
        fclose($f);
      }
    }

    /**
     * Create a node with basic values.
     * @param $env
     * @param $name
     * @param $father
     * @param array $vars
     * @return Node
     * @internal param $node
     */
    public static function buildNode($env, $name, $father, $vars = array(), $lang = null)
    {
      $node = NodeFactory::buildEmptyNode($env, $father, $lang);

      if (empty($vars['skip_normalize'])) {
        $name = Api::normalizePath($name);
      }
      $node->setName($name);

      foreach ($vars as $field_name => $field_value) {
        switch ($field_name) {
          case 'title':
            $node->setTitle($field_value);
            break;

          case 'body':
            $node->setBody($field_value);
            break;

          case 'teaser':
            $node->setTeaser($field_value);
            break;

          case 'language':
            $node->setLanguage($field_value);
            break;

          case 'status':
            $node->setStatus($field_value);
            break;

          case 'author':
            $node->setAuthor($field_value);
            break;

          case 'timestamp':
            $node->setTimestamp($field_value);
            break;

          case 'weight':
            $node->setWeight($field_value);
            break;

          default:
            $node->json->{$field_name} = $field_value;
            break;
        }
      }
      if (empty($node->getTimestamp())) {
        $node->setTimestamp(time());
      }

      $node->save();
      return $node;
    }

    /**
     * Gets the current viewed node.
     *
     * @param Environment $env
     *  The Environment.
     * @param bool $reload
     *  If TRUE, the loaded node will not be loaded from cache.
     *
     * @return Node
     *   The currently viewed node.
     */
    public static function current(Environment $env, $reload = FALSE)
    {
      static $current_node;

      if (!empty($current_node) && !$reload) {
        // Do nothing. Load from static cache.
      } elseif ($env->getContext() == Node::NODE_ACTION_ADD) {
        // Special case when we are in a "new node" add context.
        $current_node = NodeFactory::buildEmptyNode($env, $env->getRequestedPath());
      } elseif ($env->getContext() == 'qtag') {
        $current_node = NodeFactory::buildEmptyNode($env, NULL);
      } // We need to load the current node just once.
      else {
        $current_node = NodeFactory::load($env, $env->getRequestedPath());
      }
      return $current_node;
    }

    /**
     * Request to perform an action on the node. Checks permissions, builds the node
     * object and executes the action accordingly.
     *
     * @param $env Environment
     * @param $action string
     * @param $form_data
     * @return string
     */
    public static function requestAction(Environment $env, $action, array $form_data)
    {

      // TODO language management needs many further check that language actually exists
      // As well as security checks.
      $language = isset($form_data['language']->value) ? (array_pop($form_data['language']->value)) : Localization::LANGUAGE_NEUTRAL;
      //this array contains full form data (type,required,value)
      $full_form_data = [];
      // TODO: this is needed with new approach.
      foreach ($form_data as $k => $v) {

        if (is_array($v->value) && (count($v->value) == 1)) {
          $form_data[$k] = $v->value[0];
        } elseif (is_array($v->value)) {
          $form_data[$k] = $v->value;
        } else {

        }
        $full_form_data[$k] = $v;
      }
      // Prepare the response object.
      $response = new stdClass();
      $user = UserFactory::current($env);

      // When user didn't enter a path for a new node, create a candidate
      // path based on title.
      if (($action == Node::NODE_ACTION_ADD)) {

        if (trim($form_data['edit-path']) == '') {
          $node_name = $env->getCandidatePath($form_data['edit-title']);
          $father = $form_data['edit-father'];
        } else {
          $node_name = $form_data['edit-path'];
          $father = NULL;
        }
      } elseif ($action == Node::NODE_ACTION_DUPLICATE) {
        $node_name = $env->getCandidatePath($form_data['edit-title']);
        $father = $form_data['edit-father'];
      } else {
        $node_name = $form_data['edit-path'];
        $father = isset($form_data['edit-father']) ? $form_data['edit-father'] : NULL;
      }
      $env->setData('action', $action);

      // Duplicate and change-author write as soon as they are dispatched, so
      // they are authorized here, before anything is written, against the
      // nodes they touch. The access check further down comes after these
      // writes and is made against the father named in the request.
      if ($action == Node::NODE_ACTION_DUPLICATE || $action == Node::NODE_ACTION_CHANGE_AUTHOR) {
        $source_node = (isset($form_data['edit-path']) && is_string($form_data['edit-path'])) ? NodeFactory::load($env, $form_data['edit-path']) : NULL;
        $allowed = ($action == Node::NODE_ACTION_DUPLICATE)
          ? self::mayDuplicate($env, $source_node, $father)
          : self::mayChangeAuthor($env, $source_node, isset($form_data['author']) ? $form_data['author'] : NULL);
        if (!$allowed) {
          $response->redirect = '/403';
          return json_encode($response);
        }
      }

      if ($action == Node::NODE_ACTION_DUPLICATE) {
        $duplicate_overrides = ['title' => $form_data['edit-title']];
        self::duplicate($env, $source_node, $node_name, $father, $language, true, $duplicate_overrides, ['description'], $form_data['exclude'], TRUE);
      } elseif ($action == Node::NODE_ACTION_CHANGE_AUTHOR) {
        $payload_data = isset($form_data['payload']) && $form_data['payload'] ? explode(',', $form_data['payload']) : array();
        self::changeAuthor($env, $source_node, $form_data['author'], $form_data['subnodes'], $payload_data, TRUE);
      }

      $path = $env->nodePath($node_name);
      // An existing node stays where it is, whatever father the request names.
      $is_update = ($action == Node::NODE_ACTION_EDIT || $action == Node::NODE_ACTION_CHANGE_AUTHOR) && !empty($path);
      $node = new Node($env, $node_name, $is_update ? NULL : $father, $language, $path);
      if ($is_update) {
        $node->buildFather();
      }

      // Setup the after-save redirect.
      if (isset($form_data['redirect'])) {
        $node->setData('redirect', $form_data['redirect']);
      }
      // Perform the requested action.
      switch ($action) {
        case Node::NODE_ACTION_ADD:
        case Node::NODE_ACTION_EDIT:
        case Node::NODE_ACTION_DUPLICATE:
        case Node::NODE_ACTION_CHANGE_AUTHOR:
          if ($is_update) {
            // The node itself decides who may edit it, not its father. Its
            // permissions are in its main document, not in its translations.
            $access_check = NodeAccess::check($env, $action, array('node' => NodeFactory::load($env, $node_name, Localization::LANGUAGE_NEUTRAL)));
          }
          elseif (empty($node->father) || !$node->father->exists) {
            $access_check = FALSE;
          }
          else {
            // A node that doesn't exist yet is added to its father, whichever
            // action the request names.
            $access_check = NodeAccess::check($env, Node::NODE_ACTION_ADD, array('node' => $node->father));
            // Setup the path of the node to be created.
            $node->path = $node->father->path . '/' . $node_name;
            $node->setAuthor($user->getName());
          }

          // Check if the user can access node add / edit for this node.
          if ($access_check) {
            if (isset($form_data['edit-title'])) {
              // Setup all node data (title, Body, etc.)
              $node->setTitle($form_data['edit-title']);
            }
            if (isset($form_data['edit-content'])) {
              $node->setBody($form_data['edit-content']);
            }
            if (isset($form_data['edit-author'])) {
              $node->setAuthor($form_data['edit-author']);
            }
            if (isset($form_data['edit-teaser'])) {
              $node->setTeaser($form_data['edit-teaser']);
            }
            if (isset($form_data['edit-weight'])) {
              $node->setWeight($form_data['edit-weight']);
            }
            if (isset($form_data['edit-date'])) {
              $datetime = strtotime($form_data['edit-date'] . ' ' . $form_data['edit-time']);
              $node->setTimestamp($datetime > 0 ? $datetime : time());
            }
            // Also setup the temporary file directory for the upload: only
            // one issued to this session for this node, as anything else
            // names any path, or another node's uploads.
            if (isset($form_data['tmp_files_dir'])) {
              $tmp_files_dir = FileObject::uploadDirIsFor($env, $form_data['tmp_files_dir'], $node) ? $form_data['tmp_files_dir'] : NULL;
              $node->setData('tmp_files_dir', $tmp_files_dir);
            }
            if (isset($form_data['files_count'])) {
              $node->setData('files_count', $form_data['files_count']);
            }
            // TODO complete validation code.
            if (!empty($form_data['edit-thumbnail'])) {
              $node->setThumbnail(Api::normalizeFilePath($form_data['edit-thumbnail']));
            }

            if (isset($form_data['author'])) {
              $node->setAuthor($form_data['author']);
            }

            if (isset($form_data['edit-status'])) {
              $node->setStatus($form_data['edit-status']);
            }

            // A password field left empty keeps the password.
            if (isset($form_data['password']) && $form_data['password'] !== '') {
              //check if repeated password no equal the real password
              if (isset($form_data['password_rp']) && $form_data['password'] != $form_data['password_rp']) {
                new Message($env,
                  t('Password fields are not the same.'),
                  Message::MESSAGE_WARNING
                );
                $response->errors = Message::burnMessages();
              }
              elseif (strlen($form_data['password']) < User::USER_PASSWORD_MIN_LENGTH) {
                new Message($env,
                  t('Password should be at least %length characters long.', array('%length' => User::USER_PASSWORD_MIN_LENGTH)),
                  Message::MESSAGE_WARNING
                );
                $response->errors = Message::burnMessages();
              }
              else {
                $pass = UserFactory::passwordEncrypt($form_data['password']);
                $node->json->password = $pass;
              }
            }

            $vars = array(
              'node' => &$node,
              'data' => $form_data,
              'full_form_data' => $full_form_data,
              'action' => $action,
              'form_validated' => true,
            );
            // Run the node presave hook.
            $env->hook('node_presave', $vars);

            //general form validation
            $validation_status = self::validateFormData($env, $full_form_data);

            //custom form validation
            //to use it you should add hidden input with name "form_validate" and value it is the name of of the form
            //For example: form_validate => profile_form So the hook : <hook_name>_shadow_profile_form_pre_validate
            //and then you can perfom a custom validation also you can use $vars['full_form_data'] to get full form data (name,type,required,length)
            //then change $vars['form_validated'] to false and the errors will be returned (see validateFormData function)
            if (isset($form_data['form_validate']) && !is_array($form_data['form_validate'])) {
              $form_data['form_validate'] = array($form_data['form_validate']);
            }

            if (isset($form_data['form_validate'])) {
              foreach ($form_data['form_validate'] as $form) {
                if (!empty($form)) {
                  $env->hook('shadow_' . $form . '_pre_validate', $vars);
                }
              }
            }
            // A node without a name would be saved in its father's directory. What
            // the form says about an empty title is up to its own validation.
            $valid = $node->validate() && $validation_status && $vars['form_validated'];
            if ($valid && trim((string) $node->getName()) === '') {
              new Message($env, t('Node title can not be empty.'), Message::MESSAGE_WARNING, Message::MESSAGE_TYPE_VALIDATION);
              $valid = FALSE;
            }
            // If the node is validated, proceed with saving it.
            if ($valid) {
              if ($is_update) {
                User::keepAccountInMainDocument($env, $node);
              }
              $node->save();
              // Hook node_add_complete, node_edit_complete, etc.
              $env->hook($action . '_complete', $vars);
              if (isset($form_data['shadow_response']) && $form_data['shadow_response']) {
                $child_node = isset($form_data['shadow_child_node']) && !empty($form_data['shadow_child_node']) ? '-' . $form_data['shadow_child_node'] : '';
                $current_node_name = isset($form_data['shadow_node']) && !empty($form_data['shadow_node']) ? $form_data['shadow_node'] : $node->getName();
                $node_name = $current_node_name . $child_node;
                $translated_text = Localization::translatableText($env, 'Lo farò più tardi', 'will-do-it-later');
                $buttons = array('skip' => ['title' => $translated_text, 'class' => 'shadow-skip']);
                $shadow_data = array(
                  'module' => $form_data['shadow_module'],
                  'context' => $form_data['shadow_context'],
                  'widget' => $form_data['shadow_widget'],
                  'language' => isset($form_data['shadow_language']) ? $form_data['shadow_language'] : null,
                  'components' => explode(',', $form_data['shadow_components']),
                  'node' => $node_name,
                  'father' => $current_node_name,
                  'redirect' => isset($form_data['shadow_redirect']) ? $form_data['shadow_redirect'] : null,
                  'entity' => isset($form_data['shadow_entity']) ? $form_data['shadow_entity'] : null,
                  'opening_shadow' => 'new',
                  'buttons' => $buttons,
                );
                if (isset($form_data['shadow_extra_attributes_keys']) && !empty($form_data['shadow_extra_attributes_keys'])) {
                  if (is_array($form_data['shadow_extra_attributes_keys'])) {
                    foreach ($form_data['shadow_extra_attributes_keys'] as $index => $key) {
                      $shadow_data [$key] = $form_data['shadow_extra_attributes_values'][$index];
                    }
                  } else {
                    $shadow_data[$form_data['shadow_extra_attributes_keys']] = $form_data['shadow_extra_attributes_values'];
                  }
                }
                $response->shadow = $shadow_data;
              } elseif (isset($form_data['without_redirect']) && !empty($form_data['without_redirect'])) {
                $response->close = true;
              } else {
                // Check if 'current_url' is set in the form data, if not, default to the father node's name.
                $redirect_url = isset($form_data['current_url']) ? $form_data['current_url'] : '/' . $node->getFather()->getName() . '/';
                // Set the redirect URL in the response. If 'redirect' is not empty in the form data, use it, otherwise, use the calculated $redirect_url.
                $response->redirect = !empty($form_data['redirect']) ? $form_data['redirect'] : $redirect_url;
              }
            } else {
              // TODO: make this good.
              $response->shadowErrors = Message::burnMessages(Message::MESSAGE_TYPE_VALIDATION, true);
              http_response_code(400);
            }
          } else {
            // Access denied.
            $response->redirect = '/403';

          }

          break;

        // User requested to delete a Node...
        case
        Node::NODE_ACTION_DELETE:
          // Check if the node not exists in this language get the default language
          // (hasTranslation() asks the index for the node's languages and keeps
          // the same stat as its fallback).
          if (!empty($language) && !$node->hasTranslation($language)) {
            $node = new Node($env, $node_name, $father, Localization::getFallbackLanguage($env), $path);
          }
          // Check that the current user has the right to delete the node.
          $has_access = (NodeAccess::check($env, Node::NODE_ACTION_DELETE, array('node' => $node)));
          if ($has_access) {
            // Delete the node...
            $node->delete();
            // ...and display a confirmation message.
            new Message($env, t('@node was deleted correctly', array('@node' => $node->getTitle())));
            // Check if 'current_url' is set in the form data, if not, default to the father node's name.
            $redirect_url = isset($form_data['current_url']) ? $form_data['current_url'] : '/' . $node->getFather()->getName() . '/';
            // Set the redirect URL in the response. If 'redirect' is not empty in the form data, use it, otherwise, use the calculated $redirect_url.
            $response->redirect = !empty($form_data['redirect']) ? $form_data['redirect'] : $redirect_url;
          } else {
            $response->redirect = '/403';
          }
          break;
      }

      // Encode the response JSON code.
      $response_json = json_encode($response);

      return $response_json;
    }


    /**
     * Render a node, by building its template.
     *
     * @param Environment $env
     *   The Environment.
     *
     * @param $node_name
     *   The name of the node to be rendered..
     *
     * @return string
     *   The rendered HTML of the node object.
     */
    public static function render(Environment $env, $node_name = NULL, $language = NULL, $tpl = null, $module = null)
    {
      $node = empty($node_name) ? NodeFactory::current($env) : NodeFactory::load($env, $node_name);
      $tpl = new NodeTemplate($env, $node, $tpl, $module);
      return $tpl->getHtml();
    }

    /**
     * Validate form data
     *
     * @param Environment $env
     *   The Environment.
     *
     * @param $full_form_data
     *   The array of full form data
     *
     * @return boolean
     *
     */
    public static function validateFormData(Environment $env, $full_form_data)
    {
      $validation_status = true;
      foreach ($full_form_data as $form_item => $form_item_data) {
        $value = $form_item_data->value;
        if (is_array($value) && count($value) == 1) {
          $value = $value[0];
        }
        $length = (!empty($form_item_data->length) ? $form_item_data->length : 50000);
        $required = $form_item_data->required ? true : null;
        $attributes = array('length' => $length, 'type' => $form_item_data->type, 'required' => $required, 'name' => $form_item, 'value' => $value);
        $form_state = null;
        $input_item = FormFactory::createInputItem($env, $attributes, $form_state);
        $input_item->validate();
        if (!$input_item->getValidationStatus()) {
          $validation_status = false;
          self::shadowMessage($env, $input_item->getValidationMessage(), $form_item);
        }
      }
      return $validation_status;
    }

    public static function shadowMessage($env, $message, $form_item_name)
    {
      return new Message($env,
        $message,
        Message::MESSAGE_WARNING,
        Message::MESSAGE_TYPE_SCREEN,
        Message::MESSAGE_NOMODULE,
        $form_item_name
      );
    }

    /**
     * Copies a node, with its translations, files and (optionally) subnodes.
     *
     * @param bool $check_access
     *   When TRUE, a subnode the current user may not view is not copied, nor
     *   is anything below it. requestAction() authorizes the source node and
     *   the destination before calling this; this keeps the copy to what the
     *   user may see. Callers acting on their own behalf (no request) leave
     *   it FALSE.
     */
    public static function duplicate($env, $source_node, $new_node_name, $father, $language = Localization::LANGUAGE_NEUTRAL, $subnodes = true, $overrides = array(), $overrides_sub_nodes = array(), $exclude = '', $check_access = FALSE)
    {
      $exclude = explode(',', $exclude);
      $new_node = self::createNode($env, $source_node, $new_node_name, $father, $language, $overrides, $exclude);
      // Check if the node have multiple language files. langs() reports them
      // directly, so no filename parsing: the '' entry is the neutral document,
      // which the data_*.json glob this replaced never matched either, and the
      // codes are exact where that glob's \w+ was not — the old pattern read
      // 'pt-br' as 'br' and then duplicated a language the source does not have.
      $language_codes = array_values(array_filter(
        $env->db()->langs($source_node->getName(), array('at' => $source_node->path))
      ));
      foreach ($language_codes as $lang) {
        // NOTE: $language is deliberately not skipped here. The guard this
        // replaced compared a full file path against a language code, so it
        // never fired, and createNode() for $language is idempotent.
        // Load the description node
        $source_desc_node = NodeFactory::load($env, $source_node->getName(), $lang);
        // Every translation of the copy leaves out $exclude. This loop writes
        // each translation again from the source's document, the one
        // createNode() wrote above included, so without $exclude here the
        // excluded attributes would be copied back.
        self::createNode($env, $source_desc_node, $new_node_name, $father, $lang, $overrides, $exclude);
      }
      // Copy all other files (e.g., images, etc.) except `data*.json`
      $all_files = glob($source_node->path . '/*'); // Get all files in the directory
      if (count($all_files)) {
        foreach ($all_files as $file) {
          $file_name = basename($file);
          // Exclude files that are `data.json` or `data_<language>.json`
          if (!preg_match('/^data(_[a-zA-Z]+)?\.json$/', $file_name)) {
            $new_file_path = $new_node->path . '/' . $file_name;
            copy($file, $new_file_path);
          }
        }
      }
      // If subnodes should be cloned
      if ($subnodes) {
        $source_sub_nodes = new DirList($env, $source_node->name, null, [], 'node');
        foreach ($source_sub_nodes->getItems() as $subnode) {
          if ($check_access && !NodeAccess::check($env, Node::NODE_ACTION_VIEW, array('node' => $subnode))) {
            continue;
          }
          // Replace the source node name in subnode with the new node's name
          $new_subnode_name = str_replace($source_node->name, $new_node_name, $subnode->name);
          if (!str_contains($subnode->name, $source_node->name)) {
            $new_subnode_name = $env->getCandidatePath($subnode->getTitle());
          }
          // Node names are unique across the tree, and a Node built with the
          // name of an existing node saves into that node, wherever it is. A
          // subnode name that maps onto an existing node would overwrite it,
          // so the copy takes a free variant of the name instead.
          elseif ($env->db()->exists($new_subnode_name)) {
            $new_subnode_name = $env->getCandidatePath($new_subnode_name);
          }
          // Fix the father name
          $new_subnode_father = str_replace($source_node->father, $new_node_name, $new_node_name);
          // Recursively clone subnodes
          foreach ($overrides_sub_nodes as $key) {
            if($new_subnode_name != $new_node->name . '-' . $key){
              $overrides = [];
            }
          }
          self::duplicate($env, $subnode, $new_subnode_name, $new_subnode_father, null, true, $overrides, array(), '', $check_access);
        }
      }
      // Return the new cloned node
      return $new_node;
    }

    /**
     * Makes $author the author of a node and, optionally, of its subnodes.
     *
     * @param array $payload
     *   Further JSON attributes to set to $author on each node, for sites that
     *   keep the owner in a field of their own. The attributes in
     *   PROTECTED_ATTRIBUTES are never set this way.
     * @param bool $check_access
     *   When TRUE, a subnode the current user may not edit is left as it is,
     *   with everything below it. requestAction() authorizes the node itself
     *   before calling this. Callers acting on their own behalf (no request)
     *   leave it FALSE.
     */
    public static function changeAuthor($env, $node, $author, $subnodes = true, $payload = array(), $check_access = FALSE)
    {
      $payload = array_diff(array_filter(array_map('trim', $payload), 'strlen'), self::PROTECTED_ATTRIBUTES);
      $node->setAuthor($author);
      foreach ($payload as $key) {
        $node->setAttributeJSON($key, $author);
      }
      $default_lang = Localization::getFallbackLanguage($env);
      if (!$node->hasTranslation($default_lang)) {
        $node->setLanguage(Localization::LANGUAGE_NEUTRAL);
      }
      $node->save();
      if ($subnodes) {
        $subnodes = new DirList($env, $node->name, null, [], 'node');
        foreach ($subnodes->getItems() as $subnode) {
          if ($check_access && !NodeAccess::check($env, Node::NODE_ACTION_EDIT, array('node' => $subnode))) {
            continue;
          }
          self::changeAuthor($env, $subnode, $author, true, $payload, $check_access);
        }
      }
    }

    /**
     * Checks that the current user may duplicate a node under a father.
     *
     * The copy is new content under the father, made from what the source
     * shows. So the user needs view access to the source and add access to
     * the father. The father may not be the source or anything below it,
     * because then the copy would be inside the subtree being copied, and
     * would be copied again without end.
     *
     * Accounts are created by registration, not by copying one. A copy of a
     * user node would put that account's email on a second node, and a copy
     * made directly in the users container would be taken for an account
     * wherever a user is resolved from an email.
     */
    private static function mayDuplicate(Environment $env, $source_node, $father_name)
    {
      if (empty($source_node) || !$source_node->exists || !is_string($father_name) || $father_name === '') {
        return FALSE;
      }
      $father_node = NodeFactory::load($env, $father_name);
      if (!$father_node->exists) {
        return FALSE;
      }
      // The lineage, not getFather(): duplicate() reads the source's father
      // property as a string, and getFather() would set it to a Node.
      $source_node->buildLineage();
      if ($father_node->getName() == self::USERS_CONTAINER || array_key_last($source_node->getLineage()) === self::USERS_CONTAINER) {
        return FALSE;
      }
      $father_node->buildLineage();
      if ($father_node->getName() == $source_node->getName() || $father_node->hasParent($source_node->getName())) {
        return FALSE;
      }
      return NodeAccess::check($env, Node::NODE_ACTION_VIEW, array('node' => $source_node))
        && NodeAccess::check($env, Node::NODE_ACTION_ADD, array('node' => $father_node));
    }

    /**
     * Checks that the current user may make $author the author of a node.
     *
     * Changing the author rewrites the node, so it takes a logged-in user with
     * edit access to it. changeAuthor() checks subnodes one by one as it
     * reaches them. The new author has to be an existing user, which is what
     * Node::validate() asks of every saved node: changeAuthor() saves without
     * validating.
     */
    private static function mayChangeAuthor(Environment $env, $node, $author)
    {
      if (UserFactory::current($env)->isAnonymous()) {
        return FALSE;
      }
      if (empty($node) || !$node->exists || !is_string($author) || $author === '') {
        return FALSE;
      }
      $author_user = new User($env, $author);
      if (!$author_user->exists) {
        return FALSE;
      }
      return NodeAccess::check($env, Node::NODE_ACTION_EDIT, array('node' => $node));
    }

    private static function createNode($env, $source_node, $new_node_name, $father, $language, $overrides = [], $exclude = [])
    {
      $new_node = new Node($env, $new_node_name, $father, $language);
      // A clone: NodeFactory::load() keeps the source object for the rest of
      // the request, and what is removed from the copy below must not be
      // removed from the source's JSON as well.
      $new_node->json = clone $source_node->json;
      foreach (self::UNCOPIED_ATTRIBUTES as $key) {
        $new_node->removeAttributeJSON($key);
      }
      $new_node->setTitle($source_node->getTitle());
      $new_node->setTeaser($source_node->getTeaser());
      $new_node->setBody($source_node->getBody());
      $new_node->setAuthor($source_node->getAuthor());
      $new_node->setThumbnail($source_node->getThumbnail());
      $new_node->setStatus($source_node->getStatus());
      foreach ($overrides as $key => $value) {
        switch ($key) {
          case 'author':
            $new_node->setAuthor($value);
            break;
          case 'title':
            $new_node->setTitle($value);
            break;

          default:
            $new_node->setAttributeJSON($key, $value);
            break;
        }
      }
      foreach ($exclude as $key) {
        $new_node->removeAttributeJSON($key);
      }
      $new_node->save();
      return $new_node;
    }

  }
