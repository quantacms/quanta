<?php
namespace Quanta\Qtags;

use Quanta\Common\{Api, FileFactory, Node, NodeAccess, NodeFactory};

/**
 * Render one project. Only link files that the normal node route can serve.
 * A deleted file can still appear in the saved file order.
 */
class PortfolioMedia extends Qtag {
  public function render() {
    $node = NodeFactory::loadOrCurrent($this->env, $this->getTarget());
    if (!$node->exists || !NodeAccess::check($this->env, Node::NODE_ACTION_VIEW, ['node' => $node])) {
      return '';
    }

    $movie = $poster = NULL;
    $captions = [];
    $files = (array) $node->getAttributeJSON('files', FALSE);
    if ($node->getThumbnail()) {
      array_unshift($files, $node->getThumbnail());
    }
    foreach ($files as $file) {
      if (!is_string($file) || !($path = FileFactory::nodeFilePath($this->env, $node->getName(), $file))) {
        continue;
      }
      $url = '/' . rawurlencode($node->getName()) . '/' . rawurlencode($file);
      $type = FileFactory::servedContentType($path);
      if ($type === 'video/mp4') {
        $movie = $url;
        $stem = self::stem($file);
      }
      elseif (in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'image/svg+xml'], TRUE)) {
        $poster = $url;
      }
      elseif (in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['vtt', 'txt'], TRUE)) {
        $captions[self::stem($file)] = $path;
      }
    }

    $title = Api::request_text($node->getTitle());
    if (!$movie || $this->hasAttribute('still')) {
      if (!$poster) {
        return '';
      }
      return '<img class="project-poster" loading="lazy" src="' . $poster . '" alt="' . $title . ' poster">';
    }

    $html = '<video controls playsinline preload="none" aria-label="' . $title . '"';
    if ($poster) {
      $html .= ' poster="' . $poster . '"';
    }
    $html .= '><source type="video/mp4" src="' . $movie . '">';
    // Quanta serves .txt as text/plain and .vtt as application/octet-stream.
    // Supply the native player a bounded track with the correct MIME type.
    if (isset($captions[$stem]) && filesize($captions[$stem]) <= 65536) {
      $text = file_get_contents($captions[$stem]);
      if (is_string($text) && preg_match('/^WEBVTT(?:\s|$)/', $text)) {
        $html .= '<track kind="captions" srclang="en" label="English" default src="data:text/vtt;base64,' .
          base64_encode($text) . '">';
      }
    }
    return $html . '</video><a class="movie-link" href="' . $movie . '?download">Download MP4</a>';
  }

  // The upload widget appends its millisecond timestamp to every filename.
  private static function stem($file) {
    return preg_replace('/-\d{13}$/', '', pathinfo($file, PATHINFO_FILENAME));
  }
}
