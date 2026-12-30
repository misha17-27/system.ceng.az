<?php

namespace App\Support\Drawing;

use App\Models\Difference;
use App\Models\DrawingLine;
use App\Models\EstimateLine;
use App\Models\Site;
use App\Support\Supply\Need;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/** One difference between the drawings and the estimate, counted anew every time it is looked at. What was decided about it is in App\Models\Difference. */
class Gap
{
    public const KINDS = [
        'missing' => 'Smetada yoxdur', 'quantity' => 'Həcm fərqlidir', 'unit' => 'Ölçü vahidi fərqlidir', 'unread' => 'Həcm oxunmur', 'part' => 'Başqa işin tərkibindədir',
        // The drawings and the estimate say the same.
        'none' => 'Uyğundur',
    ];

    public const STATES = ['undecided' => 'Qərar gözləyir', 'changed' => 'Yenidən yoxlanmalıdır', 'late' => 'Vaxtı keçib', 'none' => 'Uyğundur', ...Difference::DECISIONS];

    /** How it is called in addresses: "s" and a line of the estimate, "c" and a line of a drawing, or "d" and a decision about it. The first two are also its own name. */
    public const REF = '[scd][0-9]{1,15}';

    /** Said when something is ordered because of a difference that is not what it was any more. */
    public const CHANGED = 'Bu fərq üzrə rəqəmlər və ya qərar dəyişib. Sifarişdən əvvəl ona yenidən baxın.';

    /** What a decision is about. When any of this changes, somebody has to look at it again. */
    private const FACTS = ['kind', 'site_id', 'name', 'drawn', 'planned', 'unit'];

    /** Since it was decided that the estimate does not have it, the estimate has got something that is called the same, and nobody has said yet whether that is it. Filled in by DrawingCheck. */
    public bool $hasCome = false;

    /**
     * @param  Collection<int, DrawingLine>  $sources
     * @param  ?EstimateLine  $line  what it is compared with, or the work it is a part of
     * @param  ?BigDecimal  $drawn  everything the drawings have, in the unit of the estimate; null while that is not known
     * @param  Collection<int, Difference>  $history  the last decision first, filled in by DrawingCheck
     * @param  ?BigDecimal  $besides  how much of it stands in lines that go on with this one at another price, see DrawingCheck::kin()
     */
    public function __construct(
        public readonly string $ref,
        public readonly string $kind,
        public readonly Collection $sources,
        public readonly ?EstimateLine $line,
        public readonly ?BigDecimal $drawn,
        public readonly Collection $history = new Collection,
        private readonly ?BigDecimal $besides = null,
    ) {}

    public function ref(): string
    {
        return $this->ref;
    }

    /** It is about something that is no line of the estimate. */
    public function isOutside(): bool
    {
        return $this->ref[0] === 'c';
    }

    /** It was not read from a drawing: somebody has seen it on the site. */
    public function isFromVisit(): bool
    {
        return $this->sources->first()?->drawing->isVisit() ?? false;
    }

    public function name(): string
    {
        return $this->isOutside() ? $this->sources->first()->name : $this->line->name;
    }

    public function site(): Site
    {
        return $this->isOutside() ? $this->sources->first()->site : $this->line->site;
    }

    /** In front of the name: the code of the line, or only the building when there is none. */
    public function code(): string
    {
        return $this->isOutside() ? $this->site()->code : $this->line->code();
    }

    public function unit(): string
    {
        return $this->isOutside() ? $this->sources->first()->unit : $this->line->unit;
    }

    public function isIn(string $unit): bool
    {
        return Text::plain($this->unit()) === Text::plain($unit);
    }

    public function title(): string
    {
        return "{$this->code()} {$this->name()}";
    }

    /**
     * Everything that it may be called in a drawing, as DrawingLine::material(): a line of the estimate by its name alone, or with its mark.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return $this->isOutside() ? [$this->sources->first()->material()] : array_map(fn (string $name) => "{$name}\n".Text::plain($this->line->unit), EstimateLine::calls($this->line));
    }

    /** @return list<int> its lines in the drawings, by the version where they were written first */
    public function roots(): array
    {
        return $this->sources->map(fn (DrawingLine $line) => $line->root())->values()->all();
    }

    public function planned(): ?BigDecimal
    {
        return $this->isOutside() ? null : $this->line->plan();
    }

    /** The same with what goes on with this line at another price: the drawings know nothing of prices. */
    public function inEstimate(): ?BigDecimal
    {
        return $this->planned()?->plus($this->besides ?? 0);
    }

    /** How much the drawings have more than the estimate, or less. */
    public function more(): ?BigDecimal
    {
        return match ($this->kind) {
            'missing' => $this->drawn,
            'quantity' => $this->drawn->minus($this->inEstimate()),
            default => null,
        };
    }

    /** How much of it somebody has to provide in addition to the estimate. A part of a work has its price there, but not its quantity. */
    public function lacking(): ?BigDecimal
    {
        return $this->kind === 'part' ? $this->drawn : $this->more();
    }

    /** The difference in the prices that the customer pays. */
    public function sale(): ?BigDecimal
    {
        return $this->kind === 'quantity' ? $this->line->saleOf($this->more()) : null;
    }

    /** The same in the purchase and labour prices of the estimate. */
    public function countedCost(): ?BigDecimal
    {
        return $this->kind === 'quantity' ? $this->line->costOf($this->more()) : null;
    }

    /** What it probably costs the company: as somebody has written, otherwise as it is counted. Null when that is not known. */
    public function cost(): ?BigDecimal
    {
        // The work that it is a part of has its price already.
        if ($this->kind === 'part') {
            return BigDecimal::zero();
        }
        $typed = $this->isChanged() ? null : $this->last()?->cost;

        return $typed === null ? $this->countedCost() : BigDecimal::of($typed);
    }

    public function last(): ?Difference
    {
        return $this->history->first();
    }

    public function facts(): array
    {
        // A line of the estimate with another mark is another pipe.
        $name = $this->isOutside() ? $this->name() : EstimateLine::marked($this->line->name, $this->line->spec);

        return array_combine(self::FACTS, [$this->kind, $this->site()->id, $name, $this->drawn?->__toString(), $this->inEstimate()?->toScale(4)->__toString(), $this->unit()]);
    }

    /** Another way of writing the same name or unit is no change. */
    public function isChanged(): bool
    {
        $plain = fn (array $facts) => [...$facts, 'name' => Text::plain($facts['name']), 'unit' => Text::plain($facts['unit'])];

        return $this->last() !== null && ($this->hasCome || $plain($this->last()->only(self::FACTS)) !== $plain($this->facts()));
    }

    public function isOpen(): bool
    {
        return $this->kind !== 'none' && ($this->last() === null || $this->isChanged() || $this->last()->decision === Difference::OPEN);
    }

    public function isLate(): bool
    {
        return ($this->last()?->due_on?->isBefore(today()) ?? false) && $this->isOpen();
    }

    public function state(): string
    {
        return match (true) {
            $this->kind === 'none' => 'none',
            $this->last() === null => 'undecided',
            $this->isChanged() => 'changed',
            $this->isLate() => 'late',
            default => $this->last()->decision,
        };
    }

    /** @return array<string, string> what can be decided about it */
    public function decisions(): array
    {
        return match (true) {
            $this->kind === 'none' => [],
            $this->kind === 'part' => array_intersect_key(Difference::DECISIONS, ['included' => 0]),
            $this->isUnknown() => array_intersect_key(Difference::DECISIONS, [Difference::OPEN => 0]),
            default => Difference::DECISIONS,
        };
    }

    /** Until it is known how much there is, nobody knows whether there is a difference at all, or how large it is. */
    public function isUnknown(): bool
    {
        return $this->drawn === null;
    }

    /** In one line: what is there and what is not. */
    public function summary(): string
    {
        $drawn = ($this->isFromVisit() ? 'baxışda ' : 'cizgidə ').($this->drawn === null ? $this->sources->map(fn (DrawingLine $line) => $line->said())->implode(' + ') : qty($this->drawn)." {$this->unit()}");

        return match (true) {
            $this->kind === 'part' => "{$this->line->code()} {$this->line->name} işinin tərkibindədir, {$drawn}",
            $this->isOutside() => "Smetada yoxdur, {$drawn}",
            default => 'Smetada '.qty($this->inEstimate())." {$this->unit()}, {$drawn}",
        };
    }

    /** What the person who answers for it reads in the notification. */
    public function notice(): string
    {
        return "{$this->title()}. {$this->summary()}. Son tarix: {$this->last()->due_on->format('d.m.Y')}";
    }

    /** Where it was taken from: every document with its version and sheet. */
    public function source(): string
    {
        return $this->sources->map(fn (DrawingLine $line) => $line->source())->unique()->implode('; ');
    }

    /**
     * Units of the drawings that are not the unit of the estimate, and so many of them that make so many of that one, as far as this is confirmed.
     *
     * @return list<array{string, ?string, ?string}>
     */
    public function units(): array
    {
        if ($this->isOutside()) {
            return [];
        }

        return $this->sources->reject(fn (DrawingLine $line) => $line->isIn($this->unit()))->groupBy(fn (DrawingLine $line) => Text::plain($line->unit))->map(function (Collection $lines) {
            $known = $lines->contains(fn (DrawingLine $line) => $line->factorTo($this->unit()) === null) ? null : $lines->first();

            return [$lines->first()->unit, $known?->per, $known?->factor];
        })->values()->all();
    }

    /** What the drawings need more than the estimate has, once it is decided that the company provides it. */
    public function isShortage(): bool
    {
        return $this->isProvided(...Difference::PROVIDED);
    }

    /** It was, and since then the numbers have changed. Until somebody has looked at it again, nothing more is asked for, but what was asked for is still needed: as much as the drawings have today. */
    public function wasShortage(): bool
    {
        return $this->isChanged() && ! $this->hasCome && $this->isNeededFor(...Difference::PROVIDED);
    }

    /** It was a shortage, and now nobody can say how much of it is needed: the drawing does not tell the volume any more, or the estimate has got something of that name and nobody has said yet whether that is it. */
    public function isUnclear(): bool
    {
        return $this->isChanged() && ($this->hasCome || $this->isUnknown()) && in_array($this->last()->decision, Difference::PROVIDED, true) && ! $this->isFromVisit();
    }

    /** The same, but the customer provides it. */
    public function isCustomers(): bool
    {
        return $this->isProvided(Difference::CUSTOMER);
    }

    private function isProvided(string ...$decisions): bool
    {
        return ! $this->isOpen() && $this->isNeededFor(...$decisions);
    }

    /** Work is not bought, and on the site it is work that is found. */
    private function isNeededFor(string ...$decisions): bool
    {
        return in_array($this->last()?->decision, $decisions, true) && ! $this->isFromVisit() && ($this->lacking()?->isPositive() ?? false) && ($this->isOutside() || $this->line->kind !== 'work');
    }

    /**
     * How much of it is still to be asked for.
     *
     * @param  Need  $need  what is there, on its way or asked for already
     */
    public function toOrder(Need $need): BigDecimal
    {
        return BigDecimal::max(BigDecimal::min(($need->total() ?? $this->lacking())->minus($need->covered()), $this->lacking()), 0);
    }

    /** A mark of what the person has looked at: the numbers, where each of them comes from, and what was decided so far. */
    public function mark(): string
    {
        return seen([$this->ref, $this->facts(), $this->last()?->id, $this->hasCome, $this->sources->map(fn (DrawingLine $line) => $line->only(['id', 'name', 'unit', 'quantity', 'place', 'per', 'factor', 'factor_unit']))->all()]);
    }
}
