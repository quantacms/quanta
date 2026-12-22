<?php
namespace Quanta\Common;

/**
 * Class Page
 * This class represents a Page (corrisponding to a rendered html page).
 */
class FormFactory {
  const AUTOCOMPLETE_KEY_FILE = '.autocomplete_key.inc';
  const AUTOCOMPLETE_MAX_RESULTS = 100;

  /**
   * Sign what an autocomplete field searches, for the browser to send back.
   *
   * The form decides which node's children are searched and how they are
   * filtered. A request that could choose them could list any node, and use
   * the filter to test the value of any attribute.
   *
   * @param Environment $env
   *   The Environment.
   * @param string $node_name
   *   The node whose children are searched.
   * @param string|null $list_filter
   *   The filter applied to them.
   *
   * @return string|null
   *   The signed source, or NULL if the site has no key.
   */
  public static function signAutocompleteSource(Environment $env, $node_name, $list_filter = NULL) {
    $key = self::autocompleteKey($env);
    if ($key === NULL) {
      return NULL;
    }
    $source = bin2hex(json_encode(array((string) $node_name, (string) $list_filter)));
    return $source . '.' . hash_hmac('sha256', $source, $key);
  }

  /**
   * Read back a source signed by this site.
   *
   * @param Environment $env
   *   The Environment.
   * @param mixed $signed
   *   The signed source, as a request gave it.
   *
   * @return array|null
   *   The node name and the filter, or NULL if this site didn't sign it.
   */
  public static function readAutocompleteSource(Environment $env, $signed) {
    if (!is_string($signed) || !preg_match('/^((?:[0-9a-f]{2})+)\.([0-9a-f]{64})$/D', $signed, $parts)) {
      return NULL;
    }
    $key = self::autocompleteKey($env);
    if ($key === NULL || !hash_equals(hash_hmac('sha256', $parts[1], $key), $parts[2])) {
      return NULL;
    }
    return json_decode(hex2bin($parts[1]), TRUE);
  }

  /**
   * The site's key for signing autocomplete sources, made on first use.
   *
   * It belongs to the site, not to a session: a public page is cached and
   * shared between visitors, so what it holds must work for all of them.
   *
   * @param Environment $env
   *   The Environment.
   *
   * @return string|null
   *   The key, or NULL if it can't be stored.
   */
  protected static function autocompleteKey(Environment $env) {
    $file = $env->dir['tmp'] . '/' . self::AUTOCOMPLETE_KEY_FILE;
    $key = is_file($file) ? file_get_contents($file) : '';
    if (!empty($key)) {
      return $key;
    }
    // Written aside and linked into place: of several requests making the
    // key at once one wins, and none can read it half written.
    $new = $file . '.' . bin2hex(random_bytes(8));
    if (@file_put_contents($new, bin2hex(random_bytes(32))) === FALSE) {
      Logger::get()->error('Autocomplete is off: its key could not be written.', array('file' => $file));
      return NULL;
    }
    chmod($new, 0600);
    @link($new, $file);
    unlink($new);
    $key = is_file($file) ? file_get_contents($file) : '';
    return empty($key) ? NULL : $key;
  }

  /**
   * Create an empty form.
   *
   * @param Environment $env
   *   The Environment.
   * @param string $form_id
   *   The form ID.
   *
   * @return FormState
   *   The created form.
   */
  public static function createFormState($env, $form_id, $type = NULL) {
    $form = new FormState($env, $form_id, $type);
    return $form;
  }

  /**
   * Retrieves a form.
   *
   * @param Environment $env
   *   The Environment.
   *
   * @param string $form_id
   *   The id of the form.
   *
   * @return FormState
   *   The retrieved form state.
   */
  public static function getFormState($env, $form_id = FORM_PAGE_FORM) {
    $form_state = $env->getData('form_' . $form_id);

    if (empty($form_state)) {
      $form_state = FormFactory::createFormState($env, $form_id);
      $env->setData('form_' . $form_id, $form_state);
    }
    $form_state->setType($form_state->getData('form_type'));
    return $form_state;
  }

  /**
   * Create an input item and add it into a form.
   *
   * @param Environment $env
   *   The environment.
   *
   * @param array $input
   *   The input item as it comes from the qtag.
   *
   * @param FormState $form
   *   The form.
   *
   * @return \Quanta\Qtags\FormItem
   *   The constructed form item.
   */
  public static function createInputItem($env, $input, &$form) {

    if (empty($input['type'])) {
      $input['type'] = 'string';
    }
    switch($input['type']) {

      case 'file':
        $formitem = new \Quanta\Qtags\FormItemFile($env, $input, $form);
        break;

      case 'text':
        $formitem = new \Quanta\Qtags\FormItemText($env, $input, $form);
        break;

      case 'hidden':
        $formitem = new \Quanta\Qtags\FormItemHidden($env, $input, $form);
        break;
      case 'select':
      case 'select-one':
        $formitem = new \Quanta\Qtags\FormItemSelect($env, $input, $form);
        break;
      case 'checkboxes':
        $formitem = new \Quanta\Qtags\FormItemCheckboxes($env, $input, $form);
        break;
      case 'checkbox':
        $formitem = new \Quanta\Qtags\FormItemCheckbox($env, $input, $form);
        break;
      
      case 'radio':
        $formitem = new \Quanta\Qtags\FormItemRadio($env, $input, $form);
        break;
      case 'radios':
        $formitem = new \Quanta\Qtags\FormItemRadios($env, $input, $form);
        break;
      case 'date':
        $formitem = new \Quanta\Qtags\FormItemDate($env, $input, $form);
        break;

      case 'time':
        $formitem = new \Quanta\Qtags\FormItemTime($env, $input, $form);
        break;

      case 'number':
        $formitem = new \Quanta\Qtags\FormItemNumber($env, $input, $form);
        break;

      case 'email':
        $formitem = new \Quanta\Qtags\FormItemEmail($env, $input, $form);
        break;

      case 'url':
        $formitem = new \Quanta\Qtags\FormItemUrl($env, $input, $form);
        break;

      case 'password':
        $formitem = new \Quanta\Qtags\FormItemPassword($env, $input, $form);
        break;

      case 'submit':
        $formitem = new \Quanta\Qtags\FormItemSubmit($env, $input, $form);
        break;

      case 'autocomplete':
        $formitem = new \Quanta\Qtags\FormItemAutocomplete($env, $input, $form);
        break;

      case 'tel':
        $formitem = new \Quanta\Qtags\FormItemTel($env, $input, $form);
        break;

      case 'rating':
        $formitem = new \Quanta\Qtags\FormItemRating($env, $input, $form);
        break;

      case 'address':
        $formitem = new \Quanta\Qtags\FormItemAddress($env, $input, $form);
        break;
      case 'color':
        $formitem = new \Quanta\Qtags\FormItemColor($env, $input, $form);
        break;
      case 'string':
      default:
        // TODO: use a hook to eventually get custom formitem items from other modules.
        $formitem = new \Quanta\Qtags\FormItemString($env, $input, $form);
      break;
    }

    if($form){
      // Add the form item to the form state.
      $form->addItem($formitem->getName(), $formitem);
    }

    return $formitem;

  }
}
