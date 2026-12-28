<?php

namespace App\Filament\Infolists\Components;

use App\Enums\EnquiryActivityType;
use App\Enums\MemberActivityType;
use App\Enums\Status;
use App\Enums\SubscriptionActivityType;
use App\Helpers\Helpers;
use App\Models\Enquiry;
use App\Models\Member;
use App\Models\Subscription;
use App\Support\AppConfig;
use Filament\Infolists\Components\Entry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

class ActivityTimelineEntry extends Entry
{
    protected string $view = 'filament.infolists.components.activity-timeline-entry';

    /**
     * Build the presentation-ready activity timeline for the current record.
     *
     * @return list<array{
     *     description: HtmlString,
     *     body: string|null,
     *     icon: string,
     *     color: string,
     *     relative_time: string,
     *     timestamp: string
     * }>
     */
    public function getTimeline(): array
    {
        $record = $this->getRecord();
        $logName = $this->logName($record);

        if ($logName === null) {
            return [];
        }

        $activities = $record->activitiesAsSubject()
            ->with('causer')
            ->inLog($logName)
            ->latest('id')
            ->limit(50)
            ->get();

        if (! ($record instanceof Enquiry || $record instanceof Member)) {
            $activities = $activities->reverse();
        }

        return $activities
            ->values()
            ->map(fn (Activity $activity): array => $this->present($activity))
            ->all();
    }

    /**
     * Transform one stored activity into a timeline item.
     *
     * @return array{
     *     description: HtmlString,
     *     body: string|null,
     *     icon: string,
     *     color: string,
     *     relative_time: string,
     *     timestamp: string
     * }
     */
    private function present(Activity $activity, bool $highlight = true): array
    {
        $event = (string) $activity->event;
        $properties = $activity->properties->all();
        $actor = data_get($activity->causer, 'name') ?: __('app.activity.system');
        $occurredAt = $activity->created_at?->timezone(AppConfig::timezone());

        return [
            'description' => $this->description($event, (string) $actor, $properties, $highlight),
            'body' => $this->body($event, $properties),
            'icon' => $this->icon($event),
            'color' => $this->color($event),
            'relative_time' => $occurredAt?->diffForHumans() ?? __('app.placeholders.na'),
            'timestamp' => $occurredAt?->format('d M Y, h:i A') ?? __('app.placeholders.na'),
        ];
    }

    /**
     * Resolve a readable sentence for an activity event.
     *
     * @param  array<string, mixed>  $properties
     */
    private function description(string $event, string $actor, array $properties, bool $highlight = true): HtmlString
    {
        $actorHtml = $this->highlight($actor, $highlight);

        $sentence = match ($event) {
            EnquiryActivityType::LeadCreated->value => __('app.activity.events.lead_created', ['actor' => $actorHtml]),
            EnquiryActivityType::LeadOwnerChanged->value => __('app.activity.events.lead_owner_changed', [
                'actor' => $actorHtml,
                'old' => $this->highlight($this->valueOrFallback($properties['old'] ?? null, __('app.activity.unassigned')), $highlight),
                'new' => $this->highlight($this->valueOrFallback($properties['new'] ?? null, __('app.activity.unassigned')), $highlight),
            ]),
            EnquiryActivityType::LeadSourceChanged->value => __('app.activity.events.lead_source_changed', [
                'actor' => $actorHtml,
                'old' => $this->highlight($this->optionLabel('source', $properties['old'] ?? null), $highlight),
                'new' => $this->highlight($this->optionLabel('source', $properties['new'] ?? null), $highlight),
            ]),
            EnquiryActivityType::FollowUpScheduled->value => __('app.activity.events.follow_up_scheduled', [
                'actor' => $actorHtml,
                'method' => e($this->followUpMethodPhrase($properties['method'] ?? null)),
                'date' => $this->highlight($this->dateLabel($properties['schedule_date'] ?? null), $highlight),
            ]),
            EnquiryActivityType::FollowUpCompleted->value => __('app.activity.events.follow_up_completed', ['actor' => $actorHtml]),
            EnquiryActivityType::NoteAdded->value => __('app.activity.events.note_added', ['actor' => $actorHtml]),
            EnquiryActivityType::ConvertedToMember->value => __('app.activity.events.converted_to_member', [
                'actor' => $actorHtml,
                'member' => $this->highlight($this->valueOrFallback($properties['member'] ?? null), $highlight),
            ]),
            EnquiryActivityType::MarkedLost->value => __('app.activity.events.marked_lost', ['actor' => $actorHtml]),
            MemberActivityType::MemberCreated->value => __('app.activity.events.member_created', ['actor' => $actorHtml]),
            MemberActivityType::MemberUpdated->value => __('app.activity.events.member_updated', [
                'actor' => $actorHtml,
                'fields' => $this->highlight($this->fieldList($properties['fields'] ?? []), $highlight),
            ]),
            MemberActivityType::MemberStatusChanged->value => __('app.activity.events.member_status_changed', [
                'actor' => $actorHtml,
                'old' => $this->highlight($this->statusLabel($properties['old'] ?? null), $highlight),
                'new' => $this->highlight($this->statusLabel($properties['new'] ?? null), $highlight),
            ]),
            MemberActivityType::SubscriptionCreated->value => __('app.activity.events.subscription_created', [
                'actor' => $actorHtml,
                'plan' => $this->highlight($this->valueOrFallback($properties['plan'] ?? null), $highlight),
            ]),
            MemberActivityType::SubscriptionRenewed->value => __('app.activity.events.subscription_renewed', [
                'actor' => $actorHtml,
                'plan' => $this->highlight($this->valueOrFallback($properties['plan'] ?? null), $highlight),
            ]),
            MemberActivityType::SubscriptionStatusChanged->value => __('app.activity.events.subscription_status_changed', [
                'actor' => $actorHtml,
                'plan' => $this->highlight($this->valueOrFallback($properties['plan'] ?? null), $highlight),
                'old' => $this->highlight($this->statusLabel($properties['old'] ?? null), $highlight),
                'new' => $this->highlight($this->statusLabel($properties['new'] ?? null), $highlight),
            ]),
            MemberActivityType::AttendanceCorrected->value => __('app.activity.events.attendance_corrected', [
                'actor' => $actorHtml,
                'old' => $this->highlight($this->valueOrFallback($properties['old_checked_in_at'] ?? null), $highlight),
                'new' => $this->highlight($this->valueOrFallback($properties['new_checked_in_at'] ?? null), $highlight),
            ]),
            MemberActivityType::AttendanceDeleted->value => __('app.activity.events.attendance_deleted', [
                'actor' => $actorHtml,
                'date' => $this->highlight($this->valueOrFallback($properties['checked_in_at'] ?? null), $highlight),
            ]),
            SubscriptionActivityType::InvoiceCreated->value => __('app.activity.events.invoice_created', [
                'actor' => $actorHtml,
                'invoice' => $this->highlight($this->valueOrFallback($properties['invoice'] ?? null), $highlight),
                'amount' => $this->highlight($this->currencyLabel($properties['amount'] ?? null), $highlight),
            ]),
            SubscriptionActivityType::InvoiceStatusChanged->value => $this->invoiceStatusChangedDescription($actorHtml, $properties, $highlight),
            SubscriptionActivityType::PaymentRecorded->value => __('app.activity.events.payment_recorded', [
                'actor' => $actorHtml,
                'amount' => $this->highlight($this->currencyLabel($properties['amount'] ?? null), $highlight),
                'invoice' => $this->highlight($this->valueOrFallback($properties['invoice'] ?? null), $highlight),
            ]),
            SubscriptionActivityType::PaymentReminderQueued->value => __('app.activity.events.payment_reminder_queued', [
                'actor' => $actorHtml,
                'amount' => $this->highlight($this->currencyLabel($properties['amount'] ?? null), $highlight),
                'invoice' => $this->highlight($this->valueOrFallback($properties['invoice'] ?? null), $highlight),
            ]),
            SubscriptionActivityType::RefundRecorded->value => __('app.activity.events.refund_recorded', [
                'actor' => $actorHtml,
                'amount' => $this->highlight($this->currencyLabel($properties['amount'] ?? null), $highlight),
                'invoice' => $this->highlight($this->valueOrFallback($properties['invoice'] ?? null), $highlight),
            ]),
            default => __('app.activity.events.updated', [
                'actor' => $actorHtml,
                'event' => $this->highlight(Str::headline($event), $highlight),
            ]),
        };

        return new HtmlString($sentence);
    }

    /**
     * Get the optional detail displayed below an activity sentence.
     *
     * @param  array<string, mixed>  $properties
     */
    private function body(string $event, array $properties): ?string
    {
        $value = match ($event) {
            EnquiryActivityType::NoteAdded->value => $properties['note'] ?? null,
            EnquiryActivityType::FollowUpCompleted->value => $properties['outcome'] ?? null,
            EnquiryActivityType::MarkedLost->value,
            MemberActivityType::AttendanceCorrected->value,
            MemberActivityType::AttendanceDeleted->value => $properties['reason'] ?? null,
            SubscriptionActivityType::PaymentRecorded->value,
            SubscriptionActivityType::PaymentReminderQueued->value,
            SubscriptionActivityType::RefundRecorded->value => $properties['note'] ?? null,
            default => null,
        };

        return filled($value) ? (string) $value : null;
    }

    /**
     * Describe an invoice status change without presenting a missing prior state as N/A.
     *
     * @param  array<string, mixed>  $properties
     */
    private function invoiceStatusChangedDescription(string $actorHtml, array $properties, bool $highlight = true): string
    {
        $replacements = [
            'actor' => $actorHtml,
            'invoice' => $this->highlight($this->valueOrFallback($properties['invoice'] ?? null), $highlight),
            'new' => $this->highlight($this->statusLabel($properties['new'] ?? null), $highlight),
        ];

        if (blank($properties['old'] ?? null)) {
            return __('app.activity.events.invoice_status_set', $replacements);
        }

        return __('app.activity.events.invoice_status_changed', [
            ...$replacements,
            'old' => $this->highlight($this->statusLabel($properties['old']), $highlight),
        ]);
    }

    private function highlight(string $value, bool $highlight = true): string
    {
        if (! $highlight) {
            return e($value);
        }

        return '<span class="font-medium text-gray-950 dark:text-white">'.e($value).'</span>';
    }

    private function followUpMethodPhrase(mixed $method): string
    {
        if (blank($method)) {
            return 'a';
        }

        return match ((string) $method) {
            'call' => 'a call',
            'email' => 'an email',
            'in_person' => 'an in-person',
            'whatsapp' => 'a WhatsApp',
            'other' => 'a',
            default => (in_array(Str::lower(Str::substr((string) $method, 0, 1)), ['a', 'e', 'i', 'o', 'u'], true) ? 'an ' : 'a ')
                .Str::lower($this->optionLabel('follow_up_method', $method)),
        };
    }

    private function icon(string $event): string
    {
        return match ($event) {
            EnquiryActivityType::LeadCreated->value,
            MemberActivityType::MemberCreated->value => 'heroicon-o-users',
            EnquiryActivityType::LeadOwnerChanged->value => 'heroicon-o-user-circle',
            EnquiryActivityType::LeadSourceChanged->value => 'heroicon-o-megaphone',
            EnquiryActivityType::FollowUpScheduled->value => 'heroicon-o-calendar',
            EnquiryActivityType::FollowUpCompleted->value => 'heroicon-o-check-circle',
            EnquiryActivityType::NoteAdded->value => 'heroicon-o-chat-bubble-left-ellipsis',
            EnquiryActivityType::ConvertedToMember->value => 'heroicon-o-arrows-right-left',
            EnquiryActivityType::MarkedLost->value => 'heroicon-o-x-circle',
            MemberActivityType::MemberUpdated->value => 'heroicon-o-pencil-square',
            MemberActivityType::MemberStatusChanged->value => 'heroicon-o-arrow-path',
            MemberActivityType::SubscriptionCreated->value => 'heroicon-o-ticket',
            MemberActivityType::SubscriptionRenewed->value => 'heroicon-o-arrow-path-rounded-square',
            MemberActivityType::SubscriptionStatusChanged->value => 'heroicon-o-adjustments-horizontal',
            MemberActivityType::AttendanceCorrected->value => 'heroicon-o-clock',
            MemberActivityType::AttendanceDeleted->value => 'heroicon-o-trash',
            SubscriptionActivityType::InvoiceCreated->value => 'heroicon-o-document-plus',
            SubscriptionActivityType::InvoiceStatusChanged->value => 'heroicon-o-document-check',
            SubscriptionActivityType::PaymentRecorded->value => 'heroicon-o-banknotes',
            SubscriptionActivityType::PaymentReminderQueued->value => 'heroicon-o-envelope',
            SubscriptionActivityType::RefundRecorded->value => 'heroicon-o-arrow-uturn-left',
            default => 'heroicon-o-clock',
        };
    }

    private function color(string $event): string
    {
        return match ($event) {
            EnquiryActivityType::FollowUpScheduled->value => 'warning',
            EnquiryActivityType::FollowUpCompleted->value,
            EnquiryActivityType::ConvertedToMember->value,
            MemberActivityType::SubscriptionCreated->value,
            MemberActivityType::SubscriptionRenewed->value,
            SubscriptionActivityType::InvoiceCreated->value,
            SubscriptionActivityType::PaymentRecorded->value => 'success',
            EnquiryActivityType::MarkedLost->value,
            MemberActivityType::AttendanceDeleted->value => 'danger',
            MemberActivityType::AttendanceCorrected->value,
            SubscriptionActivityType::PaymentReminderQueued->value,
            SubscriptionActivityType::RefundRecorded->value => 'warning',
            EnquiryActivityType::LeadCreated->value,
            EnquiryActivityType::LeadOwnerChanged->value,
            EnquiryActivityType::LeadSourceChanged->value,
            MemberActivityType::MemberCreated->value,
            MemberActivityType::MemberStatusChanged->value,
            MemberActivityType::SubscriptionStatusChanged->value,
            SubscriptionActivityType::InvoiceStatusChanged->value => 'primary',
            default => 'gray',
        };
    }

    private function logName(?Model $record): ?string
    {
        return match (true) {
            $record instanceof Enquiry => EnquiryActivityType::LogName,
            $record instanceof Member => MemberActivityType::LogName,
            $record instanceof Subscription => SubscriptionActivityType::LogName,
            default => null,
        };
    }

    private function currencyLabel(mixed $value): string
    {
        return is_numeric($value)
            ? Helpers::formatCurrency((float) $value)
            : __('app.placeholders.na');
    }

    private function fieldList(mixed $fields): string
    {
        if (! is_array($fields) || $fields === []) {
            return __('app.placeholders.na');
        }

        return collect($fields)
            ->map(function (mixed $field): string {
                $key = 'app.fields.'.(string) $field;

                return Lang::has($key) ? __($key) : Str::headline((string) $field);
            })
            ->join(', ');
    }

    private function statusLabel(mixed $value): string
    {
        if (blank($value)) {
            return __('app.placeholders.na');
        }

        return Status::tryFrom((string) $value)?->getLabel() ?? Str::headline((string) $value);
    }

    private function optionLabel(string $group, mixed $value): string
    {
        if (blank($value)) {
            return __('app.placeholders.na');
        }

        $key = "app.options.{$group}.{$value}";

        return Lang::has($key) ? __($key) : Str::headline((string) $value);
    }

    private function dateLabel(mixed $value): string
    {
        if (blank($value)) {
            return __('app.placeholders.na');
        }

        return Carbon::parse((string) $value)
            ->timezone(AppConfig::timezone())
            ->format('d M Y');
    }

    private function valueOrFallback(mixed $value, ?string $fallback = null): string
    {
        return filled($value)
            ? (string) $value
            : ($fallback ?? __('app.placeholders.na'));
    }
}
