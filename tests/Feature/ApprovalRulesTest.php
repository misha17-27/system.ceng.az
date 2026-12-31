<?php

namespace Tests\Feature;

use App\Models\ApprovalRule;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\LogEntry;
use App\Models\Notice;
use App\Models\Project;
use App\Models\ScheduleTask;
use App\Support\Approval\ApprovalRules;
use App\Support\Approval\Clearance;
use App\Support\Role;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\WorkMaterial;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\ChecksSchedule;
use Tests\TestCase;

/** Step 16: what the customer has to agree to, who of the customer may, and what the schedule says about it. */
class ApprovalRulesTest extends TestCase
{
    use ChecksSchedule, RefreshDatabase;

    private function state(EstimateLine|ExtraMaterial $item): string
    {
        return Clearance::in($this->project->fresh(), [$item])->state($item);
    }

    private function rules(): string
    {
        return route('approvals.rules', $this->project->id);
    }

    private function save(array $form): TestResponse
    {
        return $this->switchTo('manager')->post($this->rules(), ['version' => $this->versionOf($this->rules()), ...$form]);
    }

    // ---- what

    public function test_the_whole_project_a_section_or_one_position(): void
    {
        [$roof, $wall, $work] = [$this->line('1', '100'), $this->line('2', '100', more: ['section' => 'Divar işləri']), $this->line('3', '100', more: ['section' => 'Divar işləri', 'kind' => 'work', 'purchase_price' => null])];
        $states = fn () => array_map($this->state(...), [$roof, $wall]);
        $this->assertSame(['free', 'free'], $states());
        // A section says how many positions with material it has. The work alone needs no agreement.
        $page = $this->said($this->switchTo('manager')->get($this->rules())->assertOk());
        $this->assertStringContainsString('Bütün layihə: alınan hər material 2 mövqe', $page);
        $this->assertStringContainsString('Dam işləri 1 mövqe Divar işləri 1 mövqe', $page);
        $this->save(['ticked' => ['Divar işləri']])->assertSessionHasNoErrors();
        $this->assertSame(['free', 'none'], $states());
        $this->save(['whole' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(['none', 'none'], $states());
        $this->save([])->assertSessionHasNoErrors();
        $this->assertSame(['free', 'free'], $states());
        $this->assertSame(0, ApprovalRule::count());

        $this->post(route('approvals.rule', $this->project->id), ['movqe' => $roof->ref()])->assertSessionHas('success', 'Əlavə edildi.');
        $this->post(route('approvals.rule', $this->project->id), ['movqe' => $roof->ref()])->assertSessionHas('warning', 'Bu mövqe artıq siyahıdadır.');
        $this->assertSame(['none', 'free'], $states());
        // The sections are saved again and the position stays.
        $this->save(['ticked' => ['Divar işləri']])->assertSessionHasNoErrors();
        $this->assertSame(['none', 'none'], $states());
        $rule = ApprovalRule::whereNotNull('estimate_line_id')->sole();
        foreach ([1, 2] as $press) {
            $this->delete(route('approvals.rule.drop', [$this->project->id, $rule->id]))->assertSessionHasNoErrors();
        }
        $this->assertSame(['free', 'none'], $states());
        $said = LogEntry::where('project_id', $this->project->id)->pluck('text')->implode("\n");
        $this->assertStringContainsString('Sifarişçinin təsdiqi lazım olanlar, əlavə edildi: Divar işləri', $said);
        $this->assertStringContainsString('Sifarişçinin təsdiqi lazımdır: B01-001 Dam örtüyü', $said);
        $this->assertStringContainsString('Sifarişçinin təsdiqi artıq tələb olunmur: B01-001 Dam örtüyü', $said);
    }

    /** Two managers have the page open. The second one is not to wipe out what the first one has said. */
    public function test_rules_saved_from_an_old_page_are_not_kept(): void
    {
        $this->line('1', '100');
        $old = $this->switchTo('manager')->versionOf($this->rules());
        $this->demandApproval('Dam işləri');
        $this->post($this->rules(), ['version' => $old, 'whole' => '1'])->assertSessionHasErrors('project');
        $this->assertSame(['Dam işləri'], ApprovalRule::pluck('section')->all());
    }

    public function test_a_position_of_another_project_is_not_ruled(): void
    {
        $other = $this->makeProject('Bağça');
        $line = $this->line('1', '100', project: $other);
        foreach ([$line->ref(), 'e1', '0', 'x', ''] as $ref) {
            $this->switchTo('manager')->post(route('approvals.rule', $this->project->id), ['movqe' => $ref])->assertNotFound();
        }
        $this->assertSame(0, ApprovalRule::count());
    }

    /** The new estimate calls the section otherwise: the rule asks for nothing any more, and that must not happen in silence. */
    public function test_a_rule_without_material_is_told_of(): void
    {
        $item = $this->line('1', '100');
        $this->demandApproval('Dam işləri');
        $this->assertSame(0, Notice::where('type', 'approval_rule')->count());
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->renewEstimate([$this->row('1', 'Dam örtüyü', '100', ['section' => 'Dam örtüyü işləri'])]);
        $this->assertSame([['Dam işləri'], 'Dam örtüyü işləri', 'free'], [ApprovalRules::lost($this->project)->all(), $item->refresh()->section, $this->state($item)]);
        $notice = Notice::where('type', 'approval_rule')->where('notifiable_id', $this->people['manager']->id)->sole();
        $this->assertStringContainsString('“Dam işləri”: smetada bu bölmə üzrə material yoxdur. Adı dəyişibsə, sifarişçinin təsdiqi üçün yeni adı ilə seçilməlidir', $notice->data['text']);
        $this->switchTo('manager')->get(route('approvals', $this->project->id))->assertSee('“Dam işləri”: smetada bu bölmə üzrə material yoxdur');
        $this->get($this->rules())->assertSee('material yoxdur');
        $this->get(route('notices.open', $notice->id))->assertRedirect($this->rules());
        // The new name is ticked and the old one is taken away.
        $this->save(['ticked' => ['Dam örtüyü işləri']])->assertSessionHasNoErrors();
        $this->assertSame('none', $this->state($item));
        $this->assertSame(0, Notice::where('type', 'approval_rule')->whereNull('read_at')->count());
        $this->assertSame([], ApprovalRules::lost($this->project)->all());
    }

    /** The section is still there and has only works in it, so nothing of it can be agreed to. The words are true then as well. */
    public function test_a_section_with_nothing_but_works_is_told_of_in_true_words(): void
    {
        [$item, $work] = [$this->line('1', '100'), $this->work('2', '100', more: ['section' => 'Dam işləri'])];
        $this->demandApproval('Dam işləri');
        $item->forceFill(['removed_in' => 2])->save();
        $this->assertSame([['Dam işləri'], null], [ApprovalRules::lost($this->project)->all(), $work->refresh()->removed_in]);
        foreach ([route('approvals', $this->project->id) => '“Dam işləri”: smetada bu bölmə üzrə material yoxdur', $this->rules() => 'material yoxdur'] as $url => $text) {
            $this->switchTo('manager')->get($url)->assertSee($text)->assertDontSee('bölmə smetada yoxdur')->assertDontSee('smetada yoxdur');
        }
    }

    // ---- who

    public function test_who_of_the_customer_may_answer(): void
    {
        $this->people['customer']->update(['full_name' => 'Rauf Əliyev']);
        $this->switchTo('manager')->get($this->rules())->assertSee('Rauf Əliyev')->assertDontSee('Foreman');
        // Staff who stand in the list by a made-up form get nothing.
        $this->represent('customer', 'foreman');
        $this->assertSame([$this->people['customer']->id], $this->project->representatives()->modelKeys());
        $this->assertFalse($this->people['foreman']->mayApprove($this->project));
        $this->assertSame(1, LogEntry::where('text', 'Rauf Əliyev: layihədə material təsdiq edə bilər')->count());
        // One who is switched off, or who begins to work for the company, does not answer for the customer.
        $this->people['customer']->forceFill(['is_active' => false])->save();
        $this->assertSame([], $this->project->representatives()->modelKeys());
        $this->people['customer']->forceFill(['is_active' => true])->save();
        $this->people['customer']->roles()->create(['role' => 'foreman']);
        $this->assertSame([], $this->project->fresh()->representatives()->modelKeys());
        $this->assertFalse($this->people['customer']->fresh()->mayApprove($this->project));
    }

    /** Whoever has to call the customer reads on the card whose word counts, and in which project. */
    public function test_the_card_of_the_customer_says_who_answers_for_what_in_which_project(): void
    {
        [$rauf, $leyla, $nigar] = [$this->people['customer'], $this->person('leyla', [Role::Customer]), $this->person('nigar', [Role::Customer])];
        $rauf->update(['full_name' => 'Rauf Əliyev']);
        $bridge = $this->makeProject('Körpü');
        $bridge->forceFill(['customer_id' => $this->project->customer_id])->save();
        $bridge->members()->attach(array_column([$this->people['manager'], $rauf, $leyla], 'id'));
        $this->project->members()->attach([$leyla->id, $nigar->id]);
        $gives = function (Project $project, array $people, array $agreed): void {
            $url = route('approvals.rules', $project->id);
            $this->switchTo('manager')->post($url, ['version' => $this->versionOf($url), 'named' => '1', 'people' => array_column($people, 'id'), 'agreed' => array_column($agreed, 'id')])->assertSessionHas('success', 'Saxlanıldı.');
        };
        $card = fn (string $who = 'director') => preg_replace('/^.* Sistemə giriş | Giriş vermək .*$| Girişi rəhbər .*$| Son giriş: məlum deyil/u', '', $this->said($this->switchTo($who)->get(route('customers.edit', $this->project->customer_id))->assertOk()));
        $this->assertSame('Leyla L-001 Məktəb, L-002 Körpü Nigar L-001 Məktəb Rauf Əliyev L-001 Məktəb, L-002 Körpü', $card());

        $gives($this->project, [$rauf], [$leyla]);
        $gives($bridge, [$leyla], [$leyla]);
        $says = 'Leyla L-001 Məktəb (qiymət və müddət dəyişikliyini təsdiqləyir), L-002 Körpü (materialları, qiymət və müddət dəyişikliyini təsdiqləyir) Nigar L-001 Məktəb Rauf Əliyev L-001 Məktəb';
        $this->assertSame("{$says} (materialları təsdiqləyir), L-002 Körpü", $card());
        $this->assertSame("{$says} (materialları təsdiqləyir), L-002 Körpü", $card('manager'));

        // One who is switched off, or who begins to work for the company, answers for nobody.
        $rauf->forceFill(['is_active' => false])->save();
        $this->assertSame("{$says}, L-002 Körpü Deaktiv", $card());
        $rauf->forceFill(['is_active' => true])->save();
        $rauf->roles()->create(['role' => 'foreman']);
        $this->assertSame("{$says}, L-002 Körpü", $card());
    }

    /**
     * The manager opens the page, ticks these boxes and presses one of its two buttons: a browser sends the boxes of the form that the button belongs to, and no others.
     *
     * @param  array<int|string>  $ticks  values of the boxes, all others are empty. The boxes for the price and the term of the contract have the same values, see ChangeCustomerTest
     * @return array{string, array<string, mixed>} address and fields
     */
    private function pressed(int $button, array $ticks): array
    {
        $page = new DOMDocument;
        $page->loadHTML('<?xml encoding="utf-8">'.$this->switchTo('manager')->get($this->rules())->assertOk()->getContent(), LIBXML_NOERROR);
        $path = new DOMXPath($page);
        $form = fn (DOMElement $of) => $path->query($of->hasAttribute('form') ? "//form[@id='{$of->getAttribute('form')}']" : 'ancestor::form', $of)->item(0);
        $pressed = $form($path->query('//main//button[.="Yadda saxla"]')->item($button));
        $sent = [];
        foreach ($path->query('//main//input') as $box) {
            if ($form($box)?->isSameNode($pressed) && ($box->getAttribute('type') !== 'checkbox' || $box->getAttribute('name') !== 'agreed[]' && in_array($box->getAttribute('value'), array_map(strval(...), $ticks), true))) {
                $sent[] = urlencode($box->getAttribute('name')).'='.urlencode($box->getAttribute('value'));
            }
        }
        parse_str(implode('&', $sent), $fields);

        return [$pressed->getAttribute('action'), $fields];
    }

    /** @return array{list<string>, list<int>} the sections that are asked for, and who may answer */
    private function chosen(): array
    {
        return [$this->project->approvalRules()->pluck('section')->all(), $this->project->representatives()->modelKeys()];
    }

    /** The page has two lists, and a button under each of them. People tick both and press one, and nothing of it may be lost. */
    public function test_both_buttons_save_both_lists(): void
    {
        $this->line('1', '100');
        $rauf = $this->people['customer']->id;
        foreach ([0, 1] as $button) {
            $this->post(...$this->pressed($button, ['Dam işləri', $rauf]))->assertSessionHas('success', 'Saxlanıldı.');
            $this->assertSame([['Dam işləri'], [$rauf]], $this->chosen(), "button {$button}");
            $this->post(...$this->pressed($button, []))->assertSessionHas('success', 'Saxlanıldı.');
            $this->assertSame([[], []], $this->chosen(), "button {$button}");
        }
    }

    /** Who may answer was changed while a colleague had the page open. The old page gives nobody the right and takes it from nobody, and what was ticked on it stays there to be looked at and saved again. */
    public function test_an_old_page_gives_and_takes_no_right_to_answer(): void
    {
        $approval = $this->askCustomer($this->line('1', '100'));
        [$rauf, $leyla] = [$this->people['customer'], $this->person('leyla', [Role::Customer])];
        $leyla->memberProjects()->attach($this->project);
        $this->represent($rauf);
        $this->sendToCustomer($approval);
        [$url, $old] = $this->pressed(1, ['Dam işləri', $rauf->id]);
        $this->represent($leyla);
        $page = $this->from($this->rules())->followingRedirects()->post($url, $old)->assertSee('Bu arada başqa əməkdaş siyahını dəyişib. Sizin seçiminiz aşağıda qalıb: yoxlayın və yenidən saxlayın.')->getContent();
        $this->assertSame([[], [$leyla->id]], $this->chosen());
        $this->customerSays($approval)->assertForbidden();
        $this->customerSays($approval, who: $leyla)->assertSessionHasNoErrors();
        $this->assertSame($leyla->id, $approval->refresh()->decided_by);

        preg_match_all('/value="([^"]+)"[^>]* checked/', $page, $ticked);
        $this->assertSame(['Dam işləri', (string) $rauf->id], $ticked[1]);
        preg_match('/name="version" value="(\w+)"/', $page, $now);
        $this->switchTo('manager')->post($url, [...$old, 'version' => $now[1]])->assertSessionHas('success', 'Saxlanıldı.');
        $this->assertSame([['Dam işləri'], [$rauf->id]], $this->chosen());
    }

    // ---- when

    private function needOf(ScheduleTask $task, EstimateLine $item): WorkMaterial
    {
        return (new Schedule($this->project->fresh()))->materials()->sole(fn (WorkMaterial $need) => $need->work->task->id === $task->id && $need->row->ref() === $item->ref());
    }

    /** On the site on the 15th, five days for the delivery and three for the answer of the customer: the answer has to be here five working days before. */
    public function test_the_schedule_says_until_when_an_answer_is_needed(): void
    {
        $item = $this->line('5', '100');
        $task = $this->inForce($item, '100', '2027-03-15', '2027-03-20', ['delivery_days' => '5']);
        $this->putMaterial($task, $item, ['delivery_days' => '5', 'approval_days' => '3'])->assertSessionHasNoErrors();
        $need = $this->needOf($task, $item);
        $this->assertSame(['free', '05.03.2027', '09.03.2027'], [$need->approval, $need->buyBy()->format('d.m.Y'), $need->decideBy()->format('d.m.Y')]);

        $this->demandApproval();
        $this->assertTrue($this->needOf($task, $item)->lacksApproval());
        $this->assertSays(['Sifarişçinin təsdiqi: Sorğu göndərilməyib', 'cavab ən gec 09.03.2027 tarixində lazımdır'], $this->page('schedule.show', $task->id));
        $this->assertSays(['Sifarişçinin təsdiqi: Sorğu göndərilməyib'], $this->schedule('materiallar'));
        // The question proposes this very day and says which work waits.
        $this->switchTo('buyer')->get(route('approvals.create', [$this->project->id, 'movqe' => $item->ref()]))->assertSee('value="2027-03-09"', false)->assertSee('“Dam örtüyü” işi: material 15.03.2027 tarixinə sahədə olmalıdır');
        $approval = $this->askCustomer($item, '100', ['decide_by' => '2027-03-12']);
        $this->get(route('approvals.show', $approval->id))->assertSee('İş qrafikinə görə cavab ən gec 09.03.2027 tarixində lazımdır');

        $this->represent('customer');
        $this->customerSays($this->sendToCustomer($approval))->assertSessionHasNoErrors();
        // Once it is agreed to, nobody waits for the customer any more and the purchase has these days too.
        $need = $this->needOf($task, $item);
        $this->assertSame(['approved', '09.03.2027', false], [$need->approval, $need->buyBy()->format('d.m.Y'), $need->lacksApproval()]);
    }

    public function test_the_buyer_is_told_that_the_customer_is_missing(): void
    {
        $item = $this->line('5', '100');
        $task = $this->inForce($item, '100', '2027-03-01', '2027-03-20', ['delivery_days' => '4']);
        $this->demandApproval();
        $text = fn () => Notice::where('type', 'purchase')->where('notifiable_id', $this->people['buyer']->id)->latest('id')->first()->data['text'];
        $this->assertStringContainsString('Sifarişçinin təsdiqi yoxdur: sorğu göndərilməyib', $text());
        $this->assertSays(['sifarişçinin cavabı üçün gün yazılmayıb'], $this->page('schedule.show', $task->id));
        $this->assertTrue($this->needOf($task, $item)->lacksAnswerDays());
        $this->represent('customer');
        $approval = $this->sendToCustomer($this->askCustomer($item));
        $this->assertStringContainsString('Sifarişçinin təsdiqi yoxdur: cavab gözlənilir', $text());
        $this->customerSays($approval)->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('Sifarişçinin təsdiqi', $text());
    }
}
