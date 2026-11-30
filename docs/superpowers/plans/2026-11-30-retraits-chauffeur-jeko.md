# Retraits chauffeur par Jèko — plan d'implémentation

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Un chauffeur demande un retrait (montant, moyen, numéro), un super-admin le valide dans `ouego_admin`, l'API envoie le montant net par transfert Jèko et suit son issue ; tout retrait finit envoyé ou re-crédité.

**Architecture:** Nouvelle table `driver_withdrawals` et service `App\Payments\WithdrawalService` dans `ouego_backend`. `ouego_admin` n'écrit que les transitions de revue (update conditionnel) ; `payments:reconcile` (chaque minute) envoie les `APPROVED`, relit les `PROCESSING`, re-crédite les `REJECTED`/`CANCELLED` et notifie les validations. Le transfert Jèko des remboursements est extrait en opération générique `transfer` du contrat `PaymentGateway`.

**Tech Stack:** Laravel (PHP 8.2), PostgreSQL/PostGIS, PHPUnit, file `database`, Reverb ; `ouego_admin` : Laravel 11 + Filament 3.

**Spec:** `docs/superpowers/specs/2026-11-30-retraits-chauffeur-jeko-design.md`

## Global Constraints

- Montants entiers en XOF ; `amount` ≥ 100 et ≤ `maxAmount()` de l'opérateur actif ; `net_amount = amount - fee_amount` ≥ 100.
- Frais : `fee_amount = ceil(amount × pct / 100) + fixed`, `pct` = setting `WITHDRAWAL_FEE_PERCENT_<METHOD en majuscules>` sinon `WITHDRAWAL_FEE_PERCENT` sinon 0 ; `fixed` = `WITHDRAWAL_FEE_FIXED` sinon 0. Figé à la demande.
- Une seule demande ouverte par chauffeur : statuts `REQUESTED`, `APPROVED`, `PROCESSING`, `FAILED`.
- Référence `WD-{ulid}` ; référence de transfert `{reference}-{transfer_sequence}`, `transfer_sequence` n'augmente qu'après un refus définitif de l'opérateur.
- Essais : délais 5, 15, 30, 60 min ; 5 essais (`config('payments.refund_max_attempts')`) puis `FAILED` + `Log::critical('Retrait en échec', …)`.
- Messages d'erreur API en français, exacts : « Solde insuffisant », « Vous avez déjà un retrait en cours », « Montant trop faible après frais », « Moyen de paiement non supporté », « Numéro de téléphone invalide », « Veuillez mettre à jour l'application pour effectuer un retrait », « Ce retrait ne peut plus être annulé ».
- `ouego_admin` ne contient aucune clé Jèko et n'appelle pas l'API ; seules transitions qu'il écrit : `REQUESTED→APPROVED`, `REQUESTED→REJECTED`, `FAILED→REJECTED`, `FAILED→APPROVED` ; réservées au rôle `super-admin`.
- Webhook : jamais de 500 après validation de signature.
- Pas de commit sans demander au porteur du projet en mode natif ; en mode subagent, chaque tâche commite sur la branche `feat/driver-withdrawals-jeko` (backend) / `feat/driver-withdrawals` créée depuis `develop` (admin).

## Review Focus

1. Numéros saisis avec espaces, `+225`, `225`, ou 9/11 chiffres : les premiers normalisés en `+225XXXXXXXXXX`, les autres refusés 422 « Numéro de téléphone invalide ». → Task 2.
2. Deux demandes simultanées du même chauffeur : une seule passe, le solde n'est débité qu'une fois. → Task 3.
3. `payments:reconcile` exécuté deux fois sur un `REJECTED` : un seul re-crédit. → Task 5.
4. Le chauffeur annule pendant que le super-admin valide : une seule transition gagne (update conditionnel côté admin, verrou côté API). → Tasks 3 et 8.
5. L'opérateur actif change ou le moyen n'est plus supporté entre la demande et l'envoi : l'envoi utilise l'opérateur actif à l'envoi ; un `PaymentProviderUnavailable` reporte l'essai sans consommer de référence. → Task 4.

---

### Task 1: Transfert générique dans la couche opérateur

**Files:**
- Create: `app/Payments/Data/TransferRequest.php`
- Modify: `app/Payments/Contracts/PaymentGateway.php`, `app/Payments/Gateways/JekoGateway.php:149-224`, `tests/Support/FakePaymentGateway.php`
- Test: `tests/Unit/Payments/JekoGatewayTest.php`

**Interfaces:**
- Produces:
  - `final class TransferRequest { __construct(public readonly string $recipientPhone, public readonly string $method, public readonly int $amount, public readonly string $reference, public readonly string $description) }`
  - `PaymentGateway::transfer(TransferRequest $request): GatewayRefundResult` — statuts `PaymentRefund::PROCESSING|SUCCESSFUL|FAILED` (chaînes partagées avec les retraits).
  - `PaymentGateway::fetchTransferStatus(string $providerTransferId): GatewayRefundResult`
  - `FakePaymentGateway` : `public array $transferRequests = []` (les `TransferRequest` reçues), `public ?GatewayRefundResult $nextTransfer`, `public ?GatewayRefundResult $nextTransferStatus`, `public bool $failTransfer` (lève `GatewayException`).

- [ ] **Step 1: Write the failing tests** dans `JekoGatewayTest` :
  - `test_transfer_creates_a_contact_then_a_transfer` : `Http::fake` contacts → `{id: 'c1'}`, transfers → `{id: 't1', status: 'pending'}` ; `transfer(new TransferRequest('0700000001', 'orange', 4900, 'WD-X-1', 'Retrait OUEGO WD-X'))` renvoie statut `PROCESSING`, id `t1` ; la requête transfers contient `amountCents = 490000`, `reference = 'WD-X-1'`, `contactId = 'c1'` ; la requête contacts contient `paymentMethod = 'orange_money'` et `identifier.number = '+2250700000001'`.
  - `test_transfer_409_is_processing_without_id`, `test_transfer_4xx_is_failed_with_error`, `test_transfer_5xx_throws_gateway_exception`.
  - `test_fetch_transfer_status_maps_success` : GET `/partner_api/transfers/t1` → `{status: 'success', id: 't1'}` → `SUCCESSFUL`.
- [ ] **Step 2: Run** `php artisan test --filter=JekoGatewayTest` — Expected: FAIL (méthode `transfer` absente).
- [ ] **Step 3: Implement** `transfer` / `fetchTransferStatus` dans `JekoGateway` en déplaçant le corps actuel de `refund` / `fetchRefundStatus` ; `refund()` construit un `TransferRequest` (`recipient_phone`, `recipient_method ?: payment_method_code`, `amount`, `providerReference()`, `'Remboursement OUEGO '.$payment->payment_reference`) et délègue ; garder la garde « Numéro du payeur inconnu ». Le nom du contact devient `'OUEGO '.$request->reference`. Ajouter les deux méthodes au contrat et au fake.
- [ ] **Step 4: Run** `php artisan test --filter='JekoGatewayTest|OrderRefundTest|ReconcilePaymentsTest|JekoWebhookTest'` — Expected: PASS (remboursements inchangés).
- [ ] **Step 5: Commit** `refactor(payments): transfert Mobile Money générique dans la couche opérateur`

### Task 2: Modèle `DriverWithdrawal`, numéro et frais

**Files:**
- Create: `database/migrations/2026_11_30_000001_create_driver_withdrawals_table.php`, `app/Models/DriverWithdrawal.php`, `app/Payments/PhoneNumber.php`, `app/Payments/WithdrawalFees.php`
- Test: `tests/Unit/Payments/PhoneNumberTest.php`, `tests/Feature/Payments/WithdrawalFeesTest.php`

**Interfaces:**
- Produces:
  - Table `driver_withdrawals` avec les colonnes du §5.1 de la spec, plus `approved_notified_at` (timestamp null). Index sur `status`, `driver_id`. `reference` unique, `transfer_sequence` défaut 1, `attempts` défaut 0.
  - `DriverWithdrawal` : constantes `REQUESTED, APPROVED, PROCESSING, SUCCESSFUL, FAILED, REJECTED, CANCELLED` (valeurs = noms en majuscules) ; `const OPEN = [REQUESTED, APPROVED, PROCESSING, FAILED]` ; `providerReference(): string` ; `static findByProviderReference(?string): ?self` (ne matche que `WD-…-n`) ; `driver(): BelongsTo` ; `transaction(): BelongsTo` ; casts entiers/datetimes.
  - `PhoneNumber::normalizeCi(string $raw): ?string` → `+225` + 10 chiffres, ou `null`.
  - `WithdrawalFees::quote(int $amount, string $method): array{amount:int, fee_amount:int, net_amount:int}`.

- [ ] **Step 1: Write the failing tests**
  - `PhoneNumberTest` : `'07 00 00 00 01'`, `'0700000001'`, `'2250700000001'`, `'+225 07 00 00 00 01'` → `'+2250700000001'` ; `'070000000'`, `'07000000011'`, `'abc'`, `'+33612345678'` → `null`.
  - `WithdrawalFeesTest` : sans setting → `{5000, 0, 5000}` ; `WITHDRAWAL_FEE_PERCENT=1` → `{5000, 50, 4950}` ; `WITHDRAWAL_FEE_PERCENT=1.5`, `WITHDRAWAL_FEE_FIXED=25`, amount 1001 → fee `ceil(15.015)+25 = 41` ; `WITHDRAWAL_FEE_PERCENT_WAVE=2` prime sur le général pour `wave`, pas pour `orange`. (`Setting::flushCache()` après chaque écriture.)
- [ ] **Step 2: Run** `php artisan test --filter='PhoneNumberTest|WithdrawalFeesTest'` — Expected: FAIL.
- [ ] **Step 3: Implement** migration, modèle, `PhoneNumber`, `WithdrawalFees` (lit `Setting::get`, valeurs numériques en chaîne).
- [ ] **Step 4: Run** même commande — Expected: PASS ; `php artisan migrate:fresh --env=testing` sans erreur via la suite.
- [ ] **Step 5: Commit** `feat(withdrawals): table driver_withdrawals, normalisation du numéro et calcul des frais`

### Task 3: Demande, devis, liste et annulation (API chauffeur)

**Files:**
- Create: `app/Payments/WithdrawalService.php`, `app/Http/Controllers/API/DriverWithdrawalAPIController.php`
- Modify: `app/Http/Controllers/API/DriverAPIController.php:793-865` (`withdrawBalance` délègue au service), `routes/api.php` (après la ligne 164)
- Test: `tests/Feature/Payments/DriverWithdrawalRequestTest.php`

**Interfaces:**
- Consumes: Task 2 (`DriverWithdrawal`, `PhoneNumber`, `WithdrawalFees`), `PaymentGatewayManager::active()`.
- Produces:
  - `WithdrawalService::request(Driver $driver, int $amount, string $method, string $phone): DriverWithdrawal` — lève `PaymentRefused` (400) ou `PaymentProviderUnavailable` (503).
  - `WithdrawalService::cancelByDriver(DriverWithdrawal $withdrawal): DriverWithdrawal` — lève `PaymentRefused('Ce retrait ne peut plus être annulé')`.
  - `WithdrawalService::releaseBalance(DriverWithdrawal $withdrawal): bool` — re-crédit idempotent (true si crédité maintenant) ; utilisé aussi par Task 5.
  - Routes (middleware `auth.driver:api-drivers`) : `POST drivers/transactions/balance/withdraw` (inchangé), `GET drivers/withdrawals/quote`, `GET drivers/withdrawals`, `PUT drivers/withdrawals/{id}/cancel` — `quote` déclarée avant `{id}`.

- [ ] **Step 1: Write the failing tests** (chauffeur `current_balance = 10000`, `FakePaymentGateway::install()`, `WITHDRAWAL_FEE_PERCENT=1`) :
  - `a_request_debits_the_balance_and_creates_a_requested_withdrawal` : POST `{amount: 5000, payment_method: 'wave', phone: '07 00 00 00 01'}` → 200 ; `data.status = 'REQUESTED'`, `fee_amount = 50`, `net_amount = 4950`, `recipient_phone = '+2250700000001'`, `reference` commence par `WD-` ; solde 5000 ; une transaction `debit` 5000 `SUCCESSFUL` ; transaction `withdrawal` `PENDING` liée par `transaction_id`.
  - `an_old_app_request_without_method_or_phone_gets_422_update_message` : `{amount: 400}` → 422, message « Veuillez mettre à jour l'application pour effectuer un retrait ».
  - `invalid_phone_is_422`, `unsupported_method_is_400`, `amount_above_balance_is_400_solde_insuffisant`, `net_below_100_is_400` (amount 100, `WITHDRAWAL_FEE_FIXED=10`), `provider_not_configured_is_503`.
  - `a_second_open_request_is_refused` : deux POST successifs → second 400 « Vous avez déjà un retrait en cours », solde débité une seule fois.
  - `concurrent_requests_debit_once` : deux appels directs `WithdrawalService::request` dans deux connexions n'est pas simulable en PHPUnit ; à la place, vérifier que `request` verrouille la ligne `drivers` (`lockForUpdate`) et relit `current_balance` et les demandes ouvertes **après** le verrou (test : solde modifié en base entre le chargement du modèle et l'appel → la décision utilise la valeur en base).
  - `quote_returns_fee_and_net` : GET `quote?amount=5000&payment_method=wave` → `{amount: 5000, fee_amount: 50, net_amount: 4950}`.
  - `list_returns_only_own_withdrawals_newest_first`.
  - `cancel_requested_recredits_once` : PUT cancel → `CANCELLED`, solde 10000, une transaction `credit` 5000, `balance_released_at` rempli ; second PUT → 400 « Ce retrait ne peut plus être annulé », pas de second crédit.
  - `cancel_approved_is_refused` ; `cancel_other_driver_withdrawal_is_404`.
- [ ] **Step 2: Run** `php artisan test --filter=DriverWithdrawalRequestTest` — Expected: FAIL.
- [ ] **Step 3: Implement** le service (transaction DB, `Driver::whereKey()->lockForUpdate()->first()`, puis `debitBalance` sur l'instance verrouillée), le contrôleur (réponses via `sendResponse` / `paymentErrorResponse`, 422 pour validation), et `releaseBalance` (verrou de la demande, ne fait rien si `balance_released_at` non null ou statut ∉ {`REJECTED`, `CANCELLED`} ; `creditBalance`, transaction `withdrawal` → `FAILED`).
- [ ] **Step 4: Run** `php artisan test --filter='DriverWithdrawalRequestTest|ApiRoutesSmokeTest'` — Expected: PASS.
- [ ] **Step 5: Commit** `feat(withdrawals): demande, devis, liste et annulation des retraits chauffeur`

### Task 4: Envoi, suivi et webhook des transferts

**Files:**
- Create: `app/Jobs/ProcessWithdrawal.php`
- Modify: `app/Payments/WithdrawalService.php`, `app/Console/Commands/ReconcilePayments.php:42-50`, `app/Http/Controllers/API/PaymentWebhookController.php` (`handleTransfer`)
- Test: `tests/Feature/Payments/DriverWithdrawalSendTest.php`

**Interfaces:**
- Consumes: Task 1 (`transfer`, `fetchTransferStatus`), Task 3.
- Produces:
  - `WithdrawalService::process(int $withdrawalId): void` — envoie un `APPROVED` dû, sous verrou.
  - `WithdrawalService::refresh(DriverWithdrawal $withdrawal): void` — relit un `PROCESSING` avec `provider_transfer_id`.
  - `ProcessWithdrawal` (`$tries = 1`, appelle `process`).
  - Dans `ReconcilePayments::handle` : `processWithdrawals()` après `processRefunds()` — dispatch `ProcessWithdrawal` pour les `APPROVED` (`next_attempt_at` null ou passé), `refresh` des `PROCESSING` (relus si `updated_at` ≤ now−1 min), log critical unique « Retrait bloqué en cours de transfert » au-delà de 24 h (marqueur dans `last_error`, comme les remboursements).

- [ ] **Step 1: Write the failing tests** (demande `APPROVED` créée directement en base, `net_amount = 4950`) :
  - `an_approved_withdrawal_is_sent_with_the_net_amount` : `artisan('payments:reconcile')` → fake a reçu un `TransferRequest` avec `amount = 4950`, `method = 'wave'`, `reference = '{ref}-1'`, `recipientPhone = '+2250700000001'` ; statut `PROCESSING`, `provider` = `fake`, `provider_transfer_id` rempli, `attempts = 1`.
  - `a_requested_withdrawal_is_never_sent` : statut `REQUESTED` → aucun `TransferRequest`.
  - `processing_then_success_marks_successful` : `nextTransferStatus = SUCCESSFUL` → `SUCCESSFUL`, `sent_at` rempli, transaction `withdrawal` `SUCCESSFUL`, solde inchangé.
  - `a_409_is_processing_without_id_and_the_webhook_attaches_it` : `nextTransfer = PROCESSING` sans id ; webhook fake `kind = transfer`, `reference = '{ref}-1'`, `provider_payment_id = 'tx9'` → `provider_transfer_id = 'tx9'`.
  - `a_definitive_refusal_retries_with_a_new_reference` : `nextTransfer = FAILED` → `APPROVED`, `transfer_sequence = 2`, `next_attempt_at` ≈ +5 min ; essai suivant (temps avancé) envoie `{ref}-2`.
  - `an_ambiguous_error_retries_with_the_same_reference` : `failTransfer = true` → `transfer_sequence = 1` au second essai.
  - `five_failures_mark_failed_and_log_critical` (`Log::spy()`).
  - `provider_unavailable_postpones_without_consuming_an_attempt` (Review Focus 5) : setting opérateur vers un code inconnu → statut `APPROVED`, `attempts = 0`, `next_attempt_at` dans le futur.
  - `the_transfer_webhook_finds_a_withdrawal_by_transfer_id` et `…_by_reference` ; `a_refund_transfer_webhook_is_unchanged` (les tests `JekoWebhookTest` existants restent verts).
- [ ] **Step 2: Run** `php artisan test --filter=DriverWithdrawalSendTest` — Expected: FAIL.
- [ ] **Step 3: Implement** `process` / `refresh` en miroir de `PaymentService::processRefund` / `refreshRefund` / `applyRefundResult` / `scheduleRefundRetry` (même backoff `[5, 15, 30, 60]`, même règle `transfer_sequence`). `provider` est renseigné au premier envoi avec `active()->code()` puis conservé. `handleTransfer` : chercher le remboursement, sinon `DriverWithdrawal` par `provider_transfer_id` puis `findByProviderReference`, même logique de rattachement 409, `try/catch \Throwable` sans 500.
- [ ] **Step 4: Run** `php artisan test --filter='DriverWithdrawalSendTest|JekoWebhookTest|ReconcilePaymentsTest'` — Expected: PASS.
- [ ] **Step 5: Commit** `feat(withdrawals): envoi par transfert Jèko, nouveaux essais et webhook`

### Task 5: Re-crédit des refus, notifications et temps réel

**Files:**
- Create: `app/Events/WithdrawalStatusUpdated.php`, `app/Payments/DriverNotifier.php`
- Modify: `app/Payments/WithdrawalService.php`, `app/Console/Commands/ReconcilePayments.php`, `app/Payments/PaymentService.php:587-615` (`notifyRefunded` utilise `DriverNotifier`)
- Test: `tests/Feature/Payments/DriverWithdrawalNotificationTest.php`

**Interfaces:**
- Consumes: Tasks 3-4.
- Produces:
  - `DriverNotifier::notify(int $driverId, string $title, string $subtitle, string $type, int $dataId): void` — `DriverNotification` + `SendPushNotificationDriver` par appareil (code extrait de `notifyRefunded`).
  - `WithdrawalStatusUpdated` : `broadcastOn` `private-drivers.{driver_id}`, `broadcastAs` `withdrawal.status.updated`, payload `{withdrawal_id, reference, status, amount}`, `ShouldDispatchAfterCommit`.
  - `ReconcilePayments` : `releaseClosedWithdrawals()` (`REJECTED`/`CANCELLED` sans `balance_released_at` → `releaseBalance`) et `notifyApprovedWithdrawals()` (statut ≠ `REQUESTED`, `reviewed_at` non null, `approved_notified_at` null, statut ∉ {`REJECTED`, `CANCELLED`} → notification « validé », `approved_notified_at = now()`), appelés **avant** `processWithdrawals()`.

- [ ] **Step 1: Write the failing tests** (`Queue::fake()`, `Event::fake([WithdrawalStatusUpdated::class])`) — textes exacts (montants formatés `number_format($x, 0, ',', ' ')`, numéro en `07 00 00 00 01`, libellé du moyen issu de `supportedMethods()`) :
  - `approval_notifies_once` : `APPROVED` + `reviewed_at` → reconcile deux fois → une seule `DriverNotification` « Retrait validé » / « Votre retrait de 5 000 F est validé, l'envoi est en cours », `type = driver_withdrawals`, `data_id` = id.
  - `a_relaunch_after_failed_does_not_renotify_approval`.
  - `success_notifies_with_net_amount` : « Retrait envoyé » / « 4 950 F (5 000 F moins 50 F de frais) ont été envoyés sur votre compte Wave 07 00 00 00 01 » ; sans frais : « 5 000 F ont été envoyés sur votre compte Wave 07 00 00 00 01 ».
  - `a_rejection_recredits_once_and_notifies` : `REJECTED`, `rejection_reason = 'Numéro erroné'` → reconcile deux fois → solde re-crédité une fois, « Retrait refusé » / « Votre retrait de 5 000 F a été refusé : Numéro erroné. Le montant est revenu sur votre solde ».
  - `failed_is_not_notified_to_the_driver`.
  - `each_status_change_broadcasts` : `REQUESTED` (demande), `CANCELLED`, `PROCESSING`, `SUCCESSFUL`, `REJECTED` → `WithdrawalStatusUpdated` dispatché avec le bon statut.
  - `refund_driver_notification_unchanged` (test existant `OrderRefundTest` vert).
- [ ] **Step 2: Run** `php artisan test --filter=DriverWithdrawalNotificationTest` — Expected: FAIL.
- [ ] **Step 3: Implement** ; le refus et l'annulation n'envoient la notification « refusé » que pour `REJECTED` (l'annulation par le chauffeur n'est pas notifiée).
- [ ] **Step 4: Run** `php artisan test --filter='DriverWithdrawal|OrderRefundTest'` — Expected: PASS.
- [ ] **Step 5: Commit** `feat(withdrawals): re-crédit des refus, notifications et event temps réel`

### Task 6: Fin de l'ancien retrait et de l'ancien webhook

**Files:**
- Create: `app/Console/Commands/CancelLegacyWithdrawals.php` (`withdrawals:cancel-legacy`)
- Modify: `routes/api.php:68-71` (supprimer `payments/webhook` POST et GET), `app/Http/Controllers/API/PaymentAPIController.php` (supprimer `webhook`, `isWithdrawal`, `validateTransaction`, `cancelTransaction` et imports inutilisés), `tests/Feature/Payments/DriverWalletPaymentFlowTest.php` (supprimer les tests de retrait par webhook, lignes ~156-320, garder ceux du dépôt), `tests/Feature/Regression/ApiRoutesSmokeTest.php` si une exclusion visait ces routes
- Test: `tests/Feature/Payments/CancelLegacyWithdrawalsTest.php`

**Interfaces:**
- Produces: commande `withdrawals:cancel-legacy {--dry-run}` : cible les transactions `type = withdrawal`, `status = CREATED`, `user_source = drivers`, sans ligne `driver_withdrawals` ; transaction → `FAILED`, `Payment` lié (via facture `order_source = transactions`) → `CANCELLED` ; notification « Retrait annulé » / « Votre demande de retrait de X F a été annulée suite à une mise à jour. Vous pouvez en faire une nouvelle depuis l'application. » ; aucun mouvement de solde ; affiche le nombre traité. `--dry-run` n'écrit rien et affiche le nombre.

- [ ] **Step 1: Write the failing tests** : ancien retrait (transaction `CREATED` + facture + `Payment INITIATED`) → commande → transaction `FAILED`, paiement `CANCELLED`, solde inchangé, une notification ; relancer → 0 traité ; `--dry-run` → rien modifié, sortie « 1 » ; une demande `driver_withdrawals` n'est pas touchée ; `POST /api/v1/payments/webhook` → 404.
- [ ] **Step 2: Run** `php artisan test --filter='CancelLegacyWithdrawalsTest'` — Expected: FAIL.
- [ ] **Step 3: Implement** commande + suppressions.
- [ ] **Step 4: Run** `php artisan test` (suite complète) — Expected: PASS.
- [ ] **Step 5: Commit** `feat(withdrawals): annulation des anciens retraits et retrait de l'ancien webhook`

### Task 7: Documentation

**Files:**
- Modify: `docs/PAIEMENTS.md` (§3 : supprimer le paragraphe sur l'ancien webhook ; §4 : étapes retraits de `payments:reconcile` ; nouveau § « Retraits chauffeur » : états, settings `WITHDRAWAL_FEE_*` à remplir depuis le contrat Jèko, avant déploiement `php artisan withdrawals:cancel-legacy --dry-run` puis sans option, procédure pour un retrait `FAILED` : vérifier dans le Dashboard Jèko qu'aucun transfert `WD-…` n'est parti, puis Relancer ou Refuser dans le dashboard ; solde du magasin partagé avec les remboursements)
- Modify: `docs/INTEGRATION_MOBILE_PAIEMENT_JEKO.md` (§3 : nouvelle section « Retrait » — devis, demande `{amount, payment_method, phone}`, erreurs, liste, annulation, libellés du tableau 5.8 de la spec, event `withdrawal.status.updated`, notifications ; supprimer la note « Les retraits ne passent pas par Jèko »)

- [ ] **Step 1: Write** les deux sections avec les endpoints, messages et statuts exacts des tâches 3-6.
- [ ] **Step 2: Verify** : chaque route citée existe (`php artisan route:list --path=drivers/withdrawals`), chaque message d'erreur cité figure dans le code (`grep`).
- [ ] **Step 3: Commit** `docs(withdrawals): exploitation et intégration mobile des retraits` (inclut `INTEGRATION_MOBILE_PAIEMENT_JEKO.md`, jusque-là non suivi).

### Task 8: Revue des retraits dans `ouego_admin`

Dépôt `/Users/monmackbook/Documents/adjemin/ouego_admin`, branche `feat/driver-withdrawals` depuis `develop`.

**Files:**
- Create: `app/Models/DriverWithdrawal.php`, `app/Services/WithdrawalReview.php`, `app/Policies/DriverWithdrawalPolicy.php`, `app/Filament/Resources/DriverWithdrawalResource.php` + `Pages/ListDriverWithdrawals.php`, `Pages/ViewDriverWithdrawal.php`
- Modify: `phpunit.xml` (décommenter `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:` pour que les tests ne touchent jamais la base partagée)
- Test: `tests/Feature/WithdrawalReviewTest.php`

**Interfaces:**
- Consumes: table `driver_withdrawals` (Task 2, même schéma).
- Produces:
  - `WithdrawalReview::approve(DriverWithdrawal $w, User $by): bool`, `reject(DriverWithdrawal $w, User $by, string $reason): bool`, `relaunch(DriverWithdrawal $w, User $by): bool` — chacune un seul `UPDATE … WHERE id = ? AND status IN (<attendus>)`, renvoie false si 0 ligne ; `reject` lève `InvalidArgumentException` si motif vide ; `relaunch` : `attempts = 0`, `next_attempt_at = null`, `transfer_sequence + 1`, `provider_transfer_id = null`.
  - `DriverWithdrawalPolicy::review(User $user): bool` → `$user->role === 'super-admin'` ; `viewAny`/`view` → true ; `create`/`update`/`delete` → false.

- [ ] **Step 1: Write the failing tests** (sqlite mémoire, `setUp` crée via `Schema::create` les tables `users` et `driver_withdrawals` minimales) :
  - `approve_moves_requested_to_approved_with_reviewer` ; `approve_twice_returns_false_second_time` ; `approve_a_cancelled_withdrawal_returns_false` (Review Focus 4).
  - `reject_requires_a_reason` ; `reject_from_failed_sets_rejected_and_reason`.
  - `relaunch_only_from_failed_and_bumps_sequence`.
  - `only_super_admin_can_review` (policy : `admin` → false, `super-admin` → true, null → false).
- [ ] **Step 2: Run** `php artisan test --filter=WithdrawalReviewTest` — Expected: FAIL.
- [ ] **Step 3: Implement** service, policy, modèle (lecture + `driver()` vers `Driver`).
- [ ] **Step 4: Run** même commande — Expected: PASS.
- [ ] **Step 5: Implement** la ressource Filament « Retraits » (icône `heroicon-o-banknotes`, navigationSort 5, badge = nombre de `REQUESTED` + `FAILED`) : colonnes et filtre du §5.7 de la spec (filtre par défaut `REQUESTED`,`FAILED`) ; page de vue avec solde actuel du chauffeur et ses 20 dernières transactions, `last_error`, `attempts`, `reference` ; actions **Valider**, **Refuser** (formulaire motif requis), **Relancer** (modale avec le texte « Vérifiez dans le Dashboard Jèko qu'aucun transfert n'est parti pour la référence {reference} »), visibles et autorisées via `->authorize('review')` ; si le service renvoie false : notification Filament « Cette demande a déjà été traitée ». Pas d'action de création, d'édition ni de suppression.
- [ ] **Step 6: Verify** manuellement : `php artisan serve` sur une base locale migrée par le backend ; un compte `admin` voit la liste sans boutons d'action ; un `super-admin` valide une demande `REQUESTED` → `APPROVED` en base.
- [ ] **Step 7: Commit** (dépôt admin) `feat(withdrawals): validation des retraits chauffeur par un super-admin`
