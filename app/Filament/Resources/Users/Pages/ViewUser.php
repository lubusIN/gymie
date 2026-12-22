<?php

namespace App\Filament\Resources\Users\Pages;

use App\Enums\Status;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Support\AppConfig;
use App\Support\Filament\StatusAction;
use App\Support\Filament\StatusBadge;
use App\Support\Filament\TableUi;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Size;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;

/**
 * @property-read User $record
 */
class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;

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
        $role = $this->record->roles
            ->pluck('name')
            ->filter(fn (mixed $roleName): bool => is_string($roleName) && filled($roleName))
            ->map(fn (string $roleName): string => Str::headline($roleName))
            ->implode(', ');

        return view('filament.components.profile-header', [
            'avatarUrl' => $this->record->getFilamentAvatarUrl(),
            'badgeText' => filled($role) ? $role : null,
            'createdDate' => $createdDate,
            'initials' => TableUi::initials($name),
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
            ActionGroup::make([
                ActionGroup::make([
                    StatusAction::make('inactive', Status::Inactive)
                        ->label(__('app.actions.mark_as_inactive'))
                        ->color('gray')
                        ->modalHeading(__('app.actions.mark_as_inactive'))
                        ->modalDescription(fn (): string => __('app.ui.confirm_mark_inactive', ['name' => $this->record->name]))
                        ->modalSubmitActionLabel(__('app.actions.mark_as_inactive'))
                        ->action(function (): void {
                            $this->record->update(['status' => Status::Inactive->value]);
                            Notification::make()
                                ->title(__('app.notifications.user_inactivated'))
                                ->danger()
                                ->body(__('app.notifications.user_inactivated_body', ['name' => $this->record->name]))
                                ->send();
                            $this->record->refresh();
                        })
                        ->visible(fn (): bool => $this->record->status === Status::Active),
                    StatusAction::make('active', Status::Active)
                        ->label(__('app.actions.mark_as_active'))
                        ->color('gray')
                        ->modalHeading(__('app.actions.mark_as_active'))
                        ->modalDescription(fn (): string => __('app.ui.confirm_mark_active', ['name' => $this->record->name]))
                        ->modalSubmitActionLabel(__('app.actions.mark_as_active'))
                        ->action(function (): void {
                            $this->record->update(['status' => Status::Active->value]);
                            Notification::make()
                                ->title(__('app.notifications.user_activated'))
                                ->success()
                                ->body(__('app.notifications.user_activated_body', ['name' => $this->record->name]))
                                ->send();
                            $this->record->refresh();
                        })
                        ->visible(fn (): bool => $this->record->status === Status::Inactive),
                ])->dropdown(false),
                ActionGroup::make([
                    DeleteAction::make()->color('danger'),
                    RestoreAction::make()->color('gray'),
                ])->dropdown(false),
            ]),
        ];
    }

    public function getBreadcrumbs(): array
    {
        return [
            __('app.navigation.groups.administration'),
            UserResource::getUrl('index') => UserResource::getNavigationLabel(),
            $this->record->name,
        ];
    }
}
