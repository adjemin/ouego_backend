<?php

namespace App\Services;

use App\Models\DeliveryType;

/**
 * Attribution des commandes de nuit : règles communes uniquement.
 * La fenêtre de recherche (20h - 07h) est gérée par DriverAssignmentService.
 */
class DriverNuitAssignmentService extends NearestDriverAssignmentService
{
    protected function deliveryTypeCode(): ?string
    {
        return DeliveryType::TYPE_DE_NUIT;
    }
}
