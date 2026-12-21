<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\AppBaseController;
use App\Http\Requests\API\BlockRentalDaysRequest;
use App\Http\Requests\API\SaveRentalListingRequest;
use App\Http\Resources\Rentals\DriverListingResource;
use App\Models\RentalListing;
use App\Models\RentalUnavailability;
use App\Rentals\Exceptions\RentalRefused;
use App\Rentals\ListingGaps;
use App\Rentals\ListingService;
use Illuminate\Http\JsonResponse;

/** Annonces de location du chauffeur connecté. */
class DriverRentalListingAPIController extends AppBaseController
{
    public function __construct(private ListingService $listings)
    {
    }

    public function index(): JsonResponse
    {
        $listings = RentalListing::notArchived()->with(['engin', 'photos'])
            ->where('driver_id', auth('api-drivers')->id())
            ->orderByDesc('id')
            ->get();

        return $this->sendResponse(DriverListingResource::collection($listings)->resolve(), 'Annonces récupérées avec succès');
    }

    public function show($id): JsonResponse
    {
        return $this->respond($this->own($id), 'Annonce récupérée avec succès');
    }

    /** Avant d'ouvrir le formulaire d'annonce. Un véhicule incomplet est une réponse normale (200), pas une erreur. */
    public function checkVehicle($enginId): JsonResponse
    {
        $check = $this->listings->checkVehicle(auth('api-drivers')->user(), (int) $enginId);

        return $this->sendResponse($check, match (true) {
            $check['missing_details'] !== [] => ListingGaps::summary($check['missing_details']),
            $check['listing'] !== null => 'Ce véhicule a déjà une annonce',
            default => 'Ce véhicule est prêt : vous pouvez créer votre annonce',
        });
    }

    public function store(SaveRentalListingRequest $request): JsonResponse
    {
        return $this->respond($this->listings->create(auth('api-drivers')->user(), $request->validated()), 'Annonce enregistrée avec succès');
    }

    public function update($id, SaveRentalListingRequest $request): JsonResponse
    {
        return $this->respond($this->listings->update($this->own($id), $request->validated()), 'Annonce mise à jour avec succès');
    }

    public function submit($id): JsonResponse
    {
        return $this->respond($this->listings->submit($this->own($id)), 'Annonce envoyée pour validation');
    }

    public function suspend($id): JsonResponse
    {
        return $this->respond($this->listings->suspend($this->own($id)), 'Annonce suspendue');
    }

    public function resume($id): JsonResponse
    {
        return $this->respond($this->listings->resume($this->own($id)), 'Annonce de nouveau publiée');
    }

    public function destroy($id): JsonResponse
    {
        $this->listings->delete($this->own($id));

        return $this->sendSuccess('Annonce supprimée avec succès');
    }

    public function unavailabilities($id): JsonResponse
    {
        $days = $this->own($id)->unavailabilities()->where('end_date', '>=', today())->get();

        return $this->sendResponse($days->map(fn ($u) => $this->period($u))->all(), 'Jours bloqués récupérés avec succès');
    }

    public function block($id, BlockRentalDaysRequest $request): JsonResponse
    {
        $unavailability = $this->listings->block(
            $this->own($id), $request->date('start_date'), $request->date('end_date'), $request->validated('reason'),
        );

        return $this->sendResponse($this->period($unavailability), 'Jours bloqués avec succès');
    }

    public function unblock($id, $unavailabilityId): JsonResponse
    {
        $unavailability = $this->own($id)->unavailabilities()->whereKey((int) $unavailabilityId)->first()
            ?? throw new RentalRefused('Période introuvable', 404);
        $this->listings->unblock($unavailability);

        return $this->sendSuccess('Jours libérés avec succès');
    }

    private function period(RentalUnavailability $unavailability): array
    {
        return $unavailability->only(['id', 'reason']) + [
            'start_date' => $unavailability->start_date->toDateString(),
            'end_date' => $unavailability->end_date->toDateString(),
        ];
    }

    /** L'annonce d'un autre chauffeur, ou archivée, répond comme une annonce inexistante. */
    private function own($id): RentalListing
    {
        return RentalListing::notArchived()->where('driver_id', auth('api-drivers')->id())->whereKey((int) $id)->first()
            ?? throw new RentalRefused('Annonce introuvable', 404);
    }

    private function respond(RentalListing $listing, string $message): JsonResponse
    {
        // Dès le brouillon : l'app signale ce qui manque au véhicule avant que le chauffeur remplisse toute l'annonce
        return $this->sendResponse(
            (new DriverListingResource($listing))->resolve() + ['missing_details' => $this->listings->missingDetails($listing)],
            $message,
        );
    }
}
