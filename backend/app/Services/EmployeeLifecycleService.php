<?php

namespace App\Services;

use App\Models\Employee;
use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class EmployeeLifecycleService
{
    public function __construct(private readonly SqliteWriteTransaction $transaction) {}

    public function update(string $id, array $input): Employee
    {
        $connection = (new Employee)->getConnection();

        try {
            return $this->transaction->run($connection, function (Connection $connection) use ($id, $input): Employee {
                $employee = Employee::on($connection->getName())->with('user')->findOrFail($id);
                Gate::authorize('update', $employee);
                $deactivating = $employee->is_active && ($input['is_active'] ?? true) === false;
                $employee->user->fill(Arr::only($input, ['name', 'email']));
                $employee->fill(Arr::only($input, ['department', 'designation', 'joining_date', 'is_active']));

                if (! $employee->user->save() || ! $employee->save()) {
                    throw new RuntimeException('Could not save employee changes.');
                }
                if ($deactivating) {
                    $this->revokeTokens($employee, $connection);
                }

                return $employee;
            });
        } catch (UniqueConstraintViolationException $failure) {
            if ($connection->getDriverName() === 'sqlite' && ($failure->errorInfo[0] ?? null) === '23000'
                && in_array($failure->errorInfo[1] ?? null, [19, 2067], true)
                && ($failure->errorInfo[2] ?? null) === 'UNIQUE constraint failed: users.email') {
                throw ValidationException::withMessages(['email' => 'The email has already been taken.']);
            }

            throw $failure;
        }
    }

    public function delete(string $id): void
    {
        Gate::authorize('manage', Employee::class);
        $connection = (new Employee)->getConnection();
        $this->transaction->run($connection, function (Connection $connection) use ($id): void {
            $employee = Employee::on($connection->getName())->with('user')->findOrFail($id);
            $employee->is_active = false;
            if (! $employee->save() || ! $employee->delete()) {
                throw new RuntimeException('Could not soft-delete the employee.');
            }
            $this->revokeTokens($employee, $connection);
        });
    }

    private function revokeTokens(Employee $employee, Connection $connection): void
    {
        $tokens = $employee->user->tokens();
        if ($tokens->getRelated()->getConnection() !== $connection) {
            throw new RuntimeException('Token persistence does not share the employee connection.');
        }
        $tokens->delete();
    }
}
