<?php

namespace App\Rentals;

use App\Events\CustomerNotificationCreated;
use App\Events\RentalStatusUpdated;
use App\Jobs\SendSms;
use App\Models\CustomerNotification;
use App\Models\Rental;
use App\Models\RentalListing;
use App\Payments\DriverNotifier;
use App\Payments\PhoneNumber;

/** Notifications, SMS et temps réel d'une réservation. À appeler une fois la transaction validée. */
class RentalNotifier
{
    public function statusChanged(Rental $rental): void
    {
        RentalStatusUpdated::dispatch($rental);

        match ($rental->status) {
            Rental::REQUESTED => $this->requested($rental),
            Rental::CONFIRMED => $this->customer($rental, 'Réservation confirmée', "Le chauffeur a accepté votre location {$this->dates($rental)}"),
            Rental::ONGOING => $this->customer($rental, 'Véhicule livré', 'Le chauffeur a déclaré la livraison. Confirmez la réception du véhicule'),
            Rental::FINISHED => $this->customer($rental, 'Location terminée', "Location {$this->dates($rental)} terminée. En cas de problème, contactez le support sous 24 h"),
            Rental::CANCELLED => $this->cancelled($rental),
            default => null,
        };
    }

    public function paidOut(Rental $rental, int $amount): void
    {
        RentalStatusUpdated::dispatch($rental);
        $this->driver($rental, 'Versement reçu', "{$this->money($amount)} crédités pour la location {$this->dates($rental)}");
    }

    /** Premier jour sans livraison déclarée : le chauffeur peut avoir oublié, et perdrait tout. */
    public function deliveryReminder(Rental $rental): void
    {
        $this->driver($rental, 'Livraison non déclarée', "Déclarez la livraison avec vos photos. {$this->deliveryDeadline($rental)}");
        $this->sms($rental, "Location {$this->dates($rental)} : déclarez la livraison dans l'application. {$this->deliveryDeadline($rental)}");
    }

    public function neverDelivered(Rental $rental): void
    {
        $this->driver($rental, 'Livraison non déclarée', "Le client peut maintenant annuler. {$this->deliveryDeadline($rental)}");
        $this->customer($rental, 'Véhicule non livré ?', "Le chauffeur n'a pas déclaré la livraison. Vous pouvez annuler et être remboursé en entier");
    }

    /** Décision prise dans le dashboard. */
    public function listingReviewed(RentalListing $listing): void
    {
        [$title, $subtitle] = $listing->status === RentalListing::PUBLISHED
            ? ['Annonce publiée', 'Votre véhicule est maintenant visible par les clients']
            : ['Annonce refusée', "Motif : {$listing->rejection_reason}. Corrigez l'annonce puis envoyez-la à nouveau"];

        DriverNotifier::notify($listing->driver_id, $title, $subtitle, $listing->getTable(), $listing->id);
    }

    private function requested(Rental $rental): void
    {
        $amount = $this->money($rental->driver_amount);
        $deadline = $rental->respond_by->format('H\hi');

        $this->customer($rental, 'Paiement reçu', "Votre demande est envoyée au chauffeur. Réponse avant {$deadline}");
        $this->driver($rental, 'Nouvelle demande de location', "Location {$this->dates($rental)}, {$amount} pour vous. Répondez avant {$deadline}");

        $this->sms($rental, "Nouvelle demande de location {$this->dates($rental)}, {$amount} pour vous. Répondez avant {$deadline} dans l'application.");
    }

    /** Celui qui annule le sait déjà ; le chauffeur n'est prévenu que s'il avait reçu la demande. */
    private function cancelled(Rental $rental): void
    {
        if ($rental->cancelled_by !== 'customer') {
            $refund = $rental->refund_amount > 0 ? ". {$this->money($rental->refund_amount)} vous seront remboursés" : '';
            $this->customer($rental, 'Réservation annulée', "Location {$this->dates($rental)} : {$rental->cancel_reason}{$refund}");
        }
        if ($rental->cancelled_by !== 'driver' && $rental->respond_by) {
            $this->driver($rental, 'Réservation annulée', "Location {$this->dates($rental)} : {$rental->cancel_reason}");
        }
    }

    private function customer(Rental $rental, string $title, string $subtitle): void
    {
        event(new CustomerNotificationCreated(CustomerNotification::create([
            'customer_id' => $rental->customer_id,
            'title' => $title,
            'subtitle' => $subtitle,
            'data_id' => $rental->id,
            'type' => $rental->getTable(),
            'is_read' => false,
            'is_received' => false,
            'meta_data' => null,
        ])));
    }

    private function driver(Rental $rental, string $title, string $subtitle): void
    {
        DriverNotifier::notify($rental->driver_id, $title, $subtitle, $rental->getTable(), $rental->id);
    }

    private function sms(Rental $rental, string $message): void
    {
        if ($phone = $rental->driver?->phone) {
            SendSms::dispatch(PhoneNumber::normalizeCi($phone) ?? '+'.ltrim($phone, '+'), "OUEGO: {$message}");
        }
    }

    private function deliveryDeadline(Rental $rental): string
    {
        return 'Sans déclaration, la location sera annulée sans versement le '.$rental->deliveryDeadline()->format('d/m à H\hi');
    }

    private function dates(Rental $rental): string
    {
        return $rental->start_date->eq($rental->end_date)
            ? 'le '.$rental->start_date->format('d/m')
            : "du {$rental->start_date->format('d/m')} au {$rental->end_date->format('d/m')}";
    }

    private function money(int $amount): string
    {
        return number_format($amount, 0, ',', ' ').' F';
    }
}
