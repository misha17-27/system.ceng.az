<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Change;
use App\Models\ChangeAnswer;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\ImportDraft;
use App\Models\Notice;
use App\Models\PreparationTemplate;
use App\Models\Project;
use App\Models\Receipt;
use App\Support\Role;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\FillsTables;
use Tests\MakesWorkbook;
use Tests\TestCase;

/** What asks the database once more for every row asks thousands of times after some years. So a page and an action must ask the same number of times, however much there is already. */
class SpeedTest extends TestCase
{
    use BuildsProject, ChecksChanges, FillsTables, MakesWorkbook, RefreshDatabase;

    /** These count project by project, the panel ten projects at a time. So many times each further project may ask. */
    private const PER_PROJECT = ['panel' => 55, 'control' => 9, 'purchases' => 27];

    /** Every day of work adds to these tables, and after some years most of them have a hundred thousand rows. */
    private const ENDLESS = ['stock_movements', 'notifications', 'attachments', 'report_works', 'report_materials', 'receipt_lines', 'receipt_uses', 'material_request_lines', 'stock_reserves', 'purchase_order_lines', 'daily_reports'];

    /** Nothing that people write is shown there: the pages before signing in and ready files. */
    private const OTHER = ['login', 'setup', 'assistant.program', 'estimates.template', 'files.show', 'files.tile'];

    private Account $bank;

    /** @var array<string, list<int|string>> what stands in the address of a page, by the beginning of the address; the longest beginning counts */
    private array $places = [];

    private int $queries = 0;

    /** @var array<string, array> what was asked, with the values of the last time */
    private array $statements = [];

    /** @var list<array{string, int}> every request and how many times it asked the database */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        [$this->bank] = [$this->account(daysAgo: 300), $this->account('Kassa', kind: 'cash', daysAgo: 300)];
        DB::listen(function (QueryExecuted $query): void {
            $this->queries++;
            $this->statements[$query->sql] = $query->bindings;
        });
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $before = $this->queries;
        $answer = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        $this->asked[] = ["{$method} ".Route::current()?->uri(), $this->queries - $before];

        return $answer;
    }

    /** One more of everything that people write in a project. */
    private function everything(int $number): void
    {
        $project = $this->project;
        $day = fn (int $days) => today()->addDays($days)->format('Y-m-d');
        $line = $this->line((string) $number, '100', more: ['name' => "Boru {$number}"]);
        $other = $this->line("{$number}.1", '80', 'B02', ['name' => "Kərpic {$number}"]);
        $third = $this->line("{$number}.2", '60', 'B03', ['name' => "Qazıntı {$number}", 'kind' => 'work', 'purchase_price' => null]);
        $same = $this->line("{$number}.3", '20', 'B02', ['name' => "Boru {$number}"]);

        $order = $this->ordered($line, '40');
        $receipt = $this->receive($order, '30');
        $this->move($line, 'ver', '20')->assertSessionHasNoErrors();
        $this->move($line, 'silinme', '1', ['reason' => 'Qırılıb', 'place' => 'stock', 'sure' => 1])->assertSessionHasNoErrors();
        $this->give($line, $same, '3');
        $offered = $this->give($line, $same, '2', who: 'storekeeper');
        $new = ['esas' => 'yox', 'name' => "Vint {$number}", 'unit' => 'ədəd', 'quantity' => '9', 'site_id' => $line->site_id, 'extra_reason' => 'Bərkitmək üçün', 'needed_on' => $day(5), 'form_key' => $this->key()];
        $this->switchTo('foreman')->post(route('requests.create', $project->id), $new)->assertSessionHasNoErrors();
        $extra = ExtraMaterial::where('project_id', $project->id)->latest('id')->firstOrFail();
        $waiting = $this->ask($other, '5');
        $draft = $this->ask($other, '6', ['excess_reason' => 'Bir də lazımdır'], send: false);
        $draftOrder = $this->buy([[$this->decided($other, '7', ['excess_reason' => 'Bir də lazımdır']), '7', '3']], ['action' => 'draft']);
        $draftReceipt = $this->startReceipt($order);
        // Of a material for all buildings a part is put aside for them, a part is taken for a request, and what that does not need any more is let go.
        $cement = $this->line("{$number}.4", '900', 'UM', ['name' => "Sement {$number}", 'kind' => 'material', 'unit' => 'kisə']);
        $this->bring($cement, '100', '7');
        [$aside, $taken] = [route('stock.reserve', [$project->id, $cement->ref()]), $this->ask($cement, '10', ['for_site_id' => $other->site_id])];
        $this->switchTo('manager')->post($aside, ['kept' => ['company' => [$line->site_id => '30', $other->site_id => '5']], 'version' => $this->versionOf($aside), 'form_key' => $this->key()])->assertSessionHas('success');
        $this->decide($taken, '10')->assertSessionHasNoErrors();
        $this->move($cement, 'ver', '4', ['for_site_id' => $other->site_id])->assertSessionHasNoErrors();
        $this->post(route('stock.release', $taken->id), ['reason' => 'Daha lazım deyil'])->assertSessionHas('success');
        $this->ask($cement, '7', ['for_site_id' => $line->site_id]);
        $come = $draftReceipt->lines()->sole();
        $this->post(route('receipts.uses', [$draftReceipt->id, $come->id]), ['rows' => [$line->site_id => '2']])->assertSessionHasNoErrors();
        $poured = $this->startReceipt(null, who: 'pricer');
        foreach ([$line, $other] as $item) {
            $this->post(route('receipts.line', $poured->id), ['movqe' => $item->ref(), 'quantity' => '3', 'price' => '10', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        }
        $this->postUsedUp($poured, '3')->assertSessionHas('success');

        $report = $this->reported([[$line, '10']], [[$line, '5']], $number);
        $this->approve($report)->assertSessionHasNoErrors();
        $this->post(route('reports.photos', $report->id), ['photos' => [$this->picture()]])->assertSessionHasNoErrors();
        $draftReport = $this->report('foreman', 'B02', ['work_date' => $day(-$number)]);
        $this->fill($draftReport, [[$other, '1']]);
        $sent = $this->report('foreman', 'B03', ['work_date' => $day(-$number)]);
        $this->fill($sent, [[$third, '2']]);
        $this->post(route('reports.send', $sent->id))->assertSessionHasNoErrors();

        $invoice = $this->invoice([[$line, '20', '10']], ['dated_on' => $day(-20), 'due_on' => $day(-1)]);
        $draftInvoice = $this->invoice([[$line, '5', '10']], post: false);
        $payment = $this->paid($this->bank, '50', more: ['advance_project_id' => $project->id]);
        $expense = $this->spend('10');
        $this->income($this->bank, '100');

        $task = $this->task(more: ['due_on' => $day(1)]);
        $visit = $this->visit();
        $preparation = $this->preparation();
        $drawing = $this->drawing("AR-{$number}");
        $volume = $this->volume($drawing, $line, '120');
        $outside = $this->volume($drawing, "Ventil {$number}", '4');
        $gap = $this->gap($line, $project);
        $this->decideGap($this->gap($outside, $project), 'included', ['cost' => '50'], 'estimator')->assertSessionHasNoErrors();

        $work = $this->inForce($line, '50', $day(-2), $day(9));
        $next = $this->planned($other, '30', $day(12), $day(20));
        $this->after($next, $work)->assertSessionHasNoErrors();
        // The works of a building get first what is kept and what lies on the site for it.
        $url = route('schedule.material', [$work->id, 'movqe' => $cement->ref()]);
        $this->post($url, ['movqe' => $cement->ref(), 'quantity' => '20', 'delivery_days' => '3', 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();

        [$tender, $won, $signed] = [$this->tender(), $this->tender(), $this->tender()];
        $offer = $this->offer($won);
        $this->accept($won, $offer);
        $this->offer($signed);
        $this->contract($signed, ['number' => "M-{$project->id}-{$number}"]);
        $change = $this->changeAsked(['files' => [$this->picture(), $this->upload('mektub.pdf', self::PDF)]], 'manager', $signed);
        // With one alone nobody notices what is read for each.
        $this->changeAsked(who: 'manager', project: $signed);
        $this->changeRow($change, $signed->estimates()->first()->lines()->first(), '5', '30');
        foreach (range(1, 2 * $number) as $row) {
            $this->changeNew($change, "Qapı {$row}", '2', '150');
        }
        $sheet = $change->answers()->forceCreate(['what' => $change->what, 'lines' => [], 'amount' => '0', 'days' => 3, 'sent_by' => $this->people['director']->id, 'sent_at' => now(), 'answer_by' => $day(7), 'form_key' => $this->key()]);
        $waits = $this->askedOfTheCustomer($signed, $number);

        $estimate = $this->loadedEstimate("Y-{$number}");
        $draftEstimate = $this->uploadEstimate(route('estimates.upload', $project->id), "Z-{$number}", '10');
        $this->post(route('estimates.blank', $tender->id), ['number' => "Ə-{$number}", 'dated_on' => $day(0), 'vat' => 'ƏDV-siz', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $written = $tender->estimates()->where('number', "Ə-{$number}")->sole();
        $this->post(route('estimates.line', $written->id), ['site_id' => $tender->sites()->value('id'), 'section' => 'Hasar', 'name' => 'Dirək', 'kind' => 'both', 'unit' => 'ədəd', 'quantity' => '40', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->represent('customer');
        $question = $this->sendToCustomer($this->askCustomer($other, '80'));
        $draftQuestion = $this->askCustomer($line, '100');
        $this->switchTo('manager')->post(route('approvals.rule', $project->id), ['movqe' => $third->ref()])->assertSessionHasNoErrors();
        $this->places = [
            '' => [], 'layihe/{id}' => [$project->id], 'panel/{project}' => [$project->id, 'maya'], 'kabinet/{id}' => [$project->id],
            'layihe/{id}/anbar/{item}' => [$project->id, $line->ref(), 'ver'], 'layihe/{id}/anbar/{item}/rezerv' => [$project->id, $cement->ref()], 'layihe/{id}/bina/{line}' => [$project->id, $line->site_id], 'layihe/{id}/ferq' => [$project->id, $gap->ref], 'layihe/{id}/ferq/{ref}/movqe' => [$project->id, "c{$outside->root()}"], 'layihe/{id}/muqavile' => [$signed->id], 'layihe/{id}/muqavile/yeni' => [$won->id],
            'layihe/{id}/deyisiklik' => [$signed->id], 'deyisiklik/{id}' => [$change->id], 'kabinet/{id}/deyisiklik/{line}' => [$signed->id, $waits->id],
            'sifaris/{id}' => [$waiting->request_id], 'sifaris/{id}/material' => [$draft->request_id], 'satinalma/{id}' => [$order->id], 'qebul/{id}' => [$receipt->id], 'qebul/{id}/material' => [$draftReceipt->id], 'qebul/{id}/istifade/{line}' => [$draftReceipt->id, $come->id], 'kocurme/{id}' => [$offered->id],
            'hesabat/{id}' => [$report->id], 'hesabat/{id}/duzelis' => [$draftReport->id], 'hesabat/{id}/is' => [$draftReport->id], 'hesabat/{id}/material' => [$draftReport->id],
            'invoys/{id}' => [$invoice->id], 'invoys/{id}/duzelis' => [$draftInvoice->id], 'invoys/{id}/material' => [$draftInvoice->id, $project->id], 'odenis/{id}' => [$payment->id], 'xerc/{id}' => [$expense->id], 'kassa/{form}' => ['kocurme'],
            'tapsiriq/{id}' => [$task->id], 'bildiris/{notice}' => [Notice::where('notifiable_id', $this->people['foreman']->id)->value('id')], 'emekdaslar' => [$this->people['foreman']->id], 'sifarisciler' => [$project->customer_id], 'techizatci' => [$this->supplier->id],
            'baxis/{id}' => [$visit->id], 'hazirliq/{id}' => [$preparation->id], 'hazirliq/sablonlar' => [PreparationTemplate::value('id')],
            'cizgi/{id}' => [$drawing->id, $volume->id], 'qrafik/{id}' => [$next->id], 'tender/{id}' => [$tender->id], 'teklif/{id}' => [$offer->id],
            'tesdiq/{id}' => [$question->id], 'tesdiq/{id}/duzelis' => [$draftQuestion->id], 'tesdiq/{id}/variant' => [$draftQuestion->id, $draftQuestion->options->sole()->id], 'kabinet/{id}/tesdiq/{line}' => [$project->id, $question->id],
            'smeta/{id}' => [$estimate->id, 1], 'layihe/{id}/smeta/yeni' => [$tender->id], 'smeta/{id}/duzelis' => [$written->id], 'smeta/{id}/setir' => [$written->id, $written->lines()->sole()->id], 'smeta/yoxlama' => [$draftEstimate->id],
        ];
    }

    /** Step 21, the customer: a sheet that was refused, counted anew and agreed to on paper, and another one that waits for an answer. */
    private function askedOfTheCustomer(Project $project, int $number): ChangeAnswer
    {
        $project->members()->syncWithoutDetaching([$this->people['customer']->id => ['may_agree' => true], $this->person("leyla{$number}", [Role::Customer])->id => ['may_agree' => true]]);
        $line = $project->estimates()->first()->lines()->first();
        [$first, $second] = array_map(function () use ($project, $line, $number): Change {
            $change = $this->changeRow($this->changeAsked(['files' => [$this->picture(), $this->upload('mektub.pdf', self::PDF)]], 'manager', $project), $line, '3');
            foreach (range(1, 2 * $number) as $row) {
                $this->changeNew($change, "Pəncərə {$row}", '1', '90');
            }

            return $change;
        }, [1, 2]);
        $forward = function (Change $change): void {
            $this->switchTo('estimator')->post(route('changes.ready', $change->id))->assertSessionHas('success');
            $this->switchTo('manager')->post(route('changes.forward', $change->id))->assertSessionHas('success');
        };
        $send = function (Change $change) use ($forward): ChangeAnswer {
            $forward($change);
            $this->switchTo('director');
            $url = route('changes.send', $change->id);
            $this->post($url, ['form_key' => $this->key(), 'version' => $this->versionOf($url), 'answer_by' => today()->addDays(7)->format('Y-m-d'), 'ticked' => $change->attachments()->pluck('id')->all()])->assertSessionHas('success');

            return $change->answers()->reorder()->latest('id')->first();
        };
        $sheet = $send($first);
        $this->switchTo('customer')->get($url = route('cabinet.change', [$project->id, $sheet->id]))->assertOk();
        $this->post($url, ['answer' => 'no', 'comment' => 'Çox bahadır'])->assertSessionHas('success');
        $this->switchTo('director')->post(route('changes.back', $first->id), ['reason' => 'Bir də baxın'])->assertSessionHas('success');
        $forward($first);
        $url = route('changes.show', $first->id);
        $this->post(route('changes.paper', $first->id), ['form_key' => $this->key(), 'version' => $this->versionOf($url), 'answer' => 'yes', 'name' => 'Rauf Quliyev', 'dated_on' => today()->format('Y-m-d'), 'files' => [$this->upload('imzali.pdf', self::PDF)]])->assertSessionHas('success');
        $sheet = $send($second);
        $this->switchTo('customer')->get(route('cabinet.show', $project->id))->assertSee('Cavabınız gözlənilir');

        return $sheet;
    }

    /** Every line of it is used up the moment it comes. */
    private function postUsedUp(Receipt $receipt, string $quantity): TestResponse
    {
        return $this->post(route('receipts.save', $receipt->id), ['action' => 'post', 'lines' => $receipt->lines()->pluck('id')->mapWithKeys(fn (int $id) => [$id => ['quantity' => $quantity, 'used_up' => '1']])->all()]);
    }

    private function uploadEstimate(string $url, string $number, string $quantity): ImportDraft
    {
        $this->switchTo('estimator')->post($url, ['file' => $this->workbook([$this->row('1', "Dam {$number}", $quantity)], $number)])->assertSessionHasNoErrors();

        return ImportDraft::latest('id')->firstOrFail();
    }

    /** From a file, with a former version and a third file that waits to be compared. */
    private function loadedEstimate(string $number): Estimate
    {
        $draft = $this->uploadEstimate(route('estimates.upload', $this->project->id), $number, '10');
        $this->post(route('estimates.store', $draft->id), ['number' => $number, 'vat' => 'ƏDV-siz', 'dated_on' => '2026-12-22', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $estimate = $this->project->estimates()->where('number', $number)->sole();
        $this->uploadEstimate(route('estimates.renew', $estimate->id), $number, '12');
        $this->post($url = route('estimates.compare', $estimate->id), ['action' => 'save', 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $this->uploadEstimate(route('estimates.renew', $estimate->id), $number, '14');

        return $estimate;
    }

    /**
     * Opens every page with the first role that it opens for.
     *
     * @param  array<string, array{string, int}>  $opened  to open them with the same roles again
     * @return array<string, array{string, int}> by the name of the page: who opened it, and how many times it asked the database
     */
    private function pages(array $opened = []): array
    {
        // What a new day brings up to date is asked about only once, with the first page.
        $isNoNewDay = array_fill_keys(['reminded_on', 'tenders_on', 'warned_on'], today()->format('Y-m-d'));
        $counts = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            [$name, $address] = [$route->getName(), $route->uri()];
            if (! in_array('GET', $route->methods(), true) || ! in_array('web', $route->gatherMiddleware(), true) || in_array($name, self::OTHER, true)) {
                continue;
            }
            $place = collect(array_keys($this->places))->filter(fn (string $start) => str_starts_with($address, $start))->sortByDesc(fn (string $start) => strlen($start))->first();
            $url = route($name, array_slice($this->places[$place], 0, count($route->parameterNames())));
            foreach ($opened ? [$opened[$name][0]] : ['director', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance', 'customer'] as $who) {
                $answer = $this->switchTo($who)->withSession($isNoNewDay)->get($url);
                $counts[$name] = [$who, end($this->asked)[1]];
                if ($answer->isOk() || $name === 'notices.open' && $answer->isRedirection()) {
                    continue 2;
                }
            }
            $this->fail("Nobody can open {$name}: {$url}");
        }

        return $counts;
    }

    /** SQLite has no statistics and decides by the indexes alone, so a nearly empty database shows how it is going to look for something in a full one. PostgreSQL decides by what there is. */
    private function assertNoTableIsReadWhole(): void
    {
        $whole = [];
        foreach (DB::getDriverName() === 'sqlite' ? $this->statements : [] as $sql => $values) {
            // What cannot have an answer is not looked for at all.
            foreach (str_contains($sql, '0 = 1') || ! preg_match('/^(select|update|delete)/', $sql) ? [] : DB::select("explain query plan {$sql}", $values) as $step) {
                // The index of the returns has nothing but them, and there are few.
                if (preg_match('/^SCAN ('.implode('|', self::ENDLESS).')\b(?! USING INDEX stock_movements_returns_index)/', $step->detail)) {
                    $whole[] = "{$step->detail}: {$sql}";
                }
            }
        }
        $this->assertSame([], $whole);
    }

    public function test_a_page_does_not_ask_the_database_more_often_when_there_is_more(): void
    {
        $this->everything(1);
        $few = $this->pages();
        $this->everything(2);
        [$places, $school] = [$this->places, $this->project];
        $this->project = $this->makeProject('Körpü');
        $this->project->members()->attach(array_column($this->people, 'id'));
        $this->everything(3);
        [$this->places, $this->project] = [$places, $school];

        $grown = [];
        foreach ($this->pages($few) as $name => [$who, $count]) {
            if ($count > $few[$name][1] + (self::PER_PROJECT[$name] ?? 0)) {
                $grown[] = "{$name}, {$who}: {$few[$name][1]} -> {$count}";
            }
        }
        $this->assertSame([], $grown);
        $this->assertNoTableIsReadWhole();
    }

    /** Nearly everything that people press in a day is a draft, a request, a task or a photo. In a big project it takes a second or two to count the warnings again, and none of them follows from these. */
    public function test_a_draft_a_task_or_a_photo_does_not_count_the_schedule_again(): void
    {
        [$line, $other] = [$this->line('1', '100'), $this->line('2', '100', more: ['name' => 'Suvaq'])];
        $work = $this->inForce($line, '100', '2026-12-21', '2027-01-09');
        $order = $this->ordered($line, '40');
        $this->receive($order, '30');
        $counted = 0;
        DB::listen(function (QueryExecuted $query) use (&$counted): void {
            $counted += (int) str_contains($query->sql, 'from "schedule_links"');
        });
        $drafts = [
            'a report' => function () use ($line, &$report): void {
                $report = $this->report();
                $this->fill($report, [[$line, '10']]);
                $this->post(route('reports.photos', $report->id), ['photos' => [$this->picture()]])->assertSessionHasNoErrors();
            },
            'a receipt' => fn () => $this->post(route('receipts.line', $this->startReceipt($order)->id), ['movqe' => $other->ref(), 'quantity' => '5', 'form_key' => $this->key()])->assertSessionHasNoErrors(),
            'a request' => fn () => $this->ask($other, '5', send: false),
            'a request that is sent and decided' => function () use ($other, &$asked): void {
                $asked = $this->decided($other, '5', ['excess_reason' => 'Bir də lazımdır']);
            },
            'an order' => function () use (&$asked): void {
                $this->buy([[$asked, '5', '3']], ['action' => 'draft']);
            },
            'a material on its way to the site and back' => function () use ($line): void {
                $this->move($line, 'ver', '20')->assertSessionHasNoErrors();
                $this->move($line, 'qaytar', '5')->assertSessionHasNoErrors();
            },
            'a transfer that waits and is refused' => function () use ($line): void {
                $offered = $this->give($line, $this->line('1', '100', 'B02'), '5', who: 'storekeeper');
                $this->switchTo('manager')->post(route('transfers.refuse', $offered->id), ['reason' => 'Orada lazım deyil'])->assertSessionHasNoErrors();
            },
            'a visit' => fn () => $this->visit(),
            'a new work' => function () use ($other, &$next): void {
                $next = $this->planned($other, '30', '2027-01-11', '2027-01-16');
            },
            'a task' => fn () => $this->task(),
            'a preparation' => fn () => $this->preparation(),
            'a paper for the customer' => fn () => $this->switchTo('manager')->post(route('cabinet.upload', $this->project->id), ['file' => $this->upload('akt.pdf', '%PDF-1.4 akt')])->assertSessionHasNoErrors(),
        ];
        foreach ($drafts as $what => $write) {
            $write();
            $this->assertSame(0, $counted, $what);
            $this->assertWarningsAreTrue();
            $counted = 0;
        }
        // Whoever plans reads the schedule once. Nobody is warned of a work that waits to be approved.
        $this->after($next, $work)->assertSessionHasNoErrors();
        $this->assertSame(1, $counted);
        $this->assertWarningsAreTrue();
        $counted = 0;
        // What is sent counts.
        $this->switchTo('foreman')->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->assertSame(1, $counted);
        $this->assertWarningsAreTrue();
    }

    /** Thousands of lines are written together, and nothing is asked for each of them. */
    public function test_a_longer_document_does_not_ask_the_database_more_often(): void
    {
        $counts = [];
        foreach ([3, 9] as $length) {
            $this->project = $this->makeProject("Məktəb {$length}");
            $this->project->members()->attach(array_column($this->people, 'id'));
            foreach (['10', '20'] as $quantity) {
                $this->renewEstimate(array_map(fn (int $number) => $this->row((string) $number, "Boru {$number}", $quantity), range(1, $length)));
            }
            $counts['a corrected estimate'][] = end($this->asked)[1];

            $lines = $this->project->estimates()->sole()->lines()->with(['site', 'estimate'])->get();
            $url = route('estimates.prices', $lines[0]->estimate_id);
            $this->post($url, ['version' => $this->versionOf($url), 'lines' => $lines->mapWithKeys(fn (EstimateLine $line) => [$line->id => ['purchase' => '13', 'labor' => '6']])->all()])->assertSessionHasNoErrors();
            $counts['prices'][] = end($this->asked)[1];

            $drawing = $this->drawing();
            foreach ([30, 40] as $quantity) {
                $this->sendTable($drawing, array_combine(array_map(fn (int $row) => "H{$row}", range(2, $length + 1)), array_fill(0, $length, $quantity)))->assertSessionHasNoErrors();
            }
            $this->assertSame($length, $drawing->lines()->where('quantity', 40)->count());
            $counts['corrected volumes'][] = end($this->asked)[1];

            $lines->each(fn (EstimateLine $line) => $this->planned($line, '20', '2027-01-11', '2027-01-16'));
            $this->approveSchedule()->assertSessionHasNoErrors();
            $counts['a schedule'][] = end($this->asked)[1];

            $receipt = $this->startReceipt(null);
            $lines->each(fn (EstimateLine $line) => $this->post(route('receipts.line', $receipt->id), ['movqe' => $line->ref(), 'quantity' => '5', 'form_key' => $this->key()])->assertSessionHasNoErrors());
            $this->postReceipt($receipt, array_fill(0, $length, '5'))->assertSessionHasNoErrors();
            $this->post(route('receipts.cancel', $receipt->id), ['reason' => 'Səhv qaimə'])->assertSessionHasNoErrors();
            // Every line has a movement of its own.
            $counts['a cancelled receipt'][] = end($this->asked)[1] - $length;

            $poured = $this->startReceipt(null);
            $lines->each(fn (EstimateLine $line) => $this->post(route('receipts.line', $poured->id), ['movqe' => $line->ref(), 'quantity' => '5', 'form_key' => $this->key()])->assertSessionHasNoErrors());
            $this->postUsedUp($poured, '5')->assertSessionHas('success');
            // What is used up at once leaves again with a second one.
            $counts['a receipt that is used up at once'][] = end($this->asked)[1] - 2 * $length;
            $this->post(route('receipts.cancel', $poured->id), ['reason' => 'Səhv qaimə'])->assertSessionHasNoErrors();
            $counts['the same, cancelled'][] = end($this->asked)[1] - 2 * $length;
        }
        foreach ($counts as $what => [$short, $long]) {
            $this->assertSame($short, $long, $what);
        }
    }

    /** A big project has thousands of positions in stock, and to count them all takes longer than the rest of such a page. */
    public function test_a_page_about_one_thing_counts_only_its_own_material(): void
    {
        [$line, $other] = [$this->line('1', '100'), $this->line('2', '100', more: ['name' => 'Suvaq'])];
        $work = $this->inForce($line, '100', '2026-12-21', '2027-01-09');
        $this->inForce($other, '100', '2026-12-21', '2027-01-09');
        [$order] = [$this->ordered($line, '40'), $this->ordered($other, '40')];
        $report = $this->reported([[$line, '10']], [[$line, '5']]);
        $counted = [];
        DB::listen(function (QueryExecuted $query) use (&$counted): void {
            if (str_contains($query->sql, 'from "stock_movements" where')) {
                $counted[] = preg_match('/"stock_movements"."estimate_line_id" in \(([\d, ]+)\)/', $query->sql, $found) ? $found[1] : 'all';
            }
        });
        $needed = ['qrafik' => $work->materials()->value('id'), 'movqe' => $line->ref()];
        $pages = ['orders.show' => $order->id, 'schedule.show' => $work->id, 'reports.show' => $report->id, 'requests.create' => [$this->project->id, ...$needed]];
        foreach ($pages as $name => $what) {
            $this->switchTo('director')->get(route($name, $what))->assertOk();
            $this->assertSame([(string) $line->id], array_values(array_unique($counted)), $name);
            $counted = [];
        }
        // These figures of the panel have nothing to do with the stock.
        foreach (['icra', 'smeta', 'daxilolma', 'gecikme'] as $figure) {
            $this->get(route('panel.show', [$this->project->id, $figure]))->assertOk();
            $this->assertNotContains('all', $counted, $figure);
        }
    }

    public function test_an_action_does_not_ask_the_database_more_often_when_there_is_more(): void
    {
        // The first time there is no schedule yet, and nothing has to be compared.
        $this->everything(1);
        $this->asked = [];
        $this->everything(2);
        $few = $this->asked;
        $this->asked = [];
        $this->everything(3);
        $this->assertWarningsAreTrue();
        $this->assertSame(array_column($few, 0), array_column($this->asked, 0));

        $grown = [];
        foreach ($this->asked as $index => [$what, $count]) {
            if ($count > $few[$index][1]) {
                $grown[] = "{$what}: {$few[$index][1]} -> {$count}";
            }
        }
        $this->assertSame([], $grown);
    }
}
