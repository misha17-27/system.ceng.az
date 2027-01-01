<?php

namespace App\Http\Controllers;

use App\Models\Preparation;
use App\Models\Project;
use App\Models\User;
use App\Support\Control\Control;
use App\Support\Control\Duties;
use App\Support\Money\Money;
use App\Support\Notices;
use App\Support\Role;
use App\Support\Text;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    /** What the journal says of a switch that is turned on, and of one that is turned off. */
    private const SWITCHES = [
        'is_active' => ['Hesab aktiv edildi', 'Hesab deaktiv edildi'],
        'can_view_costs' => ['Alış qiymətlərini və mənfəəti görür', 'Alış qiymətlərini və mənfəəti artıq görmür'],
        'can_use_assistant' => ['Səsli köməkçidən istifadə edir', 'Səsli köməkçidən artıq istifadə etmir'],
    ];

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
        return view('users.form', ['person' => $person, 'ticks' => implode(',', $this->ticks($person, $request->user())), 'roles' => $this->assignableRoles($request->user()), 'projects' => $this->projects()]);
    }

    /** @return array<int, string> what can be ticked, by id. Those that are over stand last and say so: with the years there are more and more of them. */
    private function projects(): array
    {
        $over = ['closed' => Project::STATUSES['closed'], ...Project::TENDERS];

        return Project::orderByRaw("case when status in ('closed', 'lost') then 1 else 0 end")->orderByDesc('id')->get(['id', 'code', 'name', 'status'])
            ->mapWithKeys(fn (Project $project) => [$project->id => $project->title().(isset($over[$project->status]) ? ' ('.Text::lower($over[$project->status]).')' : '')])->all();
    }

    /** Only the director hands out the director role. */
    private function assignableRoles(User $actor): array
    {
        return array_filter(Role::cases(), fn (Role $role) => $role !== Role::Director || $actor->isDirector());
    }

    /** The ticks of the card beside its roles and projects. A new account is on from the start, and only the director hands out the two rights. */
    private function switches(User $person, User $actor): array
    {
        return [...$person->exists ? ['is_active'] : [], ...$actor->isDirector() ? ['can_view_costs', 'can_use_assistant'] : []];
    }

    /** What is ticked on the card: the roles and the switches that are on. */
    private function ticks(User $person, User $actor): array
    {
        return [...$person->roles->pluck('role'), ...array_filter($this->switches($person, $actor), fn (string $switch) => $person->$switch)];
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
        ], ['username.unique' => self::taken($person)]);
    }

    /** A second press on the button takes the page with the password away, and nothing else would say how to get another one. */
    private static function taken(User $person): string
    {
        return 'Bu istifadəçi adı artıq var. '.($person->exists ? 'Başqa ad yazın.' : 'Hesabı indicə yaratmısınızsa, əməkdaşın səhifəsində “Yeni parol yarat” düyməsini basın. Əks halda başqa ad yazın.');
    }

    /**
     * @return list<string> what has changed of the roles and switches, as the journal says it: later the director asks who has given a right, and when
     */
    private function fill(User $person, array $data, Request $request): array
    {
        $person->fill(['full_name' => $data['full_name'], 'username' => $data['username'], 'phone' => $data['phone'] ?? null]);
        // Only the ticks that were changed on this page count, here and in the projects. While it was open, others may have switched this person off, given a role or taken one away.
        [$switches, $now] = [$this->switches($person, $request->user()), $this->ticks($person, $request->user())];
        $had = $request->has('had_ticks') ? explode(',', (string) $request->input('had_ticks')) : $now;
        $has = [...$data['roles'], ...array_filter($switches, $request->boolean(...))];
        $ticks = [...array_diff($now, array_diff($had, $has)), ...array_diff($has, $had)];
        $roles = array_diff($ticks, $switches);
        if (! $roles) {
            throw ValidationException::withMessages(['roles' => 'Siz yazarkən başqa əməkdaş rolları dəyişib. Səhifəni yeniləyin və rolları yenidən seçin.']);
        }
        [$former, $said] = [$person->roleNames(), []];
        foreach ($switches as $switch) {
            $person->$switch = in_array($switch, $ticks, true);
            if ($person->$switch !== in_array($switch, $now, true)) {
                $said[] = self::SWITCHES[$switch][$person->$switch ? 0 : 1];
            }
        }
        // Whoever is new, switched on or off or has another role is another one in all projects.
        $isAnother = ! $person->exists || $person->isDirty('is_active') || array_diff($roles, $now) || array_diff($now, $switches, $roles);
        try {
            $person->save();
        } catch (UniqueConstraintViolationException) {
            // Somebody has taken it since the form was checked, perhaps the first of two presses.
            throw ValidationException::withMessages(['username' => self::taken($person)]);
        }
        $isCalledOtherwise = $person->wasChanged(['full_name', 'phone']);
        $person->setRoles($roles);
        [$had, $has] = [array_filter(explode(',', $data['had'] ?? '')), $data['projects'] ?? []];
        [$left, $joined] = [array_diff($had, $has), array_diff($has, $had)];
        $person->memberProjects()->detach($left);
        $person->memberProjects()->syncWithoutDetaching($joined);
        Duties::sync();
        // The manager is told whom of the customer to call, and by which phone. Others are told who has not made the site ready, see Warnings::siteLacks().
        $named = $isCalledOtherwise ? [...$person->memberProjects()->where(fn (Builder $query) => $query->where('project_user.may_approve', true)->orWhere('project_user.may_agree', true))->pluck('projects.id'), ...Preparation::open()->where('responsible_id', $person->id)->pluck('project_id')] : [];
        if ($isAnother || $left || $joined || $named) {
            // Who is warned of what depends on the team, and where nobody has a role the directors are asked, in every project: whatever happens there next counts it again.
            DB::table('projects')->when(! $isAnother, fn ($query) => $query->whereIn('id', [...$left, ...$joined, ...$named]))->update(['reminded_on' => null]);
            Money::exclusively(fn () => Notices::payments());
            Notices::tenders();
            // What concerns this person is counted at once, they may have opened the first page of the day already. Each project by itself: nobody else has to wait for all of them.
            DB::afterCommit(fn () => rescue(fn () => Notices::ofToday($person->fresh())));
        }

        return $former === $person->roleNames() ? $said : ['Rollar: '.($former === '' ? '' : "{$former} → ").$person->roleNames(), ...$said];
    }

    /** @return list<int> the projects where this person can see to a work */
    private static function works(User $person): array
    {
        return $person->seesTasks() ? $person->visibleProjects()->pluck('projects.id')->all() : [];
    }

    /** Whoever is not there any more does nothing, but the work keeps the name. The one who reads this may be an administrator, who can not pass it on. */
    private static function leftBehind(User $person, Builder $projects): ?string
    {
        $work = Control::abandoned(User::whereKey($person->id), $projects)->countBy('kind')->map(fn (int $count, string $kind) => "{$count} {$kind}")->implode(', ');

        return $work === '' ? null : $person->full_name.($person->is_active ? ' layihəni daha görmür' : ' deaktiv edilib').", amma açıq işlər onun üzərində qalıb: {$work}. Şirkət rəhbəri və ya layihə rəhbəri onları".($person->is_active ? '' : ' “Nəzarət” bölməsində').' başqa əməkdaşa verməlidir.';
    }

    public function store(Request $request)
    {
        $person = new User;
        $data = $this->validated($request, $person);
        $code = $person->giveTemporaryPassword();
        DB::transaction(function () use ($person, $data, $request) {
            $said = $this->fill($person, $data, $request);
            journal(implode('. ', ["Əməkdaş yaradıldı: {$person->username}", ...$said]));
        });

        return $this->issued($person, $code);
    }

    public function update(Request $request, User $user)
    {
        $data = $this->validated($request, $user);
        $projects = all_or_nothing(function () use ($user, $data, $request) {
            // The cards are saved one after another, see Project::exclusively(): each goes on from what the one before has written, and two directors do not switch each other off.
            DB::table('users')->whereRaw('id = (select min(id) from users)')->update(['is_active' => DB::raw('is_active')]);
            [$wasDirector, $wasActive, $worked] = [$user->refresh()->isDirector(), $user->is_active, self::works($user)];
            $said = $this->fill($user, $data, $request);
            if ($wasDirector && User::where('is_active', true)->whereHas('roles', fn ($query) => $query->where('role', Role::Director->value))->doesntExist()) {
                throw ValidationException::withMessages(['roles' => 'Sistemdə ən azı bir aktiv şirkət rəhbəri qalmalıdır.']);
            }
            if ($wasActive && ! $user->is_active && $user->is($request->user())) {
                throw ValidationException::withMessages(['is_active' => 'Öz hesabınızı söndürə bilməzsiniz: dərhal sistemdən çıxarılarsınız. Bunu '.($wasDirector ? 'başqa ' : '').'şirkət rəhbəri edə bilər.']);
            }
            if (! $user->is_active || ! $user->usesAssistant()) {
                $user->dropAssistantKeys();
            }
            journal(implode('. ', ["Əməkdaş dəyişdirildi: {$user->username}", ...$said]));

            // Where this person does nothing from now on: everywhere, or where they were taken out or have not the role any more that saw the project.
            return match (true) {
                $wasActive && ! $user->is_active => Project::query(),
                ($lost = array_diff($worked, self::works($user))) !== [] => Project::whereIntegerInRaw('projects.id', $lost),
                default => null,
            };
        });

        return redirect()->route('users')->with(['success' => 'Dəyişikliklər saxlanıldı.', 'warning' => $projects ? self::leftBehind($user, $projects) : null]);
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
