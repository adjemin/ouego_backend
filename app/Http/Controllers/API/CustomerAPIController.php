<?php

namespace App\Http\Controllers\API;

use App\Http\Requests\API\CreateCustomerAPIRequest;
use App\Http\Requests\API\UpdateCustomerAPIRequest;
use App\Models\Customer;
use App\Repositories\CustomerRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\AppBaseController;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use Illuminate\Support\Facades\Validator;
use App\Services\OrangeSMSService;
use App\Models\CustomerOTP;
use App\Models\CustomerProfile;
use App\Models\Commercial;
use Carbon\Carbon;
use MtnSmsCloud\MTNSMSApi;
use App\Models\CustomerDevice;
use App\Models\Order;
use App\Models\Rental;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Class CustomerAPIController
 */
class CustomerAPIController extends AppBaseController
{
    private CustomerRepository $customerRepository;
    private OrangeSMSService $orangeSMSService;

    public function __construct(CustomerRepository $customerRepo, OrangeSMSService $orangeSMSService)
    {
        $this->customerRepository = $customerRepo;
        $this->orangeSMSService = $orangeSMSService;
    }

    /**
     * Display a listing of the Customers.
     * GET|HEAD /customers
     */
    public function index(Request $request): JsonResponse
    {
        $customers = $this->customerRepository->all(
            $request->except(['skip', 'limit']),
            $request->get('skip'),
            $request->get('limit')
        );

        return $this->sendResponse($customers->toArray(), 'Clients récupérés avec succès');
    }

    /**
     * Store a newly created Customer in storage.
     * POST /customers
     */
    public function store(CreateCustomerAPIRequest $request): JsonResponse
    {
        $input = $request->all();

        $customer = $this->customerRepository->create($input);

        return $this->sendResponse($customer->toArray(), 'Client enregistré avec succès');
    }

    /**
     * Display the specified Customer.
     * GET|HEAD /customers/{id}
     */
    public function show($id): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $this->customerRepository->find($id);

        if (empty($customer)) {
            return $this->sendError('Client introuvable');
        }

        return $this->sendResponse($customer->toArray(), 'Client récupéré avec succès');
    }

    /**
     * Update the specified Customer in storage.
     * PUT/PATCH /customers/edit_profil
     */
    public function update(UpdateCustomerAPIRequest $request): JsonResponse
    {

        $customer = auth('api-customers')->user();

        $input = $request->all();

        if(array_key_exists('last_name', $input) && array_key_exists('first_name', $input)){
            $input['last_name'] = ucfirst(strtolower($input['last_name']));
            $input['first_name'] = ucfirst(strtolower($input['first_name']));
            $input['name'] = $input['first_name']." ".$input['last_name'];
        }



        if (empty($customer)) {
            return $this->sendError('Client introuvable');
        }

        // Empêcher la modification du code_commercial s'il existe déjà
        if (array_key_exists('code_commercial', $input)) {
            if (!empty($customer->code_commercial)) {
                return $this->sendError('Le code commercial ne peut pas être modifié', 400);
            }
            // Vérifier que le code_commercial existe dans la table commercials
            if (!empty($input['code_commercial'])) {
                $commercial = Commercial::where('code', $input['code_commercial'])->first();
                if ($commercial == null) {
                    return $this->sendError('Code commercial invalide', 400);
                }
            }
        }

        $customer = $this->customerRepository->update($input, $customer->id);

        // Charger la relation profile
        $customer->load('profile');

        $token = JWTAuth::fromUser($customer);

        return $this->sendResponse([
            'token' => $token,
            'token_type' => 'bearer',
            'expires_in' => JWTAuth::factory()->getTTL(),
            'server_time'=> now(),
            'user' => $customer
        ], 'Client mis à jour avec succès');
    }

    /**
     * Remove the specified Customer from storage.
     * DELETE /customers/{id}
     *
     * @throws \Exception
     */
    public function destroy($id): JsonResponse
    {
        /** @var Customer $customer */
        $customer = $this->customerRepository->find($id);

        if (empty($customer)) {
            return $this->sendError('Client introuvable');
        }

        $customer->delete();

        return $this->sendSuccess('Client supprimé avec succès');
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

        // profile_id est facultatif : vide ou absent => aucun profil
        if (empty($input['profile_id'])) {
            unset($input['profile_id']);
        } else {
            $profile = CustomerProfile::find($input['profile_id']);
            if ($profile == null) {
                return $this->sendError('Profil introuvable', 404);
            }
        }

        // Vérifier que le code_commercial existe dans la table commercials
        if (array_key_exists('code_commercial', $input) && !empty($input['code_commercial'])) {
            $commercial = Commercial::where('code', $input['code_commercial'])->first();
            if ($commercial == null) {
                return $this->sendError('Code commercial invalide', 400);
            }
        }

        $input['phone'] = $input['dialing_code'].''.$input['phone_number'];

        $customer = Customer::where('phone', '=', $input['phone'])->first();
        if ($customer != null) {
            return $this->sendError('Numéro de téléphone déjà utilisé', 400);
        }

        $customerDeleted = Customer::withTrashed()->where(['phone' => $input['phone']])->first();
        if ($customerDeleted == null) {
            $input['last_name'] = ucfirst(strtolower($input['last_name']));
            $input['first_name'] = ucfirst(strtolower($input['first_name']));
            $input['name'] = $input['first_name']." ".$input['last_name'];

            $customer = Customer::create($input);

        } else {
            $customerDeleted->restore();
            if (array_key_exists('profile_id', $input)) {
                $customerDeleted->update(['profile_id' => $input['profile_id']]);
            }
            $customer = $customerDeleted;
        }

        // Enregistrer device token
        if (array_key_exists('firebase_id', $input) && !empty($input['firebase_id'])) {
            $customerDevices = CustomerDevice::where(['firebase_id' => $input['firebase_id']])->first();

            if(empty($customerDevices)){
                CustomerDevice::create([
                    'customer_id' => $customer->id,
                    'firebase_id' => $input['firebase_id']
                ]);
            }else{
                $customerDevices->update([
                    'customer_id' => $customer->id,
                    'firebase_id' => $input['firebase_id']
                ]);
            }
        }

        // Charger la relation profile
        $customer->load('profile');

        $token = JWTAuth::fromUser($customer);


        return $this->sendResponse([
            'token' => $token,
            'token_type' => 'bearer',
            'expires_in' => JWTAuth::factory()->getTTL(),
            'server_time'=> now(),
            'user' => $customer
        ], 'Client enregistré avec succès');

    }

    public function login(Request $request){
        if ($request->isJson()) {
            $input = $request->json()->all();
        } else {
            $input = $request->all();
        }

        if (!array_key_exists('dialing_code', $input)) {
            return $this->sendError('Le champ dialing_code est obligatoire',400);
        }

        if(!array_key_exists('phone_number', $input)) {
            return $this->sendError('Le champ phone_number est obligatoire',400);
        }

        $input['phone'] = $input['dialing_code'].''.$input['phone_number'];

        $customer = Customer::where('phone', '=', $input['phone'])->first();
        if ($customer == null) {
            return $this->sendError('Compte introuvable', 401);
        }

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
        if (array_key_exists('firebase_id', $input) && !empty($input['firebase_id'])) {
            $customerDevices = CustomerDevice::where(['firebase_id' => $input['firebase_id']])->first();

            if(empty($customerDevices)){
                CustomerDevice::create([
                    'customer_id' => $customer->id,
                    'firebase_id' => $input['firebase_id']
                ]);
            }else{
                $customerDevices->update([
                    'customer_id' => $customer->id,
                    'firebase_id' => $input['firebase_id']
                ]);
            }
        }

        // Charger la relation profile
        $customer->load('profile');

        $token = JWTAuth::fromUser($customer);


        return $this->sendResponse([
            'token' => $token,
            'token_type' => 'bearer',
            'expires_in' => JWTAuth::factory()->getTTL(),
            'server_time'=> now(),
            'user' => $customer
        ], 'Client enregistré avec succès');
    }

    public function logout(Request $request){

        auth('api-customers')->logout();

        return response()->json([
            'success' => true,
            'message' => 'Déconnexion réussie',
        ]);

    }


    /**
     * Suppression du compte par le client connecté.
     * DELETE /customers/account
     *
     * Soft delete : une nouvelle inscription avec le même numéro restaure le compte (voir register()).
     */
    public function deleteAccount(Request $request): JsonResponse
    {
        /** @var Customer $customer */
        $customer = auth('api-customers')->user();

        if (Order::where('customer_id', $customer->id)->inProgress()->exists()) {
            return $this->sendError('Vous avez une commande en cours, vous ne pouvez pas supprimer votre compte', 400);
        }

        if (Rental::where('customer_id', $customer->id)->whereIn('status', Rental::IN_PROGRESS)->exists()) {
            return $this->sendError('Vous avez une location en cours, vous ne pouvez pas supprimer votre compte', 400);
        }

        DB::transaction(function () use ($customer) {
            // forceDelete : firebase_id est unique, une ligne soft-deleted bloquerait la réinscription depuis le même appareil
            CustomerDevice::where('customer_id', $customer->id)->forceDelete();
            $customer->delete();
        });

        auth('api-customers')->logout();

        return $this->sendSuccess('Compte supprimé avec succès');
    }

    public function refresh()
    {
        $customer = auth('api-customers')->user();
        $customer->load('profile');

        return $this->sendResponse([
            'token' => auth('api-customers')->refresh(),
            'token_type' => 'bearer',
            'expires_in' => JWTAuth::factory()->getTTL(),
            'server_time'=> now(),
            'user' => $customer
        ], 'Jeton actualisé avec succès');
    }

    public function getProfil(Request $request){

        $customer = auth('api-customers')->user();

        // Charger la relation profile
        $customer->load('profile');

        $token = JWTAuth::fromUser($customer);

        return $this->sendResponse([
            'token' => $token,
            'token_type' => 'bearer',
            'expires_in' => JWTAuth::factory()->getTTL(),
            'server_time'=> now(),
            'user' => $customer
        ], 'Client récupéré avec succès');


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
            $customer = Customer::where('phone', $request->phone)->first();
            if ($customer && $customer->is_blocked) {
                return $this->sendError('Votre compte a été bloqué, veuillez contacter le support', 403);
            }

            // Compte de test : OTP fixe, pas d'envoi de SMS
            $isTestPhone = in_array($request->phone, config('otp.test_phones'), true);

            // Générer un OTP à 6 chiffres
            $otp = $isTestPhone
                ? config('otp.test_code')
                : str_pad(rand(0, 999999), 6, '0', STR_PAD_LEFT);

            // Créer ou mettre à jour l'entrée CustomerOTP
            $customerOTP = CustomerOTP::updateOrCreate(
                ['phone' => $request->phone],
                [
                    'otp' => $otp,
                    'otp_expires_at' => Carbon::now()->addMinutes(5),
                    'is_test_mode' => $isTestPhone
                ]
            );

            if (!$isTestPhone) {
                try{
                    // Envoyer l'OTP par SMS
                    $this->orangeSMSService->sendSMS("+" . $request->phone, "Votre code OTP est: {$otp}");
                } catch (\Exception $e) {
                    Log::error("Failed to send OTP SMS: " . $e->getMessage());
                }
            }
            
            return $this->sendResponse($customerOTP, 'OTP envoyé avec succès');

        } catch (\Exception $e) {
            return $this->sendError($e->getMessage(), $e->getCode());
        }

    }

    public function verifyOTP(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|string|exists:customer_o_t_ps,phone',
            'otp' => 'required|string',
        ]);

        if ($validator->fails()) {
            return $this->sendError(json_encode($validator->errors()),422);
        }

        $customerOTP = CustomerOTP::where('phone', $request->phone)->first();

        if (!$customerOTP || $customerOTP->otp !== $request->otp || Carbon::now()->gt($customerOTP->otp_expires_at)) {
            return $this->sendError('OTP invalide ou expiré',400);
        }

        // Réinitialiser l'OTP
        $customerOTP->forceDelete();

        // Récupérer l'utilisateur et générer le token JWT
        $customer = Customer::where('phone', $request->phone)->first();
        if($customer == null){

            return $this->sendResponse(true, 'OTP vérifié avec succès');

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
                $customerDevice = CustomerDevice::where(['firebase_id' => $request->firebase_id])->first();

                if(empty($customerDevice)){
                    CustomerDevice::create([
                        'customer_id' => $customer->id,
                        'firebase_id' => $request->firebase_id
                    ]);
                }else{
                    $customerDevice->update([
                        'customer_id' => $customer->id,
                        'firebase_id' => $request->firebase_id
                    ]);
                }
            }


            // Charger la relation profile
            $customer->load('profile');

            $token = JWTAuth::fromUser($customer);

            return $this->sendResponse([
                'token' => $token,
                'token_type' => 'bearer',
                'expires_in' => JWTAuth::factory()->getTTL(),
                'server_time'=> now(),
                'user' => $customer
            ], 'Client récupéré avec succès');
        }

    }

    public function sendSMS($client_phone, $message){


        if(strpos($client_phone, '+') !== false){
            $client_phone = str_replace("+", "", $client_phone);
        }

        if (substr( $client_phone, 0, 3 ) === "225") {

            $sender_id = 'ADJEMIN';
            $token = "YlSf8vDE8LcYGs1oLqxqRkGDRSyuzpiJGGR";
            $msa = new MTNSMSApi($sender_id, $token);

            /**
             * Send a new Campaign
             *
             * @var array $recipients {Ex: ["225xxxxxxxx", "225xxxxxxxx"]}
             * @var string $message
             */
            $recipients = [$client_phone];

            $result = $msa->newCampaign($recipients, $message);

            $result = (array)json_decode($result,true);

            $smsCount = array_key_exists('smsCount', $result)?$result['smsCount'] : 0;


            if($smsCount>=1){

                return true;
            }else{
                return false;
            }


        }else{

            $BulkSmsSender = new BulkSmsSender();
            $result = $BulkSmsSender->sendMessage([$client_phone], $message) ;

            return $result;
        }



    }
}
