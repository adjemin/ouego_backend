<?php

namespace App\Rentals\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Opération de location refusée : message en français destiné à l'app, rendu tel quel par l'API.
 */
class RentalRefused extends RuntimeException
{
    public function __construct(string $message, public readonly int $httpCode = 400, public readonly array $data = [])
    {
        parent::__construct($message);
    }

    /** Refus attendu : rien à signaler dans les logs. */
    public function report(): bool
    {
        return true;
    }

    public function render(): JsonResponse
    {
        return response()->json(array_filter([
            'success' => false,
            'message' => $this->getMessage(),
            'data' => $this->data ?: null,
        ], fn ($value) => $value !== null), $this->httpCode);
    }
}
