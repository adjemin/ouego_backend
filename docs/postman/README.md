# Collection Postman de l'API OUEGO

> **Version 3.4 — 29 décembre 2026**

| Version | Date | Ce qui change dans la collection |
|---|---|---|
| **3.4** | 29/12/2026 | Location : `max_distance_km` facultatif dans l'annonce ; vide, aucune limite de distance (descriptions). Contient aussi la route `PUT drivers/rentals/{id}/designated-driver`, ajoutée le 27/12 sans changement de version |
| 3.3 | 25/12/2026 | Véhicule du chauffeur : dates acceptées au format `29/09/2020` ; 400 avec un message pour une date ou un texte invalide (descriptions) |
| 3.2 | 24/12/2026 | Location : une seule photo suffit pour déclarer la livraison, au lieu de 4 (description et exemple 422) |
| 3.1 | 21/12/2026 | Location : une annonce suspendue par Ouego ne peut être ni republiée ni supprimée par le chauffeur (descriptions) |
| 3.0 | 21/12/2026 | Location : `safety_checklist` sur le véhicule et l'annonce, obligatoire pour envoyer une annonce ; visible sur la fiche et la réservation (descriptions) |
| 2.2 | 21/12/2026 | Location : sans `night_price`, un véhicule ne se loue que de jour ; filtre et tri par prix selon le `shift` (descriptions) |
| 2.1 | 16/12/2026 | Nouvelle route `DELETE drivers/rental-listings/{id}` : supprimer une annonce |
| 2.0 | 16/12/2026 | Location : `start_time` dans la réservation ; vidéo, PDF et zone de mise à disposition dans l'annonce |
| 1.3 | 16/12/2026 | Location : `cancellation_policy` retiré de l'annonce du chauffeur |
| 1.2 | 16/12/2026 | Nouvelle route `GET drivers/rental-listings/check-vehicle/{engin_id}` |
| 1.1 | 10/12/2026 | 8 nouvelles routes pour les locations longues |
| 1.0 | 09/12/2026 | Première version |

La version figure dans le nom de la collection importée dans Postman (« OUEGO API — v3.4 (29/12/2026) »). Une collection
nommée seulement « OUEGO API » est plus ancienne ou n'a pas de numéro : la remplacer. `OUEGO.postman_environment.json`
n'a pas changé depuis la 1.0 : inutile de le réimporter.

| Fichier | Contenu |
|---|---|
| `OUEGO_API.postman_collection.json` | Les 149 routes de l'API, en 10 dossiers, avec leur description et 275 exemples de réponse |
| `OUEGO.postman_environment.json` | Variables : adresse de l'API, numéros de test et jetons |

## Importer

1. Dans Postman : **Import**, puis sélectionner les deux fichiers.
2. Choisir l'environnement **OUEGO** en haut à droite.
3. Renseigner `base_url` (adresse de l'API, sans `/api`), `customer_phone` et `driver_phone`.

## Se connecter

1. Dossier **1. Client** : « Envoyer le code de connexion », puis « Vérifier le code et se connecter » avec le code
   reçu par SMS.
2. Le jeton est enregistré dans `customer_token` et utilisé par toutes les requêtes client.
3. Même chose dans le dossier **2. Chauffeur** : le jeton va dans `driver_token`.

Chaque requête porte déjà la bonne authentification.

## Dossiers

1. Client — compte et connexion
2. Chauffeur — compte et véhicules
3. Catalogue et référentiels
4. Client — commandes
5. Chauffeur — courses
6. Chauffeur — portefeuille
7. Location — client
8. Location — chauffeur
9. Système — appelé par des services externes (webhook Jèko)
10. Administration — routes sans contrôle d'accès

## D'où viennent les exemples

Les exemples sont de vrais échanges, enregistrés pendant les tests automatisés sur une base de test locale avec des
données fictives. Les jetons sont masqués. 16 routes n'ont pas d'exemple de réponse, faute d'appel dans les tests :
surtout des routes d'administration, les anciennes estimations et le webhook Jèko.

La collection décrit la branche `develop`, location comprise, avec la route `PUT products/{id}/type-engins` retirée.
Les dossiers 7 et 8 décrivent en plus les locations longues (branche `feat/rental-long-term`) : paiement par périodes,
prolongation et arrêt, avec des exemples enregistrés sur cette branche.
Elle doit être régénérée quand des routes changent.

## Points d'attention

- Le dossier 10 regroupe des routes d'écriture sans contrôle d'accès, à fermer. Ne pas les appeler en production.
- Ne pas appeler le webhook Jèko en production.
- En production, les envois de code et les paiements sont réels.

Guides détaillés : `docs/INTEGRATION_MOBILE_PAIEMENT_JEKO.md`, `docs/INTEGRATION_MOBILE_LOCATION.md`, `docs/REVERB.md`.
