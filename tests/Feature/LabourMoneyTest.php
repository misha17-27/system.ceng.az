<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Deal;
use App\Models\Project;
use App\Support\Control\Panel;
use App\Support\Labour\Deals;
use App\Support\Money\Debts;
use App\Support\Money\ProjectMoney;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\AsksAssistant;
use Tests\BuildsProject;
use Tests\TestCase;

/** What masters earn is a part of the money of the project: the same figure on every page, and closed to whoever may not know it. */
class LabourMoneyTest extends TestCase
{
    use AsksAssistant, BuildsProject, RefreshDatabase;

    private Account $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-28 10:00');
        $this->buildProject();
        $this->bank = $this->account();
    }

    private function give(Deal $deal, string $amount): void
    {
        $this->payPerformer($deal, $this->bank, $amount, isConfirmed: true);
    }

    /** The part "Maliyyə" on the page of the project, as this person reads it. */
    private function money(string $who = 'director', ?Project $project = null): string
    {
        $page = $this->switchTo($who)->get(route('projects.show', $project->id ?? $this->project->id))->assertOk()->getContent();

        return $this->said(explode('</section>', explode('<section id="maliyye"', $page, 2)[1], 2)[0]);
    }

    /** @return list<string> a figure of the panel and the values of the rows behind it, the same on both pages and together the same sum */
    private function figure(string $what, ?Project $project = null): array
    {
        $project ??= $this->project;
        $panel = new Panel($project);
        $link = '"'.e($panel->url($what)).'">';
        $figure = $this->said(explode('</a>', explode($link, $this->switchTo('director')->get(route('panel'))->assertOk()->getContent(), 2)[1], 2)[0]);
        if ($what === 'maya') {
            // What the cost is made of stands in "Bütün xərclər", and on paper all of it. The total says the same, together with the word that something is missing.
            preg_match_all('/data-l="Məbləğ, AZN"[^>]*>(.*?)<\/td>/s', $this->get(route('summary.print', ['xercler', 'layihe' => $project->id, 'dovr' => 'butun']))->assertOk()->getContent(), $rows);
            $this->assertSame($figure, $this->said(array_pop($rows[1]) ?? '0,00'));

            return [$figure, ...array_map(fn (string $cell) => $this->said(preg_replace('/<span class="hint">.*?<\/span>/s', '', $cell)), $rows[1])];
        }
        $page = $this->get($panel->url($what))->assertOk()->getContent();
        preg_match('/<dd>(.*?)<\/dd>/s', $page, $top);
        preg_match_all('/<b>(.*?)<\/b>/s', $page, $rows);
        $this->assertSame($figure, $this->said($top[1]));
        $this->assertSame((string) $panel->figure($what), (string) Debts::sum($panel->behind($what)->pluck('value')->filter()));

        return [$figure, ...array_map($this->said(...), $rows[1])];
    }

    /** 1 200 to a supplier, 100 to a master and 50 for an expense are 1 350, wherever somebody looks. */
    public function test_one_debt_everywhere(): void
    {
        $invoice = $this->invoice([[$this->line('1', '100'), '100', '12']], ['number' => 'A-7']);
        $deal = $this->deal('Elşən', 'fixed', '300');
        $this->accrue($deal, who: 'director');
        $this->give($deal, '200');
        $expense = $this->spend('50');
        $this->assertStringContainsString('Ödənilib Borc Təchizatçılar 0,00 1 200,00 Ustalar və texnika 200,00 100,00 Əlavə xərclər 0,00 50,00 Cəmi 200,00 1 350,00', $this->money());
        $this->assertSame(['1 350,00', '1 200,00', '100,00', '50,00'], $this->figure('borc'));
        $this->switchTo('director')->get(route('panel.show', [$this->project->id, 'borc']))
            ->assertSeeInOrder([route('invoices.show', $invoice->id), 'A-7', route('performers.show', $deal->performer_id), 'Elşən', route('expenses.show', $expense->id), $expense->title()]);
        // The same figure under the same name, and the debt to suppliers is a part of it, not a second one.
        $this->get(route('panel'))->assertSee('data-l="Borc"', false)->assertDontSee('Təchizatçılara borc');
        $this->assertSame(['200,00', '200,00'], $this->figure('odenilib'));
        $this->get(route('panel.show', [$this->project->id, 'odenilib']))->assertSeeInOrder([', Elşən', '28.12.2026, Qismən']);
        $this->assertSame(['350,00', '50,00', '300,00'], $this->figure('maya'));
        $this->get(route('summary.costs', ['layihe' => $this->project->id, 'dovr' => 'butun', 'nov' => 'is']))->assertOk()->assertSeeInOrder([route('expenses.show', $expense->id), '50,00', route('deals.show', $deal->id), 'Elşən', '300,00']);
    }

    /** 180 m² at 8 are 1 440. Paid 400 and 600: 440 are owed, and a payment changes no cost. A payment that came back is no payment. */
    public function test_a_payment_changes_the_debt_and_not_the_cost(): void
    {
        $line = $this->line('1', '500', more: ['name' => 'Suvaq']);
        $deal = $this->deal('Elşən', 'volume', '8', $line, ['quantity' => '500']);
        $this->accepted($line, '180', [$deal->id => '180']);
        $this->assertSame([['1 440,00', '1 440,00'], ['1 440,00', '1 440,00'], ['0,00']], [$this->figure('maya'), $this->figure('borc'), $this->figure('odenilib')]);
        $first = $this->payPerformer($deal, $this->bank, '400');
        $this->give($deal, '600');
        $this->assertSame([['1 440,00', '1 440,00'], ['440,00', '440,00'], ['1 000,00', '600,00', '400,00']], [$this->figure('maya'), $this->figure('borc'), $this->figure('odenilib')]);
        $this->assertStringContainsString('Faktiki maya dəyəri 1 440,00 AZN', $money = $this->money());
        $this->assertStringContainsString('Ustalar və texnika 1 000,00 440,00', $money);
        $this->reverse($first)->assertSessionHasNoErrors();
        $this->assertSame([['1 440,00', '1 440,00'], ['840,00', '840,00'], ['600,00', '600,00']], [$this->figure('maya'), $this->figure('borc'), $this->figure('odenilib')]);
    }

    /** 300 earned and 500 paid: he owes 200. That pays neither the 70 of somebody else nor his own 900 in another project. */
    public function test_an_advance_is_shown_beside_the_debt(): void
    {
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach(array_column($this->people, 'id'));
        $here = $this->deal('Rauf', 'fixed', '300');
        $there = $this->deal($here->performer, 'fixed', '900', project: $bridge);
        $other = $this->deal('Vaqif', 'fixed', '70');
        foreach ([$here, $there, $other] as $deal) {
            $this->accrue($deal, who: 'director');
        }
        $this->give($here, '500');
        $this->assertStringContainsString('Ödənilib Borc Avans Təchizatçılar 0,00 0,00 0,00 Ustalar və texnika 500,00 70,00 200,00 Əlavə xərclər 0,00 0,00 0,00 Cəmi 500,00 70,00 200,00', $this->money());
        $this->assertStringContainsString('Ödənilib Borc Təchizatçılar 0,00 0,00 Ustalar və texnika 0,00 900,00 Əlavə xərclər 0,00 0,00 Cəmi 0,00 900,00', $this->money(project: $bridge));
        $this->assertSame([['70,00', '70,00'], ['900,00', '900,00']], [$this->figure('borc'), $this->figure('borc', $bridge)]);
    }

    /** 100 bought at 12 and 60 of them used are 720. The work at 5 is 300 more, and 200 of it are paid. */
    public function test_material_and_work_together(): void
    {
        $line = $this->line('1', '100');
        $this->receive($this->ordered($line, '100', '12'), '100');
        $this->invoice([[$line, '100', '12']]);
        $this->move($line, 'ver', '60')->assertSessionHasNoErrors();
        $deal = $this->deal('Elşən', 'volume', '5', $line);
        $this->approve($this->reported([[$line, '60']], [[$line, '60']]))->assertSessionHasNoErrors();
        $this->assertStringContainsString('Alınıb, invoyslar üzrə 1 200,00 AZN Faktiki maya dəyəri 720,00 AZN natamam Gözlənilən nəticə 500,00 AZN Qalan materialın dəyəri 480,00 AZN', $this->money());
        $this->assertSame(['720,00 natamam', '720,00'], $this->figure('maya'));
        $this->accrue($deal, '60');
        $this->give($deal, '200');
        $money = $this->money();
        // 2 200 less the cost, less what lies there and less 40 at 5 that are still to be done. It was the same before the pay was counted: his work was expected already.
        $this->assertStringContainsString('Faktiki maya dəyəri 1 020,00 AZN Gözlənilən nəticə 500,00 AZN Qalan materialın dəyəri 480,00 AZN', $money);
        $this->assertStringContainsString('Təchizatçılar 0,00 1 200,00 Ustalar və texnika 200,00 100,00 Əlavə xərclər 0,00 0,00 Cəmi 200,00 1 300,00', $money);
        $this->assertSame([['1 020,00', '720,00', '300,00'], ['1 300,00', '1 200,00', '100,00']], [$this->figure('maya'), $this->figure('borc')]);
    }

    /** Ten were brought by the customer, and their installation at 4 is all that this work costs. */
    public function test_goods_of_the_customer_cost_nothing(): void
    {
        $line = $this->line('1', '10');
        $this->bring($line, '10', source: 'customer');
        $this->move($line, 'ver', '10', ['owner' => 'customer'])->assertSessionHasNoErrors();
        $deal = $this->deal('Elşən', 'volume', '4', $line);
        $this->approve($this->reported([[$line, '10']], [[$line, '10', 'customer']]))->assertSessionHasNoErrors();
        $this->accrue($deal, '10');
        $this->assertStringContainsString('Faktiki maya dəyəri 40,00 AZN', $this->money());
        $this->assertSame(['40,00', '40,00'], $this->figure('maya'));
    }

    /** The supplier has installed for 300, and a master has earned 300 for the same line. Both are counted until somebody says that it is one work, and the page says so. */
    public function test_what_may_be_counted_twice_is_said(): void
    {
        $line = $this->line('14', '100');
        $invoice = $this->invoice([[$line, '100', '9']], ['number' => 'A-7']);
        $this->divide($row = $invoice->lines()->sole(), '300', '100');
        $this->assertStringNotContainsString('Təkrar', $this->money());
        $deal = $this->deal('Elşən', 'volume', '3', $line);
        $this->accepted($line, '100', [$deal->id => '100']);
        $this->assertStringContainsString('Faktiki maya dəyəri 600,00 AZN Təkrar ola bilər: 300,00 AZN', $this->money());
        $this->assertSame(['600,00', '300,00', '300,00'], $this->figure('maya'));
        $this->get(route('summary.costs', ['layihe' => $this->project->id, 'dovr' => 'butun']))->assertSee('Təkrar ola bilər: 300,00');
        $this->assertStringContainsString('İnvoys № A-7 Montaj (invoysla) 28.12.2026 Metal MMC B01-014 Dam örtüyü 300,00', $this->said($this->get(route('summary.print', ['xercler', 'layihe' => $this->project->id, 'dovr' => 'butun']))->assertOk()));
        // The question is where the word leads.
        $this->switchTo('director')->get(route('projects.show', $this->project->id))->assertSee('href="'.route('deals', $this->project->id).'#ne-etmeli">Təkrar ola bilər', false);
        $this->sameWork($deal, $row, 'same');
        $this->assertStringNotContainsString('Təkrar', $money = $this->money());
        $this->assertStringContainsString('Faktiki maya dəyəri 300,00 AZN', $money);
        // All of his work is in the invoice, so nothing is owed to him, and there is nothing of his to show.
        $this->assertSame([['300,00', '300,00'], ['900,00', '900,00']], [$this->figure('maya'), $this->figure('borc')]);
        // The invoice is cancelled: his work is his again.
        $this->switchTo('finance')->post(route('invoices.cancel', $invoice->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertSame([['300,00', '300,00'], ['300,00', '300,00']], [$this->figure('maya'), $this->figure('borc')]);
    }

    /** Only the manager and the director can answer, and in a closed project nobody. All the others read what it means, and are sent nowhere. */
    public function test_whoever_cannot_answer_is_not_asked(): void
    {
        $line = $this->line('14', '100');
        $this->divide($this->invoice([[$line, '100', '9']])->lines()->sole(), '300', '100');
        $this->accepted($line, '100', [$this->deal('Elşən', 'volume', '3', $line)->id => '100']);
        $this->people['finance']->forceFill(['can_view_costs' => true])->save();
        $means = 'Təkrar ola bilər: təchizatçının invoysundakı montaj ilə ustanın gördüyü iş eyni ola bilər.';
        $link = '#ne-etmeli">Təkrar ola bilər';
        $finance = $this->money('finance');
        $this->assertStringContainsString('Təkrar ola bilər: 300,00 AZN', $finance);
        $this->assertStringContainsString($means, $finance);
        $this->get(route('projects.show', $this->project->id))->assertDontSee($link, false);
        $this->assertStringNotContainsString($means, $this->money());
        $this->get(route('projects.show', $this->project->id))->assertSee($link, false);
        $costs = fn (string $who = 'director') => $this->said($this->switchTo($who)->get(route('summary.costs', ['layihe' => $this->project->id, 'dovr' => 'butun']))->assertOk());
        $this->assertStringContainsString('iş eyni ola bilər. Layihənin “Ustalar və texnika” səhifəsində “Eyni işdir?” sualına cavab verin', $costs());
        $this->assertStringNotContainsString('cavab verin', $costs('finance'));
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertStringContainsString($means, $this->money());
        $this->get(route('projects.show', $this->project->id))->assertDontSee($link, false);
        $this->assertStringContainsString('Təkrar ola bilər: 300,00 AZN. Təchizatçının invoysundakı montaj ilə ustanın gördüyü iş eyni ola bilər.', $costs());
        $this->assertStringNotContainsString('cavab verin', $costs());
    }

    /** 500 earned, and 300 of it are in the invoice: 200 are his. */
    public function test_of_the_same_work_only_the_rest_is_his(): void
    {
        $line = $this->line('14', '100');
        $this->divide($row = $this->invoice([[$line, '100', '9']])->lines()->sole(), '300', '100');
        $deal = $this->deal('Elşən', 'volume', '5', $line);
        $this->accepted($line, '100', [$deal->id => '100']);
        $this->sameWork($deal, $row, 'same');
        $this->assertSame([['500,00', '300,00', '200,00'], ['1 100,00', '900,00', '200,00']], [$this->figure('maya'), $this->figure('borc')]);
        $this->assertStringContainsString('200,00 invoysdadır: 300,00', $this->said($this->get(route('summary.print', ['xercler', 'layihe' => $this->project->id, 'dovr' => 'butun']))->assertOk()));
    }

    /** Nobody knows how much of the 900 is the installation, so what the master has earned is counted nowhere yet. */
    public function test_a_package_that_nobody_has_divided(): void
    {
        $line = $this->line('14', '100');
        $this->divide($row = $this->invoice([[$line, '100', '9']])->lines()->sole(), null);
        $this->assertSame(['0,00', 'məlum deyil'], $this->figure('maya'));
        $deal = $this->deal('Elşən', 'volume', '3', $line);
        $this->accepted($line, '100', [$deal->id => '100']);
        $this->assertSame([['0,00 natamam', 'məlum deyil'], ['900,00', '900,00']], [$this->figure('maya'), $this->figure('borc')]);
        $this->divide($row, '300', '100');
        $this->assertSame([['600,00', '300,00', '300,00'], ['1 200,00', '900,00', '300,00']], [$this->figure('maya'), $this->figure('borc')]);
    }

    /** Somebody was written at the gate, and nobody has said yet what he is paid. That is not zero, and zero is a price, too. */
    public function test_somebody_from_the_gate(): void
    {
        [$gate, $free] = [$this->arrived('Tural'), $this->arrived('Kamran')];
        $this->assertStringContainsString('Faktiki maya dəyəri 0,00 AZN natamam', $this->money());
        $this->assertSame(['0,00 natamam'], $this->figure('maya'));
        $this->travelTo('2026-12-29 10:00');
        $this->switchTo('director');
        foreach ([[$gate, '35'], [$free, '0']] as [$deal, $price]) {
            app(Deals::class)->update($deal, $this->people['director'], ['kind' => 'day', 'starts_on' => '2026-12-28', 'responsible_id' => null, 'price' => $price], fn () => null);
        }
        $this->assertStringContainsString('Faktiki maya dəyəri 0,00 AZN Gözlənilən', $this->money());
        $this->travelTo('2027-01-04 10:00');
        $this->assertSame(['0,00 natamam'], $this->figure('maya'));
        $this->confirmSalaries('2026-12-01');
        $this->assertSame([['35,00', '35,00'], ['35,00', '35,00']], [$this->figure('maya'), $this->figure('borc')]);
    }

    /** Whoever buys sees what suppliers and expenses cost. What masters earn, were paid and are owed he does not, and no total tells him. The cost of the whole project is for everybody who sees costs, without a name in it. */
    public function test_what_masters_earn_is_closed_to_the_buyer(): void
    {
        $line = $this->line('1', '100');
        $this->receive($this->ordered($line, '100', '12'), '100');
        $this->invoice([[$line, '100', '12']]);
        $this->useOnSite($line, '60');
        $this->spend('50');
        $this->people['wise'] = $this->person('wise', [Role::Buyer], costs: true);
        $this->project->members()->attach($this->people['wise']);
        $total = 'Təchizatçılar 0,00 1 200,00 Əlavə xərclər 0,00 50,00 Cəmi 0,00 1 250,00';
        // As long as there is nobody of the kind, there is nothing to hide.
        foreach (['buyer', 'wise'] as $who) {
            $this->assertStringContainsString($total, $money = $this->money($who));
            $this->assertStringNotContainsString('bağlıdır', $money);
        }
        $this->assertStringContainsString('Faktiki maya dəyəri 770,00 AZN', $money);
        $deal = $this->deal('Elşən', 'fixed', '777');
        $this->accrue($deal, who: 'director');
        $this->give($deal, '111');
        foreach (['buyer', 'wise'] as $who) {
            $money = $this->money($who);
            $this->assertStringContainsString('Təchizatçılar 0,00 1 200,00 Əlavə xərclər 0,00 50,00', $money);
            $this->assertStringContainsString('Bəzi məbləğlər sizə bağlıdır', $money);
            $page = $this->get(route('projects.show', $this->project->id))->getContent();
            // 777 earned, 111 paid, 666 owed, and every total that has one of them in it.
            foreach (['Ustalar', 'Cəmi', 'Pul axını', '777,00', '111,00', '666,00', azn('1916'), ...$who === 'buyer' ? ['maya dəyəri', azn('1547')] : []] as $secret) {
                $this->assertStringNotContainsString($secret, explode('</section>', explode('<section id="maliyye"', $page, 2)[1], 2)[0], "{$who}: {$secret}");
            }
        }
        $this->assertStringContainsString('Faktiki maya dəyəri 1 547,00 AZN', $money);
        $this->assertStringContainsString('Ustalar və texnika 111,00 666,00', $this->money('finance'));
        $this->assertStringNotContainsString('Faktiki maya dəyəri', $this->money('finance'));
        // The assistant says the same to each of them.
        $this->allow('buyer', 'wise', 'finance', 'director');
        $bought = 'Maliyyə: invoyslar üzrə mal alınıb 1 200,00 AZN, biz ödəmişik ';
        foreach (['buyer', 'wise'] as $who) {
            $answer = $this->asks($who, 'project');
            $this->assertSame($who === 'wise', str_contains($answer, 'maya dəyəri'));
            $this->assertStringContainsString("{$bought}0,00 AZN, təchizatçılara borc 1 200,00 AZN, ödənilməmiş əlavə xərclər 50,00 AZN, bəzi məbləğlər sizə bağlıdır\n", $answer);
            $this->assertStringNotContainsString('ustalar və texnika üzrə borc', $answer);
        }
        $this->assertStringContainsString('Faktiki: maya dəyəri 1 547,00 AZN, qalan materialın dəyəri 480,00 AZN', $answer);
        foreach (['finance', 'director'] as $who) {
            $this->assertStringContainsString("{$bought}111,00 AZN, təchizatçılara borc 1 200,00 AZN, ustalar və texnika üzrə borc 666,00 AZN, ödənilməmiş əlavə xərclər 50,00 AZN\n", $answer = $this->asks($who, 'project'));
        }
        $this->assertStringContainsString('Faktiki: maya dəyəri 1 547,00 AZN, qalan', $answer);
    }

    /** In a closed project a debt is still paid, and its figures stay what they were. */
    public function test_a_closed_project(): void
    {
        $deal = $this->deal('Elşən', 'fixed', '300');
        $this->accrue($deal, who: 'director');
        $this->closeProject()->assertSessionHasNoErrors();
        $this->give($deal, '100');
        $money = new ProjectMoney($this->project->refresh());
        $this->assertSame(['300.00', '100.00', '200.00'], [(string) $money->cost(), (string) $money->paid, (string) $money->debt]);
        $this->assertStringContainsString('Ustalar və texnika 100,00 200,00', $this->money());
        $this->switchTo('director')->get(route('panel', ['hal' => 'bagli']))->assertSee('200,00');
    }
}
