<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\User;
use App\Support\Duties;
use App\Support\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function index()
    {
        return view('users.index', ['people' => User::with('roles')->orderByDesc('is_active')->orderBy('full_name')->get()]);
    }

    public function create(Request $request)
    {
        return $this->form($request, new User);
    }

    public function edit(Request $request, User $user)
    {
        return $this->form($request, $user);
    }

    private function form(Request $request, User $person)
    {
        return view('users.form', ['person' => $person, 'roles' => $this->assignableRoles($request->user()), 'projects' => Project::orderByDesc('id')->get()]);
    }

    /** Only the director hands out the director role. */
    private function assignableRoles(User $actor): array
    {
        return array_filter(Role::cases(), fn (Role $role) => $role !== Role::Director || $actor->isDirector());
    }

    private function validated(Request $request, User $person): array
    {
        $request->merge(['username' => mb_strtolower(trim((string) $request->input('username')))]);

        return $request->validate([
            'full_name' => 'required|string|max:150',
            'username' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9._-]+$/', Rule::unique('users')->ignore($person->id)],
            'phone' => 'nullable|string|max:40',
            'roles' => 'required|array',
            'roles.*' => ['distinct', Rule::in(array_column($this->assignableRoles($request->user()), 'value'))],
            'projects' => 'array',
            'projects.*' => 'integer|exists:projects,id',
        ]);
    }

    private function fill(User $person, array $data, Request $request): void
    {
        $person->fill(['full_name' => $data['full_name'], 'username' => $data['username'], 'phone' => $data['phone'] ?? null]);
        if ($request->user()->isDirector()) {
            $person->can_view_costs = $request->boolean('can_view_costs');
        }
        $person->save();
        $person->setRoles($data['roles']);
        $person->memberProjects()->sync($data['projects'] ?? []);
        Duties::sync();
    }

    public function store(Request $request)
    {
        $person = new User;
        $data = $this->validated($request, $person);
        $code = $this->temporaryPassword();
        DB::transaction(function () use ($person, $data, $request, $code) {
            $person->password = $code;
            $person->must_change_password = true;
            $this->fill($person, $data, $request);
            journal("Əməkdaş yaradıldı: {$person->username}");
        });

        return $this->issued($person, $code);
    }

    public function update(Request $request, User $user)
    {
        $data = $this->validated($request, $user);
        $active = $request->boolean('is_active');
        DB::transaction(function () use ($user, $data, $request, $active) {
            if ($user->isDirector() && ! ($active && in_array(Role::Director->value, $data['roles'], true))) {
                $others = User::where('is_active', true)->whereKeyNot($user->id)->whereHas('roles', fn ($query) => $query->where('role', Role::Director->value));
                if ($others->doesntExist()) {
                    throw ValidationException::withMessages(['roles' => 'Sistemdə ən azı bir aktiv şirkət rəhbəri qalmalıdır.']);
                }
            }
            $user->is_active = $active;
            $this->fill($user, $data, $request);
            journal("Əməkdaş dəyişdirildi: {$user->username}");
        });

        return redirect()->route('users')->with('success', 'Dəyişikliklər saxlanıldı.');
    }

    public function reset(User $user)
    {
        $code = $this->temporaryPassword();
        $user->password = $code;
        $user->must_change_password = true;
        $user->save();
        journal("Parol yeniləndi: {$user->username}");

        return $this->issued($user, $code);
    }

    private function issued(User $person, string $code)
    {
        return response()->view('users.issued', compact('person', 'code'))->header('Cache-Control', 'no-store');
    }

    private function temporaryPassword(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $part = fn () => implode('', array_map(fn () => $alphabet[random_int(0, strlen($alphabet) - 1)], range(1, 4)));

        return "{$part()}-{$part()}-{$part()}";
    }
}
