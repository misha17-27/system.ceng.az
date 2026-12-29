<?php

namespace App\Support\Control;

use App\Models\User;

/** One thing that had to be done by a certain day, and how it came out. */
readonly class Mark
{
    /** Where each kind stands, and what a person must be allowed to see to go there. */
    private const PAGES = ['report' => ['reports.show', 'seesReports'], 'task' => ['tasks.show', 'seesTasks'], 'preparation' => ['preparations.show', 'seesPreparations']];

    /**
     * @param  ?int  $id  null: no report has come for this day
     * @param  string  $day  to which it belongs: the day of the work that is reported, or the last day of a task
     * @param  int  $halves  2 when it was done in time, 1 when it was late or sent back, 0 when it was not done
     * @param  string  $why  what lowered the score, empty when nothing did
     * @param  ?int  $projectId  null for a day without a report: it could have come from any project
     */
    public function __construct(
        public string $kind,
        public ?int $id,
        public string $day,
        public int $halves,
        public string $why,
        public string $title,
        public ?int $projectId,
    ) {}

    /** For somebody who sees its project. */
    public function url(User $viewer): ?string
    {
        [$page, $right] = self::PAGES[$this->kind];

        return $this->id && $viewer->$right() ? route($page, $this->id) : null;
    }
}
