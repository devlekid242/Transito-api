# API publique

`CORS_ALLOW_ORIGIN` contient une expression régulière ancrée qui énumère les
origines exactes autorisées (schéma, hôte et port). La valeur par défaut ne
correspond qu'aux origines locales de développement; configurer explicitement
les domaines de confiance dans l'environnement de déploiement.
Les requêtes same-origin ne dépendent pas de CORS. Les routes publiques du site
n'acceptent que GET/POST (et OPTIONS pour le preflight) et les headers
`Accept`, `Content-Type` et `If-None-Match`; `ETag` peut être lu par le navigateur.

## Endpoints publics du site

| Endpoint | Contrat principal | Limitation de débit | Cache HTTP |
|---|---|---|---|
| `GET /api/faqs` | Query optionnelle `audience` (`TRAVELER`, `AGENCY`, `ALL`), `category`, `search`, `limit` (1–100, défaut 50), `offset` (défaut 0). `TRAVELER` et `AGENCY` incluent aussi les FAQ `ALL`; `ALL` filtre les FAQ communes. Réponse `{data: [{id, question, answer, category, audience, orderPriority}], limit, offset, count}`; seules les FAQ actives sont renvoyées, triées par audience, catégorie, priorité et id. Audience invalide: 422 par champ. | Aucune limite applicative dédiée constatée. | `Cache-Control: public, max-age=60` et ETag; 304 possible si `If-None-Match` correspond. |
| `GET /api/public/cities` | Query `limit` (1–100, défaut 100), `offset` (défaut 0). Réponse `{data: [{id, name, code, country, imageUrl}], pagination: {limit, offset, total}}`; seules les villes actives et activées pour le site (`showOnSite`) sont renvoyées. Tri par `siteDisplayOrder ASC` (valeurs nulles en dernier), puis `id ASC`. `imageUrl` est nullable. 304 possible si `If-None-Match` correspond. | Aucune limite applicative dédiée constatée. | `Cache-Control: public, max-age=300` et ETag. |
| `POST /api/public/contact` | JSON `{name, email, subject, message, website?}`. 201 `{success:true}`; 202 honeypot; 413 payload trop grand; 422 erreurs par champ; 429 limite dépassée; 500 générique. | 5 requêtes par IP / 15 minutes par défaut; réglable avec `CONTACT_MESSAGE_IP_LIMIT`. | Pas de politique explicite; réponse de mutation non destinée au cache partagé. |
| `POST /api/public/enrollment` | JSON `{agencyName, legalRepresentative, email, phone, city, fleetSize, routesPlanned, description, website?}`. 201 `{success:true}`; 202 honeypot; 413 payload trop grand; 422 erreurs par champ; 429; doublon PENDING renvoyé avec la même réponse 201. | 3 requêtes par IP / heure par défaut; réglable avec `ENROLLMENT_IP_LIMIT`. | Pas de politique explicite; réponse de mutation non destinée au cache partagé. |
| `GET /api/public/enrollment/status/{reference}` | Réponse 200 `{status, updatedAt}` ou 404 générique. La référence n'est pas un jeton secret non énumérable. | Aucune limite applicative dédiée constatée. | Aucun en-tête de cache explicite constaté. |
| `POST /api/public/enrollment/{applicationId}/documents` | Form-data multipart de fichiers et métadonnées associées; réponse de succès inclut `applicationId`, `documentsCount` et les métadonnées des fichiers; candidature absente: 404, non-PENDING: 400. | Aucune limite applicative dédiée constatée. | Pas de politique explicite; réponse de mutation non destinée au cache partagé. |
| `GET /api/public/enrollment/document-types` | Réponse `{success, data: [{value, label, required}], requiredTypes}`. | Aucune limite applicative dédiée constatée. | Aucun en-tête de cache explicite constaté. |
| `GET /api/public/enrollment/requirements` | Réponse `{success, data: {title, description, requirements, process, contact}}`. Le contenu est actuellement défini dans le contrôleur. | Aucune limite applicative dédiée constatée. | Aucun en-tête de cache explicite constaté. |
| `GET /api/public/payment-config` | Réponse `{success:true, data:{serviceFee, gatewayRateBps, momoOperators:[{id, name}]}}`. Ces valeurs alimentent le calcul client XAF entier; les montants ne sont pas recalculés côté client lors du paiement. Paramètres manquants/invalides: erreur explicite. | Aucune limite applicative dédiée constatée. | `Cache-Control: public, max-age=60`. |

## Autres routes `PUBLIC_ACCESS`

| Endpoint(s) | Contrat / protection |
|---|---|
| `POST /api/login_check`, `POST /api/auth/login` | Authentification par identifiant téléphone/e-mail et mot de passe; succès avec JWT. Aucun rate limiter applicatif observé sur ces routes. |
| `POST /api/auth/register` | Création d'un compte client avec `fullName`, `phoneNumber`, `password` et champs de profil optionnels; succès 201 avec JWT et données du compte. |
| `POST /api/auth/request-otp` | Requête `{phoneNumber}`; succès avec `message`, `expiresIn`, `isNewUser`; 429 si limité. Limites configurables par téléphone et IP (5/heure et 20/heure par défaut), plus 10/jour par téléphone et un délai de 45 secondes entre demandes actives. |
| `POST /api/auth/verify-otp` | Requête `{phoneNumber, code}`; crée une session JWT pour un compte existant ou renvoie un `registrationToken` si le profil doit être complété; 429 après cinq essais sur un challenge. |
| `POST /api/auth/complete-profile` | Requête `{registrationToken, fullName}`; succès avec JWT et tokens de renouvellement, 400 si le jeton d'inscription est absent/expiré/invalide. |
| `POST /api/auth/refresh` | Requête `{refresh_token}`; succès avec un nouveau JWT et refresh token rotatif, 400/401 si absent/invalide. |
| `GET|HEAD /api` et `/api/docs[.{format}]` | Point d'entrée et documentation API Platform; aucun rate limit ou cache explicite constaté. |
| `GET|HEAD /api/contexts/{shortName}[.jsonld]` | Contextes JSON-LD API Platform; aucun rate limit ou cache explicite constaté. |

`POST /api/pusher/auth` n'est pas une route anonyme : elle exige un utilisateur
authentifié et vérifie l'accès au canal. Les routes `request-reset` et
`verify-reset` existent mais restent protégées par la règle générale
`IS_AUTHENTICATED_FULLY`; elles ne sont pas listées comme endpoints publics.

## Vérification des règles d'accès

Les exceptions `PUBLIC_ACCESS` de `security.yaml` sont limitées aux méthodes et
chemins enregistrés dans le routeur. La route inexistante
`GET /api/public/site-config` a été retirée. L'exception de profil a été
alignée sur le chemin réel `/api/auth/complete-profile`. La liste publique des
villes est exclusivement `GET /api/public/cities`. La collection API Platform
`GET /api/cities` et les lectures d'élément `GET /api/cities/{id}` restent
protégées par la règle finale `IS_AUTHENTICATED_FULLY`.
