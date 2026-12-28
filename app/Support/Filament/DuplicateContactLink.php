<?php

namespace App\Support\Filament;

use App\Filament\Resources\Enquiries\EnquiryResource;
use App\Filament\Resources\Members\MemberResource;
use App\Models\Enquiry;
use App\Models\Member;
use Filament\Actions\Action;
use Filament\Schemas\Components\Callout;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class DuplicateContactLink
{
    private function __construct() {}

    /**
     * Build an authorized link to a record that shares an email or contact number.
     *
     * @return array<Callout>
     */
    public static function make(
        string $field,
        ?string $value,
        ?Model $record = null,
        ?int $sourceEnquiryId = null,
    ): array {
        $normalizedValue = self::normalizeValue($field, $value);

        if ($normalizedValue === null) {
            return [];
        }

        $user = auth()->user();

        if (! $user instanceof Authenticatable) {
            return [];
        }

        $ignoredMemberId = $record instanceof Member && $record->exists
            ? (int) $record->getKey()
            : null;
        $ignoredEnquiryId = match (true) {
            $sourceEnquiryId !== null => $sourceEnquiryId,
            $record instanceof Enquiry && $record->exists => (int) $record->getKey(),
            $record instanceof Member && $record->enquiry_id !== null => (int) $record->enquiry_id,
            default => null,
        };

        $match = self::findMemberMatch($user, $field, $normalizedValue, $ignoredMemberId, $ignoredEnquiryId)
            ?? self::findEnquiryMatch($user, $field, $normalizedValue, $ignoredEnquiryId);

        if ($match === null) {
            return [];
        }

        return [
            Callout::make()
                ->description(__('app.duplicates.description', [
                    'field' => mb_strtolower((string) __("app.fields.{$field}")),
                ]))
                ->warning()
                ->actions([
                    Action::make("check_duplicate_{$field}_{$match['type']}_{$match['record']->getKey()}")
                        ->label(__('app.duplicates.check_record'))
                        ->url($match['url'])
                        ->openUrlInNewTab(),
                ])
                ->columnSpanFull(),
        ];
    }

    /**
     * Normalize an email address or phone number for duplicate comparison.
     */
    private static function normalizeValue(string $field, ?string $value): ?string
    {
        $trimmed = trim((string) $value);

        if ($trimmed === '') {
            return null;
        }

        if ($field === 'email') {
            return mb_strtolower($trimmed);
        }

        if ($field === 'contact') {
            $normalized = str_replace([' ', '-', '(', ')'], '', $trimmed);

            if ($normalized === '' || ! preg_match('/\d/', $normalized)) {
                return null;
            }

            return $normalized;
        }

        return null;
    }

    /**
     * Find the latest matching member when the user is authorized to view members.
     *
     * @return array{type: string, record: Member, url: string}|null
     */
    private static function findMemberMatch(
        Authenticatable $user,
        string $field,
        string $normalizedValue,
        ?int $ignoredMemberId,
        ?int $ignoredEnquiryId,
    ): ?array {
        if (! $user->can('view', new Member)) {
            return null;
        }

        $query = Member::query()->select(['id', 'enquiry_id']);
        self::applyNormalizedMatch($query, $field, $normalizedValue);

        $member = $query
            ->when($ignoredMemberId !== null, fn ($query) => $query->whereKeyNot($ignoredMemberId))
            ->when($ignoredEnquiryId !== null, fn ($query) => $query->where(function ($query) use ($ignoredEnquiryId): void {
                $query
                    ->whereNull('enquiry_id')
                    ->orWhere('enquiry_id', '!=', $ignoredEnquiryId);
            }))
            ->latest('id')
            ->limit(5)
            ->get()
            ->first(fn (Member $member): bool => $user->can('view', $member));

        if ($member === null) {
            return null;
        }

        return [
            'type' => 'member',
            'record' => $member,
            'url' => MemberResource::getUrl('view', ['record' => $member]),
        ];
    }

    /**
     * Find the latest matching open enquiry when the user is authorized to view enquiries.
     *
     * @return array{type: string, record: Enquiry, url: string}|null
     */
    private static function findEnquiryMatch(
        Authenticatable $user,
        string $field,
        string $normalizedValue,
        ?int $ignoredEnquiryId,
    ): ?array {
        if (! $user->can('view', new Enquiry)) {
            return null;
        }

        $query = Enquiry::query()
            ->select('id')
            ->when($user->can('view', new Member), fn (Builder $query) => $query->whereDoesntHave('member'));
        self::applyNormalizedMatch($query, $field, $normalizedValue);

        $enquiry = $query
            ->when($ignoredEnquiryId !== null, fn ($query) => $query->whereKeyNot($ignoredEnquiryId))
            ->latest('id')
            ->limit(5)
            ->get()
            ->first(fn (Enquiry $enquiry): bool => $user->can('view', $enquiry));

        if ($enquiry === null) {
            return null;
        }

        return [
            'type' => 'enquiry',
            'record' => $enquiry,
            'url' => EnquiryResource::getUrl('view', ['record' => $enquiry]),
        ];
    }

    /**
     * Apply normalized email or phone matching to the query.
     *
     * @param  Builder<Member|Enquiry>  $query
     */
    private static function applyNormalizedMatch(Builder $query, string $field, string $normalizedValue): void
    {
        if ($field === 'email') {
            $query->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedValue]);

            return;
        }

        $query->whereRaw(
            "REPLACE(REPLACE(REPLACE(REPLACE(contact, ' ', ''), '-', ''), '(', ''), ')', '') = ?",
            [$normalizedValue],
        );
    }
}
