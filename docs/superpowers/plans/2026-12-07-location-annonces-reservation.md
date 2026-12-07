# Location avec chauffeur, étape 1 — plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Un chauffeur publie son véhicule, un client le réserve et le paie en ligne pour 7 jours au plus, et le chauffeur est crédité 24 h après la fin.

**Architecture:** Nouveau domaine `App\Rentals` et tables `rental*` dans `ouego_backend`, à côté de `orders`. Les paiements, remboursements et portefeuille existants sont réutilisés par une facture `order_source = 'rentals'`, `order_id` vide. `ouego_admin` écrit seulement des décisions en base ; `rentals:process` (chaque minute) en tire les effets.

**Tech Stack:** Laravel 10 (PHP 8.2), PostgreSQL + PostGIS + `btree_gist`, PHPUnit 10, Reverb ; `ouego_admin` : Laravel 11 + Filament 3.

**Spec:** `docs/superpowers/specs/2026-12-07-location-annonces-reservation-design.md`

## Global Constraints

- **Jamais de `git commit`, `git push` ni création de branche par l'agent ou un sous-agent.** Chaque tâche finit par donner au porteur du projet la commande `git add` et le message, terminé par `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Montants : entiers XOF. Dates de location : colonnes `date`, bornes incluses. Fuseau : UTC (= Abidjan).
- Au plus 7 jours. Paiement à lancer sous 30 min. Réponse du chauffeur sous 2 h. Versement 24 h après la fin. Au plus 3 réservations en attente par client.
- Annulation client à 48 h ou moins du début : livraison + 70 % de la location remboursées.
- Paramètres (`settings`) : `RENTAL_MARKETPLACE_ENABLED` = `0`, `RENTAL_DRIVER_CANCEL_PENALTY` = `5000`, `RENTAL_SAME_CITY_RADIUS_KM` = `30`, `RENTAL_DRIVER_EXPENSES_PER_DAY` vide ; commission = `LOCATION_COMMISSION_OUEGO` existant.
- Aucun prix reçu de l'app n'est enregistré.
- Réponses client : jamais `Driver::toArray()` ni `Engin::toArray()` ; jamais `car_docs` ni `numero_carte_grise`.
- Ordre des verrous : `drivers` → `rentals` → `rental_payouts`. Un paiement réussi verrouille `payments` → `invoices` → `rentals` et ne verrouille pas `drivers` avant `rentals`. Une annulation ne verrouille jamais `payments` ni `invoices` : le remboursement part après le commit.
- Messages API en français. Les tests existants des courses, agrégats, anciennes locations et paiements ne sont pas modifiés.
- Tests : `docker compose -f docker-compose.test.yml up -d --wait`, puis `php artisan test --filter=…`.

## Review Focus

1. Réservation pour aujourd'hui faite tard le soir, payée ou acceptée après minuit : le premier jour est perdu. Attendu : réponse possible jusqu'à la fin du premier jour au plus tard ; payée après, annulée et remboursée à 100 %. → Task 7.
2. Le chauffeur change son prix pendant que l'admin relit l'annonce : l'admin ne doit pas publier un contenu qu'il n'a pas vu (`revision`). → Tasks 3 et 12.
3. Le chauffeur refuse ou annule au moment où le client annule, ou double tap : un seul remboursement, une seule pénalité. → Task 8.
4. Google répond vide ou en erreur : pas de 500, pas de livraison à 0 XOF, pas d'échec gardé en cache. → Task 4.
5. Réservation et course acceptées au même moment par le même chauffeur : une seule passe. → Task 10.

## Structure des fichiers (`ouego_backend`)

| Fichier | Responsabilité |
|---|---|
| `app/Models/Rental*.php` | Modèles, constantes de statut, relations |
| `app/Rentals/RentalPricing.php`, `RentalQuote.php` | Calcul pur du prix |
| `app/Rentals/RoadDistance.php`, `CityResolver.php` | Google, avec cache |
| `app/Rentals/RentalAvailability.php` | Seule règle « libre ou non », en SQL |
| `app/Rentals/ListingService.php` | Cycle de vie d'une annonce |
| `app/Rentals/RentalSearch.php`, `RentalOffer.php` | Recherche ; offre chiffrée pour un chantier |
| `app/Rentals/RentalBooking.php` | Créer, payer, accepter |
| `app/Rentals/RentalCancellation.php` | Barème, annulation, remboursement, pénalité |
| `app/Rentals/RentalFulfilment.php` | Livraison, réception, retour, véhicule prêt |
| `app/Rentals/RentalPayouts.php` | Programmer et créditer |
| `app/Rentals/RentalNotifier.php` | Notifications, SMS, temps réel |
| `app/Http/Controllers/API/*Rental*APIController.php`, `app/Http/Resources/Rentals/*` | HTTP uniquement |

---

### Task 1: Schéma, modèles et contraintes

**Files:**
- Create: `database/migrations/2026_12_07_000001_create_rental_tables.php`, `database/migrations/2026_12_07_000002_add_rental_id_to_invoices_and_transactions.php`
- Create: `app/Models/{RentalListing,RentalListingPhoto,RentalUnavailability,Rental,RentalPhoto,RentalPayout,RentalHistory}.php`, `database/factories/{RentalListingFactory,RentalFactory}.php`, `tests/Support/CreatesRentals.php`
- Modify: `app/Models/Invoice.php`, `app/Models/Transaction.php` (`rental_id` : fillable + cast), `app/Models/Driver.php:184-215`, `database/seeders/SettingsSeeder.php`
- Test: `tests/Feature/Rentals/RentalSchemaTest.php`

**Interfaces (Produces):**
- `RentalListing` : `DRAFT, PENDING_REVIEW, PUBLISHED, REJECTED, SUSPENDED` ; `CONDITION_NEW='new'`, `CONDITION_GOOD='good'`, `CONDITION_USED='used'`. Colonnes : `engin_id` (unique), `driver_id`, `day_price`, `night_price?`, `min_days`=1, `max_days?`, `turnaround_days`=0, `condition?`, `is_new_verified`=false, `mileage_km?`, `payload_tonnes?` et `bucket_volume_m3?` (decimal 8,2), `refused_products` jsonb, `refused_products_text?`, `conditions` jsonb, `description?`, `departure_address?`, `departure_latitude?`, `departure_longitude?`, `departure_point?` (geography Point 4326, index GIST), `city?`, `max_distance_km?`, `status`, `revision`=1, `submitted_at?`, `reviewed_by?`, `reviewed_at?`, `rejection_reason?`, `decision_notified_at?`, `demoted_until?`. Un brouillon accepte les champs vides, `day_price` compris.
- `Rental` : `PAYMENT_PENDING, REQUESTED, CONFIRMED, ONGOING, FINISHED, CLOSED, CANCELLED` ; `ACTIVE` = tous sauf `CANCELLED` ; `AWAITING = [PAYMENT_PENDING, REQUESTED]` ; `IN_PROGRESS = [PAYMENT_PENDING, REQUESTED, CONFIRMED, ONGOING]` ; `SHIFT_DAY='day'`, `SHIFT_NIGHT='night'`, `SHIFT_DOUBLE='double'`. Colonnes : `reference` (unique, `LOC-{ulid}`), `rental_listing_id`, `engin_id`, `driver_id`, `customer_id`, `start_date`, `end_date`, `blocked_until`, `shift`, `days`, `site_address`, `site_latitude`, `site_longitude`, `site_city?`, `unit_price`, `rental_amount`, `distance_km` (decimal 8,1), `km_price`, `delivery_amount`, `total_amount`, `commission_amount`, `driver_amount`, `conditions_snapshot` jsonb, `is_out_of_city`, `driver_expenses_per_day?`, `status`, `payment_expires_at`, `payment_id?`, `respond_by?`, `confirmed_at?`, `designated_driver_name?`, `designated_driver_phone?`, `delivered_at?`, `received_at?`, `returned_at?`, `finished_at?`, `cancelled_at?`, `cancelled_by?` (`customer|driver|system|admin`), `cancel_reason?`, `refund_amount?`, `cancel_notified_at?`, `no_show_alerted_at?`.
- `Rental::endsAt(): Carbon` ; `Rental::invoice(): HasOne` ; `Rental::recordHistory(string $status, string $actor, ?int $actorId, ?string $reason = null): void`.
- `RentalPayout` : `PENDING, HELD, PAID, CANCELLED` ; `rental_id`, `sequence`=1, `driver_id`, `amount`, `due_at`, `status`, `paid_at?`, `held_by?`, `held_at?`, `hold_reason?`.
- `RentalListingPhoto(url, position, sort_order)` ; `RentalPhoto(rental_id, kind: delivery|return, url)` ; `RentalUnavailability(rental_listing_id, start_date, end_date, reason?)`.
- `Driver::creditBalance($amount, $orderId = null, ?int $rentalId = null)` et `debitBalance` de même.
- Trait `CreatesRentals` : `listing(array $attrs = []): RentalListing` (publiée, 50 000/jour, départ à 5.30,-4.00, 50 km, modèle à 1 000 XOF/km, 4 photos), `rental(string $status, array $attrs = []): Rental`, `paidRental(string $status, array $attrs = []): Rental` (avec facture payée et `Payment` réussi), `fakeGoogle(float $km = 12.0, string $city = 'Abidjan'): void`. Les clients des tests ont un téléphone distinct des chauffeurs.

- [ ] **Step 1: Write the failing tests** (`QueryException`, SQLSTATE `23P01`) :
  - `same_vehicle_cannot_have_overlapping_active_rentals` : 10→12 puis 12→14 refusé.
  - `turnaround_days_block_the_vehicle` : 10→12 avec `blocked_until` = 14 ; 14→15 refusé, 15→16 accepté.
  - `same_driver_cannot_have_two_rentals_on_the_same_day` : deux véhicules, mêmes dates, refusé.
  - `driver_can_rent_another_vehicle_during_turnaround` : accepté.
  - `cancelled_rental_frees_the_dates` : accepté.
  - `ends_at_depends_on_the_shift` : fin le 12 → `13 00:00` (jour), `13 07:00` (nuit et double).
- [ ] **Step 2: Run** `php artisan test --filter=RentalSchemaTest` — Expected: FAIL (tables absentes).
- [ ] **Step 3: Implement** migrations, modèles, factories, trait. Contraintes :

```sql
CREATE EXTENSION IF NOT EXISTS btree_gist;
ALTER TABLE rentals ADD CONSTRAINT rentals_vehicle_no_overlap EXCLUDE USING gist
  (engin_id WITH =, daterange(start_date, blocked_until, '[]') WITH &&) WHERE (status <> 'CANCELLED');
ALTER TABLE rentals ADD CONSTRAINT rentals_driver_no_overlap EXCLUDE USING gist
  (driver_id WITH =, daterange(start_date, end_date, '[]') WITH &&) WHERE (status <> 'CANCELLED');
```

  `rental_payouts` : unique (`rental_id`, `sequence`). `invoices.rental_id` et `transactions.rental_id` : nullable, indexés. Ajouter les paramètres au seeder.
- [ ] **Step 4: Run** `php artisan test --filter='RentalSchemaTest|DriverBalanceTest'` — Expected: PASS.
- [ ] **Step 5: Proposer le commit** `feat(location): tables des annonces et réservations`

### Task 2: Calcul du prix

**Files:**
- Create: `app/Rentals/RentalPricing.php`, `app/Rentals/RentalQuote.php`
- Test: `tests/Unit/Rentals/RentalPricingTest.php` (PHPUnit pur)

**Interfaces (Produces):**
- `final class RentalQuote` (readonly, `toArray()`) : `int $days, int $unitPrice, int $rentalAmount, float $distanceKm, int $kmPrice, int $deliveryAmount, int $totalAmount, int $commissionAmount, int $driverAmount`.
- `RentalPricing::days(Carbon $start, Carbon $end): int`
- `RentalPricing::quote(int $dayPrice, ?int $nightPrice, string $shift, int $days, float $distanceKm, int $kmPrice, int $commission): RentalQuote`
- `RentalPricing::kmPrice(TypeEnginModel $model): ?int` ; `null` si le prix applicable est vide ou ≤ 0.

- [ ] **Step 1: Write the failing tests**
  - Du 10 au 12 → 3 jours ; même jour → 1.
  - `quote(50000, null, 'day', 3, 12.0, 1000, 5000)` → location 150000, livraison 24000, total 174000, chauffeur 169000.
  - Prix du créneau, jour 50000 et nuit 30000 : `night` 30000, `double` 80000 ; sans prix de nuit : 50000 et 100000.
  - `distanceKm` 12.34 → 12.3 ; à 333 XOF/km, livraison = 8192 (8191,8 arrondi au-dessus) ; 12.0 × 1000 donne 24000, pas 24001.
  - Commission supérieure au total → `driverAmount` = 0.
  - `kmPrice` : `transport_km_price_with_vehicule` si `transport_required_vehicule`, sinon `transport_km_price` ; `null` pour vide ou 0.
- [ ] **Step 2: Run** `php artisan test --filter=RentalPricingTest` — Expected: FAIL.
- [ ] **Step 3: Implement.** Livraison : `(int) ceil(round(2 * $km * $kmPrice, 2))`.
- [ ] **Step 4: Run** la même commande — Expected: PASS.
- [ ] **Step 5: Proposer le commit** `feat(location): calcul du prix d'une location`

### Task 3: Annonces du chauffeur

**Files:**
- Create: `app/Rentals/ListingService.php`, `app/Rentals/CityResolver.php`, `app/Rentals/Exceptions/RentalRefused.php`, `app/Http/Controllers/API/DriverRentalListingAPIController.php`, `app/Http/Requests/API/SaveRentalListingRequest.php`, `app/Http/Resources/Rentals/DriverListingResource.php`
- Modify: `app/Http/Controllers/API/DriverAPIController.php:417-520` (`createCar`, `updateCar`), `app/Models/Engin.php`, `routes/api.php`
- Test: `tests/Feature/Rentals/DriverListingTest.php`, `tests/Feature/Rentals/CityResolverTest.php`, `tests/Feature/Drivers/DriverCarTest.php` (ajouts seulement)

**Interfaces:**
- Consumes: Task 1 ; `RentalPricing::kmPrice`.
- Produces:
  - `RentalRefused extends RuntimeException` : `__construct(string $message, public readonly int $httpCode = 400, public readonly array $data = [])`. Les contrôleurs de location la rendent en `{success:false, message, data}`.
  - `CityResolver::cityAt(float $lat, float $lng): ?string` : composant `locality` seul ; `null` en cas d'échec ; succès en cache 30 jours, échec jamais.
  - `ListingService::create(Driver $d, array $data)`, `update(RentalListing $l, array $data)`, `submit($l)`, `suspend($l)`, `resume($l)` : renvoient `RentalListing`.
  - Routes de la spec §11, garde `auth.driver:api-drivers`. L'annonce d'un autre chauffeur → 404.

**Règles de saisie :** `day_price` ≥ 1 ; `night_price` nullable ≥ 1 ; `min_days` 1–7 ; `max_days` ≥ `min_days` ; `turnaround_days` 0–7 ; `condition` `new|good|used` ; `photos` 10 au plus, `{url, position: front|back|side|interior|bucket}` ; `description` ≤ 500 ; `max_distance_km` 1–1000. `conditions` : `fuel` (`customer|included`), `usage_zone` (`city|intercity|no_abroad`), `day_start`, `day_end` (`H:i`), et facultatifs `deposit_amount`, `overtime_hour_price`, `late_fee_per_day` (entiers ≥ 0), `text` ≤ 1000.

- [ ] **Step 1: Write the failing tests**
  - `a_driver_creates_a_draft_for_his_vehicle` → `DRAFT` ; véhicule d'un autre → 404 ; deuxième annonce du véhicule → 400 « Ce véhicule a déjà une annonce ».
  - `submit_requires_a_complete_listing` (data provider, 422 avec la liste `data.missing`) : `day_price`, année (`date_mise_en_production`), `condition`, `payload_tonnes`, `conditions.fuel`, 3 photos, pas de photo arrière, point de départ, `max_distance_km`, immatriculation, carte grise (`numero_carte_grise` ou `car_docs` vide), prix au km du modèle. `bucket_volume_m3` exigé si `type_engin` vaut `camion-benne`.
  - `a_complete_listing_goes_to_review` → `PENDING_REVIEW`, `submitted_at`, `city` = « Abidjan » ; Google en erreur → soumise quand même, `city` vide.
  - `changing_price_photos_condition_or_capacity_returns_to_review` depuis `PUBLISHED` **et** `SUSPENDED` ; `is_new_verified` repasse à `false` si l'état change.
  - `changing_the_description_keeps_the_listing_published`.
  - `every_driver_edit_increments_the_revision` (photos comprises).
  - `changing_the_vehicle_plate_returns_the_listing_to_review` par `drivers/cars/{id}/update`.
  - `resume_only_works_from_suspended`.
  - `DriverCarTest` : `createCar` enregistre `immatriculation`, `numero_carte_grise`, `brand`, `date_mise_en_production` ; immatriculation déjà prise → 400 « Cette immatriculation est déjà enregistrée », à la création et à la modification.
- [ ] **Step 2: Run** `php artisan test --filter='DriverListingTest|CityResolverTest|DriverCarTest'` — Expected: FAIL.
- [ ] **Step 3: Implement.** La remise en validation suite au véhicule passe par `Engin::updated`, sur `type_engin`, `type_engin_model_slug`, `immatriculation`, `numero_carte_grise`, `date_mise_en_production`, `car_docs` ; elle incrémente aussi `revision`. `submit` vide `reviewed_by`, `reviewed_at`, `rejection_reason` et `decision_notified_at`.
- [ ] **Step 4: Run** la même commande — Expected: PASS.
- [ ] **Step 5: Proposer le commit** `feat(location): annonces des chauffeurs`

### Task 4: Distance par la route

**Files:**
- Create: `app/Rentals/RoadDistance.php`
- Test: `tests/Feature/Rentals/RoadDistanceTest.php`

**Interfaces (Produces):**
- `RoadDistance::toSite(array $origins, float $lat, float $lng): array` ; `$origins` = `[id => [lat, lng]]` (25 au plus), renvoie `[id => ?float km]`. Ne lève jamais. N'utilise pas `GoogleMapsAPIUtils::getDistance`, qui garde les échecs en cache.

- [ ] **Step 1: Write the failing tests** avec `Http::fake` :
  - `twenty_origins_make_one_request` ; `a_second_call_uses_the_cache` (24 h, coordonnées arrondies à 4 décimales).
  - `only_missing_origins_are_requested`.
  - `failures_return_null_and_are_not_cached` (data provider) : HTTP 500, délai dépassé, `REQUEST_DENIED` sans `rows`, élément `ZERO_RESULTS` ; l'appel suivant réussi renvoie la distance.
- [ ] **Step 2: Run** `php artisan test --filter=RoadDistanceTest` — Expected: FAIL.
- [ ] **Step 3: Implement** : Distance Matrix, `mode=driving`, délai 5 s, clé `config('services.google_maps.key')`.
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Proposer le commit** `feat(location): distance par la route groupée et mise en cache`

### Task 5: Disponibilité et jours bloqués

**Files:**
- Create: `app/Rentals/RentalAvailability.php`
- Modify: `app/Http/Controllers/API/DriverRentalListingAPIController.php`, `app/Rentals/ListingService.php`, `routes/api.php`
- Test: `tests/Feature/Rentals/RentalAvailabilityTest.php`, `tests/Feature/Rentals/UnavailabilityTest.php`

**Interfaces (Produces):**
- `RentalAvailability::whereFree(Builder $listings, Carbon $start, Carbon $end): Builder`
- `RentalAvailability::isFree(RentalListing $l, Carbon $start, Carbon $end, ?int $exceptRentalId = null): bool` (mêmes conditions SQL)
- `RentalAvailability::orderWindowEnd(string $deliveryTypeCode, Carbon $confirmedAt): Carbon`
- `RentalAvailability::driverHasRental(int $driverId, Carbon $from, Carbon $to): bool` (réservations `ACTIVE`)
- `RentalAvailability::excludeDriversWithRental(Builder $drivers, Carbon $from, Carbon $to): Builder`
- `RentalAvailability::unavailableDays(RentalListing $l, Carbon $month): array` (liste de `Y-m-d`)
- `ListingService::block(RentalListing $l, Carbon $start, Carbon $end, ?string $reason): RentalUnavailability` ; `unblock(RentalUnavailability $u): void`

**Règles :**
- Véhicule : `[start, end + turnaround_days]` ne croise aucun `[start_date, blocked_until]` actif ; `[start, end]` ne croise aucun jour bloqué.
- Chauffeur : aucune réservation active ; aucune ancienne location (`is_location`, `Order::inProgress()`) dont un article croise la période ; aucune course (`is_location` faux, `inProgress()`, `driver_id`) dont la fenêtre atteint `start`.
- Fenêtre d'une course, d'aujourd'hui à : aujourd'hui (express, en journée, autre) ; demain (de nuit) ; premier samedi à partir de la confirmation (en semaine), ou aujourd'hui si ce samedi est passé. Confirmation = `COALESCE(order_date, created_at)`.

- [ ] **Step 1: Write the failing tests**, date figée au mercredi 2026-12-09 :
  - Par data provider, `isFree` et `whereFree` donnent toujours le même résultat : réservation qui croise ; qui finit la veille ; remise en état existante ; remise en état de la nouvelle location qui touche la suivante ; jour bloqué ; réservation annulée ; ancienne location qui croise, annulée, terminée.
  - Courses : express → pas libre le 9, libre le 10 ; de nuit → pas libre le 10, libre le 11 ; en semaine du 8 → pas libre le 12, libre le 13 ; en semaine du 1er, non terminée → pas libre le 9, libre le 10 ; course terminée → libre.
  - `except_rental_id_ignores_the_rental_itself`.
  - `UnavailabilityTest` : bloquer des jours réservés → 400 « Ces jours sont déjà réservés : annulez d'abord la réservation » ; bloquer pendant la remise en état → accepté ; jour passé → 422 ; suppression par un autre chauffeur → 404.
- [ ] **Step 2: Run** `php artisan test --filter='RentalAvailabilityTest|UnavailabilityTest'` — Expected: FAIL.
- [ ] **Step 3: Implement** ; `block` verrouille d'abord la ligne du chauffeur.
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Proposer le commit** `feat(location): disponibilité des véhicules et jours bloqués`

### Task 6: Recherche et fiche

**Files:**
- Create: `app/Rentals/RentalSearch.php`, `app/Rentals/RentalOffer.php`, `app/Rentals/RentalMarketplace.php`, `app/Http/Controllers/API/RentalListingAPIController.php`, `app/Http/Requests/API/SearchRentalListingsRequest.php`, `app/Http/Resources/Rentals/{ListingCardResource,ListingDetailResource}.php`
- Modify: `routes/api.php`
- Test: `tests/Feature/Rentals/RentalSearchTest.php`, `tests/Feature/Rentals/ListingDetailTest.php`

**Interfaces (Produces):**
- `RentalListing::scopeVisible($q)` : `PUBLISHED`, chauffeur `is_active`, non `is_blocked`, non supprimé ; véhicule non supprimé.
- `RentalSearch::search(array $criteria): LengthAwarePaginator`
- `RentalOffer::for(RentalListing $l, Carbon $start, Carbon $end, string $shift, float $lat, float $lng): RentalOffer` et `forMany(Collection $listings, …): array` (un seul appel à `RoadDistance`). Propriétés : `?RentalQuote $quote`, `float $straightKm`, `bool $isOutOfCity`, `?string $siteCity`, `?int $driverExpensesPerDay`, `bool $isPayableOnline`.
- `RentalMarketplace::isEnabled(): bool` dans `app/Rentals/RentalMarketplace.php`. Fermé : recherche, fiche et `POST rentals` → 403 « La location de véhicules n'est pas encore ouverte ».

**Paramètres :** `type_engin`, `start_date`, `end_date`, `shift`, `latitude`, `longitude` obligatoires ; `model`, `max_day_price`, `new_only`, `min_year`, `sort` (`distance|price|year`), `page` facultatifs. Début aujourd'hui ou plus tard ; plus de 7 jours → 422 « Les locations de plus de 7 jours se font encore par l'ancien parcours ». La fiche prend les mêmes paramètres obligatoires, sans `type_engin`, plus `month` (`Y-m`).

- [ ] **Step 1: Write the failing tests**
  - `only_visible_and_free_listings_are_returned` : brouillon, suspendue, chauffeur inactif, bloqué, dates prises, hors `min_days`/`max_days` absents ; chauffeur hors ligne présent.
  - `the_max_distance_is_measured_in_a_straight_line` : chantier à 49 km présent, à 51 km absent, pour 50 km.
  - Un test par filtre ; `new_only` exclut un véhicule neuf non vérifié ; `max_day_price` porte sur `day_price`.
  - `demoted_listings_come_last_in_the_default_sort` tant que `demoted_until` est futur ; les tris `price` et `year` l'ignorent.
  - `results_are_paginated_by_20_with_one_google_call` : 25 annonces, `Http::assertSentCount(1)` par page.
  - `the_total_includes_delivery` : 3 jours, 12 km → 174000 ; `rating` = null.
  - `google_down_returns_results_without_total` → 200, `total_amount` null.
  - `same_city_under_30_km` : « Bingerville » à 15 km → pas de frais ; « Yamoussoukro » à 200 km → frais ; ville inconnue à 40 km → frais ; même localité à 40 km → pas de frais.
  - `a_total_above_the_operator_limit_is_flagged` : > 2 000 000 → `is_payable_online` false.
  - `ListingDetailTest` : la réponse brute ne contient ni téléphone du chauffeur, ni carte grise, ni URL de `car_docs` ; jours indisponibles du mois ; `payment_schedule` = un seul paiement ; politique d'annulation « standard » ; annonce non visible → 404.
  - Parcours fermé → 403 sur les deux routes.
- [ ] **Step 2: Run** `php artisan test --filter='RentalSearchTest|ListingDetailTest'` — Expected: FAIL.
- [ ] **Step 3: Implement.** Tous les filtres et tris en SQL (`ST_DWithin`, `ST_Distance`), `id` en dernier critère ; Google seulement pour la page affichée. `CityResolver` est appelé une fois pour le chantier, et seulement si une annonce est à 30 km ou plus. Plafond : opérateur actif, sinon `is_payable_online` false.
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Proposer le commit** `feat(location): recherche et fiche des véhicules`

### Task 7: Réserver, payer, accepter

**Files:**
- Create: `app/Rentals/RentalBooking.php`, `app/Rentals/RentalNotifier.php`, `app/Events/RentalStatusUpdated.php`, `app/Http/Controllers/API/{RentalAPIController,DriverRentalAPIController}.php`, `app/Http/Requests/API/CreateRentalRequest.php`, `app/Http/Resources/Rentals/{CustomerRentalResource,DriverRentalResource}.php`
- Create: `app/Rentals/RentalCancellation.php` (remboursement seulement ; complété en Task 8)
- Modify: `app/Payments/PaymentService.php` (`applySuccessEffects`, `notifyRefunded`, `broadcast`), `app/Events/PaymentStatusUpdated.php`, `routes/api.php`
- Test: `tests/Feature/Rentals/{RentalBookingTest,RentalPaymentTest,RentalConcurrencyTest,RentalPrivacyTest}.php`

**Interfaces:**
- Consumes: `RentalOffer::for`, `RentalAvailability::isFree`, `PaymentService::start`, `PaymentService::refundPayment`.
- Produces:
  - `RentalBooking::create(Customer $c, RentalListing $l, array $data): Rental`, `pay(Rental $r, string $method): Payment`, `onPaid(Invoice $i, Payment $p): ?Closure` (action à lancer après commit), `accept(Rental $r, Driver $d, ?string $name, ?string $phone): Rental`.
  - `RentalCancellation::refundIfDue(Rental $r): ?PaymentRefund` : rembourse `min(refund_amount, payment.amount)` du paiement `payment_id` ; ne fait rien sans l'un des deux. Facture `REFUNDED` seulement si le remboursement est total.
  - `RentalNotifier::statusChanged(Rental $r): void` ; `RentalStatusUpdated` (`rental.status.updated`, canaux `customers.{id}` et `drivers.{id}`, après commit, charge `{rental_id, reference, status}`).
  - `PaymentStatusUpdated::__construct(Payment $payment, string $userTable, ?int $orderId = null, ?int $rentalId = null)`.

**Entrée de `POST rentals` :** `rental_listing_id`, `start_date`, `end_date`, `shift`, `site_address`, `latitude`, `longitude`, `accept_conditions`, `accept_driver_expenses`, `expected_total`.

- [ ] **Step 1: Write the failing tests** `RentalBookingTest` :
  - `a_customer_books_a_vehicle` → `PAYMENT_PENDING`, `payment_expires_at` = +30 min, 174000 / 5000 / 169000, `blocked_until` = fin + remise en état, facture `order_source='rentals'`, `order_id` null, `total` 174000, conditions copiées.
  - `later_changes_do_not_alter_the_rental` : prix, conditions et commission modifiés ensuite.
  - `a_different_expected_total_returns_409` avec `data.total_amount` ; aucune réservation créée.
  - Refus : conditions non acceptées ; frais non acceptés hors ville ; hors `min_days`/`max_days` ; plus de 7 jours ; 4e en attente « Vous avez déjà 3 demandes en attente » ; même téléphone (`0700000001` et `+225 07 00 00 00 01`) « Vous ne pouvez pas réserver votre propre véhicule » ; dates prises → 409 « Ce véhicule n'est plus disponible à ces dates » ; plafond dépassé → 400 ; Google indisponible → 503.
- [ ] **Step 2: Write the failing tests** `RentalPaymentTest`, `RentalPrivacyTest` :
  - `a_successful_payment_requests_the_driver` → `REQUESTED`, `respond_by` = +2 h, `payment_id`, notification et un `SendSms` au chauffeur ; webhook rejoué : un seul SMS.
  - `a_rental_payment_never_touches_the_order_with_the_same_id` : commande d'identifiant égal à celui de la réservation, inchangée ; `DriverAssignmentService` jamais appelé.
  - `pay_is_refused_after_30_minutes` → 400 « Le délai de paiement est dépassé » ; réservation d'un autre client → 404.
  - `a_payment_confirmed_after_cancellation_is_fully_refunded`.
  - `a_payment_confirmed_after_the_first_day_cancels_and_refunds`.
  - `respond_by_never_exceeds_the_first_day` : payé à 23:30 le jour du début → `respond_by` 23:59:59.
  - `the_driver_accepts` → `CONFIRMED`, conducteur désigné enregistré ; hors délai, déjà traitée ou autre chauffeur → refusée.
  - `accept_rechecks_availability` : ancienne location apparue entre-temps → 409, la réservation reste `REQUESTED`.
  - Numéros absents des deux côtés avant `CONFIRMED`, présents ensuite ; le numéro du conducteur désigné est affiché au client.
- [ ] **Step 3: Write the failing test** `RentalConcurrencyTest::two_simultaneous_bookings_give_one_success_and_one_refusal` : deux processus `pcntl_fork`, `DB::purge()` dans chacun, deux clients, même annonce et mêmes dates → exactement une réservation, une `RentalRefused` 409. Cette classe n'ouvre pas de transaction de test (`$connectionsToTransact = []`) et vide elle-même les tables en `tearDown`.
- [ ] **Step 4: Run** `php artisan test --filter='RentalBookingTest|RentalPaymentTest|RentalConcurrencyTest|RentalPrivacyTest'` — Expected: FAIL.
- [ ] **Step 5: Implement.**
  - `create` : appels Google **avant** la transaction ; puis verrou `drivers`, verrou `customers` (règle des 3), relecture de l'annonce, nouveau calcul, `isFree`, insertion. SQLSTATE `23P01` → même refus 409.
  - `onPaid` sur une réservation annulée, ou après le premier jour : écrire `payment_id` et `refund_amount` = montant payé dans la transaction, rembourser après commit.
  - `PaymentService::applySuccessEffects` : branche `order_source === 'rentals'` avant `releaseOrder`. `notifyRefunded` : `type='rentals'`, `data_id` = réservation.
- [ ] **Step 6: Run** la même commande, puis `php artisan test tests/Feature/Payments tests/Feature/Realtime` — Expected: PASS.
- [ ] **Step 7: Proposer le commit** `feat(location): réservation, paiement et réponse du chauffeur`

### Task 8: Annulation et remboursement

**Files:**
- Modify: `app/Rentals/RentalCancellation.php`, `app/Http/Controllers/API/{RentalAPIController,DriverRentalAPIController}.php`, `routes/api.php`
- Create: `app/Rentals/RentalPayouts.php` (`schedule` seulement ; complété en Task 9)
- Test: `tests/Feature/Rentals/RentalCancellationTest.php`

**Interfaces (Produces):**
- `RentalCancellation::terms(Rental $r, string $actor, Carbon $at): array{refund:int, driver:int, penalty:int}` (pur)
- `RentalCancellation::cancel(Rental $r, string $actor, ?int $actorId, string $reason): Rental` ; `refuse(Rental $r, Driver $d): Rental`
- `RentalPayouts::schedule(Rental $r, int $amount, Carbon $dueAt): ?RentalPayout` ; sans effet si `amount` = 0 ou si un versement existe déjà.

- [ ] **Step 1: Write the failing tests** (174000 dont 24000 de livraison, commission 5000) :

| Cas | Remboursé | Chauffeur | Pénalité |
|---|---|---|---|
| Client, `PAYMENT_PENDING` | 0 (rien payé) | 0 | 0 |
| Client, `REQUESTED` | 174000 | 0 | 0 |
| Client, confirmée, 48 h et 1 min avant | 174000 | 0 | 0 |
| Client, confirmée, exactement 48 h avant | 129000 | 40000 | 0 |
| Client, jour du début, non livré | 129000 | 40000 | 0 |
| Client, lendemain du début, non livré | 174000 | 0 | 0 |
| Chauffeur refuse, `REQUESTED` | 174000 | 0 | 0 |
| Chauffeur annule, confirmée | 174000 | 0 | 5000 |

  - Location à 10000, 30 % = 3000 < commission → chauffeur 0.
  - `the_driver_share_is_due_24_hours_after_the_cancellation`.
  - `a_driver_cancellation_debits_the_penalty_and_demotes_the_listing` : solde −5000 (négatif possible), transaction liée à la réservation, `demoted_until` = +30 jours ; paramètre à 0 → aucune transaction.
  - `a_driver_cancellation_after_the_first_day_still_costs_the_penalty`.
  - `cancelling_twice_has_one_effect` : client puis chauffeur avec des instances périmées → un remboursement, zéro pénalité pour le second, réponse 400 « Cette réservation ne peut plus être annulée ».
  - `cancel_after_delivery_points_to_support` → 400 « Le véhicule est déjà livré : contactez le support ».
  - `the_refund_never_exceeds_the_amount_collected` : `PAYMENT_TEST_AMOUNT` 100 → 100 remboursés.
  - `cancelled_dates_can_be_booked_again`.
- [ ] **Step 2: Run** `php artisan test --filter=RentalCancellationTest` — Expected: FAIL.
- [ ] **Step 3: Implement** : verrou `drivers` puis `rentals` ; tout dans une transaction sauf `refundIfDue`. 30 % = `intdiv(rental_amount * 30, 100)`.
- [ ] **Step 4: Run** `php artisan test --filter='RentalCancellationTest|RentalPaymentTest'` — Expected: PASS.
- [ ] **Step 5: Proposer le commit** `feat(location): annulation, remboursement et pénalité`

### Task 9: Livraison, retour, versement et tâche automatique

**Files:**
- Create: `app/Rentals/RentalFulfilment.php`, `app/Console/Commands/ProcessRentals.php`
- Modify: `app/Rentals/RentalPayouts.php`, `app/Http/Controllers/API/{RentalAPIController,DriverRentalAPIController}.php`, `routes/api.php`, `app/Console/Kernel.php`
- Test: `tests/Feature/Rentals/{RentalFulfilmentTest,RentalPayoutTest,ProcessRentalsTest}.php`

**Interfaces (Produces):**
- `RentalFulfilment::deliver(Rental $r, array $photoUrls)`, `confirmReception(Rental $r)`, `returnVehicle(Rental $r, array $photoUrls)`, `markReady(Rental $r)`, `finishAutomatically(Rental $r)` : renvoient `Rental`.
- `RentalPayouts::pay(int $payoutId): bool`
- Commande `rentals:process`, `everyMinute()->withoutOverlapping(10)`.

- [ ] **Step 1: Write the failing tests**
  - Livraison : 3 photos → 422 ; avant le jour de début → 400 ; sinon `ONGOING` et client notifié. Réception : enregistrée une seule fois, par le client seul.
  - Retour : sans photo → 422 ; avant le dernier jour → 400 ; sinon `FINISHED` et versement de 169000.
  - Échéance : jour, fin le 12, retour le 12 à 18:00 → due le 14 à 00:00 ; nuit, retour le 13 à 06:00 → le 14 à 07:00 ; retour le 13 à 10:00 (jour) → le 14 à 10:00.
  - `ready_shortens_the_turnaround` : fin le 12, remise en état de 3 jours, prêt le 14 → `blocked_until` = 13 ; jamais avant `end_date` ; refusé avant `FINISHED`.
  - `a_payout_is_credited_once` : `pay` deux fois → un crédit, une transaction avec `rental_id`, réservation `CLOSED` ; pour une annulée, elle reste `CANCELLED`.
  - `held_or_not_due_payouts_are_not_credited`.
  - `ProcessRentalsTest`, commande lancée **deux fois** à chaque cas : non payée après 30 min → annulée ; paiement encore ouvert chez l'opérateur → conservée ; `respond_by` dépassé → annulée, 174000 remboursés ; remboursement manquant → créé ; non livrée le lendemain → un seul `Log::critical` ; toujours non livrée après `endsAt()` → annulée, 174000 remboursés ; retour non déclaré 24 h après `endsAt()` → `FINISHED`, alerte, versement dû 24 h plus tard ; annonce publiée ou refusée au dashboard → chauffeur notifié une fois, avec le motif ; annulation faite par l'admin → remboursement, client et chauffeur notifiés une fois.
  - `one_failing_rental_does_not_stop_the_others`.
- [ ] **Step 2: Run** `php artisan test --filter='RentalFulfilmentTest|RentalPayoutTest|ProcessRentalsTest'` — Expected: FAIL.
- [ ] **Step 3: Implement.** `pay` : verrou `drivers`, `rentals`, versement ; crédit et statut dans la même transaction. Une annulation admin se reconnaît à `cancelled_by='admin'` et `cancel_notified_at` vide.
- [ ] **Step 4: Run** — Expected: PASS.
- [ ] **Step 5: Proposer le commit** `feat(location): livraison, retour et versement au chauffeur`

### Task 10: Cohabitation avec les courses et l'ancien parcours

**Files:**
- Modify: `app/Services/NearestDriverAssignmentService.php:239-275`, `app/Services/{DriverNuitAssignmentService,DriverEnSemaineAssignmentService,DriverLocationAssignmentService}.php`, `app/Http/Controllers/API/OrderInvitationAPIController.php` (`accept`), `app/Http/Controllers/API/OrderAPIController.php` (`store`, avant `DB::beginTransaction`), `deleteAccount` de `DriverAPIController` et `CustomerAPIController`
- Test: `tests/Feature/Rentals/{RentalVsOrdersTest,LegacyRentalGateTest,RentalAccountDeletionTest}.php`

**Interfaces:**
- Consumes: `RentalAvailability::{excludeDriversWithRental, driverHasRental, orderWindowEnd}`, `RentalMarketplace::isEnabled`.

- [ ] **Step 1: Write the failing tests**
  - `a_booked_driver_receives_no_ride`, par type de course, aux limites de la fenêtre de la Task 5 ; réservation annulée → invité.
  - `a_booked_driver_receives_no_legacy_rental_on_those_dates`.
  - `accepting_an_invitation_is_refused_when_a_rental_covers_the_days` → 400 « Vous avez une location sur ces dates » ; invitation close et recherche relancée, comme un refus.
  - `a_booking_and_a_ride_accepted_together_give_one_winner` : deux processus, même méthode que la Task 7.
  - `LegacyRentalGateTest` : ouvert, du 10 au 16 (7 jours) → 400 « Mettez à jour l'application pour louer un véhicule », aucune commande créée ; du 10 au 17 → créée, même prix qu'avant ; fermé → les deux créées.
  - Suppression de compte : réservation `IN_PROGRESS` ou versement `PENDING|HELD` → 400 ; sinon acceptée.
- [ ] **Step 2: Run** `php artisan test --filter='RentalVsOrdersTest|LegacyRentalGateTest|RentalAccountDeletionTest'` — Expected: FAIL.
- [ ] **Step 3: Implement.** Dans `accept`, verrou du chauffeur, contrôle, invitation et `driver_id` de la commande dans une même transaction ; notifications après commit.
- [ ] **Step 4: Run** `composer test` — Expected: PASS, sans modifier un test existant.
- [ ] **Step 5: Proposer le commit** `feat(location): courses et anciennes locations tiennent compte des réservations`

### Task 11: Invitation des chauffeurs et documentation

**Files:**
- Create: `app/Console/Commands/InviteDriversToListVehicles.php`, `docs/INTEGRATION_MOBILE_LOCATION.md`
- Modify: `docs/PAIEMENTS.md`, `docs/REGLES_PASSATION_ET_ATTRIBUTION_COMMANDES.md`
- Test: `tests/Feature/Rentals/InviteDriversCommandTest.php`

**Interfaces (Produces):** `rentals:invite-drivers {--dry-run}`

- [ ] **Step 1: Write the failing tests** : un brouillon par véhicule d'un chauffeur actif dont `services` contient `location`, `day_price` = `day_location_price` (vide si absent), photos du véhicule non reprises (leur position est inconnue) ; une notification par chauffeur, même avec deux véhicules ; relancée → ni doublon ni notification ; `--dry-run` n'écrit rien.
- [ ] **Step 2: Run** `php artisan test --filter=InviteDriversCommandTest` — Expected: FAIL.
- [ ] **Step 3: Implement** la commande.
- [ ] **Step 4: Écrire la documentation.** Guide mobile : chaque route avec requête et réponse réelles tirées des tests, statuts, erreurs 409 et 503, temps réel, écran « Mes locations ». `PAIEMENTS.md` : troisième parcours de paiement et mise en service dans l'ordre de la spec §13, dont `SELECT * FROM pg_available_extensions WHERE name = 'btree_gist'` en production.
- [ ] **Step 5: Run** `composer test` — Expected: PASS.
- [ ] **Step 6: Proposer le commit** `feat(location): invitation des chauffeurs et guide d'intégration`

### Task 12: Dashboard — validation des annonces et paramètres (`ouego_admin`)

Le dépôt est aujourd'hui sur `feat/driver-withdrawals`, et son `develop` local est en retard : demander au porteur du projet la branche de départ avant de modifier un fichier.

**Files:**
- Create: `app/Models/{RentalListing,RentalListingPhoto}.php`, `app/Services/RentalListingReview.php`, `app/Policies/RentalListingPolicy.php`, `app/Filament/Resources/RentalListingResource.php` et `Pages/{List,View}*.php`, `tests/Concerns/CreatesRentalSchema.php`
- Modify: `app/Models/Setting.php`
- Test: `tests/Feature/{RentalListingReviewTest,RentalListingResourceTest,SettingResourceTest}.php`

**Interfaces (Produces):**
- `RentalListingReview::publish(RentalListing $l, User $by, int $seenRevision, bool $newVerified): bool` ; `reject(RentalListing $l, User $by, int $seenRevision, string $reason): bool`. Un seul `UPDATE` conditionné à `status = PENDING_REVIEW` et `revision = $seenRevision`, qui vide `decision_notified_at`.

- [ ] **Step 1: Write the failing tests**
  - Publier → `PUBLISHED`, `reviewed_by`, `reviewed_at` ; refuser sans motif → `InvalidArgumentException`.
  - `a_listing_edited_during_review_is_not_published` : `revision` changée → `false`, rien d'écrit, message « L'annonce a été modifiée, relisez-la ».
  - `a_new_vehicle_needs_an_explicit_check` : état `new` sans confirmation → `InvalidArgumentException`.
  - Ressource : filtre par défaut « à valider », badge, photos, documents, prix à côté de `day_location_price` ; ni création ni modification. Tous les utilisateurs du dashboard peuvent valider.
  - Paramètres `RENTAL_*` et `LOCATION_COMMISSION_OUEGO` : aide affichée, entiers ≥ 0 (`0` ou `1` pour l'ouverture), réservés aux super-admins.
- [ ] **Step 2: Run** `php artisan test --filter='RentalListing|SettingResourceTest'` — Expected: FAIL.
- [ ] **Step 3: Implement** sur le modèle de `WithdrawalReview` et `DriverWithdrawalResource`. La révision lue est celle de l'ouverture de la page ou de la fenêtre d'action, transmise par un champ caché, jamais relue à l'envoi.
- [ ] **Step 4: Run** `php artisan test` — Expected: PASS.
- [ ] **Step 5: Proposer le commit** `feat(location): validation des annonces`

### Task 13: Dashboard — locations et versements (`ouego_admin`)

**Files:**
- Create: `app/Models/{Rental,RentalPayout,RentalPhoto,RentalHistory}.php`, `app/Services/RentalPayoutReview.php`, `app/Policies/RentalPolicy.php`, `app/Filament/Resources/RentalResource.php` et `Pages/{List,View}*.php`
- Modify: `app/Models/{Invoice,PaymentRefund,Payment}.php`, `app/Filament/Resources/{PaymentResource,PaymentRefundResource}.php`
- Test: `tests/Feature/{RentalPayoutReviewTest,RentalResourceTest,PaymentRefundResourceTest}.php`

**Interfaces (Produces):**
- `RentalPayoutReview::hold(RentalPayout $p, User $by, string $reason): bool` (`PENDING→HELD`), `release(RentalPayout $p, User $by): bool` (`HELD→PENDING`), `cancelAndRefund(RentalPayout $p, User $by, string $reason): bool`.

- [ ] **Step 1: Write the failing tests**
  - Bloquer et débloquer ; versement déjà `PAID` → `false` ; motif obligatoire pour bloquer et annuler.
  - `cancel_and_refund_is_atomic` : versement `PENDING|HELD` → `CANCELLED`, réservation `FINISHED` → `CANCELLED` avec `cancelled_by='admin'`, `refund_amount = total_amount`, `cancel_notified_at` vide, ligne d'historique ; si le versement est `PAID`, rien n'est écrit. Réservation déjà `CANCELLED` → `false`.
  - Les trois actions sont réservées aux super-admins.
  - Ressource en lecture seule : montants, historique, photos de livraison et de retour, paiement, remboursement.
  - Un paiement ou remboursement de location affiche un lien vers la location ; ceux des commandes ne changent pas.
- [ ] **Step 2: Run** `php artisan test --filter='Rental|PaymentRefundResourceTest'` — Expected: FAIL.
- [ ] **Step 3: Implement.** `cancelAndRefund` verrouille la réservation avant le versement, comme l'API.
- [ ] **Step 4: Run** `php artisan test` — Expected: PASS.
- [ ] **Step 5: Proposer le commit** `feat(location): suivi des locations et des versements`

### Task 14: Vérification de bout en bout

**Files:**
- Test: `tests/Feature/Rentals/RentalEndToEndTest.php` (`ouego_backend`)

- [ ] **Step 1: Write the test** `from_listing_to_payout`, par HTTP et commandes seulement, en avançant l'horloge : annonce créée et soumise → publiée par un `UPDATE` identique à celui du dashboard → recherche → réservation à 174000 → webhook de paiement → acceptation → livraison → réception → retour → `rentals:process` 24 h après → solde du chauffeur +169000, réservation `CLOSED`, une seule transaction.
- [ ] **Step 2: Run** `composer test` dans `ouego_backend` et `php artisan test` dans `ouego_admin` — Expected: PASS dans les deux.
- [ ] **Step 3: Vérifier les migrations** sur la base de test : `migrate:fresh`, `migrate:rollback --step=2`, `migrate`, avec les variables `DB_*` de `phpunit.xml`, jamais celles du `.env` — Expected: aucune erreur.
- [ ] **Step 4: Proposer le commit** `test(location): parcours complet de l'annonce au versement`
