<?php

namespace App\Filament\Resources\Subscriptions\Schemas;

use App\Enums\Status;
use App\Filament\Infolists\Components\ActivityTimelineEntry;
use App\Filament\Resources\Subscriptions\Pages\ViewSubscription;
use App\Filament\Resources\Subscriptions\RelationManagers\InvoicesRelationManager;
use App\Models\Subscription;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class SubscriptionInfolist
{
    /**
     * Configure the subscription "view" infolist schema.
     */
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Tabs::make(__('app.resources.subscriptions.singular'))
                    ->key('subscription_sections')
                    ->contained(false)
                    ->extraAttributes(['class' => 'gymie-enquiry-tabs'])
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make('details')
                            ->label(__('app.ui.details'))
                            ->key('details_tab')
                            ->schema([
                                self::membershipSection(),
                                self::invoiceTable(),
                            ]),
                        Tab::make('activity')
                            ->label(__('app.activity.title'))
                            ->key('activity_tab')
                            ->schema([
                                Section::make()
                                    ->columns(1)
                                    ->schema([
                                        ActivityTimelineEntry::make('activity_timeline')
                                            ->hiddenLabel(),
                                    ]),
                            ]),
                    ]),
            ]);
    }

    private static function invoiceTable(): LivewireComponent
    {
        return LivewireComponent::make(
            InvoicesRelationManager::class,
            fn (Subscription $record): array => [
                'ownerRecord' => $record,
                'pageClass' => ViewSubscription::class,
            ],
        )
            ->key('invoice_relation_manager')
            ->visible(fn (Subscription $record): bool => InvoicesRelationManager::canViewForRecord(
                $record,
                ViewSubscription::class,
            ));
    }

    private static function membershipSection(): Section
    {
        return Section::make()
            ->key('subscription_details')
            ->extraAttributes(['class' => 'gymie-adaptive-details'], merge: true)
            ->columns(['default' => 1, 'sm' => 3])
            ->schema([
                TextEntry::make('plan.name')
                    ->label(__('app.fields.plan'))
                    ->placeholder('—')
                    ->helperText(fn (Subscription $record): ?string => $record->plan?->code),
                TextEntry::make('plan.service.name')
                    ->label(__('app.fields.service'))
                    ->placeholder('—'),
                TextEntry::make('membership_period')
                    ->label(__('app.fields.membership_period'))
                    ->state(fn (Subscription $record): string => self::membershipPeriod($record))
                    ->helperText(fn (Subscription $record): ?HtmlString => self::daysRemaining($record)),
            ]);
    }

    private static function membershipPeriod(Subscription $subscription): string
    {
        if ($subscription->start_date === null || $subscription->end_date === null) {
            return '—';
        }

        return $subscription->start_date->format('d M Y').' – '.$subscription->end_date->format('d M Y');
    }

    private static function daysRemaining(Subscription $subscription): ?HtmlString
    {
        if (! in_array($subscription->status, [Status::Ongoing, Status::Expiring], true)) {
            return null;
        }

        $days = $subscription->daysRemaining();

        if ($days === null) {
            return null;
        }

        $label = trans_choice('app.ui.days_left_count', $days, ['count' => $days]);

        if ($subscription->status === Status::Expiring) {
            return new HtmlString(
                '<span class="text-warning-600 dark:text-warning-400">'.e($label).'</span>',
            );
        }

        return new HtmlString(e($label));
    }
}
