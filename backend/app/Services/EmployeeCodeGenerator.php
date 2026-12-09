<?php

namespace App\Services;

class EmployeeCodeGenerator
{
    public function generate(): string
    {
        return 'EMP-'.strtoupper(bin2hex(random_bytes(6)));
    }
}
