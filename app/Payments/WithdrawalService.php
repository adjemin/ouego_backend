<?php

namespace App\Payments;

use App\Events\WithdrawalStatusUpdated;
use App\Models\Driver;
use App\Models\DriverWithdrawal;
use App\Models\PaymentRefund;
use App\Models\Transaction;
use App\Payments\Contracts\PaymentGateway;
use App\Payments\Data\GatewayRefundResult;
use App\Payments\Data\TransferRequest;
use App\Payments\Exceptions\PaymentProviderUnavailable;
use App\Payments\Exceptions\PaymentRefused;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Cycle de vie d'un retrait chauffeur : le solde est débité à la demande, puis re-crédité
 * (une seule fois) si le retrait est annulé ou rejeté. Un retrait validé (APPROVED) est envoyé
 * en transfert Mobile Money, relancé par payments:reconcile, et suivi jusqu'à son issue.
 */
class WithdrawalService
{
    public const MIN_NET = 100;

    /** Délais (minutes) avant le nouvel essai n, comme pour les remboursements. */
    private const BACKOFF = [5, 15, 30, 60];

    /** Délai (minutes) quand aucun opérateur n'est disponible : aucun essai n'est consommé. */
    private const UNAVAILABLE_DELAY = 5;

    public function __construct(private PaymentGatewayManager $gateways)
    {
    }

    /**
     * @throws PaymentRefused
     * @throws Exceptions\PaymentProviderUnavailable
     */
    public function request(Driver $driver, int $amount, string $method, string $phone): DriverWithdrawal
    {
        $normalized = PhoneNumber::normalizeCi($phone);
        if ($normalized === null) {
            throw new PaymentRefused('Numéro de téléphone invalide');
        }

        $gateway = $this->gateways->active();

        if (! in_array($method, array_column($gateway->supportedMethods(), 'code'), true)) {
            throw new PaymentRefused('Moyen de paiement non supporté');
        }
        if ($amount > $gateway->maxAmount()) {
            throw new PaymentRefused('Montant trop élevé pour un retrait');
        }

        $quote = WithdrawalFees::quote($amount, $method);
        if ($quote['net_amount'] < self::MIN_NET) {
            throw new PaymentRefused('Montant trop faible après frais');
        }

        return DB::transaction(function () use ($driver, $amount, $method, $normalized, $gateway, $quote) {
            // Décision prise sur l'état en base, après verrou : deux demandes simultanées ne débitent qu'une fois
            $locked = Driver::whereKey($driver->getKey())->lockForUpdate()->firstOrFail();

            if (DriverWithdrawal::where('driver_id', $locked->id)->whereIn('status', DriverWithdrawal::OPEN)->exists()) {
                throw new PaymentRefused('Vous avez déjà un retrait en cours');
            }
            if (intval($locked->current_balance) < $amount) {
                throw new PaymentRefused('Solde insuffisant');
            }

            $transaction = Transaction::create([
                'user_id' => $locked->id,
                'status' => Transaction::PENDING,
                'type' => Transaction::TYPE_WITHDRAWAL,
                'user_source' => $locked->getTable(),
                'currency_code' => 'XOF',
                'amount' => $amount,
                'is_in' => false,
            ]);

            $locked->debitBalance($amount);

            $withdrawal = DriverWithdrawal::create([
                'driver_id' => $locked->id,
                'transaction_id' => $transaction->id,
                'amount' => $amount,
                'fee_amount' => $quote['fee_amount'],
                'net_amount' => $quote['net_amount'],
                'currency_code' => 'XOF',
                'payment_method' => $method,
                'recipient_phone' => $normalized,
                'status' => DriverWithdrawal::REQUESTED,
                'provider' => $gateway->code(),
                'reference' => 'WD-'.Str::ulid(),
            ]);
            $this->broadcast($withdrawal);

            return $withdrawal;
        });
    }

    /** @throws PaymentRefused */
    public function cancelByDriver(DriverWithdrawal $withdrawal): DriverWithdrawal
    {
        return DB::transaction(function () use ($withdrawal) {
            $locked = DriverWithdrawal::whereKey($withdrawal->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== DriverWithdrawal::REQUESTED) {
                throw new PaymentRefused('Ce retrait ne peut plus être annulé');
            }

            $locked->update(['status' => DriverWithdrawal::CANCELLED]);
            $this->releaseBalance($locked);
            $this->broadcast($locked);

            return $locked->refresh();
        });
    }

    /** Re-crédite le montant débité, une seule fois. Retourne true si le crédit a lieu maintenant. */
    public function releaseBalance(DriverWithdrawal $withdrawal): bool
    {
        return DB::transaction(function () use ($withdrawal) {
            $locked = DriverWithdrawal::whereKey($withdrawal->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->balance_released_at !== null
                || ! in_array($locked->status, [DriverWithdrawal::REJECTED, DriverWithdrawal::CANCELLED], true)) {
                return false;
            }

            $driver = Driver::whereKey($locked->driver_id)->lockForUpdate()->firstOrFail();
            $driver->creditBalance($locked->amount);

            $locked->update(['balance_released_at' => now()]);
            if ($locked->transaction_id) {
                Transaction::whereKey($locked->transaction_id)->update(['status' => Transaction::FAILED]);
            }

            $withdrawal->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }

    /**
     * Envoie un retrait APPROVED arrivé à échéance. Le verrou empêche deux envois simultanés ;
     * hors APPROVED (déjà en cours, abouti, rejeté…) rien n'est envoyé.
     */
    public function process(int $withdrawalId): void
    {
        $succeeded = DB::transaction(function () use ($withdrawalId) {
            /** @var DriverWithdrawal|null $withdrawal */
            $withdrawal = DriverWithdrawal::whereKey($withdrawalId)->lockForUpdate()->first();
            if (! $withdrawal || $withdrawal->status !== DriverWithdrawal::APPROVED
                || ($withdrawal->next_attempt_at && $withdrawal->next_attempt_at->isFuture())) {
                return false;
            }

            try {
                $gateway = $this->gatewayFor($withdrawal);
            } catch (PaymentProviderUnavailable $e) {
                // Rien n'a été envoyé : on reporte sans consommer d'essai ni de référence
                $withdrawal->last_error = mb_substr($e->getMessage(), 0, 1000);
                $withdrawal->next_attempt_at = now()->addMinutes(self::UNAVAILABLE_DELAY);
                $withdrawal->save();
                Log::warning('Retrait : aucun opérateur disponible, envoi reporté', [
                    'withdrawal_id' => $withdrawal->id,
                    'error' => $e->getMessage(),
                ]);

                return false;
            }

            $withdrawal->provider = $gateway->code();
            $withdrawal->attempts++;

            try {
                $result = $gateway->transfer(new TransferRequest(
                    $withdrawal->recipient_phone,
                    $withdrawal->payment_method,
                    (int) $withdrawal->net_amount,
                    $withdrawal->providerReference(),
                    'Retrait OUEGO '.$withdrawal->reference,
                ));
            } catch (\Throwable $e) {
                // Issue inconnue : le transfert existe peut-être, le prochain essai garde la même référence
                $this->scheduleRetry($withdrawal, $e->getMessage(), false);

                return false;
            }

            return $this->applyResult($withdrawal, $result);
        });

        if ($succeeded) {
            $this->afterSent($withdrawalId);
        }
    }

    /** Relit chez l'opérateur un retrait en cours de transfert. */
    public function refresh(DriverWithdrawal $withdrawal): void
    {
        $succeeded = DB::transaction(function () use ($withdrawal) {
            /** @var DriverWithdrawal|null $locked */
            $locked = DriverWithdrawal::whereKey($withdrawal->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== DriverWithdrawal::PROCESSING
                || empty($locked->provider_transfer_id) || empty($locked->provider)) {
                return false;
            }

            $result = $this->gateways->driver($locked->provider)->fetchTransferStatus($locked->provider_transfer_id);

            return $this->applyResult($locked, $result);
        });

        if ($succeeded) {
            $this->afterSent($withdrawal->id);
        }
    }

    /**
     * Transfert connu par le webhook mais dont l'id nous manque (réponse perdue, 409 au nouvel essai) :
     * on rattache son id s'il porte la référence du transfert courant. Le statut sera relu par refresh().
     * Un transfert d'une ancienne référence, ou autre que celui déjà rattaché, ne change rien mais est signalé :
     * il a pu partir en plus du transfert courant (double paiement possible).
     */
    public function attachTransfer(DriverWithdrawal $withdrawal, ?string $transferId, ?string $reference): void
    {
        DB::transaction(function () use ($withdrawal, $transferId, $reference) {
            $locked = DriverWithdrawal::whereKey($withdrawal->id)->lockForUpdate()->first();
            if (! $locked) {
                return;
            }

            $current = $locked->providerReference();
            $oldReference = $reference !== null && $reference !== $current;
            $otherTransfer = ! empty($transferId) && ! empty($locked->provider_transfer_id)
                && $transferId !== $locked->provider_transfer_id;
            if ($oldReference || $otherTransfer) {
                Log::critical('Retrait : transfert d\'une ancienne référence signalé — possible double paiement', [
                    'withdrawal_id' => $locked->id,
                    'reference' => $reference,
                    'transfer_id' => $transferId,
                    'current_reference' => $current,
                ]);

                return;
            }

            if (empty($transferId) || ! empty($locked->provider_transfer_id) || $reference !== $current) {
                return;
            }

            if (! in_array($locked->status, [DriverWithdrawal::APPROVED, DriverWithdrawal::PROCESSING, DriverWithdrawal::FAILED], true)) {
                Log::critical('Retrait clos : transfert signalé par l\'opérateur', [
                    'withdrawal_id' => $locked->id,
                    'status' => $locked->status,
                    'transfer_id' => $transferId,
                    'reference' => $reference,
                ]);

                return;
            }

            // Le transfert existe : plus aucun nouvel envoi, on le suit
            $locked->update([
                'provider_transfer_id' => $transferId,
                'status' => DriverWithdrawal::PROCESSING,
                'next_attempt_at' => null,
            ]);
            $this->broadcast($locked);
        });
    }

    /**
     * Opérateur du premier envoi : l'opérateur actif, ensuite conservé. Une fois un essai fait,
     * les suivants (et une relance admin) restent chez le même opérateur.
     */
    private function gatewayFor(DriverWithdrawal $withdrawal): PaymentGateway
    {
        $firstSend = $withdrawal->attempts === 0 && ($withdrawal->transfer_sequence ?? 1) === 1;

        if ($firstSend || empty($withdrawal->provider)) {
            return $this->gateways->active();
        }

        return $this->gateways->driver($withdrawal->provider);
    }

    /** Applique la réponse de l'opérateur ; renvoie true si le retrait vient d'aboutir. */
    private function applyResult(DriverWithdrawal $withdrawal, GatewayRefundResult $result): bool
    {
        if ($result->status === PaymentRefund::FAILED) {
            // Refus définitif : le prochain essai crée un nouveau transfert, donc une nouvelle référence
            $this->scheduleRetry($withdrawal, $result->error ?? 'Transfert refusé', true);

            return false;
        }

        $succeeded = $result->status === PaymentRefund::SUCCESSFUL;
        $previousStatus = $withdrawal->status;

        $withdrawal->provider_transfer_id = $result->providerRefundId ?? $withdrawal->provider_transfer_id;
        $withdrawal->status = $succeeded ? DriverWithdrawal::SUCCESSFUL : DriverWithdrawal::PROCESSING;
        $withdrawal->next_attempt_at = null;

        if ($succeeded) {
            // Le solde a été débité à la demande : seule la transaction passe en succès
            $withdrawal->sent_at = now();
            if ($withdrawal->transaction_id) {
                Transaction::whereKey($withdrawal->transaction_id)->update(['status' => Transaction::SUCCESSFUL]);
            }
        }

        $withdrawal->save();

        if ($withdrawal->status !== $previousStatus) {
            $this->broadcast($withdrawal);
        }

        return $succeeded;
    }

    private function scheduleRetry(DriverWithdrawal $withdrawal, string $error, bool $newTransfer): void
    {
        $withdrawal->last_error = mb_substr($error, 0, 1000);

        if ($newTransfer) {
            $withdrawal->transfer_sequence = ($withdrawal->transfer_sequence ?? 1) + 1;
            $withdrawal->provider_transfer_id = null;
        }

        if ($withdrawal->attempts >= (int) config('payments.refund_max_attempts')) {
            // Le solde reste débité : l'admin relance ou rejette le retrait
            $withdrawal->status = DriverWithdrawal::FAILED;
            $withdrawal->next_attempt_at = null;
            $withdrawal->save();
            $this->broadcast($withdrawal);
            Log::critical('Retrait en échec', [
                'withdrawal_id' => $withdrawal->id,
                'driver_id' => $withdrawal->driver_id,
                'net_amount' => $withdrawal->net_amount,
                'reference' => $withdrawal->reference,
                'error' => $withdrawal->last_error,
            ]);

            return;
        }

        $delay = self::BACKOFF[min(max($withdrawal->attempts - 1, 0), count(self::BACKOFF) - 1)];
        $withdrawal->status = DriverWithdrawal::APPROVED;
        $withdrawal->next_attempt_at = now()->addMinutes($delay);
        $withdrawal->save();
    }

    /** Retrait abouti, après commit : notifie le chauffeur de l'envoi. */
    private function afterSent(int $withdrawalId): void
    {
        $withdrawal = DriverWithdrawal::find($withdrawalId);
        if (! $withdrawal) {
            return;
        }

        $amount = self::money($withdrawal->amount);
        $sent = $withdrawal->fee_amount > 0
            ? self::money($withdrawal->net_amount)." F ({$amount} F moins ".self::money($withdrawal->fee_amount).' F de frais) ont été envoyés'
            : "{$amount} F ont été envoyés";

        DriverNotifier::notify(
            $withdrawal->driver_id,
            'Retrait envoyé',
            $sent.' sur votre compte '.$this->methodLabel($withdrawal).' '.self::displayPhone($withdrawal->recipient_phone),
            $withdrawal->getTable(),
            $withdrawal->id,
        );
    }

    /** Notification « retrait validé », envoyée une seule fois par le rattrapage. */
    public function notifyApproved(DriverWithdrawal $withdrawal): void
    {
        $claimed = DriverWithdrawal::whereKey($withdrawal->id)->whereNull('approved_notified_at')
            ->update(['approved_notified_at' => now()]);
        if (! $claimed) {
            return;
        }

        DriverNotifier::notify(
            $withdrawal->driver_id,
            'Retrait validé',
            "Votre retrait de ".self::money($withdrawal->amount)." F est validé, l'envoi est en cours",
            $withdrawal->getTable(),
            $withdrawal->id,
        );
        $this->broadcast($withdrawal);
    }

    /** Re-crédite un retrait REJECTED / CANCELLED ; seul un refus est notifié et diffusé. */
    public function releaseClosed(DriverWithdrawal $withdrawal): void
    {
        if (! $this->releaseBalance($withdrawal) || $withdrawal->status !== DriverWithdrawal::REJECTED) {
            return;
        }

        DriverNotifier::notify(
            $withdrawal->driver_id,
            'Retrait refusé',
            'Votre retrait de '.self::money($withdrawal->amount).' F a été refusé : '.$withdrawal->rejection_reason.'. Le montant est revenu sur votre solde',
            $withdrawal->getTable(),
            $withdrawal->id,
        );
        $this->broadcast($withdrawal);
    }

    private function broadcast(DriverWithdrawal $withdrawal): void
    {
        WithdrawalStatusUpdated::dispatch($withdrawal);
    }

    private static function money(int|string|null $amount): string
    {
        return number_format((int) $amount, 0, ',', ' ');
    }

    /** +2250700000001 → 07 00 00 00 01 */
    private static function displayPhone(string $phone): string
    {
        $digits = substr(preg_replace('/\D+/', '', $phone), -10);

        return trim(chunk_split($digits, 2, ' '));
    }

    private function methodLabel(DriverWithdrawal $withdrawal): string
    {
        try {
            $gateway = $withdrawal->provider ? $this->gateways->driver($withdrawal->provider) : $this->gateways->active();
            foreach ($gateway->supportedMethods() as $method) {
                if ($method['code'] === $withdrawal->payment_method) {
                    return $method['label'];
                }
            }
        } catch (\Throwable $e) {
            // Opérateur indisponible : on retombe sur le code
        }

        return $withdrawal->payment_method;
    }
}
