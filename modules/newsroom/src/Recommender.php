<?php

namespace Drupal\newsroom;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\node\NodeInterface;

/**
 * Recommends news by comparing what stories are about.
 *
 * Each story becomes a list of weighted words (TF-IDF): words that are common
 * in one story but rare elsewhere count most. Two stories are alike when their
 * weighted words overlap, with a bonus for sharing a topic. Lists are then
 * ranked by likeness and freshness, and each pick that repeats an earlier one
 * loses points, so readers see a mix.
 *
 * Comparison always uses the English original, so a story gets the same
 * recommendations in every language.
 */
class Recommender {

  private const MAX_AGE = '-24 months';
  private const MAX_STORIES = 300;
  private const NEIGHBOURS = 16;
  private const HALF_LIFE_DAYS = 45;
  private const STOP_WORDS = 'about after again all also an and any are as at be been before but by can each for from had has have how if in into is it its just less long may more most new no not now of off on one only or other out over own per so some such than that the their them then there these they this those to too two under until up use used was were what when where which while who will with without you your';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityRepositoryInterface $repository,
    private readonly CacheBackendInterface $cache,
  ) {}

  /**
   * Returns the stories to read after the given one.
   *
   * @return \Drupal\node\NodeInterface[]
   */
  public function readNext(NodeInterface $node, int $count): array {
    $model = $this->model();
    $likeness = $model['likeness'][$node->id()] ?? [];
    $scores = [];
    foreach ($model['created'] as $id => $created) {
      if ($id !== (int) $node->id()) {
        $scores[$id] = .8 * ($likeness[$id] ?? 0) + .2 * $this->freshness($created, $model);
      }
    }
    return $this->load($this->mix($scores, $model['likeness'], $count, .25));
  }

  /**
   * Returns fresh stories from a spread of subjects, for readers we know nothing about.
   *
   * @return \Drupal\node\NodeInterface[]
   */
  public function starters(array $exclude, int $count): array {
    $model = $this->model();
    $scores = array_map(fn($created) => $this->freshness($created, $model), array_diff_key($model['created'], array_flip($exclude)));
    return $this->load($this->mix($scores, $model['likeness'], $count, .9));
  }

  /**
   * Returns how alike stories are and when they were published.
   *
   * @return array{likeness: array<int, array<int, float>>, created: array<int, int>}
   */
  public function model(): array {
    if ($cached = $this->cache->get('newsroom:recommender')) {
      return $cached->data;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('type', 'news')->condition('status', 1)
      ->condition('created', strtotime(self::MAX_AGE), '>')
      ->sort('created', 'DESC')->range(0, self::MAX_STORIES)->execute();
    $words = $topics = $created = [];
    foreach ($storage->loadMultiple($ids) as $id => $node) {
      $words[$id] = $this->words($node->getUntranslated());
      $topics[$id] = (int) $node->get('field_topic')->target_id;
      $created[$id] = (int) $node->getCreatedTime();
    }

    $model = ['likeness' => $this->likeness($words, $topics), 'created' => $created];
    // Rebuilt when any news changes, and daily so old stories drop out.
    $this->cache->set('newsroom:recommender', $model, time() + 86400, ['node_list:news']);
    return $model;
  }

  /**
   * Loads stories in the reader's language, or English when that is not live.
   */
  public function localize(NodeInterface $node): NodeInterface {
    $translation = $this->repository->getTranslationFromContext($node);
    return $translation->isPublished() ? $translation : $node->getUntranslated();
  }

  /**
   * Scores each pair of stories from 0 (unrelated) to 1 (very alike).
   */
  private function likeness(array $words, array $topics): array {
    $spread = [];
    foreach ($words as $counts) {
      foreach ($counts as $word => $weight) {
        $spread[$word] = ($spread[$word] ?? 0) + 1;
      }
    }
    $total = count($words);
    $vectors = [];
    foreach ($words as $id => $counts) {
      $vector = [];
      foreach ($counts as $word => $weight) {
        // A word used by one story only cannot link it to another.
        if ($spread[$word] > 1) {
          $vector[$word] = (1 + log($weight)) * log(1 + $total / $spread[$word]);
        }
      }
      $length = sqrt(array_sum(array_map(fn($x) => $x * $x, $vector))) ?: 1;
      $vectors[$id] = array_map(fn($x) => $x / $length, $vector);
    }

    $raw = [];
    foreach ($vectors as $a => $left) {
      foreach ($vectors as $b => $right) {
        if ($a < $b) {
          $shared = 0;
          foreach (array_intersect_key($left, $right) as $word => $value) {
            $shared += $value * $right[$word];
          }
          $raw[$a][$b] = $raw[$b][$a] = $shared;
        }
      }
    }
    // Scale so that a typical closest match scores about 1.
    $best = array_map('max', $raw);
    $typical = $best ? array_sum($best) / count($best) : 1;

    $likeness = [];
    foreach ($raw as $a => $others) {
      foreach ($others as $b => $shared) {
        $likeness[$a][$b] = round(.8 * min(1, $shared / ($typical ?: 1)) + ($topics[$a] === $topics[$b] ? .2 : 0), 3);
      }
      arsort($likeness[$a]);
      $likeness[$a] = array_slice($likeness[$a], 0, self::NEIGHBOURS, TRUE);
    }
    return $likeness;
  }

  /**
   * Counts the words in a story. Titles and keywords count three times.
   */
  private function words(NodeInterface $node): array {
    $keywords = implode(' ', array_column($node->get('field_keywords')->getValue(), 'value'));
    $parts = [
      3 => $node->label() . ' ' . $keywords,
      2 => (string) $node->get('field_lead')->value,
      1 => strip_tags(str_replace('<', ' <', (string) $node->get('body')->value)),
    ];
    $stop = array_flip(explode(' ', self::STOP_WORDS));
    $counts = [];
    foreach ($parts as $weight => $text) {
      preg_match_all('/\p{L}{3,}/u', mb_strtolower(html_entity_decode($text)), $matches);
      foreach ($matches[0] as $word) {
        if (!isset($stop[$word])) {
          $word = $this->stem($word);
          $counts[$word] = ($counts[$word] ?? 0) + $weight;
        }
      }
    }
    return $counts;
  }

  /**
   * Joins simple word forms, such as "parcels" and "parcel".
   */
  private function stem(string $word): string {
    foreach (['ies' => 'y', 'ing' => '', 'ed' => '', 'es' => '', 's' => ''] as $ending => $replacement) {
      if (str_ends_with($word, $ending) && mb_strlen($word) - strlen($ending) >= 4 && !str_ends_with($word, 'ss')) {
        $word = mb_substr($word, 0, -strlen($ending)) . $replacement;
        break;
      }
    }
    return rtrim($word, 'e');
  }

  /**
   * Halves for every 45 days since the newest story.
   */
  private function freshness(int $created, array $model): float {
    return .5 ** ((max($model['created']) - $created) / 86400 / self::HALF_LIFE_DAYS);
  }

  /**
   * Picks the best scores one by one, marking down repeats of earlier picks.
   */
  private function mix(array $scores, array $likeness, int $count, float $penalty): array {
    $picked = [];
    while ($scores && count($picked) < $count) {
      $adjusted = [];
      foreach ($scores as $id => $score) {
        $repeat = $picked ? max(array_map(fn($other) => $likeness[$other][$id] ?? 0, $picked)) : 0;
        $adjusted[$id] = $score - $penalty * $repeat;
      }
      arsort($adjusted);
      $id = array_key_first($adjusted);
      $picked[] = $id;
      unset($scores[$id]);
    }
    return $picked;
  }

  private function load(array $ids): array {
    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple($ids);
    $ordered = array_filter(array_map(fn($id) => $nodes[$id] ?? NULL, $ids), fn($node) => $node?->access('view'));
    return array_map($this->localize(...), array_values($ordered));
  }

}
