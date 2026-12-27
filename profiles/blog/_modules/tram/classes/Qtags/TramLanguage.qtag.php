<?php
namespace Quanta\Qtags;

use Quanta\Common\{Localization, NodeFactory};
use function Quanta\Common\tram_public;

/**
 * Switch editions without falling back to a different post.
 */
class TramLanguage extends Qtag {
  public function render() {
    $fr = Localization::getLanguage($this->env) === 'fr';
    if ($this->hasAttribute('skip')) {
      return $fr ? 'Aller au contenu' : 'Skip to content';
    }
    $lang = $fr ? 'en' : 'fr';
    $node = NodeFactory::current($this->env);
    if (!Localization::hasEnabledLanguage($this->env, $lang) || !$node->exists) {
      return '';
    }
    // The standard Edit link enforces permissions and opens the same slug
    // in the other language, including the very first translation.
    if ($this->hasAttribute('editor')) {
      $edit = new Edit($this->env, [
        'language' => $lang, 'title' => $fr ? 'Edit English' : 'Edit French',
        'widget' => 'tabs',
        'components' => $node->hasTranslation($lang) ? 'node_edit,tram_date,file_form,node_status,node_form' :
          'node_edit,file_form,node_status,node_form',
      ], $node->getName());
      return $edit->render();
    }
    if (!$node->hasTranslation($lang)) {
      return '';
    }
    $other = NodeFactory::load($this->env, $node->getName(), $lang, TRUE, 'Node', FALSE);
    if (!tram_public($other, $lang)) {
      return '';
    }
    $name = $fr ? 'English' : 'Français';
    $path = rawurlencode($node->getName());
    return '<a class="edition-link" lang="' . $lang . '" hreflang="' . $lang .
      '" href="/' . $lang . '/' . $path . '/?update_language=' . $lang . '">' . $name . '</a>';
  }
}
