<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\AppBaseController;
use App\Http\Requests\API\CancelOwnRentalRequest;
use App\Http\Requests\API\CreateRentalRequest;
use App\Http\Requests\API\ExtendRentalRequest;
use App\Http\Requests\API\StopRentalRequest;
use App\Http\Resources\Rentals\CustomerRentalResource;
use App\Models\Rental;
use App\Models\RentalListing;
use App\Payments\Exceptions\GatewayException;
use App\Payments\Exceptions\PaymentProviderUnavailable;
use App\Payments\Exceptions\PaymentRefused;
use App\Rentals\Exceptions\RentalRefused;
use App\Rentals\RentalBooking;
use App\Rentals\RentalCancellation;
use App\Rentals\RentalFulfilment;
use App\Rentals\RentalPeriods;
use App\Rentals\RentalExtensions;
use App\Rentals\RentalStop;
use App\Rentals\RentalMarketplace;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Réservations du client connecté. */
class RentalAPIController extends AppBaseController
{
    public function __construct(private RentalBooking $booking)
    {
    }

    public function index(): JsonResponse
    {
        $page = Rental::with(CustomerRentalResource::RELATIONS)
            ->where('customer_id', auth('api-customers')->id())->orderByDesc('id')->paginate(20);

        return $this->sendResponse([
            'items' => CustomerRentalResource::collection($page->getCollection())->resolve(),
            'total' => $page->total(),
            'per_page' => $page->perPage(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ], 'Réservations récupérées avec succès');
    }

    public function show($id): JsonResponse
    {
        return $this->respond($this->own($id), 'Réservation récupérée avec succès');
    }

    public function store(CreateRentalRequest $request): JsonResponse
    {
        RentalMarketplace::assertOpen();

        $listing = RentalListing::visible()->whereKey($request->integer('rental_listing_id'))->first()
            ?? throw new RentalRefused('Véhicule introuvable', 404);

        try {
            $rental = $this->booking->create(auth('api-customers')->user(), $listing, $request->validated());
        } catch (PaymentProviderUnavailable $e) {
            return $this->paymentErrorResponse($e);
        }

        return $this->respond($rental, 'Réservation enregistrée, payez-la sous 30 minutes');
    }

    public function pay($id, Request $request): JsonResponse
    {
        $rental = $this->own($id);
        $method = $request->input('payment_method');
        if (! is_string($method) || $method === '') {
            return $this->sendError('Le champ payment_method est obligatoire', 422);
        }

        try {
            $payment = $this->booking->pay($rental, $method);
        } catch (GatewayException|PaymentProviderUnavailable|PaymentRefused $e) {
            return $this->paymentErrorResponse($e);
        }

        return $this->sendResponse($payment->toArray(), 'Paiement enregistré avec succès');
    }

    public function payPeriod($id, $sequence, Request $request, RentalPeriods $periods): JsonResponse
    {
        $rental = $this->own($id);
        $method = $request->input('payment_method');
        if (! is_string($method) || $method === '') {
            return $this->sendError('Le champ payment_method est obligatoire', 422);
        }

        try {
            $payment = $periods->pay($rental, (int) $sequence, $method);
        } catch (GatewayException|PaymentProviderUnavailable|PaymentRefused $e) {
            return $this->paymentErrorResponse($e);
        }

        return $this->sendResponse($payment->toArray(), 'Paiement enregistré avec succès');
    }

    public function cancel($id, CancelOwnRentalRequest $request, RentalCancellation $cancellation): JsonResponse
    {
        $rental = $cancellation->cancel(
            $this->own($id), 'customer', auth('api-customers')->id(), $request->validated('reason') ?? 'Annulée par le client',
            (int) $request->validated('expected_refund'),
        );

        return $this->respond($rental, 'Réservation annulée');
    }

    public function stop($id, StopRentalRequest $request, RentalStop $stops): JsonResponse
    {
        $rental = $stops->stop(
            $this->own($id), 'customer', auth('api-customers')->id(), $request->validated('reason'), today(),
            (int) $request->validated('expected_refund'),
        );

        return $this->respond($rental, 'Location arrêtée');
    }

    public function extend($id, ExtendRentalRequest $request, RentalExtensions $extensions): JsonResponse
    {
        $rental = $this->own($id);
        $extensions->request($rental, Carbon::parse($request->validated('end_date')), (int) $request->validated('expected_amount'));

        return $this->respond($rental->fresh(), 'Demande de prolongation envoyée au chauffeur');
    }

    public function cancelExtension($id, $extensionId, RentalExtensions $extensions): JsonResponse
    {
        $rental = $this->own($id);
        $extension = $rental->extensions()->whereKey((int) $extensionId)->first() ?? throw new RentalRefused('Demande introuvable', 404);

        return $this->respond($extensions->cancel($extension, auth('api-customers')->user()), 'Demande de prolongation annulée');
    }

    public function confirmReception($id, RentalFulfilment $fulfilment): JsonResponse
    {
        return $this->respond($fulfilment->confirmReception($this->own($id)), 'Réception confirmée');
    }

    private function own($id): Rental
    {
        return Rental::where('customer_id', auth('api-customers')->id())->whereKey((int) $id)->first()
            ?? throw new RentalRefused('Réservation introuvable', 404);
    }

    private function respond(Rental $rental, string $message): JsonResponse
    {
        return $this->sendResponse((new CustomerRentalResource($rental->load(CustomerRentalResource::RELATIONS)))->resolve(), $message);
    }
}
