# API du contenu éditorial du site

Le contenu éditorial est stocké dans Symfony et servi sous forme de tableaux DTO explicites. Les chaînes sont du texte brut; les champs contenant `<` ou `>` sont refusés. Aucun endpoint ne sérialise directement une entité Doctrine.

## Endpoints publics

| Méthode et route | Réponse | Accès | Cache |
|---|---|---|---|
| `GET /api/public/site-config` | `{ "success": true, "data": { "<clé autorisée>": "<valeur>" } }` | Anonyme, lecture seule | `public, max-age=60`, ETag |
| `GET /api/public/pages/{slug}` | `{ "success": true, "data": { "slug", "title", "metaTitle", "metaDescription", "publishedAt", "blocks": [{ "blockKey", "type", "payload", "position" }] } }` | Anonyme pour `home`, `agences`, `contact`, `confidentialite` uniquement | `public, max-age=60`, ETag |

Une page absente ou non publiée renvoie `404` avec un message générique. Seuls les blocs `PUBLISHED` d’une page `PUBLISHED` sont inclus. Les valeurs de `SiteSetting` n’ont pas de statut de publication dans le modèle demandé : une valeur sauvegardée dans ce registre est donc immédiatement publique; les clés sans valeur enregistrée sont omises.

Les deux réponses sont mises en cache dans `cache.app` pendant 60 secondes. Toute modification éditoriale invalide la clé concernée après persistance; l’ETag est calculé à partir de la projection publique.

## Endpoints d’administration

Toutes les routes suivantes exigent `AdminRoleVoter::MODERATION` (et restent donc inaccessibles aux rôles FINANCE et SUPPORT; SUPER_ADMIN est accepté).

| Méthodes et routes | Usage |
|---|---|
| `GET, POST /api/admin/site/pages` | Lister / créer une page |
| `GET, PUT, PATCH, DELETE /api/admin/site/pages/{id}` | Lire / modifier / supprimer une page |
| `PATCH /api/admin/site/pages/{id}/publication` | `{"status":"DRAFT"}` ou `{"status":"PUBLISHED"}` |
| `GET, POST /api/admin/site/blocks` | Lister les blocs (filtre facultatif `pageId`) / créer |
| `POST /api/admin/site/blocks/reorder` | `{"items":[{"id":1,"position":0}]}` pour une page unique |
| `PUT, PATCH, DELETE /api/admin/site/blocks/{id}` | Modifier / supprimer un bloc |
| `PATCH /api/admin/site/blocks/{id}/publication` | `{"status":"DRAFT"}` ou `{"status":"PUBLISHED"}` |
| `GET /api/admin/site/settings` | Lister les valeurs de configuration enregistrées |
| `PUT, DELETE /api/admin/site/settings/{key}` | Enregistrer `{"value":"..."}` / supprimer une clé autorisée |

Les mutations renvoient les champs admin éditables, jamais d’objet Doctrine. Les pages incluent `updatedBy: {id, name}` ou `null` pour identifier l’auteur de la dernière modification. Les erreurs de validation sont `422` au format `{ "success": false, "errors": { "<champ>": ["<message>"] } }`; les ressources inexistantes renvoient `404`.

Les clés de paramètres autorisées sont `contact_phone`, `contact_whatsapp`, `contact_email`, `office_address`, `office_hours`, `appstore_url`, `playstore_url`, `social_facebook`, `social_instagram`, `social_x`, `social_linkedin`, `terms_url`. Les URL de paramètres n’acceptent que `http` ou `https`. Les URL de médias doivent être `https`, ou l’un des chemins d’assets explicitement autorisés par le validateur.

Chaque modification, suppression, réordonnancement et changement de publication est enregistré via `AuditLoggerInterface`. Le journal existant convient : il accepte acteur, cible, états avant/après et nettoie récursivement les champs secrets.

## Seed initial

Après exécution des migrations validées, `php bin/console app:site-content:seed-drafts` crée les quatre pages et les blocs textuels transcrits des pages actuelles. La commande n’écrase aucun slug existant et ne publie rien. Les réglages de contact, horaires, liens d’applications et réseaux sociaux ne sont pas initialisés : leurs valeurs actuelles sont vides ou marquées à fournir dans le site.
