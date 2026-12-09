<?php

namespace App\Http\Resources;

use App\Services\TenureService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeResource extends JsonResource
{
    public function __construct($resource, private readonly ?CarbonImmutable $referenceDate = null)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'employee_code' => $this->employee_code,
            'name' => $this->user->name,
            'email' => $this->user->email,
            'department' => $this->department,
            'designation' => $this->designation,
            'joining_date' => $this->joining_date->toDateString(),
            'is_active' => $this->is_active,
            ...app(TenureService::class)->calculate($this->joining_date, $this->is_active, $this->referenceDate),
        ];
    }
}
