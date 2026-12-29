<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Employer;
use App\Models\EmployerAuditLog;
use App\Models\EmployerDepartment;
use App\Models\EmployerEmployee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class EmployerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', 'max:30'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $q = trim((string) ($data['q'] ?? ''));
        $perPage = (int) ($data['per_page'] ?? 20);

        $query = Employer::query()
            ->withCount(['employees', 'departments'])
            ->when($q !== '', function ($query) use ($q) {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
                $query->where(function ($inner) use ($like) {
                    $inner->where('name', 'like', $like)
                        ->orWhere('code', 'like', $like)
                        ->orWhere('contact_name', 'like', $like)
                        ->orWhere('contact_phone', 'like', $like)
                        ->orWhere('contact_email', 'like', $like);
                });
            })
            ->when(! empty($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->orderByDesc('created_at');

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn (Employer $e) => $this->serializeEmployer($e)),
            'meta' => [
                'total' => $paginator->total(),
                'page' => $paginator->currentPage(),
                'perPage' => $paginator->perPage(),
                'lastPage' => max(1, $paginator->lastPage()),
            ],
        ]);
    }

    public function stats(): JsonResponse
    {
        $total = Employer::count();
        $active = Employer::where('status', 'active')->count();
        $suspended = Employer::where('status', 'suspended')->count();
        $employees = EmployerEmployee::count();
        $activeEmployees = EmployerEmployee::where('status', 'active')->count();
        $departments = EmployerDepartment::count();
        $expiringSoon = Employer::whereNotNull('contract_end')
            ->whereDate('contract_end', '>=', now()->toDateString())
            ->whereDate('contract_end', '<=', now()->addDays(30)->toDateString())
            ->count();

        return response()->json([
            'data' => [
                'totalEmployers' => $total,
                'activeEmployers' => $active,
                'suspendedEmployers' => $suspended,
                'totalEmployees' => $employees,
                'activeEmployees' => $activeEmployees,
                'totalDepartments' => $departments,
                'expiringContracts' => $expiringSoon,
            ],
        ]);
    }

    public function show(Employer $employer): JsonResponse
    {
        $employer->loadCount(['employees', 'departments']);
        return response()->json(['data' => $this->serializeEmployer($employer)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateEmployer($request);
        $data['created_by'] = $request->user()?->id;

        $employer = DB::transaction(function () use ($data, $request) {
            $employer = Employer::create($data);
            $this->audit($request, $employer, 'employer.created', 'employer', (string) $employer->id, "Created employer {$employer->name}", [
                'after' => $employer->toArray(),
            ]);
            return $employer;
        });

        $employer->loadCount(['employees', 'departments']);
        return response()->json(['data' => $this->serializeEmployer($employer)], 201);
    }

    public function update(Request $request, Employer $employer): JsonResponse
    {
        $data = $this->validateEmployer($request, $employer);
        $before = $employer->toArray();

        DB::transaction(function () use ($request, $employer, $data, $before) {
            $employer->fill($data);
            $employer->save();
            $this->audit($request, $employer, 'employer.updated', 'employer', (string) $employer->id, "Updated employer {$employer->name}", [
                'before' => $before,
                'after' => $employer->fresh()->toArray(),
            ]);
        });

        $employer->loadCount(['employees', 'departments']);
        return response()->json(['data' => $this->serializeEmployer($employer->fresh())]);
    }

    public function destroy(Request $request, Employer $employer): JsonResponse
    {
        $before = $employer->toArray();
        $name = $employer->name;
        DB::transaction(function () use ($request, $employer, $before, $name) {
            $this->audit($request, $employer, 'employer.deleted', 'employer', (string) $employer->id, "Deleted employer {$name}", [
                'before' => $before,
            ]);
            $employer->delete();
        });

        return response()->json(['ok' => true, 'message' => 'Employer deleted.']);
    }

    // Departments
    public function departments(Employer $employer): JsonResponse
    {
        $items = $employer->departments()->withCount('employees')->orderBy('name')->get();
        return response()->json([
            'data' => $items->map(fn (EmployerDepartment $d) => [
                'id' => $d->id,
                'employerId' => $d->employer_id,
                'name' => $d->name,
                'code' => $d->code,
                'managerName' => $d->manager_name,
                'budgetMonthly' => $d->budget_monthly !== null ? (float) $d->budget_monthly : null,
                'isActive' => (bool) $d->is_active,
                'employeesCount' => (int) ($d->employees_count ?? 0),
                'createdAt' => optional($d->created_at)->toISOString(),
            ])->values(),
        ]);
    }

    public function storeDepartment(Request $request, Employer $employer): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:40'],
            'manager_name' => ['nullable', 'string', 'max:120'],
            'budget_monthly' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $data['name'] = trim($data['name']);
        $data['is_active'] = (bool) ($data['is_active'] ?? true);

        $department = $employer->departments()->create($data);
        $this->audit($request, $employer, 'department.created', 'department', (string) $department->id, "Created department {$department->name}", ['after' => $department->toArray()]);

        $department->loadCount('employees');
        return response()->json(['data' => $this->serializeDepartment($department)], 201);
    }

    public function updateDepartment(Request $request, Employer $employer, EmployerDepartment $department): JsonResponse
    {
        $this->assertBelongsToEmployer($employer, $department->employer_id);
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'code' => ['nullable', 'string', 'max:40'],
            'manager_name' => ['nullable', 'string', 'max:120'],
            'budget_monthly' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ]);
        $before = $department->toArray();
        $department->fill($data);
        $department->save();
        $this->audit($request, $employer, 'department.updated', 'department', (string) $department->id, "Updated department {$department->name}", [
            'before' => $before,
            'after' => $department->fresh()->toArray(),
        ]);
        $department->loadCount('employees');
        return response()->json(['data' => $this->serializeDepartment($department->fresh())]);
    }

    public function destroyDepartment(Request $request, Employer $employer, EmployerDepartment $department): JsonResponse
    {
        $this->assertBelongsToEmployer($employer, $department->employer_id);
        $name = $department->name;
        $before = $department->toArray();
        $department->delete();
        $this->audit($request, $employer, 'department.deleted', 'department', (string) $before['id'], "Deleted department {$name}", ['before' => $before]);
        return response()->json(['ok' => true]);
    }

    // Employees
    public function employees(Request $request, Employer $employer): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', 'max:30'],
            'department_id' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $q = trim((string) ($data['q'] ?? ''));
        $perPage = (int) ($data['per_page'] ?? 50);

        $query = $employer->employees()->with('department:id,name')
            ->when($q !== '', function ($query) use ($q) {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
                $query->where(function ($inner) use ($like) {
                    $inner->where('name', 'like', $like)
                        ->orWhere('phone', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhere('employee_code', 'like', $like)
                        ->orWhere('title', 'like', $like);
                });
            })
            ->when(! empty($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->when(! empty($data['department_id']), fn ($query) => $query->where('department_id', $data['department_id']))
            ->orderBy('name');

        $paginator = $query->paginate($perPage);
        return response()->json([
            'data' => collect($paginator->items())->map(fn (EmployerEmployee $e) => $this->serializeEmployee($e))->values(),
            'meta' => [
                'total' => $paginator->total(),
                'page' => $paginator->currentPage(),
                'perPage' => $paginator->perPage(),
                'lastPage' => max(1, $paginator->lastPage()),
            ],
        ]);
    }

    public function storeEmployee(Request $request, Employer $employer): JsonResponse
    {
        $data = $this->validateEmployee($request, $employer);
        $employee = $employer->employees()->create($data);
        $this->audit($request, $employer, 'employee.created', 'employee', (string) $employee->id, "Created employee {$employee->name}", ['after' => $employee->toArray()]);
        $employee->load('department:id,name');
        return response()->json(['data' => $this->serializeEmployee($employee)], 201);
    }

    public function updateEmployee(Request $request, Employer $employer, EmployerEmployee $employee): JsonResponse
    {
        $this->assertBelongsToEmployer($employer, $employee->employer_id);
        $data = $this->validateEmployee($request, $employer, $employee);
        $before = $employee->toArray();
        $employee->fill($data);
        $employee->save();
        $this->audit($request, $employer, 'employee.updated', 'employee', (string) $employee->id, "Updated employee {$employee->name}", [
            'before' => $before,
            'after' => $employee->fresh()->toArray(),
        ]);
        $employee->load('department:id,name');
        return response()->json(['data' => $this->serializeEmployee($employee->fresh())]);
    }

    public function destroyEmployee(Request $request, Employer $employer, EmployerEmployee $employee): JsonResponse
    {
        $this->assertBelongsToEmployer($employer, $employee->employer_id);
        $before = $employee->toArray();
        $name = $employee->name;
        $employee->delete();
        $this->audit($request, $employer, 'employee.deleted', 'employee', (string) $before['id'], "Deleted employee {$name}", ['before' => $before]);
        return response()->json(['ok' => true]);
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $data = $request->validate([
            'employer_id' => ['nullable', 'integer'],
            'action' => ['nullable', 'string', 'max:60'],
            'q' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $q = trim((string) ($data['q'] ?? ''));
        $perPage = (int) ($data['per_page'] ?? 30);

        $query = EmployerAuditLog::query()
            ->with(['employer:id,name', 'actor:id,name'])
            ->when(! empty($data['employer_id']), fn ($query) => $query->where('employer_id', $data['employer_id']))
            ->when(! empty($data['action']), fn ($query) => $query->where('action', $data['action']))
            ->when($q !== '', function ($query) use ($q) {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
                $query->where(function ($inner) use ($like) {
                    $inner->where('summary', 'like', $like)
                        ->orWhere('entity_type', 'like', $like)
                        ->orWhere('action', 'like', $like);
                });
            })
            ->orderByDesc('created_at');

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn (EmployerAuditLog $log) => [
                'id' => $log->id,
                'employerId' => $log->employer_id,
                'employerName' => $log->employer?->name,
                'actorUserId' => $log->actor_user_id,
                'actorName' => $log->actor?->name,
                'action' => $log->action,
                'entityType' => $log->entity_type,
                'entityId' => $log->entity_id,
                'summary' => $log->summary,
                'meta' => $log->meta,
                'ip' => $log->ip,
                'createdAt' => optional($log->created_at)->toISOString(),
            ])->values(),
            'meta' => [
                'total' => $paginator->total(),
                'page' => $paginator->currentPage(),
                'perPage' => $paginator->perPage(),
                'lastPage' => max(1, $paginator->lastPage()),
            ],
        ]);
    }

    private function validateEmployer(Request $request, ?Employer $employer = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'code' => ['nullable', 'string', 'max:40', Rule::unique('employers', 'code')->ignore($employer?->id)],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'contact_email' => ['nullable', 'email', 'max:160'],
            'address' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', Rule::in(['active', 'inactive', 'suspended'])],
            'contract_start' => ['nullable', 'date'],
            'contract_end' => ['nullable', 'date', 'after_or_equal:contract_start'],
            'billing_cycle' => ['nullable', 'string', Rule::in(['monthly', 'weekly', 'per_trip'])],
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
            'monthly_trip_limit' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        foreach (['name', 'code', 'contact_name', 'contact_phone', 'contact_email', 'address', 'notes'] as $key) {
            if (array_key_exists($key, $data) && is_string($data[$key])) {
                $trimmed = trim($data[$key]);
                $data[$key] = $trimmed === '' ? null : $trimmed;
            }
        }
        $data['name'] = $data['name'] ?? $request->input('name');
        $data['status'] = $data['status'] ?? ($employer?->status ?? 'active');
        $data['billing_cycle'] = $data['billing_cycle'] ?? ($employer?->billing_cycle ?? 'monthly');
        return $data;
    }

    private function validateEmployee(Request $request, Employer $employer, ?EmployerEmployee $employee = null): array
    {
        $data = $request->validate([
            'department_id' => [
                'nullable',
                'integer',
                Rule::exists('employer_departments', 'id')->where(fn ($q) => $q->where('employer_id', $employer->id)),
            ],
            'passenger_id' => ['nullable', 'integer', 'exists:passengers,id'],
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:160'],
            'employee_code' => ['nullable', 'string', 'max:40'],
            'title' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', Rule::in(['active', 'inactive', 'suspended'])],
            'monthly_trip_limit' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'hired_at' => ['nullable', 'date'],
            'terminated_at' => ['nullable', 'date'],
        ]);

        foreach (['name', 'phone', 'email', 'employee_code', 'title', 'notes'] as $key) {
            if (array_key_exists($key, $data) && is_string($data[$key])) {
                $trimmed = trim($data[$key]);
                $data[$key] = $trimmed === '' ? null : $trimmed;
            }
        }
        $data['status'] = $data['status'] ?? ($employee?->status ?? 'active');

        if (! empty($data['employee_code'])) {
            $exists = EmployerEmployee::query()
                ->where('employer_id', $employer->id)
                ->where('employee_code', $data['employee_code'])
                ->when($employee, fn ($q) => $q->where('id', '!=', $employee->id))
                ->exists();
            if ($exists) {
                abort(response()->json([
                    'message' => 'Employee code already exists for this employer.',
                    'errors' => ['employee_code' => ['Employee code already exists for this employer.']],
                ], 422));
            }
        }

        return $data;
    }

    private function assertBelongsToEmployer(Employer $employer, int $ownerId): void
    {
        if ((int) $employer->id !== (int) $ownerId) {
            abort(404, 'Not found.');
        }
    }

    private function audit(Request $request, ?Employer $employer, string $action, string $entityType, ?string $entityId, string $summary, array $meta = []): void
    {
        $actor = $request->user();

        EmployerAuditLog::create([
            'employer_id' => $employer?->id,
            'actor_user_id' => $actor?->id,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'summary' => $summary,
            'meta' => $meta ?: null,
            'ip' => $request->ip(),
        ]);

        // Also write to generic system audit log for system-wide visibility.
        try {
            AuditLog::create([
                'id' => (string) Str::uuid(),
                'company_id' => $employer?->company_id ?: ($actor?->company_id ?? null),
                'actor_name' => $actor?->name ?? 'System',
                'actor_role' => $actor?->role ?? 'system',
                'action' => $action,
                'resource' => $entityType . ($entityId ? ':' . $entityId : ''),
                'details' => $summary,
                'ip_address' => $request->ip(),
            ]);
        } catch (\Throwable $e) {
            // Do not block business action if generic audit write fails.
        }
    }

    private function serializeEmployer(Employer $employer): array
    {
        return [
            'id' => $employer->id,
            'companyId' => $employer->company_id,
            'name' => $employer->name,
            'code' => $employer->code,
            'contactName' => $employer->contact_name,
            'contactPhone' => $employer->contact_phone,
            'contactEmail' => $employer->contact_email,
            'address' => $employer->address,
            'status' => $employer->status,
            'contractStart' => optional($employer->contract_start)->toDateString(),
            'contractEnd' => optional($employer->contract_end)->toDateString(),
            'billingCycle' => $employer->billing_cycle,
            'creditLimit' => $employer->credit_limit !== null ? (float) $employer->credit_limit : null,
            'monthlyTripLimit' => $employer->monthly_trip_limit !== null ? (int) $employer->monthly_trip_limit : null,
            'notes' => $employer->notes,
            'employeesCount' => (int) ($employer->employees_count ?? $employer->employees()->count()),
            'departmentsCount' => (int) ($employer->departments_count ?? $employer->departments()->count()),
            'createdAt' => optional($employer->created_at)->toISOString(),
            'updatedAt' => optional($employer->updated_at)->toISOString(),
        ];
    }

    private function serializeDepartment(EmployerDepartment $department): array
    {
        return [
            'id' => $department->id,
            'employerId' => $department->employer_id,
            'name' => $department->name,
            'code' => $department->code,
            'managerName' => $department->manager_name,
            'budgetMonthly' => $department->budget_monthly !== null ? (float) $department->budget_monthly : null,
            'isActive' => (bool) $department->is_active,
            'employeesCount' => (int) ($department->employees_count ?? 0),
            'createdAt' => optional($department->created_at)->toISOString(),
        ];
    }

    private function serializeEmployee(EmployerEmployee $employee): array
    {
        return [
            'id' => $employee->id,
            'employerId' => $employee->employer_id,
            'departmentId' => $employee->department_id,
            'departmentName' => $employee->department?->name,
            'passengerId' => $employee->passenger_id,
            'name' => $employee->name,
            'phone' => $employee->phone,
            'email' => $employee->email,
            'employeeCode' => $employee->employee_code,
            'title' => $employee->title,
            'status' => $employee->status,
            'monthlyTripLimit' => $employee->monthly_trip_limit !== null ? (int) $employee->monthly_trip_limit : null,
            'notes' => $employee->notes,
            'hiredAt' => optional($employee->hired_at)->toDateString(),
            'terminatedAt' => optional($employee->terminated_at)->toDateString(),
            'createdAt' => optional($employee->created_at)->toISOString(),
        ];
    }
}
