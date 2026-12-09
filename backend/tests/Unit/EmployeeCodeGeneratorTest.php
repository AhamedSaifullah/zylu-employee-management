<?php

namespace Tests\Unit;

use App\Services\EmployeeCodeGenerator;
use PHPUnit\Framework\TestCase;

class EmployeeCodeGeneratorTest extends TestCase
{
    public function test_it_generates_the_approved_code_format(): void
    {
        $code = (new EmployeeCodeGenerator)->generate();

        $this->assertSame(16, strlen($code));
        $this->assertMatchesRegularExpression('/\AEMP-[0-9A-F]{12}\z/', $code);
    }
}
