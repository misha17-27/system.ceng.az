<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Models\User;
use App\Support\Control\Duties;
use App\Support\Money\Money;
use App\Support\Notices;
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
            'had' => 'nullable|string|regex:/^\d{1,15}(,\d{1,15})*$/',
        ]);
    }

    private function fill(User $person, array $data, Request $request): void
    {
        $person->fill(['full_name' => $data['full_name'], 'username' => $data['username'], 'phone' => $data['phone'] ?? null]);
        if ($request->user()->isDirector()) {
            $person->can_view_costs = $request->boolean('can_view_costs');
            $person->can_use_assistant = $request->boolean('can_use_assistant');
        }
        // Whoever is new, switched on or off or has another role is another one in all projects.
        $isAnother = ! $person->exists || $person->isDirty('is_active') || $person->roles()->pluck('role')->sort()->values()->all() !== collect($data['roles'])->sort()->values()->all();
        $person->save();
        $isCalledOtherwise = $person->wasChanged(['full_name', 'phone']);
        $person->setRoles($data['roles']);
        // Only the ticks that were changed count. While the form was open, others may have taken this person into a project or out of it.
        [$had, $has] = [array_filter(explode(',', $data['had'] ?? '')), $data['projects'] ?? []];
        [$left, $joined] = [array_diff($had, $has), array_diff($has, $had)];
        $person->memberProjects()->detach($left);
        $person->memberProjects()->syncWithoutDetaching($joined);
        Duties::sync();
        // The manager is told whom of the customer to call, and by which phone.
        $answers = $isCalledOtherwise ? $person->memberProjects()->wherePivot('may_approve', true)->pluck('projects.id')->all() : [];
        if ($isAnother || $left || $joined || $answers) {
            Money::exclusively(fn () => Notices::payments());
            // Who is warned of what depends on the team, and where nobody has a role the directors are asked, in every project: whatever happens there next counts it again.
            DB::table('projects')->when(! $isAnother, fn ($query) => $query->whereIn('id', [...$left, ...$joined, ...$answers]))->update(['reminded_on' => null]);
            // What concerns this person is counted at once, they may have opened the first page of the day already. Each project by itself: nobody else has to wait for all of them.
            DB::afterCommit(fn () => rescue(fn () => Notices::ofToday($person->fresh())));
        }
    }

    public function store(Request $request)
    {
        $person = new User;
        $data = $this->validated($request, $person);
        $code = $person->giveTemporaryPassword();
        DB::transaction(function () use ($person, $data, $request) {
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
            if (! $active || ! $user->usesAssistant()) {
                $user->dropAssistantKeys();
            }
            journal("Əməkdaş dəyişdirildi: {$user->username}");
        });

        return redirect()->route('users')->with('success', 'Dəyişikliklər saxlanıldı.');
    }

    public function reset(User $user)
    {
        $code = $user->giveTemporaryPassword();
        $user->save();
        $user->dropAssistantKeys();
        journal("Parol yeniləndi: {$user->username}");

        return $this->issued($user, $code);
    }

    private function issued(User $person, string $code)
    {
        return response()->view('users.issued', compact('person', 'code'))->header('Cache-Control', 'no-store');
    }
}
