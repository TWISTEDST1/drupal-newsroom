<?php

/**
 * @file
 * Creates accounts and walks sample news through the real workflow.
 *
 * Every save runs full validation as the account that would do it, so the
 * seed fails if the editorial rules or permissions are wrong.
 */

use Drupal\Core\File\FileExists;
use Drupal\image\Entity\ImageStyle;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\taxonomy\Entity\Term;
use Drupal\user\Entity\User;

$password = getenv('NEWSROOM_PASSWORD') ?: throw new \RuntimeException('Set NEWSROOM_PASSWORD first.');
$dir = __DIR__;
$stories = array_merge(require "$dir/stories.php", require "$dir/stories-more.php");
$photos = require "$dir/photos.php";

// French interface text used by the theme and module.
$locale = \Drupal::service('locale.storage');
foreach (require "$dir/french.php" as $source => $translation) {
  $string = $locale->findString(['source' => $source, 'context' => ''])
    ?? $locale->createString(['source' => $source, 'context' => ''])->save();
  $locale->createTranslation(['lid' => $string->lid, 'language' => 'fr', 'translation' => $translation])->save();
}

$term = function (string $vid, string $en, string $fr): int {
  $term = Term::create(['vid' => $vid, 'name' => $en, 'langcode' => 'en']);
  $term->save();
  $term->addTranslation('fr', ['name' => $fr])->save();
  return (int) $term->id();
};
$topics = [
  'parcels' => $term('topics', 'Parcels and logistics', 'Colis et logistique'),
  'digital' => $term('topics', 'Digital services', 'Services numériques'),
  'climate' => $term('topics', 'Climate', 'Climat'),
  'rules' => $term('topics', 'Rules and standards', 'Règles et normes'),
  'people' => $term('topics', 'Skills and training', 'Compétences et formation'),
];
foreach (array_values($topics) as $weight => $id) {
  $topic = Term::load($id);
  $link = MenuLinkContent::create(['title' => $topic->label(), 'link' => ['uri' => "internal:/taxonomy/term/$id"], 'menu_name' => 'main', 'weight' => $weight, 'langcode' => 'en']);
  $link->save();
  $link->addTranslation('fr', ['title' => $topic->getTranslation('fr')->label()])->save();
}
$units = [
  'ops' => $term('units', 'Operations', 'Opérations'),
  'reg' => $term('units', 'Regulation', 'Réglementation'),
];

$accounts = [];
foreach ([
  ['ops-contributor', 'contributor', 'ops'], ['ops-approver', 'unit_approver', 'ops'],
  ['reg-contributor', 'contributor', 'reg'], ['reg-approver', 'unit_approver', 'reg'],
  ['content-manager', 'content_manager', NULL], ['web-admin', 'web_admin', NULL],
] as [$name, $role, $unit]) {
  $user = User::create(['name' => $name, 'mail' => "$name@example.com", 'pass' => $password, 'status' => 1, 'roles' => [$role]]);
  if ($unit) {
    $user->set('field_unit', $units[$unit]);
  }
  $user->save();
  $accounts[$name] = $user;
}

$switcher = \Drupal::service('account_switcher');
$storage = \Drupal::entityTypeManager()->getStorage('node');
$save = function (Node $node, string $who, string $state, string $log, int $time) use ($accounts, $switcher, $storage): Node {
  $switcher->switchTo($accounts[$who]);
  try {
    $node->setNewRevision(TRUE);
    $node->set('moderation_state', $state);
    $node->setRevisionUserId($accounts[$who]->id());
    $node->setRevisionCreationTime($time);
    $node->setRevisionLogMessage($log);
    $node->setRevisionTranslationAffectedEnforced(TRUE);
    $node->setRevisionTranslationAffected(TRUE);
    $node->setChangedTime($time);
    $problems = [];
    foreach ($node->validate() as $violation) {
      $problems[] = $violation->getPropertyPath() . ': ' . strip_tags((string) $violation->getMessage());
    }
    if ($problems) {
      throw new \RuntimeException($node->getTitle() . " [$state]\n  " . implode("\n  ", $problems));
    }
    $node->save();
  }
  finally {
    $switcher->switchBack();
  }
  $langcode = $node->language()->getId();
  $latest = $storage->loadRevision($storage->getLatestRevisionId($node->id()));
  return $latest->getTranslation($langcode);
};

$walk = function (Node $node, string $unit, string $until, int $end) use ($save): Node {
  $steps = [
    ['draft', "$unit-contributor", 'First draft.'],
    ['unit_review', "$unit-contributor", 'Ready for approval.'],
    ['editorial_review', "$unit-approver", 'Facts checked by the unit.'],
    ['published', 'content-manager', 'Reviewed against the editorial guidelines.'],
  ];
  $count = array_search($until, array_column($steps, 0), TRUE);
  foreach ($steps as $i => [$state, $who, $log]) {
    $node = $save($node, $who, $state, $log, $end - ($count - $i) * 5400);
    if ($state === $until) {
      break;
    }
  }
  return $node;
};

$files = \Drupal::service('file.repository');
$directory = 'public://news';
\Drupal::service('file_system')->prepareDirectory($directory, 1);
$errors = [];
foreach ($stories as $story) {
  try {
    $end = strtotime($story['date'] . ' 09:30 UTC');
    $file = $files->writeData(file_get_contents("$dir/images/{$story['image']}.jpg"), "public://news/{$story['image']}.jpg", FileExists::Replace);
    // Make the image sizes now, so the first visitor does not wait.
    foreach (ImageStyle::loadMultiple(['news_small', 'news_card', 'news_lead']) as $style) {
      $target = $style->buildUri($file->getFileUri());
      is_file($target) || $style->createDerivative($file->getFileUri(), $target);
    }
    $text = fn(string $l) => [
      'title' => $story[$l]['title'],
      'field_lead' => $story[$l]['lead'],
      'body' => ['value' => $story[$l]['body'], 'format' => 'article'],
      'field_meta_description' => $story[$l]['description'],
      'field_keywords' => $story[$l]['keywords'],
      'field_image' => ['target_id' => $file->id(), 'alt' => $photos[$story['image']][$l]],
    ];
    $unit = $story['unit'];
    $node = Node::create($text('en') + [
      'type' => 'news', 'langcode' => 'en', 'uid' => $accounts["$unit-contributor"]->id(),
      'created' => $end, 'sticky' => $story['lead'] ?? FALSE, 'promote' => TRUE,
      'field_image_credit' => ['uri' => $photos[$story['image']]['source'], 'title' => $photos[$story['image']]['credit']],
      'field_kind' => $story['kind'], 'field_topic' => $topics[$story['topic']], 'field_unit' => $units[$unit], 'field_tier' => $story['tier'],
      'field_content_owner' => $accounts["$unit-approver"]->id(),
      'field_review_date' => date('Y-m-d', strtotime('+12 months')), 'field_translation_requested' => TRUE,
    ]);
    $until = $story['state'] ?? 'published';
    $returned = $until === 'changes_requested';
    $node = $walk($node, $unit, $returned ? 'editorial_review' : $until, $end);
    if ($returned) {
      $save($node, 'content-manager', 'changes_requested', $story['comment'], $end + 5400);
    }
    if (isset($story['fr'])) {
      $french = $node->addTranslation('fr', $text('fr') + ['uid' => $accounts["$unit-contributor"]->id(), 'created' => $end, 'sticky' => $story['lead'] ?? FALSE]);
      $walk($french, $unit, 'published', $end + 5 * 86400 > time() ? time() - 3600 : $end + 5 * 86400);
    }
  }
  catch (\RuntimeException $e) {
    $errors[] = $e->getMessage();
  }
}
if ($errors) {
  print implode("\n", $errors) . "\n";
  exit(1);
}
\Drupal::service('simple_sitemap.generator')->rebuildQueue()->generate();
\Drupal::service('plugin.manager.search')->createInstance('node_search')->updateIndex();
drupal_flush_all_caches();
print count($stories) . " stories created through the workflow.\n";
