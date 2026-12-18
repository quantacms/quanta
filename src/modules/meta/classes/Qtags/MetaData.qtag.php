<?php
namespace Quanta\Qtags;

/**
 * Renders all the page's meta data.
 */
class MetaData extends Qtag {
  /**
   * Render the Qtag.
   *
   * @return string
   *   The rendered Qtag.
   */
  public function render() {
    $meta = $this->env->getData('metadata');
    $metatags = array();

    foreach ($meta as $meta_name => $meta_content) {
      $properties = array();
      foreach ($meta_content as $type => $value) {
        // Values come from content (titles, teasers, a node's thumbnail):
        // they are text in an attribute, never markup.
        $properties[] = $type . '="' . htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8', FALSE) . '"';
      }
      if (strpos($meta_name, ':') > 0) {
	      $use = 'property';
      }
      else {
	      $use = 'name';
      }
      $metatags[] = '<meta ' . $use . '="' . $meta_name . '" ' . str_replace("\n"," ",implode(' ', $properties)) . ' />';
    }

    return implode("\n", $metatags);  }
}
