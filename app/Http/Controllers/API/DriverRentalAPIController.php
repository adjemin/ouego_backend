<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\AppBaseController;
use App\Http\Requests\API\AcceptRentalRequest;
use App\Http\Requests\API\CancelRentalRequest;
use App\Http\Requests\API\DesignateDriverRequest;
use App\Http\Requests\API\RentalPhotosRequest;
use App\Http\Requests\API\StopRentalRequest;
use App\Http\Resources\Rentals\DriverRentalResource;
use App\Models\Rental;
use App\Models\RentalExtension;
use App\Rentals\Exceptions\RentalRefused;
use App\Rentals\RentalBooking;
use App\Rentals\RentalCancellation;
use App\Rentals\RentalExtensions;
use App\Rentals\RentalFulfilment;
use App\Rentals\RentalStop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/** Réservations des véhicules du chauffeur connecté. */
class DriverRentalAPIController extends AppBaseController
{
    public function index(): JsonResponse
    {
        $page = $this->visible()->with(DriverRentalResource::RELATIONS)->orderByDesc('id')->paginate(20);

        return $this->sendResponse([
            'items' => DriverRentalResource::collection($page->getCollection())->resolve(),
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

    public function accept($id, AcceptRentalRequest $request, RentalBooking $booking): JsonResponse
    {
        $rental = $booking->accept(
            $this->own($id), auth('api-drivers')->user(),
            $request->validated('designated_driver_name'), $request->validated('designated_driver_phone'),
        );

        return $this->respond($rental, 'Réservation acceptée');
    }

    public function designateDriver($id, DesignateDriverRequest $request, RentalBooking $booking): JsonResponse
    {
        $rental = $booking->designateDriver(
            $this->own($id), auth('api-drivers')->user(),
            $request->validated('designated_driver_name'), $request->validated('designated_driver_phone'),
        );

        return $this->respond($rental, 'Conducteur enregistré');
    }

    public function refuse($id, RentalCancellation $cancellation): JsonResponse
    {
        return $this->respond($cancellation->refuse($this->own($id), auth('api-drivers')->user()), 'Demande refusée');
    }

    public function cancel($id, CancelRentalRequest $request, RentalCancellation $cancellation): JsonResponse
    {
        $rental = $cancellation->cancel(
            $this->own($id), 'driver', auth('api-drivers')->id(), $request->validated('reason') ?? 'Annulée par le chauffeur',
        );

        return $this->respond($rental, 'Réservation annulée');
    }

    public function deliver($id, RentalPhotosRequest $request, RentalFulfilment $fulfilment): JsonResponse
    {
        return $this->respond($fulfilment->deliver($this->own($id), $request->validated('photos')), 'Livraison enregistrée');
    }

    public function returnVehicle($id, RentalPhotosRequest $request, RentalFulfilment $fulfilment): JsonResponse
    {
        return $this->respond($fulfilment->returnVehicle($this->own($id), $request->validated('photos')), 'Retour enregistré');
    }

    public function requestStop($id, StopRentalRequest $request, RentalStop $stops): JsonResponse
    {
        $rental = $this->own($id);
        $stops->requestByDriver($rental, auth('api-drivers')->user(), $request->validated('reason'));

        return $this->respond($rental, "Demande d'arrêt envoyée à Ouego");
    }

    public function withdrawStop($id, RentalStop $stops): JsonResponse
    {
        $rental = $this->own($id);
        $stops->withdraw($rental, auth('api-drivers')->user());

        return $this->respond($rental, "Demande d'arrêt retirée");
    }

    public function acceptExtension($id, $extensionId, RentalExtensions $extensions): JsonResponse
    {
        return $this->respond($extensions->accept($this->extension($id, $extensionId), auth('api-drivers')->user()), 'Prolongation acceptée');
    }

    public function refuseExtension($id, $extensionId, RentalExtensions $extensions): JsonResponse
    {
        return $this->respond($extensions->refuse($this->extension($id, $extensionId), auth('api-drivers')->user()), 'Prolongation refusée');
    }

    private function extension($id, $extensionId): RentalExtension
    {
        return $this->own($id)->extensions()->whereKey((int) $extensionId)->first() ?? throw new RentalRefused('Demande introuvable', 404);
    }

    public function ready($id, RentalFulfilment $fulfilment): JsonResponse
    {
        return $this->respond($fulfilment->markReady($this->own($id)), 'Véhicule de nouveau disponible');
    }

    /** Le chauffeur ne voit une demande qu'une fois payée : respond_by est alors renseigné. */
    private function visible(): Builder
    {
        return Rental::where('driver_id', auth('api-drivers')->id())->whereNotNull('respond_by');
    }

    private function own($id): Rental
    {
        return $this->visible()->whereKey((int) $id)->first() ?? throw new RentalRefused('Réservation introuvable', 404);
    }

    private function respond(Rental $rental, string $message): JsonResponse
    {
        return $this->sendResponse((new DriverRentalResource($rental->load(DriverRentalResource::RELATIONS)))->resolve(), $message);
    }
}
