# SMS multi-services : plan de réalisation

**But :** envoyer chaque SMS par le service choisi pour le réseau du destinataire, avec repli sur le service par défaut.
**Conception :** `docs/superpowers/specs/2026-12-21-sms-multi-services-design.md`
**Exécution :** directement dans la session, tests d'abord. Aucun commit par Claude : l'utilisateur committe.

## Contraintes

- Un code OTP n'apparaît jamais en base (hors tables OTP), ni dans les logs.
- 10 s au plus par service. Aucun vrai SMS dans les tests : clés vidées dans `phpunit.xml`.
- `SendSms::dispatch($phoneNumber, $message)` garde sa signature.

## Cas à surveiller, chacun avec son test

1. Le service répond une erreur qui recopie le texte du SMS : l'erreur enregistrée est masquée.
2. Token Orange expiré avant l'heure : nouveau token, un seul nouvel essai.
3. Deux workers prennent la même ligne en attente : un seul SMS.
4. Worker arrêté pendant un envoi : la ligne passe à `failed` après 10 min, sans renvoi.
5. Numéro sans indicatif ou étranger : `07…` devient `+22507…`, l'étranger passe par le service par défaut.

## Tâches API (branche `feat/sms-multi-services`)

- [x] **1. Données** : migration `2026_12_21_000002_create_sms_tables.php`, modèles `SmsProvider`, `SmsRoute`, `SmsMessage`.
- [x] **2. Services** : `config/sms.php` ; `App\Sms\Contracts\SmsGateway` (`code(): string`, `isConfigured(): bool`,
  `send(string $phone, string $message): ?string` = identifiant chez le service) ; `App\Sms\Gateways\*` ;
  `App\Sms\Exceptions\SmsGatewayException`. Test `tests/Feature/Sms/SmsGatewaysTest.php`.
- [x] **3. Choix et repli** : `App\Sms\SmsNetwork::of(string $phone): ?string` ;
  `App\Sms\SmsSender::send(string $phone, string $message, string $kind): SmsMessage`, `deliver(SmsMessage $sms, string $message): void`,
  exception `SmsNotSent`. Test `tests/Feature/Sms/SmsSenderTest.php`.
- [x] **4. Branchements** : `SendSms`, OTP client et chauffeur (503), suppression de l'ancien code. Test `tests/Feature/Auth/OtpDeliveryTest.php`.
- [x] **5. File du dashboard** : job `ProcessSmsOutbox` (chaque minute) et `SendPendingSms`. Test `tests/Feature/Sms/SmsOutboxTest.php`.
- [x] **6. Docs** : `docs/SMS.md`, `.env.example`, suite complète.

## Tâches dashboard (nouvelle branche)

- [x] **7.** Modèles, page « Services SMS », historique, droits.
- [x] **8.** SMS des commerciaux par `SmsMessage::queue()`, suppression de `OrangeSMSService`, suite complète.
