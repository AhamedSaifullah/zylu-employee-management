<?php

namespace App\Http\Requests\Auth;

use App\Support\AuthInput;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;

class RegisterRequest extends AuthRequest
{
    public static function employeeFields(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'email' => AuthInput::EMAIL_RULES,
            'department' => ['required', 'string', 'max:100'],
            'designation' => ['required', 'string', 'max:100'],
            'joining_date' => ['bail', 'required', 'string', 'date_format:Y-m-d', 'before_or_equal:'.CarbonImmutable::today('UTC')->toDateString()],
        ];
    }

    public function rules(): array
    {
        return [
            ...self::employeeFields(),
            'password' => ['present'],
            'password_confirmation' => ['present'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $forbidden = array_diff([
            'id', 'user_id', 'employee_id', 'role', 'status', 'is_active', 'employee_code', 'deleted_at',
            'tenure_years', 'tenure_months', 'is_long_serving',
        ], array_keys($this->rules()));
        if (array_intersect($forbidden, array_keys($this->validationData())) !== []) {
            abort(403, 'This action is forbidden.');
        }

        parent::prepareForValidation();

        foreach (['name', 'department', 'designation'] as $field) {
            $value = $this->json($field);
            if (is_string($value)) {
                $this->json()->set($field, trim($value));
            }
        }
    }

    public function after(): array
    {
        return [
            ...parent::after(),
            function (Validator $validator): void {
                $confirmation = $this->json('password_confirmation');
                if (! is_string($confirmation) || $confirmation !== $this->json('password')) {
                    $validator->errors()->add('password_confirmation', 'The password confirmation does not match.');
                }
            },
        ];
    }

    protected function minimumPasswordLength(): int
    {
        return 8;
    }
}
