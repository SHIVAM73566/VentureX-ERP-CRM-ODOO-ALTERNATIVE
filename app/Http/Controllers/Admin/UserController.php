<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\User;
use App\Rules\StrongPassword;
use App\Services\AuditLogger;
use App\Services\CompanyContext;
use App\Services\PasswordPolicyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', User::class);

        $companyId = (int) CompanyContext::id();
        abort_if($companyId === 0, 403);

        $users = User::query()
            ->with('company', 'branch', 'department', 'roles')
            ->where('company_id', $companyId)
            ->when($request->filled('q'), function ($q) use ($request) {
                $search = $request->string('q');
                $q->where(function ($inner) use ($search) {
                    $inner->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%");
                });
            })
            ->when($request->filled('company_id'), fn ($q) => $q->where('company_id', $companyId))
            ->when($request->filled('role'), fn ($q) => $q->role($request->string('role')))
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return view('admin.users.index', [
            'users' => $users,
            'roles' => Role::orderBy('name')->get(),
            'companies' => Company::whereKey($companyId)->get(),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', User::class);

        return view('admin.users.form', $this->formData(new User));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', User::class);

        $companyId = (int) CompanyContext::id();
        abort_if($companyId === 0, 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'confirmed', new StrongPassword],
            'branch_id' => ['nullable', CompanyContext::existsInCompany('branches')],
            'department_id' => ['nullable', CompanyContext::existsInCompany('departments')],
            'job_title' => ['nullable', 'string', 'max:128'],
            'phone' => ['nullable', 'string', 'max:32'],
            'roles' => ['required', 'array'],
            'roles.*' => ['exists:roles,id'],
        ]);

        $data['company_id'] = $companyId;
        $this->assertCompanyOwnedBranch($data);

        $user = User::create($data);
        $user->syncRoles($data['roles']);

        PasswordPolicyService::remember($user, $user->password);
        $user->forceFill(['password_changed_at' => now()])->save();

        AuditLogger::log('create', 'users', $user, null, ['roles' => $data['roles']]);

        return redirect()->route('admin.users.index')->with('success', 'User created.');
    }

    public function edit(User $user): View
    {
        $this->authorize('update', $user);

        $user->load('roles');

        return view('admin.users.form', $this->formData($user));
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $companyId = (int) CompanyContext::id();
        abort_if($companyId === 0, 403);

        abort_unless((int) $user->company_id === $companyId, 404);
        $this->authorize('update', $user);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user)],
            'password' => ['nullable', 'string', 'confirmed', new StrongPassword],
            'branch_id' => ['nullable', CompanyContext::existsInCompany('branches')],
            'department_id' => ['nullable', CompanyContext::existsInCompany('departments')],
            'job_title' => ['nullable', 'string', 'max:128'],
            'phone' => ['nullable', 'string', 'max:32'],
            'is_active' => ['sometimes', 'boolean'],
            'roles' => ['required', 'array'],
            'roles.*' => ['exists:roles,id'],
        ]);

        $oldRoles = $user->roles->pluck('id')->all();
        $changingPassword = ! empty($data['password']);

        if ($changingPassword && PasswordPolicyService::reused($user, $data['password'])) {
            return back()->withErrors([
                'password' => 'You recently used this password. Choose a different one.',
            ])->withInput();
        }

        if (empty($data['password'])) {
            unset($data['password']);
        }

        $this->assertCompanyOwnedBranch($data);
        $data['company_id'] = $companyId;

        $user->update($data);

        // The route is limited to tenant super admins, so role assignment is
        // scoped to the actor's own company by the company check above.
        $user->syncRoles($data['roles']);

        // A privileged user editing their own roles must not keep a session
        // whose cached authorization state predates the privilege change.
        if ($user->is(auth()->user())) {
            $request->session()->regenerate();
        }

        if ($changingPassword) {
            PasswordPolicyService::remember($user, $user->password);
            $user->forceFill(['password_changed_at' => now()])->save();

            if (config('security.password.revoke_sessions_on_change', true)) {
                DB::table('sessions')
                    ->where('user_id', $user->id)
                    ->where('id', '!=', session()->getId())
                    ->delete();
            }
        }

        AuditLogger::updated($user, ['roles' => $oldRoles]);

        return redirect()->route('admin.users.index')->with('success', 'User updated.');
    }

    public function destroy(User $user): RedirectResponse
    {
        $this->authorize('delete', $user);

        if ($user->is(auth()->user())) {
            return back()->with('error', 'You cannot delete your own account.');
        }

        $user->delete();
        AuditLogger::deleted($user);

        return redirect()->route('admin.users.index')->with('success', 'User deleted.');
    }

    protected function formData(User $user): array
    {
        $companyId = (int) CompanyContext::id();

        $companies = Company::whereKey($companyId)->get();
        $branches = Branch::where('company_id', $companyId)->orderBy('name')->get();
        $departments = Department::where('company_id', $companyId)->orderBy('name')->get();

        return [
            'user' => $user,
            'companies' => $companies,
            'branches' => $branches,
            'departments' => $departments,
            'roles' => Role::orderBy('name')->get(),
        ];
    }

    protected function assertCompanyOwnedBranch(array $data): void
    {
        if (! empty($data['branch_id'])) {
            $branch = Branch::find($data['branch_id']);
            if ($branch && (int) $branch->company_id !== (int) $data['company_id']) {
                abort(422, 'The selected branch does not belong to the selected company.');
            }
        }

        if (! empty($data['department_id'])) {
            $department = Department::find($data['department_id']);
            if ($department && (int) $department->company_id !== (int) $data['company_id']) {
                abort(422, 'The selected department does not belong to the selected company.');
            }
        }
    }
}
