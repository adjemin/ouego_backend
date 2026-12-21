# SMS multi-services : Orange, Twilio et Djosend

Statut : validé et réalisé. Date : 21 décembre 2026.

## Pourquoi

Tous les SMS partent par Orange, qui n'atteint pas les numéros MTN et Moov. Ces utilisateurs ne reçoivent ni
code de connexion, ni alerte de location. L'app affiche pourtant « OTP envoyé avec succès », car
`OrangeSMSService::sendSMS` avale ses erreurs.

## Vocabulaire

- **Service** : l'entreprise qui envoie le SMS (`orange`, `twilio`, `djosend`).
- **Réseau** : celui du destinataire (`orange`, `mtn`, `moov`), déduit du préfixe.

## Objectifs

1. Choisir un service par réseau et un service par défaut.
2. Activer ou désactiver un service depuis le dashboard, avec effet immédiat.
3. Dire la vérité à l'app quand un code n'a pas pu partir.
4. Garder une trace de chaque envoi, sans jamais écrire un code OTP.
5. Appliquer les mêmes règles aux SMS envoyés par le dashboard.

## Hors périmètre

- WhatsApp, email ou autre canal : rien n'est construit, mais ils pourront s'ajouter.
- Accusés de livraison (webhooks Djosend et Twilio). « Accepté » veut dire que le service a pris le SMS, pas que
  le téléphone l'a reçu.
- Portabilité : un numéro qui a changé de réseau garde le réseau de son préfixe.
- Saisie des clés dans le dashboard : elles restent dans les variables Railway.

## Approches

| Approche | Pour | Contre |
|---|---|---|
| **Tables dédiées et page dashboard (choisie)** | Vue d'ensemble, contrôles à la saisie, extensible | Une migration et une page |
| Lignes de `settings`, comme les paiements | Rapide | Texte à remplir à la main, sans vue d'ensemble |

## Choix du service

1. Le numéro est normalisé. `+225` puis `07` : Orange ; `05` : MTN ; `01` : Moov. Sinon, réseau inconnu.
2. Premier essai : le service affecté au réseau, s'il est actif et configuré.
3. Second essai : le service par défaut, s'il est actif, configuré et différent du premier.
4. Si tout échoue, l'envoi est marqué `failed` et une erreur est levée.

Réseau inconnu, numéro étranger ou réseau réglé sur « Par défaut » : on passe directement à l'étape 3.

Chaque appel a un délai maximal de 10 s, soit environ 20 s au pire. Si un service dépasse ce délai mais avait bien
accepté le SMS, le destinataire peut en recevoir deux ; pour un OTP, c'est le même code.

## Données (migration dans l'API)

**`sms_providers`** : `code` (unique), `is_active`, `is_default` (un seul, garanti par un index), `is_configured`,
`checked_at`. Lignes de départ : Orange actif et par défaut, Twilio et Djosend inactifs. Le comportement ne change donc
pas à la mise en ligne.

**`sms_routes`** : `network` (unique), `provider_code` (vide = par défaut). Trois lignes : `orange`, `mtn`, `moov`.

**`sms_messages`** : `kind` (`otp`, `notification`, `dashboard`), `phone`, `network`, `status` (`pending`, `sending`,
`sent`, `failed`), `provider_code`, `provider_message_id`, `attempts` (service, résultat, erreur, heure), `body`,
dates.

- `body` sert seulement aux SMS du dashboard en attente ; il est effacé après l'envoi. Il n'est jamais rempli pour un OTP.
- Les messages d'erreur sont nettoyés : ni texte du SMS, ni clé.
- Les lignes de plus de 90 jours sont supprimées.

## API

Même organisation que `app/Payments`, dans `app/Sms` :

- `Contracts/SmsGateway` : `code()`, `isConfigured()`, `send()`.
- `Gateways/OrangeGateway`, `TwilioGateway`, `DjosendGateway`, via le client HTTP de Laravel. Le token Orange est mis en cache.
- `SmsNetwork` : préfixe vers réseau.
- `SmsSender` : choix du service, essais et enregistrement.

**OTP client et chauffeur** : envoi dans la requête, comme aujourd'hui. Si tout échoue, réponse **503**,
« Impossible d'envoyer le code, veuillez réessayer ». Les numéros de test ne changent pas.

**Job `SendSms`** : même signature, il passe par `SmsSender`. Les appels de `RentalNotifier` et `Order` ne changent pas.
Un échec est enregistré sans relancer le job.

**Nettoyage** : suppression de l'ancien `OrangeSMSService`, de `TwilioUtils` et des méthodes MTN inutilisées, avec leurs
identifiants en clair.

### Variables Railway (services `api` et `worker`)

| Service | Variables |
|---|---|
| Orange | `SMS_CLIENT_ID`, `SMS_SECRET`, `SENDER_PHONE_NUMBER`, `SENDER_NAME` (inchangées) |
| Twilio | `TWILIO_ACCOUNT_SID`, `TWILIO_API_KEY` et `TWILIO_API_SECRET` (ou `TWILIO_AUTH_TOKEN`), `TWILIO_FROM` |
| Djosend | `DJOSEND_API_KEY`, `DJOSEND_SENDER_NAME_ID` (facultatif) |

## Dashboard

**Page « Services SMS »** (super-admins) : interrupteur par service, service par défaut, service de chaque réseau.

- Impossible d'activer un service sans identifiants.
- Impossible de désactiver le service par défaut : il faut d'abord en choisir un autre.
- Avertissement, sans blocage, si Orange est choisi pour MTN, Moov ou par défaut.

Le dashboard ne voit pas les variables de l'API. Une tâche exécutée chaque minute par le worker met donc à jour
`is_configured`.

**Page « Historique des SMS »** (super-admins, lecture seule) : filtres par statut, réseau et service.

**SMS des commerciaux** : le dashboard écrit une ligne `pending`, que l'API envoie en une minute au plus. Il n'a ainsi
plus besoin de clé SMS ; son `OrangeSMSService` est supprimé. Une ligne n'est prise qu'une fois, pour éviter les doublons.

## Tests

- API : préfixes, choix, repli, service inactif ou non configuré, échec total, OTP absent de la base et des logs,
  réponse 503, prise unique des lignes en attente, requêtes HTTP de chaque service (simulées).
- Dashboard : droits, contrôles de la page, ligne créée au crédit et au débit d'un commercial.
- Un vrai SMS par service et par réseau, avec l'accord du propriétaire du projet.

## Mise en ligne

1. Renouveler les identifiants exposés dans Git, puis renseigner les variables sur `api` et `worker`.
2. Déployer l'API avec sa migration, puis le dashboard.
3. Activer Djosend ou Twilio, le choisir par défaut et l'affecter à MTN et Moov.
4. Prévenir le développeur mobile de la réponse 503 (guide mobile à mettre à jour).

## Décisions prises par le rédacteur, à corriger si besoin

- Conservation de l'historique : 90 jours.
- SMS du dashboard : jusqu'à une minute de délai.
- Historique réservé aux super-admins, car il contient des numéros de téléphone.
