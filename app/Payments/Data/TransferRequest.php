<?php

namespace App\Payments\Data;

/** Transfert Mobile Money sortant (remboursement, retrait chauffeur). $amount en XOF. */
final class TransferRequest
{
    public function __construct(
        public readonly string $recipientPhone,
        public readonly string $method,
        public readonly int $amount,
        public readonly string $reference,
        public readonly string $description,
    ) {
    }
}
