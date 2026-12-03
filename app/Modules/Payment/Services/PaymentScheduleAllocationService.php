<?php

namespace App\Modules\Payment\Services;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\PaymentSchedule;
use Illuminate\Support\Facades\DB;

class PaymentScheduleAllocationService
{
    /**
     * Recalculate schedule payments for the schedules referenced by an invoice.
     *
     * IMPORTANT:
     * Call this inside the same database transaction that completes the payment.
     */
    public function syncForInvoice(Invoice $invoice): void
    {
        $initialScheduleIds = InvoiceItem::query()
            ->where('invoice_id', $invoice->id)
            ->whereNotNull('payment_schedule_id')
            ->distinct()
            ->pluck('payment_schedule_id')
            ->filter()
            ->values();

        if ($initialScheduleIds->isEmpty()) {
            return;
        }

        /*
         * A schedule may have invoice items on more than one invoice.
         * Include every invoice linked to any affected schedule.
         */
        $invoiceIds = InvoiceItem::query()
            ->whereIn('payment_schedule_id', $initialScheduleIds)
            ->distinct()
            ->pluck('invoice_id')
            ->filter()
            ->unique()
            ->values();

        if ($invoiceIds->isEmpty()) {
            return;
        }

        /*
         * Lock affected schedules in a consistent order. This serializes
         * recalculations when different invoices pay the same schedule.
         */
        $schedules = PaymentSchedule::query()
            ->whereIn('id', $initialScheduleIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($schedules->isEmpty()) {
            return;
        }

        /*
         * Load ALL active invoice items for those invoices, not only
         * scheduled items. Non-scheduled items consume payment first when
         * they appear earlier in the invoice-item order.
         */
        $itemsByInvoice = InvoiceItem::query()
            ->whereIn('invoice_id', $invoiceIds)
            ->orderBy('invoice_id')
            ->orderBy('line_number')
            ->orderBy('id')
            ->get()
            ->groupBy('invoice_id');

        /*
         * Track the unpaid balance of each invoice item.
         * total_amount is the invoice-item amount used for allocation.
         */
        $itemBalances = [];

        foreach ($itemsByInvoice as $items) {
            foreach ($items as $item) {
                $itemBalances[$item->id] = $this->decimal($item->total_amount);
            }
        }

        /*
         * Process completed payments chronologically. This is important
         * for identifying which payment actually completed a schedule.
         */
        $payments = Payment::query()
            ->whereIn('invoice_id', $invoiceIds)
            ->where('status', 'COMPLETED')
            ->orderBy('verified_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $itemPositions = [];
        $schedulePaidAmounts = [];
        $schedulePaidAt = [];

        foreach ($schedules as $scheduleId => $schedule) {
            $schedulePaidAmounts[$scheduleId] = '0.0000';
            $schedulePaidAt[$scheduleId] = null;
        }

        foreach ($payments as $payment) {
            $remainingPayment = $this->decimal($payment->amount);

            if (bccomp($remainingPayment, '0.0000', 4) <= 0) {
                continue;
            }

            $invoiceId = $payment->invoice_id;
            $invoiceItems = $itemsByInvoice->get($invoiceId);

            if (!$invoiceItems || $invoiceItems->isEmpty()) {
                continue;
            }

            $itemPositions[$invoiceId] ??= 0;
            $position = &$itemPositions[$invoiceId];

            while (
                bccomp($remainingPayment, '0.0000', 4) > 0
                && $position < $invoiceItems->count()
            ) {
                $item = $invoiceItems->values()->get($position);
                $itemRemaining = $itemBalances[$item->id] ?? '0.0000';

                if (bccomp($itemRemaining, '0.0000', 4) <= 0) {
                    $position++;
                    continue;
                }

                $allocated = bccomp(
                    $remainingPayment,
                    $itemRemaining,
                    4
                ) < 0
                    ? $remainingPayment
                    : $itemRemaining;

                $itemBalances[$item->id] = bcsub(
                    $itemRemaining,
                    $allocated,
                    4
                );

                $remainingPayment = bcsub(
                    $remainingPayment,
                    $allocated,
                    4
                );

                $scheduleId = $item->payment_schedule_id;

                /*
                 * Only update schedules originally affected by this invoice.
                 * Other scheduled items still consume their proper share
                 * of the payment because they are included in item order.
                 */
                if ($scheduleId && isset($schedulePaidAmounts[$scheduleId])) {
                    $schedule = $schedules->get($scheduleId);
                    $scheduleDue = $this->decimal($schedule->amount_due);
                    $alreadyPaid = $schedulePaidAmounts[$scheduleId];

                    $scheduleRemaining = bcsub(
                        $scheduleDue,
                        $alreadyPaid,
                        4
                    );

                    if (bccomp($scheduleRemaining, '0.0000', 4) > 0) {
                        $scheduleAllocation = bccomp(
                            $allocated,
                            $scheduleRemaining,
                            4
                        ) < 0
                            ? $allocated
                            : $scheduleRemaining;

                        $newPaidAmount = bcadd(
                            $alreadyPaid,
                            $scheduleAllocation,
                            4
                        );

                        $schedulePaidAmounts[$scheduleId] = $newPaidAmount;

                        /*
                         * Record the payment that first brings this
                         * schedule to its full amount_due.
                         */
                        if (
                            $schedulePaidAt[$scheduleId] === null
                            && bccomp($newPaidAmount, $scheduleDue, 4) >= 0
                        ) {
                            $schedulePaidAt[$scheduleId] =
                                $payment->verified_at
                                ?? $payment->created_at;
                        }
                    }
                }

                if (bccomp($itemBalances[$item->id], '0.0000', 4) <= 0) {
                    $position++;
                }
            }

            unset($position);
        }

        /*
         * Persist the recalculated schedule balances and statuses.
         */
        foreach ($schedules as $scheduleId => $schedule) {
            $amountDue = $this->decimal($schedule->amount_due);
            $amountPaid = $schedulePaidAmounts[$scheduleId];

            if (bccomp($amountPaid, $amountDue, 4) >= 0) {
                $amountPaid = $amountDue;
                $status = 'PAID';
                $paidAt = $schedulePaidAt[$scheduleId];
            } elseif (bccomp($amountPaid, '0.0000', 4) > 0) {
                $status = 'PARTIALLY_PAID';
                $paidAt = null;
            } else {
                $status = 'PENDING';
                $paidAt = null;
            }

            $schedule->forceFill([
                'amount_paid' => $amountPaid,
                'status' => $status,
                'paid_at' => $paidAt,
            ])->save();
        }
    }

    /**
     * Normalize database decimal values for BCMath.
     */
    private function decimal(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 4);
    }
}