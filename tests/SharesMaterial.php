<?php

namespace Tests;

use App\Models\DailyReport;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequestLine;
use App\Models\Notice;
use App\Models\Receipt;
use App\Models\ScheduleTask;
use App\Models\StockMovement;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\WorkMaterial;
use App\Support\Supply\Handed;
use App\Support\Supply\Kept;
use Illuminate\Testing\TestResponse;

/** Two buildings that share the cement of the general area: who asks for it, for whom it is kept, handed out and lost, and what the schedule makes of that. */
trait SharesMaterial
{
    use ChecksSchedule {
        ChecksSchedule::setUp as prepareSchedule;
    }

    protected EstimateLine $cement;

    protected function setUp(): void
    {
        $this->prepareSchedule();
        $this->cement = $this->line('1', '1000', 'UM', ['kind' => 'material', 'name' => 'Sement', 'unit' => 'kisə']);
        foreach (['B01', 'B02'] as $code) {
            $this->line('9', '1000', $code, ['name' => 'Hörgü', 'kind' => 'work', 'unit' => 'm³']);
        }
        $this->project = $this->project->fresh();
    }

    protected function site(string $code): int
    {
        return $this->project->sites()->where('code', $code)->sole()->id;
    }

    protected function wall(string $code): EstimateLine
    {
        return EstimateLine::with(['site', 'estimate'])->where('seq', '9')->where('site_id', $this->site($code))->sole();
    }

    /** Another project, in which nobody is asked for which building something is. */
    protected function withOneBuilding(): void
    {
        $this->project = $this->makeProject('Bir binalı layihə');
        $this->project->members()->attach(array_column($this->people, 'id'));
        $this->cement = $this->line('1', '1000', 'UM', ['kind' => 'material', 'name' => 'Sement', 'unit' => 'kisə']);
        $this->line('9', '1000', 'B01', ['name' => 'Hörgü', 'kind' => 'work', 'unit' => 'm³']);
        $this->project = $this->project->fresh();
    }

    /** A second or a third time the same material is asked for only with a reason. */
    protected function forSite(?string $code): array
    {
        return ['for_site_id' => $code === null ? 'none' : $this->site($code), 'excess_reason' => 'Yenə lazımdır'];
    }

    protected function issue(string $code, string $quantity, array $more = [], EstimateLine|ExtraMaterial|null $item = null): TestResponse
    {
        return $this->move($item ?? $this->cement, 'ver', $quantity, ['for_site_id' => $code === '' ? 'none' : $this->site($code), ...$more])->assertSessionHasNoErrors();
    }

    protected function back(string $code, string $quantity, array $more = [], EstimateLine|ExtraMaterial|null $item = null): TestResponse
    {
        return $this->move($item ?? $this->cement, 'qaytar', $quantity, ['for_site_id' => $code === '' ? 'none' : $this->site($code), ...$more]);
    }

    /** @return array<string, string> what lies on the site for whom */
    protected function held(EstimateLine|ExtraMaterial|null $item = null): array
    {
        $handed = Handed::ofItem($item ?? $this->cement, $this->project->id);

        return ['B01' => qty($handed->held($this->site('B01'))), 'B02' => qty($handed->held($this->site('B02'))), '' => qty($handed->held(null))];
    }

    /** @return list<string> in the store, kept for B01, for B02, free */
    protected function kept(EstimateLine|ExtraMaterial|null $item = null): array
    {
        $kept = Kept::ofItem($item ?? $this->cement, $this->project->id);

        return array_map(fn ($number) => qty($number), [$kept->stock->at('stock'), $kept->forSite($this->site('B01')), $kept->forSite($this->site('B02')), $kept->free()]);
    }

    protected function claim(MaterialRequestLine $line): string
    {
        return qty(Kept::ofLines([$line->id])[$line->id] ?? 0);
    }

    protected function toBuy(string $code, string $quantity, EstimateLine|ExtraMaterial|null $item = null): MaterialRequestLine
    {
        $this->decide($line = $this->ask($item ?? $this->cement, $quantity, $this->forSite($code)), '0')->assertSessionHasNoErrors();

        return $line;
    }

    protected function comes($order, string $quantity): Receipt
    {
        $this->postReceipt($receipt = $this->startReceipt($order), [$quantity], ['confirm_over' => '1'])->assertSessionHasNoErrors();

        return $receipt->refresh();
    }

    protected function toSupplier(Receipt $receipt, string $quantity, EstimateLine|ExtraMaterial|null $item = null): TestResponse
    {
        return $this->move($item ?? $this->cement, 'techizatciya', $quantity, ['receipt_line_id' => $receipt->lines()->first()->id, 'reason' => 'Zay']);
    }

    protected function undo(?StockMovement $movement = null): TestResponse
    {
        $movement ??= StockMovement::latest('id')->first();

        return $this->switchTo('storekeeper')->post(route('stock.reverse', $movement->id), ['reason' => 'Səhv yazılıb']);
    }

    /** Written, sent and approved. The foreman writes one report a day for a building. */
    protected function day(string $code, array $works, array $materials = [], int $daysAgo = 0, string $who = 'foreman'): DailyReport
    {
        $this->fill($report = $this->report($who, $code, ['work_date' => today()->subDays($daysAgo)->format('Y-m-d')]), $works, $materials);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->approve($report->refresh(), $who === 'manager' ? 'director' : 'manager')->assertSessionHasNoErrors();
        $this->assertSame('approved', $report->refresh()->status);

        return $report;
    }

    /** The report was wrong. @param callable(DailyReport): void $change */
    protected function correctReport(DailyReport $report, callable $change): DailyReport
    {
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Səhv yazmışam'])->assertSessionHasNoErrors();
        $new = DailyReport::where('corrects_id', $report->id)->latest('id')->firstOrFail();
        $change($new);
        $this->post(route('reports.send', $new->id))->assertSessionHasNoErrors();
        $this->approve($new->refresh())->assertSessionHasNoErrors();
        $this->assertSame('approved', $new->refresh()->status);

        return $new;
    }

    /** A work of this building that needs so much of the material by its first day. */
    protected function needing(string $site, string $quantity, string $from, string $seq = '2', EstimateLine|ExtraMaterial|null $item = null, string $days = '3', int $length = 5): ScheduleTask
    {
        $task = $this->inForce($this->work($seq, $quantity, $site, ['name' => "Bünövrə {$site}", 'unit' => 'm³']), $quantity, $from, date('Y-m-d', strtotime("{$from} +{$length} days")));
        $this->putMaterial($task, $item ?? $this->cement, ['quantity' => $quantity, 'delivery_days' => $days])->assertSessionHasNoErrors();

        return $task;
    }

    /** @return ?list<string> needed, here, on its way, missing. Null: it needs nothing */
    protected function given(ScheduleTask $task): ?array
    {
        $need = (new Schedule($this->project->fresh()))->materials()->first(fn (WorkMaterial $need) => $need->work->task->id === $task->id);

        return $need ? array_map(fn ($number) => qty($number), [$need->needed, $need->here, $need->coming->plus($need->delayed), $need->missing]) : null;
    }

    /** @return list<string> what the buyer is told to buy */
    protected function toldToBuy(string $who = 'buyer'): array
    {
        return array_values(array_filter($this->told($who), fn (string $text) => str_starts_with($text, 'purchase')));
    }

    /** Kept by hand. @param array<string, string> $wanted by building */
    protected function putAside(array $wanted): TestResponse
    {
        $version = $this->switchTo('storekeeper')->versionOf($url = route('stock.reserve', [$this->project->id, $this->cement->ref()]));
        $kept = [];
        foreach ($wanted as $code => $quantity) {
            $kept[$this->site($code)] = $quantity;
        }

        return $this->post($url, ['kept' => ['company' => $kept], 'reason' => 'Qrafik', 'version' => $version, 'form_key' => $this->key()]);
    }

    protected function cancelReceipt(Receipt $receipt): TestResponse
    {
        return $this->switchTo('storekeeper')->post(route('receipts.cancel', $receipt->id), ['reason' => 'Səhv qaimə']);
    }

    /** Written off in the store, from what is kept for this building or from what is there for everybody. */
    protected function lose(EstimateLine|ExtraMaterial $item, string $quantity, ?string $code = null): StockMovement
    {
        $this->move($item, 'silinme', $quantity, ['place' => $code === null ? 'stock' : "stock:{$this->site($code)}", 'reason' => 'Sınıb', 'sure' => '1'])->assertSessionHasNoErrors();

        return StockMovement::where('kind', 'write_off')->whereNull('reverses_id')->latest('id')->firstOrFail();
    }

    /** One request with several materials. @param list<array{EstimateLine|ExtraMaterial, string}> $rows @return list<MaterialRequestLine> */
    protected function asks(array $rows): array
    {
        [$request, $lines] = [null, []];
        foreach ($rows as [$item, $quantity]) {
            $form = $this->requestForm($item, $quantity);
            $this->switchTo('foreman')->post($request ? route('requests.line', $request) : route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors();
            $lines[] = $line = MaterialRequestLine::where('form_key', $form['form_key'])->sole();
            $request = $line->request_id;
        }
        $this->post(route('requests.send', $request))->assertSessionHasNoErrors();

        return array_map(fn (MaterialRequestLine $line) => $line->refresh(), $lines);
    }

    /** @return list<string> what this person has not read yet, of this kind or of all */
    protected function unread(string $who, ?string $type = null): array
    {
        return Notice::for($this->people[$who])->when($type, fn ($query) => $query->where('type', $type))->whereNull('read_at')->orderBy('id')->get()->map(fn (Notice $notice) => str_replace("\u{00A0}", ' ', $notice->data['text']))->all();
    }

    /** @param array<string, string> $uses by building */
    protected function pour(Receipt $receipt, string $quantity, array $uses): Receipt
    {
        $line = $receipt->lines()->sole();
        $this->post(route('receipts.save', $receipt->id), ['action' => "uses-{$line->id}", 'lines' => [$line->id => ['quantity' => $quantity]]]);
        $this->post(route('receipts.uses', [$receipt->id, $line->id]), ['rows' => collect($uses)->mapWithKeys(fn (string $some, string $code) => [$this->site($code) => $some])->all()])->assertSessionHasNoErrors();
        $this->post(route('receipts.save', $receipt->id), ['action' => 'post', 'confirm_over' => '1', 'lines' => [$line->id => ['quantity' => $quantity, 'uses' => $line->refresh()->usesMark()]]])->assertSessionHas('success');

        return $receipt->refresh();
    }
}
