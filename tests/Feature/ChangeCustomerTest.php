<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Change;
use App\Models\ChangeAnswer;
use App\Models\LogEntry;
use App\Models\Notice;
use App\Models\Project;
use App\Models\User;
use App\Support\Change\ChangeCheck;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** Step 21, the customer: who may agree, the sheet that is sent, what is answered in the cabinet and on paper, and who is reminded. What exactly was agreed to is tested in ChangeConsentTest. */
class ChangeCustomerTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    /** The contract of the examples, 200 000 until 30.06.2027, and what is asked for: 40 m² more at 25, which cost us 18, and 3 days. */
    private function fortyMore(array $asked = [], int $days = 3): Change
    {
        $line = $this->line('1', '8000', more: ['name' => 'Kafel', 'spec' => '30×60', 'sale_price' => '25', 'purchase_price' => '12.31', 'labor_price' => '5.69']);
        $this->signed();

        return $this->changeDays($this->changeRow($this->changeAsked($asked), $line, '40'), $days);
    }

    /** Opens the page of sending as the director does. */
    private function sending(Change $change): string
    {
        return $this->switchTo('director')->get(route('changes.send', $change->id))->assertOk()->getContent();
    }

    /** Presses «Göndər» there, with what the page has filled in and what is typed. */
    private function pressSend(Change $change, array $typed = [], ?string $page = null): TestResponse
    {
        $page ??= $this->sending($change);
        $hidden = fn (string $name) => preg_match('/name="'.$name.'"[^>]*? value="([^"]*)"/', $page, $found) ? $found[1] : null;

        return $this->from(route('changes.send', $change->id))->post(route('changes.send', $change->id), ['form_key' => $hidden('form_key'), 'version' => $hidden('version'), 'answer_by' => $hidden('answer_by'), ...$typed]);
    }

    // ---- who may agree

    /** Whoever chooses the tiles need not be the one who may change the price of the contract. */
    public function test_the_right_to_agree_has_a_tick_of_its_own(): void
    {
        [$rauf, $leyla] = [$this->people['customer'], $this->person('leyla', [Role::Customer])];
        $this->project->members()->attach($leyla);
        $url = route('approvals.rules', $this->project->id);
        $page = $this->said($this->switchTo('manager')->get($url)->assertOk());
        $this->assertStringContainsString('Customer Material təsdiq edə bilər Qiymət və müddət dəyişikliyinə razılıq verə bilər Leyla Material təsdiq edə bilər Qiymət', $page);
        $may = fn () => array_map(fn (User $person) => [$person->fresh()->mayApprove($this->project), $person->fresh()->mayAgree($this->project)], [$rauf, $leyla]);
        $save = fn (array $people, array $agreed) => $this->switchTo('manager')->post($url, ['version' => $this->versionOf($url), 'named' => '1', 'people' => $people, 'agreed' => $agreed]);
        // Staff who stand in the list by a made-up form get nothing.
        $save([$rauf->id], [$leyla->id, $this->people['foreman']->id])->assertRedirect($url)->assertSessionHas('success', 'Saxlanıldı.');
        $this->assertSame([[true, false], [false, true]], $may());
        $this->assertSame([$leyla->id], $this->project->representatives('may_agree')->modelKeys());
        $page = $this->get($url)->getContent();
        preg_match_all('/name="(people|agreed)\[\]" value="(\d+)"[^>]* checked/', $page, $ticked, PREG_SET_ORDER);
        $this->assertSame([['people', (string) $rauf->id], ['agreed', (string) $leyla->id]], array_map(fn (array $tick) => [$tick[1], $tick[2]], $ticked));

        // One is taken away and the other stays.
        $save([], [$leyla->id])->assertSessionHasNoErrors();
        $this->assertSame([[false, false], [false, true]], $may());
        $save([], [])->assertSessionHasNoErrors();
        $this->assertSame([[false, false], [false, false]], $may());
        $said = LogEntry::where('project_id', $this->project->id)->pluck('text')->all();
        foreach (['Customer: layihədə material təsdiq edə bilər', 'Leyla: layihədə qiymət və müddət dəyişikliyinə razılıq verə bilər', 'Customer: layihədə artıq material təsdiq etmir', 'Leyla: layihədə artıq qiymət və müddət dəyişikliyinə razılıq vermir'] as $text) {
            $this->assertSame(1, count(array_keys($said, $text, true)), $text);
        }
        // The estimator reads of the rules and gives nobody a right.
        $this->switchTo('estimator')->post($url, ['named' => '1', 'agreed' => [$rauf->id]])->assertForbidden();
        $this->assertSame([[false, false], [false, false]], $may());
    }

    /** A colleague gives the right to another person while the page is open. The old page gives and takes nothing, and its ticks stay there. */
    public function test_an_old_page_neither_gives_nor_takes_the_right_to_agree(): void
    {
        $leyla = $this->person('leyla', [Role::Customer]);
        $this->project->members()->attach($leyla);
        $url = route('approvals.rules', $this->project->id);
        $old = $this->switchTo('manager')->versionOf($url);
        $this->post($url, ['version' => $old, 'named' => '1', 'agreed' => [$leyla->id]])->assertSessionHasNoErrors();
        $page = $this->from($url)->followingRedirects()->post($url, ['version' => $old, 'named' => '1', 'agreed' => [(string) $this->people['customer']->id]])->assertSee('Bu arada başqa əməkdaş siyahını dəyişib.')->getContent();
        $this->assertSame([$leyla->id], $this->project->representatives('may_agree')->modelKeys());
        $this->assertSame(1, preg_match_all('/name="agreed\[\]" value="(\d+)"[^>]* checked/', $page, $ticked));
        $this->assertSame([(string) $this->people['customer']->id], $ticked[1]);
    }

    /** The sheet is there already when somebody gets the right: from that moment it waits for them, and for whoever has lost it no more. */
    public function test_whoever_gets_the_right_learns_at_once_what_waits(): void
    {
        $line = $this->line('1', '8000', more: ['sale_price' => '25']);
        $this->signed();
        $this->changeSent($this->changeForwarded($this->changeRow($this->changeAsked(), $line, '40')));
        $told = fn () => User::whereIn('id', Notice::where('type', 'change_ask')->whereNull('read_at')->pluck('notifiable_id'))->pluck('username')->all();
        $this->assertSame([], $told());
        $url = route('approvals.rules', $this->project->id);
        $save = fn (array $agreed) => $this->switchTo('manager')->post($url, ['version' => $this->versionOf($url), 'named' => '1', 'agreed' => $agreed])->assertSessionHas('success');
        $save([$this->people['customer']->id]);
        $this->assertSame(['customer'], $told());
        $save([]);
        $this->assertSame([], $told());
    }

    /** The manager has to call somebody, so the reminder has the name and the phone of today. */
    public function test_a_representative_with_a_new_phone_stands_in_the_reminder(): void
    {
        $line = $this->line('1', '8000', more: ['sale_price' => '25']);
        $this->signed();
        $this->mayAgree('customer');
        $this->changeSent($this->changeForwarded($this->changeRow($this->changeAsked(), $line, '40')), answerBy: '2026-12-23');
        $this->travelTo('2026-12-24 09:00');
        $this->switchTo('manager')->get(route('home'))->assertOk();
        $text = fn () => Notice::where('type', 'change_due')->where('notifiable_id', $this->people['manager']->id)->sole()->data['text'];
        $this->assertStringEndsWith('Nümayəndə: Customer', $text());
        $rauf = $this->people['customer'];
        $this->switchTo('admin')->put(route('users.update', $rauf->id), [
            'full_name' => 'Rauf Əliyev', 'username' => 'customer', 'phone' => '050 111 22 33', 'roles' => ['customer'], 'projects' => [$this->project->id], 'had' => (string) $this->project->id, 'is_active' => '1',
        ])->assertSessionHasNoErrors();
        $this->switchTo('manager')->get(route('home'))->assertOk();
        $this->assertStringEndsWith('Nümayəndə: Rauf Əliyev 050 111 22 33', $text());
    }

    // ---- sending

    /** The director reads what the customer will read, and nothing of it is about costs. The day of the answer is there already: a week from now. */
    public function test_the_director_reads_the_sheet_and_sends_it(): void
    {
        $this->mayAgree('customer');
        $this->people['customer']->update(['full_name' => 'Rauf Əliyev', 'phone' => '+994 50 111 22 33']);
        $change = $this->changeForwarded($this->fortyMore(), 'Razı olaq, amma alış baha olacaq');
        $page = $this->sending($change);
        $said = $this->said(preg_replace('/^.*<main[^>]*>/s', '', $page));
        foreach (['Müqavilə dəyişikliyi № 1', 'Sifarişçi ikinci mərtəbədə daha 40 m² istəyir', 'Məbləğ ƏDV-siz 200 000,00 AZN 201 000,00 AZN +1 000,00 AZN', 'Son gün 30.06.2027 03.07.2027 +3 iş günü', 'Müddət niyə dəyişir: Əlavə iş vaxt aparır',
            'B01-001 Kafel Miqdar dəyişir, 30×60 +40 m² 25,00 +1 000,00', 'Sifarişçi tərəfdən cavab verə bilər: Rauf Əliyev (+994 50 111 22 33).', '“İndi” və “Olacaq” 23.12.2026 tarixinə olan rəqəmlərdir.'] as $text) {
            $this->assertStringContainsString($text, $said);
        }
        foreach (['720', '12,31', '5,69', '18,00', 'baha olacaq', 'maya', 'Rəy'] as $secret) {
            $this->assertStringNotContainsString($secret, $said);
        }
        $this->assertSame(1, preg_match_all('/class="btn"/', explode('<main', $page)[1]));
        $this->assertStringContainsString('value="2026-12-30"', $page);

        $this->pressSend($change, page: $page)->assertRedirect(route('changes.show', $change->id))->assertSessionHas('success', 'Vərəq sifarişçiyə göndərildi. Cavab 30.12.2026 tarixinə qədər gözlənilir.');
        $sheet = $change->refresh()->answers()->sole();
        $this->assertSame(['asked', '1000.00', 3, '2026-12-30', $this->people['director']->id], [$change->status, $sheet->amount, $sheet->days, $sheet->answer_by->format('Y-m-d'), $sheet->sent_by]);
        // The button once more, or "back" in the browser: it has gone already.
        $this->pressSend($change, ['answer_by' => '2027-01-15'], $page)->assertSessionHas('warning', 'Bu vərəq artıq göndərilib, təkrar göndərilmədi.');
        $this->assertSame('2026-12-30', $change->answers()->sole()->answer_by->format('Y-m-d'));
        // And whoever opens the page now reads why there is nothing to send.
        $this->get(route('changes.send', $change->id))->assertRedirect(route('changes.show', $change->id))->assertSessionHas('warning', 'Sorğunun vəziyyəti: “Sifarişçinin cavabı”. Onu indi göndərmək olmaz.');
    }

    /** Photos and papers of the request are ours until the director ticks them. What was typed and ticked does not get lost because of a mistake in the day. */
    public function test_the_customer_gets_only_the_files_that_are_ticked(): void
    {
        $change = $this->changeForwarded($this->fortyMore(['files' => $this->threeFiles()]));
        [$photo, $letter, $prices] = $change->attachments()->get()->all();
        $page = $this->sending($change);
        $this->assertSame([0, 3], [preg_match_all('/name="ticked\[\]"[^>]* checked/', $page), substr_count($page, 'name="ticked[]"')]);
        $wrong = $this->followingRedirects()->pressSend($change, ['answer_by' => '2026-12-22', 'ticked' => [(string) $photo->id, (string) $letter->id]], $page)->assertSee('Bu gün artıq keçib. Bugünkü və ya sonrakı tarixi yazın.')->getContent();
        $this->assertSame(2, preg_match_all('/name="ticked\[\]" value="(?:'."{$photo->id}|{$letter->id}".')" checked/', $wrong));
        $this->assertStringContainsString('value="2026-12-22"', $wrong);
        $this->assertSame(0, $change->answers()->count());

        // A file of another request that a made-up form names stays closed.
        $other = $this->changeAsked(['files' => $this->threeFiles()]);
        $this->pressSend($change, ['ticked' => [$photo->id, $letter->id, $other->attachments()->first()->id]])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([true, true, false], [$photo->refresh()->visible_to_customer, $letter->refresh()->visible_to_customer, $prices->refresh()->visible_to_customer]);
        $this->assertSame(0, $other->attachments()->where('visible_to_customer', true)->count());

        // The sheet comes back and goes once more: what the customer has seen already is not to be hidden any more.
        $this->changesBy('director')->giveBack($change, $this->people['director'], 'Səhv var');
        $page = $this->sending($change);
        $this->assertSame([1, 2], [substr_count($page, 'name="ticked[]"'), substr_count($page, 'Sifarişçi görür</span>')]);
        $this->assertStringContainsString("name=\"ticked[]\" value=\"{$prices->id}\"", $page);
    }

    /** The wrong tick, a list with our prices. Whoever leads the project and notices it first closes it on the page of the request, and with the next sheet the director may tick it anew. */
    public function test_a_file_ticked_by_mistake_is_closed_again(): void
    {
        $this->mayAgree('customer');
        $change = $this->changeForwarded($this->fortyMore(['files' => $this->threeFiles()]));
        [$photo, $letter, $prices] = $change->attachments()->get()->all();
        $sheet = $this->changeSent($change, [$photo->id, $prices->id]);
        $this->switchTo('customer')->get(route('files.show', $prices->id))->assertOk();
        // Everybody who sees the request sees what the customer opens. Only the director opens it, but closing it must not wait for the director.
        $url = route('changes.file.hide', [$change->id, $prices->id]);
        foreach (['estimator' => false, 'foreman' => false, 'finance' => false, 'director' => true, 'manager' => true] as $who => $closes) {
            $page = $this->switchTo($who)->get(route('changes.show', $change->id))->assertOk()->getContent();
            $this->assertSame([2, $closes ? 2 : 0], [substr_count($page, 'Sifarişçi görür</span>'), substr_count($page, 'Sifarişçidən gizlət</button>')], $who);
            $closes || $this->post($url)->assertForbidden();
        }
        $this->post($url)->assertRedirect(route('changes.show', $change->id).'#fayllar')->assertSessionHas('success', 'Fayl sifarişçidən gizlədildi.');
        $this->assertSame([true, false, false], array_map(fn ($file) => $file->refresh()->visible_to_customer, [$photo, $letter, $prices]));
        $this->assertStringContainsString('Metal MMC qiymetleri.pdf', LogEntry::latest('id')->first()->text);
        $this->assertStringNotContainsString('Sənəd 1', $this->said($this->openSheet($sheet)));
        $this->get(route('files.show', $prices->id))->assertNotFound();
        $this->get(route('files.show', $photo->id))->assertOk();
        // Pressed once more nothing happens, and nothing is written down a second time.
        $other = $this->changeAsked();
        $entries = LogEntry::count();
        $this->switchTo('director')->post($url)->assertSessionHas('success');
        $this->post(route('changes.file.hide', [$change->id, $prices->id + 100]))->assertRedirect();
        $this->post(route('changes.file.hide', [$other->id, $photo->id]))->assertRedirect();
        $this->assertTrue($photo->refresh()->visible_to_customer);
        $this->assertSame($entries, LogEntry::count());

        $this->changesBy('director')->giveBack($change->refresh(), $this->people['director'], 'Səhv fayl');
        $page = $this->sending($change);
        $this->assertSame([2, 1], [substr_count($page, 'name="ticked[]"'), substr_count($page, 'Sifarişçi görür</span>')]);
    }

    /** @return list<UploadedFile> a photo, a letter, and a list of prices that nobody of the customer may read */
    private function threeFiles(): array
    {
        return [$this->picture('yer.jpg'), $this->upload('mektub.pdf', self::PDF), $this->upload('Metal MMC qiymetleri.pdf', self::PDF."\n%2")];
    }

    /** The director has looked at 40 m², and meanwhile the estimator has written 60. Nothing goes, and the page shows the new numbers. */
    public function test_what_has_changed_since_the_page_was_opened_is_not_sent(): void
    {
        $change = $this->fortyMore();
        $page = $this->sending($change);
        $this->changeRow($change, $change->lines()->sole()->estimateLine, '60');
        $new = $this->switchTo('director')->followingRedirects()->pressSend($change, ['answer_by' => '2027-01-11'], $page)->assertSee('Siz baxarkən rəqəmlər dəyişib. Səhifə yenilənib: yoxlayın və düyməni yenidən basın.')->getContent();
        $this->assertStringContainsString('201 500,00 AZN', $this->said($new));
        $this->assertSame([0, 'counting'], [$change->answers()->count(), $change->refresh()->status]);
        // The day that was typed is still there, and the second time it goes.
        $this->assertStringContainsString('value="2027-01-11"', $new);
        $this->pressSend($change, ['answer_by' => '2027-01-11'], $new)->assertSessionHas('success');
        $this->assertSame('1500.00', $change->answers()->sole()->amount);
    }

    /** Where nobody of the customer has the right, the page says so, shows the way to the tick and offers paper. */
    public function test_the_page_says_that_nobody_of_the_customer_may_agree(): void
    {
        $change = $this->changeForwarded($this->fortyMore());
        $page = $this->sending($change);
        $this->assertStringContainsString('Sifarişçi tərəfdən qiymət və müddət dəyişikliyinə razılıq verə bilən şəxs seçilməyib.', $this->said($page));
        $this->assertStringContainsString('href="'.route('approvals.rules', $this->project->id).'#numayende"', $page);
        $this->assertStringContainsString('href="'.route('changes.print', $change->id).'"', $page);
        // The customer may still get it: the answer can come on paper, or the tick later on.
        $this->pressSend($change, page: $page)->assertSessionHas('success');
        // Somebody who may only choose the tiles is no one who may agree to a price.
        $this->represent('customer');
        $this->assertSame([], $this->project->representatives('may_agree')->all());
    }

    /** What cannot go yet has no button there, and the page says why. */
    public function test_there_is_nothing_to_send_before_it_is_counted_and_after_it_was_agreed(): void
    {
        $this->signed();
        $line = $this->line('1', '100');
        $change = $this->changeAsked();
        $open = fn () => $this->switchTo('director')->get(route('changes.send', $change->id));
        $open()->assertRedirect(route('changes.show', $change->id))->assertSessionHas('warning', 'Hələ heç nə hesablanmayıb: sifarişçiyə göndərməyə bir şey yoxdur.');
        // Nobody knows the price of a line: the page names it and has no button, and a made-up form does not pass either.
        $this->changeRow($change, $unpriced = $this->line('3', '100', more: ['sale_price' => null]), '5');
        $page = $open()->assertOk()->getContent();
        $this->assertStringContainsString('Bu mövqenin satış qiyməti məlum deyil. Müqavilənin fərqini yazın.', $this->said($page));
        $this->assertStringNotContainsString('name="answer_by"', $page);
        $this->from(route('changes.send', $change->id))->post(route('changes.send', $change->id), ['form_key' => $this->key(), 'answer_by' => '2026-12-30', 'version' => (new ChangeCheck($change->fresh()))->mark()])->assertSessionHasErrors('project');
        $this->changesBy('estimator')->drop($change, $this->people['estimator'], $change->lines()->where('estimate_line_id', $unpriced->id)->sole());
        // One line more and another less by the same sum: the contract stays as it is, so nobody is asked.
        $this->changeRow($change, $line, '10');
        $this->changeRow($change, $this->line('2', '100'), '-10');
        $open()->assertSessionHas('warning', 'Müqavilənin məbləği və müddəti dəyişmir, ona görə sifarişçidən soruşulmur.');
        $this->changeDays($change, 2);
        $this->changeAgreed($change);
        $open()->assertSessionHas('warning', 'Sifarişçi buna artıq razılıq verib.');
        $this->assertSame(1, $change->answers()->count());
    }

    /** Only the director sends, and only what is in his projects and still open. */
    public function test_only_the_director_sends(): void
    {
        $change = $this->fortyMore();
        foreach (['manager', 'estimator', 'foreman', 'finance', 'customer'] as $who) {
            $this->switchTo($who)->get(route('changes.send', $change->id))->assertForbidden();
            $this->post(route('changes.send', $change->id), ['form_key' => $this->key(), 'answer_by' => '2026-12-30'])->assertForbidden();
        }
        $this->switchTo('director')->get(route('changes.send', $change->id + 100))->assertNotFound();
        $this->assertSame(0, $change->answers()->count());
        $this->changesBy('manager')->withdraw($change, $this->people['manager'], 'Lazım deyil');
        $this->switchTo('director')->get(route('changes.send', $change->id))->assertSessionHas('warning', 'Sorğunun vəziyyəti: “Geri götürülüb”. Onu indi göndərmək olmaz.');
    }

    // ---- the cabinet

    private function openSheet(ChangeAnswer $sheet, User|string $who = 'customer'): string
    {
        return $this->switchTo($who)->get(route('cabinet.change', [$sheet->change->project_id, $sheet->id]))->assertOk()->getContent();
    }

    /** One of the two buttons under the sheet. */
    private function pressAnswer(ChangeAnswer $sheet, ?string $answer, ?string $comment = null, User|string $who = 'customer'): TestResponse
    {
        return $this->switchTo($who)->from($url = route('cabinet.change', [$sheet->change->project_id, $sheet->id]))->post($url, ['answer' => $answer, 'comment' => $comment]);
    }

    /** @return list<string> the types of what is still unread for this person */
    private function unread(User|string $who): array
    {
        return Notice::where('notifiable_id', $this->whoIs($who)->id)->whereNull('read_at')->orderBy('type')->pluck('type')->all();
    }

    /** From the bell of the customer to the contract: 200 000 until 30.06.2027 becomes 201 000 until 03.07.2027, and only the director puts it into force. */
    public function test_the_customer_reads_the_sheet_and_agrees(): void
    {
        $this->mayAgree('customer');
        $change = $this->changeForwarded($this->fortyMore());
        $this->pressSend($change)->assertSessionHas('success');
        $sheet = $change->answers()->sole();
        $this->assertSame(['change_ask'], $this->unread('customer'));
        $notice = Notice::where('type', 'change_ask')->sole();
        $this->assertStringContainsString('cavabınız 30.12.2026 tarixinə qədər lazımdır', $notice->data['text']);
        $this->switchTo('customer')->get(route('notices.open', $notice->id))->assertRedirect($url = route('cabinet.change', [$this->project->id, $sheet->id]));

        $this->travelTo('2026-12-24 09:12');
        $page = $this->openSheet($sheet);
        foreach (['Cavabınız 30.12.2026 tarixinə qədər lazımdır.', 'Məbləğ ƏDV-siz 200 000,00 AZN 201 000,00 AZN +1 000,00 AZN', 'Son gün 30.06.2027 03.07.2027 +3 iş günü', '+40 m² 25,00 +1 000,00'] as $text) {
            $this->assertStringContainsString($text, $this->said($page));
        }
        $this->assertSame([$this->people['customer']->id, '24.12.2026 09:12'], [$sheet->refresh()->seen_by, $sheet->seen_at->format('d.m.Y H:i')]);

        $this->travelTo('2026-12-24 10:15');
        $this->pressAnswer($sheet, 'yes')->assertRedirect($url)->assertSessionHas('success', 'Razılığınız qeyd olundu.');
        $said = $this->said($this->openSheet($sheet));
        $this->assertStringContainsString('Razılıq verilib. İndi qərarı şirkət verir, nəticə burada görünəcək. Cavab Razıyam Customer, 24.12.2026 10:15', $said);
        $this->assertStringNotContainsString('Cavabınız gözlənilir', $said);
        // It changes nothing by itself, and nobody is reminded of it any more.
        $this->assertSame(['deciding', [], '200000.00'], [$change->refresh()->status, $this->unread('customer'), (string) $this->project->contract()->sole()->sum()]);
        $this->assertContains('change', $this->unread('director'));
        $page = $this->switchTo('director')->get(route('changes.show', $change->id))->assertOk();
        $this->assertStringContainsString('Sifarişçi razıdır: Customer, 24.12.2026 10:15. Qərar sizindir.', $this->said($page));
        // Pressed once more, the answer is there already.
        $this->pressAnswer($sheet, 'yes')->assertSessionHas('warning', 'Cavabınız artıq qeyd olunub.');

        $this->travelTo('2026-12-28 11:00');
        $this->pressApprove($change)->assertSessionHas('success');
        $contract = $this->project->contract()->sole();
        $this->assertSame(['201000.00', '03.07.2027'], [(string) $contract->sum(), $contract->endsOn()->format('d.m.Y')]);
        $said = $this->said($this->openSheet($sheet));
        $this->assertStringContainsString('Bu dəyişiklik 28.12.2026 tarixindən qüvvədədir.', $said);
        $this->assertStringContainsString('Müqavilə Əvvəl Sonra Fərq Məbləğ ƏDV-siz 200 000,00 AZN 201 000,00 AZN +1 000,00 AZN Son gün 30.06.2027 03.07.2027 +3 iş günü', $said);
    }

    /** Less of a line, a line that is out, one that is dearer, a new one, one without a price of its own, and a sum that was agreed on by word: all of it stands in the sheet in plain words, and just the same before sending, in the cabinet and on paper. */
    public function test_every_kind_of_change_is_told_in_words(): void
    {
        $this->mayAgree('customer');
        $lines = array_map(fn (array $line) => $this->line($line[0], $line[1], more: ['name' => $line[2], 'sale_price' => $line[3], 'unit' => $line[4]]), [
            ['1', '500', 'Kafel', '25', 'm²'], ['2', '1200', 'Arakəsmə', '18.40', 'm²'], ['3', '24', 'Taxta qapı', '320', 'ədəd'], ['4', '300', 'Boya', '4', 'm²'], ['5', '100', 'Plintus', null, 'm'],
        ]);
        $this->signed(['amount' => '190000']);
        $change = $this->changeRow($this->changeAsked(['what' => "Qapılar dəyişir\nKafel artır"]), $lines[0], '40', '27');
        $this->changeRow($change, $lines[1], '-120');
        $this->changeRow($change, $lines[2], isOut: true);
        $this->changeRow($change, $lines[3], price: '4.50');
        $this->changeRow($change, $lines[4], '10');
        $this->changeNew($change, 'Metal qapı', '24', '410', ['unit' => 'ədəd', 'spec' => 'EI60']);
        $this->changesBy('manager')->setAmount($change, $this->people['manager'], '950', 'Sifarişçi ilə belə danışılıb', fn () => null);
        $sheet = fn (string $rows, string $words, string $sum, string $day = 'Son gün 30.06.2027 30.06.2027 dəyişmir') => "Nə dəyişir? {$words} Müqavilədə dəyişənlər Müqavilə İndi Olacaq Fərq Məbləğ ƏDV-siz {$sum} {$day}{$rows}";
        $rows = implode(' ', [
            ' Aşağıda məbləği yazılan işlərin cəmi +1 182,00 AZN-dir. Müqavilənin məbləği niyə başqa cür dəyişir: Sifarişçi ilə belə danışılıb',
            '“İndi” və “Olacaq” 23.12.2026 tarixinə olan rəqəmlərdir. Bu vaxtdan sonra başqa dəyişiklik qüvvəyə minsə, onlar da dəyişəcək. Bu dəyişikliyin fərqi eyni qalır.',
            'Hansı işlər dəyişir? Kod İş və ya material Miqdar Qiymət, AZN Məbləğin fərqi, AZN',
            'B01, yeni Kafel Yeni +40 m² 27,00 +1 080,00', 'B01-002 Arakəsmə Miqdar dəyişir -120 m² 18,40 -2 208,00', 'B01-003 Taxta qapı Müqavilədən çıxır -24 ədəd 320,00 -7 680,00',
            'B01-004 Boya Qiymət dəyişir 300 m² 4,00 → 4,50 +150,00', 'B01-005 Plintus Miqdar dəyişir +10 m ayrıca yazılmayıb ayrıca yazılmayıb', 'B01, yeni Metal qapı Yeni, EI60 +24 ədəd 410,00 +9 840,00',
        ]);
        $this->isTheSameEverywhere($change, $sheet($rows, 'Qapılar dəyişir Kafel artır', '190 000,00 AZN 190 950,00 AZN +950,00 AZN'));

        // Only a sum, and only days: there is no empty table of works.
        $change = $this->changeAsked(['what' => 'Hasar daha gec sökülür']);
        $this->changesBy('manager')->setAmount($change, $this->people['manager'], '-300', 'İcarə pulu qayıdır', fn () => null);
        $this->isTheSameEverywhere($change, $sheet(' Məbləğ niyə dəyişir: İcarə pulu qayıdır “İndi”', 'Hasar daha gec sökülür', '190 000,00 AZN 189 700,00 AZN -300,00 AZN'));
        $change = $this->changeDays($this->changeAsked(['what' => 'Yağış yağıb']), -2, reason: 'Üç gün işləmək olmayıb');
        $page = $this->isTheSameEverywhere($change, $sheet(' Müddət niyə dəyişir: Üç gün işləmək olmayıb “İndi”', 'Yağış yağıb', '190 000,00 AZN 190 000,00 AZN dəyişmir', 'Son gün 30.06.2027 28.06.2027 -2 iş günü'));
        $this->assertStringNotContainsString('Hansı işlər dəyişir?', $page);
    }

    /** The page of sending, the cabinet and the paper show one and the same sheet. */
    private function isTheSameEverywhere(Change $change, string $said): string
    {
        $this->changeForwarded($change);
        $pages = ['sending' => $this->sending($change), 'paper' => $this->get(route('changes.print', $change->id))->assertOk()->getContent()];
        $pages['cabinet'] = $this->openSheet($this->changeSent($change));
        $pages['sent, on paper'] = $this->switchTo('director')->get(route('changes.print', $change->id))->assertOk()->getContent();
        foreach ($pages as $where => $page) {
            $this->assertStringContainsString($said, $this->said($page), $where);
        }

        return $page;
    }

    /** Whoever says no has to say why, and what they have typed does not get lost. Then the director counts it anew or refuses it. */
    public function test_to_say_no_the_customer_has_to_say_why(): void
    {
        $this->mayAgree('customer');
        $sheet = $this->changeSent($change = $this->changeForwarded($this->fortyMore()));
        $page = $this->followingRedirects()->pressAnswer($sheet, 'no')->assertOk();
        $this->assertStringContainsString('Şərh istəyə bağlı Razı deyilsinizsə, səbəbini burada yazın. Niyə razı deyilsiniz? Yazın.', $this->said($page));
        $page = $this->followingRedirects()->pressAnswer($sheet, 'bəlkə', 'Kafel 23 manat olsun');
        $this->assertStringContainsString('Cavabınızı seçin: “Razıyam” və ya “Razı deyiləm”.', $this->said($page));
        $this->assertStringContainsString('Kafel 23 manat olsun</textarea>', $page->getContent());
        $this->assertNull($sheet->refresh()->answer);

        $this->pressAnswer($sheet, 'no', 'Kafel 23 manat olsun')->assertSessionHas('success', 'Cavabınız qeyd olundu: razı deyilsiniz.');
        $this->assertStringContainsString('Razılıq verilməyib. Şirkət dəyişikliyi yenidən hesablayacaq və ya ondan imtina edəcək. Cavab Razı deyiləm Customer, 23.12.2026 10:00 Kafel 23 manat olsun', $this->said($this->openSheet($sheet)));
        $page = $this->switchTo('director')->get(route('changes.show', $change->id))->assertOk();
        $this->assertStringContainsString('Sifarişçi razı deyil. Yenidən hesablayın və ya rədd edin.', $this->said($page));
        $page->assertSee('Sifarişçiyə yenidən göndər');
        // Nobody asks the same once more without knowing it.
        $this->assertStringContainsString('Sifarişçi bu rəqəmlərə razılıq verməyib: Customer, 23.12.2026 10:00. “Kafel 23 manat olsun” Vərəqi göndərsəniz, ondan eyni şeyi bir də soruşacaqsınız.', $this->said($this->sending($change)));
        // The wrong button was pressed: the same sheet goes once more and gets another answer.
        $this->pressSend($change->refresh())->assertSessionHas('success');
        $second = $change->answers()->reorder()->latest('id')->first();
        $this->pressAnswer($second, 'yes')->assertSessionHas('success');
        $this->pressApprove($change)->assertSessionHas('success');
        $this->assertSame('approved', $change->refresh()->status);
        // What they have refused is not what they are bound by, even if the numbers are the same: neither here nor on paper.
        $page = $this->said($this->openSheet($sheet));
        $this->assertStringContainsString('Bu, köhnə vərəqdir: sonra yenisi göndərilib.', $page);
        $this->assertStringNotContainsString('qüvvədədir', $page);
        $page = $this->said($this->switchTo('director')->get(route('changes.print', [$change->id, 'vereq' => $sheet->id]))->assertOk());
        $this->assertStringContainsString('Sifarişçi bu vərəqə razılıq verməyib.', $page);
        foreach (['İmza', 'razıdır', 'Qüvvədədir', '201 000,00'] as $text) {
            $this->assertStringNotContainsString($text, $page);
        }
        $this->assertStringContainsString('Sifarişçi bu dəyişikliyə razıdır. Ad, soyad, vəzifə İmza Tarix', $this->said($this->get(route('changes.print', $change->id))));
    }

    /** Refused in the cabinet, and then agreed to on paper about the same numbers: this last sheet is what the contract has changed by. */
    public function test_a_paper_that_follows_a_refusal_is_the_answer(): void
    {
        $this->mayAgree('customer');
        $sheet = $this->changeSent($change = $this->changeForwarded($this->fortyMore()));
        $this->pressAnswer($sheet, 'no', 'Yanlış düymə')->assertSessionHas('success');
        $this->pressPaper($change->refresh())->assertSessionHas('success');
        $said = 'Cavab Razı deyiləm Customer, 23.12.2026 10:00 Yanlış düymə Razıyam Aygün Quliyeva, direktor, 23.12.2026, kağız üzərində Cavabın sənədi 1';
        $this->assertStringContainsString("Razılıq verilib. İndi qərarı şirkət verir, nəticə burada görünəcək. {$said}", $this->said($this->openSheet($sheet)));
        $this->pressApprove($change)->assertSessionHas('success');
        $page = $this->said($this->openSheet($sheet));
        $this->assertStringContainsString("Bu dəyişiklik 23.12.2026 tarixindən qüvvədədir. {$said}", $page);
        $this->assertStringContainsString('200 000,00 AZN 201 000,00 AZN', $page);
    }

    /** Two people of the customer have the page open. The first answer counts, and the other one reads whose it was. */
    public function test_the_first_answer_counts(): void
    {
        $leyla = $this->person('leyla', [Role::Customer]);
        $this->mayAgree('customer', $leyla);
        $sheet = $this->changeSent($this->changeForwarded($this->fortyMore()));
        $this->openSheet($sheet, $leyla);
        $this->pressAnswer($sheet, 'yes')->assertSessionHas('success');
        $page = $this->said($this->followingRedirects()->pressAnswer($sheet, 'no', 'Çox bahadır', $leyla));
        $this->assertStringContainsString('Artıq cavab verilib: Customer, 23.12.2026 10:00. Səhvdirsə, şirkətə xəbər verin.', $page);
        // What was typed is there to be taken along.
        $this->assertStringContainsString('Yazdığınız şərh göndərilmədi: “Çox bahadır”', $page);
        $this->assertStringNotContainsString('Cavabınız gözlənilir', $page);
        $this->assertSame(['yes', $this->people['customer']->id, null], array_values($sheet->refresh()->only(['answer', 'user_id', 'comment'])));
    }

    /** Given back to those who count: the customer reads that, without the reason, and an answer to the old sheet is not taken. The next sheet takes its place. */
    public function test_a_sheet_that_was_given_back_takes_no_answer(): void
    {
        $this->mayAgree('customer');
        $first = $this->changeSent($change = $this->changeForwarded($this->fortyMore()));
        $this->openSheet($first);
        $this->changeEnded('back', $change, 'Alış qiyməti bahalaşıb')->assertSessionHas('success');
        $this->assertSame([], $this->unread('customer'));

        $this->travelTo('2026-12-24 10:00');
        $page = $this->said($this->followingRedirects()->pressAnswer($first, 'no', 'Vaxt azdır'));
        $this->assertStringContainsString('Bu sorğu yenidən hesablanır. Yeni vərəq göndərildikdə cavab verə bilərsiniz.', $page);
        $this->assertStringContainsString('Yazdığınız şərh göndərilmədi: “Vaxt azdır”', $page);
        $this->assertStringContainsString('Yenidən hesablanır, ona görə indi cavab lazım deyil. Yeni razılıq lazım olsa, sizə yeni vərəq göndəriləcək.', $page);
        $this->assertStringNotContainsString('bahalaşıb', $page);
        $this->assertNull($first->refresh()->answer);
        // As long as it is counted, the sheet promises no new sum of the contract.
        $this->assertStringNotContainsString('201 000,00', $page);
        $this->assertStringContainsString('Yenidən hesablanır', $this->said($this->get(route('cabinet.show', $this->project->id))));

        $this->changeRow($change->refresh(), $change->lines()->sole()->estimateLine, '60');
        $second = $this->changeSent($this->changeForwarded($change));
        $page = $this->openSheet($first);
        $this->assertStringContainsString('Bu, köhnə vərəqdir: sonra yenisi göndərilib. Yeni vərəqə baxın', $this->said($page));
        $this->assertStringContainsString('href="'.route('cabinet.change', [$this->project->id, $second->id]).'"', $page);
        $this->assertStringNotContainsString('name="answer"', $page);
        $this->pressAnswer($first, 'yes')->assertSessionHasErrors('project');
        $page = $this->said($this->openSheet($second));
        $this->assertStringContainsString('Cavabınız 31.12.2026 tarixinə qədər lazımdır.', $page);
        $this->assertStringContainsString('Bu dəyişiklik üzrə başqa vərəqlər 23.12.2026 +1 000,00 AZN, +3 iş günü Cavabsız qalıb', $page);
        $this->pressAnswer($second, 'yes')->assertSessionHas('success');
        $this->assertSame([null, 'yes'], [$first->refresh()->answer, $second->refresh()->answer]);
    }

    /** Sent, given back and sent once more: with two sheets the page has to open for everybody just as with one, whatever has become of them. */
    public function test_a_request_that_was_sent_twice_opens_for_everybody(): void
    {
        $this->mayAgree('customer');
        $first = $this->changeSent($change = $this->changeForwarded($this->fortyMore()));
        $this->changesBy('manager')->giveBack($change->refresh(), $this->people['manager'], 'Səhv');
        $second = $this->changeSent($this->changeForwarded($change->refresh()));
        $open = function () use ($change, $first, $second): void {
            foreach (['director', 'manager', 'estimator', 'foreman', 'finance'] as $who) {
                $this->switchTo($who)->get(route('changes.show', $change->id))->assertOk();
                $this->get(route('changes', $this->project->id))->assertOk();
                $who === 'foreman' || $this->get(route('changes.print', [$change->id, 'vereq' => $first->id]))->assertOk();
            }
            foreach (['director', 'manager', 'customer'] as $who) {
                $this->switchTo($who)->get(route('cabinet.show', $this->project->id))->assertOk();
                array_map(fn (ChangeAnswer $sheet) => $this->openSheet($sheet, $who), [$first, $second]);
            }
        };
        $open();
        $this->travelTo('2027-01-02 09:00');
        $open();
        $this->pressAnswer($second, 'yes')->assertSessionHas('success');
        $open();
        $this->pressApprove($change)->assertSessionHas('success');
        $open();
    }

    /** They have agreed, and then it was counted anew: whether that still holds depends on the numbers, and just so it is told. */
    public function test_a_consent_before_a_new_count_is_told_as_it_is(): void
    {
        $this->mayAgree('customer');
        $sheet = $this->changeSent($change = $this->changeForwarded($this->fortyMore()));
        $this->pressAnswer($sheet, 'yes')->assertSessionHas('success');
        $this->travelTo('2026-12-24 10:00');
        $this->changesBy('director')->giveBack($change->refresh(), $this->people['director'], 'Bir də baxın');
        $told = 'Yenidən hesablanır. Rəqəmlər eyni qalarsa, razılığınız qüvvədə qalır. Dəyişərsə, sizə yeni vərəq göndəriləcək. Cavab Razıyam Customer, 23.12.2026 10:00';
        $this->assertStringContainsString($told, $this->said($this->openSheet($sheet)));
        // The same numbers: the consent holds, and it comes into force without another question.
        $this->changeForwarded($change->refresh());
        $this->assertStringContainsString('Razılıq verilib. İndi qərarı şirkət verir, nəticə burada görünəcək.', $page = $this->said($this->openSheet($sheet)));
        $this->assertStringNotContainsString('Yenidən hesablanır', $page);
        $this->pressApprove($change)->assertSessionHas('success');
        $this->assertStringContainsString('Bu dəyişiklik 24.12.2026 tarixindən qüvvədədir.', $this->said($this->openSheet($sheet)));
    }

    /** Yes to 40, no to 60, and the company goes back to 40: it can only come into force now, and nobody waits for a sheet that is not going to come. */
    public function test_a_consent_holds_again_when_the_company_goes_back_to_it(): void
    {
        $this->mayAgree('customer');
        $change = $this->changeForwarded($this->fortyMore(days: 0));
        $line = $change->lines()->sole()->estimateLine;
        $again = function (string $quantity) use (&$change, $line): void {
            $this->travel(5)->minutes();
            $this->changeEnded('back', $change->fresh(), 'Bir də baxın')->assertSessionHasNoErrors();
            $change = $this->changeForwarded($this->changeRow($change->refresh(), $line, $quantity));
        };
        $list = fn () => $this->said($this->switchTo('customer')->get(route('cabinet.show', $this->project->id))->assertOk());
        $this->pressAnswer($first = $this->changeSent($change), 'yes')->assertSessionHas('success');
        $again('60');
        $this->pressAnswer($last = $this->changeSent($change), 'no', 'Bu qədər lazım deyil')->assertSessionHas('success');
        $again('40');
        $this->travel(5)->minutes();
        // On the sheet that they had refused, and on the one that they had agreed to.
        $said = 'Bu vərəqdəki rəqəmlər sonra dəyişib. Razılıq 23.12.2026 tarixində verilib: +1 000,00 AZN. İndi qərarı şirkət verir.';
        $this->assertStringContainsString($said, $page = $this->said($this->openSheet($last)));
        $this->assertStringNotContainsString('yeni vərəq göndəriləcək', $page);
        $this->assertStringContainsString('Razılıq verilib. İndi qərarı şirkət verir, nəticə burada görünəcək.', $page = $this->said($this->openSheet($first)));
        $this->assertStringNotContainsString('Köhnə vərəq', $page);
        $this->assertMatchesRegularExpression('/\+1 000,00 AZN Customer, 23\.12\.2026 10:00 Razılıq verilib/u', $list());
        // Somebody of them writes that they do not want these either: that is their last word about them.
        $this->pressPaper($change, ['answer' => 'no', 'comment' => 'Fikrimizi dəyişdik'])->assertSessionHas('success');
        $this->assertStringContainsString('Bu vərəqdəki rəqəmlər sonra dəyişib. Razılıq verilməyib: +1 000,00 AZN.', $this->said($this->openSheet($last)));
        $this->assertMatchesRegularExpression('/\+1 000,00 AZN [^№]*Razılıq verilməyib/u', $list());
        $this->pressPaper($change)->assertSessionHas('success');
        $this->assertStringContainsString('Razılıq kağız üzərində verilib: +1 000,00 AZN.', $this->said($this->openSheet($last)));
        $this->pressApprove($change)->assertSessionHas('success');
        $this->assertStringContainsString('başqa rəqəmlərlə qüvvədədir: +1 000,00 AZN', $this->said($this->openSheet($last)));
    }

    /** A project that is handed over keeps its sheets, and nobody answers, sends or hides anything there any more. */
    public function test_in_a_closed_project_the_sheets_are_only_read(): void
    {
        $this->mayAgree('customer');
        $done = $this->changeForwarded($this->fortyMore(['files' => [$this->picture()]]));
        $this->changeAnswered($agreed = $this->changeSent($done, [($file = $done->attachments()->sole())->id]));
        $this->pressApprove($done)->assertSessionHas('success');
        $change = $this->changeForwarded($this->changeDays($this->changeAsked(), 2));
        $waits = $this->changeSent($change);
        $this->assertNotEmpty($this->unread('customer'));
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertSame([], $this->unread('customer'));

        $page = $this->openSheet($waits);
        $this->assertStringContainsString('Şirkət bu dəyişikliyi geri götürüb', $this->said($page));
        foreach ([$page, $this->openSheet($agreed)] as $page) {
            $this->assertSame(0, preg_match_all('/<form[^>]*action="[^"]*deyisiklik/', $page));
        }
        $this->post(route('cabinet.change', [$this->project->id, $waits->id]), ['answer' => 'yes'])->assertRedirect(route('cabinet.show', $this->project->id))->assertSessionHas('warning', Project::CLOSED);
        $this->get(route('files.show', $file->id))->assertOk();
        $this->switchTo('director');
        foreach ([$done, $change] as $one) {
            $this->assertStringNotContainsString('gizlət', $this->get(route('changes.show', $one->id))->assertOk()->getContent());
            $this->get(route('changes.print', $one->id))->assertOk();
        }
        $this->post(route('changes.file.hide', [$done->id, $file->id]))->assertRedirect(route('projects.show', $this->project->id))->assertSessionHas('warning', Project::CLOSED);
        $this->assertTrue($file->refresh()->visible_to_customer);
    }

    /** They read everything and have no buttons. A made-up form gives them no answer either. */
    public function test_only_who_has_the_right_can_answer(): void
    {
        $leyla = $this->person('leyla', [Role::Customer]);
        $this->project->members()->attach($leyla);
        // The right to choose the materials is another one.
        $this->represent($leyla);
        $sheet = $this->changeSent($this->changeForwarded($this->fortyMore()));
        $page = $this->openSheet($sheet, $leyla);
        $this->assertStringContainsString('Cavab 30.12.2026 tarixinə qədər lazımdır. Sizin tərəfdən cavab verən şəxs hələ seçilməyib: bunu şirkətə bildirin.', $this->said($page));
        $this->mayAgree('customer');
        $this->assertStringContainsString('Cavab 30.12.2026 tarixinə qədər lazımdır. Cavabı verir: Customer.', $this->said($this->openSheet($sheet, $leyla)));
        foreach ([$leyla, 'director', 'manager'] as $who) {
            $this->assertStringNotContainsString('name="answer"', $this->openSheet($sheet, $who));
            $this->pressAnswer($sheet, 'yes', null, $who)->assertRedirect()->assertSessionHasErrors(['project' => 'Bu layihədə müqavilə dəyişikliklərinə cavab vermək hüququnuz yoxdur.']);
        }
        foreach (['estimator', 'foreman', 'finance', 'buyer', 'storekeeper'] as $who) {
            $this->switchTo($who)->get(route('cabinet.change', [$this->project->id, $sheet->id]))->assertForbidden();
            $this->pressAnswer($sheet, 'yes', null, $who)->assertForbidden();
        }
        $this->assertNull($sheet->refresh()->answer);
        // What the staff opens is no sign that the customer has seen it.
        $this->assertSame($leyla->id, $sheet->seen_by);
    }

    /** Another customer has another project: for them neither the project nor the sheet exists, and the sheet is not found under a project of their own. */
    public function test_a_sheet_of_another_project_does_not_exist(): void
    {
        $stranger = $this->person('yad', [Role::Customer]);
        $other = $this->makeProject('Körpü');
        $other->members()->attach($stranger, ['may_agree' => true]);
        $this->mayAgree('customer');
        $sheet = $this->changeSent($change = $this->changeForwarded($this->fortyMore()));
        foreach ([$this->project->id, $other->id] as $id) {
            $url = route('cabinet.change', [$id, $sheet->id]);
            $this->switchTo($stranger)->get($url)->assertNotFound();
            $this->post($url, ['answer' => 'yes'])->assertNotFound();
        }
        // An answer that lies here on paper was never sent, so it has no page there.
        $this->changesBy('manager')->giveBack($change->refresh(), $this->people['manager'], 'Səhv');
        $this->changeOnPaper($this->changeCounted($change->refresh()));
        $paper = $change->answers()->whereNull('sent_at')->sole();
        $this->switchTo('customer')->get(route('cabinet.change', [$this->project->id, $paper->id]))->assertNotFound();
        $this->assertNull($sheet->refresh()->answer);
    }

    /** An address that somebody has typed is a page or none at all, and a text that fits into its box is never too long: the browser sends two letters for a line break. */
    public function test_addresses_and_texts_of_any_kind(): void
    {
        $this->mayAgree('customer');
        $sheet = $this->changeSent($change = $this->changeForwarded($this->fortyMore()));
        $long = str_replace("\n", "\r\n", $text = rtrim(str_repeat(str_repeat('ə', 99)."\n", 10)));
        $url = route('cabinet.change', [$this->project->id, $sheet->id]);
        $this->switchTo('customer');
        foreach (['x', '0', '-1', '1e9', '99999999999999999999'] as $typed) {
            $this->get("{$url}?sehife={$typed}")->assertOk()->assertSee('+40 m²');
            $cabinet = $this->get(route('cabinet.show', [$this->project->id, 'deyisiklik' => $typed]));
            // Behind its end the list begins again.
            strlen($typed) > 2 ? $cabinet->assertRedirect(route('cabinet.show', $this->project->id)) : $cabinet->assertOk()->assertSee('ikinci mərtəbədə');
            $this->get(route('changes.print', [$change->id, 'vereq' => $typed]))->assertForbidden();
        }
        $this->pressAnswer($sheet, 'no', $long.'ə')->assertSessionHas('success');
        $this->assertSame("{$text}ə", $sheet->refresh()->comment);
        $this->switchTo('manager');
        foreach (['x', '-1', '1e9', '99999999999999999999'] as $typed) {
            $this->get(route('changes.print', [$change->id, 'vereq' => $typed]))->assertNotFound();
        }
        $this->get(route('changes.print', [$change->id, 'vereq' => ['1']]))->assertStatus(400);
        $this->pressPaper($change, ['answer' => 'no', 'comment' => "{$long}ə"])->assertSessionHas('success');
        $this->assertSame("{$text}ə", $change->answers()->reorder()->latest('id')->first()->comment);
        $this->pressPaper($change, ['answer' => 'no', 'comment' => "{$long}əə"])->assertSessionHasErrors('comment', null, 'kagiz');
        $this->switchTo('director')->followingRedirects()->from(route('changes.send', $change->id))->post(route('changes.send', $change->id), ['form_key' => $this->key(), 'answer_by' => '2026-12-99', 'ticked' => ['x']])->assertOk()->assertSee('class="wrong"', false);
    }

    /** The section of the cabinet: nothing before the first sheet, then what waits for an answer, then the newest, five on a page. */
    public function test_the_cabinet_lists_all_that_was_sent(): void
    {
        $this->mayAgree('customer');
        $line = $this->line('1', '8000', more: ['sale_price' => '25']);
        $this->signed();
        $ask = fn (string $what, string $more) => $this->changeForwarded($this->changeRow($this->changeAsked(['what' => $what]), $line, $more));
        $list = function (string $url = ''): string {
            $page = $this->switchTo('customer')->get(route('cabinet.show', $this->project->id).$url)->assertOk()->getContent();

            return $this->said(explode('</section>', explode('<section id="deyisiklikler">', $page)[1] ?? '', 2)[0]);
        };
        $first = $ask('Pilləkən kafeli', '1');
        $this->assertSame('', $list());
        $this->changeApproved($first);
        foreach (['Dəhliz kafeli', 'Hamam kafeli', 'Zirzəmi kafeli', 'Eyvan kafeli'] as $at => $what) {
            $this->changeAgreed($ask($what, (string) ($at + 2)));
        }
        $waiting = $this->changeSent($ask('Foye kafeli', '6'));
        // Nobody of the customer hears of what is still counted here.
        $ask('Dam kafeli', '9');
        $this->changesBy('director')->refuse($refused = Change::where('number', 5)->sole(), $this->people['director'], 'Bizə sərf etmir');
        $page = $list();
        $this->assertSame([6, 5, 4, 3, 2], array_map(intval(...), $this->numbers($page)));
        $this->assertStringContainsString('№ 6. Foye kafeli +150,00 AZN Cavab 30.12.2026 tarixinə qədər lazımdır Cavabınız gözlənilir', $page);
        $this->assertStringContainsString('№ 5. Eyvan kafeli +125,00 AZN Göndərilib: 23.12.2026 İmtina edilib', $page);
        $this->assertStringContainsString('№ 4. Zirzəmi kafeli +100,00 AZN Customer, 23.12.2026 10:00 Razılıq verilib', $page);
        $this->assertStringNotContainsString('Dam kafeli', $page);
        $this->assertStringNotContainsString('sərf etmir', $page);
        $this->assertStringContainsString('№ 1. Pilləkən kafeli +25,00 AZN Qüvvəyə minib: 23.12.2026 Qüvvədədir', $list('?deyisiklik=2'));
        $this->assertStringContainsString('Şirkət bu dəyişiklikdən imtina edib. Müqavilə dəyişmir.', $this->said($this->openSheet($refused->answers()->sole())));

        // Of a sheet that waits the customer with several projects reads on the first page already.
        $this->makeProject('Körpü')->members()->attach($this->people['customer']);
        $this->assertStringContainsString('1 müqavilə dəyişikliyi cavab gözləyir', $this->said($this->switchTo('customer')->get(route('home'))));
        $this->changeAnswered($waiting);
        $this->assertStringNotContainsString('cavab gözləyir', $this->said($this->switchTo('customer')->get(route('home'))));
    }

    /** Whether two changes wait for an answer or ten, and however often each of them was sent, a page asks the database just as often. */
    public function test_a_long_list_costs_no_more_than_a_short_one(): void
    {
        $this->mayAgree('customer');
        $line = $this->line('1', '8000', more: ['sale_price' => '25']);
        $this->signed();
        $sheets = [];
        $send = function (int $times) use ($line, &$sheets): void {
            $change = $this->changeRow($this->changeAsked(['files' => [$this->picture(), $this->upload('mektub.pdf', self::PDF)]]), $line, '4');
            foreach (range(1, $times) as $time) {
                $time > 1 && $this->changesBy('director')->giveBack($change->refresh(), $this->people['director'], "Səhv {$time}");
                $sheets[$change->id] = $this->changeSent($this->changeForwarded($change->refresh()), $change->attachments()->pluck('id')->all());
            }
        };
        $count = function (string $who, string $url): int {
            $this->switchTo($who)->get($url)->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();

            return tap(count(DB::getQueryLog()), fn () => DB::disableQueryLog());
        };
        $pages = function () use (&$sheets, $count): array {
            $sheet = end($sheets);

            return array_map(fn (array $page) => $count(...$page), [
                ['customer', route('cabinet.show', $this->project->id)], ['customer', route('cabinet')], ['customer', route('cabinet.change', [$this->project->id, $sheet->id])], ['manager', route('changes.show', $sheet->change_id)],
                ['manager', route('control')], ['director', route('panel')], ['director', route('panel.show', [$this->project->id, 'gecikme'])],
            ]);
        };
        $this->makeProject('Körpü')->members()->attach($this->people['customer']);
        array_map($send, [2, 2]);
        $this->travelTo('2027-01-02 09:00');
        $few = $pages();
        $this->travelTo('2026-12-24 09:00');
        array_map($send, [1, 2, 3, 1, 2, 1, 1, 5]);
        $this->travelTo('2027-01-02 09:00');
        $this->assertSame($few, $pages());
    }

    // ---- when the answer does not come

    /** Whoever comes in the morning finds the bell, however it was read before: 7, 3 and 1 days before the day, on it and then daily. The day after it the manager and the director hear of it as well. */
    public function test_the_customer_is_reminded_until_there_is_an_answer(): void
    {
        $this->mayAgree('customer');
        $sheet = $this->changeSent($change = $this->changeForwarded($this->fortyMore()), answerBy: '2027-01-04');
        $rung = array_fill_keys(['customer', 'manager', 'director', 'foreman', 'estimator', 'finance'], []);
        for ($day = today(); $day->format('Y-m-d') <= '2027-01-06'; $day = $day->copy()->addDay()) {
            $this->travelTo($day->format('Y-m-d').' 09:00');
            // Reminders are counted by the first page of the day, whoever opens it.
            $this->flushSession()->switchTo('customer')->get(route('cabinet'))->assertOk();
            foreach (array_keys($rung) as $who) {
                if ($new = array_intersect($this->unread($who), ['change_ask', 'change_due'])) {
                    $rung[$who][] = $day->format('d.m').' '.implode($new);
                }
                Notice::where('notifiable_id', $this->people[$who]->id)->update(['read_at' => now()]);
            }
        }
        $late = ['05.01 change_due', '06.01 change_due'];
        $this->assertSame([
            'customer' => ['23.12 change_ask', '28.12 change_ask', '01.01 change_ask', '03.01 change_ask', '04.01 change_ask', '05.01 change_ask', '06.01 change_ask'],
            'manager' => $late, 'director' => $late, 'foreman' => [], 'estimator' => [], 'finance' => [],
        ], $rung);
        // No reminder names a sum: whoever stands beside the phone may read it.
        $this->assertSame([], Notice::whereIn('type', ['change_ask', 'change_due'])->get()->filter(fn (Notice $notice) => str_contains($notice->data['text'], '000'))->all());
        $this->travelTo('2027-01-07 09:00');
        $this->flushSession()->switchTo('customer')->get(route('cabinet'));
        $this->assertSame([['change_ask'], ['change_due']], [$this->unread('customer'), $this->unread('manager')]);
        // The answer settles all of it, and the turn is the director's.
        $this->pressAnswer($sheet, 'yes')->assertSessionHas('success');
        $this->assertSame([[], 0, ['change']], [$this->unread('customer'), Notice::whereIn('type', ['change_ask', 'change_due'])->count(), array_values(array_unique($this->unread('director')))]);
    }

    /** What the customer should have said by now stands among the delays of the panel and on the page of control, until there is an answer or it is counted anew. */
    public function test_a_missed_day_stands_where_the_director_and_the_manager_look(): void
    {
        $this->mayAgree('customer');
        $first = $this->changeSent($change = $this->changeForwarded($this->fortyMore()));
        $panel = fn () => $this->said($this->switchTo('director')->get(route('panel.show', [$this->project->id, 'gecikme']))->assertOk());
        $control = fn (User|string $who = 'manager') => $this->said($this->switchTo($who)->get(route('control'))->assertOk());
        $this->travelTo('2026-12-30 09:00');
        $this->assertStringNotContainsString('Dəyişiklik № 1', $panel().$control());

        $this->travelTo('2027-01-02 09:00');
        $this->assertStringContainsString('Dəyişiklik № 1: Sifarişçi ikinci mərtəbədə daha 40 m² istəyir Sifarişçi cavab verməli idi: 30.12.2026', $panel());
        $this->assertStringContainsString('Sifarişçidən gecikən cavablar Sifarişçi ikinci mərtəbədə daha 40 m² istəyir Dəyişiklik № 1, L-001 Məktəb. Cavab 30.12.2026 tarixinə qədər lazım idi, sifarişçi vərəqi hələ açmayıb 3 gün gecikir', $control());
        $this->openSheet($first);
        $this->assertStringContainsString('lazım idi, vərəqə baxıb: Customer 3 gün gecikir', $control('director'));
        $page = $this->said($this->switchTo('manager')->get(route('changes.show', $change->id)));
        $this->assertStringContainsString('Sifarişçi vaxtında cavab verməyib. Cavab 30.12.2026 tarixinə qədər gözlənilirdi. Ona zəng edin: cavabı kağız üzərində və ya mesajla da almaq olar.', $page);
        $this->assertStringNotContainsString('zəng edin', $this->said($this->switchTo('foreman')->get(route('changes.show', $change->id))));
        $this->assertStringContainsString('Cavabınız 30.12.2026 tarixinə qədər lazım idi. Vərəqi oxuyun və cavab verin', $this->said($this->openSheet($first)));
        // Whoever manages another project hears nothing of it.
        $stranger = $this->person('elvin', [Role::Manager]);
        $this->assertStringNotContainsString('Sifarişçidən gecikən cavablar', $control($stranger));

        // It is counted anew and goes out once more. The old sheet is not waited for any longer, and the new one not yet.
        $this->changesBy('manager')->giveBack($change->refresh(), $this->people['manager'], 'Səhv');
        $this->assertStringNotContainsString('Dəyişiklik № 1', $panel().$control());
        $second = $this->changeSent($this->changeForwarded($change->refresh()), answerBy: '2027-01-05');
        $this->assertStringNotContainsString('Dəyişiklik № 1', $panel().$control());
        $this->travelTo('2027-01-06 09:00');
        $this->assertStringContainsString('Sifarişçi cavab verməli idi: 05.01.2027', $panel());
        $this->pressAnswer($second, 'yes')->assertSessionHas('success');
        $this->assertStringNotContainsString('Dəyişiklik № 1', $panel().$control());
    }

    // ---- on paper

    /** The form on the page of the request, as the manager fills it in. @param list<UploadedFile>|null $files @param string|null $page one that was opened before */
    private function pressPaper(Change $change, array $typed = [], ?array $files = null, User|string $who = 'manager', ?string $page = null): TestResponse
    {
        $this->switchTo($who);
        $page ??= $this->get(route('changes.show', $change->id))->getContent();
        preg_match('~<details class="more wideopen" id="kagiz".*?name="form_key" value="([^"]+)".*?name="version" value="([^"]+)"~s', $page, $found);

        return $this->from(route('changes.show', $change->id))->post(route('changes.paper', $change->id), ['form_key' => $found[1] ?? $this->key(), 'version' => $found[2] ?? '', 'answer' => 'yes', 'name' => 'Aygün Quliyeva, direktor', 'dated_on' => today()->format('Y-m-d'), 'comment' => null, 'files' => $files ?? [$this->upload('imzali.pdf', self::PDF)], ...$typed]);
    }

    /** The customer has signed the sheet at a meeting, and nobody has sent anything. The manager writes it down, and nothing but the decision of the director is missing. */
    public function test_an_answer_on_paper_needs_no_sending(): void
    {
        $change = $this->fortyMore();
        // As long as it is counted nobody can sign it.
        $this->switchTo('manager')->get(route('changes.show', $change->id))->assertDontSee('id="kagiz"', false);
        $this->pressPaper($change)->assertSessionHasErrors('project');
        $this->changeCounted($change);
        $page = $this->switchTo('manager')->get(route('changes.show', $change->id))->assertSee('id="kagiz"', false)->getContent();
        $this->assertStringContainsString('Cavabı kağızda və ya mesajla almışam', $this->said($page));

        $this->pressPaper($change, ['dated_on' => '2026-12-21'])->assertRedirect(route('changes.show', $change->id))->assertSessionHas('success', 'Sifarişçinin cavabı yazıldı.');
        $paper = $change->answers()->sole();
        $this->assertSame([null, 'yes', 'Aygün Quliyeva, direktor', '21.12.2026', '1000.00', 3], [$paper->sent_at, $paper->answer, $paper->name, $paper->dated_on->format('d.m.Y'), $paper->amount, $paper->days]);
        $this->assertSame(1, $paper->attachments()->count());
        $page = $this->said($this->get(route('changes.show', $change->id)));
        $this->assertStringContainsString('23.12.2026 10:00, kağızdan yazılıb +1 000,00 AZN, +3 iş günü Razıdır: Aygün Quliyeva, direktor, 21.12.2026, kağız üzərində. Sistemə yazıb: Manager. imzali.pdf Sil: imzali.pdf Fayl sistemdən silinəcək, sifarişçi də onu görməyəcək. Başqa sənədi yoxdursa, bu cavab da sayılmayacaq. Səbəb Bəli, sil Vərəqə bax Razıdır', $page);
        // Pressed once more, or with another page of the same paper.
        $this->pressPaper($change, ['dated_on' => '2026-12-21'])->assertSessionHas('warning', 'Bu cavab artıq yazılıb, təkrar yazılmadı.');
        $this->pressPaper($change, ['dated_on' => '2026-12-21'], [$this->picture('ikinci sehife.jpg')])->assertSessionHas('success');
        $this->assertSame([1, 2], [$change->answers()->count(), $paper->attachments()->count()]);

        $this->changeForwarded($change);
        $this->pressApprove($change)->assertSessionHas('success');
        $this->assertSame('201000.00', (string) $this->project->contract()->sole()->sum());
        // Nothing was ever sent, so the customer has no page of it.
        $this->switchTo('customer')->get(route('cabinet.show', $this->project->id))->assertDontSee('Müqavilə dəyişiklikləri');
    }

    /** A refusal on paper of what was never sent: then it goes to the cabinet for the first time, not once more. */
    /** The manager has taken the wrong scan, an invoice of the supplier. It goes with a reason as soon as the right one is there, and nobody opens it any more. */
    public function test_a_wrong_paper_is_taken_away_with_a_reason(): void
    {
        $change = $this->changeForwarded($this->fortyMore());
        $this->mayAgree('customer');
        $this->changeSent($change);
        $this->pressPaper($change, files: [$this->upload('faktura.pdf', self::PDF.'1')])->assertSessionHas('success');
        $wrong = $change->answers()->sole()->attachments()->sole();
        $this->switchTo('customer')->get(route('files.show', $wrong->id))->assertOk();
        [$url, $bag] = [route('changes.paper.drop', [$change->id, $wrong->id]), "sil{$wrong->id}"];
        foreach (['estimator', 'foreman', 'finance', 'buyer', 'customer'] as $who) {
            $this->switchTo($who)->post($url, ['reason' => 'Lazım deyil'])->assertForbidden();
        }
        $this->switchTo('manager')->get(route('changes.show', $change->id))->assertSee('action="'.$url.'"', false)->assertSee('Sil: faktura.pdf');
        $this->post($url, ['reason' => ' '])->assertSessionHasErrorsIn($bag, 'reason');
        // The consent stands on this paper alone.
        $this->post($url, ['reason' => 'Səhv fayl'])->assertSessionHasErrorsIn($bag, ['reason' => 'Sifarişçinin cavabı yalnız bu sənədlə təsdiqlənir. Əvvəlcə düzgün sənədi əlavə edin, sonra bunu silin.']);
        $this->pressPaper($change)->assertSessionHas('success');
        $this->post($url, ['reason' => 'Təchizatçının fakturasıdır'])->assertSessionHasNoErrors()->assertRedirect(route('changes.show', $change->id).'#cavablar')->assertSessionHas('success', 'Fayl silindi.');
        $this->assertSame(['imzali.pdf'], $change->answers()->sole()->attachments()->pluck('original_name')->all());
        Storage::disk('local')->assertMissing($wrong->path);
        foreach (['customer', 'manager'] as $who) {
            $this->switchTo($who)->get(route('files.show', $wrong->id))->assertNotFound();
        }
        $this->assertStringContainsString('Dəyişiklik № 1: cavabın sənədi silindi: faktura.pdf. Səbəb: Təchizatçının fakturasıdır', LogEntry::latest('id')->value('text'));
        // Pressed once more, and the address of a file that is no paper of an answer.
        $this->post($url, ['reason' => 'Təchizatçının fakturasıdır'])->assertSessionHasNoErrors();
        $photo = Attachment::keep($this->picture('zal.jpg'), $change, $this->people['manager']);
        $this->post(route('changes.paper.drop', [$change->id, $change->attachments()->sole()->id]), ['reason' => 'Bu da'])->assertSessionHasNoErrors();
        $this->assertSame(1, $change->attachments()->count());
        // The right one stays, now and after the approval.
        $right = $change->answers()->sole()->attachments()->sole();
        $this->pressApprove($change)->assertSessionHas('success');
        $this->switchTo('manager')->post(route('changes.paper.drop', [$change->id, $right->id]), ['reason' => 'Bu da'])->assertSessionHasErrorsIn("sil{$right->id}", 'reason');
        $this->assertSame(1, $change->answers()->sole()->attachments()->count());
    }

    /** The manager writes down what the customer has said in a letter, and the director has given the request back meanwhile: the form has gone, and what was typed is said once more. */
    public function test_a_paper_that_comes_too_late_is_not_lost_in_silence(): void
    {
        $change = $this->changeForwarded($this->fortyMore());
        $this->mayAgree('customer');
        $this->changeSent($change);
        $page = $this->switchTo('manager')->get(route('changes.show', $change->id))->assertOk()->getContent();
        $this->changeEnded('back', $change->fresh(), 'Qiyməti bir də yoxlayın', 'director')->assertSessionHasNoErrors();
        $this->followingRedirects();
        $said = $this->said($this->pressPaper($change, ['answer' => 'no', 'name' => 'Rauf Əliyev, direktor', 'comment' => 'Qiymət bahadır'], page: $page));
        $this->assertStringContainsString('Yazdığınız cavab saxlanılmadı: razı deyil, Rauf Əliyev, direktor, 23.12.2026, “Qiymət bahadır”. Lazımdırsa, hesab bitəndən sonra onu sənədi ilə birlikdə yenidən yazın.', $said);
        $this->assertNull($change->answers()->sole()->answer);
    }

    public function test_after_a_refusal_on_paper_the_sheet_can_still_be_sent(): void
    {
        $change = $this->changeForwarded($this->fortyMore());
        $this->pressPaper($change, ['answer' => 'no', 'comment' => 'Bahadır'])->assertSessionHas('success');
        $page = $this->switchTo('director')->get(route('changes.show', $change->id))->assertOk();
        $page->assertSee('>Sifarişçiyə göndər</a>', false)->assertDontSee('Sifarişçiyə yenidən göndər');
        $this->assertStringContainsString('Sifarişçi razı deyil. Yenidən hesablayın və ya rədd edin.', $this->said($page));
        $this->pressSend($change->refresh())->assertSessionHas('success');
        $this->assertSame('asked', $change->refresh()->status);
    }

    /** Sent, and then answered by a message: it is written into the sheet that was sent, and nobody is reminded any more. */
    public function test_an_answer_on_paper_takes_the_place_of_one_in_the_cabinet(): void
    {
        $this->mayAgree('customer');
        $sheet = $this->changeSent($change = $this->changeForwarded($this->fortyMore()));
        $this->assertSame(['change_ask'], $this->unread('customer'));
        $this->pressPaper($change, ['answer' => 'no', 'comment' => 'Bir gün də azaldın'], [$this->picture('whatsapp.jpg')])->assertSessionHas('success');
        $sheet->refresh();
        $this->assertSame(['no', 'Aygün Quliyeva, direktor', 1, 'deciding', []], [$sheet->answer, $sheet->name, $change->answers()->count(), $change->refresh()->status, $this->unread('customer')]);
        $page = $this->openSheet($sheet);
        $this->assertStringContainsString('Cavab Razı deyiləm Aygün Quliyeva, direktor, 23.12.2026, kağız üzərində Bir gün də azaldın Cavabın sənədi 1', $this->said($page));
        // The representative had the page open: the answer is here already.
        $this->pressAnswer($sheet, 'yes')->assertSessionHasErrors(['project' => 'Artıq cavab verilib: Aygün Quliyeva, direktor, 23.12.2026, kağız üzərində. Səhvdirsə, şirkətə xəbər verin.']);
        // The customer opens the paper, under a name that says nothing.
        $this->switchTo('customer')->get(route('files.show', $sheet->attachments()->sole()->id))->assertOk()->assertHeader('Content-Disposition', 'inline; filename=foto-'.$sheet->attachments()->sole()->id.'.jpg');
    }

    /** The form is open while the director sends the same numbers to the cabinet: the paper is the answer to just that sheet, and nobody is asked any more. */
    public function test_a_paper_from_a_page_that_was_opened_before_the_sheet_went_out(): void
    {
        $this->mayAgree('customer');
        $change = $this->changeForwarded($this->fortyMore());
        $page = $this->switchTo('manager')->get(route('changes.show', $change->id))->getContent();
        $sheet = $this->changeSent($change);
        $this->pressPaper($change, page: $page)->assertSessionHas('success', 'Sifarişçinin cavabı yazıldı.');
        $this->assertSame([1, 'yes', 'deciding', []], [$change->answers()->count(), $sheet->refresh()->answer, $change->refresh()->status, $this->unread('customer')]);
    }

    /** Agreed to in the cabinet, and signed by hand weeks later: that paper changes nothing any more and belongs to both sides. */
    public function test_the_signed_sheet_may_come_after_the_approval(): void
    {
        $change = $this->changeApproved($this->changeForwarded($this->fortyMore()));
        $this->travelTo('2027-01-12 15:00');
        $page = $this->said($this->switchTo('manager')->get(route('changes.show', $change->id)));
        $this->assertStringContainsString('İmzalı vərəqi əlavə et Dəyişiklik artıq qüvvədədir.', $page);
        $this->assertStringNotContainsString('Sifarişçi nə deyib?', $page);
        // "No" to what is in force is not a thing that can be written down.
        $this->pressPaper($change, ['answer' => 'no', 'comment' => 'İstəmirəm'])->assertSessionHasErrors('project');
        $this->pressPaper($change)->assertSessionHas('success', 'İmzalı vərəq əlavə edildi.');
        $this->assertSame(['approved', 2, '201000.00'], [$change->refresh()->status, $change->answers()->count(), (string) $this->project->contract()->sole()->sum()]);
        $sheet = $change->answers()->whereNotNull('sent_at')->sole();
        $said = $this->said($this->openSheet($sheet));
        $this->assertStringContainsString('Bu dəyişiklik 23.12.2026 tarixindən qüvvədədir. Cavab Razıyam Customer, 23.12.2026 10:00 Razıyam Aygün Quliyeva, direktor, 12.01.2027, kağız üzərində Cavabın sənədi 1', $said);
        // In a closed project everything can only be read.
        $this->closeProject();
        $this->switchTo('manager')->get(route('changes.show', $change->id))->assertDontSee('id="kagiz"', false);
        $this->pressPaper($change, ['name' => 'Başqası'])->assertRedirect(route('projects.show', $this->project->id));
        $this->assertSame(2, $change->answers()->count());
    }

    /** A mistake stands at its field, the form stays open, and what was typed stays there. Only the file has to be chosen again. */
    public function test_a_mistake_in_the_answer_on_paper(): void
    {
        $change = $this->changeForwarded($this->fortyMore());
        $told = function (array $typed, ?array $files = null) use ($change): array {
            $answer = $this->pressPaper($change, $typed, $files);
            $this->assertStringEndsWith('#kagiz', $answer->headers->get('Location'));
            $page = $this->get($answer->headers->get('Location'))->assertOk()->getContent();
            preg_match('~<details class="more wideopen" id="kagiz"[^>]* open >(.*?)</details>~s', $page, $form);

            return [$this->said($form[1]), $form[1]];
        };
        [$said, $form] = $told(['answer' => 'no', 'name' => 'Rauf', 'dated_on' => '2026-12-24']);
        foreach (['Bu tarix hələ gəlməyib.', 'Sifarişçi niyə razı deyil? Yazın.', 'Fayl seçmişdinizsə, onu yenidən seçin.'] as $text) {
            $this->assertStringContainsString($text, $said);
        }
        $this->assertStringContainsString('value="Rauf"', $form);
        $this->assertStringContainsString('value="2026-12-24"', $form);
        $this->assertMatchesRegularExpression('/value="no" required checked/', $form);
        $this->assertStringContainsString('Sifarişçinin cavabı yazılan sənədi əlavə edin: imzalı vərəq, məktub və ya mesajın şəkli.', $told([], [])[0]);
        $this->assertStringContainsString('hesab.txt: yalnız PDF', $told([], [$this->upload('hesab.txt', 'salam')])[0]);
        foreach ([['name' => ''], ['answer' => null], ['dated_on' => '']] as $typed) {
            $told($typed);
        }
        $this->assertSame(0, $change->answers()->count());
        foreach (['estimator', 'foreman', 'finance', 'customer'] as $who) {
            $this->pressPaper($change, who: $who)->assertForbidden();
        }
        $this->assertSame(0, $change->answers()->count());
    }

    /** "No" was a slip of the pen. The manager goes back in the browser, says "yes" and presses once more: the form is the same, the answer is another one. */
    public function test_a_wrong_answer_on_paper_is_put_right_with_the_same_form(): void
    {
        $change = $this->changeForwarded($this->fortyMore());
        $key = $this->key();
        $this->pressPaper($change, ['form_key' => $key, 'answer' => 'no', 'comment' => 'Bahadır'])->assertSessionHas('success');
        $this->pressPaper($change, ['form_key' => $key])->assertSessionHas('success', 'Sifarişçinin cavabı yazıldı.');
        $this->assertSame(['no', 'yes'], $change->answers()->pluck('answer')->all());
        $this->pressApprove($change)->assertSessionHas('success');
        $this->assertSame('approved', $change->refresh()->status);
    }

    /** The manager has the form open for 40 m², and meanwhile it becomes 60 m². What was signed for 40 must not count for 60. */
    public function test_a_paper_is_about_the_numbers_that_were_signed(): void
    {
        $change = $this->changeCounted($this->fortyMore());
        $page = $this->switchTo('manager')->get(route('changes.show', $change->id))->getContent();
        $row = $change->lines()->sole();
        $this->changesBy('manager')->giveBack($change->refresh(), $this->people['manager'], 'Səhv');
        $this->changeCounted($this->changeRow($change->refresh(), $row->estimateLine, '60'));
        $said = $this->followingRedirects()->pressPaper($change, ['name' => 'Rauf'], page: $page)->assertOk()->getContent();
        $this->assertStringContainsString('Siz baxarkən rəqəmlər dəyişib. Sifarişçi indi burada yazılan rəqəmlərə cavab veribsə, düyməni yenidən basın.', $this->said($said));
        $this->assertStringContainsString('value="Rauf"', $said);
        $this->assertSame(0, $change->answers()->count());
        // Of another purchase price the paper says nothing, so it may change while the form is open.
        $page = $this->get(route('changes.show', $change->id))->getContent();
        $row->estimateLine->forceFill(['purchase_price' => '31'])->save();
        $this->pressPaper($change, ['name' => 'Rauf'], page: $page)->assertSessionHas('success');
        $this->assertSame(['1500.00', 'yes'], array_values($change->answers()->sole()->only(['amount', 'answer'])));
    }

    // ---- for printing

    /** The very sheet of the customer, with all rows and room for the names, and nothing of what is ours alone. */
    public function test_the_sheet_on_paper(): void
    {
        $change = $this->fortyMore();
        $print = fn (string $who = 'manager', array $more = []) => $this->said($this->switchTo($who)->get(route('changes.print', [$change->id, ...$more]))->assertOk()->getContent());
        $page = $print();
        foreach (['Müqavilə dəyişikliyi № 1', 'Layihə '.$this->project->title(), 'Sifarişçi Sifarişçi MMC', 'Müqavilə № ', '200 000,00 AZN 201 000,00 AZN +1 000,00 AZN', '30.06.2027 03.07.2027 +3 iş günü', 'B01-001 Kafel', 'Sifarişçinin cavabı ☐ Razıyam ☐ Razı deyiləm Şərh Ad, soyad, vəzifə İmza Tarix Podratçı Ad, soyad, vəzifə İmza Tarix', 'Hesab hələ bitməyib, rəqəmlər dəyişə bilər.'] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        $this->assertStringNotContainsString('720', $print('director'));
        // Counted, sent, agreed to: the paper always says how it stands.
        $this->mayAgree('customer');
        $sheet = $this->changeSent($this->changeForwarded($change));
        $page = $print();
        $this->assertStringNotContainsString('Hesab hələ bitməyib', $page);
        $this->assertStringContainsString('Göndərilib 23.12.2026 Cavab lazımdır 30.12.2026 tarixinə qədər', $page);
        $this->pressAnswer($sheet, 'yes')->assertSessionHas('success');
        $this->assertStringContainsString('Sifarişçinin cavabı Razıyam Customer, 23.12.2026 10:00 Sifarişçi bu dəyişikliyə razıdır. Ad, soyad, vəzifə İmza Tarix', $print());
        // The former sheet stays what it was, and nobody can sign it by mistake.
        $this->changesBy('director')->giveBack($change->refresh(), $this->people['director'], 'Səhv');
        $this->changeRow($change->refresh(), $change->lines()->sole()->estimateLine, '60');
        $old = $print(more: ['vereq' => $sheet->id]);
        $this->assertStringContainsString('Bu, köhnə vərəqdir: rəqəmlər sonra dəyişib.', $old);
        $this->assertStringContainsString('+40 m² 25,00 +1 000,00', $old);
        $this->assertStringNotContainsString('İmza', $old);
        $this->assertStringNotContainsString('201 000,00', $old);
        $this->assertStringContainsString('+60 m² 25,00 +1 500,00', $print());
        $this->switchTo('manager')->get(route('changes.print', [$change->id, 'vereq' => $sheet->id + 100]))->assertNotFound();
        $this->get(route('changes.print', [$change->id, 'vereq' => 'abc']))->assertNotFound();
        $this->changesBy('manager')->withdraw($change->refresh(), $this->people['manager'], 'Pul yoxdur');
        $page = $print();
        $this->assertStringContainsString('Geri götürülüb: bu dəyişiklik qüvvədə deyil.', $page);
        $this->assertStringNotContainsString('Pul yoxdur', $page);
        $this->assertStringNotContainsString('İmza', $page);
        foreach (['foreman', 'buyer', 'storekeeper', 'customer'] as $who) {
            $this->switchTo($who)->get(route('changes.print', $change->id))->assertForbidden();
        }
        $this->assertStringContainsString('Kafel', $print('finance'));
    }

    /** Two requests in force one after the other: each sheet shows the contract as it was on its own day, whatever came later. */
    public function test_a_sheet_in_force_keeps_the_numbers_of_its_day(): void
    {
        $this->mayAgree('customer');
        $line = $this->line('1', '500', more: ['sale_price' => '25']);
        $this->signed();
        $first = $this->changeSent($this->changeForwarded($this->changeDays($this->changeRow($this->changeAsked(), $line, '40'), 3)));
        $second = $this->changeSent($this->changeForwarded($this->changeDays($this->changeRow($this->changeAsked(['what' => 'Daha 30 m²']), $line, '30'), 2)));
        $this->changeAnswered($first);
        $this->changeAnswered($second);
        // The later one comes into force first, and the customer is not asked a second time.
        foreach ([$second, $first] as $sheet) {
            $this->travel(1)->days();
            $this->pressApprove($sheet->change->refresh())->assertSessionHas('success');
        }
        $contract = $this->project->contract()->sole();
        $this->assertSame(['201750.00', '06.07.2027', '570.0000'], [(string) $contract->sum(), $contract->endsOn()->format('d.m.Y'), $line->refresh()->quantity]);
        $this->assertStringContainsString('Məbləğ ƏDV-siz 200 000,00 AZN 200 750,00 AZN +750,00 AZN Son gün 30.06.2027 02.07.2027 +2 iş günü', $this->said($this->openSheet($second)));
        $this->assertStringContainsString('Məbləğ ƏDV-siz 200 750,00 AZN 201 750,00 AZN +1 000,00 AZN Son gün 02.07.2027 06.07.2027 +3 iş günü', $this->said($this->openSheet($first)));
        $this->assertStringContainsString('200 750,00 AZN 201 750,00 AZN', $this->said($this->switchTo('manager')->get(route('changes.print', $first->change_id))));
    }

    /** @return list<string> the numbers of the requests in the order in which they stand there */
    private function numbers(string $text): array
    {
        preg_match_all('/№ (\d+)\./u', $text, $found);

        return $found[1];
    }
}
