<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\EnquiryFollowUpStoreRequest;
use App\Http\Resources\V1\FollowUpResource;
use App\Models\Enquiry;
use App\Services\Api\QueryFilters;
use App\Support\Data;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Nested follow-ups under an enquiry.
 */
class EnquiryFollowUpsController extends ApiController
{
    /**
     * List follow-ups for an enquiry.
     */
    public function index(Request $request, Enquiry $enquiry): AnonymousResourceCollection
    {
        $this->requirePermission($request, 'View:Enquiry');

        $perPage = QueryFilters::perPage($request, default: 25);

        $rows = $enquiry->followUps()
            ->orderByDesc('schedule_date')
            ->paginate($perPage);

        return FollowUpResource::collection($rows);
    }

    /**
     * Create a follow-up for an enquiry.
     */
    public function store(EnquiryFollowUpStoreRequest $request, Enquiry $enquiry): FollowUpResource
    {
        $this->requirePermission($request, 'Update:Enquiry');
        $this->requirePermission($request, 'Create:FollowUp');

        $data = $request->validated();

        $followUp = $enquiry->scheduleFollowUp(
            $data['method'],
            $data['schedule_date'],
            Data::int($this->currentUser($request)->getAuthIdentifier()),
        );

        if (isset($data['outcome']) || ($data['status'] ?? null) === 'done') {
            $followUp->update(array_filter([
                'outcome' => $data['outcome'] ?? null,
                'status' => $data['status'] ?? null,
            ], fn (mixed $value): bool => $value !== null));
        }

        return new FollowUpResource($followUp->refresh());
    }
}
