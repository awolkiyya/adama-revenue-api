<?php

namespace App\Providers;

use App\Models\CashReconciliation;
use App\Models\InterestRule;
use App\Models\LeaseAmendment;
use App\Models\MeasurementUnit;
use App\Models\Payment;
use App\Models\PenaltyRule;
use App\Models\RevenueCategory;
use App\Models\RevenueService;
use App\Models\Role;
use App\Models\ServiceAccessRule;

use App\Policies\CashReconciliationPolicy;
use App\Policies\InterestRulePolicy;
use App\Policies\LeaseAmendmentPolicy;
use App\Policies\MeasurementUnitPolicy;
use App\Policies\PaymentPolicy;
use App\Policies\PenaltyRulePolicy;
use App\Policies\PermissionPolicy;
use App\Policies\RevenueCategoryPolicy;
use App\Policies\RevenueServicePolicy;
use App\Policies\RolePolicy;
use App\Policies\ServiceAccessRulePolicy;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

use Spatie\Permission\Models\Permission;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Schema::defaultStringLength(191);

        /*
        |--------------------------------------------------------------------------
        | Force HTTPS for Staging and Production
        |--------------------------------------------------------------------------
        */

        if (app()->environment(['staging', 'production'])) {
            URL::forceScheme('https');
        }

        /*
        |--------------------------------------------------------------------------
        | Authorization Policies
        |--------------------------------------------------------------------------
        */

        Gate::policy(Role::class, RolePolicy::class);

        Gate::policy(Permission::class, PermissionPolicy::class);

        Gate::policy(MeasurementUnit::class, MeasurementUnitPolicy::class);

        Gate::policy(RevenueCategory::class, RevenueCategoryPolicy::class);

        Gate::policy(RevenueService::class, RevenueServicePolicy::class);

        Gate::policy(ServiceAccessRule::class, ServiceAccessRulePolicy::class);

        Gate::policy(PenaltyRule::class, PenaltyRulePolicy::class);

        Gate::policy(InterestRule::class, InterestRulePolicy::class);

        Gate::policy(LeaseAmendment::class, LeaseAmendmentPolicy::class);

        Gate::policy(CashReconciliation::class, CashReconciliationPolicy::class);

        Gate::policy(Payment::class, PaymentPolicy::class);

        /*
        |--------------------------------------------------------------------------
        | Login Rate Limiting
        |--------------------------------------------------------------------------
        */

        RateLimiter::for('login', function (Request $request) {

            $email = Str::lower(
                trim(
                    (string) $request->input('email')
                )
            );

            $ip = $request->ip();

            return [

                // Maximum 10 login requests per minute from one IP.
                Limit::perMinute(10)
                    ->by("login-ip:{$ip}"),

                // Maximum 5 login requests per minute for one account.
                Limit::perMinute(5)
                    ->by("login-account:{$email}"),
            ];
        });
    }
}
