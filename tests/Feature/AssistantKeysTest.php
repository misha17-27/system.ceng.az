<?php

namespace Tests\Feature;

use App\Models\AssistantKey;
use App\Models\LogEntry;
use App\Support\Assistant\Mcp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\AsksAssistant;
use Tests\BuildsProject;
use Tests\TestCase;
use ZipArchive;

/** Step 14: who may use the assistant, and the keys it comes with. */
class AssistantKeysTest extends TestCase
{
    use AsksAssistant, BuildsProject, RefreshDatabase;

    private const STAFF = ['manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance', 'pricer'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
    }

    private function works(string $key): bool
    {
        return $this->question('tools/list', key: $key)->status() === 200;
    }

    public function test_the_page_opens_to_the_director_and_to_those_whom_the_director_allows(): void
    {
        $this->switchTo('director')->get(route('assistant'))->assertOk()->assertSee('Hələ açar yoxdur');
        $this->get(route('home'))->assertSee('Səsli köməkçi');
        foreach ([...self::STAFF, 'admin', 'customer'] as $who) {
            $this->switchTo($who)->get(route('assistant'))->assertForbidden();
            $this->post(route('assistant.store'), ['name' => 'Telefon', 'months' => 1, 'form_key' => $this->key()])->assertForbidden();
            $this->get(route('assistant.program'))->assertForbidden();
            $this->get(route('home'))->assertDontSee('Səsli köməkçi');
        }
        $this->allow(...self::STAFF, ...['admin', 'customer']);
        foreach (self::STAFF as $who) {
            $this->switchTo($who)->get(route('assistant'))->assertOk();
            $this->get(route('home'))->assertSee('Səsli köməkçi');
        }
        // There is nothing to ask for them, whatever has been ticked.
        foreach (['admin', 'customer'] as $who) {
            $this->switchTo($who)->get(route('assistant'))->assertForbidden();
        }
        $this->assertSame(0, AssistantKey::count());
    }

    public function test_only_the_director_allows_it(): void
    {
        $foreman = $this->people['foreman'];
        $form = ['full_name' => 'Əli Həsənov', 'username' => 'foreman', 'roles' => ['foreman'], 'projects' => [$this->project->id], 'is_active' => 1, 'can_use_assistant' => 1];
        $edit = route('users.edit', $foreman->id);
        $this->switchTo('admin')->get($edit)->assertOk()->assertDontSee('can_use_assistant');
        $this->put(route('users.update', $foreman->id), $form)->assertSessionHasNoErrors();
        $this->assertFalse($foreman->fresh()->can_use_assistant);
        $this->switchTo('director')->get($edit)->assertSee('can_use_assistant');
        $this->put(route('users.update', $foreman->id), $form)->assertSessionHasNoErrors();
        $this->assertTrue($foreman->fresh()->can_use_assistant);
        // The administrator changes something else, and it stays.
        $this->switchTo('admin')->put(route('users.update', $foreman->id), [...$form, 'can_use_assistant' => null])->assertSessionHasNoErrors();
        $this->assertTrue($foreman->fresh()->can_use_assistant);
    }

    public function test_a_key_is_shown_once_and_only_its_mark_is_kept(): void
    {
        $page = $this->switchTo('director')->post(route('assistant.store'), ['name' => 'İş kompüteri', 'months' => 3, 'form_key' => $this->key()])->assertOk()->assertSee('Bu açar yalnız bir dəfə göstərilir');
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $this->assertSame(1, preg_match('/ceng_[0-9a-f]{40}/', $page->getContent(), $found));
        [$text, $key] = [$found[0], AssistantKey::sole()];
        $this->assertSame([hash('sha256', $text), substr($text, -4), today()->addMonthsNoOverflow(3)->format('Y-m-d')], [$key->hash, $key->tail, $key->expires_at->format('Y-m-d')]);
        foreach (['assistant_keys', 'log_entries'] as $table) {
            $this->assertStringNotContainsString(substr($text, 5, 20), json_encode(DB::table($table)->get()), $table);
        }
        $this->get(route('assistant'))->assertSee('İş kompüteri')->assertSee('…'.substr($text, -4))->assertDontSee($text)->assertSee('Hələ istifadə edilməyib');
        $this->assertTrue($this->works($text));
        $this->switchTo('director')->get(route('assistant'))->assertSee('Son istifadə: '.now()->format('d.m.Y H:i'));
    }

    public function test_a_second_press_shows_the_same_key(): void
    {
        $form = ['name' => 'Telefon', 'months' => 1, 'form_key' => $this->key()];
        $first = $this->assistantKey('director', $form);
        $this->assertSame([$first, 1], [$this->assistantKey('director', $form), AssistantKey::count()]);
        // The same number in the form of another person is another key.
        $this->allow('foreman');
        $this->assertNotSame($first, $this->assistantKey('foreman', $form));
        // So it is after "Back" in the browser and another choice: the first key is on another device by now.
        foreach ([['name' => 'İş kompüteri'], ['months' => 12]] as $more) {
            $this->assertNotSame($first, $second = $this->assistantKey('director', [...$form, ...$more]));
            $this->assertSame([true, true], [$this->works($first), $this->works($second)]);
        }
        $this->assertSame(['Telefon 1', 'İş kompüteri 1', 'Telefon 12'], $this->people['director']->assistantKeys()->orderBy('id')->get()->map(fn (AssistantKey $key) => $key->name.' '.round(now()->diffInMonths($key->expires_at)))->all());
        // Going back to the form after the key was switched off does not bring it back.
        $this->switchTo('director')->delete(route('assistant.drop', AssistantKey::orderBy('id')->first()->id));
        $this->followingRedirects()->post(route('assistant.store'), $form)->assertSee('Bu açar artıq söndürülüb')->assertDontSee($first);
        $this->assertFalse($this->works($first));
    }

    public function test_the_form_says_what_is_missing(): void
    {
        $form = ['name' => 'Telefon', 'months' => 1, 'form_key' => $this->key()];
        foreach (['name' => ['', str_repeat('a', 61)], 'months' => ['', '2', '120', 'x'], 'form_key' => ['', 'x']] as $field => $values) {
            foreach ($values as $value) {
                $this->switchTo('director')->post(route('assistant.store'), [...$form, $field => $value])->assertSessionHasErrors($field);
            }
        }
        $this->assertSame(0, AssistantKey::count());
    }

    public function test_nobody_has_more_than_five_working_keys(): void
    {
        $keys = array_map(fn () => $this->assistantKey(), range(1, 5));
        $form = ['name' => 'Altıncı', 'months' => 1, 'form_key' => $this->key()];
        $this->post(route('assistant.store'), $form)->assertSessionHasErrors(['name' => 'Sizdə artıq 5 işlək açar var. Əvvəlcə aşağıda lazım olmayanı söndürün.']);
        $this->delete(route('assistant.drop', AssistantKey::orderBy('id')->first()->id))->assertRedirect(route('assistant').'#acarlar');
        $this->assertFalse($this->works($keys[0]));
        $this->assertTrue($this->works($this->assistantKey('director', $form)));
        // Those whose time is over do not count.
        $this->travel(4)->months();
        $this->assertTrue($this->works($this->assistantKey()));
        // However many have been switched off since, each one that works has its button.
        $this->people['director']->dropAssistantKeys();
        $this->assistantKey('director', ['name' => 'Köhnə kompüter', 'months' => 12]);
        $old = AssistantKey::latest('id')->first();
        foreach (range(1, 20) as $number) {
            $this->assistantKey('director', ['name' => "Sınaq {$number}"]);
            $this->delete(route('assistant.drop', AssistantKey::max('id')));
        }
        $this->get(route('assistant'))->assertSeeInOrder(['Köhnə kompüter', 'Sınaq 20', 'Sınaq 2'])->assertSee(route('assistant.drop', $old->id))->assertDontSee('Sınaq 1<', false);
    }

    public function test_a_key_works_as_long_as_was_chosen(): void
    {
        [$month, $year] = [$this->assistantKey('director', ['months' => 1]), $this->assistantKey('director', ['months' => 12])];
        $this->travelTo(now()->addMonthNoOverflow()->subMinute());
        $this->assertSame([true, true], [$this->works($month), $this->works($year)]);
        $this->travel(2)->minutes();
        $this->assertSame([false, true], [$this->works($month), $this->works($year)]);
        $this->switchTo('director')->get(route('assistant'))->assertSee('Müddəti bitib');
        $this->travel(12)->months();
        $this->assertFalse($this->works($year));
    }

    public function test_everybody_switches_off_only_their_own_keys(): void
    {
        $this->allow('manager');
        $key = $this->assistantKey('manager');
        $this->switchTo('director')->get(route('assistant'))->assertDontSee(substr($key, -4));
        $this->delete(route('assistant.drop', AssistantKey::sole()->id))->assertNotFound();
        $this->assertTrue($this->works($key));
        $this->switchTo('manager')->delete(route('assistant.drop', AssistantKey::sole()->id))->assertRedirect();
        $this->assertFalse($this->works($key));
        $this->switchTo('manager')->get(route('assistant'))->assertSee('Söndürülüb');
    }

    /** Access is taken away in five ways, and giving it back does not bring an old key to life. */
    public function test_whatever_takes_the_access_away_switches_the_keys_off(): void
    {
        $this->allow('foreman');
        $foreman = $this->people['foreman'];
        $form = ['full_name' => 'Əli Həsənov', 'username' => 'foreman', 'roles' => ['foreman'], 'projects' => [$this->project->id], 'is_active' => 1, 'can_use_assistant' => 1];
        $save = fn (array $more) => $this->switchTo('director')->put(route('users.update', $foreman->id), [...$form, ...$more])->assertSessionHasNoErrors();
        foreach ([['can_use_assistant' => null], ['is_active' => null], ['roles' => ['admin']]] as $more) {
            $key = $this->assistantKey('foreman');
            $save(['full_name' => 'Əli H.']);
            $this->assertTrue($this->works($key));
            $save($more);
            $this->assertFalse($this->works($key), json_encode($more));
            $save([]);
            $this->assertFalse($this->works($key), 'back again '.json_encode($more));
            $foreman->refresh();
        }
        $key = $this->assistantKey('foreman');
        $this->switchTo('director')->post(route('users.reset', $foreman->id))->assertOk();
        $this->assertFalse($this->works($key));
        $foreman->refresh()->forceFill(['must_change_password' => false])->save();
        $this->assertFalse($this->works($key));

        // Their own password: whoever knew the old one may have made a key with it.
        $this->people['director']->forceFill(['password' => $old = 'Kohne-uzun-parol-2026'])->save();
        $key = $this->assistantKey('director');
        $change = fn (string $current) => $this->switchTo($this->people['director']->fresh())->followingRedirects()->post(route('password.save'), ['current_password' => $current, 'password' => 'Yeni-uzun-parol-2026', 'password_confirmation' => 'Yeni-uzun-parol-2026']);
        $change('wrong');
        $this->assertTrue($this->works($key));
        $change($old)->assertSee('Səsli köməkçinin açarları söndürüldü');
        $this->assertFalse($this->works($key));
    }

    /** Whatever happened to the keys, the one who asks is looked at too. */
    public function test_a_key_opens_nothing_when_its_owner_may_not_come_in(): void
    {
        $this->allow('foreman');
        $key = $this->assistantKey('foreman');
        foreach (['is_active' => false, 'must_change_password' => true, 'can_use_assistant' => false] as $field => $value) {
            $this->assertTrue($this->works($key));
            $this->people['foreman']->forceFill([$field => $value])->save();
            $this->assertFalse($this->works($key), $field);
            $this->people['foreman']->forceFill([$field => ! $value])->save();
        }
        $this->assertTrue($this->works($key));
    }

    public function test_making_and_switching_off_is_written_down(): void
    {
        $this->assistantKey('director', ['name' => 'Mənim telefonum']);
        $this->delete(route('assistant.drop', AssistantKey::sole()->id));
        $this->delete(route('assistant.drop', AssistantKey::sole()->id));
        $this->assertSame(['Səsli köməkçi üçün açar yaradıldı: Mənim telefonum', 'Səsli köməkçinin açarı söndürüldü: Mənim telefonum'], LogEntry::where('text', 'like', '%açar%')->orderBy('id')->pluck('text')->all());
    }

    public function test_the_file_for_claude_has_the_address_and_no_key(): void
    {
        $key = $this->assistantKey();
        $answer = $this->get(route('assistant.program'))->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="ceng-komekci.mcpb"');
        file_put_contents($path = $this->tempFile(), $answer->getContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $files = array_map($zip->getNameIndex(...), range(0, $zip->numFiles - 1));
        $this->assertSame(['manifest.json', 'server/index.js', 'icon.png'], $files);
        $about = json_decode($zip->getFromName('manifest.json'), true);
        $this->assertSame([url('/'), true, true, 'server/index.js', Mcp::PROGRAM], [$about['user_config']['address']['default'], $about['user_config']['api_key']['sensitive'], $about['tools_generated'], $about['server']['entry_point'], $about['version']]);
        foreach ($files as $name) {
            $this->assertStringNotContainsString(substr($key, 5), $zip->getFromName($name));
        }
        $zip->close();
    }

    public function test_the_steps_for_the_phone_are_shown_only_on_an_open_address(): void
    {
        $this->switchTo('director')->get(route('assistant'))->assertSee('Köməkçi faylı')->assertSee('Hazırda o, internetdə deyil')->assertDontSee('Add custom connector')
            // With the key saved people do not know where to ask, and try it in the search of the site.
            ->assertSeeInOrder(['Açarı yapışdırın', 'Claude-da yeni söhbət açın', 'icazə verin', 'Saytın yuxarısındakı axtarış Claude ilə bağlı deyil']);
        $this->get('https://tikinti.test/komekci')->assertSee('Add custom connector')->assertSee('https://tikinti.test/mcp')->assertDontSee('Hazırda o, internetdə deyil');
    }
}
