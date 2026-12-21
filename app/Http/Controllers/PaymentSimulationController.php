<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Payments\Data\GatewayPaymentStatus;
use App\Payments\Gateways\SimulationGateway;
use App\Payments\PaymentService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Page de paiement de l'opérateur simulé (environnements de test) : remplace la page de Jèko.
 * 404 dès que la simulation est désactivée, et toujours en production.
 */
class PaymentSimulationController extends Controller
{
    public function __construct(private readonly SimulationGateway $gateway)
    {
    }

    public function show(string $reference): View|RedirectResponse
    {
        $payment = $this->findPayment($reference);

        if (! $this->isPayable($payment)) {
            return $this->backToApp($payment);
        }

        $labels = array_column($this->gateway->supportedMethods(), 'label', 'code');

        return view('payments.simulation', [
            'payment' => $payment,
            'method' => $labels[$payment->payment_method_code] ?? $payment->payment_method_code,
        ]);
    }

    public function complete(string $reference, Request $request, PaymentService $payments): RedirectResponse
    {
        $payment = $this->findPayment($reference);
        $result = $request->input('result');
        abort_unless(in_array($result, ['success', 'error'], true), 422);

        // Double clic ou retour arrière : un paiement déjà conclu ne change plus
        if ($this->isPayable($payment)) {
            $payments->applyStatus($payment, $result === 'success'
                ? new GatewayPaymentStatus(
                    GatewayPaymentStatus::SUCCESSFUL,
                    (int) $payment->amount,
                    payerMethod: $payment->payment_method_code,
                )
                : new GatewayPaymentStatus(GatewayPaymentStatus::FAILED));
        }

        return $this->backToApp($payment->fresh());
    }

    private function findPayment(string $reference): Payment
    {
        abort_unless($this->gateway->isConfigured(), 404);

        return Payment::where('provider', SimulationGateway::CODE)
            ->where('payment_reference', $reference)
            ->firstOrFail();
    }

    private function isPayable(Payment $payment): bool
    {
        return $payment->status === Payment::STATUS_PENDING;
    }

    /** Chemin relatif : garde le https du navigateur derrière le proxy. */
    private function backToApp(Payment $payment): RedirectResponse
    {
        $result = $payment->status === Payment::STATUS_SUCCESSFUL ? 'success' : 'error';

        return redirect()->away("/payments/return/{$payment->payment_reference}/{$result}");
    }
}
