<?php
declare(strict_types = 1);
namespace Habeuk\UrlAliasBundle\EventListener;

use Habeuk\UrlAliasBundle\Event\UrlAliasUpdatedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Doctrine\ORM\EntityManagerInterface;
use Habeuk\UrlAliasBundle\Service\UrlAliasGenerator;

/**
 * Ce listener ne met PAS à jour l’alias.
 * Il collecte simplement les entités pour traitement plus tard.
 * ATTENTION: on ne doit pas faire de flush dans un cycle de flush.
 */
#[AsEventListener(event: UrlAliasUpdatedEvent::class, priority: 50)]
class UrlAliasUpdatedListener {
  
  private bool $processing = false;
  
  function __construct(private EntityManagerInterface $em, private UrlAliasGenerator $generatorUrlAlias) {}
  
  public function __invoke(UrlAliasUpdatedEvent $event): void {
    // Empêche les flushs imbriqués (cas extrême)
    if ($this->processing) {
      return;
    }
    $this->processing = true;
    /**
     *
     * @var \Habeuk\UrlAliasBundle\Shared\Doctrine\AliasEntitiesBase $entity
     */
    $entity = $event->getEntity();
    $this->generatorUrlAlias->generate($entity);
    $this->em->flush();
    
    // Libère le flag, prêt pour un prochain cycle
    $this->processing = false;
  }
}