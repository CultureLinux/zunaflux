# Lot 12 : données, collecte et performances

**Priorité :** Moyenne · **Effort :** L · **Migration :** oui (index, colonne)

**Objectif :** terminer la fiabilité de la collecte, la rétention et les performances de lecture.

| ID d'origine | Point | Décision à arbitrer | Recommandation |
|---|---|---|---|
| 1.7 | 301/308 : mettre à jour `canonicalUrl` ; 410 : mettre le flux en pause avec incident | Redirection permanente vers une URL déjà suivie par un autre flux | Fusionner seulement s'il n'y a pas de conflit d'unicité, sinon incident |
| 1.8 | `recordSuccess()` ne doit plus remettre `nextCollectionAt` à `null` ; index `idx_feed_next_collection` | Intervalle de recollecte | `now + ZUNAFLUX_COLLECTION_INTERVAL` (15 min) |
| 1.9 | Libellé `(sans titre)` hors du domaine, charset HTTP, titre RDF | Aucune | Clé de traduction à l'affichage |
| 1.10 | `IncidentMessage` injecté et non instancié par défaut | Aucune | Injection |
| 2.5 | Médias de `var/media` liés aux articles purgés | Vérifier d'abord s'il en existe | Audit puis nettoyage dans la purge |
| 2.6 | Purge à 90 jours des tables de diagnostic | Sort de `first_read_event` (anti-recomptage des premières lectures) | Conserver `first_read_event`, purger `feed_sync_run*`, `feed_incident_occurrence` et l'historique `notification_pending` |
| 4.2 | Colonne `has_image` calculée à la collecte | Remplissage de l'historique | Colonne + commande de rattrapage par lots |
| 4.3 | `bulk` (≤ 100 ids) en SQL ensembliste | Aucune | Réutiliser `MarkSubscriptionRead` |
| 4.5 | Recherche `MATCH … AGAINST` (FULLTEXT) | Change la façon dont les recherches répondent (mots de 1-2 lettres ignorés, pas de sous-chaîne) | FULLTEXT sur titre et résumé, `LIKE` échappé sur le titre du flux ; réglages MariaDB dans le README |
| 4.6, 6.6 | `doctrine:schema:validate` vert, puis en CI | Chantier de dérive (tables sans entité, `DC2Type`) | Entités ou `schema_ignore_classes` + migration de normalisation |
| 4.7 | N+1 (barre latérale, sources) | Aucune | Jointures et `IN` |
| 4.8 | Suppression par lots au désabonnement | Atomicité de la suppression | Lots de 1 000 dans une transaction par lot |
| 4.9 | `EXPLAIN` puis suppression de `idx_article_state_user_read` | Aucune | Mesure avant et après |

## Validation
Tests PHPUnit, `tests/Performance`, `check-migrations.php`, `EXPLAIN` documentés.

## Critères d'acceptation
- `doctrine:schema:validate` sans erreur et exécuté en CI.
- Un flux n'est plus recollecté à chaque passage du cron.
- La recherche utilise l'index FULLTEXT.

## Statut d'avancement

*Mis à jour le 9 décembre 2026. Codé ; PHPUnit complet vert sur la base de test (374 tests), PHPStan, PHP-CS-Fixer, `lint:container`, `lint:twig` et tests JavaScript exécutés. Migrations appliquées et `doctrine:schema:validate` OK (retour du développeur, 9 décembre 2026). `check-migrations.php` tourne dans la CI (jobs `migrations (empty)` et `migrations (upgrade)`, verts jusqu'à `main`). Restent : les `EXPLAIN` (4.5, 4.9) et la commande de rattrapage `has_image` à lancer après déploiement.*

| ID | État | Note |
|---|---|---|
| 1.7 | Appliqué | `SafeResponse::$permanentRedirect` (chaîne de 301/308 uniquement) → `FetchedFeed::$movedPermanently` ; `CollectFeed` appelle `Feed::moveTo()` sauf si une autre ligne `feed` possède déjà l'adresse (requête sur `canonical_url_hash`). **Écart :** en cas de conflit, un avertissement est journalisé et la collecte continue sur l'ancienne adresse, au lieu d'ouvrir un incident (le flux fonctionne, un incident le ferait apparaître en panne). `410` : `FeedGone` → `Feed::pause()` (statut `paused`, exclu de `findDueIds`) + incident habituel ; un test manuel réussi (`recordSuccess`) le réactive. |
| 1.8 | Appliqué | `recordSuccess($now, $delay)` : prochaine collecte à `now + 0,9 × ZUNAFLUX_COLLECTION_INTERVAL` (paramètre `app.collection_interval`, 900 par défaut). La marge de 10 % évite qu'un flux collecté en fin de passage saute un cycle. Index `idx_feed_next_collection` (migration `Version20261209100000`). |
| 1.9 | Appliqué | Le domaine ne produit plus `(sans titre)` : titre vide, traduit à l'affichage par `ArticleController::displayTitle()` (clé `(sans titre)`, en/de). La graine d'identité des items sans id, lien ni titre reste l'ancien texte, pour ne pas dupliquer les articles existants. Charset HTTP : `FeedParser::parse($xml, $contentType)` convertit en UTF-8 seulement si le XML ne déclare pas d'encodage et n'a pas de BOM. Titre RDF vérifié par test (titre du canal et des items). Les articles déjà stockés avec `(sans titre)` gardent ce libellé. |
| 1.10 | Appliqué | `IncidentMessage` est injecté (plus de valeur par défaut) dans `CollectFeedHandler` ; les 4 tests et `measure.php` le passent explicitement. |
| 2.5 | Audité, rien à faire | Aucun code n'écrit dans `var/media` : `app.media_storage` est déclaré mais inutilisé, et le relais d'images (`/api/articles/{id}/images/{n}`) lit la source à la volée sans rien stocker. Il n'existe donc pas de médias à rattacher aux articles purgés. À reprendre si un cache disque est un jour ajouté (cf. 8.11). |
| 2.6 | Appliqué | `DiagnosticsRetention` (90 jours) : `feed_sync_run` (les entrées suivent en cascade), `feed_incident_occurrence`, `notification_pending`. `first_read_event` n'est jamais purgé. Appelée par `app:maintenance:purge-articles` (donc par `collect-feeds.sh`), après les articles, avec le même budget de temps. |
| 4.2 | Appliqué (rattrapage à lancer) | Colonne `article.has_image` **nullable** (null = pas encore calculé), renseignée à la collecte ; la liste ne charge plus `content` pour les articles renseignés. Les lignes à `NULL` gardent l'ancien chemin (contenu sélectionné et inspecté), donc aucune régression avant rattrapage. Commande `app:maintenance:backfill-article-images` (lots, curseur sur la clé primaire). |
| 4.3 | Appliqué | « Marquer lu » en lot (≤ 100 ids) : `MarkSubscriptionRead::markArticles()`. « Marquer non lu », favori et à lire plus tard, en lot : `ArticleStateService::updateMany()` (2 requêtes pour jusqu'à 100 articles : accès en une requête `IN`, puis un `INSERT … ON DUPLICATE KEY UPDATE`), repris au lot 4. `update()` reste article par article pour `PATCH /api/articles/{id}/state` (un seul article par appel). Le contrat `skipped` est conservé. |
| 4.5 | Appliqué (à mesurer) | Fonction DQL `MATCH_AGAINST` (`App\Doctrine\MatchAgainst`). Mots de 3 lettres ou plus : `+mot*` en mode booléen (préfixe, tous requis) sur `(title, summary)` ; mots plus courts : `LIKE` ; titre du flux et titre personnalisé : phrase entière en `LIKE`. Jokers `%`, `_` et `!` échappés (`ESCAPE '!'`) : `%` ne renvoie plus tout. **Changement de comportement** : plus de sous-chaîne au milieu d'un mot de 3 lettres ou plus, mots vides InnoDB (voir README). Le `OR` avec les `LIKE` sur le titre de la source peut empêcher l'optimiseur d'utiliser l'index : à vérifier par `EXPLAIN`. |
| 4.6, 6.6 | Appliqué (à valider) | `schema_filter` ignore les 6 tables sans entité (SQL à la main) ; les index existants sont déclarés dans les entités (aucun renommage ni suppression en base) ; défauts alignés (`failure_count`, `first_reads` non signé, `category_snapshot`, `notification_times`, `password_hash` en `TEXT`) ; migrations `Version20261209110000` et `Version20261209120000` (table `article`) : retirent les commentaires `(DC2Type:…)` (métadonnées seulement, `ALGORITHM=NOCOPY, LOCK=NONE` pour échouer plutôt que reconstruire une table) et renomme l'index de `messenger_messages`. Étape `doctrine:schema:validate` ajoutée à la CI après les migrations. |
| 4.7 | Appliqué | `SubscriptionRepository::findWithSources()` charge flux et catégorie dans la même requête (barre latérale de lecture, page des sources) ; quotas d'administration en une seule requête (lot 9) ; contrôle d'accès des lots d'articles en une requête `IN` (`markArticles`, `updateMany`) : `accessibleArticle` n'est plus appelé par article. |
| 4.8 | Appliqué | `SubscriptionRemoval` supprime les états de lecture par lots de 1 000 (une transaction courte par lot), puis supprime l'abonnement dans une transaction qui balaie le reliquat. **Atomicité :** une interruption laisse l'abonnement en place sans une partie de ses états ; relancer la suppression reprend. |
| 4.9 | Partiel (décision requise) | Les index `(user_id, is_favorite, article_id)` et `(user_id, is_saved, article_id)` sont en place. Supprimer `idx_article_state_user_read` demande un `EXPLAIN` avant/après sur des volumes réalistes (la base de test est vide) : requêtes de la liste filtrée sur les non lus (`COALESCE(s.is_read, false) = 0`) et de `ReadingCounters`. L'index est conservé : le retirer sans mesure risquerait de ralentir les compteurs. À trancher par le développeur après mesure. |

**Migrations :** `Version20261209100000` (`idx_feed_next_collection`, `article.has_image`) et `Version20261209110000` (normalisation du schéma). Aucune ne touche aux données. La seconde suppose que `ALGORITHM=NOCOPY` est accepté pour un changement de commentaire seul ; si MariaDB le refuse, retirer la clause (le coût dépend alors de la taille des tables).

**Reste pour fermer le lot (hors code) :**
- `EXPLAIN` de la liste, des compteurs et de la recherche sur une base réaliste, puis décision sur `idx_article_state_user_read` (4.9) ;
- après déploiement : `php85 bin/console app:maintenance:backfill-article-images --max-seconds=300 --env=prod`, à relancer jusqu'à ce qu'il ne reste plus d'article à `NULL` ;
- vérifier à la main la recherche (mots courts, accents, `%` saisi) avec le comportement décrit en 4.5.
