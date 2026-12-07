# Retraits du portefeuille chauffeur par Jèko — conception

Date : 2026-11-30 · Statut : en revue

Dépôts concernés : `ouego_backend` (API, cron, worker) et `ouego_admin` (dashboard Filament, même base de données).

## 1. Intention

Aujourd'hui, `POST /api/v1/drivers/transactions/balance/withdraw` crée une transaction `withdrawal`, une facture et
un `Payment` `INITIATED`, puis rien : **aucun code n'envoie l'argent**. Le retrait n'est finalisé (solde débité) que
par l'ancien webhook générique non signé `POST|GET /api/v1/payments/webhook`. Le solde n'est pas bloqué à la
demande : il est vérifié à la demande et débité à la confirmation, donc plusieurs demandes peuvent dépasser le solde.

OUEGO veut que **le chauffeur reçoive réellement son argent par Mobile Money via Jèko**, mais **seulement après
validation d'un admin dans le dashboard**. Le chauffeur choisit **à chaque demande** le moyen (Wave, Orange…) et le
numéro qui reçoit l'argent.

## 2. Objectifs, non-objectifs, anti-objectifs

**Objectifs**

1. Demande de retrait avec montant, moyen et numéro ; **montant retiré du solde dès la demande**.
2. Validation ou refus (motif obligatoire) par un **super-admin** dans `ouego_admin`.
3. Après validation, envoi automatique par transfert Jèko depuis le magasin OUEGO, avec suivi, nouveaux essais et
   protection contre le double envoi (même mécanisme que les remboursements).
4. Refus, ou échec définitif suivi d'un refus : le montant revient sur le solde.
5. Le chauffeur suit ses demandes (liste + statut), reçoit une notification et un event temps réel à chaque
   changement d'état.
6. Fin de l'ancien webhook générique non signé ; les anciens retraits en attente sont annulés.
7. **Les frais de transfert sont à la charge du chauffeur** : ils sont déduits du montant envoyé.

**Non-objectifs**

- Retrait automatique sans validation humaine.
- Compte de retrait enregistré sur le profil (option écartée au profit du choix à chaque demande).
- Retrait du solde client (`customers`), commissions commerciales.
- Validation en masse dans le dashboard (possible plus tard).

**Anti-objectifs (échec même si « ça marche »)**

- Un retrait payé deux fois (réponse Jèko perdue, double clic, deux admins, deux workers).
- De l'argent envoyé sans validation enregistrée (qui, quand).
- Un solde débité sans demande, ou un montant perdu : chaque retrait se termine soit **envoyé**, soit **re-crédité**.
- Un chauffeur qui retire plus que son solde.
- Les clés Jèko présentes dans `ouego_admin`.

## 3. Contraintes

- `ouego_admin` n'appelle pas l'API : il lit et écrit la base partagée. Toute action vers Jèko et tout mouvement de
  solde se font **dans l'API**, à partir de l'état écrit en base (comme les annulations de commande du dashboard).
- `payments:reconcile` tourne chaque minute ; la file `database` et `queue:work` existent déjà.
- Jèko : transfert = création d'un contact (`POST /partner_api/contacts`) puis `POST /partner_api/transfers`
  (`reference` unique, 409 si déjà créé), lecture `GET /partner_api/transfers/{id}`, webhook
  `TRANSACTION_COMPLETED` avec `transactionType = transfer`. Pas de sandbox. Frais débités du magasin.
- Le solde du magasin Jèko paie à la fois remboursements et retraits.
- `Driver::debitBalance` / `creditBalance` ne verrouillent pas la ligne : à sécuriser pour le retrait.
- L'app chauffeur actuelle n'envoie que `amount` au retrait.

## 4. Approches envisagées

1. **Le dashboard écrit l'état en base, l'API envoie (retenue).** « Valider » passe la demande à `APPROVED` ;
   `payments:reconcile` envoie les retraits validés et suit leur confirmation. Même fonctionnement que les
   annulations du dashboard, aucune clé dans `ouego_admin`, rien de perdu si l'API est arrêtée. Délai ≤ 1 min.
2. **Le dashboard appelle un endpoint interne de l'API** (secret partagé) pour envoyer immédiatement. Résultat
   visible tout de suite, mais nouvel endpoint, secret dans deux apps, et repli nécessaire sur (1) en cas d'échec.
3. **`ouego_admin` appelle Jèko lui-même.** Écartée : code et clés en double, deux endroits capables de payer.

Choix : **1**, validé par le porteur du projet.

## 5. Conception

### 5.1 Données — table `driver_withdrawals` (ouego_backend)

Une ligne par demande. Champs :

| Champ | Rôle |
|---|---|
| `id` | |
| `driver_id` | chauffeur |
| `transaction_id` | transaction `withdrawal` liée (historique existant) |
| `amount` | entier XOF, montant demandé = montant débité du solde |
| `fee_amount` | frais retenus (entier XOF), calculés à la demande |
| `net_amount` | `amount - fee_amount` : montant envoyé par Jèko |
| `currency_code` | `XOF` |
| `payment_method` | code Jèko choisi (`wave`, `orange`…) |
| `recipient_phone` | numéro saisi, normalisé |
| `status` | voir 5.2 |
| `reviewed_by` | id `users` de l'admin (validation ou refus) |
| `reviewed_at` | |
| `rejection_reason` | motif du refus, montré au chauffeur |
| `provider` | opérateur qui envoie (opérateur actif au moment de la validation) |
| `reference` | unique, `WD-{ulid}` |
| `transfer_sequence` | comme `payment_refunds` : n'augmente qu'après un refus définitif de Jèko |
| `provider_transfer_id` | id du transfert Jèko |
| `attempts`, `next_attempt_at`, `last_error` | nouveaux essais |
| `balance_released_at` | date du re-crédit du solde (idempotence du re-crédit) |
| `sent_at` | confirmation du transfert |
| timestamps | |

Historique chauffeur : la liste `drivers/transactions` n'affiche que les types `credit` / `debit`. Le débit à la
demande passe donc par `Driver::debitBalance` (ligne `debit` visible) et le re-crédit par `creditBalance` (ligne
`credit` visible). La transaction `withdrawal` reste la trace technique de la demande (statut), non listée. Plus de
facture ni de `Payment` pour un retrait. *(Mon choix.)*

### 5.2 États

```
REQUESTED ──admin valide──▶ APPROVED ──API envoie──▶ PROCESSING ──Jèko ok──▶ SUCCESSFUL
    │                          ▲  │                       │
    │ admin refuse             │  └─ refus/erreur ────────┴─▶ (nouvel essai : APPROVED + next_attempt_at)
    ▼                          │                                  │ 5 essais
 REJECTED ◀──admin refuse──── FAILED ◀────────────────────────────┘
    │                          │
    │                          └─admin relance──▶ APPROVED (attempts = 0, transfer_sequence + 1)
    ▼
 re-crédit du solde par l'API (balance_released_at)
```

- `REQUESTED` : solde déjà débité, en attente d'un admin.
- `APPROVED` : à envoyer (`next_attempt_at` null ou passé).
- `PROCESSING` : transfert accepté par Jèko, en attente de confirmation.
- `SUCCESSFUL` : final.
- `FAILED` : 5 essais en échec, action admin requise (relancer ou refuser).
- `REJECTED` : final ; l'API re-crédite le solde une seule fois.
- `CANCELLED` : le chauffeur a annulé sa demande tant qu'elle était `REQUESTED` ; re-crédit identique au refus.

Transitions écrites par `ouego_admin` (et uniquement celles-ci), chacune par un `UPDATE … WHERE id = ? AND status =
<attendu>` pour qu'un double clic ou deux admins ne produisent qu'une transition :

- `REQUESTED → APPROVED` (renseigne `reviewed_by`, `reviewed_at`) ;
- `REQUESTED → REJECTED` et `FAILED → REJECTED` (motif obligatoire) ;
- `FAILED → APPROVED` (relance : `attempts = 0`, `next_attempt_at = null`, `transfer_sequence + 1`, `last_error`
  conservé). Avant de relancer, le dashboard affiche : « Vérifiez dans le Dashboard Jèko qu'aucun transfert n'est
  parti pour la référence WD-… ».

Toutes les autres transitions sont faites par l'API.

### 5.3 Demande (API)

`POST /api/v1/drivers/transactions/balance/withdraw` (JWT chauffeur)

```json
{ "amount": 5000, "payment_method": "wave", "phone": "0700000001" }
```

- Une seule demande ouverte à la fois (`REQUESTED`, `APPROVED`, `PROCESSING` ou `FAILED`) : sinon 400 « Vous
  avez déjà un retrait en cours ». Aucune autre règle : tout le solde positif est retirable.
- Frais : `fee_amount = ceil(amount × WITHDRAWAL_FEE_PERCENT / 100) + WITHDRAWAL_FEE_FIXED` (settings, valeurs à
  reprendre du contrat Jèko ; un réglage par moyen possible via `WITHDRAWAL_FEE_PERCENT_<METHOD>` s'il existe).
  `net_amount` doit être ≥ 100, sinon 400 « Montant trop faible après frais ».
- `amount` entier ≥ 100 et ≤ `maxAmount()` de l'opérateur actif ; `payment_method` dans `supportedMethods()` de
  l'opérateur actif ; `phone` : numéro ivoirien valide (10 chiffres, ou `+225` / `225` + 10 chiffres).
- Sous verrou de la ligne `drivers` : refus 400 « Solde insuffisant » si `current_balance < amount`, sinon débit du
  solde, création de la transaction `withdrawal` (`PENDING`) et de la ligne `driver_withdrawals` `REQUESTED`.
- Réponse 200 : la demande (`driver_withdrawals`).
- Opérateur non configuré : 503 comme le paiement. Ancienne app sans `payment_method` / `phone` : 422
  « Veuillez mettre à jour l'application pour effectuer un retrait ».

Autres endpoints chauffeur :

- `GET /api/v1/drivers/withdrawals/quote?amount=5000&payment_method=wave` : `{ amount, fee_amount, net_amount }`,
  pour afficher « Vous recevrez 4 900 F » avant de confirmer.
- `GET /api/v1/drivers/withdrawals` : ses demandes, les plus récentes d'abord, paginées (`skip`, `limit`).
- `PUT /api/v1/drivers/withdrawals/{id}/cancel` : seulement si `REQUESTED` (sinon 400) ; passe `CANCELLED` sous
  verrou, puis re-crédit.

### 5.4 Envoi et suivi (API)

Ajouté à `payments:reconcile`, chaque minute :

1. **Envoyer** les `APPROVED` dus : job `ProcessWithdrawal` (file `database`), verrou de la ligne, `attempts++`,
   appel `transfer` de l'opérateur avec **`net_amount`**.
   - Réponse acceptée → `PROCESSING` (+ `provider_transfer_id`) ; 409 → `PROCESSING` sans id (le webhook le
     rattachera) ; 4xx définitif → nouvel essai avec `transfer_sequence + 1` ; réseau / 5xx / 429 → nouvel essai
     **même référence**.
   - Délais : 5, 15, 30, 60 min ; après 5 essais → `FAILED`, log `critical` « Retrait en échec ».
2. **Relire** les `PROCESSING` : `SUCCESSFUL` (+ `sent_at`, transaction `SUCCESSFUL`), `error` → nouvel essai
   comme ci-dessus. Log `critical` une fois si `PROCESSING` depuis plus de 24 h.
3. **Re-créditer** les `REJECTED` / `CANCELLED` sans `balance_released_at` : sous verrou, crédit du solde, transaction
   `withdrawal` → `FAILED`, `balance_released_at = now()`.

Le webhook `payments/webhook/jeko` (transferts) cherche d'abord un remboursement, puis un retrait (par
`provider_transfer_id` ou par la référence `WD-…-n`), et relit le transfert chez Jèko.

### 5.5 Couche opérateur

Le transfert de `JekoGateway::refund` est extrait en une opération générique du contrat `PaymentGateway` :

- `transfer(recipient phone, method, amount, reference, description)` → résultat `PROCESSING | SUCCESSFUL | FAILED`
  (+ id, + erreur) ;
- `fetchTransferStatus(provider transfer id)`.

`refund` / `fetchRefundStatus` s'appuient dessus ; le comportement des remboursements ne change pas (tests
existants verts). La correspondance `contact_methods` (Orange) s'applique aussi aux retraits.

### 5.6 Notifications et temps réel (chauffeur)

`DriverNotification` + push Firebase, `type = driver_withdrawals`, `data_id` = id de la demande :

| Transition | Titre | Texte |
|---|---|---|
| → `APPROVED` (première fois) | Retrait validé | « Votre retrait de 5 000 F est validé, l'envoi est en cours » |
| → `SUCCESSFUL` | Retrait envoyé | « 4 900 F (5 000 F moins 100 F de frais) ont été envoyés sur votre compte Wave 07 00 00 00 01 » |
| → `REJECTED` | Retrait refusé | « Votre retrait de 5 000 F a été refusé : {motif}. Le montant est revenu sur votre solde » |

`APPROVED` étant écrit par le dashboard, l'API détecte la transition au passage de `payments:reconcile` (colonne
`approved_notified_at`, ou notification envoyée au premier envoi). `FAILED` n'est pas notifié au chauffeur (il
reste « en cours » pour lui, voir 5.8).

Event `withdrawal.status.updated` sur `private-drivers.{driverId}` : `{ withdrawal_id, reference, status, amount }`.

### 5.7 Dashboard (ouego_admin)

Nouvelle ressource Filament **Retraits** :

- Liste : date, chauffeur (nom, téléphone du compte), montant demandé, frais, montant envoyé, moyen, numéro destinataire, statut, admin, motif.
  Filtre par statut, `REQUESTED` et `FAILED` par défaut, badge du nombre en attente dans le menu.
- Fiche : infos ci-dessus + solde actuel du chauffeur + ses 20 dernières transactions, `last_error`, essais,
  référence.
- Actions avec confirmation : **Valider** (`REQUESTED`), **Refuser** (`REQUESTED`, `FAILED` ; motif obligatoire),
  **Relancer** (`FAILED`, avec l'avertissement de 5.2). Chaque action est un update conditionnel ; si la ligne a
  changé entre-temps, message « Cette demande a déjà été traitée ».
- Modèle `DriverWithdrawal` dans `ouego_admin` (lecture + ces seules écritures). Pas de création ni suppression.
- Accès : la ressource est visible par tous les utilisateurs du dashboard, mais les actions **Valider**,
  **Refuser** et **Relancer** sont réservées au rôle `super-admin` (policy Filament sur `DriverWithdrawal`,
  vérifiée côté serveur, pas seulement en masquant les boutons). `reviewed_by` enregistre le super-admin.

### 5.8 Ce que voit le chauffeur

| `status` | Libellé app |
|---|---|
| `REQUESTED` | En attente de validation |
| `APPROVED`, `PROCESSING`, `FAILED` | Envoi en cours |
| `SUCCESSFUL` | Envoyé |
| `REJECTED` | Refusé (+ motif) |
| `CANCELLED` | Annulé |

### 5.9 Bascule et anciennes données

- Anciens retraits en attente (transaction `withdrawal` `CREATED` + `Payment` `INITIATED`, solde jamais débité) :
  une migration de données (ou commande artisan lancée une fois au déploiement) passe la transaction en `FAILED`
  et le `Payment` en `CANCELLED` ; aucun mouvement de solde. Chaque chauffeur concerné reçoit une notification
  « Retrait annulé — Votre demande de retrait de X F a été annulée suite à une mise à jour. Vous pouvez en faire
  une nouvelle depuis l'application. » Compter ces lignes avant le déploiement (requête dans `PAIEMENTS.md`).
- Suppression des routes `payments/webhook` (POST et GET) et de `PaymentAPIController::webhook` /
  `validateTransaction` / `cancelTransaction` / `isWithdrawal`, dans le même déploiement (les anciens retraits sont
  annulés, plus rien n'en dépend).
- `docs/PAIEMENTS.md` (exploitation : procédure pour un retrait `FAILED`) et
  `docs/INTEGRATION_MOBILE_PAIEMENT_JEKO.md` (section retrait) mis à jour.

## 6. Tests attendus

API (`tests/Feature/Payments`, `Http::fake`) :

- demande : solde débité, ligne `REQUESTED` ; solde insuffisant ; deux demandes simultanées ne dépassent pas le
  solde ; validations (moyen, numéro, montant, ancienne app) ; 503 opérateur absent ;
- annulation chauffeur seulement en `REQUESTED`, re-crédit unique ;
- envoi d'un `APPROVED` : `PROCESSING` puis `SUCCESSFUL` (polling et webhook) ; 409 ; 4xx → nouvelle référence ;
  5xx / réseau → même référence ; 5 échecs → `FAILED` + log ;
- `REQUESTED` jamais envoyé ; `REJECTED` re-crédité une seule fois même si reconcile passe deux fois ;
- relance après `FAILED` : nouvelle référence, pas de double envoi ;
- webhook de transfert : retrait trouvé par id et par référence ; remboursements inchangés ;
- notifications et event à chaque transition.

Dashboard : test des actions (update conditionnel, motif obligatoire, deuxième clic sans effet).

## 7. Décisions

- Validation humaine avant envoi, par un super-admin uniquement (porteur du projet).
- Frais Jèko à la charge du chauffeur, déduits du montant envoyé (porteur du projet).
- Anciens retraits en attente annulés (porteur du projet).
- Tout le solde est retirable, sans règle de solde retirable (porteur du projet).
- Moyen et numéro choisis à chaque demande (porteur du projet).
- Dashboard écrit l'état, l'API envoie (porteur du projet).
- *Mes choix, à vérifier :* débit du solde dès la demande et re-crédit en cas de refus/annulation ; nouvelle table
  plutôt que réutiliser `payments` ; annulation possible par le chauffeur tant que non validée ; une seule demande ouverte à la fois ; frais calculés
  par OUEGO à partir de settings (pourcentage + fixe) et figés à la demande ; endpoint de devis des frais ; `FAILED` montré
  « Envoi en cours » au chauffeur ; 5 essais aux délais des remboursements ; ancienne app bloquée par un 422
  explicite ; rôles `admin` et `super-admin` peuvent valider.

## 8. Laissé au builder / ouvert

- Noms exacts des classes, jobs et colonnes, tant que la sémantique ci-dessus est respectée.
- **À fournir avant la mise en service** : les frais de transfert réels du contrat Jèko, par moyen, pour remplir
  les settings `WITHDRAWAL_FEE_*`. Si Jèko facture différemment (palier, par moyen), adapter le calcul en gardant
  `fee_amount` figé à la demande.
