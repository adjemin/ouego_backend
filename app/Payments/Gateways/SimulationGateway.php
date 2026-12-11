<?php

namespace App\Payments\Gateways;

use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Payments\Contracts\PaymentGateway;
use App\Payments\Data\GatewayCheckout;
use App\Payments\Data\GatewayPaymentStatus;
use App\Payments\Data\GatewayRefundResult;
use App\Payments\Data\GatewayWebhookEvent;
use App\Payments\Data\TransferRequest;
use App\Payments\Exceptions\GatewayException;
use App\Payments\Exceptions\InvalidWebhookSignature;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Opérateur simulé pour les environnements de test : aucun argent ne circule, aucun appel externe.
 *
 * Le client choisit l'issue du paiement sur une page OUEGO (PaymentSimulationController).
 * Actif seulement avec PAYMENT_SIMULATION_ENABLED=true, et jamais quand APP_ENV=production.
 */
class SimulationGateway implements PaymentGateway
{
    public const CODE = 'simulation';

    public function code(): string
    {
        return self::CODE;
    }

    public function isConfigured(): bool
    {
        return (bool) config('payments.providers.simulation.enabled') && ! app()->environment('production');
    }

    public function supportedMethods(): array
    {
        return [
            ['code' => 'wave', 'label' => 'Wave'],
            ['code' => 'orange', 'label' => 'Orange Money'],
            ['code' => 'mtn', 'label' => 'MTN MoMo'],
            ['code' => 'moov', 'label' => 'Moov Money'],
            ['code' => 'djamo', 'label' => 'Djamo'],
        ];
    }

    public function maxAmount(): int
    {
        return (int) config('payments.providers.simulation.max_amount');
    }

    public function createPayment(Payment $payment, string $method, string $successUrl, string $errorUrl): GatewayCheckout
    {
        $this->ensureEnabled();

        // Derrière le proxy Railway la requête arrive en http : APP_URL dit si la page doit s'ouvrir en https
        $secure = str_starts_with((string) config('app.url'), 'https://') ? true : null;

        return new GatewayCheckout(
            'sim-'.$payment->payment_reference,
            url("payments/simulation/{$payment->payment_reference}", [], $secure),
        );
    }

    /**
     * Toujours en attente : l'issue est appliquée dès le clic sur la page simulée. Un paiement laissé sans
     * réponse (ou dont la simulation a été coupée) expire donc normalement.
     */
    public function fetchPaymentStatus(Payment $payment): GatewayPaymentStatus
    {
        return new GatewayPaymentStatus(GatewayPaymentStatus::PENDING);
    }

    public function parseWebhook(Request $request): GatewayWebhookEvent
    {
        throw new InvalidWebhookSignature('Simulation : aucun webhook accepté');
    }

    public function refund(PaymentRefund $refund, Payment $payment): GatewayRefundResult
    {
        return $this->acceptTransfer();
    }

    public function fetchRefundStatus(PaymentRefund $refund): GatewayRefundResult
    {
        return $this->fetchTransferStatus((string) $refund->provider_refund_id);
    }

    /** Accepté puis confirmé à la lecture suivante (payments:reconcile), comme un vrai transfert. */
    public function transfer(TransferRequest $request): GatewayRefundResult
    {
        return $this->acceptTransfer();
    }

    public function fetchTransferStatus(string $providerTransferId): GatewayRefundResult
    {
        $this->ensureEnabled();

        return new GatewayRefundResult(PaymentRefund::SUCCESSFUL, $providerTransferId);
    }

    private function acceptTransfer(): GatewayRefundResult
    {
        $this->ensureEnabled();

        return new GatewayRefundResult(PaymentRefund::PROCESSING, 'sim-'.Str::ulid());
    }

    /** @throws GatewayException */
    private function ensureEnabled(): void
    {
        if (! $this->isConfigured()) {
            throw new GatewayException('Simulation : désactivée sur cet environnement');
        }
    }
}
