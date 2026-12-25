<?php

namespace App\Models;

use App\Models\Concerns\QuickRows;
use App\Support\Text;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What was decided about a difference between the drawings and the estimate, and what it looked like then. A new decision is a new record. Which difference it belongs to now, see App\Support\Drawing\DrawingCheck. */
class Difference extends Model
{
    use QuickRows;

    public const DECISIONS = ['extra' => 'Əlavə iş', 'included' => 'Mövcud qiymətə daxildir', 'customer' => 'Sifarişçi təmin edir', 'clarify' => 'Dəqiqləşmə gözlənilir'];

    /** The question stays open: somebody has to find something out. */
    public const OPEN = 'clarify';

    /** The company provides what the estimate does not have. */
    public const PROVIDED = ['extra', 'included'];

    /** The customer does. */
    public const CUSTOMER = 'customer';

    public $timestamps = false;

    protected $fillable = ['project_id', 'estimate_line_id', 'lines', 'kind', 'site_id', 'name', 'drawn', 'planned', 'unit', 'source', 'newest_line', 'decision', 'comment', 'cost', 'responsible_id', 'due_on', 'decided_by', 'decided_at'];

    protected function casts(): array
    {
        return ['cost' => 'decimal:2', 'due_on' => 'date', 'decided_at' => 'datetime', 'lines' => 'array', 'responsible_id' => 'integer', 'estimate_line_id' => 'integer', 'site_id' => 'integer', 'newest_line' => 'integer'];
    }

    /**
     * What was decided about any of these volumes, the oldest first.
     *
     * @param  array<int>  $roots  see DrawingLine::root()
     * @return Collection<int, self>
     */
    public static function about(int $project, array $roots): Collection
    {
        return self::where('project_id', $project)->orderBy('id')->get()->filter(fn (self $row) => array_intersect($row->lines, $roots) !== []);
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return BelongsTo<EstimateLine, $this> none if it was about something that the estimate does not have, or if the line has been deleted */
    public function estimateLine(): BelongsTo
    {
        return $this->belongsTo(EstimateLine::class);
    }

    /** It was about something that is no line of the estimate, see App\Support\Drawing\Gap. */
    public function isOutside(): bool
    {
        return in_array($this->kind, ['missing', 'part'], true);
    }

    /** What it was about, as DrawingLine::material(). */
    public function material(): string
    {
        return Text::key($this->site_id, $this->name, $this->unit);
    }

    /** A volume that it was about is still what it was then. A line of the estimate stands here with its mark, and the drawing may have called it by its name alone. */
    public function isStill(DrawingLine $line): bool
    {
        [$now, $then] = [Text::plain($line->name), Text::plain($this->name)];

        return in_array($line->root(), $this->lines, true) && $line->site_id === $this->site_id && $line->isIn($this->unit) && ($now === $then || ! $this->isOutside() && str_starts_with($then, "{$now} "));
    }

    /** It was about these volumes, and about no others. @param array<int> $roots see DrawingLine::root() */
    public function isAbout(array $roots): bool
    {
        return ! array_diff($roots, $this->lines) && ! array_diff($this->lines, $roots);
    }

    /** What a notification about it is called, see App\Support\Notices. */
    public function subject(): string
    {
        return "difference:{$this->project_id}/d{$this->id}";
    }
}
