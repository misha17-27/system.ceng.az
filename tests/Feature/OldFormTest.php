<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\DailyReport;
use App\Models\Estimate;
use App\Models\Preparation;
use App\Models\PreparationTemplate;
use App\Models\ScheduleTask;
use App\Models\Supplier;
use App\Support\Tender\Offers;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Finder\SplFileInfo;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\MakesWorkbook;
use Tests\TestCase;

/** A form that was opened some time ago: a colleague has saved the same thing meanwhile, and in one field there is a slip of the pen. */
class OldFormTest extends TestCase
{
    use BuildsProject, ChecksChanges, MakesWorkbook, RefreshDatabase;

    /** Forms with a mark in which nobody can make such a mistake, or which say it in another way. */
    private const ELSEWHERE = [
        'accruals.show' => 'has only buttons, see AccrualPagesTest::test_a_sum_that_has_changed_is_looked_at_again',
        'approvals.rules' => 'has only ticks',
        'cabinet.files' => 'has only ticks, see CabinetSectionsTest::test_the_manager_decides_and_the_director_only_where_there_is_none',
        'changes.paper' => 'takes a file, see ChangeCustomerTest::test_a_paper_is_about_the_numbers_that_were_signed',
        'drawings.table' => 'takes a file, and in it stands what it was made from',
        'expenses.index' => 'has only lists to choose from, see LabourExpensesTest',
        'preparations.pick' => 'see test_works_chosen_from_an_old_list',
        'changes.amount' => 'a part of the page of a request, see ChangeRowsTest::test_the_sum_and_the_rows_are_written_by_two_people',
        'changes.surplus' => 'a part of the same page, see ChangeRowsTest::test_the_page_asks_what_becomes_of_the_material_that_nobody_needs_then',
        'salaries.show' => 'has only ticks, and what stands in the list is no box, see SalariesTest',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
    }

    /** The form with the mark, as the browser has it. @return array{string, array<string, mixed>} where it goes, and what it sends */
    private function form(TestResponse $page): array
    {
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$page->assertOk()->getContent(), LIBXML_NOERROR);
        $path = new DOMXPath($document);
        $form = $path->query('//form[.//input[@name="version"]][not(ancestor::details[contains(@class, "danger")])]')->item(0);
        $this->assertNotNull($form, 'The page has no form with a mark.');
        $sent = [];
        foreach ($path->query('.//input[@name][not(@disabled)] | .//select[@name] | .//textarea[@name]', $form) as $field) {
            // Of a file that nobody has chosen nothing arrives either.
            if (in_array($type = $field->getAttribute('type'), ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked') || $type === 'file') {
                continue;
            }
            $value = match ($field->nodeName) {
                'select' => ($path->query('.//option[@selected]', $field)->item(0) ?? $path->query('.//option', $field)->item(0))->getAttribute('value'),
                'textarea' => $field->textContent,
                default => $field->getAttribute('value'),
            };
            $sent[] = urlencode($field->getAttribute('name')).'='.urlencode($value);
        }
        parse_str(implode('&', $sent), $fields);

        return [$form->getAttribute('action'), $fields];
    }

    /**
     * By view: who opens it and where, what a colleague saves there meanwhile (or does elsewhere), the mistake, and how it is put right.
     *
     * @return array<string, callable(): array{string, string, array<string, mixed>|callable, array<string, mixed>, array<string, mixed>}>
     */
    private function forms(): array
    {
        $project = $this->project->id;
        $handmade = function (string $number): Estimate {
            $tender = $this->tender(['name' => $number]);
            $this->switchTo('estimator')->post(route('estimates.blank', $tender->id), ['number' => $number, 'vat' => 'ƏDV-siz', 'form_key' => $this->key()])->assertSessionHasNoErrors();

            return Estimate::where('number', $number)->sole();
        };
        $schedule = function (string $seq): ScheduleTask {
            $task = $this->planned($this->line($seq, '100'), '100', '2026-12-28', '2027-01-08');
            $this->approveSchedule('Yeni iş')->assertSessionHasNoErrors();

            return $task->refresh();
        };

        return [
            'projects.form' => fn () => ['manager', route('projects.edit', $project), ['address' => 'Nizami küçəsi 5'], ['name' => ''], ['name' => 'Məktəb']],
            'reports.show' => function (): array {
                $this->project->forceFill(['cabinet' => ['hesabatlar']])->save();
                $this->approve($report = $this->reported([[$this->line('80', '10'), '5']], daysAgo: 5))->assertSessionHasNoErrors();

                return ['manager', route('reports.show', $report->id), ['customer_note' => 'Dam bitdi'], ['customer_note' => str_repeat('a', DailyReport::NOTE + 1)], ['customer_note' => 'Divar bitdi']];
            },
            'projects.site' => fn () => ['manager', route('sites.edit', [$project, $this->line('11', '1')->site_id]), ['name' => 'Şimal korpusu'], ['name' => ''], ['name' => 'Cənub korpusu']],
            'customers.form' => fn () => ['manager', route('customers.edit', Customer::first()), ['voen' => '1234567890'], ['email' => 'rauf'], ['email' => 'rauf@example.com']],
            'suppliers.form' => fn () => ['buyer', route('suppliers.edit', Supplier::first()->id), ['phone' => '050 111 22 33'], ['payment_days' => 'otuz'], ['payment_days' => '30']],
            'tenders.form' => fn () => ['manager', route('tenders.edit', $this->tender()->id), ['address' => 'Nizami küçəsi 5'], ['name' => ''], ['name' => 'Anbar']],
            'offers.show' => function () {
                $offer = $this->draftOffer($this->tender(['name' => 'Liman']));
                $line = Offers::rows($offer)->sole()->id;

                return ['estimator', route('offers.show', $offer->id), ['rows' => [$line => '25'], 'action' => 'keep'], ['rows' => [$line => 'iyirmi'], 'action' => 'keep'], ['rows' => [$line => '20'], 'action' => 'keep']];
            },
            'contracts.form' => function () {
                $tender = $this->tender(['name' => 'Bağça']);
                $this->offer($tender);
                $this->contract($tender);

                return ['manager', route('contracts.edit', $tender->id), ['number' => 'M-16', 'reason' => 'Səhv yazılıb'], ['number' => ''], ['number' => 'M-17', 'reason' => 'Səhv yazılıb']];
            },
            'visits.form' => fn () => ['manager', route('visits.edit', $this->visit()->id), ['state' => 'Hasar tam sökülüb'], ['participants' => ''], ['participants' => 'Əli Həsənov']],
            'preparations.form' => fn () => ['manager', route('preparations.edit', $this->preparation()->id), ['title' => 'Hasar və darvaza'], ['title' => ''], ['title' => 'Hasar']],
            'preparations.template' => fn () => ['manager', route('preparations.templates.edit', PreparationTemplate::first()->id), ['name' => 'Kiçik obyekt'], ['name' => ''], ['name' => 'Böyük obyekt']],
            'tasks.form' => fn () => ['manager', route('tasks.edit', $this->task()->id), ['title' => 'Qapını dəyişmək'], ['title' => ''], ['title' => 'Qapını yoxlamaq']],
            'estimates.blank' => fn () => ['estimator', route('estimates.edit', $handmade('EL-1')->id), ['number' => 'EL-2'], ['number' => ''], ['number' => 'EL-4']],
            'estimates.line' => function () use ($handmade) {
                $estimate = $handmade('EL-3');
                $line = $this->line('2', '10', more: ['name' => 'Dam işi', 'estimate_id' => $estimate->id], project: $estimate->project);

                return ['estimator', route('estimates.line.edit', [$estimate->id, $line->id]), ['quantity' => '12'], ['quantity' => 'on'], ['quantity' => '11']];
            },
            'estimates.prices' => function () {
                $line = $this->line('21', '10', more: ['name' => 'Kabel']);

                return ['estimator', route('estimates.prices', $line->estimate_id), ['lines' => [$line->id => ['purchase' => '15']]], ['lines' => [$line->id => ['purchase' => 'on']]], ['lines' => [$line->id => ['purchase' => '10']]]];
            },
            'estimates.compare' => function () {
                $line = $this->line('22', '10', more: ['name' => 'Lampa']);
                $this->switchTo('estimator')->post(route('estimates.renew', $line->estimate_id), ['file' => $this->workbook([$this->row('22', 'Lampa', '14')], $line->estimate->number)])->assertSessionHasNoErrors();

                return ['estimator', route('estimates.compare', $line->estimate_id), fn () => $line->forceFill(['purchase_price' => '19'])->save(), ['dated_on' => 'dünən', 'action' => 'save'], ['dated_on' => '2026-12-22', 'action' => 'save']];
            },
            'stock.move' => function () {
                $cement = $this->line('9', '500', 'UM', ['name' => 'Sement', 'unit' => 'kisə', 'kind' => 'material']);
                $this->bring($cement, '100');
                $this->decide($line = $this->ask($cement, '30', ['for_site_id' => 'none']), '30')->assertSessionHasNoErrors();
                $form = fn (string $quantity) => ['quantity' => $quantity, 'taken_by' => 'Usta Əli', 'for_site_id' => 'none'];

                return ['storekeeper', route('stock.move', [$this->project->id, $cement->ref(), 'ver', 'sifaris' => $line->id]), $form('10'), $form('on'), $form('20')];
            },
            'stock.reserve' => function () {
                $cement = $this->line('7', '100', 'UM', ['name' => 'Sement', 'unit' => 'kisə', 'kind' => 'material']);
                [$one] = [$this->line('8', '10')->site_id, $this->line('8', '10', 'B02')];
                $this->bring($cement, '100');
                $kept = fn (string $quantity) => ['kept' => ['company' => [$one => $quantity]]];

                return ['manager', route('stock.reserve', [$this->project->id, $cement->ref()]), $kept('30'), $kept('3o'), $kept('40')];
            },
            'drawings.edit' => fn () => ['manager', route('drawings.edit', $this->drawing()->id), ['note' => 'Dəqiqləşdirilib'], ['name' => ''], ['name' => 'Dam planı']],
            'drawings.line' => function () {
                $line = $this->volume($this->drawing('AR-13 Fasad'), $this->line('31', '480'), '500');

                return ['manager', route('drawings.line.edit', [$line->drawing_id, $line->id]), ['quantity' => '510'], ['quantity' => 'beş'], ['quantity' => '505']];
            },
            'check.gap' => function () {
                $line = $this->line('32', '480');
                $this->volume($this->drawing('AR-14 Fasad'), $line, '500');
                $manager = $this->people['manager']->id;

                return ['manager', route('gaps.show', [$this->project->id, $this->gap($line)->ref]), ['decision' => 'included', 'responsible_id' => $manager], ['decision' => ''], ['decision' => 'extra']];
            },
            'check.link' => function () {
                [$volume, $second] = array_map(fn (string $sheet) => $this->volume($this->drawing($sheet), 'Hidroizolyasiya', '20'), ['AR-15 Dam', 'AR-16 Dam']);
                $line = $this->line('33', '40', more: ['name' => 'İzolyasiya']);

                return ['manager', route('gaps.link', [$this->project->id, $this->gap($volume)->ref, 'movqe' => $line->ref()]), fn () => $second->forceFill(['quantity' => '24'])->save(), ['ticked' => null, 'way' => 'same'], ['ticked' => [$volume->id, $second->id], 'way' => 'same']];
            },
            'purchases.form' => function () {
                $line = $this->decided($this->line('41', '100'), '100');
                $order = $this->buy([[$line, '60', '10']], ['action' => 'draft']);

                return ['buyer', route('orders.show', $order->id), ['lines' => [$line->id => ['price' => '12']]], ['lines' => [$line->id => ['quantity' => 'altmış']]], ['lines' => [$line->id => ['quantity' => '50']]]];
            },
            'purchases.show' => fn () => ['buyer', route('orders.show', $this->ordered($this->line('42', '100'), '10')->id), ['expected_on' => '2027-01-15'], ['expected_on' => ''], ['expected_on' => '2027-01-10']],
            'schedule.form' => fn () => ['manager', route('schedule.edit', $schedule('51')->id), ['title' => 'Şimal divarı'], ['title' => ''], ['title' => 'Cənub divarı']],
            'items.form' => fn () => ['manager', route('schedule.material', [$schedule('52')->id, 'movqe' => $this->line('53', '100')->ref()]), ['quantity' => '100', 'delivery_days' => '5'], ['quantity' => 'yüz'], ['quantity' => '100']],
            'schedule.review' => function () use ($schedule) {
                [$task, $other] = [$schedule('54'), $schedule('55')];
                $task->forceFill(['new_ends_on' => '2027-01-20'])->save();

                return ['manager', route('schedule.review', $this->project->id), fn () => $other->forceFill(['new_ends_on' => '2027-01-25'])->save(), ['reason' => ''], ['reason' => 'Yağış']];
            },
            'approvals.edit' => fn () => ['buyer', route('approvals.edit', $this->askCustomer($this->line('61', '100'))->id), ['note' => 'Rəng ağ olsun'], ['quantity' => 'yüz'], ['quantity' => '90']],
            'approvals.option' => function () {
                $approval = $this->askCustomer($this->line('62', '100'));

                return ['buyer', route('approvals.option.edit', [$approval->id, $approval->options()->sole()->id]), ['brand' => 'Kale'], ['product' => str_repeat('a', 400)], ['product' => 'Kafel']];
            },
            'changes.form' => function () {
                $this->signed();

                return ['foreman', route('changes.edit', $this->changeAsked()->id), ['what' => 'Daha 60 m² lazımdır'], ['what' => ''], ['what' => 'Daha 50 m² lazımdır']];
            },
            'invoices.split' => function () {
                $row = $this->invoice([[$this->line('72', '100'), '100', '9']])->lines()->sole();

                return ['finance', route('invoices.split', [$row->invoice_id, $row->id]), ['amount' => '300'], ['amount' => 'on'], ['amount' => '250', 'reason' => 'Dəqiqləşdi']];
            },
            'performers.form' => fn () => ['foreman', route('performers.edit', $this->performer()->id), ['speciality' => 'suvaqçı'], ['name' => ''], ['name' => 'Elşən Məmmədov']],
            'deals.form' => fn () => ['manager', route('deals.edit', $this->deal('Rauf', 'day', '35')->id), ['title' => 'Çilingər'], ['starts_on' => ''], ['starts_on' => '2026-12-22']],
            'deals.later' => function () {
                $deal = $this->deal('Tural', 'volume', '8', $this->line('71', '100'), ['quantity' => '100']);
                $this->payPerformer($deal, $this->account(), '10', isConfirmed: true);

                return ['manager', route('deals.edit', $deal->id), ['quantity' => '120'], ['quantity' => 'yüz'], ['quantity' => '110']];
            },
            'deals.show' => fn () => ['finance', route('deals.show', $this->deal('Vaqif', 'day', '35')->id), ['price' => '40'], ['price' => 'on'], ['price' => '45']],
            'machines.form' => fn () => ['foreman', route('machines.edit', $this->machine('Buldozer', 'BD-1')->id), ['note' => 'Zəncirli'], ['kind' => ''], ['kind' => 'Böyük buldozer']],
            'machines.terms' => fn () => ['manager', route('deals.edit', $this->came('Kran', 'Elçin Quliyev', ['number' => 'KK-1'])->id), ['operator' => 'Samir'], ['came_at' => ''], ['came_at' => '08:30']],
            // The rows of a request. The contract is there by now.
            'changes.line' => fn () => ['estimator', route('changes.line', [$this->changeAsked()->id, 'movqe' => $this->line('78', '100')->id]), ['way' => 'more', 'quantity' => '10'], ['way' => 'more', 'quantity' => 'on'], ['way' => 'more', 'quantity' => '20']],
            'changes.new' => function () {
                $row = $this->changeNew($this->changeAsked(), 'Qapı', '2', '300');

                return ['estimator', route('changes.line', [$row->change_id, 'setir' => $row->id]), ['quantity' => '7'], ['name' => ''], ['name' => 'Taxta qapı']];
            },
            'changes.days' => function () {
                $line = $this->line('73', '100');
                $task = $this->inForce($line, '100', '2026-12-28', '2027-01-08');
                $change = $this->changeRow($this->changeAsked(), $line, '40');
                $days = fn (string $reason) => ['way' => 'longer', 'days' => '3', 'days_reason' => $reason, 'works' => [$task->id => ['quantity' => '140', 'starts_on' => '2026-12-28', 'ends_on' => '2027-01-15']]];

                return ['manager', route('changes.days', $change->id), $days('Yağış'), $days(''), $days('Əlavə iş')];
            },
            'changes.send' => function () {
                $this->project->contract()->exists() || $this->signed();
                $change = $this->changeRow($this->changeAsked(), $line = $this->line('63', '100'), '10');

                // The estimator writes another volume while the director reads the sheet.
                return ['director', route('changes.send', $change->id), fn () => $this->changeRow($change, $line, '20') && $this->switchTo('director'), ['answer_by' => ''], ['answer_by' => '2027-01-15']];
            },

            // Who came, days off, salaries
            'attendance.show' => function () {
                [$man, $crew] = [$this->deal('Samir', 'day', '35')->performer_id, $this->deal('Samirin dəstəsi', 'day', '30', more: ['performer_kind' => 'crew'])->performer_id];

                return ['foreman', route('attendance', $this->project->id), ['rows' => [$man => '0'], 'people' => [$crew => '6']], ['people' => [$crew => 'altı']], ['people' => [$crew => '5']]];
            },
            'payments.list' => function () {
                $deal = $this->deal('Ramin', 'fixed', '440');
                $this->accrue($deal, who: 'director');
                $cash = $this->account('Seyf', '1000', 'cash');
                $paid = fn (string $typed) => ['rows' => [$deal->performer_id => $typed], 'account_id' => $cash->id];

                return ['finance', route('payments.list', $this->project->id), fn () => $this->payPerformer($deal, $cash, '100'), $paid('yüz'), $paid('50')];
            },
            'accruals.ours' => function () {
                $deal = $this->deal('Samir', 'volume', '8', $line = $this->line('81', '100'));
                $this->accepted($line, '60');

                return ['manager', route('deals.settle', $deal->id), ['quantity' => '10'], ['quantity' => 'yüz'], ['quantity' => '20']];
            },
            'accruals.divide' => function () {
                $accrual = $this->accrue($this->deal('Natiq', 'fixed', '900'), who: 'director');
                $line = $this->line('82', '100');
                $rows = fn (string $typed) => ['rows' => ["is{$line->id}" => $typed]];

                return ['finance', route('accruals.divide', [$accrual->id, 'movqe' => $line->ref()]), $rows('100'), $rows('yüz'), $rows('200')];
            },
        ];
    }

    /** @param array<string, mixed> $fields null is a tick that was taken away: the browser says nothing of it */
    private function send(string $url, string $action, array $fields): TestResponse
    {
        return $this->from($url)->post($action ?: $url, array_filter($fields, fn (mixed $value) => $value !== null));
    }

    /** The page with the mistake says nothing of the colleague yet, so it must not look as if the person knew. */
    public function test_a_mistake_in_a_field_does_not_make_an_old_page_new(): void
    {
        $views = collect(File::allFiles(resource_path('views')))->filter(fn (SplFileInfo $file) => str_contains($file->getContents(), "@include('partials.mark'"))->map(fn (SplFileInfo $file) => str_replace(['.blade.php', DIRECTORY_SEPARATOR], ['', '.'], $file->getRelativePathname()));
        // The terms of a material are a part of the page where it is chosen, and the price of a master is a part of his terms.
        $this->assertEqualsCanonicalizing($views->map(fn (string $view) => ['schedule.terms' => 'items.form', 'deals.price' => 'deals.show'][$view] ?? $view)->values()->all(), array_keys($forms = $this->forms() + self::ELSEWHERE));

        foreach (array_filter($forms, is_callable(...)) as $view => $scene) {
            [$who, $url, $theirs, $mistake, $mended] = $scene();
            [$action, $mine] = $this->form($this->switchTo($who)->get($url)->assertViewIs($view));
            is_callable($theirs) ? $theirs() : $this->send($url, $action, array_replace_recursive($mine, $theirs, isset($mine['form_key']) ? ['form_key' => $this->key()] : []))->assertSessionHasNoErrors()->assertRedirect();
            [, $now] = $this->form($this->get($url));
            $this->assertNotSame($mine['version'], $now['version'], "{$view}: a colleague has changed nothing");

            $page = $this->followingRedirects()->send($url, $action, array_replace_recursive($mine, $mistake));
            [, $again] = $this->form($page->assertSee('role="alert"', false));
            $this->assertSame($mine['version'], $again['version'], "{$view}: the page with the mistake looks as if the person had seen what a colleague did");

            // The mistake is put right, and only now they hear of the colleague. Nothing has been written over.
            $page = $this->followingRedirects()->send($url, $action, array_replace_recursive($again, $mended));
            [, $told] = $this->form($page->assertSeeInOrder(['<p class="note error" role="alert">', 'dəyişib'], false));
            $this->assertSame($now['version'], $told['version'], "{$view}: something was written over");
            // Whoever has been told may save.
            $this->send($url, $action, array_replace_recursive($told, $mended))->assertSessionHasNoErrors();
            $this->assertNotSame($now['version'], $this->versionOf($url), "{$view}: the last one was not saved");
        }
    }

    /** The page is slow, and the button is pressed once more. Nobody else was there. */
    public function test_a_second_press_blames_no_colleague(): void
    {
        $blamed = [];
        foreach ($this->forms() as $view => $scene) {
            [$who, $url, $one, , $other] = $scene();
            [$action, $mine] = $this->form($this->switchTo($who)->get($url)->assertViewIs($view));
            $form = array_replace_recursive($mine, is_array($one) ? $one : $other);
            $this->send($url, $action, $form)->assertSessionHasNoErrors()->assertRedirect();
            $this->assertNotSame($mine['version'], $saved = $this->versionOf($url), "{$view}: the first press has changed nothing");
            $page = $this->said($this->followingRedirects()->send($url, $action, $form)->assertOk());
            if (str_contains($page, 'başqa əməkdaş') || str_contains($page, 'Siz yazarkən') || str_contains($page, 'Siz baxarkən') || str_contains($page, 'dəyişib')) {
                $blamed[$view] = $page;
            }
            $this->assertSame($saved, $this->versionOf($url), "{$view}: the second press has changed something");
        }
        $this->assertSame([], array_map(fn (string $page) => mb_substr($page, 0, 260), $blamed));
    }

    /** Two people take works from the same ready list, and one of them has forgotten a day. */
    public function test_works_chosen_from_an_old_list(): void
    {
        $url = route('preparations.pick', [$this->project->id, 'siyahi' => PreparationTemplate::first()->id]);
        [$action, $mine] = $this->form($this->switchTo('manager')->get($url)->assertViewIs('preparations.pick'));
        $mine['lines'] = array_map(fn () => ['responsible_id' => $this->people['foreman']->id, 'planned_on' => '2026-12-29'], $mine['lines']);
        $this->send($url, $action, [...$mine, 'ticked' => [$mine['ticked'][0]], 'form_key' => $this->key()])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(1, Preparation::count());

        $area = array_key_first($mine['lines']);
        [, $again] = $this->form($this->followingRedirects()->send($url, $action, array_replace_recursive($mine, ['lines' => [$area => ['planned_on' => '']]]))->assertSee('Hansı tarixə hazır olmalıdır? Yazın.'));
        $this->assertSame($mine['here'], $again['here']);
        $page = $this->followingRedirects()->send($url, $action, array_replace_recursive($again, ['lines' => [$area => ['planned_on' => '2026-12-30']]]))->assertSee('Siz seçərkən bu layihəyə iş əlavə edilib.');
        $this->assertSame(1, Preparation::count());
        [, $told] = $this->form($page);
        $this->send($url, $action, $told)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(count($mine['ticked']), Preparation::count());
    }
}
