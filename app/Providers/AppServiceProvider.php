<?php

namespace App\Providers;

use App\Domain\BusinessPermits\LocalPermitSimulation;
use App\Domain\BusinessPermits\PermitOrderWorkflow;
use App\Domain\BusinessPermits\XChangePartnerClient;
use App\View\Composers\MunicipalCatalogComposer;
use Barryvdh\Debugbar\Facades\Debugbar;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        if (LocalPermitSimulation::enabledForLocalStorefront()) {
            $this->app->bind(XChangePartnerClient::class, LocalPermitSimulation::class);
        }

        $allowedIPs = array_map('trim', explode(',', config('app.debug_allowed_ips', '')));

        $allowedIPs = array_filter($allowedIPs);

        if (empty($allowedIPs)) {
            return;
        }

        if (in_array(Request::ip(), $allowedIPs)) {
            Debugbar::enable();
        } else {
            Debugbar::disable();
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen('bagisto.admin.layout.body.after', function ($views): void {
            if (request()->boolean('permit_tour') && request()->routeIs(
                'admin.permit-commissioning.guide', 'admin.catalog.products.index',
                'admin.permit-commissioning.fees.edit', 'admin.permit-commissioning.fees.calculate',
            )) {
                $views->addTemplate('business-permits.native-tour');
            }
        });

        Event::listen('bagisto.admin.dashboard.overall_details.before', function ($views): void {
            if (auth('admin')->check()) {
                $views->addTemplate('business-permits.staff-queue-alerts');
            }
        });

        Event::listen('bagisto.shop.customers.account.profile.edit_button.before', function ($views): void {
            if (auth('customer')->check()) {
                $views->addTemplate('business-permits.customer-inbox-alert');
            }
        });

        Event::listen('sales.invoice.save.*', function (string $event, array $payload): void {
            if ($event === 'sales.invoice.save.before') {
                app(PermitOrderWorkflow::class)->checkInvoiceRequest($payload);
            }
        });
        config()->set('acl', array_merge(config('acl', []), [[
            'key' => 'permit-maintenance', 'name' => 'Maintain permit offices and staff assignments',
            'route' => [
                'admin.permit-maintenance.offices', 'admin.permit-maintenance.offices.create', 'admin.permit-maintenance.offices.update', 'admin.permit-maintenance.offices.delegation',
                'admin.permit-maintenance.assignments', 'admin.permit-maintenance.assignments.role', 'admin.permit-maintenance.assignments.office',
            ],
            'sort' => 8,
        ]]));
        config()->set('menu.admin', array_merge(config('menu.admin', []), [[
            'key' => 'permit-maintenance', 'name' => 'Permit Offices', 'route' => 'admin.permit-maintenance.offices',
            'sort' => 25, 'icon' => 'icon-settings',
        ]]));

        config()->set('acl', array_merge(config('acl', []), [[
            'key' => 'permit-commissioning', 'name' => 'Permit workflow commissioning',
            'route' => [
                'admin.permit-commissioning.show',
                'admin.permit-commissioning.guide',
                'admin.permit-commissioning.guide.walkthrough',
                'admin.permit-commissioning.guide.walkthrough.view',
                'admin.permit-commissioning.guide.walkthrough.frame',
                'admin.permit-commissioning.guide.walkthrough.input',
                'admin.permit-commissioning.walkthrough-scripts.index',
                'admin.permit-commissioning.walkthrough-scripts.preview',
                'admin.permit-commissioning.walkthrough-scripts.launch',
                'admin.permit-commissioning.building.publish',
                'admin.permit-commissioning.excavation.publish',
                'admin.permit-commissioning.service.publish',
                'admin.permit-classifications.index',
                'admin.permit-classifications.store',
                'admin.permit-classifications.template',
                'admin.permit-classifications.preview',
                'admin.permit-classifications.import',
                'admin.permit-classifications.update',
                'admin.permit-classifications.retire',
                'admin.permit-commissioning.questions.show',
                'admin.permit-commissioning.questions.preview',
                'admin.permit-commissioning.questions.review',
                'admin.permit-commissioning.questions.publish',
                'admin.permit-commissioning.questions.select',
                'admin.permit-commissioning.review',
                'admin.permit-commissioning.publish',
                'admin.permit-commissioning.rule-preview',
                'admin.permit-commissioning.prior-permits.show',
                'admin.permit-commissioning.prior-permits.preview',
                'admin.permit-commissioning.prior-permits.apply',
                'admin.permit-commissioning.prior-permits.match.preview',
                'admin.permit-commissioning.prior-permits.match.approve',
                'admin.permit-commissioning.renewal-fees.show',
                'admin.permit-commissioning.renewal-fees.preview',
                'admin.permit-commissioning.renewal-fees.publish',
                'admin.permit-commissioning.fees.edit',
                'admin.permit-commissioning.fees.review',
                'admin.permit-commissioning.fixed-fees.review',
                'admin.permit-commissioning.fixed-fees.publish',
                'admin.permit-commissioning.fixed-fees.select',
                'admin.permit-commissioning.fees.calculate',
                'admin.permit-commissioning.rules.review',
                'admin.permit-commissioning.rules.publish',
                'admin.permit-commissioning.pilot.activate',
                'admin.permit-commissioning.pilot.deactivate',
                'admin.permit-commissioning.templates.index',
                'admin.permit-commissioning.templates.ipil-merge',
                'admin.permit-commissioning.templates.ipil-draft',
                'admin.permit-commissioning.templates.ipil-artwork',
                'admin.permit-commissioning.templates.store',
                'admin.permit-commissioning.templates.preview',
                'admin.permit-commissioning.templates.publish',
                'admin.permit-commissioning.templates.select',
                'admin.permit-commissioning.definitions.index',
                'admin.permit-commissioning.definitions.create',
                'admin.permit-commissioning.definitions.store',
                'admin.permit-commissioning.definitions.preview',
                'admin.permit-commissioning.definitions.show',
                'admin.permit-commissioning.definitions.publish',
                'admin.permit-starters.show',
                'admin.permit-starters.preview',
                'admin.permit-starters.import',
            ],
            'sort' => 7,
        ]]));
        config()->set('menu.admin', array_merge(config('menu.admin', []), [[
            'key' => 'permit-commissioning', 'name' => 'Permit Workflow', 'route' => 'admin.permit-commissioning.show',
            'sort' => 24, 'icon' => 'icon-settings',
        ]]));

        config()->set('acl', array_merge(config('acl', []), [[
            'key' => 'business-permits',
            'name' => 'Business permit review',
            'route' => ['admin.business-permits.index', 'admin.business-permits.show', 'admin.business-permits.review', 'admin.business-permits.building-document', 'admin.business-permits.offices', 'admin.business-permits.offices.update', 'admin.business-permits.office-inbox'],
            'sort' => 2,
        ]]));

        config()->set('acl', array_merge(config('acl', []), [[
            'key' => 'permit-assessments',
            'name' => 'Permit assessment',
            'route' => ['admin.permit-assessments.index', 'admin.permit-assessments.start', 'admin.permit-assessments.show', 'admin.permit-assessments.lines.add', 'admin.permit-assessments.lines.void', 'admin.permit-assessments.lines.receipt-group', 'admin.permit-assessments.renewal-correction', 'admin.permit-assessments.submit'],
            'sort' => 3,
        ]]));

        config()->set('acl', array_merge(config('acl', []), [
            ['key' => 'permit-assessments.verify', 'name' => 'Verify assessment', 'route' => 'admin.permit-assessments.verify', 'sort' => 1],
            ['key' => 'permit-assessments.approve', 'name' => 'Approve assessment', 'route' => 'admin.permit-assessments.approve', 'sort' => 2],
        ]));

        config()->set('acl', array_merge(config('acl', []), [[
            'key' => 'permit-payments', 'name' => 'Manage permit payments', 'route' => ['admin.permit-payments.prepare', 'admin.permit-payments.reconcile'], 'sort' => 4,
        ]]));

        config()->set('acl', array_merge(config('acl', []), [[
            'key' => 'permit-treasury', 'name' => 'Permit treasury', 'route' => ['admin.permit-treasury.index', 'admin.permit-treasury.reconciliation', 'admin.permit-treasury.exceptions', 'admin.permit-treasury.show', 'admin.permit-treasury.recheck', 'admin.permit-treasury.collect', 'admin.permit-treasury.receipt', 'admin.permit-treasury.renewal-correction', 'admin.permit-treasury.building-correction', 'admin.permit-treasury.excavation-correction', 'admin.permit-treasury.service.correction', 'admin.permit-treasury.service.reconcile', 'admin.permit-treasury.renewal-payment.reconcile', 'admin.permit-treasury.building-payment.reconcile', 'admin.permit-treasury.excavation-payment.reconcile', 'admin.permit-treasury.renewal-decrease.resolve', 'admin.permit-treasury.renewal-supplement.qr', 'admin.permit-treasury.renewal-supplement.reconcile', 'admin.permit-treasury.renewal-supplement.receipt'], 'sort' => 5,
        ]]));

        config()->set('acl', array_merge(config('acl', []), [
            ['key' => 'permit-release', 'name' => 'View permit release', 'route' => ['admin.permit-release.index', 'admin.permit-release.show', 'admin.permit-release.document'], 'sort' => 6],
            ['key' => 'permit-release.authorize', 'name' => 'Record permit authorization', 'route' => 'admin.permit-release.authorize', 'sort' => 1],
            ['key' => 'permit-release.issue', 'name' => 'Issue permit', 'route' => 'admin.permit-release.issue', 'sort' => 2],
            ['key' => 'permit-release.release', 'name' => 'Record permit release', 'route' => 'admin.permit-release.release', 'sort' => 2],
        ]));

        config()->set('menu.admin', array_merge(config('menu.admin', []), [[
            'key' => 'permit-release', 'name' => 'Permit release', 'route' => 'admin.permit-release.index', 'sort' => 23, 'icon' => 'icon-sales',
        ]]));

        config()->set('menu.admin', array_merge(config('menu.admin', []), [[
            'key' => 'permit-treasury', 'name' => 'Permit treasury', 'route' => 'admin.permit-treasury.index', 'sort' => 22, 'icon' => 'icon-sales',
        ]]));

        config()->set('menu.admin', array_merge(config('menu.admin', []), [[
            'key' => 'permit-assessments', 'name' => 'Permit assessments', 'route' => 'admin.permit-assessments.index', 'sort' => 21, 'icon' => 'icon-sales',
        ]]));

        config()->set('menu.admin', array_merge(config('menu.admin', []), [[
            'key' => 'business-permits',
            'name' => 'Business permits',
            'route' => 'admin.business-permits.index',
            'sort' => 20,
            'icon' => 'icon-sales',
        ]]));

        View::addNamespace('bagisto-shop-original', base_path('packages/Webkul/Shop/src/Resources/views/products'));

        View::composer('shop::home.index', MunicipalCatalogComposer::class);

        ParallelTesting::setUpTestDatabase(function (string $database, int $token) {
            Artisan::call('db:seed');
        });
    }
}
