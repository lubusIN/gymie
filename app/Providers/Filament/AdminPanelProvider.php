<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Settings;
use App\Filament\Resources\Attendances\AttendanceResource;
use App\Filament\Resources\CommunicationDeliveries\CommunicationDeliveryResource;
use App\Filament\Resources\CommunicationTemplates\CommunicationTemplateResource;
use App\Filament\Resources\Enquiries\EnquiryResource;
use App\Filament\Resources\Enquiries\Pages\ViewEnquiry;
use App\Filament\Resources\Expenses\ExpenseResource;
use App\Filament\Resources\FollowUps\FollowUpResource;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Plans\PlanResource;
use App\Filament\Resources\Services\ServiceResource;
use App\Filament\Resources\StaffLeaves\StaffLeaveResource;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\UserResource;
use App\Http\Middleware\RedirectToWorkspaceSetup;
use App\Http\Middleware\SetAppLocale;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Filament\Auth\Pages\Login;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset;
use Filament\Auth\Pages\PasswordReset\ResetPassword;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Livewire\Livewire;

/**
 * Filament panel provider for the main admin panel.
 */
class AdminPanelProvider extends PanelProvider
{
    /**
     * Configure the panel.
     */
    public function panel(Panel $panel): Panel
    {
        return $this->basePanel($panel)
            ->navigation(fn (NavigationBuilder $builder) => $this->buildNavigation($builder));
    }

    /**
     * Configure the base panel options.
     */
    public function basePanel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('/')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->login()
            ->passwordReset()
            ->brandName('Gymie')
            ->brandLogo(fn (): string|HtmlString => $this->isAuthenticationPage()
                ? new HtmlString(view('filament.auth.logo')->render())
                : '/images/logo.svg')
            ->darkModeBrandLogo(fn (): ?string => $this->isAuthenticationPage() ? null : '/images/logo-dark-mode.svg')
            ->brandLogoHeight(fn (): string => $this->isAuthenticationPage() ? '3rem' : '2.5rem')
            ->favicon('/images/favicon.svg')
            ->unsavedChangesAlerts()
            ->colors($this->colors())
            ->darkMode(false)
            ->defaultThemeMode(ThemeMode::Light)
            ->sidebarWidth('13.25rem')
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Dashboard::class,
                Settings::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([])
            ->plugins([FilamentShieldPlugin::make()
                ->navigationIcon(fn (): null => null)
                ->activeNavigationIcon(fn (): null => null)])
            ->middleware([
                SetAppLocale::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                RedirectToWorkspaceSetup::class,
            ])
            ->databaseNotifications()
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->globalSearchFieldKeyBindingSuffix()
            ->renderHook(
                PanelsRenderHook::PAGE_HEADER_HEADING_BEFORE,
                function (): View|string {
                    $page = Livewire::current();

                    if (! is_object($page) || in_array($page::class, [ViewMember::class, ViewUser::class, ViewEnquiry::class], true)) {
                        return '';
                    }

                    return view('filament.components.mobile-parent-link', ['page' => $page]);
                },
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                fn (): View => view('filament.topbar.breadcrumbs'),
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_START,
                fn (): View => view('filament.topbar.mobile-search-open'),
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_END,
                fn (): View => view('filament.topbar.mobile-search-close'),
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_AFTER,
                fn (): HtmlString => new HtmlString(
                    Blade::render('@livewire(\\App\\Filament\\Livewire\\LocaleSwitcher::class, [], key(\'locale-switcher\'))')
                ),
            )
            ->renderHook(
                PanelsRenderHook::SIDEBAR_FOOTER,
                fn (): View|HtmlString => Settings::canAccess()
                    ? view('filament.sidebar.settings-footer', [
                        'active' => request()->routeIs(Settings::getNavigationItemActiveRoutePattern()),
                        'icon' => Heroicon::OutlinedCog6Tooth,
                        'label' => Settings::getNavigationLabel(),
                        'url' => Settings::getUrl(),
                    ])
                    : new HtmlString(''),
            );
    }

    private function isAuthenticationPage(): bool
    {
        // The active component also identifies the auth page during Livewire updates.
        $page = Livewire::current();

        return $page instanceof Login || $page instanceof RequestPasswordReset || $page instanceof ResetPassword;
    }

    /**
     * Build grouped navigation for the admin panel.
     */
    protected function buildNavigation(NavigationBuilder $builder): NavigationBuilder
    {
        $administration = [
            ...UserResource::getNavigationItems(),
            ...StaffLeaveResource::getNavigationItems(),
            ...RoleResource::getNavigationItems(),
        ];

        $sales = [
            ...EnquiryResource::getNavigationItems(),
            ...FollowUpResource::getNavigationItems(),
        ];

        $billing = [
            ...InvoiceResource::getNavigationItems(),
            ...ExpenseResource::getNavigationItems(),
        ];

        $communication = [
            ...CommunicationTemplateResource::getNavigationItems(),
            ...CommunicationDeliveryResource::getNavigationItems(),
        ];

        $planNavigationItems = [];

        if (PlanResource::canViewAny()) {
            $planNavigationItems = array_map(
                fn (NavigationItem $item): NavigationItem => $item
                    ->label(__('app.ui.plans_and_services'))
                    ->isActiveWhen(
                        fn (): bool => request()->routeIs('filament.admin.resources.plans.*')
                            || request()->routeIs('filament.admin.resources.services.*'),
                    ),
                PlanResource::getNavigationItems(),
            );
        } elseif (ServiceResource::canViewAny()) {
            $planNavigationItems = [
                NavigationItem::make(__('app.ui.plans_and_services'))
                    ->url(ServiceResource::getUrl('index'))
                    ->isActiveWhen(fn (): bool => request()->routeIs('filament.admin.resources.services.*')),
            ];
        }

        $memberships = [
            ...MemberResource::getNavigationItems(),
            ...SubscriptionResource::getNavigationItems(),
            ...$planNavigationItems,
        ];

        return $builder
            ->groups([
                NavigationGroup::make(__('app.navigation.groups.sales'))
                    ->icon('heroicon-o-shopping-cart')
                    ->items($sales)
                    ->collapsed(false),

                NavigationGroup::make(__('app.navigation.groups.memberships'))
                    ->icon('heroicon-o-user-group')
                    ->items($memberships)
                    ->collapsed(false),

                NavigationGroup::make(__('app.navigation.groups.billing'))
                    ->icon('heroicon-o-document-text')
                    ->items($billing)
                    ->collapsed(false),

                NavigationGroup::make(__('app.navigation.groups.communication'))
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->items($communication)
                    ->collapsed(false),

                NavigationGroup::make(__('app.navigation.groups.administration'))
                    ->icon('heroicon-o-wrench-screwdriver')
                    ->items($administration)
                    ->collapsed(false),
            ])
            ->items(
                [
                    NavigationItem::make(__('app.navigation.dashboard'))
                        ->icon('heroicon-o-chart-bar')
                        ->url(fn () => Dashboard::getUrl())
                        ->activeWhen(fn () => request()->routeIs('filament.admin.pages.dashboard')),
                    ...AttendanceResource::getNavigationItems(),
                ]
            );
    }

    /**
     * Panel color palette.
     *
     * @return array<string, mixed>
     */
    protected function colors(): array
    {
        return [
            'primary' => [
                50 => '#b3fefc',
                100 => '#37f2ee',
                200 => '#2dcdc9',
                300 => '#24adaa',
                400 => '#1c908d',
                500 => '#157573',
                600 => '#0e5c5a',
                700 => '#084543',
                800 => '#042f2e',
                900 => '#021f1e',
                950 => '#011413',
            ],
            'danger' => Color::Rose,
            'gray' => Color::Gray,
            'info' => Color::Blue,
            'success' => Color::Emerald,
            'warning' => Color::Orange,
        ];
    }
}
