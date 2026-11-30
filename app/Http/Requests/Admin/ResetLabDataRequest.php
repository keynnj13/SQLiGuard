<?php

namespace App\Http\Requests\Admin;

use App\Models\LabControlSetting;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The administrator's typed confirmation for resetting the lab data. Only
 * `confirmation` is read, and it must be exactly CONFIRMATION_PHRASE (case
 * and inner spacing included; surrounding spaces are trimmed by the global
 * TrimStrings middleware). Any other field is ignored; the acting
 * administrator always comes from the authenticated request.
 */
class ResetLabDataRequest extends FormRequest
{
    public const string CONFIRMATION_PHRASE = 'RESET LAB DATA';

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('resetLabData', LabControlSetting::class) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'confirmation' => ['required', 'string', Rule::in([self::CONFIRMATION_PHRASE])],
        ];
    }

    /**
     * Fixed messages that never repeat the submitted value.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        $message = 'Type '.self::CONFIRMATION_PHRASE.' exactly, in capital letters, to confirm the reset.';

        return [
            'confirmation.required' => $message,
            'confirmation.string' => $message,
            'confirmation.in' => $message,
        ];
    }
}
