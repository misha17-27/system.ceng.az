<?php

namespace App\Support\Schedule;

use App\Models\PurchaseOrder;
use Carbon\CarbonInterface;

/** One thing that somebody has to see to: what it is about, until when, and what is wrong with it. */
readonly class Warning
{
    /**
     * @param  string  $key  the same for as long as it is about the same thing
     * @param  string  $mark  whoever has read of it is told again when this changes, see Warnings::mark(). Several of them stand between "|": then only a new one is told
     * @param  bool  $isProblem  false: it only comes near
     * @param  ?string  $shared  the part of the risk that may be the same for several works, see Notices::warnings()
     * @param  ?string  $short  the risk in fewer words, if a notification has no room for all of them
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $risk,
        public CarbonInterface $day,
        public string $mark,
        public bool $isProblem,
        public ?PlannedWork $work = null,
        public ?WorkMaterial $material = null,
        public ?PurchaseOrder $order = null,
        public ?string $shared = null,
        public ?string $short = null,
    ) {}

    /** It is ordered and will come too late. */
    public function isDelay(): bool
    {
        return str_starts_with($this->key, 'delay');
    }

    public function text(): string
    {
        return "{$this->title}: ".($this->short ?? $this->risk);
    }
}
