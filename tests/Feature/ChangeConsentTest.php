<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Change;
use App\Models\ChangeAnswer;
use App\Models\LogEntry;
use App\Models\Notice;
use App\Models\User;
use App\Support\Change\ChangeCheck;
use App\Support\Change\Changes;
use App\Support\Change\ChangeSums;
use App\Support\Notices;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** Step 21: the customer agrees to the rows, the sum and the days that stood on the sheet, and to nothing else. How the sheet looks and who opens it is tested with its pages. */
class ChangeConsentTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->mayAgree('customer');
    }

    /** 200 000 until 30.06.2027, and 40 m² more at 25 with three days are with the director. */
    private function deciding(): Change
    {
        $line = $this->line('1', '8000', more: ['sale_price' => '25']);
        $this->signed();

        return $this->changeForwarded($this->changeDays($this->changeRow($this->changeAsked(), $line, '40'), 3));
    }

    private function isAgreed(Change $change): bool
    {
        return (new ChangeSums($change->fresh()))->isAgreed();
    }

    private function back(Change $change, string $reason = 'Bir də baxın'): Change
    {
        $this->switchTo('manager')->post(route('changes.back', $change->id), ['reason' => $reason])->assertSessionHasNoErrors();

        return $change->refresh();
    }

    // ---- what was agreed to

    public function test_the_sheet_says_what_stood_there_on_that_day(): void
    {
        $change = $this->deciding();
        $sheet = $this->changeSent($change);
        $this->assertSame(['asked', 'director', '30.12.2026', '1000.00', 3, 'Əlavə iş vaxt aparır'], [$change->refresh()->status, $sheet->sender->username, $sheet->answer_by->format('d.m.Y'), $sheet->amount, $sheet->days, $sheet->days_reason]);
        $this->assertSame(['Sifarişçi ikinci mərtəbədə daha 40 m² istəyir', [['what' => 'volume', 'code' => 'B01-001', 'name' => 'Dam örtüyü', 'unit' => 'm²', 'quantity' => '40.0000', 'price' => '25.0000', 'was' => null, 'sum' => '1000.00']]], [
            $sheet->what, array_map(fn (array $row) => array_intersect_key($row, array_flip(['what', 'code', 'name', 'unit', 'quantity', 'price', 'was', 'sum'])), $sheet->fresh()->lines),
        ]);
        // Neither what it costs the company nor what the manager thinks of it stands there.
        $this->assertDoesNotMatchRegularExpression('/purchase|labor|cost|note|surplus/', json_encode($sheet->fresh()->getAttributes()));
        $this->assertStringContainsString('sifarişçiyə göndərildi. Cavab 30.12.2026 tarixinə qədər gözlənilir', LogEntry::latest('id')->first()->text);
        // Nothing of it changes while the customer reads it.
        foreach (['changeRow' => [$change, $this->project->estimates()->first()->lines()->first(), '50'], 'changeDays' => [$change, 5]] as $action => $said) {
            $this->assertStringContainsString('vəziyyəti: “Sifarişçinin cavabı”', $this->refusal(fn () => $this->{$action}(...$said))['project']);
        }
        $this->assertSame(['project' => Changes::UNANSWERED], $this->refusal(fn () => app(Changes::class)->approve($change, $this->people['director'], fn () => null)));
    }

    /** Agreed to 40 m². Counted again it is 60: without another answer that cannot come into force. */
    public function test_the_consent_is_for_these_rows_this_sum_and_these_days(): void
    {
        $change = $this->deciding();
        $line = $change->lines()->sole()->estimateLine;
        $this->changeAnswered($this->changeSent($change));
        $this->assertTrue($this->isAgreed($change));
        // What it costs the company is no business of the customer, and neither is a name that somebody has corrected.
        $line->forceFill(['purchase_price' => '19', 'name' => 'Dam örtüyü (metal)'])->save();
        $this->assertTrue($this->isAgreed($change));

        $this->changeRow($this->back($change), $line, '60');
        $this->assertFalse($this->isAgreed($change));
        $this->assertArrayHasKey('project', $this->refusal(fn () => app(Changes::class)->approve($change->refresh(), $this->people['director'], fn () => null)));
        $this->switchTo('director')->get(route('changes.show', $change->id))->assertDontSee('Sifarişçi razıdır')->assertDontSee(route('changes.approve', $change->id));
        // Counted once more it is what it was, and the answer holds again.
        $this->changeRow($change, $line, '40');
        $this->assertTrue($this->isAgreed($change));
        // Another sum for the same rows, or other days, is another thing to agree to.
        app(Changes::class)->setAmount($change, $this->people['manager'], '990', 'Endirim', fn () => null);
        $this->assertFalse($this->isAgreed($change));
        app(Changes::class)->setAmount($change, $this->people['manager'], null, null, fn () => null);
        $this->assertTrue($this->isAgreed($change));
        // Neither have they agreed to other work for the same money.
        $this->changeRow($change, $line, isOut: false, more: '20');
        $this->changeNew($change, 'Dam örtüyü', '20', '25');
        $this->assertSame([azn('1000'), false], [azn((new ChangeSums($change->refresh()))->amount()), $this->isAgreed($change)]);
        app(Changes::class)->drop($change, $this->people['manager'], $change->lines()->whereNull('estimate_line_id')->sole());
        $this->changeRow($change, $line, '40');
        $this->assertTrue($this->isAgreed($change));
        $this->changeDays($change, 4);
        $this->assertFalse($this->isAgreed($change));
        // All of it is in the history.
        $this->assertSame(['yes'], $change->answers()->pluck('answer')->all());
        $this->changeAnswered($this->changeSent($this->changeForwarded($change)));
        $this->pressApprove($change)->assertSessionHas('success');
        $this->assertSame([['yes', 3], ['yes', 4]], $change->answers()->get()->map(fn (ChangeAnswer $sheet) => [$sheet->answer, $sheet->days])->all());
    }

    public function test_a_no_needs_a_reason_and_leads_back_to_those_who_count(): void
    {
        $change = $this->deciding();
        $sheet = $this->changeSent($change);
        $this->assertSame(['comment' => 'Niyə razı deyilsiniz? Yazın.'], $this->refusal(fn () => $this->changeAnswered($sheet, 'no')));
        $this->changeAnswered($sheet, 'no', 'Qiymət bahadır');
        $this->assertSame(['deciding', 'no', 'Qiymət bahadır'], [$change->refresh()->status, $sheet->refresh()->answer, $sheet->comment]);
        $page = $this->said($this->switchTo('director')->get(route('changes.show', $change->id))->assertOk());
        $this->assertStringContainsString('Sifarişçi razı deyil. Yenidən hesablayın və ya rədd edin.', $page);
        $this->assertArrayHasKey('project', $this->refusal(fn () => app(Changes::class)->approve($change, $this->people['director'], fn () => null)));
        // Somebody has talked with the customer, and the same sheet is sent once more.
        $this->changeAnswered($this->changeSent($change));
        $this->assertTrue($this->isAgreed($change));
    }

    // ---- who answers, and when

    public function test_the_first_answer_counts(): void
    {
        $change = $this->deciding();
        $second = $this->person('huseyn', [Role::Customer]);
        $this->project->members()->attach($second, ['may_agree' => true]);
        $sheet = $this->changeSent($change);
        $say = fn (User|string $who, string $answer, ?string $comment = null) => $this->changesBy($who)->answer($sheet->fresh(), is_string($who) ? $this->people[$who] : $who, $answer, $comment);
        $this->assertTrue($say('customer', 'yes'));
        // Pressed twice it is the same answer.
        $this->assertFalse($say('customer', 'yes'));
        foreach ([[$second, 'no', 'Yox'], ['customer', 'no', 'Yox']] as $said) {
            $this->assertSame(['project' => 'Artıq cavab verilib: Customer, 23.12.2026 10:00. Səhvdirsə, şirkətə xəbər verin.'], $this->refusal(fn () => $say(...$said)));
        }
        $this->assertSame(['yes', $this->people['customer']->id], [$sheet->refresh()->answer, $sheet->user_id]);
    }

    /** Whoever only chooses materials, whoever has lost the tick meanwhile, and the staff cannot agree for the customer. */
    public function test_only_a_representative_with_the_tick_answers(): void
    {
        $change = $this->deciding();
        $this->represent('customer');
        $sheet = $this->changeSent($change);
        $refusal = ['project' => 'Bu layihədə müqavilə dəyişikliklərinə cavab vermək hüququnuz yoxdur.'];
        foreach (['director', 'manager'] as $who) {
            $this->assertSame($refusal, $this->refusal(fn () => $this->changeAnswered($sheet, who: $who)));
        }
        $this->project->members()->updateExistingPivot($this->people['customer']->id, ['may_agree' => false]);
        $this->assertSame([true, false], [$this->people['customer']->mayApprove($this->project), $this->people['customer']->mayAgree($this->project)]);
        $this->assertSame($refusal, $this->refusal(fn () => $this->changeAnswered($sheet)));
        $this->assertNull($sheet->refresh()->answer);
    }

    public function test_a_sheet_that_was_taken_back_cannot_be_answered(): void
    {
        $change = $this->deciding();
        $first = $this->changeSent($change);
        $this->back($change);
        $counting = ['project' => 'Bu sorğu yenidən hesablanır. Yeni vərəq göndərildikdə cavab verə bilərsiniz.'];
        $this->assertSame($counting, $this->refusal(fn () => $this->changeAnswered($first)));
        // Not even when a new one is there: it is that one which has to be read.
        $second = $this->changeSent($this->changeForwarded($change));
        $this->assertSame($counting, $this->refusal(fn () => $this->changeAnswered($first)));
        $this->switchTo('manager')->post(route('changes.withdraw', $change->id), ['reason' => 'Lazım deyil'])->assertSessionHas('success');
        $this->assertSame(['project' => 'Bu sorğu bağlanıb, cavab lazım deyil.'], $this->refusal(fn () => $this->changeAnswered($second)));
        $this->assertSame([null, null], $change->answers()->pluck('answer')->all());
    }

    public function test_sent_once_and_only_what_the_director_has_seen(): void
    {
        $change = $this->deciding();
        foreach (['manager', 'estimator'] as $who) {
            $this->assertArrayHasKey('project', $this->refusal(fn () => $this->changesBy($who)->send($change, $this->people[$who], '2026-12-30', [], $this->key(), fn () => null)));
        }
        [$key, $mark] = [$this->key(), (new ChangeCheck($change->fresh()))->mark()];
        $unchanged = fn (ChangeCheck $check) => $check->mark() === $mark ?: $this->fail('Nobody has changed anything.');
        $send = fn () => $this->changesBy('director')->send($change->refresh(), $this->people['director'], '2026-12-30', [], $key, $unchanged);
        $this->assertSame($send()->id, $send()->id);
        $this->assertSame(1, $change->answers()->count());
        // Once the customer has agreed there is nothing left to ask.
        $this->changeAnswered($change->answers()->sole());
        $this->assertSame(['project' => 'Sifarişçi buna artıq razılıq verib.'], $this->refusal(fn () => $this->changeSent($change->refresh())));
    }

    public function test_the_customer_opens_only_the_files_that_were_ticked(): void
    {
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $change = $this->changeAsked(['files' => [$this->picture('zal.jpg'), $this->upload('qiymetler.pdf', self::PDF)]]);
        [$photo, $paper] = [$change->attachments()->firstWhere('mime', 'image/jpeg'), $change->attachments()->firstWhere('mime', 'application/pdf')];
        $foreign = $this->changeAsked(['files' => [$this->picture('iki.jpg')]])->attachments()->sole();
        $this->changeForwarded($this->changeRow($change, $line, '40'));
        $this->changeSent($change, [$photo->id, $foreign->id]);
        $this->assertSame([true, false, false], array_map(fn (Attachment $file) => (bool) $file->fresh()->visible_to_customer, [$photo, $paper, $foreign]));
        // What was seen stays to be seen.
        $this->back($change);
        $this->changeSent($this->changeForwarded($change));
        $this->assertTrue((bool) $photo->fresh()->visible_to_customer);
    }

    public function test_who_has_opened_the_sheet_first(): void
    {
        $change = $this->deciding();
        $sheet = $this->changeSent($change, answerBy: '2026-12-23');
        // The staff looks at the page of the customer as well.
        $this->changesBy('manager')->seen($sheet, $this->people['manager']);
        $this->assertNull($sheet->refresh()->seen_at);
        $this->changesBy('customer')->seen($sheet->fresh(), $this->people['customer']);
        $this->assertSame(['customer', '2026-12-23 10:00'], [$sheet->refresh()->viewer->username, $sheet->seen_at->format('Y-m-d H:i')]);
        $this->travelTo('2026-12-24 09:00');
        $this->changesBy('customer')->seen($sheet->fresh(), $this->people['customer']);
        $this->assertSame('2026-12-23 10:00', $sheet->refresh()->seen_at->format('Y-m-d H:i'));
        Notices::warnings($this->project->refresh());
        $this->assertStringContainsString('baxıb: Customer', Notice::where('type', 'change_due')->first()->data['text']);
    }

    // ---- on paper

    public function test_the_answer_may_come_on_paper_before_anything_is_sent(): void
    {
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $change = $this->changeRow($this->changeAsked(), $line, '40');
        // It is not counted yet, so nobody can have agreed to it.
        $this->assertArrayHasKey('project', $this->refusal(fn () => $this->changeOnPaper($change)));
        $this->changeCounted($change);
        $this->assertSame(['files' => 'Sifarişçinin cavabı yazılan sənədi əlavə edin: imzalı vərəq, məktub və ya mesajın şəkli.'], $this->refusal(fn () => $this->changeOnPaper($change, files: [])));
        $this->assertArrayHasKey('project', $this->refusal(fn () => $this->changeOnPaper($change, who: 'estimator')));
        $this->assertTrue($this->changeOnPaper($change, more: ['dated_on' => '2026-12-22']));
        $this->assertFalse($this->changeOnPaper($change, more: ['dated_on' => '2026-12-22']));
        $sheet = $change->answers()->sole();
        $this->assertSame([null, 'yes', 'Aygün Quliyeva, 22.12.2026, kağız üzərində', 'manager', 1], [$sheet->sent_at, $sheet->answer, $sheet->answeredText(), $sheet->user->username, $sheet->attachments()->count()]);
        // It still goes from the manager to the director, and there it waits for nobody else.
        $this->assertSame('counting', $change->refresh()->status);
        $this->changeForwarded($change);
        $this->assertStringContainsString('Sifarişçi razıdır: Aygün Quliyeva, 22.12.2026, kağız üzərində. Qərar sizindir.', $this->said($this->switchTo('director')->get(route('changes.show', $change->id))));
        $this->pressApprove($change)->assertSessionHas('success');
    }

    public function test_a_paper_answers_the_sheet_that_was_sent(): void
    {
        $change = $this->deciding();
        $sheet = $this->changeSent($change);
        $this->assertTrue($this->changeOnPaper($change, 'no', ['comment' => 'Hələ yox']));
        $this->assertSame([1, 'no', 'deciding'], [$change->answers()->count(), $sheet->refresh()->answer, $change->refresh()->status]);
        $this->assertSame(['director'], User::whereIn('id', Notice::where('type', 'change')->where('subject', $change->subject())->whereNull('read_at')->pluck('notifiable_id'))->pluck('username')->all());
        // Who has said so in the cabinet finds it answered.
        $this->assertStringContainsString('Aygün Quliyeva, 23.12.2026, kağız üzərində', $this->refusal(fn () => $this->changeAnswered($sheet))['project']);
        // And then the customer has signed after all.
        $this->assertTrue($this->changeOnPaper($change));
        $this->assertSame([2, true], [$change->answers()->count(), $this->isAgreed($change)]);
        // Another page of the same paper comes only from whoever may write it down, and only as long as there is something to decide.
        $more = fn (string $who) => $this->changeOnPaper($change, files: [$this->upload("{$who}.pdf", self::PDF.$who)], who: $who);
        $this->assertArrayHasKey('project', $this->refusal(fn () => $more('estimator')));
        $this->assertTrue($more('director'));
        $this->changesBy('director')->refuse($change, $this->people['director'], 'Baha başa gəlir');
        $this->assertArrayHasKey('project', $this->refusal(fn () => $more('manager')));
        $this->assertSame(2, $change->lastAnswer()->attachments()->count());
    }

    public function test_the_signed_sheet_may_come_after_the_approval(): void
    {
        $line = $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $change = $this->changeAsked();
        $this->changeNew($change, 'Qapı', '2', '150');
        $this->changeApproved($this->changeRow($change, $line, '40'));
        $this->assertArrayHasKey('project', $this->refusal(fn () => $this->changeOnPaper($change, 'no', ['comment' => 'x'])));
        $this->assertTrue($this->changeOnPaper($change));
        $this->assertFalse($this->changeOnPaper($change));
        // Another page of the same paper is something new.
        $this->assertTrue($this->changeOnPaper($change, files: [$this->upload('ikinci.pdf', self::PDF.'2')]));
        [$sent, $paper] = $change->answers()->get()->all();
        $this->assertSame([$sent->lines, $sent->amount, 'approved', 2], [$paper->lines, $paper->amount, $change->refresh()->status, $paper->attachments()->count()]);
        $this->assertSame(['1180.00', '1180.00'], [$change->amount, $paper->amount]);
        // The new line has a number by now, and it is still what the customer has agreed to.
        $this->assertSame([$paper->id, true], [(new ChangeSums($change))->answer()->id, $this->isAgreed($change)]);
    }
}
