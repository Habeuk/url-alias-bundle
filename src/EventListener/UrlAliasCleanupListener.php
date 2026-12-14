<?php
declare(strict_types = 1);
namespace Habeuk\UrlAliasBundle\EventListener;

use Habeuk\HbkSymfony\Contract\AliasableEntityInterface;
use Habeuk\UrlAliasBundle\Entity\EntityTypeAlias;
use Habeuk\UrlAliasBundle\Entity\EntityUrlAlias;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;

#[AsDoctrineListener(event: Events::preRemove)]
class UrlAliasCleanupListener {
  
  public function __construct(private readonly EntityManagerInterface $em) {}
  
  public function preRemove(PreRemoveEventArgs $args): void {
    $entity = $args->getObject();
    
    if (! $entity instanceof AliasableEntityInterface) {
      return;
    }
    
    $entityId = $entity->getId();
    if ($entityId === null) {
      return;
    }
    
    /** @var EntityTypeAlias[] $typeAliases */
    $typeAliases = $this->em->getRepository(EntityTypeAlias::class)
      ->createQueryBuilder('t')
      ->where('t.entityClass = :cls')
      ->setParameter('cls', $entity::class)
      ->getQuery()
      ->getResult();
    
    if ($typeAliases === []) {
      return;
    }
    
    $this->em->createQueryBuilder()
      ->delete(EntityUrlAlias::class, 'u')
      ->where('u.entityId = :id')
      ->andWhere('u.typeAlias IN (:types)')
      ->setParameter('id', $entityId)
      ->setParameter('types', $typeAliases)
      ->getQuery()
      ->execute();
  }
}