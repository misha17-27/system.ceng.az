<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Difference;
use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\LogEntry;
use App\Models\Preparation;
use App\Models\PreparationTemplate;
use App\Models\SiteVisit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\TestCase;

/** Two people have the same page open. What one of them has saved does not disappear because of the other one. */
class MobilizationTogetherTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->line('1', '100');
    }

    /** What the page of this address showed when the manager opened it: the mark in its last form. */
    private function seenAt(string $url, string $who = 'manager'): ?string
    {
        return $this->switchTo($who)->versionOf($url, last: true);
    }

    /** Both say on the same day that it is ready, each with a paper of their own. */
    public function test_the_paper_of_the_second_one_is_kept_too(): void
    {
        $work = $this->preparation('foreman');
        $paper = fn (string $name) => ['files' => [$this->upload($name, self::PDF.$name)]];
        $this->finish($work, ['proof' => '', ...$paper('foto.pdf')])->assertSessionHas('success', 'İş hazırdır.');
        foreach ([1, 2] as $time) {
            $this->finish($work, ['proof' => '', ...$paper('Akt.pdf')], 'manager')->assertSessionHas('success', 'İş hazırdır.');
        }
        $this->assertSame(['foto.pdf', 'Akt.pdf'], $work->attachments()->pluck('original_name')->all());
        // Other words are not written over the first ones, and both is said.
        $this->finish($work, ['proof' => 'Başqa söz', ...$paper('Qəbz.pdf')], 'manager')->assertSessionHas('warning', 'Bu iş artıq bağlanıb, yazdığınız saxlanılmadı: “Başqa söz”. Seçdiyiniz fayllar isə sənədlərin yanındadır.');
        $this->assertSame([null, 3], [$work->fresh()->proof, $work->attachments()->count()]);
        $this->assertSame([1, 2], [LogEntry::where('text', 'like', 'Hazırlıq işi hazırdır:%')->count(), LogEntry::where('text', 'like', 'Hazırlıq işinə 1 fayl əlavə edildi%')->count()]);
    }

    /** The page was opened when the work was not needed. Since then it was opened again and finished. */
    public function test_an_old_page_does_not_take_back_what_was_finished_since(): void
    {
        $work = $this->preparation('foreman');
        [$show, $skip, $reopen] = array_map(fn (string $route) => route($route, $work->id), ['preparations.show', 'preparations.skip', 'preparations.reopen']);
        $answer = fn (string $url, string $reason, ?string $version, string $who = 'manager') => $this->switchTo($who)->from($show)->post($url, ['reason' => $reason, 'version' => $version]);
        $answer($skip, 'Hasar var', $this->seenAt($show))->assertSessionHasNoErrors();
        $old = $this->seenAt($show);
        $answer($reopen, 'Lazımdır', $this->seenAt($show, 'director'), 'director')->assertSessionHasNoErrors();
        $this->finish($work, ['proof' => 'Hasar çəkilib, akt № 7'])->assertSessionHas('success');

        $answer($reopen, 'Lazım oldu', $old)->assertRedirect("{$show}#ac")->assertSessionHasErrorsIn('ac', ['reason' => 'Siz yazarkən başqa əməkdaş bu işi dəyişib. Yuxarıda indiki vəziyyətə baxın, lazımdırsa, yenidən basın.']);
        $this->assertSame(['done', 'Hasar çəkilib, akt № 7'], [$work->fresh()->status, $work->fresh()->proof]);
        // The question is open, with what was typed.
        $page = $this->followRedirects($answer($reopen, 'Lazım oldu', $old))->assertSee('value="Lazım oldu"', false);
        $this->assertMatchesRegularExpression('/id="ac"\s+open/', $page->getContent());
        $answer($reopen, 'Hasar yıxılıb', $this->seenAt($show))->assertSessionHasNoErrors();
        $this->assertSame(['new', null], [$work->fresh()->status, $work->fresh()->proof]);

        // Nor is work called needless that somebody has begun since.
        $old = $this->seenAt($show);
        $this->switchTo('foreman')->post(route('preparations.move', $work->id), ['action' => 'start'])->assertSessionHasNoErrors();
        $answer($skip, 'Lazım deyil', $old)->assertSessionHasErrorsIn('lazim-deyil', 'reason');
        $this->assertSame('working', $work->fresh()->status);
    }

    /** Passed on to somebody else in the very moment when the former one says something about it. */
    public function test_the_former_one_says_nothing_about_work_that_is_somebody_elses_now(): void
    {
        $work = $this->preparation('foreman');
        $file = fn () => ['files' => [$this->upload('a.pdf', self::PDF)]];
        $this->post(route('preparations.attach', $work->id), $file())->assertSessionHasNoErrors();
        $ways = [
            fn () => $this->post(route('preparations.move', $work->id), ['action' => 'start']),
            fn () => $this->finish($work, who: 'foreman'),
            fn () => $this->post(route('preparations.attach', $work->id), ['files' => [$this->upload('b.pdf', self::PDF.'2')]]),
            fn () => $this->delete(route('preparations.detach', [$work->id, Attachment::sole()->id])),
        ];
        foreach ($ways as $way) {
            $this->switchTo('foreman');
            $this->meanwhile(fn () => Preparation::whereKey($work->id)->update(['responsible_id' => $this->people['storekeeper']->id]));
            $way()->assertSessionHasErrors(['project' => 'Bu iş artıq başqa əməkdaşa verilib.']);
        }
        $this->assertSame(['new', 1], [$work->fresh()->status, Attachment::count()]);
    }

    /** "Yes, delete" pressed twice at once under one of two papers: the second press finds only the other one. */
    public function test_a_paper_deleted_by_a_double_press_is_no_refusal(): void
    {
        $work = $this->preparation('foreman');
        $this->finish($work, ['proof' => '', 'files' => [$this->upload('a.pdf', self::PDF), $this->upload('b.pdf', self::PDF.'2')]])->assertSessionHas('success');
        $file = $work->attachments()->firstOrFail();
        $this->switchTo('foreman');
        $this->meanwhile(fn () => $file->delete(), 'select * from "attachments"');
        $this->delete(route('preparations.detach', [$work->id, $file->id]))->assertSessionHasNoErrors();
        $this->assertSame(['b.pdf'], $work->attachments()->pluck('original_name')->all());
        $this->assertSame(0, LogEntry::where('text', 'like', 'Hazırlıq işinin faylı silindi%')->count(), 'the first press has written it down');
    }

    /** Both open the ready list of the company, and both press the button. */
    public function test_two_people_do_not_take_the_same_list_twice(): void
    {
        $url = route('preparations.pick', $this->project->id);
        $template = PreparationTemplate::sole();
        $form = function (string $who, string $day) use ($template) {
            return [...$this->marksOf($template, $who), 'siyahi' => $template->id, 'form_key' => $this->key(), 'ticked' => array_keys($template->rows()), 'lines' => array_fill_keys(array_keys(Preparation::AREAS), ['responsible_id' => $this->people['foreman']->id, 'planned_on' => $day])];
        };
        [$first, $second] = [$form('manager', '2027-01-08'), $form('director', '2027-01-15')];
        $this->switchTo('manager')->post($url, $first)->assertSessionHas('success');
        // The button pressed twice by the same person is something else.
        $this->post($url, $first)->assertSessionHas('warning', 'Bu işlər artıq əlavə edilib, təkrar yazılmadı.');
        $refused = $this->switchTo('director')->post($url, $second)->assertRedirect(route('preparations.pick', [$this->project->id, 'siyahi' => $template->id]))
            ->assertSessionHas('warning', 'Siz seçərkən bu layihəyə iş əlavə edilib. Siyahıda artıq olan işlərin işarəsi götürülüb: yoxlayın və yenidən basın.');
        $this->assertSame(12, Preparation::count());
        // The people and the days stay as they were chosen, and nothing is ticked that is there already.
        $page = $this->followRedirects($refused)->getContent();
        $this->assertSame([0, 12, 5, 5], [substr_count($page, 'checked'), substr_count($page, 'siyahıda artıq var'), substr_count($page, 'value="2027-01-15"'), substr_count($page, '" selected')]);
        // Whoever wants one of them once more ticks it.
        $this->post($url, [...$form('director', '2027-01-15'), 'ticked' => ['0']])->assertSessionHas('success');
        $this->assertSame(13, Preparation::count());
    }

    public function test_a_ready_list_is_deleted_only_as_the_person_has_seen_it(): void
    {
        $template = PreparationTemplate::sole();
        $url = route('preparations.templates.edit', $template->id);
        $old = $this->seenAt($url);
        $this->switchTo('director')->put($url, ['name' => $template->name, 'rows' => ['site' => "Yol\nQar təmizləmək"], 'version' => $this->versionOf($url)])->assertSessionHas('success');
        $drop = fn (?string $version) => $this->switchTo('manager')->from($url)->delete($url, ['version' => $version]);
        $drop($old)->assertRedirect($url)->assertSessionHasErrors(['project' => 'Siz baxarkən başqa əməkdaş bu siyahını dəyişib. Heç nə silinmədi: yoxlayın və yenidən silin.']);
        $this->assertSame(['Yol', 'Qar təmizləmək'], PreparationTemplate::sole()->works['site']);
        // The colleague saves it while this one waits for its turn.
        $version = $this->seenAt($url);
        $this->meanwhile(fn () => $template->fresh()->update(['works' => ['site' => ['Yol', 'Hasar']]]), 'update "preparation_templates" set "name" = name');
        $this->put($url, ['name' => 'Yeni ad', 'rows' => ['site' => 'Yol'], 'version' => $version])->assertSessionHasErrors('project');
        $this->assertSame('Standart siyahı', PreparationTemplate::sole()->name);
        $drop($this->seenAt($url))->assertSessionHas('success');
        $this->assertSame(0, PreparationTemplate::count());
        $drop($version)->assertSessionHas('success');
    }

    /** The form comes back with a mistake of the person's own and says nothing of the colleague yet. The box under it must not delete what nobody has told them of. */
    public function test_a_list_that_came_back_with_a_mistake_is_not_deleted_with_what_a_colleague_added(): void
    {
        $url = route('preparations.templates.edit', PreparationTemplate::sole()->id);
        $old = $this->seenAt($url);
        $this->switchTo('director')->put($url, ['name' => 'Standart siyahı', 'rows' => ['site' => "Yol\nQar təmizləmək"], 'version' => $old])->assertSessionHas('success');
        $page = $this->switchTo('manager')->followingRedirects()->from($url)->put($url, ['name' => '', 'rows' => ['site' => 'Yol'], 'version' => $old])->assertDontSee('dəyişib');
        $this->assertSame(1, preg_match('/id="sil".*?name="version" value="(\w+)"/s', $page->getContent(), $box));
        $this->from($url)->delete($url, ['version' => $box[1]])->assertSessionHasErrors('project');
        $this->assertSame(['Yol', 'Qar təmizləmək'], PreparationTemplate::sole()->works['site']);
    }

    public function test_a_visit_is_deleted_only_as_the_person_has_seen_it(): void
    {
        $visit = $this->visit();
        $url = route('visits.show', $visit->id);
        $drop = fn (?string $version): TestResponse => $this->switchTo('manager')->from($url)->delete(route('visits.drop', $visit->id), ['version' => $version]);
        $changes = [
            'a found work' => fn () => $this->volume($visit->drawing, 'Köhnə boru', '3'),
            'a decision about it' => fn () => $this->decideGap($this->gap(DrawingLine::sole()), 'extra')->assertSessionHasNoErrors(),
            'a photo' => fn () => $this->switchTo('director')->post(route('visits.photos', $visit->id), ['photos' => [$this->picture()]])->assertSessionHasNoErrors(),
            'what was seen' => fn () => $visit->fresh()->update(['state' => 'Hasar durur']),
        ];
        foreach ($changes as $what => $change) {
            $old = $this->seenAt($url);
            $change();
            $drop($old)->assertRedirect($url)->assertSessionHasErrors(['project' => 'Siz baxarkən bu baxış dəyişib və ya ona iş, qərar, foto əlavə edilib. Heç nə silinmədi: baxın və yenidən silin.']);
            $this->assertSame(1, SiteVisit::count(), $what);
        }
        $this->assertSame([1, 1, 1], [DrawingLine::count(), Difference::count(), Attachment::count()]);
        $this->assertSaidIn('baxis', 'Baxış silindi.', $drop($this->seenAt($url)));
        $this->assertSame([0, 0, 0, 0], [SiteVisit::count(), DrawingLine::count(), Difference::count(), Attachment::count()]);
    }

    /** When the page was opened, nobody had decided about it yet. */
    public function test_a_found_work_is_deleted_only_with_a_decision_that_the_person_has_seen(): void
    {
        $visit = $this->visit();
        $line = $this->volume($visit->drawing, 'Köhnə boru', '3');
        $edit = route('drawings.line.edit', [$visit->drawing_id, $line->id]);
        $old = $this->seenAt($edit);
        $this->decideGap($this->gap($line), 'extra', ['comment' => 'Sifarişçi razıdır'])->assertSessionHasNoErrors();
        $drop = fn (?string $version) => $this->switchTo('manager')->from($edit)->delete($edit, ['version' => $version]);
        // The visit shows the work with what was decided.
        $refused = $drop($old)->assertRedirect(route('visits.show', $visit->id).'#hecmler')->assertSessionHas('warning', 'Siz baxarkən bu iş dəyişib və ya onun üzrə qərar yazılıb. Heç nə silinmədi: baxın və yenidən silin.');
        $this->assertStringContainsString('Köhnə boru 3 m² Smetada yoxdur Əlavə iş', $this->said($this->followRedirects($refused)));
        $this->assertSame([1, 1], [DrawingLine::count(), Difference::count()]);
        $drop($this->seenAt($edit))->assertSessionHas('success', 'İş silindi.');
        $drop($old)->assertSessionHas('success', 'İş silindi.');
        $this->assertSame([0, 0], [DrawingLine::count(), Difference::count()]);
    }

    /** The visit is deleted while somebody corrects a work that was found there. */
    public function test_a_visit_deleted_while_its_work_is_corrected_gives_no_error_page(): void
    {
        $visit = $this->visit();
        $line = $this->volume($visit->drawing, 'Köhnə boru', '3');
        $edit = route('drawings.line.edit', [$visit->drawing_id, $line->id]);
        $form = [...$line->only(['name', 'site_id', 'unit', 'place']), 'quantity' => '5', 'version' => $this->switchTo('manager')->versionOf($edit)];
        $this->meanwhile(function () use ($visit) {
            $visit->delete();
            Drawing::whereKey($visit->drawing_id)->delete();
        }, 'select * from "drawing_lines" where');
        $answer = $this->put($edit, $form)->assertRedirect(route('preparations', $this->project->id).'#baxis');
        $this->assertSaidIn('baxis', 'Bu iş siz yazarkən silinib.', $answer);
    }
}
