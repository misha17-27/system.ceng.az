<?php

namespace App\Support\Summary;

/** One of the four reports, made out of what somebody has chosen. */
interface Report
{
    public function __construct(Choice $choice);

    /** @return list<string> what of the choice it uses, see Choice::words() */
    public static function keys(): array;

    /** @return list<string> what was chosen, as it stands on top of the page, the Excel file and the paper. Nobody must take a part for the whole */
    public function words(): array;

    /** Whether it is about a period at this moment. */
    public function hasDays(): bool;

    /** What to say when there is no row: why, and what to do about it. */
    public function nothing(): string;

    /** @param bool $isWhole for Excel and the paper: all rows, and in Excel some more columns */
    public function table(bool $isWhole = false, bool $isExcel = false): Table;
}
