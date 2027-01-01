<?php

namespace Tests\Feature;

use App\Models\Accrual;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\LogEntry;
use App\Models\MoneyOperation;
use App\Models\Performer;
use App\Support\Money\Money;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\AsksAssistant;
use Tests\BuildsProject;
use Tests\TestCase;

/** Who sees the people who work on the site, who writes about them, and who finds out what they earn. */
class LabourRightsTest extends TestCase
{
    use AsksAssistant, BuildsProject, RefreshDatabase;

    private const ROLES = ['director', 'admin', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance', 'customer'];

    private const SEES = ['director', 'manager', 'estimator', 'foreman', 'finance'];

    private const MARKS = ['director', 'manager', 'foreman'];

    private const LEADS = ['director', 'manager'];

    private const PRICES = ['director', 'finance'];

    private Deal $deal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-31 18:00');
        $this->buildProject();
        $this->deal = $this->deal('Elşən', 'volume', '8.37', $this->line('1', '500', more: ['name' => 'Suvaq', 'kind' => 'work']), ['quantity' => '500', 'starts_on' => '2026-12-01']);
    }

    /** 100 m² wait to be accrued for Elşən, a whole sum is accrued, and the foreman has marked a stage. @return array{Accrual, Accrual} the last two */
    private function finished(): array
    {
        $this->accepted($this->deal->line, '100', daysAgo: 3);
        $gate = $this->deal('Rauf', 'fixed', '435.07', more: ['title' => 'Darvaza', 'starts_on' => '2026-12-01']);
        $fence = $this->deal('Beton Servis', 'fixed', '900', more: ['performer_kind' => 'company', 'title' => 'Hasar', 'starts_on' => '2026-12-01', 'lines' => [['name' => 'Dirəklər', 'amount' => '217.53'], ['name' => 'Qapı', 'amount' => '682.47']]]);
        $this->switchTo('foreman')->post(route('deals.stage', [$fence->id, $fence->stages[0]->id]), ['form_key' => $this->key()])->assertSessionHas('success');

        return [$this->accrue($gate, who: 'director'), Accrual::where('deal_id', $fence->id)->sole()];
    }

    public function test_pages_open_only_for_the_roles_in_the_table(): void
    {
        [$id, $deal, $who] = [$this->project->id, $this->deal->id, $this->deal->performer_id];
        [$whole, $marked] = $this->finished();
        $pages = [
            [route('accruals.show', $whole->id), self::SEES], [route('accruals.show', $marked->id), self::SEES], [route('accruals.create', $deal), self::LEADS], [route('deals.settle', $deal), self::LEADS], [route('accruals.divide', $whole->id), self::PRICES], [route('accruals.divide', [$whole->id, 'sec' => 'is']), self::PRICES],
            [route('performers'), self::SEES], [route('performers.show', $who), self::SEES], [route('deals', $id), self::SEES], [route('deals.show', $deal), self::SEES], [route('performers.edit', $who), self::MARKS],
            [route('deals.create', $id), self::LEADS], [route('deals.create', [$id, 'nov' => 'gunluk']), self::LEADS], [route('deals.create', [$id, 'kimi' => $deal]), self::LEADS], [route('deals.line', $id), self::LEADS], [route('deals.edit', $deal), self::LEADS],
            // Who came, days off, salaries
            [route('attendance', $id), self::SEES], [route('attendance', [$id, 'gun' => '2026-12-30']), self::SEES], [route('days-off'), self::LEADS],
            [route('salaries', $id), self::SEES], [route('salaries', [$id, 'ay' => '2026-12']), self::SEES],
            // Payments and expenses
            [route('payments.create'), self::PRICES], [route('payments.create', ['usta' => $who, 'layihe' => $id]), self::PRICES], [route('payments.create', ['siyahi' => 1]), self::PRICES], [route('payments.list', $id), self::PRICES], [route('expenses.create', ['layihe' => $id]), self::PRICES],
        ];
        foreach (self::ROLES as $role) {
            $this->switchTo($role);
            foreach ($pages as [$url, $allowed]) {
                $this->assertSame(in_array($role, $allowed, true) ? 200 : 403, $this->get($url)->getStatusCode(), "{$url} for {$role}");
            }
            // The link stands exactly where the page opens.
            if ($role !== 'admin' && $role !== 'customer') {
                $this->assertSame(in_array($role, self::SEES, true), str_contains($this->get(route('projects.show', $id))->assertOk()->getContent(), 'href="'.route('deals', $id).'"'), $role);
            }
        }
        foreach (['director', 'manager', 'finance'] as $role) {
            $this->switchTo($role)->get(route('payments'))->assertSee('Ustalar və podratçılar');
        }
        $this->switchTo('buyer')->get(route('payments'))->assertDontSee('Ustalar və podratçılar');
    }

    public function test_actions_are_open_only_to_the_roles_in_the_table(): void
    {
        [$id, $deal, $who] = [$this->project->id, $this->deal->id, $this->deal->performer_id];
        [$whole, $marked] = $this->finished();
        $actions = [
            ['put', route('performers.edit', $who), self::MARKS], ['post', route('deals.leave', $deal), self::MARKS], ['post', route('deals.create', $id), self::LEADS], ['put', route('deals.edit', $deal), self::LEADS], ['post', route('deals.price', $deal), self::PRICES],
            ['delete', route('deals.drop', [$id, 999999999]), self::LEADS], ['delete', route('performers.drop', 999999999), self::MARKS],
            // Who came, days off, salaries
            ['post', route('attendance', [$id, 'gun' => '2026-12-30']), self::MARKS], ['post', route('days-off'), self::LEADS], ['delete', route('days-off.drop', 999999999), self::LEADS],
            ['post', route('salaries', [$id, 'ay' => '2026-12']), self::LEADS],
            // Payments and expenses
            ['post', route('payments.create'), self::PRICES], ['post', route('payments.list', $id), self::PRICES], ['post', route('expenses.create'), self::PRICES], ['put', route('expenses.covers'), ['director']], ['post', route('expenses.category'), ['director']],
            ['post', route('accruals.create', $deal), self::LEADS], ['post', route('deals.settle', $deal), self::LEADS], ['post', route('deals.stage', [$deal, 999999999]), self::MARKS], ['post', route('accruals.confirm', $marked->id), self::LEADS], ['post', route('accruals.refuse', $marked->id), self::LEADS], ['post', route('accruals.cancel', $marked->id), self::LEADS], ['post', route('accruals.divide', $whole->id), self::PRICES],
            // The one who has written it.
            ['post', route('accruals.withdraw', $whole->id), ['director']],
        ];
        foreach (self::ROLES as $role) {
            $this->switchTo($role);
            foreach ($actions as [$method, $url, $allowed]) {
                $this->assertSame(! in_array($role, $allowed, true), $this->{$method}($url)->getStatusCode() === 403, "{$method} {$url} for {$role}");
            }
        }
        $this->assertSame([3, 3, null, 'confirmed', 'waiting', 2], [Performer::count(), Deal::count(), $this->deal->refresh()->ends_on, $whole->refresh()->status, $marked->refresh()->status, Accrual::count()]);
        // A manager writes prices as soon as he may see them.
        $this->people['manager']->forceFill(['can_view_costs' => true])->save();
        $this->price($this->deal, '9', '2026-12-31', who: 'manager')->assertSessionHasNoErrors()->assertSessionHas('success');
        // A foreman who sees prices sees them here as well, and still writes none.
        $this->people['foreman']->forceFill(['can_view_costs' => true])->save();
        $this->switchTo('foreman')->get(route('deals.show', $this->deal->id))->assertSee('id="qiymet"', false)->assertDontSee('name="price"', false);
        $this->post(route('deals.price', $this->deal->id), ['price' => '10'])->assertForbidden();
    }

    /** A machine is seen by those who see the masters. The foreman writes when it comes and when it leaves, the manager how it is paid, and what it costs is written by those who see prices. */
    public function test_who_sees_a_machine_and_who_writes_about_it(): void
    {
        $id = $this->project->id;
        $stay = $this->came(more: ['came_on' => '2026-12-28']);
        $this->price($stay, '73', '2026-12-28')->assertSessionHasNoErrors();
        $this->worked([$stay->id => '6'], 1);
        $pay = Accrual::where('deal_id', $stay->id)->sole();
        $draft = $this->report();
        [$card, $hours] = [$stay->machine_id, route('reports.machines', $draft->id)];
        $pages = [
            [route('machines'), self::SEES], [route('machines.show', $card), self::SEES], [route('machines.edit', $card), self::MARKS], [route('deals.machine', $id), self::MARKS], [route('deals.machine', [$id, 'q' => 'kran']), self::MARKS],
            [route('deals.show', $stay->id), self::SEES], [route('deals.edit', $stay->id), self::LEADS], [route('accruals.create', $stay->id), self::LEADS], [route('accruals.show', $pay->id), self::SEES],
        ];
        $actions = [
            ['post', route('deals.machine', $id), self::MARKS], ['put', route('machines.edit', $card), self::MARKS], ['delete', route('machines.drop', 999999999), self::MARKS], ['post', route('deals.leave', $stay->id), self::MARKS],
            ['put', route('deals.edit', $stay->id), self::LEADS], ['delete', route('deals.drop', [$id, 999999999]), self::LEADS], ['post', route('accruals.create', $stay->id), self::LEADS], ['post', route('deals.price', $stay->id), self::PRICES],
        ];
        foreach (self::ROLES as $role) {
            $this->switchTo($role);
            foreach ($pages as [$url, $allowed]) {
                $answer = $this->get($url);
                $this->assertSame(in_array($role, $allowed, true) ? 200 : 403, $answer->getStatusCode(), "{$url} for {$role}");
                $this->assertSame(in_array($role, self::PRICES, true) && in_array($url, [route('deals.show', $stay->id), route('accruals.show', $pay->id), route('accruals.create', $stay->id)], true) && $answer->isOk(), str_contains((string) $answer->getContent(), '73,00'), "{$url} for {$role}");
            }
            foreach ($actions as [$method, $url, $allowed]) {
                $this->assertSame(! in_array($role, $allowed, true), $this->{$method}($url)->getStatusCode() === 403, "{$method} {$url} for {$role}");
            }
            // How long it has worked is written by whoever writes the report, and by nobody else.
            foreach (['get', 'post'] as $method) {
                $this->assertSame(match (true) { $role === 'foreman' => $method === 'get' ? 200 : 302, in_array($role, self::MARKS, true) => 404, default => 403 }, $this->{$method}($hours)->getStatusCode(), "{$method} {$hours} for {$role}");
            }
        }
        $this->assertSame([2, 1, null], [Deal::count(), Accrual::count(), $stay->refresh()->ends_on]);

        // Whoever is not in the project does not find it, whatever else he may do.
        $this->switchTo($this->person('stranger', array_filter(Role::cases(), fn (Role $role) => $role !== Role::Director), costs: true));
        foreach ([...array_slice($pages, 3), ...array_slice($actions, 3)] as $one) {
            [$method, $url] = count($one) === 2 ? ['get', $one[0]] : $one;
            $this->assertSame(404, $this->{$method}($url)->getStatusCode(), "{$method} {$url}");
        }
        $this->post(route('deals.machine', $id))->assertNotFound();
        // In a closed project everything is read and nothing is written.
        $this->switchTo('foreman')->delete(route('reports.drop', [$id, $draft->id]))->assertSessionHasNoErrors();
        $this->closeProject()->assertSessionHasNoErrors();
        $this->switchTo('director')->get(route('deals.show', $stay->id))->assertOk()->assertDontSee(['Düzəliş et', 'Getdi<', 'Qiyməti dəyiş', 'Yaddan çıxan vaxtı yaz', 'Səhvən yazılıb?'], false);
        foreach ([['get', route('deals.machine', $id)], ['post', route('deals.machine', $id)], ['get', route('deals.edit', $stay->id)], ['put', route('deals.edit', $stay->id)], ['post', route('deals.leave', $stay->id)], ['get', route('accruals.create', $stay->id)], ['post', route('accruals.create', $stay->id)], ['post', route('deals.price', $stay->id)]] as [$method, $url]) {
            $this->{$method}($url)->assertRedirect(route('projects.show', $id));
        }
    }

    /** Everything that finance and the director know about the money of masters, looked for on every page that any other role opens. */
    public function test_nobody_else_finds_a_price_or_a_sum(): void
    {
        $bank = $this->account();
        $report = $this->accepted($this->deal->line, '180', [$this->deal->id => '180']);
        $whole = $this->deal('Beton Servis', 'fixed', '435.07', more: ['performer_kind' => 'company', 'lines' => [['name' => 'Dirəklər', 'amount' => '217.53'], ['name' => 'Qapı', 'amount' => '217.54']]]);
        $salary = $this->deal('Vaqif', 'month', '1331.13', more: ['starts_on' => '2026-12-01']);
        $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $payment = $this->payPerformer($this->deal, $bank, '431.17', ['document' => 'Qəbz Q-777']);
        $this->accepted($this->deal->line, '20', daysAgo: 1);
        $draft = $this->report(more: ['work_date' => '2026-12-29']);
        $this->post(route('deals.stage', [$whole->id, $whole->stages[0]->id]), ['form_key' => $this->key()])->assertSessionHas('success');
        $this->reverse($this->payPerformer($salary, $bank, '619.41', ['document' => 'Qəbz Q-778']), 'Rəhim səhv edib')->assertSessionHasNoErrors();
        $this->price($this->deal, '9.43', '2026-12-31', ['reason' => '8,37 azdır'])->assertSessionHasNoErrors();

        // Of the price, what was agreed, accrued, paid, given back and owed; of the whole sum and its stages; of the salary.
        $secrets = ['8,37', '8.37', '9,43', '9.43', '1 506,60', '1 697,40', '1697.4', '4 715,00', '1 266,23', '1266.23', '3 028,53', '2 597,36', '435,07', '435.07', '217,53', '217.53', '217,54', '1 331,13', '1331.13', 'Rəhim səhv edib', 'Q-777', 'Q-778'];
        $paid = ['431,17', '431.17', '619,41', '619.41'];
        [$id, $who] = [$this->project->id, $this->deal->performer_id];
        $pages = [
            route('performers'), route('performers', ['q' => 'Elşən']), route('performers.show', $who), route('performers.show', $salary->performer_id), route('performers.edit', $who), route('deals', $id), ...array_map(fn (Deal $deal) => route('deals.show', $deal->id), [$this->deal, $whole, $salary]),
            route('deals.edit', $this->deal->id), route('deals.edit', $whole->id), route('deals.create', $id), route('deals.create', [$id, 'kimi' => $this->deal->id]), route('deals.create', [$id, 'kimi' => $whole->id]), route('deals.create', [$id, 'nov' => 'hecm', 'movqe' => $this->deal->line->ref()]),
            ...Accrual::pluck('id')->map(fn (int $accrual) => route('accruals.show', $accrual)), route('accruals.create', $this->deal->id), route('deals.settle', $this->deal->id), route('reports.work', $draft->id).'?movqe='.$this->deal->line->ref(),
            route('projects.show', $id), route('home'), route('panel'), ...array_map(fn (string $figure) => route('panel.show', [$id, $figure]), ['odenilib', 'borc']), ...array_map(fn (string $report) => route($report, ['layihe' => $id, 'dovr' => 'butun']), ['summary.plan', 'summary.costs', 'summary.statement', 'summary.customers']), route('projects.result', $id), route('reports', $id), route('reports.show', $report->id), route('estimates.show', $this->deal->line->estimate_id),
            route('payments'), route('payments', ['q' => 'Elşən']), route('payments.show', $payment->id), route('expenses'), route('suppliers'), ...array_map(fn (string $words) => route('search', ['q' => $words]), ['Elşən', 'Q-777', '431,17', 'borc Elşən', 'Beton']), route('notices'), route('tasks'), route('control'), route('journal'),
            route('cabinet.show', $id),
            // Who came, days off, salaries
            route('attendance', $id), route('attendance', [$id, 'gun' => '2026-12-30']), route('days-off'), route('salaries', $id), route('salaries', [$id, 'ay' => '2026-12']),
            // Payments and expenses
            route('payments.create'), route('payments.create', ['q' => 'Vaqif']), route('payments.create', ['usta' => $who, 'layihe' => $id]), route('payments.create', ['siyahi' => 1]), route('payments.list', $id), route('performers.show', [$who, 'bas' => '2026-01-01']), route('expenses.create', ['layihe' => $id]),
            route('payments', ['q' => 'Q-777']), route('expenses', ['q' => 'Elşən']), route('search', ['q' => 'borc Vaqif']), route('search', ['q' => '1 075,43']),
        ];
        $money = [route('cash'), route('cash', ['hesab' => $bank->id]), route('cash.report'), route('cash.report', ['nov' => 'ay'])];
        foreach (self::ROLES as $role) {
            $this->switchTo($role);
            $sees = in_array($role, self::PRICES, true);
            $all = '';
            foreach ([...$pages, ...$money] as $url) {
                $answer = $this->get($url);
                // The words that somebody looks for stand in the box where he has typed them.
                parse_str((string) parse_url($url, PHP_URL_QUERY), $typed);
                $page = str_replace(["\u{00A0}", $typed['q'] ?? '-'], [' ', '-'], self::withoutMarks((string) $answer->getContent()));
                $all .= $page;
                foreach ($sees ? [] : [...$secrets, ...in_array($url, $money, true) ? [] : $paid] as $secret) {
                    $this->assertStringNotContainsString($secret, $page, "{$url} for {$role}");
                }
                if (! $sees && $answer->isOk() && in_array($url, $money, true)) {
                    // The balance has to add up, so the sum stands there, and nothing else.
                    foreach (['Elşən', 'Vaqif', 'Usta və texnika ödənişi', route('payments.show', $payment->id)] as $secret) {
                        $this->assertStringNotContainsString($secret, $page, "{$url} for {$role}");
                    }
                }
            }
            // The words that were looked for are really what the pages say to those who may know.
            foreach ($sees ? [...$secrets, ...$paid] : [] as $secret) {
                if (! str_contains($secret, '.') && $secret !== '8,37') {
                    $this->assertStringContainsString($secret, $all, "{$secret} for {$role}");
                }
            }
        }
        $this->assertSame([], array_filter(LogEntry::pluck('text')->all(), fn (string $text) => preg_match('/431|506|1331|435|217|619/', $text) === 1));
    }

    /** Whoever may see the cash box but no wages reads there that somebody was paid. */
    public function test_the_cash_box_says_no_names(): void
    {
        $bank = $this->account();
        $this->accepted($this->deal->line, '180', [$this->deal->id => '180']);
        $payment = $this->payPerformer($this->deal, $bank, '431.17', ['document' => 'Qəbz Q-777']);
        $this->allow('buyer', 'finance');
        $this->assertStringContainsString('Ustalar və texnika', $this->said($this->switchTo('buyer')->get(route('cash'))->assertOk()));
        $this->get(route('payments'))->assertOk()->assertDontSee($payment->title());
        $this->get(route('payments.show', $payment->id))->assertNotFound();
        $told = $this->asks('buyer', 'cash');
        $this->assertStringContainsString('Ustalar və texnika', $told);
        $this->assertStringNotContainsString('Elşən', $told);
        $this->assertStringNotContainsString('Q-777', $told);
        // Nor does it help him to see what goods cost: who the masters are is not his business at all.
        $this->people['buyer']->forceFill(['can_view_costs' => true])->save();
        $this->switchTo('buyer')->get(route('payments.show', $payment->id))->assertNotFound();
        $this->get(route('cash'))->assertOk()->assertSee('Ustalar və texnika')->assertDontSee('Elşən');
        $this->get(route('performers.show', $this->deal->performer_id))->assertForbidden();
        $this->switchTo('finance')->get(route('payments.show', $payment->id))->assertOk()->assertSee('Elşən')->assertSee('Qismən')->assertSee('Qəbz Q-777')->assertSee(azn('431.17'));
        $this->get(route('payments'))->assertSee($payment->title());
        $this->get(route('cash'))->assertSee('Usta və texnika ödənişi')->assertSee('Elşən');
    }

    /** The paper of a payment says what somebody earns. */
    public function test_the_paper_of_a_payment(): void
    {
        $bank = $this->account();
        $payment = MoneyOperation::findOrFail(app(Money::class)->payPerformer($this->deal->performer, $this->project, $this->people['finance'], ['from_account_id' => $bank->id, 'amount' => '50', 'happened_on' => '2026-12-31', 'document' => null, 'form_key' => $this->key()], true, $this->picture('qebz.jpg'))->id);
        $file = route('files.show', $payment->attachments()->sole()->id);
        foreach (['director' => 200, 'finance' => 200, 'manager' => 404, 'foreman' => 404, 'buyer' => 404, 'customer' => 404] as $role => $status) {
            $this->assertSame($status, $this->switchTo($role)->get($file)->getStatusCode(), $role);
        }
        $this->people['manager']->forceFill(['can_view_costs' => true])->save();
        $this->switchTo('manager')->get($file)->assertOk();
        $this->project->members()->detach($this->people['manager']->id);
        $this->switchTo('manager')->get($file)->assertNotFound();
    }

    /** Whoever does not see the prices confirms what was done, and reads no sum while doing so. */
    public function test_a_manager_without_prices_confirms_the_volume(): void
    {
        $this->accepted($this->deal->line, '180');
        $accrual = $this->accrue($this->deal, '180');
        $this->assertSame(['confirmed', '1506.60', $this->people['manager']->id], [$accrual->status, $accrual->amount, $accrual->decided_by]);
        $page = $this->switchTo('manager')->get(route('deals.show', $this->deal->id))->assertOk()->assertSee('180 m²')->assertSee('Təsdiqlənib');
        $this->assertStringNotContainsString('506', $this->said($page));
        $this->assertStringContainsString('1 506,60', $this->said($this->switchTo('finance')->get(route('deals.show', $this->deal->id))));
    }

    public function test_other_project_does_not_exist(): void
    {
        [$whole, $marked] = $this->finished();
        $stranger = $this->person('stranger', array_filter(Role::cases(), fn (Role $role) => $role !== Role::Director), costs: true);
        [$id, $deal] = [$this->project->id, $this->deal->id];
        $this->switchTo($stranger);
        foreach ([
            ['get', route('deals', $id)], ['get', route('deals.show', $deal)], ['get', route('deals.create', $id)], ['post', route('deals.create', $id)], ['get', route('deals.line', $id)], ['get', route('deals.edit', $deal)], ['put', route('deals.edit', $deal)],
            ['delete', route('deals.drop', [$id, $deal])], ['post', route('deals.price', $deal)], ['post', route('deals.leave', $deal)],
            // Who came, days off, salaries
            ['get', route('attendance', $id)], ['post', route('attendance', [$id, 'gun' => '2026-12-30'])], ['get', route('salaries', $id)], ['post', route('salaries', [$id, 'ay' => '2026-12'])],
            // Payments and expenses
            ['get', route('payments.list', $id)], ['post', route('payments.list', $id)], ['get', route('payments.create', ['usta' => $this->deal->performer_id, 'layihe' => $id])], ['get', route('expenses.create', ['layihe' => $id])],
            ['get', route('accruals.show', $whole->id)], ['get', route('accruals.create', $deal)], ['post', route('accruals.create', $deal)], ['get', route('deals.settle', $deal)], ['post', route('deals.settle', $deal)], ['post', route('deals.stage', [$marked->deal_id, $marked->stage_id])],
            ['post', route('accruals.confirm', $marked->id)], ['post', route('accruals.refuse', $marked->id)], ['post', route('accruals.withdraw', $marked->id)], ['post', route('accruals.cancel', $whole->id)], ['get', route('accruals.divide', $whole->id)], ['post', route('accruals.divide', $whole->id)],
        ] as [$method, $url]) {
            $this->assertSame(404, $this->{$method}($url)->getStatusCode(), "{$method} {$url}");
        }
        // The card belongs to the whole company: it says that he works somewhere else, and not where.
        $this->get(route('performers.show', $this->deal->performer_id))->assertOk()->assertSee('başqa layihədə')->assertDontSee('Məktəb')->assertDontSee('Suvaq')->assertDontSee('8,37');
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach($stranger->id);
        $this->switchTo('director');
        $second = $this->deal($this->deal->performer, 'fixed', '900', more: ['responsible_id' => $stranger->id], project: $bridge);
        $this->switchTo($stranger)->get(route('performers.show', $this->deal->performer_id))->assertOk()->assertSee('Körpü')->assertSee('Onun başqa layihədə də razılaşması var.')->assertDontSee('Məktəb')->assertDontSee('Suvaq');
        // The terms of one project cannot be taken over into another.
        $this->get(route('deals.create', [$bridge->id, 'kimi' => $deal]))->assertNotFound();
        $this->delete(route('deals.drop', [$bridge->id, $deal]))->assertRedirect(route('deals', $bridge->id));
        $this->assertSame([2, null], [Deal::whereKey([$deal, $second->id])->count(), $this->deal->refresh()->ends_on]);
    }

    /** What is closed is read and not written. */
    public function test_a_closed_project_is_only_read(): void
    {
        [$id, $deal] = [$this->project->id, $this->deal->id];
        [$whole, $marked] = $this->finished();
        $gate = $this->arrived('Tural');
        $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-12-01']);
        $this->closeProject()->assertSessionHasNoErrors();
        foreach (['director', 'manager'] as $role) {
            $this->switchTo($role);
            $page = $this->get(route('deals', $id))->assertOk()->assertDontSee(route('deals.create', $id));
            foreach ([route('deals.show', $deal), route('deals.show', $gate->id), route('deals.show', $marked->deal_id), route('accruals.show', $whole->id), route('accruals.show', $marked->id)] as $url) {
                $page = $this->get($url)->assertOk();
                foreach (['Hesabla<', 'Öz işçilərimiz görüb<', 'Bitib</button>', 'Təsdiqlə<', 'Rədd et<', 'Geri götür<', 'Hesablamanı ləğv et<', 'Smeta sətirlərinə böl<', 'Düzəliş et', 'Şərtləri yaz<', 'Eyni şərtlərlə', 'Qiyməti dəyiş', 'İşdən çıxıb', 'Razılaşmanı sil'] as $button) {
                    $page->assertDontSee($button, false);
                }
            }
            foreach ([['get', route('deals.create', $id)], ['post', route('deals.create', $id)], ['get', route('deals.line', $id)], ['get', route('deals.edit', $deal)], ['put', route('deals.edit', $deal)], ['delete', route('deals.drop', [$id, $deal])], ['post', route('deals.leave', $deal)],
                ['get', route('accruals.create', $deal)], ['post', route('accruals.create', $deal)], ['get', route('deals.settle', $deal)], ['post', route('deals.settle', $deal)], ['post', route('deals.stage', [$marked->deal_id, $marked->stage_id])],
                ['post', route('accruals.confirm', $marked->id)], ['post', route('accruals.refuse', $marked->id)], ['post', route('accruals.withdraw', $marked->id)], ['post', route('accruals.cancel', $whole->id)],
            ] as [$method, $url]) {
                $this->{$method}($url)->assertRedirect(route('projects.show', $id));
            }
            // Who came, salaries
            foreach ([route('attendance', [$id, 'gun' => '2026-12-31']), route('salaries', [$id, 'ay' => '2026-12'])] as $url) {
                $this->get($url)->assertOk()->assertDontSee('method="post" action="'.$url, false)->assertDontSee('name="version"', false);
                $this->post($url)->assertRedirect(route('projects.show', $id));
            }
        }
        $this->switchTo('finance')->post(route('deals.price', $deal), ['price' => '9'])->assertRedirect(route('projects.show', $id));
        foreach (['get', 'post'] as $method) {
            $this->{$method}(route('accruals.divide', $whole->id))->assertRedirect(route('projects.show', $id));
        }
        $this->assertSame([5, 2, '2026-12-31', 'confirmed', 'waiting'], [Deal::count(), Accrual::count(), $this->deal->refresh()->ends_on->format('Y-m-d'), $whole->refresh()->status, $marked->refresh()->status]);
    }

    public function test_what_people_type_is_shown_as_text(): void
    {
        $evil = '<script>alert(1)</script>';
        $deal = $this->deal("Usta {$evil}", 'fixed', '900', more: ['title' => "Qapı {$evil}", 'lines' => [['name' => "Birinci {$evil}", 'amount' => '900']]]);
        $deal->performer->update(['note' => $evil, 'speciality' => $evil]);
        $second = $this->deal($deal->performer, 'fixed', '10', more: ['title' => $evil]);
        $this->deal($deal->performer, 'day', '10');
        $this->switchTo('foreman')->post(route('deals.stage', [$deal->id, $deal->stages()->sole()->id]), ['form_key' => $this->key()])->assertSessionHas('success');
        $whole = $this->accrue($second, more: ['note' => $evil], who: 'director');
        $partner = $this->deal($deal->performer, 'volume', '7', $this->deal->line, ['starts_on' => '2026-12-01', 'job' => (string) $this->deal->id]);
        $this->accepted($this->deal->line, '180', [$partner->id => '100', $this->deal->id => '70']);
        $draft = $this->report(more: ['work_date' => '2026-12-30']);
        foreach ([route('accruals.show', Accrual::orderBy('id')->first()->id), route('accruals.show', $whole->id), route('accruals.create', $partner->id), route('accruals.divide', $whole->id), route('reports.show', DailyReport::whereKeyNot($draft->id)->sole()->id), route('performers'), route('performers.show', $deal->performer_id), route('performers.edit', $deal->performer_id), route('deals', $this->project->id), route('deals.show', $deal->id), route('deals.edit', $deal->id), route('deals.create', [$this->project->id, 'nov' => 'gunluk']), route('deals.create', [$this->project->id, 'kimi' => $deal->id]), route('attendance', $this->project->id), route('salaries', $this->project->id)] as $url) {
            $this->switchTo('director')->get($url)->assertOk()->assertDontSee($evil, false)->assertSee($evil);
        }
        // The stage waits for the manager, and only the author of a report writes in it.
        $this->switchTo('manager')->get(route('tasks'))->assertOk()->assertDontSee($evil, false)->assertSee($evil);
        $this->switchTo('foreman')->get(route('reports.work', $draft->id).'?movqe='.$this->deal->line->ref())->assertOk()->assertDontSee($evil, false)->assertSee($evil);
    }
}
