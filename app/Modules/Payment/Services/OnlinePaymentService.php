<?php

declare(strict_types=1);

namespace App\Modules\Payment\Services;

use App\Enums\PaymentProvider;
use App\Enums\PaymentStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Modules\Payment\DTOs\InitializePaymentData;
use App\Modules\Payment\DTOs\PaymentResult;
use App\Modules\Payment\DTOs\PaymentVerificationResult;
use App\Modules\Payment\Factories\PaymentProviderFactory;
use App\Services\DocumentSequenceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class OnlinePaymentService
{
    /**
     * Decimal precision for municipal financial calculations.
     */
    protected const MONEY_SCALE = 4;

    /**
     * Invoice statuses that may receive a payment.
     */
    protected const PAYABLE_INVOICE_STATUSES = [
        'ISSUED',
        'PARTIALLY_PAID',
        'OVERDUE',
    ];

    public function __construct(
        protected PaymentProviderFactory $providerFactory,
        protected DocumentSequenceService $documentSequenceService,
        protected PaymentScheduleAllocationService $paymentScheduleAllocationService,
    ) {
    }

    /*
    |--------------------------------------------------------------------------
    | Initialize Payment
    |--------------------------------------------------------------------------
    */

    public function initialize(
        InitializePaymentData $data
    ): PaymentResult {
        /*
        |--------------------------------------------------------------------------
        | Check Existing Payment
        |--------------------------------------------------------------------------
        */

        $existingPayment = Payment::query()
            ->with('onlineDetails')
            ->where(
                'transaction_reference',
                $data->paymentReference
            )
            ->first();

        if ($existingPayment) {
            /*
            |--------------------------------------------------------------------------
            | Existing Pending Payment
            |--------------------------------------------------------------------------
            */

            if (
                $existingPayment->isPending()
                && filled(
                    $existingPayment->onlineDetails?->checkout_url
                )
            ) {
                Log::info(
                    'Existing pending online payment found.',
                    [
                        'payment_id' => $existingPayment->id,
                        'payment_number' => $existingPayment->payment_number,
                        'transaction_reference' => $existingPayment->transaction_reference,
                        'payment_reference' => $data->paymentReference,
                        'provider' => $this->providerValue(
                            $existingPayment->payment_provider
                                ?? $data->provider
                        ),
                        'provider_reference' => $existingPayment->onlineDetails?->checkout_reference,
                        'checkout_url' => $existingPayment->onlineDetails?->checkout_url,
                    ]
                );

                return $this->paymentResultFromExistingPayment(
                    $existingPayment,
                    'Payment already initialized.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Existing Successful Payment
            |--------------------------------------------------------------------------
            */

            if ($existingPayment->isSuccessful()) {
                Log::info(
                    'Existing successful payment found.',
                    [
                        'payment_id' => $existingPayment->id,
                        'payment_number' => $existingPayment->payment_number,
                        'transaction_reference' => $existingPayment->transaction_reference,
                        'payment_reference' => $data->paymentReference,
                        'provider' => $this->providerValue(
                            $existingPayment->payment_provider
                                ?? $data->provider
                        ),
                    ]
                );

                return $this->paymentResultFromExistingPayment(
                    $existingPayment,
                    'Payment has already been completed.'
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Existing Failed / Non-Reusable Payment
            |--------------------------------------------------------------------------
            */

            Log::warning(
                'Existing payment found with non-reusable status.',
                [
                    'payment_id' => $existingPayment->id,
                    'payment_number' => $existingPayment->payment_number,
                    'transaction_reference' => $existingPayment->transaction_reference,
                    'status' => $this->paymentStatusValue(
                        $existingPayment->status
                    ),
                    'payment_reference' => $data->paymentReference,
                    'provider' => $this->nullableProviderValue(
                        $existingPayment->payment_provider
                    ),
                ]
            );

            throw new RuntimeException(
                'A payment already exists for this payment reference.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Provider
        |--------------------------------------------------------------------------
        */

        $paymentProvider = $this->providerEnum(
            $data->provider
        );

        /*
        |--------------------------------------------------------------------------
        | Generate Payment Number
        |--------------------------------------------------------------------------
        */

        $paymentNumber = $this->documentSequenceService->generate(
            sequenceType: 'payment',
        );

        Log::info(
            'Payment number generated.',
            [
                'payment_number' => $paymentNumber,
                'transaction_reference' => $data->paymentReference,
                'invoice_id' => $data->invoiceId,
                'citizen_id' => $data->citizenId,
                'amount' => $data->amount,
                'currency' => $data->currency,
                'provider' => $paymentProvider->value,
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Create Local Payment
        |--------------------------------------------------------------------------
        */

        $payment = DB::transaction(
            function () use (
                $data,
                $paymentNumber,
                $paymentProvider
            ): Payment {
                return Payment::query()->create([
                    'invoice_id' => $data->invoiceId,
                    'citizen_id' => $data->citizenId,
                    'payment_number' => $paymentNumber,
                    'payment_method' => $data->method,
                    'payment_provider' => $paymentProvider,
                    'status' => PaymentStatus::PENDING,
                    'processed_by' => $data->initiatedByUserId,
                    'transaction_reference' => $data->paymentReference,
                    'amount' => $data->amount,
                    'currency' => $data->currency,
                    'payer_name' => $data->customerName,
                    'payer_email' => $data->customerEmail,
                    'payer_phone' => $data->customerPhone,
                    'metadata' => $data->metadata ?? [],
                ]);
            }
        );

        /*
        |--------------------------------------------------------------------------
        | Build Dynamic Customer Return URL
        |--------------------------------------------------------------------------
        */

        $baseReturnUrl = $data->returnUrl;

        $queryParameters = http_build_query([
            'payment_id' => (string) $payment->id,
            'tx_ref' => (string) $payment->transaction_reference,
        ]);

        $dynamicReturnUrl = $baseReturnUrl
            . (str_contains($baseReturnUrl, '?') ? '&' : '?')
            . $queryParameters;

        Log::info(
            'Dynamic online payment return URL generated.',
            [
                'payment_id' => $payment->id,
                'payment_number' => $payment->payment_number,
                'transaction_reference' => $payment->transaction_reference,
                'base_return_url' => $baseReturnUrl,
                'dynamic_return_url' => $dynamicReturnUrl,
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Verify Provider Was Persisted
        |--------------------------------------------------------------------------
        */

        if ($payment->payment_provider === null) {
            Log::error(
                'Payment provider was not persisted to the payment record.',
                [
                    'payment_id' => $payment->id,
                    'payment_number' => $payment->payment_number,
                    'transaction_reference' => $payment->transaction_reference,
                    'expected_provider' => $paymentProvider->value,
                    'actual_provider' => $payment->payment_provider,
                    'invoice_id' => $payment->invoice_id,
                    'citizen_id' => $payment->citizen_id,
                ]
            );

            $payment->markAsFailed(
                'Payment provider could not be persisted. '
                . 'Check the Payment model $fillable configuration '
                . 'and payment_provider cast.'
            );

            throw new RuntimeException(
                'Payment provider could not be persisted. '
                . 'Check the Payment model $fillable configuration '
                . 'and payment_provider cast.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Local Payment Created Logging
        |--------------------------------------------------------------------------
        */

        Log::info(
            'Local payment created successfully.',
            [
                'payment_id' => $payment->id,
                'payment_number' => $payment->payment_number,
                'transaction_reference' => $payment->transaction_reference,
                'invoice_id' => $payment->invoice_id,
                'citizen_id' => $payment->citizen_id,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'status' => $this->paymentStatusValue(
                    $payment->status
                ),
                'provider' => $this->providerValue(
                    $payment->payment_provider
                ),
                'method' => $this->paymentMethodValue(
                    $payment->payment_method
                ),
                'return_url' => $dynamicReturnUrl,
            ]
        );

        /*
        |--------------------------------------------------------------------------
        | Create Provider DTO With Dynamic Return URL
        |--------------------------------------------------------------------------
        */

        $providerData = new InitializePaymentData(
            invoiceId: $data->invoiceId,
            citizenId: $data->citizenId,
            paymentReference: $data->paymentReference,
            method: $data->method,
            provider: $data->provider,
            amount: $data->amount,
            currency: $data->currency,
            initiatedByUserId: $data->initiatedByUserId,
            customerName: $data->customerName,
            customerEmail: $data->customerEmail,
            customerPhone: $data->customerPhone,
            returnUrl: $dynamicReturnUrl,
            callbackUrl: $data->callbackUrl,
            description: $data->description,
            metadata: $data->metadata,
        );

        /*
        |--------------------------------------------------------------------------
        | Resolve And Initialize Provider
        |--------------------------------------------------------------------------
        */

        try {
            $provider = $this->providerFactory->make(
                $paymentProvider
            );

            Log::info(
                'Calling payment provider initialize.',
                [
                    'payment_id' => $payment->id,
                    'payment_number' => $payment->payment_number,
                    'transaction_reference' => $payment->transaction_reference,
                    'provider' => $paymentProvider->value,
                    'amount' => $providerData->amount,
                    'currency' => $providerData->currency,
                    'return_url' => $providerData->returnUrl,
                ]
            );

            $result = $provider->initialize(
                $providerData
            );
        } catch (Throwable $exception) {
            Log::error(
                'Payment provider initialization failed.',
                [
                    'payment_id' => $payment->id,
                    'payment_number' => $payment->payment_number,
                    'citizen_id' => $payment->citizen_id,
                    'invoice_id' => $payment->invoice_id,
                    'provider' => $paymentProvider->value,
                    'payment_reference' => $data->paymentReference,
                    'transaction_reference' => $payment->transaction_reference,
                    'amount' => $data->amount,
                    'currency' => $data->currency,
                    'return_url' => $providerData->returnUrl,
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]
            );

            $failureReason = $exception->getMessage();

            if (
                !is_string($failureReason)
                || trim($failureReason) === ''
            ) {
                $failureReason = 'Payment provider initialization failed.';
            }

            try {
                $payment->markAsFailed(
                    $failureReason
                );
            } catch (Throwable $markFailedException) {
                Log::critical(
                    'Unable to mark payment as failed after provider initialization exception.',
                    [
                        'payment_id' => $payment->id,
                        'payment_number' => $payment->payment_number,
                        'transaction_reference' => $payment->transaction_reference,
                        'provider' => $paymentProvider->value,
                        'original_exception' => $exception::class,
                        'original_message' => $exception->getMessage(),
                        'mark_failed_exception' => $markFailedException::class,
                        'mark_failed_message' => $markFailedException->getMessage(),
                    ]
                );
            }

            throw $exception;
        }

        /*
        |--------------------------------------------------------------------------
        | Provider Initialization Returned Failure
        |--------------------------------------------------------------------------
        */

        if (!$result->success) {
            DB::transaction(
                function () use (
                    $payment,
                    $result
                ): void {
                    $payment->forceFill([
                        'status' => PaymentStatus::FAILED,
                        'failure_reason' => $result->message,
                    ])->save();

                    $this->updateOnlinePaymentDetails(
                        $payment,
                        $result
                    );
                }
            );

            Log::warning(
                'Payment provider initialization returned failure.',
                [
                    'payment_id' => $payment->id,
                    'payment_number' => $payment->payment_number,
                    'transaction_reference' => $payment->transaction_reference,
                    'provider' => $paymentProvider->value,
                    'provider_reference' => $result->providerReference,
                    'amount' => $data->amount,
                    'currency' => $data->currency,
                    'return_url' => $providerData->returnUrl,
                    'message' => $result->message,
                ]
            );

            return $result;
        }

        /*
        |--------------------------------------------------------------------------
        | Provider Initialization Successful
        |--------------------------------------------------------------------------
        |
        | Successful initialization means the provider accepted
        | the checkout request. It does not mean the taxpayer paid.
        |
        | The local payment remains PENDING.
        |--------------------------------------------------------------------------
        */

        DB::transaction(
            function () use (
                $payment,
                $result
            ): void {
                $payment->forceFill([
                    'status' => PaymentStatus::PENDING,
                ])->save();

                $this->updateOnlinePaymentDetails(
                    $payment,
                    $result
                );
            }
        );

        Log::info(
            'OnlinePaymentService::initialize() completed.',
            [
                'payment_id' => $payment->id,
                'payment_number' => $payment->payment_number,
                'payment_reference' => $data->paymentReference,
                'transaction_reference' => $payment->transaction_reference,
                'success' => $result->success,
                'status' => $result->status->value,
                'message' => $result->message,
                'provider' => $result->provider->value,
                'provider_reference' => $result->providerReference,
                'provider_transaction_id' => $result->providerTransactionId,
                'amount' => $data->amount,
                'currency' => $data->currency,
                'return_url' => $providerData->returnUrl,
                'checkout_url' => $result->checkoutUrl,
            ]
        );

        return $result;
    }

    /*
    |--------------------------------------------------------------------------
    | Update Online Payment Details
    |--------------------------------------------------------------------------
    */

    protected function updateOnlinePaymentDetails(
        Payment $payment,
        PaymentResult $result
    ): void {
        $providerId = $this->resolvePaymentProviderId(
            $result->provider
        );

        $onlineDetails = $payment->onlineDetails()
            ->firstOrNew();

        $onlineDetails->payment_provider_id = $providerId;
        $onlineDetails->checkout_reference = $result->providerReference;
        $onlineDetails->provider_transaction_id = $result->providerTransactionId;
        $onlineDetails->checkout_url = $result->checkoutUrl;
        $onlineDetails->provider_status = $result->status->value;
        $onlineDetails->provider_response = $this->providerResponseFromResult(
            $result
        );

        $onlineDetails->save();
    }

    /*
    |--------------------------------------------------------------------------
    | Resolve Payment Provider ID
    |--------------------------------------------------------------------------
    */

    protected function resolvePaymentProviderId(
        PaymentProvider $provider
    ): string {
        $providerRecord = \App\Models\PaymentProvider::query()
            ->where('code', $provider->value)
            ->first();

        if (!$providerRecord) {
            throw new RuntimeException(
                "Payment provider [{$provider->value}] "
                . 'is not registered in payment_providers.'
            );
        }

        return $providerRecord->id;
    }

    /*
    |--------------------------------------------------------------------------
    | Verify Payment
    |--------------------------------------------------------------------------
    */

    public function verify(
        Payment $payment
    ): PaymentVerificationResult {
        $payment->loadMissing(
            'onlineDetails'
        );

        /*
        |--------------------------------------------------------------------------
        | Already Successful
        |--------------------------------------------------------------------------
        */

        if ($payment->isSuccessful()) {
            return PaymentVerificationResult::success(
                payment: $payment,
                message: 'Payment has already been verified.',
                providerReference: $payment->onlineDetails?->checkout_reference,
                transactionReference: $payment->transaction_reference,
                amount: (float) $payment->amount,
                currency: $payment->currency,
                paidAt: $payment->onlineDetails?->paid_at
                    ?? $payment->verified_at
                    ?? now(),
                metadata: $this->decodeProviderResponse(
                    $payment->onlineDetails?->provider_response
                ),
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Provider
        |--------------------------------------------------------------------------
        */

        if ($payment->payment_provider === null) {
            throw new RuntimeException(
                'Cannot verify payment because payment provider is missing.'
            );
        }

        $paymentProvider = $this->providerEnum(
            $payment->payment_provider
        );

        /*
        |--------------------------------------------------------------------------
        | Resolve And Verify Provider
        |--------------------------------------------------------------------------
        */

        try {
            $provider = $this->providerFactory->make(
                $paymentProvider
            );

            Log::info(
                'Calling payment provider verify.',
                [
                    'payment_id' => $payment->id,
                    'payment_number' => $payment->payment_number,
                    'transaction_reference' => $payment->transaction_reference,
                    'provider' => $paymentProvider->value,
                    'provider_reference' => $payment->onlineDetails?->checkout_reference,
                    'provider_transaction_id' => $payment->onlineDetails?->provider_transaction_id,
                ]
            );

            $result = $provider->verify(
                $payment
            );
        } catch (Throwable $exception) {
            Log::error(
                'Payment verification failed.',
                [
                    'payment_id' => $payment->id,
                    'payment_number' => $payment->payment_number,
                    'citizen_id' => $payment->citizen_id,
                    'invoice_id' => $payment->invoice_id,
                    'provider' => $paymentProvider->value,
                    'transaction_reference' => $payment->transaction_reference,
                    'provider_reference' => $payment->onlineDetails?->checkout_reference,
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]
            );

            throw $exception;
        }

        /*
        |--------------------------------------------------------------------------
        | Apply Verification Result
        |--------------------------------------------------------------------------
        */

        $this->applyVerificationResult(
            $payment,
            $result
        );

        return $result;
    }

    /*
    |--------------------------------------------------------------------------
    | Apply Verification Result
    |--------------------------------------------------------------------------
    */

    protected function applyVerificationResult(
        Payment $payment,
        PaymentVerificationResult $result
    ): void {
        DB::transaction(
            function () use (
                $payment,
                $result
            ): void {
                /*
                |--------------------------------------------------------------------------
                | Lock Payment
                |--------------------------------------------------------------------------
                |
                | Keep the payment -> invoice lock order consistent with
                | PaymentVerificationService.
                |--------------------------------------------------------------------------
                */

                $lockedPayment = Payment::query()
                    ->with('onlineDetails')
                    ->whereKey($payment->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                /*
                |--------------------------------------------------------------------------
                | Never Downgrade Successful Payment
                |--------------------------------------------------------------------------
                */

                if ($lockedPayment->isSuccessful()) {
                    Log::info(
                        'Online payment was already completed before verification finalization.',
                        $this->paymentLogContext($lockedPayment)
                    );

                    return;
                }

                /*
                |--------------------------------------------------------------------------
                | SUCCESS
                |--------------------------------------------------------------------------
                */

                if ($result->isSuccessful()) {
                    $this->validateSuccessfulVerificationResult(
                        $lockedPayment,
                        $result
                    );

                    /*
                    |--------------------------------------------------------------------------
                    | Lock Invoice
                    |--------------------------------------------------------------------------
                    */

                    $invoice = Invoice::query()
                        ->whereKey($lockedPayment->invoice_id)
                        ->lockForUpdate()
                        ->first();

                    if (!$invoice instanceof Invoice) {
                        throw new RuntimeException(
                            'The invoice associated with this payment could not be found.'
                        );
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Validate Invoice State
                    |--------------------------------------------------------------------------
                    */

                    $invoiceStatus = $this->enumOrStringValue(
                        $invoice->status
                    );

                    if ($invoiceStatus !== null) {
                        $invoiceStatus = strtoupper(
                            $invoiceStatus
                        );

                        if ($invoiceStatus === 'PAID') {
                            throw new RuntimeException(
                                'The invoice has already been fully paid.'
                            );
                        }

                        if (
                            !in_array(
                                $invoiceStatus,
                                self::PAYABLE_INVOICE_STATUSES,
                                true
                            )
                        ) {
                            throw new RuntimeException(
                                'The invoice is not in a payable state.'
                            );
                        }
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Calculate Outstanding Balance
                    |--------------------------------------------------------------------------
                    */

                    $outstandingAmount = $this->calculateOutstandingAmount(
                        $invoice
                    );

                    $paymentAmount = $this->normalizeMoney(
                        $result->amount
                    );

                    /*
                    |--------------------------------------------------------------------------
                    | Prevent Overpayment
                    |--------------------------------------------------------------------------
                    */

                    if (
                        bccomp(
                            $paymentAmount,
                            $outstandingAmount,
                            self::MONEY_SCALE
                        ) === 1
                    ) {
                        Log::warning(
                            'Online payment overpayment validation failed.',
                            [
                                'payment_id' => $lockedPayment->id,
                                'payment_number' => $lockedPayment->payment_number,
                                'invoice_id' => $invoice->id,
                                'invoice_number' => $invoice->invoice_number ?? null,
                                'payment_amount' => $paymentAmount,
                                'outstanding_amount' => $outstandingAmount,
                            ]
                        );

                        throw new RuntimeException(
                            'The verified payment amount exceeds the outstanding invoice balance.'
                        );
                    }

                    /*
                    |--------------------------------------------------------------------------
                    | Mark Payment Completed
                    |--------------------------------------------------------------------------
                    */

                    $lockedPayment->forceFill([
                        'status' => PaymentStatus::COMPLETED,
                        'amount' => $paymentAmount,
                        'currency' => $result->currency
                            ?? $lockedPayment->currency,
                        'verified_at' => now(),
                        'failure_reason' => null,
                    ]);

                    if (
                        $result->providerReference !== null
                        && trim((string) $result->providerReference) !== ''
                    ) {
                        $lockedPayment->provider_reference = trim(
                            (string) $result->providerReference
                        );
                    }

                    if (
                        $result->transactionReference !== null
                        && trim((string) $result->transactionReference) !== ''
                    ) {
                        $lockedPayment->transaction_reference = trim(
                            (string) $result->transactionReference
                        );
                    }

                    $lockedPayment->save();

                    /*
                    |--------------------------------------------------------------------------
                    | Update Provider Verification Details
                    |--------------------------------------------------------------------------
                    */

                    $this->updateOnlinePaymentVerification(
                        $lockedPayment,
                        $result
                    );

                    /*
                    |--------------------------------------------------------------------------
                    | Recalculate Invoice Financial State
                    |--------------------------------------------------------------------------
                    |
                    | The newly completed payment is now included in
                    | the completed-payment aggregation.
                    |--------------------------------------------------------------------------
                    */

                    $this->applyPaymentToInvoice(
                        $invoice
                    );

                    /*
                    |--------------------------------------------------------------------------
                    | Recalculate Payment Schedule Allocations
                    |--------------------------------------------------------------------------
                    |
                    | This must run inside the same transaction.
                    |
                    | The allocation service should recompute from
                    | persisted completed payments, not increment
                    | schedule amounts.
                    |--------------------------------------------------------------------------
                    */

                    $this->paymentScheduleAllocationService
                        ->recalculateForInvoice($invoice);

                    /*
                    |--------------------------------------------------------------------------
                    | Reload Final State
                    |--------------------------------------------------------------------------
                    */

                    $lockedPayment->refresh();
                    $invoice->refresh();

                    Log::info(
                        'Online payment successfully verified and financial transaction finalized.',
                        [
                            'payment_id' => $lockedPayment->id,
                            'payment_number' => $lockedPayment->payment_number,
                            'invoice_id' => $invoice->id,
                            'invoice_number' => $invoice->invoice_number ?? null,
                            'provider' => $this->nullableProviderValue(
                                $lockedPayment->payment_provider
                            ),
                            'provider_reference' => $result->providerReference,
                            'provider_transaction_id' => $result->transactionId,
                            'transaction_reference' => $lockedPayment->transaction_reference,
                            'status' => $this->paymentStatusValue(
                                $lockedPayment->status
                            ),
                            'amount' => $lockedPayment->amount,
                            'currency' => $lockedPayment->currency,
                            'verified_at' => $lockedPayment->verified_at?->toISOString(),
                            'invoice_status' => $this->enumOrStringValue(
                                $invoice->status
                            ),
                            'invoice_paid_amount' => $invoice->paid_amount,
                            'invoice_balance_due' => $invoice->balance_due,
                        ]
                    );

                    return;
                }

                /*
                |--------------------------------------------------------------------------
                | FAILED
                |--------------------------------------------------------------------------
                */

                if ($result->isFailed()) {
                    $lockedPayment->forceFill([
                        'status' => PaymentStatus::FAILED,
                        'failure_reason' => $result->message,
                    ])->save();

                    $this->updateOnlinePaymentVerification(
                        $lockedPayment,
                        $result
                    );

                    Log::warning(
                        'Online payment verification returned failed status.',
                        [
                            'payment_id' => $lockedPayment->id,
                            'payment_number' => $lockedPayment->payment_number,
                            'transaction_reference' => $lockedPayment->transaction_reference,
                            'provider' => $this->nullableProviderValue(
                                $lockedPayment->payment_provider
                            ),
                            'provider_reference' => $result->providerReference,
                            'status' => $this->paymentStatusValue(
                                $lockedPayment->status
                            ),
                            'failure_reason' => $result->message,
                        ]
                    );

                    return;
                }

                /*
                |--------------------------------------------------------------------------
                | PENDING
                |--------------------------------------------------------------------------
                */

                $lockedPayment->forceFill([
                    'status' => PaymentStatus::PENDING,
                ])->save();

                $this->updateOnlinePaymentVerification(
                    $lockedPayment,
                    $result
                );

                Log::info(
                    'Online payment verification remains pending.',
                    [
                        'payment_id' => $lockedPayment->id,
                        'payment_number' => $lockedPayment->payment_number,
                        'transaction_reference' => $lockedPayment->transaction_reference,
                        'provider' => $this->nullableProviderValue(
                            $lockedPayment->payment_provider
                        ),
                        'provider_reference' => $result->providerReference,
                        'status' => $this->paymentStatusValue(
                            $lockedPayment->status
                        ),
                    ]
                );
            },
            3
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Validate Successful Verification Result
    |--------------------------------------------------------------------------
    */

    protected function validateSuccessfulVerificationResult(
        Payment $payment,
        PaymentVerificationResult $result
    ): void {
        /*
        |--------------------------------------------------------------------------
        | Provider Must Supply Amount
        |--------------------------------------------------------------------------
        */

        if ($result->amount === null) {
            throw new RuntimeException(
                'The successful provider verification result does not contain a payment amount.'
            );
        }

        $localAmount = $this->normalizeMoney(
            $payment->amount
        );

        $providerAmount = $this->normalizeMoney(
            $result->amount
        );

        /*
        |--------------------------------------------------------------------------
        | Positive Amount Validation
        |--------------------------------------------------------------------------
        */

        if (
            bccomp(
                $localAmount,
                '0',
                self::MONEY_SCALE
            ) <= 0
        ) {
            throw new RuntimeException(
                'The local payment amount must be greater than zero.'
            );
        }

        if (
            bccomp(
                $providerAmount,
                '0',
                self::MONEY_SCALE
            ) <= 0
        ) {
            throw new RuntimeException(
                'The provider payment amount must be greater than zero.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Amount Must Match
        |--------------------------------------------------------------------------
        */

        if (
            bccomp(
                $localAmount,
                $providerAmount,
                self::MONEY_SCALE
            ) !== 0
        ) {
            throw new RuntimeException(
                'The provider payment amount does not match the local payment amount.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Currency Must Match
        |--------------------------------------------------------------------------
        */

        if ($result->currency !== null) {
            $localCurrency = strtoupper(
                trim((string) $payment->currency)
            );

            $providerCurrency = strtoupper(
                trim((string) $result->currency)
            );

            if (
                $localCurrency !== ''
                && $providerCurrency !== ''
                && $localCurrency !== $providerCurrency
            ) {
                throw new RuntimeException(
                    'The provider payment currency does not match the local payment currency.'
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Transaction Reference Must Match
        |--------------------------------------------------------------------------
        */

        if (
            $result->transactionReference !== null
            && $payment->transaction_reference !== null
        ) {
            $localReference = trim(
                (string) $payment->transaction_reference
            );

            $providerReference = trim(
                (string) $result->transactionReference
            );

            if (
                $localReference !== ''
                && $providerReference !== ''
                && !hash_equals(
                    $localReference,
                    $providerReference
                )
            ) {
                throw new RuntimeException(
                    'The provider transaction reference does not match the local payment transaction reference.'
                );
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Recalculate Invoice
    |--------------------------------------------------------------------------
    |
    | Only COMPLETED payments affect invoice financial balances.
    |--------------------------------------------------------------------------
    */

    protected function applyPaymentToInvoice(
        Invoice $invoice
    ): void {
        $invoiceTotal = $this->normalizeMoney(
            $invoice->total_amount
        );

        $completedPayments = Payment::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', PaymentStatus::COMPLETED->value)
            ->get([
                'amount',
            ]);

        $paidAmount = '0.0000';

        foreach ($completedPayments as $completedPayment) {
            $paidAmount = bcadd(
                $paidAmount,
                $this->normalizeMoney(
                    $completedPayment->amount
                ),
                self::MONEY_SCALE
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Prevent Completed Payments From Exceeding Invoice Total
        |--------------------------------------------------------------------------
        */

        if (
            bccomp(
                $paidAmount,
                $invoiceTotal,
                self::MONEY_SCALE
            ) === 1
        ) {
            throw new RuntimeException(
                'Completed payments exceed the invoice total.'
            );
        }

        $balanceDue = bcsub(
            $invoiceTotal,
            $paidAmount,
            self::MONEY_SCALE
        );

        if (
            bccomp(
                $balanceDue,
                '0',
                self::MONEY_SCALE
            ) <= 0
        ) {
            $balanceDue = '0.0000';
        }

        $invoice->paid_amount = $paidAmount;
        $invoice->balance_due = $balanceDue;

        /*
        |--------------------------------------------------------------------------
        | Invoice Status
        |--------------------------------------------------------------------------
        */

        if (
            bccomp(
                $balanceDue,
                '0',
                self::MONEY_SCALE
            ) === 0
        ) {
            $invoice->status = 'PAID';

            if (!$invoice->paid_at) {
                $invoice->paid_at = now();
            }
        } else {
            $invoice->status = 'PARTIALLY_PAID';
            $invoice->paid_at = null;
        }

        $invoice->save();
    }

    /*
    |--------------------------------------------------------------------------
    | Calculate Outstanding Invoice Amount
    |--------------------------------------------------------------------------
    */

    protected function calculateOutstandingAmount(
        Invoice $invoice
    ): string {
        $invoiceTotal = $this->normalizeMoney(
            $invoice->total_amount
        );

        $completedPayments = Payment::query()
            ->where('invoice_id', $invoice->id)
            ->where('status', PaymentStatus::COMPLETED->value)
            ->get([
                'amount',
            ]);

        $paidAmount = '0.0000';

        foreach ($completedPayments as $completedPayment) {
            $paidAmount = bcadd(
                $paidAmount,
                $this->normalizeMoney(
                    $completedPayment->amount
                ),
                self::MONEY_SCALE
            );
        }

        if (
            bccomp(
                $paidAmount,
                $invoiceTotal,
                self::MONEY_SCALE
            ) >= 0
        ) {
            return '0.0000';
        }

        $outstanding = bcsub(
            $invoiceTotal,
            $paidAmount,
            self::MONEY_SCALE
        );

        if (
            bccomp(
                $outstanding,
                '0',
                self::MONEY_SCALE
            ) <= 0
        ) {
            return '0.0000';
        }

        return $outstanding;
    }

    /*
    |--------------------------------------------------------------------------
    | Update Online Payment Verification
    |--------------------------------------------------------------------------
    */

    protected function updateOnlinePaymentVerification(
        Payment $payment,
        PaymentVerificationResult $result
    ): void {
        $onlineDetails = $payment->onlineDetails()
            ->lockForUpdate()
            ->firstOrNew();

        /*
        |--------------------------------------------------------------------------
        | Provider Reference
        |--------------------------------------------------------------------------
        */

        if (
            $result->providerReference !== null
            && trim((string) $result->providerReference) !== ''
        ) {
            $onlineDetails->checkout_reference = trim(
                (string) $result->providerReference
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Provider Transaction ID
        |--------------------------------------------------------------------------
        |
        | PaymentVerificationResult exposes transactionId.
        |--------------------------------------------------------------------------
        */

        if (
            $result->transactionId !== null
            && trim((string) $result->transactionId) !== ''
        ) {
            $onlineDetails->provider_transaction_id = trim(
                (string) $result->transactionId
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Provider Status
        |--------------------------------------------------------------------------
        */

        $onlineDetails->provider_status =
            $result->status->value;

        /*
        |--------------------------------------------------------------------------
        | Provider Response
        |--------------------------------------------------------------------------
        */

        $onlineDetails->provider_response =
            $this->verificationResponseFromResult(
                $result
            );

        /*
        |--------------------------------------------------------------------------
        | Paid At
        |--------------------------------------------------------------------------
        |
        | Preserve the provider's actual paidAt value.
        | Do not substitute now() for the provider timestamp.
        |--------------------------------------------------------------------------
        */

        if ($result->isSuccessful() && $result->paidAt !== null) {
            $onlineDetails->paid_at = $result->paidAt;
        }

        if (!$result->isSuccessful()) {
            $onlineDetails->paid_at = null;
        }

        /*
        |--------------------------------------------------------------------------
        | Callback / Verification Timestamp
        |--------------------------------------------------------------------------
        */

        $onlineDetails->callback_received_at = now();

        /*
        |--------------------------------------------------------------------------
        | Provider Master Record
        |--------------------------------------------------------------------------
        */

        if ($payment->payment_provider !== null) {
            $onlineDetails->payment_provider_id =
                $this->resolvePaymentProviderId(
                    $this->providerEnum(
                        $payment->payment_provider
                    )
                );
        }

        $onlineDetails->save();
    }

    /*
    |--------------------------------------------------------------------------
    | Find By Transaction Reference
    |--------------------------------------------------------------------------
    */

    public function findByTransactionReference(
        string $transactionReference
    ): ?Payment {
        return Payment::query()
            ->with('onlineDetails')
            ->where(
                'transaction_reference',
                $transactionReference
            )
            ->first();
    }

    /*
    |--------------------------------------------------------------------------
    | Find By Transaction Reference Or Fail
    |--------------------------------------------------------------------------
    */

    public function findByTransactionReferenceOrFail(
        string $transactionReference
    ): Payment {
        return Payment::query()
            ->with('onlineDetails')
            ->where(
                'transaction_reference',
                $transactionReference
            )
            ->firstOrFail();
    }

    /*
    |--------------------------------------------------------------------------
    | Find Payment For User
    |--------------------------------------------------------------------------
    */

    public function findForUser(
        $user,
        string $paymentId
    ): Payment {
        return Payment::query()
            ->with('onlineDetails')
            ->whereKey($paymentId)
            ->whereHas(
                'citizen.account',
                function ($query) use ($user) {
                    $query->where(
                        'user_id',
                        $user->id
                    );
                }
            )
            ->firstOrFail();
    }

    /*
    |--------------------------------------------------------------------------
    | Existing Payment -> PaymentResult
    |--------------------------------------------------------------------------
    */

    protected function paymentResultFromExistingPayment(
        Payment $payment,
        string $message
    ): PaymentResult {
        $payment->loadMissing(
            'onlineDetails'
        );

        if ($payment->payment_provider === null) {
            throw new RuntimeException(
                'Existing payment has no payment provider.'
            );
        }

        return PaymentResult::success(
            provider: $this->providerEnum(
                $payment->payment_provider
            ),
            paymentReference: $payment->transaction_reference,
            providerReference: $payment->onlineDetails?->checkout_reference,
            checkoutUrl: $payment->onlineDetails?->checkout_url,
            providerTransactionId: $payment->onlineDetails?->provider_transaction_id,
            message: $message,
            metadata: $this->decodeProviderResponse(
                $payment->onlineDetails?->provider_response
            ),
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Provider Response From PaymentResult
    |--------------------------------------------------------------------------
    */

    protected function providerResponseFromResult(
        PaymentResult $result
    ): array {
        return [
            'success' => $result->success,
            'status' => $result->status->value,
            'provider' => $result->provider->value,
            'payment_reference' => $result->paymentReference,
            'provider_reference' => $result->providerReference,
            'provider_transaction_id' => $result->providerTransactionId,
            'checkout_url' => $result->checkoutUrl,
            'message' => $result->message,
            'metadata' => $result->metadata,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Verification Response From Result
    |--------------------------------------------------------------------------
    */

    protected function verificationResponseFromResult(
        PaymentVerificationResult $result
    ): array {
        return [
            'success' => $result->isSuccessful(),
            'status' => $result->status->value,
            'provider_reference' => $result->providerReference,
            'transaction_reference' => $result->transactionReference,
            'transaction_id' => $result->transactionId,
            'amount' => $result->amount,
            'currency' => $result->currency,
            'message' => $result->message,
            'paid_at' => $result->paidAt?->toISOString(),
            'metadata' => $result->metadata,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Decode Provider Response
    |--------------------------------------------------------------------------
    */

    protected function decodeProviderResponse(
        mixed $response
    ): array {
        if (is_array($response)) {
            return $response;
        }

        if (is_string($response)) {
            $decoded = json_decode(
                $response,
                true
            );

            return is_array($decoded)
                ? $decoded
                : [];
        }

        return [];
    }

    /*
    |--------------------------------------------------------------------------
    | Provider Enum
    |--------------------------------------------------------------------------
    */

    protected function providerEnum(
        PaymentProvider|string $provider
    ): PaymentProvider {
        if ($provider instanceof PaymentProvider) {
            return $provider;
        }

        return PaymentProvider::from(
            $provider
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Provider Value
    |--------------------------------------------------------------------------
    */

    protected function providerValue(
        PaymentProvider|string $provider
    ): string {
        return $provider instanceof PaymentProvider
            ? $provider->value
            : $provider;
    }

    /*
    |--------------------------------------------------------------------------
    | Nullable Provider Value
    |--------------------------------------------------------------------------
    */

    protected function nullableProviderValue(
        PaymentProvider|string|null $provider
    ): ?string {
        if ($provider === null) {
            return null;
        }

        return $this->providerValue(
            $provider
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Payment Status Value
    |--------------------------------------------------------------------------
    */

    protected function paymentStatusValue(
        PaymentStatus|string $status
    ): string {
        return $status instanceof PaymentStatus
            ? $status->value
            : $status;
    }

    /*
    |--------------------------------------------------------------------------
    | Payment Method Value
    |--------------------------------------------------------------------------
    */

    protected function paymentMethodValue(
        mixed $method
    ): ?string {
        if ($method === null) {
            return null;
        }

        return is_object($method)
            && property_exists($method, 'value')
                ? $method->value
                : (string) $method;
    }

    /*
    |--------------------------------------------------------------------------
    | Enum / String Value
    |--------------------------------------------------------------------------
    */

    protected function enumOrStringValue(
        mixed $value
    ): ?string {
        if ($value === null) {
            return null;
        }

        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }

        $value = trim(
            (string) $value
        );

        return $value !== ''
            ? $value
            : null;
    }

    /*
    |--------------------------------------------------------------------------
    | Normalize Money
    |--------------------------------------------------------------------------
    */

    protected function normalizeMoney(
        mixed $value
    ): string {
        if (
            !function_exists('bcadd')
            || !function_exists('bccomp')
            || !function_exists('bcsub')
        ) {
            throw new RuntimeException(
                'BCMath extension is required for municipal payment calculations.'
            );
        }

        if ($value === null || $value === '') {
            return '0.0000';
        }

        if (
            is_array($value)
            || is_object($value)
            || is_bool($value)
        ) {
            throw new RuntimeException(
                'Invalid monetary value.'
            );
        }

        $value = trim(
            (string) $value
        );

        if (!preg_match(
            '/^-?\d+(?:\.\d{1,4})?$/',
            $value
        )) {
            throw new RuntimeException(
                'Invalid monetary value.'
            );
        }

        return bcadd(
            $value,
            '0',
            self::MONEY_SCALE
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Payment Log Context
    |--------------------------------------------------------------------------
    */

    protected function paymentLogContext(
        Payment $payment
    ): array {
        return [
            'payment_id' => $payment->id,
            'payment_number' => $payment->payment_number,
            'invoice_id' => $payment->invoice_id,
            'provider' => $this->nullableProviderValue(
                $payment->payment_provider
            ),
            'provider_reference' => $payment->provider_reference,
            'transaction_reference' => $payment->transaction_reference,
            'status' => $this->paymentStatusValue(
                $payment->status
            ),
            'verified_at' => $payment->verified_at?->toISOString(),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Find Payment
    |--------------------------------------------------------------------------
    */

    public function find(
        string $paymentId
    ): ?Payment {
        return Payment::query()
            ->with('onlineDetails')
            ->whereKey($paymentId)
            ->first();
    }
}