<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The terms of one master, crew or contractor in one project: what he does, in which days, and how the pay is counted. The price stands apart, because it may change from a day on, see DealRate.
 * The terms of a machine are those of whoever rents it out, and their days are the days on which it stands there. A machine of the company itself has nobody who is paid, so it has neither a performer nor a price.
 */
class Deal extends Model
{
    public const KINDS = ['month' => 'Aylıq maaş', 'day' => 'Günlük', 'volume' => 'Həcm üzrə', 'hour' => 'Saat', 'shift' => 'Gün', 'trip' => 'Reys', 'fixed' => 'Bütün iş üçün (götürə)'];

    /** What the time of a machine is written in, by how it is paid. For a whole sum the hours are only there to know them. */
    public const OF_MACHINES = ['hour' => 'saat', 'shift' => 'gün', 'trip' => 'reys', 'fixed' => 'saat'];

    /** What the price of a machine may hold already. For each there is a column "with_…", and an expense may be about the same, see ExpenseCategory. */
    public const INCLUDED = ['fuel' => 'Yanacaq', 'operator' => 'Operator', 'transport' => 'Nəqliyyat'];

    /** Written at the gate: nobody has said yet how he is paid. */
    public const UNKNOWN = 'Şərtlər yazılmayıb';

    /** What the box of the price is called. */
    public const PRICES = [
        'month' => 'Aylıq maaş', 'day' => 'Bir günün haqqı', 'volume' => 'Bir vahidin qiyməti', 'hour' => 'Bir saatın qiyməti', 'shift' => 'Bir günün qiyməti', 'trip' => 'Bir reysin qiyməti', 'fixed' => 'Bütün işin məbləği',
    ];

    /** Paid for the time he was there. On one day nobody has two of these in a project. */
    public const TIME = ['month', 'day'];

    /** Paid for a work, and that may be a line of the estimate. */
    public const WORK = ['volume', 'fixed'];

    /** Paid for as much as there is of something: a quantity is written by hand, and the pay is that many times the price. */
    public const COUNTED = ['volume', 'hour', 'shift', 'trip'];

    /** What the quantity of an accrual is. A whole sum has none. */
    public const QUANTITIES = ['month' => 'Gün', 'day' => 'Gün', 'volume' => 'Həcm', 'hour' => 'Saat', 'shift' => 'Gün', 'trip' => 'Reys'];

    /** How somebody is asked for the time of a machine. */
    public const TIMES = ['hour' => 'Neçə saat işləyib?', 'shift' => 'Neçə gün işləyib?', 'trip' => 'Neçə reys edib?', 'fixed' => 'Neçə saat işləyib?'];

    public const MONTH_RULES = ['workdays' => 'İş günləri üzrə', 'calendar' => 'Təqvim üzrə'];

    /** A building may be missing: he works in the whole project. */
    public const EVERYWHERE = 'Bütün layihə';

    /** What work() and said() need of a list of them. */
    public const NAMED = ['performer', 'line.site', 'machine'];

    protected $fillable = [
        'project_id', 'performer_id', 'site_id', 'responsible_id', 'starts_on', 'ends_on', 'kind', 'title', 'estimate_line_id', 'unit', 'quantity', 'settled_quantity', 'month_rule', 'user_id', 'form_key',
        'machine_id', 'came_time', 'gone_time', 'operator', 'with_fuel', 'with_operator', 'with_transport',
    ];

    protected $attributes = ['settled_quantity' => '0'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date', 'ends_on' => 'date', 'quantity' => 'decimal:4', 'settled_quantity' => 'decimal:4', 'responsible_id' => 'integer', 'site_id' => 'integer', 'job_id' => 'integer',
            'machine_id' => 'integer', 'with_fuel' => 'boolean', 'with_operator' => 'boolean', 'with_transport' => 'boolean',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function performer(): BelongsTo
    {
        return $this->belongsTo(Performer::class);
    }

    /** Null for everybody who works there himself. */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id');
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class, 'estimate_line_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The prices that count, the first of them first. */
    public function rates(): HasMany
    {
        return $this->hasMany(DealRate::class)->whereNull('replaced_at')->orderBy('starts_on');
    }

    /** Those that were corrected too, the newest first. */
    public function history(): HasMany
    {
        return $this->hasMany(DealRate::class)->orderByDesc('id');
    }

    public function stages(): HasMany
    {
        return $this->hasMany(DealStage::class)->orderBy('position');
    }

    public function accruals(): HasMany
    {
        return $this->hasMany(Accrual::class)->orderByDesc('id');
    }

    /** What the reports say about who did the work. */
    public function labours(): HasMany
    {
        return $this->hasMany(ReportLabour::class)->orderBy('id');
    }

    /** Whether this work is in the invoice of a supplier already. The last answer about a line counts. */
    public function answers(): HasMany
    {
        return $this->hasMany(MontageAnswer::class)->orderBy('id');
    }

    /** All who share this job, he among them. What was accepted is one limit for all of them. */
    public function partners(): HasMany
    {
        return $this->hasMany(self::class, 'job_id', 'job_id')->orderBy('id');
    }

    public function scopeVisibleTo(Builder $query, User $user): void
    {
        $query->whereIn('deals.project_id', $user->visibleProjects()->select('projects.id'));
    }

    /** The terms of those who come and work themselves. Whoever only rents out a machine is neither at the gate nor on the list of salaries. */
    public function scopeOfPeople(Builder $query): void
    {
        $query->whereNull('deals.machine_id');
    }

    /** Whose days have this one among them. Terms that end before they begin, because the project was closed, are in force on no day. */
    public function scopeInForce(Builder $query, string $day): void
    {
        $query->where('deals.starts_on', '<', day_after($day))->where(fn (Builder $query) => $query->whereNull('deals.ends_on')->orWhere('deals.ends_on', '>=', $day));
    }

    /** Without those that are in force on no day, see isNever(). */
    public function scopeStood(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query->whereNull('deals.ends_on')->orWhereColumn('deals.ends_on', '>=', 'deals.starts_on'));
    }

    /** Terms that end before they begin: he left, or the project was closed, before his first day. Of a machine it means that it was written here by mistake, and old papers name it, see Deals::drop(). */
    public function isNever(): bool
    {
        return $this->ends_on !== null && $this->ends_on->isBefore($this->starts_on);
    }

    public function isInForce(CarbonInterface $day): bool
    {
        return $this->starts_on->lessThanOrEqualTo($day) && ($this->ends_on === null || $this->ends_on->greaterThanOrEqualTo($day->copy()->startOfDay()));
    }

    /** His last day is over, or he never had one. */
    public function hasEnded(): bool
    {
        return $this->isNever() || $this->ends_on?->isBefore(today()) === true;
    }

    /** Nobody has said yet how he is paid. This can be written whatever has happened since. */
    public function isUnknown(): bool
    {
        return $this->kind === null;
    }

    /** What the price of a day or of a volume is multiplied by is compared with the reports only where both speak of the same unit. */
    public function isCompared(): bool
    {
        return $this->job_id !== null;
    }

    /** The price on a day, out of the live ones; null while nobody has written it. */
    public function priceOn(CarbonInterface $day): ?BigDecimal
    {
        $rate = $this->rates->last(fn (DealRate $rate) => $rate->starts_on->lessThanOrEqualTo($day));

        return $rate === null ? null : BigDecimal::of($rate->price);
    }

    /** What stands before the price: "Ayda", "Gündə", "1 m² üçün", "Bütün iş üçün". A crew by the day is paid for every person of it. */
    public function per(): string
    {
        return match ($this->kind) {
            'month' => 'Ayda',
            'day' => $this->performer?->isPerson() ? 'Gündə' : 'Bir nəfər üçün gündə',
            'volume', 'hour', 'shift', 'trip' => "1 {$this->unit} üçün",
            default => 'Bütün iş üçün',
        };
    }

    /** Beside other words "Saat" alone would say nothing. */
    public function kindName(): string
    {
        return match ($this->kind) {
            null => self::UNKNOWN,
            'hour', 'shift', 'trip' => self::KINDS[$this->kind].' üzrə',
            default => self::KINDS[$this->kind],
        };
    }

    /** What he does: "Suvaq (B01-002)", "Darvazanın quraşdırılması", or only how he is paid. Of a machine it is the machine: "Ekskavator, 10-AB-123". */
    public function work(): string
    {
        return match (true) {
            $this->machine_id !== null => $this->machine->title(),
            $this->line !== null => ($this->title ?? $this->line->name)." ({$this->line->code()})",
            default => $this->title ?? $this->kindName(),
        };
    }

    /** In one line for the journal and for lists: "Elşən, Suvaq (B01-002)". Never a price. */
    public function said(): string
    {
        return $this->isOwn() ? $this->work() : "{$this->performer->name}, {$this->work()}";
    }

    /** A machine of the company itself: its time is written down, and nobody is paid for it. */
    public function isOwn(): bool
    {
        return $this->machine_id !== null && $this->performer_id === null;
    }

    /** "14.12.2026 08:30" */
    public function came(): string
    {
        return trim("{$this->starts_on->format('d.m.Y')} {$this->came_time}");
    }

    /** The same for the day on which it has left; null while it is there. */
    public function gone(): ?string
    {
        return $this->ends_on === null ? null : trim("{$this->ends_on->format('d.m.Y')} {$this->gone_time}");
    }

    /**
     * Whether a machine is said to stand in two places at once. Leaving and coming in the same minute is not at once, and terms that were never in force are nowhere.
     * The minutes are texts that can be compared; without a time it is the whole day.
     */
    public function meets(self $other): bool
    {
        $stay = fn (self $deal) => [$deal->starts_on->format('Y-m-d').' '.($deal->came_time ?? '00:00'), $deal->ends_on === null ? '9999' : $deal->ends_on->format('Y-m-d').' '.($deal->gone_time ?? '24:00')];
        [[$from, $to], [$since, $until]] = [$stay($this), $stay($other)];

        return $from < $to && $since < $until && $from < $until && $since < $to;
    }

    /** What the price holds already, in words: "Yanacaq, Operator". */
    public function included(): string
    {
        return implode(', ', array_filter(self::INCLUDED, fn (string $what) => $this->{"with_{$what}"}, ARRAY_FILTER_USE_KEY));
    }

    /** "01.12.2026 tarixindən", "01.12.2026 – 12.12.2026". He may have left, or the project was closed, before his first day. */
    public function days(): string
    {
        return match (true) {
            $this->ends_on === null => "{$this->starts_on->format('d.m.Y')} tarixindən",
            $this->isNever() => $this->machine_id === null ? 'işə başlamayıb' : 'səhvən yazılmışdı, silinib',
            default => ScheduleTask::days($this->starts_on, $this->ends_on),
        };
    }
}
