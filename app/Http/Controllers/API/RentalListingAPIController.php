<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\AppBaseController;
use App\Http\Requests\API\ShowRentalListingRequest;
use App\Http\Requests\API\SearchRentalListingsRequest;
use App\Http\Resources\Rentals\ListingCardResource;
use App\Http\Resources\Rentals\ListingDetailResource;
use App\Models\RentalListing;
use App\Rentals\Exceptions\RentalRefused;
use App\Rentals\RentalAvailability;
use App\Rentals\RentalMarketplace;
use App\Rentals\RentalOffer;
use App\Rentals\RentalPricing;
use App\Rentals\RentalSearch;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;

/** Recherche et fiche des véhicules à louer, côté client. */
class RentalListingAPIController extends AppBaseController
{
    public function search(SearchRentalListingsRequest $request, RentalSearch $search): JsonResponse
    {
        RentalMarketplace::assertOpen();

        $criteria = $request->criteria();
        $page = $search->search($criteria);
        $offers = RentalOffer::forMany(
            $page->getCollection(), $request->start(), $request->end(), $criteria['shift'], $criteria['latitude'], $criteria['longitude'],
        );

        return $this->sendResponse([
            'items' => $page->getCollection()->map(fn ($l) => (new ListingCardResource($l, $offers[$l->id]))->resolve())->all(),
            'total' => $page->total(),
            'per_page' => $page->perPage(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ], 'Véhicules récupérés avec succès');
    }

    public function show($id, ShowRentalListingRequest $request, RentalAvailability $availability): JsonResponse
    {
        RentalMarketplace::assertOpen();

        $listing = RentalListing::with(['engin', 'photos'])->visible()->whereKey((int) $id)->first()
            ?? throw new RentalRefused('Véhicule introuvable', 404);
        [$latitude, $longitude] = [(float) $request->input('latitude'), (float) $request->input('longitude')];

        return $this->sendResponse((new ListingDetailResource(
            $listing,
            RentalOffer::for($listing, $request->start(), $request->end(), $request->input('shift'), $latitude, $longitude),
            $listing->acceptsShift($request->input('shift'))
                && $listing->acceptsDuration(RentalPricing::days($request->start(), $request->end()))
                && RentalListing::whereKey($listing->id)->withinReach($latitude, $longitude)->exists()
                && $availability->isFree($listing, $request->start(), $request->end()),
            $availability->unavailableDays($listing, $request->filled('month')
                ? Carbon::createFromFormat('!Y-m', $request->input('month')) : $request->start()),
        ))->resolve(), 'Véhicule récupéré avec succès');
    }
}
