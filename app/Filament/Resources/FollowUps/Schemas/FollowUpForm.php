<?php

namespace App\Filament\Resources\FollowUps\Schemas;

use App\Enums\Status;
use App\Models\Enquiry;
use App\Support\AppConfig;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class FollowUpForm
{
    /**
     * Configure the follow-up form schema.
     */
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Select::make('enquiry_id')
                    ->label(__('app.resources.enquiries.singular'))
                    ->placeholder(__('app.placeholders.select_enquiry'))
                    ->searchable()
                    ->options(fn (): array => self::eligibleEnquiryQuery()
                        ->orderBy('name')
                        ->limit(50)
                        ->get()
                        ->mapWithKeys(fn (Enquiry $enquiry): array => [
                            $enquiry->getKey() => self::formatEnquiryOption($enquiry),
                        ])
                        ->all())
                    ->getSearchResultsUsing(fn (string $search): array => self::eligibleEnquiryQuery()
                        ->where(function (Builder $query) use ($search): void {
                            $query
                                ->where('name', 'like', "%{$search}%")
                                ->orWhere('contact', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%");
                        })
                        ->orderBy('name')
                        ->limit(50)
                        ->get()
                        ->mapWithKeys(fn (Enquiry $enquiry): array => [
                            $enquiry->getKey() => self::formatEnquiryOption($enquiry),
                        ])
                        ->all())
                    ->getOptionLabelUsing(function (mixed $value): ?string {
                        if (blank($value)) {
                            return null;
                        }

                        $enquiry = Enquiry::query()->find($value);

                        return $enquiry ? self::formatEnquiryOption($enquiry) : null;
                    })
                    ->required(),
                ...self::scheduleFields(),
            ]);
    }

    /**
     * Get the reusable fields required to schedule a follow-up.
     *
     * @return array<int, Field>
     */
    public static function scheduleFields(): array
    {
        return [
            Select::make('method')
                ->options(self::methodOptions())
                ->default('call')
                ->required()
                ->label(__('app.fields.method')),
            DatePicker::make('schedule_date')
                ->label(__('app.fields.schedule_date'))
                ->placeholder(__('app.placeholders.select_date'))
                ->displayFormat('d-m-Y')
                ->closeOnDateSelection()
                ->required()
                ->minDate(fn (): string => today(AppConfig::timezone())->toDateString()),
        ];
    }

    /** @return array<string, string> */
    public static function methodOptions(): array
    {
        return [
            'call' => __('app.options.follow_up_method.call'),
            'email' => __('app.options.follow_up_method.email'),
            'in_person' => __('app.options.follow_up_method.in_person'),
            'whatsapp' => __('app.options.follow_up_method.whatsapp'),
            'other' => __('app.options.follow_up_method.other'),
        ];
    }

    /**
     * @return Builder<Enquiry>
     */
    private static function eligibleEnquiryQuery(): Builder
    {
        return Enquiry::query()
            ->whereIn('status', [Status::Lead->value, Status::FollowUpScheduled->value])
            ->whereDoesntHave('followUps', fn (Builder $query): Builder => $query->where('status', Status::Pending->value));
    }

    private static function formatEnquiryOption(Enquiry $enquiry): string
    {
        $secondary = filled($enquiry->contact)
            ? $enquiry->contact
            : (filled($enquiry->email) ? $enquiry->email : null);

        return $secondary !== null
            ? "{$enquiry->name} · {$secondary}"
            : $enquiry->name;
    }
}
