# Location de véhicules avec chauffeur, étape 2 : longues locations — conception

Date : 2026-12-10 · Statut : à approuver

Source : [cahier des charges produit](https://claude.ai/artifact/JWhUAVAVf4pL5YNmaAFLJy), §5, §6 et §8 ; suite de
[l'étape 1](2026-12-07-location-annonces-reservation-design.md), dont tout ce qui n'est pas repris ici reste valable.

Dépôts concernés : `ouego_backend` (API, cron) et `ouego_admin` (dashboard Filament, même base). Les apps mobiles
reçoivent la mise à jour de `docs/INTEGRATION_MOBILE_LOCATION.md`.

Légende : **[Décidé]** = cahier des charges ou réponse du porteur du projet (10 décembre 2026). **[Proposé]** = choix
de conception, à valider avec ce document.

## 1. Intention

À l'étape 1, le nouveau parcours ne sert que les locations de 7 jours ou moins, payées en une fois ; les plus longues
passent encore par l'ancien parcours, au prix fixé par Ouego. L'étape 2 ouvre le nouveau parcours à toutes les durées :
le client paie 7 jours d'avance puis semaine par semaine, peut prolonger ou arrêter en cours de route, et le chauffeur est
payé période par période. L'ancien parcours de location disparaît une fois le nouveau ouvert.

## 2. Objectifs, non-objectifs, anti-objectifs

**Objectifs**

1. Réserver plus de 7 jours : 7 jours et la livraison aller-retour à la réservation, puis chaque période avant qu'elle
   commence, avec rappels.
2. Une période non payée à temps met fin à la location au dernier jour payé.
3. Arrêt en cours de location : les jours payés non utilisés sont remboursés.
4. Prolongation pendant la location, acceptée par le chauffeur.
5. Chauffeur payé période par période, 24 h après la fin de chacune.
6. Politiques d'annulation souple, standard et stricte, choisies par le chauffeur.

**Validé quand [Décidé]** : les exemples et les cas d'annulation du §6 du cahier des charges donnent les bons montants ;
une période impayée met fin à la location.

**Non-objectifs** : étape 3 (avis, litiges, alertes et fourchettes de prix, filtres avancés, élargissement de la
recherche) ; facture globale ou document de synthèse [Décidé : le récapitulatif suffit] ; paiement de toute la location
d'avance ; arrêt immédiat par le chauffeur, sans validation d'Ouego.

**Anti-objectifs (échec même si « ça marche »)** — ceux de l'étape 1, plus :

- Un client remboursé de plus que ce qu'il a payé, ou deux fois pour les mêmes jours.
- Un chauffeur payé pour des jours remboursés au client, ou deux fois pour une même période.
- Un véhicule gardé par un client qui n'a pas payé la période en cours.
- Une prolongation qui chevauche une autre location ou un jour bloqué.
- Une commission prélevée plus d'une fois sur une même location.

## 3. Contraintes constatées

- `payment_refunds.payment_id` est unique : un paiement n'a qu'un remboursement. C'est pourquoi chaque période a son
  propre paiement.
- Jèko plafonne un paiement à 2 000 000 XOF : c'est désormais chaque période, pas la location, qui doit passer sous le
  plafond.
- `Rental` n'a aujourd'hui qu'une facture (`invoice()`) et un paiement (`payment_id`) ; `RentalPayouts::schedule` refuse
  un second versement ; `rental_payouts.sequence` existe déjà.
- Les contraintes d'exclusion de la base portent sur `start_date`..`blocked_until` : allonger ou raccourcir ces dates suffit
  à bloquer ou libérer le véhicule et le chauffeur.
- `SaveRentalListingRequest` limite `min_days` à 7, `RentalNeedRequest` refuse plus de 7 jours, `orders/create` refuse les
  locations de 7 jours ou moins une fois le parcours ouvert (`RentalMarketplace::MAX_DAYS`).
- Le dashboard n'appelle pas l'API : il écrit un état, `rentals:process` en tire les effets.

## 4. Approches envisagées

| Approche | Pour | Contre |
|---|---|---|
| **A. Un échéancier par location — retenue [Décidé]** | Chaque somme encaissée, remboursée ou versée correspond à une ligne ; même chemin pour 3 jours et 30 jours | Une table de plus et une reprise des locations existantes |
| B. Plusieurs factures, périodes recalculées à la volée | Moins de tables | Logique éparpillée ; difficile de savoir quelle facture rembourser après une prolongation ou un arrêt |
| C. Une réservation par semaine, chaînées | Réutilise tout tel quel | Commission, livraison et annulation à répartir ; le client voit plusieurs locations pour un véhicule |

## 5. L'échéancier

**[Décidé]** Une location est découpée en périodes de 7 jours à partir du premier jour ; la dernière peut être plus
courte. Une location de 7 jours ou moins a une seule période.

Table `rental_periods`, une ligne par période :

| Champ | Contenu |
|---|---|
| `rental_id`, `sequence` | Unique ensemble ; 1 pour la première période |
| `start_date`, `end_date`, `days` | Bornes incluses |
| `unit_price`, `rental_amount` | Prix figé de la période (une prolongation a le prix du jour de la demande) |
| `delivery_amount` | Livraison aller-retour, sur la période 1 seulement |
| `commission_amount` | Commission, sur la période 1 seulement |
| `amount` | `rental_amount + delivery_amount`, ce que le client paie |
| `due_at` | Date limite : la veille du premier jour à 18h ; pour la période 1, celle de la réservation (30 min) |
| `status` | `UNPAID`, `PAID`, `CANCELLED` (jamais payée et plus due) |
| `invoice_id`, `payment_id` | Facture `order_source = 'rentals'` propre à la période ; paiement réussi |
| `refund_amount` | Ce qui est dû au client sur ce paiement, plafonné à la somme encaissée |
| `reminded_72h_at`, `reminded_24h_at` | Rappels envoyés |

- **[Proposé]** La facture d'une période est créée quand la période l'est. Ses champs reprennent ceux de l'étape 1 :
  `rental_id`, `subtotal`, `fees_delivery`, `total`, `service_due` (commission, période 1), `driver_due`.
- **[Proposé]** Les totaux de `rentals` (`days`, `end_date`, `rental_amount`, `total_amount`, `driver_amount`) restent
  ceux de la location entière et sont mis à jour à chaque prolongation ou arrêt. `rentals.payment_id` garde le paiement de
  la période 1, pour ne rien casser.
- **[Proposé]** Reprise : une migration crée une période 1 pour chaque location existante, avec sa facture, son paiement et
  son `refund_amount`.
- **[Proposé]** Une période peut être payée dès que la précédente est payée, sans attendre son ouverture.
- **[Proposé]** À la réservation, la période la plus chère (en pratique la période 1, qui porte la livraison) doit passer
  sous le plafond Jèko ; une prolongation vérifie les siennes.

**Récapitulatif [Décidé]** : la location affiche le total prévu, le payé, le reste et le remboursé, calculés à partir
des périodes, et la liste des périodes avec leur statut et leur date limite.

```
Location LOC-… · 17 jours · total prévu 874 000 F
  Période 1  jours 1-7 + livraison  374 000 F  payée le 10/12
  Période 2  jours 8-14             350 000 F  à payer avant le 16/12 à 18h
  Période 3  jours 15-17            150 000 F  à venir
  Payé : 374 000 F · Reste : 500 000 F · Remboursé : 0 F
```

## 6. Paiement des périodes suivantes

- **[Décidé]** Date limite : la veille du premier jour de la période à 18h.
- **[Décidé]** Rappels par notification et SMS. **[Proposé]** Envoyés à 10h, 3 jours puis 1 jour avant le premier jour de
  la période (pas en pleine nuit) ; aucun rappel si la période est déjà payée.
- **[Décidé]** À 18h sans paiement : la location se termine au dernier jour payé. **[Proposé]** Concrètement :
  - la période impayée et les suivantes passent à `CANCELLED` ;
  - `end_date` devient le dernier jour payé et `blocked_until` est recalculé : les jours libérés redeviennent réservables ;
  - le chauffeur ramène le véhicule et déclare le retour comme d'habitude (retour déjà payé) ;
  - client et chauffeur sont prévenus ;
  - un paiement en cours chez l'opérateur à 18h a jusqu'à son expiration ; s'il réussit après la fin, il est remboursé à
    100 %, comme un paiement tardif de l'étape 1.

## 7. Versement au chauffeur

- **[Décidé]** Un versement par période, dû 24 h après la fin de la période (fin = minuit après son dernier jour, 07:00
  pour un créneau avec nuit). Période 1 : location + livraison − commission. Suivantes : location de la période.
- **[Proposé]** `rental_payouts` gagne `rental_period_id` ; `sequence` suit celle de la période. Le versement est créé
  quand son montant est définitif : à la fin de la période payée, ou au retour du véhicule (arrêt, période impayée, fin
  normale), et n'est crédité qu'à `due_at`. Un versement bloqué par un super-admin le reste, comme à l'étape 1.
- **[Proposé]** La location passe à `CLOSED` quand tous ses versements sont payés ou annulés et qu'elle est terminée.

Exemple du cahier des charges, 17 jours à 50 000 XOF, livraison 24 000, commission 5 000 : 369 000, puis 350 000, puis
150 000 ; total 869 000.

## 8. Arrêt en cours de location

- **[Décidé]** Le client signale l'arrêt dans l'app (problème de chantier, par exemple). Le chauffeur ramène le véhicule et
  déclare le retour. Les jours payés **à partir du lendemain du retour** sont remboursés ; la livraison ne l'est pas.
  Le chauffeur reçoit les jours utilisés et la livraison, moins la commission, 24 h après le retour.
- **[Proposé]** `PUT rentals/{id}/stop` (motif obligatoire) : possible quand la location est en cours. La fin prévue
  devient aujourd'hui (`end_date`), les périodes entièrement futures et non payées passent à `CANCELLED`, le chauffeur est
  prévenu. Le retour se déclare dès lors, et sans retour déclaré la règle de l'étape 1 s'applique (fin automatique 24 h
  après la fin prévue).
- **[Proposé]** Le jour de l'arrêt compte comme utilisé, et c'est lui qui sert de « jour du retour » pour les montants :
  un chauffeur qui déclare le retour en retard ne coûte rien au client. Remboursement : pour chaque période payée, jours
  postérieurs au jour de l'arrêt × prix de la période, dans la limite de ce qu'elle a encaissé ; un seul remboursement par paiement. Versements :
  la période en cours est réduite aux jours utilisés, les périodes entièrement après le retour n'ont pas de versement.
- **[Proposé]** Un super-admin peut arrêter une location depuis le dashboard, avec les mêmes effets. Le dashboard
  n'écrit que la demande (`stop_requested_at`, `stopped_by = admin`, motif) ; `rentals:process` l'applique avec le même
  code que l'arrêt client, puis notifie.
- **[Décidé]** Le chauffeur demande l'arrêt dans l'app en donnant ses raisons ; un admin valide ensuite.
  **[Proposé]** :
  - `PUT drivers/rentals/{id}/stop-request` (motif obligatoire), possible quand la location est en cours ; une seule
    demande en attente. La location continue tant qu'elle n'est pas validée, et le client est prévenu de la demande.
  - Le dashboard liste les demandes en attente. L'admin valide ou refuse (motif obligatoire). À la validation, il
    choisit d'appliquer ou non la pénalité `RENTAL_DRIVER_CANCEL_PENALTY` (proposée par défaut) et l'annonce moins
    visible 30 jours ; un chauffeur qui arrête pour un problème de chantier n'est pas sanctionné.
  - La validation a les effets de l'arrêt client, avec le jour de la validation comme jour de l'arrêt. Le dashboard
    écrit la décision, `rentals:process` l'applique et prévient client et chauffeur.
  - Le chauffeur peut retirer sa demande tant qu'elle n'est pas traitée.
- **[Proposé]** Arrêt signalé avant la livraison : ce n'est pas un arrêt mais une annulation (§10).

## 9. Prolongation

- **[Décidé]** Pendant la location, le client choisit une nouvelle date de fin ; le prix est celui de l'annonce le jour de
  la demande ; le chauffeur accepte sous 2 h si les jours suivants sont libres (ni location, ni jour bloqué, ni jour de
  remise en état d'une autre location) ; pas de nouvelle commission ni de nouvelle livraison ; les jours ajoutés suivent la
  même règle de paiement.
- **[Proposé]** Table `rental_extensions` : `rental_id`, ancienne et nouvelle `end_date`, `days`, `unit_price`, montant,
  `status` (`PENDING`, `ACCEPTED`, `REFUSED`, `EXPIRED`, `CANCELLED`), `respond_by`, dates de réponse.
- **[Proposé]** Une seule demande en attente par location ; la durée totale ne dépasse pas `max_days` de l'annonce ; une
  demande est possible tant que la location est en cours et que sa fin prévue n'est pas passée ; l'app envoie le montant
  attendu, comme pour réserver (`expected_amount`, 409 s'il a changé).
- **[Proposé]** Les jours demandés sont retenus pendant l'attente : la recherche, la réservation et l'acceptation d'une
  autre demande tiennent compte des prolongations en attente. À l'acceptation, `end_date` et `blocked_until` sont allongés
  sous verrou : la contrainte d'exclusion de la base garantit qu'une réservation simultanée et la prolongation ne
  réussissent pas toutes les deux.
- **[Proposé]** À l'acceptation, les jours ajoutés complètent d'abord la dernière période si elle n'est ni payée ni
  commencée et compte moins de 7 jours, puis forment de nouvelles périodes de 7 jours. Si la date limite de la première
  période ajoutée tombe moins de 2 h après l'acceptation, elle est repoussée à l'acceptation + 2 h, sans dépasser son premier
  jour à 00:00.
- **[Proposé]** Le chauffeur peut refuser ; sans réponse avant `respond_by`, la demande expire. Rien n'a été payé, rien
  n'est remboursé.

## 10. Annulation avant le début et politiques

- **[Décidé]** Le chauffeur choisit la politique de son annonce ; la réservation garde celle du jour de la réservation.

| Politique | 100 % remboursé si l'annulation a lieu plus de… | Sinon, remboursé | Gardé, versé au chauffeur moins la commission |
|---|---|---|---|
| Souple | 24 h avant le début | livraison + 90 % de la location | 10 % |
| Standard | 48 h avant le début | livraison + 70 % de la location | 30 % |
| Stricte | 7 jours avant le début | livraison + 50 % de la location | 50 % |

- **[Décidé]** Pour une longue location, le pourcentage porte sur le premier paiement, donc sur les 7 premiers jours.
  **[Proposé]** Une période suivante déjà payée est remboursée à 100 %.
- **[Proposé]** `rental_listings.cancellation_policy` (`flexible`, `standard`, `strict`, défaut `standard`) ;
  `rentals.cancellation_policy` figée à la réservation. Les seuils sont dans le code, pas dans les settings. Changer de
  politique est une modification de l'annonce : elle fait refuser une réservation en cours de saisie (`listing_revision`),
  sans repasser en validation.
- Les autres cas d'annulation de l'étape 1 sont inchangés (refus, absence de réponse, chauffeur, véhicule jamais livré).

## 11. Fin de l'ancien parcours

- **[Décidé]** Quand `RENTAL_MARKETPLACE_ENABLED` vaut `1`, `orders/create` refuse toute location, quelle que soit sa
  durée. Les locations déjà commencées dans l'ancien parcours vont à leur terme.
- **[Proposé]** `min_days` de l'annonce va jusqu'à `max_days` (au plus 365) ; `RentalNeedRequest` et la recherche
  acceptent toutes les durées ; `RentalMarketplace::MAX_DAYS` devient la longueur d'une période.

## 12. API

Préfixe `/api/v1`, formats et erreurs de l'étape 1.

| Client | Rôle |
|---|---|
| `GET rentals/{id}` | Ajoute `periods`, `summary` (prévu, payé, reste, remboursé), `extensions`, `cancellation_policy` |
| `PUT rentals/{id}/periods/{sequence}/pay` | Payer une période (période 1 : identique à `PUT rentals/{id}/pay`, qui reste) |
| `POST rentals/{id}/extensions` | Demander une prolongation (`end_date`, `expected_amount`) |
| `PUT rentals/{id}/extensions/{extensionId}/cancel` | Retirer une demande en attente |
| `PUT rentals/{id}/stop` | Arrêter la location (`reason`) |

| Chauffeur | Rôle |
|---|---|
| `GET drivers/rentals/{id}` | Ajoute les périodes, versements et demandes de prolongation |
| `PUT drivers/rentals/{id}/extensions/{extensionId}/accept` · `refuse` | Répondre à une prolongation |
| `PUT drivers/rentals/{id}/stop-request` · `stop-request/cancel` | Demander l'arrêt (motif), retirer la demande |
| `POST`/`PUT drivers/rental-listings…` | Champ `cancellation_policy` |

`GET rental-listings/{id}` et la recherche affichent la politique d'annulation et le détail du premier paiement pour plus
de 7 jours. Temps réel : `rental.status.updated` aussi pour un paiement de période, une prolongation ou un arrêt.

## 13. Tâches automatiques et dashboard

**`rentals:process`**, en plus de l'étape 1 : rappels de paiement ; fin de location sur période impayée ; expiration des
prolongations sans réponse ; versements par période ; remboursements dus qui manquent, par période.

**Dashboard `ouego_admin`**

- Fiche location : échéancier et récapitulatif, demandes de prolongation, politique d'annulation.
- Action **Arrêter la location** (super-admin, motif obligatoire), mêmes effets que l'arrêt client.
- **Demandes d'arrêt des chauffeurs** : liste des demandes en attente, Valider (pénalité au choix) ou Refuser (motif).
- Actions de versement de l'étape 1, par période.
- Fiche annonce : politique d'annulation.

## 14. Tests et mise en service

Tests sur PostgreSQL réel, Jèko, Google et SMS simulés. À couvrir en priorité :

- l'exemple de 17 jours du cahier des charges, de la réservation au dernier versement ;
- chaque ligne du tableau d'annulation, pour les trois politiques et pour une longue location ;
- période impayée à 18h : fin au dernier jour payé, jours libérés, paiement tardif remboursé ;
- arrêt en cours, retour le jour même et le lendemain : montants remboursés et versés, un remboursement par paiement ;
- demande d'arrêt du chauffeur validée avec et sans pénalité, refusée, retirée ;
- prolongation acceptée, refusée, expirée ; deux demandes simultanées sur les mêmes jours (une prolongation et une
  réservation) : une seule réussit ;
- reprise des locations existantes : mêmes montants, mêmes versements ;
- les tests existants des courses, agrégats et locations de l'étape 1 passent.

Ordre : migrations (dont la reprise) → API → dashboard → apps mobiles → l'ancien parcours se ferme avec
`RENTAL_MARKETPLACE_ENABLED`.

À livrer aussi : mise à jour de `INTEGRATION_MOBILE_LOCATION.md`, `PAIEMENTS.md` (§10) et de la collection Postman.

**Laissé au développeur** : découpage des classes, noms exacts des champs, index, textes des notifications.
