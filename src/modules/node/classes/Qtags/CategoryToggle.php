<?php
namespace Quanta\Qtags;
use Quanta\Common\Environment;
use Quanta\Common\Node;
use Quanta\Common\NodeAccess;
use Quanta\Common\NodeFactory;

/**
 * Creates a link to add/remove a node from a given category.
 */
class CategoryToggle extends Link {
  public $link_class = array('category-toggle');
  /**
   * @return string
   *   The rendered Qtag.
   */
  public function render() {
    // If no target is specified, use the current Node as a target.
    $category = \Quanta\Common\NodeFactory::load($this->env, $this->getTarget());
    $node = \Quanta\Common\NodeFactory::loadOrCurrent($this->env, $this->getAttribute('node'));

    $can_toggle = self::canToggle($this->env, $node, $category);
    // Toggle is triggered.
    if ($can_toggle && $this->hasAttribute('toggle')) {
      self::toggle($this->env, $node, $category);
    }

    $add_title = empty($this->getAttribute('add_title')) ?
      t('&star; Add in !title', array('!title' => $category->getTitle()))
      : $this->getAttribute('add_title');

    $remove_title = empty($this->getAttribute('remove_title')) ?
      t('&star; Remove from !title', array('!title' => $category->getTitle()))
      : $this->getAttribute('remove_title');

    if (!$category->hasChild($node->getName())) {
      $this->setAttribute('title', $add_title);
      $this->addClass('category-toggle-add');
    }
    else {
      $this->setAttribute('title', $remove_title);
      $this->addClass('category-toggle-remove');
    }

    $this->html_params['data-add-title'] = urlencode($add_title);
    $this->html_params['data-remove-title'] = urlencode($remove_title);
    $this->html_params['data-node'] = $node->getName();
    $this->html_params['data-category'] = $category->getName();

    // Check if the user has the permission to add the node in the category.
    if ($can_toggle) {
      return parent::render();
    }
  }

  /**
   * Check that the current user may add a node to a category or remove it.
   *
   * @param Environment $env
   *   The Environment.
   * @param Node $node
   *   The node.
   * @param Node $category
   *   The category.
   *
   * @return bool
   *   TRUE if the user may add to the category and edit the node.
   */
  public static function canToggle(&$env, $node, $category) {
    // NodeAccess complains about a node that doesn't exist: ask only for real ones.
    return $node->exists && $category->exists
      && NodeAccess::check($env, Node::NODE_ACTION_ADD, array('node' => $category))
      && NodeAccess::check($env, Node::NODE_ACTION_EDIT, array('node' => $node));
  }

  /**
   * Add a node to a category, or remove it if it is already there.
   *
   * @param Environment $env
   *   The Environment.
   * @param Node $node
   *   The node.
   * @param Node $category
   *   The category.
   *
   * @return bool|null
   *   Whether the node is in the category afterwards, or NULL when the
   *   current user may not toggle it.
   */
  public static function toggle(&$env, $node, $category) {
    if (!self::canToggle($env, $node, $category)) {
      return NULL;
    }
    if (!$category->hasChild($node->getName())) {
      NodeFactory::linkNodes($env, $node->getName(), $category->getName());
    }
    else {
      NodeFactory::unlinkNodes($env, $node->getName(), $category->getName());
    }
    return (bool) $category->hasChild($node->getName());
  }
}
