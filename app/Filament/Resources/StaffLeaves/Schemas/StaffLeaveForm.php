<?php

namespace App\Filament\Resources\StaffLeaves\Schemas;

use App\Enums\StaffLeaveType;
use App\Models\StaffLeave;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

class StaffLeaveForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Grid::make(['default' => 1, 'sm' => 2])
                    ->schema([
                        Select::make('staff_id')
                            ->label(__('app.staff_leave.staff_member'))
                            ->relationship(
                                'staff',
                                'name',
                                modifyQueryUsing: fn (Builder $query): Builder => $query->orderBy('name'),
                            )
                            ->default(fn (): ?int => auth()->id())
                            ->visible(fn ($livewire): bool => ! ($livewire instanceof RelationManager) && self::canManageAllLeaves())
                            ->disabled(fn (): bool => ! self::canManageAllLeaves())
                            ->dehydrated()
                            ->searchable()
                            ->preload()
                            ->required(),
                        Select::make('type')
                            ->label(__('app.fields.leave_type'))
                            ->options(StaffLeaveType::class)
                            ->columnSpan(fn ($livewire): int => (! ($livewire instanceof RelationManager) && self::canManageAllLeaves()) ? 1 : 2)
                            ->required(),
                        DatePicker::make('start_date')
                            ->label(__('app.fields.start_date'))
                            ->native(false)
                            ->live()
                            ->required(),
                        DatePicker::make('end_date')
                            ->label(__('app.fields.end_date'))
                            ->native(false)
                            ->live()
                            ->afterOrEqual('start_date')
                            ->helperText(function (Get $get): ?string {
                                $start = $get('start_date');
                                $end = $get('end_date');

                                if (blank($start) || blank($end)) {
                                    return null;
                                }

                                try {
                                    $startDate = Carbon::parse((string) $start)->startOfDay();
                                    $endDate = Carbon::parse((string) $end)->startOfDay();
                                } catch (Throwable) {
                                    return null;
                                }

                                if ($endDate->lt($startDate)) {
                                    return null;
                                }

                                $days = (int) $startDate->diffInDays($endDate) + 1;

                                return __('app.staff_leave.duration_preview', [
                                    'duration' => trans_choice('app.staff_leave.days', $days, ['count' => $days]),
                                ]);
                            })
                            ->required(),
                        Textarea::make('reason')
                            ->label(__('app.fields.reason'))
                            ->rows(3)
                            ->maxLength(2000)
                            ->required()
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function enforceSelfServiceOwnership(array $data, ?StaffLeave $record = null): array
    {
        if (! self::canManageAllLeaves()) {
            $data['staff_id'] = $record?->staff_id ?? auth()->id();
        }

        return $data;
    }

    public static function canManageAllLeaves(): bool
    {
        return auth()->user()?->can('ViewAny:StaffLeave') ?? false;
    }
}
