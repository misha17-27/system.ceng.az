<?php

namespace Tests\Feature;

use App\Models\LogEntry;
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
