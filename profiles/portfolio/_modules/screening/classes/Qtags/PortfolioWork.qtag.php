<?php
namespace Quanta\Qtags;

use Quanta\Common\DirList;

/**
 * The first published project screens on the home page. The Work index
 * always uses posters so opening it never requests the films.
 */
class PortfolioWork extends Qtag {
  public function render() {
    $journal = $this->getTarget() === 'blog';
    $featured = !$journal && $this->hasAttribute('featured');
    $options = ['sort' => 'time', 'empty_message' => 'Our next project is in production.'];
    if ($featured) {
      $options['limit'] = 1;
      $options['clean'] = TRUE;
    }
    if ($journal) {
      $options['empty_message'] = 'Our first journal entry is in progress.';
    }
    $template = $journal ? 'notes' : ($featured ? 'featured' : 'projects');
    $list = new DirList($this->env, $journal ? 'blog' : 'work', $template, $options, 'screening');
    foreach ($list->getItems() as $key => $node) {
      if (!$node->isPublished() || $node->isForbidden()) {
        $list->removeItem($key);
      }
    }
    return $list->render();
  }
}
