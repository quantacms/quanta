<?php
namespace Quanta\Common;

// On a first visit Quanta negotiates the browser language even for a shared
// article link. Let an explicit edition in the path take precedence.
function tram_boot(Environment $env, array $vars) {
  $lang = $env->request[1] ?? '';
  if (!empty($env->request[2]) && in_array($lang, ['fr', 'en'], TRUE) &&
      Localization::hasEnabledLanguage($env, $lang) && $lang !== $env->getData('language')) {
    Localization::switchLanguage($env, $lang);
  }
}

// The normal page handler redirects forbidden nodes. Keep drafts out of
// direct article views too, while allowing their editors to preview them.
function tram_node_open(Environment $env, array $vars) {
  $node = $vars['node'];
  if ($node->exists && !$node->isPublished() && dirname($node->path) === $env->dir['docroot'] . '/pages/blog' &&
      !NodeAccess::check($env, Node::NODE_ACTION_EDIT, ['node' => $node])) {
    $node->forbidden = TRUE;
  }
}

// Date and time drive the archive. Avoid exposing unrelated required
// author and sort-weight fields just to change the publication date.
function tram_shadow_tram_date(Environment $env, array $vars) {
  $shadow = $vars['shadow'];
  if (!$shadow->mayManageNode(Node::NODE_ACTION_EDIT) ||
      dirname($shadow->getNode()->path) !== $env->dir['docroot'] . '/pages/blog') {
    return;
  }
  $form = '[FORM|name=tram-date:' .
    '[INPUT|title=Date|id=edit_date|required|name=edit-date|type=date|value={ATTRIBUTE|name=date|no_qtags}:tram-date]' .
    '[INPUT|title=Time (UTC)|id=edit_time|required|name=edit-time|type=time|value={ATTRIBUTE|name=time|no_qtags}:tram-date]]';
  $shadow->addTab('Publication date', $form, 2);
}

// Doctor maps classes before copying a profile on a new installation.
function tram_page_preload(Environment $env, array $vars) {
  require_once __DIR__ . '/../classes/Qtags/TramLanguage.qtag.php';
  require_once __DIR__ . '/../classes/Qtags/TramPosts.qtag.php';
}

function tram_fallback_language(Environment $env, array &$vars) {
  if (Localization::hasEnabledLanguage($env, 'en')) {
    $vars['fallback_language'] = 'en';
  }
}

// A regular access check can be shared across languages of the same slug.
// Check the actual translation's publication and audience as well.
function tram_public(Node $node, $lang) {
  return $node->exists && !$node->isForbidden() && $node->isPublished() &&
    $node->hasTranslation($lang) &&
    in_array(User::ROLE_ANONYMOUS, (array) $node->getPermission(Node::NODE_ACTION_VIEW), TRUE);
}
