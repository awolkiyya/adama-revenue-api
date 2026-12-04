<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\LeaseAmendment;
use App\Models\User;

class LeaseAmendmentPolicy
{
    private const DRAFT = 'DRAFT';
    private const PENDING_APPROVAL = 'PENDING_APPROVAL';
    private const APPROVED = 'APPROVED';

    /**
     * View the lease amendment listing.
     *
     * Permission: lease_amendments.view
     */
    public function viewAny(User $user): bool
    {
        return $this->hasPermission(
            $user,
            'lease_amendments.view'
        );
    }

    /**
     * View an individual lease amendment.
     *
     * Permission: lease_amendments.view
     */
    public function view(
        User $user,
        LeaseAmendment $leaseAmendment
    ): bool {
        return $this->hasPermission(
            $user,
            'lease_amendments.view'
        );
    }

    /**
     * Create a lease amendment.
     *
     * Permission: lease_amendments.create
     */
    public function create(User $user): bool
    {
        return $this->hasPermission(
            $user,
            'lease_amendments.create'
        );
    }

    /**
     * Update a draft lease amendment.
     *
     * Permission: lease_amendments.update
     */
    public function update(
        User $user,
        LeaseAmendment $leaseAmendment
    ): bool {
        return $this->hasPermission(
            $user,
            'lease_amendments.update'
        ) && $leaseAmendment->status === self::DRAFT;
    }

    /**
     * Submit a draft amendment for approval.
     *
     * Permission: lease_amendments.submit
     */
    public function submit(
        User $user,
        LeaseAmendment $leaseAmendment
    ): bool {
        return $this->hasPermission(
            $user,
            'lease_amendments.submit'
        ) && $leaseAmendment->status === self::DRAFT;
    }

    /**
     * Approve a pending amendment.
     *
     * Permission: lease_amendments.approve
     */
    public function approve(
        User $user,
        LeaseAmendment $leaseAmendment
    ): bool {
        return $this->hasPermission(
            $user,
            'lease_amendments.approve'
        ) && $leaseAmendment->status === self::PENDING_APPROVAL;
    }

    /**
     * Reject a pending amendment.
     *
     * Permission: lease_amendments.reject
     */
    public function reject(
        User $user,
        LeaseAmendment $leaseAmendment
    ): bool {
        return $this->hasPermission(
            $user,
            'lease_amendments.reject'
        ) && $leaseAmendment->status === self::PENDING_APPROVAL;
    }

    /**
     * Apply an approved amendment.
     *
     * Permission: lease_amendments.apply
     */
    public function apply(
        User $user,
        LeaseAmendment $leaseAmendment
    ): bool {
        return $this->hasPermission(
            $user,
            'lease_amendments.apply'
        ) && $leaseAmendment->status === self::APPROVED;
    }

    /**
     * Cancel an eligible amendment.
     *
     * Permission: lease_amendments.cancel
     */
    public function cancel(
        User $user,
        LeaseAmendment $leaseAmendment
    ): bool {
        return $this->hasPermission(
            $user,
            'lease_amendments.cancel'
        ) && in_array(
            $leaseAmendment->status,
            [
                self::DRAFT,
                self::PENDING_APPROVAL,
                self::APPROVED,
            ],
            true
        );
    }

    /**
     * View amendment history.
     *
     * Permission: lease_amendments.view_history
     */
    public function viewHistory(
        User $user,
        LeaseAmendment $leaseAmendment
    ): bool {
        return $this->hasPermission(
            $user,
            'lease_amendments.view_history'
        );
    }

    /**
     * Centralized API guard permission check.
     */
    protected function hasPermission(
        User $user,
        string $permission
    ): bool {
        return $user->hasPermissionTo(
            $permission,
            'api'
        );
    }
}
