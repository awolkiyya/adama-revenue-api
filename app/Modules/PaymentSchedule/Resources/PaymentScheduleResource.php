
<?php

namespace App\Modules\PaymentSchedule\Resources;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PaymentScheduleResource extends JsonResource
{
    /**
     * Transform the payment schedule into an API response.
     */
    public function toArray(Request $request): array
    {
        return [
            /*
            |--------------------------------------------------------------------------
            | IDENTIFICATION
            |--------------------------------------------------------------------------
            */

            'id' => $this->id,

            'assessmentServiceId' =>
                $this->assessment_service_id,

            'installmentNumber' =>
                $this->installment_number,

            /*
            |--------------------------------------------------------------------------
            | APPLIED RULE SNAPSHOT
            |--------------------------------------------------------------------------
            |
            | Historical percentage applied when this schedule
            | was generated.
            |
            | This value must not be recalculated from the current
            | revenue-code payment schedule configuration.
            |
            */

            'rulePercentage' =>
                $this->rule_percentage,

            /*
            |--------------------------------------------------------------------------
            | PAYMENT OBLIGATION
            |--------------------------------------------------------------------------
            |
            | The persisted schedule amounts are authoritative.
            |
            | This resource does not calculate:
            | - Tariffs
            | - Installment percentages
            | - Penalties
            | - Interest
            | - Discounts
            | - Payment allocations
            |
            */

            'dueDate' =>
                $this->due_date?->toDateString(),

            'amountDue' =>
                $this->amount_due,

            'amountPaid' =>
                $this->amount_paid,

            'remainingAmount' =>
                $this->remainingAmount(),

            /*
            |--------------------------------------------------------------------------
            | STATUS
            |--------------------------------------------------------------------------
            */

            'status' =>
                $this->status?->value ?? $this->status,

            'paidAt' =>
                $this->paid_at?->toISOString(),

            /*
            |--------------------------------------------------------------------------
            | INVOICE
            |--------------------------------------------------------------------------
            |
            | Relationship:
            |
            | PaymentSchedule
            |      |
            |      v
            | InvoiceItem.payment_schedule_id
            |      |
            |      v
            | Invoice
            |
            | Invoice information is included only when invoiceItems
            | has been eager-loaded.
            |
            | If multiple invoice items reference this schedule,
            | the latest associated invoice is returned.
            |
            */

            'invoice' => $this->when(
                $this->relationLoaded('invoiceItems'),
                fn () => $this->invoiceSummary()
            ),

            /*
            |--------------------------------------------------------------------------
            | SYSTEM
            |--------------------------------------------------------------------------
            */

            'createdAt' =>
                $this->created_at?->toISOString(),

            'updatedAt' =>
                $this->updated_at?->toISOString(),
        ];
    }

    /**
     * Return the latest associated invoice summary.
     *
     * This method only reads already-loaded relationships.
     * It does not trigger additional database queries.
     */
    protected function invoiceSummary(): ?array
    {
        $invoiceItem = $this->invoiceItems
            ->filter(
                fn ($item) => $item->invoice !== null
            )
            ->sortByDesc(
                fn ($item) => $item->invoice->created_at
            )
            ->first();

        $invoice = $invoiceItem?->invoice;

        if (! $invoice) {
            return null;
        }

        return [
            'id' =>
                $invoice->id,

            'invoiceNumber' =>
                $invoice->invoice_number,

            'status' =>
                $invoice->status?->value ?? $invoice->status,
        ];
    }

    /**
     * Calculate the unpaid principal remaining on this schedule.
     *
     * Formula:
     *
     * remainingAmount = amountDue - amountPaid
     *
     * This calculation:
     * - Uses decimal arithmetic.
     * - Preserves four decimal places.
     * - Does not return negative remaining balances.
     *
     * It does not include:
     * - Penalties
     * - Interest
     * - Discounts
     *
     * Those belong to the financial/billing layer.
     */
    protected function remainingAmount(): string
    {
        $amountDue = BigDecimal::of(
            $this->amount_due ?? '0'
        );

        $amountPaid = BigDecimal::of(
            $this->amount_paid ?? '0'
        );

        $remaining = $amountDue->minus($amountPaid);

        if ($remaining->isNegative()) {
            $remaining = BigDecimal::zero();
        }

        return (string) $remaining->toScale(
            4,
            RoundingMode::HALF_UP
        );
    }
}
