<?php

namespace App\Filament\Resources\Attendances\Pages;

use App\Enums\Status;
use App\Filament\Pages\ListRecordsWithTableTabs;
use App\Filament\Resources\Attendances\AttendanceResource;
use App\Filament\Resources\Attendances\Tables\AttendanceTable;
use App\Filament\Widgets\AttendanceOverviewWidget;
use App\Models\Member;
use App\Models\User;
use App\Services\AttendanceService;
use App\Support\AppConfig;
use App\Support\AttendanceAlreadyRecorded;
use App\Support\Filament\AttendanceCheckInNotification;
use App\Support\Filament\HasDateRangeFilters;
use chillerlan\QRCode\QRCode;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Dashboard\Concerns\HasFilters;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Throwable;

/**
 * Attendance workspace for staff check-ins, history, and the shared QR code.
 */
class ListAttendances extends ListRecordsWithTableTabs
{
    use HasDateRangeFilters;
    use HasFilters;

    protected static string $resource = AttendanceResource::class;

    public function mount(): void
    {
        parent::mount();

        $this->initializeDateRangeFilters();
    }

    public function getHeader(): ?View
    {
        return view('filament.pages.date-range-header', [
            'page' => $this,
            'dateRangeForm' => $this->dateRangeForm,
            'twoRowMobileHeader' => true,
        ]);
    }

    public function dateRangeForm(Schema $schema): Schema
    {
        return $this->configureDateRangeFilters($schema);
    }

    public function table(Table $table): Table
    {
        return $table->modifyQueryUsing(
            fn (Builder $query): Builder => $this->applyDateRangeToQuery($query, 'visited_on'),
        );
    }

    protected function defaultDateRangePeriod(): string
    {
        return 'today';
    }

    /** @return array<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('attendance_qr')
                ->label(__('app.actions.attendance_qr'))
                ->icon('heroicon-o-qr-code')
                ->color('gray')
                ->authorize(fn (): bool => AttendanceResource::canCreate())
                ->modalHeading(__('app.actions.attendance_qr'))
                ->modalWidth(Width::Small)
                ->modalSubmitAction(false)
                ->modalCancelAction(false)
                ->modalContent(function (): View {
                    $url = $this->publicCheckInUrl();

                    return view('filament.resources.attendances.attendance-qr', [
                        'qrCode' => $this->renderQrCode($url),
                        'url' => $url,
                    ]);
                }),
            Action::make('check_in')
                ->label(__('app.actions.check_in'))
                ->icon('heroicon-o-arrow-left-end-on-rectangle')
                ->color('primary')
                ->authorize(fn (): bool => AttendanceResource::canCreate())
                ->schema([
                    Select::make('member_id')
                        ->label(__('app.resources.members.singular'))
                        ->options(fn (): array => $this->memberOptions())
                        ->getSearchResultsUsing(fn (?string $search): array => $this->memberOptions($search))
                        ->getOptionLabelUsing(fn (mixed $value): ?string => $this->memberOptionLabel(
                            Member::query()
                                ->where('status', Status::Active->value)
                                ->find($value),
                        ))
                        ->preload()
                        ->live()
                        ->required(),
                    ...AttendanceTable::checkInModalSections(),
                ])
                ->fillForm(fn (array $arguments): array => [
                    'member_id' => $arguments['member_id'] ?? null,
                ])
                ->modalHeading(__('app.actions.check_in_member'))
                ->modalSubmitActionLabel(__('app.actions.check_in'))
                ->modalWidth(Width::Small)
                ->action(function (array $data, AttendanceService $service, Action $action): void {
                    $user = auth()->user();
                    assert($user instanceof User);

                    try {
                        $member = Member::query()->findOrFail($data['member_id']);
                        $service->checkIn(
                            $member,
                            $user,
                            now(),
                        );
                    } catch (AttendanceAlreadyRecorded $exception) {
                        AttendanceCheckInNotification::duplicate((string) $member->name, $exception);

                        return;
                    } catch (DomainException $exception) {
                        Notification::make()
                            ->title($exception->getMessage())
                            ->danger()
                            ->send();
                        $action->halt();

                        return;
                    } catch (Throwable $exception) {
                        AttendanceCheckInNotification::failed($exception);

                        return;
                    }

                    Notification::make()
                        ->title(__('app.notifications.member_checked_in'))
                        ->success()
                        ->send();
                }),
        ];
    }

    /**
     * @return array<class-string>
     */
    protected function getHeaderWidgets(): array
    {
        return [
            AttendanceOverviewWidget::class,
        ];
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getTabs(): array
    {
        return AttendanceResource::getWorkspaceTabs();
    }

    protected function getTableTabUrl(string $tab): ?string
    {
        return AttendanceResource::getWorkspaceTabUrl($tab);
    }

    protected function supportsAllDateRange(): bool
    {
        return true;
    }

    /**
     * Load a bounded list of active members for the manual check-in selector.
     *
     * Membership validity is intentionally not part of this query so staff can
     * identify why an active member cannot check in.
     *
     * @return array<int|string, string>
     */
    private function memberOptions(?string $search = null): array
    {
        $search = trim((string) $search);

        return Member::query()
            ->where('status', Status::Active->value)
            ->when($search !== '', fn (Builder $query): Builder => $query
                ->where(function (Builder $query) use ($search): void {
                    $query
                        ->where('code', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('contact', 'like', "%{$search}%");
                }))
            ->orderBy('name')
            ->orderBy('id')
            ->limit(50)
            ->get(['id', 'code', 'name'])
            ->mapWithKeys(fn (Member $member): array => [
                $member->getKey() => $this->memberOptionLabel($member),
            ])
            ->all();
    }

    private function memberOptionLabel(?Member $member): ?string
    {
        return $member === null
            ? null
            : "{$member->code} · {$member->name}";
    }

    /**
     * Build a host-independent signed path on the configured public application URL.
     */
    private function publicCheckInUrl(): string
    {
        $path = URL::signedRoute('attendance.check-in.create', absolute: false);

        return rtrim(AppConfig::string('app.url'), '/').$path;
    }

    private function renderQrCode(string $url): string
    {
        $qrCode = (new QRCode)->render($url);

        if (! is_string($qrCode)) {
            throw new RuntimeException('Unable to render the attendance QR code.');
        }

        return $qrCode;
    }
}
