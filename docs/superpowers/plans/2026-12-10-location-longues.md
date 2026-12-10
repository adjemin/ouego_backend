# Location avec chauffeur, étape 2 (longues locations) — plan de développement

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ouvrir le nouveau parcours de location à toutes les durées : paiement par périodes de 7 jours, fin sur
impayé, arrêt, prolongation, versement par période et politiques d'annulation.

**Architecture:** Un échéancier `rental_periods` (une ligne = une facture, un paiement, au plus un remboursement, au plus
un versement) ajouté sous `rentals`, qui garde les totaux de la location entière. Les nouvelles règles vivent dans
`app/Rentals/` à côté de celles de l'étape 1 ; `rentals:process` applique les échéances et les décisions écrites par le
dashboard, qui n'appelle jamais l'API.

**Tech Stack:** Laravel 10, PostgreSQL/PostGIS (contraintes d'exclusion `btree_gist`), PHPUnit ; `ouego_admin` :
Filament 3, tests sqlite en mémoire.

**Spec:** `docs/superpowers/specs/2026-12-10-location-longues-design.md` (et celle de l'étape 1,
`docs/superpowers/specs/2026-12-07-location-annonces-reservation-design.md`).

## Global Constraints

- Jamais de `git commit` ni de `git push` : chaque étape « Commit » donne la commande `git add` et le message, sans
  ligne Co-Authored-By ; l'utilisateur committe lui-même. Branches créées par l'utilisateur.
- Tests uniquement sur la base locale `127.0.0.1:5435/ouego_test` (`docker compose -f docker-compose.test.yml up -d --wait`),
  jamais sur la base du `.env` (Railway). Pas de `migrate:fresh` ni de `db:wipe` sans accord explicite.
- Montants en XOF entiers ; un prix envoyé par l'app n'est jamais repris (l'app envoie un montant attendu, 409 s'il diffère).
- Périodes de 7 jours à partir du premier jour (`RentalMarketplace::PERIOD_DAYS = 7`), la dernière plus courte.
- Date limite d'une période suivante : la veille de son premier jour à **18:00** ; rappels à **10:00**, 3 jours puis
  1 jour avant son premier jour.
- Politiques : `flexible` 24 h / 10 % gardés ; `standard` 48 h / 30 % ; `strict` 168 h / 50 %. Défaut `standard`.
- Commission une seule fois (période 1) ; livraison aller-retour sur la période 1 seulement ; une prolongation n'ajoute
  ni l'une ni l'autre.
- Versement d'une période 24 h après sa fin (minuit après son dernier jour, 07:00 pour `night`/`double`).
- Arrêt : jours payés **après le jour de l'arrêt** remboursés, livraison jamais ; un remboursement par paiement, plafonné
  à la somme encaissée.
- Prolongation : réponse du chauffeur sous 2 h ; une seule demande en attente ; durée totale ≤ `max_days`.
- Messages d'erreur en français, format `RentalRefused` de l'étape 1.
- Les tests existants (courses, agrégats, anciennes locations, étape 1) passent sans être modifiés, sauf ceux dont la
  règle change explicitement (limite de 7 jours, `LegacyRentalGateTest`).

## Rulings du plan

- Une période a un seul prix par jour : une prolongation à un autre prix forme sa propre période au lieu de compléter
  la dernière (la spec, §9, ne prévoyait pas ce cas). Coût si faux : une période courte de plus dans l'échéancier.

## Review Focus

1. Paiement Jèko confirmé pour une période déjà annulée (location arrêtée ou terminée sur impayé entre-temps) : la
   période reste annulée et le client est remboursé à 100 % — test dans la tâche 4.
2. Reprise des locations de l'étape 1 déjà annulées et remboursées : aucune ne déclenche un second remboursement
   (`payment_refunds` déjà présent pour ce paiement) — test dans la tâche 1.
3. Prolongation à un prix d'annonce plus élevé dont la première période ajoutée dépasse le plafond Jèko : refusée avant
   toute écriture — test dans la tâche 9.
4. Arrêt demandé alors qu'un paiement de la période suivante est en cours chez l'opérateur : la période est annulée ; si
   le paiement réussit ensuite, il est remboursé — test dans la tâche 8.
5. Créneau `night` : la fin d'une période est à 07:00 le lendemain ; versement et date limite de la période suivante ne
   se chevauchent pas mal (date limite = veille du premier jour à 18:00, indépendante du créneau) — test dans la tâche 6.

---

## Fichiers

**`ouego_backend`**

| Fichier | Rôle |
|---|---|
| `database/migrations/2026_12_10_000001_create_rental_periods.php` | Tables `rental_periods`, `rental_extensions`, `rental_stop_requests` ; colonnes ajoutées ; reprise |
| `app/Models/RentalPeriod.php`, `RentalExtension.php`, `RentalStopRequest.php` | Modèles |
| `app/Rentals/CancellationPolicy.php` | Seuils des trois politiques |
| `app/Rentals/RentalSchedule.php` | Découpage en périodes, création des périodes et de leurs factures |
| `app/Rentals/RentalPeriods.php` | Paiement d'une période, fin sur impayé, rappels |
| `app/Rentals/RentalStop.php` | Arrêt client, demande du chauffeur, application des décisions du dashboard |
| `app/Rentals/RentalExtensions.php` | Prolongations |
| `app/Rentals/RentalBooking.php`, `RentalCancellation.php`, `RentalPayouts.php`, `RentalFulfilment.php`, `RentalAvailability.php`, `RentalOffer.php`, `RentalQuote.php`, `RentalNotifier.php`, `RentalMarketplace.php` | Adaptés |
| `app/Console/Commands/ProcessRentals.php` | Nouvelles échéances |
| `app/Http/Controllers/API/RentalAPIController.php`, `DriverRentalAPIController.php`, `routes/api.php`, `app/Http/Requests/API/*`, `app/Http/Resources/Rentals/*` | API |
| `tests/Feature/Rentals/*` | Un fichier de test par tâche (noms ci-dessous) |

**`ouego_admin`**

| Fichier | Rôle |
|---|---|
| `app/Models/RentalPeriod.php`, `RentalExtension.php`, `RentalStopRequest.php`, `Rental.php` | Modèles et relations |
| `app/Services/RentalPayoutReview.php` | Annuler et rembourser par période |
| `app/Services/RentalStopReview.php` | Arrêt par un admin, décision sur une demande du chauffeur |
| `app/Filament/Resources/RentalResource/RelationManagers/PeriodsRelationManager.php`, `PayoutsRelationManager.php`, `ExtensionsRelationManager.php` | Échéancier, versements, prolongations |
| `app/Filament/Resources/RentalStopRequestResource.php` (+ `Pages/ListRentalStopRequests.php`) | Demandes d'arrêt |
| `tests/Concerns/CreatesRentalSchema.php`, `tests/Feature/*` | Schéma sqlite et tests |

---

## Tâches `ouego_backend`

### Task 1: Schéma, modèles et reprise des locations existantes

**Files:**
- Create: `database/migrations/2026_12_10_000001_create_rental_periods.php`, `app/Models/RentalPeriod.php`, `app/Models/RentalExtension.php`, `app/Models/RentalStopRequest.php`
- Modify: `app/Models/Rental.php`, `app/Models/RentalPayout.php`, `app/Models/RentalListing.php`, `app/Models/Invoice.php`
- Test: `tests/Feature/Rentals/RentalPeriodSchemaTest.php`

**Interfaces:**
- Produces:
  - `rental_periods` : `id, rental_id (fk cascade), sequence, start_date, end_date, days, unit_price, rental_amount, delivery_amount default 0, commission_amount default 0, amount, due_at, status, invoice_id null, payment_id null, refund_amount default 0, reminded_72h_at, reminded_24h_at, timestamps` ; unique `(rental_id, sequence)`.
  - `RentalPeriod::UNPAID|PAID|CANCELLED` ; `RentalPeriod::endsAt(): Carbon` (même règle que `Rental::endsAt`, appliquée à sa `end_date` et au `shift` de la location) ; relations `rental()`, `invoice()`, `payment()`, `payout(): HasOne`.
  - `rental_extensions` : `id, rental_id, previous_end_date, new_end_date, days, unit_price, amount, status, respond_by, answered_at, timestamps` ; `RentalExtension::PENDING|ACCEPTED|REFUSED|EXPIRED|CANCELLED`.
  - `rental_stop_requests` : `id, rental_id, requested_by ('driver'|'admin'), requester_id, reason, status, apply_penalty bool default true, decided_by null, decided_at null, decision_reason null, applied_at null, timestamps` ; `RentalStopRequest::PENDING|APPROVED|REFUSED|WITHDRAWN`.
  - `rentals` + `cancellation_policy` (string, défaut `standard`), `stop_day` (date null), `stopped_at`, `stopped_by` (`customer|driver|admin`), `stop_reason`.
  - `rental_listings` + `cancellation_policy` (string, défaut `standard`).
  - `rental_payouts` + `rental_period_id` (null, unique) ; `invoices` + `rental_period_id` (null).
  - `Rental` : `periods(): HasMany` (ordre `sequence`), `extensions(): HasMany`, `stopRequests(): HasMany`, `invoices(): HasMany` (remplace `invoice()` partout, sauf `invoice()` gardé = facture de la période 1).
- Reprise, dans la migration : pour chaque location, une période 1 aux dates, `days`, `unit_price`, `rental_amount`, `delivery_amount`, `commission_amount` de la location, `amount = total_amount`, `due_at = payment_expires_at`, `invoice_id` = sa facture, `payment_id`, `refund_amount` ; statut `PAID` si `payment_id`, sinon `CANCELLED` si la location est annulée, sinon `UNPAID`. Puis `invoices.rental_period_id` et `rental_payouts.rental_period_id` renseignés. `down()` supprime tout ce qui est ajouté.

- [ ] **Step 1: Écrire les tests**
  - `test_existing_rentals_get_one_period_matching_their_amounts` : une location `CLOSED` de 3 jours, payée 174 000, avec versement 169 000 → après `artisan migrate`, une période `sequence = 1`, `amount = 174000`, `status = PAID`, `payment_id` et `invoice_id` repris, versement rattaché.
  - `test_backfilled_refunded_rental_is_not_refunded_again` : location annulée, `refund_amount = 174000`, `payment_refunds` présent → `artisan rentals:process` ne crée aucun nouveau `payment_refunds` (Review Focus 2).
  - `test_two_periods_cannot_share_a_sequence` : insertion en double → `QueryException`.
  - Les tests de reprise exécutent la migration sur des données insérées avant (`migrate:rollback --step=1` puis `migrate`) — rollback limité à cette migration, sur la base de test.
- [ ] **Step 2: Lancer et voir échouer** — `php artisan test --filter=RentalPeriodSchemaTest` → FAIL (table absente).
- [ ] **Step 3: Écrire migration et modèles.**
- [ ] **Step 4: Lancer** — `php artisan test --filter=RentalPeriodSchemaTest` puis `php artisan test --filter=Rentals` → PASS.
- [ ] **Step 5: Commit (utilisateur)** — `git add database/migrations app/Models tests/Feature/Rentals/RentalPeriodSchemaTest.php` ; message `feat(location): échéancier des locations et reprise des réservations existantes`.

### Task 2: Politiques d'annulation, durées longues, fin de l'ancien parcours

**Files:**
- Create: `app/Rentals/CancellationPolicy.php`
- Modify: `app/Rentals/RentalMarketplace.php`, `app/Http/Requests/API/SaveRentalListingRequest.php`, `app/Rentals/ListingService.php`, `app/Http/Requests/API/RentalNeedRequest.php`, `app/Http/Controllers/API/OrderAPIController.php:~160-185`, `app/Http/Resources/Rentals/DriverListingResource.php`, `ListingDetailResource.php`, `ListingCardResource.php`
- Test: `tests/Feature/Rentals/CancellationPolicyTest.php`, `tests/Feature/Rentals/LegacyRentalGateTest.php` (mis à jour)

**Interfaces:**
- Produces: `CancellationPolicy::ALL = ['flexible','standard','strict']`, `CancellationPolicy::freeHours(string $policy): int` (24/48/168), `CancellationPolicy::keptPercent(string $policy): int` (10/30/50). `RentalMarketplace::PERIOD_DAYS = 7` (remplace `MAX_DAYS`).
- `SaveRentalListingRequest` : `cancellation_policy` `in:flexible,standard,strict` ; `min_days` `between:1,365`. Changer la politique incrémente `revision` sans repasser en validation (même traitement que le prix).
- `orders/create` : parcours ouvert → refuse toute ligne `Service::LOCATION`, quelle que soit la durée (même message qu'aujourd'hui). `RentalNeedRequest` accepte toutes les durées.

- [ ] **Step 1: Tests**
  - `test_policy_thresholds` : `freeHours('strict') === 168`, `keptPercent('flexible') === 10`, etc.
  - `test_driver_sets_the_cancellation_policy_without_new_review` : annonce publiée, `PUT … {cancellation_policy: strict}` → statut toujours `PUBLISHED`, `revision` + 1.
  - `test_unknown_policy_is_rejected` → 422.
  - `test_min_days_can_exceed_seven` : `min_days = 10` accepté.
  - `LegacyRentalGateTest` : une location de 20 jours via `orders/create` est refusée quand le parcours est ouvert, acceptée quand il est fermé.
  - `test_search_accepts_twenty_days` : `rental-listings/search` sur 20 jours → 200.
- [ ] **Step 2: Voir échouer** — `php artisan test --filter='CancellationPolicyTest|LegacyRentalGateTest'`.
- [ ] **Step 3: Implémenter.** La politique est exposée dans les trois resources d'annonce (`cancellation_policy`).
- [ ] **Step 4: Lancer** — mêmes filtres puis `--filter=Rentals` → PASS.
- [ ] **Step 5: Commit (utilisateur)** — `feat(location): politiques d'annulation et locations de plus de 7 jours`.

### Task 3: Réservation découpée en périodes

**Files:**
- Create: `app/Rentals/RentalSchedule.php`
- Modify: `app/Rentals/RentalQuote.php`, `app/Rentals/RentalOffer.php`, `app/Rentals/RentalBooking.php` (`store`, `assertOffer`), `app/Http/Resources/Rentals/ListingCardResource.php`, `ListingDetailResource.php`
- Test: `tests/Feature/Rentals/RentalScheduleTest.php`

**Interfaces:**
- Produces:
  - `RentalSchedule::split(Carbon $start, Carbon $end, int $firstSequence = 1): list<array{sequence:int,start_date:Carbon,end_date:Carbon,days:int}>` — tranches de `PERIOD_DAYS` à partir de `$start`.
  - `RentalSchedule::dueAt(Carbon $periodStart): Carbon` — veille à 18:00.
  - `RentalSchedule::createPeriods(Rental $rental, Carbon $start, Carbon $end, int $unitPrice, int $firstSequence, bool $withBookingCharges): Collection<RentalPeriod>` — crée périodes `UNPAID` et une facture par période (`order_source = 'rentals'`, `rental_id`, `rental_period_id`, `reference = 'RENTAL-'.$rental->reference.'-'.$sequence`, `subtotal`, `fees_delivery`, `total`, `service_due`, `driver_due`). Avec `$withBookingCharges`, la première porte livraison et commission et son `due_at` vaut `rental.payment_expires_at`.
  - `RentalQuote::$firstPaymentAmount` (= `min(days,7) × unitPrice + deliveryAmount`) : propriété seulement, absente de `toArray()` (pas de colonne).
  - `RentalOffer::$isPayableOnline` compare `firstPaymentAmount` au plafond. Cartes et fiche exposent `first_payment_amount` et `periods_count`.
- `RentalBooking::store` appelle `createPeriods(..., 1, true)` au lieu de créer une facture unique. `pay()` (période 1) inchangé pour l'app.

- [ ] **Step 1: Tests**
  - `test_seventeen_days_make_three_periods` : réservation 17 jours à 50 000/j, 12 km, 1 000/km, commission 5 000 → périodes `[7,7,3]`, `amount` `[374000, 350000, 150000]`, `delivery_amount` et `commission_amount` seulement sur la 1, `due_at` période 2 = veille du jour 8 à 18:00 ; `rentals.total_amount = 874000`, `driver_amount = 869000` ; 3 factures.
  - `test_short_rental_keeps_one_period` : 3 jours → une période de 174 000.
  - `test_long_rental_is_payable_when_first_payment_is_under_the_cap` : 60 jours à 250 000/j (total > 2 000 000, première période 1 774 000) → réservable.
  - `test_rental_is_refused_when_first_payment_exceeds_the_cap` : 7 jours à 300 000/j → message actuel « Montant trop élevé… ».
- [ ] **Step 2: Voir échouer** — `php artisan test --filter=RentalScheduleTest`.
- [ ] **Step 3: Implémenter.**
- [ ] **Step 4: Lancer** — `--filter=RentalScheduleTest` puis `--filter=Rentals` → PASS.
- [ ] **Step 5: Commit (utilisateur)** — `feat(location): réservation découpée en périodes de 7 jours`.

### Task 4: Paiement des périodes

**Files:**
- Create: `app/Rentals/RentalPeriods.php`
- Modify: `app/Rentals/RentalBooking.php` (`onPaid`), `app/Payments/PaymentService.php:~368` (appel inchangé, `onPaid` route vers la période), `app/Http/Controllers/API/RentalAPIController.php`, `routes/api.php`
- Test: `tests/Feature/Rentals/RentalPeriodPaymentTest.php`

**Interfaces:**
- Produces:
  - `RentalPeriods::pay(Rental $rental, int $sequence, string $method): Payment` — refusé si la période n'est pas `UNPAID`, si la précédente n'est pas `PAID`, si `due_at` est passé, si la location n'est pas `CONFIRMED`/`ONGOING` (période ≥ 2). Période 1 : délègue à `RentalBooking::pay`.
  - `RentalPeriods::onPaid(RentalPeriod $period, Payment $payment): ?Closure` — sous verrou de la location puis de la période : `payment_id` posé ; période `CANCELLED` → `refund_amount = payment.amount` et remboursement après commit ; sinon `PAID` et notification au chauffeur.
  - `RentalBooking::onPaid(Invoice, Payment)` : facture de la période 1 → flux actuel (et période 1 `PAID`) ; autre période → `RentalPeriods::onPaid`.
  - Route `PUT rentals/{id}/periods/{sequence}/pay` (`method` comme `PUT rentals/{id}/pay`).
  - `RentalNotifier::periodPaid(RentalPeriod $period): void`.

- [ ] **Step 1: Tests**
  - `test_customer_pays_the_second_period` : 17 jours en cours → `PUT …/periods/2/pay` → paiement créé ; webhook réussi → période 2 `PAID`, chauffeur notifié.
  - `test_period_three_cannot_be_paid_before_period_two` → 422.
  - `test_period_cannot_be_paid_after_its_deadline` → 422.
  - `test_payment_for_a_cancelled_period_is_refunded_in_full` (Review Focus 1) : période passée à `CANCELLED` pendant le paiement → webhook réussi → `payment_refunds.amount = 350000`, période reste `CANCELLED`.
  - `test_replayed_webhook_has_one_effect` : webhook rejoué → une seule notification, un seul `PAID`.
- [ ] **Step 2: Voir échouer** — `--filter=RentalPeriodPaymentTest`.
- [ ] **Step 3: Implémenter.**
- [ ] **Step 4: Lancer** — `--filter=RentalPeriodPaymentTest`, puis `--filter='Rentals|Payment'` → PASS.
- [ ] **Step 5: Commit (utilisateur)** — `feat(location): paiement des périodes suivantes`.

### Task 5: Annulation avant le début selon la politique, remboursements par période

**Files:**
- Modify: `app/Rentals/RentalCancellation.php`, `app/Rentals/RentalBooking.php` (`store` : `cancellation_policy` figée), `app/Console/Commands/ProcessRentals.php` (`missingRefunds`)
- Test: `tests/Feature/Rentals/RentalPolicyCancellationTest.php`

**Interfaces:**
- Consumes: `CancellationPolicy` (tâche 2), périodes (tâches 1, 3).
- Produces:
  - `RentalCancellation::terms()` renvoie toujours `{refund, driver, penalty}` en total ; il s'appuie sur la politique figée de la location et sur la période 1 : gardé = `intdiv(période1.rental_amount × keptPercent, 100)` ; chauffeur = `max(0, gardé − commission)` ; les autres périodes payées sont remboursées à 100 %.
  - `RentalCancellation::refunds(Rental $rental, int $total): array<int,int>` — répartit un remboursement total par période (`period_id => montant`), chaque montant ≤ encaissé de la période ; écrit `rental_periods.refund_amount` et `rentals.refund_amount` (somme).
  - `RentalCancellation::refundIfDue(Rental)` parcourt les périodes payées ; un remboursement par paiement (idempotent comme aujourd'hui). `missingRefunds()` du cron porte sur les périodes.
  - À l'annulation, les périodes `UNPAID` passent à `CANCELLED`.

- [ ] **Step 1: Tests** (location de 3 jours à 174 000 sauf mention)
  - Pour chaque politique, deux cas : juste avant le seuil (100 % remboursé, 0 chauffeur) et juste après : `flexible` 24 h → remboursé 174 000 − 15 000 = 159 000, chauffeur 10 000 ; `standard` 48 h → 129 000 / 40 000 ; `strict` 168 h → 99 000 / 70 000.
  - `test_long_rental_policy_applies_to_first_payment_only` : 17 jours, standard, période 2 payée d'avance, annulation à 24 h du début → remboursé 374 000 − 105 000 + 350 000 = 619 000 sur deux paiements ; chauffeur 100 000.
  - `test_policy_is_frozen_at_booking` : annonce passée en `strict` après réservation → barème `standard` appliqué.
  - Les tests existants de `RentalCancellationTest` passent sans modification (politique `standard`).
- [ ] **Step 2: Voir échouer** — `--filter=RentalPolicyCancellationTest`.
- [ ] **Step 3: Implémenter.**
- [ ] **Step 4: Lancer** — `--filter='RentalPolicyCancellationTest|RentalCancellationTest|ProcessRentalsTest'` → PASS.
- [ ] **Step 5: Commit (utilisateur)** — `feat(location): politiques souple, standard et stricte, remboursements par période`.

### Task 6: Versements par période et clôture

**Files:**
- Modify: `app/Rentals/RentalPayouts.php`, `app/Rentals/RentalFulfilment.php` (`finish`, `closeWithoutPayout`), `app/Console/Commands/ProcessRentals.php`
- Test: `tests/Feature/Rentals/RentalPeriodPayoutTest.php`

**Interfaces:**
- Produces:
  - `RentalPayouts::schedulePeriod(RentalPeriod $period): ?RentalPayout` — sous verrou de la location ; rien si la période n'est pas `PAID` ou a déjà un versement. Jours utilisés = jours de la période ≤ `rental.end_date` ; montant = jours utilisés × `unit_price` + `delivery_amount` − `commission_amount`, plancher 0 (0 → pas de versement) ; `due_at` = fin de la période effective (`end_date` bornée par celle de la location, règle `endsAt`) + 24 h, au plus tôt `finished_at` + 24 h. `sequence` = celle de la période.
  - `RentalPayouts::schedule()` (étape 1) n'est plus appelé pour une location à périodes ; il reste pour les annulations (part gardée), rattaché à la période 1.
  - `RentalPayouts::closeIfSettled(Rental $rental): bool` — `FINISHED`, toutes les périodes `PAID` ont un versement ou un montant nul, aucun versement `PENDING`/`HELD`, et `now ≥` fin + 24 h → `CLOSED`. Appelé après `pay()` et par le cron (remplace la règle « FINISHED + driver_amount 0 »).
  - Cron : périodes `PAID` sans versement dont la fin effective est passée, location `ONGOING`/`FINISHED` → `schedulePeriod`. `finish()` planifie toutes les périodes payées restantes.

- [ ] **Step 1: Tests**
  - `test_seventeen_day_rental_pays_the_driver_three_times` : de la livraison au retour, horloge avancée → versements 369 000 (dû fin jour 7 + 24 h), 350 000, 150 000 ; total crédité 869 000 ; location `CLOSED` après le troisième.
  - `test_night_shift_period_ends_at_seven` (Review Focus 5) : créneau `night`, période 1 → versement dû au jour 8 à 07:00 + 24 h ; date limite de la période 2 = jour 7 à 18:00.
  - `test_held_period_payout_keeps_the_rental_open` : versement 2 bloqué → location reste `FINISHED`.
  - Les tests existants de `RentalPayoutTest` passent.
- [ ] **Step 2: Voir échouer** — `--filter=RentalPeriodPayoutTest`.
- [ ] **Step 3: Implémenter.**
- [ ] **Step 4: Lancer** — `--filter='RentalPeriodPayoutTest|RentalPayoutTest|RentalFulfilmentTest|ProcessRentalsTest'` → PASS.
- [ ] **Step 5: Commit (utilisateur)** — `feat(location): versement au chauffeur période par période`.

### Task 7: Rappels et fin de location sur période impayée

**Files:**
- Modify: `app/Rentals/RentalPeriods.php`, `app/Rentals/RentalNotifier.php`, `app/Console/Commands/ProcessRentals.php`
- Test: `tests/Feature/Rentals/UnpaidPeriodTest.php`

**Interfaces:**
- Produces:
  - `RentalPeriods::endUnpaid(RentalPeriod $period): Rental` — sous verrous ; seulement si la période est toujours `UNPAID` et `due_at` passé : cette période et les suivantes → `CANCELLED` ; `rental.end_date` = fin de la période précédente ; `blocked_until` = nouvelle `end_date` + (ancien écart `blocked_until − end_date`) ; `days`, `rental_amount`, `total_amount`, `driver_amount` recalculés sur les périodes non annulées ; historique `reason = 'Période impayée'` ; notification aux deux.
  - Cron : périodes `UNPAID`, `sequence > 1`, `due_at < now`, location `CONFIRMED`/`ONGOING`, sans paiement en cours non expiré chez l'opérateur (même règle que `unpaid()`) → `endUnpaid`.
  - Cron, à partir de 10:00 : périodes `UNPAID` `sequence > 1` dont le premier jour est dans 3 jours (`reminded_72h_at` null) ou demain (`reminded_24h_at` null) → `RentalNotifier::paymentReminder(RentalPeriod $period, bool $lastDay)` (notification + SMS), date posée par `claim`.
  - `RentalNotifier::endedUnpaid(Rental $rental): void`.

- [ ] **Step 1: Tests**
  - `test_unpaid_second_period_ends_the_rental_after_day_seven` : 17 jours, période 2 impayée à jour 7 18:01 → `end_date` = jour 7, périodes 2 et 3 `CANCELLED`, `total_amount = 374000`, jours 8+ réservables par un autre client.
  - `test_pending_operator_payment_gets_its_chance` : paiement en cours non expiré à 18:01 → rien ; expiré → fin.
  - `test_reminders_are_sent_once_at_ten` : 09:59 rien ; 10:00 un rappel ; relance du cron → pas de doublon ; période payée → aucun rappel.
  - `test_driver_can_return_the_vehicle_after_an_unpaid_end` : après la fin, `PUT drivers/rentals/{id}/return` → `FINISHED`, versement période 1 = 369 000.
- [ ] **Step 2: Voir échouer** — `--filter=UnpaidPeriodTest`.
- [ ] **Step 3: Implémenter.**
- [ ] **Step 4: Lancer** — `--filter='UnpaidPeriodTest|ProcessRentalsTest'` → PASS.
- [ ] **Step 5: Commit (utilisateur)** — `feat(location): rappels de paiement et fin de location sur période impayée`.

### Task 8: Arrêt en cours de location (client, chauffeur, admin)

**Files:**
- Create: `app/Rentals/RentalStop.php`, `app/Http/Requests/API/StopRentalRequest.php`
- Modify: `app/Http/Controllers/API/RentalAPIController.php`, `DriverRentalAPIController.php`, `routes/api.php`, `app/Rentals/RentalNotifier.php`, `app/Console/Commands/ProcessRentals.php`, `app/Rentals/RentalFulfilment.php` (`returnVehicle` : autorisé dès `stop_day`)
- Test: `tests/Feature/Rentals/RentalStopTest.php`

**Interfaces:**
- Produces:
  - `RentalStop::refundFor(Rental $rental, Carbon $stopDay): int` — somme, sur les périodes payées, des jours postérieurs à `$stopDay` × `unit_price`, chaque période plafonnée à son encaissé.
  - `RentalStop::stop(Rental $rental, string $actor, ?int $actorId, string $reason, Carbon $stopDay, ?int $expectedRefund = null): Rental` — location `ONGOING` et `$stopDay < end_date`, sinon `RentalRefused` ; 409 `{stop_refund}` si `$expectedRefund` diffère. Sous verrous : `stop_day`, `stopped_at`, `stopped_by`, `stop_reason` ; `end_date = $stopDay` ; `blocked_until` recalculé comme en tâche 7 ; périodes `UNPAID` → `CANCELLED` ; `refund_amount` par période via `RentalCancellation::refunds` ; totaux recalculés ; après commit `refundIfDue` et notification.
  - `RentalStop::requestByDriver(Rental $rental, Driver $driver, string $reason): RentalStopRequest` — `ONGOING`, aucune demande `PENDING` ; client notifié.
  - `RentalStop::withdraw(Rental $rental, Driver $driver): void` — demande `PENDING` → `WITHDRAWN`.
  - `RentalStop::applyDecision(RentalStopRequest $request): void` — `APPROVED` et `applied_at` null : `stop($rental, $request->requested_by, …, jour de decided_at)` ; si `requested_by = 'driver'` et `apply_penalty` : débit `RentalMarketplace::cancelPenalty()` et `demoted_until = now + 30 j` ; `applied_at` posé ; si la location n'est plus `ONGOING`, `applied_at` posé sans effet et log. `REFUSED` non notifié → notification au chauffeur (colonne de suivi : `applied_at` sert aussi de « notifié »).
  - Routes : `PUT rentals/{id}/stop` (`reason` requis, `expected_refund` requis) ; `PUT drivers/rentals/{id}/stop-request` (`reason` requis) ; `PUT drivers/rentals/{id}/stop-request/cancel`.
  - `CustomerRentalResource` expose `stop_refund` (ce que l'arrêt aujourd'hui rembourserait) quand la location est `ONGOING`.
  - Cron : demandes `APPROVED`/`REFUSED` avec `applied_at` null → `applyDecision`.

- [ ] **Step 1: Tests** (17 jours à 50 000, livrée, périodes 1 et 2 payées)
  - `test_customer_stops_on_day_ten` : arrêt jour 10 → remboursé 4 × 50 000 = 200 000 sur le paiement de la période 2 ; période 3 `CANCELLED` ; après retour, versements 369 000 et 150 000 (jours 8-10).
  - `test_stop_on_day_three_refunds_period_two_in_full_and_part_of_period_one` : 200 000 + 350 000 sur deux paiements, livraison non remboursée ; versement 3 × 50 000 + 24 000 − 5 000 = 169 000.
  - `test_stop_with_pending_operator_payment` (Review Focus 4) : paiement période 3 en cours, arrêt → période 3 `CANCELLED` ; webhook réussi ensuite → remboursé 150 000.
  - `test_driver_request_approved_with_penalty` : demande, l'admin écrit `APPROVED` (`apply_penalty = true`) → cron → arrêt au jour de la décision, pénalité 5 000 débitée, annonce rétrogradée.
  - `test_driver_request_approved_without_penalty`, `test_driver_request_refused_notifies_driver`, `test_driver_withdraws_request`, `test_second_pending_request_is_refused`.
  - `test_admin_stop_request_applies_like_customer_stop` : ligne `requested_by = 'admin'`, `APPROVED` → mêmes montants, pas de pénalité.
  - `test_expected_refund_mismatch_returns_409`.
- [ ] **Step 2: Voir échouer** — `--filter=RentalStopTest`.
- [ ] **Step 3: Implémenter.**
- [ ] **Step 4: Lancer** — `--filter='RentalStopTest|RentalFulfilmentTest|ProcessRentalsTest'` → PASS.
- [ ] **Step 5: Commit (utilisateur)** — `feat(location): arrêt en cours de location par le client, le chauffeur ou Ouego`.

### Task 9: Prolongation

**Files:**
- Create: `app/Rentals/RentalExtensions.php`, `app/Http/Requests/API/CreateRentalExtensionRequest.php`
- Modify: `app/Rentals/RentalAvailability.php` (`constrain`, `driverHasRental`, `busyPeriods` : prolongations `PENDING` = jours occupés), `RentalAPIController.php`, `DriverRentalAPIController.php`, `routes/api.php`, `RentalNotifier.php`, `ProcessRentals.php`
- Test: `tests/Feature/Rentals/RentalExtensionTest.php`

**Interfaces:**
- Produces:
  - `RentalExtensions::request(Rental $rental, Carbon $newEnd, int $expectedAmount): RentalExtension` — `ONGOING`, `now < endsAt()`, `$newEnd > end_date`, aucune demande `PENDING`, `days` total ≤ `listing.max_days`, jours ajoutés (et remise en état) libres via `RentalAvailability::isFree($listing, end_date+1, $newEnd, $rental->id)` ; prix = prix actuel de l'annonce pour le `shift` de la location (`RentalPricing::quote(..., days ajoutés, 0, 0, 0)->unitPrice`) ; montant ≠ `$expectedAmount` → 409 `{amount}` ; première période ajoutée > plafond Jèko → refus (Review Focus 3) ; `respond_by = min(now + 2 h, endsAt())`. Chauffeur notifié (notification + SMS).
  - `RentalExtensions::accept(RentalExtension $extension, Driver $driver): Rental` — sous verrous, `PENDING` et `respond_by` futur ; `end_date = new_end_date`, `blocked_until` décalé d'autant ; violation d'exclusion `23P01` → 409 « Vous n'êtes plus disponible à ces dates ». Jours ajoutés : complètent la dernière période si elle est `UNPAID`, non commencée, < 7 jours, **au même prix par jour** et sans paiement en cours chez l'opérateur (montant et facture mis à jour) ; sinon, et pour le reste, `RentalSchedule::createPeriods(..., $unitPrice, nextSequence, false)`. `due_at` de la première nouvelle période = `max(dueAt, now + 2 h)` borné au premier jour à 00:00. Totaux recalculés. Client notifié.
  - `RentalExtensions::refuse(…)`, `cancel(RentalExtension $extension, Customer $customer)`, `expire(RentalExtension $extension)` (cron, `respond_by` passé).
  - Routes : `POST rentals/{id}/extensions` (`end_date`, `expected_amount`), `PUT rentals/{id}/extensions/{extensionId}/cancel`, `PUT drivers/rentals/{id}/extensions/{extensionId}/accept` · `refuse`.

- [ ] **Step 1: Tests**
  - `test_extension_completes_the_unpaid_last_period` : 17 jours, période 3 non payée, prolongation au jour 20, prix inchangé → demande à 150 000 ; acceptée → période 3 = jours 15-20, 300 000 ; pas de nouvelle commission ni livraison ; `total_amount = 1024000`.
  - `test_extension_at_a_new_price_creates_its_own_period` : annonce passée à 60 000/j → demande à 180 000 ; acceptée → période 3 inchangée (150 000), période 4 = jours 18-20 à 180 000.
  - `test_extension_after_paid_last_period_creates_a_new_period` : période 3 payée → période 4 de 3 jours, 180 000, `due_at` veille 18:00 ou `now + 2 h`.
  - `test_extension_beyond_max_days_is_refused`, `test_second_pending_extension_is_refused`, `test_expected_amount_mismatch_returns_409`.
  - `test_pending_extension_holds_the_days` : une autre réservation sur les jours demandés → refusée pendant l'attente ; acceptée après refus du chauffeur.
  - `test_extension_and_booking_at_the_same_time_only_one_wins` : avec `RunsConcurrently`, acceptation et réservation simultanées → une réussite, un refus.
  - `test_extension_expires_after_two_hours`, `test_customer_cancels_pending_extension`.
  - `test_extension_period_over_the_cap_is_refused`.
- [ ] **Step 2: Voir échouer** — `--filter=RentalExtensionTest`.
- [ ] **Step 3: Implémenter.**
- [ ] **Step 4: Lancer** — `--filter='RentalExtensionTest|RentalAvailabilityTest|RentalConcurrencyTest|RentalSearchTest'` → PASS.
- [ ] **Step 5: Commit (utilisateur)** — `feat(location): prolongation acceptée par le chauffeur`.

### Task 10: Réponses de l'API, documentation et collection Postman

**Files:**
- Modify: `app/Http/Resources/Rentals/CustomerRentalResource.php`, `DriverRentalResource.php`, `docs/INTEGRATION_MOBILE_LOCATION.md`, `docs/PAIEMENTS.md` (§10), `docs/postman/OUEGO_API.postman_collection.json`
- Test: `tests/Feature/Rentals/RentalScheduleResourceTest.php`, `tests/Feature/Rentals/RentalEndToEndTest.php` (ajout)

**Interfaces:**
- Produces (client) : `cancellation_policy`, `periods[] {sequence, start_date, end_date, days, amount, status, due_at, is_payable}`, `summary {total, paid, remaining, refunded}`, `extensions[] {id, new_end_date, days, amount, status, respond_by}`, `stop_refund`, `stop {day, by, reason}` ; (chauffeur) mêmes `periods` sans `due_at`, `payouts[] {sequence, amount, due_at, status}`, `extensions`, `stop_request {status, reason, decision_reason}`. Jamais de numéro de chauffeur ni de carte grise avant confirmation (règles de l'étape 1).

- [ ] **Step 1: Tests**
  - `test_summary_matches_the_seventeen_day_example` : après paiement de la période 1 → `summary = {total: 874000, paid: 374000, remaining: 500000, refunded: 0}`.
  - `RentalEndToEndTest::test_long_rental_end_to_end` : réservation 17 jours, paiement, acceptation, livraison, période 2 payée, période 3 payée, retour → versements 369 000 / 350 000 / 150 000, location `CLOSED`.
  - `RentalPrivacyTest` passe sans modification.
- [ ] **Step 2: Voir échouer** — `--filter='RentalScheduleResourceTest|RentalEndToEndTest'`.
- [ ] **Step 3: Implémenter** ; mettre à jour le guide mobile (nouveaux champs, routes, règles de l'étape 2), `PAIEMENTS.md` (tableau des cas, échéancier, nouvelles alertes) et ajouter les 7 nouvelles routes à la collection Postman (dossier location client / chauffeur), JSON valide (`python3 -m json.tool`).
- [ ] **Step 4: Lancer la suite complète** — `php artisan test` → tous PASS (noter le nombre).
- [ ] **Step 5: Commit (utilisateur)** — `git add app docs tests` ; `feat(location): échéancier dans l'API et documentation de l'étape 2`.

## Tâches `ouego_admin`

### Task 11: Échéancier, versements par période, annuler et rembourser

**Files:**
- Create: `app/Models/RentalPeriod.php`, `app/Models/RentalExtension.php`, `app/Models/RentalStopRequest.php`, `app/Filament/Resources/RentalResource/RelationManagers/PeriodsRelationManager.php`, `PayoutsRelationManager.php`, `ExtensionsRelationManager.php`
- Modify: `app/Models/Rental.php` (`periods()`, `payouts()`, `extensions()`, `stopRequests()` ; `payout()` supprimé), `app/Models/RentalPayout.php`, `app/Services/RentalPayoutReview.php`, `app/Filament/Resources/RentalResource.php`, `RentalResource/Pages/ViewRental.php`, `RentalListingResource.php` (colonne et fiche `cancellation_policy`), `tests/Concerns/CreatesRentalSchema.php`
- Test: `tests/Feature/RentalPayoutReviewTest.php`, `tests/Feature/RentalResourceTest.php`

**Interfaces:**
- Consumes: schéma de la tâche 1 (mêmes noms de colonnes et de statuts).
- Produces:
  - `RentalPayoutReview::hold(RentalPayout, User, string)` / `release(...)` inchangés, appelés depuis `PayoutsRelationManager` (super-admin), une ligne par période.
  - `RentalPayoutReview::cancelAndRefund(Rental, User, string): bool` — refusé si un versement est `PAID` ; sinon périodes `PAID` : `refund_amount` = encaissé de leur paiement ; `UNPAID` → `CANCELLED` ; versements `PENDING`/`HELD` → `CANCELLED` ; location `CANCELLED`, `refund_amount` = somme ; `cancel_notified_at` null (le cron de l'API rembourse et notifie).
  - Fiche location : récapitulatif (prévu, payé, reste, remboursé), politique d'annulation, onglets Périodes / Versements / Prolongations.

- [ ] **Step 1: Tests**
  - `test_cancel_and_refund_sets_a_refund_per_paid_period` : périodes 1 et 2 payées (374 000, 350 000), 3 non payée → refunds 374 000 et 350 000, période 3 `CANCELLED`, location `refund_amount = 724000`.
  - `test_cancel_and_refund_is_refused_once_a_payout_is_paid`.
  - `test_super_admin_holds_the_second_period_payout` ; un admin non super-admin ne voit pas l'action.
  - `test_view_shows_the_summary` : la page affiche « 874 000 » et « Reste ».
- [ ] **Step 2: Voir échouer** — `php artisan test --filter='RentalPayoutReviewTest|RentalResourceTest'`.
- [ ] **Step 3: Implémenter.**
- [ ] **Step 4: Lancer** — `php artisan test` → tous PASS sauf `ExampleTest` (échec antérieur connu).
- [ ] **Step 5: Commit (utilisateur)** — `feat(location): échéancier et versements par période dans le dashboard`.

### Task 12: Arrêt par un admin et demandes d'arrêt des chauffeurs

**Files:**
- Create: `app/Services/RentalStopReview.php`, `app/Filament/Resources/RentalStopRequestResource.php`, `RentalStopRequestResource/Pages/ListRentalStopRequests.php`, `app/Policies/RentalStopRequestPolicy.php`
- Modify: `app/Filament/Resources/RentalResource/Pages/ViewRental.php` (action « Arrêter la location »), `tests/Concerns/CreatesRentalSchema.php`
- Test: `tests/Feature/RentalStopReviewTest.php`

**Interfaces:**
- Consumes: `rental_stop_requests` (tâche 1) ; l'API applique les décisions (tâche 8, `RentalStop::applyDecision`).
- Produces:
  - `RentalStopReview::stopNow(Rental $rental, User $by, string $reason): bool` — super-admin ; location `ONGOING` sans demande `PENDING`/`APPROVED` non appliquée ; crée une demande `requested_by = 'admin'`, `requester_id = $by->id`, `status = APPROVED`, `apply_penalty = false`, `decided_by`, `decided_at = now`.
  - `RentalStopReview::approve(RentalStopRequest $request, User $by, bool $applyPenalty): bool` et `refuse(RentalStopRequest $request, User $by, string $reason): bool` — seulement si `PENDING` (sous verrou) ; écrivent `status`, `apply_penalty`, `decided_by`, `decided_at`, `decision_reason`.
  - Liste « Demandes d'arrêt » : filtre par défaut `PENDING`, badge de navigation avec le nombre en attente, colonnes location, chauffeur, client, motif, date ; actions Valider (case « Appliquer la pénalité » cochée par défaut, montant affiché) et Refuser (motif obligatoire), super-admin seulement.

- [ ] **Step 1: Tests**
  - `test_admin_stop_creates_an_approved_request_without_penalty`.
  - `test_approve_with_and_without_penalty` ; `test_refuse_requires_a_reason` ; `test_a_decided_request_cannot_be_decided_again`.
  - `test_only_super_admins_decide`.
- [ ] **Step 2: Voir échouer** — `php artisan test --filter=RentalStopReviewTest`.
- [ ] **Step 3: Implémenter.**
- [ ] **Step 4: Lancer** — `php artisan test` → tous PASS sauf `ExampleTest`.
- [ ] **Step 5: Commit (utilisateur)** — `feat(location): arrêt d'une location et demandes d'arrêt des chauffeurs dans le dashboard`.

## Vérification finale

- `ouego_backend` : `php artisan test` complet, puis `php artisan migrate:rollback --step=1 && php artisan migrate` sur
  la base de test uniquement, avec l'accord de l'utilisateur (règle d'auto mode).
- `ouego_admin` : `php artisan test`.
- Relecture indépendante de l'ensemble des deux branches ; pages du dashboard à ouvrir en préproduction par l'équipe.
