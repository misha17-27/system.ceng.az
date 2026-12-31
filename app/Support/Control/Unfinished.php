<?php

namespace App\Support\Control;

use App\Models\Approval;
use App\Models\Change;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\Invoice;
use App\Models\MaterialRequest;
use App\Models\Performer;
use App\Models\Preparation;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\Receipt;
use App\Models\Task;
use App\Models\Transfer;
use App\Models\User;
use App\Support\Change\Unagreed;
use App\Support\Labour\Machines;
use App\Support\Labour\Salary;
use App\Support\Labour\Undone;
use App\Support\Money\Coverage;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Kept;
use App\Support\Supply\Supply;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What is not finished and not paid in a project, before it is handed over or closed. Most of it cannot be done in a closed project any more; money can still be paid.
 * In a big project it takes a while to find out, so only the page of the closing asks for it.
 */
class Unfinished
{
    /** @var array<string, object{name: string, hint: ?string, url: ?string, count: int, ids: list<int|string>}> "hint": who or what it is about and what to do, where the page behind it does not say so at once */
    public readonly array $open;

    /** @var array<string, object{name: string, url: ?string, sum: BigDecimal, isSeen: bool}> "isSeen": whether this person may read the sum */
    public readonly array $owed;

    private readonly Sums $sums;

    public function __construct(private readonly Project $project, private readonly User $user)
    {
        $this->sums = new Sums([$project->id]);
        $this->open = array_filter($this->readOpen(), fn (object $row) => $row->ids !== []);
        $this->owed = array_filter($this->readOwed(), fn (object $row) => $row->sum->isPositive());
    }

    private function readOpen(): array
    {
        [$id, $code] = [$this->project->id, $this->project->code];
        $row = self::row(...);
        $of = fn (Builder $query) => $query->where('project_id', $id)->orderBy('id')->toBase()->pluck('id');
        $stock = Supply::amounts($id);
        $unbilled = array_filter(Coverage::load([$id]), fn (Coverage $goods) => array_filter($goods->open, fn (BigDecimal $rest) => $rest->isPositive()) !== []);

        return [
            // Before a building is handed over its defects are given out as tasks, so these come first.
            'tasks' => $row('Açıq tapşırıqlar', $of(Task::open()), route('tasks', ['layihe' => $id])),
            'reports' => $row('Təsdiq gözləyən gündəlik hesabatlar', $of(DailyReport::where('status', 'sent')), route('reports', $id)),
            'drafts' => $row('Göndərilməmiş qaralamalar', [...$of(DailyReport::whereIn('status', DailyReport::OPEN))->map(fn (int $one) => "r{$one}"), ...$of(MaterialRequest::where('status', 'draft'))->map(fn (int $one) => "m{$one}"), ...$of(Receipt::whereNull('posted_at'))->map(fn (int $one) => "q{$one}"),
                ...$of(PurchaseOrder::where('status', 'draft'))->map(fn (int $one) => "s{$one}"), ...Invoice::where('status', 'draft')->whereHas('lines', fn (Builder $lines) => $lines->where('project_id', $id))->orderBy('id')->pluck('id')->map(fn (int $one) => "i{$one}")]),
            'orders' => $row('Təchizatçıdan hələ tam gəlməyən sifarişlər', $of(PurchaseOrder::whereIn('status', PurchaseOrder::OPEN)), $this->user->seesPurchases() ? route('purchases', ['q' => $code]) : null),
            // Two suppliers may have brought the same material.
            'unbilled' => $row('Gəlib, amma invoysu olmayan materiallar', collect($unbilled)->keys()->map(fn (string $key) => Str::afterLast($key, '.'))->unique()),
            // Whoever has asked for it still waits. What is only put aside for a building waits for nobody.
            'claims' => $row('Sifarişlər üçün ayrılıb, sahəyə verilməyən materiallar', array_keys(array_filter(Kept::of($id, $stock, isWhole: true), fn (Kept $item) => $item->claims() !== []))),
            'stock' => $row('Anbarda və sahədə qalan materiallar', array_keys(array_filter($stock, fn (ItemStock $item) => $item->onHand()->isPositive())), route('stock', $id)),
            'transfers' => $row('Təsdiq gözləyən köçürmələr', $of(Transfer::where('status', 'waiting')), route('transfers', $id)),
            'requests' => $row('Açıq material sifarişləri', $of(MaterialRequest::whereIn('status', MaterialRequest::OPEN)), route('requests', $id)),
            ...$this->undone(), ...$this->unpaidDays(), 'machines' => $this->machines(),
            'preparations' => $row('Açıq hazırlıq işləri', $of(Preparation::open()), route('preparations', $id)),
            // Without a contract there is nothing that anybody could have agreed to.
            'unagreed' => $row('Razılaşdırılmamış iş və material', $this->project->contract ? (new Unagreed($this->project))->rows->map(fn (object $one) => $one->source ?? $one->title) : [], route('changes', $id)),
            // These two are taken back when the project is closed: nobody can answer them any more.
            'questions' => $row('Sifarişçinin cavab vermədiyi sorğular. Layihə bağlananda geri götürüləcək', $of(Approval::where('status', 'sent')), route('approvals', $id)),
            'changes' => $row('Qərar verilməyən dəyişiklik sorğuları. Layihə bağlananda geri götürüləcək', $of(Change::open()), route('changes', $id)),
        ];
    }

    private static function row(string $name, iterable $ids, ?string $url = null, ?string $hint = null): object
    {
        return (object) ['name' => $name, 'hint' => $hint, 'url' => $url, 'ids' => $ids = collect($ids)->values()->all(), 'count' => count($ids)];
    }

    /**
     * "Nə etmək lazımdır" on the page of the masters shows only what this person can put right himself. Of the rest it is said here whose it is, and the row leads to where he can read about it.
     *
     * @return array<string, object>
     */
    private function undone(): array
    {
        return Undone::of($this->project, $this->sums->wages())->groupBy('kind')->map(function (Collection $some, string $kind) {
            $mine = $some->filter(fn (Undone $one) => $one->isDoneBy($this->user));
            $others = $mine->count() < $some->count() && isset(Undone::OTHERS[$kind]) ? '. '.Undone::OTHERS[$kind] : '';

            // The name says how much of it there is, so it belongs to what the person has read.
            return self::row(Undone::KINDS[$kind], $some->map(fn (Undone $one) => "{$one->key} {$one->name}"), $mine->isEmpty() ? $some[0]->url($this->user) : route('deals', $this->project->id).'#ne-etmeli', Text::some($some->pluck('name')->all(), 5).$others);
        })->all();
    }

    /**
     * Whoever is paid by the month or by the day and still works there today. Closing the project ends his work as well, and then nobody can confirm the days of this month any more.
     *
     * @return array<string, object>
     */
    private function unpaidDays(): array
    {
        $today = today()->format('Y-m-d');
        // Whoever has left before has a month that is over, see Undone.
        $rows = array_filter(Salary::of($this->project->id, today()), fn (object $row) => $row->accrual === null && $row->days->isPositive() && $row->from <= $today && ($row->deal->ends_on === null || substr($row->deal->ends_on, 0, 10) >= $today));
        $names = $rows === [] ? [] : Performer::whereIntegerInRaw('id', array_map(fn (object $row) => $row->deal->performer_id, $rows))->orderBy('id')->pluck('name', 'id')->all();
        // Whose last day is today has left already: his days can be confirmed at once.
        [$leaving, $working] = collect($rows)->partition(fn (object $row) => $row->deal->ends_on !== null && substr($row->deal->ends_on, 0, 10) === $today)->map(fn (Collection $some) => array_intersect_key($names, $some->keyBy(fn (object $row) => $row->deal->performer_id)->all()));
        $row = fn (array $names, string $url, string $what) => self::row('Bu ayın maaşı hələ təsdiqlənməyib', array_keys($names), $url, Text::some(array_values($names), 5).". {$what}");

        return [
            'leaving' => $row($leaving, route('salaries', [$this->project->id, 'ay' => substr($today, 0, 7)]), 'Günlərini təsdiqləyin.'),
            'working' => $row($working, route('deals', $this->project->id), 'Əvvəlcə “İşdən çıxıb” yazın və günlərini təsdiqləyin.'),
        ];
    }

    /** The machines that nobody has written off yet. Otherwise they leave with the closing, see Deals::closeAll(), whenever they have really left. */
    private function machines(): object
    {
        $here = Machines::here($this->project->id);

        return self::row('Texnika hələ ərazidədir', $here->pluck('id'), route('deals', $this->project->id).'#texnika', Text::some($here->map(fn (Deal $deal) => $deal->machine->title())->all(), 5).'. Gedibsə, əvvəlcə “Getdi” düyməsini basın.');
    }

    private function readOwed(): array
    {
        [$user, $id, $money] = [$this->user, $this->project->id, new ProjectMoney($this->project, $this->sums)];
        $row = fn (string $name, ?BigDecimal $sum, bool $isSeen, string $url) => (object) ['name' => $name, 'sum' => $sum ?? BigDecimal::zero(), 'isSeen' => $isSeen, 'url' => $isSeen ? $url : null];
        $statement = route('summary.statement', ['layihe' => $id]);

        return [
            'suppliers' => $row('Təchizatçılara borc', $money->parts['suppliers']->debt, $user->seesCash(), $statement),
            'performers' => $row('Ustalara və texnikaya borc', $money->parts['performers']->debt, $user->seesWages(), $statement),
            'expenses' => $row('Ödənilməmiş xərclər', $money->parts['expenses']->debt, $user->seesCash(), $statement),
            'customer' => $row('Müqavilə üzrə qalan məbləğ', $money->settled()->rest, $user->seesSettlements(), route('summary.customers', ['layihe' => $id])),
        ];
    }

    public function isNothing(): bool
    {
        return $this->open === [] && $this->owed === [];
    }

    /** What the person has seen: whatever has come, gone or changed since makes another mark, and so does a handover that was taken back. The sums are in it, and nobody can find them out from it, see seen(). */
    public function mark(): string
    {
        return seen([$this->project->status, array_map(fn (object $row) => $row->ids, $this->open), array_map(fn (object $row) => (string) $row->sum, $this->owed)]);
    }

    /** For the journal, without sums. */
    public function summary(): string
    {
        return implode(', ', [...array_map(fn (object $row) => mb_lcfirst($row->name).": {$row->count}", $this->open), ...array_map(fn (object $row) => mb_lcfirst($row->name), $this->owed)]);
    }
}
