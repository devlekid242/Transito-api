# Villes du site vitrine et images

## Prérequis d'exécution

L'API requiert l'extension PHP `gd` compilée avec la prise en charge JPEG, PNG et
WebP. Aucun paquet Composer d'imagerie ni service externe n'est utilisé.

- Dans `php.ini`, activer/installer GD (par exemple `extension=gd` sur les
  distributions où l'extension est fournie séparément), redémarrer PHP-FPM ou
  le serveur web, puis vérifier avec `php -m` et
  `php -r "var_export(gd_info());"`.
- Dans une image Docker PHP, installer l'extension GD et la compiler avec JPEG,
  PNG et WebP activés avant le déploiement, par exemple :

  ```dockerfile
  RUN apt-get update \
      && apt-get install -y --no-install-recommends libjpeg-dev libpng-dev libwebp-dev \
      && docker-php-ext-configure gd --with-jpeg --with-webp \
      && docker-php-ext-install gd \
      && rm -rf /var/lib/apt/lists/*
  ```

  Aucun `Dockerfile` n'a été trouvé dans le dépôt API pour adapter ici une
  recette existante.
- Le dossier de stockage est `var/uploads/cities/` par défaut. Il peut être
  remplacé par `CITY_IMAGE_STORAGE_DIR`; le processus PHP doit pouvoir y écrire.
  Le dossier doit rester en dehors de `public/`.
- En production, confirmer que ce chemin est persistant et couvert par les
  sauvegardes. Si le système de fichiers du déploiement est éphémère, monter un
  volume persistant. Ce point dépend de l'infrastructure de déploiement.

Sans GD ou fonctions de traitement requises, l'upload échoue fermé avec HTTP
503 et aucun fichier brut n'est conservé. Si WebP n'est pas pris en charge par
GD, le service produit un JPEG et aplatit la transparence sur fond blanc.

## Contrats API

### Visibilité et ordre

Les opérations de création/modification de ville acceptent `showOnSite`
(booléen) et `siteDisplayOrder` (entier supérieur ou égal à 0, ou `null`). `isActive` conserve
son sens global et ne modifie jamais `showOnSite`.

`GET /api/admin/cities?showOnSite=true|false` filtre la liste administrative.
La réponse de lecture admin inclut `showOnSite`, `siteDisplayOrder`,
`hasImage` et `imagePreviewUrl`; elle n'expose jamais `imagePath`.

`PATCH /api/admin/cities/site-visibility` attend un tableau JSON brut :

```json
[
  {"id": 12, "showOnSite": true, "siteDisplayOrder": 0},
  {"id": 18, "showOnSite": false, "siteDisplayOrder": null}
]
```

Maximum 100 éléments; chaque entrée exige un `id` entier positif, un booléen
`showOnSite` et un `siteDisplayOrder` entier supérieur ou égal à 0, ou `null`. Les doublons,
identifiants inconnus et valeurs invalides renvoient HTTP 422 avec des erreurs
indexées par élément. Le lot est appliqué dans une transaction tout-ou-rien.

### Images

`POST /api/admin/cities/{id}/image` reçoit `multipart/form-data`, champ `image`.
Les formats entrants sont JPEG, PNG et WebP; taille maximale 5 Mo, dimensions
minimales 800 × 500 et maximales 6000 × 6000. L'image est ré-encodée,
ramenée à 1600 px de largeur maximum et enregistrée en WebP
(JPEG si WebP est indisponible). Succès HTTP 200 :

```json
{
  "success": true,
  "data": {
    "id": 12,
    "hasImage": true,
    "imagePreviewUrl": "/api/public/cities/12/image?v=1793013016.123456"
  }
}
```

La valeur `data` inclut également les autres champs habituels de lecture admin.
Les erreurs de validation sont HTTP 422 avec `errors.image`; dépassement de
taille HTTP 413; indisponibilité du traitement HTTP 503. Aucun message
d'exception interne n'est retourné.

`DELETE /api/admin/cities/{id}/image` supprime le fichier privé et retourne la
ville normalisée avec `hasImage: false`.

`GET /api/public/cities` ne renvoie que les villes avec `isActive = true` et
`showOnSite = true`, triées par `siteDisplayOrder` (valeurs nulles en dernier),
nom puis identifiant. Son DTO est limité à :

```json
{
  "id": 12,
  "name": "Brazzaville",
  "code": "BZV",
  "country": "Congo",
  "imageUrl": "/api/public/cities/12/image?v=1793013016.123456"
}
```

`imageUrl` vaut `null` sans image. `showOnSite`, `siteDisplayOrder` et le chemin
interne ne sont jamais exposés publiquement.

`GET /api/public/cities/{id}/image` ne sert l'image que si la ville est active,
visible sur le site et possède une image. Sinon, il renvoie un 404 générique.
La réponse est protégée par `X-Content-Type-Options: nosniff`, possède un ETag
et une durée de cache publique de 86400 secondes.

Les routes d'administration exigent le rôle MODERATION (ou super
administrateur). Le journal d'audit enregistre les modifications de visibilité,
d'ordre et les téléversements, remplacements et suppressions d'image.
