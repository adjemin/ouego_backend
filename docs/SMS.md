# SMS

Chaque SMS part par le service choisi pour le réseau du destinataire : 07 Orange, 05 MTN, 01 Moov. Si ce service est
inactif, sans identifiants ou en échec, le service par défaut prend le relais. Un numéro étranger, fixe ou inconnu passe
directement par le service par défaut.

**Orange n'atteint que les numéros Orange** : ne pas l'affecter à MTN ou Moov.

## Réglages

Dashboard, page « Services SMS » (super-admins) : services actifs, service par défaut, service de chaque réseau. L'effet
est immédiat. Les clés restent dans les variables Railway des services **`api` et `worker`** :

| Service | Variables |
|---|---|
| Orange | `SMS_CLIENT_ID`, `SMS_SECRET`, `SENDER_PHONE_NUMBER`, `SENDER_NAME` |
| Twilio | `TWILIO_ACCOUNT_SID` (`AC…`), `TWILIO_API_KEY` (`SK…`) et `TWILIO_API_SECRET`, ou à défaut `TWILIO_AUTH_TOKEN`, `TWILIO_FROM` (numéro, nom ou Messaging Service `MG…`) |
| Djosend | `DJOSEND_API_KEY`, `DJOSEND_SENDER_NAME_ID` (facultatif) |

Le dashboard affiche les identifiants vus par le `worker`, mis à jour chaque minute. Si une clé manque seulement sur
`api`, les codes OTP passent au service par défaut alors que le dashboard affiche « présents ».

## Fonctionnement

- `App\Sms\SmsSender` choisit le service et enregistre l'envoi dans `sms_messages`. `sent` veut dire **accepté par le
  service**, pas reçu par le téléphone. Un essai dure 10 s au plus.
- **OTP** : envoi pendant la requête. Si aucun service n'accepte, l'API répond 503. Le code n'est jamais enregistré dans
  `sms_messages` ni dans les logs.
- **Alertes** : `SendSms::dispatch($numero, $texte)`, exécuté par le worker, sans nouvel essai.
- **SMS du dashboard** : il insère une ligne `pending` (`kind` = `dashboard`, `body` = texte). `ProcessSmsOutbox` l'envoie
  en une minute au plus et efface le texte.
- L'historique est supprimé après 90 jours.

## Ajouter un service

1. Créer une classe qui étend `App\Sms\Gateways\HttpSmsGateway`.
2. La déclarer dans `config/sms.php`.
3. Ajouter sa ligne dans `sms_providers` par une migration, puis son nom dans le dashboard (`SmsProvider::LABELS`).
