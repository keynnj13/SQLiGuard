<?php

namespace App\Http\Requests\Admin;

use App\Models\LabControlSetting;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The administrator's Vulnerable Mode setting. Only the boolean
 * `vulnerable_mode_enabled` is read; every other field (including any
 * `updated_by_user_id`) is ignored, and the actor is set on the server.
 */
class UpdateVulnerableModeRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('update', LabControlSetting::class) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'vulnerable_mode_enabled' => ['required', 'boolean'],
        ];
    }
}
