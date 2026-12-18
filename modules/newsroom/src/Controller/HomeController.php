<?php

namespace Drupal\newsroom\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Url;
use Drupal\newsroom\Recommender;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Front page: the lead story, the latest headlines, then a row per topic.
 */
class HomeController extends ControllerBase {

  private const ROW_SIZE = 4;

  public function __construct(
    private readonly EntityRepositoryInterface $repository,
    private readonly Recommender $recommender,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('entity.repository'), $container->get('newsroom.recommender'));
  }

  public function page(): array {
    $storage = $this->entityTypeManager()->getStorage('node');
    $ids = $storage->getQuery()->accessCheck(TRUE)
      ->condition('type', 'news')->condition('status', 1)
      ->condition('created', strtotime('-24 months'), '>')
      ->sort('created', 'DESC')->range(0, 80)->execute();
    $stories = array_map($this->recommender->localize(...), $storage->loadMultiple($ids));

    // The newest story marked "sticky" leads the page.
    $lead = NULL;
    foreach ($stories as $id => $story) {
      if ($story->isSticky()) {
        $lead = $story;
        unset($stories[$id]);
        break;
      }
    }
    $lead ??= array_shift($stories);
    $beside = array_splice($stories, 0, 2);
    $headlines = array_slice($stories, 0, 6);

    $shown = array_map(fn($story) => (int) $story->id(), array_filter([$lead, ...$beside]));

    $rows = [];
    $topics = $this->entityTypeManager()->getStorage('taxonomy_term')->loadByProperties(['vid' => 'topics']);
    uasort($topics, fn($a, $b) => $a->getWeight() <=> $b->getWeight() ?: $a->id() <=> $b->id());
    foreach ($topics as $topic) {
      $matching = array_filter($stories, fn($story) => (int) $story->get('field_topic')->target_id === (int) $topic->id());
      if ($matching) {
        $rows[] = [
          'id' => 'topic-' . $topic->id(),
          'title' => $this->repository->getTranslationFromContext($topic)->label(),
          'url' => Url::fromRoute('entity.taxonomy_term.canonical', ['taxonomy_term' => $topic->id()]),
          'stories' => $this->cards(array_slice($matching, 0, self::ROW_SIZE), 'teaser'),
        ];
      }
    }

    $build = [
      '#theme' => 'newsroom_front',
      '#lead' => $lead ? $this->cards([$lead], 'lead') : [],
      '#beside' => $this->cards($beside, 'teaser'),
      '#headlines' => $this->cards($headlines, 'headline'),
      '#picks' => $this->cards($this->recommender->starters($shown, self::ROW_SIZE), 'teaser'),
      '#shown' => implode(',', $shown),
      '#data_url' => Url::fromRoute('newsroom.recommendations'),
      '#rows' => $rows,
    ];
    (new CacheableMetadata())
      ->setCacheTags(['node_list:news', 'taxonomy_term_list:topics'])
      ->setCacheContexts(['languages:language_interface', 'user.node_grants:view', 'user.permissions'])
      ->setCacheMaxAge(3600)
      ->applyTo($build);
    return $build;
  }

  private function cards(array $stories, string $view_mode): array {
    $builder = $this->entityTypeManager()->getViewBuilder('node');
    return array_values(array_map(fn($story) => $builder->view($story, $view_mode), $stories));
  }

}
