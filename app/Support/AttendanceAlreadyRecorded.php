<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class AttendanceAlreadyRecorded extends ValidationException
{
    public function __construct(public readonly Carbon $checkedInAt, string $message)
    {
        $validator = Validator::make([], []);
        $validator->errors()->add('checked_in_at', $message);

        parent::__construct($validator);
    }
}
