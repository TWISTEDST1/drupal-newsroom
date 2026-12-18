<?php

namespace Drupal\newsroom\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\newsroom\Recommender;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sends the story list that browsers use to pick stories for their reader.
 *
 * Every reader gets the same file. The browser combines it with a reading
 * history that stays on the reader's device, so no history reaches the server.
 */
class RecommendationController extends ControllerBase {

  public function __construct(
    private readonly Recommender $recommender,
    private readonly DateFormatterInterface $dates,
    private readonly FileUrlGeneratorInterface $fileUrls,
    private readonly EntityRepositoryInterface $repository,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static($container->get('newsroom.recommender'), $container->get('date.formatter'), $container->get('file_url_generator'), $container->get('entity.repository'));
  }

  public function list(): CacheableJsonResponse {
    $model = $this->recommender->model();
    $language = $this->languageManager()->getCurrentLanguage(LanguageInterface::TYPE_INTERFACE)->getId();
    $styles = $this->entityTypeManager()->getStorage('image_style')->loadMultiple(['news_small', 'news_card']);
    $cache = (new CacheableMetadata())
      ->setCacheTags(['node_list:news', 'taxonomy_term_list:topics'])
      ->setCacheContexts(['languages:language_interface', 'user.node_grants:view', 'user.permissions'])
      ->setCacheMaxAge(3600);

    $stories = [];
    foreach ($this->entityTypeManager()->getStorage('node')->loadMultiple(array_keys($model['created'])) as $id => $node) {
      $access = $node->access('view', NULL, TRUE);
      $cache->addCacheableDependency($access);
      if (!$access->isAllowed()) {
        continue;
      }
      $story = $this->recommender->localize($node);
      $topic = $story->get('field_topic')->entity;
      $url = $story->toUrl()->setOption('language', $this->languageManager()->getCurrentLanguage())->toString(TRUE);
      $cache->addCacheableDependency($url);
      $image = $story->get('field_image')->first();
      $uri = $image?->entity?->getFileUri();
      $picture = fn(string $style) => $uri ? $this->fileUrls->transformRelative($styles[$style]->buildUrl($uri)) : '';
      $stories[] = [
        'id' => (int) $id,
        'title' => $story->label(),
        'lead' => (string) $story->get('field_lead')->value,
        'language' => $story->language()->getId(),
        'url' => $url->getGeneratedUrl(),
        'topic' => $topic ? (int) $topic->id() : 0,
        'topicName' => $topic ? $this->repository->getTranslationFromContext($topic, $language)->label() : '',
        'created' => $model['created'][$id],
        'date' => $this->dates->format($model['created'][$id], 'custom', 'j F Y', NULL, $language),
        'small' => $picture('news_small'),
        'card' => $picture('news_card'),
        'alt' => (string) $image?->alt,
        'alike' => (object) ($model['likeness'][$id] ?? []),
      ];
    }
    $response = new CacheableJsonResponse(['stories' => $stories]);
    $response->addCacheableDependency($cache);
    return $response;
  }

}
