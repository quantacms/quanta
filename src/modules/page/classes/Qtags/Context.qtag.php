<?php
namespace Quanta\Qtags;


/**
 * Renders the current context.
 */
class Context extends Qtag {
  /**
   * @return string
   *   The rendered Qtag.
   */
  public function render() {
    return isset($_REQUEST['context']) ? \Quanta\Common\Api::request_text($_REQUEST['context']) : NULL;
  }
}
