<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\CustomerPurchaseSummaryService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Exposes a customer's total eligible spend in a date window.
 * Consumed by mystore (via Cloudflare tunnel) to validate OrderBased coupons.
 */
class CustomerPurchaseSummaryController extends Controller
{
    public function __construct(protected CustomerPurchaseSummaryService $summaryService)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'customer_id' => 'nullable|integer|min:1|required_without:phone_number',
            'phone_number' => 'nullable|string|max:30|required_without:customer_id',
            'from_date' => 'required|date',
            'to_date' => 'required|date|after_or_equal:from_date',
            'departments' => 'nullable|array',
            'departments.*' => 'string|max:50',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'The request payload failed structural validation.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $from = Carbon::parse($request->input('from_date'))->startOfDay();
        $to = Carbon::parse($request->input('to_date'))->endOfDay();

        $customer = $this->summaryService->resolveCustomer(
            $request->filled('customer_id') ? (int) $request->input('customer_id') : null,
            $request->input('phone_number')
        );

        if (!$customer) {
            return response()->json([
                'status' => true,
                'found' => false,
                'message' => 'Customer not found.',
                'data' => [
                    'customer_id' => null,
                    'from_date' => $from->toDateString(),
                    'to_date' => $to->toDateString(),
                    'total' => 0.0,
                    'in_store_total' => 0.0,
                    'online_total' => 0.0,
                    'invoice_count' => 0,
                ],
            ]);
        }

        $summary = $this->summaryService->summarize(
            $customer,
            $from,
            $to,
            (array) $request->input('departments', [])
        );

        return response()->json([
            'status' => true,
            'found' => true,
            'message' => 'Customer purchase summary retrieved successfully.',
            'data' => $summary,
        ]);
    }
}
