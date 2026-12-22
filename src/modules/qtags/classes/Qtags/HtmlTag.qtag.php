<?php
namespace Quanta\Qtags;
/**
 * Render a Simple HTML tag with content.
 */
class HtmlTag extends Qtag {
  protected $html_tag = 'div';
  protected $html_params = array();
  protected $html_body = FALSE;
  protected $html_self_close = FALSE;

  /**
   * @return string
   *   The rendered Qtag.
   */
  public function render() {
    // Allow changing the HTML tag with an attribute.
    if (!empty($this->getAttribute('html_tag'))) {
      $this->html_tag = $this->getAttribute('html_tag');
    }
    // Load id.
    if (!empty($this->attributes['id'])) {
      $this->html_params['id'] = $this->attributes['id'];
    }
    // Load classes.
    if (!empty($this->attributes['class'])) {
      if (isset($this->html_params['class'])) {
        $this->html_params['class'] .= ' ' . $this->attributes['class'];
      }
      else {
        $this->html_params['class'] = $this->attributes['class'];
      }
    }
    // Set the body of the html tag.
    if ($this->html_body === FALSE) {
      $this->html_body = $this->getTarget();
    }
    // Open the HTML tag.
    $html = '<' . $this->html_tag . ' ';
    // Add the attributes.
    if (is_array($this->attributes)) {
    	foreach ($this->attributes as $attribute_name => $attribute_value) {
	    	if (substr($attribute_name, 0, 5) == 'attr-') {
			$this->html_params[substr($attribute_name, 5)] = $attribute_value;
		}
    	}
    }
    foreach ($this->html_params as $param_name => $param_value) {
      // check if param value is html tag and escape it
      if (isset($this->attributes['html_escape_params']) && (!empty($param_value) && ($param_value !== strip_tags($param_value)))) {
        $param_value = htmlspecialchars($param_value);
      }
      if (!empty($param_name)) {
        // A quote in a value would end it, and start another attribute.
        $html .= $param_name . '="' . str_replace('"', '&quot;', (string) $param_value) . '"';
      }
      else {
        $html .= $param_value;
      }
      $html .= ' ';
    }
    // Self closing tag (i.e. <img />).
    if ($this->html_self_close) {
      $html .= " />";
    }
    else {
      $html .= '>';
      $html .= $this->html_body;
      $html .= '</' . $this->html_tag . '>';
    }

    if (!empty($this->getAttribute('prefix'))) {
	    $html = $this->getAttribute('prefix') . $html;
    }
    return $html;
  }

  /**
   * Helper function to add a class, useful in many situations.
   *
   * @param string $classname
   *   The class to add.
   */
  public function addClass($classname) {
    if (!isset($this->html_params['class'])) {
      $this->html_params['class'] = $classname;
    }
    else {
      $this->html_params['class'] .= ' ' . $classname;
    }
  }

  /**
   * Helper function to set an id for the HTML tag.
   *
   * @param string $id
   *   The id of the tag.
   */
  public function setId($id) {
    $this->html_params['id'] = $id;
  }

  /**
   * Gets the id for the HTML tag.
   *
   * @param string $id
   *   The id of the tag.
   */
  public function getId() {
    return !empty($this->html_params['id']) ? $this->html_params['id'] : NULL;
  }

  /**
   * Set the body of the HTML tag.
   *
   * @param string $body
   */
  public function setHtmlBody($body) {
    $this->html_body = $body;
  }

  /**
   * Get the body of the HTML tag.
   *
   * @return string
   *   The HTML body of the tag.
   */
  public function getHtmlBody() {
    return $this->html_body;
  }
}
