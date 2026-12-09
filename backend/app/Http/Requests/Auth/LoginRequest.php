<?php

namespace App\Http\Requests\Auth;

use App\Support\AuthInput;

class LoginRequest extends AuthRequest
{
    public function rules(): array
    {
        return [
            'email' => AuthInput::EMAIL_RULES,
            'password' => ['present'],
        ];
    }
}
