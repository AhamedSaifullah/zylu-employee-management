<?php

namespace App\Http\Requests\Employees;

use App\Http\Requests\Auth\RegisterRequest;

class CreateEmployeeRequest extends RegisterRequest
{
    public function rules(): array
    {
        return [...parent::rules(), 'is_active' => ['sometimes', 'boolean:strict']];
    }
}
