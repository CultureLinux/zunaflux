# Lot 13 : front, accessibilité et PWA

**Priorité :** Moyenne · **Effort :** M · **Migration :** non

**Objectif :** terminer l'accessibilité AA et la robustesse du front. Tout se termine par une validation dans un navigateur réel (Playwright et lecteur d'écran).

| ID d'origine | Point | Décision à arbitrer | Recommandation |
|---|---|---|---|
| 7.2 | Focus conservé à la fermeture d'un article | Aucune | Redonner le focus à la ligne ou à la suivante |
| 7.9 | Raccourcis `j`/`k`/`s`, ignorés dans les éléments défilants, documentés | Quels raccourcis | `j`/`k` suivant/précédent, `s` enregistrer, aide accessible par `?` |
| 7.10 | Aide du mode zen modale | Aucune | `<dialog>` |
| 7.12 | `aria-pressed` du bouton « enregistrer » du mode zen | Vraie bascule ou non | Vraie bascule |
| 7.7 | Contraste des 10 accents au choix | Aucune | Recalcul et validateur de contraste |
| 7.6 | Annonce des erreurs : mode assertif pour les erreurs | Aucune | `role="alert"` pour les erreurs seulement |
| 8.3 | Dimensions explicites des vignettes d'articles, `srcset`, icône `maskable` | Dessin de l'icône `maskable` | Marge de sécurité de 20 % à partir du logo existant |
| 8.4 | Service worker enregistré partout, page hors ligne, caches | Quoi mettre en cache | Pages en « réseau d'abord », `/assets/*` en « cache d'abord », page hors ligne simple |
| 8.5 | Convertir `feed-sync`, `subscription-refresh`, `subscription-page`, `mastodon-share` à `fetchJson` | Aucune | Conversion |
| 8.11 | Cache du relais d'images | Cache navigateur, disque serveur, ou les deux | Cache navigateur `private, max-age` avec hash de l'URL source |
| 3.4 (lot 7) | `@axe-core/playwright` sur les parcours principaux | Nouvelle dépendance de développement npm | Accepter |

## Validation
`npm run test:browser` (Playwright et axe), contrôle au lecteur d'écran, `asset-map:compile`.

## Critères d'acceptation
- Aucune violation axe « serious » ou « critical » sur lecture, préférences et connexion.
- Le focus reste cohérent après fermeture d'un article.
- La PWA s'installe et reste utilisable hors ligne pour la page de repli.

## Statut d'avancement

*Mis à jour le 9 décembre 2026. Codé ; tests JavaScript (79) et PHPUnit exécutés en local. **Exécuté en CI GitHub : les jobs `browser` (Playwright + axe, Node 24), `assets` et `javascript` sont verts jusqu'à `main`** (retour du développeur). Reste le contrôle humain décrit en bas de page.*

| ID | État | Note |
|---|---|---|
| 7.2 | Appliqué, testé en navigateur | Le focus revient à la ligne de l'article (ou à la suivante) après fermeture du lecteur ; test Playwright `le focus revient sur la ligne de l’article après fermeture du lecteur`. |
| 7.9 | Appliqué, testé en navigateur | `j`/`k` et flèches pour naviguer, `s` pour enregistrer, `?` ouvre l'aide ; ignorés dans les champs de saisie et quand un dialogue est ouvert ; test Playwright `les raccourcis j, k et ? naviguent et affichent l’aide sans gêner la saisie`. |
| 7.10 | Appliqué | Aide des raccourcis dans un `<dialog>` modal (`data-shortcuts-dialog`). |
| 7.12 | Appliqué | Le bouton « enregistrer » du mode zen est une vraie bascule : `aria-pressed` suit l'état. |
| 7.7 | Appliqué | Accent par défaut `#4A6A99`, jeton `--input-border`, test `accent-contrast.test.cjs` sur les accents au choix. |
| 7.6 | Appliqué | `role="alert"` pour les erreurs seulement, `role="status"` sinon ; erreurs conservées jusqu'à fermeture, pause au survol et au focus. |
| 8.3 | Appliqué (sauf `srcset`) | Icônes `maskable` 192/512 (marge de sécurité), vignettes 320×180 déclarées, logo et icônes sous 50 Ko (icônes 512 allégées à 42 Ko le 9 décembre). `srcset` sans objet : le relais d'images renvoie l'original, il n'existe pas de variantes. |
| 8.4 | Appliqué | Service worker enregistré partout (`pwa.js`), page hors ligne, `/assets/*` en cache d'abord ; pages et API jamais mises en cache (données propres à chaque compte, partage d'appareil). **Écart avec la recommandation :** pas de cache « réseau d'abord » pour les pages, volontairement. |
| 8.5 | Appliqué | Plus aucun `fetch()` direct hors de `assets/reading/api.js` : `feed-sync`, `subscription-refresh`, `subscription-page`, `feed-retry` et `mastodon-share` passent par `fetchJson`/`sendJson` (derniers appels convertis le 9 décembre 2026). |
| 8.11 | Appliqué | Relais d'images : `private, max-age=86400` (cache navigateur seul, rien n'est stocké côté serveur). |
| 3.4 (lot 7) | Appliqué | `@axe-core/playwright` (dépendance de développement acceptée) sur la connexion, la lecture, le lecteur d'article ouvert et les préférences, thèmes clair et sombre ; aucune violation « serious » ou « critical » (job `browser` de la CI). |

**Reste pour fermer le lot (contrôle humain, non automatisable) :**
- passage au lecteur d'écran (NVDA/VoiceOver) sur la lecture, l'aide des raccourcis et les toasts d'erreur ;
- installation de la PWA sur un appareil (écran d'installation avec les icônes `maskable`, page hors ligne coupée du réseau, clic sur une notification qui focalise un onglet existant).

