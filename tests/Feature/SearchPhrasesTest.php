<?php

namespace Tests\Feature;

use App\Models\MaterialRequest;
use App\Models\Receipt;
use App\Models\Supplier;
use App\Support\Search\Pages;
use App\Support\Search\Phrase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use ReflectionClassConstant;
use ReflectionMethod;
use Tests\AsksAssistant;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** Step 27: people ask in their own words, and each finds all that the site shows him and nothing else. */
class SearchPhrasesTest extends TestCase
{
    use AsksAssistant, BuildsProject, ChecksChanges, RefreshDatabase;

    /** Those who have the field. */
    private const PEOPLE = ['director', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance'];

    /** What people call the sections of the site. */
    private const SECTIONS = [
        'borclar', 'qalıqlar', 'dəyişikliklər', 'smetalar', 'invoyslar', 'ödənişlər', 'xərclər', 'sifarişlər', 'satınalma', 'qəbul', 'köçürmə', 'hesabatlar', 'iş qrafiki', 'tapşırıqlar', 'hazırlıq', 'cizgilər',
        'müqavilə', 'təkliflər', 'baxış', 'davamiyyət', 'əmək haqqı', 'razılaşmalar', 'nə gözləyir', 'təsdiqlər', 'nəzarət', 'yekun hesabatlar', 'plan və fakt', 'hesablaşma', 'layihənin nəticəsi', 'kassa', 'yoxlama',
        'smetadan kənar', 'təchizatçılar', 'sifarişçilər', 'sifarişçinin borcu', 'ustalar', 'texnika', 'əməkdaşlar', 'tenderlər', 'layihələr', 'anbar', 'istirahət günləri', 'bildirişlər', 'təlimat', 'səsli köməkçi', 'balım',
        'parolu dəyişmək', 'jurnal', 'panel',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-28 10:00');
        $this->buildProject();
    }

    private function find(string $text, string $who = 'director'): TestResponse
    {
        return $this->switchTo($who)->get(route('search', ['q' => $text]));
    }

    /** @return list<string> the page that opens at once, or those that are offered */
    private function leads(TestResponse $answer): array
    {
        preg_match_all('/(?:<a class="row"|<strong><a) href="([^"#]+)/', $answer->isRedirect() ? '' : $answer->assertOk()->getContent(), $links);

        return $answer->isRedirect() ? [Str::before($answer->headers->get('Location'), '#')] : array_map(html_entity_decode(...), $links[1]);
    }

    public function test_a_phrase_is_taken_apart(): void
    {
        foreach ([
            'Xəzər Materiala nə qədər borcumuz var' => ['debts', 'xezer'], 'Məktəbin qrafikini mənə göstər' => ['works', 'mektebin'], 'Anbarda nə qədər sement qalıb?' => ['balances', 'sement'],
            'ekskavator haradadır' => [null, 'ekskavator'], 'dəyişiklik № 2' => ['changes', '2'], 'on ikinci sifariş' => ['requests', '12'], 'invoys 25-ci' => ['invoices', '25'], 'hesab-faktura 15' => ['invoices', '15'],
            // Only papers have numbers, and "iki" in the name of a building is a word.
            'İki mərtəbəli bina' => [null, 'iki mertebeli bina'], 'Yük maşını' => ['machines', 'yuk'], 'əmək haqqı' => ['salaries', ''], 'prorab Kamran' => [null, 'icraci kamran'], 'nə var, nə yox' => [null, ''], 'nə' => [null, 'ne'],
        ] as $text => $parts) {
            $phrase = new Phrase($text);
            $this->assertSame($parts, [$phrase->sections[0]['kinds'][0] ?? null, strtolower(implode(' ', $phrase->rest))], $text);
        }
        foreach ([
            'dünənki hesabat' => ['27.12.2026', '2026-12-27'], 'bu günkü hesabat' => ['28.12.2026', '2026-12-28'], 'srağagün' => ['26.12.2026', '2026-12-26'], 'sabah nə bitir' => ['29.12.2026', '2026-12-29'],
            '25 dekabr hesabatı' => ['25.12.', '2026-12-25'], 'dekabrın 25-i' => ['25.12.', '2026-12-25'], 'iyirmi beş dekabr 2025' => ['25.12.2025', '2025-12-25'], '25.12.2026' => ['25.12.2026', '2026-12-25'],
            // The last such day that has been, a whole month, and a day that does not exist.
            '30 dekabr' => ['30.12.', '2025-12-30'], 'dekabr ödənişləri' => ['.12.', null], 'bu ayın xərcləri' => ['.12.2026', null], 'keçən ay' => ['.11.2026', null], 'gələn ayın ödənişləri' => ['.01.2027', null], '31 fevral' => ['31.02.', null],
            // In figures people write a day in many ways.
            '2.12.2026 hesabatı' => ['02.12.2026', '2026-12-02'], '8.12 hesabat' => ['08.12.', '2026-12-08'], '28/12/2026' => ['28.12.2026', '2026-12-28'], '2026-12-08 hesabat' => ['08.12.2026', '2026-12-08'],
            '28.12.26' => ['28.12.2026', '2026-12-28'], '27.12.2026-cı il hesabatı' => ['27.12.2026', '2026-12-27'], '28.12-də' => ['28.12.', '2026-12-28'], '12.2026 xərcləri' => ['.12.2026', null], '2026-cı ilin hesabatları' => ['.2026', null],
            // These are sizes and codes.
            '3.5 mm' => ['3.5 mm', null], '12.50' => ['12.50', null], '1.2.15' => ['1.2.15', null], '1/2' => ['1/2', null], '40.12.2026' => ['40.12.2026', null],
        ] as $text => $day) {
            $phrase = new Phrase($text);
            $this->assertSame($day, [implode(' ', $phrase->rest), $phrase->day?->format('Y-m-d')], $text);
        }
        $this->assertSame(['2026-11-01', '2025-12-01'], [(new Phrase('keçən ayın maaşları'))->month->format('Y-m-d'), (new Phrase('30 dekabr'))->month->format('Y-m-d')]);
    }

    /** The ending belongs to one name, and another one is meant as well. */
    public function test_a_name_with_an_ending_does_not_hide_the_one_without_it(): void
    {
        $repair = $this->makeProject('12 saylı məktəbin təmiri');
        foreach (['Məktəbin qrafiki', 'Məktəb qrafiki', 'məktəbə aid qrafik'] as $text) {
            $this->assertEqualsCanonicalizing([route('schedule', $this->project->id), route('schedule', $repair->id)], $this->leads($this->find($text)), $text);
        }
        $this->assertCount(2, $this->leads($this->find('Məktəbin smetası')));
        [$plaster, $front] = [$this->line('3', '10', more: ['name' => 'Divarların suvaqlanması']), $this->line('30', '10', more: ['name' => 'Fasad suvağı'])];
        $this->find('suvağı')->assertSee("{$plaster->code()} Divarların suvaqlanması")->assertSee("{$front->code()} Fasad suvağı");
    }

    /** 15 is neither in 115 nor in 150. What is not there is not there, and nothing else opens in its place. */
    public function test_a_number_is_meant_as_a_whole(): void
    {
        $school = $this->makeProject('Məktəb № 15');
        [$steel, $brick] = [$this->line('14', '100', more: ['name' => 'Armatur', 'spec' => 'Ø18']), $this->line('120', '100', more: ['name' => 'Kərpic', 'spec' => 'M150'])];
        $this->receive($this->buy([[$this->decided($steel, '40'), '40', '10'], [$this->decided($brick, '40'), '40', '10']]), '30', '30');
        $invoice = $this->invoice([[$steel, '20', '10']], ['number' => 'KAP-2026/0015']);
        $long = $this->invoice([[$steel, '5', '10']], ['number' => '14615']);
        $this->offer($signed = $this->tender(['name' => 'Stadion']));
        $this->contract($signed, ['number' => 'M-15', 'dated_on' => '2026-12-21']);
        $pages = [
            'schedule' => route('schedule', $school->id), 'steel' => route('stock.item', [$this->project->id, $steel->ref()]), 'brick' => route('stock.item', [$this->project->id, $brick->ref()]), 'contract' => route('contracts.show', $signed->id),
            'invoice' => route('invoices.show', $invoice->id), 'long' => route('invoices.show', $long->id), 'line' => route('estimates.show', [$steel->estimate_id, 'q' => $steel->code()]),
        ];
        foreach (['Məktəb 5 qrafiki' => 'schedule', 'armatur 8 qalığı' => 'steel', 'kərpic 15 qalığı' => 'brick', 'müqavilə 12' => 'contract', 'müqavilə 20' => 'contract', 'müqavilə 1' => 'contract', 'invoys 5' => 'invoice', 'invoys 21' => 'long'] as $text => $page) {
            $answer = $this->find($text);
            $this->assertFalse($answer->isRedirect(), $text);
            $this->assertNotContains($pages[$page], $this->leads($answer), $text);
        }
        foreach (['Məktəb 15 qrafiki' => 'schedule', 'armatur 18 qalığı' => 'steel', 'müqavilə 15' => 'contract', 'müqavilə 21.12.2026' => 'contract', 'invoys 15' => 'invoice', 'invoys 14615' => 'long', 'armatur 14' => 'line', 'B01-014' => 'line'] as $text => $page) {
            $this->assertContains($pages[$page], $this->leads($this->find($text)), $text);
        }
        // In a list a part of a number is enough.
        $this->switchTo('finance')->get(route('invoices', ['q' => '461']))->assertSee('14615')->assertDontSee('KAP-2026/0015');
    }

    /** "Gəlib" is said of goods and of people. */
    public function test_what_has_come_is_told_from_who_has_come(): void
    {
        $cement = $this->line('7', '100', 'UM', ['name' => 'Sement']);
        $receipt = $this->receive($this->buy([[$this->decided($cement, '40'), '40', '10']]), '30');
        $this->performer('Elşən Məmmədov');
        $attendance = route('attendance', $this->project->id);
        foreach (['bu gün nə gəlib', 'bu gün gələn material', 'bu gün gələn mallar', 'Sement nə vaxt gəlib', 'bu gün sement gəldi'] as $text) {
            $this->assertSame([route('receipts.show', $receipt->id)], $this->leads($this->find($text, 'foreman')), $text);
        }
        foreach (['kim gəlib', 'ustalar gəlib', 'işə kim gəlmədi', 'Elşən gəlib', 'Elşən usta işə gəlməyib'] as $text) {
            $this->assertSame([$attendance], $this->leads($this->find($text, 'foreman')), $text);
        }
        $this->assertSame(["{$attendance}?gun=2026-12-27"], $this->leads($this->find('dünən Elşən gəlib', 'foreman')));
        // Nothing came the day before: what there is of it is shown, and the person is told.
        foreach (['dünən sement gəlib' => route('receipts.show', $receipt->id), 'dünən nə gəlib' => route('stock', $this->project->id)] as $text => $url) {
            $this->assertSame([$url], $this->leads($this->find($text, 'storekeeper')->assertOk()->assertSee('Bu tarix üzrə heç nə yoxdur.')), $text);
        }
    }

    /** What has to be bought, what has run out, and a material together with the building that it is for. */
    public function test_a_material_is_found_however_its_balance_is_asked_for(): void
    {
        $building = $this->project->sites()->create(['code' => 'B01', 'name' => 'Əsas korpus'])->id;
        $this->project->sites()->create(['code' => 'B02', 'name' => 'İdman zalı']);
        [$cement, $brick] = [$this->line('7', '100', 'UM', ['name' => 'Sement']), $this->line('21', '100', 'B02', ['name' => 'Kərpic'])];
        $this->receive($this->buy([[$this->decided($cement, '40', ['for_site_id' => $building]), '40', '10'], [$this->decided($brick, '40'), '40', '10']]), '30', '30');
        $work = $this->planned($this->line('3', '100', more: ['name' => 'Suvaq', 'kind' => 'work']), '100', '2026-12-21', '2027-01-15');
        $pages = [
            'store' => route('stock', $this->project->id), 'cement' => route('stock.item', [$this->project->id, $cement->ref()]), 'brick' => route('stock.item', [$this->project->id, $brick->ref()]), 'work' => route('schedule.show', $work->id),
        ];
        foreach ([
            'store' => ['nə almaq lazımdır', 'bu gün nə almalıyam', 'alınacaq materiallar', 'material almaq', 'ehtiyat', 'mal qalmayıb'],
            'cement' => ['sement almaq', 'sement bitib', 'sement bitdi', 'sement qalmayıb', 'sement azalıb', 'sement qurtarıb', 'sement ehtiyatı', 'Əsas korpusda sement qalığı', 'sement nə qədər qalıb Əsas korpusda', 'idman zalında sement qalığı'],
            'brick' => ['idman zalında nə qədər kərpic qalıb'], 'work' => ['suvaq nə vaxt bitib'],
        ] as $page => $texts) {
            foreach ($texts as $text) {
                $this->assertSame([$pages[$page]], $this->leads($this->find($text, 'foreman')), $text);
            }
        }
        // "Mala" is a tool and no ending of "mal", and "Almalı" is a village and not what has to be bought.
        $trowel = $this->line('22', '100', more: ['name' => 'Mala']);
        $village = $this->makeProject('Almalı kənd məktəbi');
        $this->find('mala qalığı')->assertRedirect(route('stock.item', [$this->project->id, $trowel->ref()]));
        $this->assertSame([route('projects.show', $village->id)], $this->leads($this->find('Almalı kəndi')));
        // Bricks are only for the other building.
        $this->find('Əsas korpusda kərpic qalığı', 'foreman')->assertOk()->assertSee('Bütün sözlər birlikdə heç yerdə yoxdur.');
    }

    public function test_every_page_is_found_by_the_name_that_stands_on_it(): void
    {
        $this->line('1', '100');
        // His trade is called like a page, and who keeps the store like another.
        $this->performer('Texnika ustası');
        // The page of one project is called like the project.
        foreach (array_diff_key((new ReflectionClassConstant(Pages::class, 'TITLES'))->getValue(), ['projects.show' => '']) as $page => $title) {
            $ofProject = str_contains(Route::getRoutes()->getByName($page)->uri(), '{id}');
            $answer = $this->find($title)->assertDontSee('tapılmadı');
            $this->assertSame(route($page, $ofProject ? $this->project->id : []), $this->leads($answer)[0] ?? null, $title);
        }
    }

    /** A debt has two sides. */
    public function test_who_owes_us_is_told_from_whom_we_owe(): void
    {
        $this->project->customer->update(['name' => 'Təhsil Tikinti MMC']);
        $elshan = $this->performer('Elşən Məmmədov');
        $customer = route('summary.customers', ['sifarisci' => $this->project->customer_id]);
        foreach ([
            route('summary.customers') => ['Bizə borcu olanlar', 'Bizə borc', 'Bizə kim borcludur?', 'Sifarişçi bizə nə qədər borcludur', 'borclu sifarişçilər', 'Sifarişçidən ödəniş', 'Sifarişçi nə qədər ödəyib', 'müştərinin avansı'],
            $customer => ['Təhsil Tikintinin borcu', 'Təhsil Tikinti bizə borcludur', 'Təhsil Tikinti hesablaşma', 'Sifarişçi Təhsil Tikintinin borcu', 'Təhsil Tikintidən ödəniş'],
            route('summary.statement') => ['Borcluyuq', 'Kimə borcluyuq', 'nə qədər ödəməliyik', 'borclu təchizatçılar', 'gecikmiş borclar'],
            route('suppliers.show', $this->supplier->id).'#hesablasma' => ['Metal bizə borcludur', 'Metala borcluyuq', 'Metal hesablaşma'], route('performers.show', $elshan->id) => ['Elşənə borcluyuq'],
        ] as $url => $texts) {
            foreach ($texts as $text) {
                $this->find($text, 'finance')->assertRedirect($url);
            }
        }
        // Whoever is not shown who owes us learns nothing about it.
        $this->assertSame([], $this->leads($this->find('Bizə kim borcludur', 'storekeeper')->assertSee('Bu bölmə sizə açıq deyil.')));
        $this->assertNotContains($customer, $this->leads($this->find('Təhsil Tikintinin borcu', 'foreman')));
    }

    /** People ask about money with verbs, and a verb says less than the name of a paper. */
    public function test_verbs_name_a_section_only_if_nothing_else_does(): void
    {
        $cement = $this->line('1', '100', more: ['name' => 'Sement']);
        $this->receive($order = $this->buy([[$this->decided($cement, '40'), '40', '10']]), '30');
        $this->invoice([[$cement, '10', '10']]);
        $paid = $this->paid($this->account(), '50');
        $spent = $this->spend('20');
        $this->offer($signed = $this->tender(['name' => 'Stadion']));
        $this->contract($signed, ['number' => 'M-15', 'dated_on' => '2026-12-21']);
        foreach ([
            'Nə qədər xərclədik' => route('expenses'), 'bu ay nə qədər xərcləmişik' => route('expenses.show', $spent->id), 'Ödədik' => route('payments'), 'Metala nə qədər ödəmişik' => route('payments.show', $paid->id),
            'Məktəb üzrə nə qədər qazanmışıq?' => route('projects.result', $this->project->id), 'Məktəbin gəliri' => route('projects.result', $this->project->id), 'Məktəb gəlir və xərc' => route('projects.result', $this->project->id),
            'Stadionun müqaviləsi nə vaxt bitir' => route('contracts.show', $signed->id), 'M-15 müqaviləsi bitib' => route('contracts.show', $signed->id),
            'Məktəb smetasının yekunu' => route('estimates.show', $cement->estimate_id), 'Jurnalda kim nə dəyişib' => route('journal'), 'Təklifimiz qəbul olunub' => route('tenders'),
        ] as $text => $url) {
            $this->assertSame([$url], $this->leads($this->find($text)), $text);
        }
        // Without a material "gəlir" is the income, and with one it is on its way.
        $this->assertEqualsCanonicalizing([route('stock.item', [$this->project->id, $cement->ref()]), route('orders.show', $order->id)], $this->leads($this->find('Məktəbə sement gəlir')));
        // The journal is closed to him, and nothing else opens in its place.
        $this->assertSame([], $this->leads($this->find('Jurnalda kim nə dəyişib', 'manager')->assertSee('Bu bölmə sizə açıq deyil.')));
    }

    public function test_invoices_that_are_not_paid_or_late_are_found(): void
    {
        $steel = $this->line('1', '100', more: ['name' => 'Armatur']);
        $other = Supplier::create(['name' => 'Bakı Beton']);
        $this->receive($this->buy([[$this->decided($steel, '90'), '90', '10']]), '90');
        $late = $this->invoice([[$steel, '10', '10']], ['number' => 'A-1', 'dated_on' => '2026-12-01', 'due_on' => '2026-12-10']);
        $open = $this->invoice([[$steel, '20', '10']], ['number' => 'A-2', 'due_on' => '2027-01-20']);
        $paid = $this->invoice([[$steel, '30', '10']], ['number' => 'A-3', 'due_on' => '2026-12-28']);
        $this->paid($this->account(), '300', ["{$paid->id}-{$this->project->id}" => '300']);
        foreach ([
            route('invoices', ['hal' => 'borc']) => ['Ödənilməmiş invoyslar', 'Ödənilməyib', 'invoyslar ödənilməyib'], route('invoices', ['hal' => 'gecikir']) => ['Hansı invoysların vaxtı keçib', 'Gecikmiş invoyslar', 'gecikən ödənişlər', 'Gecikmiş ödənişlər'],
            route('tasks') => ['Gecikmiş tapşırıqlar', 'Vaxtı keçmiş tapşırıqlar'], route('invoices.show', $late->id) => ['Metalın gecikmiş invoysları', 'Məktəbin vaxtı keçmiş invoysu'],
        ] as $url => $texts) {
            foreach ($texts as $text) {
                $this->assertSame([$url], $this->leads($this->find($text, 'finance')), $text);
            }
        }
        $this->assertEqualsCanonicalizing([route('invoices.show', $late->id), route('invoices.show', $open->id)], $this->leads($this->find('Metalın ödənilməmiş invoysları', 'finance')));
        // Of those with the number of the paid one none is late: it is shown, and the person is told.
        $answer = $this->find('gecikmiş invoys A-3', 'finance')->assertOk()->assertSee('Vaxtı keçmiş belə invoys yoxdur.');
        $this->assertSame([route('invoices.show', $paid->id)], $this->leads($answer));
        $this->find("{$other->name} ödənilməmiş invoyslar", 'finance')->assertDontSee('A-1');
    }

    /** "3 nömrəli sifariş" is the third one, and "1 nömrəli yaşayış binası" is a name. */
    public function test_the_word_for_a_number_says_nothing_by_itself(): void
    {
        $house = $this->makeProject('1 nömrəli yaşayış binası');
        $school = $this->makeProject('12 saylı məktəb');
        $request = $this->ask($this->line('1', '100'), '10')->request;
        foreach ([
            "{$request->number} nömrəli sifarişim nə oldu" => route('requests.show', $request->id), 'bir nömrəli yaşayış binasının qrafiki' => route('schedule', $house->id), '1 nömrəli yaşayış binasının hesabatı' => route('reports', $house->id),
            '12 saylı məktəbin qrafiki' => route('schedule', $school->id),
        ] as $text => $url) {
            $this->assertSame([$url], $this->leads($this->find($text)), $text);
        }
    }

    /** "Yeni" only describes, unless something is called so. */
    public function test_a_small_word_that_is_a_part_of_a_name_is_looked_for(): void
    {
        [$garden, $new] = [$this->makeProject('Yasamal bağçası'), $this->makeProject('Yeni Yasamal')];
        $garden->sites()->create(['code' => 'B01', 'name' => 'Böyük zal']);
        $new->sites()->create(['code' => 'B01', 'name' => 'Kiçik zal']);
        $concrete = Supplier::create(['name' => 'Bakı Beton']);
        $fresh = Supplier::create(['name' => 'Yeni Beton MMC']);
        [$isa, $adila] = [$this->performer('İsa Quliyev'), $this->performer('Adilə Kərimova')];
        foreach ([
            'Yeni Yasamal qrafiki' => route('schedule', $new->id), 'yeni Yasamalın qrafiki' => route('schedule', $new->id), 'Kiçik zalın hesabatı' => route('reports', $new->id), 'böyük zalın hesabatı' => route('reports', $garden->id),
            'Yeni Betonun borcu' => route('suppliers.show', $fresh->id).'#hesablasma', 'Bakı Beton borcu' => route('suppliers.show', $concrete->id).'#hesablasma',
            'İsa ustaya borcumuz' => route('performers.show', $isa->id), 'İsa usta' => route('performers.show', $isa->id), 'Adiləyə borc' => route('performers.show', $adila->id),
        ] as $text => $url) {
            $this->find($text)->assertRedirect($url);
        }
        // Nothing is called "Yeni Metal": what is shown is not what was said, so the person is told.
        $answer = $this->find('Yeni Metal borcu')->assertOk()->assertSee('“Yeni” üzrə heç nə tapılmadı.');
        $this->assertSame([route('suppliers.show', $this->supplier->id)], $this->leads($answer));
        // Without a name beside it the word describes the papers, and nobody who may not see the suppliers learns that there is one called so.
        $this->find('yeni təchizatçılar')->assertRedirect(route('suppliers'));
        $this->find('yeni beton', 'foreman')->assertDontSee('birlikdə');
    }

    /** A program that hears writes what it sounds like. What was really looked for is said, and nothing opens by itself. */
    public function test_what_was_heard_a_little_wrong_is_found_by_its_sound(): void
    {
        foreach (['grafiki' => 'qrafik', 'hizabat' => 'hesabat', 'tapsirik' => 'tapsiriq', 'galib' => 'qalib', 'gelip' => 'gelib', 'gaime' => 'qaime', 'borj' => 'borc', 'barj' => 'borc', 'barjlar' => 'borc', 'dolg' => 'dolq', 'geder' => null, 'kala' => null, 'beton' => null, 'kamran' => null, 'gulab' => null] as $word => $meant) {
            $this->assertSame($meant, Phrase::heard($word), $word);
        }
        foreach ((new ReflectionMethod(Phrase::class, 'named'))->invoke(null) as $name) {
            $this->assertNotSame('', Pages::called((new Phrase($name))->sections[0]['kinds'][0] ?? ''), $name);
        }
        $cement = $this->line('1', '100', more: ['name' => 'Sement']);
        $this->receive($this->ordered($cement, '40'), '30');
        // The name of a section is meant, and not a word that is nearly the same in the name of something.
        $this->line('2', '5', more: ['name' => 'Ev tapşırığı lövhəsi']);
        foreach ([
            'Anbarda nə gədər simənd galıb?' => [route('stock.item', [$this->project->id, $cement->ref()]), '“simənd” tapılmadı, “Sement” üzrə axtarıldı.'],
            'Məktəbin grafiki' => [route('schedule', $this->project->id), '“grafiki” tapılmadı, “İş qrafiki” üzrə axtarıldı.'],
            'Məktəbin tapşırıkları' => [route('tasks'), '“tapşırıkları” tapılmadı, “Tapşırıqlar” üzrə axtarıldı.'],
        ] as $text => [$url, $said]) {
            $answer = $this->find($text)->assertOk()->assertSee($said);
            $this->assertContains($url, $this->leads($answer), $text);
            // "Nə gədər" only asks.
            $answer->assertDontSee('“gədər”');
        }
        $this->find('ciment')->assertSeeInOrder(['“ciment” tapılmadı, “Sement” üzrə axtarıldı.', 'Smeta mövqeləri', 'B01-001 Sement']);
        // As it is written in a document: no sound is needed, and the page opens at once.
        $this->find('Anbarda nə qədər sement qalıb?')->assertRedirect(route('stock.item', [$this->project->id, $cement->ref()]));
        // What only sounds like a question is a name, and whoever asks for his debt is told that there is no such man.
        foreach (['Qədir', 'Qədirin borcu'] as $text) {
            $this->find($text)->assertOk()->assertSee('“'.explode(' ', $text)[0].'” üzrə heç nə tapılmadı.');
        }
        // Numbers and codes are exact, and a name of another project is no help.
        $this->find('B77-999')->assertDontSee('üzrə axtarıldı');
        $other = $this->makeProject('Körpü');
        $this->find('körbuu', 'foreman')->assertDontSee('Körpü');
        $answer = $this->find('körbuu')->assertSee('“körbuu” tapılmadı, “Körpü” üzrə axtarıldı.');
        $this->assertContains(route('projects.show', $other->id), $this->leads($answer));
    }

    /** Whoever can open a page finds it, and nobody else is told that it is there. */
    /** Not everybody has Azerbaijani letters at hand, or uses only Azerbaijani words. */
    public function test_short_words_and_those_that_end_in_a_soft_letter_are_heard_too(): void
    {
        $sand = $this->line('1', '100', more: ['name' => 'Qum']);
        $this->receive($this->ordered($sand, '40'), '30');
        $stock = route('stock.item', [$this->project->id, $sand->ref()]);
        foreach ([
            'Nə qədər kum qalıb' => [$stock, '“kum” tapılmadı, “Qum” üzrə axtarıldı.'], 'gum' => [null, '“gum” tapılmadı, “Qum” üzrə axtarıldı.'],
            // The note has the word as it was typed, and the section is not lost.
            'Qum galıg' => [$stock, '“galıg” tapılmadı, “Qalıq” üzrə axtarıldı.'], 'Barjlar' => [route('summary.statement'), '“Barjlar” tapılmadı, “Borc” üzrə axtarıldı.'],
        ] as $text => [$url, $said]) {
            $answer = $this->find($text)->assertOk()->assertSee($said);
            $this->assertSame([], array_diff([$url ?? $this->leads($answer)[0]], $this->leads($answer)), $text);
        }
        // Three letters are not enough for anything that is only alike.
        $this->find('qaz')->assertSee('“qaz” üzrə heç nə tapılmadı');
        // A supplier is closed to the foreman. Nothing that has the same consonants is offered in his place.
        Supplier::create(['name' => 'Xəzər Material']);
        $this->line('2', '5', more: ['name' => 'Hazır beton']);
        $this->find('Xəzər Materiala nə qədər borcumuz var', 'foreman')->assertSee('Bu bölmə sizə açıq deyil.')->assertDontSee('Hazır');
    }

    public function test_what_was_brought_moved_or_not_reported_is_found_by_the_verb(): void
    {
        $cement = $this->line('1', '100', more: ['name' => 'Sement']);
        $this->receive($this->ordered($cement, '40'), '30');
        foreach ([
            'Nə gətirilib?' => route('stock', $this->project->id), 'Sementi kim gətirib?' => route('receipts.show', Receipt::sole()->id),
            'Kim hesabat göndərməyib?' => route('control'), 'Hesabatı kim göndərməyib' => route('control'), 'Hesabat verməyənlər' => route('control'),
            'Bu gün neçə nəfər işləyir' => route('attendance', [$this->project->id, 'gun' => today()->format('Y-m-d')]), 'Hesabat yaz' => route('reports', $this->project->id),
            'Gələn həftə nə işlər var' => route('schedule', $this->project->id), 'Bu həftənin hesabatları' => route('reports', $this->project->id),
            'Büdcə' => route('summary.plan'), 'Zərər' => route('projects.result', $this->project->id), 'İstifadəçilər' => route('users'),
        ] as $text => $url) {
            $this->find($text)->assertRedirect($url);
        }
        // Whoever may not see the money is told so, and no more.
        $this->find('Zərər', 'foreman')->assertOk()->assertSee('Bu bölmə sizə açıq deyil.');
    }

    public function test_of_a_section_without_anything_in_it_yet_it_is_said_so(): void
    {
        foreach (['Müqavilə nə vaxt bitir?', 'müqavilələr'] as $text) {
            $this->find($text)->assertOk()->assertSee('heç nə tapılmadı. Bu bölmədə hələ heç nə yoxdur.')->assertDontSee('Sözü qısaldın');
        }
        $this->find('müqavilələr', 'storekeeper')->assertSee('Bu bölmə sizə açıq deyil.');
        $this->find('zibil müqaviləsi')->assertSee('Sözü qısaldın');
    }

    public function test_a_long_sentence_is_looked_for_to_its_end(): void
    {
        $cement = $this->line('1', '100', more: ['name' => 'Sement']);
        $this->receive($this->ordered($cement, '40'), '30');
        $text = 'Mənə zəhmət olmasa indi deyin görüm bizim bu məktəbin anbarında hələ də işlətmək üçün nə qədər yaxşı sement qalıb';
        $this->assertGreaterThan(100, mb_strlen($text));
        $answer = $this->find($text)->assertOk()->assertSee($text);
        $this->assertContains(route('stock.item', [$this->project->id, $cement->ref()]), $this->leads($answer));
    }

    public function test_words_are_read_as_people_type_them(): void
    {
        [$cement, $brick] = [$this->line('7', '100', more: ['name' => 'Sement']), $this->line('21', '100', more: ['name' => 'Kərpic'])];
        $this->receive($this->buy([[$this->decided($cement, '40'), '40', '10']]), '30');
        $elshan = $this->performer('Elşən Məmmədov');
        $project = $this->project->id;
        foreach ([
            route('payments') => ['odenishler', 'оплата', 'oplata'], route('tasks') => ['tapshiriqlar'], route('drawings', $project) => ['chertyojlar', 'чертежи'], route('changes', $project) => ['muqavile deyishiklikleri'],
            route('salaries', $project) => ['Maash', 'зарплата'], route('suppliers') => ['techizatchi', 'поставщик', 'postavshik', 'tədarükçü'], route('performers') => ['podratchi', 'рабочие'], route('summary.customers') => ['Mushteri borcu'],
            route('transfers', $project) => ['kochurme', 'transfer'], route('schedule', $project) => ['İş-qrafiki', 'İş,qrafiki', 'график'], route('invoices') => ['fatura', 'Faturalar'], route('reports', $project) => ['rapor', 'отчет', 'отчёты', 'otchet'],
            route('stock', $project) => ['ambar', 'depoda ne var', 'ostatki na sklade'], route('cash') => ['касса'], route('password') => ['пароль'], route('summary.statement') => ['долг'], route('suppliers.show', $this->supplier->id) => ["Metal'ın borcu", 'Metal’a borcluyuq'], route('performers.show', $elshan->id) => ['Elshen-ustaya borc'],
            route('stock.item', [$project, $cement->ref()]) => ['Sement-qalığı', 'Anbarda-sement', 'Sement.Qalığı', 'sement/qalıq', 'остаток цемента', 'сколько цемента осталось на складе'],
        ] as $url => $texts) {
            foreach ($texts as $text) {
                $this->assertSame($url, $this->leads($this->find($text)->assertDontSee('tapılmadı'))[0] ?? null, $text);
            }
        }
        foreach (['material sifarish', 'sifarishler', 'sipariş', 'malzeme siparişi', 'заявка', 'talabname'] as $text) {
            $this->assertSame([route('requests', $project)], $this->leads($this->find($text, 'foreman')), $text);
        }
        // Another word is another word, and the person is told which one was looked for, in his own letters.
        $this->find('kirpich')->assertSee('“kirpich” tapılmadı, “Kərpic” üzrə axtarıldı.')->assertSee($brick->code());
        $this->find('atchot', 'foreman')->assertSee('“atchot” tapılmadı, “Gündəlik hesabatlar” üzrə axtarıldı.');
        $this->find('Nashir-usta', 'foreman')->assertSee('“Nashir-usta” üzrə heç nə tapılmadı.');
        $this->makeProject('Xəstəxana');
        $this->assertStringContainsString("{$cement->code()} Sement", $this->asks('director', 'stock', ['material' => 'цемент']));
        // A name is looked for as it is written, whatever letters it has.
        $russian = $this->line('22', '100', more: ['name' => 'КИРПИЧ М-150']);
        $khan = Supplier::create(['name' => 'Əl-Xan MMC']);
        $this->find('кирпич')->assertSee('КИРПИЧ М-150')->assertDontSee("{$brick->code()} Kərpic");
        $this->assertContains(route('suppliers.show', $khan->id), $this->leads($this->find('Əl-Xan')));
        $this->find('B01-022')->assertSee("{$russian->code()} КИРПИЧ")->assertDontSee('B01-021');
    }

    /** "Kər" is left of "Kərim" without its ending, and is the beginning of many words. */
    public function test_a_name_cut_down_to_three_letters_is_not_taken_for_another(): void
    {
        $this->line('21', '100', more: ['name' => 'Kərpic hörgüsü']);
        $this->line('3', '100', more: ['name' => 'Maşınla daşıma']);
        foreach (['Kərim' => [], 'Masim' => [], 'Kərim ustaya borc' => [route('summary.statement')], 'Kərimə ödəniş' => [route('payments')], 'Masim usta' => [route('performers')]] as $text => $urls) {
            $answer = $this->find($text)->assertOk()->assertSee('heç nə tapılmadı.')->assertDontSee('Kərpic hörgüsü')->assertDontSee('Maşınla daşıma');
            $this->assertSame($urls, $this->leads($answer), $text);
        }
        // So much of a word that begins like this is enough, and so is a whole word of three letters.
        $this->line('9', '100', more: ['name' => 'Qum']);
        $this->find('hörgünün')->assertSee('Kərpic hörgüsü');
        $this->find('qumun qalığı')->assertRedirect();
    }

    public function test_each_finds_every_kind_of_things_that_opens_for_him_and_no_other(): void
    {
        [$pipe, $brick, $same] = [$this->line('1', '100', more: ['name' => 'Boru']), $this->line('2', '80', 'B02', ['name' => 'Kərpic']), $this->line('3', '20', 'B02', ['name' => 'Boru'])];
        $receipt = $this->receive($order = $this->ordered($pipe, '40'), '30');
        [$moved, $report] = [$this->give($pipe, $same, '3'), $this->reported([[$pipe, '10']], daysAgo: 3)];
        $invoice = $this->invoice([[$pipe, '20', '10']], ['number' => 'BTM-77']);
        $payment = $this->paid($this->account(), '50', more: ['advance_project_id' => $this->project->id]);
        [$expense, $task, $visit, $preparation, $drawing] = [$this->spend('10', ['payee' => 'Yanacaqdoldurma']), $this->task(more: ['title' => 'Vanna otağını yoxla']), $this->visit(), $this->preparation(), $this->drawing('AR-12 Fasad')];
        $work = $this->inForce($brick, '50', '2026-12-21', '2027-01-15');
        $offer = $this->offer($tender = $this->tender(['name' => 'Körpü']));
        $this->offer($signed = $this->tender(['name' => 'Stadion']));
        $this->contract($signed, ['number' => 'M-77']);
        $change = $this->changeAsked(['what' => 'Tribuna uzanır'], 'manager', $signed->refresh());
        $this->represent('customer');
        $question = $this->sendToCustomer($this->askCustomer($brick, '80'));
        $deal = $this->deal($this->performer('Vaqif Nəbiyev'), 'volume', '8', $pipe);
        $machine = $this->came('Ekskavator', 'Elçin Quliyev', ['number' => '10-AB-123']);
        $things = [
            'boru sifarişi' => route('requests.show', MaterialRequest::where('number', 1)->sole()->id), 'boru alışı' => route('orders.show', $order->id), 'borunun qəbulu' => route('receipts.show', $receipt->id),
            'boru köçürməsi' => route('transfers.show', $moved->id), '25 dekabr hesabatı' => route('reports.show', $report->id), 'BTM-77 invoysu' => route('invoices.show', $invoice->id), 'Metal ödənişi' => route('payments.show', $payment->id),
            'yanacaqdoldurma xərci' => route('expenses.show', $expense->id), 'vanna otağı' => route('tasks.show', $task->id), 'hasar hazırlığı' => route('preparations.show', $preparation->id), 'köhnə hasar' => route('visits.show', $visit->id),
            'fasad cizgisi' => route('drawings.show', $drawing->id), 'kərpic qrafiki' => route('schedule.show', $work->id), 'körpü tenderi' => $tender->url(), 'körpünün təklifi' => route('offers.show', $offer->id),
            'stadionun müqaviləsi' => route('contracts.show', $signed->id), 'tribuna' => route('changes.show', $change->id), 'kərpicin təsdiqi' => route('approvals.show', $question->id), 'Vaqif usta' => route('performers.show', $deal->performer_id),
            'ekskavator haradadır' => route('machines.show', $machine->machine_id), 'təchizatçı Metal' => route('suppliers.show', $this->supplier->id), 'boru qalığı' => route('stock.item', [$this->project->id, $pipe->ref()]),
            'Məktəbin smetası' => route('estimates.show', $pipe->estimate_id), 'Məktəbin anbarı' => route('stock', $this->project->id), 'kassada nə qədər pul var' => route('cash'), 'sifarişçi MMC' => route('customers.edit', $this->project->customer_id),
        ];
        $wrong = [];
        foreach ($things as $text => $url) {
            foreach (self::PEOPLE as $who) {
                [$isFound, $opens] = [in_array($url, $this->leads($this->find($text, $who)), true), $this->switchTo($who)->get($url)->isOk()];
                if ($isFound !== $opens) {
                    $wrong[] = "{$who}, {$text}: ".($opens ? 'opens and is not found' : 'is found and does not open');
                }
            }
        }
        $this->assertSame([], $wrong);
    }

    public function test_every_section_is_found_by_its_name_by_those_for_whom_it_opens(): void
    {
        $this->line('1', '100');
        $offered = [];
        foreach (self::PEOPLE as $who) {
            foreach (self::SECTIONS as $text) {
                foreach ($this->leads($this->find($text, $who)) as $url) {
                    $offered[$url][$who] = true;
                }
            }
        }
        $this->assertGreaterThan(35, count($offered));
        $wrong = [];
        foreach ($offered as $url => $whom) {
            // Whoever gives the accounts is shown those, and not the team on the page of a project.
            foreach (array_diff(self::PEOPLE, $url === route('projects.show', $this->project->id) ? ['director'] : []) as $who) {
                $answer = $this->switchTo($who)->get($url);
                // The summary leads on to the first report that is open to the person.
                $opens = $answer->isOk() || $answer->isRedirect();
                if (isset($whom[$who]) !== $opens) {
                    $wrong[] = "{$who}, {$url}: ".($opens ? 'opens and is not offered' : 'is offered and does not open');
                }
            }
        }
        $this->assertSame([], $wrong);
    }

    public function test_endings_and_a_wrong_letter_do_not_matter_and_the_page_says_what_it_has_looked_for(): void
    {
        $cement = $this->line('103', '1200', more: ['name' => 'Sement', 'kind' => 'material', 'unit' => 'kisə']);
        $this->bring($cement, '100', '7');
        $stock = route('stock.item', [$this->project->id, $cement->ref()]);
        foreach (['sementin qalığı', 'Anbarda nə qədər sement qalıb?', 'sementdən nə qədər qalır'] as $text) {
            $this->find($text, 'storekeeper')->assertRedirect($stock);
        }
        // What was said stays in the field of the page that has opened, where a word that was heard wrong is corrected.
        $this->get($stock)->assertSee('name="q" value="sementdən nə qədər qalır"', false);
        $this->get($stock)->assertSee('name="q" value=""', false);
        $this->assertContains($stock, $this->leads($this->find('sment qalığı')->assertSee('“sment” tapılmadı, “Sement” üzrə axtarıldı.')));
        $this->find('zibil qabı')->assertSee('heç nə tapılmadı. Sözü qısaldın')->assertDontSee('axtarıldı.');
        // A code is exact: the nearest one is another thing.
        $this->assertSame([], $this->leads($this->find('B01-104')->assertSee('heç nə tapılmadı')));
    }

    public function test_nothing_of_another_project_is_found_or_guessed(): void
    {
        $second = $this->makeProject('Xəstəxana');
        $this->line('1', '10', more: ['name' => 'Laminat'], project: $second);
        $this->find('laminatt')->assertSee('“Laminat” üzrə axtarıldı.');
        foreach (['laminat', 'laminatt', 'laminatın qalığı', 'xəstəxananın smetası', 'xestexna', 'L-002', 'L-002 qrafiki'] as $text) {
            foreach (['manager', 'foreman', 'buyer', 'storekeeper'] as $who) {
                $answer = $this->find($text, $who)->assertOk()->assertDontSee('üzrə axtarıldı.')->assertDontSee('L-002 Xəstəxana')->assertDontSee('B01-001');
                $this->assertStringNotContainsString("/layihe/{$second->id}", implode(' ', $this->leads($answer)), "{$who}, {$text}");
            }
        }
    }

    public function test_a_day_opens_what_was_written_on_it(): void
    {
        $report = $this->reported([[$this->line('1', '100'), '10']], daysAgo: 1);
        foreach (['dünənki hesabat', 'hesabat 27.12.2026', '27 dekabr hesabatı', 'dekabrın 27-nin hesabatı', 'Məktəbin dünənki hesabatı'] as $text) {
            $this->assertSame([route('reports.show', $report->id)], $this->leads($this->find($text, 'foreman')), $text);
        }
        // Nothing was written the day before: the page says so and offers the section.
        $answer = $this->find('srağagünkü hesabat', 'foreman')->assertSee('Bu tarix üzrə heç nə yoxdur.');
        $this->assertSame([route('reports', $this->project->id)], $this->leads($answer));
        $this->find('bu gün kim işə gəlib', 'foreman')->assertRedirect(route('attendance', [$this->project->id, 'gun' => '2026-12-28']));
        // "2.12" is not in "22.12", and the day before that is not there either.
        $this->find('7.12.2026 hesabatı', 'foreman')->assertSee('Bu tarix üzrə heç nə yoxdur.');
        $this->find('27.12 hesabatı', 'foreman')->assertRedirect(route('reports.show', $report->id));
    }

    /** That there is nothing on a day is said only of what has a day of its own. */
    public function test_nobody_is_told_that_there_is_nothing_on_a_day_that_was_not_looked_for(): void
    {
        $request = $this->ask($this->line('1', '100'), '5')->request;
        $this->offer($signed = $this->tender(['name' => 'Stadion']));
        $this->contract($signed);
        $change = $this->changeAsked(['what' => 'Həyətdə hasar'], 'manager', $signed->refresh());
        $this->find('bu gün yazılan sifariş', 'foreman')->assertRedirect(route('requests.show', $request->id));
        $this->find('bugünkü dəyişiklik', 'manager')->assertRedirect(route('changes.show', $change->id));
        foreach (['dünənki sifariş', 'dünənki dəyişiklik'] as $text) {
            $this->find($text, 'manager')->assertSee('Bu tarix üzrə heç nə yoxdur.');
        }
        // These pages show what there is, whatever the day; the salaries have their own page for each month.
        foreach (['dünən kassada nə var' => route('cash'), 'dekabr borcları' => route('summary.statement'), 'Məktəbin dekabr ayı üzrə nəticəsi' => route('projects.result', $this->project->id), 'Məktəbin noyabr maaşları' => route('salaries', [$this->project->id, 'ay' => '2026-11'])] as $text => $url) {
            $this->find($text)->assertRedirect($url);
        }
        // Whoever may not see the reports is told so, and not what else there is of that day.
        $this->find('bugünkü hesabat', 'finance')->assertSee('Bu bölmə sizə açıq deyil.')->assertDontSee('Dəyişiklik №');
    }

    /** The assistant reads the balance out, so what was guessed has to be said, and no other number is offered. */
    public function test_the_assistant_tells_which_material_it_has_looked_for(): void
    {
        [$panel, $steel] = [$this->line('1', '100', more: ['name' => 'Panel']), $this->line('2', '100', more: ['name' => 'Armatur', 'spec' => 'Ø18'])];
        $this->receive($this->buy([[$this->decided($panel, '40'), '40', '10'], [$this->decided($steel, '40'), '40', '10']]), '30', '30');
        // With one project alone the store of that one is meant.
        $this->makeProject('Xəstəxana');
        $this->assertStringStartsWith("Bütün layihələr üzrə qalıq:\n- {$panel->code()} Panel", $this->asks('director', 'stock', ['material' => 'panel']));
        $this->assertStringStartsWith("“Panal” tapılmadı, “Panel” üzrə axtarıldı.\n\nBütün layihələr üzrə qalıq:\n- {$panel->code()} Panel", $this->asks('director', 'stock', ['material' => 'Panal']));
        $this->assertStringContainsString('“armatur 8” heç bir layihədə tapılmadı', $this->unclear('director', 'stock', ['material' => 'armatur 8']));
    }

    public function test_a_section_that_is_closed_to_the_person_is_called_so(): void
    {
        foreach (['kassada nə qədər pul var' => 'foreman', 'borc Metal' => 'foreman', 'maaşlar' => 'buyer', 'tenderlər' => 'finance', 'sifarişçinin borcu' => 'storekeeper'] as $text => $who) {
            $answer = $this->find($text, $who);
            $this->assertSame([], $this->leads($answer), $text);
            $this->assertStringContainsString("“{$text}” üzrə heç nə tapılmadı. Bu bölmə sizə açıq deyil.", $this->said($answer));
        }
        $this->find('kassada nə qədər pul var', 'finance')->assertRedirect(route('cash'));
    }

    public function test_of_many_kinds_a_few_rows_each_are_shown_and_one_of_them_in_full(): void
    {
        foreach (range(1, 7) as $number) {
            $this->line((string) (200 + $number), '1', more: ['name' => "Boru {$number}-lik"]);
        }
        $this->supplier->update(['name' => 'Boru Servis']);
        $this->task(more: ['title' => 'Borunu yoxla']);
        $this->spend('10', ['payee' => 'Boru daşıyan']);
        $all = route('search', ['q' => 'boru', 'bolme' => 'positions']);
        $this->find('boru')->assertSee('Boru Servis')->assertSee('B01-205 Boru')->assertDontSee('B01-206 Boru')->assertSee($all);
        $this->get($all)->assertSee('B01-207 Boru')->assertDontSee('Boru Servis')->assertSee('Bütün tapılanlar')->assertDontSee('Hamısını göstər');
        $this->get(route('search', ['q' => 'boru', 'bolme' => 'x']))->assertOk()->assertSee('Boru Servis')->assertSee('B01-205 Boru');
    }

    /** Whoever does not see sums cannot try them one by one either. */
    public function test_a_sum_finds_a_payment_only_for_those_who_see_sums_and_stands_nowhere(): void
    {
        $payment = route('payments.show', $this->paid($this->account(), '1234.56', more: ['advance_project_id' => $this->project->id])->id);
        foreach (self::PEOPLE as $who) {
            $user = $this->people[$who];
            $answer = $this->find('1234,56', $who)->assertOk()->assertDontSee("1\u{A0}234,56");
            $this->assertSame($user->seesMoney() && $user->seesCash(), in_array($payment, $this->leads($answer), true), $who);
        }
    }
}
