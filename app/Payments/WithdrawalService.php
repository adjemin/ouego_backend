<?php

namespace App\Payments;

use App\Models\Driver;
use App\Models\DriverWithdrawal;
use App\Models\Transaction;
use App\Payments\Exceptions\PaymentRefused;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cycle de vie d'un retrait chauffeur : le solde est débité à la demande, puis re-crédité
 * (une seule fois) si le retrait est annulé ou rejeté.
 */
class WithdrawalService
{
    public const MIN_NET = 100;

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
            throw new PaymentRefused('Montant trop élevé pour le paiement en ligne, veuillez payer en espèces');
        }

        $quote = WithdrawalFees::quote($amount, $method);
        if ($quote['net_amount'] < self::MIN_NET) {
            throw new PaymentRefused('Montant trop faible : le montant net doit être d\'au moins '.self::MIN_NET.' FCFA');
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

            return DriverWithdrawal::create([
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
}
