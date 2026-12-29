<?php

namespace App\Filament\Widgets\Analytics;

use App\Filament\Resources\Subscriptions\Schemas\SubscriptionRenewalForm;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Helpers\Helpers;
use App\Models\Member;
use App\Models\Subscription;
use App\Services\Subscriptions\SubscriptionRenewalService;
use App\Support\AppConfig;
use App\Support\Filament\AuthorizesFinancialWidget;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/**
 * Dashboard widget listing subscriptions that are expiring soon.
 *
 * This is date-driven (not status-driven) so it stays accurate even if the
 * status sync command hasn't run yet.
 */
class ExpiringSoonSubscriptionsTableWidget extends TableWidget
{
    use AuthorizesFinancialWidget;

    protected static ?int $sort = -39;

    protected static ?string $heading = null;

    protected static function financialModels(): array
    {
        return [
            Subscription::class,
            Member::class,
        ];
    }

    /**
     * @var int | string | array<string, int | null>
     */
    protected int|string|array $columnSpan = [
        'default' => 1,
        'md' => 3,
    ];

    /**
     * Build the query that powers the expiring soon table.
     *
     * @return Builder<Subscription>
     */
    protected function getExpiringSoonQuery(): Builder
    {
        $today = CarbonImmutable::today(AppConfig::timezone());
        $end = $today->addDays(Helpers::getSubscriptionExpiringDays());

        return Subscription::query()
            ->with(['member', 'plan'])
            ->where('start_date', '<=', $today->toDateString())
            ->whereBetween('end_date', [$today->toDateString(), $end->toDateString()])
            ->orderBy('end_date');
    }

    private function formatDayCount(int $days): string
    {
        $unit = $days === 1 ? __('app.units.day') : __('app.units.days');

        return "{$days} {$unit}";
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('app.widgets.expiring_soon'))
            ->query(fn (): Builder => $this->getExpiringSoonQuery())
            ->columns([
                TextColumn::make('member.name')
                    ->label(__('app.fields.member'))
                    ->description(fn (Subscription $record): string => (string) ($record->member->code ?? ''))
                    ->wrap(),
                TextColumn::make('plan.name')
                    ->label(__('app.fields.plan'))
                    ->description(fn (Subscription $record): string => (string) ($record->plan->code ?? ''))
                    ->wrap(),
                TextColumn::make('end_date')
                    ->label(__('app.fields.end_date'))
                    ->date()
                    ->sortable(),
                TextColumn::make('days_left')
                    ->label(__('app.widgets.days_left'))
                    ->alignRight()
                    ->state(function (Subscription $record): string {
                        $today = CarbonImmutable::today(AppConfig::timezone());
                        $endDate = CarbonImmutable::parse($record->end_date, AppConfig::timezone())->startOfDay();

                        $days = (int) max($today->diffInDays($endDate, false), 0);

                        return $this->formatDayCount($days);
                    }),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('renew')
                        ->authorize(fn (Subscription $record): bool => auth()->user()?->can('update', $record) ?? false)
                        ->label(__('app.actions.renew'))
                        ->icon('heroicon-o-arrow-path')
                        ->color('success')
                        ->modalHeading(__('app.titles.renew_subscription'))
                        ->modalSubmitActionLabel(__('app.actions.renew'))
                        ->modalWidth(Width::SixExtraLarge)
                        ->extraModalWindowAttributes(['class' => 'gymie-mobile-fullscreen-modal'])
                        ->stickyModalHeader()
                        ->stickyModalFooter()
                        ->closeModalByClickingAway(false)
                        ->visible(function (Subscription $record): bool {
                            if ($record->renewals()->exists()) {
                                return false;
                            }

                            $today = CarbonImmutable::today(AppConfig::timezone())->toDateString();

                            return ! Subscription::query()
                                ->where('member_id', $record->member_id)
                                ->where('start_date', '>', $today)
                                ->exists();
                        })
                        ->schema(fn (Subscription $record): array => SubscriptionRenewalForm::schema($record))
                        ->action(function (Subscription $record, array $data, SubscriptionRenewalService $subscriptionRenewalService): void {
                            SubscriptionRenewalForm::handle($subscriptionRenewalService, $record, $data);
                        }),
                    ViewAction::make()
                        ->url(fn (Subscription $record): string => SubscriptionResource::getUrl('view', ['record' => $record])),
                ]),
            ])
            ->emptyStateHeading(__('app.widgets.no_expiring_subscriptions'))
            ->emptyStateDescription(__('app.widgets.no_expiring_subscriptions_description'))
            ->defaultPaginationPageOption(10)
            ->paginationPageOptions([10, 25, 50]);
    }
}
