# Location de véhicules avec chauffeur — intégration dans les apps mobiles

Ce guide s'adresse aux développeurs des apps **client** et **chauffeur**. Paiement : voir
[INTEGRATION_MOBILE_PAIEMENT_JEKO.md](INTEGRATION_MOBILE_PAIEMENT_JEKO.md). Temps réel : voir [REVERB.md](REVERB.md).

## En bref

1. Le chauffeur complète une annonce par véhicule et la soumet. Ouego la publie ou la refuse.
2. Le client cherche un véhicule pour des dates et un chantier, ouvre la fiche, réserve et paie sous 30 min.
3. Le chauffeur répond sous 2 h, livre, puis déclare le retour, avec des photos.
4. Il est crédité 24 h après la fin.

Une réservation n'est **pas** une commande : elle n'apparaît pas dans les listes de commandes. Chaque app a besoin d'un
écran « Mes locations ».

Durée : 7 jours au plus, premier et dernier jours compris. Au-delà, l'app garde l'ancien parcours (`orders/create`). Une
fois le nouveau parcours ouvert, `orders/create` répond 400 « Mettez à jour l'application pour louer un véhicule » pour
une location de 7 jours ou moins.

## Conventions

- Préfixe `/api/v1`, jeton du client ou du chauffeur obligatoire.
- Dates de location : `AAAA-MM-JJ`. Horodatages : UTC, soit l'heure d'Abidjan. Montants : entiers XOF.
- `shift` : `day`, `night` ou `double` (jour et nuit).
- Les photos sont des URL déjà hébergées, comme pour les documents du chauffeur.
- Les messages sont en français et peuvent être affichés tels quels.

| Code | Sens | Que faire |
|---|---|---|
| 400 | Action refusée | Afficher `message` |
| 403 | Parcours pas encore ouvert | Masquer la recherche |
| 404 | Introuvable, ou appartient à quelqu'un d'autre | Revenir à la liste |
| 409 | Prix changé, annonce modifiée ou dates prises | Recharger la fiche (voir « Réserver ») |
| 422 | Saisie invalide | `errors` par champ, ou `data.missing` à la soumission d'une annonce |
| 502, 503 | Paiement ou calcul du prix indisponible | Proposer de réessayer |

---

## App client

### Chercher

```
GET /api/v1/rental-listings/search?type_engin=camion-benne&start_date=2026-12-15&end_date=2026-12-17
    &shift=day&latitude=5.36&longitude=-3.98
```

Facultatifs : `model`, `max_day_price`, `new_only=1`, `min_year`, `sort` (`distance` par défaut, `price`, `year`), `page`.

```json
{
  "success": true,
  "data": {
    "items": [{
      "id": 1, "photo": "https://…/front.jpg", "brand": "Renault",
      "type_engin": "camion-benne", "model": "6-roues-8m3", "year": 2020,
      "condition": "good", "is_new_verified": false,
      "payload_tonnes": 10, "bucket_volume_m3": 8,
      "city": "Abidjan", "distance_km": 7, "rating": null,
      "day_price": 50000, "night_price": null, "total_amount": 174000, "currency_code": "XOF",
      "is_payable_online": true, "is_out_of_city": false, "driver_expenses_per_day": null
    }],
    "total": 1, "per_page": 20, "current_page": 1, "last_page": 1
  },
  "message": "Véhicules récupérés avec succès"
}
```

- `total_amount` comprend la livraison. `null` : prix momentanément indisponible, la réservation sera refusée.
- `distance_km` est à vol d'oiseau. La distance facturée, par la route, est dans la fiche.
- `is_payable_online: false` : total au-dessus du plafond de paiement. Proposer une durée plus courte.
- `condition` : `new`, `good`, `used`. N'afficher « Neuf » que si `is_new_verified` est vrai.
- `rating` est toujours `null` pour l'instant.

### Fiche

`GET /api/v1/rental-listings/{id}` avec les mêmes dates, créneau et position. `month=2027-01` choisit le mois du
calendrier (par défaut, celui du début). La réponse contient les champs de la recherche, plus :

```json
{
  "revision": 3,
  "photos": [{ "url": "https://…/front.jpg", "position": "front" }],
  "description": "Camion révisé en novembre",
  "mileage_km": null, "min_days": 1, "max_days": null,
  "conditions": { "fuel": "customer", "usage_zone": "intercity", "day_start": "07:00", "day_end": "18:00" },
  "refused_products": ["ciment"], "refused_products_text": null,
  "is_available": true,
  "unavailable_days": ["2026-12-20", "2026-12-21"],
  "price": {
    "days": 3, "unit_price": 50000, "rental_amount": 150000,
    "distance_km": 12, "km_price": 1000, "delivery_amount": 24000, "total_amount": 174000
  },
  "payment_schedule": [{ "label": "À la réservation", "amount": 174000 }],
  "cancellation_policy": { "code": "standard", "text": "Remboursement intégral plus de 48 h avant le début. …" }
}
```

`conditions.fuel` : `customer` (à la charge du client) ou `included`. `usage_zone` : `city`, `intercity`, `no_abroad`.
Facultatifs : `deposit_amount`, `overtime_hour_price`, `late_fee_per_day`, `text`.

Si `is_out_of_city` est vrai, le client paie la nourriture et le logement du chauffeur, en dehors de l'app. Afficher la
règle, et `driver_expenses_per_day` s'il est renseigné, avec une case à cocher.

### Réserver

```
POST /api/v1/rentals
```
```json
{
  "rental_listing_id": 1, "start_date": "2026-12-15", "end_date": "2026-12-17", "shift": "day",
  "site_address": "Cocody, Abidjan", "latitude": 5.36, "longitude": -3.98,
  "accept_conditions": true, "accept_driver_expenses": false,
  "expected_total": 174000, "listing_revision": 3
}
```

`expected_total` est le total affiché. Il sert seulement de contrôle : le prix est recalculé par le serveur. S'il a changé :

```json
{ "success": false, "message": "Le prix a changé", "data": { "total_amount": 180000 } }
```

`listing_revision` est la `revision` de la fiche affichée : le client n'accepte que les conditions qu'il a lues.

Afficher le nouveau prix et demander confirmation avant de renvoyer la demande. Un 409 **sans** `data` veut dire que les
dates sont prises ou que l'annonce a été modifiée : recharger la fiche.

La réponse est une réservation (voir plus bas) en `PAYMENT_PENDING`, avec `payment_expires_at`.

### Payer

`PUT /api/v1/rentals/{id}/pay` `{ "payment_method": "wave" }` renvoie un `Payment` avec `payment_url`, comme pour une
commande. L'event `payment.status.updated` contient `rental_id` (et `order_id` vide).

### Suivre, annuler, confirmer

| Route | Rôle |
|---|---|
| `GET rentals` | Ses réservations, de la plus récente à la plus ancienne, 20 par page (`data.items`) |
| `GET rentals/{id}` | Une réservation |
| `PUT rentals/{id}/cancel` `{expected_refund, reason?}` | Annuler avant la livraison ; `refund_amount` dans la réponse |
| `PUT rentals/{id}/confirm-reception` | Confirmer la réception (faite d'office après 24 h) |

```json
{
  "id": 1, "reference": "LOC-01M9703XEANV7VAJEHSTQV37DE", "status": "PAYMENT_PENDING",
  "rental_listing_id": 1,
  "vehicle": { "brand": "Renault", "type_engin": "camion-benne", "model": "6-roues-8m3", "year": 2020, "photo": "https://…" },
  "start_date": "2026-12-15", "end_date": "2026-12-17", "shift": "day", "days": 3,
  "site_address": "Cocody, Abidjan", "site_latitude": 5.36, "site_longitude": -3.98,
  "unit_price": 50000, "rental_amount": 150000, "distance_km": 12, "km_price": 1000,
  "delivery_amount": 24000, "total_amount": 174000, "currency_code": "XOF",
  "conditions": { "fuel": "customer", "usage_zone": "intercity", "day_start": "07:00", "day_end": "18:00" },
  "is_out_of_city": false, "driver_expenses_per_day": null,
  "respond_by": null, "confirmed_at": null, "delivered_at": null, "received_at": null, "returned_at": null,
  "cancelled_at": null, "cancelled_by": null, "cancel_reason": null,
  "photos": [], "created_at": "2026-12-09T10:00:00.000000Z",
  "payment_expires_at": "2026-12-09T10:30:00.000000Z", "refund_amount": null, "cancellation_refund": 0,
  "driver": { "name": null, "phone": null }
}
```

`driver` est rempli à partir de `CONFIRMED` : c'est le conducteur désigné, ou le propriétaire.

**Remboursement avant la livraison.** 100 % tant que le chauffeur n'a pas accepté, ou plus de 48 h avant le premier jour
à 00:00. Ensuite, la livraison et 70 % de la location. 100 % aussi dès le lendemain du premier jour si le véhicule n'a
pas été livré.

`cancellation_refund` est le montant rendu si le client annule maintenant (`null` : annulation impossible, contacter le
support). Recharger la réservation, demander confirmation avec ce montant, puis le renvoyer dans `expected_refund`. S'il a
changé entre-temps, rien n'est annulé : afficher le nouveau montant et redemander confirmation.

```json
{ "success": false, "message": "Le montant remboursé a changé", "data": { "cancellation_refund": 129000 } }
```

---

## App chauffeur

### Véhicule

`POST drivers/cars/create` et `PUT drivers/cars/{id}/update` acceptent `immatriculation`, `numero_carte_grise`, `brand`
et `date_mise_en_production` (`2020` ou `2020-05-01`). Immatriculation déjà prise : 400.

### Annonces

| Route | Rôle |
|---|---|
| `GET drivers/rental-listings`, `GET drivers/rental-listings/{id}` | Ses annonces |
| `POST drivers/rental-listings` `{engin_id, …}` | Créer un brouillon (une annonce par véhicule) |
| `PUT drivers/rental-listings/{id}` | Modifier : n'envoyer que les champs changés |
| `PUT drivers/rental-listings/{id}/submit` | Envoyer à la validation |
| `PUT drivers/rental-listings/{id}/suspend`, `…/resume` | Masquer, republier |
| `GET`, `POST drivers/rental-listings/{id}/unavailabilities` | Jours bloqués `{start_date, end_date, reason?}` |
| `DELETE drivers/rental-listings/{id}/unavailabilities/{unavailabilityId}` | Libérer des jours |

```json
{
  "engin_id": 1, "day_price": 50000, "night_price": null,
  "min_days": 1, "max_days": null, "turnaround_days": 0,
  "condition": "good", "mileage_km": 120000, "payload_tonnes": 10, "bucket_volume_m3": 8,
  "refused_products": ["ciment"], "refused_products_text": null, "description": "Camion révisé en novembre",
  "departure_address": "Koumassi, Abidjan", "departure_latitude": 5.30, "departure_longitude": -4.00,
  "max_distance_km": 50,
  "conditions": { "fuel": "customer", "usage_zone": "intercity", "day_start": "07:00", "day_end": "18:00" },
  "photos": [
    { "url": "https://…/front.jpg", "position": "front" }, { "url": "https://…/back.jpg", "position": "back" },
    { "url": "https://…/side.jpg", "position": "side" }, { "url": "https://…/bucket.jpg", "position": "bucket" }
  ]
}
```

`photos` et `conditions` remplacent la valeur précédente : toujours les envoyer en entier.

Un brouillon peut être incomplet. À la soumission, ce qui manque est listé :

```json
{ "success": false, "message": "Annonce incomplète", "data": { "missing": ["day_price", "photos.back"] } }
```

| Code | Élément |
|---|---|
| `day_price`, `condition`, `payload_tonnes`, `max_distance_km`, `departure` | Champs de l'annonce |
| `bucket_volume_m3` | Camions-bennes seulement |
| `photos`, `photos.front`, `photos.back`, `photos.side`, `photos.interior` | 4 à 10 photos ; `photos.interior` accepte `interior` ou `bucket` |
| `conditions.fuel`, `conditions.usage_zone`, `conditions.day_start`, `conditions.day_end` | Conditions |
| `year`, `immatriculation`, `carte_grise`, `model` | À compléter sur le véhicule |
| `model_km_price` | Prix au km non réglé par Ouego : contacter le support |

Statuts : `DRAFT` → `PENDING_REVIEW` → `PUBLISHED` ou `REJECTED` (`rejection_reason`) ; `PUBLISHED` ↔ `SUSPENDED`.

Changer le prix, les photos, l'état, la capacité ou les papiers du véhicule renvoie l'annonce en validation : elle est
masquée en attendant. Si une information obligatoire du véhicule est effacée, l'annonce redevient `DRAFT`. **Prévenir le chauffeur avant d'enregistrer.** Les réservations existantes ne changent pas.

### Réservations

| Route | Quand |
|---|---|
| `GET drivers/rentals`, `GET drivers/rentals/{id}` | Demandes payées et réservations |
| `PUT drivers/rentals/{id}/accept` `{designated_driver_name?, designated_driver_phone?}` | `REQUESTED`, avant `respond_by` |
| `PUT drivers/rentals/{id}/refuse` | `REQUESTED` |
| `PUT drivers/rentals/{id}/cancel` `{reason?}` | Avant la livraison. Après acceptation : pénalité, et annonce moins visible 30 jours |
| `PUT drivers/rentals/{id}/deliver` `{photos: [url, …]}` | `CONFIRMED`, du premier jour à 24 h après la fin des dates, 4 à 20 photos |
| `PUT drivers/rentals/{id}/return` `{photos: [url, …]}` | `ONGOING`, dès le dernier jour, 1 à 20 photos |
| `PUT drivers/rentals/{id}/ready` | Après le retour : véhicule prêt avant la fin de la remise en état |

La réservation a les mêmes champs que côté client, sauf `payment_expires_at`, `refund_amount`, `cancellation_refund` et `driver`, remplacés par :

```json
{
  "commission_amount": 5000, "driver_amount": 169000, "blocked_until": "2026-12-17",
  "designated_driver_name": null, "designated_driver_phone": null,
  "customer": { "name": "Client Location", "phone": null }
}
```

Livraison non déclarée : rappel au chauffeur (notification et SMS) le premier jour à 18h00, 22h00 pour la nuit seule, puis
une notification le lendemain. La livraison peut être déclarée jusqu'à 24 h après la fin des dates ; ensuite, la location
est annulée et le client remboursé.

Le numéro du client apparaît à partir de `CONFIRMED`. `driver_amount` est la somme qui sera versée.

Une course acceptée un jour déjà réservé est refusée : 400 « Vous avez une location sur ces dates ».

---

## Statuts d'une réservation

| Statut | Sens | Suite |
|---|---|---|
| `PAYMENT_PENDING` | Créée, dates retenues | Payer avant `payment_expires_at`, sinon annulée |
| `REQUESTED` | Payée | Le chauffeur répond avant `respond_by`, sinon annulée et remboursée |
| `CONFIRMED` | Acceptée, numéros échangés | Livraison |
| `ONGOING` | Véhicule livré | Retour (terminée d'office 24 h après la fin) |
| `FINISHED` | Terminée | Versement 24 h plus tard. En cas de problème, le client appelle le support avant |
| `CLOSED` | Chauffeur payé | — |
| `CANCELLED` | Annulée : `cancelled_by` (`customer`, `driver`, `system`, `admin`) et `cancel_reason` | — |

## Temps réel et notifications

Event `rental.status.updated` sur `private-customers.{id}` et `private-drivers.{id}` :

```json
{ "rental_id": 1, "reference": "LOC-01M9703XEANV7VAJEHSTQV37DE", "status": "REQUESTED" }
```

À sa réception, recharger la réservation. Les notifications ont le `type` `rentals` (`data_id` = réservation) ou
`rental_listings` (`data_id` = annonce) : ouvrir l'écran correspondant.
