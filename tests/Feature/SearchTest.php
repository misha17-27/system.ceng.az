<?php

namespace Tests\Feature;

use App\Models\Change;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\MaterialRequest;
use App\Models\Supplier;
use App\Support\Search\Search;
use App\Support\Text;
use App\Support\Words;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** Step 7: one field for everything. */
class SearchTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    private EstimateLine $roof;

    private EstimateLine $cement;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
        $this->roof = $this->line('14', '500', more: ['spec' => 'Ruflon TPP-3,5']);
        $this->cement = $this->line('103', '1200', more: ['name' => 'Sement', 'spec' => 'M400 Norm', 'kind' => 'material', 'unit' => 'kisə', 'section' => 'Materiallar']);
    }

    private function find(string $text, string $who = 'director'): TestResponse
    {
        return $this->switchTo($who)->get(route('search', ['q' => $text]));
    }

    public function test_case_and_azerbaijani_letters_do_not_matter(): void
    {
        foreach (['dam ortuyu', 'DAM ÖRTÜYÜ', 'Dam örtüyü', 'DAM ORTUYU', 'örtüyü dam', '  Dam   örtüyü. ', '“dam örtüyü”?', 'ORTUY'] as $text) {
            $this->find($text)->assertOk()->assertSee('B01-014 Dam örtüyü')->assertDontSee('Sement');
        }
        // No line has both words. Then each of them is shown, and the page says so.
        $this->find('dam sement')->assertSee('Bütün sözlər birlikdə heç yerdə yoxdur')->assertSee('B01-014 Dam örtüyü')->assertSee('B01-103 Sement');
    }

    public function test_the_database_finds_a_word_however_it_is_written(): void
    {
        $names = ['Şüşə blok', 'SÜMÜK rəngi', 'İri DAŞ', 'IŞIQ lampası', 'Çınqıl 5-20 mm.', 'ƏRZAQ', 'Boru Ø25*3', 'Vint M8?', 'a[b]c^d$e', 'x\\y|z+', "d'Arc (100%)", 'a_b {2}', 'КИРПИЧ', 'm² və m³', 'Ñandu ß', "LED 4000\u{212A}", "50 \u{2126} və 5 \u{212B}"];
        foreach ($names as $number => $name) {
            $this->line((string) (200 + $number), '1', more: ['name' => $name]);
        }
        foreach ($names as $name) {
            foreach ([1, 2, 3] as $length) {
                foreach (range(0, mb_strlen($name) - $length) as $from) {
                    $word = mb_substr(Text::fold($name), $from, $length);
                    $having = array_values(array_filter($names, fn (string $name) => str_contains(Text::fold($name), $word)));
                    $this->assertSame($having, EstimateLine::where('seq', '>=', '200')->whereRaw(...Words::in('name', $word, isPart: true))->orderBy('id')->pluck('name')->all(), $word);
                }
            }
        }
    }

    /** Copied from a data sheet, the K of "4000K" is often the sign of the kelvin, and nobody sees a difference. */
    public function test_a_letter_that_only_looks_like_another_one_is_found(): void
    {
        $this->ask($this->line('201', '100', more: ['name' => "LED panel 4000\u{212A}"]), '5');
        foreach (['panel', '4000k'] as $word) {
            $this->find($word)->assertSee('B01-201 LED panel')->assertSee('Material sifarişi № 1');
        }
        // An underscore stands for whatever folds to a letter and is another one for the database.
        $others = array_filter(range(0x80, 0xFFFF), function (int $code) {
            $letter = mb_chr($code);
            $word = $letter === false ? '' : Text::fold($letter);

            return trim(Text::pattern($word), '%_') !== '';
        });
        $this->assertSame([], $others);
    }

    public function test_projects_positions_brands_suppliers_invoices_and_requests_are_found(): void
    {
        $this->invoice([[$this->cement, '10', '8']], ['number' => 'BTM-77']);
        $this->ask($this->cement, '10');
        foreach ([
            'mekteb' => 'L-001 Məktəb', 'l-001' => 'L-001 Məktəb', 'b01-014' => 'B01-014 Dam örtüyü', 'ruflon' => 'B01-014 Dam örtüyü', 'm400' => 'B01-103 Sement', 'dam isleri' => 'B01-014 Dam örtüyü',
            'metal' => 'Metal MMC', 'btm-77' => 'İnvoys № BTM-77', '№ BTM-77' => 'İnvoys № BTM-77', 'foreman' => 'Material sifarişi № 1',
            // A request is found by what it asks for, and a project narrows the search down.
            'sement' => 'Material sifarişi № 1', 'sement məktəb' => 'B01-103 Sement',
        ] as $text => $found) {
            $this->find($text)->assertOk()->assertSee($found);
        }
        // A number that is named with its kind is that very one.
        $this->find('sifarişi № 1')->assertRedirect(route('requests.show', MaterialRequest::where('number', 1)->sole()->id));
        // The name of a project alone does not bring up everything there is in it.
        $this->find('mekteb')->assertDontSee('Sement')->assertDontSee('BTM-77')->assertDontSee('Material sifarişi');
    }

    public function test_a_position_leads_to_its_line_in_the_estimate_and_to_its_balance(): void
    {
        $work = $this->line('20', '30', more: ['name' => 'Hörgü işi', 'kind' => 'work', 'purchase_price' => null]);
        $this->find('dam ortuyu')->assertSee(route('estimates.show', [$this->roof->estimate_id, 'q' => 'B01-014']))->assertSee(route('stock.item', [$this->project->id, $this->roof->id]));
        $this->get(route('estimates.show', [$this->roof->estimate_id, 'q' => 'B01-014']))->assertSee('Dam örtüyü')->assertDontSee('Sement');
        // Work is never stored.
        $this->find('horgu')->assertSee('B01-020 Hörgü işi')->assertDontSee(route('stock.item', [$this->project->id, $work->id]));
    }

    public function test_debt_and_a_supplier_or_a_project_open_the_debt(): void
    {
        $this->invoice([[$this->cement, '100', '17']]);
        foreach (['borc Metal', 'Metal borcu', 'metal mmc borc', 'təchizatçı Metal borcu', 'BORC, metal.'] as $text) {
            $this->find($text, 'finance')->assertRedirect(route('suppliers.show', $this->supplier->id).'#hesablasma');
        }
        $this->get(route('suppliers.show', $this->supplier->id))->assertSee('id="hesablasma"', false)->assertSee("1\u{00A0}700,00");
        foreach (['borc məktəb', 'borc L-001'] as $text) {
            $this->find($text, 'finance')->assertRedirect(route('projects.show', $this->project->id).'#maliyye');
        }
        $this->get(route('projects.show', $this->project->id))->assertSee('id="maliyye"', false)->assertSee("1\u{00A0}700,00");
    }

    /** People say "Rauf usta" and write a phone each in his own way. */
    public function test_a_master_is_found_by_his_name_his_phone_and_what_he_does(): void
    {
        $rauf = $this->performer('Rauf Həsənov', more: ['phone' => '050 123 45 67', 'speciality' => 'suvaqçı']);
        $crew = $this->performer('Rəşadın dəstəsi', 'crew');
        $page = fn (string $text, string $who) => $this->said($this->find($text, $who)->assertOk());
        foreach (['rauf usta', 'usta rauf suvaqçı', 'Rauf ustanın telefonu'] as $text) {
            $this->find($text, 'foreman')->assertRedirect(route('performers.show', $rauf->id));
        }
        foreach (['rauf', 'HƏSƏNOV', 'Raufun telefonu', '0501234567', '+994 50 123-45-67', '123 45 67'] as $text) {
            $this->assertStringContainsString('Ustalar və podratçılar Rauf Həsənov Usta, suvaqçı 050 123 45 67', $page($text, 'foreman'), $text);
        }
        $this->find('rauf', 'foreman')->assertSee(route('performers.show', $rauf->id))->assertDontSee('Rəşadın');
        $this->find('briqada rəşad', 'estimator')->assertRedirect(route('performers.show', $crew->id));
        foreach (['buyer', 'storekeeper'] as $who) {
            $this->find('rauf', $who)->assertOk()->assertSee('heç nə tapılmadı')->assertDontSee('Həsənov');
        }
    }

    /** The card says what he is owed, so "borc" opens it for those who may know that. The others find the card without any sum. */
    public function test_debt_and_the_name_of_a_master_open_his_card(): void
    {
        $deal = $this->deal($this->performer('Rauf Həsənov', more: ['phone' => '050 123 45 67']), 'fixed', '440');
        $this->accrue($deal, who: 'director');
        $card = route('performers.show', $deal->performer_id);
        foreach (['borc Rauf', 'Rauf usta, borcu', 'rauf həsənov borcu', 'borc 050 123 45 67', 'borc 0501234567', '+994501234567 borcu'] as $text) {
            $this->find($text, 'finance')->assertRedirect($card);
        }
        $this->get($card)->assertOk()->assertSee('440,00');
        $this->find('borc rauf', 'foreman')->assertOk()->assertSee($card)->assertDontSee('440,00');
        $this->find('borc rauf', 'buyer')->assertOk()->assertSee('heç nə tapılmadı');
        // The estimator who sees prices has no suppliers and no cash, but the masters are his to compare with the estimate.
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->find('borc rauf', 'estimator')->assertRedirect($card);
        // What somebody does is no name: "Metal" is the supplier, not everybody who works with metal. One name of both is a choice.
        $this->performer('Vaqif', more: ['speciality' => 'metal konstruksiya']);
        $this->find('borc metal', 'finance')->assertRedirect(route('suppliers.show', $this->supplier->id).'#hesablasma');
        $this->performer('Metal Quraşdırma', 'company');
        $this->find('borc metal', 'finance')->assertOk()->assertSee('Lazım olanı seçin')->assertSeeInOrder(['Metal MMC', 'Metal Quraşdırma', 'Podratçı'])->assertDontSee('Vaqif');
    }

    public function test_balance_and_a_material_open_the_balance(): void
    {
        $this->bring($this->cement, '120', '8');
        $this->line('104', '50', 'B02', ['name' => 'Sement', 'kind' => 'material', 'unit' => 'kisə']);
        // The other building has never had any, so there is nothing to choose from.
        foreach (['qalıq sement', 'QALIQ SEMENT', 'sement qalığı', 'qaliq m400'] as $text) {
            $this->find($text, 'foreman')->assertRedirect(route('stock.item', [$this->project->id, $this->cement->id]));
        }
        $this->get(route('stock.item', [$this->project->id, $this->cement->id]))->assertSee('120 kisə');
        // Nothing of it has come yet: the page says so.
        $this->find('qalıq dam örtüyü', 'foreman')->assertRedirect(route('stock.item', [$this->project->id, $this->roof->id]));
    }

    public function test_a_material_outside_the_estimate_is_found_too(): void
    {
        $line = $this->ask($this->cement, '1', ['movqe' => null, 'esas' => 'yox', 'site_id' => $this->cement->site_id, 'name' => 'Qış əlavəsi', 'unit' => 'kq', 'extra_reason' => 'Şaxta']);
        $extra = $line->item();
        $this->find('qis elavesi')->assertSee("{$extra->code()} Qış əlavəsi")->assertSee('Smetadan kənar material');
        $this->find('qalıq qış')->assertRedirect(route('stock.item', [$this->project->id, $extra->ref()]));
    }

    public function test_a_material_from_an_unsent_draft_is_known_to_its_author_alone(): void
    {
        $line = $this->ask($this->cement, '1', ['movqe' => null, 'esas' => 'yox', 'site_id' => $this->cement->site_id, 'name' => 'Qış əlavəsi', 'unit' => 'kq', 'extra_reason' => 'Şaxta'], send: false);
        $extra = $line->item();
        $pick = fn (array $more) => route('requests.create', [$this->project->id, ...$more]);
        $this->find('qis elavesi', 'foreman')->assertSee("{$extra->code()} Qış əlavəsi");
        $this->get($pick(['q' => 'elavesi']))->assertSee('Qış əlavəsi');
        $this->get(route('stock.item', [$this->project->id, $extra->ref()]))->assertOk();
        foreach (['director', 'manager', 'estimator', 'buyer', 'storekeeper', 'finance'] as $who) {
            $this->find('elavesi', $who)->assertOk()->assertDontSee('Qış əlavəsi');
            $this->get(route('stock.item', [$this->project->id, $extra->ref()]))->assertNotFound();
        }
        $this->switchTo('buyer')->get($pick(['q' => 'elavesi']))->assertOk()->assertDontSee('Qış əlavəsi');
        $this->get($pick(['movqe' => $extra->ref()]))->assertNotFound();
        $this->post($pick([]), $this->requestForm($extra, '1'))->assertNotFound();
        $this->switchTo('estimator')->post(route('extras.approve', $extra->id))->assertNotFound();

        $this->switchTo('foreman')->post(route('requests.send', $line->request_id))->assertSessionHasNoErrors();
        foreach (['director', 'manager', 'estimator', 'buyer', 'storekeeper', 'finance'] as $who) {
            $this->find('elavesi', $who)->assertSee('Qış əlavəsi');
            $this->get(route('stock.item', [$this->project->id, $extra->ref()]))->assertOk();
        }
        $this->switchTo('buyer')->get($pick(['q' => 'elavesi']))->assertSee('Qış əlavəsi');
    }

    public function test_the_words_of_the_patterns_are_understood_with_their_endings(): void
    {
        $this->invoice([[$this->cement, '100', '17']]);
        $this->bring($this->cement, '120', '8');
        foreach ([
            [route('suppliers.show', $this->supplier->id).'#hesablasma', 'Metal', 'borc borcu borcum borcumuz borclar borcları borcunu borcundan borcdur'],
            [route('stock.item', [$this->project->id, $this->cement->id]), 'sement', 'qalıq qaliq qalığı qalıqlar qalıqları qalığını qalığından qalıqda'],
            [route('estimates.show', $this->roof->estimate_id), 'məktəb', 'smeta smetası smetalar smetaları smetanı smetasında smetadan'],
            [route('suppliers.show', $this->supplier->id), 'Metal', 'təchizatçı təchizatçılar təchizatçısı təchizatçının təchizatçıya təchizatçıları'],
            [route('changes', $this->project->id), 'məktəb', 'dəyişiklik deyisiklik dəyişikliyi dəyişikliklər dəyişiklikləri dəyişikliklərin dəyişikliyə dəyişiklikdən dəyişikliklərini'],
        ] as [$page, $what, $words]) {
            foreach (explode(' ', $words) as $word) {
                $this->find("{$word} {$what}", 'finance')->assertRedirect($page);
            }
        }
    }

    public function test_a_word_that_only_begins_like_a_pattern_is_a_name(): void
    {
        Supplier::create(['name' => 'Norm Sement']);
        foreach (['Borçalı', 'Borcam', 'Borclu', 'Qalıqsız', 'Smetaçı', 'Təchizatçılıq', 'Dəyişikliksiz'] as $index => $name) {
            $this->line((string) (30 + $index), '10', more: ['name' => "{$name} sement", 'kind' => 'material']);
            foreach (["{$name} sement", mb_strtolower($name), "sement {$name}"] as $text) {
                $this->find($text)->assertOk()->assertSee('B01-0'.(30 + $index)." {$name} sement")->assertDontSee('Norm Sement');
            }
        }
    }

    public function test_estimate_and_supplier_open_their_pages(): void
    {
        foreach (['smeta məktəb', 'Mekteb smetası', 'smeta L-001', 'smeta S-1'] as $text) {
            $this->find($text, 'foreman')->assertRedirect(route('estimates.show', $this->roof->estimate_id));
        }
        foreach (['təchizatçı metal', 'Techizatci: Metal MMC'] as $text) {
            $this->find($text, 'storekeeper')->assertRedirect(route('suppliers.show', $this->supplier->id));
        }
    }

    /** The list of a project says what waits and what the contract is now. One request is found by its number, by who has written it and by what it says. */
    public function test_changes_of_the_contract_are_found(): void
    {
        $second = $this->makeProject('Məktəb 3');
        $second->members()->syncWithoutDetaching(array_column($this->people, 'id'));
        $this->signed(['amount' => '2700']);
        $this->signed(['number' => 'M-16'], $second);
        $this->changeDays($this->changeRow($first = $this->changeAsked(['what' => 'Zirzəmidə 2 pəncərə, 850 manat']), $this->roof, '7'), 3);
        $this->changeForwarded($first);
        $this->changeAsked(['what' => 'Həyətdə hasar']);
        $this->changeAsked(['what' => 'Kafelin rəngi'], 'manager', $second);
        foreach (['dəyişiklik L-001' => $this->project, 'Məktəb 3 dəyişiklikləri' => $second] as $text => $project) {
            $this->find($text, 'foreman')->assertRedirect(route('changes', $project->id));
        }
        $this->find('dəyişiklik məktəb', 'finance')->assertOk()->assertSeeInOrder(['Lazım olanı seçin', 'Müqavilə dəyişiklikləri', 'L-002 Məktəb 3', 'L-001 Məktəb']);
        // A number is the number of a request, and not a part of the name of a project. There is one of them in each project.
        foreach (['dəyişiklik № 2', 'dəyişiklik 2'] as $text) {
            $this->find($text)->assertRedirect(route('changes.show', Change::where('what', 'Həyətdə hasar')->sole()->id));
        }
        $this->find('Dəyişiklik № 1')->assertOk()->assertSeeInOrder(['Lazım olanı seçin', 'L-002 Məktəb 3, Manager', 'L-001 Məktəb, Foreman'])->assertDontSee('Dəyişiklik № 2');
        foreach (['dəyişiklik 3', 'dəyişiklik '.str_repeat('9', 30)] as $text) {
            $this->find($text)->assertOk()->assertDontSee(route('changes', $second->id));
        }
        foreach (['zirzəmidə' => ['№ 1', '№ 2'], 'hasar' => ['№ 2', '№ 1'], 'foreman hasar' => ['№ 2', '№ 1'], 'hasar L-001' => ['№ 2', '№ 1']] as $text => [$one, $other]) {
            $this->find($text)->assertOk()->assertSee('<h2>Müqavilə dəyişiklikləri</h2>', false)->assertSee("Dəyişiklik {$one}")->assertDontSee("Dəyişiklik {$other}");
        }
        // Where it stands and who has written it, and no sum: 7 × 22.
        $this->find('zirzemide')->assertSeeInOrder(['Dəyişiklik № 1', 'L-001 Məktəb, Foreman, ', 'Zirzəmidə 2 pəncərə', 'Şirkət rəhbərinin qərarı'])->assertDontSee('154,00');
        foreach (['buyer', 'storekeeper'] as $who) {
            foreach (['hasar', 'dəyişiklik məktəb', 'dəyişiklik 1'] as $text) {
                $this->find($text, $who)->assertOk()->assertDontSee('Dəyişiklik №')->assertDontSee('/deyisiklik');
            }
        }
        $second->members()->detach($this->people['foreman']);
        $this->find('kafelin', 'foreman')->assertOk()->assertDontSee('Dəyişiklik №');
        $this->find('dəyişiklik L-002', 'foreman')->assertOk()->assertDontSee('/deyisiklik');
    }

    public function test_several_matches_are_offered_to_choose_from(): void
    {
        Supplier::create(['name' => 'Metal Servis']);
        $this->invoice([[$this->cement, '100', '17']]);
        $this->find('borc metal', 'finance')->assertOk()->assertSee('Lazım olanı seçin')->assertSeeInOrder(['Metal MMC', 'Metal Servis'])->assertDontSee('700,00');

        Estimate::create(['project_id' => $this->project->id, 'number' => 'S-2', 'vat' => 'ƏDV-siz', 'file' => 'y.xlsx', 'user_id' => $this->people['director']->id]);
        $this->find('smeta məktəb')->assertOk()->assertSeeInOrder(['Smeta S-1', 'Smeta S-2']);

        $second = $this->line('104', '50', 'B02', ['name' => 'Sement', 'kind' => 'material', 'unit' => 'kisə']);
        $this->find('qalıq sement')->assertOk()->assertSee('0 kisə')->assertSee('B01-103 Sement')->assertSee('B02-104 Sement');
        $this->bring($this->cement, '120', '8');
        $this->bring($second, '45', '8');
        $this->find('qalıq sement')->assertOk()->assertSeeInOrder(['B01-103 Sement', '120 kisə', 'B02-104 Sement', '45 kisə']);
        // One more word is enough to tell them apart.
        $this->find('qalıq sement b02')->assertRedirect(route('stock.item', [$this->project->id, $second->id]));
    }

    public function test_when_a_pattern_does_not_fit_the_ordinary_search_works(): void
    {
        $this->find('smeta dam örtüyü')->assertOk()->assertSee('B01-014 Dam örtüyü');
        $this->find('borc sement')->assertOk()->assertSee('B01-103 Sement');
        $this->find('təchizatçı sement')->assertOk()->assertSee('B01-103 Sement');
        // A word that names a page may be a part of a name.
        $this->line('30', '1', more: ['name' => 'Smeta lövhəsi']);
        $this->find('smeta lövhəsi')->assertOk()->assertSee('B01-030 Smeta lövhəsi');
    }

    public function test_the_foreman_finds_no_debts_no_prices_and_no_other_projects(): void
    {
        $other = $this->makeProject('Gizli obyekt');
        $this->line('7', '10', 'G01', ['name' => 'Gizli boru'], $other);
        $this->invoice([[$this->cement, '100', '17']], ['number' => 'BTM-77']);
        foreach (['borc Metal', 'Metal', 'təchizatçı Metal', 'BTM-77'] as $text) {
            $this->find($text, 'foreman')->assertOk()->assertDontSee('Metal MMC')->assertDontSee('700,00')->assertDontSee('İnvoys №');
        }
        $this->find('dam ortuyu', 'foreman')->assertSee('B01-014')->assertDontSee('22,00')->assertDontSee('12,00')->assertDontSee('AZN');
        foreach (['gizli', 'G01-007', 'L-002', 'qalıq gizli', 'smeta gizli', 'smeta L-002', 'borc gizli', 'gizli boru'] as $text) {
            $this->find($text, 'foreman')->assertOk()->assertDontSee('Gizli boru')->assertDontSee('Gizli obyekt');
        }
        $this->find('gizli', 'director')->assertSee('L-002 Gizli obyekt')->assertSee('G01-007 Gizli boru');
    }

    public function test_every_role_finds_only_what_it_may_open(): void
    {
        $profile = $this->line('50', '10', more: ['name' => 'Metal profil', 'kind' => 'material', 'unit' => 'ədəd']);
        $this->invoice([[$profile, '100', '17']], ['number' => 'METAL-1']);
        $this->ask($profile, '10');
        $this->performer('Vaqif', more: ['speciality' => 'metal konstruksiya']);
        $staff = ['director', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance'];
        $kinds = [
            'Smeta mövqeləri' => $staff, 'Təchizatçılar' => ['director', 'manager', 'buyer', 'storekeeper', 'finance'], 'Ustalar və podratçılar' => ['director', 'manager', 'estimator', 'foreman', 'finance'],
            'İnvoyslar' => ['director', 'manager', 'buyer', 'finance'], 'Material sifarişləri' => ['director', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper'],
        ];
        foreach ($staff as $role) {
            $page = $this->find('metal', $role)->assertOk()->assertDontSee('AZN')->assertDontSee('700,00')->getContent();
            foreach ($kinds as $kind => $allowed) {
                $this->assertSame(in_array($role, $allowed, true), str_contains($page, "<h2>{$kind}</h2>"), "{$kind} for {$role}");
            }
            // Whatever is offered can be opened.
            preg_match_all('/class="row" href="([^"]+)"|<strong><a href="([^"]+)"|class="btn quiet" href="([^"]+)"/', $page, $links, PREG_SET_ORDER);
            $this->assertNotEmpty($links);
            foreach ($links as $link) {
                $this->get(html_entity_decode(end($link)))->assertOk();
            }
        }
        foreach (['admin', 'customer'] as $role) {
            $this->find('metal', $role)->assertForbidden();
        }
        // The manager sees documents, but debts only with the right to purchase prices.
        $this->find('borc metal', 'manager')->assertOk()->assertSee('İnvoys № METAL-1');
        $this->people['manager']->forceFill(['can_view_costs' => true])->save();
        $this->find('borc metal', 'manager')->assertRedirect(route('suppliers.show', $this->supplier->id).'#hesablasma');
    }

    public function test_drafts_are_found_only_by_their_authors(): void
    {
        $this->ask($this->cement, '10', send: false);
        $this->invoice([[$this->cement, '10', '8']], ['number' => 'BTM-77'], post: false);
        $this->find('sement', 'foreman')->assertSee('Material sifarişi № 1');
        $this->find('sement', 'manager')->assertDontSee('Material sifarişi');
        $this->find('btm-77', 'finance')->assertSee('İnvoys № BTM-77');
        $this->find('btm-77', 'director')->assertDontSee('İnvoys №');
    }

    public function test_strange_text_neither_breaks_the_page_nor_finds_everything(): void
    {
        foreach (['%', '_', '\\', "'", '"', 'd_m', 'd%m', '№', '-', "\u{FF}", str_repeat('ə', 300), 'Сцепка'] as $text) {
            $this->find($text)->assertOk()->assertDontSee('B01-103 Sement');
        }
        $this->switchTo('director')->get(route('search', ['q' => ' ']))->assertOk()->assertSee('Necə axtarmaq olar');
        // The page that refuses broken text has the search field too.
        foreach (['?q=%FF%FE', '?q=d%00am', '?q[]=dam'] as $broken) {
            $this->get(route('search').$broken)->assertStatus(400)->assertSee('Məlumat oxunmadı')->assertSee('class="find"', false);
        }
        $this->find('<script>alert(1)</script>')->assertOk()->assertDontSee('<script>alert', false)->assertSee('&lt;script&gt;alert', false);
        // Letters that no database folds by itself.
        $this->line('60', '1', more: ['name' => 'Кирпич ЦЕМЕНТ']);
        $this->find('цемент')->assertSee('B01-060');
    }

    public function test_a_long_list_is_cut_short_and_says_so(): void
    {
        foreach (range(1, Search::SHOWN + 5) as $i) {
            $this->line((string) (200 + $i), '1', more: ['name' => "Boru {$i}-lik"]);
        }
        $this->switchTo('director');
        DB::enableQueryLog();
        $this->get(route('search', ['q' => 'boru']))->assertSee('B01-201 Boru')->assertSee('Hamısı göstərilmir')->assertDontSee('B01-221 Boru');
        [$log] = [DB::getQueryLog(), DB::disableQueryLog()];
        // What is not shown is not read either, but for one: it tells that there is more. The names of things are read apart, each of them once: see Names.
        $read = array_map(fn (array $one) => str_starts_with($one['query'], 'select') && ! str_starts_with($one['query'], 'select distinct') ? count(DB::select($one['query'], $one['bindings'])) : 0, $log);
        $this->assertSame(Search::SHOWN + 1, max($read));
        $this->find('boru 25-lik')->assertSee('B01-225 Boru')->assertDontSee('Hamısı göstərilmir');
        $this->find('dam ortuyu')->assertDontSee('Hamısı göstərilmir');
    }

    public function test_the_field_is_on_every_page_of_those_who_work_on_projects(): void
    {
        foreach (['home' => [], 'tasks' => [], 'notices' => [], 'projects.show' => [$this->project->id], 'stock' => [$this->project->id], 'password' => []] as $page => $of) {
            $this->switchTo('foreman')->get(route($page, $of))->assertSee('class="find"', false)->assertSee('Səslə axtar');
        }
        $this->find('dam ortuyu')->assertSee('name="q" value="dam ortuyu"', false);
        foreach (['admin', 'customer'] as $role) {
            $this->switchTo($role)->get(route('home'))->assertOk()->assertDontSee('class="find"', false);
        }
        $this->app['auth']->guard()->logout();
        $this->flushSession()->get(route('login'))->assertOk()->assertDontSee('class="find"', false);
        $this->get(route('search', ['q' => 'dam']))->assertRedirect(route('login'));
    }

    public function test_an_empty_search_explains_how_to_search(): void
    {
        $this->find('', 'finance')->assertOk()->assertSee('Necə axtarmaq olar')->assertDontSee('tapılmadı');
        $this->find('', 'foreman')->assertSee('müqavilənin necə dəyişdiyini');
        $this->find('', 'buyer')->assertDontSee('müqavilənin necə dəyişdiyini');
        $this->find('', 'foreman')->assertSee('anbarda qalığı göstərir')->assertDontSee('borcu göstərir')->assertDontSee('təchizatçının səhifəsini');
        // Everybody is told of those debts that open for him.
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        foreach (['finance' => 'təchizatçının, ustanın və ya layihənin', 'buyer' => 'təchizatçının və ya layihənin', 'estimator' => 'ustanın'] as $who => $whose) {
            $this->assertStringContainsString("borc və {$whose} adı: borcu göstərir", $this->said($this->find('', $who)));
        }
    }
}
