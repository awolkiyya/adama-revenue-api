<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Payment;
use App\Models\User;
use App\Modules\Payment\Services\PaymentAccessService;
use App\Policies\Concerns\ChecksHierarchy;

class PaymentPolicy
{
    use ChecksHierarchy;

    public function __construct(
        protected PaymentAccessService $paymentAccessService,
    ) {
    }

    /**
     * Determine whether the user can access payment management.
     *
     * Requires:
     * - payments.view
     * - At least one payment visibility permission.
     */
    public function viewAny(User $user): bool
    {
        return $this->hasPermission($user, 'payments.view')
            && (
                $this->hasPermission($user, 'payments.view_own')
                || $this->hasPermission($user, 'payments.view_any')
            );
    }

    /**
     * Determine whether the user can view a specific payment.
     *
     * Record-level authorization is enforced by PaymentAccessService.
     */
    public function view(User $user, Payment $payment): bool
    {
        if (! $this->hasPermission($user, 'payments.view')) {
            return false;
        }

        return $this->paymentAccessService
            ->queryFor($user)
            ->whereKey($payment->getKey())
            ->exists();
    }
}
