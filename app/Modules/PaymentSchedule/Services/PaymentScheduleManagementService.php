
<?php

namespace App\Modules\PaymentSchedule\Services;

use App\Models\AssessmentService;
use App\Models\Invoice;
use App\Models\PaymentSchedule;
use App\Modules\Invoice\Services\InvoiceService;
use App\Modules\Invoice\Services\InvoiceIssuanceService;
use BackedEnum;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class PaymentScheduleManagementService
{
    /**
     * Database decimal precision:
     *
     * DECIMAL(18,4)
     *
     * All financial comparisons use integer units:
     *
     * 1.0000 = 10000 units
     */
    private const DECIMAL_SCALE = 10000;

    public function __construct(
        protected InvoiceService $invoiceService,
        protected InvoiceIssuanceService $invoiceIssuanceService,
    ) {
        Log::debug('PaymentScheduleManagementService initialized', [
            'service' => static::class,
        ]);
    }

    // ============================================================
    // GET PAYMENT SCHEDULE
    // ============================================================

    /**
     * Retrieve every generated installment for an assessment service.
     *
     * READ ONLY.
     *
     * Returns:
     * - PAID installments
     * - PARTIALLY_PAID installments
     * - UNPAID installments
     * - OVERDUE installments
     * - Future installments
     *
     * Does not create or modify financial records.
     */
    public function getSchedule(
        string $assessmentServiceId
    ): Collection {
        Log::info('Payment schedule retrieval started', [
            'assessment_service_id' => $assessmentServiceId,
        ]);

        try {
            $assessmentService = AssessmentService::query()
                ->with([
                    'assessment',
                    'service.revenueCode',
                ])
                ->findOrFail($assessmentServiceId);

            $this->validateAssessmentService($assessmentService);

            $schedules = $this->loadSchedules(
                $assessmentService->id
            );

            $this->enrichSchedules($schedules);

            Log::info('Payment schedule retrieval completed', [
                'assessment_service_id' => $assessmentService->id,
                'schedule_count' => $schedules->count(),
                'payment_states' => $this->countPaymentStates($schedules),
            ]);

            return $schedules;
        } catch (Throwable $e) {
            Log::error('Payment schedule retrieval failed', [
                'assessment_service_id' => $assessmentServiceId,
                'exception_class' => get_class($e),
                'exception_message' => $e->getMessage(),
                'exception_file' => $e->getFile(),
                'exception_line' => $e->getLine(),
            ]);

            throw $e;
        }
    }

    // ============================================================
    // GET PAYMENT SCHEDULE CONTEXT
    // ============================================================

    /**
     * Retrieve assessment service, all installments, and summary.
     *
     * READ ONLY.
     */
    public function getScheduleContext(
        string $assessmentServiceId
    ): array {
        Log::info('Payment schedule context retrieval started', [
            'assessment_service_id' => $assessmentServiceId,
        ]);

        try {
            $assessmentService = AssessmentService::query()
                ->with([
                    'assessment',
                    'service.revenueCode',
                ])
                ->findOrFail($assessmentServiceId);

            $this->validateAssessmentService($assessmentService);

            $schedules = $this->loadSchedules(
                $assessmentService->id
            );

            $this->enrichSchedules($schedules);

            $summary = $this->buildScheduleSummary($schedules);

            Log::info('Payment schedule context retrieval completed', [
                'assessment_service_id' => $assessmentService->id,
                'schedule_count' => $schedules->count(),
                'summary' => $summary,
            ]);

            return [
                'assessmentService' => $assessmentService,
                'schedules' => $schedules,
                'summary' => $summary,
            ];
        } catch (Throwable $e) {
            Log::error('Payment schedule context retrieval failed', [
                'assessment_service_id' => $assessmentServiceId,
                'exception_class' => get_class($e),
                'exception_message' => $e->getMessage(),
                'exception_file' => $e->getFile(),
                'exception_line' => $e->getLine(),
            ]);

            throw $e;
        }
    }

    // ============================================================
    // LOAD ALL SCHEDULES
    // ============================================================

    /**
     * Centralized schedule retrieval.
     *
     * IMPORTANT:
     * There is deliberately no status filter here.
     *
     * Paid installments must remain visible in the schedule.
     */
    protected function loadSchedules(
        string $assessmentServiceId
    ): Collection {
        return PaymentSchedule::query()
            ->where('assessment_service_id', $assessmentServiceId)
            ->with([
                'invoiceItems',
            ])
            ->orderBy('installment_number')
            ->get();
    }

    // ============================================================
    // ENRICH SCHEDULES
    // ============================================================

    /**
     * Add calculated display attributes to each schedule.
     *
     * These attributes are calculated in memory.
     * They are not persisted to the database.
     */
    protected function enrichSchedules(
        Collection $schedules
    ): void {
        foreach ($schedules as $schedule) {
            $amountDueUnits = $this->decimalToUnits(
                $schedule->amount_due
            );

            $amountPaidUnits = $this->decimalToUnits(
                $schedule->amount_paid
            );

            $remainingUnits = $amountDueUnits - $amountPaidUnits;

            $invoiceItemCount = $schedule
                ->invoiceItems
                ?->count() ?? 0;

            $status = $this->statusValue(
                $schedule->status
            );

            $paymentState = $this->resolvePaymentState(
                amountDueUnits: $amountDueUnits,
                amountPaidUnits: $amountPaidUnits,
                remainingUnits: $remainingUnits,
                status: $status,
                invoiceItemCount: $invoiceItemCount,
            );

            $schedule->setAttribute(
                'remaining_amount',
                $this->unitsToDecimal(max($remainingUnits, 0))
            );

            $schedule->setAttribute(
                'is_fully_paid',
                $paymentState === 'PAID'
            );

            $schedule->setAttribute(
                'is_partially_paid',
                $paymentState === 'PARTIALLY_PAID'
            );

            $schedule->setAttribute(
                'is_unpaid',
                $paymentState === 'UNPAID'
            );

            $schedule->setAttribute(
                'has_invoice',
                $invoiceItemCount > 0
            );

            $schedule->setAttribute(
                'invoice_item_count',
                $invoiceItemCount
            );

            $schedule->setAttribute(
                'payment_state',
                $paymentState
            );

            $schedule->setAttribute(
                'payment_progress',
                $this->calculatePaymentProgress(
                    $amountDueUnits,
                    $amountPaidUnits
                )
            );
        }
    }

    // ============================================================
    // RESOLVE PAYMENT STATE
    // ============================================================

    /**
     * Resolve the financial state of an installment.
     *
     * This is a calculated display state.
     * It does not change the persisted schedule status.
     *
     * The OVERDUE workflow status is deliberately kept separate
     * from the financial payment state.
     */
    protected function resolvePaymentState(
        int $amountDueUnits,
        int $amountPaidUnits,
        int $remainingUnits,
        ?string $status,
        int $invoiceItemCount,
    ): string {
        // --------------------------------------------------------
        // 1. INVALID FINANCIAL VALUES
        // --------------------------------------------------------

        if (
            $amountDueUnits < 0
            || $amountPaidUnits < 0
            || $remainingUnits < 0
            || $invoiceItemCount < 0
        ) {
            return 'INVALID_PAYMENT_DATA';
        }

        // --------------------------------------------------------
        // 2. OVERPAYMENT
        // --------------------------------------------------------

        if ($amountPaidUnits > $amountDueUnits) {
            return 'OVERPAID';
        }

        // --------------------------------------------------------
        // 3. VERIFY FINANCIAL ARITHMETIC
        // --------------------------------------------------------

        if (
            $remainingUnits !==
            ($amountDueUnits - $amountPaidUnits)
        ) {
            return 'INVALID_PAYMENT_DATA';
        }

        // --------------------------------------------------------
        // 4. PAYMENT WITHOUT INVOICE ITEM LINKAGE
        // --------------------------------------------------------

        /*
         * Check this before PARTIALLY_PAID.
         *
         * Otherwise, the missing-linkage condition would never
         * execute for an installment with amount_paid > 0.
         */
        if (
            $amountPaidUnits > 0
            && $invoiceItemCount === 0
        ) {
            return 'INVALID_PAYMENT_DATA';
        }

        // --------------------------------------------------------
        // 5. INCONSISTENT PERSISTED PAID STATUS
        // --------------------------------------------------------

        /*
         * Do not silently repair persisted financial data
         * during a read operation.
         */
        if (
            $status === 'PAID'
            && $remainingUnits > 0
        ) {
            return 'INVALID_PAYMENT_DATA';
        }

        // --------------------------------------------------------
        // 6. NO AMOUNT DUE
        // --------------------------------------------------------

        if ($amountDueUnits === 0) {
            return 'NO_AMOUNT_DUE';
        }

        // --------------------------------------------------------
        // 7. FULLY PAID
        // --------------------------------------------------------

        if ($remainingUnits === 0) {
            return 'PAID';
        }

        // --------------------------------------------------------
        // 8. PARTIALLY PAID
        // --------------------------------------------------------

        if ($amountPaidUnits > 0) {
            return 'PARTIALLY_PAID';
        }

        // --------------------------------------------------------
        // 9. UNPAID
        // --------------------------------------------------------

        return 'UNPAID';
    }

    // ============================================================
    // PAYMENT PROGRESS
    // ============================================================

    /**
     * Calculate payment progress as a percentage.
     */
    protected function calculatePaymentProgress(
        int $amountDueUnits,
        int $amountPaidUnits
    ): float {
        if ($amountDueUnits <= 0 || $amountPaidUnits <= 0) {
            return 0.0;
        }

        if ($amountPaidUnits >= $amountDueUnits) {
            return 100.0;
        }

        return round(
            ($amountPaidUnits / $amountDueUnits) * 100,
            2
        );
    }

    // ============================================================
    // BUILD SCHEDULE SUMMARY
    // ============================================================

    /**
     * Build financial and installment summary.
     *
     * All totals use integer decimal units internally.
     */
    protected function buildScheduleSummary(
        Collection $schedules
    ): array {
        $totalDueUnits = 0;
        $totalPaidUnits = 0;
        $totalRemainingUnits = 0;

        $invoiceCount = 0;
        $overdueCount = 0;

        foreach ($schedules as $schedule) {
            $dueUnits = $this->decimalToUnits(
                $schedule->amount_due
            );

            $paidUnits = $this->decimalToUnits(
                $schedule->amount_paid
            );

            $remainingUnits = max(
                $dueUnits - $paidUnits,
                0
            );

            $totalDueUnits += $dueUnits;
            $totalPaidUnits += $paidUnits;
            $totalRemainingUnits += $remainingUnits;

            if (($schedule->invoice_item_count ?? 0) > 0) {
                $invoiceCount++;
            }

            if (
                $this->statusValue($schedule->status)
                === 'OVERDUE'
            ) {
                $overdueCount++;
            }
        }

        $stateCounts = $this->countPaymentStates($schedules);

        return [
            'total_installments' => $schedules->count(),

            'paid_count' => $stateCounts['PAID'],

            'partially_paid_count' =>
                $stateCounts['PARTIALLY_PAID'],

            'unpaid_count' => $stateCounts['UNPAID'],

            'overdue_count' => $overdueCount,

            'invoiced_installment_count' => $invoiceCount,

            'invalid_payment_count' =>
                $stateCounts['INVALID_PAYMENT_DATA']
                + $stateCounts['OVERPAID'],

            'principal_due' =>
                $this->unitsToDecimal($totalDueUnits),

            'principal_paid' =>
                $this->unitsToDecimal($totalPaidUnits),

            'principal_remaining' =>
                $this->unitsToDecimal($totalRemainingUnits),

            'payment_progress' =>
                $this->calculatePaymentProgress(
                    $totalDueUnits,
                    $totalPaidUnits
                ),

            'payment_states' => $stateCounts,
        ];
    }

    // ============================================================
    // COUNT PAYMENT STATES
    // ============================================================

    protected function countPaymentStates(
        Collection $schedules
    ): array {
        $counts = [
            'PAID' => 0,
            'PARTIALLY_PAID' => 0,
            'UNPAID' => 0,
            'NO_AMOUNT_DUE' => 0,
            'INVALID_PAYMENT_DATA' => 0,
            'OVERPAID' => 0,
        ];

        foreach ($schedules as $schedule) {
            $state = $schedule->payment_state
                ?? $this->resolvePaymentState(
                    amountDueUnits: $this->decimalToUnits(
                        $schedule->amount_due
                    ),
                    amountPaidUnits: $this->decimalToUnits(
                        $schedule->amount_paid
                    ),
                    remainingUnits: (
                        $this->decimalToUnits($schedule->amount_due)
                        - $this->decimalToUnits($schedule->amount_paid)
                    ),
                    status: $this->statusValue($schedule->status),
                    invoiceItemCount: $schedule
                        ->invoiceItems
                        ?->count() ?? 0,
                );

            if (array_key_exists($state, $counts)) {
                $counts[$state]++;
            }
        }

        return $counts;
    }

    // ============================================================
    // CREATE + ISSUE INVOICE FROM PAYMENT SCHEDULES
    // ============================================================

    /**
     * Create and issue one invoice from selected payment schedules.
     *
     * InvoiceService:
     * - creates the draft invoice
     * - creates invoice items
     * - calculates invoice totals
     *
     * InvoiceIssuanceService:
     * - validates issuance rules
     * - performs DRAFT -> ISSUED
     * - records issuer information
     *
     * This method does not update payment schedule amounts.
     */
    public function createInvoiceFromPaymentSchedules(
        string $assessmentServiceId,
        array $paymentScheduleIds,
    ): Invoice {
        $requestedIds = array_map(
            'strval',
            $paymentScheduleIds
        );

        $normalizedIds = array_values(
            array_unique($requestedIds)
        );

        Log::info('Create invoice from payment schedules started', [
            'assessment_service_id' => $assessmentServiceId,
            'requested_ids' => $requestedIds,
            'normalized_ids' => $normalizedIds,
        ]);

        if ($normalizedIds === []) {
            throw ValidationException::withMessages([
                'payment_schedule_ids' =>
                    'At least one payment schedule must be selected.',
            ]);
        }

        if (count($normalizedIds) !== count($requestedIds)) {
            throw ValidationException::withMessages([
                'payment_schedule_ids' =>
                    'A payment schedule cannot be selected more than once.',
            ]);
        }

        return DB::transaction(function () use (
            $assessmentServiceId,
            $normalizedIds
        ): Invoice {
            try {
                // ------------------------------------------------
                // 1. LOCK ASSESSMENT SERVICE
                // ------------------------------------------------

                $assessmentService = AssessmentService::query()
                    ->with([
                        'assessment',
                        'service.revenueCode',
                        'values',
                    ])
                    ->lockForUpdate()
                    ->findOrFail($assessmentServiceId);

                $this->validateAssessmentService(
                    $assessmentService
                );

                // ------------------------------------------------
                // 2. LOCK SELECTED SCHEDULES
                // ------------------------------------------------

                $schedules = PaymentSchedule::query()
                    ->where(
                        'assessment_service_id',
                        $assessmentService->id
                    )
                    ->whereIn('id', $normalizedIds)
                    ->with([
                        'invoiceItems',
                    ])
                    ->orderBy('installment_number')
                    ->lockForUpdate()
                    ->get();

                // ------------------------------------------------
                // 3. VALIDATE OWNERSHIP
                // ------------------------------------------------

                $this->validateSelectedPaymentSchedules(
                    $normalizedIds,
                    $schedules
                );

                // ------------------------------------------------
                // 4. LOG FINANCIAL SNAPSHOT
                // ------------------------------------------------

                Log::info('Selected payment schedule snapshot', [
                    'assessment_service_id' => $assessmentService->id,

                    'schedules' => $schedules->map(
                        fn (PaymentSchedule $schedule): array => [
                            'id' => (string) $schedule->id,
                            'installment_number' =>
                                $schedule->installment_number,
                            'due_date' => $schedule->due_date,
                            'amount_due' => $schedule->amount_due,
                            'amount_paid' => $schedule->amount_paid,
                            'remaining_amount' =>
                                $this->resolveRemainingAmount($schedule),
                            'status' =>
                                $this->statusValue($schedule->status),
                            'invoice_item_count' =>
                                $schedule->invoiceItems?->count() ?? 0,
                        ]
                    )->values()->all(),
                ]);

                // ------------------------------------------------
                // 5. VALIDATE INVOICE ELIGIBILITY
                // ------------------------------------------------

                $this->validateInvoiceEligibility($schedules);

                // ------------------------------------------------
                // 6. CREATE DRAFT INVOICE
                // ------------------------------------------------

                $invoice = $this->invoiceService
                    ->createFromPaymentSchedules(
                        $assessmentService,
                        $schedules
                    );

                Log::info('Draft invoice created', [
                    'invoice_id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
                    'invoice_status' =>
                        $this->statusValue($invoice->status),
                    'total_amount' => $invoice->total_amount,
                ]);

                // ------------------------------------------------
                // 7. ISSUE INVOICE
                // ------------------------------------------------

                $invoice = $this->invoiceIssuanceService
                    ->issue($invoice);

                // ------------------------------------------------
                // 8. VERIFY ISSUANCE
                // ------------------------------------------------

                $invoiceStatus = $this->statusValue(
                    $invoice->status
                );

                if ($invoiceStatus !== 'ISSUED') {
                    Log::error('Invoice issuance returned unexpected status', [
                        'invoice_id' => $invoice->id,
                        'invoice_status' => $invoiceStatus,
                    ]);

                    throw ValidationException::withMessages([
                        'invoice' =>
                            'The invoice could not be issued successfully.',
                    ]);
                }

                // ------------------------------------------------
                // 9. RETURN FRESH INVOICE
                // ------------------------------------------------

                /*
                 * Do not load items.paymentSchedule unless that
                 * relationship and its database column exist.
                 */

                $freshInvoice = $invoice->fresh([
                    'items',
                    'items.service',
                    'assessment',
                    'citizen',
                    'creator',
                    'issuer',
                ]);

                if (! $freshInvoice) {
                    throw new \RuntimeException(
                        'The issued invoice could not be reloaded.'
                    );
                }

                Log::info('Invoice created and issued successfully', [
                    'assessment_service_id' => $assessmentService->id,
                    'invoice_id' => $freshInvoice->id,
                    'invoice_number' => $freshInvoice->invoice_number,
                    'invoice_status' =>
                        $this->statusValue($freshInvoice->status),
                    'total_amount' => $freshInvoice->total_amount,
                    'selected_schedule_count' => $schedules->count(),
                ]);

                return $freshInvoice;
            } catch (Throwable $e) {
                Log::error('Invoice creation transaction failed', [
                    'assessment_service_id' => $assessmentServiceId,
                    'payment_schedule_ids' => $normalizedIds,
                    'exception_class' => get_class($e),
                    'exception_message' => $e->getMessage(),
                    'exception_file' => $e->getFile(),
                    'exception_line' => $e->getLine(),
                ]);

                throw $e;
            }
        }, 3);
    }

    // ============================================================
    // VALIDATE ASSESSMENT SERVICE
    // ============================================================

    /**
     * The assessment must exist and be approved.
     */
    protected function validateAssessmentService(
        AssessmentService $assessmentService
    ): void {
        if (! $assessmentService->assessment) {
            throw ValidationException::withMessages([
                'assessment_service_id' =>
                    'The assessment service is not associated with an assessment.',
            ]);
        }

        $assessmentStatus = $this->statusValue(
            $assessmentService->assessment->status
        );

        if ($assessmentStatus !== 'APPROVED') {
            throw ValidationException::withMessages([
                'assessment_service_id' =>
                    'Payment schedules can only be used for an approved assessment.',
            ]);
        }
    }

    // ============================================================
    // VALIDATE SELECTED PAYMENT SCHEDULES
    // ============================================================

    /**
     * Ensure all requested schedules belong to the assessment service.
     */
    protected function validateSelectedPaymentSchedules(
        array $requestedIds,
        Collection $schedules,
    ): void {
        $requestedIds = array_map(
            'strval',
            $requestedIds
        );

        $foundIds = $schedules
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->values()
            ->all();

        $missingIds = array_values(
            array_diff($requestedIds, $foundIds)
        );

        if ($missingIds !== []) {
            Log::warning('Payment schedule ownership validation failed', [
                'requested_ids' => $requestedIds,
                'found_ids' => $foundIds,
                'missing_ids' => $missingIds,
            ]);

            throw ValidationException::withMessages([
                'payment_schedule_ids' =>
                    'One or more selected payment schedules do not belong to this assessment service.',
            ]);
        }
    }

    // ============================================================
    // VALIDATE INVOICE ELIGIBILITY
    // ============================================================

    /**
     * Validate whether selected installments can be invoiced.
     *
     * An installment is not eligible when:
     * - its status is missing
     * - it is already invoiced
     * - it is PAID or CANCELLED
     * - its principal is invalid
     * - its paid amount is invalid
     * - it is overpaid
     * - it has no remaining balance
     * - it has no due date
     * - it has recorded payments without invoice linkage
     */
    protected function validateInvoiceEligibility(
        Collection $schedules
    ): void {
        if ($schedules->isEmpty()) {
            throw ValidationException::withMessages([
                'payment_schedule_ids' =>
                    'At least one payment schedule must be selected.',
            ]);
        }

        foreach ($schedules as $schedule) {
            $installmentNumber = $schedule->installment_number;

            $status = $this->statusValue(
                $schedule->status
            );

            $amountDueUnits = $this->decimalToUnits(
                $schedule->amount_due
            );

            $amountPaidUnits = $this->decimalToUnits(
                $schedule->amount_paid
            );

            $remainingUnits = $amountDueUnits - $amountPaidUnits;

            $invoiceItemCount = $schedule
                ->invoiceItems
                ?->count() ?? 0;

            Log::debug('Checking installment invoice eligibility', [
                'payment_schedule_id' => (string) $schedule->id,
                'installment_number' => $installmentNumber,
                'status' => $status,
                'amount_due' => $schedule->amount_due,
                'amount_paid' => $schedule->amount_paid,
                'remaining_amount' =>
                    $this->unitsToDecimal(max($remainingUnits, 0)),
                'invoice_item_count' => $invoiceItemCount,
            ]);

            // ------------------------------------------------
            // 1. STATUS MUST EXIST
            // ------------------------------------------------

            if ($status === null || $status === '') {
                throw ValidationException::withMessages([
                    'payment_schedule_ids' =>
                        "Installment {$installmentNumber} has no valid status.",
                ]);
            }

            // ------------------------------------------------
            // 2. ALREADY INVOICED
            // ------------------------------------------------

            if ($invoiceItemCount > 0) {
                throw ValidationException::withMessages([
                    'payment_schedule_ids' =>
                        "Installment {$installmentNumber} has already been invoiced.",
                ]);
            }

            // ------------------------------------------------
            // 3. TERMINAL STATUSES
            // ------------------------------------------------

            if (in_array($status, ['PAID', 'CANCELLED'], true)) {
                throw ValidationException::withMessages([
                    'payment_schedule_ids' =>
                        "Installment {$installmentNumber} cannot be invoiced because its status is {$status}.",
                ]);
            }

            // ------------------------------------------------
            // 4. INVALID PRINCIPAL
            // ------------------------------------------------

            if ($amountDueUnits <= 0) {
                throw ValidationException::withMessages([
                    'payment_schedule_ids' =>
                        "Installment {$installmentNumber} has an invalid amount due.",
                ]);
            }

            // ------------------------------------------------
            // 5. INVALID PAID AMOUNT
            // ------------------------------------------------

            if ($amountPaidUnits < 0) {
                throw ValidationException::withMessages([
                    'payment_schedule_ids' =>
                        "Installment {$installmentNumber} has an invalid paid amount.",
                ]);
            }

            // ------------------------------------------------
            // 6. OVERPAYMENT
            // ------------------------------------------------

            if ($amountPaidUnits > $amountDueUnits) {
                throw ValidationException::withMessages([
                    'payment_schedule_ids' =>
                        "Installment {$installmentNumber} has a paid amount greater than its amount due.",
                ]);
            }

            // ------------------------------------------------
            // 7. PAYMENT WITHOUT INVOICE LINKAGE
            // ------------------------------------------------

            if ($amountPaidUnits > 0 && $invoiceItemCount === 0) {
                Log::warning(
                    'Installment has a paid amount but no invoice item linkage',
                    [
                        'payment_schedule_id' => (string) $schedule->id,
                        'installment_number' => $installmentNumber,
                        'amount_paid' => $schedule->amount_paid,
                    ]
                );

                throw ValidationException::withMessages([
                    'payment_schedule_ids' =>
                        "Installment {$installmentNumber} has recorded payments without invoice linkage. Reconciliation is required.",
                ]);
            }

            // ------------------------------------------------
            // 8. REMAINING PRINCIPAL
            // ------------------------------------------------

            if ($remainingUnits <= 0) {
                throw ValidationException::withMessages([
                    'payment_schedule_ids' =>
                        "Installment {$installmentNumber} has no remaining amount to invoice.",
                ]);
            }

            // ------------------------------------------------
            // 9. DUE DATE
            // ------------------------------------------------

            if (! $schedule->due_date) {
                throw ValidationException::withMessages([
                    'payment_schedule_ids' =>
                        "Installment {$installmentNumber} cannot be invoiced because its due date is missing.",
                ]);
            }
        }
    }

    // ============================================================
    // RESOLVE REMAINING AMOUNT
    // ============================================================

    /**
     * Calculate remaining principal using decimal-safe arithmetic.
     *
     * Penalty and interest are excluded.
     */
    protected function resolveRemainingAmount(
        PaymentSchedule $schedule
    ): string {
        $amountDueUnits = $this->decimalToUnits(
            $schedule->amount_due
        );

        $amountPaidUnits = $this->decimalToUnits(
            $schedule->amount_paid
        );

        return $this->unitsToDecimal(
            max($amountDueUnits - $amountPaidUnits, 0)
        );
    }

    // ============================================================
    // DECIMAL STRING TO INTEGER UNITS
    // ============================================================

    /**
     * Convert a decimal amount to integer units.
     *
     * Examples:
     *
     * 100.0000 -> 1000000
     *  10.2500 -> 102500
     *
     * Database DECIMAL(18,4) values are expected.
     *
     * Values with more than four fractional digits are rounded
     * half-up to four decimal places.
     */
    protected function decimalToUnits(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        $decimal = trim((string) $value);

        if (! preg_match(
            '/^([+-]?)(\d+)(?:\.(\d+))?$/',
            $decimal,
            $matches
        )) {
            throw new InvalidArgumentException(
                "Invalid financial decimal value: {$decimal}"
            );
        }

        $negative = ($matches[1] ?? '') === '-';

        $whole = $matches[2];

        $fraction = $matches[3] ?? '';

        /*
         * Reject values outside the supported integer range
         * instead of allowing silent integer overflow.
         */
        $maxWhole = intdiv(PHP_INT_MAX, self::DECIMAL_SCALE);

        if (
            strlen(ltrim($whole, '0')) > strlen((string) $maxWhole)
            || (
                strlen(ltrim($whole, '0')) === strlen((string) $maxWhole)
                && (float) $whole > $maxWhole
            )
        ) {
            throw new InvalidArgumentException(
                "Financial decimal value exceeds the supported integer range: {$decimal}"
            );
        }

        // Normalize to four decimal places.
        $normalizedFraction = str_pad(
            substr($fraction, 0, 4),
            4,
            '0'
        );

        $units = ((int) $whole * self::DECIMAL_SCALE)
            + (int) $normalizedFraction;

        // Round half-up when additional decimal places exist.
        if (
            strlen($fraction) > 4
            && (int) $fraction[4] >= 5
        ) {
            $units++;
        }

        return $negative ? -$units : $units;
    }

    // ============================================================
    // INTEGER UNITS TO DECIMAL STRING
    // ============================================================

    /**
     * Convert integer units back to a DECIMAL(18,4)-style string.
     */
    protected function unitsToDecimal(int $units): string
    {
        if ($units === PHP_INT_MIN) {
            throw new InvalidArgumentException(
                'Financial amount exceeds the supported integer range.'
            );
        }

        $negative = $units < 0;

        $absolute = abs($units);

        $whole = intdiv(
            $absolute,
            self::DECIMAL_SCALE
        );

        $fraction = $absolute % self::DECIMAL_SCALE;

        return ($negative ? '-' : '')
            . $whole
            . '.'
            . str_pad(
                (string) $fraction,
                4,
                '0',
                STR_PAD_LEFT
            );
    }

    // ============================================================
    // NORMALIZE STATUS
    // ============================================================

    /**
     * Support both PHP backed enums and string statuses.
     */
    protected function statusValue(mixed $status): ?string
    {
        if ($status instanceof BackedEnum) {
            $status = $status->value;
        }

        if ($status === null) {
            return null;
        }

        return strtoupper(trim((string) $status));
    }
}
