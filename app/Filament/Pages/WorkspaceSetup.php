<?php

namespace App\Filament\Pages;

use App\Filament\Schemas\SettingsForm;
use App\Helpers\Helpers;
use App\Services\WorkspaceSetup as Setup;
use App\Support\AppConfig;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;

/** @property-read Schema $form */
class WorkspaceSetup extends Page
{
    protected static bool $shouldRegisterNavigation = false;

    protected static string $layout = 'filament-panels::components.layout.simple';

    protected string $view = 'filament.pages.workspace-setup';

    /** @var array<string, mixed> */
    public array $data = [];

    #[Locked]
    public string $revision;

    #[Locked]
    public bool $resume = false;

    public static function canAccess(): bool
    {
        return app(Setup::class)->mayComplete(Filament::auth()->user());
    }

    public function mount(Setup $setup): void
    {
        abort_unless(static::canAccess(), 403);

        if (! $setup->pending()) {
            $this->redirect(Dashboard::getUrl());

            return;
        }

        $draft = $setup->draft();
        $this->revision = $draft['revision'];
        $this->resume = $draft['resume'];
        $general = $draft['general'];
        $general['timezone'] = filled($general['timezone'] ?? null) ? $general['timezone'] : AppConfig::timezone();
        $general['locale'] = filled($general['locale'] ?? null) ? $general['locale'] : app()->getLocale();
        $currency = $general['currency'] ?? Helpers::getCurrencyCode();
        $general['currency'] = array_key_exists($currency, Helpers::getCurrencies()) ? $currency : Helpers::getCurrencyCode();

        $this->form->fill(['general' => $general]);
    }

    public function getTitle(): string
    {
        return __('app.setup.title');
    }

    protected function getLayoutData(): array
    {
        return ['hasTopbar' => false, 'maxContentWidth' => 'gymie-setup-width'];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Wizard::make([
                Step::make(__('app.setup.business_details'))
                    ->key('setup-business')
                    ->afterValidation(function (Step $component, Setup $setup): void {
                        abort_unless(static::canAccess(), 403);

                        $this->revision = $setup->checkpoint($this->revision, fn (): array => $component->getChildSchema()->getState()['general'] ?? []);
                    })
                    ->schema([
                        Section::make(__('app.setup.business_heading'))
                            ->description(__('app.setup.business_support'))
                            ->schema([
                                SettingsForm::businessName()->label(__('app.setup.business_name'))->required()->maxLength(255),
                                SettingsForm::businessEmail()->label(__('app.setup.business_email'))->required()->maxLength(255),
                                SettingsForm::businessLogo()
                                    ->label(__('app.setup.business_logo'))
                                    ->preventFilePathTampering(allowFilePathUsing: fn (string $file, Setup $setup): bool => in_array($file, Arr::wrap($setup->draft()['general']['gym_logo'] ?? null), true)),
                            ]),
                    ]),
                Step::make(__('app.setup.preferences'))
                    ->key('setup-preferences')
                    ->extraAttributes(['class' => 'gymie-setup-preferences'])
                    ->schema([
                        Section::make(__('app.setup.preferences_heading'))
                            ->description(__('app.setup.preferences_support'))
                            ->schema([
                                SettingsForm::country()->required(),
                                SettingsForm::currency()->required(),
                                SettingsForm::timezone()->required(),
                                SettingsForm::language()->required(),
                            ])
                            ->columns(['sm' => 2]),
                    ]),
            ])
                ->key('workspace-setup', isInheritable: false)
                ->contained(false)
                ->alpineSubmitHandler('$wire.finish()')
                ->startOnStep(fn (): int => $this->resume ? 2 : 1)
                ->nextAction(fn (Action $action): Action => $action->label(__('app.setup.continue')))
                ->previousAction(fn (Action $action): Action => $action->label(__('app.setup.back')))
                ->cancelAction(new HtmlString('<span class="gymie-setup-count">'.e(__('app.setup.step_count', ['step' => 1])).'</span>'))
                ->submitAction(new HtmlString(view('filament.pages.workspace-setup-submit')->render())),
        ]);
    }

    public function finish(Setup $setup): void
    {
        abort_unless(static::canAccess(), 403);

        $setup->complete($this->revision, fn (): array => $this->form->getState()['general'] ?? []);

        $this->redirect(Dashboard::getUrl());
    }
}
