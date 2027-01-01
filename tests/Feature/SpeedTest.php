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
use App\Models\Performer;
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
    private const ENDLESS = ['stock_movements', 'notifications', 'attachments', 'report_works', 'report_materials', 'receipt_lines', 'receipt_uses', 'material_request_lines', 'stock_reserves', 'purchase_order_lines', 'daily_reports', 'attendances', 'accruals', 'report_labours'];

    /** Nothing that people write is shown there: the pages before signing in and ready files. */
    private const OTHER = ['login', 'setup', 'assistant.program', 'estimates.template', 'files.show', 'files.tile', 'guide.pdf', 'guide.picture'];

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
        $sheet = $change->answers()->forceCreate(['what' => $change->what, 'lines' => [], 'amount' => '0', 'vat' => 'ƏDV-siz', 'days' => 3, 'sent_by' => $this->people['director']->id, 'sent_at' => now(), 'answer_by' => $day(7), 'form_key' => $this->key()]);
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

        // Two share a job, one of them has been paid something, and there is somebody for every other way of paying.
        $deal = $this->deal("Usta {$number}", 'volume', '8', $line, ['starts_on' => $day(-$number)]);
        $partner = $this->deal("Köməkçi {$number}", 'volume', '7', $line, ['starts_on' => $day(-$number), 'job' => (string) $deal->id]);
        $daily = $this->deal("Fəhlə {$number}", 'day', '35');
        $gate = $this->deal("Dəmirçi {$number}", 'fixed', '900', more: ['lines' => [['name' => 'Dirəklər', 'amount' => '400'], ['name' => 'Qapı', 'amount' => '500']]]);
        $this->price($daily, '40', $day(1))->assertSessionHasNoErrors();
        $this->mark($daily, $day(0));
        // A month that is over is confirmed, the day is saved with a crew and somebody new at the gate, who leaves again, and there are days off of every kind.
        $clerk = $this->deal("Mühəndis {$number}", 'month', '1500', more: ['starts_on' => '2026-11-01']);
        $crew = $this->deal($this->performer("Briqada {$number}", 'crew'), 'day', '30', more: ['starts_on' => $day(-$number)]);
        $this->mark($clerk, '2026-11-02', '2026-11-30');
        $this->mark($crew, $day(-$number), people: 5);
        $url = route('salaries', [$project->id, 'ay' => '2026-11']);
        $this->switchTo('manager')->post($url, ['version' => $this->versionOf($url)])->assertSessionHas('success');
        $url = route('attendance', [$project->id, 'gun' => $day(0)]);
        $this->switchTo('foreman')->post($url, ['version' => $this->versionOf($url), 'form_key' => $this->key(), 'rows' => [$clerk->performer_id => '1', $daily->performer_id => '0.5'], 'people' => [$crew->performer_id => '6'], 'name' => "Kərim {$number}"])->assertSessionHas('success');
        $this->post($url, ['version' => $this->versionOf($url), 'form_key' => $this->key(), 'action' => 'left', 'left_id' => Performer::firstWhere('name', "Kərim {$number}")->id, 'left_on' => $day(0)])->assertSessionHas('success');
        foreach (['holiday' => null, 'leave' => "p{$clerk->performer_id}", 'illness' => "u{$this->people['foreman']->id}"] as $kind => $whose) {
            $this->switchTo('manager')->post(route('days-off'), ['kind' => $kind, 'whose' => $whose, 'starts_on' => $day(10 * $number), 'form_key' => $this->key()])->assertSessionHas('success');
        }
        $this->accrue($deal, '4');
        $this->accrue($partner, '3');
        $this->payPerformer($deal, $this->bank, '20');
        $this->payList($this->bank, [$deal->performer_id => '6', $partner->performer_id => '5'])->assertSessionHas('success');
        // A machine of somebody else with hours in reports and by hand, one that has left, and one of our own.
        [$machine, $gone, $own] = array_map(fn (string $what, ?string $owner) => $this->came("{$what} {$number}", $owner, ['number' => "{$what}-{$number}", 'came_on' => $day(-$number)]), ['Ekskavator', 'Kran', 'Traktor'], ["Sahib {$number}", "Sahib {$number}", null]);
        $this->price($machine, '50', $day(-$number))->assertSessionHasNoErrors();
        $this->left($gone, $day(-1))->assertSessionHasNoErrors();
        $this->worked([$machine->id => '6', $own->id => '2'], $number, 'UM');
        $this->machineTime($draftReport, [$machine->id => '3', $own->id => '1'])->assertSessionHasNoErrors();
        $this->accrue($machine, '1', ['day' => $day(-$number)]);
        $this->rewriteMachine($own, ['operator' => 'Samir'])->assertSessionHasNoErrors();
        // Installation in invoices: as a line of its own, inside a price, and the same work that a master is paid for.
        $this->addMontage($draftInvoice, $line, '2', '3');
        $this->addMontage($mounted = $this->invoice([[$line, '5', '10']], ['total' => '56', 'dated_on' => $day(-19)], post: false), $line, '2', '3');
        $this->postInvoice($mounted)->assertSessionHasNoErrors();
        [$packed, $undivided] = array_map(fn (string $quantity) => $this->invoice([[$line, $quantity, '10']], ['dated_on' => $day(-18)])->lines()->sole(), ['6', '7']);
        $this->divide($packed, '20', '2')->assertSessionHasNoErrors();
        $this->divide($undivided, null)->assertSessionHasNoErrors();
        $this->sameWork($deal, $packed, 'same')->assertSessionHasNoErrors();
        $this->places = [
            '' => [], 'telimat' => ['rehber'], 'layihe/{id}' => [$project->id], 'panel/{project}' => [$project->id, 'borc'], 'kabinet/{id}' => [$project->id, 'qrafik'], 'yekun-hesabatlar' => ['xercler'],
            'layihe/{id}/anbar/{item}' => [$project->id, $line->ref(), 'ver'], 'layihe/{id}/anbar/{item}/rezerv' => [$project->id, $cement->ref()], 'layihe/{id}/bina/{line}' => [$project->id, $line->site_id], 'layihe/{id}/ferq' => [$project->id, $gap->ref], 'layihe/{id}/ferq/{ref}/movqe' => [$project->id, "c{$outside->root()}"], 'layihe/{id}/muqavile' => [$signed->id], 'layihe/{id}/muqavile/yeni' => [$won->id],
            'layihe/{id}/deyisiklik' => [$signed->id], 'deyisiklik/{id}' => [$change->id], 'kabinet/{id}/deyisiklik/{line}' => [$signed->id, $waits->id],
            'sifaris/{id}' => [$waiting->request_id], 'sifaris/{id}/material' => [$draft->request_id], 'satinalma/{id}' => [$order->id], 'qebul/{id}' => [$receipt->id], 'qebul/{id}/material' => [$draftReceipt->id], 'qebul/{id}/istifade/{line}' => [$draftReceipt->id, $come->id], 'kocurme/{id}' => [$offered->id],
            'hesabat/{id}' => [$report->id], 'hesabat/{id}/duzelis' => [$draftReport->id], 'hesabat/{id}/is' => [$draftReport->id], 'hesabat/{id}/material' => [$draftReport->id], 'hesabat/{id}/texnika' => [$draftReport->id],
            'invoys/{id}' => [$invoice->id], 'invoys/{id}/duzelis' => [$draftInvoice->id], 'invoys/{id}/material' => [$draftInvoice->id, $project->id], 'invoys/{id}/montaj' => [$draftInvoice->id, $project->id], 'invoys/{id}/bol' => [$packed->invoice_id, $packed->id], 'odenis/{id}' => [$payment->id], 'xerc/{id}' => [$expense->id], 'kassa/{form}' => ['kocurme'],
            'tapsiriq/{id}' => [$task->id], 'bildiris/{notice}' => [Notice::where('notifiable_id', $this->people['foreman']->id)->value('id')], 'emekdaslar' => [$this->people['foreman']->id], 'sifarisciler' => [$project->customer_id], 'techizatci' => [$this->supplier->id],
            'baxis/{id}' => [$visit->id], 'hazirliq/{id}' => [$preparation->id], 'hazirliq/sablonlar' => [PreparationTemplate::value('id')],
            'cizgi/{id}' => [$drawing->id, $volume->id], 'qrafik/{id}' => [$next->id], 'tender/{id}' => [$tender->id], 'teklif/{id}' => [$offer->id],
            'tesdiq/{id}' => [$question->id], 'tesdiq/{id}/duzelis' => [$draftQuestion->id], 'tesdiq/{id}/variant' => [$draftQuestion->id, $draftQuestion->options->sole()->id], 'kabinet/{id}/tesdiq/{line}' => [$project->id, $question->id],
            'usta/{id}' => [$deal->performer_id], 'razilasma/{id}' => [$gate->id], 'texnika/{id}' => [$machine->machine_id],
            'smeta/{id}' => [$estimate->id, 1], 'layihe/{id}/smeta/yeni' => [$tender->id], 'smeta/{id}/duzelis' => [$written->id], 'smeta/{id}/setir' => [$written->id, $written->lines()->sole()->id], 'smeta/yoxlama' => [$draftEstimate->id],
        ];
        // One stage waits for the manager and one for the director, and a whole sum is divided between a work and a building.
        foreach (['foreman', 'manager'] as $at => $who) {
            $this->switchTo($who)->post(route('deals.stage', [$gate->id, $gate->stages[$at]->id]), ['form_key' => $this->key()])->assertSessionHas('success');
        }
        $pay = $this->accrue($this->deal("Hasarçı {$number}", 'fixed', '300'), who: 'director');
        $this->post(route('accruals.divide', $pay->id), ['rows' => ["is{$line->id}" => '100', "bina{$other->site_id}" => '150'], 'version' => $this->versionOf(route('accruals.divide', $pay->id))])->assertSessionHas('success');
        $wall = $this->deal("Bənna {$number}", 'volume', '6', $other, ['starts_on' => $day(-$number)]);
        $this->fill($draftReport, [[$other, '1', [$wall->id => '1']]]);
        $this->places += ['hesablama/{id}' => [$pay->id], 'razilasma/{id}/hesabla' => [$deal->id], 'razilasma/{id}/bizimkiler' => [$deal->id]];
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
            $this->pressForward($change)->assertSessionHas('success');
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
        $this->changeEnded('back', $first, 'Bir də baxın', 'director')->assertSessionHas('success');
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
        $isNoNewDay = array_fill_keys(['reminded_on', 'tenders_on', 'warned_on', 'reports_on'], today()->format('Y-m-d'));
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
        foreach (['boru', 'usta', 'kərpic sifarişi', 'dünənki hesabat', 'laminatt'] as $text) {
            $this->switchTo('director')->withSession($isNoNewDay)->get(route('search', ['q' => $text]));
            $counts["search {$text}"] = ['director', end($this->asked)[1]];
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

    /** Everything that anybody does stands in the journal, and the card of a customer asks it for a few sign-ins. */
    public function test_the_last_sign_ins_are_found_without_reading_the_journal(): void
    {
        $opened = function (): int {
            $this->statements = [];
            $this->switchTo('director')->get(route('customers.edit', $this->project->customer_id))->assertOk()->assertSeeText('Son giriş');

            return end($this->asked)[1];
        };
        // The first visit also asks for the roles of the director.
        $opened();
        $few = $opened();
        $this->project->members()->attach(array_map(fn (int $number) => $this->person("nümayəndə{$number}", [Role::Customer])->id, range(1, 5)));
        $this->assertSame($few, $opened());

        $asked = array_values(array_filter(array_keys($this->statements), fn (string $sql) => str_contains($sql, 'log_entries')));
        $this->assertCount(1, $asked);
        // In a nearly empty table PostgreSQL reads all of it, unless it is told not to.
        $isLite = DB::getDriverName() === 'sqlite';
        $isLite || DB::statement('set local enable_seqscan to off');
        $plan = json_encode(DB::select(($isLite ? 'explain query plan ' : 'explain ').$asked[0], $this->statements[$asked[0]]));
        $this->assertStringContainsString($isLite ? 'SEARCH log_entries USING INDEX log_entries_sign_ins_index (user_id=?)' : 'using log_entries_sign_ins_index on log_entries', $plan);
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
            'the terms of a master, his price, a day and an accrual' => function () use ($line, &$deal): void {
                $deal = $this->deal('Elşən', 'fixed', '900', $line);
                $this->price($deal, '1000')->assertSessionHasNoErrors();
                $this->mark($deal, '2026-12-23');
                $this->accrue($deal);
                $this->confirmSalaries('2026-12-01');
                $this->leave($deal)->assertSessionHasNoErrors();
            },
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
        // Neither these figures of the panel nor what the customer has paid have anything to do with the stock.
        foreach ([route('panel.show', [$this->project->id, 'icra']), route('panel.show', [$this->project->id, 'gecikme']), route('summary.customers', ['layihe' => $this->project->id]), route('summary.costs', ['layihe' => $this->project->id, 'nov' => 'is'])] as $url) {
            $this->get($url)->assertOk();
            $this->assertNotContains('all', $counted, $url);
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

    /** After the contract a corrected file makes a request instead of a version: it is compared, written and shown without a question for every line. The pages of the project ask no more often when many changes are in force. */
    public function test_a_file_after_the_contract_and_the_changes_in_force_do_not_ask_the_database_more_often(): void
    {
        $counts = [];
        foreach ([1, 3, 9] as $length) {
            $this->project = $this->makeProject("Məktəb {$length}");
            $this->project->members()->attach(array_column($this->people, 'id'));
            $lines = array_map(fn (int $number) => $this->line((string) $number, '100', more: ['name' => "Boru {$number}"]), range(1, 4 * $length));
            [$more, $gone, $begun, $done] = array_chunk($lines, $length);
            $this->signed(['number' => "M-{$length}", 'amount' => (string) (8800 * $length), 'starts_on' => '2026-12-23']);
            $this->approve($this->reported([...array_map(fn (EstimateLine $line) => [$line, '40'], $begun), ...array_map(fn (EstimateLine $line) => [$line, '100'], $done)]))->assertSessionHasNoErrors();
            // Of the first there is more, the second are gone, of the third a part is done and of the fourth all of it. What is new stands in a building of its own as well.
            $row = fn (EstimateLine $line, string $quantity, array $says = []) => $this->row($line->seq, $line->name, $quantity, ['site' => $line->site->code, ...$says]);
            $rows = [...array_map(fn (EstimateLine $line) => $row($line, '140'), $more), ...array_map(fn (int $number) => $this->row((string) $number, "Qapı {$number}", '5', ['site' => $number % 2 ? 'B02' : 'B01', 'sale_price' => '30']), range(101, 100 + $length))];
            $url = route('estimates.compare', $lines[0]->estimate_id);
            $this->switchTo('estimator')->post(route('estimates.renew', $lines[0]->estimate_id), ['file' => $this->workbook($rows)])->assertSessionHasNoErrors();
            $this->get($url)->assertOk()->assertSee('Smetada qalan mövqelər: '.$length);
            $counts['the comparison'][] = end($this->asked)[1];
            $change = $this->changeFromFile($rows, $lines[0]->estimate);
            $counts['the request'][] = collect($this->asked)->last(fn (array $asked) => $asked[0] === 'POST smeta/{id}/yeni-versiya/muqayise')[1];
            $this->assertSame(4 * $length, $change->lines()->count());

            // As many are in force after that as the file is long.
            for ($number = 1; $number < $length; $number++) {
                $this->changeInForce($more[0], '1');
            }
            $this->changeApproved($change);
            // The same file once more, now with other names and prices: it is a version, and what is done stays in it.
            $this->switchTo('estimator')->post(route('estimates.renew', $lines[0]->estimate_id), ['file' => $this->workbook([...array_map(fn (EstimateLine $line) => $row($line->refresh(), qty($line->quantity), ['labor_price' => '6']), $more), ...array_map(fn (EstimateLine $line) => $row($line, '5', ['labor_price' => '6', 'sale_price' => '30']), $lines[0]->estimate->lines()->with('site')->where('name', 'like', 'Qapı%')->get()->all())])]);
            $this->get($url)->assertOk()->assertSee('Smetada qalan mövqelər: '.(2 * $length));
            $counts['the comparison of a version'][] = end($this->asked)[1];
            $this->post($url, ['action' => 'save', 'version' => $this->versionOf($url)])->assertSessionHasNoErrors()->assertSessionHas('success');
            $counts['the version'][] = end($this->asked)[1];
            foreach (['projects.show', 'projects.edit', 'contracts.show', 'contracts.edit', 'changes', 'schedule', 'cabinet.show'] as $page) {
                $this->switchTo('director')->get(route($page, $this->project->id))->assertOk();
                $counts[$page][] = end($this->asked)[1];
            }
            $this->get(route('estimates.show', $lines[0]->estimate_id))->assertOk();
            $counts['the estimate'][] = end($this->asked)[1];
        }
        foreach ($counts as $what => [, $short, $long]) {
            $this->assertSame($short, $long, $what);
        }
    }
}
