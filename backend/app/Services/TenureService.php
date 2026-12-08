<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use DomainException;

class TenureService
{
    /**
     * @return array{tenure_years: int, tenure_months: int, is_long_serving: bool}
     */
    public function calculate(DateTimeInterface $joiningDate, bool $isActive, ?DateTimeInterface $referenceDate = null): array
    {
        $joining = CarbonImmutable::createFromFormat('!Y-m-d', $joiningDate->format('Y-m-d'), 'UTC');
        $reference = $referenceDate === null
            ? CarbonImmutable::today('UTC')
            : CarbonImmutable::instance($referenceDate)->utc()->startOfDay();

        if ($joining->isAfter($reference)) {
            throw new DomainException('Joining date is later than the reference date.');
        }

        $months = ($reference->year - $joining->year) * 12 + $reference->month - $joining->month;
        if ($joining->addMonthsNoOverflow($months)->isAfter($reference)) {
            $months--;
        }

        return [
            'tenure_years' => intdiv($months, 12),
            'tenure_months' => $months % 12,
            'is_long_serving' => $isActive && $reference->isAfter($this->fifthAnniversary($joining)),
        ];
    }

    public function fifthAnniversary(DateTimeInterface $joiningDate): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $joiningDate->format('Y-m-d'), 'UTC')
            ->addYearsNoOverflow(5);
    }
}
