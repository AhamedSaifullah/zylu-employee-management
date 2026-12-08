<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Employee;
use App\Models\User;
use App\Services\TenureService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

class EmployeeSeeder extends Seeder
{
    public function run(TenureService $tenure): void
    {
        DatabaseSeeder::ensureDemoEnvironment();

        $today = CarbonImmutable::today('UTC');
        $fixtures = [
            ['Avery Vale', 'Engineering', 'Principal Engineer', $today->subYearsNoOverflow(8), true],
            ['Blair Rowan', 'Finance', 'Finance Manager', $today->subYearsNoOverflow(7), true],
            ['Casey Morrow', 'Operations', 'Operations Lead', $today->subYearsNoOverflow(6), true],
            ['Devon Ash', 'HR', 'People Partner', $this->boundaryJoiningDate($today, -1, $tenure), true],
            ['Ellis Arden', 'Engineering', 'Software Engineer', $this->boundaryJoiningDate($today, 0, $tenure), true],
            ['Finley Reed', 'Finance', 'Senior Analyst', $this->boundaryJoiningDate($today, 1, $tenure), true],
            ['Gray Linden', 'Operations', 'Logistics Coordinator', $today->subYearsNoOverflow(3), true],
            ['Harper Sterling', 'HR', 'Recruiting Coordinator', $today->subYearsNoOverflow(1), true],
            ['Indigo Mercer', 'Engineering', 'Associate Engineer', $today, true],
            ['Jules Briar', 'Finance', 'Controller', $today->subYearsNoOverflow(9), false],
            ['Kai Hollis', 'Operations', 'Business Analyst', $this->boundaryJoiningDate($today, 0, $tenure), false],
            ['Lane Foster', 'HR', 'HR Coordinator', $today->subYearsNoOverflow(2), false],
        ];

        DB::transaction(function () use ($fixtures): void {
            foreach ($fixtures as $index => [$name, $department, $designation, $joining, $isActive]) {
                $number = $index + 1;
                $email = sprintf('employee%02d@example.test', $number);
                $code = sprintf('EMP-%012X', $number);
                $users = User::query()->whereRaw('lower(trim(email)) = ?', [$email])->limit(2)->get();
                $employees = Employee::withTrashed()->whereRaw('upper(trim(employee_code)) = ?', [$code])->limit(2)->get();
                $user = $users->first();
                $employee = $employees->first();

                if ($user !== null || $employee !== null) {
                    if ($user === null || $employee === null || $user->email !== $email
                        || $user->role !== UserRole::Employee || $employee->user_id !== $user->id
                        || $employee->employee_code !== $code || $users->count() !== 1 || $employees->count() !== 1) {
                        throw new LogicException("Demonstration employee identity {$code} is already in use.");
                    }

                    continue;
                }

                $user = DatabaseSeeder::createDemoUser($name, $email, UserRole::Employee);

                $employee = new Employee([
                    'department' => $department,
                    'designation' => $designation,
                    'joining_date' => $joining->toDateString(),
                    'is_active' => $isActive,
                ]);
                $employee->employee_code = $code;
                $user->employee()->save($employee);
            }
        });
    }

    private function boundaryJoiningDate(CarbonImmutable $reference, int $offset, TenureService $tenure): CarbonImmutable
    {
        $anniversary = $reference->addDays($offset);
        if ($anniversary->month === 2 && $anniversary->day === 29) {
            $anniversary = $offset < 0 ? $anniversary->subDay() : $anniversary->addDay();
        }

        $joining = $anniversary->subYearsNoOverflow(5);
        if (! $tenure->fifthAnniversary($joining)->equalTo($anniversary)) {
            throw new LogicException('Unable to construct the demonstration fifth-anniversary date.');
        }

        return $joining;
    }
}
