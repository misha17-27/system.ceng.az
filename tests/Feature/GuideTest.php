<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\BuildsProject;
use Tests\TestCase;

/** Everybody reads on the site what lies on paper in docs/tehvil. */
class GuideTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
    }

    public function test_everybody_opens_the_instruction_of_their_role_from_the_menu(): void
    {
        foreach (Role::cases() as $role) {
            $this->switchTo($role->value)->get(route('password'))->assertOk()->assertSee('href="'.route('guide').'"', false);
            $page = $this->get(route('guide'))->assertOk()->assertSee("<h1>{$role->label()} üçün təlimat</h1>", false)->assertSee('Sistemə giriş')->assertDontSee('class="fill"', false);
            preg_match_all('~<a href="#(is\d+)">~', $page->getContent(), $tasks);
            $this->assertGreaterThan(3, count($tasks[1]), $role->value);
            foreach ($tasks[1] as $place) {
                $page->assertSee("<h2 id=\"{$place}\">", false);
            }
            preg_match_all('~<img src="([^"]*/sekil/[^"]+)" alt="[^"]+" width="\d+" height="\d+"~', $page->getContent(), $pictures);
            $this->assertCount(substr_count($this->source($role), '<figure>'), $pictures[1], $role->value);
            foreach ($pictures[1] as $url) {
                $picture = $this->get(html_entity_decode($url))->assertOk()->assertHeader('Content-Type', 'image/png');
                $this->assertStringContainsString('private', $picture->headers->get('Cache-Control'));
            }
            // A picture is no page: whoever is sent back does not land on it.
            $this->assertSame(route('guide'), session()->previousUrl());
            $pdf = $this->get(route('guide.pdf', $role->guide()))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', "inline; filename={$role->guide()}.pdf");
            $this->assertStringContainsString('private', $pdf->headers->get('Cache-Control'));
            $this->assertStringStartsWith('%PDF-', $pdf->baseResponse->getFile()->getContent());
        }
    }

    /** Whoever gives out accounts hands out the instructions with them. For anybody else another role's does not exist. */
    public function test_the_instruction_of_another_role_opens_only_for_who_gives_out_accounts(): void
    {
        foreach (Role::cases() as $role) {
            $givesOut = in_array($role, [Role::Director, Role::Admin], true);
            $page = $this->switchTo($role->value)->get(route('guide'));
            foreach (Role::cases() as $other) {
                $opens = $givesOut || $role === $other;
                foreach ([route('guide', $other->guide()), route('guide.pdf', $other->guide()), route('guide.picture', [$other->guide(), 1])] as $url) {
                    $this->assertSame($opens ? 200 : 404, $this->get($url)->getStatusCode(), "{$url} for {$role->value}");
                }
                if ($role !== $other) {
                    $this->assertSame($givesOut, str_contains($page->getContent(), 'href="'.route('guide', $other->guide()).'"'), "{$other->value} on the page of {$role->value}");
                }
            }
        }
        $this->switchTo('director');
        foreach (['telimat/yoxdur', 'telimat/yoxdur/pdf', 'telimat/rehber/sekil/0', 'telimat/rehber/sekil/99', 'telimat/rehber/sekil/99999999999999999999', 'telimat/..%2F..%2F.env/pdf'] as $address) {
            $this->get($address)->assertNotFound();
        }
    }

    public function test_a_person_with_two_roles_reads_both(): void
    {
        $this->people['both'] = $this->person('both', [Role::Foreman, Role::Storekeeper]);
        $this->switchTo('both')->get(route('guide'))->assertSee('İş icraçısı üçün təlimat')
            ->assertSee('href="'.route('guide', 'anbardar').'"', false)->assertDontSee(route('guide', 'maliyye'), false);
        $this->get(route('guide', 'anbardar'))->assertOk()->assertSee('Anbardar üçün təlimat')->assertSee('href="'.route('guide', 'is-icracisi').'"', false);
        $this->get(route('guide', 'maliyye'))->assertNotFound();
    }

    /** On paper the name and the telephone are written by hand. */
    public function test_it_says_whom_to_call(): void
    {
        $name = fn (string $who, string $full, string $phone): bool => $this->people[$who]->forceFill(['full_name' => $full, 'phone' => $phone])->save();
        $name('admin', 'Nigar Əliyeva', '+994 50 111 22 33');
        $name('manager', 'Rauf Həsənov', '+994 50 444 55 66');
        $name('director', 'Samir Quliyev', '+994 50 777 88 99');
        $this->switchTo('foreman')->get(route('guide'))->assertSee('Nigar Əliyeva')->assertSee('href="tel:+994501112233"', false)->assertDontSee('Samir Quliyev');
        $this->switchTo('admin')->get(route('guide'))->assertSee('Samir Quliyev')->assertSee('href="tel:+994507778899"', false);
        // Telephones of the staff stay inside, the customer knows the name from the cabinet.
        $this->switchTo('customer')->get(route('guide'))->assertSee('Rauf Həsənov')->assertDontSee('444 55 66')->assertDontSee('tel:', false)->assertDontSee('Nigar Əliyeva')->assertDontSee('Samir Quliyev');
        // With several projects everybody is named once.
        $second = $this->makeProject('Bağça');
        $second->members()->attach([$this->people['customer']->id, $this->people['manager']->id]);
        $third = $this->makeProject('Xəstəxana');
        $third->members()->attach([$this->people['customer']->id, $this->person('leyla', [Role::Manager])->id]);
        $page = $this->get(route('guide'))->assertSee('<li><b>Leyla</b></li>', false);
        $this->assertSame(1, substr_count($page->getContent(), 'Rauf Həsənov'));
        $this->switchTo('director')->get(route('guide'))->assertSee('Nigar Əliyeva');
        // Whose instruction it is matters: a director who looks into another one is not told whom to call.
        $this->get(route('guide', 'anbardar'))->assertDontSee('Kömək lazımdırsa');

        $this->people['admin']->forceFill(['is_active' => false])->save();
        $this->switchTo('foreman')->get(route('guide'))->assertSee('Samir Quliyev')->assertDontSee('Nigar Əliyeva');
        $this->switchTo('director')->get(route('guide'))->assertOk()->assertDontSee('Kömək lazımdırsa');
    }

    public function test_a_newcomer_is_told_where_it_is(): void
    {
        $this->people['foreman']->forceFill(['must_change_password' => true])->save();
        $change = fn (string $old, string $new) => $this->post(route('password.save'), ['current_password' => $old, 'password' => $new, 'password_confirmation' => $new]);
        $this->switchTo('foreman');
        $change('Korpu-tikinti-77', 'Beton-tikinti-88')->assertSessionHas('success', 'Parol dəyişdirildi. Nəyi necə etmək «Təlimat» səhifəsində yazılıb.');
        $change('Beton-tikinti-88', 'Kran-tikinti-99')->assertSessionHas('success', 'Parol dəyişdirildi.');
    }

    public function test_the_instruction_is_handed_out_with_the_first_password(): void
    {
        $page = $this->switchTo('admin')->post(route('users.store'), ['form_key' => $this->key(), 'full_name' => 'Elvin Məmmədov', 'username' => 'elvin.m', 'roles' => ['foreman', 'storekeeper'], 'projects' => [$this->project->id], 'is_active' => '1'])->assertOk();
        $this->assertTrue(User::where('username', 'elvin.m')->exists());
        foreach (['is-icracisi', 'anbardar'] as $name) {
            // In a window of its own: the password is shown once, and the way back to it would send the form again.
            $page->assertSee('href="'.route('guide.pdf', $name).'" target="_blank"', false);
        }
        $page->assertDontSee(route('guide.pdf', 'maliyye'), false);
    }

    /** A paper is printed once and read for years. A button that gets another name gets it there too, and the PDF is printed again. */
    public function test_every_button_that_an_instruction_names_is_on_the_site(): void
    {
        $site = collect([...File::allFiles(resource_path('views')), ...File::allFiles(app_path())])->map->getContents()->implode("\n");
        $missing = [];
        foreach (Role::cases() as $role) {
            preg_match_all('~<b>«([^»]+)»</b>~u', html_entity_decode($this->source($role)), $names);
            $this->assertNotEmpty($names[1], $role->value);
            foreach (array_unique($names[1]) as $name) {
                // Three dots stand for a sum.
                foreach (explode('…', $name) as $part) {
                    $missing = str_contains($site, $part) ? $missing : [...$missing, "{$role->guide()}: {$name}"];
                }
            }
        }
        $this->assertSame([], $missing);
    }

    public function test_every_paper_is_whole(): void
    {
        $shown = [];
        foreach (Role::cases() as $role) {
            $this->assertStringContainsString("<title>{$role->label()} üçün təlimat</title>", $this->source($role));
            // The page cuts the paper here and writes the rest itself.
            $this->assertMatchesRegularExpression('~<section class="task plain">\s*<h2>Kömək lazımdırsa</h2>\s*<div class="fill">[^\n]*</div>\s*<p>[^\n]*</p>\s*</section>\s*</html>\s*$~u', $this->source($role), $role->value);
            preg_match_all('~<img src="sekil/([^"]+)" alt="[^"]+">~', $this->source($role), $pictures);
            foreach ($pictures[1] as $picture) {
                $this->assertStringStartsWith("{$role->guide()}-", $picture);
                $shown[] = $picture;
            }
        }
        $this->assertEqualsCanonicalizing(array_map(fn ($file) => $file->getFilename(), File::files(base_path('docs/tehvil/menbe/sekil'))), $shown);
    }

    private function source(Role $role): string
    {
        return File::get(base_path("docs/tehvil/menbe/{$role->guide()}.html"));
    }
}
