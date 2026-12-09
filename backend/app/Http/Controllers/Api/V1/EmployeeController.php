<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\DuplicateEmployeeEmail;
use App\Http\Controllers\Controller;
use App\Http\Requests\Employees\CreateEmployeeRequest;
use App\Http\Requests\Employees\UpdateEmployeeRequest;
use App\Http\Resources\EmployeeResource;
use App\Models\Employee;
use App\Services\EmployeeAccountService;
use App\Services\EmployeeLifecycleService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class EmployeeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $today = CarbonImmutable::today('UTC');
        $employees = Employee::query()->with('user:id,name,email')->orderBy('employee_code')->get();

        return response()->json(['data' => $employees->map(
            fn (Employee $employee): array => (new EmployeeResource($employee, $today))->resolve($request),
        )]);
    }

    public function show(string $id): EmployeeResource
    {
        return new EmployeeResource(Employee::query()->with('user:id,name,email')->findOrFail($id));
    }

    public function store(CreateEmployeeRequest $request, EmployeeAccountService $accounts): JsonResponse
    {
        $input = $request->validated();

        try {
            $user = $accounts->create(
                name: $input['name'],
                email: $input['email'],
                department: $input['department'],
                designation: $input['designation'],
                joiningDate: $input['joining_date'],
                password: $input['password'],
                isActive: $input['is_active'] ?? true,
            );
        } catch (DuplicateEmployeeEmail) {
            throw ValidationException::withMessages(['email' => 'The email has already been taken.']);
        }
        $user->employee->setRelation('user', $user);

        return (new EmployeeResource($user->employee))->response()->setStatusCode(201);
    }

    public function update(UpdateEmployeeRequest $request, string $id, EmployeeLifecycleService $lifecycle): EmployeeResource
    {
        return new EmployeeResource($lifecycle->update($id, $request->validated()));
    }

    public function destroy(string $id, EmployeeLifecycleService $lifecycle): Response
    {
        $lifecycle->delete($id);

        return response()->noContent();
    }
}
