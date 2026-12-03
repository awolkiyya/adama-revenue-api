<?php

declare(strict_types=1);

namespace App\Modules\Payment\Services;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Jobs\SendPaymentNotificationJob;
use App\Models\BankTransferDetail;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\User;
use App\Modules\Payment\Notifications\PaymentNotificationService;
use App\Services\DocumentSequenceService;
use App\Services\Storage\StorageService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class BankTransferService
{
    protected const MONEY_SCALE = 4;

    protected const PAYABLE_INVOICE_STATUSES = [
        'ISSUED',
        'PARTIALLY_PAID',
        'OVERDUE',
    ];

    protected const VERIFICATION_PENDING = 'PENDING';

    protected const VERIFICATION_VERIFIED = 'VERIFIED';

    protected const VERIFICATION_REJECTED = 'REJECTED';

    protected const EVIDENCE_COLLECTION = 'BANK_TRANSFER_EVIDENCE';

    protected const EVIDENCE_VISIBILITY = 'private';

    protected const EVIDENCE_FOLDER = 'payment/bank-transfers/evidence';

    public function __construct(
        protected DocumentSequenceService $documentSequenceService,
        protected PaymentReceiptService $receiptService,
        protected StorageService $storageService,
        protected PaymentAccessService $paymentAccessService,
        protected PaymentScheduleAllocationService $paymentScheduleAllocationService,
    ) {
    }

    /**
     * Record a new bank-transfer payment.
     *
     * The invoice financial state is not changed until verification.
     */
    public function record(
        User $user,
        array $data,
        ?string $requestId = null,
    ): Payment {
        return DB::transaction(function () use (
            $user,
            $data,
            $requestId
        ): Payment {
            /*
             * 1. Lock and load invoice.
             */
            $invoice = Invoice::query()
                ->with('citizen')
                ->whereKey($data['invoice_id'] ?? null)
                ->lockForUpdate()
                ->first();

            if (!$invoice) {
                throw ValidationException::withMessages([
                    'invoice_id' => [
                        'The selected invoice does not exist.',
                    ],
                ]);
            }

            /*
             * 2. Validate invoice.
             */
            $this->validateInvoiceForPayment($invoice);

            /*
             * 3. Prevent multiple pending bank transfers.
             */
            $pendingPayment = Payment::query()
                ->where('invoice_id', $invoice->id)
                ->where(
                    'payment_method',
                    PaymentMethod::BANK_TRANSFER->value
                )
                ->where(
                    'status',
                    PaymentStatus::PENDING->value
                )
                ->lockForUpdate()
                ->first();

            if ($pendingPayment) {
                throw ValidationException::withMessages([
                    'invoice_id' => [
                        'This invoice already has a pending bank-transfer payment awaiting verification.',
                    ],
                ]);
            }

            /*
             * 4. Normalize payment amount.
             */
            $amount = $this->normalizeAmount(
                $data['amount'] ?? null
            );

            /*
             * 5. Calculate outstanding balance.
             */
            $outstanding = $this->calculateOutstandingAmount(
                $invoice
            );

            if (
                bccomp(
                    $amount,
                    $outstanding,
                    self::MONEY_SCALE
                ) > 0
            ) {
                Log::warning(
                    'Bank transfer overpayment rejected during recording.',
                    [
                        'request_id' => $requestId,
                        'invoice_id' => $invoice->id,
                        'payment_amount' => $amount,
                        'outstanding_amount' => $outstanding,
                        'money_scale' => self::MONEY_SCALE,
                        'user_id' => $user->id,
                    ]
                );

                throw ValidationException::withMessages([
                    'amount' => [
                        'The payment amount cannot exceed the outstanding invoice balance.',
                    ],
                ]);
            }

            /*
             * 6. Validate municipal bank account.
             */
            $bankAccountId = trim(
                (string) ($data['bank_account_id'] ?? '')
            );

            if ($bankAccountId === '') {
                throw ValidationException::withMessages([
                    'bank_account_id' => [
                        'A municipal bank account is required.',
                    ],
                ]);
            }

            $bankAccount = DB::table('bank_accounts')
                ->where('id', $bankAccountId)
                ->first();

            if (!$bankAccount) {
                throw ValidationException::withMessages([
                    'bank_account_id' => [
                        'The selected municipal bank account does not exist.',
                    ],
                ]);
            }

            if (
                isset($bankAccount->is_active)
                && !$bankAccount->is_active
            ) {
                throw ValidationException::withMessages([
                    'bank_account_id' => [
                        'The selected municipal bank account is inactive.',
                    ],
                ]);
            }

            /*
             * 7. Validate bank transfer reference.
             */
            $transferReference = trim(
                (string) ($data['transfer_reference'] ?? '')
            );

            if ($transferReference === '') {
                throw ValidationException::withMessages([
                    'transfer_reference' => [
                        'The bank transfer reference is required.',
                    ],
                ]);
            }

            $this->ensureTransferReferenceIsUnique(
                transferReference: $transferReference,
                bankAccountId: $bankAccountId,
            );

            /*
             * 8. Generate payment number and transaction reference.
             */
            $paymentNumber = $this->documentSequenceService->generate(
                sequenceType: 'payment',
            );

            $transactionReference =
                $this->generateTransactionReference();

            /*
             * 9. Create payment.
             */
            $payment = new Payment();

            $payment->payment_number = $paymentNumber;
            $payment->invoice_id = $invoice->id;
            $payment->citizen_id = $invoice->citizen_id;
            $payment->payment_method = PaymentMethod::BANK_TRANSFER;
            $payment->payment_source = 'OFFICE_RECORDED';
            $payment->status = PaymentStatus::PENDING;
            $payment->transaction_reference = $transactionReference;
            $payment->amount = $amount;
            $payment->currency = $invoice->currency ?? 'ETB';
            $payment->processed_by = $user->id;

            $payment->payer_name =
                $data['payer_name'] ?? $invoice->citizen?->name;

            $payment->payer_phone =
                $data['payer_phone'] ?? $invoice->citizen?->phone;

            $payment->failure_reason = null;
            $payment->metadata = $data['metadata'] ?? null;

            $payment->save();

            /*
             * 10. Create bank-transfer details.
             */
            $bankDetails = new BankTransferDetail();

            $bankDetails->payment_id = $payment->id;
            $bankDetails->bank_account_id = $bankAccountId;
            $bankDetails->transfer_reference = $transferReference;
            $bankDetails->transfer_date = $data['transfer_date'] ?? null;
            $bankDetails->sender_name = $data['sender_name'] ?? null;
            $bankDetails->sender_account = $data['sender_account'] ?? null;
            $bankDetails->verification_status = self::VERIFICATION_PENDING;
            $bankDetails->verified_by = null;
            $bankDetails->verified_at = null;
            $bankDetails->notes = $data['notes'] ?? null;

            $bankDetails->save();

            /*
             * 11. Store optional evidence.
             */
            $hasEvidence =
                isset($data['evidence'])
                && $data['evidence'] instanceof UploadedFile;

            if ($hasEvidence) {
                $this->storeEvidence(
                    file: $data['evidence'],
                    bankDetails: $bankDetails,
                    user: $user,
                );
            }

            /*
             * 12. Dispatch submission notification after commit.
             */
            $this->dispatchNotification(
                payment: $payment,
                notificationType:
                    PaymentNotificationService::BANK_TRANSFER_SUBMITTED,
            );

            /*
             * 13. Audit log.
             */
            Log::info(
                'Bank transfer payment recorded.',
                [
                    'request_id' => $requestId,
                    'payment_id' => $payment->id,
                    'payment_number' => $payment->payment_number,
                    'transaction_reference' => $payment->transaction_reference,
                    'transfer_reference' => $transferReference,
                    'invoice_id' => $invoice->id,
                    'amount' => $payment->amount,
                    'currency' => $payment->currency,
                    'payment_method' => PaymentMethod::BANK_TRANSFER->value,
                    'payment_source' => $payment->payment_source,
                    'status' => PaymentStatus::PENDING->value,
                    'verification_status' => self::VERIFICATION_PENDING,
                    'bank_account_id' => $bankAccountId,
                    'processed_by' => $user->id,
                    'has_evidence' => $hasEvidence,
                    'notification_type' =>
                        PaymentNotificationService::BANK_TRANSFER_SUBMITTED,
                ]
            );

            return $payment->fresh([
                'invoice',
                'citizen',
                'bankTransferDetails.bankAccount',
                'bankTransferDetails.files',
                'processedBy',
                'verifiedBy',
                'receipt.issuedBy',
            ]);
        });
    }

    /**
     * Verify a pending bank-transfer payment.
     *
     * PENDING -> COMPLETED
     * PENDING -> VERIFIED
     */
    public function verify(
        string $paymentId,
        User $user,
        ?string $verificationNotes = null,
        ?string $requestId = null,
    ): Payment {
        return DB::transaction(function () use (
            $paymentId,
            $user,
            $verificationNotes,
            $requestId
        ): Payment {
            /*
             * 1. Find payment reference.
             */
            $paymentReference = Payment::query()
                ->whereKey($paymentId)
                ->first();

            if (!$paymentReference) {
                throw (new ModelNotFoundException())
                    ->setModel(Payment::class, [$paymentId]);
            }

            $this->validateBankTransferPayment($paymentReference);

            /*
             * 2. Lock invoice first.
             */
            $invoice = Invoice::query()
                ->with('citizen')
                ->whereKey($paymentReference->invoice_id)
                ->lockForUpdate()
                ->first();

            if (!$invoice) {
                throw ValidationException::withMessages([
                    'invoice' => [
                        'The invoice associated with this payment does not exist.',
                    ],
                ]);
            }

            /*
             * 3. Lock payment second.
             */
            $payment = Payment::query()
                ->with([
                    'bankTransferDetails',
                    'bankTransferDetails.files',
                ])
                ->whereKey($paymentId)
                ->lockForUpdate()
                ->first();

            if (!$payment) {
                throw (new ModelNotFoundException())
                    ->setModel(Payment::class, [$paymentId]);
            }

            $this->validateBankTransferPayment($payment);

            /*
             * 4. Authorize before checking payment state or returning
             * an already-completed payment.
             */
            Gate::authorize('verify', $payment);

            /*
             * 5. Idempotent completion.
             *
             * Do not modify completed financial records on a retry.
             * Historical reconciliation is handled separately.
             */
            if ($this->isCompleted($payment)) {
                return $payment->fresh([
                    'invoice',
                    'citizen',
                    'bankTransferDetails.bankAccount',
                    'bankTransferDetails.files',
                    'processedBy',
                    'verifiedBy',
                    'receipt.issuedBy',
                ]);
            }

            /*
             * 6. Only pending payments can be verified.
             */
            if (!$this->isPending($payment)) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Only pending bank-transfer payments can be verified.',
                    ],
                ]);
            }

            /*
             * 7. Get bank-transfer details.
             */
            $bankDetails = $payment->bankTransferDetails;

            if (!$bankDetails) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Bank-transfer details were not found.',
                    ],
                ]);
            }

            /*
             * 8. Validate bank-transfer verification state.
             */
            if (
                $this->verificationStatus($bankDetails)
                !== self::VERIFICATION_PENDING
            ) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Only bank transfers pending verification can be verified.',
                    ],
                ]);
            }

            /*
             * 9. Revalidate invoice.
             */
            $this->validateInvoiceForPayment($invoice);

            /*
             * 10. Recheck outstanding balance.
             */
            $paymentAmount = $this->normalizeAmount(
                $payment->amount
            );

            $outstanding = $this->calculateOutstandingAmount(
                $invoice
            );

            if (
                bccomp(
                    $paymentAmount,
                    $outstanding,
                    self::MONEY_SCALE
                ) > 0
            ) {
                Log::warning(
                    'Bank transfer overpayment rejected during verification.',
                    [
                        'request_id' => $requestId,
                        'payment_id' => $payment->id,
                        'payment_number' => $payment->payment_number,
                        'invoice_id' => $invoice->id,
                        'payment_amount' => $paymentAmount,
                        'outstanding_amount' => $outstanding,
                        'money_scale' => self::MONEY_SCALE,
                        'verified_by' => $user->id,
                    ]
                );

                throw ValidationException::withMessages([
                    'payment' => [
                        'The bank transfer amount now exceeds the outstanding invoice balance.',
                    ],
                ]);
            }

            /*
             * 11. Mark bank transfer as verified.
             */
            $bankDetails->verification_status =
                self::VERIFICATION_VERIFIED;

            $bankDetails->verified_by = $user->id;
            $bankDetails->verified_at = now();

            if (
                $verificationNotes !== null
                && trim($verificationNotes) !== ''
            ) {
                $existingNotes = trim(
                    (string) ($bankDetails->notes ?? '')
                );

                $verificationNote = trim($verificationNotes);

                $bankDetails->notes = $existingNotes !== ''
                    ? $existingNotes . PHP_EOL . 'Verification: ' . $verificationNote
                    : 'Verification: ' . $verificationNote;
            }

            $bankDetails->save();

            /*
             * 12. Complete payment.
             */
            $payment->status = PaymentStatus::COMPLETED;
            $payment->verified_by = $user->id;
            $payment->verified_at = now();
            $payment->failure_reason = null;

            $payment->save();

            /*
             * 13. Create official receipt.
             */
            $receipt = $this->receiptService->create(
                payment: $payment,
                user: $user,
            );

            /*
             * 14. Recalculate invoice financial state.
             */
            $this->applyPaymentToInvoice($invoice);

            /*
             * 15. Synchronize payment schedules.
             *
             * This recalculates allocations from all completed payments.
             * It is executed inside this transaction, so invoice and
             * schedule financial changes commit or roll back together.
             */
            $this->paymentScheduleAllocationService->syncForInvoice(
                $invoice
            );

            /*
             * 16. Determine successful-payment notification.
             */
            $notificationType = $this->notificationTypeAfterPayment(
                $invoice
            );

            /*
             * 17. Dispatch successful-payment notification.
             */
            $this->dispatchNotification(
                payment: $payment,
                notificationType: $notificationType,
            );

            /*
             * 18. Audit log.
             */
            Log::info(
                'Bank transfer payment verified and completed.',
                [
                    'request_id' => $requestId,
                    'payment_id' => $payment->id,
                    'payment_number' => $payment->payment_number,
                    'transaction_reference' => $payment->transaction_reference,
                    'transfer_reference' => $bankDetails->transfer_reference,
                    'receipt_id' => $receipt->id,
                    'receipt_number' => $receipt->receipt_number,
                    'invoice_id' => $invoice->id,
                    'amount' => $paymentAmount,
                    'currency' => $payment->currency,
                    'payment_method' => PaymentMethod::BANK_TRANSFER->value,
                    'payment_source' => $payment->payment_source,
                    'status' => PaymentStatus::COMPLETED->value,
                    'verification_status' => self::VERIFICATION_VERIFIED,
                    'processed_by' => $payment->processed_by,
                    'verified_by' => $user->id,
                    'invoice_paid_amount' => $invoice->paid_amount,
                    'invoice_balance_due' => $invoice->balance_due,
                    'invoice_status' =>
                        $invoice->status?->value ?? $invoice->status,
                    'notification_type' => $notificationType,
                    'payment_schedule_sync' => 'COMPLETED',
                ]
            );

            return $payment->fresh([
                'invoice',
                'citizen',
                'bankTransferDetails.bankAccount',
                'bankTransferDetails.files',
                'processedBy',
                'verifiedBy',
                'receipt.issuedBy',
            ]);
        });
    }

    /**
     * Reject a pending bank-transfer payment.
     *
     * PENDING -> FAILED
     * PENDING -> REJECTED
     */
    public function reject(
        string $paymentId,
        User $user,
        string $reason,
        ?string $requestId = null,
    ): Payment {
        return DB::transaction(function () use (
            $paymentId,
            $user,
            $reason,
            $requestId
        ): Payment {
            /*
             * 1. Find payment reference.
             */
            $paymentReference = Payment::query()
                ->whereKey($paymentId)
                ->first();

            if (!$paymentReference) {
                throw (new ModelNotFoundException())
                    ->setModel(Payment::class, [$paymentId]);
            }

            $this->validateBankTransferPayment($paymentReference);

            /*
             * 2. Lock invoice first.
             */
            $invoice = Invoice::query()
                ->whereKey($paymentReference->invoice_id)
                ->lockForUpdate()
                ->first();

            if (!$invoice) {
                throw ValidationException::withMessages([
                    'invoice' => [
                        'The invoice associated with this payment does not exist.',
                    ],
                ]);
            }

            /*
             * 3. Lock payment second.
             */
            $payment = Payment::query()
                ->with([
                    'bankTransferDetails',
                    'bankTransferDetails.files',
                ])
                ->whereKey($paymentId)
                ->lockForUpdate()
                ->first();

            if (!$payment) {
                throw (new ModelNotFoundException())
                    ->setModel(Payment::class, [$paymentId]);
            }

            $this->validateBankTransferPayment($payment);

            /*
             * 4. Authorize before checking payment state.
             */
            Gate::authorize('reject', $payment);

            /*
             * 5. Completed payments cannot be rejected.
             */
            if ($this->isCompleted($payment)) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'A completed bank transfer cannot be rejected. Use the payment reversal process instead.',
                    ],
                ]);
            }

            /*
             * 6. Only pending payments can be rejected.
             */
            if (!$this->isPending($payment)) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Only pending bank-transfer payments can be rejected.',
                    ],
                ]);
            }

            /*
             * 7. Validate rejection reason.
             */
            $reason = trim($reason);

            if ($reason === '') {
                throw ValidationException::withMessages([
                    'reason' => [
                        'A rejection reason is required.',
                    ],
                ]);
            }

            /*
             * 8. Get bank-transfer details.
             */
            $bankDetails = $payment->bankTransferDetails;

            if (!$bankDetails) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Bank-transfer details were not found.',
                    ],
                ]);
            }

            if (
                $this->verificationStatus($bankDetails)
                !== self::VERIFICATION_PENDING
            ) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Only bank transfers pending verification can be rejected.',
                    ],
                ]);
            }

            /*
             * 9. Record rejection.
             *
             * The current migration does not have rejected_by,
             * rejected_at, or rejection_reason columns, so the
             * rejection reason is appended to notes.
             */
            $bankDetails->verification_status =
                self::VERIFICATION_REJECTED;

            $existingNotes = trim(
                (string) ($bankDetails->notes ?? '')
            );

            $rejectionNote = 'Rejection: ' . $reason;

            $bankDetails->notes = $existingNotes !== ''
                ? $existingNotes . PHP_EOL . $rejectionNote
                : $rejectionNote;

            $bankDetails->save();

            /*
             * 10. Mark payment as failed.
             */
            $payment->status = PaymentStatus::FAILED;
            $payment->failure_reason = $reason;

            $payment->save();

            /*
             * 11. Dispatch rejection notification.
             */
            $this->dispatchNotification(
                payment: $payment,
                notificationType:
                    PaymentNotificationService::BANK_TRANSFER_REJECTED,
            );

            /*
             * 12. Audit log.
             */
            Log::warning(
                'Bank transfer payment rejected.',
                [
                    'request_id' => $requestId,
                    'payment_id' => $payment->id,
                    'payment_number' => $payment->payment_number,
                    'transaction_reference' => $payment->transaction_reference,
                    'transfer_reference' => $bankDetails->transfer_reference,
                    'invoice_id' => $payment->invoice_id,
                    'amount' => $payment->amount,
                    'currency' => $payment->currency,
                    'payment_method' => PaymentMethod::BANK_TRANSFER->value,
                    'status' => PaymentStatus::FAILED->value,
                    'verification_status' => self::VERIFICATION_REJECTED,
                    'rejected_by' => $user->id,
                    'reason' => $reason,
                    'notification_type' =>
                        PaymentNotificationService::BANK_TRANSFER_REJECTED,
                ]
            );

            return $payment->fresh([
                'invoice',
                'citizen',
                'bankTransferDetails.bankAccount',
                'bankTransferDetails.files',
                'processedBy',
                'verifiedBy',
                'receipt.issuedBy',
            ]);
        });
    }

    /**
     * Find a bank-transfer payment the user is allowed to view.
     */
    public function find(
        string $paymentId,
        User $user,
    ): Payment {
        $payment = Payment::query()
            ->with([
                'invoice',
                'citizen',
                'bankTransferDetails.bankAccount',
                'bankTransferDetails.files',
                'processedBy',
                'verifiedBy',
                'receipt.issuedBy',
            ])
            ->whereKey($paymentId)
            ->first();

        if (!$payment) {
            throw (new ModelNotFoundException())
                ->setModel(Payment::class, [$paymentId]);
        }

        $this->validateBankTransferPayment($payment);

        Gate::authorize('view', $payment);

        return $payment;
    }

    /**
     * Get pending bank-transfer payments within the user's
     * permitted payment-access scope.
     */
    public function pending(
        User $user,
        int $perPage = 20,
    ): LengthAwarePaginator {
        $this->authorizeVerificationQueue($user);

        return $this->paymentAccessService
            ->queryFor($user)
            ->with([
                'invoice',
                'citizen',
                'bankTransferDetails.bankAccount',
                'bankTransferDetails.files',
                'processedBy',
            ])
            ->where(
                'payment_method',
                PaymentMethod::BANK_TRANSFER->value
            )
            ->where(
                'status',
                PaymentStatus::PENDING->value
            )
            ->whereHas(
                'bankTransferDetails',
                function ($query) {
                    $query->where(
                        'verification_status',
                        self::VERIFICATION_PENDING
                    );
                }
            )
            ->latest('created_at')
            ->paginate(min(max($perPage, 1), 100));
    }

    /**
     * Authorize access to the bank-transfer verification queue.
     */
    protected function authorizeVerificationQueue(
        User $user,
    ): void {
        if (!$user->can('payments.verify')) {
            throw new AuthorizationException(
                'You are not authorized to view pending bank-transfer payments.'
            );
        }
    }

    /**
     * Validate invoice payment eligibility.
     */
    protected function validateInvoiceForPayment(
        Invoice $invoice,
    ): void {
        $status = $this->invoiceStatus($invoice);

        if (
            !in_array(
                $status,
                self::PAYABLE_INVOICE_STATUSES,
                true
            )
        ) {
            if ($status === 'DRAFT') {
                throw ValidationException::withMessages([
                    'invoice_id' => [
                        'This invoice has not been issued and cannot receive a payment.',
                    ],
                ]);
            }

            if ($status === 'PAID') {
                throw ValidationException::withMessages([
                    'invoice_id' => [
                        'This invoice has already been fully paid.',
                    ],
                ]);
            }

            if ($status === 'CANCELLED') {
                throw ValidationException::withMessages([
                    'invoice_id' => [
                        'This invoice has been cancelled and cannot receive a payment.',
                    ],
                ]);
            }

            if ($status === 'VOID') {
                throw ValidationException::withMessages([
                    'invoice_id' => [
                        'This invoice has been voided and cannot receive a payment.',
                    ],
                ]);
            }

            throw ValidationException::withMessages([
                'invoice_id' => [
                    'This invoice is not currently payable.',
                ],
            ]);
        }

        $outstanding = $this->calculateOutstandingAmount($invoice);

        if (
            bccomp(
                $outstanding,
                '0.0000',
                self::MONEY_SCALE
            ) <= 0
        ) {
            throw ValidationException::withMessages([
                'invoice_id' => [
                    'This invoice has no outstanding balance.',
                ],
            ]);
        }
    }

    /**
     * Ensure the payment is a bank transfer.
     */
    protected function validateBankTransferPayment(
        Payment $payment,
    ): void {
        $method = strtoupper(
            (string) (
                $payment->payment_method?->value
                ?? $payment->payment_method
                ?? ''
            )
        );

        if ($method !== PaymentMethod::BANK_TRANSFER->value) {
            throw ValidationException::withMessages([
                'payment' => [
                    'The selected payment is not a bank transfer.',
                ],
            ]);
        }
    }

    /**
     * Ensure a bank transfer reference is unique for the
     * destination municipal bank account.
     */
    protected function ensureTransferReferenceIsUnique(
        string $transferReference,
        string $bankAccountId,
    ): void {
        $exists = BankTransferDetail::query()
            ->where('transfer_reference', $transferReference)
            ->where('bank_account_id', $bankAccountId)
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'transfer_reference' => [
                    'This bank transfer reference has already been submitted for the selected municipal bank account.',
                ],
            ]);
        }
    }

    /**
     * Calculate authoritative outstanding invoice balance.
     *
     * Only COMPLETED payments reduce the balance.
     */
    protected function calculateOutstandingAmount(
        Invoice $invoice,
    ): string {
        $invoiceTotal = $this->invoiceTotal($invoice);

        $completedAmount = Payment::query()
            ->where('invoice_id', $invoice->getKey())
            ->where(
                'status',
                PaymentStatus::COMPLETED->value
            )
            ->sum('amount');

        $completedAmount = $this->normalizeMoney(
            $completedAmount
        );

        if (
            bccomp(
                $completedAmount,
                $invoiceTotal,
                self::MONEY_SCALE
            ) >= 0
        ) {
            return '0.0000';
        }

        $outstanding = bcsub(
            $invoiceTotal,
            $completedAmount,
            self::MONEY_SCALE
        );

        if (
            bccomp(
                $outstanding,
                '0.0000',
                self::MONEY_SCALE
            ) < 0
        ) {
            return '0.0000';
        }

        return $outstanding;
    }

    /**
     * Get invoice total.
     */
    protected function invoiceTotal(
        Invoice $invoice,
    ): string {
        if ($invoice->total_amount === null) {
            throw new RuntimeException(
                'Unable to determine the invoice total amount.'
            );
        }

        return $this->normalizeMoney(
            $invoice->total_amount
        );
    }

    /**
     * Recalculate invoice financial state.
     *
     * Only COMPLETED payments are included.
     */
    protected function applyPaymentToInvoice(
        Invoice $invoice,
    ): void {
        $invoiceTotal = $this->invoiceTotal($invoice);

        $completedAmount = Payment::query()
            ->where('invoice_id', $invoice->getKey())
            ->where(
                'status',
                PaymentStatus::COMPLETED->value
            )
            ->sum('amount');

        $paidAmount = $this->normalizeMoney(
            $completedAmount
        );

        if (
            bccomp(
                $paidAmount,
                $invoiceTotal,
                self::MONEY_SCALE
            ) > 0
        ) {
            Log::error(
                'Completed payments exceed invoice total.',
                [
                    'invoice_id' => $invoice->id,
                    'invoice_total' => $invoiceTotal,
                    'paid_amount' => $paidAmount,
                    'money_scale' => self::MONEY_SCALE,
                ]
            );

            throw ValidationException::withMessages([
                'payment' => [
                    'Completed payments exceed the invoice total.',
                ],
            ]);
        }

        $balanceDue = bcsub(
            $invoiceTotal,
            $paidAmount,
            self::MONEY_SCALE
        );

        if (
            bccomp(
                $balanceDue,
                '0.0000',
                self::MONEY_SCALE
            ) < 0
        ) {
            $balanceDue = '0.0000';
        }

        $invoice->paid_amount = $paidAmount;
        $invoice->balance_due = $balanceDue;

        if (
            bccomp(
                $balanceDue,
                '0.0000',
                self::MONEY_SCALE
            ) === 0
        ) {
            $invoice->status = 'PAID';

            if ($invoice->paid_at === null) {
                $invoice->paid_at = now();
            }
        } else {
            $invoice->status = 'PARTIALLY_PAID';
            $invoice->paid_at = null;
        }

        $invoice->save();
    }

    /**
     * Determine which successful-payment SMS should be sent.
     */
    protected function notificationTypeAfterPayment(
        Invoice $invoice,
    ): string {
        $balanceDue = $this->normalizeMoney(
            $invoice->balance_due
        );

        if (
            bccomp(
                $balanceDue,
                '0.0000',
                self::MONEY_SCALE
            ) === 0
        ) {
            return PaymentNotificationService::PAYMENT_FULLY_PAID;
        }

        return PaymentNotificationService::PAYMENT_PARTIALLY_PAID;
    }

    /**
     * Dispatch a payment notification after database commit.
     */
    protected function dispatchNotification(
        Payment $payment,
        string $notificationType,
    ): void {
        SendPaymentNotificationJob::dispatch(
            paymentId: $payment->id,
            notificationType: $notificationType,
        )->afterCommit();

        Log::info(
            'Payment notification job dispatched.',
            [
                'payment_id' => $payment->id,
                'payment_number' => $payment->payment_number,
                'notification_type' => $notificationType,
                'queue' => 'payment-notifications',
                'after_commit' => true,
            ]
        );
    }

    /**
     * Store bank-transfer evidence.
     */
    protected function storeEvidence(
        UploadedFile $file,
        BankTransferDetail $bankDetails,
        User $user,
    ): void {
        if (!$file->isValid()) {
            throw ValidationException::withMessages([
                'evidence' => [
                    'The uploaded bank-transfer evidence is invalid.',
                ],
            ]);
        }

        $storedFile = $this->storageService->upload(
            uploadedFile: $file,
            folder: self::EVIDENCE_FOLDER,
            uploadedBy: $user->id,
            category: self::EVIDENCE_COLLECTION,
            visibility: self::EVIDENCE_VISIBILITY,
        );

        $this->storageService->attachToModel(
            file: $storedFile,
            model: $bankDetails,
        );
    }

    /**
     * Get bank-transfer verification status.
     */
    protected function verificationStatus(
        BankTransferDetail $details,
    ): string {
        return strtoupper(
            (string) (
                $details->verification_status?->value
                ?? $details->verification_status
                ?? ''
            )
        );
    }

    /**
     * Determine whether payment is pending.
     */
    protected function isPending(
        Payment $payment,
    ): bool {
        return $this->paymentStatus($payment)
            === PaymentStatus::PENDING->value;
    }

    /**
     * Determine whether payment is completed.
     */
    protected function isCompleted(
        Payment $payment,
    ): bool {
        return $this->paymentStatus($payment)
            === PaymentStatus::COMPLETED->value;
    }

    /**
     * Get normalized payment status.
     */
    protected function paymentStatus(
        Payment $payment,
    ): string {
        return strtoupper(
            (string) (
                $payment->status?->value
                ?? $payment->status
                ?? ''
            )
        );
    }

    /**
     * Get normalized invoice status.
     */
    protected function invoiceStatus(
        Invoice $invoice,
    ): string {
        return strtoupper(
            (string) (
                $invoice->status?->value
                ?? $invoice->status
                ?? ''
            )
        );
    }

    /**
     * Generate internal municipal transaction reference.
     */
    protected function generateTransactionReference(): string
    {
        return 'TXN-' . strtoupper(
            Str::ulid()->toBase32()
        );
    }

    /**
     * Normalize a positive payment amount.
     *
     * BCMath avoids binary floating-point arithmetic.
     */
    protected function normalizeAmount(
        mixed $amount,
    ): string {
        if ($amount === null || $amount === '') {
            throw ValidationException::withMessages([
                'amount' => [
                    'A payment amount is required.',
                ],
            ]);
        }

        if (
            is_array($amount)
            || is_object($amount)
            || is_bool($amount)
        ) {
            throw ValidationException::withMessages([
                'amount' => [
                    'The payment amount must be a valid decimal number.',
                ],
            ]);
        }

        $value = trim((string) $amount);

        if (!preg_match('/^\d+(?:\.\d+)?$/', $value)) {
            throw ValidationException::withMessages([
                'amount' => [
                    'The payment amount must be a valid decimal number.',
                ],
            ]);
        }

        $decimalPosition = strpos($value, '.');

        if (
            $decimalPosition !== false
            && strlen($value) - $decimalPosition - 1 > self::MONEY_SCALE
        ) {
            throw ValidationException::withMessages([
                'amount' => [
                    'The payment amount may have up to four decimal places.',
                ],
            ]);
        }

        if (
            bccomp(
                $value,
                '0',
                self::MONEY_SCALE
            ) <= 0
        ) {
            throw ValidationException::withMessages([
                'amount' => [
                    'The payment amount must be greater than zero.',
                ],
            ]);
        }

        return bcadd(
            $value,
            '0',
            self::MONEY_SCALE
        );
    }

    /**
     * Normalize a monetary value where zero is allowed.
     */
    protected function normalizeMoney(
        mixed $amount,
    ): string {
        if ($amount === null || $amount === '') {
            return '0.0000';
        }

        if (
            is_array($amount)
            || is_object($amount)
            || is_bool($amount)
        ) {
            throw new RuntimeException(
                'Invalid monetary value.'
            );
        }

        $value = trim((string) $amount);

        if (!preg_match('/^-?\d+(?:\.\d+)?$/', $value)) {
            throw new RuntimeException(
                'Invalid monetary value.'
            );
        }

        $decimalPosition = strpos($value, '.');

        if (
            $decimalPosition !== false
            && strlen($value) - $decimalPosition - 1 > self::MONEY_SCALE
        ) {
            throw new RuntimeException(
                'Monetary value exceeds the supported decimal precision.'
            );
        }

        return bcadd(
            $value,
            '0',
            self::MONEY_SCALE
        );
    }
}
