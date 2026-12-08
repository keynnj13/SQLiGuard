<?php

namespace App\Http\Requests;

use App\Demonstrations\ComparisonStatistics;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The `period` query parameter of the student, administrator and Super Admin
 * dashboards.
 *
 * Only the three fixed periods are accepted. A `user` parameter is
 * prohibited on every dashboard, so a student cannot widen their figures and
 * the system-wide dashboards never show per-user summaries. Invalid input
 * receives a 422 page instead of a redirect, and nothing is flashed.
 */
class DashboardPeriodRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * Access is enforced by the route middleware and ComparisonRecordPolicy in the controllers.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * The regular expression rejects values such as "07" that the loose
     * `in` comparison would otherwise accept.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $periods = array_keys(ComparisonStatistics::PERIODS);

        return [
            'period' => ['nullable', 'string', Rule::in($periods), 'regex:/\A(?:'.implode('|', $periods).')\z/'],
            'user' => ['prohibited'],
        ];
    }

    /**
     * The validated period, or the dashboard's default.
     */
    public function period(string $default): string
    {
        $period = $this->validated('period');

        return is_string($period) && $period !== '' ? $period : $default;
    }

    /**
     * Respond with 422 and the errors instead of redirecting back.
     * The rejected values are not flashed to the session.
     *
     * @throws ValidationException
     */
    protected function failedValidation(Validator $validator): void
    {
        if ($this->expectsJson()) {
            parent::failedValidation($validator);
        }

        throw new ValidationException($validator, response()->view('dashboards.invalid-period', [
            'messages' => $validator->errors()->all(),
            'clearUrl' => $this->url(),
        ], 422));
    }
}
