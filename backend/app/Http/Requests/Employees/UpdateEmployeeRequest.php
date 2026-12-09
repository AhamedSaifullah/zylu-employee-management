<?php

namespace App\Http\Requests\Employees;

use App\Http\Requests\Auth\RegisterRequest;
use App\Models\Employee;
use App\Support\AuthInput;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class UpdateEmployeeRequest extends FormRequest
{
    private const PERSONAL = ['name', 'email'];

    private const EMPLOYMENT = ['department', 'designation', 'joining_date', 'is_active'];

    public function validationData(): array
    {
        return $this->json()->all();
    }

    public function rules(): array
    {
        $rules = RegisterRequest::employeeFields();
        $rules['is_active'] = ['boolean:strict'];

        return array_map(fn (array $rules): array => ['sometimes', 'required', ...array_diff($rules, ['required'])], $rules);
    }

    protected function prepareForValidation(): void
    {
        $employee = Employee::query()->findOrFail($this->route('id'));
        Gate::authorize('update', $employee);
        $allowed = Gate::allows('manage', Employee::class)
            ? [...self::PERSONAL, ...self::EMPLOYMENT]
            : self::PERSONAL;
        $input = $this->validationData();
        $known = [
            ...self::PERSONAL, ...self::EMPLOYMENT, 'id', 'user_id', 'employee_id', 'role', 'status',
            'employee_code', 'deleted_at', 'password', 'password_confirmation', 'tenure_years',
            'tenure_months', 'is_long_serving',
        ];
        if (array_intersect(array_diff($known, $allowed), array_keys($input)) !== []) {
            abort(403);
        }
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['body' => 'The request contains unsupported fields.']);
        }
        if ($input === []) {
            throw ValidationException::withMessages(['body' => 'At least one field is required.']);
        }

        foreach (['name', 'email', 'department', 'designation'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $this->json()->set($field, $field === 'email' ? AuthInput::normalizeEmail($input[$field]) : trim($input[$field]));
            }
        }
    }
}
