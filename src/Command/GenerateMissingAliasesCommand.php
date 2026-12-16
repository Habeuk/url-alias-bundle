<?php
declare(strict_types = 1);
namespace Habeuk\UrlAliasBundle\Command;

use Doctrine\ORM\EntityManagerInterface;
use Habeuk\UrlAliasBundle\Entity\EntityTypeAlias;
use Habeuk\UrlAliasBundle\Entity\EntityUrlAlias;
use Habeuk\UrlAliasBundle\Service\UrlAliasGenerator;
use Habeuk\UrlAliasBundle\Shared\Doctrine\AliasEntitiesBase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Génère les alias d'URL manquants, pour toute entité aliasable.
 *
 * Commande générique : elle parcourt les modèles d'alias par défaut
 * (EntityTypeAlias) et, pour chaque classe, les entités qui n'ont pas encore
 * d'alias. Avec --all, toutes les entités sont repassées au générateur, ce qui
 * met à jour les alias devenus obsolètes (modèle d'alias modifié).
 *
 * Synchrone et relançable : le générateur ignore un alias déjà à jour. Un
 * flush par entité, car l'unicité des URL (x, x-1…) est vérifiée en base.
 */
#[AsCommand(name: 'url-alias:generate-missing', description: 'Génère les alias d\'URL manquants (ou tous avec --all) des entités aliasables.')]
final class GenerateMissingAliasesCommand extends Command {

  public function __construct(private readonly EntityManagerInterface $em, private readonly UrlAliasGenerator $generator) {
    parent::__construct();
  }

  protected function configure(): void {
    $this->addOption('class', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Limiter à une ou plusieurs classes (FQCN), ex. --class="App\Entity\Location"')
      ->addOption('all', null, InputOption::VALUE_NONE, 'Repasser toutes les entités, pas seulement celles sans alias (mise à jour des alias obsolètes)')
      ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Nombre d\'entités chargées par lot', '100')
      ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Compte les entités concernées sans rien écrire');
  }

  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = new SymfonyStyle($input, $output);
    $all = (bool) $input->getOption('all');
    $dryRun = (bool) $input->getOption('dry-run');
    $batchSize = (int) $input->getOption('batch-size');
    if ($batchSize < 1) {
      $io->error('--batch-size doit être un entier strictement positif.');
      return Command::INVALID;
    }
    /** @var list<string> $onlyClasses */
    $onlyClasses = array_map(static fn (string $class): string => ltrim($class, '\\'), (array) $input->getOption('class'));

    $types = $this->em->getRepository(EntityTypeAlias::class)->findBy([
      'isDefault' => true
    ], [
      'id' => 'ASC'
    ]);
    $known = [];
    $rows = [];
    $failed = false;

    foreach ($types as $type) {
      $class = $type->getEntityClass();
      if ($class === null || $type->getModel() === null) {
        continue;
      }
      $known[] = $class;
      if ($onlyClasses !== [] && !in_array($class, $onlyClasses, true)) {
        continue;
      }
      if (!class_exists($class) || !is_subclass_of($class, AliasEntitiesBase::class)) {
        $io->warning(sprintf('%s ignorée : classe introuvable ou non aliasable (AliasEntitiesBase).', $class));
        continue;
      }

      $ids = $this->findIds($class, $type, $all);
      if ($dryRun || $ids === []) {
        $rows[] = [$class, $type->getModel(), count($ids), $dryRun ? '—' : 0, 0];
        continue;
      }

      $io->section($class);
      [$done, $skipped, $error] = $this->process($io, $class, $ids, $batchSize);
      $rows[] = [$class, $type->getModel(), count($ids), $done, $skipped];
      if ($error !== null) {
        $io->error(sprintf('%s : arrêt sur erreur — %s', $class, $error));
        $failed = true;
        break;
      }
    }

    foreach (array_diff($onlyClasses, $known) as $unknown) {
      $io->warning(sprintf('%s : aucun modèle d\'alias par défaut (EntityTypeAlias) pour cette classe.', $unknown));
    }

    $io->table(['Classe', 'Modèle', $all ? 'Entités' : 'Sans alias', $dryRun ? 'Générés' : 'Générés / vérifiés', 'Ignorés (alias manuel vide)'], $rows);
    if ($failed) {
      return Command::FAILURE;
    }
    $io->success($dryRun ? 'Simulation terminée, rien n\'a été écrit.' : 'Génération des alias terminée.');
    return Command::SUCCESS;
  }

  /**
   * Identifiants des entités à traiter, par ordre croissant.
   *
   * @param class-string<AliasEntitiesBase> $class
   * @return list<int>
   */
  private function findIds(string $class, EntityTypeAlias $type, bool $all): array {
    $qb = $this->em->createQueryBuilder()
      ->select('e.id')
      ->from($class, 'e')
      ->orderBy('e.id', 'ASC');
    if (!$all) {
      $qb->andWhere(sprintf('NOT EXISTS (SELECT 1 FROM %s u WHERE u.typeAlias = :type AND u.entityId = e.id)', EntityUrlAlias::class))
        ->setParameter('type', $type);
    }
    return array_values(array_map('intval', $qb->getQuery()->getSingleColumnResult()));
  }

  /**
   * Génère les alias par lots ; s'arrête à la première erreur (relançable).
   *
   * @param class-string<AliasEntitiesBase> $class
   * @param list<int> $ids
   * @param positive-int $batchSize
   * @return array{0: int, 1: int, 2: ?string} générés, ignorés, erreur éventuelle
   */
  private function process(SymfonyStyle $io, string $class, array $ids, int $batchSize): array {
    $done = 0;
    $skipped = 0;
    $progress = $io->createProgressBar(count($ids));
    foreach (array_chunk($ids, $batchSize) as $chunk) {
      /** @var list<AliasEntitiesBase> $entities */
      $entities = $this->em->getRepository($class)->findBy([
        'id' => $chunk
      ], [
        'id' => 'ASC'
      ]);
      foreach ($entities as $entity) {
        // Alias manuel non renseigné : rien à générer.
        if (!$entity->isAutoGenerateAlias() && $entity->getUrlAlias() === null) {
          $skipped++;
          $progress->advance();
          continue;
        }
        try {
          $this->generator->generate($entity);
          $this->em->flush();
        }
        catch (\Throwable $e) {
          $progress->finish();
          $io->newLine(2);
          return [$done, $skipped, sprintf('entité #%s : %s', (string) $entity->getId(), $e->getMessage())];
        }
        $done++;
        $progress->advance();
      }
      // Libère la mémoire entre deux lots.
      $this->em->clear();
    }
    $progress->finish();
    $io->newLine(2);
    return [$done, $skipped, null];
  }
}
