<?php

namespace Drupal\newsroom\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Link;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows editors what is waiting, and where French is still missing.
 */
class DashboardController extends ControllerBase {

  private const TRANSLATION_WATCH_DAYS = 90;

  public function __construct(
    private readonly Connection $database,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('database'), $container->get('date.formatter'));
  }

  public function page(): array {
    $states = [
      'unit_review' => $this->t('Waiting for unit approval'),
      'editorial_review' => $this->t('Waiting for editorial review'),
      'changes_requested' => $this->t('Changes requested'),
      'draft' => $this->t('Drafts'),
    ];
    $build = [
      '#attached' => ['library' => ['newsroom/admin']],
      '#cache' => ['max-age' => 0],
      'counts' => ['#theme' => 'item_list', '#attributes' => ['class' => ['newsroom-counts']], '#items' => []],
    ];
    $storage = $this->entityTypeManager()->getStorage('node');
    foreach ($states as $state => $label) {
      $rows = [];
      foreach ($this->latest($state) as $record) {
        $node = $storage->loadRevision($record->vid);
        if ($node->hasTranslation($record->langcode)) {
          $node = $node->getTranslation($record->langcode);
        }
        $editable = $node->access('update');
        if (!$editable && !$node->access('view')) {
          continue;
        }
        $rows[] = [
          $editable ? Link::fromTextAndUrl($node->label(), $node->toUrl('edit-form')) : $node->label(),
          $node->get('field_unit')->entity?->label() ?? '',
          $node->getRevisionUser()?->getDisplayName() ?? '',
          $this->dateFormatter->format($node->getRevisionCreationTime(), 'custom', 'j M Y, H:i'),
          $node->getRevisionLogMessage(),
        ];
      }
      $build['counts']['#items'][] = ['#markup' => '<strong>' . count($rows) . '</strong> ' . $label];
      if ($rows) {
        $build[$state] = [
          '#type' => 'table',
          '#caption' => $label,
          '#header' => [$this->t('Title'), $this->t('Unit'), $this->t('Last change by'), $this->t('When'), $this->t('Comment')],
          '#rows' => $rows,
        ];
      }
    }

    $ids = $storage->getQuery()->accessCheck(TRUE)->condition('type', 'news')->condition('status', 1)->sort('created')->execute();
    $today = date('Y-m-d');
    $missing = $overdue = [];
    foreach ($storage->loadMultiple($ids) as $node) {
      if (!$node->hasTranslation('fr')) {
        $due = $node->getCreatedTime() + self::TRANSLATION_WATCH_DAYS * 86400;
        $missing[] = [
          $node->toLink(),
          $node->get('field_unit')->entity?->label() ?? '',
          $this->dateFormatter->format($due, 'custom', 'j F Y'),
          $due < time() ? $this->t('Overdue') : $this->t('In progress'),
        ];
      }
      $review = $node->get('field_review_date')->value;
      if ($review && $review < $today) {
        $overdue[] = [$node->toLink(), $node->get('field_content_owner')->entity?->getDisplayName() ?? '', $review];
      }
    }
    $build['french'] = [
      '#type' => 'table',
      '#caption' => $this->t('Published without French'),
      '#header' => [$this->t('Title'), $this->t('Unit'), $this->t('French due'), $this->t('Status')],
      '#rows' => $missing,
      '#empty' => $this->t('Every published item has a French version.'),
    ];
    $build['review'] = [
      '#type' => 'table',
      '#caption' => $this->t('Past the review date'),
      '#header' => [$this->t('Title'), $this->t('Content owner'), $this->t('Review date')],
      '#rows' => $overdue,
      '#empty' => $this->t('Nothing is past its review date.'),
    ];
    return $build;
  }

  /**
   * Finds items whose newest revision is in a given state.
   */
  private function latest(string $state): array {
    return $this->database->query("SELECT c.content_entity_revision_id AS vid, c.langcode
      FROM {content_moderation_state_field_revision} c
      INNER JOIN {node_field_revision} r ON r.vid = c.content_entity_revision_id AND r.langcode = c.langcode AND r.revision_translation_affected = 1
      WHERE c.content_entity_type_id = 'node' AND c.moderation_state = :state
      AND r.vid = (SELECT MAX(m.vid) FROM {node_field_revision} m WHERE m.nid = r.nid AND m.langcode = r.langcode AND m.revision_translation_affected = 1)
      ORDER BY r.vid DESC", [':state' => $state])->fetchAll();
  }

}
