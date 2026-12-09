# Lot 6 : CI, analyse statique et supply chain

**Priorité :** Moyenne · **Effort :** M · **Migration :** non

**Objectif :** donner à la CI une couverture réelle (PHPStan sur tout `src/`, style, schéma) et détecter les vulnérabilités de dépendances et d'image avant publication.

## Constats et actions

| ID | Priorité | Constat | Preuve | Action | Effort |
|---|---|---|---|---|---|
| 6.1 | Haute | PHPStan n'analyse que 2 fichiers sur 101. | `phpstan.neon.dist` (`paths:` limité à `ArticleStateService.php` et `MarkSubscriptionRead.php`) ; `ci.yml:70` | Passer à `paths: [src]`, générer une baseline (`--generate-baseline`), puis monter progressivement du niveau 6 vers 8. Évaluer `phpstan/phpstan-symfony` et `phpstan/phpstan-doctrine` : ce sont de nouvelles dépendances de développement, à valider. | M |
| 6.2 | Haute | Aucun contrôle de vulnérabilités : pas de `composer audit`, pas de scan d'image, pas de SBOM ni de provenance. | `ci.yml`, `publish-image.yml:482-490` | Ajouter `php85 /usr/bin/composer audit --locked` dans le job PHP, et Trivy (ou Grype) sur l'image `ci-$SHA` avec échec sur HIGH/CRITICAL corrigeables. Activer `sbom: true` et `provenance: mode=max`. | M |
| 6.3 | Moyenne | Les actions sont épinglées par tag et non par SHA, alors que le job de publication manipule `DOCKERHUB_TOKEN`. | `ci.yml`, `publish-image.yml` | Épingler par SHA avec la version en commentaire. Ajouter `environment: production` (relecteurs requis) sur `build-and-push`. | S |
| 6.4 | Moyenne | Aucune mise à jour automatisée des dépendances. | `.github/` ne contient ni `dependabot.yml` ni `renovate.json` | Configurer Dependabot hebdomadaire pour `composer`, `npm`, `docker` et `github-actions`, avec regroupement des mises à jour mineures. Les montées de version restent validées par le développeur (cf. AGENTS.md). | S |
| 6.5 | Moyenne | Pas de contrôle de style. 113 lignes de `src/` dépassent 200 caractères. | `awk 'length>200'` sur `src/` | Ajouter PHP-CS-Fixer (`@Symfony`, `@PSR12`) en mode `--dry-run` en CI, après le reformatage du lot 9. Nouvelle dépendance de développement, à valider. | S |
| 6.6 | Moyenne | `doctrine:schema:validate` n'est pas exécuté en CI, ce qui laisse passer la dérive des index (lot 4, point 4.6). | `ci.yml` | Ajouter `php85 bin/console doctrine:schema:validate` après les migrations de test. | S |
| 6.7 | Basse | Pas de cache Composer. La CI n'est pas déclenchée sur `develop` en push. | `ci.yml:5-7` | `actions/cache` sur le cache Composer (clé : `composer.lock`). Ajouter `develop` aux branches `push`. | S |
| 6.8 | Basse | Pas de lint des scripts shell. | `docker/*.sh`, `tests/Container/*.sh` | Ajouter `shellcheck` en CI. | S |

## Tests et gates à ajouter

- Job `php` : `composer audit`, PHPStan sur `src/`, `schema:validate`, PHP-CS-Fixer en `--dry-run`.
- Job `container` : Trivy sur l'image construite.
- Job `config` : shellcheck.
- Les nouveaux jobs doivent être intégrés au job agrégé `quality`.

## Validation Linux

Commandes **sans effet sur les données** :

```bash
php85 /usr/bin/composer audit --locked
php85 vendor/bin/phpstan analyse --configuration=phpstan.neon.dist --no-progress --memory-limit=1G
APP_ENV=test php85 bin/console doctrine:schema:validate --skip-sync   # mapping seul, sans base
sh tests/Container/ci-config.sh
sh tests/Container/workflow-config.sh
sh tests/Container/publish-workflow-config.sh
```

Les tests `tests/Container/*workflow*.sh` vérifient la structure des workflows. Les mettre à jour si les jobs ou les actions changent.

## Risques et critères d'acceptation

**Risques :**
- La baseline PHPStan masque la dette existante. Interdire de l'agrandir : vérifier en revue que le nombre d'erreurs ne fait que diminuer.
- Trivy peut bloquer une publication à cause d'une CVE de l'image de base sans correctif. Prévoir `--ignore-unfixed`.

**Critères d'acceptation :**
- PHPStan couvre `src/`.
- `composer audit` tourne en CI.
- L'image est scannée avant publication.
- Les actions sont épinglées par SHA.
- Dependabot est actif.

## Statut d'avancement

*Mis à jour le 9 décembre 2026. Le workflow a tourné sur GitHub Actions : tous les jobs étaient verts sur le dernier push validé, sauf l'étape ShellCheck, volontairement informative (voir 6.8).*

| ID | État | Note |
|---|---|---|
| 6.1 | Appliqué | PHPStan niveau 8 sur `src/` avec `phpstan-symfony` et `phpstan-doctrine`, sans baseline ni `ignoreErrors` (lot 14). |
| 6.2 | Appliqué | `composer audit --locked` dans le job `php` ; scan Trivy (HIGH/CRITICAL corrigeables) dans `docker-build`, SBOM et provenance dans `publish-image.yml` (lot 11). Le scan a été vert après l'ajout de `apt-get upgrade` dans `php-base` (9 décembre 2026). |
| 6.3 | Appliqué | Les 19 `uses:` externes de `ci.yml` et `publish-image.yml` sont épinglés par SHA de commit, la version restant en commentaire (`# v7`) pour que Dependabot (`github-actions`) continue de proposer les montées. SHA résolus via l'API publique GitHub ; les deux tags annotés (`trivy-action`, `setup-php`) ont été déréférencés vers leur commit. `tests/Container/workflow-config.sh` refuse désormais toute action non épinglée. `build-and-push` porte `environment: production`. **À faire côté GitHub :** les relecteurs requis se règlent dans Settings → Environments → `production` ; sans cela l'environnement est créé sans protection et ne bloque rien. |
| 6.4 | Appliqué | `.github/dependabot.yml` : composer, npm, docker, docker-compose, github-actions. |
| 6.5 | Appliqué | PHP-CS-Fixer en `--dry-run` dans le job `php`. |
| 6.6 | Appliqué | `doctrine:schema:validate` après les migrations de test en CI (lot 12/14). |
| 6.7 | Appliqué | Cache Composer (clé `composer.lock`) ; `develop` dans les branches de `push`. |
| 6.8 | Partiel | ShellCheck tourne en CI (`--severity=warning`) mais reste **informatif** (`continue-on-error: true`) : la dernière exécution l'a terminé en code 123, donc il y a des alertes dans les scripts existants. Je n'ai pas pu les lire (journaux GitHub privés, ShellCheck absent de cette machine). Pour fermer le point : lancer `git ls-files '*.sh' | xargs shellcheck --severity=warning` localement, corriger les alertes, puis retirer `continue-on-error`. |

**Traitement des 41 erreurs initiales du niveau 6 :** voir l'historique du lot ; l'exemption `src/Entity/*` a été retirée par `phpstan-doctrine` (lot 14).
