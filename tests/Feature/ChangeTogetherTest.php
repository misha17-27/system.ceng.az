<?php

namespace Tests\Feature;

use App\Models\Change;
use App\Models\Notice;
use App\Models\User;
use App\Support\Change\ChangeCheck;
use App\Support\Change\Changes;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** Step 21: several people at the same request. Each of them reads what is theirs to do, nobody sends on what they have not seen, and what was typed too late is not lost in silence. */
class ChangeTogetherTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    private function pageOf(Change $change, User|string $who): string
    {
        return $this->said($this->switchTo($who)->get(route('changes.show', $change->id))->assertOk());
    }

    /** 40 m² more of 500. */
    private function fortyMore(): Change
    {
        $line = $this->line('12', '500', more: ['sale_price' => '25']);
        $this->signed();

        return $this->changeRow($this->changeAsked(), $line, '40');
    }

    // ---- whose turn it is

    /** The customer has handed over the site late: there is nothing to count, only days to write. */
    public function test_days_alone_do_not_wait_for_the_estimator(): void
    {
        $this->signed();
        $change = $this->changeAsked(['what' => 'Sifarişçi obyekti 10 iş günü gec verib']);
        $this->assertStringContainsString('Yalnız müddət dəyişirsə, heç nə yazmayın: onu layihə rəhbəri yazır.', $this->pageOf($change, 'estimator'));
        $this->assertStringContainsString('Yalnız müddət dəyişirsə, “Müddət və işlər” düyməsini basın.', $this->pageOf($change, 'manager'));
        $this->changeDays($change, 10, reason: 'Obyekt gec verilib');
        $this->assertStringContainsString('Yalnız müddət dəyişirsə, “Hesab hazırdır” düyməsini basın.', $this->pageOf($change, 'manager'));
        $this->post(route('changes.ready', $change->id))->assertSessionHas('success', 'Hesab hazırdır.');
        $this->pressForward($change)->assertSessionHas('success');
        // As soon as there is something to count, nobody speaks of days alone.
        $counted = $this->changeRow($this->changeAsked(), $this->line('12', '500'), '40');
        $this->assertStringNotContainsString('Yalnız müddət', $this->pageOf($counted, 'estimator').$this->pageOf($counted, 'manager'));

        // The schedule itself says that it is about the days: nobody has to say that they are counted.
        $change = $this->changeAsked(['what' => 'Qrafik müqavilədən gec bitir'], 'manager');
        $change->forceFill(['source' => 'schedule'])->save();
        $this->pressForward($this->changeDays($change, 3))->assertSessionHas('success', 'Sorğu şirkət rəhbərinə göndərildi.');
    }

    public function test_where_nobody_manages_nobody_speaks_of_a_manager(): void
    {
        $change = $this->fortyMore();
        $this->project->members()->detach($this->people['manager']->id);
        $this->switchTo('estimator')->post(route('changes.ready', $change->id))->assertSessionHas('success', 'Hesab hazırdır. İndi növbə şirkət rəhbərindədir.');
        $told = Notice::for($this->people['director'])->where('subject', $change->subject())->whereNull('read_at')->get()->map(fn (Notice $notice) => $notice->data['text'])->all();
        $this->assertSame(['Dəyişiklik № 1: hesab hazırdır. Qərarınızı gözləyir'], $told);
        $late = $this->changeAsked(['what' => 'Obyekt gec verilib']);
        $this->assertStringContainsString('Yalnız müddət dəyişirsə, heç nə yazmayın: onu şirkət rəhbəri yazır.', $this->pageOf($late, 'estimator'));
        $this->assertStringContainsString('Yalnız müddət dəyişirsə, “Müddət və işlər” düyməsini basın.', $this->pageOf($late, 'director'));
    }

    /** One person counts and leads. */
    public function test_one_person_in_two_roles_is_not_sent_to_somebody_else(): void
    {
        $change = $this->fortyMore();
        $this->people['estimator']->setRoles([Role::Estimator->value, Role::Manager->value]);
        $this->project->members()->detach($this->people['manager']->id);
        $page = $this->said($this->switchTo('estimator')->from(route('changes.show', $change->id))->followingRedirects()->post(route('changes.ready', $change->id))->assertOk());
        $this->assertStringContainsString('Hesab hazırdır.', $page);
        $this->assertStringContainsString('Növbə sizdədir: hesabı yoxlayın və şirkət rəhbərinə göndərin.', $page);
        $this->assertStringNotContainsString('İndi növbə', $page);
    }

    // ---- what stops one of them does not stop the other

    /** Only the manager can put the works right, and they do so when it is their turn. */
    public function test_what_is_for_the_manager_does_not_stop_the_estimator(): void
    {
        [$roof, $pipe] = [$this->line('12', '100', more: ['sale_price' => '25']), $this->line('13', '20', more: ['name' => 'Su borusu', 'unit' => 'm', 'sale_price' => '5'])];
        $this->signed();
        [$first, $second, $other] = [$this->planned($roof, '60', '2027-03-01', '2027-03-06'), $this->planned($roof, '40', '2027-03-08', '2027-03-11'), $this->planned($pipe, '20', '2027-03-12', '2027-03-15')];
        $this->approveSchedule();
        // Two works for one line, and less of it than they have planned: the system does not know which of them it is.
        $change = $this->changeRow($this->changeAsked(), $roof, '-30');
        [$stopped, $others] = ['Sorğu hələ irəli gedə bilməz:', 'Bunları layihə rəhbəri düzəltməlidir:'];
        $reads = fn (string $who) => [str_contains($page = $this->pageOf($change, $who), $stopped), str_contains($page, $others)];
        $this->assertSame([[false, true], [true, false], [false, false]], array_map($reads, ['estimator', 'manager', 'foreman']));
        $this->changeCounted($change);
        $this->pressForward($change)->assertSessionHasErrors('project');

        // A work of the request has left the schedule meanwhile.
        $change = $this->changeDays($this->changeRow($this->changeAsked(), $pipe, '5'), 3, [$other->id => ['25', '2027-03-16', '2027-03-20']]);
        $this->switchTo('manager')->post(route('schedule.leave', $other->id), ['version' => $this->versionOf(route('schedule.show', $other->id), last: true)])->assertSessionHasNoErrors();
        $this->approveSchedule('Boru lazım deyil');
        $this->assertNotSame([], (new ChangeCheck($change->fresh()))->touched());
        $this->changeCounted($change);
        $this->pressForward($change)->assertSessionHasErrors('project');
    }

    /** Nothing has happened to the estimate, only more was done. */
    public function test_the_director_is_told_where_to_read_why_it_is_counted_again(): void
    {
        $line = $this->line('12', '500', more: ['sale_price' => '25']);
        $this->signed();
        $change = $this->changeAgreed($this->changeRow($this->changeAsked(), $line, '-300'));
        $this->approve($this->reported([[$line, '250']]))->assertSessionHasNoErrors();
        $page = $this->pageOf($change, 'director');
        $this->assertStringContainsString('Qərar sizindir, amma sorğu hesablanandan sonra vəziyyət dəyişib, səbəbi aşağıda yazılıb. Əvvəlcə onu yenidən hesablayın.', $page);
        $this->assertStringNotContainsString('smeta dəyişib', $page);
        $this->assertStringContainsString('250 m²', Str::after($page, 'Sorğu hesablanandan sonra bunlar dəyişib:'));
    }

    // ---- two at the same time

    /** The manager vouches for 40 m², and the estimator has written 400 since. */
    public function test_the_manager_sends_on_only_the_numbers_that_they_have_seen(): void
    {
        $change = $this->changeCounted($this->fortyMore());
        $page = route('changes.show', $change->id);
        $seen = (new ChangeCheck($change->fresh()))->mark();
        $this->switchTo('manager')->get($page)->assertSee($seen);
        $this->changeRow($change, $change->lines()->sole()->estimateLine, '400');
        $press = fn (array $typed) => $this->switchTo('manager')->from($page)->followingRedirects()->post(route('changes.forward', $change->id), ['note' => 'Həcmi yerində ölçdüm', ...$typed])->assertOk();
        foreach ([['version' => $seen], []] as $typed) {
            // What was typed stays in the form.
            $press($typed)->assertSee(Changes::MOVED)->assertSee('Həcmi yerində ölçdüm</textarea>', false);
            $this->assertSame(['counting', null], [$change->refresh()->status, $change->note]);
        }
        $press(['version' => (new ChangeCheck($change->fresh()))->mark()])->assertSee('Sorğu şirkət rəhbərinə göndərildi.');
        $this->assertSame(['deciding', 'Həcmi yerində ölçdüm'], [$change->refresh()->status, $change->note]);
    }

    /** Two managers work on this project. */
    public function test_an_opinion_that_comes_second_is_not_lost(): void
    {
        $change = $this->changeCounted($this->fortyMore());
        $this->project->members()->attach(($other = $this->person('other', [Role::Manager]))->id);
        $seen = (new ChangeCheck($change->fresh()))->mark();
        $this->pressForward($change, 'Razıyam', $other)->assertSessionHas('success');
        $press = fn (string $note) => $this->said($this->switchTo('manager')->from(route('changes.show', $change->id))->followingRedirects()->post(route('changes.forward', $change->id), ['note' => $note, 'version' => $seen])->assertOk());
        $page = $press('Razılaşmayın: çatıda yük artır');
        $this->assertStringContainsString('Bu sorğu artıq şirkət rəhbərindədir.', $page);
        $this->assertStringContainsString('Rəyiniz saxlanılmadı: “Razılaşmayın: çatıda yük artır”. Lazımdırsa, bunu şirkət rəhbərinə özünüz deyin.', $page);
        // Pressed twice: nothing is lost.
        $this->assertStringNotContainsString('saxlanılmadı', $press('Razıyam'));
        $this->assertSame('Razıyam', $change->refresh()->note);
    }

    /** They write on the phone, and meanwhile the manager sends it on. */
    public function test_words_and_a_new_line_that_come_too_late_are_told(): void
    {
        $change = $this->changeForwarded($this->fortyMore());
        [$edit, $line] = [route('changes.edit', $change->id), route('changes.line', [$change->id, 'yeni' => 1])];
        $press = fn (string $who, string $method, string $url, array $typed) => $this->said($this->switchTo($who)->from($url)->followingRedirects()->{$method}($url, $typed)->assertOk());
        $page = $press('foreman', 'put', $edit, ['what' => 'Sifarişçi 45 m² istəyir, həm də dam pəncərəsi', 'asked_by' => 'phone', 'version' => 'x']);
        $this->assertStringContainsString('Onu indi dəyişmək olmaz. Yazdığınız saxlanılmadı: “Sifarişçi 45 m² istəyir, həm də dam pəncərəsi”.', $page);
        $typed = ['section' => 'Dam işləri', 'name' => 'Dam pəncərəsi Velux', 'spec' => 'MK06', 'unit' => 'ədəd', 'quantity' => '4', 'price' => '350', 'form_key' => $this->key()];
        $page = $press('estimator', 'post', $line, $typed);
        $this->assertStringContainsString('əvvəlcə yenidən hesablamağa qaytarmaq lazımdır. Yazdığınız mövqe saxlanılmadı: Dam pəncərəsi Velux', $page);
        // Nor when it is over already. Whoever has only opened the page has lost nothing.
        $this->changeEnded('withdraw', $change)->assertSessionHas('success');
        $this->assertStringContainsString('Yazdığınız mövqe saxlanılmadı: Dam pəncərəsi Velux', $press('estimator', 'post', $line, $typed));
        $this->assertStringContainsString('Yazdığınız saxlanılmadı: “Dam pəncərəsi”.', $press('foreman', 'put', $edit, ['what' => 'Dam pəncərəsi', 'asked_by' => 'phone', 'version' => 'x']));
        $this->assertStringNotContainsString('saxlanılmadı', $this->said($this->switchTo('foreman')->followingRedirects()->get($edit)->assertOk()));
    }
}
