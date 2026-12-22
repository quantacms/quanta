<?php
namespace Quanta\Common;

/**
 * Class Localization
 *
 * This class manages languages negotiation in the system.
 */
class Localization {
  const LANGUAGE_NEUTRAL = "language-neutral";
  const LANGUAGE_NEGOTIATION_SESSION = "session";
  const LANGUAGE_NEGOTIATION_PREFIX = "path";
  const DIR_LANGUAGES = "db/_languages";
  const DIR_TRANSLATIONS = "db/_translations";
  public static $dir_languages = self::DIR_LANGUAGES;
  public static $dir_translations = self::DIR_TRANSLATIONS;

  /**
   * Environment's language is always current one.
   *
   * @param Environment $env
   *   The Environment.
   * @return mixed
   */
  public static function getLanguage(Environment $env) {
    if (!empty($env->getData('language'))) { 
      $lang = $env->getData('language'); 
    }
    elseif (!empty($_SESSION['language'])) {
      $lang = $_SESSION['language'];
    }
    else {
      // TODO: we have to check that the fallback language is OK
      // without creating a loop in loading the language node...
      $lang = self::getFallbackLanguage($env);
      // No language set. Set the current language as the fallback language.
      $_SESSION['language'] = $lang;
    }
    return $lang;
  }

  /**
   * Get the current language negotiation method.
   * LANGUAGE_NEGOTIATION_PREFIX will add a prefix language string
   * (i.e.) /en/ to all URLs.
   *
   * @param Environment $env
   *   The Environment.
   *
   * @return array
   *   The languages.
   */
  public static function getLanguageNegotiation(Environment $env) {
    // If the fallback language has already been defined...
    if (empty($env->getData('language_negotiation'))) {
      $env->setData('language_negotiation', self::LANGUAGE_NEGOTIATION_PREFIX);
    }
    return $env->getData('language_negotiation');
  }

  /**
   * Get all enabled languages.
   *
   * @param Environment $env
   *   The Environment.
   *
   * @return array
   *   The languages.
   */
  public static function getEnabledLanguages(Environment $env) {
    // If the fallback language has already been defined...
    if (empty($env->getData('enabled_languages'))) {
      $language_list = $env->scanDirectory($env->dir['languages'], array('symlinks' => 'no','value_as_key'=>TRUE));
      $env->setData('enabled_languages', $language_list);
    }
    return $env->getData('enabled_languages');
  }
    /**
   * Get the fallback language.
   *
   * @param Environment $env
   *   The Environment.
   *
   * @return string
   *   The fallback language.
   */
  public static function getFallbackLanguage(Environment $env) {
    // If the fallback language has not been defined...
    if (empty($env->getData('fallback_language'))) {
      $vars = array();
      $vars = array('fallback_language' => NULL);
      $env->hook('fallback_language', $vars);
      // Let modules set a default fallback language.
      if (empty($vars['fallback_language'])) {
        $language_list = Localization::getEnabledLanguages($env);
	
	$fallback = array_pop($language_list);
      }
      else {
        $fallback = $vars['fallback_language'];
      }
      $env->setData('fallback_language', $fallback);
    }

    return $env->getData('fallback_language');

  }

  /**
   * Check if a language is enabled.
   *
   * @param Environment $env
   *   The Environment.
   * @param $lang
   *   The language to check.
   *
   * @return boolean
   *   TRUE if the language is enabled.
   */
  public static function hasEnabledLanguage(Environment $env, $lang) {
    $enabled_languages = self::getEnabledLanguages($env);
    $is_enabled = FALSE;
    foreach ($enabled_languages as $language) {
      if ($language == $lang) {
        $is_enabled = TRUE;
        break;
      }
    }
    return $is_enabled;
  }
  /**
   * Switch the current language.
   *
   * @param Environment $env
   *   The Environment.
   *
   * @param string $lang
   *   A language code to switch into.
   */
  public static function switchLanguage(Environment $env, $lang, $update_language = FALSE) {
    
    // This is triggered when there is an active "language switch" request
    // such as when a language switcher link is clicked.
    // Anything but an enabled language is ignored.
    $requested = !empty($_GET['update_language']) && self::hasEnabledLanguage($env, $_GET['update_language']);
    if ($requested) {
      $lang = $_GET['update_language'];
    }
    $language = NodeFactory::load($env, $lang);
    if ($language->exists) {
      // Change the session's language if there is an explicit request to do so.
      if ($requested) {
        $_SESSION['language'] = $lang;
      }
	
      // Setup the language.
      $env->setData('language', $lang);

      // TODO: deprecate or enhance.
      if (isset($_GET['notify'])){
        new Message($env, t('Language switched to @language', array('@language' => $language->getTitle())));
      }
    }
    else {
      // TODO: error should be more severe. We should never end in this state.
      new Message($env, t('Error - this language is not enabled: @language', array('@language' => $lang)));
    }
  }

  /**
   * Returns a translated version of a string.
   *
   * @param string $string
   *   The translatable string.
   *
   * @param array $replace
   *   An array of replacements to perform in the string. A value whose key
   *   starts with @ is escaped: use it for anything a visitor or an editor
   *   may have written. Other values may hold HTML and Qtags.
   *
   * @return string
   *   The translated string.
   */
  public static function t($string, array $replace = array()) {
    // TODO: multilanguage strings implementation.
    foreach ($replace as $k => $replacement) {
      if ($replacement == NULL) {
        $replacement = '';
      }
      if (strpos($k, '@') === 0) {
        $replacement = Api::request_text($replacement);
      }
      $string = str_replace($k, $replacement, $string);
    }
    return $string;
  }

  public static function translatableText(Environment $env, $text, $tag = NULL, $lang = NULL, $replace = []) {
    if ($lang == NULL) {
    	$lang = $_SESSION['language'];
    }
    $prefix = 'i18n';
    $output_text = $text;
    if ($tag != NULL) {
      // Normalize the tag the SAME way buildNode() below does. buildNode() runs
      // Api::normalizePath() on the name (lowercase, spaces/underscores to
      // dashes, accents stripped), so a tag that was not already in normal form
      // — [TEXT|tag=Utenti:Users], tag=only_weekdays, tag=provided-By — was
      // looked up as 'i18n-Utenti' but created as 'i18n-utenti'. The lookup
      // could then never hit: every render missed, rebuilt the node, and
      // overwrote whatever translation had been saved for it. That cost a
      // locked+fsynced write plus a daemon round-trip on EVERY page render (the
      // admin menu carries one, so every admin page paid it), and when the ack
      // missed quanta_db.write_ack_timeout_ms it poisoned index coherence and
      // dropped every PHP worker to filesystem-walk fallback.
      $tagnode = $prefix . '-' . Api::normalizePath($tag);
      $node = NodeFactory::load($env, $tagnode);
      if (!($node->exists)) {
        $attributes = array('title' => $text);
        $node = NodeFactory::buildNode($env, $tagnode, Localization::DIR_TRANSLATIONS, $attributes, $lang);
      }
      elseif (
        ($node->hasTranslation($lang) && ($node->title != NULL)) ||
        ($node->hasTranslation(self::getFallbackLanguage($env)) && ($node->title != NULL))
        ){
        $output_text = $node->title;
      }	
    }
    $output_text = self::t($output_text,$replace);
    return $output_text; 
  }

  public static function mapLocale($env,$lang){
    $node = NodeFactory::load($env, $lang);
    $locale_code = 'it_IT';
    if($node->exists && !empty($node->getAttributeJSON('locale_code'))){
      $locale_code = $node->getAttributeJSON('locale_code');
    }
    else{
      new Message($env,
      t('Warning:You should add a language code to the language @language',
        array('@language' => $lang)
      ),
      \Quanta\Common\Message::MESSAGE_WARNING
    );
    }
    return $locale_code;
  }
}
