<?php

namespace App\Http\Requests\Auth;

use App\Support\AuthInput;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

abstract class AuthRequest extends FormRequest
{
    public function validationData(): array
    {
        return $this->json()->all();
    }

    protected function prepareForValidation(): void
    {
        if (array_diff_key($this->validationData(), $this->rules()) !== []) {
            throw ValidationException::withMessages(['body' => 'The request contains unsupported fields.']);
        }

        $email = $this->json('email');
        if (is_string($email)) {
            $this->json()->set('email', AuthInput::normalizeEmail($email));
        }
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $password = $this->json('password');
                if (! is_string($password) || mb_strlen($password, 'UTF-8') < $this->minimumPasswordLength()) {
                    $validator->errors()->add('password', 'The password must be a string of at least '.$this->minimumPasswordLength().' characters.');
                } elseif (strlen($password) > 72) {
                    $validator->errors()->add('password', 'The password must not exceed 72 UTF-8 bytes.');
                } elseif (str_contains($password, "\0")) {
                    $validator->errors()->add('password', 'The password must not contain a NUL character.');
                }
            },
        ];
    }

    protected function minimumPasswordLength(): int
    {
        return 1;
    }
}
