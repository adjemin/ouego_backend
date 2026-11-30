<?php

namespace App\Console\Commands;

use App\Models\Driver;
use App\Models\DriverWithdrawal;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Transaction;
use App\Payments\DriverNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Annule, une fois au déploiement, les retraits chauffeur de l'ancien système (transaction CREATED, facture et
 * paiement INITIATED, jamais débités) : leur webhook n'existe plus, ils ne pourraient plus aboutir.
 */
class CancelLegacyWithdrawals extends Command
{
    protected $signature = 'withdrawals:cancel-legacy {--dry-run : Compte les retraits concernés sans rien modifier}';

    protected $description = 'Annule les anciens retraits chauffeur en attente (ancien système)';

    public function handle(): int
    {
        $query = Transaction::query()
            ->where('type', Transaction::TYPE_WITHDRAWAL)
            ->where('status', Transaction::CREATED)
            ->where('user_source', 'drivers')
            ->whereNotIn('id', DriverWithdrawal::query()->whereNotNull('transaction_id')->select('transaction_id'));

        if ($this->option('dry-run')) {
            $this->info((string) $query->count());

            return self::SUCCESS;
        }

        $done = 0;

        foreach ($query->orderBy('id')->get() as $candidate) {
            $notify = DB::transaction(function () use ($candidate) {
                $transaction = Transaction::whereKey($candidate->id)->lockForUpdate()->first();
                if ($transaction === null || $transaction->status !== Transaction::CREATED) {
                    return null;
                }

                $transaction->status = Transaction::FAILED;
                $transaction->save();

                $invoiceIds = Invoice::where('order_source', 'transactions')->where('order_id', $transaction->id)->pluck('id');
                Payment::whereIn('invoice_id', $invoiceIds)->update([
                    'status' => Payment::STATUS_CANCELLED,
                    'is_waiting' => false,
                    'is_completed' => true,
                ]);

                return $transaction;
            });

            if ($notify === null) {
                continue;
            }

            $done++;

            if (Driver::whereKey($notify->user_id)->exists()) {
                DriverNotifier::notify(
                    (int) $notify->user_id,
                    'Retrait annulé',
                    'Votre demande de retrait de '.number_format($notify->amount, 0, ',', ' ').' F a été annulée suite à une mise à jour. Vous pouvez en faire une nouvelle depuis l\'application.',
                    'transactions',
                    (int) $notify->id
                );
            }
        }

        $this->info((string) $done);

        return self::SUCCESS;
    }
}
