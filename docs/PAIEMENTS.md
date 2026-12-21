# Paiements en ligne — mise en service et exploitation

OUEGO encaisse en ligne par **un opérateur actif à la fois** (aujourd'hui Jèko). Trois parcours l'utilisent :

| Parcours | Endpoint | Effet du paiement réussi |
|---|---|---|
| Commande payée en ligne | `PUT /api/v1/orders/{id}/pay` `{payment_method}` | facture `PAID`, puis recherche de chauffeur |
| Recharge du portefeuille chauffeur | `POST /api/v1/drivers/transactions/balance/deposit` `{amount, payment_method}` | transaction `SUCCESSFUL`, solde crédité |
| Location d'un véhicule (§10) | `PUT /api/v1/rentals/{id}/pay` `{payment_method}` | facture `PAID`, puis demande envoyée au chauffeur |

Tous renvoient un `Payment` avec `payment_url` : l'app ouvre cette page, le client paie chez l'opérateur, puis
il revient dans l'app par `payments/return/{reference}/{success|error}`. Ce retour **ne prouve rien** : seuls
le webhook signé et la relecture du statut chez l'opérateur changent l'état d'un paiement.

Une commande en ligne (`payment_method_code` ≠ `cash`) **ne part en recherche de chauffeur qu'une fois payée**.
`confirm` et `perform_driver_lookup` répondent 400 « Veuillez d'abord payer la commande » tant que la facture
n'est pas payée.

## 1. Variables d'environnement

À définir sur les services **api**, **worker** et **cron** de Railway :

| Variable | Valeur |
|---|---|
| `JEKO_BASE_URL` | `https://api.jeko.africa` |
| `JEKO_API_KEY` | Dashboard Jèko → Développeurs → Clés API (la clé n'est affichée qu'une fois) |
| `JEKO_API_KEY_ID` | identifiant de cette clé |
| `JEKO_STORE_ID` | UUID du magasin qui encaisse et qui paie les remboursements |
| `JEKO_WEBHOOK_SECRET` | secret du webhook (voir §3, affiché **une seule fois**) |
| `JEKO_CONTACT_METHOD_ORANGE` | `orange_money` par défaut ; mettre `orange` si Jèko refuse les remboursements Orange |
| `APP_PAYMENT_RETURN_DEEPLINK_CUSTOMER` | lien de retour vers l'app client, ex. `ouego://payment` |
| `APP_PAYMENT_RETURN_DEEPLINK_DRIVER` | lien de retour vers l'app chauffeur |
| `PAYMENT_TEST_AMOUNT` | **environnement de test uniquement** : montant fixe (ex. `100`) encaissé à la place du total, voir §5 |
| `PAYMENT_SIMULATION_ENABLED` | **environnement de test uniquement** : `true` autorise l'opérateur simulé, voir §5 |

Un opérateur dont une clé manque est considéré comme **non configuré** : `GET /api/v1/payments/methods` et les
paiements répondent 503 « Le paiement en ligne est momentanément indisponible ».

## 2. Activer l'opérateur

L'opérateur actif est un setting, modifiable sans redéploiement :

```sql
INSERT INTO settings (name, value, created_at, updated_at)
VALUES ('PAYMENT_ACTIVE_PROVIDER', 'jeko', now(), now())
ON CONFLICT DO NOTHING; -- ou UPDATE settings SET value = 'jeko' WHERE name = 'PAYMENT_ACTIVE_PROVIDER'
```

Sans ce setting, aucun nouveau paiement en ligne n'est possible (503). Modifié depuis le dashboard ou en SQL, il
prend effet en **5 minutes au plus** (cache des settings, `Setting::CACHE_TTL`).

Changer d'opérateur ne touche que les **nouveaux** paiements : un paiement en cours, son webhook, sa relecture
et son remboursement restent traités par l'opérateur qui l'a encaissé (`payments.provider`).

Autre setting, à créer en production (le seeder ne couvre que les bases neuves) :

```sql
INSERT INTO settings (name, value, created_at, updated_at)
VALUES ('ONLINE_ORDER_PAYMENT_TIMEOUT_MINUTES', '30', now(), now());
```

Une commande en ligne non payée après ce délai, sans paiement encore en cours, est annulée et le client notifié.

**Avant le premier déploiement**, compter les anciennes commandes que le premier passage de `payments:reconcile`
annulerait (toute commande non `cash` restée `INITIATED`, même antérieure à cette fonctionnalité) :

```sql
SELECT count(*) FROM orders
WHERE status = 'initiated' AND is_completed = false AND payment_method_code <> 'cash'
  AND created_at <= now() - interval '30 minutes';
```

Si le résultat n'est pas nul, les clore sans notification avant de déployer
(`UPDATE orders SET status = 'cancelled', is_completed = true, completion_time = now() WHERE …`), sinon chacune
recevra une notification « Commande annulée : paiement non reçu ».

## 3. Déclarer le webhook dans le Dashboard Jèko

- URL : `https://<domaine-api>/api/v1/payments/webhook/jeko`
- Événement : `TRANSACTION_COMPLETED` (paiements et transferts).
- **Copier le secret immédiatement** dans `JEKO_WEBHOOK_SECRET` : Jèko ne l'affiche qu'une fois. Perdu, il faut
  régénérer un webhook.

Le webhook vérifie la signature `Jeko-Signature` (HMAC-SHA256 du corps brut), puis **relit le statut chez Jèko**
avant d'agir : un corps falsifié mais bien signé ne suffit pas à créditer. Il répond 200 même quand le paiement est
inconnu ou que Jèko ne répond pas, car Jèko désactive un webhook après 15 échecs. Une signature invalide répond 401.

L'ancien webhook `api/v1/payments/webhook` (sans opérateur) **n'existe plus** : tout passe par
`payments/webhook/{provider}`. Les transferts de retraits chauffeur (§9) et de remboursements reviennent par ce même
webhook, rattachés par leur référence (`WD-…-n`, `RF-…-n`).

## 4. Tâches planifiées et file

- `payments:reconcile` tourne **chaque minute** (`app/Console/Kernel.php`) ; le service cron doit exécuter
  `php artisan schedule:run`. Il :
  1. relit les paiements en attente (Jèko n'envoie **aucun webhook d'échec**) : chaque minute pendant 10 min,
     puis toutes les 5 min, et les marque `EXPIRED` après 30 min ; un paiement expiré est encore relu toutes
     les heures pendant 24 h (paiement tardif) ;
  2. annule les commandes en ligne non payées (§2) ;
  3. rembourse les commandes en ligne annulées hors API (dashboard, SQL) dont le paiement a réussi ;
  4. relit les remboursements en cours et relance ceux dont l'essai suivant est dû ;
  5. retraits chauffeur : re-crédite les retraits `REJECTED` / `CANCELLED` non encore re-crédités, notifie les
     retraits validés (`APPROVED`) par le dashboard, envoie ceux dont l'essai est dû, relit ceux en
     `PROCESSING` (§9).
- `rentals:process` tourne aussi **chaque minute** : échéances, remboursements et versements des locations (§10).
- Les jobs `ProcessRefund` et `ProcessWithdrawal` passent par la file `database` : le service **worker**
  (`php artisan queue:work`) doit tourner. S'il est arrêté, `payments:reconcile` relance les remboursements et
  les retraits en attente.

## 5. Premier test en production

Jèko n'a pas de sandbox. Tester avec de vrais petits montants, idéalement sur un **magasin Jèko dédié**.

**Mode test `PAYMENT_TEST_AMOUNT`** : sur un environnement de test (ex. `api-test`), définir
`PAYMENT_TEST_AMOUNT=100` sur les services **api**, **worker** et **cron**. Chaque paiement en ligne (commande ou
recharge) est alors encaissé chez l'opérateur pour ce montant, quel que soit le total de la facture, y compris
au-delà du plafond de 2 000 000 F. Le reste du parcours est inchangé (page de paiement, webhook, facture `PAID`,
recherche de chauffeur). Chaque paiement concerné est journalisé (« Paiement en mode test : montant remplacé »).

- Ignoré si `APP_ENV=production` (log critique « PAYMENT_TEST_AMOUNT défini en production : ignoré »).
- Une facture à 0 F reste sans paiement.
- La facture passe `PAID` pour 100 F encaissés ; un remboursement rend ce qui a été payé (100 F).
- **Recharge chauffeur** : le portefeuille est crédité du montant **demandé**, pas des 100 F payés. Ne pas
  activer ce mode sur un environnement dont les soldes servent à de vrais retraits.

Étapes :

1. Recharger un portefeuille chauffeur de test de **100 F** par Wave : le solde doit être crédité dans la minute.
2. Vérifier dans `payments` : `status = SUCCESSFUL`, `amount = 100`, `payment_gateway_buyer_reference` rempli.
   **Point à confirmer** : l'unité de `transaction.amount.amount` renvoyée par Jèko est supposée en centimes. Si
   le paiement passe `FAILED` avec le log « montant confirmé inférieur au montant attendu », l'unité est en
   francs : corriger `JekoGateway::fetchPaymentStatus`.
3. Créer une commande en ligne, la payer, vérifier le passage en `PERFORMER_LOOKUP`.
4. Annuler cette commande : un `payment_refunds` est créé, puis `SUCCESSFUL` dès la confirmation du transfert ;
   le payeur reçoit le montant intégral, les frais sont débités du magasin.
5. Refaire l'étape 4 avec **Orange Money** pour valider `JEKO_CONTACT_METHOD_ORANGE`.
6. Abandonner un paiement : il doit passer `EXPIRED` après 30 min.

Le magasin doit avoir un **solde suffisant** pour payer les remboursements : sinon ils échouent (voir §6).

### Sans opérateur : paiements simulés

Pour tester sans Jèko (opérateur indisponible, pas de clés), l'opérateur `simulation` remplace la page de paiement par
une page OUEGO avec deux boutons, **Payer** et **Faire échouer le paiement**. Le clic suit le vrai parcours : facture
`PAID`, recherche de chauffeur, portefeuille crédité, retour vers l'app. Ne rien faire teste l'expiration (30 min).

1. Définir `PAYMENT_SIMULATION_ENABLED=true` sur **api**, **worker** et **cron**.
2. `UPDATE settings SET value = 'simulation' WHERE name = 'PAYMENT_ACTIVE_PROVIDER';` (ou l'`INSERT` du §2 avec
   `'simulation'` si le setting n'existe pas). Effet en 5 minutes au plus, immédiat après `php artisan cache:clear`.

- Refusé si `APP_ENV=production` : paiements en 503 et page en 404, même avec la variable définie.
- `APP_URL` doit commencer par `https://` sur un environnement hébergé, sinon `payment_url` est en `http://`.
- Les remboursements et les retraits chauffeur sont simulés aussi : acceptés, puis confirmés par
  `payments:reconcile`. Le worker et le cron doivent donc tourner.
- **Les soldes crédités sont fictifs mais bien en base.** Avant de réactiver Jèko sur la même base, remettre à zéro les
  portefeuilles concernés et clore les retraits en cours, sinon un chauffeur pourrait retirer du vrai argent.
- Pour revenir à Jèko : remettre le setting à `'jeko'`. Garder la variable à `true` jusqu'à la fin des remboursements et
  retraits simulés en cours, qui échoueraient sinon.

## 6. Remboursements

Une commande payée en ligne puis annulée (par le client, le dashboard, ou un paiement confirmé après annulation)
est remboursée **intégralement**, par transfert Mobile Money vers le numéro qui a payé. La commande passe
`CANCELLED_WITH_PAYMENT` et la facture `REFUNDED`. Un second paiement sur une facture déjà réglée est aussi
remboursé, de même qu'un paiement arrivé sur une commande close sans avoir été servie (`FAILED`,
`CANCELLED_BY_TAXI`) et tout argent encaissé par l'opérateur sur un paiement que nous avions clos (échec, montant
incomplet : seul le montant reçu est rendu) — ce dernier cas écrit aussi un log `critical`.

Suivi dans `payment_refunds` :

| `status` | Sens |
|---|---|
| `PENDING` | à envoyer ; `next_attempt_at` = prochain essai (5, 15, 30, puis 60 min) |
| `PROCESSING` | transfert accepté par Jèko, en attente de confirmation |
| `SUCCESSFUL` | remboursé ; le client a reçu une notification |
| `FAILED` | 5 essais en échec : **action manuelle requise** |

La référence envoyée à Jèko est `{reference}-{transfer_sequence}` ; elle ne change qu'après un refus définitif, ce
qui empêche de rembourser deux fois après une réponse perdue.

### Procédure pour un remboursement `FAILED`

Le log `critical` « Remboursement en échec » donne `refund_id`, `order_id`, `amount` et `last_error`.

1. Lire `last_error` : solde du magasin insuffisant, numéro invalide, moyen de paiement refusé (Orange, §1)…
2. Vérifier dans le Dashboard Jèko qu'**aucun transfert** n'est parti pour la référence `RF-…` (toutes
   séquences), pour ne pas payer deux fois.
3. Corriger la cause, puis relancer :
   ```sql
   UPDATE payment_refunds
   SET status = 'PENDING', attempts = 0, next_attempt_at = NULL, transfer_sequence = transfer_sequence + 1
   WHERE id = <refund_id>;
   ```
   `payments:reconcile` l'enverra à la minute suivante.
4. Ou rembourser à la main hors OUEGO, puis `UPDATE payment_refunds SET status = 'SUCCESSFUL' WHERE id = …`.

Un remboursement resté `PROCESSING` plus de 24 h déclenche une fois le log `critical` « Remboursement bloqué en
cours de transfert » (et `last_error` le signale). Un remboursement resté `PROCESSING` sans `provider_refund_id` signifie que Jèko a répondu 409 (transfert déjà
créé) et que le webhook n'est pas arrivé : retrouver le transfert dans le Dashboard Jèko par sa référence et
reporter son id dans `provider_refund_id`.

## 7. « Aucun chauffeur trouvé »

`PERFORMER_NOT_FOUND` n'est plus une fin : la commande reste ouverte (`is_completed = false`). Le client relance
la recherche par `PUT /api/v1/orders/{id}/perform_driver_lookup` (sans nouveau paiement) ou annule — une commande
payée est alors remboursée. Les commandes `PERFORMER_NOT_FOUND` antérieures à ce changement ont
`is_completed = true` et restent closes.

## 8. Ajouter un opérateur

1. Créer `app/Payments/Gateways/<Nom>Gateway.php` qui implémente `App\Payments\Contracts\PaymentGateway` :
   `code`, `isConfigured`, `supportedMethods`, `maxAmount`, `createPayment`, `fetchPaymentStatus`,
   `parseWebhook` (vérifier la signature, lever `InvalidWebhookSignature`), `refund`, `fetchRefundStatus`.
   Toute erreur réseau ou HTTP devient une `GatewayException` ; les statuts sont traduits vers
   `GatewayPaymentStatus` / `PaymentRefund`.
2. Ajouter son entrée dans `config/payments.php` → `providers.<code>` (`class` + ses clés) et ses variables dans
   `.env.example`.
3. Tests sur le modèle de `tests/Unit/Payments/JekoGatewayTest.php` (`Http::fake`).
4. Déclarer son webhook : `https://<domaine-api>/api/v1/payments/webhook/<code>`.
5. Basculer : `UPDATE settings SET value = '<code>' WHERE name = 'PAYMENT_ACTIVE_PROVIDER'`.

La logique métier (états, effets, remboursements) est dans `App\Payments\PaymentService` et ne change pas.

## 9. Retraits chauffeur

Un chauffeur retire son solde vers son compte Mobile Money (`POST /api/v1/drivers/transactions/balance/withdraw`
`{amount, payment_method, phone}`). Le solde est **débité dès la demande**, puis un **super-admin** valide ou refuse
dans le dashboard `ouego_admin` (ressource « Retraits »). Une fois validé, l'API envoie un transfert Jèko du
**montant net** (montant demandé moins frais) vers le numéro saisi.

### États (`driver_withdrawals.status`)

| `status` | Sens | Suite |
|---|---|---|
| `REQUESTED` | demandé, solde débité, en attente d'un super-admin | **Valider**, **Refuser** (dashboard) ou annulation par le chauffeur |
| `APPROVED` | validé, transfert à envoyer (`next_attempt_at` = prochain essai) | `payments:reconcile` l'envoie ; essais à +5, +15, +30, +60 min |
| `PROCESSING` | transfert accepté par Jèko, en attente de confirmation | relu chaque minute, ou webhook |
| `SUCCESSFUL` | envoyé ; le chauffeur est notifié | final |
| `FAILED` | 5 essais en échec, solde **toujours débité** | **action manuelle requise** (ci-dessous) |
| `REJECTED` | refusé par un super-admin (motif obligatoire) | solde re-crédité, chauffeur notifié |
| `CANCELLED` | annulé par le chauffeur (seulement en `REQUESTED`) | solde re-crédité |

Un chauffeur n'a qu'**un retrait en cours** à la fois (`REQUESTED`, `APPROVED`, `PROCESSING`, `FAILED`). Le
re-crédit d'un `REJECTED` / `CANCELLED` n'a lieu qu'**une fois** (`balance_released_at`) ; `payments:reconcile` le
rattrape si le dashboard n'a fait que changer le statut. Si aucun opérateur n'est disponible au moment de l'envoi,
le retrait est reporté de 5 min sans consommer d'essai.

Les actions du dashboard (**Valider**, **Refuser** avec motif obligatoire, **Relancer** un `FAILED`) sont réservées
au rôle `super-admin`.

### Frais : settings à renseigner

Les frais ne sont pas dans le code : à remplir **depuis le contrat Jèko** avant la mise en service (sans eux, les
frais sont de 0 F, donc le chauffeur reçoit le montant entier, aux frais d'OUEGO).

| Setting | Sens |
|---|---|
| `WITHDRAWAL_FEE_PERCENT` | pourcentage général, ex. `1.5` |
| `WITHDRAWAL_FEE_PERCENT_<MOYEN>` | pourcentage propre à un moyen, prioritaire (`WITHDRAWAL_FEE_PERCENT_WAVE`, `…_ORANGE`, `…_MTN`, `…_MOOV`, `…_DJAMO`) |
| `WITHDRAWAL_FEE_FIXED` | frais fixe en F, ajouté au pourcentage |

Frais = pourcentage arrondi à l'entier **supérieur** + fixe, plafonné au montant. Le montant net doit être d'au
moins **100 F**, sinon la demande est refusée. Les frais sont figés à la demande (un changement de setting n'affecte
pas les retraits déjà demandés) ; le cache des settings les applique en 5 minutes au plus.

```sql
INSERT INTO settings (name, value, created_at, updated_at)
VALUES ('WITHDRAWAL_FEE_PERCENT', '1.5', now(), now()), ('WITHDRAWAL_FEE_FIXED', '0', now(), now());
```

### Checklist de déploiement (backend, dashboard, app)

Dans cet ordre :

1. **Backend** : déployer puis `php artisan migrate`.
2. `php artisan withdrawals:cancel-legacy --dry-run` (compte les anciens retraits), puis
   `php artisan withdrawals:cancel-legacy` (ci-dessous).
3. Renseigner les settings `WITHDRAWAL_FEE_*` (§ Frais) : **sans eux, les frais sont de 0 F et OUEGO absorbe les
   frais Jèko**.
4. Vérifier qu'au moins un utilisateur du dashboard a le rôle `super-admin` (seul rôle à pouvoir valider, refuser,
   relancer un retrait et gérer les utilisateurs) et contrôler les rôles des autres comptes.
5. **Dashboard** `ouego_admin` : déployer.
6. **App mobile** : publier la version qui envoie `payment_method` et `phone`.

### Avant le déploiement : anciens retraits

L'ancien système créait des retraits (transaction `withdrawal` `CREATED`, facture et paiement `INITIATED`) sans
débiter le solde ; leur webhook est supprimé, ils ne pourraient plus aboutir. Les compter :

```bash
php artisan withdrawals:cancel-legacy --dry-run   # affiche le nombre, ne modifie rien
```

Puis, au déploiement, une fois :

```bash
php artisan withdrawals:cancel-legacy
```

Chaque transaction passe `FAILED`, son paiement `CANCELLED`, et le chauffeur reçoit la notification « Retrait
annulé » (« … suite à une mise à jour. Vous pouvez en faire une nouvelle depuis l'application »). Aucun solde ne
bouge. La commande est rejouable sans effet.

### Procédure pour un retrait `FAILED`

Le log `critical` « Retrait en échec » donne `withdrawal_id`, `driver_id`, `net_amount`, `reference` et `error`
(aussi dans `last_error`).

1. Lire `last_error` : solde du magasin insuffisant, numéro invalide, moyen refusé…
2. Vérifier dans le Dashboard Jèko qu'**aucun transfert** `WD-…` (toutes séquences) n'est parti pour ce retrait,
   pour ne pas payer deux fois. Si un transfert de la référence **courante** (`reference-n`, `n` = séquence en
   cours) existe, le webhook le rattache et le retrait repasse `PROCESSING`. Un webhook portant une **ancienne**
   séquence (ou un autre id de transfert que celui déjà rattaché) ne change rien mais déclenche le log `critical`
   « Retrait : transfert d'une ancienne référence signalé — possible double paiement » : vérifier dans le Dashboard
   Jèko les transferts de toutes les séquences avant toute relance.
3. Corriger la cause, puis dans le dashboard : **Relancer** (nouveaux essais) ou **Refuser** avec un motif
   (le solde est re-crédité et le chauffeur notifié).

Un retrait resté `PROCESSING` plus de 24 h déclenche une fois le log `critical` « Retrait bloqué en cours de
transfert » (et `last_error` le signale) : retrouver le transfert dans le Dashboard Jèko par sa référence.

### Solde du magasin Jèko

Le magasin `JEKO_STORE_ID` paie **à la fois** les remboursements (§6) et les retraits chauffeur, et supporte les
frais de transfert. Un solde insuffisant fait échouer les deux : surveiller le solde et l'alimenter avant que des
retraits ne passent `FAILED`.

## 10. Locations par annonces

La facture d'une location a `order_source = 'rentals'`, un `rental_id` et **`order_id` vide** : elle n'est jamais prise
pour celle d'une commande. Le client a 30 min pour lancer le paiement, puis le chauffeur a 2 h pour répondre.

### Échéancier

Une location est découpée en périodes de 7 jours (`rental_periods`), chacune avec **sa facture** (`invoices.rental_period_id`)
et son paiement. Il n'y a pas de facture globale : la location porte le récapitulatif. La première période comprend la
livraison et la commission, et se paie à la réservation. Les suivantes se paient au plus tard la veille de leur premier
jour à 18h ; rappels 3 jours puis 1 jour avant, à 10h. Période non payée à l'échéance : elle et les suivantes passent
`CANCELLED` et la location s'arrête au dernier jour payé. Un paiement confirmé sur une période déjà annulée est remboursé
en entier.

Exemple, 17 jours à 50 000 avec 24 000 de livraison et 5 000 de commission : 374 000 à la réservation, 350 000 puis
150 000. Versements : 369 000, 350 000 et 150 000.

### Argent

Annulation par le client, règle figée à la réservation (`rentals.cancellation_policy`) : `tiered`, 0 % gardé plus de
7 jours avant le premier jour à 00:00, 10 % jusqu'à 48 h, 30 % jusqu'à 24 h, 50 % ensuite ; `free`, rien n'est gardé
(`RENTAL_CANCELLATION_FEES_ENABLED` à `0` lors de la réservation). Anciennes réservations : `flexible` 24 h / 10 %,
`standard` 48 h / 30 %, `strict` 7 jours / 50 %. Le pourcentage gardé porte sur la location de la **première période**.

| Cas | Remboursé au client | Portefeuille du chauffeur |
|---|---|---|
| Location terminée | 0 | chaque période − commission (sur la 1re), 24 h après la fin de la période |
| Refus, 2 h sans réponse, véhicule jamais livré | 100 % des périodes payées | 0 |
| Client, annulation gratuite (`free`, ou avant le premier palier) | 100 % | 0 |
| Client, annulation tardive, avant livraison | tout sauf la part gardée de la 1re période | part gardée − commission, 24 h après |
| Chauffeur, après avoir accepté | 100 % | − `RENTAL_DRIVER_CANCEL_PENALTY` |
| Arrêt en cours (client, admin, demande du chauffeur validée) | jours payés après le jour de l'arrêt, jamais la livraison | jours utilisés ; pénalité si l'admin l'applique à une demande du chauffeur |
| Période non payée | 0 | jours payés |

Un remboursement est réparti par période (`rental_periods.refund_amount`), de la dernière à la première, chacune plafonnée
à son paiement : un `payment_refunds` par paiement (§6). S'il est partiel, la facture reste `PAID`. Les versements sont
dans `rental_payouts`, **un par période** (`rental_period_id`) : `PENDING` → `PAID`, ou `HELD` (bloqué) et `CANCELLED`
depuis le dashboard. Un versement bloqué n'est jamais crédité tant qu'un super-admin ne le débloque pas. La location passe
`CLOSED` quand plus aucun versement n'est `PENDING` ou `HELD` ; sans aucun versement, 24 h après la fin.

**Prolongation** : au prix de l'annonce le jour de la demande, sans commission ni livraison ; nouvelles périodes (ou la
dernière complétée si elle n'est ni payée ni commencée). **Arrêt** : `rentals.stop_day`, `stopped_by`, `stop_reason` ;
les demandes des chauffeurs sont dans `rental_stop_requests`, décidées dans le dashboard et appliquées par le cron.

Dès la livraison déclarée et tant que le chauffeur n'est pas payé, un super-admin peut annuler la location et rembourser le
client à 100 % depuis le dashboard (véhicule déclaré livré mais jamais venu, par exemple).

### Alertes (`critical`)

- « Location : véhicule non livré le premier jour » : appeler le chauffeur et le client. Sans action, la réservation est
  annulée et remboursée 24 h après la fin des dates. Le chauffeur peut déclarer la livraison jusque-là.
- « Location : retour non déclaré » : vérifier avec le client avant le versement, dû 24 h plus tard.

Avertissement (`warning`) : « Location : arrêt validé mais non appliqué » — la location était déjà terminée quand le cron
a lu la décision ; rien n'a changé.

### Settings

| Setting | Départ | Effet |
|---|---|---|
| `RENTAL_MARKETPLACE_ENABLED` | `0` | `1` ouvre le parcours aux clients |
| `LOCATION_COMMISSION_OUEGO` | existant | commission fixe, figée à la réservation |
| `RENTAL_CANCELLATION_FEES_ENABLED` | `1` | `0` : le client annule gratuitement jusqu'à la livraison. Nouvelles réservations seulement ; absent ou vide : activé |
| `RENTAL_DRIVER_CANCEL_PENALTY` | `5000` | `0` : aucune pénalité |
| `RENTAL_SAME_CITY_RADIUS_KM` | `30` | en dessous, toujours la même ville |
| `RENTAL_DRIVER_EXPENSES_PER_DAY` | vide | montant indicatif des frais du chauffeur dans une autre ville |

Le seeder ne couvre que les bases neuves. En production :

```sql
INSERT INTO settings (name, value, created_at, updated_at)
SELECT v.name, v.value, now(), now()
FROM (VALUES ('RENTAL_MARKETPLACE_ENABLED', '0'), ('RENTAL_DRIVER_CANCEL_PENALTY', '5000'),
             ('RENTAL_CANCELLATION_FEES_ENABLED', '1'),
             ('RENTAL_SAME_CITY_RADIUS_KM', '30'), ('RENTAL_DRIVER_EXPENSES_PER_DAY', '')) AS v(name, value)
WHERE NOT EXISTS (SELECT 1 FROM settings s WHERE s.name = v.name);
```

### Mise en service, dans l'ordre

1. Vérifier que la base accepte l'extension : `SELECT * FROM pg_available_extensions WHERE name = 'btree_gist';` doit
   renvoyer une ligne. Sinon, la migration échoue.
2. Déployer l'API (api, worker, cron) avec ses migrations, parcours fermé, puis créer les settings ci-dessus.
3. Déployer le dashboard.
4. Renseigner le prix au km de chaque modèle de véhicule : sans lui, une annonce ne peut pas être soumise.
5. `php artisan rentals:invite-drivers --dry-run`, puis sans l'option : un brouillon par véhicule et une notification
   par chauffeur. À lancer quand l'app chauffeur sait afficher les annonces.
6. Valider les annonces dans le dashboard.
7. Publier les apps mobiles, puis passer `RENTAL_MARKETPLACE_ENABLED` à `1`. Effet en 5 minutes au plus. À partir de là,
   les anciennes versions de l'app ne peuvent plus créer de location, quelle que soit sa durée.

La migration de l'étape 2 crée la période 1 de chaque location existante, avec sa facture et son versement.

Remettre `0` ferme la recherche et les nouvelles réservations ; celles en cours vont à leur terme.
