<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\AppBaseController;
use App\Http\Requests\API\CancelOwnRentalRequest;
use App\Http\Requests\API\CreateRentalRequest;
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
use App\Rentals\RentalMarketplace;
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

    public function cancel($id, CancelOwnRentalRequest $request, RentalCancellation $cancellation): JsonResponse
    {
        $rental = $cancellation->cancel(
            $this->own($id), 'customer', auth('api-customers')->id(), $request->validated('reason') ?? 'Annulée par le client',
            (int) $request->validated('expected_refund'),
        );

        return $this->respond($rental, 'Réservation annulée');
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
