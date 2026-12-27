<?php
namespace Quanta\Qtags;

use Quanta\Common\{Api, DirList, FileFactory, Localization, Node, NodeAccess, NodeFactory};
use function Quanta\Common\tram_public;

/**
 * Both editions use the same listing logic. Covers and teasers are optional.
 */
class TramPosts extends Qtag {
  private const MONTHS = [
    'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
    'fr' => ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'],
  ];

  public function render() {
    $lang = Localization::getLanguage($this->env);
    if ($this->hasAttribute('date')) {
      return $this->dateLabel(NodeFactory::current($this->env), $lang);
    }
    if ($this->hasAttribute('cover')) {
      return $this->image(NodeFactory::current($this->env));
    }

    $list = new DirList($this->env, 'blog', NULL, ['sort' => 'time']);
    $archive = $this->hasAttribute('archive');
    $posts = $pending = [];
    foreach ($list->getItems() as $node) {
      if (tram_public($node, $lang)) {
        $posts[] = $node;
      }
      elseif ($archive && !$node->isPublished() && !$node->isForbidden() && $node->hasTranslation($lang) &&
          NodeAccess::check($this->env, Node::NODE_ACTION_EDIT, ['node' => $node])) {
        $pending[] = $node;
      }
    }
    if ($archive && ($posts || $pending)) {
      return $this->archive($posts, $lang) . $this->pending($pending, $lang);
    }
    if (!$posts) {
      $empty = $lang === 'fr' ? 'Le premier article est en préparation.' : 'The first story is on its way.';
      return '<p class="empty">' . $empty . '</p>';
    }

    // The home page stays small. Every post remains reachable in the archive.
    $html = $this->feature($posts[0], $lang);
    if (count($posts) > 1) {
      $heading = $lang === 'fr' ? 'Articles précédents' : 'Earlier stories';
      $html .= '<h2 class="section-title">' . $heading . '</h2><div class="earlier">';
      foreach (array_slice($posts, 1, 4) as $post) {
        $html .= $this->feature($post, $lang, FALSE);
      }
      $html .= '</div>';
    }
    return $html;
  }

  private function feature(Node $post, $lang, $lead = TRUE) {
    $title = Api::request_text($post->getTitle());
    $teaser = Api::request_text($post->getTeaser());
    $href = '/' . $lang . '/' . rawurlencode($post->getName()) . '/';
    $tag = $lead ? 'h1' : 'h3';
    $label = $lang === 'fr' ? 'Lire la suite' : 'Read the story';
    $image = $this->image($post, !$lead);
    $class = ($lead ? 'lead' : 'dispatch') . ($image ? '' : ' text-only');
    return '<article class="' . $class . '">' . $image . '<div class="caption">' .
      $this->dateLabel($post, $lang) . "<$tag>" . '<a href="' . $href . '">' . $title . "</a></$tag>" .
      ($teaser ? '<p>' . $teaser . '</p>' : '') .
      ($lead ? '<span class="read" aria-hidden="true">' . $label . ' ↗</span>' : '') .
      '</div></article>';
  }

  // Editors can reopen a draft after leaving the article.
  private function pending(array $posts, $lang) {
    if (!$posts) {
      return '';
    }
    $title = $lang === 'fr' ? 'Articles non publiés' : 'Unpublished stories';
    $html = '<section class="pending"><h2>' . $title . '</h2><ul>';
    foreach ($posts as $post) {
      $html .= $this->row($post, $lang);
    }
    return $html . '</ul></section>';
  }

  private function row(Node $post, $lang) {
    $href = '/' . $lang . '/' . rawurlencode($post->getName()) . '/';
    return '<li>' . $this->dateLabel($post, $lang) . '<a href="' . $href . '">' .
      Api::request_text($post->getTitle()) . '</a></li>';
  }

  private function archive(array $posts, $lang) {
    if (!$posts) {
      return '';
    }
    $groups = [];
    foreach ($posts as $post) {
      $groups[gmdate('Y-m', $post->getTimestamp())][] = $post;
    }
    $links = $sections = '';
    foreach ($groups as $month => $items) {
      $label = $this->monthLabel($items[0], $lang);
      $links .= '<a href="#m-' . $month . '">' . $label . '</a>';
      $sections .= '<section id="m-' . $month . '"><h2>' . $label . '</h2><ul>';
      foreach ($items as $post) {
        $sections .= $this->row($post, $lang);
      }
      $sections .= '</ul></section>';
    }
    $months = $lang === 'fr' ? 'Mois' : 'Months';
    return '<nav aria-label="' . $months . '">' . $links . '</nav>' . $sections;
  }

  private function monthLabel(Node $post, $lang) {
    $time = $post->getTimestamp();
    $months = self::MONTHS[$lang] ?? self::MONTHS['en'];
    return $months[gmdate('n', $time) - 1] . gmdate(' Y', $time);
  }

  private function dateLabel(Node $post, $lang) {
    $time = $post->getTimestamp();
    return '<time datetime="' . gmdate('Y-m-d', $time) . '">' .
      gmdate('j ', $time) . $this->monthLabel($post, $lang) . '</time>';
  }

  private function image(Node $post, $lazy = FALSE) {
    $files = (array) $post->getAttributeJSON('files', FALSE);
    if ($post->getThumbnail()) {
      array_unshift($files, $post->getThumbnail());
    }
    foreach ($files as $file) {
      if (!is_string($file) || !($path = FileFactory::nodeFilePath($this->env, $post->getName(), $file))) {
        continue;
      }
      if (in_array(FileFactory::servedContentType($path), ['image/jpeg', 'image/png', 'image/webp', 'image/svg+xml'], TRUE)) {
        $src = '/' . rawurlencode($post->getName()) . '/' . rawurlencode($file);
        return '<img class="print" alt="" src="' . $src . '"' . ($lazy ? ' loading="lazy"' : '') . '>';
      }
    }
    return '';
  }
}
