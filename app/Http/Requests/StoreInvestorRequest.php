<?php

namespace App\Http\Requests;

use App\Models\Investor;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreInvestorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Canonicalize a supplied investor ID ("7", "I07", "i 7" → "i07") so
        // the uniqueness check and the stored value use the same form. When
        // the input is not recognizable, the raw value is kept so the format
        // rule rejects it — an invalid ID must never fall back to auto-assign.
        // Blank stays blank — the controller auto-assigns Investor::nextCode().
        $raw = $this->input('investor_code');
        if (is_string($raw) && trim($raw) !== '') {
            $this->merge(['investor_code' => Investor::normalizeCode($raw) ?? trim($raw)]);
        }
    }

    public function rules(): array
    {
        return [
            'investor_code' => [
                'nullable', 'string', 'max:20',
                function (string $attribute, mixed $value, Closure $fail) {
                    if ($value === null || trim((string) $value) === '') {
                        return;
                    }

                    if (Investor::normalizeCode((string) $value) === null) {
                        $fail("Investor ID must look like i01, i02, i03 — an 'i' followed by the number.");

                        return;
                    }

                    if (Investor::where('investor_code', $value)->exists()) {
                        $fail("Investor ID {$value} is already taken.");
                    }
                },
            ],
            'name' => ['required', 'string', 'min:3', 'max:100'],
            'reference' => ['nullable', 'string', 'max:120'],
            'mobile' => ['required', 'string', 'max:20'],
            'address' => ['nullable', 'string', 'max:500'],
            'deed_ratio' => ['required', 'integer', 'min:1', 'max:100'],
            'start_profit_month' => ['nullable', 'date'],
            'end_profit_month' => ['nullable', 'date', 'after_or_equal:start_profit_month'],
            'status' => ['required', 'in:active,inactive,closed'],
        ];
    }

    public function messages(): array
    {
        return [
            'investor_code.max' => 'Investor ID cannot exceed 20 characters.',
            'name.required' => 'Investor name is required.',
            'name.min' => 'Name must be at least 3 characters.',
            'mobile.required' => 'Mobile number is required.',
            'deed_ratio.required' => 'Please set the deed tier margin.',
            'deed_ratio.integer' => 'Deed ratio must be a whole number.',
            'deed_ratio.min' => 'Deed ratio must be at least 1%.',
            'deed_ratio.max' => 'Deed ratio cannot exceed 100%.',
            'end_profit_month.after_or_equal' => 'End profit month must be after or equal to start.',
        ];
    }
}
