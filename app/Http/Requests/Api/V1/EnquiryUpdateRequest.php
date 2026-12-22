<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Concerns\ResolvesRouteKey;
use App\Models\Enquiry;
use App\Services\Api\Schemas\EnquirySchema;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Update enquiry request.
 */
class EnquiryUpdateRequest extends FormRequest
{
    use ResolvesRouteKey;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $enquiryId = $this->routeKey('enquiry');

        return EnquirySchema::updateRules($enquiryId);
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $enquiry = $this->route('enquiry');

            if (! $enquiry instanceof Enquiry) {
                return;
            }

            $email = $this->exists('email') ? $this->input('email') : $enquiry->email;
            $contact = $this->exists('contact') ? $this->input('contact') : $enquiry->contact;

            if (blank($email) && blank($contact)) {
                $validator->errors()->add('email', __('app.validation.enquiry_contact'));
            }
        }];
    }
}
