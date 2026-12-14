<?php

namespace App\Http\Requests;

use App\Exceptions\ProblemException;
use Carbon\Carbon;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class StoreReservationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'resource_id' => ['required', 'string', 'regex:/^[a-z0-9-]{1,40}$/'],
            'customer_ref' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/'],
            'slot_start' => [
                'required',
                'string',
                'regex:/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/',
                function (string $attribute, mixed $value, \Closure $fail) {
                    try {
                        $slot = Carbon::parse($value)->utc();
                    } catch (\Throwable) {
                        $fail('The slot start is not a valid date.');

                        return;
                    }
                    if ($slot->minute !== 0 || $slot->second !== 0) {
                        $fail('The slot must start on the hour.');
                    } elseif ($slot->hour < config('reservations.first_hour') || $slot->hour > config('reservations.last_hour')) {
                        $fail('The slot must be between 08:00 and 18:00 UTC.');
                    } elseif ($slot->lte(now())) {
                        $fail('The slot must be in the future.');
                    }
                },
            ],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw ProblemException::validation($validator->errors()->toArray());
    }

    /** @return array{resource_id: string, slot_start: string, customer_ref: string} */
    public function normalised(): array
    {
        $data = $this->validated();

        return [
            'customer_ref' => $data['customer_ref'],
            'resource_id' => $data['resource_id'],
            'slot_start' => Carbon::parse($data['slot_start'])->utc()->format('Y-m-d H:i:s'),
        ];
    }
}
