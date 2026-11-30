<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\AppBaseController;
use App\Models\DriverWithdrawal;
use App\Payments\WithdrawalFees;
use App\Payments\WithdrawalService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class DriverWithdrawalAPIController extends AppBaseController
{
    public function __construct(private WithdrawalService $withdrawals)
    {
    }

    public function quote(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'amount' => 'required|numeric|min:100',
            'payment_method' => 'required|string',
        ]);

        if ($validator->fails()) {
            return $this->sendError('Données invalides', 422);
        }

        return $this->sendResponse(
            WithdrawalFees::quote(intval($request->input('amount')), (string) $request->input('payment_method')),
            'Frais de retrait'
        );
    }

    public function index(Request $request)
    {
        $driver = auth('api-drivers')->user();
        $limit = max(1, min(100, intval($request->input('limit', 20))));
        $skip = max(0, intval($request->input('skip', 0)));

        $withdrawals = DriverWithdrawal::where('driver_id', $driver->id)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->skip($skip)->take($limit)
            ->get();

        return $this->sendResponse($withdrawals->toArray(), 'Retraits récupérés avec succès');
    }

    public function cancel($id)
    {
        $driver = auth('api-drivers')->user();

        $withdrawal = DriverWithdrawal::where('driver_id', $driver->id)->find($id);
        if (! $withdrawal) {
            return $this->sendError('Retrait introuvable', 404);
        }

        try {
            $withdrawal = $this->withdrawals->cancelByDriver($withdrawal);
        } catch (\App\Payments\Exceptions\PaymentRefused $e) {
            return $this->paymentErrorResponse($e);
        }

        return $this->sendResponse($withdrawal->toArray(), 'Retrait annulé');
    }
}
