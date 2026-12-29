<?php

namespace App\Http\Controllers\Api\V1;

use App\Contracts\SettingsRepository;
use App\Http\Requests\Api\V1\SettingsUpdateRequest;
use App\Services\SettingsUpdater;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Settings read/write endpoints.
 */
class SettingsController extends ApiController
{
    public function __construct(
        private readonly SettingsRepository $settingsRepository,
        private readonly SettingsUpdater $settingsUpdater,
    ) {}

    /**
     * Get the persisted settings JSON.
     */
    public function show(Request $request): JsonResponse
    {
        $this->requirePermission($request, 'View:Settings');

        $settings = $this->settingsRepository->get();

        return response()->json([
            'data' => $settings,
        ]);
    }

    /**
     * Update (merge) settings JSON.
     */
    public function update(SettingsUpdateRequest $request): JsonResponse
    {
        $this->requirePermission($request, 'Update:Settings');

        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        $merge = function (array $existing) use ($validated): array {
            $merged = array_replace_recursive($existing, $validated);

            // Replace list settings wholesale rather than merging numeric indexes.
            if (is_array($validated['charges'] ?? null) && array_key_exists('discounts', $validated['charges'])) {
                $discounts = $validated['charges']['discounts'];
                $merged['charges']['discounts'] = is_array($discounts) ? array_values($discounts) : [];
            }

            if (is_array($validated['expenses'] ?? null) && array_key_exists('categories', $validated['expenses'])) {
                $categories = $validated['expenses']['categories'];
                $merged['expenses']['categories'] = is_array($categories) ? array_values($categories) : [];
            }

            if (
                is_array($validated['general'] ?? null)
                && array_key_exists('financial_year_start', $validated['general'])
                && filled($validated['general']['financial_year_start'])
            ) {
                $start = Carbon::parse((string) $validated['general']['financial_year_start'])->startOfMonth();
                $merged['general']['financial_year_start'] = $start->toDateString();

                if (! array_key_exists('financial_year_end', $validated['general'])) {
                    $merged['general']['financial_year_end'] = $start->copy()->addYear()->subDay()->toDateString();
                }
            }

            return $merged;
        };

        $updated = $this->settingsUpdater->update($merge, $this->settingsRepository);

        return response()->json([
            'data' => $updated,
        ]);
    }
}
