<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Exceptions\DuplicateEmployeeEmail;
use App\Exceptions\EmployeeCodeCollision;
use App\Models\Employee;
use App\Models\User;
use App\Support\AuthInput;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

class EmployeeAccountService
{
    private const MAX_CODE_CANDIDATES = 3;

    public function __construct(private readonly EmployeeCodeGenerator $codes) {}

    /**
     * Create an active employee account from validated application input.
     * The service owns the outer transaction and returns a committed user with its profile loaded.
     */
    public function create(
        string $name,
        string $email,
        string $department,
        string $designation,
        string $joiningDate,
        #[SensitiveParameter] string $password,
        bool $isActive = true,
    ): User {
        $connection = (new User)->getConnection();
        if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new LogicException('Employee account creation requires its own transaction.');
        }

        $email = AuthInput::normalizeEmail($email);
        $hash = Hash::make($password);

        for ($attempt = 1; $attempt <= self::MAX_CODE_CANDIDATES; $attempt++) {
            $user = new User(['name' => $name, 'email' => $email, 'password' => $hash]);
            $user->setConnection($connection->getName());
            $user->role = UserRole::Employee;

            $employee = new Employee([
                'department' => $department,
                'designation' => $designation,
                'joining_date' => $joiningDate,
                'is_active' => $isActive,
            ]);
            $employee->setConnection($connection->getName());
            $employee->employee_code = $this->codes->generate();

            if ($this->persist($connection, $user, $employee)) {
                return $user->setRelation('employee', $employee);
            }
        }

        throw new RuntimeException('Could not allocate a unique employee code.');
    }

    private function persist(Connection $connection, User $user, Employee $employee): bool
    {
        $committing = false;
        try {
            $connection->beginTransaction();
            $this->insert($user, 'users.email', DuplicateEmployeeEmail::class);
            $employee->user()->associate($user);
            $this->insert($employee, 'employees.employee_code', EmployeeCodeCollision::class);
            $committing = true;
            $connection->commit();

            return true;
        } catch (Throwable $failure) {
            $this->rollback($connection);

            if (! $committing && $failure instanceof EmployeeCodeCollision) {
                return false;
            }

            throw $failure;
        }
    }

    /** @param class-string<RuntimeException> $conflict */
    private function insert(Model $model, string $uniqueColumn, string $conflict): void
    {
        try {
            if (! $model->save()) {
                throw new RuntimeException('Could not save the employee account records.');
            }
        } catch (UniqueConstraintViolationException $failure) {
            if ($model->getConnection()->getDriverName() === 'sqlite'
                && ($failure->errorInfo[0] ?? null) === '23000'
                && in_array($failure->errorInfo[1] ?? null, [19, 2067], true)
                && ($failure->errorInfo[2] ?? null) === 'UNIQUE constraint failed: '.$uniqueColumn) {
                throw new $conflict;
            }

            throw $failure;
        }
    }

    private function rollback(Connection $connection): void
    {
        try {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }

            $pdo = $connection->getPdo();
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ($connection->transactionLevel() !== 0 || $pdo->inTransaction()) {
                throw new RuntimeException('Employee account transaction is still open.');
            }
        } catch (Throwable) {
            DB::purge($connection->getName());

            throw new RuntimeException('Could not clean up the employee account transaction.');
        }
    }
}
