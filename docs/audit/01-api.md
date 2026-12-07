# Audit API, finance et préparation PawaPay

**Projet :** Transito — réservation interurbaine, Congo-Brazzaville  
**Périmètre :** backend Symfony `Transito-api`  
**Date :** 7 décembre 2026  
**Mode :** audit statique en lecture seule. Aucun code ni configuration applicative n’a été modifié. Ce document est le seul livrable créé.

## Synthèse exécutive

Le backend dispose déjà d’un ledger de wallet, de transitions d’état, de verrous pessimistes sur plusieurs écritures, d’identifiants UUIDv4 et de polling des statuts MTN/Airtel. Ce socle est utile, mais il n’est **pas prêt pour PawaPay ni pour des montants XAF entiers**.

Les risques prioritaires sont :

1. **Règle de prix incompatible** : la configuration utilise 350 FCFA de frais plateforme par défaut et une surcharge opérateur configurable (3 % par défaut, appliquée au montant de base). Elle ne calcule pas `ceil((billet + 500) / 0,96)`.
2. **Répartition comptable erronée** : `BookingController` calcule le frais d’encaissement, mais ne le stocke pas dans `Reservation.momoFeeAmount`. Le règlement relit alors zéro frais MoMo et crédite à l’agence une part de frais encaissée auprès du client; la ligne de rapprochement MoMo n’est pas créée.
3. **Fuite multi-agence potentielle** : la collection API Platform standard des retraits autorise `ROLE_PARTNER` sans filtre d’agence; le groupe partagé `withdrawal:read` expose les montants et des données de demandeur/traitement.
4. **Webhook non appelable par le fournisseur dans la configuration actuelle** : `/api/payments/webhook` tombe sous le firewall JWT et n’a pas d’accès public dédié. Son HMAC est vérifié ensuite, mais le contrôle d’accès bloque d’abord un appel sans JWT.
5. **XAF traité en décimales/flottants** : les colonnes d’argent sont `DECIMAL(...,2)`, de nombreux calculs et contrats utilisent deux décimales, et certaines frontières convertissent les montants en `float`. Airtel transmet également le montant sous forme de float JSON.
6. **Privilèges partenaire à resserrer** : plusieurs routes exigent seulement un utilisateur authentifié et une relation `Agent`; elles ne vérifient ni le statut actif de l’agent ni son rôle `admin_agence`.

Les lignes citées ci-dessous sont celles du code examiné. Le routage est inventorié depuis les attributs Symfony et métadonnées API Platform; l’exécution de `debug:router` n’a pas abouti pendant cet audit.

## 1. Cartographie

### Entités et relations utiles au parcours financier

| Domaine | Entités et relations principales |
|---|---|
| Agences et voyages | `Agency` possède plusieurs `Trip` et un `Wallet`; `Trip` appartient à une agence et à un bus, et porte plusieurs réservations. Un `Agent` relie un `User` à une `Agency`. [Agency.php](../../src/Entity/Agency.php#L158), [Trip.php](../../src/Entity/Trip.php#L90), [Agent.php](../../src/Entity/Agent.php#L23) |
| Réservation et billet | `Reservation` relie `User` et `Trip`, porte le total, l’état de paiement et l’échéance, et possède les `Ticket`. Les tickets portent le montant de règlement agence par billet. [Reservation.php](../../src/Entity/Reservation.php#L57), [Ticket.php](../../src/Entity/Ticket.php#L67) |
| Paiement | `PaymentLog` relie un paiement à une réservation et à un utilisateur. `PaymentIntent` trace séparément les paiements d’ajustement/report. `PayoutTransaction` trace les décaissements de remboursement ou de retrait. [PaymentLog.php](../../src/Entity/PaymentLog.php#L73), [PaymentIntent.php](../../src/Entity/PaymentIntent.php#L24), [PayoutTransaction.php](../../src/Entity/PayoutTransaction.php#L38) |
| Wallet et ledger | `Wallet` appartient à une agence (ou est de type plateforme). Chaque `WalletTransaction` référence un wallet et peut référencer une réservation, un retrait et l’admin auteur. Les écritures gardent des snapshots disponible/bloqué/réservé. [Wallet.php](../../src/Entity/Wallet.php#L40), [WalletTransaction.php](../../src/Entity/WalletTransaction.php#L83) |
| Retraits et remboursements | `WithdrawalRequest` appartient à une agence et conserve demandeur, admin de traitement, montant et statut. `RefundRequest` conserve la réservation/agence, la demande, le paiement source et le traitement. Les décaissements ont leur propre `PayoutTransaction`. [WithdrawalRequest.php](../../src/Entity/WithdrawalRequest.php#L83), [PayoutTransaction.php](../../src/Entity/PayoutTransaction.php#L38) |
| Rôles | `User` porte les rôles Symfony et les relations optionnelles `Admin`/`Agent`; les sous-rôles agent sont dérivés de `Agent.agentRole`. [User.php](../../src/Entity/User.php#L299), [Admin.php](../../src/Entity/Admin.php#L32), [Agent.php](../../src/Entity/Agent.php#L35) |

`Reservation`, `PaymentLog`, `WithdrawalRequest`, `PaymentIntent` et `PayoutTransaction` n’ont pas de champ devise par opération. La devise XAF est implicite ou provient de la configuration du gateway.

### Contrôleurs, routes et services

Les routes sont chargées depuis les attributs des contrôleurs et depuis API Platform sous le préfixe `/api`. [routes.yaml](../../config/routes.yaml#L1), [api_platform.yaml](../../config/routes/api_platform.yaml#L1)

| Parcours | Routes/contrôleurs à connaître | Services et ressources associés |
|---|---|---|
| Création et cycle réservation | `POST /api/bookings`, consultations `/api/bookings/*`, `POST /api/agency/reservations`; `BookingController` | `DomainStateTransitionService`, `WalletService`, `RescheduleService`, `RescheduleQuoteService` |
| Initiation et statut paiement | opérations API Platform de `PaymentLog` : `/api/payments/methods`, `/api/payments/initiate`, `/api/payments/confirm`, `/api/payments/history`, `/api/payments/{id}`, `/api/payments/transaction/{transactionId}` | `PaymentController`, `PaymentSettlementService`, `MobileMoneyGatewayFactory` |
| Webhook paiement | `POST /api/payments/webhook` | `PaymentController::webhook`, `PaymentSettlementService` |
| Finance partenaire | `/api/statistics`, `/api/revenue`, `/api/partner/transactions/stats`, `/api/partner/analytics[/*]`, opérations de retraits `/api/partner/withdrawals[/{id}]` | `PartnerFinanceController`, `PartnerAnalyticsController`, `WalletService` |
| Opérations agence/agent | `/api/partner/context`, `/dashboard`, `/agents[/{id}]`; `/api/agent/dashboard`, `/trips`, `/trips/{id}/manifest`, `/boarding/history`, `/notifications`, `/profile`; `/api/agency/recent-bookings` et `/api/agency/reservations` | `PartnerOperationsController`, `AgentOperationsController`, `BookingController`, `TripController`, `TicketController` |
| Admin financier | `/api/admin/withdrawals/*`, contrôleurs admin de refunds, wallets, finance et reservations | `AdminWithdrawalController`, `AdminRefundController`, `AdminWalletController`, `AdminFinancialController`, `PayoutService` |
| Fournisseurs | `MTN_MOMO` et `AIRTEL_MONEY` dans le code des gateways; sélection par code opérateur | `MobileMoneyGatewayInterface`, `MtnMomoGateway`, `AirtelMoneyGateway`, `MobileMoneyGatewayFactory`, `MomoFeeService` |

Autres familles de routes : authentification/profil/client (`AuthController`, `UserController`, `ClientController`, `DeviceController`); catalogue et gestion des ressources de transport (`TripController`, `BusController`, `AgencyController`, `AgencyPointController`, `CityController`, `TicketController`); notifications, support et contenu public (`NotificationController`, `SupportController`, `FaqController`, `EnrollmentController`, `PublicSiteContentController`, `PublicContactMessageController`, `PublicCityImageController`, `PublicPaymentConfigController`). Les contrôleurs admin couvrent aussi agences, utilisateurs, trajets, réservations, settings, auth, notifications et refunds (`src/Controller/Admin/`).

Le seul voter trouvé sous `src/Security/` est `AdminRoleVoter`; les contrôles d’appartenance agence sont surtout codés directement dans les contrôleurs. Aucun voter agence/agent dédié n’a été identifié. Les services transverses notables comprennent `FinancialReconciliationService`, `FinancialWorkflowAuditService`, `AuditLogger`, `TripCancellationService`, `LatePaymentRefundService` et `JobReportRecorder`.

Commandes financières présentes : `transito:bookings:expire-pending`, `transito:momo:poll-payments`, polling des décaissements, rapprochement des wallets, inspection du ledger, audit des workflows financiers, finalisation des no-shows et synchronisation du cycle des trajets. Les commandes existent dans `src/Command`; aucun ordonnanceur/cron d’exécution n’a été trouvé dans le dépôt. La présence d’un scheduler externe en production reste à confirmer. [ExpirePendingReservationsCommand.php](../../src/Command/ExpirePendingReservationsCommand.php#L20), [PollMobileMoneyPaymentsCommand.php](../../src/Command/PollMobileMoneyPaymentsCommand.php#L17), [services.yaml](../../config/services.yaml#L11)

## 2. Finance — priorité

### Calcul du montant client

Dans `BookingController::create`, le prix est recalculé côté serveur à partir du prix du voyage et du nombre de sièges :

```text
S = prix_trajet × nombre_de_passagers
B = S + frais_plateforme
F_momo = trunc_2(B × taux_collection / 100)
total_actuel = B + F_momo
```

Le calcul et l’addition utilisent BCMath, mais le taux opérateur est un `float` et `bcdiv(..., 2)` tronque à deux décimales. Le frais plateforme est appliqué une fois par réservation, quel que soit le nombre de passagers. [BookingController.php](../../src/Controller/BookingController.php#L195), [MomoFeeService.php](../../src/Service/MomoFeeService.php#L72)

**Cible demandée :**

```text
total_cible = ceil((prix_billet + 500) / 0,96)
frais_passerelle = total_cible - prix_billet - 500
```

L’existant n’est pas équivalent : les taux par défaut sont de 3 % du montant de base, tandis que la formule cible grossit le montant pour que le coût représente 4 % du montant total.

| Exemple, un billet à 10 000 F | Total |
|---|---:|
| Cible : `ceil((10 000 + 500) / 0,96)` | **10 938 F** |
| Existant avec frais service configuré à 500 F et taux collection 3 % | 10 815,00 F |
| Existant avec la valeur par défaut actuellement déclarée de 350 F et taux 3 % | 10 660,50 F |

La configuration par défaut de `AdminSystemSettingsController` indique `platformFee = 350`, pas 500. `WalletService::PLATFORM_FEE = 500` est uniquement le fallback en cas d’indisponibilité/exception de lecture des paramètres; ce n’est donc pas la valeur par défaut normale. [AdminSystemSettingsController.php](../../src/Controller/Admin/AdminSystemSettingsController.php#L120), [WalletService.php](../../src/Service/WalletService.php#L35)

Autres conséquences :

- `Reservation.momoFeeAmount` est nullable et reste non renseigné dans la création de réservation : aucun `setMomoFeeAmount()` dans le flux `BookingController::create`. [Reservation.php](../../src/Entity/Reservation.php#L75), [BookingController.php](../../src/Controller/BookingController.php#L195)
- `WalletService::computeReservationNetAmount()` calcule le net agence comme `totalAmount - fraisPlateforme - momoFeeAmount`. Si `momoFeeAmount` est nul, il soustrait zéro. Avec un frais MoMo inclus dans le total, l’agence reçoit donc ce montant comme revenu, au lieu de le sortir de sa part; la ligne de rapprochement `MOMO_COLLECTION_FEE` n’est pas créée non plus. [WalletService.php](../../src/Service/WalletService.php#L90), [WalletService.php](../../src/Service/WalletService.php#L267)
- Le frais plateforme effectivement soustrait au paiement est lu au moment du règlement, alors que le montant client a été fixé à la création. Le changement de `platformFee` entre ces deux événements peut donc modifier l’allocation comptable d’une réservation déjà tarifée. [WalletService.php](../../src/Service/WalletService.php#L55), [WalletService.php](../../src/Service/WalletService.php#L278)
- `RefundRequest::getNetAmount()` reste un chemin de calcul en `float`, avec constante plateforme de 500 F et frais MoMo persisté facultatif. Tout parcours utilisant ce fallback peut diverger du ledger et des paramètres effectifs. [RefundRequest.php](../../src/Entity/RefundRequest.php#L335)

### Types et précision monétaires

Les montants des réservations, paiements, retraits, décaissements, transactions wallet et soldes sont stockés principalement en `DECIMAL(p,2)` et exposés comme chaînes PHP. C’est préférable au stockage binaire `float`, mais ce n’est **pas** le modèle attendu pour XAF sans décimales : le schéma accepte des fractions de franc. Par exemple : [Reservation.php](../../src/Entity/Reservation.php#L69), [PaymentLog.php](../../src/Entity/PaymentLog.php#L99), [Wallet.php](../../src/Entity/Wallet.php#L50), [WalletTransaction.php](../../src/Entity/WalletTransaction.php#L96), [WithdrawalRequest.php](../../src/Entity/WithdrawalRequest.php#L101), [PayoutTransaction.php](../../src/Entity/PayoutTransaction.php#L71).

Conversions et calculs à éliminer/normaliser avant PawaPay :

- `PartnerFinanceController::createWithdrawal()` convertit le montant de la requête et les soldes en `float`, et `getPendingRefundAmount()` retourne aussi un `float`. [PartnerFinanceController.php](../../src/Controller/Partner/PartnerFinanceController.php#L640)
- Plusieurs réponses financières sérialisent en `float` (`round((float)...)`, agrégats/revenus). `BookingController` expose également certains totaux convertis en float. [PartnerFinanceController.php](../../src/Controller/Partner/PartnerFinanceController.php#L441), [BookingController.php](../../src/Controller/BookingController.php#L1225)
- `WalletService` accepte des montants `float` pour les ajustements manuels et retourne des soldes en float dans certains helpers. [WalletService.php](../../src/Service/WalletService.php#L946)
- Le gateway Airtel convertit le montant chaîne en float pour la requête JSON. [AirtelMoneyGateway.php](../../src/Service/MobileMoney/AirtelMoneyGateway.php#L65)
- `MomoFeeService` et les paramètres admin stockent/normalisent les taux comme `float`. Ce sont des taux et non les montants nominaux, mais le résultat devra être quantifié en entier XAF selon une règle d’arrondi explicite.

**Attendu cible :** montant monétaire entier XAF (validation stricte, stockage et DTO adaptés, sérialisation sans décimales); taux représentés en décimaux textuels ou en points de base; calculs en entiers/BCMath sans conversion des montants en float; arrondi supérieur appliqué une seule fois à l’endroit défini par le métier. Ajouter une devise explicite au paiement/à la tentative éviterait d’interpréter des historiques sans unité.

### Commission et frais

- `Agency.commissionRate` (défaut 10 %) et `Agent.commissionRate` (défaut 0 %) sont stockés en `DECIMAL(5,2)`. [Agency.php](../../src/Entity/Agency.php#L128), [Agent.php](../../src/Entity/Agent.php#L47)
- La recherche d’usage montre la commission d’agence dans un calcul de reporting admin, et le taux agent dans les opérations de gestion d’agents; aucun mouvement de ledger ou règlement d’une commission agent n’a été identifié. [AdminTripController.php](../../src/Controller/Admin/AdminTripController.php#L482), [PartnerOperationsController.php](../../src/Controller/Partner/PartnerOperationsController.php#L156)
- Les frais plateforme et taux d’opérateur vivent dans `SystemSetting.data`; les montants calculés sont enregistrés via `WalletTransaction`.
- `MomoFeeService::DEFAULT_RATE` vaut 3 % si le taux d’un opérateur manque; cette valeur de secours permet de continuer le paiement sans signaler une configuration incomplète. [MomoFeeService.php](../../src/Service/MomoFeeService.php#L28)

### Wallet, ledger, atomicité et idempotence

Le ledger `WalletTransaction` distingue les sources et snapshots des trois poches :

- Paiement confirmé : montant net versé au **bloqué** agence; commission plateforme versée au disponible plateforme. [WalletService.php](../../src/Service/WalletService.php#L267)
- Embarquement : transfert du bloqué agence vers disponible et cumul des gains; répartition du net par ticket, avec reliquat attribué au dernier billet.
- No-show : retrait du bloqué agence et crédit plateforme.
- Remboursement : débit du net agence, d’abord sur le bloqué, puis sur le disponible selon le solde/la politique forcée. [WalletService.php](../../src/Service/WalletService.php#L582)
- Retrait : création réserve le montant en le déplaçant de disponible vers réservé; rejet le rend au disponible; approbation enlève le réservé et augmente `totalWithdrawn`. [WalletService.php](../../src/Service/WalletService.php#L793)

**Contrôles existants :** règlement de paiement dans une transaction DB, verrou pessimiste du journal et de la réservation; verrou de wallet sur plusieurs écritures; tentative de retrait et ledger dans une transaction; retrait admin verrouillé/revérifié; états et écritures audités. [PaymentSettlementService.php](../../src/Service/PaymentSettlementService.php#L27), [PartnerFinanceController.php](../../src/Controller/Partner/PartnerFinanceController.php#L675), [AdminWithdrawalController.php](../../src/Controller/Admin/AdminWithdrawalController.php#L197)

**Limites :**

- plusieurs contrôles d’idempotence du ledger sont des `findOneBy` applicatifs, et non des contraintes uniques de base de données pour chaque `(source, réservation, ticket/retrait)`. Leur robustesse dépend donc des verrous et du fait que tous les chemins d’écriture les prennent.
- le polling de payout met à jour une tentative puis facture le frais de décaissement sans clé de déduplication liée à cette tentative dans le ledger; des workers concurrents pourraient enregistrer le même coût plus d’une fois. [PayoutService.php](../../src/Service/PayoutService.php#L330), [WalletService.php](../../src/Service/WalletService.php#L388)
- le blocage de wallet n’est pas visiblement appliqué comme garde commune à toutes les mutations financières.

### Retraits : cycle et traçabilité

1. L’agent crée une demande avec une clé d’idempotence optionnelle; le wallet agence est ensuite verrouillé et le montant est réservé dans une transaction. La clé de retrait est unique en base si elle est renseignée. [PartnerFinanceController.php](../../src/Controller/Partner/PartnerFinanceController.php#L630), [WithdrawalRequest.php](../../src/Entity/WithdrawalRequest.php#L101)
2. `AdminWithdrawalController::approve()` verrouille et revalide le statut; le contrôle de solvabilité compare les fonds et refunds en attente. `forcePay` peut contourner le contrôle.
3. `completeWithdrawal()` débite le réservé et incrémente `totalWithdrawn`; le mouvement garde lien au retrait. `reject()` libère les fonds et conserve une note/admin/date.
4. L’approbation est commise avant l’appel de payout mobile money. Un rejet explicite ou statut final en échec ne rétablit pas automatiquement le wallet; la demande est déjà approuvée/comptabilisée. Le retry explicite n’existe que pour un refund normal, pas pour un retrait. [AdminWithdrawalController.php](../../src/Controller/Admin/AdminWithdrawalController.php#L197), [PayoutService.php](../../src/Service/PayoutService.php#L243)
5. Le payout agence dépend de `Agency.payoutMsisdn`; le code ne déclenche l’envoi que si un numéro est présent. Les méthodes opérateur admises ici sont `MTN_MOMO` et `AIRTEL_MONEY`. [AdminWithdrawalController.php](../../src/Controller/Admin/AdminWithdrawalController.php#L241)

La traçabilité interne est bonne (demandeur, administrateur, notes, ledger, `PayoutTransaction`, référence fournisseur, réponse brute et polling), mais le traitement reste à réconcilier manuellement en cas d’échec/ambiguïté. Un payout `PENDING` ou erreur réseau conserve la demande et son débit; il ne faut pas la présenter comme un paiement définitivement réussi sans statut fournisseur.

### Expiration du billet / réservation

- Le TTL est lu de `PAYMENT_RESERVATION_TTL_MINUTES`, sans valeur 15 imposée dans le code; `BookingController` applique `max(1, TTL)`. Le dépôt ne fixe pas ici la valeur effective d’environnement. [BookingController.php](../../src/Controller/BookingController.php#L55), [BookingController.php](../../src/Controller/BookingController.php#L230)
- La commande d’expiration tente d’abord une dernière vérification opérateur. Si le paiement reste indéterminé ou si les contrôles atteignent leur limite, elle marque l’incertitude, fait expirer l’état de paiement, annule les tickets en attente, supprime leur QR et libère les sièges. **Elle ne supprime pas** la réservation ni le journal de paiement : l’historique est conservé. [ExpirePendingReservationsCommand.php](../../src/Command/ExpirePendingReservationsCommand.php#L41), [ExpirePendingReservationsCommand.php](../../src/Command/ExpirePendingReservationsCommand.php#L201)
- L’occupation des sièges ignore aussi une réservation en attente dont l’échéance est dépassée; cette protection de capacité ne remplace pas l’exécution périodique de la commande.
- Aucun cron/scheduler exécutable n’a été repéré dans le dépôt. Confirmer l’orchestration en production et sa fréquence : sans elle, le changement de statut, la notification et la libération persistée des billets peuvent tarder.

## 3. Données financières exposées aux partenaires et agents

Tous les endpoints Symfony sous `/api` nécessitent en principe un utilisateur authentifié, sauf règles publiques listées avant la règle générale. Cela ne constitue pas un contrôle de rôle métier. Les champs ci-dessous proviennent des payloads personnalisés et groupes de sérialisation.

| Endpoint | Données financières exposées | Filtrage agence / observation |
|---|---|---|
| `GET /api/statistics` | `revenue` brut (total client), `netRevenue`, `platformFees`, `momoFees`; soldes `available`, `blocked`, `reserved`, `pending`, `total`, `totalEarned`, `totalWithdrawn`, `atRisk`; montants `recentTransactions[].amount`, `withdrawals[].amount`, `chartData`. | Requêtes et wallet scoppés à l’agence résolue via l’agent. Aucun contrôle du statut actif ou du rôle de l’agent dans `getAgencyForUser()`. [PartnerFinanceController.php](../../src/Controller/Partner/PartnerFinanceController.php#L49) |
| `GET /api/partner/analytics` | ventes nettes de frais plateforme, refunds, no-show, retraits, crédits/débits du ledger; soldes agence. | Filtré par agence du compte. Pas de garde de rôle/état actif dans le helper agence. [PartnerAnalyticsController.php](../../src/Controller/Partner/PartnerAnalyticsController.php#L27) |
| `GET /api/partner/analytics/routes` | `revenue` net par itinéraire. | Filtre `Trip.agency` présent. |
| `GET /api/partner/dashboard` | `wallet.available`, `wallet.blocked`, `wallet.reserved`. | Wallet résolu pour l’agence de l’agent; helper ne vérifie pas l’état actif. [PartnerOperationsController.php](../../src/Controller/Partner/PartnerOperationsController.php#L54) |
| `GET /api/partner/transactions/stats` | total de `PaymentLog.amount` par statut (montant brut client, converti en float). | Jointure voyage/agence appliquée. |
| `GET /api/revenue` | série et `totalRevenue` d’écritures `RESERVATION_PAYMENT` du ledger (crédit net agence), convertis en float. | Filtré sur le wallet de l’agence. |
| `GET /api/public/payment-config` | `platformFee` et `momoOperators[].collectionFeeRate`, avec les identifiants/noms des opérateurs actifs. | Endpoint explicitement public; le taux de décaissement est omis. Les valeurs sont des floats. [PublicPaymentConfigController.php](../../src/Controller/PublicPaymentConfigController.php#L20) |
| `GET /api/agency/recent-bookings` | `price` = total de réservation payé/à payer, avec `paymentStatus` et `paymentMethod`; pas de ventilation du frais service/passerelle. | Filtre sur l’agence de l’agent, mais sans contrôle de statut actif/rôle. |
| `GET /api/agency/reservations` | `totalPrice` (float) = `Reservation.totalAmount`; aucune ventilation service/passerelle dans la réponse. | Filtre `Trip.agency`; pas de contrôle `admin_agence` ou statut actif. |
| `GET /api/agent/trips`, `/api/agent/dashboard` | `price` du trajet (tarif affiché). | `currentAgent()` exige un agent actif; les trajets sont filtrés à son agence. |
| `GET /api/agent/trips/{id}/manifest`, `/api/agent/boarding/history` | `Ticket.settlementAmount` (montant net à l’agence par ticket); manifeste/historique exposent aussi les coordonnées passager. | Vérification de l’agence du trajet et agent actif. |
| `GET /api/partner/withdrawals`, `GET /api/partner/withdrawals/{id}` | `amount`, méthode, statut, notes, note admin et dates. | Le contrôleur custom limite à l’agence et vérifie l’appartenance au détail. Les métadonnées d’opération API Platform demandent aussi `ROLE_PARTNER` ou admin. |
| **Collection API Platform standard de `WithdrawalRequest`** (`GET /api/withdrawal_requests`) | **Montant, méthode, statut, notes/admin note, indicateurs, ainsi que les relations d’agence, demandeur et admin de traitement** via `withdrawal:read`. | **Pas de filtre agence** dans l’opération `GetCollection`; sa sécurité autorise `ROLE_PARTNER` ou `ROLE_ADMIN`. C’est le principal risque de lecture inter-agences. [WithdrawalRequest.php](../../src/Entity/WithdrawalRequest.php#L20), [WithdrawalRequest.php](../../src/Entity/WithdrawalRequest.php#L83) |
| `GET /api/trips/uncoming`, `GET /api/trips/{id}` | prix du trajet, agence et données opérationnelles. | Requêtes globales sans filtre agence; prix de vente public, pas de solde ni frais privés. Pour `/api/trips` le contrôleur filtre à l’agence quand un agent est lié. [TripController.php](../../src/Controller/TripController.php#L54), [TripController.php](../../src/Controller/TripController.php#L169), [TripController.php](../../src/Controller/TripController.php#L189) |
| `GET /api/transaction-types`, `/api/payment-methods`, `/api/reports*`, `/api/partner/context`, `/api/partner/agents*`, routes support agent/partenaire | Pas de montant de réservation ou solde dans les payloads observés; la fiche agent expose son taux `commissionRate`. | Certaines listes sont filtrées par agence; vérification de rôle et agent actif inégale. |

### Groupes de sérialisation partagés

`withdrawal:read` est le même groupe pour les opérations admin et partenaire. Il inclut les relations `agency`, `requestedBy`, `processedByAdmin`, ainsi que les montants, notes et indicateurs; au minimum, les références de relations et les montants sont donc communs aux réponses concernées. L’opération standard `GetCollection` est plus risquée que les endpoints custom qui filtrent l’agence. [WithdrawalRequest.php](../../src/Entity/WithdrawalRequest.php#L20), [WithdrawalRequest.php](../../src/Entity/WithdrawalRequest.php#L83)

À l’inverse, les opérations API Platform de `Wallet` et `WalletTransaction` sont limitées à `ROLE_ADMIN`; leurs groupes incluent les soldes, frais, snapshots et relations. `PaymentLog` standard est également admin-only; ses opérations custom ne se normalisent pas via ce groupe. [Wallet.php](../../src/Entity/Wallet.php#L21), [WalletTransaction.php](../../src/Entity/WalletTransaction.php#L20), [PaymentLog.php](../../src/Entity/PaymentLog.php#L20)

## 4. Préparation PawaPay

### Couplage provider

Il existe déjà `MobileMoneyGatewayInterface` séparant encaissement, statut, décaissement et statut de décaissement; la factory sélectionne un gateway par code. C’est une abstraction réutilisable en partie. Toutefois, les implémentations et configuration sont MTN/Airtel spécifiques, et aucun gateway, code opérateur, payload, statut, callback ou configuration PawaPay n’a été trouvé. [MobileMoneyGatewayInterface.php](../../src/Service/MobileMoney/MobileMoneyGatewayInterface.php#L18), [MobileMoneyGatewayFactory.php](../../src/Service/MobileMoney/MobileMoneyGatewayFactory.php#L15), [mobile_money.yaml](../../config/packages/mobile_money.yaml#L1)

Le code PawaPay devra notamment traduire les codes de cible demandés (`MTN_MOMO_COG`, `AIRTEL_COG`), XAF et l’absence de décimales. Il ne faut pas faire passer ces codes par les identifiants historiques sans mapping explicite.

### Références et tentatives

- Pour un paiement initial, `PaymentController::initiate` génère un UUIDv4, l’associe au `PaymentLog`, fait `persist/flush/commit`, **puis seulement** appelle `requestToPay`. La référence est ainsi durable avant l’appel réseau. [PaymentController.php](../../src/Controller/PaymentController.php#L176)
- Une réservation ayant déjà un journal `PENDING` réutilise cette tentative; une nouvelle tentative après échec crée un nouveau journal/référence. `Idempotency-Key` est optionnelle, mais unique lorsqu’elle est fournie.
- Les `PaymentIntent` et `PayoutTransaction` génèrent également des UUIDv4 dans leur constructeur. Le payout est persisté avant l’appel provider; les retries refund créent une nouvelle tentative. [PaymentIntent.php](../../src/Entity/PaymentIntent.php#L60), [PayoutTransaction.php](../../src/Entity/PayoutTransaction.php#L90), [PayoutService.php](../../src/Service/PayoutService.php#L220)
- Le champ métier `reference` peut servir de `depositId` PawaPay si son format/contrat le permet; il faut néanmoins séparer clairement identifiant provider, identifiant interne, tentative et clé d’idempotence. Une nouvelle tentative doit toujours avoir son propre identifiant et conserver le lien à la tentative précédente.

### Webhook : signature, firewall, idempotence, traitement

- Le handler accepte un HMAC-SHA256 sur `timestamp.rawBody`, compare via `hash_equals` et refuse un timestamp de plus de cinq minutes. C’est une protection applicative, mais le schéma est actuellement propriétaire (`X-Transito-Signature`, `X-Transito-Timestamp`) et devra correspondre à la méthode réellement utilisée par PawaPay. [PaymentController.php](../../src/Controller/PaymentController.php#L387)
- **Bloquant de livraison** : `security.yaml` n’a pas de firewall webhook séparé ni de règle `PUBLIC_ACCESS` pour `/api/payments/webhook`; la route est couverte par `api: ^/api` avec JWT et le dernier `access_control` exige `IS_AUTHENTICATED_FULLY`. L’authentification par signature du handler ne suffit donc pas à atteindre ce handler depuis l’opérateur. [security.yaml](../../config/packages/security.yaml#L23), [security.yaml](../../config/packages/security.yaml#L46)
- Le webhook traite le payload et le règlement de manière synchrone. `PaymentSettlementService` verrouille, met à jour la réservation, le journal, le ledger et notifications avant la réponse; aucune mise en file Messenger/traitement asynchrone n’a été identifié. [PaymentController.php](../../src/Controller/PaymentController.php#L421), [PaymentSettlementService.php](../../src/Service/PaymentSettlementService.php#L27)
- Les doublons `SUCCESS` sont reconnus après verrouillage du `PaymentLog`; la référence fournisseur est unique en base. Il n’y a pas de table d’événements provider/event ID ni d’idempotence dédiée à un ID de notification. Une erreur métier peut répondre 409; les autres exceptions non gérées peuvent produire un 500 et pousser le fournisseur à retenter.
- Le handler attend un contrat interne `reference`, `providerReference`, `status`, `amount`, `paidAt`; ce n’est pas encore un adaptateur du format webhook PawaPay. [PaymentController.php](../../src/Controller/PaymentController.php#L406)

### Réconciliation, retard, remboursements et erreurs

- La réconciliation de **paiements entrants** existe : endpoint de confirmation qui consulte le statut provider, commande de polling des journaux `PENDING`, dernière vérification avant expiration et fenêtre de polling après expiration. Elle utilise l’API de statut du gateway. [PaymentController.php](../../src/Controller/PaymentController.php#L241), [PollMobileMoneyPaymentsCommand.php](../../src/Command/PollMobileMoneyPaymentsCommand.php#L81)
- Elle ne devient une protection opérationnelle que si les commandes sont effectivement lancées en continu/cron. Aucun planificateur n’a été trouvé dans le dépôt.
- Le règlement détecte un paiement réussi après expiration/annulation et crée une `RefundRequest` `PENDING`, marque le journal `REFUND_PENDING` et notifie l’admin au lieu de réactiver le billet. [PaymentSettlementService.php](../../src/Service/PaymentSettlementService.php#L118)
- Le remboursement d’un paiement tardif n’est pas envoyé automatiquement : l’admin doit enregistrer un remboursement déjà effectué via `LatePaymentRefundService::markAsRefunded`; le payout générique refuse explicitement les remboursements tardifs. Il n’y a donc pas encore de chemin PawaPay automatique de remboursement de paiement tardif. [LatePaymentRefundService.php](../../src/Service/LatePaymentRefundService.php#L25), [PayoutService.php](../../src/Service/PayoutService.php#L86)
- Les erreurs ambiguës d’initiation conservent le paiement `PENDING` au lieu de renvoyer automatiquement une seconde demande. Les commandes interrogent le statut; les payouts anciens déclenchent une alerte. Les rejets explicites classés `FAILED` nécessitent une action/reprise admin. Ces comportements sont prudents pour éviter les doubles débits, mais les retraits en échec n’ont pas de reprise/compensation automatique identifiée. [PaymentController.php](../../src/Controller/PaymentController.php#L204), [PayoutService.php](../../src/Service/PayoutService.php#L263)

## 5. Sécurité, rôles et isolation

- Le firewall API est stateless JWT; les routes publiques sont explicitement listées avant `^/api`. Les routes `/api/admin` exigent `ROLE_ADMIN`; la hiérarchie fait hériter les rôles admin métiers de `ROLE_ADMIN`. [security.yaml](../../config/packages/security.yaml#L11), [security.yaml](../../config/packages/security.yaml#L46)
- `AdminRoleVoter` distingue les rôles super/finance/modération/support, mais cette granularité n’est effective que sur les actions qui appellent explicitement le voter; l’access control général donne l’accès de base aux sous-rôles admin. [AdminRoleVoter.php](../../src/Security/AdminRoleVoter.php#L13)
- Les comptes `admin_agence` reçoivent `ROLE_AGENT` et `ROLE_AGENCY_ADMIN`; les agents de quai reçoivent `ROLE_AGENT`/`ROLE_AGENT_QUAI`. Le rôle `ROLE_PARTNER` est en plus stocké lors d’un chemin de création de compte partenaire. [User.php](../../src/Entity/User.php#L312), [UserController.php](../../src/Controller/UserController.php#L314)
- Des endpoints de finance classique (`/api/statistics`, `/api/revenue`, `/api/agency/reservations`, `/api/agency/recent-bookings`) reposent sur la présence d’un `Agent` et filtrent normalement l’agence, mais ne vérifient pas tous `Agent.status` ni `agentRole`. L’endpoint agent dédié, lui, exige un agent actif. Un compte désactivé avec un JWT encore valable reste donc à risque sur les handlers qui n’effectuent pas eux-mêmes ce contrôle.
- Plusieurs actions de gestion d’agence doivent être testées contre le rôle attendu : `TripController` contrôle l’appartenance à l’agence pour créer/modifier/annuler un trajet, mais ne limite pas ces actions à `admin_agence`; l’accès global aux routes ne demande que l’authentification. [TripController.php](../../src/Controller/TripController.php#L201), [TripController.php](../../src/Controller/TripController.php#L387), [TripController.php](../../src/Controller/TripController.php#L841)
- La collection API Platform `WithdrawalRequest` constitue l’exception notable d’isolation : `ROLE_PARTNER` peut accéder à la collection complète sans filtrage d’agence. Voir le tableau de fuite ci-dessus.
- Les endpoints partenaires qui renvoient des réservations exposent aussi nom, téléphone et parfois email de passager. Leur filtrage agence est présent, mais l’accès devrait être réservé au rôle opérationnel attendu et journalisé.

## 6. Constats classés et correctifs recommandés

### Critique

| ID | Constat et impact | Preuve | Correctif recommandé |
|---|---|---|---|
| C1 | **Prix et répartition incompatibles avec la cible.** Frais service par défaut 350 F; frais opérateur = 3 % du montant de base et ajoutés, au lieu du gross-up `(billet + 500)/0,96` avec plafond à l’entier. Les totaux stockés en contiennent potentiellement des fractions XAF. | [AdminSystemSettingsController.php](../../src/Controller/Admin/AdminSystemSettingsController.php#L120), [BookingController.php](../../src/Controller/BookingController.php#L195), [MomoFeeService.php](../../src/Service/MomoFeeService.php#L101) | Fixer la règle canonique et le périmètre du frais 500 F, calculer le total entier par plafond; versionner/snapshotter les paramètres appliqués à chaque réservation et écrire des tests de frontières XAF. |
| C2 | **Frais MoMo calculé mais non persisté.** Le ledger soustrait `Reservation.momoFeeAmount` (nul) et peut créditer la surcharge opérateur à l’agence; le journal de frais de collecte ne reflète pas le montant réellement facturé. | [BookingController.php](../../src/Controller/BookingController.php#L195), [WalletService.php](../../src/Service/WalletService.php#L90), [WalletService.php](../../src/Service/WalletService.php#L267) | Enregistrer le frais exact et les composantes de prix avant toute initiation; régler et rapprocher exclusivement à partir des snapshots persistés; bloquer le paiement si les composantes ne totalisent pas le montant client. |
| C3 | **Lecture inter-agences des retraits via API Platform.** Collection accessible aux partenaires sans filtre d’agence; groupe de réponse expose montant et identités/notes des demandes. | [WithdrawalRequest.php](../../src/Entity/WithdrawalRequest.php#L20), [WithdrawalRequest.php](../../src/Entity/WithdrawalRequest.php#L83) | Supprimer/désactiver cette collection ou implémenter un provider avec scope d’agence; ajouter tests d’accès croisé entre deux partenaires et réduire le groupe à un DTO spécifique au rôle. |

### Majeur

| ID | Constat et impact | Preuve | Correctif recommandé |
|---|---|---|---|
| M1 | **Le webhook ne passe pas le firewall JWT.** Le fournisseur ne peut pas appeler le endpoint sans JWT, même avec la signature HMAC correcte. | [security.yaml](../../config/packages/security.yaml#L23), [security.yaml](../../config/packages/security.yaml#L46), [PaymentController.php](../../src/Controller/PaymentController.php#L387) | Isoler la route webhook dans une règle publique limitée à cette route; conserver la vérification cryptographique, les fenêtres anti-rejeu et les contrôles de payload. |
| M2 | **Montants incompatibles avec XAF sans décimales.** `DECIMAL(...,2)`, API float et conversion Airtel peuvent accepter/émettre des fractions ou créer des arrondis incohérents. | [Reservation.php](../../src/Entity/Reservation.php#L69), [AirtelMoneyGateway.php](../../src/Service/MobileMoney/AirtelMoneyGateway.php#L65), [PartnerFinanceController.php](../../src/Controller/Partner/PartnerFinanceController.php#L640) | Introduire un type montant XAF entier de bout en bout, valider les entrées, éliminer les casts float, définir la politique de migration des historiques et sérialiser sans décimales. |
| M3 | **Accès financier non borné au rôle/statut dans plusieurs handlers agent.** L’isolation agence existe souvent, mais n’empêche pas un agent de quai ou un compte désactivé (JWT encore valide) d’accéder aux routes finance classiques. | [PartnerFinanceController.php](../../src/Controller/Partner/PartnerFinanceController.php#L40), [PartnerOperationsController.php](../../src/Controller/Partner/PartnerOperationsController.php#L272), [BookingController.php](../../src/Controller/BookingController.php#L1170) | Appliquer une garde commune `Agent actif` et rôle adapté; distinguer `admin_agence`, agent de quai et finance; invalider/faire expirer les sessions des comptes désactivés. |
| M4 | **Aucun ordonnanceur de polling/expiration n’est versionné.** Les commandes existent, mais le traitement tardif des paiements et la libération effective des sièges dépendent de leur exécution hors code. | [ExpirePendingReservationsCommand.php](../../src/Command/ExpirePendingReservationsCommand.php#L20), [PollMobileMoneyPaymentsCommand.php](../../src/Command/PollMobileMoneyPaymentsCommand.php#L17), recherche de configuration d’ordonnanceur dans `config/` et `scripts/` | Déclarer/monitorer les fréquences et alertes de ces tâches dans l’infrastructure; documenter le SLO de rapprochement et tester une indisponibilité provider prolongée. |
| M5 | **Webhook synchrone et sans identifiant d’événement provider.** Les écritures, notifications et broadcasts prolongent la réponse; un retry provider est idempotent par journal dans les cas courants, pas par event ID. | [PaymentController.php](../../src/Controller/PaymentController.php#L421), [PaymentSettlementService.php](../../src/Service/PaymentSettlementService.php#L27) | Valider/authentifier, persister l’événement avec contrainte unique et répondre vite; traiter la settlement via queue avec reprise et déduplication. |
| M6 | **Paiement tardif remboursé manuellement et payout de retrait sans compensation.** Un tardif crée un dossier à traiter; le payout auto ne le prend pas en charge. Pour les retraits, un échec provider suit un débit déjà comptabilisé sans retry ni libération automatique. | [PaymentSettlementService.php](../../src/Service/PaymentSettlementService.php#L118), [LatePaymentRefundService.php](../../src/Service/LatePaymentRefundService.php#L25), [PayoutService.php](../../src/Service/PayoutService.php#L232) | Définir un workflow explicite refund tardif et retrait échoué : tentative liée, statut provider, reprise sûre, compensation/reclassement du ledger et approbation/audit admin. |
| M7 | **Identifiant opérateur Airtel incohérent selon les flux.** La config par défaut et `listPaymentMethods` utilisent `AIRTEL_MOMO`, le gateway Airtel retourne `AIRTEL_MONEY`; la factory ne trouve donc pas le code configuré. | [AdminSystemSettingsController.php](../../src/Controller/Admin/AdminSystemSettingsController.php#L140), [PartnerFinanceController.php](../../src/Controller/Partner/PartnerFinanceController.php#L491), [AirtelMoneyGateway.php](../../src/Service/MobileMoney/AirtelMoneyGateway.php#L45) | Définir un enum/mapping opérateur canonique partagé par config, réservation, paiement, retrait et gateway; ajouter test de résolution de chaque opérateur. |
| M8 | **Actions de gestion de voyage sans garde de rôle agence.** L’appartenance à l’agence est vérifiée, mais le code consulté n’exige pas `ROLE_AGENCY_ADMIN`; les routes globales ne demandent que l’authentification. | [TripController.php](../../src/Controller/TripController.php#L201), [TripController.php](../../src/Controller/TripController.php#L387) | Réserver la création/modification/annulation à `admin_agence` ou à une permission métier explicite; garder les opérations de scan aux agents de quai. |

### Mineur

| ID | Constat et impact | Preuve | Correctif recommandé |
|---|---|---|---|
| m1 | Aucun snapshot de devise et de version de tarification sur paiement/réservation; les données futures seront ambiguës lors d’un changement de devise ou de règles. | [PaymentLog.php](../../src/Entity/PaymentLog.php#L67), [Reservation.php](../../src/Entity/Reservation.php#L69) | Persister devise, composantes et version de règle sur chaque tentative/réservation. |
| m2 | Paramètres financiers illisibles entraînent un fallback silencieux dans `getPlatformFee()`; l’opérateur manquant déclenche aussi un taux par défaut. | [WalletService.php](../../src/Service/WalletService.php#L55), [MomoFeeService.php](../../src/Service/MomoFeeService.php#L90) | Échouer explicitement ou émettre une alerte structurée; ne pas lancer un paiement à un prix de secours inconnu. |
| m3 | Le taux de commission agent est enregistré et exposé, mais aucun versement/écriture dédiée n’a été trouvé. | [Agent.php](../../src/Entity/Agent.php#L47), [PartnerOperationsController.php](../../src/Controller/Partner/PartnerOperationsController.php#L324) | Confirmer s’il s’agit d’un champ informatif ou implémenter un workflow auditable de calcul et versement. |

## 7. Questions à trancher avant implémentation

1. Les 500 F de frais service s’appliquent-ils **par billet/passager** ou une fois par réservation, quel que soit le nombre de passagers?
2. La formule `/0,96` signifie-t-elle bien que le frais de passerelle doit représenter 4 % du montant final (gross-up), avec `ceil` au franc XAF supérieur?
3. Les frais PawaPay de décaissement/retrait/remboursement restent-ils absorbés par la plateforme, comme dans la politique actuelle?
4. Un agent de quai doit-il voir des revenus, soldes, montants de règlement ou historique de retrait, ou ces données sont-elles réservées à `admin_agence`?
5. Lorsqu’un paiement arrive après l’expiration, faut-il déclencher automatiquement un remboursement PawaPay, ou attendre une approbation admin? Qui assume les frais de ce remboursement?
6. En cas d’échec définitif d’un retrait provider après approbation, faut-il rétablir les fonds, créer une compensation ou demander une reprise admin? Quelle preuve de paiement est exigée?
7. L’environnement d’exploitation lance-t-il déjà les commandes d’expiration, de polling des encaissements et des payouts? À quelle cadence et avec quelle alerte si un worker s’arrête?
8. Le délai de réservation impayée doit-il être exactement 15 minutes pour tous les environnements, et quelle fenêtre de polling après expiration est acceptable?
9. Quelles versions/identifiants PawaPay et quels mécanismes officiels d’authentification/signature webhook seront utilisés pour le Congo (`MTN_MOMO_COG`, `AIRTEL_COG`, XAF)?
10. Les retraits via `AIRTEL_MONEY`/MTN sont-ils actifs en production, ou les payouts restent-ils manuels jusqu’à la mise en service PawaPay?
