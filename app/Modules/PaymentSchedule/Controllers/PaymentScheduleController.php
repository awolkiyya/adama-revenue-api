<?php

namespace App\Modules\PaymentSchedule\Controllers;

use App\Http\Controllers\Controller;
use App\Models\PaymentSchedule;
use App\Modules\PaymentSchedule\Requests\CreateInvoiceFromPaymentSchedulesRequest;
use App\Modules\PaymentSchedule\Resources\PaymentScheduleResource;
use App\Modules\PaymentSchedule\Services\PaymentScheduleManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentScheduleController extends Controller
{
    public function __construct(
        protected PaymentScheduleManagementService $managementService,
    ) {
    }

    /**
     * Display the payment schedule for an assessment service.
     *
     * GET /api/v1/assessment-services/{assessmentServiceId}/payment-schedules
     */
    public function show(
        Request $request,
        string $assessmentServiceId
    ): JsonResponse {
        /*
        |--------------------------------------------------------------------------
        | AUTHORIZATION
        |--------------------------------------------------------------------------
        |
        | The policy must verify that the authenticated user can access
        | the assessment service within their administrative scope.
        |
        */

        // $this->authorize('viewAny', PaymentSchedule::class);

        /*
        |--------------------------------------------------------------------------
        | RETRIEVE SCHEDULE CONTEXT
        |--------------------------------------------------------------------------
        |
        | The management service is responsible for:
        | - Finding the assessment service.
        | - Checking administrative scope.
        | - Retrieving all installments.
        | - Eager-loading invoice relationships.
        |
        */

        $result = $this->managementService
            ->getScheduleContext($assessmentServiceId);

        $assessmentService = $result['assessmentService'];

        /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'data' => [
                'assessmentService' => [
                    'id' =>
                        $assessmentService->id,

                    'assessmentId' =>
                        $assessmentService->assessment_id,

                    'serviceId' =>
                        $assessmentService->service_id,

                    'serviceName' =>
                        $assessmentService->service?->name,

                    'revenueCode' =>
                        $assessmentService
                            ->service
                            ?->revenueCode
                            ?->code,
                ],

                'schedules' =>
                    PaymentScheduleResource::collection(
                        $result['schedules']
                    ),
            ],
        ]);
    }

    /**
     * Create an invoice from selected payment schedules.
     *
     * POST /api/v1/assessment-services/{assessmentServiceId}/payment-schedules/invoices
     */
    public function createInvoice(
        CreateInvoiceFromPaymentSchedulesRequest $request,
        string $assessmentServiceId
    ): JsonResponse {
        /*
        |--------------------------------------------------------------------------
        | AUTHORIZATION
        |--------------------------------------------------------------------------
        |
        | The FormRequest should authorize invoice creation and validate
        | the selected schedule IDs.
        |
        */

        /*
        |--------------------------------------------------------------------------
        | CREATE INVOICE
        |--------------------------------------------------------------------------
        |
        | The management service delegates invoice creation and issuance
        | to the appropriate billing services.
        |
        */

        $invoice = $this->managementService
            ->createInvoiceFromPaymentSchedules(
                $assessmentServiceId,
                $request->paymentScheduleIds(),
            );

        /*
        |--------------------------------------------------------------------------
        | RESPONSE
        |--------------------------------------------------------------------------
        */

        return response()->json([
            'message' => 'Invoice created successfully.',

            'data' => [
                'invoice' => $invoice,
            ],
        ], 201);
    }
}
