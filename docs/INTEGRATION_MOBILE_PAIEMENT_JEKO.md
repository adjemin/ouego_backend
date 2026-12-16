# Paiement en ligne (Jèko) — intégration dans les apps mobiles

> **Version 1.2 — 30 novembre 2026**

| Version | Date | Ce qui change pour les apps |
|---|---|---|
| **1.2** | 30/11/2026 | [Mode test](#9-tester) : montant fixe encaissé sur l'environnement de test ; afficher le total depuis la facture |
| 1.1 | 30/11/2026 | [Formulaire de retrait](#formulaire-de-retrait) ; erreurs du retrait corrigées (plus de 502) ; écran à ouvrir selon le `type` de notification |
| 1.0 | 30/11/2026 | Première version : paiement d'une commande, recharge et retrait |

**Votre copie n'a pas de numéro de version ?** Cherchez dans le fichier, dans cet ordre : `PAYMENT_TEST_AMOUNT` → 1.2 ;
« Formulaire de retrait » → 1.1 ; sinon 1.0. Le PDF sans numéro de version correspond à la 1.1.

Ce guide s'adresse aux développeurs des apps **client** et **chauffeur**. Il décrit les appels à faire, l'ouverture
de la page de paiement, le retour dans l'app et la façon de connaître le résultat.

Côté serveur (variables, webhook, remboursements) : voir [PAIEMENTS.md](PAIEMENTS.md).
Temps réel (Reverb) : voir [REVERB.md](REVERB.md).

## En bref

1. L'app récupère les moyens de paiement : `GET /api/v1/payments/methods`.
2. Elle démarre le paiement (commande ou recharge) et reçoit un `Payment` avec un `payment_url`.
3. Elle ouvre `payment_url` dans un navigateur : le client paie chez Jèko (Wave, Orange Money…).
4. Jèko renvoie le client sur une page OUEGO qui le redirige vers l'app par deep link.
5. **Le deep link ne prouve pas le paiement.** L'app attend l'event temps réel `payment.status.updated` (ou
   relit l'état par l'API) pour afficher le résultat.

```
App ──PUT orders/{id}/pay──────────────▶ API ──▶ Jèko (création)
 ◀──────────── Payment { payment_url } ──┘
App ──ouvre payment_url──▶ page Jèko ──le client paie──▶ Jèko
                                                         │ webhook signé
Jèko ──redirige──▶ https://<api>/payments/return/{ref}/success
                       └──▶ deep link ouego://payment?reference=…&result=success ──▶ App
API ──Reverb : payment.status.updated { status: SUCCESSFUL }──▶ App   ← fait foi
```

Toutes les réponses suivent le format habituel :

```json
{ "success": true,  "data": { … }, "message": "…" }
{ "success": false, "message": "…" }
```

Les messages d'erreur sont en français et peuvent être affichés tels quels.

---

## 1. Moyens de paiement

```
GET /api/v1/payments/methods
```

Pas d'authentification requise.

```json
{
  "success": true,
  "data": [
    { "code": "wave",   "label": "Wave" },
    { "code": "orange", "label": "Orange Money" },
    { "code": "mtn",    "label": "MTN MoMo" },
    { "code": "moov",   "label": "Moov Money" },
    { "code": "djamo",  "label": "Djamo" }
  ],
  "message": "Moyens de paiement récupérés avec succès"
}
```

- Afficher **uniquement** la liste renvoyée (elle dépend de l'opérateur actif) ; ne pas la coder en dur.
- Envoyer le `code` choisi dans `payment_method` lors du paiement.
- **503** « Le paiement en ligne est momentanément indisponible » : masquer le paiement en ligne et proposer
  l'espèce (commande) ou réessayer plus tard (recharge).

---

## 2. App client — payer une commande

### 2.1 Créer la commande en mode « en ligne »

À la création (`POST /api/v1/orders/create`), envoyer `payment_method_code` :

| Valeur | Effet |
|---|---|
| `cash` | paiement en espèces, parcours inchangé |
| `online` | paiement en ligne obligatoire **avant** la recherche de chauffeur |

Une commande en ligne reste `initiated` tant qu'elle n'est pas payée. `PUT orders/{id}/confirm` et
`PUT orders/{id}/perform_driver_lookup` répondent **400** « Veuillez d'abord payer la commande » tant que la facture
n'est pas payée. **L'app ne doit pas appeler `confirm` après un paiement en ligne** : la recherche de chauffeur
démarre automatiquement dès que le paiement est confirmé.

### 2.2 Lancer le paiement

```
PUT /api/v1/orders/{id}/pay
Authorization: Bearer <jwt client>
Content-Type: application/json

{ "payment_method": "wave" }
```

Réponse 200 (`data` = le paiement, champs utiles) :

```json
{
  "success": true,
  "data": {
    "id": 812,
    "invoice_id": 4521,
    "payment_reference": "OUEGO-01JF3K8Z5W6Q2M9T7XRB4C1N0D",
    "payment_method_code": "wave",
    "amount": 15000,
    "currency_code": "XOF",
    "status": "PENDING",
    "is_waiting": true,
    "is_completed": false,
    "provider": "jeko",
    "payment_url": "https://pay.jeko.africa/…",
    "expires_at": "2026-11-30T10:45:00.000000Z"
  },
  "message": "Paiement enregistré avec succès"
}
```

- Conserver `payment_reference` et `id` : ils identifient le paiement dans l'event temps réel et le deep link.
- Ouvrir `payment_url` (voir §4).
- **Cas particulier — facture à 0 F** (remise totale) : `status` vaut déjà `SUCCESSFUL` et `payment_url` est
  `null`. Ne rien ouvrir, passer directement à l'écran « recherche de chauffeur ».
- **Rappel idempotent** : rappeler `pay` avec le **même** moyen tant que le paiement est en attente renvoie le même
  paiement et le même `payment_url` (pas de double paiement en cas de double tap ou de retour arrière). Changer de
  moyen crée un nouveau paiement.

Erreurs :

| Code | Message | Conduite à tenir |
|---|---|---|
| 422 | « Le champ payment_method est obligatoire » | bug app |
| 400 | « Cette commande se paie en espèces » | la commande a été créée en `cash` |
| 400 | « Cette commande ne peut plus être payée » | commande close/annulée : revenir à l'accueil |
| 400 | « Facture déjà payée » | rafraîchir la commande, elle est déjà payée |
| 400 | « Moyen de paiement non supporté » | recharger `payments/methods` |
| 400 | « Montant trop élevé pour le paiement en ligne, veuillez payer en espèces » | plafond Jèko (2 000 000 F) |
| 404 | « Commande introuvable » / « Facture introuvable » | — |
| 502 | « Le service de paiement n'a pas répondu, veuillez réessayer » | proposer « Réessayer » |
| 503 | « Le paiement en ligne est momentanément indisponible » | proposer l'espèce |

### 2.3 Délai de paiement

- Un paiement non finalisé passe `EXPIRED` après **30 minutes**. L'app peut alors relancer `pay`.
- Une commande en ligne **non payée** après le délai `ONLINE_ORDER_PAYMENT_TIMEOUT_MINUTES` (30 min par défaut),
  sans paiement en cours, est **annulée automatiquement** ; le client reçoit la notification
  « Commande annulée : paiement non reçu ».

### 2.4 Après le paiement

Une fois le paiement `SUCCESSFUL` :

- la facture de la commande passe `PAID` ;
- la commande passe en `performer_lookup` (recherche de chauffeur) ;
- le client reçoit l'event `payment.status.updated`, puis `order.status.updated`, et une notification
  « Paiement reçu, recherche de chauffeur en cours ».

Si `FAILED` ou `EXPIRED` : la commande reste `initiated`, proposer de payer à nouveau (même ou autre moyen) ou
d'annuler.

### 2.5 Aucun chauffeur trouvé

`performer_not_found` n'est plus un état final pour une commande payée : la commande reste ouverte. Proposer :

- **Relancer la recherche** : `PUT /api/v1/orders/{id}/perform_driver_lookup` — **sans nouveau paiement** ;
- **Annuler** : `PUT /api/v1/orders/{id}/cancel` — la commande est remboursée (§2.6).

### 2.6 Annulation et remboursement

`PUT /api/v1/orders/{id}/cancel` sur une commande payée en ligne :

- la commande passe `cancelled_with_payment`, la facture `REFUNDED` ;
- le remboursement **intégral** part automatiquement par Mobile Money vers le numéro qui a payé ;
- il peut prendre de quelques minutes à plus d'une heure (nouvelles tentatives automatiques) ;
- une fois effectué, le client reçoit la notification « Remboursement effectué — Votre paiement de 15 000 F a été
  remboursé » (`type = orders`, `data_id` = id de la commande).

Message conseillé à l'annulation : « Votre commande est annulée. Le remboursement de X F est en cours vers votre
compte <moyen>. »

---

## 3. App chauffeur — recharger le portefeuille

```
POST /api/v1/drivers/transactions/balance/deposit
Authorization: Bearer <jwt chauffeur>
Content-Type: application/json

{ "amount": 5000, "payment_method": "orange" }
```

- `amount` : entier en F CFA, **minimum 100**.
- Le portefeuille crédité est toujours celui du chauffeur connecté (un `driver_id` envoyé est ignoré).
- Réponse : le même objet `Payment` qu'au §2.2, avec `payment_url` à ouvrir.

Erreurs : 422 « Données invalides », puis les mêmes 400 / 502 / 503 qu'au §2.2.

Résultat :

| Paiement | Recharge (transaction `deposit`) | Solde |
|---|---|---|
| `SUCCESSFUL` | `SUCCESSFUL` | crédité |
| `FAILED` / `EXPIRED` | `FAILED` | inchangé |

Après un `SUCCESSFUL`, rafraîchir le profil chauffeur pour afficher le nouveau solde.

### 3.1 Retrait

Le chauffeur retire son solde vers un compte Mobile Money. Le solde est **débité dès la demande**, un
administrateur OUEGO valide ou refuse, puis l'argent est envoyé par transfert. Pas de page de paiement ni de deep
link : tout se suit par l'API, l'event temps réel et les notifications. Un chauffeur n'a **qu'un retrait en cours**
à la fois.

#### Formulaire de retrait

| Champ | Contenu | Règle côté app |
|---|---|---|
| Solde disponible | `current_balance` du profil chauffeur | affiché en haut ; rafraîchi à l'ouverture de l'écran |
| Montant | saisi par le chauffeur, en F CFA, entier | ≥ 100 et ≤ min(solde, 2 000 000 F) |
| Moyen | liste de `GET /api/v1/payments/methods` (§1) | obligatoire ; ne pas coder la liste en dur |
| Numéro qui reçoit l'argent | **pré-rempli avec le numéro du compte chauffeur**, modifiable | obligatoire ; 10 chiffres ivoiriens (voir « Demander un retrait ») |
| Récapitulatif | résultat du devis : frais et montant reçu | « 150 F de frais, vous recevrez 9 850 F » |

Comportement :

1. À l'ouverture : relire la liste des retraits (`GET drivers/withdrawals`). Si un retrait est `REQUESTED`,
   `APPROVED`, `PROCESSING` ou `FAILED`, ne pas proposer le formulaire : afficher le retrait en cours (et le bouton
   « Annuler » s'il est `REQUESTED`).
2. À chaque changement de montant ou de moyen (avec un léger délai de saisie) : appeler le devis ci-dessous et
   mettre à jour le récapitulatif.
3. Désactiver « Confirmer » tant que le montant est hors limites, que le moyen ou le numéro manque, ou que
   `net_amount` du devis est **inférieur à 100 F** (le serveur refuserait avec « Montant trop faible après frais »).
4. Avant l'envoi, demander confirmation : montant débité, frais, montant reçu, moyen et numéro.
5. Après la réponse 200 : rafraîchir le solde (déjà débité) et afficher le retrait « En attente de validation ».

#### Devis des frais

```
GET /api/v1/drivers/withdrawals/quote?amount=10000&payment_method=wave
Authorization: Bearer <jwt chauffeur>
```

```json
{ "success": true, "data": { "amount": 10000, "fee_amount": 150, "net_amount": 9850 }, "message": "Frais de retrait" }
```

`net_amount` est ce que le chauffeur recevra. L'afficher avant la confirmation (« 150 F de frais, vous recevrez
9 850 F »). Le devis n'est qu'indicatif : les frais sont figés à la demande. Le devis **ne vérifie ni le moyen, ni
le solde, ni le minimum net** : il peut renvoyer un `net_amount` inférieur à 100 F sans erreur ; c'est à l'app de
bloquer la confirmation dans ce cas. Erreur : 422 « Données invalides »
(`amount` < 100 ou `payment_method` absent).

#### Demander un retrait

```
POST /api/v1/drivers/transactions/balance/withdraw
Authorization: Bearer <jwt chauffeur>
Content-Type: application/json

{ "amount": 10000, "payment_method": "wave", "phone": "07 00 00 00 01" }
```

- `amount` : entier en F CFA, **minimum 100**, au plus le solde.
- `payment_method` : un `code` de `GET /api/v1/payments/methods` (§1).
- `phone` : numéro ivoirien à 10 chiffres ; les formats `+225…`, `00225…`, `225…`, avec espaces, points, tirets ou parenthèses,
  sont acceptés. Le serveur le normalise en `+225XXXXXXXXXX`.
- Le portefeuille est toujours celui du chauffeur connecté (un `driver_id` envoyé est ignoré).

Réponse 200, `message` « Demande de retrait enregistrée », `data` = le retrait :

```json
{
  "id": 37,
  "driver_id": 12,
  "amount": 10000,
  "fee_amount": 150,
  "net_amount": 9850,
  "currency_code": "XOF",
  "payment_method": "wave",
  "recipient_phone": "+2250700000001",
  "status": "REQUESTED",
  "reference": "WD-01JF3K8Z5W6Q2M9T7XRB4C1N0D",
  "created_at": "2026-11-30T10:00:00.000000Z"
}
```

Rafraîchir le solde du chauffeur : il est déjà débité.

Erreurs :

| Code | Message | Conduite à tenir |
|---|---|---|
| 422 | « Veuillez mettre à jour l'application pour effectuer un retrait » | ancienne version d'app (`payment_method` ou `phone` absent) : inviter à mettre à jour |
| 422 | « Données invalides » | `amount` absent, non numérique ou < 100 : bug app (un `payment_method` ou `phone` absent donne le message précédent) |
| 422 | « Numéro de téléphone invalide » | demander de corriger le numéro |
| 400 | « Moyen de paiement non supporté » | recharger `payments/methods` |
| 400 | « Montant trop élevé pour un retrait » | plafond de l'opérateur (2 000 000 F) |
| 400 | « Montant trop faible après frais » | net inférieur à 100 F : proposer un montant plus élevé |
| 400 | « Vous avez déjà un retrait en cours » | afficher le retrait en cours (liste ci-dessous) |
| 400 | « Solde insuffisant » | rafraîchir le solde |
| 503 | « Le paiement en ligne est momentanément indisponible » | réessayer plus tard |

La demande n'appelle pas Jèko (l'envoi a lieu après validation) : elle ne renvoie jamais de 502.

#### Lister les retraits

```
GET /api/v1/drivers/withdrawals?limit=20&skip=0
Authorization: Bearer <jwt chauffeur>
```

`limit` (1 à 100, 20 par défaut) et `skip` (0 par défaut) ; du plus récent au plus ancien. `data` est un tableau de
retraits (même forme que ci-dessus, avec `rejection_reason` renseigné pour un refus). Message : « Retraits
récupérés avec succès ». Utiliser cette liste au démarrage et après chaque event pour l'écran d'historique.

#### Annuler un retrait

```
PUT /api/v1/drivers/withdrawals/{id}/cancel
Authorization: Bearer <jwt chauffeur>
```

Possible **uniquement** tant que le retrait est `REQUESTED` (pas encore validé). Le solde est re-crédité. Réponse
200 « Retrait annulé » avec le retrait (`status: "CANCELLED"`).

| Code | Message |
|---|---|
| 404 | « Retrait introuvable » (inexistant ou d'un autre chauffeur) |
| 400 | « Ce retrait ne peut plus être annulé » |

Masquer le bouton « Annuler » dès que le statut n'est plus `REQUESTED`.

#### Statuts et libellés

| `status` | Libellé à afficher | Détail |
|---|---|---|
| `REQUESTED` | En attente de validation | annulable |
| `APPROVED`, `PROCESSING`, `FAILED` | Envoi en cours | ne pas distinguer ces trois états ; `FAILED` est un incident traité par l'équipe OUEGO |
| `SUCCESSFUL` | Envoyé | final |
| `REJECTED` | Refusé | afficher `rejection_reason` ; le montant est revenu sur le solde |
| `CANCELLED` | Annulé | final, solde re-crédité |

Tant que le statut est `REQUESTED`, `APPROVED`, `PROCESSING` ou `FAILED`, le retrait est « en cours » et bloque une
nouvelle demande.

#### Temps réel : `withdrawal.status.updated`

Envoyé à chaque changement de statut sur `private-drivers.{driverId}` (auth : `POST /api/v1/drivers/broadcasting/auth`,
comme au §5) :

```json
{ "withdrawal_id": 37, "reference": "WD-01JF3K8Z5W6Q2M9T7XRB4C1N0D", "status": "SUCCESSFUL", "amount": 10000 }
```

Avec Laravel Echo : `.listen('.withdrawal.status.updated', …)`. Faire correspondre par `withdrawal_id`, mettre à
jour l'écran et rafraîchir le solde. Un event n'est pas garanti : relire la liste au retour au premier plan.

#### Notifications (`type = driver_withdrawals`, `data_id` = id du retrait)

| Titre | Quand |
|---|---|
| « Retrait validé » | un administrateur a validé : « Votre retrait de 10 000 F est validé, l'envoi est en cours » |
| « Retrait envoyé » | transfert abouti : « 9 850 F (10 000 F moins 150 F de frais) ont été envoyés sur votre compte Wave 07 00 00 00 01 » (sans frais : « 10 000 F ont été envoyés … ») |
| « Retrait refusé » | « Votre retrait de 10 000 F a été refusé : <motif>. Le montant est revenu sur votre solde » |

Au tap, retrouver le retrait dans la liste (`GET drivers/withdrawals`) par son id (`data_id`) — il n'existe pas
d'endpoint de détail. Une annulation par le chauffeur ne génère pas de notification.

Cas particulier : à la mise en service, les anciens retraits en attente sont annulés et le chauffeur reçoit la
notification « Retrait annulé » (`type = transactions`) l'invitant à refaire une demande.

---

## 4. Ouvrir la page de paiement et revenir dans l'app

### 4.1 Ouverture

Ouvrir `payment_url` dans un **navigateur intégré système** :

- Android : Custom Tabs ;
- iOS : `SFSafariViewController` / `ASWebAuthenticationSession` ;
- Flutter : `url_launcher` (`LaunchMode.externalApplication` ou `inAppBrowserView`) ou `flutter_custom_tabs`.

Éviter une WebView embarquée : la page Jèko peut basculer vers l'app de l'opérateur (Wave, Orange Money…), ce qui
fonctionne mal dans une WebView.

### 4.2 Retour

Après le paiement, Jèko redirige vers :

```
https://<domaine-api>/payments/return/{payment_reference}/success
https://<domaine-api>/payments/return/{payment_reference}/error
```

Cette page redirige aussitôt vers le deep link de l'app (bouton « Retourner dans l'application » en secours) :

```
<APP_PAYMENT_RETURN_DEEPLINK_CUSTOMER>?reference=OUEGO-01JF…&result=success   (app client)
<APP_PAYMENT_RETURN_DEEPLINK_DRIVER>?reference=OUEGO-01JF…&result=error       (app chauffeur)
```

Les schémas exacts (ex. `ouego://payment`, `ouegodriver://payment`) sont à **convenir avec l'équipe backend**, qui les
renseigne dans les variables `APP_PAYMENT_RETURN_DEEPLINK_CUSTOMER` / `APP_PAYMENT_RETURN_DEEPLINK_DRIVER`. Chaque
app doit déclarer son schéma (Android : `intent-filter` ; iOS : `CFBundleURLTypes`).

### 4.3 Ce que signifie le deep link

`result=success` signifie seulement que Jèko a renvoyé le client sur l'URL de succès. **Ne jamais créditer ni
afficher « Paiement réussi » sur cette seule base.** À la réception du deep link :

1. fermer le navigateur, afficher « Vérification du paiement… » ;
2. attendre l'event `payment.status.updated` (§5) ou relire l'état par l'API (§6) ;
3. afficher le résultat selon le `status` reçu.

L'utilisateur peut aussi fermer le navigateur sans payer, ou revenir dans l'app manuellement : l'app doit gérer le
retour au premier plan (`resume`) de la même façon que le deep link.

---

## 5. Résultat en temps réel (Reverb)

Event `payment.status.updated`, envoyé quand un paiement atteint un état final :

| App | Canal | Endpoint d'auth |
|---|---|---|
| Client (paiement de commande) | `private-customers.{customerId}` | `POST /api/v1/broadcasting/auth` |
| Chauffeur (recharge) | `private-drivers.{driverId}` | `POST /api/v1/drivers/broadcasting/auth` |

Payload :

```json
{
  "payment_id": 812,
  "reference": "OUEGO-01JF3K8Z5W6Q2M9T7XRB4C1N0D",
  "status": "SUCCESSFUL",
  "invoice_id": 4521,
  "order_id": 1290
}
```

- `order_id` vaut `null` pour une recharge chauffeur.
- Faire correspondre l'event au paiement en cours par `reference` (ou `payment_id`).
- Avec Laravel Echo : `.listen('.payment.status.updated', …)` (point initial, l'event utilise `broadcastAs`).
- Configuration de la connexion (clé, hôte, auth `Bearer`) : voir [REVERB.md](REVERB.md#intégration-côté-apps).

S'abonner au canal **avant** d'ouvrir `payment_url` pour ne pas manquer l'event.

Le canal `private-drivers.{driverId}` porte aussi l'event `withdrawal.status.updated` (retraits, voir §3.1) :
`{ withdrawal_id, reference, status, amount }`.

---

## 6. Repli sans temps réel (polling)

Si le WebSocket est indisponible ou si aucun event n'arrive dans les ~10 s après le retour dans l'app :

**App client** — relire la commande :

```
GET /api/v1/orders/{id}/info
Authorization: Bearer <jwt client>
```

| `data.invoice.status` | `data.status` | Interprétation |
|---|---|---|
| `PAID` | `performer_lookup`, `accepted`… | paiement confirmé |
| `UNPAID` | `initiated` | pas encore confirmé (ou échoué) : relire, puis proposer de repayer |
| `REFUNDED` | `cancelled_with_payment` | commande annulée et remboursée |
| — | `cancelled` | commande annulée (délai de paiement dépassé) |

**App chauffeur** — relire le profil et son solde.

Polling conseillé : toutes les 3 s pendant 1 min, puis toutes les 10 s jusqu'à 5 min, puis bouton « Actualiser ».
Le serveur continue de vérifier le paiement auprès de Jèko (chaque minute pendant 10 min, puis toutes les 5 min
jusqu'à 30 min) : un paiement validé tardivement sera pris en compte et notifié.

---

## 7. Statuts d'un paiement

| `status` | Final | Affichage conseillé |
|---|---|---|
| `PENDING` | non | « Paiement en attente de confirmation » |
| `SUCCESSFUL` | oui | « Paiement reçu » |
| `FAILED` | oui | « Le paiement n'a pas abouti. Réessayer ? » |
| `EXPIRED` | oui | « Le délai de paiement est dépassé. Réessayer ? » |

Un paiement final ne change plus. Un nouvel essai crée un nouveau paiement (nouvelle `payment_reference`).

Si de l'argent est débité sur un paiement marqué `FAILED`/`EXPIRED` (paiement tardif, montant incomplet), le
serveur le rembourse automatiquement : le client reçoit la notification « Remboursement effectué ».

---

## 8. Notifications liées au paiement

| Titre | Quand | `type` / `data_id` |
|---|---|---|
| « Paiement reçu » | commande payée, recherche lancée | `orders` / id commande |
| « Commande annulée » (« paiement non reçu ») | délai de paiement dépassé | `orders` / id commande |
| « Remboursement effectué » (client) | remboursement confirmé | `orders` / id commande |
| « Remboursement effectué » (chauffeur, push) | recharge remboursée | `payment_refunds` / id remboursement |
| « Retrait validé » / « Retrait envoyé » / « Retrait refusé » (chauffeur) | étapes d'un retrait (§3.1) | `driver_withdrawals` / id retrait |

Au tap, selon le `type` :

- `orders` : ouvrir le détail de la commande (`data_id` = id de la commande) ;
- `driver_withdrawals` : retrouver le retrait dans `GET drivers/withdrawals` (`data_id` = id du retrait, voir §3.1) ;
- `payment_refunds` : ouvrir l'historique du portefeuille (`data_id` = id du remboursement, pas d'écran de détail) ;
- `transactions` (« Retrait annulé » à la mise en service) : ouvrir l'écran de retrait.

---

## 9. Tester

Jèko n'a **pas de sandbox** : les tests se font avec de vrais petits montants (recharge de 100 F, petite commande).

Sur l'environnement de test, le serveur peut être en **mode test** (`PAYMENT_TEST_AMOUNT`) : chaque paiement est
alors encaissé pour un petit montant fixe (ex. 100 F), quel que soit le total de la commande. Rien ne change côté
app : la page Jèko affiche simplement ce montant. Le `amount` du `Payment` renvoyé est le montant réellement
demandé ; afficher le total de la commande à partir de la facture, pas du paiement.

Checklist app :

- [ ] Liste des moyens issue de `payments/methods` ; 503 → paiement en ligne masqué
- [ ] Paiement Wave réussi → retour par deep link → « Paiement reçu » via l'event
- [ ] Paiement abandonné (navigateur fermé) → l'app reste cohérente, `pay` relançable
- [ ] Paiement refusé → `result=error` → proposer un nouvel essai
- [ ] Double tap sur « Payer » → un seul paiement (même `payment_url`)
- [ ] App tuée pendant le paiement → à la réouverture, l'état est relu (§6)
- [ ] Commande payée puis annulée → message de remboursement, notification reçue
- [ ] `performer_not_found` → relancer la recherche sans repayer
- [ ] Recharge chauffeur 100 F → solde crédité
- [ ] Retrait : devis, demande, annulation en `REQUESTED`, refus (motif affiché), envoi (notification), `withdrawal.status.updated`
- [ ] Facture à 0 F → pas de page de paiement, recherche lancée directement
