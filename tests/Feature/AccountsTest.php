<?php

namespace Tests\Feature;

use App\Models\LogEntry;
use App\Models\Project;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\TestCase;

/** Forgotten passwords, and what nobody does to their own account. */
class AccountsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
    }

    private function signsIn(string $username, string $password): TestResponse
    {
        auth()->logout();
        $this->flushSession();

        return $this->post(route('login'), compact('username', 'password'));
    }

    public function test_a_new_password_opens_the_sign_in_that_wrong_ones_have_closed(): void
    {
        $foreman = $this->people['foreman'];
        foreach (['foreman', 'buyer'] as $who) {
            for ($i = 0; $i < 5; $i++) {
                $this->signsIn($who, 'yanlis-parol')->assertSessionHasErrors(['username' => 'İstifadəçi adı və ya parol yanlışdır.']);
            }
        }
        $closed = ['username' => 'Çox sayda səhv cəhd oldu. 15 dəqiqə sonra yenidən yoxlayın.'];
        $this->signsIn('foreman', 'Korpu-tikinti-77')->assertSessionHasErrors($closed);

        $code = $this->switchTo('admin')->post(route('users.reset', $foreman->id))->assertOk()->viewData('code');
        $this->signsIn('foreman', $code)->assertSessionHasNoErrors()->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($foreman);
        // Nobody else gets in through that.
        $this->signsIn('buyer', 'Korpu-tikinti-77')->assertSessionHasErrors($closed);
    }

    /** @return array{string, list<string>, list<string>} what the closed field says, what can be ticked, and what is ticked */
    private function choice(string $page): array
    {
        $this->assertSame(1, preg_match('~<details class="pick"[^>]*><summary><span>(.*?)</span></summary>(.*?)</details>~su', $page, $field), 'the field is closed when the page opens');
        preg_match_all('~name="projects\[\]" value="(\d+)"( checked)?\s*> <span>(.*?)</span>~u', $field[2], $rows);

        return [html_entity_decode($field[1]), array_map(html_entity_decode(...), $rows[3]), array_map(html_entity_decode(...), array_values(array_intersect_key($rows[3], array_filter($rows[2]))))];
    }

    /** With the years there are many projects: they are ticked in a field that opens, and closed it says which ones are. */
    public function test_projects_are_ticked_in_a_field_that_opens(): void
    {
        [$school, $shop, $over, $bid] = [$this->makeProject('Məktəb "Günəş"'), $this->makeProject('Mağaza'), $this->makeProject('Köhnə anbar'), $this->makeProject('Körpü')];
        $over->update(['status' => 'closed']);
        $bid->update(['status' => 'lost']);
        $title = fn (Project $project, string $is = '') => $project->fresh()->title().$is;
        $foreman = $this->people['foreman'];
        $foreman->memberProjects()->sync([$shop->id, $over->id]);
        $all = [$title($shop), $title($school), $title($this->project), $title($bid, ' (tender arxivi)'), $title($over, ' (bağlanıb)')];

        // What is over stands last, and nothing is ticked for whoever is new.
        $page = $this->switchTo('admin')->get(route('users.create'))->assertOk()->assertDontSee('type="search" placeholder="Layihənin', false);
        $this->assertSame(['Layihə seçilməyib', $all, []], $this->choice($page->getContent()));

        // What is ticked stands first: nobody looks for it in a long list.
        $ticked = [$title($shop), $title($over, ' (bağlanıb)')];
        $mine = [...$ticked, ...array_values(array_diff($all, $ticked))];
        $this->assertSame(['2 layihə: '.implode('; ', $ticked), $mine, $ticked], $this->choice($this->get(route('users.edit', $foreman))->assertOk()->getContent()));

        // A mistake in another field leaves the ticks as they were made, and the field says so.
        $card = ['_token' => 'x', 'full_name' => '', 'username' => 'foreman', 'roles' => ['foreman'], 'is_active' => 1, 'had' => "{$shop->id},{$over->id}", 'projects' => [$school->id]];
        $answer = $this->from(route('users.edit', $foreman))->followingRedirects()->put(route('users.update', $foreman), $card)->assertOk();
        $this->assertSame(['1 layihə: '.$title($school), [$title($school), ...array_values(array_diff($all, [$title($school)]))], [$title($school)]], $this->choice($answer->getContent()));
        $this->assertEqualsCanonicalizing([$shop->id, $over->id], $foreman->memberProjects()->pluck('projects.id')->all());

        $this->put(route('users.update', $foreman), ['full_name' => 'Əli Həsənov'] + $card)->assertSessionHasNoErrors();
        $this->assertSame([$school->id], $foreman->memberProjects()->pluck('projects.id')->all());
    }

    public function test_a_long_list_of_projects_can_be_searched(): void
    {
        for ($i = 1; $i <= 7; $i++) {
            $this->makeProject("Məktəb {$i}");
        }
        $search = 'type="search" placeholder="Layihənin kodu və ya adı"';
        $this->switchTo('admin')->get(route('users.create'))->assertOk()->assertDontSee($search, false);
        $this->makeProject('Məktəb 8');
        // Without the script it would do nothing: the script shows it.
        $this->assertMatchesRegularExpression('~<input '.$search.'[^>]* hidden>.*Belə layihə yoxdur\.~su', $this->get(route('users.create'))->getContent());
        $this->assertFileExists(public_path('js/secim.js'));
    }

    public function test_nobody_switches_off_their_own_account(): void
    {
        $this->people['second'] = $this->person('second', [Role::Director]);
        foreach (['admin' => 'Bunu şirkət rəhbəri edə bilər.', 'second' => 'Bunu başqa şirkət rəhbəri edə bilər.'] as $who => $whom) {
            $person = $this->people[$who];
            $card = ['full_name' => 'Yeni Ad', 'username' => $person->username, 'roles' => $person->roles->pluck('role')->all()];
            $this->switchTo($who)->from(route('users.edit', $person))->followingRedirects()->put(route('users.update', $person), $card)->assertOk()
                ->assertSee("Öz hesabınızı söndürə bilməzsiniz: dərhal sistemdən çıxarılarsınız. {$whom}")->assertSee('value="Yeni Ad"', false);
            $this->assertTrue($person->fresh()->is_active);
            $this->assertNotSame('Yeni Ad', $person->fresh()->full_name);
            $this->switchTo($who)->put(route('users.update', $person), [...$card, 'is_active' => 1])->assertSessionHasNoErrors();
            $this->assertSame('Yeni Ad', $person->fresh()->full_name);
            // Somebody else may do it.
            $this->switchTo('director')->put(route('users.update', $person), $card)->assertSessionHasNoErrors();
            $this->assertFalse($person->fresh()->is_active);
        }
    }

    /** On the site nobody may: the administrator would take over an account that sees more than they do. */
    public function test_the_only_director_gets_a_new_password_on_the_computer(): void
    {
        $director = $this->people['director'];
        $this->assertSame(0, Artisan::call('director:password', ['username' => ' '.mb_strtoupper($director->username)]));
        $this->assertSame(1, preg_match('/Password for the next sign-in: (\S+)/', Artisan::output(), $found));
        $this->assertSame("Parol yeniləndi: {$director->username}", LogEntry::latest('id')->first()->text);
        $this->signsIn($director->username, 'Korpu-tikinti-77')->assertSessionHasErrors('username');
        $this->signsIn($director->username, $found[1])->assertSessionHasNoErrors()->assertRedirect(route('home'));
        $this->get(route('home'))->assertRedirect(route('password'));

        $director->fresh()->forceFill(['is_active' => false])->save();
        foreach (['foreman', 'yoxdur', $director->username] as $other) {
            $this->assertSame(1, Artisan::call('director:password', ['username' => $other]));
            $this->assertStringContainsString('There is no director with this username.', Artisan::output());
        }
    }
}
