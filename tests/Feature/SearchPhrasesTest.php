<?php

namespace Tests\Feature;

use App\Models\MaterialRequest;
use App\Support\Search\Pages;
use App\Support\Search\Phrase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use ReflectionMethod;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** Step 27: people ask in their own words, and each finds all that the site shows him and nothing else. */
class SearchPhrasesTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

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
            '30 dekabr' => ['30.12.', '2025-12-30'], 'dekabr ödənişləri' => ['.12.', null], 'bu ayın xərcləri' => ['.12.2026', null], 'keçən ay' => ['.11.2026', null], '31 fevral' => ['31.02.', null],
        ] as $text => $day) {
            $phrase = new Phrase($text);
            $this->assertSame($day, [implode(' ', $phrase->rest), $phrase->day?->format('Y-m-d')], $text);
        }
    }

    /** A program that hears writes what it sounds like. What was really looked for is said, and nothing opens by itself. */
    public function test_what_was_heard_a_little_wrong_is_found_by_its_sound(): void
    {
        foreach (['grafiki' => 'qrafik', 'hizabat' => 'hesabat', 'tapsirik' => 'tapsiriq', 'galib' => 'qalib', 'gelip' => 'gelib', 'gaime' => 'qaime', 'borj' => 'borc', 'geder' => null, 'kala' => null, 'beton' => null, 'kamran' => null, 'gulab' => null] as $word => $meant) {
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
