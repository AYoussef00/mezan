<?php

namespace App\Http\Controllers;

use App\Enums\InterestRequestStatus;
use App\Http\Requests\StoreInterestRequest;
use App\Models\InterestRequest;
use Illuminate\Http\JsonResponse;
use Throwable;

class InterestRequestController extends Controller
{
    public function store(StoreInterestRequest $request): JsonResponse
    {
        $data = $request->validated();

        try {
            InterestRequest::query()->create([
                'name' => $data['name'],
                'company_name' => $data['company'],
                'phone' => $data['phone'],
                'email' => $data['email'],
                'activity' => $data['activity'],
                'team_size' => $data['team_size'],
                'needs' => array_values($data['needs']),
                'status' => InterestRequestStatus::New,
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 1000),
            ]);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'تعذر استلام طلبك حالياً. حاول بعد قليل أو تواصل معنا مباشرة.',
            ], 503);
        }

        return response()->json([
            'message' => 'تم استلام طلبك بنجاح.',
        ], 201);
    }
}
