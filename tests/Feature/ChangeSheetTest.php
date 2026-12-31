<?php

namespace Tests\Feature;

use App\Models\Change;
use App\Models\ChangeAnswer;
use App\Models\Contract;
use App\Models\LogEntry;
use App\Models\User;
use App\Support\Change\Changes;
use App\Support\Change\ChangeSums;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** Step 21: the customer has agreed to what stood on the sheet before them, the words too, and the director sends and approves what stands before their own eyes. Which of the sheets is in force is known afterwards as well. */
class ChangeSheetTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->mayAgree('customer');
    }

    /** 8 000 m² at 25, and 40 more are asked for. */
    private function fortyMore(array $more = []): Change
    {
        $line = $this->line('1', '8000', more: ['sale_price' => '25']);
        $this->signed();

        return $this->changeRow($this->changeAsked($more), $line, '40');
    }

    /** What the page has put into its hidden boxes. */
    private function hidden(string $page, string $url): array
    {
        preg_match_all('/<input type="hidden" name="(\w+)" value="([^"]*)"/', Str::before(Str::after($page, "action=\"{$url}\""), '</form>'), $found);

        return array_combine($found[1], $found[2]);
    }

    /** The director has the page open where it is sent, somebody does something else meanwhile, and then the director presses. */
    private function sentAfter(Change $change, callable $meanwhile): TestResponse
    {
        $url = route('changes.send', $change->id);
        $seen = $this->hidden($this->switchTo('director')->get($url)->assertOk()->getContent(), $url);
        $meanwhile();

        return $this->switchTo('director')->from($url)->post($url, [...$seen, 'answer_by' => '2026-12-30']);
    }

    private function rewrite(Change $change, string $what): void
    {
        $url = route('changes.edit', $change->id);
        $this->switchTo('manager')->put($url, ['what' => $what, 'asked_by' => $change->asked_by, 'site_id' => $change->site_id, 'version' => $this->versionOf($url)])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    private function openSheet(ChangeAnswer $sheet, User|string $who = 'customer'): string
    {
        return $this->said($this->switchTo($who)->get(route('cabinet.change', [$sheet->change->project_id, $sheet->id]))->assertOk());
    }

    private function back(Change $change, string $reason = 'Bir də baxın'): Change
    {
        $this->changeEnded('back', $change, $reason)->assertSessionHasNoErrors()->assertSessionHas('success');

        return $change->refresh();
    }

    // ---- what the director has read

    public function test_the_customer_gets_no_words_that_the_director_has_not_read(): void
    {
        $change = $this->changeCounted($this->changeDays($this->fortyMore(), 3));
        $refused = ['project' => Changes::MOVED];
        $this->sentAfter($change, fn () => $this->rewrite($change, 'Smetada səhv etmişik: 40 m² unudulub'))->assertSessionHasErrors($refused);
        $this->sentAfter($change, fn () => $this->changeDays($change, 3, reason: 'Kranımız xarab olub'))->assertSessionHasErrors($refused);
        $sum = fn (string $why) => $this->changesBy('manager')->setAmount($change, $this->people['manager'], '990', $why, fn () => null);
        $sum('Yuvarlaqlaşdırılıb');
        $this->sentAfter($change->refresh(), fn () => $sum('Ustaların səhvinə görə güzəşt'))->assertSessionHasErrors($refused);
        $this->assertSame(0, $change->answers()->count());
        // Now they stand there before their eyes.
        $this->sentAfter($change, fn () => null)->assertSessionHas('success');
        $sheet = $change->answers()->sole();
        $this->assertSame(['Smetada səhv etmişik: 40 m² unudulub', 'Ustaların səhvinə görə güzəşt', 'Kranımız xarab olub'], [$sheet->what, $sheet->amount_reason, $sheet->days_reason]);
    }

    public function test_words_that_the_director_has_not_read_do_not_come_into_force(): void
    {
        $this->line('1', '8000', more: ['sale_price' => '25']);
        $this->signed();
        $change = $this->changeAsked(['what' => 'Lent pulsuz çəkilsin']);
        $this->changeNew($change, 'Lent', '5', '0');
        $this->changeForwarded($change);
        $url = route('changes.approve', $change->id);
        $seen = $this->hidden($this->switchTo('director')->get(route('changes.show', $change->id))->getContent(), $url);
        $this->rewrite($change, 'Lent pulsuz çəkilsin, zəmanət 10 il olsun');
        $this->switchTo('director')->post($url, $seen)->assertSessionHasErrors(['project' => Changes::MOVED]);
        $this->assertSame('deciding', $change->refresh()->status);
    }

    // ---- what the customer has agreed to

    /** Without a row only the words say what the money is for. */
    public function test_the_same_sum_or_the_same_days_for_another_thing_are_asked_anew(): void
    {
        $this->line('1', '8000', more: ['sale_price' => '25']);
        $this->signed();
        $agreed = function (string $what, ?string $sum, ?int $days, string $why): Change {
            $change = $this->changeAsked(['what' => $what]);
            $sum === null ? $this->changeDays($change, $days, reason: $why) : $this->changesBy('estimator')->setAmount($change, $this->people['estimator'], $sum, $why, fn () => null);

            return $this->changeAgreed($change->refresh());
        };
        $holds = fn (Change $change) => (new ChangeSums($this->changeForwarded($change)->fresh()))->isAgreed();

        $lights = $this->back($agreed('Həyətə işıqlandırma qoyulur', '5000', null, 'Razılaşma'));
        $this->rewrite($lights, 'Nasosxana təmir olunur');
        $this->assertFalse($holds($lights->refresh()), 'They have agreed to lights, not to a pump house.');
        $late = $this->back($agreed('Sahə gec verilib', null, 10, 'Sifarişçi sahəni 10 gün gec verib'));
        $this->changeDays($late, 10, reason: 'Kranın təmiri');
        $this->assertFalse($holds($late->refresh()), 'They have agreed to their own delay, not to that of a crane.');
        // Another way to write the same is not another thing.
        $same = $this->back($agreed('Darvaza dəyişir', '700', null, 'Yeni darvaza'));
        $this->rewrite($same, ' darvaza  DƏYİŞİR ');
        $this->assertTrue($holds($same->refresh()));
    }

    /** A sheet names no section, so they would be asked about the very same thing. */
    public function test_a_corrected_section_does_not_ask_the_customer_once_more(): void
    {
        $this->line('1', '8000', more: ['sale_price' => '25']);
        $this->signed();
        $change = $this->changeAsked();
        $row = $this->changeNew($change, 'Kafel', '40', '25');
        $change = $this->changeAgreed($change->refresh());
        $this->assertStringNotContainsString('Dam işləri', $this->openSheet($change->answers()->sole()));
        $put = fn (array $said) => $this->changesBy('estimator')->put($this->back($change->refresh()), $this->people['estimator'], $row->refresh(), $said, fn () => null);
        $put(['section' => 'Döşəmə işləri']);
        $this->assertTrue((new ChangeSums($this->changeForwarded($change->refresh())->fresh()))->isAgreed());
        $put(['spec' => '60x60']);
        $this->assertFalse((new ChangeSums($this->changeForwarded($change->refresh())->fresh()))->isAgreed());
    }

    /** 100 m² less than was signed for the money of before: only the customer can say that this is right. */
    public function test_less_work_for_the_same_money_needs_the_customer(): void
    {
        $line = $this->line('1', '8000', more: ['sale_price' => '25']);
        $this->signed();
        $sum = fn (Change $change) => $this->changesBy('estimator')->setAmount($change, $this->people['estimator'], '0', 'Material bahalaşıb', fn () => null);
        $sum($change = $this->changeRow($this->changeAsked(), $line, '-100'));
        $this->changeForwarded($change->refresh());
        $this->switchTo('director')->get(route('changes.show', $change->id))->assertSee('Qərar sizindir. Məbləğ dəyişmir, amma iş azalır, ona görə əvvəlcə sifarişçi razı olmalıdır.')->assertDontSee('>Təsdiqlə<', false);
        $this->assertSame(['project' => Changes::UNANSWERED], $this->refusal(fn () => app(Changes::class)->approve($change, $this->people['director'], fn () => null)));
        $this->changeAnswered($this->changeSent($change->refresh()));
        $this->pressApprove($change)->assertSessionHas('success');
        $this->assertSame(['7900.0000', '200000.00'], [$line->refresh()->quantity, (string) $this->project->fresh()->contract->sum()]);
        // More of it for nothing is the company's own affair.
        $sum($gift = $this->changeRow($this->changeAsked(), $line, '100'));
        $this->changeForwarded($gift->refresh());
        $this->assertFalse((new ChangeSums($gift->fresh()))->needsConsent());
        $this->pressApprove($gift)->assertSessionHas('success');
        // What nobody knows the price of is not worth nothing.
        $unknown = $this->line('2', '100', more: ['sale_price' => null, 'name' => 'Boya']);
        $needs = fn (Change $change) => $sum($change) && (new ChangeSums($change->fresh()))->needsConsent();
        $this->assertSame([true, true, false], [$needs($this->changeRow($this->changeAsked(), $unknown, isOut: true)), $needs($this->changeRow($this->changeAsked(), $unknown, '-5')), $needs($this->changeRow($this->changeAsked(), $unknown, '5'))]);
    }

    /** 1 000 with VAT in it and 1 000 without are not the same money. What was agreed to stays on the sheet as it was read, and the customer is asked anew. */
    public function test_the_same_number_with_another_vat_is_another_sum(): void
    {
        [$line, $other] = [$this->line('1', '8000', more: ['sale_price' => '25']), $this->line('2', '10')];
        $contract = $this->signed(['vat' => 'ƏDV ilə']);
        $change = $this->changeAgreed($this->changeRow($this->changeAsked(), $line, '40'));
        // Of this one only the days change, and they have nothing to do with VAT.
        $days = $this->changeAgreed($this->changeDays($this->changeAsked(), 3));
        $sheet = $change->answers()->sole();
        $isAgreed = fn (Change $change) => (new ChangeSums($change->fresh()))->isAgreed();
        $this->assertSame([true, true], [$isAgreed($change), $isAgreed($days)]);
        Contract::whereKey($this->project->contract()->value('id'))->update(['vat' => 'ƏDV-siz']);
        $this->assertSame([false, true], [$isAgreed($change), $isAgreed($days)]);
        // The customer does not read that they have agreed to it either.
        $agreed = 'Razılıq verilib. İndi qərarı şirkət verir';
        $this->assertStringNotContainsString($agreed, $this->openSheet($sheet));
        $this->assertStringContainsString($agreed, $this->openSheet($days->answers()->sole()));
        $list = $this->said($this->switchTo('customer')->get(route('cabinet.show', $this->project->id))->assertOk());
        $this->assertSame([1, 1], [substr_count($list, 'Yenidən hesablanır'), substr_count($list, 'Razılıq verilib')]);
        $this->assertStringContainsString('Məbləğ ƏDV ilə +1 000,00 AZN', $this->openSheet($sheet));
        $this->assertSame(['project' => Changes::UNANSWERED], $this->refusal(fn () => app(Changes::class)->approve($change, $this->people['director'], fn () => null)));
        $new = $this->changeSent($change->refresh());
        $this->assertSame(['ƏDV-siz', '1000.00'], [$new->vat, $new->amount]);
        $this->changeAnswered($new);
        $this->pressApprove($change)->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    // ---- which sheet is in force

    /** Agreed to 40 m², then to 60, and then 40 are enough after all: the first consent holds again, and it is that one which comes into force. */
    public function test_the_sheet_that_was_meant_is_in_force_and_not_the_last_one(): void
    {
        $change = $this->changeAgreed($this->fortyMore());
        $line = $change->lines()->sole()->estimateLine;
        $this->travelTo('2026-12-24 10:00');
        $this->changeAgreed($this->changeRow($this->back($change), $line, '60'));
        $this->travelTo('2026-12-25 10:00');
        $change = $this->changeForwarded($this->changeRow($this->back($change->refresh()), $line, '40'));
        $this->pressApprove($change)->assertSessionHas('success');
        [$forty, $sixty] = $change->refresh()->answers()->get()->all();
        $this->assertSame([[true, false], '201000.00', $forty->id], [[$forty->in_force, $sixty->in_force], (string) $change->project->contract->sum(), (new ChangeSums($change->fresh()))->answer()->id]);

        $print = $this->said($this->switchTo('manager')->get(route('changes.print', $change->id))->assertOk()->getContent());
        $this->assertStringContainsString('+40 m²', $print);
        $this->assertStringNotContainsString('+60 m²', $print);
        $inForce = 'Bu dəyişiklik 25.12.2026 tarixindən qüvvədədir';
        $this->assertStringContainsString($inForce, $this->openSheet($forty));
        $this->assertStringNotContainsString($inForce, $this->openSheet($sixty));
        // The signed paper comes a week later: it is that of the 40.
        $this->changeOnPaper($change);
        $paper = $change->answers()->reorder()->latest('id')->first();
        $this->assertSame(['1000.00', '40.0000', true], [$paper->amount, $paper->lines[0]['quantity'], $paper->in_force]);
    }

    /** The same money and the same days for other rows. */
    public function test_a_sheet_with_other_rows_is_not_said_to_be_in_force(): void
    {
        $change = $this->changeAgreed($this->fortyMore());
        $line = $change->lines()->sole()->estimateLine;
        $this->changeRow($this->back($change), $line, '20');
        $new = $this->changeNew($change, 'Kafel', '20', '25');
        $this->changeAgreed($change->refresh());
        $this->back($change->refresh());
        app(Changes::class)->drop($change, $this->people['manager'], $new);
        $this->pressApprove($this->changeForwarded($this->changeRow($change->refresh(), $line, '40')))->assertSessionHas('success');
        $sheets = $change->refresh()->answers()->get();
        $this->assertSame([true, false], $sheets->pluck('in_force')->all());
        $this->assertStringNotContainsString('tarixindən qüvvədədir', $this->openSheet($sheets[1]));
    }

    /** Where nobody else counts, the manager sends on what the customer has signed already. */
    public function test_who_has_agreed_on_paper_does_not_read_that_it_is_counted_again(): void
    {
        $this->people['estimator']->setRoles([Role::Storekeeper->value]);
        $line = $this->line('1', '8000', more: ['sale_price' => '25']);
        $this->signed();
        $change = $this->changeForwarded($this->changeRow($this->changeAsked(), $line, '40', who: 'manager'));
        $sheet = $this->changeSent($change);
        $this->back($change->refresh());
        $this->travelTo('2026-12-24 11:00');
        $this->changeOnPaper($change->refresh());
        $this->travelTo('2026-12-24 12:00');
        $this->assertTrue((new ChangeSums($this->changeForwarded($change->refresh())->fresh()))->isAgreed());
        $this->assertStringContainsString('Razılıq verilib. İndi qərarı şirkət verir, nəticə burada görünəcək.', $page = $this->openSheet($sheet));
        $this->assertStringNotContainsString('Yenidən hesablanır', $page);
    }

    /** The estimator says that it is ready, and the manager still puts a number right before it goes to the director. The customer reads how the numbers stand that the director has. */
    public function test_the_customer_reads_about_the_numbers_that_the_director_has(): void
    {
        $this->changeAnswered($sheet = $this->changeSent($change = $this->changeForwarded($this->fortyMore())));
        $line = $change->lines()->sole()->estimateLine;
        $agreed = 'Razılıq verilib. İndi qərarı şirkət verir, nəticə burada görünəcək.';
        foreach ([['40', '60'], ['60', '40']] as [$ready, $sent]) {
            $this->travel(1)->hours();
            $this->changeCounted($this->changeRow($this->back($change), $line, $ready));
            $this->travel(1)->hours();
            $this->changeForwarded($this->changeRow($change->refresh(), $line, $sent, who: 'manager'));
            $isAgreed = (new ChangeSums($change->fresh()))->isAgreed();
            $this->assertSame([$sent === '40', $isAgreed], [$isAgreed, str_contains($this->openSheet($sheet), $agreed)], $sent);
        }
    }

    /** The scan was another one, and somebody sees it only when the request says 60 already: nobody can put the right paper beside an answer about 40 any more. The scan goes, and what it was to prove goes with it. */
    public function test_an_answer_whose_only_paper_was_a_wrong_one_counts_no_more(): void
    {
        $change = $this->changeForwarded($this->fortyMore());
        $line = $change->lines()->sole()->estimateLine;
        foreach (['written down from paper' => false, 'signed on the sheet that was sent' => true] as $how => $isSent) {
            $sheet = $isSent ? $this->changeSent($change->refresh()) : null;
            $this->changeOnPaper($change->refresh());
            $sheet ??= $change->answers()->sole();
            $this->assertTrue((new ChangeSums($change->fresh()))->isAgreed(), $how);
            $url = route('changes.paper.drop', [$change->id, $sheet->attachments()->sole()->id]);
            $drop = fn () => $this->switchTo('manager')->post($url, ['reason' => 'Başqa layihənin sənədidir']);
            $drop()->assertSessionHasErrors(['reason'], errorBag: 'sil'.basename(dirname($url)));
            $this->changeRow($this->back($change), $line, '60');
            $this->switchTo('manager')->get(route('changes.show', $change->id))->assertSee('Başqa sənədi yoxdursa, bu cavab da sayılmayacaq.');
            $drop()->assertSessionHasNoErrors()->assertSessionHas('success');
            $this->assertStringEndsWith('Səbəb: Başqa layihənin sənədidir. Bu cavab artıq sayılmır', LogEntry::latest('id')->value('text'));
            $this->assertSame($isSent ? [null, null, null] : null, $sheet->fresh()?->only(['answer', 'name', 'answered_at']) === null ? null : array_values($sheet->fresh()->only(['answer', 'name', 'answered_at'])), $how);
            // Back at 40 the customer has to be asked.
            $this->changeForwarded($this->changeRow($change->refresh(), $line, '40'));
            $this->assertFalse((new ChangeSums($change->fresh()))->isAgreed(), $how);
            $this->assertSame(['project' => Changes::UNANSWERED], $this->refusal(fn () => app(Changes::class)->approve($change, $this->people['director'], fn () => null)), $how);
            $this->switchTo('manager')->get(route('changes.show', $change->id))->assertOk()->assertDontSee('kağız üzərində');
        }
    }

    // ---- an answer that comes while somebody ends the request

    public function test_nobody_ends_a_request_behind_an_answer(): void
    {
        $why = 'Siz yazarkən sorğunun vəziyyəti dəyişib və ya sifarişçi cavab verib. Yuxarıda indiki vəziyyətə baxın, lazımdırsa, yenidən basın.';
        $sheet = $this->changeSent($change = $this->changeForwarded($this->fortyMore()));
        $ends = function (string $action, string $who, string $bag, callable $meanwhile) use ($change, $why): void {
            $url = route("changes.{$action}", $change->id);
            $seen = $this->hidden($this->switchTo($who)->get($page = route('changes.show', $change->id))->assertOk()->getContent(), $url);
            $meanwhile();
            // It is said at the reason, and what was typed is still there.
            $form = Str::between($this->switchTo($who)->from($page)->followingRedirects()->post($url, [...$seen, 'reason' => 'Sifarişçi cavab vermir'])->assertOk()->getContent(), "id=\"{$bag}\"", '</form>');
            $this->assertSame([true, true, 'deciding'], [str_contains($form, $why), str_contains($form, 'value="Sifarişçi cavab vermir"'), $change->refresh()->status], $action);
        };
        $ends('withdraw', 'manager', 'gerigotur', fn () => $this->changeAnswered($sheet));
        $ends('refuse', 'director', 'redd', fn () => $this->changeOnPaper($change->refresh(), 'no', ['comment' => 'Bahadır']));
        $ends('back', 'manager', 'geri', fn () => $this->changeOnPaper($change->refresh()));
        // With the answer before their eyes they may.
        $this->changeEnded('back', $change, 'Yenidən baxılmalıdır')->assertSessionHas('success');
        $this->assertSame('counting', $change->refresh()->status);
    }

    // ---- what the customer may open

    /** Hidden first and deleted then, it would be gone all the same. */
    public function test_a_plan_that_the_customer_has_agreed_with_is_not_deleted(): void
    {
        $change = $this->fortyMore(['files' => [$this->upload('plan.pdf', "%PDF-1.4\n%%EOF"), $this->upload('daxili.pdf', "%PDF-1.4\n% ikinci\n%%EOF")]]);
        [$plan, $own] = $change->attachments()->orderBy('id')->get()->all();
        $this->back($this->changeAnswered($this->changeSent($this->changeForwarded($change), [$plan->id])));
        $this->assertSame([$plan->id], $change->answers()->sole()->files);
        $drop = fn ($file) => route('changes.file.drop', [$change->id, $file->id]);
        $this->switchTo('manager')->post(route('changes.file.hide', [$change->id, $plan->id]))->assertSessionHas('success');
        $page = $this->get(route('changes.show', $change->id))->assertOk()->getContent();
        $this->assertSame([false, true], [str_contains($page, $drop($plan)), str_contains($page, $drop($own))]);
        $this->delete($drop($plan))->assertSessionHasErrorsIn('fayllar', ['files' => 'Bu faylı sifarişçi görüb, ona görə silmək olmaz.']);
        $this->delete($drop($own))->assertSessionHasNoErrors();
        $this->assertSame([$plan->id], $change->attachments()->pluck('id')->all());
    }

    /** Whoever only buys, keeps the store or builds reads no price of the sale, whatever else they are. */
    public function test_a_working_role_beside_the_one_of_the_customer_opens_no_price(): void
    {
        $sheet = $this->changeSent($this->changeForwarded($this->fortyMore()));
        $addresses = [route('cabinet.show', $this->project->id), route('cabinet')];
        foreach ([Role::Foreman, Role::Buyer, Role::Storekeeper] as $role) {
            $both = $this->person("both {$role->value}", [Role::Customer, $role]);
            $this->project->members()->attach($both->id, ['may_agree' => true]);
            $this->switchTo($both)->get(route('cabinet.change', [$this->project->id, $sheet->id]))->assertNotFound();
            $this->post(route('cabinet.change', [$this->project->id, $sheet->id]), ['answer' => 'yes'])->assertNotFound();
            foreach ($addresses as $address) {
                $this->assertDoesNotMatchRegularExpression('/1 000,00|201 000,00|25,00|dəyişikli/iu', $this->said($this->get($address)->assertOk()), "{$role->value} {$address}");
            }
        }
        $this->assertStringContainsString('201 000,00', $this->openSheet($sheet, 'manager'));
        $this->assertStringContainsString('+1 000,00', $this->said($this->switchTo('customer')->get($addresses[0])));
    }

    /** 40 m² of the one and 40 less of the other for the same price: the company has decided that for itself, and the percent moves. */
    public function test_the_cabinet_names_no_request_that_was_not_sent(): void
    {
        [$roof, $tiles] = [$this->line('1', '4000', more: ['sale_price' => '25']), $this->line('2', '4000', more: ['sale_price' => '25', 'name' => 'Kafel'])];
        $this->signed();
        $this->approve($this->reported([[$roof, '400']]))->assertSessionHasNoErrors();
        $change = $this->changeForwarded($this->changeRow($this->changeRow($this->changeAsked(), $roof, '40'), $tiles, '-40'));
        $this->pressApprove($change)->assertSessionHas('success');
        $since = fn (string $who, string $route) => preg_match('/(?:Müqavilə|Smeta) dəyişib: \S+ № \d+/u', $this->said($this->switchTo($who)->get(route($route, $this->project->id))->assertOk()), $found) ? $found[0] : null;
        $this->assertSame([null, 'Smeta dəyişib: dəyişiklik № 1'], [$since('customer', 'cabinet.show'), $since('manager', 'projects.show')]);
        // One that they have agreed to is named, also when another one has come after it.
        $this->changeInForce($roof, '10');
        $this->pressApprove($this->changeForwarded($this->changeRow($this->changeRow($this->changeAsked(), $roof, '5'), $tiles, '-5')))->assertSessionHas('success');
        $this->assertSame(['Müqavilə dəyişib: dəyişiklik № 2', 'Smeta dəyişib: dəyişiklik № 3'], [$since('customer', 'cabinet.show'), $since('manager', 'projects.show')]);
    }
}
