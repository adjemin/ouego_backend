# Collection Postman de l'API OUEGO

| Fichier | Contenu |
|---|---|
| `OUEGO_API.postman_collection.json` | Les 146 routes de l'API, en 10 dossiers, avec leur description et 271 exemples de réponse |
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
