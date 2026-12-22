<?php
namespace Quanta\Qtags;
/**
 * Returns a parameter from the Query String.
 */

class QueryString extends Qtag {
  /**
   * Render the Qtag.
   *
   * @return string
   *   The rendered Qtag.
   */
  public function render() {
    $name = $this->getAttribute('name');
    if (empty($name) || empty($_REQUEST[$name])) {
      return NULL;
    }
    $value = $_REQUEST[$name];
    if ($this->getAttribute('JSON') && !empty($this->getAttribute('data'))) {
      $request_data = is_string($value) ? json_decode($value) : NULL;
      $data = $this->getAttribute('data');
      $value = isset($request_data->{$data}) ? $request_data->{$data} : NULL;
    }
    return ($value === NULL) ? NULL : \Quanta\Common\Api::request_text($value);
  }
}
