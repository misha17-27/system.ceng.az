<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Estimate;
use App\Models\ImportDraft;
use App\Models\LogEntry;
use App\Models\Project;
use App\Models\User;
use App\Support\Estimate\Totals;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\MakesWorkbook;
use Tests\TestCase;

class FirstPartTest extends TestCase
{
    use MakesWorkbook, RefreshDatabase;

    private const PASSWORD = 'Korpu-tikinti-77';

    private const GOOD = [
        [14, 'B01', 'Dam işləri', 'Dam örtüyü', 'Profil 0,5 mm', 'İş və material', 'm²', 100, 22, 12, 5],
        [15, 'B01', 'Dam işləri', 'Taxta', null, 'Material', 'm³', '8,5', 520, 430, 0],
        [14, 'B02', 'Dam işləri', 'Dam örtüyü', null, 'İş və material', 'm²', 420, 22, 12, 5],
        [1, 'UM', 'Beton işləri', 'Beton', 'M300', 'Material', 'm³', 1000, 105, 80, null],
    ];

    private User $director;

    private Customer $customer;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->director = $this->person('rehber', [Role::Director]);
        $this->customer = Customer::create(['name' => 'Sifarişçi MMC', 'sector' => 'private']);
        $this->project = Project::create(['name' => 'Məktəb', 'customer_id' => $this->customer->id]);
        $this->actingAs($this->director);
    }

    private function switchTo(User $user): void
    {
        $this->flushSession();
        $this->actingAs($user);
    }

    private function person(string $name, array $roles, bool $costs = false, bool $member = false): User
    {
        $user = new User(['full_name' => ucfirst($name), 'username' => $name]);
        $user->password = self::PASSWORD;
        $user->can_view_costs = $costs;
        $user->save();
        $user->setRoles(array_column($roles, 'value'));
        if ($member) {
            $this->project->members()->attach($user);
        }

        return $user;
    }

    private function upload(UploadedFile $file, ?Project $project = null)
    {
        return $this->post(route('estimates.upload', ($project ?? $this->project)->id), ['file' => $file]);
    }

    private function import(array $rows = self::GOOD, string $number = 'S-1', ?Project $project = null): Estimate
    {
        $this->upload($this->workbook($rows, $number), $project)->assertSessionHasNoErrors();
        $draft = ImportDraft::sole();
        $this->assertSame([], $draft->data['errors']);
        $this->assertSame(['number' => $number, 'dated_on' => '2026-12-22', 'vat' => 'ƏDV-siz'], $draft->data['info']);
        $this->get(route('estimates.preview', $draft->id))->assertOk()->assertSee('Səhv tapılmadı');
        $this->post(route('estimates.store', $draft->id), $draft->data['info'])->assertSessionHasNoErrors();

        return Estimate::where('project_id', ($project ?? $this->project)->id)->where('number', $number)->sole();
    }

    public function test_example_from_the_specification(): void
    {
        // 100 m², purchase 12, labour 5, sale 22: cost 1 700, sale 2 200, profit 500.
        $line = $this->import([self::GOOD[0]])->lines->sole();
        $this->assertSame(['17.0000', '1700.00', '2200.00', '500.00'], array_map(strval(...), [$line->unitCost(), $line->costTotal(), $line->saleTotal(), $line->profit()]));
    }

    public function test_same_number_in_different_buildings_stays_apart(): void
    {
        $lines = $this->import()->lines()->with('site')->get();
        $this->assertSame(['B01-014', 'B01-015', 'B02-014', 'UM-001'], $lines->map->code()->all());
        $this->assertSame(['100.0000', '8.5000', '420.0000', '1000.0000'], $lines->pluck('quantity')->all());
        $this->assertSame(['B01', 'B02', 'UM'], $this->project->sites()->pluck('code')->all());
        $this->assertDatabaseCount('import_drafts', 0);
        $this->assertCount(1, Storage::allFiles());
    }

    public function test_unknown_price_is_not_zero(): void
    {
        $total = new Totals($this->import()->lines);
        $this->assertSame([1, '12495.00', '3365.00', '120860.00'], [$total->incomplete, (string) $total->cost, (string) $total->profit, (string) $total->sale]);
    }

    public function test_estimates_and_projects_do_not_mix(): void
    {
        $first = $this->import(number: 'S-1');
        $second = $this->import(array_slice(self::GOOD, 0, 2), 'S-2');
        $other = Project::create(['name' => 'Bağça', 'customer_id' => $this->customer->id]);
        $third = $this->import([self::GOOD[0]], 'S-1', $other);
        $this->assertSame([4, 2, 1], [$first->lines()->count(), $second->lines()->count(), $third->lines()->count()]);
        $this->assertNotContains($third->lines()->first()->site_id, $this->project->sites()->pluck('id'));
    }

    public function test_errors_block_saving(): void
    {
        $this->upload($this->workbook([
            [1, 'B01', 'x', 'a', null, 'İş', 'm', '10 m', 5],
            [1, 'B01', 'x', 'b', null, 'İş', 'm', 1, 5],
            [2, 'B09', 'x', 'c', null, 'İş', 'm', 1, 5],
            [3, 'B01', 'x', null, null, 'İş', 'm', 1, 5],
            [4, 'B01', 'x', 'd', null, 'Başqa', 'm', -1, 5],
        ]));
        $draft = ImportDraft::sole();
        $text = implode(' | ', array_map(fn ($error) => $error['row'].':'.$error['text'], $draft->data['errors']));
        foreach (['2:Miqdar rəqəm deyil', '3:Sıra № 1 bu binada təkrarlanır (2-ci sətir)', '4:Bina kodu siyahıda yoxdur', '5:Boşdur: Ad', '6:Miqdar mənfi', '6:Növ yanlışdır'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
        $this->get(route('estimates.preview', $draft->id))->assertSee('6 səhv tapıldı');
        $this->post(route('estimates.store', $draft->id), ['number' => 'X', 'vat' => 'ƏDV-siz']);
        $this->assertDatabaseCount('estimates', 0);
    }

    /** Whoever loads a file compares its sums with the original while nothing is saved yet. */
    public function test_the_sums_of_a_file_are_shown_before_it_is_saved(): void
    {
        $sums = function (string $url): string {
            preg_match('/<dl class="sums">.*?<\/dl>/s', $this->get($url)->assertOk()->assertSee('Natamam hesab: 1 mövqenin alış və ya işçilik qiyməti məlum deyil.')->getContent(), $found);

            return $found[0] ?? '';
        };
        $this->upload($this->workbook(self::GOOD));
        $draft = ImportDraft::sole();
        $before = $sums(route('estimates.preview', $draft->id));
        foreach (['Satış dəyəri' => '120860', 'Maya dəyəri' => '12495', 'Plan mənfəəti' => '3365'] as $name => $sum) {
            $this->assertStringContainsString("<dt>{$name}</dt><dd>".azn($sum).' AZN</dd>', $before);
        }
        $this->post(route('estimates.store', $draft->id), $draft->data['info'])->assertSessionHasNoErrors();
        $this->assertSame($before, $sums(route('estimates.show', Estimate::sole()->id)));
        // What cannot be read is not added up.
        $this->upload($this->workbook([[1, 'B01', 'x', 'a', null, 'İş', 'm', '10 m', 5]]));
        $this->get(route('estimates.preview', ImportDraft::sole()->id))->assertOk()->assertSee('1 səhv tapıldı')->assertDontSee('Satış dəyəri');
    }

    public function test_wrong_files_are_refused(): void
    {
        $this->upload(UploadedFile::fake()->createWithContent('smeta.pdf', '%PDF'))->assertSessionHasErrors('file');
        $this->upload(UploadedFile::fake()->createWithContent('smeta.xlsx', 'not a workbook'))->assertSessionHasErrors('file');
        $this->upload($this->workbook([]))->assertSessionHasErrors('file');
        $this->assertDatabaseCount('import_drafts', 0);
    }

    public function test_estimate_number_cannot_repeat(): void
    {
        $this->import();
        $this->upload($this->workbook(self::GOOD));
        $this->post(route('estimates.store', ImportDraft::sole()->id), ['number' => 'S-1', 'vat' => 'ƏDV-siz'])->assertSessionHasErrors('number');
        $this->assertDatabaseCount('estimates', 1);
    }

    public function test_search_ignores_azerbaijani_letters(): void
    {
        $url = route('estimates.show', $this->import()->id);
        $this->assertCount(2, $this->get("{$url}?q=dam+ortuyu")->viewData('lines'));
        $this->assertCount(1, $this->get($url.'?'.http_build_query(['q' => 'DAM ÖRTÜYÜ', 'site' => 'B02']))->viewData('lines'));
    }

    public function test_large_estimate(): void
    {
        $rows = array_map(fn ($n) => [$n, 'B01', 'x', "Material {$n}", null, 'Material', 'm', 1, 2, 1, 0], range(1, 5000));
        $estimate = $this->import($rows);
        $this->assertSame(5000, $estimate->lines()->count());
        DB::enableQueryLog();
        $this->get(route('estimates.show', $estimate->id))->assertOk();
        $this->assertLessThan(10, count(DB::getQueryLog()));
    }

    public function test_prices_follow_the_role(): void
    {
        $estimate = $this->import();
        $cases = [
            [$this->person('prorab', [Role::Foreman], member: true), false, false],
            [$this->person('menecer', [Role::Manager], member: true), true, false],
            [$this->person('smeta', [Role::Estimator], costs: true, member: true), true, true],
        ];
        foreach ($cases as [$user, $sale, $cost]) {
            $this->switchTo($user);
            foreach ([route('estimates.show', $estimate->id), route('projects.show', $this->project->id)] as $url) {
                $html = $this->get($url)->assertOk()->getContent();
                $this->assertSame($sale, str_contains($html, 'Satış'), "{$user->username} {$url}");
                $this->assertSame($cost, str_contains(mb_strtolower($html), 'mənfəət'), "{$user->username} {$url}");
            }
            $this->get(route('estimates.file', $estimate->id))->assertStatus($cost ? 200 : 403);
            $this->assertSame($cost, str_contains($this->get('/')->getContent(), 'mənfəəti'));
        }
    }

    public function test_other_projects_are_hidden(): void
    {
        $estimate = $this->import();
        $this->switchTo($this->person('kenar', [Role::Estimator], costs: true));
        foreach ([['projects.show', $this->project->id], ['estimates.show', $estimate->id], ['estimates.file', $estimate->id], ['estimates.create', $this->project->id]] as [$name, $id]) {
            $this->get(route($name, $id))->assertNotFound();
        }
        $this->get('/')->assertDontSee('Məktəb');
    }

    public function test_someone_elses_draft_is_hidden(): void
    {
        $this->upload($this->workbook(self::GOOD));
        $this->switchTo($this->person('smeta', [Role::Estimator], costs: true, member: true));
        $this->get(route('estimates.preview', ImportDraft::sole()->id))->assertNotFound();
    }

    /** Nobody is sent a file: it is loaded on the site, with the button that the project really has. */
    public function test_the_empty_table_says_where_it_goes(): void
    {
        $says = IOFactory::load(resource_path('templates/Smeta_sablonu.xlsx'))->getSheetByName('Təlimat')->getCell('B5')->getValue();
        $this->assertStringEndsWith('Sonra faylı saytda, layihənin səhifəsində “Smeta yüklə” düyməsi ilə yükləyin.', $says);
        $this->get(route('projects.show', $this->project->id))->assertOk()->assertSee('Smeta yüklə');
    }

    public function test_customer_and_admin_do_not_see_the_estimate(): void
    {
        $estimate = $this->import();
        foreach ([$this->person('sifarisci', [Role::Customer], costs: true, member: true), $this->person('admin', [Role::Admin], member: true)] as $user) {
            $this->switchTo($user);
            $this->get(route('estimates.show', $estimate->id))->assertForbidden();
            $this->get(route('projects.show', $this->project->id))->assertOk()->assertDontSee('Smetalar');
        }
    }

    public function test_admin_cannot_raise_own_rights(): void
    {
        $admin = $this->person('admin', [Role::Admin]);
        $this->switchTo($admin);
        $data = ['full_name' => 'A', 'username' => 'admin', 'is_active' => 1, 'can_view_costs' => 1];
        $this->put(route('users.update', $admin), [...$data, 'roles' => ['admin', 'director']])->assertSessionHasErrors('roles.1');
        $this->put(route('users.update', $admin), [...$data, 'roles' => ['admin']])->assertSessionHasNoErrors();
        $admin = User::find($admin->id);
        $this->assertFalse($admin->can_view_costs || $admin->isDirector());
        $this->get(route('users.edit', $this->director))->assertForbidden();
        $this->put(route('users.update', $this->director), $data)->assertForbidden();
        $this->post(route('users.reset', $this->director))->assertForbidden();
        $this->post(route('users.reset', $this->person('smeta', [Role::Estimator], costs: true)))->assertForbidden();
    }

    public function test_an_empty_first_page_tells_everybody_what_they_can_do_first(): void
    {
        $this->project->delete();
        [$create, $load, $accounts, $wait] = ['İlk layihəni yaradın.', 'İlk layihəni yaradın, sonra smetanı Excel-dən yükləyin.', 'Əməkdaşlara hesab açmaqdan başlayın.', 'Sizə layihə təyin ediləndə burada görünəcək.'];
        foreach ([
            [$this->director, $load], [$this->person('boss', [Role::Manager], costs: true), $load],
            // An estimate is not loaded without the right to the prices in it.
            [$this->person('menecer', [Role::Manager]), $create],
            [$this->person('admin', [Role::Admin]), $accounts], [$this->person('usta', [Role::Foreman]), $wait], [$this->person('smetaci', [Role::Estimator], costs: true), $wait],
        ] as [$user, $first]) {
            $this->switchTo($user);
            $page = $this->get(route('home'))->assertOk()->assertSee('Hələ layihə yoxdur')->assertSee($first);
            foreach (array_diff([$create, $load, $accounts, $wait], [$first]) as $others) {
                $page->assertDontSee($others);
            }
            $this->assertSame($first === $accounts, str_contains($page->getContent(), '<a class="btn" href="'.route('users').'">Əməkdaşlar</a>'));
        }
    }

    public function test_foreman_cannot_open_management(): void
    {
        $this->switchTo($this->person('prorab', [Role::Foreman], member: true));
        foreach ([route('users'), route('users.create'), route('customers'), route('projects.create'), route('journal'), route('sites.create', $this->project->id), route('estimates.create', $this->project->id)] as $url) {
            $this->get($url)->assertForbidden();
        }
    }

    public function test_the_project_says_who_adds_people_to_it(): void
    {
        [$manager, $foreman] = [$this->person('menecer', [Role::Manager], member: true), $this->person('usta', [Role::Foreman], member: true)];
        $sees = function (User $user): string {
            $this->switchTo($user);
            $page = $this->get(route('projects.show', $this->project->id))->assertOk()->assertSeeInOrder(['Komanda', 'Menecer', 'Usta'])->getContent();

            return str_replace(' href="'.route('users').'"', '', preg_match('/<p class="hint">(Əməkdaş.*?)<\/p>/u', $page, $found) ? $found[1] : '');
        };
        $this->assertSame([
            'Əməkdaşı layihəyə əlavə etmək üçün onu <a>“Əməkdaşlar” bölməsində</a> açın və bu layihəni seçin.', 'Əməkdaşları rəhbər və ya administrator “Əməkdaşlar” bölməsində əlavə edir.', '',
        ], array_map($sees, [$this->director, $manager, $foreman]));
        // Nobody joins a project that is over.
        $this->project->update(['status' => 'closed']);
        $this->assertSame(['', ''], array_map($sees, [$this->director, $manager]));
    }

    public function test_the_card_of_a_customer_says_who_signs_in_and_who_gives_access(): void
    {
        $manager = $this->person('menecer', [Role::Manager], member: true);
        $this->person('leyla', [Role::Customer], member: true);
        [$hidden, $foreign] = [Project::create(['name' => 'Bağça', 'customer_id' => $this->customer->id]), Project::create(['name' => 'Zavod', 'customer_id' => Customer::create(['name' => 'Başqası', 'sector' => 'state'])->id])];
        $hidden->members()->attach(($rashad = $this->person('rashad', [Role::Customer]))->id);
        $rashad->forceFill(['is_active' => false])->save();
        $foreign->members()->attach([$rashad->id, $this->person('kamran', [Role::Customer])->id]);

        $card = route('customers.edit', $this->customer);
        $this->get($card)->assertOk()->assertSeeInOrder(['Sistemə giriş', 'Leyla', 'L-001 Məktəb', 'Rashad', 'L-002 Bağça', 'Deaktiv', 'Giriş vermək üçün', 'bölməsində</a> hesab yaradın: “Sifarişçi” rolunu və layihəni seçin.'], false)
            ->assertSee('<a href="'.route('users').'">“Əməkdaşlar” bölməsində</a>', false)
            // The staff is not counted here, nor are the projects of another customer.
            ->assertDontSee('Menecer')->assertDontSee('Kamran')->assertDontSee('Zavod');
        $this->switchTo($manager);
        $this->get($card)->assertOk()->assertSee('Leyla')->assertDontSee('Rashad')->assertDontSee('Bağça')->assertSee('Girişi rəhbər və ya administrator “Əməkdaşlar” bölməsində verir (rol: Sifarişçi).')->assertDontSee(route('users'));
        $this->project->members()->detach(User::firstWhere('username', 'leyla'));
        $this->get($card)->assertSee('Sifarişçidən hələ heç kimə giriş verilməyib.');
        $this->get(route('customers.create'))->assertOk()->assertDontSee('Sistemə giriş');
    }

    /** Whoever waits for an answer of the customer sees whether anybody has been here at all. The staff is not watched like that. */
    public function test_it_is_remembered_when_the_people_of_a_customer_signed_in(): void
    {
        $this->travelTo('2027-02-24 09:00');
        $card = route('customers.edit', $this->customer);
        $codes = array_map(fn (string $name) => $this->post(route('users.store'), ['full_name' => $name, 'username' => $name, 'roles' => ['customer'], 'projects' => [$this->project->id]])->viewData('code'), ['Leyla' => 'Leyla', 'Nigar' => 'Nigar']);
        $this->person('menecer', [Role::Manager], member: true);
        $this->get($card)->assertOk()->assertSeeInOrder(['Leyla', 'L-001 Məktəb', 'Verilən parolla hələ daxil olmayıb', 'Nigar', 'L-001 Məktəb', 'Verilən parolla hələ daxil olmayıb']);
        $signIn = function (string $username, string $password, string $at): void {
            $this->travelTo($at);
            auth()->logout();
            $this->flushSession();
            $this->post(route('login'), ['username' => $username, 'password' => $password]);
        };
        $entries = fn () => LogEntry::with('user')->where('text', 'Sistemə daxil oldu')->orderBy('id')->get()->map(fn (LogEntry $entry) => [$entry->user->full_name, $entry->project_id, $entry->created_at->format('d.m.Y H:i')])->all();

        // A wrong password is no sign-in, and what they open afterwards is not written down.
        $signIn('leyla', 'x', '2027-02-24 15:20');
        $this->assertGuest();
        $signIn('leyla', $codes['Leyla'], '2027-02-24 15:30');
        $this->post(route('password.save'), ['current_password' => $codes['Leyla'], 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])->assertRedirect(route('home'));
        $this->get(route('cabinet.show', $this->project->id))->assertOk();
        $signIn('menecer', self::PASSWORD, '2027-02-24 16:00');
        $this->assertSame([['Leyla', null, '24.02.2027 15:30']], $entries());
        $this->get($card)->assertOk()->assertSeeInOrder(['Leyla', 'L-001 Məktəb', 'Son giriş: 24.02.2027 15:30', 'Nigar', 'L-001 Məktəb', 'Verilən parolla hələ daxil olmayıb']);

        $signIn('leyla', self::PASSWORD, '2027-02-25 08:05');
        $this->assertCount(2, $entries());
        $this->switchTo($this->director);
        $this->get($card)->assertOk()->assertSeeInOrder(['Leyla', 'L-001 Məktəb', 'Son giriş: 25.02.2027 08:05', 'Nigar'])->assertDontSee('24.02.2027');
        // In the journal they stand among everything else. They belong to no project.
        $this->get(route('journal'))->assertOk()->assertSeeInOrder(['Sistemə daxil oldu', 'Leyla</span>', '25.02.2027 08:05', 'Sistemə daxil oldu', 'Leyla</span>', '24.02.2027 15:30'], false);
    }

    /** Whoever has replaced the first password has been here, although nobody wrote down when. */
    public function test_a_sign_in_that_was_not_written_down_is_not_denied(): void
    {
        $this->person('leyla', [Role::Customer], member: true);
        $this->get(route('customers.edit', $this->customer))->assertOk()->assertSeeInOrder(['Leyla', 'L-001 Məktəb', 'Son giriş: məlum deyil'])->assertDontSee('hələ daxil olmayıb');
        // With a new password nobody has come yet, and that is all that is said: whether they were here before is not known.
        $leyla = User::firstWhere('username', 'leyla');
        $code = $this->post(route('users.reset', $leyla->id))->assertOk()->viewData('code');
        $this->get(route('customers.edit', $this->customer))->assertOk()->assertSeeInOrder(['Leyla', 'L-001 Məktəb', 'Verilən parolla hələ daxil olmayıb'])->assertDontSee('Hələ daxil olmayıb')->assertDontSee('Son giriş');
        $this->travelTo('2027-02-24 15:30');
        auth()->logout();
        $this->post(route('login'), ['username' => 'leyla', 'password' => $code]);
        // A sign-in that was written down stays, whatever becomes of the password.
        $this->switchTo($this->director);
        $this->post(route('users.reset', $leyla->id))->assertOk();
        $this->get(route('customers.edit', $this->customer))->assertOk()->assertSeeInOrder(['Leyla', 'Son giriş: 24.02.2027 15:30'])->assertDontSee('daxil olmayıb');
    }

    public function test_everything_needs_a_login(): void
    {
        auth()->logout();
        foreach (['home', 'users', 'customers', 'journal', 'estimates.template'] as $name) {
            $this->get(route($name))->assertRedirect(route('login'));
        }
    }

    public function test_new_user_must_change_the_issued_password(): void
    {
        $code = $this->post(route('users.store'), ['full_name' => 'Elvin', 'username' => 'Elvin', 'roles' => ['foreman'], 'projects' => [$this->project->id]])->viewData('code');
        auth()->logout();
        $this->post(route('login'), ['username' => 'ELVIN', 'password' => $code])->assertRedirect(route('home'));
        $this->get(route('home'))->assertRedirect(route('password'));
        $this->post(route('password.save'), ['current_password' => $code, 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD])->assertRedirect(route('home'));
        $this->get(route('home'))->assertOk()->assertSee('Məktəb');
    }

    public function test_the_password_of_a_colleague_is_replaced_only_after_a_question(): void
    {
        $person = $this->person('prorab', [Role::Foreman], member: true);
        $page = $this->get(route('users.edit', $person))->assertOk()->getContent();
        $form = '<form method="post" action="'.route('users.reset', $person).'">';
        // One press opens the question. Nobody is asked why.
        $this->assertSame([1, 0], [substr_count($page, $form), substr_count($page, 'name="reason"')]);
        [$before, $question] = explode($form, $page);
        $this->assertStringEndsWith('<details class="danger" id="parol" ><summary class="btn quiet">Yeni parol yarat</summary>', trim($before));
        $this->assertMatchesRegularExpression('/<p>Köhnə parol dərhal işləməyəcək\. Yeni parolu əməkdaşa özünüz deməlisiniz\.<\/p>\s*<button class="btn bad">Bəli, yeni parol yarat<\/button><\/form><\/details>/', $question);

        $code = $this->post(route('users.reset', $person))->assertOk()->viewData('code');
        auth()->logout();
        $this->post(route('login'), ['username' => 'prorab', 'password' => self::PASSWORD])->assertSessionHasErrors();
        $this->post(route('login'), ['username' => 'prorab', 'password' => $code])->assertRedirect(route('home'));
    }

    public function test_five_wrong_passwords_lock_the_login(): void
    {
        auth()->logout();
        foreach (range(1, 5) as $_) {
            $this->post(route('login'), ['username' => 'rehber', 'password' => 'x']);
        }
        $this->post(route('login'), ['username' => 'Rehber', 'password' => self::PASSWORD]);
        $this->assertGuest();
        $this->travel(16)->minutes();
        $this->post(route('login'), ['username' => 'rehber', 'password' => self::PASSWORD]);
        $this->assertAuthenticated();
    }

    public function test_switched_off_user_loses_access_at_once(): void
    {
        $user = $this->person('getdi', [Role::Foreman]);
        $this->put(route('users.update', $user), ['full_name' => 'G', 'username' => 'getdi', 'roles' => ['foreman']])->assertSessionHasNoErrors();
        $this->switchTo(User::find($user->id));
        $this->get('/')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->post(route('login'), ['username' => 'getdi', 'password' => self::PASSWORD]);
        $this->assertGuest();
    }

    public function test_last_director_cannot_be_removed(): void
    {
        $this->put(route('users.update', $this->director), ['full_name' => 'R', 'username' => 'rehber', 'is_active' => 1, 'roles' => ['foreman']])->assertSessionHasErrors('roles');
        $this->assertTrue(User::find($this->director->id)->isDirector());
    }

    public function test_the_same_tax_number_is_warned_of_however_it_is_written(): void
    {
        $save = fn (string $name, ?string $voen, string $phone = '050 555 55 55') => $this->post(route('customers.store'), ['name' => $name, 'sector' => 'private', 'voen' => $voen, 'phone' => $phone])->assertRedirect(route('customers'))->assertSessionHas('success');
        $save('Bir MMC', '1234567890')->assertSessionMissing('warning');
        $save('İki MMC', '123 456-78 90')->assertSessionHas('warning', 'Diqqət: eyni VÖEN ilə başqa sifarişçi var: Bir MMC.');
        // Neither another number nor none at all is the same one, and the same telephone means nothing.
        foreach (['1234567891', null, 'yoxdur', 'yoxdur'] as $other) {
            $save('Üç MMC', $other)->assertSessionMissing('warning');
        }
    }

    public function test_a_login_that_exists_already_says_what_to_do(): void
    {
        // A second press takes the page with the password away.
        $person = ['full_name' => 'Elvin Məmmədov', 'username' => 'elvin', 'roles' => ['foreman']];
        $this->post(route('users.store'), $person)->assertOk();
        $this->from(route('users.create'))->followingRedirects()->post(route('users.store'), $person)->assertSee('Bu istifadəçi adı artıq var. Hesabı indicə yaratmısınızsa, əməkdaşın səhifəsində “Yeni parol yarat” düyməsini basın. Əks halda başqa ad yazın.');
        $this->assertSame(2, User::count());
        // On the card of somebody else nobody has just made an account.
        $this->put(route('users.update', $this->person('orxan', [Role::Foreman])), [...$person, 'is_active' => 1])->assertSessionHasErrors(['username' => 'Bu istifadəçi adı artıq var. Başqa ad yazın.']);
    }

    public function test_the_journal_says_what_has_changed_on_a_staff_card(): void
    {
        $card = ['full_name' => 'Elvin Məmmədov', 'username' => 'elvin', 'roles' => ['storekeeper', 'foreman'], 'can_view_costs' => 1];
        $this->post(route('users.store'), $card)->assertOk();
        $this->assertSame('Əməkdaş yaradıldı: elvin. Rollar: İş icraçısı, Anbardar. Alış qiymətlərini və mənfəəti görür', LogEntry::latest('id')->value('text'));
        $elvin = User::firstWhere('username', 'elvin');
        $said = function (array $more) use ($card, $elvin): string {
            $this->put(route('users.update', $elvin), [...$card, 'is_active' => 1, ...$more])->assertSessionHasNoErrors()->assertRedirect(route('users'));

            return LogEntry::latest('id')->value('text');
        };
        $this->assertSame('Əməkdaş dəyişdirildi: elvin', $said(['phone' => '050 123 45 67']));
        $finance = ['roles' => ['finance'], 'can_view_costs' => null];
        $this->assertSame('Əməkdaş dəyişdirildi: elvin. Rollar: İş icraçısı, Anbardar → Maliyyə əməkdaşı. Alış qiymətlərini və mənfəəti artıq görmür. Səsli köməkçidən istifadə edir', $said([...$finance, 'can_use_assistant' => 1]));
        $this->assertSame('Əməkdaş dəyişdirildi: elvin. Hesab deaktiv edildi. Səsli köməkçidən artıq istifadə etmir', $said([...$finance, 'is_active' => null]));
        // The administrator gives a role to an account of their own, and the director reads it.
        $admin = $this->person('admin', [Role::Admin]);
        $this->switchTo($admin);
        $this->assertSame('Əməkdaş dəyişdirildi: elvin. Hesab aktiv edildi', $said($finance));
        $this->put(route('users.update', $admin), ['full_name' => 'Admin', 'username' => 'admin', 'is_active' => 1, 'roles' => ['admin', 'finance']])->assertSessionHasNoErrors();
        $this->switchTo($this->director);
        $this->get(route('journal'))->assertOk()->assertSee('Əməkdaş dəyişdirildi: admin. Rollar: Administrator → Administrator, Maliyyə əməkdaşı');
    }

    public function test_setup_works_once(): void
    {
        auth()->logout();
        $this->get(route('setup'))->assertNotFound();
        DB::table('log_entries')->delete();
        DB::table('users')->delete();
        $this->get(route('login'))->assertRedirect(route('setup'));
        $this->post(route('setup'), ['full_name' => 'Yeni', 'username' => 'yeni', 'password' => self::PASSWORD])->assertRedirect(route('home'));
        $this->assertTrue(User::sole()->isDirector());
    }

    public function test_project_code_is_assigned_once(): void
    {
        preg_match('/name="version" value="(\w+)"/', $this->get(route('projects.edit', $this->project->id))->getContent(), $seen);
        $this->put(route('projects.update', $this->project->id), ['name' => 'Yeni ad', 'code' => 'X', 'customer_id' => $this->customer->id, 'status' => 'active', 'version' => $seen[1]])->assertSessionHasNoErrors();
        $this->assertSame(['L-001', 'Yeni ad'], [$this->project->fresh()->code, $this->project->fresh()->name]);
        $this->post(route('projects.store'), ['name' => 'B', 'customer_id' => $this->customer->id, 'status' => 'preparing', 'starts_on' => '2027-02-01', 'ends_on' => '2027-01-01'])->assertSessionHasErrors('ends_on');
        $this->post(route('projects.store'), ['name' => 'B', 'customer_id' => $this->customer->id, 'status' => 'preparing'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('projects', ['name' => 'B', 'code' => 'L-002']);
    }

    public function test_numbers_are_readable(): void
    {
        $this->assertSame(["1\u{00A0}234\u{00A0}567,50", "-1\u{00A0}000,00", '0,00', ''], [azn('1234567.5'), azn('-1000'), azn('0'), azn(null)]);
        $this->assertSame(["1\u{00A0}000", '8,5', '0', '0,0001'], [qty('1000.0000'), qty('8.5000'), qty('0.0000'), qty('0.0001')]);
        $html = $this->get(route('estimates.show', $this->import()->id))->getContent();
        $this->assertTrue(mb_check_encoding($html, 'UTF-8'));
        $this->assertStringContainsString("120\u{00A0}860,00 AZN", $html);
    }

    public function test_every_form_opens(): void
    {
        foreach ([route('users'), route('users.create'), route('users.edit', $this->director), route('customers'), route('customers.create'), route('customers.edit', $this->customer), route('projects.create'), route('projects.edit', $this->project->id), route('sites.create', $this->project->id), route('estimates.create', $this->project->id), route('password'), route('journal')] as $url) {
            $this->get($url)->assertOk();
        }
        $this->post(route('sites.store', $this->project->id), ['code' => 'b03', 'name' => 'Bina 3'])->assertSessionHasNoErrors();
        $this->post(route('sites.store', $this->project->id), ['code' => 'B03', 'name' => 'Bina 4'])->assertSessionHasErrors('code');
        $this->post(route('customers.store'), ['name' => 'Yeni', 'sector' => 'state'])->assertRedirect(route('customers'));
    }

    public function test_whoever_sees_no_project_does_not_read_that_there_is_none(): void
    {
        foreach ([
            ['menecer', Role::Manager, 'Şirkət rəhbərindən sizi layihəyə əlavə etməsini istəyin və ya yeni layihə yaradın.'],
            ['admin', Role::Admin, 'Əməkdaşların hesablarını öz bölməsində idarə edin.'], ['usta', Role::Foreman, 'Sizə layihə təyin ediləndə burada görünəcək.'],
        ] as [$name, $role, $first]) {
            $this->switchTo($this->person($name, [$role]));
            $this->get(route('home'))->assertOk()->assertSee('Sizə hələ layihə təyin edilməyib')->assertSee($first)->assertDontSee('Hələ layihə yoxdur')->assertDontSee('İlk layihəni');
        }
    }

    public function test_a_new_password_does_not_promise_an_access_that_is_switched_off(): void
    {
        $person = $this->person('prorab', [Role::Foreman], member: true);
        $this->post(route('users.reset', $person))->assertOk()->assertSee('Prorab üçün giriş hazırdır')->assertDontSee('deaktivdir');
        $person->forceFill(['is_active' => false])->save();
        $this->post(route('users.reset', $person))->assertOk()->assertSee('Prorab üçün yeni parol')->assertSee('Bu hesab deaktivdir.')->assertDontSee('giriş hazırdır');
    }
}
