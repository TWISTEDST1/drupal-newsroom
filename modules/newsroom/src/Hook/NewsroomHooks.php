<?php

namespace Drupal\newsroom\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\user\Entity\User;

/**
 * Hook implementations for the newsroom.
 */
class NewsroomHooks {

  /**
   * Returns the term ID of the unit a user belongs to, or 0.
   */
  public static function userUnit(AccountInterface $account): int {
    $user = User::load($account->id());
    return $user && $user->hasField('field_unit') ? (int) $user->get('field_unit')->target_id : 0;
  }

  #[Hook('theme')]
  public function theme(): array {
    return ['newsroom_front' => ['variables' => ['lead' => [], 'beside' => [], 'headlines' => [], 'picks' => [], 'shown' => '', 'data_url' => NULL, 'rows' => []]]];
  }

  #[Hook('entity_type_alter')]
  public function entityTypeAlter(array &$entity_types): void {
    $entity_types['node']->addConstraint('NewsPublishing');
  }

  /**
   * Blocks edits to news that belongs to another unit.
   */
  #[Hook('node_access')]
  public function nodeAccess(NodeInterface $node, string $operation, AccountInterface $account): AccessResultInterface {
    if ($node->bundle() !== 'news' || $operation !== 'update') {
      return AccessResult::neutral();
    }
    if ($account->hasPermission('work across all units')) {
      return AccessResult::neutral()->cachePerPermissions();
    }
    $unit = self::userUnit($account);
    return AccessResult::forbiddenIf(!$unit || $unit !== (int) $node->get('field_unit')->target_id, 'This news item belongs to another unit.')
      ->cachePerPermissions()
      ->cachePerUser()
      ->addCacheableDependency($node);
  }

  #[Hook('form_node_form_alter')]
  public function nodeFormAlter(array &$form, FormStateInterface $form_state): void {
    $node = $form_state->getFormObject()->getEntity();
    if ($node->bundle() !== 'news') {
      return;
    }
    $account = \Drupal::currentUser();
    if (!$account->hasPermission('work across all units') && isset($form['field_unit']['widget'])) {
      $form['field_unit']['widget']['#default_value'] = [self::userUnit($account)];
      $form['field_unit']['#disabled'] = TRUE;
    }
    if (isset($form['revision_log']['widget'][0]['value'])) {
      $form['revision_log']['widget'][0]['value']['#title'] = t('Comment for colleagues');
      $form['revision_log']['widget'][0]['value']['#description'] = t('Required when you ask for changes. Kept in the audit trail.');
    }
  }

  /**
   * Gives untranslated news a readable French address straight away.
   *
   * Pathauto replaces it when the French version is saved.
   */
  #[Hook('node_insert')]
  #[Hook('node_update')]
  public function frenchAddress(NodeInterface $node): void {
    if ($node->bundle() !== 'news' || !$node->isPublished() || $node->hasTranslation('fr')) {
      return;
    }
    $path = '/node/' . $node->id();
    $existing = \Drupal::entityTypeManager()->getStorage('path_alias')->loadByProperties(['path' => $path, 'langcode' => 'fr']);
    if (!$existing) {
      $slug = \Drupal::service('pathauto.alias_cleaner')->cleanString($node->label(), ['langcode' => 'en']);
      PathAlias::create(['path' => $path, 'alias' => "/actualites/$slug", 'langcode' => 'fr'])->save();
    }
  }

  /**
   * Writes each language in its own language, as readers expect.
   */
  #[Hook('language_switch_links_alter')]
  public function languageLinks(array &$links, string $type, Url $url): void {
    foreach (\Drupal::languageManager()->getNativeLanguages() as $langcode => $language) {
      if (isset($links[$langcode])) {
        $links[$langcode]['title'] = $language->getName();
        $links[$langcode]['attributes']['lang'] = $langcode;
      }
    }
  }

  /**
   * Indexes news as soon as it is saved, so search never waits for cron.
   */
  #[Hook('node_insert')]
  #[Hook('node_update')]
  public function indexNow(NodeInterface $node): void {
    if ($node->bundle() === 'news' && $node->isPublished()) {
      \Drupal::service('newsroom.search_indexer')->request();
    }
  }

}
