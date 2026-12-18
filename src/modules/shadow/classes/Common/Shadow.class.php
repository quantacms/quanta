<?php
namespace Quanta\Common;
use Quanta\Qtags\ShadowTab;

/**
 * Class Shadow
 */
class Shadow extends Page {
  /**
   * Components that render no node, so they may open on any page: the user
   * forms, which show the current user's own data or none, and the image
   * preview, which checks the node it is about itself.
   */
  const NODE_FREE_COMPONENTS = array(
    'user_login_form',
    'user_register_form',
    'user_reset_password_form',
    'user_edit_form',
    'preview_img',
  );

  /**
   * The shadow data as the client sent it.
   *
   * @var array
   */
  private $request_data = array();

  private $tabs = array();
  private $widget;
  public $buttons = array();
  public $extra = array();
  public $components = array();
  public $title = '';
  public $priority = 0;
  /**
   * @var Node $node.
   */
  private $node;

  /**
   * Construct the Shadow.
   *
   * @param Environment $env
   *   The Environment.
   * @param object $data
   *   The shadow data.
   */
  public function __construct($env, $data = NULL) {
    $this->env = $env;
    $data = is_array($data) ? $data : array();
    $this->request_data = $data;
    $this->widget = self::requestWidget($data);
    $this->setLanguage(!empty($data['language']) ? $data['language'] : Localization::getLanguage($env));

    // A component names a hook, so only a plain name can be one.
    if (isset($data['components']) && is_array($data['components'])) {
      $this->components = array_values(array_filter($data['components'], function ($component) {
        return is_string($component) && preg_match('/^[A-Za-z0-9_]+$/', $component);
      }));
    }

    if (isset($data['redirect'])) {
      $this->setData('redirect', $data['redirect']);
    }

    // TODO: default to home is not making sense.
    $this->node = (isset($data['node'])) ? NodeFactory::load($env, $data['node'], $this->getLanguage()) : new Node($env, NULL);


      foreach ($data as $key => $value) {
        if (empty($this->getData($key))) {
          $this->setData($key, $value);
        }
      }

    // Buttons sent by the client are text: they are printed into the page,
    // so they are escaped here, and a link may only be a web address.
    if (isset($data['buttons']) && is_array($data['buttons'])) {
      foreach ($data['buttons'] as $button) {
        $button = self::requestButton($button);
        if ($button !== NULL) {
          $this->addButton($button['action'], $button);
        }
      }
    }
  }

  /**
   * Checks a requested shadow before any of it is used.
   *
   * The widget names a template file, and the context is printed into the
   * page and becomes the action that the shadow's forms submit, so both must
   * be plain names, and the widget must be one of the shadow templates.
   *
   * @param Environment $env
   *   The Environment.
   * @param mixed $data
   *   The decoded shadow request.
   *
   * @return int|null
   *   NULL when the shadow may be built, or the HTTP status to refuse it with.
   */
  public static function requestError(Environment $env, $data) {
    if (!is_array($data)) {
      return 400;
    }
    foreach (array('context', 'language') as $key) {
      if (!empty($data[$key]) && !(is_string($data[$key]) && preg_match('/^[A-Za-z0-9_-]+$/', $data[$key]))) {
        return 400;
      }
    }
    if (isset($data['node']) && !is_string($data['node'])) {
      return 400;
    }
    if (isset($data['components']) && !is_array($data['components'])) {
      return 400;
    }
    $widget = self::requestWidget($data);
    if (!is_string($widget) || !preg_match('/^[A-Za-z0-9_-]+$/', $widget) || !is_file($env->getModulePath('shadow') . '/tpl/' . $widget . '.inc')) {
      return 404;
    }
    return NULL;
  }

  /**
   * The widget a shadow request asks for, the single one by default.
   *
   * @param array $data
   *   The decoded shadow request.
   *
   * @return mixed
   *   The requested widget.
   */
  private static function requestWidget(array $data) {
    return (isset($data['widget']) && $data['widget'] !== '') ? $data['widget'] : 'single';
  }

  /**
   * Makes a button sent by the client safe to print.
   *
   * @param mixed $button
   *   The button as sent.
   *
   * @return array|null
   *   The button with escaped fields, or NULL if it can't be one.
   */
  private static function requestButton($button) {
    if (!is_array($button)) {
      return NULL;
    }
    $action = isset($button['action']) ? $button['action'] : '';
    if (!is_string($action) || !preg_match('/^[A-Za-z0-9_-]*$/', $action)) {
      return NULL;
    }
    $safe = array('action' => $action);
    foreach (array('title', 'class') as $field) {
      if (isset($button[$field]) && is_scalar($button[$field])) {
        $safe[$field] = self::escapeText($button[$field]);
      }
    }
    if (isset($button['link']) && is_string($button['link']) && preg_match('#^(https?://|/(?!/))#i', $button['link'])) {
      $safe['link'] = self::escapeText($button['link']);
    }
    return $safe;
  }

  /**
   * Makes a value sent by the client plain text in a template.
   *
   * It is HTML-escaped, and the characters of Qtag markup are encoded too: a
   * template prints such values inside a Qtag's attributes as well as into
   * HTML, and the rendered page is read again as Qtag markup.
   *
   * @param mixed $value
   *   The value.
   *
   * @return string
   *   The value, safe to print.
   */
  public static function escapeText($value) {
    return strtr(htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'), array(
      '[' => '&#91;',
      ']' => '&#93;',
      '{' => '&#123;',
      '}' => '&#125;',
      '|' => '&#124;',
      ':' => '&#58;',
    ));
  }

  /**
   * Whether a value of the shadow's data is the one the client sent.
   *
   * @param string $key
   *   The data key.
   *
   * @return bool
   *   TRUE if the client sent the value under that key.
   */
  public function isRequestValue($key) {
    return array_key_exists($key, $this->request_data) && $this->getData($key) === $this->request_data[$key];
  }

  /**
   * The nodes the shadow is about.
   *
   * A shadow is requested on its node's path, and its forms render the node
   * of the path. The node named in the request is the same one when the
   * shadow is opened as usual; if it is another, both count.
   *
   * @return Node[]
   *   The existing nodes.
   */
  private function formNodes() {
    $nodes = array();
    $current = NodeFactory::current($this->env);
    if ($current->exists) {
      $nodes[] = $current;
    }
    if ($this->node->exists && $this->node->getName() != $current->getName()) {
      $nodes[] = $this->node;
    }
    return $nodes;
  }

  /**
   * Whether the shadow may open for the current user.
   *
   * The page checks let a shadow open on a page the user can't view, so that
   * a login form can open there. Components that render the node, though,
   * may only run for a user who can view it, or add under it.
   *
   * @return bool
   *   TRUE if the shadow may open.
   */
  public function mayOpen() {
    if (empty(array_diff($this->components, self::NODE_FREE_COMPONENTS))) {
      return TRUE;
    }
    $adding = $this->env->getContext() == Node::NODE_ACTION_ADD;
    foreach ($this->formNodes() as $node) {
      $may_view = NodeAccess::check($this->env, Node::NODE_ACTION_VIEW, array('node' => $node));
      if (!$may_view && !($adding && NodeAccess::check($this->env, Node::NODE_ACTION_ADD, array('node' => $node)))) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Whether the current user may use a node form of this shadow.
   *
   * The context is the action the form submits, so the form is held to the
   * check that action faces: adding under the node, deleting it, or
   * otherwise editing it. A duplicate needs only to view the node here; the
   * save checks the father it is duplicated under.
   *
   * @param string $action
   *   The node action to check instead of the one the context implies.
   *
   * @return bool
   *   TRUE if the user may use the form on the shadow's nodes.
   */
  public function mayManageNode($action = NULL) {
    if ($action === NULL) {
      switch ($this->env->getContext()) {
        case Node::NODE_ACTION_ADD:
        case Node::NODE_ACTION_DELETE:
          $action = $this->env->getContext();
          break;

        case Node::NODE_ACTION_DUPLICATE:
          $action = Node::NODE_ACTION_VIEW;
          break;

        default:
          $action = Node::NODE_ACTION_EDIT;
      }
    }
    $nodes = $this->formNodes();
    foreach ($nodes as $node) {
      if (!NodeAccess::check($this->env, $action, array('node' => $node))) {
        return FALSE;
      }
    }
    return !empty($nodes);
  }

  /**
   * Load all the components via hook.
   */
  public function loadComponents() {
    foreach ($this->components as $component) {
	    $vars = array('shadow' => &$this);
      $this->env->hook('shadow_' . $component, $vars);
    }
  }
  
  /**
   * Renders a Shadow using the Page class.
   */
  public function render() {
    $tabs = $this->getTabs();
    $tab_titles = '';
    $tab_contents = '';
    $enabled_tab = NULL;

    $i = 0;
    ksort($tabs);

    // Cycle through all the tabs of the overlay form (Shadow)
    // and render them.
    foreach ($tabs as $wtabs) {
      foreach ($wtabs as $tab) {
        $i++;
        $attr = array();

        $tab_title = new \Quanta\Qtags\ShadowTab($this->env, $attr, $i);
        $tab_content = new \Quanta\Qtags\ShadowContent($this->env, $attr, $i);
        $tab_title->setHtmlBody($tab['title']);

        // A tab can be null in case of single-page Shadows.
        if ($tab['title'] != NULL) {
          if (empty($enabled_tab)) {
            $enabled_tab = $i;
            $tab_title->addClass('enabled');
            $tab_content->addClass('enabled');
          }
          $tab_titles .= $tab_title->render();
        }
        else {
          $tab_content->addClass('hidden');
        }

        $tab_content->setHtmlBody($tab['content']);
        $tab_contents .= $tab_content->render();
      }
    }
    $this->setData('tab_titles', $tab_titles);
    $this->setData('title', $this->title);
    $this->setData('tab_contents', $tab_contents);
    $this->setData('buttons', $this->buttons);
    // The widget was checked to be one of the shadow templates.
    $this->setData('content', file_get_contents($this->env->getModulePath('shadow') . '/tpl/' . $this->getWidget() . '.inc'));
    $this->buildHTML();
    return '<div id="shadow-item" class="grid grid-gap-0">' . $this->html . '</div>';
  }

  /**
   * Add a submit button to the shadow.
   * @param $action
   * @param $button
   */
  public function addButton($action, $button) {
    $this->buttons[$action] = $button;
  }
  /**
   * Set Title of the shadow.
   * @param string $title
   * @param int $priority
   */
  public function setTitle($title,$priority=0) {
    if ($priority >= $this->priority) {
      $this->priority = $priority;
      $this->title = '<h3 class="shadow-title">'.$title.'</h3>';
    }
  }
  /**
   * Get the buttons.
   * @return array
   */
  public function getButtons() {
    return $this->buttons;
  }

  /**
   * Add a tab to the Shadow form.
   *
   * @param string $title
   *   The tab title.
   * @param string $content
   *   The tab content.
   * @param double $weight
   *   The tab weight.
   * @param string $classes
   *   Classes of the tabbed item.
   */
  public function addTab($title, $content, $weight = 1, $classes = NULL) {
    while (isset($this->tabs[$weight])) {
      $weight += 1;
    }
    $this->tabs[$weight][$this->env->getContext()] = array('title' => $title, 'content' => $content, 'classes' => $classes);
  }

  /**
   * Add an extra HTML to the Shadow form.
   *
   * @param string $content
   *   The extra content.
   * @param int $weight
   *   The extra content weight.
   */
  public function addExtra($content, $weight = 1) {
    $this->addData('extra', array(array('content' => $content, 'weight' => $weight)));
  }

  /**
   * Get the Shadow's extra html.
   *
   * @return array
   *   The shadow's extra content.
   */
  public function getExtra() {
    return $this->getData('extra');
  }

  /**
   * Get the tabs of the shadow.
   *
   * @return array
   *   All the tabs of the shadow.
   */
  public function getTabs() {
    return $this->tabs;
  }

  /**
   * Get the widget used for the shadow.
   *
   * @return mixed
   *   The widget of the shadow.
   */
  public function getWidget() {
    return $this->widget;
  }

  /**
   * Get the node related to the shadow.
   *
   * @return Node
   *   The node for which the shadow has been opened.
   */
  public function getNode() {
    return $this->node;
  }

  /**
   * Check if there is an open shadow.
   *
   * @param Environment $env
   *   The Environment.
   *
   * @return bool
   *   True if there is an open shadow request.
   */
  public static function isOpen($env) {
    return !empty($env->getData('shadow'));
  }
}
