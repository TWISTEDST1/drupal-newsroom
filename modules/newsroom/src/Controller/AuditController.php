<?php

namespace Drupal\newsroom\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Url;
use Drupal\newsroom\Form\AuditFilterForm;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lists every workflow action, filterable by date, state and person.
 */
class AuditController extends ControllerBase {

  public function __construct(private readonly Connection $database) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('database'));
  }

  public function page(Request $request): array {
    return [
      '#attached' => ['library' => ['newsroom/admin']],
      '#cache' => ['max-age' => 0],
      'filters' => $this->formBuilder()->getForm(AuditFilterForm::class),
      'export' => [
        '#type' => 'link',
        '#title' => $this->t('Export as CSV'),
        '#url' => Url::fromRoute('newsroom.audit_csv', [], ['query' => $this->filters($request)]),
        '#attributes' => ['class' => ['button']],
      ],
      'table' => [
        '#type' => 'table',
        '#caption' => $this->t('Workflow and publishing actions'),
        '#header' => [$this->t('Date (UTC)'), $this->t('Person'), $this->t('News item'), $this->t('Language'), $this->t('Moved to'), $this->t('Comment')],
        '#rows' => $this->rows($request, TRUE),
        '#empty' => $this->t('No actions match these filters.'),
      ],
      'pager' => ['#type' => 'pager'],
    ];
  }

  public function csv(Request $request): Response {
    $out = fopen('php://temp', 'r+');
    fputcsv($out, ['date_utc', 'person', 'news_item', 'language', 'state', 'comment'], escape: '');
    foreach ($this->rows($request, FALSE) as $row) {
      // A leading =, +, - or @ would run as a formula in a spreadsheet.
      $safe = array_map(fn($value) => preg_match('/^[=+\-@\t\r]/', (string) $value) ? "'" . $value : (string) $value, $row);
      fputcsv($out, $safe, escape: '');
    }
    rewind($out);
    return new Response(stream_get_contents($out), 200, [
      'Content-Type' => 'text/csv; charset=utf-8',
      'Content-Disposition' => 'attachment; filename="newsroom-audit.csv"',
      'Cache-Control' => 'private, no-store',
    ]);
  }

  private function filters(Request $request): array {
    $valid = [];
    foreach (['from', 'to', 'state', 'person'] as $key) {
      $value = (string) $request->query->get($key, '');
      $is_date = in_array($key, ['from', 'to'], TRUE);
      if ($value !== '' && (!$is_date || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value))) {
        $valid[$key] = $value;
      }
    }
    return $valid;
  }

  private function rows(Request $request, bool $paged): array {
    $query = $this->database->select('node_field_revision', 'r');
    $query->join('content_moderation_state_field_revision', 'c', "c.content_entity_revision_id = r.vid AND c.langcode = r.langcode AND c.content_entity_type_id = 'node'");
    $query->join('node_revision', 'n', 'n.vid = r.vid');
    $query->leftJoin('users_field_data', 'u', 'u.uid = n.revision_uid AND u.default_langcode = 1');
    $query->fields('r', ['title', 'langcode'])
      ->fields('c', ['moderation_state'])
      ->fields('n', ['revision_timestamp', 'revision_log'])
      ->fields('u', ['name'])
      ->condition('r.revision_translation_affected', 1)
      ->orderBy('n.revision_timestamp', 'DESC')
      ->orderBy('r.vid', 'DESC');

    $filters = $this->filters($request);
    if (isset($filters['from'])) {
      $query->condition('n.revision_timestamp', strtotime($filters['from'] . ' 00:00:00 UTC'), '>=');
    }
    if (isset($filters['to'])) {
      $query->condition('n.revision_timestamp', strtotime($filters['to'] . ' 23:59:59 UTC'), '<=');
    }
    if (isset($filters['state'])) {
      $query->condition('c.moderation_state', $filters['state']);
    }
    if (isset($filters['person'])) {
      $query->condition('n.revision_uid', (int) $filters['person']);
    }
    if ($paged) {
      $query = $query->extend(PagerSelectExtender::class)->limit(50);
    }
    $states = $this->entityTypeManager()->getStorage('workflow')->load('editorial')->getTypePlugin()->getStates();
    $rows = [];
    foreach ($query->execute() as $record) {
      $rows[] = [
        gmdate('Y-m-d H:i', (int) $record->revision_timestamp),
        $record->name,
        $record->title,
        strtoupper($record->langcode),
        isset($states[$record->moderation_state]) ? $states[$record->moderation_state]->label() : $record->moderation_state,
        $record->revision_log,
      ];
    }
    return $rows;
  }

}
