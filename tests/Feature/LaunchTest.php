<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\BuildsProject;
use Tests\TestCase;

/** What matters only on a real server. */
class LaunchTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    public function test_a_failure_is_told_in_plain_words_and_without_its_cause(): void
    {
        $this->buildProject();
        config(['app.debug' => false]);
        Route::middleware('web')->get('/sinaq', fn () => throw new RuntimeException('Connection refused for user postgres'));
        foreach (['director', 'customer'] as $who) {
            $this->switchTo($who)->get('/sinaq')->assertStatus(500)->assertSee('Sistemdə xəta baş verdi')->assertDontSee('postgres')->assertDontSee('Server Error');
        }
    }

    public function test_pages_for_a_failure_and_for_an_update_do_not_need_the_database(): void
    {
        $this->buildProject();
        $this->switchTo('director');
        DB::enableQueryLog();
        foreach (['500' => 'Sistemdə xəta baş verdi', '503' => 'Sistem yenilənir'] as $code => $title) {
            $this->assertStringContainsString("<h1>{$title}</h1>", view("errors.{$code}")->render());
        }
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_the_first_director_is_made_on_the_server_once(): void
    {
        $this->app['env'] = 'production';
        $this->get(route('setup'))->assertNotFound();
        $this->get(route('login'))->assertOk();
        $this->assertSame(1, Artisan::call('director', ['username' => 'rəhbər', 'full_name' => 'Elçin Quliyev']));
        $this->assertSame(0, User::count());

        $this->assertSame(0, Artisan::call('director', ['username' => 'Rehber', 'full_name' => 'Elçin Quliyev']));
        $this->assertSame(1, preg_match('/first sign-in: (\S+)/', Artisan::output(), $found));
        $director = User::sole();
        $this->assertSame(['rehber', 'Elçin Quliyev', true], [$director->username, $director->full_name, $director->isDirector()]);
        // Outside of tests a form without its secret field is refused.
        $this->app['env'] = 'testing';
        $this->post(route('login'), ['username' => 'rehber', 'password' => $found[1]]);
        $this->assertAuthenticatedAs($director);
        $this->get(route('home'))->assertRedirect(route('password'));

        $this->assertSame(1, Artisan::call('director', ['username' => 'basqa', 'full_name' => 'Başqa']));
        $this->assertSame(1, User::count());
    }
}
