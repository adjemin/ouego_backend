# Location de véhicules avec chauffeur — intégration dans les apps mobiles

> **Version 4.6 — 29 décembre 2026**

| Version | Date | Ce qui change pour les apps |
|---|---|---|
| **4.6** | 29/12/2026 | **Chauffeur** : dès qu'une location est terminée (`FINISHED`), [le propriétaire est libéré](#désigner-un-autre-conducteur), même le dernier jour prévu : ses autres véhicules redeviennent réservables. Rien à changer dans les apps |
| 4.5 | 29/12/2026 | **Chauffeur** : `max_distance_km` devient facultatif dans [l'annonce](#annonces). Vide, le véhicule est proposé pour tous les chantiers, quelle que soit la distance. Ne plus rendre ce champ obligatoire dans le formulaire |
| 4.4 | 27/12/2026 | **Chauffeur** : [désigner un autre conducteur](#désigner-un-autre-conducteur) après l'acceptation, avec `PUT drivers/rentals/{id}/designated-driver`. Une réservation confiée à un autre conducteur ne bloque plus les autres véhicules du propriétaire. **Client** : nouvelle notification « Conducteur modifié », recharger la réservation |
| 4.3 | 25/12/2026 | **Chauffeur** : les dates du véhicule (`date_mise_en_production`, `date_edition`) acceptent aussi `29/09/2020`. Une date, un texte trop long ou une valeur invalide renvoie 400 avec un message à afficher, au lieu de 500 |
| 4.2 | 24/12/2026 | **Chauffeur** : une seule photo suffit pour déclarer la livraison (`PUT drivers/rentals/{id}/deliver`), au lieu de 4. Retirer le minimum de 4 dans l'app ; le maximum reste 20 |
| 4.1 | 21/12/2026 | **Chauffeur** : Ouego peut [suspendre une annonce](#annonce-suspendue-par-ouego). Afficher le motif, masquer « Republier » et « Supprimer », proposer de contacter le support |
| 4.0 | 21/12/2026 | **Checklist de sécurité** du véhicule. **Chauffeur** : [11 points](#checklist-de-sécurité) à remplir à l'enregistrement du véhicule ou dans l'annonce, **obligatoires pour envoyer une nouvelle annonce**. **Client** : l'afficher sur [la fiche](#fiche) et [à l'inspection du véhicule](#inspecter-le-véhicule) |
| 3.2 | 21/12/2026 | **Nuit** : un véhicule sans `night_price` ne se loue plus que de jour. **Client** : [la recherche](#chercher) ne renvoie que les véhicules qui acceptent le `shift` choisi ; `max_day_price` et `sort=price` portent sur le prix de ce créneau. **Chauffeur** : préciser dans [le formulaire](#annonces) de laisser le prix de nuit vide pour refuser la nuit |
| 3.1 | 16/12/2026 | **Chauffeur** : [supprimer une annonce](#supprimer-une-annonce), `DELETE drivers/rental-listings/{id}` |
| 3.0 | 16/12/2026 | **Client** : `start_time` [obligatoire pour réserver](#réserver), choisi parmi les heures de `work_day` ; vidéo et PDF des conditions sur la fiche ; `start_time`, `end_time` et `hours_per_day` sur la réservation. **Chauffeur** : retirer du formulaire `day_start`, `day_end` et `late_fee_per_day` ; vidéo et PDF facultatifs ; zone de mise à disposition obligatoire pour envoyer [l'annonce](#annonces) |
| 2.3 | 16/12/2026 | [Barème d'annulation unique](#suivre-annuler-confirmer) (`tiered` ou `free`) : le chauffeur ne choisit plus `cancellation_policy` |
| 2.2 | 16/12/2026 | [`check-vehicle`](#annonces) à appeler avant le formulaire d'annonce ; `missing_details` explique ce qui manque |
| 2.1 | 11/12/2026 | Locations longues : exemples et règles détaillés |
| 2.0 | 10/12/2026 | [Locations longues](#locations-longues--ce-qui-est-nouveau) : paiement par périodes, prolongation, arrêt |
| 1.0 | 07/12/2026 | Première version : annonces, réservation, paiement, livraison et retour |

**Votre copie n'a pas de numéro de version ?** Elle est antérieure à cet historique. Cherchez dans le fichier, dans cet
ordre : « le propriétaire est libéré » → 4.6 ; « quelle que soit la distance » → 4.5 ; `designated-driver` → 4.4 ; `29/09/2020` → 4.3 ; « une seule photo suffit » → 4.2 ; « suspendue par Ouego » → 4.1 ; `safety_checklist` → 4.0 ; « ne se loue plus que de jour » → 3.2 ; `DELETE drivers/rental-listings` → 3.1 ; `start_time` → 3.0 ; `tiered` → 2.3 ; `check-vehicle` → 2.2 ; « ce qui est nouveau » → 2.1 ; `extensions` → 2.0 ;
sinon 1.0.

Ce guide s'adresse aux développeurs des apps **client** et **chauffeur**. Paiement : voir
[INTEGRATION_MOBILE_PAIEMENT_JEKO.md](INTEGRATION_MOBILE_PAIEMENT_JEKO.md). Temps réel : voir [REVERB.md](REVERB.md).

## En bref

1. Le chauffeur complète une annonce par véhicule et la soumet. Ouego la publie ou la refuse.
2. Le client cherche un véhicule pour des dates et un chantier, ouvre la fiche, réserve et paie la première période
   sous 30 min.
3. Le chauffeur répond sous 2 h, livre, puis déclare le retour, avec des photos.
4. Le client paie chaque période suivante au plus tard la veille de son premier jour à 18h. Il peut prolonger ou arrêter
   la location en cours.
5. Le chauffeur est crédité période par période, 24 h après la fin de chacune.

Une réservation n'est **pas** une commande : elle n'apparaît pas dans les listes de commandes. Chaque app a besoin d'un
écran « Mes locations ».

Durée : de 1 à 365 jours, premier et dernier jours compris, dans les limites `min_days` et `max_days` de l'annonce. Une
location est découpée en **périodes de 7 jours** (la dernière peut être plus courte) ; chaque période a sa facture et
son paiement. Une fois le nouveau parcours ouvert, `orders/create` répond 400 « Mettez à jour l'application pour louer
un véhicule » pour toute location, quelle que soit sa durée.

## Locations longues : ce qui est nouveau

À intégrer si l'app gère déjà les locations de 7 jours ou moins. Chaque ligne est détaillée plus bas.

| App | Route | Rôle |
|---|---|---|
| Client | `PUT rentals/{id}/periods/{sequence}/pay` | [Payer une période](#payer-une-période) |
| Client | `POST rentals/{id}/extensions` | [Prolonger](#prolonger) |
| Client | `PUT rentals/{id}/extensions/{extensionId}/cancel` | [Retirer une prolongation](#prolonger) |
| Client | `PUT rentals/{id}/stop` | [Arrêter](#arrêter) |
| Chauffeur | `PUT drivers/rentals/{id}/extensions/{extensionId}/accept` | [Accepter une prolongation](#répondre-à-une-prolongation) |
| Chauffeur | `PUT drivers/rentals/{id}/extensions/{extensionId}/refuse` | [Refuser une prolongation](#répondre-à-une-prolongation) |
| Chauffeur | `PUT drivers/rentals/{id}/stop-request` | [Demander l'arrêt](#demander-larrêt) |
| Chauffeur | `PUT drivers/rentals/{id}/stop-request/cancel` | [Retirer sa demande](#demander-larrêt) |

Champs ajoutés aux réponses existantes :

| Réponse | Champs |
|---|---|
| Recherche | `first_payment_amount`, `periods_count` |
| Fiche | les mêmes, plus `payment_schedule` et `cancellation_policy` (`{code, text}`) |
| Réservation, client et chauffeur | `periods`, `extensions`, `stop`, `cancellation_policy` (le code seul) |
| Réservation, client seulement | `summary`, `stop_refund` ; `due_at` et `is_payable` dans chaque période |
| Réservation, chauffeur seulement | `payouts`, `stop_request` |
| Annonce du chauffeur | `cancellation_policy`, `tiered` ou `free`, fixé par Ouego : ne plus l'envoyer |

## Conventions

- Préfixe `/api/v1`, jeton du client ou du chauffeur obligatoire.
- Dates de location : `AAAA-MM-JJ`. Horodatages : UTC, soit l'heure d'Abidjan. Montants : entiers XOF.
- `shift` : `day`, `night` ou `double` (jour et nuit). `night` et `double` exigent un véhicule avec un `night_price`.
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

**Faire choisir le créneau au client avant la recherche** : « Jour » (`day`), « Nuit » (`night`) ou « Jour et nuit »
(`double`). En `night` et `double`, seuls les véhicules avec un prix de nuit sont renvoyés. `max_day_price` et
`sort=price` portent sur le prix par jour du créneau, hors livraison :

| `shift` | Prix par jour |
|---|---|
| `day` | `day_price` |
| `night` | `night_price` |
| `double` | `day_price` + `night_price` |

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
      "day_price": 50000, "night_price": null, "total_amount": 174000,
      "first_payment_amount": 174000, "periods_count": 1, "currency_code": "XOF",
      "is_payable_online": true, "is_out_of_city": false, "driver_expenses_per_day": null
    }],
    "total": 1, "per_page": 20, "current_page": 1, "last_page": 1
  },
  "message": "Véhicules récupérés avec succès"
}
```

- `total_amount` comprend la livraison. `null` : prix momentanément indisponible, la réservation sera refusée.
- `distance_km` est à vol d'oiseau. La distance facturée, par la route, est dans la fiche.
- `first_payment_amount` : somme à payer à la réservation (7 premiers jours au plus, livraison comprise).
  `periods_count` : nombre de paiements. Au-delà de 1, afficher par exemple « 374 000 F à la réservation, puis 2 paiements ».
- `is_payable_online: false` : le premier paiement dépasse le plafond de l'opérateur, ou le prix est indisponible. La
  réservation sera refusée. Seule une durée de moins de 7 jours réduit ce premier paiement.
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
  "conditions": { "fuel": "customer", "usage_zone": "intercity", "document_url": "https://…/contrat.pdf" },
  "video": { "url": "https://…/tour.mp4", "duration_seconds": 28 },
  "work_day": [
    { "shift": "day", "hours": 8, "start_from": "05:00", "start_to": "14:00" },
    { "shift": "night", "hours": 8, "start_from": "18:00", "start_to": "22:00" },
    { "shift": "double", "hours": 16, "start_from": "05:00", "start_to": "15:00" }
  ],
  "refused_products": ["ciment"], "refused_products_text": null,
  "is_available": true,
  "unavailable_days": ["2026-12-20", "2026-12-21"],
  "price": {
    "days": 3, "unit_price": 50000, "rental_amount": 150000,
    "distance_km": 12, "km_price": 1000, "delivery_amount": 24000, "total_amount": 174000
  },
  "payment_schedule": [{ "label": "À la réservation", "amount": 174000 }],
  "cancellation_policy": { "code": "tiered", "text": "Annulation gratuite plus de 7 jours avant le début. …" }
}
```

`conditions.fuel` : `customer` (à la charge du client) ou `included`. `usage_zone` : `city`, `intercity`, `no_abroad`.
Facultatifs : `deposit_amount`, `overtime_hour_price` (au-delà des heures de la journée), `text`, `document_url`.

`safety_checklist` : points de sécurité déclarés par le chauffeur, même forme que [dans la réservation](#inspecter-le-véhicule).
`null` : non renseignée.

`document_url` : contrat ou conditions du propriétaire, en PDF. Afficher un bouton « Télécharger les conditions (PDF) »
**avant** la case d'acceptation. `video` : courte vidéo du véhicule, ou `null`.

**C'est le client qui choisit l'heure d'ouverture du chantier**, la même chaque jour. Une journée compte 8 h à partir de
cette heure (16 h pour `double`). Proposer les heures de `work_day` pour le créneau choisi.

Si `night_price` est `null`, le véhicule ne se loue que de jour : ne proposer que `day` sur la fiche. En `night` ou
`double`, `is_available` vaut `false` et la réservation est refusée (400 « Ce véhicule ne se loue que de jour »).

Si `is_out_of_city` est vrai, le client paie la nourriture et le logement du chauffeur, en dehors de l'app. Afficher la
règle, et `driver_expenses_per_day` s'il est renseigné, avec une case à cocher.

**Afficher l'échéancier et la politique d'annulation avant de réserver.** Pour 17 jours à 50 000 F et 24 000 F de
livraison, `price.total_amount` vaut 874 000 et la fiche donne :

```json
{
  "first_payment_amount": 374000,
  "periods_count": 3,
  "payment_schedule": [
    { "label": "À la réservation", "amount": 374000 },
    { "label": "Au plus tard le 21/12/2026 à 18h", "amount": 350000 },
    { "label": "Au plus tard le 28/12/2026 à 18h", "amount": 150000 }
  ],
  "cancellation_policy": {
    "code": "tiered",
    "text": "Annulation gratuite plus de 7 jours avant le début. Ensuite, une part du prix de la location est retenue : 10 % entre 7 jours et 48 h avant, 30 % entre 48 h et 24 h avant, 50 % à moins de 24 h. La livraison est toujours remboursée."
  }
}
```

`label` et `text` s'affichent tels quels. Au-delà de 7 jours, le pourcentage porte sur les 7 premiers jours.

### Réserver

```
POST /api/v1/rentals
```
```json
{
  "rental_listing_id": 1, "start_date": "2026-12-15", "end_date": "2026-12-17", "shift": "day",
  "start_time": "07:30", "site_address": "Cocody, Abidjan", "latitude": 5.36, "longitude": -3.98,
  "accept_conditions": true, "accept_driver_expenses": false,
  "expected_total": 174000, "listing_revision": 3
}
```

`start_time` (obligatoire, `HH:MM`) : ouverture du chantier. Hors des heures de `work_day`, ou déjà passée aujourd'hui : 422
avec un message à afficher.

`expected_total` est le total affiché. Il sert seulement de contrôle : le prix est recalculé par le serveur. S'il a changé :

```json
{ "success": false, "message": "Le prix a changé", "data": { "total_amount": 180000 } }
```

`listing_revision` est la `revision` de la fiche affichée : le client n'accepte que les conditions qu'il a lues.

Afficher le nouveau prix et demander confirmation avant de renvoyer la demande. Un 409 **sans** `data` veut dire que les
dates sont prises ou que l'annonce a été modifiée : recharger la fiche.

La réponse est une réservation (voir plus bas) en `PAYMENT_PENDING`, avec `payment_expires_at`.

### Payer

`PUT /api/v1/rentals/{id}/pay` `{ "payment_method": "wave" }` paie la première période (livraison comprise) et renvoie un
`Payment` avec `payment_url`, comme pour une commande. L'event `payment.status.updated` contient `rental_id` (et
`order_id` vide).

### Payer une période

Pour les périodes 2 et suivantes. Afficher le bouton « Payer » sur la période dont `is_payable` est vrai : la précédente
est payée et `due_at` n'est pas dépassé. Le client peut payer en avance, avant ou pendant la location.

```
PUT /api/v1/rentals/{id}/periods/{sequence}/pay
```
```json
{ "payment_method": "wave" }
```

La réponse est un `Payment`, comme pour la réservation (extrait) :

```json
{
  "success": true,
  "data": {
    "id": 114, "amount": 374000, "currency_code": "XOF", "status": "PENDING",
    "payment_method_code": "wave", "payment_reference": "OUEGO-01M9G753ECDRDBFDDM6HVAG9EA",
    "payment_url": "https://…", "expires_at": "2026-12-09T10:30:00.000000Z"
  },
  "message": "Paiement enregistré avec succès"
}
```

Ouvrir `payment_url`, attendre `payment.status.updated`, puis recharger la réservation : la période passe à `PAID`. La
période 1 peut aussi se payer par cette route.

| Code | `message` |
|---|---|
| 400 | « Payez d'abord la période précédente » |
| 400 | « Le délai de paiement est dépassé » |
| 400 | « Cette période est déjà payée » |
| 400 | « Cette période ne peut plus être payée » (annulée, ou location terminée) |
| 404 | « Période introuvable » |
| 422 | « Le champ payment_method est obligatoire » |

- **Échéance** : la veille du premier jour de la période à 18h. Toujours afficher `due_at`, sans le recalculer : il peut
  être plus tardif après une prolongation.
- **Rappels** au client (notification et SMS) à 10h, 3 jours puis 1 jour avant le premier jour de la période. Le second
  arrive donc le jour même de l'échéance.
- **Période non payée à l'échéance : la location s'arrête au dernier jour payé.** Cette période et les suivantes passent à
  `CANCELLED`, `end_date` est avancée et le chauffeur vient reprendre le véhicule. `stop` reste `null`.
- Un paiement confirmé trop tard, après l'annulation de la période, est remboursé en entier.

### Suivre, annuler, confirmer

| Route | Rôle |
|---|---|
| `GET rentals` | Ses réservations, de la plus récente à la plus ancienne, 20 par page (`data.items`) |
| `GET rentals/{id}` | Une réservation |
| `PUT rentals/{id}/cancel` `{expected_refund, reason?}` | Annuler avant la livraison ; `refund_amount` dans la réponse |
| `PUT rentals/{id}/confirm-reception` | Confirmer la réception (faite d'office après 24 h) |
| `POST rentals/{id}/extensions` `{end_date, expected_amount}` | Prolonger une location `ONGOING` |
| `PUT rentals/{id}/extensions/{extensionId}/cancel` | Retirer une prolongation en attente |
| `PUT rentals/{id}/stop` `{reason, expected_refund}` | Arrêter une location `ONGOING` aujourd'hui |

```json
{
  "id": 1, "reference": "LOC-01M9703XEANV7VAJEHSTQV37DE", "status": "PAYMENT_PENDING",
  "rental_listing_id": 1,
  "vehicle": { "brand": "Renault", "type_engin": "camion-benne", "model": "6-roues-8m3", "year": 2020, "photo": "https://…" },
  "start_date": "2026-12-15", "end_date": "2026-12-17", "shift": "day", "days": 3,
  "start_time": "07:30", "end_time": "15:30", "hours_per_day": 8,
  "site_address": "Cocody, Abidjan", "site_latitude": 5.36, "site_longitude": -3.98,
  "unit_price": 50000, "rental_amount": 150000, "distance_km": 12, "km_price": 1000,
  "delivery_amount": 24000, "total_amount": 174000, "currency_code": "XOF",
  "conditions": { "fuel": "customer", "usage_zone": "intercity" },
  "is_out_of_city": false, "driver_expenses_per_day": null,
  "respond_by": null, "confirmed_at": null, "delivered_at": null, "received_at": null, "returned_at": null,
  "cancelled_at": null, "cancelled_by": null, "cancel_reason": null,
  "photos": [], "created_at": "2026-12-09T10:00:00.000000Z",
  "cancellation_policy": "tiered", "stop": null, "extensions": [],
  "payment_expires_at": "2026-12-09T10:30:00.000000Z", "refund_amount": null, "cancellation_refund": 0,
  "stop_refund": null,
  "periods": [
    { "sequence": 1, "start_date": "2026-12-15", "end_date": "2026-12-17", "days": 3, "amount": 174000,
      "status": "UNPAID", "refund_amount": 0, "due_at": "2026-12-09T10:30:00.000000Z", "is_payable": true }
  ],
  "summary": { "total": 174000, "paid": 0, "remaining": 174000, "refunded": 0 },
  "driver": { "name": null, "phone": null }
}
```

| Champ | Sens |
|---|---|
| `periods[].status` | `UNPAID`, `PAID` ou `CANCELLED`. Une période payée puis remboursée reste `PAID`, avec `refund_amount` |
| `periods[].amount` | À payer pour la période ; la livraison est dans la première |
| `summary.total` | Prix de la location, recalculé après un arrêt, une prolongation ou une fin pour impayé |
| `summary.paid` | Somme des périodes payées, avant remboursement |
| `summary.remaining` | Reste à payer |
| `summary.refunded` | Remboursements dus, y compris ceux encore en cours de traitement |

Après un arrêt, `paid` peut dépasser `total` : le client a réellement payé `paid` − `refunded`.

`start_time`, `end_time` et `hours_per_day` : à afficher au client **et au chauffeur**. `end_time` peut tomber le
lendemain. Les trois sont `null` sur les anciennes réservations, dont `conditions` garde `day_start` et `day_end`.

`driver` est rempli à partir de `CONFIRMED` : c'est le conducteur désigné, ou le propriétaire. Il peut changer
pendant la location : à la notification « Conducteur modifié », recharger la réservation.

#### Inspecter le véhicule

À l'arrivée du véhicule, afficher la checklist de la réservation sur l'écran qui propose « Confirmer la réception » : le
client la compare au véhicule. Extrait :

```json
{
  "safety_checklist": [
    { "code": "lights", "label": "Phares, feux et clignotants en état de marche", "is_compliant": true },
    { "code": "beacon", "label": "Gyrophare installé au-dessus du véhicule", "is_compliant": false }
  ]
}
```

- Les 11 points sont toujours tous présents, dans l'ordre d'affichage. Afficher `label` tel quel, avec « Conforme » ou
  « Non conforme » selon `is_compliant`.
- `null` : afficher « Checklist non renseignée par le chauffeur ».
- Elle suit les corrections du chauffeur jusqu'à la livraison déclarée, puis ne change plus.
- Elle est **informative** : le client n'a rien à cocher ni à envoyer. Si le véhicule ne correspond pas, proposer de
  contacter le support ; une fois livrée, la location ne s'annule pas dans l'app.

**Remboursement avant la livraison.** Un seul barème pour toutes les annonces (`tiered`). Le délai se compte avant le
premier jour à 00:00 :

| Le client annule | Part retenue sur la location de la première période |
|---|---|
| plus de 7 jours avant | 0 % |
| entre 7 jours et 48 h avant | 10 % |
| entre 48 h et 24 h avant | 30 % |
| moins de 24 h avant | 50 % |

Ouego peut désactiver ces retenues : le code est alors `free`, et l'annulation gratuite jusqu'à la livraison. La règle est
figée à la réservation. Afficher `cancellation_policy.text` de la fiche, jamais un texte écrit dans l'app.

Les réservations antérieures gardent leur code `flexible` (10 % à moins de 24 h), `standard` (30 % à moins de 48 h) ou
`strict` (50 % à moins de 7 jours). Ne pas calculer dans l'app : `cancellation_refund` donne le montant exact.

Toutes les périodes déjà payées sont remboursées, sauf la part gardée. 100 % tant que le chauffeur n'a pas accepté, et
dès le lendemain du premier jour si le véhicule n'a pas été livré.

`cancellation_refund` est le montant rendu si le client annule maintenant (`null` : annulation impossible, contacter le
support). Recharger la réservation, demander confirmation avec ce montant, puis le renvoyer dans `expected_refund`. S'il a
changé entre-temps, rien n'est annulé : afficher le nouveau montant et redemander confirmation.

```json
{ "success": false, "message": "Le montant remboursé a changé", "data": { "cancellation_refund": 129000 } }
```

### Prolonger

**Chantier pas terminé : le client ajoute des jours**, il n'y a plus de frais par jour de retard. Afficher « Ajouter des
jours » sur toute location `ONGOING`, et le rappeler le dernier jour : après la fin, ce n'est plus possible.

Possible quand la location est `ONGOING` et que sa fin n'est pas passée, au prix actuel de l'annonce, sans nouvelle
livraison.

```
POST /api/v1/rentals/{id}/extensions
```
```json
{ "end_date": "2027-01-03", "expected_amount": 150000 }
```

`end_date` est la nouvelle date de fin. `expected_amount` = jours ajoutés × prix par jour (ici 3 × 50 000). Calculer avec
`unit_price` de la réservation et l'afficher. Si le chauffeur a changé son prix depuis, la réponse 409 donne le bon
montant : l'afficher et redemander confirmation.

```json
{ "success": false, "message": "Le prix a changé", "data": { "amount": 165000 } }
```

La réponse est la réservation. Sa date de fin ne change pas encore ; la demande est en tête de `extensions` :

```json
"extensions": [{
  "id": 1, "status": "PENDING",
  "previous_end_date": "2026-12-31", "new_end_date": "2027-01-03",
  "days": 3, "unit_price": 50000, "amount": 150000,
  "respond_by": "2026-12-24T11:00:00.000000Z"
}]
```

| `status` | Sens | À afficher |
|---|---|---|
| `PENDING` | Le chauffeur a 2 h pour répondre, moins si la location finit avant ; les jours sont retenus | Compte à rebours jusqu'à `respond_by`, bouton « Retirer » |
| `ACCEPTED` | `end_date`, `periods` et `summary` sont à jour | Les nouveaux jours à payer |
| `REFUSED` | Refusée par le chauffeur | La location finit comme prévu |
| `EXPIRED` | Pas de réponse à temps | La location finit comme prévu |
| `CANCELLED` | Retirée par le client, ou location arrêtée entre-temps | — |

**Après l'acceptation**, les jours ajoutés complètent la dernière période si elle n'est ni commencée ni payée, ou
forment de nouvelles périodes. Ils se paient comme les autres ([Payer une période](#payer-une-période)) : sans paiement
à `due_at`, la location s'arrête au dernier jour payé. Acceptée tard, une prolongation peut laisser 2 h au plus pour
payer : envoyer le client directement sur l'écran de paiement.

| Code | `message` |
|---|---|
| 400 | « Cette location n'est pas en cours » |
| 400 | « Cette location ne peut plus être prolongée » (après un arrêt ou une période impayée) |
| 400 | « Une demande de prolongation attend déjà la réponse du chauffeur » |
| 400 | « Le chauffeur accepte 20 jours au plus » (durée totale, selon `max_days`) |
| 400 | « Montant trop élevé pour le paiement en ligne : demandez moins de jours » |
| 409 | « Le prix a changé », avec `data.amount` |
| 409 | « Le véhicule n'est pas libre à ces dates » |
| 422 | « La nouvelle date de fin doit être après la fin prévue » |

**Retirer** une demande `PENDING` : `PUT /api/v1/rentals/{id}/extensions/{extensionId}/cancel`, sans corps. La réponse est
la réservation. 400 « Cette demande de prolongation n'attend plus de réponse » si le chauffeur a déjà répondu ou si le
délai est passé : recharger la réservation.

### Arrêter

Pour finir plus tôt une location `ONGOING`. Le jour de l'arrêt compte comme utilisé et devient le dernier jour. Les jours
payés après aujourd'hui sont remboursés, jamais la livraison.

1. Recharger la réservation et lire `stop_refund` :
   - `null` : arrêt impossible (location pas en cours, ou dernier jour). Masquer le bouton.
   - `0` : arrêt possible, sans remboursement.
   - sinon : montant rendu si le client arrête aujourd'hui.
2. Demander le motif et la confirmation, avec ce montant.
3. Envoyer :

```
PUT /api/v1/rentals/{id}/stop
```
```json
{ "reason": "Chantier arrêté", "expected_refund": 200000 }
```

`reason` est obligatoire (500 caractères au plus). La réponse est la réservation. Pour la location de 17 jours ci-dessus,
deux périodes payées, arrêtée le 24 décembre (extrait) :

```json
{
  "status": "ONGOING", "end_date": "2026-12-24", "days": 10, "total_amount": 524000,
  "stop": { "day": "2026-12-24", "by": "customer", "reason": "Chantier arrêté" },
  "periods": [
    { "sequence": 1, "start_date": "2026-12-15", "end_date": "2026-12-21", "days": 7, "amount": 374000, "status": "PAID", "refund_amount": 0 },
    { "sequence": 2, "start_date": "2026-12-22", "end_date": "2026-12-28", "days": 7, "amount": 350000, "status": "PAID", "refund_amount": 200000 },
    { "sequence": 3, "start_date": "2026-12-29", "end_date": "2026-12-31", "days": 3, "amount": 150000, "status": "CANCELLED", "refund_amount": 0 }
  ],
  "summary": { "total": 524000, "paid": 724000, "remaining": 0, "refunded": 200000 },
  "refund_amount": 200000, "stop_refund": null
}
```

La réservation **reste `ONGOING`** jusqu'à ce que le chauffeur déclare le retour (ou 24 h après la fin). Quand `stop` est
rempli, afficher « Arrêtée, en attente de reprise du véhicule ». `stop.by` vaut `customer`, `driver` ou `admin` : Ouego
peut aussi arrêter la location, à la demande du chauffeur ou non.

| Code | `message` | Que faire |
|---|---|---|
| 400 | « Cette location n'est pas en cours » | Recharger |
| 400 | « La location se termine déjà aujourd'hui » | Recharger |
| 409 | « Le montant remboursé a changé », avec `data.stop_refund` | Afficher le nouveau montant et redemander confirmation |
| 422 | « Le champ reason est obligatoire » | Demander le motif |

Avant la livraison, ce n'est pas un arrêt mais une annulation.

---

## App chauffeur

### Véhicule

`POST drivers/cars/create` et `PUT drivers/cars/{id}/update` acceptent `immatriculation`, `numero_carte_grise`, `brand`
et `date_mise_en_production` (`2020`, `2020-05-01` ou `01/05/2020`). Immatriculation déjà prise : 400.

`car_docs` : tableau d'URL, avec la photo de la carte grise. Une annonce exige `type_engin_model_slug`, `immatriculation`,
`date_mise_en_production`, `numero_carte_grise` **et** `car_docs` : les demander dans « Mes véhicules ».

### Checklist de sécurité

Le chauffeur indique pour chaque point s'il est conforme (`true`) ou non (`false`). Le client voit ses réponses.

| Code | Texte à afficher |
|---|---|
| `lights` | Phares, feux et clignotants en état de marche |
| `reverse_alarm` | Alarme de recul |
| `fire_extinguisher` | Extincteur |
| `warning_triangles` | Deux triangles de signalisation |
| `beacon` | Gyrophare installé au-dessus du véhicule |
| `first_aid_kit` | Boîte de premiers secours / pharmacie |
| `reflective_strips` | Bandes réfléchissantes ou fluorescentes sur la cabine et le long de la benne |
| `tyres` | Pneus en bon état et pneu de secours en état |
| `windshield_mirrors` | Pare-brise et rétroviseurs sans fissure compromettant la sécurité |
| `no_oil_leak` | Aucune fuite d'huile moteur ou hydraulique |
| `driver_ppe` | EPI requis pour le chauffeur |

```json
{ "safety_checklist": { "lights": true, "reverse_alarm": true, "fire_extinguisher": true, "warning_triangles": true, "beacon": false, "first_aid_kit": true, "reflective_strips": true, "tyres": true, "windshield_mirrors": true, "no_oil_leak": true, "driver_ppe": true } }
```

| Où | Route |
|---|---|
| Enregistrement et modification du véhicule | `POST drivers/cars/create`, `PUT drivers/cars/{id}/update` |
| Création et modification de l'annonce | `POST drivers/rental-listings`, `PUT drivers/rental-listings/{id}` |

- C'est la même checklist partout : elle appartient au véhicule. L'annonce la renvoie sous cette forme, pour préremplir
  le formulaire (`null` : pas encore remplie).
- **Toujours envoyer les 11 points.** Un point absent, vide ou inconnu : 400 sur les routes du véhicule, 422 sur celles
  de l'annonce, avec un `message` à afficher. Ne pas présélectionner de réponse. Champ non envoyé : rien ne change.
- Obligatoire pour envoyer une annonce (`missing` : `safety_checklist`). Un point non conforme ne bloque rien.
- **Véhicules déjà enregistrés** : l'annonce en ligne le reste. Si `safety_checklist` est `null`, inviter le chauffeur à
  la remplir en modifiant son annonce. La remplir ou la corriger ne renvoie pas l'annonce en validation.

### Annonces

| Route | Rôle |
|---|---|
| `GET drivers/rental-listings`, `GET drivers/rental-listings/{id}` | Ses annonces |
| `GET drivers/rental-listings/check-vehicle/{engin_id}` | Vérifier le véhicule **avant** d'ouvrir le formulaire |
| `POST drivers/rental-listings` `{engin_id, …}` | Créer un brouillon (une annonce par véhicule) |
| `PUT drivers/rental-listings/{id}` | Modifier : n'envoyer que les champs changés |
| `PUT drivers/rental-listings/{id}/submit` | Envoyer à la validation |
| `PUT drivers/rental-listings/{id}/suspend`, `…/resume` | Masquer, republier |
| `DELETE drivers/rental-listings/{id}` | [Supprimer l'annonce](#supprimer-une-annonce) |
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
  "conditions": { "fuel": "customer", "usage_zone": "intercity" },
  "photos": [
    { "url": "https://…/front.jpg", "position": "front" }, { "url": "https://…/back.jpg", "position": "back" },
    { "url": "https://…/side.jpg", "position": "side" }, { "url": "https://…/bucket.jpg", "position": "bucket" }
  ]
}
```

`photos` et `conditions` remplacent la valeur précédente : toujours les envoyer en entier.

**Prix de nuit** (facultatif) : renseigné, le véhicule est proposé de jour, de nuit et jour et nuit ; à `null`, de jour
seulement. L'écrire sous le champ : « Laissez vide si vous ne travaillez pas la nuit ».

**Distance maximale** (facultative) : `max_distance_km`, de 1 à 1000, à vol d'oiseau depuis le point de départ. À `null`, le
véhicule est proposé pour tous les chantiers, quelle que soit la distance. L'écrire sous le champ : « Laissez vide pour
recevoir toutes les demandes ». Pour retirer une limite déjà enregistrée, envoyer `"max_distance_km": null`.

**Horaires et retard : retirer ces champs du formulaire.** `day_start`, `day_end` et `late_fee_per_day` n'existent plus ;
une ancienne version qui les envoie n'a pas d'erreur, ils sont ignorés et absents des réponses.

**PDF des conditions** (facultatif) : `conditions.document_url`, adresse http(s) d'un fichier dont le nom finit par
`.pdf`. Le client le télécharge avant de réserver.

**Vidéo** (facultative) : `video_url` et `video_duration_seconds` (1 à 30), envoyés ensemble ; `"video_url": null` la retire.
Limiter l'enregistrement à 30 s et couper une vidéo plus longue **dans l'app** : le serveur ne reçoit que l'adresse et ne peut
pas mesurer la durée. La réponse contient `video: { url, duration_seconds }`.

L'app héberge la vidéo et le PDF comme les photos, puis envoie leur adresse. En changer renvoie l'annonce en validation.

**Zone de mise à disposition** : `departure_address`, `departure_latitude` et `departure_longitude` sont tous les trois
obligatoires pour envoyer l'annonce. Proposer la recherche d'adresse et un repère à placer sur la carte.

`min_days` et `max_days` : de 1 à 365 ; `max_days` à `null`, pas de limite propre à l'annonce. Elle s'applique aussi aux
prolongations, en comptant la durée totale.

**Annulation : le chauffeur ne choisit plus de politique.** Retirer ce choix du formulaire ; `cancellation_policy` est
ignoré s'il est envoyé. Le barème est [le même pour toutes les annonces](#suivre-annuler-confirmer). La part retenue
revient au chauffeur, moins la commission.

Un brouillon peut être incomplet. À la soumission, ce qui manque est listé (422) :

```json
{
  "success": false,
  "message": "Numéro de carte grise manquant : ouvrez « Mes véhicules », choisissez ce véhicule et saisissez le numéro inscrit sur la carte grise.",
  "data": {
    "missing": ["carte_grise"],
    "missing_details": [{ "code": "carte_grise", "target": "vehicle", "message": "Numéro de carte grise manquant : …" }]
  }
}
```

**Afficher `message` ou les `missing_details[].message` tels quels**, sans texte propre à l'app. S'il manque plusieurs
éléments, `message` les liste, un par ligne. `target` indique où envoyer le chauffeur :

| `target` | Action dans l'app |
|---|---|
| `vehicle` | Bouton vers la fiche du véhicule (`vehicle.id` de l'annonce) |
| `listing` | Retour au champ du formulaire |
| `support` | Bouton « Contacter le support » : le chauffeur ne peut rien corriger |

**Ne pas attendre l'envoi.** Dès le choix du véhicule, appeler `GET drivers/rental-listings/check-vehicle/{engin_id}`.
La réponse est 200 même si le véhicule est incomplet (404 : véhicule introuvable) :

```json
{
  "success": true,
  "message": "Numéro de carte grise manquant : ouvrez « Mes véhicules », …",
  "data": {
    "can_create": false,
    "listing": null,
    "missing_details": [{ "code": "carte_grise", "target": "vehicle", "message": "Numéro de carte grise manquant : …" }]
  }
}
```

| Réponse | Action dans l'app |
|---|---|
| `can_create` à `true` | Ouvrir le formulaire |
| `missing_details` non vide | Afficher `message` et le bouton du `target` ; rappeler la route au retour de « Mes véhicules » |
| `listing` non nul, rien ne manque | Le véhicule a déjà une annonce : ouvrir `listing.id` |

`data.missing_details` figure aussi dans la réponse de création, de modification et de consultation d'une annonce (pas
dans la liste) : il contient alors aussi les champs de l'annonce (`listing`).

| Code | Élément |
|---|---|
| `day_price`, `condition`, `payload_tonnes`, `departure` | Champs de l'annonce |
| `bucket_volume_m3` | Camions-bennes seulement |
| `photos`, `photos.front`, `photos.back`, `photos.side`, `photos.interior` | 4 à 10 photos ; `photos.interior` accepte `interior` ou `bucket` |
| `conditions.fuel`, `conditions.usage_zone` | Conditions |
| `safety_checklist` | [Checklist de sécurité](#checklist-de-sécurité) |
| `year`, `immatriculation`, `carte_grise`, `model` | À compléter sur le véhicule |
| `model_km_price` | Prix au km non réglé par Ouego : contacter le support |

Statuts : `DRAFT` → `PENDING_REVIEW` → `PUBLISHED` ou `REJECTED` (`rejection_reason`) ; `PUBLISHED` ↔ `SUSPENDED`.

Changer le prix, les photos, la vidéo, le PDF, l'état, la capacité ou les papiers du véhicule renvoie l'annonce en validation : elle est
masquée en attendant. Si une information obligatoire du véhicule est effacée, l'annonce redevient `DRAFT`. **Prévenir le chauffeur avant d'enregistrer.** Les réservations existantes ne changent pas.

### Annonce suspendue par Ouego

Ouego peut suspendre une annonce, par exemple si le véhicule n'est pas conforme. `rejection_reason` indique qui l'a
suspendue :

| `status` | `rejection_reason` | Action dans l'app |
|---|---|---|
| `SUSPENDED` | `null` | Masquée par le chauffeur : proposer « Republier » (`…/resume`) |
| `SUSPENDED` | Renseigné | Suspendue par Ouego : afficher le motif et « Contacter le support » ; masquer « Republier » et « Supprimer » |

- Le chauffeur reçoit la notification « Annonce suspendue » avec le motif, puis « Annonce publiée » quand Ouego la remet
  en ligne.
- `…/resume` et `DELETE` répondent 400 « Annonce suspendue par Ouego. Contactez le support pour la remettre en ligne ».
- Il peut corriger l'annonce, le véhicule et la checklist : l'annonce reste `SUSPENDED` jusqu'à la décision d'Ouego.
- Les réservations existantes ne changent pas.

### Supprimer une annonce

`DELETE drivers/rental-listings/{id}`, sans corps, quel que soit le statut de l'annonce, sauf [suspendue par Ouego](#annonce-suspendue-par-ouego). Demander confirmation avant l'appel :
la suppression est définitive.

```json
{ "success": true, "message": "Annonce supprimée avec succès" }
```

| Code | Cas | Action dans l'app |
|---|---|---|
| 200 | Supprimée | La retirer de la liste. Le véhicule peut recevoir une nouvelle annonce, à valider par Ouego |
| 400 | Réservation en cours ou à venir, même en attente de paiement | Afficher `message` et, si l'annonce est `PUBLISHED`, proposer de la suspendre |
| 400 | Annonce suspendue par Ouego | Afficher `message` et « Contacter le support » |
| 404 | Annonce introuvable ou déjà supprimée | Recharger la liste |

Les réservations passées restent dans « Mes locations » et leurs versements ne changent pas. Une ancienne notification peut
encore ouvrir une annonce supprimée : gérer le 404.

### Réservations

| Route | Quand |
|---|---|
| `GET drivers/rentals`, `GET drivers/rentals/{id}` | Demandes payées et réservations |
| `PUT drivers/rentals/{id}/accept` `{designated_driver_name?, designated_driver_phone?}` | `REQUESTED`, avant `respond_by` |
| `PUT drivers/rentals/{id}/designated-driver` `{designated_driver_name, designated_driver_phone}` | `CONFIRMED` ou `ONGOING` : [changer de conducteur](#désigner-un-autre-conducteur) |
| `PUT drivers/rentals/{id}/refuse` | `REQUESTED` |
| `PUT drivers/rentals/{id}/cancel` `{reason?}` | Avant la livraison. Après acceptation : pénalité, et annonce moins visible 30 jours |
| `PUT drivers/rentals/{id}/deliver` `{photos: [url, …]}` | `CONFIRMED`, du premier jour à 24 h après la fin des dates, 1 à 20 photos |
| `PUT drivers/rentals/{id}/return` `{photos: [url, …]}` | `ONGOING`, dès le dernier jour, 1 à 20 photos |
| `PUT drivers/rentals/{id}/ready` | Après le retour : véhicule prêt avant la fin de la remise en état |
| `PUT drivers/rentals/{id}/extensions/{extensionId}/accept`, `…/refuse` | Prolongation `PENDING`, avant `respond_by` |
| `PUT drivers/rentals/{id}/stop-request` `{reason}` | `ONGOING` : demander l'arrêt ; Ouego décide |
| `PUT drivers/rentals/{id}/stop-request/cancel` | Retirer sa demande en attente |

La réservation a les mêmes champs que côté client, sauf `payment_expires_at`, `refund_amount`,
`cancellation_refund`, `stop_refund`, `summary` et `driver`. Elle a en plus, ou sous une autre forme :

```json
{
  "commission_amount": 5000, "driver_amount": 169000, "blocked_until": "2026-12-17",
  "designated_driver_name": null, "designated_driver_phone": null,
  "periods": [ { "sequence": 1, "start_date": "2026-12-15", "end_date": "2026-12-17", "days": 3, "amount": 174000, "status": "PAID", "refund_amount": 0 } ],
  "payouts": [ { "sequence": 1, "amount": 169000, "due_at": "2026-12-19T00:00:00.000000Z", "status": "PENDING" } ],
  "stop_request": null,
  "customer": { "name": "Client Location", "phone": null }
}
```

`periods` n'a ni `due_at` ni `is_payable` côté chauffeur, et il n'y a pas de `summary`.

`payouts` contient un versement par période payée. Il apparaît une fois la période terminée (la dernière, à la fin de la
location) et il est crédité 24 h après la fin de la période :

| `status` | À afficher |
|---|---|
| `PENDING` | Prévu le `due_at` |
| `HELD` | Bloqué par Ouego, contacter le support |
| `PAID` | Versé au portefeuille |
| `CANCELLED` | Annulé |

### Désigner un autre conducteur

Un propriétaire qui a plusieurs véhicules peut confier une réservation à un autre conducteur, en l'acceptant ou plus tard :

```
PUT /api/v1/drivers/rentals/{id}/designated-driver
```
```json
{ "designated_driver_name": "Koffi Yao", "designated_driver_phone": "07 08 09 10 11" }
```

La réponse est la réservation. Le client est prévenu et voit le nom et le numéro du conducteur.

| Réservation | Ce qu'elle bloque à ses dates |
|---|---|
| Sans conducteur désigné | Le véhicule et le propriétaire : **ses autres annonces n'apparaissent pas dans la recherche** et il ne reçoit pas de course |
| Avec un conducteur désigné | Le véhicule seulement |
| Terminée (`FINISHED`, `CLOSED`) | Le véhicule seulement, jusqu'à la fin prévue et la remise en état |

À afficher au propriétaire de plusieurs véhicules : « Désignez un conducteur pour que vos autres véhicules restent
réservables à ces dates ».

Pour conduire de nouveau lui-même, il envoie les deux champs à `null` : il doit être libre à ces dates.

| Code | `message` |
|---|---|
| 400 | « Le conducteur ne peut être changé que sur une réservation acceptée et non terminée » |
| 404 | « Réservation introuvable » |
| 409 | « Vous êtes déjà occupé à ces dates : gardez un conducteur désigné » |
| 422 | Champ absent, nom ou numéro manquant, numéro invalide |
| 422 | « Ce numéro est le vôtre : laissez le conducteur vide si vous conduisez vous-même » (aussi à l'acceptation) |

### Répondre à une prolongation

Le chauffeur reçoit la notification « Demande de prolongation » et un SMS. La demande est dans `extensions` de la
réservation (mêmes champs que côté client), avec le statut `PENDING`. Afficher les jours ajoutés, `amount` et `respond_by`.

```
PUT /api/v1/drivers/rentals/{id}/extensions/{extensionId}/accept
PUT /api/v1/drivers/rentals/{id}/extensions/{extensionId}/refuse
```

Sans corps. La réponse est la réservation. Acceptée, `end_date`, `blocked_until`, `periods` et `driver_amount` sont à jour.
Il n'y a pas de nouvelle commission. Sans réponse à `respond_by`, la demande expire.

| Code | `message` |
|---|---|
| 400 | « Cette demande de prolongation n'attend plus de réponse » (déjà traitée, retirée ou expirée) |
| 400 | « Cette location n'est plus en cours », « Cette location ne peut plus être prolongée » |
| 404 | « Demande introuvable » |
| 409 | « Vous n'êtes plus disponible à ces dates » |

Accepter ne garantit pas le paiement : si le client ne paie pas les nouveaux jours, la location s'arrête au dernier jour
payé. Le chauffeur est prévenu par notification et SMS, reprend le véhicule et déclare le retour.

### Demander l'arrêt

Le chauffeur ne peut pas arrêter seul une location `ONGOING`. Il en fait la demande, Ouego décide.

```
PUT /api/v1/drivers/rentals/{id}/stop-request
```
```json
{ "reason": "Panne moteur" }
```

`reason` est obligatoire (500 caractères au plus). La réponse est la réservation, avec :

```json
"stop_request": { "status": "PENDING", "reason": "Panne moteur", "decision_reason": null }
```

| `stop_request.status` | Sens |
|---|---|
| `PENDING` | En attente. **La location continue** ; le client est prévenu de la demande |
| `APPROVED` | Acceptée : la location s'arrête le jour de la décision. Reprendre le véhicule et déclarer le retour |
| `REFUSED` | Refusée, motif dans `decision_reason`. La location continue ; une nouvelle demande est possible |

Prévenir le chauffeur avant l'envoi : si Ouego accepte, il peut appliquer la pénalité d'annulation et rendre l'annonce
moins visible pendant 30 jours.

**Retirer** une demande `PENDING` : `PUT /api/v1/drivers/rentals/{id}/stop-request/cancel`, sans corps. `stop_request`
redevient `null`, ou reprend une demande plus ancienne déjà refusée.

| Code | `message` |
|---|---|
| 400 | « Cette location n'est pas en cours » |
| 400 | « Une demande d'arrêt est déjà en cours » |
| 400 | « Aucune demande d'arrêt en attente » (au retrait) |
| 422 | « Le champ reason est obligatoire » |

### Livraison, retour et courses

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
| `FINISHED` | Terminée (date de fin, arrêt ou période impayée) | Derniers versements 24 h plus tard. En cas de problème, le client appelle le support avant |
| `CLOSED` | Chauffeur payé pour toutes les périodes | — |
| `CANCELLED` | Annulée : `cancelled_by` (`customer`, `driver`, `system`, `admin`) et `cancel_reason` | — |

## Temps réel et notifications

Event `rental.status.updated` sur `private-customers.{id}` et `private-drivers.{id}` :

```json
{ "rental_id": 1, "reference": "LOC-01M9703XEANV7VAJEHSTQV37DE", "status": "REQUESTED" }
```

À sa réception, recharger la réservation. L'event arrive aussi quand `status` ne change pas : période payée ou impayée,
prolongation acceptée, refusée, expirée ou retirée, location arrêtée, versement crédité. Ne pas l'ignorer parce que le
statut est le même.

Les notifications ont le `type` `rentals` (`data_id` = réservation) ou `rental_listings` (`data_id` = annonce) : ouvrir
l'écran correspondant, et recharger la réservation s'il est déjà ouvert. **Quatre changements n'envoient pas
`rental.status.updated`** :

| Changement | Comment l'app est prévenue |
|---|---|
| Prolongation demandée | Chauffeur : notification « Demande de prolongation » et SMS |
| Arrêt demandé par le chauffeur | Client : notification « Demande d'arrêt du chauffeur » |
| Demande d'arrêt refusée par Ouego | Chauffeur : notification « Demande d'arrêt refusée » |
| Demande d'arrêt retirée | Aucune notification ; le chauffeur a la réponse de son appel |

Sur un environnement de test, `payment_url` peut ouvrir une page de paiement simulée, avec les boutons « Payer » et « Faire
échouer le paiement ». Rien à changer dans l'app.
