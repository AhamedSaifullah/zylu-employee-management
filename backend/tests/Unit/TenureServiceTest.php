<?php

namespace Tests\Unit;

use App\Services\TenureService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TenureServiceTest extends TestCase
{
    #[DataProvider('tenureCases')]
    public function test_calendar_tenure_and_eligibility(
        string $joining, string $reference, bool $active, int $years, int $months, bool $eligible,
    ): void {
        $service = new TenureService;

        $this->assertSame([
            'tenure_years' => $years,
            'tenure_months' => $months,
            'is_long_serving' => $eligible,
        ], $service->calculate(CarbonImmutable::parse($joining, 'UTC'), $active, CarbonImmutable::parse($reference, 'UTC')));
    }

    public static function tenureCases(): array
    {
        return [
            'under five' => ['2021-12-09', '2026-12-08', true, 4, 11, false],
            'exactly five' => ['2021-12-08', '2026-12-08', true, 5, 0, false],
            'five plus one day' => ['2021-12-07', '2026-12-08', true, 5, 0, true],
            'long serving' => ['2017-05-15', '2026-08-15', true, 9, 3, true],
            'inactive under five' => ['2021-12-09', '2026-12-08', false, 4, 11, false],
            'inactive exactly five' => ['2021-12-08', '2026-12-08', false, 5, 0, false],
            'inactive beyond five' => ['2017-05-15', '2026-08-15', false, 9, 3, false],
            'leap day before anniversary' => ['2020-02-29', '2025-02-27', true, 4, 11, false],
            'leap day at anniversary' => ['2020-02-29', '2025-02-28', true, 5, 0, false],
            'leap day after anniversary' => ['2020-02-29', '2025-03-01', true, 5, 0, true],
            'inactive leap day' => ['2020-02-29', '2025-03-01', false, 5, 0, false],
            'same day' => ['2026-12-08', '2026-12-08', true, 0, 0, false],
            'short month before clamp' => ['2025-01-31', '2025-02-27', true, 0, 0, false],
            'short month at clamp' => ['2025-01-31', '2025-02-28', true, 0, 1, false],
            'original day retained' => ['2025-01-31', '2025-03-30', true, 0, 1, false],
            'leap-year month end' => ['2024-01-31', '2024-02-29', true, 0, 1, false],
            'year end before anniversary' => ['2023-12-31', '2025-12-30', true, 1, 11, false],
            'year end anniversary' => ['2023-12-31', '2025-12-31', true, 2, 0, false],
        ];
    }

    public function test_future_joining_date_fails_even_for_inactive_employees(): void
    {
        $this->expectException(DomainException::class);

        (new TenureService)->calculate(
            CarbonImmutable::parse('2026-12-09', 'UTC'),
            false,
            CarbonImmutable::parse('2026-12-08', 'UTC'),
        );
    }

    public function test_utc_day_boundary_repeatability_and_input_immutability(): void
    {
        $service = new TenureService;
        $joining = Carbon::parse('2020-02-29 23:45:00', 'America/New_York');
        $before = Carbon::parse('2025-02-28 18:59:59', 'America/New_York');
        $after = Carbon::parse('2025-02-28 19:00:00', 'America/New_York');
        $originalJoining = $joining->copy();
        $originalAfter = $after->copy();

        $this->assertSame('2025-02-28', $service->fifthAnniversary($joining)->toDateString());
        $this->assertFalse($service->calculate($joining, true, $before)['is_long_serving']);
        $result = $service->calculate($joining, true, $after);
        $this->assertTrue($result['is_long_serving']);
        $this->assertSame($result, $service->calculate($joining, true, CarbonImmutable::parse('2025-03-01 23:59:59', 'UTC')));
        $this->assertSame($result, $service->calculate($joining, true, $after));
        $this->assertEquals($originalJoining, $joining);
        $this->assertEquals($originalAfter, $after);

        CarbonImmutable::setTestNow($after);
        try {
            $this->assertSame($result, $service->calculate($joining, true));
        } finally {
            CarbonImmutable::setTestNow();
        }
    }
}
