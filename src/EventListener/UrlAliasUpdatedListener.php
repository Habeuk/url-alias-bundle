<?php
declare(strict_types = 1);
namespace Habeuk\UrlAliasBundle\EventListener;

use Habeuk\UrlAliasBundle\Event\UrlAliasUpdatedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Doctrine\ORM\EntityManagerInterface;
use Habeuk\UrlAliasBundle\Service\UrlAliasGenerator;

/**
 * Génère l'alias des entités signalées par UrlAliasUpdatedEvent.
 *
 * Distribué au postFlush (EntitiesDoctrineListener), hors du cycle de flush :
 * chaque alias est enregistré par son propre flush. Un événement reçu pendant
 * un traitement (flush imbriqué) est mis en file, jamais ignoré.
 */
#[AsEventListener(event: UrlAliasUpdatedEvent::class, priority: 50)]
class UrlAliasUpdatedListener {

  private bool $processing = false;

  /**
   * Entités en attente de génération d'alias.
   *
   * @var list<\Habeuk\UrlAliasBundle\Shared\Doctrine\AliasEntitiesBase>
   */
  private array $queue = [];

  function __construct(private EntityManagerInterface $em, private UrlAliasGenerator $generatorUrlAlias) {}

  public function __invoke(UrlAliasUpdatedEvent $event): void {
    $this->queue[] = $event->getEntity();
    // Traitement déjà en cours (flush imbriqué) : la boucle ci-dessous s'en charge.
    if ($this->processing) {
      return;
    }
    $this->processing = true;
    try {
      // Un flush par entité : generateUniqueUrl() vérifie l'unicité en base,
      // l'alias précédent doit donc être enregistré (homonymes : x, x-1…).
      while ($this->queue !== []) {
        $entity = array_shift($this->queue);
        $this->generatorUrlAlias->generate($entity);
        $this->em->flush();
      }
    }
    finally {
      // Libère le flag même en cas d'erreur, prêt pour un prochain cycle.
      $this->queue = [];
      $this->processing = false;
    }
  }
}