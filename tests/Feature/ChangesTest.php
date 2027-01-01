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
use App\Support\Change\Changes;
use App\Support\Change\ChangeTurn;
use App\Support\Notices;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** Step 21: a request to change the contract, from the form on the site to whose turn it is, and back. What it changes is tested in ChangeRowsTest, ChangeDaysTest and ChangeApprovalTest. */
class ChangesTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    private const ROLES = ['director', 'admin', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance', 'customer'];

    private const SEES = ['director', 'manager', 'estimator', 'foreman', 'finance'];

    private const ASKS = ['director', 'manager', 'estimator', 'foreman'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->line('1', '100');
    }

    /** @return list<string> who has something new to read, by the name to sign in with */
    private function told(string $type, Change $change): array
    {
        return User::whereIn('id', Notice::where('type', $type)->where('subject', "change:{$change->id}")->whereNull('read_at')->pluck('notifiable_id'))->pluck('username')->sort()->values()->all();
    }

    private function pageOf(Change $change, User|string $who): string
    {
        return $this->said($this->switchTo($who)->get(route('changes.show', $change->id))->assertOk());
    }

    /** As far as the customer, without the pages in between. */
    private function moveTo(Change $change, string $status): Change
    {
        $change->forceFill(['status' => $status, 'counted_at' => now()])->save();

        return $change;
    }

    // ---- the form

    public function test_the_foreman_writes_it_on_one_page_and_those_who_count_are_told(): void
    {
        $this->signed();
        $form = $this->said($this->switchTo('foreman')->get($url = route('changes.create', $this->project->id))->assertOk());
        foreach (['Nə dəyişir və niyə?', 'Kim istəyib?', 'İş artıq görülübsə, nə qədər?', 'Foto və ya sənəd', 'Göndər'] as $text) {
            $this->assertStringContainsString($text, $form);
        }
        // With one building nobody is asked which, and sums and days are not asked for here at all.
        $this->assertStringNotContainsString('Harada?', $form);
        $this->assertDoesNotMatchRegularExpression('/name="(amount|days|price)/', $this->get($url)->getContent());

        $typed = $this->changeForm(['done_quantity' => '12,5', 'done_unit' => 'm²', 'files' => [$this->picture('zal.jpg'), $this->upload('mektub.pdf', self::PDF)]]);
        $this->post($url, $typed)->assertSessionHasNoErrors()->assertRedirect(route('changes.show', ($change = Change::sole())->id));
        $this->assertSame([1, 'counting', '12.5000', 'm²', 'B01', 'foreman'], [$change->number, $change->status, $change->done_quantity, $change->done_unit, $change->site->code, $change->user->username]);
        $this->assertSame(['mektub.pdf', 'zal.jpg'], $change->attachments()->pluck('original_name')->sort()->values()->all());
        $this->assertStringStartsWith("attachments/{$this->project->code}/change/2026-12/", $change->attachments()->first()->path);
        $this->assertSame(['estimator', 'manager'], $this->told('change', $change));
        $this->assertSame('Dəyişiklik № 1: Sifarişçi ikinci mərtəbədə daha 40 m² istəyir', Notice::where('type', 'change')->first()->data['text']);
        $this->assertStringContainsString('Dəyişiklik № 1 yazıldı: Sifarişçi ikinci', LogEntry::latest('id')->first()->text);

        // The button was pressed twice: one request, one set of files.
        $this->post($url, $typed)->assertSessionHas('warning', 'Bu sorğu artıq göndərilib, təkrar yazılmadı.');
        $this->assertSame([1, 2], [Change::count(), Attachment::count()]);

        $page = $this->pageOf($change, 'estimator');
        foreach (['Dəyişiklik № 1', 'Hesablanır', 'Sifarişçi, telefonla', 'B01 Bina B01', 'Artıq görülüb 12,5 m²', 'mektub.pdf', 'Növbə sizdədir'] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        // Whoever has opened it has read of it.
        $this->assertSame(['manager'], $this->told('change', $change));
        $this->assertSame(2, $this->changeAsked()->number);
    }

    public function test_the_form_says_what_is_missing_and_keeps_what_was_typed(): void
    {
        $this->signed();
        $this->line('2', '10', 'B02');
        $url = route('changes.create', $this->project->id);
        $send = fn (array $typed) => $this->switchTo('foreman')->from($url)->post($url, [...$this->changeForm(), ...$typed]);
        $send(['what' => '', 'asked_by' => ''])->assertSessionHasErrors(['what' => 'Nə dəyişir? Bir neçə sözlə yazın.', 'asked_by' => 'Bunu kim istəyib? Seçin.']);
        $send(['done_quantity' => '5'])->assertSessionHasErrors(['done_unit' => 'Nə ilə ölçülür? Məsələn: m², m³, ədəd.', 'files' => 'Görülən işin fotosunu və ya ölçü sənədini əlavə edin.']);
        $send(['done_quantity' => 'beş', 'done_unit' => 'm²', 'files' => [$this->picture()]])->assertSessionHasErrors('done_quantity');
        $send(['files' => [$this->upload('qiymet.doc', 'word')]])->assertSessionHasErrors('files.0');
        $send(['site_id' => $this->makeProject('Başqa')->sites()->sole()->id])->assertSessionHasErrors('site_id');
        $this->assertSame(0, Change::count());
        $page = $this->followingRedirects()->switchTo('foreman')->from($url)->post($url, $this->changeForm(['what' => 'İkinci qapı', 'asked_by' => 'site', 'done_quantity' => '5', 'done_unit' => 'ədəd']));
        $page->assertSee('İkinci qapı')->assertSee('Görülən işin fotosunu və ya ölçü sənədini əlavə edin.')->assertSee('Fayl seçmişdinizsə, onu yenidən seçin.')->assertSee('Harada?');
        $this->assertMatchesRegularExpression('/value="site"\s+selected/', $page->getContent());

        // It is about one building or about the whole project.
        $second = $this->project->sites()->firstWhere('code', 'B02');
        $this->assertSame([$second->id, null], [$this->changeAsked(['site_id' => $second->id])->site_id, $this->changeAsked(['site_id' => ''])->site_id]);
        $this->assertStringContainsString('Harada Bütün layihə', $this->pageOf(Change::latest('id')->first(), 'foreman'));
        // What was done without a quantity has no unit either.
        $this->assertNull($this->changeAsked(['done_unit' => 'm²'])->done_unit);
    }

    public function test_without_a_contract_nothing_can_be_changed(): void
    {
        $create = route('changes.create', $this->project->id);
        $this->switchTo('foreman')->get($create)->assertRedirect(route('changes', $this->project->id));
        $this->post($create, $this->changeForm())->assertRedirect(route('changes', $this->project->id));
        $this->assertSame(0, Change::count());
        $list = fn (string $who) => $this->switchTo($who)->get(route('changes', $this->project->id))->assertOk()->assertSee('müqaviləsi hələ yazılmayıb')->assertDontSee('Yeni dəyişiklik');
        $list('foreman')->assertDontSee(route('contracts.create', $this->project->id));
        $list('manager')->assertSee(route('contracts.create', $this->project->id));
        foreach (['manager', 'foreman', 'director'] as $who) {
            $this->switchTo($who)->get(route('projects.show', $this->project->id))->assertOk()->assertDontSee(route('changes', $this->project->id));
        }
        // Nor by whoever comes past the pages.
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Əvvəlcə müqaviləni yazın.');
        app(Changes::class)->open($this->project, $this->people['foreman'], $this->changeForm());
    }

    public function test_the_same_thing_is_not_asked_for_twice(): void
    {
        [$line, $other] = [$this->line('12', '10'), $this->line('13', '10')];
        $this->signed();
        $this->approve($this->reported([[$line, '12'], [$other, '12']]))->assertSessionHasNoErrors();
        [$source, $second] = ["line:{$line->id}", "line:{$other->id}"];
        $url = route('changes.create', [$this->project->id, 'menbe' => $source]);
        $this->switchTo('foreman')->get($url)->assertOk()->assertSee("value=\"{$source}\"", false);
        $first = $this->changeAsked(['source' => $source]);
        // Whoever comes the same way finds the request that is there.
        $this->switchTo('manager')->get($url)->assertRedirect(route('changes.show', $first->id))->assertSessionHas('warning', 'Bu barədə dəyişiklik sorğusu artıq açılıb.');
        // Somebody has opened the form before the other one was sent.
        $this->post(route('changes.create', $this->project->id), $this->changeForm(['source' => $source]))->assertRedirect(route('changes.show', $first->id));
        $this->assertStringContainsString('başqa əməkdaş artıq açıb', session('warning'));
        $this->assertSame(1, Change::count());
        $this->changeAsked(['source' => $second]);
        $this->assertSame([$source], Changes::known($this->project, [$source, 'line:999999', null])->keys()->all());
        // Once it is over, one can ask again.
        $this->changeEnded('withdraw', $first)->assertSessionHas('success');
        $this->assertSame(3, $this->changeAsked(['source' => $source])->number);
    }

    /** Three photos would go over the phone and be lost, only because a choice is missing. */
    public function test_the_browser_asks_who_wanted_it_before_anything_is_sent(): void
    {
        $this->signed();
        $page = $this->switchTo('foreman')->get(route('changes.create', $this->project->id))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<select id="asked_by" name="asked_by"[^>]* required="required"/', $page);
    }

    // ---- whose turn it is

    /** The manager may count, and the director need not wait for anybody. Both of them still read who is at work on it. */
    public function test_whoever_may_do_it_as_well_reads_who_has_the_turn(): void
    {
        $this->signed();
        $change = $this->changeAsked();
        $line = $this->line('2', '100');
        $reads = function (string ...$expected) use (&$change): void {
            foreach ($expected as $who => $text) {
                $this->assertSame($text, (new ChangeTurn(new ChangeCheck($change->fresh()), $this->people[$who]->unsetRelations()))->text(), $who);
                $this->assertStringContainsString($text, $this->pageOf($change, $who));
            }
        };
        $counts = 'Smeta mühəndisi hesablayır: Estimator.';
        $first = 'Müqavilənin məbləği və ya müddəti dəyişir, ona görə əvvəlcə sifarişçi razı olmalıdır.';
        $days = 'Yalnız müddət dəyişirsə, “Müddət və işlər” düyməsini basın.';
        $reads(estimator: 'Növbə sizdədir: müqavilədə nəyin dəyişdiyini yazın. Yalnız müddət dəyişirsə, heç nə yazmayın: onu layihə rəhbəri yazır.', manager: "{$counts} {$days} Siz də mövqe əlavə edə bilərsiniz.", director: "{$counts} Siz də mövqe əlavə edə bilərsiniz.", foreman: $counts, finance: $counts);
        $this->changeRow($change, $line, '40');
        $reads(estimator: 'Növbə sizdədir: hesabı yoxlayın, sonra “Hesab hazırdır” düyməsini basın.', manager: $counts, director: "{$counts} Gözləmədən qərar verə bilərsiniz. {$first}", foreman: $counts);
        $this->changeCounted($change);
        $checks = 'Layihə rəhbəri yoxlayır: Manager.';
        $reads(manager: 'Növbə sizdədir: hesabı yoxlayın və şirkət rəhbərinə göndərin.', estimator: $checks, director: "{$checks} Gözləmədən qərar verə bilərsiniz. {$first}", finance: $checks);
        $this->changeForwarded($change);
        $reads(director: "Qərar sizindir. {$first}", manager: 'Şirkət rəhbərinin qərarı gözlənilir.');
        // What the customer thinks of it is known to everybody, his words only to those who see the prices.
        $this->mayAgree('customer');
        $this->changeAnswered($this->changeSent($change->refresh()), 'no', 'Qiymət bahadır');
        $reads(director: 'Sifarişçi razı deyil. Yenidən hesablayın və ya rədd edin.', foreman: 'Sifarişçi razı deyil. Şirkət rəhbərinin qərarı gözlənilir.');
        $this->assertStringNotContainsString('bahadır', $this->pageOf($change, 'foreman'));
        $this->changeAnswered($this->changeSent($change->refresh()));
        $reads(manager: 'Sifarişçi razıdır. Şirkət rəhbərinin qərarı gözlənilir.', foreman: 'Sifarişçi razıdır. Şirkət rəhbərinin qərarı gözlənilir.');

        // Where nobody else counts, the manager does.
        $this->project->members()->detach($this->people['estimator']->id);
        $change = $this->changeAsked();
        $reads(manager: "Növbə sizdədir: müqavilədə nəyin dəyişdiyini yazın. {$days}", foreman: 'Layihə rəhbəri hesablayır: Manager.', director: 'Layihə rəhbəri hesablayır: Manager. Siz də mövqe əlavə edə bilərsiniz.');
        $change->forceFill(['source' => 'schedule'])->save();
        $reads(manager: 'Növbə sizdədir: müqavilənin müddəti neçə iş günü dəyişməlidir? Yazın.', director: 'Layihə rəhbəri müddəti yazır: Manager. Siz də yaza bilərsiniz.');
    }

    /** The director refuses it, and everybody else takes it back: nobody has to choose between two buttons that do the same. */
    public function test_there_is_one_button_that_ends_it(): void
    {
        $this->signed();
        $this->mayAgree('customer');
        $change = $this->changeRow($this->changeAsked(), $this->line('2', '100'), '40');
        $ends = function (string $who) use ($change): array {
            preg_match_all('~<summary[^>]*>(Rədd et|Geri götür)</summary>~', $this->switchTo($who)->get(route('changes.show', $change->id))->assertOk()->getContent(), $found);

            return $found[1];
        };
        // The foreman has written it.
        $this->assertSame([['Rədd et'], ['Geri götür'], [], ['Geri götür'], []], array_map($ends, self::SEES));
        // Whoever takes back their own request needs no warning of who will read why.
        $this->switchTo('manager')->get(route('changes.show', $change->id))->assertSee('Niyə lazım deyil? Səbəbi iş icraçısı da oxuyacaq: qiymət yazmayın.');
        $this->switchTo('foreman')->get(route('changes.show', $change->id))->assertSee('Niyə lazım deyil?')->assertDontSee('iş icraçısı da oxuyacaq');
        $this->changeSent($this->changeForwarded($change));
        // While the customer reads it, it can only be taken back from them.
        $this->assertSame([['Geri götür'], ['Geri götür'], [], [], []], array_map($ends, self::SEES));
    }

    public function test_the_page_says_whose_turn_it_is(): void
    {
        $this->signed();
        $change = $this->changeAsked();
        $this->assertSame(Role::Estimator, $change->turn());
        $this->assertStringContainsString('Növbə sizdədir: müqavilədə nəyin dəyişdiyini yazın.', $this->pageOf($change, 'estimator'));
        foreach (['foreman', 'finance'] as $who) {
            $this->assertStringContainsString('Smeta mühəndisi hesablayır: Estimator.', $this->pageOf($change, $who));
        }
        $this->moveTo($change, 'counting');
        $this->assertSame(Role::Manager, $change->turn());
        $this->assertStringContainsString('Layihə rəhbəri yoxlayır: Manager.', $this->pageOf($change, 'foreman'));
        $this->moveTo($change, 'deciding');
        $this->assertSame(Role::Director, $change->turn());
        foreach (['foreman', 'estimator', 'manager'] as $who) {
            $this->assertStringContainsString('Şirkət rəhbərinin qərarı gözlənilir.', $this->pageOf($change, $who));
        }
        $this->assertNull($this->moveTo($change, 'asked')->turn());

        // Without an estimator the team has one step less, and without a manager only the director is left.
        $other = $this->changeAsked();
        $this->project->members()->detach($this->people['estimator']);
        $this->assertSame(Role::Manager, $other->fresh()->turn());
        $this->people['manager']->forceFill(['is_active' => false])->save();
        $this->assertSame(Role::Director, $other->fresh()->turn());
        $this->assertSame(Role::Director, $this->changeAsked()->turn());
        $this->assertSame(['director'], $this->told('change', Change::latest('id')->first()));
    }

    /** One thing is to be done on the page, by the one whose turn it is. For everybody else no button is orange. */
    public function test_each_step_has_one_main_button_for_one_person(): void
    {
        $this->signed();
        $this->mayAgree('customer');
        $change = $this->changeAsked();
        $line = $this->line('2', '100');
        $names = ['line' => 'Mövqe əlavə et', 'days' => 'Müddət və işlər', 'ready' => 'Hesab hazırdır', 'forward' => 'Rəhbərə göndər', 'send' => 'Sifarişçiyə göndər', 'approve' => 'Təsdiqlə', 'back' => 'Yenidən hesabla'];
        $mains = function (string $step, array $expected) use (&$change, $names) {
            foreach (self::SEES as $who) {
                $page = $this->switchTo($who)->get(route('changes.show', $change->id))->assertOk()->getContent();
                preg_match_all('~<(?:a|button|summary) class="btn"[^>]*>([^<]+)<~', Str::between($page, '<main', '</main>'), $found);
                $button = (new ChangeTurn(new ChangeCheck($change->fresh()), $this->people[$who]))->button();
                $this->assertSame([$expected[$who] ?? null, array_filter([$names[$button] ?? null])], [$button, $found[1]], "{$step}: {$who}");
                // It stands before all white ones. That of the manager has a form of its own above them.
                if ($button !== null && $button !== 'forward') {
                    preg_match('~<(?:a|button|summary) class="(btn[^"]*)"~', Str::after($page, '<div class="actions" style="margin-top:28px">'), $first);
                    $this->assertSame('btn', $first[1], "{$step}: {$who}");
                }
            }
        };
        $mains('nothing is counted yet', ['director' => 'line', 'manager' => 'line', 'estimator' => 'line']);
        $this->changeRow($change, $line, '40');
        $mains('it is being counted', ['estimator' => 'ready', 'director' => 'send']);
        $this->changeCounted($change);
        $mains('it is counted', ['manager' => 'forward', 'director' => 'send']);
        $this->changeForwarded($change);
        $mains('it is with the director', ['director' => 'send']);
        $sheet = $this->changeSent($change);
        $mains('it is with the customer', []);
        $this->changeAnswered($sheet, 'no', 'Qiymət bahadır');
        $mains('the customer does not want it', ['director' => 'back']);
        $this->changeAnswered($this->changeSent($change->refresh()));
        $mains('the customer has agreed', ['director' => 'approve']);
        $line->forceFill(['sale_price' => '21'])->save();
        $mains('its line has another price now', ['director' => 'back']);
        $line->forceFill(['sale_price' => '22'])->save();
        $this->changeApproved($change);
        $mains('it is in force', []);

        // It was opened out of the schedule: there is nothing to count before the manager has written the days.
        $change = $this->changeAsked(who: 'manager');
        $change->forceFill(['source' => 'schedule'])->save();
        $mains('the schedule ends too late', ['director' => 'days', 'manager' => 'days']);
        $this->changeDays($change, 3);
        $mains('the days are written', ['manager' => 'forward', 'director' => 'send']);
    }

    /** As long as something stands in the way, the one orange button leads there: the next step would only be refused. */
    public function test_the_main_button_leads_to_what_is_missing(): void
    {
        $this->signed();
        $change = $this->changeAsked();
        // It was found on the site, and nobody knows yet what it costs.
        $row = $this->changeNew($change, 'Köhnə hasarın sökülməsi', '30', '12', ['unit' => 'm']);
        $row->forceFill(['sale_price' => null])->save();
        $see = function (string $who) use (&$change): array {
            $page = $this->switchTo($who)->get(route('changes.show', $change->id))->assertOk()->getContent();
            preg_match_all('~<(?:a|button|summary) class="btn"(?: href="([^"]+)")?[^>]*>([^<]+)<~', Str::between($page, '<main', '</main>'), $found);
            preg_match('~<p class="note">([^<]+)</p>~', $page, $text);

            return [array_combine($found[2], $found[1]), $text[1]];
        };
        [$mend, $counts, $checks] = ['Növbə sizdədir: əvvəlcə aşağıda yazılanları düzəldin.', "Smeta mühəndisi hesablayır: {$this->people['estimator']->full_name}.", "Layihə rəhbəri yoxlayır: {$this->people['manager']->full_name}."];
        $this->assertSame([['Düzəlt' => route('changes.line', [$change->id, 'setir' => $row->id])], $mend], $see('estimator'));
        // The director need not wait for the others, but there is nothing to decide on yet. The manager may count it as well, and is not offered to say that it is counted.
        $this->assertSame([[[], $counts], [[], $counts]], [$see('director'), $see('manager')]);
        $this->assertStringNotContainsString('Hesab hazırdır', $this->pageOf($change, 'manager'));
        $row->forceFill(['sale_price' => '12'])->save();
        $this->assertSame([['Hesab hazırdır' => ''], 'Növbə sizdədir: hesabı yoxlayın, sonra “Hesab hazırdır” düyməsini basın.'], $see('estimator'));

        // Two works share a line that gets smaller. That does not stop the estimator: it is for whoever leads the project.
        $line = $this->line('12', '100');
        $this->inForce($line, '60', '2027-01-11', '2027-01-16');
        $this->inForce($line, '40', '2027-01-18', '2027-01-23');
        $this->changeRow($change, $line, '-20');
        $this->assertSame(['Hesab hazırdır' => ''], $see('estimator')[0]);
        $this->changeCounted($change);
        $days = ['Düzəlt' => route('changes.days', $change->id)];
        $this->assertSame([[$days, $mend], [[], $checks], [[], $checks]], array_map($see, ['manager', 'director', 'estimator']));
        // The same if it is with the director already: the works can be put right until the decision, and what the estimator has counted cannot.
        $this->moveTo($change, 'deciding');
        $this->assertSame([[$days, $mend], [[], 'Şirkət rəhbərinin qərarı gözlənilir.']], array_map($see, ['director', 'manager']));
        $row->forceFill(['sale_price' => null])->save();
        $this->assertSame([['Yenidən hesabla' => ''], 'Qərar sizindir, amma sorğu hesablanandan sonra vəziyyət dəyişib, səbəbi aşağıda yazılıb. Əvvəlcə onu yenidən hesablayın.'], $see('director'));
    }

    public function test_the_director_is_not_told_to_count_where_there_is_no_estimator(): void
    {
        $this->signed();
        $this->project->members()->detach($this->people['estimator']);
        $this->assertSame(['manager'], $this->told('change', $this->changeAsked()));
    }

    public function test_it_goes_back_to_those_who_count_with_a_reason(): void
    {
        $this->signed();
        $change = $this->changeAsked();
        $url = route('changes.back', $change->id);
        // It is with them already.
        $this->switchTo('manager')->post($url, ['reason' => 'Bir də baxın'])->assertSessionHasErrors('project');
        $this->assertStringNotContainsString('Yenidən hesabla', $this->pageOf($change, 'manager'));
        $this->moveTo($change, 'deciding');
        $this->switchTo('estimator')->post($url, ['reason' => 'Bir də baxın'])->assertForbidden();
        $this->switchTo('manager')->post($url)->assertSessionHasErrorsIn('geri', 'reason');
        $this->changeEnded('back', $change, 'Qiymət 27 olmalıdır')->assertSessionHas('success', 'Sorğu yenidən hesablanır.');
        $this->assertSame(['counting', null, 'Qiymət 27 olmalıdır'], [$change->refresh()->status, $change->counted_at, $change->return_reason]);
        $this->assertSame(['estimator'], $this->told('change', $change));
        $this->post($url, ['reason' => 'Qiymət 27 olmalıdır'])->assertSessionHasNoErrors()->assertSessionHas('warning', 'Bu sorğu artıq yenidən hesablanır.');
        $this->assertStringContainsString('Yenidən hesablanır. Səbəb: Qiymət 27 olmalıdır', $this->pageOf($change, 'estimator'));
        // The reason may name a price, and the foreman sees none.
        $this->assertStringNotContainsString('27 olmalıdır', $this->pageOf($change, 'foreman'));
        $this->assertStringContainsString('Yenidən hesablanır.', $this->pageOf($change, 'foreman'));
    }

    /** With the first page of each day, as with the questions about materials. No sum stands in any of it. */
    public function test_the_customer_is_reminded_of_a_sheet_and_then_the_manager_and_the_director(): void
    {
        $this->signed();
        $change = $this->moveTo($this->changeAsked(), 'asked');
        $sheet = $this->sheetOf($change);
        $said = fn (string $type) => Notice::where('type', $type)->whereNull('read_at')->get()->mapWithKeys(fn (Notice $notice) => [User::find($notice->notifiable_id)->username => $notice->data['text']])->sortKeys()->all();
        // Whoever only chooses materials for the customer is not asked about the contract.
        $this->represent('customer');
        Notices::warnings($this->project);
        $this->assertSame([], $said('change_ask'));
        $this->project->members()->updateExistingPivot($this->people['customer']->id, ['may_agree' => true]);
        $this->travelTo('2026-12-24 09:00');
        $this->switchTo('customer')->get(route('cabinet'))->assertOk();
        $this->assertSame(['customer' => 'Dəyişiklik № 1, Sifarişçi ikinci mərtəbədə daha 40 m² istəyir: cavabınız 30.12.2026 tarixinə qədər lazımdır'], $said('change_ask'));
        $this->assertSame([], $said('change_due'));
        $this->post(route('notices.read'));
        // Read once, it comes back the day before, on the day, and then every day.
        foreach (['2026-12-29' => 'cavabınız sabaha qədər lazımdır', '2026-12-30' => 'cavabınız bu gün lazımdır', '2026-12-31' => 'cavabınız 30.12.2026 tarixinə qədər lazım idi', '2027-01-04' => 'cavabınız 30.12.2026 tarixinə qədər lazım idi'] as $day => $text) {
            $this->travelTo("{$day} 09:00");
            $this->flushSession()->switchTo('customer')->get(route('cabinet'))->assertOk();
            $this->assertStringEndsWith($text, $said('change_ask')['customer'] ?? '', $day);
            $this->assertCount($day > '2026-12-30' ? 2 : 0, $said('change_due'), $day);
            $this->post(route('notices.read'));
        }
        $this->assertSame(array_fill_keys(['director', 'manager'], 'Dəyişiklik № 1: sifarişçi cavab verməyib, son tarix 30.12.2026 keçib, hələ baxmayıb. Nümayəndə: Customer'), $said('change_due'));
        // The director is reminded by his own first page of the day as well.
        $this->travelTo('2027-01-05 09:00');
        Notice::where('type', 'change_due')->delete();
        $this->switchTo('director')->get(route('home'));
        $this->assertCount(2, $said('change_due'));
        // Taken back, it needs nobody any more.
        $this->changeEnded('withdraw', $change)->assertSessionHas('success');
        $this->assertSame(0, Notice::whereIn('type', ['change_ask', 'change_due'])->count());
    }

    // ---- editing and taking back

    public function test_who_may_put_it_right_and_until_when(): void
    {
        $this->signed();
        $change = $this->changeAsked();
        $other = $this->person('prorab2', [Role::Foreman]);
        $this->project->members()->attach($other);
        $url = route('changes.edit', $change->id);
        $may = function (array $people) use ($change, $url, $other): void {
            foreach ([...array_map(fn (string $who) => $this->people[$who], ['director', 'manager', 'estimator', 'foreman']), $other] as $person) {
                $answer = $this->switchTo($person)->get($url);
                in_array($person->username, $people, true) ? $answer->assertOk() : $answer->assertRedirect(route('changes.show', $change->id))->assertSessionHas('warning');
                $this->assertSame(in_array($person->username, $people, true), str_contains($this->get(route('changes.show', $change->id))->assertOk()->getContent(), $url), "{$person->username} {$change->status}");
            }
        };
        $may(['director', 'manager', 'estimator', 'foreman']);
        $save = fn (string $who, array $typed) => $this->switchTo($who)->put($url, [...$this->changeForm(), 'version' => $this->versionOf($url), ...$typed]);
        $save('foreman', ['what' => 'Daha 60 m²', 'asked_by' => 'letter'])->assertSessionHas('success', 'Saxlanıldı.');
        $this->assertSame(['Daha 60 m²', 'letter', 1], [$change->refresh()->what, $change->asked_by, $change->number]);
        $this->assertStringContainsString('düzəldildi: Daha 60 m²', LogEntry::latest('id')->first()->text);
        $save('foreman', ['done_quantity' => '3', 'done_unit' => 'm²'])->assertSessionHasErrors(['files' => 'Görülən işin fotosunu və ya ölçü sənədini əlavə edin.']);
        $save('foreman', ['done_quantity' => '3', 'done_unit' => 'm²', 'files' => [$this->picture()]])->assertSessionHas('success');
        $this->assertSame('3.0000', $change->refresh()->done_quantity);

        $this->moveTo($change, 'deciding');
        $may(['director', 'manager']);
        // The customer has got it: from then on what was read stays as it was.
        $this->sheetOf($change);
        $may([]);
        $this->switchTo('director')->put($url, [...$this->changeForm(), 'version' => 'x'])->assertRedirect(route('changes.show', $change->id))->assertSessionHas('warning', 'Sorğunun vəziyyəti: “Şirkət rəhbərinin qərarı”. Onu indi dəyişmək olmaz.');
        foreach (['approved', 'refused', 'withdrawn'] as $status) {
            $change->forceFill(['status' => $status, 'decided_by' => $this->people['director']->id, 'decided_at' => now()])->save();
            $may([]);
        }
        $this->assertSame('Sifarişçi ikinci mərtəbədə daha 40 m² istəyir', $change->refresh()->what);
    }

    /** What the customer has got, without the page that sends it. */
    private function sheetOf(Change $change, array $more = []): ChangeAnswer
    {
        $sheet = $change->answers()->make(['what' => $change->what, 'lines' => [], 'amount' => '1000', 'vat' => 'ƏDV-siz', 'days' => 3, 'answer_by' => '2026-12-30', 'form_key' => $this->key()]);
        $sheet->forceFill(['sent_by' => $this->people['director']->id, 'sent_at' => now(), ...$more])->save();

        return $sheet;
    }

    public function test_a_colleague_who_counts_does_not_stand_in_the_way_of_the_words(): void
    {
        $this->signed();
        $change = $this->changeAsked();
        $url = route('changes.edit', $change->id);
        $version = $this->switchTo('foreman')->versionOf($url);
        $change->forceFill(['days' => 3, 'counted_at' => now()])->save();
        $this->put($url, [...$this->changeForm(['what' => 'Yeni sözlər']), 'version' => $version])->assertSessionHasNoErrors()->assertSessionHas('success');
        $change->forceFill(['asked_by' => 'own'])->save();
        $this->put($url, [...$this->changeForm(['what' => 'Köhnə səhifədən']), 'version' => $version])->assertSessionHasErrors('project');
        $this->assertSame('Yeni sözlər', $change->refresh()->what);
    }

    public function test_it_is_taken_back_by_whoever_may(): void
    {
        $this->signed();
        $other = $this->person('prorab2', [Role::Foreman]);
        $this->project->members()->attach($other);
        $take = fn (Change $change, User|string $who, string $reason = 'Sifarişçi fikrini dəyişib') => $this->changeEnded('withdraw', $change, $reason, $who);

        // The author as long as it is counted, with a reason.
        $change = $this->changeAsked();
        $take($change, $other)->assertSessionHasErrors('project');
        $take($change, 'estimator')->assertSessionHasErrors('project');
        $take($change, 'foreman', '')->assertSessionHasErrorsIn('gerigotur', ['reason' => 'Səbəbi yazın.']);
        $this->assertSame('counting', $change->refresh()->status);
        $take($change, 'foreman')->assertSessionHas('success', 'Sorğu geri götürüldü.');
        $this->assertSame(['withdrawn', 'foreman', 'Sifarişçi fikrini dəyişib'], [$change->refresh()->status, $change->decider->username, $change->decide_reason]);
        $this->assertSame([[], ['estimator', 'manager', 'prorab2']], [$this->told('change', $change), $this->told('change_result', $change)]);
        $this->assertStringContainsString('Geri götürüb: Foreman, 23.12.2026 10:00. Səbəb: Sifarişçi fikrini dəyişib', $this->pageOf($change, 'finance'));
        $this->assertStringContainsString('Geri götürülüb. Səbəb: Sifarişçi fikrini dəyişib', LogEntry::latest('id')->first()->text);
        $take($change, 'manager')->assertSessionHas('warning', 'Bu sorğu artıq geri götürülüb.');
        $this->assertSame('foreman', $change->refresh()->decider->username);

        // Later on the manager and the director, until it is decided.
        foreach (['deciding' => 'manager', 'asked' => 'director'] as $status => $who) {
            $change = $this->moveTo($this->changeAsked(), $status);
            $take($change, 'foreman')->assertSessionHasErrors('project');
            $take($change, $who)->assertSessionHas('success');
            $this->assertSame('withdrawn', $change->refresh()->status);
        }
        $change = $this->moveTo($this->changeAsked(), 'approved');
        $take($change, 'director')->assertSessionHasErrors(['project' => 'Bu dəyişiklik artıq təsdiqlənib.']);
        $this->assertSame('approved', $change->refresh()->status);
    }

    public function test_a_project_that_is_closed_takes_its_open_requests_back(): void
    {
        $this->signed();
        [$first, $second, $decided] = [$this->changeAsked(), $this->changeAsked(who: 'estimator'), $this->changeAsked()];
        $this->moveTo($second, 'asked');
        $decided->forceFill(['status' => 'approved', 'amount' => '0', 'decided_by' => $this->people['director']->id, 'decided_at' => now()])->save();
        // It is said before that happens: they do not come back when the project is opened again.
        $this->switchTo('manager')->get(route('projects.finish', $this->project->id))->assertSeeInOrder(['Bitməyib', route('changes', $this->project->id), 'Qərar verilməyən dəyişiklik sorğuları. Layihə bağlananda geri götürüləcək', '<b>2</b>', 'Layihəni bağla'], false);
        $this->closeProject()->assertSessionHasNoErrors();
        foreach ([$first, $second] as $change) {
            $this->assertSame(['withdrawn', 'Layihə bağlanıb', 'director'], [$change->refresh()->status, $change->decide_reason, $change->decider->username]);
            $this->assertSame(['estimator', 'foreman', 'manager'], $this->told('change_result', $change));
            $this->assertSame([], $this->told('change', $change));
        }
        $this->assertSame('approved', $decided->refresh()->status);
        // It can still be read, and nothing else.
        $page = $this->switchTo('manager')->get(route('changes.show', $first->id))->assertOk()->getContent();
        $this->assertSame(0, preg_match_all('/<form[^>]*action="[^"]*deyisiklik/', $page));
        $this->get(route('changes', $this->project->id))->assertOk()->assertDontSee('Yeni dəyişiklik');
        $this->switchTo('director');
        foreach (['get' => ['create', 'edit'], 'put' => ['edit'], 'post' => ['create', 'files', 'withdraw', 'line', 'amount', 'surplus', 'ready', 'days', 'forward', 'back', 'send', 'approve', 'refuse']] as $method => $names) {
            foreach ($names as $name) {
                $this->{$method}(route("changes.{$name}", $name === 'create' ? $this->project->id : $first->id), ['reason' => 'x'])->assertRedirect(route('projects.show', $this->project->id))->assertSessionHas('warning', Project::CLOSED);
            }
        }
        // Opened again, they stay as they are: whoever still wants it asks anew.
        $this->reopenProject()->assertSessionHasNoErrors();
        $this->assertSame('withdrawn', $first->refresh()->status);
        $this->switchTo('manager')->get(route('projects.finish', $this->project->id))->assertSee('Bəli, layihəni bağla')->assertDontSee('dəyişiklik sorğuları');
        $this->assertSame(4, $this->changeAsked()->number);
    }

    // ---- files

    public function test_photos_and_papers_of_a_request(): void
    {
        $this->signed();
        $change = $this->changeAsked(['done_quantity' => '5', 'done_unit' => 'm²', 'files' => [$this->picture('bir.jpg')]]);
        [$add, $photo] = [route('changes.files', $change->id), $change->attachments()->sole()];
        $drop = fn (Attachment $file) => route('changes.file.drop', [$change->id, $file->id]);
        $this->assertSaidIn('fayllar', 'Fayl əlavə edildi.', $this->switchTo('manager')->post($add, ['files' => [$paper = $this->upload('olcu.pdf', self::PDF)]]));
        $this->post($add, ['files' => [$paper]])->assertSessionHas('warning', 'Bu fayl artıq əlavə edilib.');
        $this->post($add)->assertSessionHasErrorsIn('fayllar', ['files' => 'Fayl seçin.']);
        $this->post($add, ['files' => array_map(fn (int $at) => $this->upload("{$at}.pdf", self::PDF.$at), range(1, 19))])->assertSessionHasErrorsIn('fayllar', ['files' => 'Bir sorğuda ən çox 20 fayl ola bilər. İndi 2 fayl var.']);
        $paper = $change->attachments()->firstWhere('original_name', 'olcu.pdf');

        // Of work that is done something has to show it.
        $this->delete($drop($paper))->assertSessionHas('success', 'Fayl silindi.');
        $this->delete($drop($paper))->assertSessionHas('success', 'Fayl silindi.');
        $this->delete($drop($photo))->assertSessionHasErrorsIn('fayllar', ['files' => 'Görülən işin fotosunu və ya ölçü sənədini əlavə edin.']);
        Storage::disk('local')->assertExists($photo->path);
        $this->assertSame(1, $change->attachments()->count());
        // A file of another request is none of this one.
        $foreign = $this->changeAsked(['files' => [$this->picture('iki.jpg')]])->attachments()->sole();
        $this->delete($drop($foreign))->assertSessionHas('success');
        $this->assertModelExists($foreign);

        // What the customer has seen stays, and until the decision more may come.
        $photo->forceFill(['visible_to_customer' => true])->save();
        $this->switchTo('manager')->delete($drop($photo))->assertSessionHasErrorsIn('fayllar', ['files' => 'Bu faylı sifarişçi görüb, ona görə silmək olmaz.']);
        $this->moveTo($change, 'asked');
        $this->post($add, ['files' => [$this->upload('cavab.pdf', self::PDF)]])->assertSessionHas('success');
        $this->switchTo('foreman')->delete($drop($change->attachments()->firstWhere('original_name', 'cavab.pdf')))->assertSessionHasErrors('project');
        $this->moveTo($change, 'approved');
        $this->post($add, ['files' => [$this->upload('gec.pdf', self::PDF.'2')]])->assertSessionHasErrors('project');
    }

    public function test_who_opens_the_files(): void
    {
        $this->signed();
        $change = $this->changeAsked(['files' => [$this->picture('zal.jpg'), $this->upload('Metal MMC 12 AZN.pdf', self::PDF)]]);
        [$photo, $paper] = [$change->attachments()->firstWhere('mime', 'image/jpeg'), $change->attachments()->firstWhere('mime', 'application/pdf')];
        $sheet = $this->sheetOf($change);
        Attachment::keep($this->upload('imzali.pdf', self::PDF.'3'), $sheet, $this->people['manager']);
        $signed = $sheet->attachments()->sole();
        $this->assertStringStartsWith("attachments/{$this->project->code}/change_answer/", $signed->path);
        $photo->forceFill(['visible_to_customer' => true])->save();
        $sees = [[$photo, [...self::SEES, 'customer']], [$paper, self::SEES], [$signed, ['director', 'manager', 'estimator', 'finance', 'customer']]];
        foreach (self::ROLES as $role) {
            foreach ($sees as [$file, $people]) {
                $this->assertSame(in_array($role, $people, true) ? 200 : 404, $this->switchTo($role)->get(route('files.show', $file->id))->getStatusCode(), "{$file->original_name} {$role}");
            }
        }
        // The names were given by the staff.
        $name = fn (string $who, Attachment $file) => $this->switchTo($who)->get(route('files.show', $file->id))->headers->get('content-disposition');
        $this->assertStringContainsString("foto-{$photo->id}.jpg", $name('customer', $photo));
        $this->assertStringContainsString("sened-{$signed->id}.pdf", $name('customer', $signed));
        $this->assertStringContainsString('zal.jpg', $name('foreman', $photo));
        // Nobody from another project.
        foreach ([$photo, $paper, $signed] as $file) {
            foreach ([Role::Manager, Role::Customer] as $role) {
                $this->switchTo(User::firstWhere('username', "yad {$role->value}") ?? $this->person("yad {$role->value}", [$role]))->get(route('files.show', $file->id))->assertNotFound();
            }
        }
    }

    // ---- the list and the way there

    public function test_the_list_begins_with_the_contract_and_with_what_is_open(): void
    {
        $this->signed(['amount' => '200000', 'ends_on' => '2027-06-30']);
        $this->assertStringContainsString('Hələ dəyişiklik yoxdur. Sifarişçi əlavə iş istəyibsə və ya həcm, qiymət, müddət dəyişirsə, “Yeni dəyişiklik” düyməsini basın', $this->listOf('foreman'));
        $this->assertStringNotContainsString('düyməsini basın', $this->listOf('finance'));
        $make = fn (string $status, ?string $amount, int $days) => tap($this->changeAsked(), fn (Change $change) => $change->forceFill(['status' => $status, 'amount' => $amount, 'days' => $days, 'decided_by' => $this->people['director']->id, 'decided_at' => now()])->save());
        $make('approved', '1000', 3);
        $make('counting', '70', 1);
        $make('deciding', '500', 2);
        $make('asked', '-50.5', 0);
        $make('refused', '9000', 40);
        $list = $this->listOf('manager');
        // First, now and what waits. What is still counted is only a number: nobody stands behind its sum yet.
        $this->assertStringContainsString('Məbləğ ƏDV-siz 200 000,00 AZN 201 000,00 AZN +449,50 AZN Son gün 30.06.2027 03.07.2027 +2 iş günü Daha 1 sorğu hesablanır. Onun məbləği və müddəti hələ dəqiq deyil', $list);
        $order = array_map(fn (int $number) => strpos($list, "№ {$number}. "), [4, 3, 2, 5, 1]);
        $this->assertSame($order, collect($order)->sort()->values()->all());
        $this->assertStringContainsString('+500,00 AZN, +2 iş günü Şirkət rəhbərinin qərarı', $list);
        $this->assertStringContainsString('-50,50 AZN Sifarişçinin cavabı', $list);

        // The foreman reads of the days, and of no sums at all.
        $page = $this->switchTo('foreman')->get(route('changes', $this->project->id))->assertOk()->assertSee('Yeni dəyişiklik');
        $this->assertStringContainsString('Son gün 30.06.2027 03.07.2027 +2 iş günü Daha 1 sorğu hesablanır. Onun müddəti hələ dəqiq deyil', $this->said($page));
        $this->assertDoesNotMatchRegularExpression('/AZN|201.000|449|1.000,00/u', $this->said($page));
        $this->assertSame(['sum' => '449.50', 'days' => 2, 'decided' => 1, 'asked' => 1, 'counting' => 1], array_map(fn (mixed $one) => is_object($one) ? (string) $one : $one, (array) Changes::waiting([$this->project->id, 999999999])[$this->project->id]));
        $this->assertSame([], Changes::waiting([]));
    }

    /** One row has a price and the other has none yet: what is known is not the difference of the contract. */
    public function test_the_list_shows_no_sum_as_long_as_a_price_is_missing(): void
    {
        $this->signed();
        $change = $this->changeRow($this->changeRow($this->changeAsked(), $this->line('11', '100'), '10'), $this->line('12', '50', more: ['sale_price' => null]), '5');
        $this->assertStringContainsString('məbləğin fərqi natamam Hesablanır', $this->listOf('manager'));
        $this->assertStringNotContainsString('+220,00', $this->listOf('manager'));
        $this->assertStringNotContainsString('natamam', $this->listOf('foreman'));
        app(Changes::class)->setAmount($change, $this->people['manager'], '330', 'Sifarişçi ilə razılaşma', fn () => null);
        $this->assertStringContainsString('+330,00 AZN Hesablanır', $this->listOf('manager'));

        // The former price is not known: nobody can say by how much a new one changes the contract.
        $this->changeRow($this->changeAsked(), $this->line('13', '40', more: ['sale_price' => null]), null, '20');
        $this->assertStringContainsString('məbləğin fərqi natamam Hesablanır', $this->listOf('manager'));
    }

    private function listOf(string $who): string
    {
        return $this->said($this->switchTo($who)->get(route('changes', $this->project->id))->assertOk());
    }

    public function test_the_way_there_from_the_project_the_contract_and_the_daily_report(): void
    {
        $this->signed();
        $this->moveTo($this->changeAsked(), 'deciding')->forceFill(['amount' => '1000', 'days' => 3])->save();
        $this->changeAsked();
        $link = fn (string $who, string $route) => preg_match('~<a class="row" href="'.preg_quote(route('changes', $this->project->id), '~').'">.*?</a>~s', $this->switchTo($who)->get(route($route, $this->project->id))->assertOk()->getContent(), $found) ? $this->said($found[0]) : null;
        foreach (['director', 'manager', 'estimator', 'finance'] as $who) {
            foreach (['projects.show', 'contracts.show'] as $route) {
                $this->assertSame('Müqavilə dəyişiklikləri Əlavə iş, başqa həcm, qiymət və ya müddət Gözləyir: +1 000,00 AZN, +3 iş günü, qərar gözləyən sorğu: 1 hesablanır: 1', $link($who, $route), "{$who} {$route}");
            }
        }
        $this->assertSame('Müqavilə dəyişiklikləri Əlavə iş, başqa həcm, qiymət və ya müddət Gözləyir: +3 iş günü, qərar gözləyən sorğu: 1 hesablanır: 1', $link('foreman', 'projects.show'));
        $report = explode('<section>', $this->switchTo('foreman')->get(route('projects.show', $this->project->id))->getContent());
        $this->assertStringContainsString(route('changes', $this->project->id), collect($report)->first(fn (string $part) => str_contains($part, '<h2>Gündəlik hesabat</h2>')));
        foreach (['buyer', 'storekeeper'] as $who) {
            $this->assertNull($link($who, 'projects.show'));
        }
    }

    // ---- rights

    public function test_every_address_opens_only_for_the_roles_in_the_table(): void
    {
        $this->signed();
        $change = $this->changeAsked(['files' => [$this->picture()]]);
        $sheet = $this->sheetOf($change);
        [$id, $project, $file] = [$change->id, $this->project->id, $change->attachments()->sole()->id];
        [$counts, $leads, $director] = [['director', 'manager', 'estimator'], ['director', 'manager'], ['director']];
        $addresses = [
            ['get', route('changes', $project), self::SEES], ['get', route('changes.show', $id), self::SEES], ['get', route('changes.print', $id), ['director', 'manager', 'estimator', 'finance']],
            ['get', route('changes.create', $project), self::ASKS], ['post', route('changes.create', $project), self::ASKS], ['get', route('changes.edit', $id), self::ASKS], ['put', route('changes.edit', $id), self::ASKS],
            ['post', route('changes.files', $id), self::ASKS], ['delete', route('changes.file.drop', [$id, $file + 1000]), self::ASKS], ['post', route('changes.withdraw', $id), self::ASKS],
            ['get', route('changes.line', $id), $counts], ['post', route('changes.line', $id), $counts], ['delete', route('changes.line.drop', [$id, 1]), $counts], ['post', route('changes.amount', $id), $counts], ['post', route('changes.surplus', $id), $counts], ['post', route('changes.ready', $id), $counts],
            ['get', route('changes.days', $id), $leads], ['post', route('changes.days', $id), $leads], ['post', route('changes.forward', $id), $leads], ['post', route('changes.back', $id), $leads], ['post', route('changes.paper', $id), $leads],
            ['get', route('changes.send', $id), $director], ['post', route('changes.send', $id), $director], ['post', route('changes.approve', $id), $director], ['post', route('changes.refuse', $id), $director], ['post', route('changes.file.hide', [$id, $file + 1000]), $leads],
            ['post', route('changes.paper.drop', [$id, $file + 1000]), $leads],
            ['get', route('cabinet.change', [$project, $sheet->id]), [...$leads, 'customer']], ['post', route('cabinet.change', [$project, $sheet->id]), [...$leads, 'customer']],
        ];
        // Not one of them is forgotten here.
        $known = collect(app('router')->getRoutes())->filter(fn ($route) => str_contains($route->uri(), 'deyisiklik'))->flatMap(fn ($route) => array_diff($route->methods(), ['HEAD']))->count();
        $this->assertCount($known, $addresses);
        foreach (self::ROLES as $role) {
            foreach ($addresses as [$method, $url, $allowed]) {
                $status = $this->switchTo($role)->{$method}($url)->getStatusCode();
                $this->assertSame(in_array($role, $allowed, true), in_array($status, [200, 302], true), "{$method} {$url} for {$role}: {$status}");
                in_array($role, $allowed, true) || $this->assertSame(403, $status, "{$method} {$url} for {$role}");
            }
        }
        // Nothing has happened: every one of them lacked something.
        $this->assertSame(['counting', 1, 1], [$change->refresh()->status, Change::count(), Attachment::count()]);

        // A foreign project does not exist, whatever the role.
        $stranger = $this->person('stranger', array_filter(Role::cases(), fn (Role $role) => $role !== Role::Director));
        foreach ($addresses as [$method, $url, $allowed]) {
            $status = $this->switchTo($stranger)->{$method}($url)->getStatusCode();
            $this->assertSame($allowed === $director ? 403 : 404, $status, "{$method} {$url}");
        }
    }

    public function test_the_customer_reaches_only_a_sheet_that_was_sent_and_only_in_its_own_project(): void
    {
        $this->signed();
        $change = $this->changeAsked();
        [$sheet, $paper] = [$this->sheetOf($change), $this->sheetOf($change, ['sent_by' => null, 'sent_at' => null, 'name' => 'Aygün Quliyeva', 'dated_on' => '2026-12-22'])];
        $other = $this->makeProject('Başqa');
        $other->members()->attach($this->people['customer']);
        $open = fn (int $project, int $sheet) => $this->switchTo('customer')->get(route('cabinet.change', [$project, $sheet]))->getStatusCode();
        $this->assertSame([200, 404, 404, 404], [$open($this->project->id, $sheet->id), $open($other->id, $sheet->id), $open($this->project->id, $paper->id), $open($this->project->id, 999999999)]);
    }
}
