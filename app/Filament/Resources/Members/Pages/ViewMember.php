<?php

namespace App\Filament\Resources\Members\Pages;

use App\Enums\Status;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Members\Tables\MemberTable;
use App\Models\Member;
use App\Support\AppConfig;
use App\Support\Filament\MemberCommunicationActions;
use App\Support\Filament\StatusAction;
use App\Support\Filament\StatusBadge;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Size;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\On;

/**
 * @property-read Member $record
 */
class ViewMember extends ViewRecord
{
    protected static string $resource = MemberResource::class;

    #[On('members-changed')]
    public function refreshMember(): void
    {
        $this->record->refresh();
    }

    public function getTitle(): string
    {
        return $this->record->name;
    }

    public function getHeader(): ?View
    {
        $timezone = AppConfig::timezone();
        $createdDate = $this->record->created_at?->copy()->timezone($timezone)->format('d M Y');
        $isModified = $this->record->created_at !== null
            && $this->record->updated_at !== null
            && $this->record->updated_at->gt($this->record->created_at);
        $modifiedDate = $isModified
            ? $this->record->updated_at?->copy()->timezone($timezone)->format('d M Y')
            : null;
        $name = trim((string) $this->record->name);

        return view('filament.components.profile-header', [
            'avatarUrl' => $this->record->getFilamentAvatarUrl(),
            'badgeText' => filled($this->record->code)
                ? __('app.ui.code_badge', ['code' => $this->record->code])
                : null,
            'createdDate' => $createdDate,
            'initials' => $this->initials($name),
            'modifiedDate' => $modifiedDate,
            'name' => $name,
            'statusBadge' => $this->record->status instanceof Status
                ? StatusBadge::render($this->record->status, Size::ExtraLarge, 'gymie-record-status-badge')
                : null,
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()
                ->outlined()
                ->color('gray'),
            MemberTable::addSubscriptionAction()
                ->color('primary'),
            ActionGroup::make([
                ActionGroup::make([
                    MemberCommunicationActions::sendWelcome()
                        ->color('gray'),
                    StatusAction::make('mark_as_active', Status::Active)
                        ->color('gray')
                        ->label(__('app.actions.mark_as_active'))
                        ->modalHeading(__('app.actions.mark_as_active'))
                        ->modalDescription(fn (): string => __('app.ui.confirm_mark_active', ['name' => $this->record->name]))
                        ->modalSubmitActionLabel(__('app.actions.mark_as_active'))
                        ->action(function (): void {
                            $this->record->update(['status' => Status::Active->value]);
                            Notification::make()
                                ->title(__('app.notifications.member_activated'))
                                ->success()
                                ->send();
                            $this->record->refresh();
                        })
                        ->visible(fn (): bool => $this->record->status === Status::Inactive),
                    StatusAction::make('mark_as_inactive', Status::Inactive)
                        ->color('gray')
                        ->label(__('app.actions.mark_as_inactive'))
                        ->modalHeading(__('app.actions.mark_as_inactive'))
                        ->modalDescription(fn (): string => __('app.ui.confirm_mark_inactive', ['name' => $this->record->name]))
                        ->modalSubmitActionLabel(__('app.actions.mark_as_inactive'))
                        ->action(function (): void {
                            $this->record->update(['status' => Status::Inactive->value]);
                            Notification::make()
                                ->title(__('app.notifications.member_deactivated'))
                                ->danger()
                                ->send();
                            $this->record->refresh();
                        })
                        ->visible(fn (): bool => $this->record->status === Status::Active),
                ])->dropdown(false),
                ActionGroup::make([
                    DeleteAction::make()->color('danger'),
                ])->dropdown(false),
            ]),
        ];
    }

    public function getBreadcrumbs(): array
    {
        return [
            __('app.navigation.groups.memberships'),
            MemberResource::getUrl('index') => MemberResource::getNavigationLabel(),
            $this->record->name,
        ];
    }

    private function initials(string $name): string
    {
        $honorifics = [
            'mr', 'mrs', 'ms', 'miss', 'mx', 'dr', 'prof', 'sir', 'madam', 'rev',
        ];

        $parts = preg_split('/\s+/', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $filtered = array_values(array_filter(
            $parts,
            fn (string $part): bool => ! in_array(
                Str::lower(rtrim($part, '.')),
                $honorifics,
                true,
            ),
        ));

        $tokens = $filtered !== [] ? $filtered : $parts;

        if ($tokens === []) {
            return '?';
        }

        if (count($tokens) === 1) {
            return Str::upper(Str::substr($tokens[0], 0, 2));
        }

        return Str::upper(Str::substr($tokens[0], 0, 1).Str::substr($tokens[count($tokens) - 1], 0, 1));
    }
}
