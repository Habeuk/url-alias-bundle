# Habeuk UrlAliasBundle

Alias d'URL des entités publiques (`AliasEntitiesBase`), générés à partir d'un modèle
par classe (`EntityTypeAlias`, ex. `localite/{entity.name}`) et stockés dans `EntityUrlAlias`.

## Génération

- Une entité qui change de nom enregistre un `UrlAliasUpdatedEvent` ; l'événement est
  distribué après le flush (`EntitiesDoctrineListener` de `habeuk_base_symfony`) et
  `UrlAliasUpdatedListener` génère l'alias, de façon **synchrone**.
- Un flush par alias : l'unicité des URL (`x`, `x-1`, `x-2`…) est vérifiée en base.
- Les événements reçus pendant un traitement (flush imbriqué) sont mis en file, jamais
  ignorés : un import de plusieurs entités dans un même flush génère tous les alias.

## Commande `url-alias:generate-missing`

Génère les alias manquants pour toutes les classes ayant un modèle par défaut.

```bash
php bin/console url-alias:generate-missing --dry-run
php bin/console url-alias:generate-missing
php bin/console url-alias:generate-missing --class="App\Entity\Location"
php bin/console url-alias:generate-missing --all
```

| Option | Rôle |
| --- | --- |
| `--class` (répétable) | Limite le traitement à une ou plusieurs classes (FQCN). |
| `--all` | Repasse toutes les entités, pas seulement celles sans alias : met à jour les alias devenus obsolètes après un changement de modèle (un alias déjà à jour n'est pas modifié). |
| `--batch-size` (défaut 100) | Nombre d'entités chargées par lot (mémoire libérée entre deux lots). |
| `--dry-run` | Compte les entités concernées sans rien écrire. |

- Relançable : s'arrête à la première erreur ; les alias déjà générés sont conservés.
- Les entités en alias manuel (`autoGenerateAlias = false`) sans alias renseigné sont ignorées.
- À lancer après un import massif réalisé avant la correction du listener, ou après un
  changement de modèle d'alias (`--all`).
