# Location de véhicules avec chauffeur, étape 1 : annonces et réservation — conception

Date : 2026-12-07 · Statut : approuvée le 2026-12-07

Source : [cahier des charges produit](https://claude.ai/artifact/JWhUAVAVf4pL5YNmaAFLJy) (décisions du 3 décembre 2026).

Dépôts concernés : `ouego_backend` (API, cron, worker) et `ouego_admin` (dashboard Filament, même base de données).
Les apps mobiles ne sont pas dans ces dépôts : elles reçoivent un guide d'intégration.

Légende : **[Décidé]** = cahier des charges ou réponse du porteur du projet. **[Proposé]** = choix de conception
approuvé avec ce document.

## 1. Intention

Aujourd'hui, le client demande un modèle à un prix fixé par Ouego, 5 chauffeurs sont invités et le premier qui
accepte obtient la location. Le client ne voit ni le véhicule, ni ses photos, ni ses conditions.

Demain, le client compare de vrais véhicules, réserve celui qu'il veut au prix fixé par son chauffeur et paie en
ligne. Ouego garde une commission fixe et verse le reste au chauffeur 24 h après la fin.

## 2. Objectifs, non-objectifs, anti-objectifs

**Objectifs**

1. Le chauffeur publie une annonce ; elle est visible après validation dans `ouego_admin`.
2. Le client cherche, voit le prix total livraison comprise, ouvre la fiche et réserve un véhicule précis.
3. Paiement en ligne des locations de 7 jours ou moins, puis réponse du chauffeur sous 2 h.
4. Livraison et retour avec photos, puis versement au portefeuille 24 h après la fin.
5. Annulation et remboursement avant la livraison du véhicule.

**Validé quand [Décidé]** : un client réserve et paie un véhicule précis ; deux clients qui réservent les mêmes dates
en même temps obtiennent une réussite et un refus ; le chauffeur est payé 24 h après la fin.

**Non-objectifs**

- Étape 2 : plus de 7 jours, paiement par semaine, prolongation, arrêt en cours de location avec remboursement des
  jours non utilisés, politiques « souple » et « stricte ».
- Étape 3 : avis, parcours de litige, alertes et fourchettes de prix, filtres produit / capacité / carburant,
  élargissement de la recherche.
- Assurance, caution, suivi des kilomètres et du carburant, espèces, entreprises à plusieurs chauffeurs.

**Anti-objectifs (échec même si « ça marche »)**

- Deux locations sur le même véhicule, ou pour le même chauffeur, le même jour.
- Un client débité sans réservation ni remboursement.
- Un chauffeur payé deux fois, ou payé pour un véhicule jamais livré.
- Un prix envoyé par l'app et repris tel quel.
- Le numéro du chauffeur ou sa carte grise visibles d'un client avant confirmation (la carte grise : jamais).
- Une régression sur les courses, les agrégats ou les anciennes locations.

## 3. Contraintes constatées

- `ouego_admin` n'appelle pas l'API : il écrit un état en base, et l'API en tire les effets (argent, notifications).
- L'opérateur Jèko plafonne un paiement à **2 000 000 XOF** (`config/payments.php`).
- `payment_refunds.payment_id` est unique : **un seul remboursement par paiement**, partiel ou total.
- Un paiement réussi lance une recherche de chauffeur si la facture n'est pas une recharge (`order_source`).
- `GoogleMapsAPIUtils::getDistance` garde aussi en cache, 24 h, une réponse vide.
- Les photos arrivent sous forme d'URL déjà hébergées ; l'API ne reçoit pas de fichiers.
- `drivers/cars/create` n'enregistre ni l'immatriculation, ni la marque, ni l'année.
- Le serveur est en UTC, donc à l'heure d'Abidjan.

## 4. Approches envisagées

| Approche | Pour | Contre |
|---|---|---|
| **1. Réservation à part, paiements réutilisés — retenue [Décidé]** | L'ancien parcours ne bouge pas ; l'étape 2 ajoute une facture par semaine | Écran « Mes locations » à créer dans les apps |
| 2. Étendre `orders` | Listes et historique des apps presque inchangés | Paiement, versement et facture unique à contourner partout ; risque pour les courses et agrégats |
| 3. Réservation doublée d'une commande | Visible dans les listes actuelles | Deux statuts à synchroniser, sur de l'argent |

## 5. Cohabitation avec l'ancien parcours

- **[Décidé]** Les locations de plus de 7 jours gardent l'ancien parcours jusqu'à l'étape 2.
- **[Proposé]** Un paramètre `RENTAL_MARKETPLACE_ENABLED` (désactivé au départ) ouvre le nouveau parcours aux clients.
  Les chauffeurs peuvent créer leurs annonces avant : Ouego ouvre quand l'offre est suffisante.
- **[Proposé]** Une fois ouvert, `orders/create` refuse une location de 7 jours ou moins, bornes incluses :
  « Mettez à jour l'application pour louer un véhicule ». Au-delà, rien ne change, ni le prix ni le décompte des jours.
- Les anciennes locations déjà créées vont à leur terme sans changement.

## 6. Données

| Table | Contenu |
|---|---|
| `rental_listings` | Une annonce par véhicule (`engin_id` unique) : prix jour et nuit, durée min/max, jours de remise en état, état, kilométrage, charge utile (t), volume de benne (m³), produits refusés, conditions, description, point de départ (PostGIS), ville, distance maximale, statut, motif de refus, relecteur |
| `rental_listing_photos` | URL, position (`front`, `back`, `side`, `interior`, `bucket`), ordre |
| `rental_unavailabilities` | Jours bloqués par le chauffeur pour un véhicule |
| `rentals` | La réservation : annonce, véhicule, chauffeur, client, dates, créneau, chantier, statut, échéances, **copie figée** des prix, de la distance, de la commission et des conditions |
| `rental_photos` | États des lieux : `delivery` ou `return` |
| `rental_payouts` | Versements au chauffeur : montant, date due, statut. Unique sur (`rental_id`, `sequence`) |
| `rental_histories` | Chaque changement de statut : qui, quand, motif |

Colonnes ajoutées : `invoices.rental_id` et `transactions.rental_id`. Une facture de location a
`order_source = 'rentals'` et **`order_id` vide** : les requêtes actuelles, qui relient facture et commande par
`order_id`, ne peuvent pas la prendre pour une commande. Les montants des nouvelles tables sont des entiers XOF.

### Protection contre la double réservation

Deux contraintes d'exclusion PostgreSQL (extension `btree_gist`) :

- même véhicule, toutes les réservations sauf `CANCELLED` : dates de location **plus** jours de remise en état ;
- même chauffeur, réservations non terminées (`PAYMENT_PENDING`, `REQUESTED`, `CONFIRMED`, `ONGOING`) **[Décidé le
  29/12/2026]**, sauf si un autre conducteur est désigné : dates de location seules (il peut conduire un autre de ses véhicules pendant la remise en état).

Toute opération qui change la disponibilité (réserver, accepter, bloquer des jours, accepter une course ou une
ancienne location) verrouille d'abord la ligne du chauffeur. Les contraintes sont le dernier rempart.

## 7. Annonce

Statuts : `DRAFT` → `PENDING_REVIEW` → `PUBLISHED` ou `REJECTED` ; `PUBLISHED` ↔ `SUSPENDED`.

- **Suspension [Décidé]** : par le chauffeur (sans motif, il republie quand il veut) ou par Ouego depuis le dashboard
  (motif dans `rejection_reason`). Dans ce second cas, le chauffeur ne peut ni republier ni supprimer l'annonce, et ses
  corrections ne la renvoient pas en validation : seul Ouego la remet en ligne.

- **Contenu [Décidé]** : celui du §3 du cahier des charges. Obligatoires : prix par jour, année, état, capacité,
  conditions, 4 à 10 photos dont avant, arrière, côté, et intérieur ou benne.
- **Année** : reprise de `date_mise_en_production` du véhicule.
- **Politique d'annulation [Proposé]** : « standard » pour toutes les annonces ; le choix arrive à l'étape 2.
- **Durée minimale [Proposé]** : de 1 à 7 jours, sinon l'annonce ne serait jamais réservable à l'étape 1.
- **Soumission refusée** si le modèle n'a pas de prix au kilomètre, ou si immatriculation ou carte grise manquent.
- **Retour en validation [Décidé]** : changement de prix ou de photos. **[Proposé]** Aussi pour l'état, la capacité,
  et le type, le modèle, l'immatriculation, l'année ou les documents du véhicule. L'annonce est masquée pendant ce
  temps ; les réservations existantes ne changent pas. Les autres modifications sont immédiates.
- **Visible** si l'annonce est publiée et le compte du chauffeur actif. Il n'a pas besoin d'être en ligne.
- **Remise en état** : le chauffeur peut l'écourter (véhicule prêt) ou bloquer des jours de plus. Il ne peut pas
  bloquer des jours déjà réservés : il doit annuler la réservation.

**Reprise de l'existant [Décidé]** : une commande crée un brouillon par véhicule des chauffeurs qui proposent déjà la
location, prérempli avec `day_location_price`, et les notifie. Elle peut être relancée sans doublon.

## 8. Recherche, prix et disponibilité

### Prix [Décidé]

`total = jours (bornes incluses) × prix du créneau + 2 × distance par la route × prix au km du modèle`

- Jour : prix jour. Nuit : prix nuit. Jour + nuit : la somme.
- **[Modifié le 21/12/2026]** Sans prix de nuit, le véhicule ne se loue que de jour : absent de la recherche et refusé à
  la réservation pour la nuit. Filtre et tri par prix portent sur le prix du créneau choisi.
- **[Proposé]** Prix au km : `transport_km_price_with_vehicule` si le modèle doit être transporté
  (`transport_required_vehicule`), sinon `transport_km_price`.
- **[Proposé]** Distance arrondie à 0,1 km ; livraison arrondie au franc supérieur.
- Commission : `LOCATION_COMMISSION_OUEGO` (5 000), figée à la réservation. Part du chauffeur = total − commission.
- **[Proposé]** Les remises des codes commerciaux ne s'appliquent pas aux nouvelles locations.

Exemple de contrôle : 3 jours à 50 000, chantier à 12 km, 1 000 XOF/km → client 174 000, chauffeur 169 000.

### Recherche

- Obligatoires : type, dates, créneau, adresse du chantier. Facultatifs : modèle, prix maximum par jour, neuf
  uniquement, année minimale.
- 20 résultats par page. Tri par défaut : distance. Autres tris : prix par jour croissant, année la plus récente.
  Le tri par note arrive avec les avis, à l'étape 3 ; d'ici là, la note est vide.
- **[Proposé]** La distance maximale du chauffeur est comparée à la distance **à vol d'oiseau**, calculée en base. Facultative depuis le 29/12/2026 : vide, l'annonce est proposée partout.
  La distance par la route, payante chez Google, ne sert qu'au prix : un seul appel groupé par page.
- Si Google ne répond pas, les résultats s'affichent sans prix total et la réservation est refusée temporairement.
  Un échec n'est jamais mis en cache.

### Disponibilité [Décidé]

Contrôlée à la recherche, à la réservation et à l'acceptation. Un véhicule est libre si, sur toute la période :

- il n'a ni réservation active, ni jour bloqué, ni remise en état (celle de la nouvelle location comprise) ;
- son chauffeur n'a ni réservation active qu'il conduit lui-même, ni ancienne location en cours ou à venir, ni course.

**[Proposé]** Une réservation bloque les dates quel que soit le créneau, et dès l'attente de paiement.

**[Proposé]** Les courses n'ont pas de dates. Une course acceptée et non terminée occupe : aujourd'hui (express, en
journée), aujourd'hui et demain (de nuit), jusqu'au samedi de sa semaine (en semaine) ; en retard, elle occupe
aujourd'hui. La même règle s'applique dans l'autre sens : un chauffeur dont une réservation touche ces jours ne reçoit
pas la course. Les anciennes locations excluent aussi les chauffeurs déjà réservés sur leurs dates.

### Chantier dans une autre ville [Décidé]

Le client accepte de payer la nourriture et le logement du chauffeur, en dehors de l'app. Le montant indicatif par jour
vient de `RENTAL_DRIVER_EXPENSES_PER_DAY` ; s'il est vide, la règle s'affiche sans montant.

**[Proposé]** La ville est la localité donnée par Google. En dessous de 30 km à vol d'oiseau
(`RENTAL_SAME_CITY_RADIUS_KM`), c'est toujours la même ville : sinon, Abidjan → Bingerville imposerait un logement.
Si la ville est inconnue, seule la distance décide.

## 9. Réservation

### Création

L'API vérifie, puis recalcule tout :

- dates : début aujourd'hui ou plus tard, 7 jours au plus, durée min/max de l'annonce ;
- conditions acceptées, et frais du chauffeur acceptés si le chantier est dans une autre ville ;
- au plus 3 réservations en attente (paiement ou réponse) par client ;
- pas son propre véhicule : **[Proposé]** comparaison des numéros de téléphone normalisés ;
- **[Proposé]** total au plus égal au plafond de l'opérateur, sinon message clair. La fiche l'indique dès l'affichage.

L'app envoie le total qu'elle a affiché **pour comparaison seulement** : s'il diffère, réponse 409 avec le nouveau prix.
**[Ajouté après relecture]** Elle envoie aussi la version de l'annonce affichée (conditions lues par le client) et, pour
annuler, le remboursement affiché : 409 s'ils ont changé.

### Statuts

```
PAYMENT_PENDING → REQUESTED → CONFIRMED → ONGOING → FINISHED → CLOSED
       └──────────────┴────────────┴──→ CANCELLED (motif, auteur, montant remboursé)
```

| Passage | Déclencheur | Effets |
|---|---|---|
| → `REQUESTED` | Paiement confirmé par l'opérateur | Réponse attendue sous 2 h ; notification et SMS au chauffeur (dates, montant) |
| → `CONFIRMED` | Le chauffeur accepte | Numéros échangés ; client notifié |
| → `ONGOING` | Le chauffeur déclare la livraison avec au moins 4 photos, à partir du jour de début | Client invité à confirmer la réception |
| → `FINISHED` | Le chauffeur déclare le retour avec des photos, à partir du dernier jour | Versement programmé |
| → `CLOSED` | Versement crédité | Chauffeur notifié |

- **Paiement** : 30 min pour le lancer. Comme pour les commandes, un paiement déjà ouvert chez l'opérateur n'est pas
  coupé. Un paiement confirmé après l'annulation est remboursé en entier.
- **Réservation du jour même [Précisé au plan]** : le chauffeur doit répondre avant la fin du premier jour, même si les 2 h
  ne sont pas écoulées. Un paiement confirmé après ce premier jour annule la réservation et la rembourse à 100 %.
- **Chauffeur désigné [Décidé le 27/12/2026]** : à l'acceptation ou plus tard, jusqu'à la fin de la location, le
  propriétaire peut indiquer le nom et le numéro d'un autre conducteur, affichés au client. La réservation n'occupe alors
  que son véhicule : ses autres annonces restent réservables et il peut recevoir des courses. Le versement reste le sien.
- **Réception non confirmée [Proposé]** : considérée comme faite après 24 h. Elle ne bloque pas le versement.
- **Véhicule jamais livré [Proposé]** : dès le lendemain du jour de début, le client peut annuler et être remboursé à
  100 %, et Ouego est alerté. Sans action, la réservation est annulée et remboursée 24 h après la fin des dates
  **[Décidé après relecture]** ; le chauffeur peut déclarer la livraison jusque-là.
  **[Ajouté après relecture]** Le chauffeur reçoit un rappel le premier jour (18h00, 22h00 pour la nuit seule), puis le
  lendemain.
- **Retour non déclaré [Proposé]** : la location passe en `FINISHED` 24 h après sa fin, avec une alerte à Ouego.

### Annulation

| Cas | Remboursé au client | Chauffeur |
|---|---|---|
| Client, avant la réponse du chauffeur | 100 % | 0 |
| Refus ou 2 h sans réponse | 100 % | 0 |
| Client, plus de 48 h avant le début | 100 % | 0 |
| Client, 48 h ou moins avant le début | Livraison + 70 % de la location | 30 % gardés − commission (jamais négatif) |
| Chauffeur, avant la livraison | 100 % | Pénalité ; annonce classée après les autres |

- Le début est le premier jour à 00:00. La part du chauffeur est versée 24 h après l'annulation.
- **[Proposé]** Annonce moins visible pendant 30 jours. La pénalité est débitée du portefeuille ; son montant est
  `RENTAL_DRIVER_CANCEL_PENALTY`, **5 000 XOF** au départ, modifiable dans le dashboard. À 0, rien n'est débité.
- **[Proposé]** Après la livraison, l'app renvoie vers le support : l'arrêt en cours arrive à l'étape 2.
- Le remboursement ne dépasse jamais la somme réellement encaissée (mode `PAYMENT_TEST_AMOUNT`).

## 10. Versement au chauffeur

- Dû 24 h après le plus tardif : fin des dates, ou retour déclaré. La fin des dates est minuit après le dernier jour ;
  07:00 pour un créneau avec nuit.
- Le crédit et le passage à « payé » se font dans la même transaction, sous verrou : jamais deux versements.
- Le retrait vers Mobile Money est celui d'aujourd'hui.
- **[Proposé]** Le parcours de litige arrive à l'étape 3, mais les 24 h doivent servir dès l'étape 1. Le client appelle
  le support, et un super-admin peut **bloquer** un versement, le **débloquer**, ou annuler la location et rembourser le
  client à 100 % tant que le chauffeur n'est pas payé, y compris pendant la location.

## 11. API

Préfixe `/api/v1`. Les réponses client passent par des formats dédiés, jamais par le modèle `Driver` ou `Engin` complet.

| Chauffeur | Rôle |
|---|---|
| `GET` `POST drivers/rental-listings`, `GET` `PUT drivers/rental-listings/{id}` | Ses annonces |
| `PUT drivers/rental-listings/{id}/submit` · `suspend` · `resume` | Changer le statut |
| `GET` `POST drivers/rental-listings/{id}/unavailabilities`, `DELETE …/{unavailabilityId}` | Jours bloqués |
| `GET drivers/rentals`, `GET drivers/rentals/{id}` | Ses réservations |
| `PUT drivers/rentals/{id}/accept` · `refuse` · `cancel` · `deliver` · `return` · `ready` | Étapes de la location |

| Client | Rôle |
|---|---|
| `GET rental-listings/search`, `GET rental-listings/{id}` | Recherche ; fiche avec prix détaillé et calendrier du mois |
| `POST rentals`, `GET rentals`, `GET rentals/{id}` | Réserver, suivre |
| `PUT rentals/{id}/pay` · `cancel` · `confirm-reception` | Payer, annuler, confirmer la réception |

`drivers/cars/create` accepte en plus immatriculation, numéro de carte grise, marque et année.

Temps réel : `rental.status.updated` sur les canaux existants `customers.{id}` et `drivers.{id}`.
`payment.status.updated` contient en plus `rental_id`.

La suppression d'un compte est refusée s'il a une réservation en cours ou un versement en attente.

## 12. Tâches automatiques et dashboard

**`rentals:process`, chaque minute**, chaque réservation traitée à part : une erreur n'arrête pas les autres.

1. Annuler les réservations non payées ou sans réponse à temps.
2. Créer les remboursements dus qui manquent.
3. Traiter les véhicules jamais livrés et les retours non déclarés.
4. Créditer les versements dus et non bloqués.
5. Notifier les chauffeurs des décisions prises dans le dashboard.

**Dashboard `ouego_admin`**

- **Annonces** : liste filtrée sur « à valider », photos, carte grise, prix comparé à `day_location_price` ; actions
  Publier et Refuser (motif obligatoire), « neuf » à confirmer explicitement.
- **Locations** : lecture, historique, photos, paiement et remboursement ; actions sur le versement, réservées aux
  super-admins.
- **Paiements et remboursements** : lien vers la location quand il n'y a pas de commande.
- **Paramètres** : commission, frais du chauffeur, pénalité, rayon « même ville », ouverture du nouveau parcours.
  Le prix au km se règle déjà sur la fiche du modèle.

## 13. Tests et mise en service

Tests sur PostgreSQL réel (`docker-compose.test.yml`), avec Jèko, Google et SMS simulés. À couvrir en priorité :

- deux réservations réellement simultanées (deux connexions) : une réussite, un refus ;
- les montants du cahier des charges et chaque ligne du tableau d'annulation ;
- webhook rejoué, paiement tardif, versement relancé : un seul effet ;
- une facture de location n'a aucun effet sur la commande qui porte le même numéro ;
- numéro du chauffeur absent avant confirmation, carte grise toujours absente ;
- les tests existants des courses, agrégats et anciennes locations passent sans être modifiés.

Ordre : vérifier que la base de production accepte `btree_gist` → migrations → API avec le parcours fermé → dashboard →
prix au km des modèles → invitation des chauffeurs → apps mobiles → ouverture.

À livrer aussi : guide d'intégration mobile, mise à jour de `PAIEMENTS.md` et de
`REGLES_PASSATION_ET_ATTRIBUTION_COMMANDES.md`.

**Laissé au développeur** : découpage des classes, noms exacts des champs, index, textes des notifications.
