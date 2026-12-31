<?php

namespace Tests;

use App\Models\Change;
use App\Models\ChangeAnswer;
use App\Models\ChangeLine;
use App\Models\Contract;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\Project;
use App\Models\ScheduleTask;
use App\Models\User;
use App\Support\Change\ChangeCheck;
use App\Support\Change\ChangeDays;
use App\Support\Change\Changes;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;

/**
 * A signed contract and what is asked to be changed in it, step by step as people take them. Goes with BuildsProject.
 * What has a page already goes through the page. The rest goes through App\Support\Change\Changes, by the hand of the one who will press the button there.
 */
trait ChecksChanges
{
    /** 200 000 until 30.06.2027, a Wednesday: the contract of the examples in step 21. */
    protected function signed(array $more = [], ?Project $project = null): Contract
    {
        $project ??= $this->project;
        $this->switchTo('manager')->post(route('contracts.create', $project->id), $this->contractForm(['amount' => '200000', 'ends_on' => '2027-06-30', 'difference_reason' => 'Razılaşma', ...$more]))->assertSessionHasNoErrors();

        return $project->refresh()->contract()->sole();
    }

    /** What the form is filled in with. */
    protected function changeForm(array $more = []): array
    {
        return ['what' => 'Sifarişçi ikinci mərtəbədə daha 40 m² istəyir', 'asked_by' => 'phone', 'form_key' => $this->key(), ...$more];
    }

    /** Written down on the site, as a rule by the foreman. */
    protected function changeAsked(array $more = [], User|string $who = 'foreman', ?Project $project = null): Change
    {
        $project ??= $this->project;
        $this->switchTo($who)->post(route('changes.create', $project->id), $this->changeForm($more))->assertSessionHasNoErrors()->assertSessionHas('success');

        return Change::where('project_id', $project->id)->orderByDesc('id')->firstOrFail();
    }

    protected function changesBy(User|string $who): Changes
    {
        $this->switchTo($who);

        return app(Changes::class);
    }

    protected function whoIs(User|string $who): User
    {
        return is_string($who) ? $this->people[$who] : $who;
    }

    /**
     * What the estimator writes about a line of the estimate: so much more or less of it, and perhaps another price. A line that was taken out comes back with the whole volume and its price.
     *
     * @param  ?string  $more  "-15" for less, null if only the price changes
     */
    protected function changeRow(Change $change, EstimateLine $line, ?string $more = null, ?string $price = null, bool $isOut = false, User|string $who = 'estimator'): Change
    {
        $this->changesBy($who)->put($change, $this->whoIs($who), $line, ['quantity' => $more, 'price' => $price, 'isOut' => $isOut], fn () => null);

        return $change->refresh();
    }

    /** A line that the estimate does not have yet. */
    protected function changeNew(Change $change, string $name, string $quantity, ?string $price, array $more = [], User|string $who = 'estimator'): ChangeLine
    {
        $estimate = $change->project->estimates()->first();
        $this->changesBy($who)->put($change, $this->whoIs($who), null, [
            'estimate_id' => $estimate->id, 'site_id' => $change->project->sites()->firstOrCreate(['code' => 'B01'], ['name' => 'Bina B01'])->id, 'section' => 'Dam işləri', 'name' => $name, 'unit' => 'm²', 'kind' => 'both',
            'quantity' => $quantity, 'sale_price' => $price, 'form_key' => $this->key(), ...$more,
        ], fn () => null);
        $change->refresh();

        return $change->lines()->reorder()->latest('id')->firstOrFail();
    }

    /**
     * How the manager moves the last day of the contract, and the works.
     *
     * @param  array<int, array{string, string, string}>  $works  by work: the whole volume, the first and the last day as they stand in the form
     */
    protected function changeDays(Change $change, ?int $days, array $works = [], string $reason = 'Əlavə iş vaxt aparır', User|string $who = 'manager'): Change
    {
        $rows = [];
        foreach ($works as $id => [$quantity, $from, $to]) {
            $rows[$id] = ChangeDays::difference(ScheduleTask::findOrFail($id), decimal($quantity), $from, $to);
        }
        $this->changesBy($who)->setDays($change, $this->whoIs($who), $days, $reason, $rows, fn () => null);

        return $change->refresh();
    }

    /** The estimator has finished. */
    protected function changeCounted(Change $change, User|string $who = 'estimator'): Change
    {
        $this->switchTo($who)->post(route('changes.ready', $change->id))->assertSessionHasNoErrors()->assertSessionHas('success');

        return $change->refresh();
    }

    /** From the manager to the director, as far as it is still with those who count. */
    protected function changeForwarded(Change $change, ?string $note = null): Change
    {
        if (! $change->isCounted()) {
            $this->changeCounted($change);
        }
        $this->pressForward($change, $note)->assertSessionHasNoErrors()->assertSessionHas('success');

        return $change->refresh();
    }

    /** With the page before their eyes as it is now. */
    protected function pressForward(Change $change, ?string $note = null, User|string $who = 'manager'): TestResponse
    {
        return $this->switchTo($who)->post(route('changes.forward', $change->id), ['note' => $note, 'version' => (new ChangeCheck($change->fresh()))->mark()]);
    }

    /** These of the customer's people may agree to another price and another last day. The tick has its place beside the one for materials. */
    protected function mayAgree(User|string ...$people): void
    {
        foreach ($people as $person) {
            $this->project->members()->syncWithoutDetaching([$this->whoIs($person)->id => ['may_agree' => true]]);
        }
    }

    /** The director sends it, with all numbers as they are. @param array<int> $files photos and papers of the request that the customer may open */
    protected function changeSent(Change $change, array $files = [], ?string $answerBy = null): ChangeAnswer
    {
        return $this->changesBy('director')->send($change, $this->people['director'], $answerBy ?? today()->addDays(7)->format('Y-m-d'), $files, $this->key(), fn () => null);
    }

    /** What the representative presses in the cabinet. */
    protected function changeAnswered(ChangeAnswer $sheet, string $answer = 'yes', ?string $comment = null, User|string $who = 'customer'): Change
    {
        $this->changesBy($who)->answer($sheet, $this->whoIs($who), $answer, $comment);

        return $sheet->change->refresh();
    }

    /** From the numbers to the consent in one go. */
    protected function changeAgreed(Change $change): Change
    {
        $this->mayAgree('customer');

        return $this->changeAnswered($this->changeSent($change->isCounting() ? $this->changeForwarded($change) : $change));
    }

    /** @param list<UploadedFile> $files */
    protected function changeOnPaper(Change $change, string $answer = 'yes', array $more = [], ?array $files = null, User|string $who = 'manager'): bool
    {
        return $this->changesBy($who)->paper($change, $this->whoIs($who), ['answer' => $answer, 'name' => 'Aygün Quliyeva', 'dated_on' => today()->format('Y-m-d'), 'comment' => null, 'form_key' => $this->key(), ...$more], $files ?? [$this->upload('imzali.pdf', self::PDF)]);
    }

    /**
     * Gives it back to those who count, or ends it, from a page that has just been opened.
     *
     * @param  string  $action  "back", "refuse" or "withdraw"
     */
    protected function changeEnded(string $action, Change $change, string $reason = 'Lazım deyil', User|string $who = 'manager'): TestResponse
    {
        return $this->switchTo($who)->post(route("changes.{$action}", $change->id), ['reason' => $reason, 'version' => Changes::stands($change->fresh())]);
    }

    /** Opens the page first, as a person does. */
    protected function pressApprove(Change $change, User|string $who = 'director'): TestResponse
    {
        preg_match('~action="[^"]*/tesdiq">.*?name="version" value="(\w+)"~s', $this->switchTo($who)->get(route('changes.show', $change->id))->getContent(), $found);

        return $this->post(route('changes.approve', $change->id), ['version' => $found[1] ?? '']);
    }

    /** Whatever is still missing, and then into force. */
    protected function changeApproved(Change $change): Change
    {
        if ((new ChangeCheck($change->refresh()))->sums->isAgreed() === false) {
            $this->changeAgreed($change);
        }
        $this->pressApprove($change)->assertSessionHasNoErrors()->assertSessionHas('success');

        return $change->refresh();
    }

    /** One line, from the words of the foreman until it is in force. */
    protected function changeInForce(EstimateLine $line, ?string $more = null, ?string $price = null, int $days = 0, bool $isOut = false): Change
    {
        $change = $this->changeRow($this->changeAsked(), $line, $more, $price, $isOut);
        if ($days !== 0) {
            $this->changeDays($change, $days);
        }
        if ((new ChangeCheck($change))->surplus()) {
            $this->changesBy('estimator')->setSurplus($change, $this->people['estimator'], 'Təchizatçıya qaytarılacaq');
        }

        return $this->changeApproved($change);
    }

    /** The line that goes on with this one at another price since a request is in force. */
    protected function goesOn(EstimateLine $line): EstimateLine
    {
        return EstimateLine::with(['site', 'estimate'])->findOrFail(ChangeLine::where('from_line_id', $line->id)->whereNotNull('estimate_line_id')->latest('id')->value('estimate_line_id'));
    }

    /**
     * A corrected file of an estimate that says something else than what was signed: from the comparison to the request. Goes with MakesWorkbook.
     *
     * @param  list<array>  $rows  see MakesWorkbook::row()
     */
    protected function changeFromFile(array $rows, ?Estimate $estimate = null, User|string $who = 'estimator'): Change
    {
        $estimate ??= $this->project->estimates()->firstOrFail();
        $url = route('estimates.compare', $estimate->id);
        $this->switchTo($who)->post(route('estimates.renew', $estimate->id), ['file' => $this->workbook($rows, $estimate->number)])->assertSessionHasNoErrors()->assertRedirect($url);
        $answer = $this->post($url, ['action' => 'change', 'version' => $this->versionOf($url), 'form_key' => $this->key(), 'what' => 'Sifarişçi yeni smeta göndərib', 'asked_by' => 'letter'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $change = Change::where('project_id', $estimate->project_id)->orderByDesc('id')->firstOrFail();
        $answer->assertRedirect(route('changes.show', $change->id));

        return $change;
    }

    /** @return array<string, string> what an action refuses with, by field */
    protected function refusal(callable $action): array
    {
        try {
            $action();
        } catch (ValidationException $refusal) {
            return array_map(fn (array $texts) => implode(' ', $texts), $refusal->errors());
        }
        $this->fail('Nothing was refused.');
    }

    /** @return list<string> what stands in the way of a request now */
    protected function problemsOf(Change $change): array
    {
        return array_column((new ChangeCheck($change->fresh()))->problems(), 'text');
    }
}
