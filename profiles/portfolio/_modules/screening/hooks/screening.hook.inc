<?php
namespace Quanta\Common;

// On a new install, Doctor first maps classes and then copies the chosen profile.
// Make the two site Qtags available even before the next doctor check.
function screening_page_preload(Environment $env, array $vars) {
  require_once __DIR__ . '/../classes/Qtags/PortfolioMedia.qtag.php';
  require_once __DIR__ . '/../classes/Qtags/PortfolioWork.qtag.php';
}

/**
 * A project accepts short films as well as stills. Keep the ordinary file
 * uploader and node save flow, with a larger client limit just for this tab.
 */
function screening_shadow_reel_form(Environment $env, array $vars) {
  $shadow = $vars['shadow'];
  if (!$shadow->mayManageNode()) {
    return;
  }
  $shadow->addTab('Project media', file_get_contents(__DIR__ . '/../tpl/reel.html'), 2);
}

function screening_palettes() {
  return ['harbor' => 'Harbor blue', 'studio' => 'Studio white', 'plum' => 'Plum and pink'];
}

function screening_body_classes(Environment $env, array $vars) {
  $palette = NodeFactory::load($env, 'palette')->getTeaser();
  if (isset(screening_palettes()[$palette])) {
    $vars['page']->addData('body_classes', ['scheme-' . $palette]);
  }
}

/**
 * Only expose the preset name from the private settings node.
 */
function screening_shadow_palette_form(Environment $env, array $vars) {
  $shadow = $vars['shadow'];
  if ($shadow->getNode()->getName() !== 'palette' || !$shadow->mayManageNode(Node::NODE_ACTION_EDIT)) {
    return;
  }
  $selected = $shadow->getNode()->getTeaser();
  $form = '<label for="portfolio-colors">Site colors</label><select id="portfolio-colors" name="edit-teaser">';
  foreach (screening_palettes() as $key => $label) {
    $form .= '<option value="' . $key . '"' . ($key === $selected ? ' selected' : '') . '>' . $label . '</option>';
  }
  $shadow->addTab('Appearance', $form . '</select>', 2);
}
