<?php

namespace Drupal\newsroom\EventSubscriber;

use Drupal\search\SearchPageRepositoryInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Updates the search index in the same request that published a news item.
 */
final class SearchIndexer implements EventSubscriberInterface {

  private bool $needed = FALSE;

  public function __construct(private readonly SearchPageRepositoryInterface $pages) {}

  public static function getSubscribedEvents(): array {
    return [KernelEvents::RESPONSE => ['onResponse', 50]];
  }

  public function request(): void {
    $this->needed = TRUE;
  }

  public function onResponse(ResponseEvent $event): void {
    if (!$this->needed || !$event->isMainRequest()) {
      return;
    }
    $this->needed = FALSE;
    foreach ($this->pages->getIndexableSearchPages() as $page) {
      $page->getPlugin()->updateIndex();
    }
  }

}
