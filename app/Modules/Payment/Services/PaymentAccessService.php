<?php

declare(strict_types=1);

namespace App\Modules\Payment\Services;

use App\Models\Payment;
use App\Models\User;
use App\Services\Authorization\AdministrativeScopeService;
use App\Services\Authorization\SectorAccessService;
use Illuminate\Database\Eloquent\Builder;

class PaymentAccessService
{
    public function __construct(
        protected AdministrativeScopeService $administrativeScopeService,
        protected SectorAccessService $sectorAccessService,
    ) {
    }

    /**
     * Return payments accessible to the authenticated user.
     *
     * Access rules:
     *
     * - payments.view-own:
     *   Payments personally processed by the authenticated user.
     *
     * - payments.view-any:
     *   Payments within the user's administrative and sector scope.
     *
     * - Both permissions:
     *   Own payments OR payments within authorized scope.
     *
     * Payments without invoices are never included.
     */
    public function queryFor(User $user): Builder
    {
        $canViewOwn = $user->can('payments.view-own');
        $canViewAny = $user->can('payments.view-any');

        /**
         * No visibility permission means no payment access.
         */
        if (! $canViewOwn && ! $canViewAny) {
            return Payment::query()->whereRaw('1 = 0');
        }

        /**
         * Own payments only.
         */
        if ($canViewOwn && ! $canViewAny) {
            return Payment::query()
                ->whereHas('invoice')
                ->where('payments.processed_by', $user->id);
        }

        /**
         * Payments within administrative and sector scope only.
         */
        if (! $canViewOwn && $canViewAny) {
            return $this->authorizedScopeQuery($user);
        }

        /**
         * Both permissions:
         *
         * Own payments OR payments within authorized scope.
         *
         * The invoice requirement applies to BOTH branches.
         */
        return Payment::query()
            ->whereHas('invoice')
            ->where(function (Builder $query) use ($user) {
                $query
                    ->where('payments.processed_by', $user->id)
                    ->orWhereIn(
                        'payments.id',
                        $this->authorizedScopeQuery($user)
                            ->select('payments.id')
                    );
            });
    }

    /**
     * Return payments within the user's authorized
     * administrative and sector scope.
     *
     * Authorization is inherited from:
     *
     * - AdministrativeScopeService
     * - SectorAccessService
     *
     * Assessment-associated service restrictions are enforced
     * for non-global users.
     */
    protected function authorizedScopeQuery(User $user): Builder
    {
        return Payment::query()
            ->whereHas('invoice', function (Builder $invoiceQuery) use ($user) {

                /**
                 * Apply administrative hierarchy restrictions.
                 *
                 * SYSTEM_ADMIN receives global scope through
                 * AdministrativeScopeService.
                 */
                $this->administrativeScopeService
                    ->applyAdministrativeScope(
                        $invoiceQuery,
                        $user,
                        'invoices.administrative_unit_id'
                    );

                /**
                 * Non-global users must also satisfy sector
                 * and assessment service restrictions.
                 *
                 * Direct-collection invoices without assessments
                 * remain accessible within administrative scope.
                 */
                if (! $this->sectorAccessService->isGlobalUser($user)) {
                    $invoiceQuery->where(function (Builder $query) use ($user) {
                        $query
                            ->whereNull('invoices.assessment_id')
                            ->orWhereHas(
                                'assessment',
                                function (Builder $assessmentQuery) use ($user) {
                                    $this->sectorAccessService
                                        ->scopeAssessmentsForUser(
                                            $assessmentQuery,
                                            $user,
                                            requireAllServices: true
                                        );
                                }
                            );
                    });
                }
            });
    }
}
