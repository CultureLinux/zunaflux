# Lot 14 : qualité, CI et architecture résiduelle

**Priorité :** Basse · **Effort :** M à L · **Migration :** non

**Objectif :** durcir l'analyse statique et la CI, combler les derniers trous de tests et finir l'extraction de logique des contrôleurs.

| ID d'origine | Point | Décision à arbitrer | Recommandation |
|---|---|---|---|
| 6.1 | `phpstan-symfony` et `phpstan-doctrine` (puis suppression de l'exemption des entités), montée de niveau | Nouvelles dépendances de développement | Accepter, niveau 7 puis 8 par paliers |
| 6.8 | `shellcheck` en CI | Alertes à traiter sur les scripts existants | Corriger d'abord, puis bloquer |
| — | Actions Docker de `publish-image.yml` encore en Node 20 | Montées de version majeures (qemu v4, buildx v4, metadata v6, login v4, build-push v7) | Les passer et vérifier par une publication de test |
| 9 | `AdminController`, `PreferenceController`, `SecurityController` : extraire la logique métier dans `src/Application` | Périmètre | Comptes (création, désactivation, imitation) d'abord |
| 9 | `getRepository()` dans `Application/**` | Aucune | Repositories injectés |
| 9.D | Tests manquants : succès de `DiscoverFeedHandler`, échecs des commandes de relais et d'envoi, quatre routes d'administration annexes | Rendre les classes `RelayNotificationOutbox` doublables | Interface étroite |
| 3.1 | Test du cookie `Secure` | (voir lot 10) | — |

## Validation
Suite complète, PHPStan, PHP-CS-Fixer, CI GitHub.

## Critères d'acceptation
- PHPStan au niveau 8 sans exemption.
- Les contrôleurs n'appellent plus `getRepository()`.
- Les tests de 9.D sont écrits.

## Statut d'avancement

*Mis à jour le 9 décembre 2026. Codé ; PHPUnit complet (396 tests), PHPStan niveau 8, PHP-CS-Fixer, `lint:container`, `lint:twig`, `doctrine:schema:validate`, `composer validate --strict` et tests JavaScript exécutés en local. **Le workflow GitHub Actions a tourné : tous les jobs sont verts jusqu'à `main`** (retour du développeur), y compris PHPStan niveau 8 et `schema:validate`. L'étape ShellCheck est volontairement non bloquante et a signalé des alertes (voir 6.8). En attente du retour de validation du développeur sur ce point.*

| ID | État | Note |
|---|---|---|
| 6.1 | Appliqué | Dépendances de développement ajoutées (décision du lot : accepter) : `phpstan/phpstan-symfony` 2.1.3 et `phpstan/phpstan-doctrine` 2.1.7, sans changement d'aucune version existante dans `composer.lock`. Niveau **8**, **sans exemption des entités** (l'extension Doctrine modélise la lecture par réflexion). Les 38 erreurs de niveau 8 sont corrigées par des types réels (lignes DBAL normalisées, `false` traité, nœuds DOM filtrés), sans `ignoreErrors`, `@phpstan-ignore` ni baseline. Le conteneur est lu depuis `var/cache/test/App_KernelTestDebugContainer.xml` : la CI l'échauffe par une étape `cache:warm`, en local lancer `APP_ENV=test php85 bin/console cache:warm`. Le gestionnaire d'objets vient de `tests/phpstan-object-manager.php`. |
| 6.8 | Partiel | Étape ShellCheck dans le job `php` (`--severity=warning`), **non bloquante** (`continue-on-error: true`). Son exécution en CI a fini en code 123 : il y a donc des alertes dans les scripts existants, que je ne peux pas lire (journaux GitHub privés, `shellcheck` absent de cette machine). Corrigées par relecture le 9 décembre 2026 : les deux boucles `for attempt in $(seq …)` de `tests/Container/compose-smoke.sh` (variable inutilisée, SC2034) passent à `for _ in …`. Les autres motifs courants (variables non protégées, `cd` sans garde, `export` avec substitution, `trap` entre guillemets doubles) ont été cherchés sans résultat. **Pour fermer :** lire la sortie de l'étape ShellCheck dans le prochain journal de CI (ou lancer `git ls-files '*.sh' | xargs shellcheck --severity=warning` en local), corriger ce qui reste, puis retirer `continue-on-error`. |
| — | Déjà fait | Les actions Docker de `publish-image.yml` sont déjà en qemu v4, buildx v4, metadata v6, login v4, build-push v7 (montées Dependabot). Reste la vérification par une publication de test, à votre main (elle validera aussi le SBOM, la provenance et l'environnement `production`). |
| 9 | Appliqué | Comptes : `UserAccountAdministration` (changement de statut, rôle et quota, avec protection du dernier administrateur ; création), `AccountRegistration` (inscription publique, limite vérifiée sous verrou), `CredentialPolicy` (règles e-mail et mot de passe, désormais communes à `/setup`, `/register` et l'administration), `FeedAdministration` (suppression d'un flux et accusé de réception d'incident). `AdminController` ne contient plus de règle métier, `SecurityController::register` non plus ; `UserPreferenceRepository::forUser()` remplace quatre « trouver ou créer ». **Reste :** `PreferenceController::index` et les contrôleurs d'abonnements, d'articles et de Mastodon gardent la lecture des paramètres de requête et le choix des réponses, ce qui est leur rôle ; la validation de l'horaire de notification (`PreferenceNotificationScheduleController`) reste dans le contrôleur. |
| 9 | Appliqué | Plus aucun `getRepository()` dans `src/` (55 appels). 10 dépôts typés ajoutés (`CategoryRepository`, `UserPreferenceRepository`, `PushSubscriptionRepository`, `PushExpiredNoticeRepository`, `FeedIncidentRepository`, `FeedIncidentOccurrenceRepository`, `MastodonAccountRepository`, `SavedFilterRepository`, `ArticleStateRepository`, `ReadingDailyStatRepository`), injectés dans les contrôleurs, services, gestionnaires, voteur et extension Twig. Les constructeurs publics changent : tests adaptés, avec `tests/Support/BoundRepositories.php` pour les tests qui utilisent leur propre gestionnaire d'entités. |
| 9.D | Appliqué | Interfaces étroites `OutboxRelay` (implémentée par `RelayNotificationOutbox`) et `DigestSender` (par `SendNotificationDigests`) : les commandes et `CollectFeedHandler` en dépendent, les classes restent `final`. Tests : échec et succès du relais, envoi des digests malgré un relais en échec (code de sortie en échec), succès et échec de `DiscoverFeedHandler`, routes d'administration (quota d'inscriptions, accusé de réception d'incident, suppression de flux avec conflits), `AccountRegistration`, `CredentialPolicy`, `UserAccountAdministration`. |
| 3.1 | Déjà fait | Test du cookie `Secure` : `ProductionCookiesTest` (lot 10, validé). |

**Critères d'acceptation :** PHPStan niveau 8 sans exemption ✔ ; plus de `getRepository()` dans les contrôleurs ✔ ; tests de 9.D écrits ✔ ; ShellCheck bloquant ✘ (non bloquant pour l'instant : seule sa sortie réelle permet de fermer ce point).
