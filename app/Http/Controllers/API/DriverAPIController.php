<?php

namespace App\Http\Controllers\API;

use App\Http\Requests\API\CreateDriverAPIRequest;
use App\Http\Requests\API\UpdateDriverAPIRequest;
use App\Models\Driver;
use App\Models\Engin;
use App\Models\TypeEnginModel;
use App\Models\EnginPicture;
use App\Rentals\SafetyChecklist;
use App\Models\Invoice;
use App\Models\Transaction;
use App\Models\Payment;
use App\Payments\Exceptions\GatewayException;
use App\Payments\Exceptions\PaymentProviderUnavailable;
use App\Payments\Exceptions\PaymentRefused;
use App\Payments\PaymentService;
use App\Payments\PhoneNumber;
use App\Payments\WithdrawalService;
use App\Models\Zone;
use App\Models\DriverCarrier;
use App\Models\OrderInvitation;
use App\Repositories\DriverRepository;
use App\Repositories\EnginRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\AppBaseController;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use PHPOpenSourceSaver\JWTAuth\Exceptions\TokenExpiredException;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;
use Illuminate\Support\Facades\Validator;
use Carbon\Carbon;
use App\Models\DriverOtp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\SmsMessage;
use App\Sms\SmsSender;
use App\Models\Order;
use App\Models\Rental;
use App\Models\RentalPayout;
use App\Models\DriverDevice;


/**
 * Class DriverAPIController
 */
class DriverAPIController extends AppBaseController
{
    private DriverRepository $driverRepository;

    private EnginRepository $enginRepository;

    private SmsSender $smsSender;

    public function __construct(DriverRepository $driverRepo, EnginRepository $enginRepo, SmsSender $smsSender)
    {
        $this->driverRepository = $driverRepo;
        $this->enginRepository = $enginRepo;
        $this->smsSender = $smsSender;
    }

    /**
     * Display a listing of the Drivers.
     * GET|HEAD /drivers
     */
    public function index(Request $request): JsonResponse
    {
        $drivers = $this->driverRepository->all(
            $request->except(['skip', 'limit']),
            $request->get('skip'),
            $request->get('limit')
        );

        return $this->sendResponse($drivers->toArray(), 'Chauffeurs récupérés avec succès');
    }

    /**
     * Store a newly created Driver in storage.
     * POST /drivers
     */
    public function store(CreateDriverAPIRequest $request): JsonResponse
    {
        $input = $request->all();

        $driver = $this->driverRepository->create($input);

        return $this->sendResponse($driver->toArray(), 'Chauffeur enregistré avec succès');
    }

    /**
     * Display the specified Driver.
     * GET|HEAD /drivers/{id}
     */
    public function show($id): JsonResponse
    {
        /** @var Driver $driver */
        $driver = $this->driverRepository->find($id);

        if (empty($driver)) {
            return $this->sendError('Chauffeur introuvable');
        }

        return $this->sendResponse($driver->toArray(), 'Chauffeur récupéré avec succès');
    }

    /**
     * Update the specified Driver in storage.
     * PUT/PATCH /drivers/edit_profil
     */
    public function update(UpdateDriverAPIRequest $request): JsonResponse
    {

        $driver = auth('api-drivers')->user();
        $id = $driver->id;

        $input = $request->all();

        /** @var Driver $driver */
        $driver = $this->driverRepository->find($id);

        if (empty($driver)) {
            return $this->sendError('Chauffeur introuvable');
        }

        if(!empty($request->input("photo_url"))){
            $driver->photo_url = $request->input("photo_url");
            $driver->update();
            unset($input['photo_url']);
        }

        if(!empty($request->input("services"))){
            $driver->services = $request->input("services");
            $driver->update();
            unset($input['services']);
        }

        if(!empty($request->input("driver_license_docs"))){
            $driver->driver_license_docs = $request->input("driver_license_docs");
            $driver->update();
            unset($input['driver_license_docs']);
        }

        if(array_key_exists('last_name', $input) && array_key_exists('first_name', $input)){

            $input['last_name'] = ucfirst(strtolower($input['last_name']));
            $input['first_name'] = ucfirst(strtolower($input['first_name']));
            $input['name'] = $input['first_name']." ".$input['last_name'];
        }


        $driver = $this->driverRepository->update($input, $id);

        $token = JWTAuth::fromUser($driver);

        return $this->sendResponse([
            'token' => $token,
            'token_type' => 'bearer',
            'expires_in' => JWTAuth::factory()->getTTL(),
            'server_time'=> now(),
            'user' => $driver
        ], 'Chauffeur enregistré avec succès');
    }

    /**
     * Remove the specified Driver from storage.
     * DELETE /drivers/{id}
     *
     * @throws \Exception
     */
    public function destroy($id): JsonResponse
    {
        /** @var Driver $driver */
        $driver = $this->driverRepository->find($id);

        if (empty($driver)) {
            return $this->sendError('Chauffeur introuvable');
        }

        $driver->delete();

        return $this->sendSuccess('Chauffeur supprimé avec succès');
    }

    public function register(Request $request){

        if ($request->isJson()) {
            $input = $request->json()->all();
        } else {
            $input = $request->all();
        }

        if (!array_key_exists('last_name', $input)) {
            return $this->sendError('Le champ last_name est obligatoire');
        }

        if (!array_key_exists('first_name', $input)) {
            return $this->sendError('Le champ first_name est obligatoire');
        }

        if (!array_key_exists('dialing_code', $input)) {
            return $this->sendError('Le champ dialing_code est obligatoire');
        }

        if(!array_key_exists('phone_number', $input)) {
            return $this->sendError('Le champ phone_number est obligatoire');
        }

        $input['phone'] = $input['dialing_code'].''.$input['phone_number'];

        $driver = Driver::where('phone', '=', $input['phone'])->first();
        if ($driver != null) {
            return $this->sendError('Numéro de téléphone déjà utilisé', 400);
        }
        $input['last_name'] = ucfirst(strtolower($input['last_name']));
        $input['first_name'] = ucfirst(strtolower($input['first_name']));
        $input['name'] = $input['first_name']." ".$input['last_name'];

        $driverDeleted = Driver::withTrashed()->where(['phone' => $input['phone']])->first();
        if ($driverDeleted == null) {
            $input['rate'] = 5;

            $driver = Driver::create($input);

        } else {
            $driverDeleted->restore();
            $driver = $driverDeleted;
            $driver->update($input);
            $driver->save();
        }

        // Enregistrer device token
        if (array_key_exists('firebase_id', $request->all()) && !empty($request->firebase_id)) {
            $customerDevice = DriverDevice::where(['firebase_id' => $request->firebase_id])->first();

            if(empty($customerDevice)){
                DriverDevice::create([
                    'driver_id' => $driver->id,
                    'firebase_id' => $request->firebase_id
                ]);
            }else{
                $customerDevice->update([
                    'driver_id' => $driver->id,
                    'firebase_id' => $request->firebase_id
                ]);
            }
        }

        $token = JWTAuth::fromUser($driver);


        return $this->sendResponse([
            'token' => $token,
            'token_type' => 'bearer',
            'expires_in' => JWTAuth::factory()->getTTL(),
            'server_time'=> now(),
            'user' => $driver
        ], 'Chauffeur enregistré avec succès');

    }

    public function login(Request $request){
        if ($request->isJson()) {
            $input = $request->json()->all();
        } else {
            $input = $request->all();
        }

        if (!array_key_exists('dialing_code', $input)) {
            return $this->sendError('Le champ dialing_code est obligatoire');
        }

        if(!array_key_exists('phone_number', $input)) {
            return $this->sendError('Le champ phone_number est obligatoire');
        }

        $input['phone'] = $input['dialing_code'].''.$input['phone_number'];

        $driver = Driver::where('phone', '=', $input['phone'])->first();
        if ($driver == null) {
            return $this->sendError('Compte introuvable', 401);
        }

        // Vérifier si le compte est bloquer
        if($driver->is_blocked){
            return response()->json([
                'code' => 403,
                'status' => 'UNAUTHORIZED',
                'success' => false,
                'message' => 'Votre compte a été bloqué, veuillez contacter le support'
            ],403);
        }

        // Enregistrer device token
        if (array_key_exists('firebase_id', $request->all()) && !empty($request->firebase_id)) {
            $customerDevice = DriverDevice::where(['firebase_id' => $request->firebase_id])->first();

            if(empty($customerDevice)){
                DriverDevice::create([
                    'driver_id' => $driver->id,
                    'firebase_id' => $request->firebase_id
                ]);
            }else{
                $customerDevice->update([
                    'driver_id' => $driver->id,
                    'firebase_id' => $request->firebase_id
                ]);
            }
        }


        $token = JWTAuth::fromUser($driver);


        return $this->sendResponse([
            'token' => $token,
            'token_type' => 'bearer',
            'expires_in' => JWTAuth::factory()->getTTL(),
            'server_time'=> now(),
            'user' => $driver
        ], 'Chauffeur enregistré avec succès');
    }

    public function logout(Request $request){

        auth('api-drivers')->logout();

        return response()->json([
            'success' => true,
            'message' => 'Déconnexion réussie',
        ]);

    }


    /**
     * Suppression du compte par le chauffeur connecté.
     * DELETE /drivers/account
     *
     * Soft delete : une nouvelle inscription avec le même numéro restaure le compte (voir register()).
     */
    public function deleteAccount(Request $request): JsonResponse
    {
        /** @var Driver $driver */
        $driver = auth('api-drivers')->user();

        if (Order::where('driver_id', $driver->id)->inProgress()->exists()) {
            return $this->sendError('Vous avez une commande en cours, vous ne pouvez pas supprimer votre compte', 400);
        }

        if (Rental::where('driver_id', $driver->id)->whereIn('status', Rental::IN_PROGRESS)->exists()) {
            return $this->sendError('Vous avez une location en cours, vous ne pouvez pas supprimer votre compte', 400);
        }

        if (RentalPayout::where('driver_id', $driver->id)->whereIn('status', [RentalPayout::PENDING, RentalPayout::HELD])->exists()) {
            return $this->sendError('Vous avez un versement en attente, vous ne pouvez pas supprimer votre compte', 400);
        }

        if ((float) $driver->current_balance != 0) {
            return $this->sendError('Votre solde doit être à zéro pour supprimer votre compte, veuillez contacter le support', 400);
        }

        DB::transaction(function () use ($driver) {
            // Libère les commandes en attente de sa réponse pour que la recherche passe à d'autres chauffeurs
            OrderInvitation::where('driver_id', $driver->id)
                ->where('is_waiting_acceptation', true)
                ->update(['is_waiting_acceptation' => false, 'rejection_time' => now()]);

            DriverDevice::where('driver_id', $driver->id)->delete();

            $driver->is_available = false;
            $driver->save();
            $driver->delete();
        });

        auth('api-drivers')->logout();

        return $this->sendSuccess('Compte supprimé avec succès');
    }

    public function refresh()
    {
        try {

            $token = auth('api-drivers')->refresh();

            return $this->sendResponse([
                'token' => $token,
                'token_type' => 'bearer',
                'expires_in' => JWTAuth::factory()->getTTL(),
                'server_time'=> now(),
                'user' => auth('api-drivers')->user()
            ], 'Jeton actualisé avec succès');

        } catch (TokenExpiredException $e) {
            return response()->json([
                'code' => 401,
                'success' => false,
                'message' => 'Le jeton a expiré et ne peut plus être actualisé',
                'status' => 'UNAUTHORIZED',
            ], 401);
        } catch (JWTException $e) {
            return response()->json([
                'code' => 401,
                'success' => false,
                'message' => "Impossible d'actualiser le jeton",
                'status' => 'UNAUTHORIZED',
            ], 401);
        }
    }

    public function getProfil(Request $request){

        $driver = auth('api-drivers')->user();

        $token = JWTAuth::fromUser($driver);

        return $this->sendResponse([
            'token' => $token,
            'token_type' => 'bearer',
            'expires_in' => JWTAuth::factory()->getTTL(),
            'server_time'=> now(),
            'user' => $driver
        ], 'Chauffeur récupéré avec succès');


    }

    public function createCar(Request $request){

        $driver = auth('api-drivers')->user();

        if ($request->isJson()) {
            $input = $request->json()->all();
        } else {
            $input = $request->all();
        }

        $typeEnginModel = null;
        if (!empty($input['type_engin_model_slug'] ?? null)) {
            $typeEnginModel = TypeEnginModel::where('slug', $input['type_engin_model_slug'])->first();
            if ($typeEnginModel === null) {
                return $this->sendError("Modèle d'engin introuvable", 400);
            }
        }

        if ($error = $this->prepareRegistration($input)) {
            return $this->sendError($error, 400);
        }

        $car = Engin::create([
            "car_docs" => $request->input("car_docs"),
            "driver_id" => $driver->id,
            "immatriculation" => $input['immatriculation'] ?? null,
            "numero_carte_grise" => $input['numero_carte_grise'] ?? null,
            "brand" => $input['brand'] ?? null,
            "date_mise_en_production" => $input['date_mise_en_production'] ?? null,
            "type_engin_model_slug" => $typeEnginModel?->slug,
            "type_engin" => $typeEnginModel?->type_engin_slug,
            "safety_checklist" => $input['safety_checklist'] ?? null,
        ]);

        $pictures = $request->input("pictures");
        if(!is_array($pictures)){
            $pictures = (array)$pictures;
        }

        if(!empty($pictures)){
            foreach($pictures as $picture){
                EnginPicture::create([
                    "engin_id" => $car->id,
                    "url" => $picture
                ]);
            }
        }

        $driver = auth('api-drivers')->user();

        $token = JWTAuth::fromUser($driver);

        return $this->sendResponse([
            'token' => $token,
            'token_type' => 'bearer',
            'expires_in' => JWTAuth::factory()->getTTL(),
            'server_time'=> now(),
            'user' => $driver
        ], 'Chauffeur récupéré avec succès');


    }

    public function updateCar($id, Request $request){

        if ($request->isJson()) {
            $input = $request->json()->all();
        } else {
            $input = $request->all();
        }

        $driver = auth('api-drivers')->user();

        // Un chauffeur ne peut modifier que ses propres camions
        /** @var Engin $engin */
        $engin = Engin::where('id', $id)->where('driver_id', (string) $driver->id)->first();

        if (empty($engin)) {
            return $this->sendError('Engin introuvable');
        }

        // Le propriétaire du camion ne se change pas par cette route
        unset($input['driver_id']);

        if (array_key_exists('type_engin_model_slug', $input)) {
            if (empty($input['type_engin_model_slug'])) {
                $input['type_engin_model_slug'] = null;
            } else {
                $typeEnginModel = TypeEnginModel::where('slug', $input['type_engin_model_slug'])->first();
                if ($typeEnginModel === null) {
                    return $this->sendError("Modèle d'engin introuvable", 400);
                }

                // Le type du camion découle de son modèle
                $input['type_engin'] = $typeEnginModel->type_engin_slug;
            }
        }

        if ($error = $this->prepareRegistration($input, $engin->id)) {
            return $this->sendError($error, 400);
        }

        $engin->fill($input)->save();

        $token = JWTAuth::fromUser($driver);

        return $this->sendResponse([
            'token' => $token,
            'token_type' => 'bearer',
            'expires_in' => JWTAuth::factory()->getTTL(),
            'server_time'=> now(),
            'user' => $driver
        ], 'Chauffeur récupéré avec succès');
    }

    /** Champs texte de la carte grise, avec le nom montré au chauffeur. */
    private const CAR_TEXTS = [
        'immatriculation' => 'Immatriculation',
        'numero_carte_grise' => 'Numéro de carte grise',
        'brand' => 'Marque',
        'serie' => 'Numéro de série',
        'type_engin' => "Type d'engin",
        'carrosserie' => 'Carrosserie',
        'color' => 'Couleur',
        'nombre_essieux' => "Nombre d'essieux",
        'nombre_roues' => 'Nombre de roues',
        'oil' => 'Carburant',
        'ability_tonne' => 'Capacité',
        'ptac_tonne' => 'PTAC',
        'poids_vide' => 'Poids à vide',
        'charge_utile' => 'Charge utile',
        'puissance_fiscale' => 'Puissance fiscale',
        'cylindree' => 'Cylindrée',
        'nom_proprietaire' => 'Nom du propriétaire',
    ];

    private const CAR_DATES = [
        'date_mise_en_production' => 'Date de mise en circulation invalide',
        'date_edition' => "Date d'édition invalide",
    ];

    /**
     * Vérifie les textes, l'immatriculation (unique, y compris parmi les camions supprimés), les dates et la checklist de
     * sécurité, s'ils sont envoyés. Les dates sont converties. Renvoie le message d'erreur, ou null si tout est valide.
     */
    private function prepareRegistration(array &$input, ?int $exceptId = null): ?string
    {
        foreach (self::CAR_TEXTS as $field => $label) {
            $value = $input[$field] ?? null;
            if ($value !== null && ! is_scalar($value)) {
                return "{$label} : valeur invalide";
            }
            if (mb_strlen((string) $value) > 255) {
                return "{$label} : 255 caractères au maximum";
            }
        }

        if (!empty($input['immatriculation'])
            && Engin::withTrashed()->where('immatriculation', $input['immatriculation'])
                ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))->exists()) {
            return 'Cette immatriculation est déjà enregistrée';
        }

        foreach (self::CAR_DATES as $field => $message) {
            if (empty($input[$field])) {
                continue;
            }
            $date = $this->carDate($input[$field]);
            if ($date === null) {
                return $message;
            }
            $input[$field] = $date;
        }

        if ($error = SafetyChecklist::error($input)) {
            return $error;
        }
        if (isset($input['safety_checklist'])) {
            $input['safety_checklist'] = SafetyChecklist::normalize($input['safety_checklist']);
        }

        return null;
    }

    /** « 2020 » devient le 1er janvier et « 29/09/2020 » devient « 2020-09-29 ». Null si la date est invalide ou future. */
    private function carDate(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $date = trim((string) $value);
        if (preg_match('/^\d{4}$/', $date)) {
            $date = "{$date}-01-01";
        } elseif (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $date, $m)) {
            $date = sprintf('%s-%02d-%02d', $m[3], $m[2], $m[1]);
        }

        return Validator::make(['date' => $date], ['date' => 'date|after:1950-01-01|before_or_equal:today'])->fails() ? null : $date;
    }

    public function updateAvailability($id, Request $request){

        $input = $request->all();

        /** @var Driver $driver */
        $driver = auth('api-drivers')->user();

        // Un chauffeur ne met à jour que sa propre disponibilité et sa position (utilisées pour l'attribution des commandes).
        // L'{id} est conservé dans l'URL pour la compatibilité avec l'app ; un autre identifiant répond comme un chauffeur inexistant.
        if ((string) $id !== (string) $driver->id) {
            return $this->sendError('Chauffeur introuvable');
        }

        if(!array_key_exists('latitude', $input)){
            return $this->sendError('Le champ latitude est obligatoire', 400);
        }

        if(!array_key_exists('longitude', $input)){
            return $this->sendError('Le champ longitude est obligatoire', 400);
        }

        $input_driver = [
            'driver_id' => $driver->id,
            'is_available' => array_key_exists('is_available', $input)?$input['is_available']:true,
            'last_location_latitude' => $input['latitude'],
            'last_location_longitude' => $input['longitude'],
        ];

        $driver = $this->driverRepository->update($input_driver, $driver->id);

        $driver->last_location  = [$driver->last_location_latitude, $driver->last_location_longitude];
        $driver->save();


        return $this->sendResponse([
            'user' => $driver
        ], 'Chauffeur récupéré avec succès');
    }

    public function sendOTP(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'phone' => 'required|string',
            ]);

            if ($validator->fails()) {
                return $this->sendError(json_encode($validator->errors()),422);
            }

            // Vérifier si le numéro de téléphone est déjà enregistré
            $driver = Driver::where('phone', $request->phone)->first();
            if ($driver && $driver->is_blocked) {
                return $this->sendError('Votre compte a été bloqué, veuillez contacter le support', 403);
            }

            // Compte de test : OTP fixe, pas d'envoi de SMS
            $isTestPhone = in_array($request->phone, config('otp.test_phones'), true);

            // Générer un OTP à 6 chiffres
            $otp = $isTestPhone
                ? config('otp.test_code')
                : str_pad(rand(0, 999999), 6, '0', STR_PAD_LEFT);

            // Créer ou mettre à jour l'entrée DriverOtp
            $customerOTP = DriverOtp::updateOrCreate(
                ['phone' => $request->phone],
                [
                    'otp' => $otp,
                    'otp_expires_at' => Carbon::now()->addMinutes(5),
                    'is_test_mode' => $isTestPhone
                ]
            );

            if (!$isTestPhone) {
                try {
                    $this->smsSender->send('+'.$request->phone, "Votre code OTP est: {$otp}", SmsMessage::KIND_OTP);
                } catch (\Throwable $e) {
                    // Pas le message de l'erreur : il pourrait contenir le code
                    Log::error('OTP non envoyé', ['erreur' => $e::class]);

                    return $this->sendError("Impossible d'envoyer le code, veuillez réessayer", 503);
                }
            }
            
            return $this->sendResponse($customerOTP, 'OTP envoyé avec succès');
        } catch (\Throwable $th) {
            return $this->sendError($th->getMessage(),500);
        }
    }

    public function verifyOTP(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|string|exists:driver_otps,phone',
            'otp' => 'required|string',
        ]);

        if ($validator->fails()) {
            return $this->sendError(json_encode($validator->errors()),422);
        }

        $customerOTP = DriverOtp::where('phone', $request->phone)->first();

        if (!$customerOTP || $customerOTP->otp !== $request->otp || Carbon::now()->gt($customerOTP->otp_expires_at)) {
            return $this->sendError('OTP invalide ou expiré',400);
        }

        // Réinitialiser l'OTP
        $customerOTP->forceDelete();

        // Récupérer l'utilisateur et générer le token JWT
        $customer = Driver::where('phone', $request->phone)->first();
        if($customer == null){

            return $this->sendError('Aucun compte retrouvé pour ce numéro de téléphone',404);

        }else{

            // Vérifier si le compte est bloquer
            if($customer->is_blocked){
                return response()->json([
                    'code' => 403,
                    'status' => 'UNAUTHORIZED',
                    'success' => false,
                    'message' => 'Votre compte a été bloqué, veuillez contacter le support'
                ],403);
            }

            // Enregistrer device token
            if (array_key_exists('firebase_id', $request->all()) && !empty($request->firebase_id)) {
                $customerDevice = DriverDevice::where(['firebase_id' => $request->firebase_id])->first();

                if(empty($customerDevice)){
                    DriverDevice::create([
                        'driver_id' => $customer->id,
                        'firebase_id' => $request->firebase_id
                    ]);
                }else{
                    $customerDevice->update([
                        'driver_id' => $customer->id,
                        'firebase_id' => $request->firebase_id
                    ]);
                }
            }


            $token = JWTAuth::fromUser($customer);

            

            return $this->sendResponse([
                'token' => $token,
                'token_type' => 'bearer',
                'expires_in' => JWTAuth::factory()->getTTL(),
                'server_time'=> now(),
                'user' => $customer
            ], 'Chauffeur récupéré avec succès');
        }

    }

    public function depositBalance(Request $request){

        // Le portefeuille est toujours celui du chauffeur connecté : un driver_id envoyé par l'app est ignoré
        $validator = Validator::make($request->all(), [
            'amount' => 'required|numeric|min:100',
            'payment_method' => 'required|string',
        ]);

        if ($validator->fails()) {
            return $this->sendError('Données invalides', 422);
        }

        $amount = intval($request->input('amount'));

        /** @var Driver $driver */
        $driver = auth('api-drivers')->user();

        DB::beginTransaction();

        try {
            $transaction = Transaction::create([
                'user_id' => $driver->id,
                'status' => Transaction::CREATED,
                'type' => Transaction::TYPE_DEPOSIT,
                'user_source' => $driver->getTable(),
                'currency_code' => 'XOF',
                'amount' => $amount,
                'is_in' => true
            ]);

            $invoice = Invoice::create([
                'order_id' => $transaction->id,
                'customer_id' => $driver->id,
                'order_source' => $transaction->getTable(),
                'reference' => Invoice::generateID("WALLET", $transaction->id, $driver->id),
                'subtotal' => $amount,
                'tax' => 0,
                'fees_delivery' => 0,
                'total' => $amount,
                'status' => Invoice::UNPAID,
                'is_paid_by_customer' => false,
                'currency_code' => 'XOF',
                'driver_due' => 0,
                'service_due' => 0
            ]);

            $payment = app(PaymentService::class)->start($invoice, $driver->id, (string) $request->input('payment_method'), $driver->getTable());

            DB::commit();

            return $this->sendResponse($payment->toArray(), 'Paiement créé avec succès');
        } catch (GatewayException $e) {
            // Le paiement et la recharge sont conservés en échec pour la traçabilité
            DB::commit();

            return $this->paymentErrorResponse($e);
        } catch (PaymentProviderUnavailable|PaymentRefused $e) {
            DB::rollBack();

            return $this->paymentErrorResponse($e);
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }


    public function withdrawBalance(Request $request)
    {
        // Le portefeuille est toujours celui du chauffeur connecté : un driver_id envoyé par l'app est ignoré
        if (! $request->filled('payment_method') || ! $request->filled('phone')) {
            return $this->sendError("Veuillez mettre à jour l'application pour effectuer un retrait", 422);
        }

        $validator = Validator::make($request->all(), [
            'amount' => 'required|numeric|min:100',
            'payment_method' => 'required|string',
            'phone' => 'required|string',
        ]);

        if ($validator->fails()) {
            return $this->sendError('Données invalides', 422);
        }

        if (PhoneNumber::normalizeCi((string) $request->input('phone')) === null) {
            return $this->sendError('Numéro de téléphone invalide', 422);
        }

        /** @var Driver $driver */
        $driver = auth('api-drivers')->user();

        try {
            $withdrawal = app(WithdrawalService::class)->request(
                $driver,
                intval($request->input('amount')),
                (string) $request->input('payment_method'),
                (string) $request->input('phone')
            );
        } catch (PaymentProviderUnavailable|PaymentRefused $e) {
            return $this->paymentErrorResponse($e);
        }

        return $this->sendResponse($withdrawal->toArray(), 'Demande de retrait enregistrée');
    }

    public function getDailyEarnings(Request $request): JsonResponse
    {
        try {
            $driver = auth('api-drivers')->user();

            if (!$driver) {
                return $this->sendError('Chauffeur non authentifié', 401);
            }

            $today = Carbon::now();

            

            $dailyEarnings = DB::table('orders')
                ->join('invoices', function($join) {
                    $join->on('orders.id', '=', 'invoices.order_id');
                })
                ->where('orders.driver_id', $driver->id)
                ->whereIn('orders.status', [Order::DELIVERED, Order::DELIVERED_FINISH])
                ->where('invoices.driver_due', '>', 0)
                ->whereDate('orders.created_at', $today->toDateString())
                ->sum('invoices.driver_due');

            

            return $this->sendResponse([
                'daily_earnings' => floatval($dailyEarnings ?? 0),
                'date' => $today->format('Y-m-d'),
                'driver_id' => $driver->id
            ], 'Gains du jour récupérés avec succès');

        } catch (\Exception $e) {
            return $this->sendError('Une erreur est survenue => '.$e->getMessage(), 500);
        }
    }

    public function updateZoneBase(Request $request): JsonResponse
    {
        try {
            $validator = Validator::make($request->all(), [
                'zone_base_id' => 'required|exists:zones,id'
            ]);

            if ($validator->fails()) {
                return $this->sendError('Données invalides', 422);
            }

            $driver = auth('api-drivers')->user();
            
            if (!$driver) {
                return $this->sendError('Chauffeur non authentifié', 401);
            }

            $zoneId = $request->zone_base_id;
            $zone = Zone::with('carriers')->findOrFail($zoneId);

            DB::beginTransaction();

            $driver->zone_base_id = $zoneId;
            $driver->save();

            DriverCarrier::where('driver_id', $driver->id)->delete();

            $carriersInZone = $zone->carriers;
            
            foreach ($carriersInZone as $carrier) {
                DriverCarrier::create([
                    'driver_id' => $driver->id,
                    'carrier_id' => $carrier->id
                ]);
            }

            DB::commit();

            return $this->sendResponse([
                'driver' => $driver->fresh()->load('zoneBase'),
                'assigned_carriers' => $carriersInZone,
                'zone' => $zone
            ], 'Zone de base mise à jour avec succès. Carrières assignées automatiquement.');

        } catch (\Exception $e) {
            DB::rollBack();
            return $this->sendError('Une erreur est survenue => '.$e->getMessage(), 500);
        }
    }

    public function getPendingOrderInvitations(): JsonResponse
    {
        try {
            $driver = auth('api-drivers')->user();
            
            if (!$driver) {
                return $this->sendError('Chauffeur non authentifié', 401);
            }

            $pendingInvitations = OrderInvitation::where('driver_id', $driver->id)
                ->where('is_waiting_acceptation', true)
                ->with(['order' => function($query) {
                    $query->with(['customer', 'orderItems']);
                }])
                ->orderBy('created_at', 'desc')
                ->get();

            $formattedInvitations = $pendingInvitations->map(function($invitation) {
                return [
                    'id' => $invitation->id,
                    'order_id' => $invitation->order_id,
                    'status' => $invitation->status,
                    'is_waiting_acceptation' => $invitation->is_waiting_acceptation,
                    'latitude' => $invitation->latitude,
                    'longitude' => $invitation->longitude,
                    'attempt_number' => $invitation->attempt_number,
                    'created_at' => $invitation->created_at,
                    'order' => $invitation->order ? [
                        'id' => $invitation->order->id,
                        'pickup_address' => $invitation->order->pickup_address,
                        'delivery_address' => $invitation->order->delivery_address,
                        'pickup_latitude' => $invitation->order->pickup_latitude,
                        'pickup_longitude' => $invitation->order->pickup_longitude,
                        'delivery_latitude' => $invitation->order->delivery_latitude,
                        'delivery_longitude' => $invitation->order->delivery_longitude,
                        'status' => $invitation->order->status,
                        'customer' => $invitation->order->customer ? [
                            'id' => $invitation->order->customer->id,
                            'name' => $invitation->order->customer->name,
                            'phone' => $invitation->order->customer->phone
                        ] : null,
                        'order_items' => $invitation->order->orderItems ? $invitation->order->orderItems->map(function($item) {
                            return [
                                'id' => $item->id,
                                'quantity' => $item->quantity,
                                'service_slug' => $item->service_slug,
                                'meta_data' => $item->meta_data,
                            ];
                        }) : []
                    ] : null
                ];
            });

            return $this->sendResponse([
                'pending_invitations' => $formattedInvitations,
                'count' => $formattedInvitations->count()
            ], 'Demandes de course en attente récupérées avec succès');

        } catch (\Exception $e) {
            return $this->sendError('Une erreur est survenue => '.$e->getMessage(), 500);
        }
    }
}
