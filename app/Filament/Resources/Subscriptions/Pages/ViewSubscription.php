<?php

namespace App\Filament\Resources\Subscriptions\Pages;

use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Resources\Subscriptions\Tables\SubscriptionTable;
use App\Models\Member;
use App\Models\Subscription;
use App\Support\Filament\HasStatusHeading;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\On;

/**
 * @property-read Subscription $record
 */
class ViewSubscription extends ViewRecord
{
    use HasStatusHeading;

    protected static string $resource = SubscriptionResource::class;

    #[On('subscriptions-changed')]
    public function refreshSubscription(): void
    {
        $this->record->refresh();
    }

    public function getDefaultActionUrl(Action $action): ?string
    {
        if ($action instanceof EditAction) {
            return null;
        }

        return parent::getDefaultActionUrl($action);
    }

    public function getTitle(): string
    {
        $member = $this->record->member;
        assert($member instanceof Member);

        return $member->name;
    }

    public function getSubheading(): string|Htmlable|null
    {
        $member = $this->record->member;

        if (! $member instanceof Member) {
            return null;
        }

        $parts = [];

        if (filled($member->code)) {
            $parts[] = '<span class="inline-flex items-center rounded-full border border-gray-200 bg-gray-50/50 px-2.5 py-0.5 text-xs font-medium text-gray-600 dark:border-white/15 dark:bg-white/5 dark:text-gray-300">'
                .e($member->code)
                .'</span>';
        }

        if (auth()->user()?->can('view', $member) ?? false) {
            $icon = Blade::render(
                '<x-filament::icon :icon="$icon" class="size-4 shrink-0" />',
                ['icon' => Heroicon::OutlinedArrowTopRightOnSquare],
            );

            $url = MemberResource::getUrl('view', ['record' => $member]);

            $parts[] = '<a href="'.e($url).'" wire:navigate class="inline-flex items-center gap-1 font-medium text-gray-600 transition hover:text-gray-950 dark:text-gray-300 dark:hover:text-white">'
                .'<span>'.e(__('app.actions.view_member')).'</span>'
                .$icon
                .'</a>';
        }

        if ($parts === []) {
            return null;
        }

        return new HtmlString(
            '<div class="flex flex-wrap items-center gap-x-4 gap-y-1 pt-1 text-sm text-gray-500 dark:text-gray-400">'
                .implode('', $parts)
                .'</div>',
        );
    }

    protected function getHeaderActions(): array
    {
        return [
            SubscriptionTable::renewAction()
                ->color('primary')
                ->after(fn () => $this->record->refresh()),
            ActionGroup::make([
                SubscriptionTable::editAction()
                    ->after(function (): void {
                        $this->record->refresh();
                        $this->dispatch('subscriptions-changed');
                    }),
                DeleteAction::make()
                    ->color('danger')
                    ->visible(fn (Subscription $record): bool => ! $record->trashed()
                        && ! $record->hasAssociatedInvoice()
                        && (auth()->user()?->can('delete', $record) ?? false)),
            ]),
        ];
    }

    public function getBreadcrumbs(): array
    {
        $member = $this->record->member;
        assert($member instanceof Member);

        return [
            __('app.navigation.groups.memberships'),
            SubscriptionResource::getUrl('index') => SubscriptionResource::getNavigationLabel(),
            $member->name,
        ];
    }
}
