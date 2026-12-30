<?php

namespace Tests\Feature;

use App\Models\LogEntry;
use App\Models\Notice;
use App\Models\User;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
