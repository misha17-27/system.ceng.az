<?php

namespace Tests\Feature;

use App\Models\Accrual;
use App\Models\Attendance as Mark;
use App\Models\DailyReport;
use App\Models\DayOff;
use App\Models\Deal;
use App\Models\LogEntry;
use App\Models\Performer;
use App\Models\Project;
use App\Support\Labour\Accruing;
use App\Support\Labour\Attendance;
use App\Support\Labour\Deals;
use App\Support\Labour\Salary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\AsksAssistant;
use Tests\BuildsProject;
use Tests\PressesButtons;
use Tests\TestCase;

/** "Kim gəlib?": who was on the site on a day, on one page and with one button. */
class AttendanceTest extends TestCase
{
    use AsksAssistant, BuildsProject, PressesButtons, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // A Monday.
        $this->travelTo('2026-12-28 08:30');
        $this->buildProject();
    }

    private function works(string $name, array $more = [], string $kind = 'month', ?Project $project = null): Deal
    {
        return $this->deal($name, $kind, '100', more: ['starts_on' => '2026-12-01', ...$more], project: $project);
    }

    private function crew(string $name = 'Rəşadın dəstəsi', ?Project $project = null): Deal
    {
        return $this->works($name, ['performer_kind' => 'crew'], 'day', $project);
    }

    private function day(?string $day = null, ?Project $project = null): string
    {
        return route('attendance', [$project->id ?? $this->project->id, ...$day === null ? [] : ['gun' => $day]]);
    }

    private function bridge(): Project
    {
        return tap(Project::firstWhere('name', 'Körpü') ?? $this->makeProject('Körpü'), fn (Project $project) => $project->members()->syncWithoutDetaching([$this->people['foreman']->id, $this->people['manager']->id]));
    }

    /**
     * Presses "Günü yadda saxla" after having chosen something.
     *
     * @param  array<string, string>  $chosen  by name of the master: "1", "0.5", "0", "" or how many of a crew came
     * @param  array<string, string>  $typed  other boxes of the form
     */
    private function save(array $chosen = [], array $typed = [], ?string $day = null, string $who = 'foreman', ?Project $project = null, bool $looks = false): TestResponse
    {
        foreach ($chosen as $name => $answer) {
            $performer = Performer::firstWhere('name', $name);
            $typed[($performer->isPerson() ? 'rows' : 'people')."[{$performer->id}]"] = $answer;
        }

        return $this->switchTo($who)->press($this->day($day, $project), 'Günü yadda saxla', $typed, $looks);
    }

    /** @return array<string, string> what stands on the page, by name: what is chosen or typed, or what is said where nothing can be changed */
    private function shown(TestResponse|string|null $page = null): array
    {
        $path = $this->pageOf($page instanceof TestResponse ? $page : $this->get($page ?? $this->day()));
        $shown = [];
        foreach ($path->query('//tr[starts-with(@id, "adam-")]') as $row) {
            $box = $path->query('.//input[@checked] | .//input[@type!="radio" or not(@type)]', $row)->item(0);
            $shown[trim($path->query('.//strong', $row)->item(0)->textContent)] = $box?->getAttribute('value') ?? trim($path->query('./td[3]//strong', $row)->item(0)->textContent);
        }

        return $shown;
    }

    /** @return array<string, string> what was saved, by name: the share, or the number of people */
    private function marks(?string $day = null, ?Project $project = null): array
    {
        return Mark::with('performer')->where('project_id', $project->id ?? $this->project->id)->where('work_date', Carbon::parse($day ?? today()))->get()->mapWithKeys(fn (Mark $mark) => [$mark->performer->name => $mark->people === null ? $mark->answer() : "{$mark->people} nəfər"])->sortKeys()->all();
    }

    /** One page and one button: everybody is there already, and only what is different is chosen. */
    public function test_a_day_is_saved_by_one_button(): void
    {
        foreach (['Elşən', 'Rauf', 'Tural'] as $name) {
            $this->works($name);
        }
        $this->crew();
        $this->switchTo('foreman');
        $this->assertSame(['Elşən' => '1', 'Rauf' => '1', 'Rəşadın dəstəsi' => '', 'Tural' => '1'], $this->shown());
        // What the page chooses beforehand is no mark until somebody presses the button.
        $this->assertSame([[], null], [$this->marks(), Attendance::present($this->project->id, today())]);
        $page = $this->get($this->day())->assertOk()->assertSee('Bu gün, 28.12.2026, bazar ertəsi')
            ->assertSee('“Gəlib” seçilmiş adamları yoxlayın: gəlməyəni və yarım gün işləyəni dəyişin. “Neçə nəfər gəlib?” xanasına sayı yazın. Sonra aşağıda “Günü yadda saxla” düyməsini basın.');
        $this->assertSame(1, substr_count($page->getContent(), 'class="btn"'));
        $this->save(['Rauf' => '0', 'Tural' => '0.5', 'Rəşadın dəstəsi' => '6'])->assertRedirect($this->day())->assertSessionHas('success', '28.12.2026 yadda saxlanıldı: 8 nəfər gəlib.');
        $this->assertSame(['Elşən' => '1', 'Rauf' => '0', 'Rəşadın dəstəsi' => '6 nəfər', 'Tural' => '0.5'], $this->marks());
        $this->assertSame([8, 'Davamiyyət yazıldı, 28.12.2026: 8 nəfər gəlib'], [Attendance::present($this->project->id, today()), LogEntry::latest('id')->value('text')]);
        $this->assertSame([$this->people['foreman']->id], Mark::distinct()->pluck('user_id')->all());
        // Saved it stands as it was saved, and is corrected in the same way.
        $this->assertSame(['Elşən' => '1', 'Rauf' => '0', 'Rəşadın dəstəsi' => '6', 'Tural' => '0.5'], $this->shown());
        $this->save(['Rauf' => '1', 'Rəşadın dəstəsi' => '4'], who: 'manager')->assertSessionHas('success', '28.12.2026 yadda saxlanıldı: 7 nəfər gəlib.');
        $this->assertSame(['Elşən' => '1', 'Rauf' => '1', 'Rəşadın dəstəsi' => '4 nəfər', 'Tural' => '0.5'], $this->marks());
        $this->assertSame('Davamiyyət dəyişdirildi, 28.12.2026: Rauf: Gəlməyib → Gəlib; Rəşadın dəstəsi: 6 nəfər → 4 nəfər', LogEntry::latest('id')->value('text'));
        // Pressed once more nothing changes, and nothing is written in the journal.
        $entries = LogEntry::count();
        $this->save()->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([$entries, 4], [LogEntry::count(), Mark::count()]);
        // The next day begins with the number of people that came the last time. A day on which nobody of them came does not count for that.
        $this->travelTo('2026-12-29 08:30');
        $this->assertSame(['Elşən' => '1', 'Rauf' => '1', 'Rəşadın dəstəsi' => '4', 'Tural' => '1'], $this->shown());
        $this->save(['Rəşadın dəstəsi' => '0'])->assertSessionHas('success', '29.12.2026 yadda saxlanıldı: 3 nəfər gəlib.');
        $this->assertSame('0', $this->shown()['Rəşadın dəstəsi']);
        $this->travelTo('2026-12-30 08:30');
        $this->assertSame('4', $this->shown()['Rəşadın dəstəsi']);
    }

    /** Whoever opens the page finds his own people first, and then all the others. */
    public function test_own_people_come_first(): void
    {
        $this->works('Əli', ['responsible_id' => $this->people['foreman']->id]);
        $this->works('Zaur', ['responsible_id' => $this->people['foreman']->id]);
        $this->works('Çingiz', ['responsible_id' => $this->people['manager']->id]);
        $this->works('İlqar', ['responsible_id' => $this->people['manager']->id]);
        $this->assertSame(['Əli', 'Zaur', 'Çingiz', 'İlqar'], array_keys($this->shown($this->switchTo('foreman')->get($this->day())->assertSeeInOrder(['Sizin adamlarınız', 'Digər adamlar']))));
        // The boxes for somebody new belong to none of these lists, and whoever hears the page instead of seeing it must not think so.
        $this->assertSame(['Çingiz', 'İlqar', 'Əli', 'Zaur'], array_keys($this->shown($this->switchTo('manager')->get($this->day())->assertSee('aria-label="Adı"', false))));
        // Whoever has nobody of his own, or has everybody, sees one list without a heading.
        $this->assertSame(['Çingiz', 'Əli', 'İlqar', 'Zaur'], array_keys($this->shown($this->switchTo('director')->get($this->day())->assertDontSee('Sizin adamlarınız')->assertDontSee('Digər adamlar'))));
    }

    /** On a Sunday, on a holiday, in his leave or illness nobody is expected. Whoever came is marked all the same. */
    public function test_days_on_which_nobody_is_expected(): void
    {
        [$elshan] = [$this->works('Elşən'), $this->works('Rauf'), $this->crew()];
        $this->save(['Rəşadın dəstəsi' => '6'], day: '2026-12-26');
        $nobody = ['Elşən' => '', 'Rauf' => '', 'Rəşadın dəstəsi' => ''];
        $this->assertSame($nobody, $this->shown($this->get($this->day('2026-12-27'))->assertSee('Bazar günüdür. Kim işləyibsə, onu qeyd edin.')));
        // Saved as it stands, it says of nobody that he was away.
        $this->save(day: '2026-12-27')->assertSessionHas('warning', '27.12.2026: heç kim qeyd olunmayıb.');
        $this->save(['Rauf' => '1'], day: '2026-12-27')->assertSessionHas('success', '27.12.2026 yadda saxlanıldı: 1 nəfər gəlib.');
        $this->assertSame(['Rauf' => '1'], $this->marks('2026-12-27'));
        $this->get($this->day('2026-12-27'))->assertSee('Yadda saxlanılıb: 1 nəfər gəlib.')->assertDontSee('Hələ qeyd olunmayıb:');
        // A mark that was a mistake can be taken back there.
        $this->save(['Rauf' => ''], day: '2026-12-27')->assertSessionHas('warning', '27.12.2026: heç kim qeyd olunmayıb.');
        $this->assertSame([[], 'Davamiyyət dəyişdirildi, 27.12.2026: Rauf: Gəlib → qeyd yoxdur'], [$this->marks('2026-12-27'), LogEntry::latest('id')->value('text')]);

        DayOff::create(['kind' => 'holiday', 'starts_on' => '2026-12-31', 'ends_on' => '2027-01-02', 'name' => 'Yeni il', 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
        DayOff::create(['kind' => 'illness', 'starts_on' => '2026-12-28', 'ends_on' => '2026-12-29', 'performer_id' => $elshan->performer_id, 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
        // The leave of somebody of the staff is nobody's here.
        DayOff::create(['kind' => 'leave', 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31', 'person_id' => $this->people['foreman']->id, 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
        $this->assertSame(['Elşən' => '', 'Rauf' => '1', 'Rəşadın dəstəsi' => '6'], $this->shown($this->get($this->day())->assertSee('Xəstədir')->assertSee('28.12.2026 – 29.12.2026')));
        $this->save(['Rauf' => '0.5']);
        $this->assertSame(['Rauf' => '0.5', 'Rəşadın dəstəsi' => '6 nəfər'], $this->marks());
        // He came although he is ill, and that counts more.
        $this->save(['Elşən' => '1']);
        $this->assertSame('1', $this->shown()['Elşən']);
        $this->travelTo('2027-01-02 09:00');
        $this->assertSame($nobody, $this->shown($this->get($this->day('2026-12-31'))->assertSee('Bayramdır: Yeni il. Kim işləyibsə, onu qeyd edin.')));
        $this->assertSame($nobody, $this->shown());
        $this->travelTo('2027-01-04 09:00');
        $this->assertSame(['Elşən' => '1', 'Rauf' => '1', 'Rəşadın dəstəsi' => '6'], $this->shown());
    }

    /** The page asks for no more than there is to do: not everybody is expected, of a crew a number is asked, and what is paid for does not change any more. */
    public function test_the_page_says_what_there_is_to_do(): void
    {
        $this->travelTo('2026-12-31 18:00');
        $this->switchTo('foreman');
        $all = ['Hamı üçün “Gəlib” seçilib.', '“Gəlib” seçilmiş adamları yoxlayın: gəlməyəni və yarım gün işləyəni dəyişin.', 'Kim işləyibsə, onu qeyd edin.', '“Neçə nəfər gəlib?” xanasına sayı yazın.', 'onra aşağıda “Günü yadda saxla” düyməsini basın.', 'Səhv varsa, dəyişin və yenidən yadda saxlayın.'];
        [$everybody, $some, $whoever, $number, $button, $again] = $all;
        $asks = function (?string $day = null) use ($all): array {
            $page = $this->said($this->get($this->day($day))->assertOk());

            return array_values(array_filter($all, fn (string $text) => str_contains($page, $text)));
        };
        $crew = $this->crew();
        $this->assertSame([$number, $button], $asks());
        $vaqif = $this->works('Vaqif');
        $this->assertSame([$some, $number, $button], $asks());
        $crew->delete();
        $this->assertSame([$everybody, $button], $asks());
        // One is ill, and then the other one was in another project.
        DayOff::create(['kind' => 'illness', 'starts_on' => '2026-12-31', 'ends_on' => '2026-12-31', 'performer_id' => $this->works('Rauf')->performer_id, 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
        $this->assertSame([$some, $button], $asks());
        $this->get($this->day())->assertSee('Xəstədir')->assertDontSee('31.12.2026 – 31.12.2026');
        $this->mark($vaqif->performer, '2026-12-31', project: $this->bridge());
        $this->assertSame([$whoever, $button], $asks());
        $this->mark($vaqif, '2026-12-30');
        $this->assertSame([$again], $asks('2026-12-30'));
        $this->get($this->day('2026-12-30'))->assertSee('Hələ qeyd olunmayıb: Rauf. Onu da qeyd edin və günü yadda saxlayın.');
        $this->works('Tural');
        $this->get($this->day('2026-12-30'))->assertSee('Hələ qeyd olunmayıb: Rauf, Tural. Onları da qeyd edin və günü yadda saxlayın.');
        // The month is paid. Somebody new can still be written, but of those on the list nothing changes.
        $this->assertSame(3, $this->confirmSalaries('2026-12-01', unmarkedWorked: true)->done);
        foreach (['2026-12-30' => 'Yadda saxlanılıb: 1 nəfər gəlib.', '2026-12-29' => 'Bu gün üçün hələ heç kim qeyd olunmayıb.', '2026-12-27' => 'Bazar günüdür.'] as $day => $text) {
            $this->assertSame([], $asks($day), $day);
            $this->get($this->day($day))->assertSee($text)->assertSee('Günü yadda saxla');
        }
    }

    /** One man, one day, in all projects together. The page says that he was elsewhere, but not where. */
    public function test_a_man_is_not_in_two_places(): void
    {
        foreach ([$this->project, $bridge = $this->bridge()] as $project) {
            $this->works('Elşən', project: $project);
            $this->crew(project: $project);
        }
        $this->save(['Rəşadın dəstəsi' => '6'], project: $bridge)->assertSessionHasNoErrors();
        $this->assertSame(['Elşən' => '', 'Rəşadın dəstəsi' => ''], $this->shown($this->get($this->day())->assertSee('Bu gün başqa layihədə qeyd olunub')->assertDontSee('Körpü')));
        $id = $this->performerId('Elşən');
        $this->save(['Elşən' => '0.5'])->assertSessionHasErrors(["rows.{$id}" => 'Bu gün başqa layihədə qeyd olunub. Burada da yazmaq olmaz. Burada işləyibsə, layihə rəhbəri o biri layihədəki qeydi dəyişməlidir. Hələlik burada “Qeyd etmə” seçin.']);
        // Of a crew some may be here and some there.
        $this->save(['Elşən' => '0', 'Rəşadın dəstəsi' => '3'])->assertSessionHasNoErrors();
        $this->assertSame([['Elşən' => '0', 'Rəşadın dəstəsi' => '3 nəfər'], 3], [$this->marks(), Attendance::present($this->project->id, today())]);
        // Half a day there leaves half a day for this project.
        $this->save(['Elşən' => '0.5'], project: $bridge)->assertSessionHasNoErrors();
        $this->assertSame('0', $this->shown($this->get($this->day())->assertSee('Bu gün başqa layihədə yarım gün qeyd olunub'))['Elşən']);
        $this->save(['Elşən' => '1'])->assertSessionHasErrors(["rows.{$id}" => 'Bu gün başqa layihədə yarım gün qeyd olunub. Burada ən çox “Yarım gün” yazmaq olar.']);
        $this->save(['Elşən' => '0.5'])->assertSessionHasNoErrors();
        $this->assertSame(['0.50', '0.50'], Mark::where('performer_id', $id)->pluck('share')->all());
        // Whoever was not there may be here the whole day, and nobody thinks that he was elsewhere.
        $this->save(['Elşən' => '0'], day: '2026-12-26', project: $bridge);
        $this->assertSame('1', $this->shown($this->get($this->day('2026-12-26'))->assertDontSee('Bu gün başqa layihədə'))['Elşən']);
    }

    /** Today and the days before, but nobody can have come tomorrow. */
    public function test_other_days(): void
    {
        $this->works('Elşən', ['starts_on' => '2026-12-26']);
        $page = $this->switchTo('foreman')->get($this->day('2026-12-26'))->assertSee('26.12.2026, şənbə')->assertSee('Bu, keçmiş gündür.')->assertDontSee('Bu gün, ');
        $this->assertSame(['Elşən' => '1'], $this->shown($page));
        $this->save(['Elşən' => '0.5'], day: '2026-12-26')->assertRedirect($this->day('2026-12-26'))->assertSessionHas('success', '26.12.2026 yadda saxlanıldı: 1 nəfər gəlib.');
        $this->assertSame([['Elşən' => '0.5'], []], [$this->marks('2026-12-26'), $this->marks()]);
        // Before his first day he is in no list.
        $this->assertSame([], $this->shown($this->get($this->day('2026-12-25'))->assertSee('Siyahıda heç kim yoxdur')));
        $form = ['form_key' => $this->key(), 'rows' => [$this->performerId('Elşən') => '1']];
        foreach (['2026-12-29' => 'Bu gün hələ gəlməyib.', '2026-02-30' => 'Tarix düzgün deyil.', '26.12.2026' => 'Tarix düzgün deyil.', '1026-12-26' => 'Tarixi yoxlayın: ili dörd rəqəmlə yazın.'] as $day => $refusal) {
            $this->get($this->day($day))->assertOk()->assertSee($refusal)->assertDontSee('Günü yadda saxla');
            $this->post($this->day($day), $form)->assertSessionHasErrors(['gun' => $refusal]);
        }
        $this->assertSame(1, Mark::count());
        // The page was opened before midnight: the day that stood on it is saved.
        $path = $this->pageOf($this->get($this->day()));
        $address = $path->query('//form[@method="post"][.//input[@name="version"]]')->item(0)->getAttribute('action');
        $this->travelTo('2026-12-29 00:10');
        $this->post($address, $form)->assertSessionHasErrors('project');
        $this->post($address, [...$form, 'version' => $this->versionOf($this->day('2026-12-28'))])->assertSessionHas('success', '28.12.2026 yadda saxlanıldı: 1 nəfər gəlib.');
        $this->assertSame([['Elşən' => '1'], []], [$this->marks('2026-12-28'), $this->marks('2026-12-29')]);
    }

    /** "Siyahıda yoxdur": somebody at the gate whom nobody has written down. He is on the list at once, and how he is paid is said later. */
    public function test_somebody_new_at_the_gate(): void
    {
        $this->switchTo('foreman')->get($this->day())->assertSee('Siyahıda heç kim yoxdur')->assertSee('Gələn adamı “Siyahıda yoxdur” düyməsi ilə yazın.')->assertSee('id="yeni" style="margin-top:20px"  open', false);
        // Without a name there is nothing to save.
        $this->save()->assertSessionHasErrors(['name' => 'Gələn adamın adını yazın.']);
        $this->save(typed: ['phone' => '050 123 45 67'])->assertSessionHasErrors(['name' => 'Adını yazın.']);
        $this->save(typed: ['name' => 'Elşən Məmmədov', 'phone' => '050 123 45 67'])->assertSessionHas('success', '28.12.2026 yadda saxlanıldı: 1 nəfər gəlib. Siyahıya yazıldı: Elşən Məmmədov.');
        $deal = Deal::with('performer')->sole();
        $this->assertSame(['Elşən Məmmədov', '050 123 45 67', 'person', null, '28.12.2026', null, $this->people['foreman']->id, $this->people['foreman']->id], [$deal->performer->name, $deal->performer->phone, $deal->performer->kind, $deal->kind, $deal->starts_on->format('d.m.Y'), $deal->ends_on, $deal->responsible_id, $deal->user_id]);
        $this->assertSame(['Elşən Məmmədov' => '1'], $this->marks());
        $this->assertSame(['Ərazidə yazıldı: Elşən Məmmədov, 28.12.2026 tarixindən', 'Davamiyyət yazıldı, 28.12.2026: 1 nəfər gəlib'], LogEntry::orderByDesc('id')->take(2)->pluck('text')->reverse()->values()->all());
        // The foreman does not write terms, so he gets no link to them. The project manager does.
        $this->get($this->day())->assertSee('Şərtlər yazılmayıb')->assertDontSee('Şərtləri yaz');
        $this->switchTo('manager')->get($this->day())->assertSee(route('deals.edit', $deal->id));
        // A crew comes with so many people, and together with the others.
        $this->save(['Elşən Məmmədov' => '0.5'], ['name' => 'Rəşadın dəstəsi', 'performer_kind' => 'crew'], who: 'manager')->assertSessionHasErrors(['came' => 'Rəşadın dəstəsi: neçə nəfər gəlib? Yazın.']);
        $this->save(['Elşən Məmmədov' => '0.5'], ['name' => 'Rəşadın dəstəsi', 'came' => '5'], who: 'manager')->assertSessionHasErrors(['came' => 'Rəşadın dəstəsi bir nəfərdir. Briqadadırsa, “Kimdir?” xanasında “Briqada” seçin.']);
        $this->assertSame([['Elşən Məmmədov' => '1'], 1, 1], [$this->marks(), Performer::count(), Deal::count()]);
        // An answer to a question that nobody has asked is no mistake: the page would have no place to show it.
        $this->post($this->day('2026-12-28'), ['form_key' => $this->key(), 'version' => $this->versionOf($this->day()), 'rows' => [$deal->performer_id => '0.5'], 'name' => 'Rəşadın dəstəsi', 'performer_kind' => 'crew', 'came' => '5', 'same' => str_repeat('x', 40)])->assertSessionHasNoErrors();
        $this->assertSame([['Elşən Məmmədov' => '0.5', 'Rəşadın dəstəsi' => '5 nəfər'], null], [$this->marks(), Deal::latest('id')->value('responsible_id')]);
        $this->assertSame('Davamiyyət dəyişdirildi, 28.12.2026: Elşən Məmmədov: Gəlib → Yarım gün', LogEntry::latest('id')->value('text'));
        // Whoever writes his terms fills in these.
        $this->deal('Elşən Məmmədov', 'day', '35');
        $this->assertSame([2, 'day'], [Deal::count(), $deal->refresh()->kind]);
    }

    /** The same man is not written twice: neither by the second press of the button, nor by "back", nor because he works in another project. */
    public function test_somebody_who_is_known_already(): void
    {
        $url = $this->switchTo('foreman')->day();
        $form = ['form_key' => $this->key(), 'version' => $this->versionOf($url), 'name' => 'Rauf Həsənov', 'phone' => '055 111 22 33', 'performer_kind' => 'person'];
        $address = $this->day('2026-12-28');
        foreach ([1, 2] as $press) {
            $this->post($address, $form)->assertSessionHasNoErrors()->assertSessionHas('success');
        }
        $this->assertSame([1, 1, 1], [Performer::count(), Deal::count(), Mark::count()]);
        // "Back" in the browser: the same page with the same key, and another man in it.
        $this->post($address, [...$form, 'name' => 'Tural', 'phone' => '', 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $this->assertSame([2, 2, 2], [Performer::count(), Deal::count(), Mark::count()]);
        // He is on this list, so he is marked there.
        $this->save(typed: ['name' => 'Kiminsə adı', 'phone' => '+994 55 111-22-33'])->assertSessionHasErrors(['name' => 'Rauf Həsənov bu siyahıda artıq var. Onu yuxarıda qeyd edin, burada isə adını, telefonunu və sayı silin.']);
        // In another project he is not, and his card is taken by his phone. By his name alone the page asks.
        $bridge = $this->bridge();
        $this->save(typed: ['name' => 'Rauf', 'phone' => '0551112233'], day: '2026-12-26', project: $bridge)->assertSessionHas('success', '26.12.2026 yadda saxlanıldı: 1 nəfər gəlib. Siyahıdakı kart götürüldü: Rauf Həsənov, usta, 055 111 22 33.');
        $this->assertSame([2, 3], [Performer::count(), Deal::count()]);
        $typed = ['name' => 'TURAL', 'performer_kind' => 'person'];
        $asked = $this->save(['Rauf Həsənov' => '0.5'], $typed, '2026-12-26', project: $bridge, looks: true)->assertOk()->assertSee('Bu həmin adamdır?')->assertSee('Siyahıda bu adla artıq var. Həmin adamdırsa, “Bəli” seçin, başqadırsa, “Xeyr”.')->assertSee('value="TURAL"', false);
        // What was chosen for the others stands there as it was, and the cursor waits at the question.
        $this->assertSame([['Rauf Həsənov' => '0.5'], 'same'], [$this->shown($asked), $this->pageOf($asked)->query('//*[@autofocus]')->item(0)->getAttribute('name')]);
        $tural = $this->performerId('Tural');
        $asks = fn (string $same) => $this->post($this->day('2026-12-26', $bridge), ['form_key' => $this->key(), 'version' => $this->versionOf($this->day('2026-12-26', $bridge)), 'rows' => [$this->performerId('Rauf Həsənov') => '0.5'], 'same' => $same, ...$typed]);
        $asks((string) $tural)->assertSessionHasNoErrors();
        $this->assertSame([2, ['Rauf Həsənov' => '0.5', 'Tural' => '1']], [Performer::count(), $this->marks('2026-12-26', $bridge)]);
        $asks('other')->assertSessionHasNoErrors();
        $this->assertSame([3, 3], [Performer::count(), Mark::where('project_id', $bridge->id)->count()]);
    }

    /** He was written down on Monday, and then it turns out that he had come on Saturday: these are the same terms, and they begin earlier. */
    public function test_somebody_who_came_earlier_than_it_was_written(): void
    {
        $gate = $this->arrived('Elşən', '2026-12-28');
        $this->save(typed: ['name' => 'Elşən'], day: '2026-12-26')->assertSessionHasErrors('same');
        $form = fn (string $day, string $name) => ['form_key' => $this->key(), 'version' => $this->versionOf($this->day($day)), 'name' => $name, 'same' => (string) $this->performerId($name)];
        $this->post($this->day('2026-12-26'), $form('2026-12-26', 'Elşən'))->assertSessionHasNoErrors();
        $this->assertSame([1, '26.12.2026', ['Elşən' => '1'], ['Elşən' => '1']], [Deal::count(), $gate->refresh()->starts_on->format('d.m.Y'), $this->marks('2026-12-26'), $this->marks()]);
        // Terms that somebody has filled in begin on the day that stands in them. The days before get terms of their own, and those end when the others begin.
        $terms = $this->works('Rauf', ['starts_on' => '2026-12-28']);
        $this->switchTo('foreman')->post($this->day('2026-12-25'), $form('2026-12-25', 'Rauf'))->assertSessionHasNoErrors();
        $this->assertSame([['28.12.2026', null], ['25.12.2026', '27.12.2026']], Deal::where('performer_id', $terms->performer_id)->orderBy('id')->get()->map(fn (Deal $deal) => [$deal->starts_on->format('d.m.Y'), $deal->ends_on?->format('d.m.Y')])->all());
    }

    /** "İşdən çıxıb": his last day is written, and not before the last day on which he worked. What was chosen for the others is not lost. */
    public function test_somebody_has_left(): void
    {
        [$elshan, $rauf] = [$this->works('Elşən'), $this->works('Rauf')];
        $this->save(day: '2026-12-26');
        $leave = fn (array $typed, bool $looks = false) => $this->switchTo('foreman')->press($this->day(), 'Bəli, çıxıb', $typed, $looks);
        $id = $elshan->performer_id;
        $leave([])->assertSessionHasErrors(['left_id' => 'Kim çıxıb? Siyahıdan seçin.']);
        $leave(['left_id' => (string) $id, 'left_on' => ''])->assertSessionHasErrors(['left_on' => 'Son iş gününü yazın.']);
        $leave(['left_id' => (string) $id, 'left_on' => '2026-12-29'])->assertSessionHasErrors(['left_on' => 'Bu gün hələ gəlməyib. Son iş gününü yazın.']);
        // The refusal names the day, and the page comes back as it was.
        $page = $leave(['left_id' => (string) $id, 'left_on' => '2026-12-25', "rows[{$rauf->performer_id}]" => '0.5'], looks: true)->assertSee('Elşən 26.12.2026 tarixində ərazidə qeyd olunub. İşləyibsə, son günü düzəldin. İşləməyibsə, aşağıda işarə qoyun.')->assertSee('id="getdi" style="margin-top:20px"  open', false);
        // It stands far down on the page, so the cursor waits there.
        $this->assertSame('left_on', $this->pageOf($page)->query('//*[@autofocus]')->item(0)->getAttribute('name'));
        $this->assertSame([['Elşən' => '1', 'Rauf' => '0.5'], null], [$this->shown($page), $elshan->refresh()->ends_on]);
        // Whoever has chosen him there and then saves the day would think that he has left.
        $this->save(typed: ['left_id' => (string) $id])->assertSessionHasErrors(['left_id' => 'Çıxıbsa, “Bəli, çıxıb” düyməsini basın. Çıxmayıbsa, burada “Seçin” saxlayın.']);
        $this->assertSame([], $this->marks());
        $page = $leave(['left_id' => (string) $id, 'left_on' => '2026-12-26', "rows[{$rauf->performer_id}]" => '0.5'], looks: true)->assertSee('İşdən çıxıb: Elşən, son iş günü 26.12.2026.');
        $this->assertSame([['Rauf' => '0.5'], '26.12.2026', []], [$this->shown($page), $elshan->refresh()->ends_on->format('d.m.Y'), $this->marks()]);
        // Pressed twice, or by two people: he has left already.
        $form = ['form_key' => $this->key(), 'action' => 'left', 'left_id' => (string) $id, 'left_on' => '2026-12-26'];
        $this->post($this->day('2026-12-28'), $form)->assertSessionHas('warning', 'Elşən artıq işdən çıxıb.');
        // Somebody of another project is not of this one.
        foreach ([(string) $this->works('Tural', project: $this->bridge())->performer_id, '99999', str_repeat('9', 16), str_repeat('9', 30), 'Tural'] as $stranger) {
            $this->post($this->day('2026-12-28'), [...$form, 'left_id' => $stranger])->assertSessionHasErrors(['left_id' => 'Siyahıdan seçin.']);
        }
        // He has come back: at the gate he gets new terms, and the old ones stay as they ended.
        $this->save(typed: ['name' => 'Elşən', 'phone' => ''])->assertSessionHasErrors('same');
        $this->post($this->day('2026-12-28'), ['form_key' => $this->key(), 'version' => $this->versionOf($this->day()), 'name' => 'Elşən', 'same' => (string) $id])->assertSessionHasNoErrors();
        $this->assertSame([['month', '26.12.2026'], [null, null]], Deal::where('performer_id', $id)->where('project_id', $this->project->id)->orderBy('id')->get()->map(fn (Deal $deal) => [$deal->kind, $deal->ends_on?->format('d.m.Y')])->all());
    }

    /** What has been paid for does not change any more, until the pay is cancelled. A confirmed salary closes its days in other projects as well: otherwise they would be paid twice. */
    public function test_days_that_are_paid(): void
    {
        $this->travelTo('2026-12-31 18:00');
        $bridge = $this->bridge();
        $here = ['Vaqif' => $this->works('Vaqif'), 'Rauf' => $this->works('Rauf', ['month_rule' => 'calendar']), 'Tural' => $this->works('Tural', kind: 'day'), 'Elşən' => $this->works('Elşən')];
        foreach ($here as $name => $deal) {
            $this->deal($name, 'fixed', '900', more: ['starts_on' => '2026-12-01'], project: $bridge);
            $this->mark($deal, '2026-12-01', '2026-12-30');
        }
        $this->mark($here['Tural'], '2026-12-29', share: '0');
        // Three are confirmed. Elşən has no mark on the last day, and so he waits.
        $this->mark($here['Vaqif'], '2026-12-31');
        $this->mark($here['Rauf'], '2026-12-31');
        $this->assertSame(3, $this->confirmSalaries('2026-12-01')->done);
        $this->switchTo('foreman');
        $this->assertSame(['Elşən' => '1', 'Rauf' => 'Gəlib', 'Tural' => 'Gəlib', 'Vaqif' => 'Gəlib'], $this->shown($this->get($this->day('2026-12-30'))->assertSee('Bu günün haqqı hesablanıb, qeyd dəyişmir. Səhvdirsə, layihə rəhbərinə deyin.')));
        $this->switchTo('manager')->get($this->day('2026-12-30'))->assertSee('Səhvdirsə, əvvəlcə hesablamanı ləğv edin.');
        $this->switchTo('foreman');
        // By the day only what was paid is closed: a day on which he was away may turn out to be another one.
        $this->assertSame(['Rauf' => 'Gəlib', 'Tural' => '0', 'Vaqif' => 'Gəlib'], array_diff_key($this->shown($this->day('2026-12-29')), ['Elşən' => 0]));
        $this->assertSame(['Elşən' => '1', 'Rauf' => 'Gəlib', 'Tural' => '1', 'Vaqif' => 'Gəlib'], $this->shown());
        // Of the month of Vaqif every day is closed there, too. By the calendar nobody looks at the marks, and so Rauf can be marked there.
        $page = $this->get($this->day('2026-12-20', $bridge))->assertSee('Bu gün üçün başqa layihədə maaşı təsdiqlənib, qeyd dəyişmir.')->assertDontSee($this->project->name);
        $this->assertSame(['Elşən' => '', 'Rauf' => '', 'Tural' => '', 'Vaqif' => 'Qeyd olunmayıb'], $this->shown($page));
        $id = $here['Vaqif']->performer_id;
        $form = fn (array $more, string $day, ?Project $project = null) => ['form_key' => $this->key(), 'version' => $this->versionOf($this->day($day, $project)), ...$more];
        $this->post($this->day('2026-12-20', $bridge), $form(['rows' => [$id => '1']], '2026-12-20', $bridge))->assertSessionHasErrors(["rows.{$id}" => 'Bu gün üçün başqa layihədə maaşı təsdiqlənib, qeyd dəyişmir.']);
        $this->post($this->day('2026-12-30'), $form(['rows' => [$id => '0']], '2026-12-30'))->assertSessionHasErrors(["rows.{$id}" => 'Bu günün haqqı hesablanıb, qeyd dəyişmir.']);
        $this->assertSame([0, '1.00'], [Mark::where('project_id', $bridge->id)->count(), Mark::where('performer_id', $id)->latest('work_date')->first()->share]);
        // Somebody whom nobody has on the list came on a day that is paid already.
        $this->post($this->day('2026-12-20', $bridge), $form(['rows' => [$here['Rauf']->performer_id => '1']], '2026-12-20', $bridge))->assertSessionHasNoErrors();
        app(Accruing::class)->cancel(Accrual::where('deal_id', $here['Vaqif']->id)->sole(), $this->people['manager'], 'Bir gün səhvdir');
        $this->assertSame('1', $this->shown($this->switchTo('foreman')->day('2026-12-30'))['Vaqif']);
        $this->save(['Vaqif' => '0'], day: '2026-12-30')->assertSessionHasNoErrors();
        $this->assertSame('0', $this->marks('2026-12-30')['Vaqif']);
    }

    /** Two people have the page open. The second one sees what the first one has written, his own choices stay, and he presses once more. */
    public function test_two_people_write_down_the_same_day(): void
    {
        foreach (['Elşən', 'Rauf', 'Tural'] as $name) {
            $this->works($name);
        }
        $old = $this->switchTo('foreman')->versionOf($this->day());
        [$elshan, $rauf, $tural] = array_map($this->performerId(...), ['Elşən', 'Rauf', 'Tural']);
        $form = ['form_key' => $this->key(), 'version' => $old, 'rows' => [$elshan => '1', $rauf => '0.5', $tural => '1']];
        $this->save(['Elşən' => '0'], ['name' => 'Zaur'], who: 'manager')->assertSessionHasNoErrors();
        $page = $this->switchTo('foreman')->from($this->day())->followingRedirects()->post($this->day('2026-12-28'), $form)->assertSee('Siz qeyd edərkən bu günün siyahısı dəyişib.');
        $this->assertSame(['Elşən' => '1', 'Rauf' => '0.5', 'Tural' => '1', 'Zaur' => '1'], $this->shown($page));
        $manager = $this->people['manager']->full_name;
        $page->assertSee("İndi yazılıb: Gəlməyib ({$manager})")->assertSee("İndi yazılıb: Gəlib ({$manager})");
        $this->assertSame(2, substr_count($page->getContent(), 'İndi yazılıb:'));
        $this->assertSame(['Elşən' => '0', 'Rauf' => '1', 'Tural' => '1', 'Zaur' => '1'], $this->marks());
        // He has seen it, and now it is his word.
        $version = $this->pageOf($page)->query('//input[@name="version"]')->item(0)->getAttribute('value');
        $this->assertNotSame($old, $version);
        $this->post($this->day('2026-12-28'), [...$form, 'version' => $version])->assertSessionHasNoErrors();
        $this->assertSame(['Elşən' => '1', 'Rauf' => '0.5', 'Tural' => '1', 'Zaur' => '1'], $this->marks());
        // Whoever wanted the same as the colleague is told nothing.
        $this->post($this->day('2026-12-28'), $form)->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    /** A number was mistyped, and in the meantime a colleague has made one person of the crew, or taken it off the list. Its box is gone, so the top of the page says why nothing was saved. */
    public function test_a_mistake_in_a_box_that_is_gone(): void
    {
        $this->works('Elşən');
        $crew = $this->crew();
        $form = fn () => ['form_key' => $this->key(), 'version' => $this->switchTo('foreman')->versionOf($this->day()), 'rows' => [$this->performerId('Elşən') => '0.5'], 'people' => [$crew->performer_id => 'altı']];
        $send = fn (array $form) => $this->from($this->day())->followingRedirects()->post($this->day('2026-12-28'), $form)->assertOk();
        $send($form())->assertSee('Tam rəqəm yazın. Məsələn: 6')->assertDontSee('Siz qeyd edərkən bu günün siyahısı dəyişib.');
        foreach ([fn () => $crew->performer->update(['kind' => 'person']), fn () => $crew->delete()] as $change) {
            $old = $form();
            $change();
            $this->assertSame('0.5', $this->shown($send($old)->assertSee('Siz qeyd edərkən bu günün siyahısı dəyişib.'))['Elşən']);
            $this->assertSame([], $this->marks());
        }
    }

    /** Somebody is marked while a colleague takes him off the list, or makes one person of a crew. Nothing can be written about him, and whoever has marked him must not think that it was. */
    public function test_an_answer_in_a_box_that_is_gone(): void
    {
        [$elshan, $rauf, $crew] = [$this->works('Elşən'), $this->works('Rauf'), $this->crew()];
        $this->save(['Rauf' => '0'])->assertSessionHasNoErrors();
        $send = function (array $chosen, callable $meanwhile) use ($elshan): TestResponse {
            $form = ['form_key' => $this->key(), 'version' => $this->switchTo('foreman')->versionOf($this->day()), 'rows' => [$elshan->performer_id => '1'] + ($chosen['rows'] ?? []), 'people' => $chosen['people'] ?? []];
            $meanwhile();

            return $this->switchTo('foreman')->from($this->day())->followingRedirects()->post($this->day('2026-12-28'), $form)->assertOk();
        };
        $changed = 'Siz qeyd edərkən bu günün siyahısı dəyişib.';
        $page = $send(['rows' => [$rauf->performer_id => '1']], fn () => $this->leave($rauf, '2026-12-26', 'manager')->assertSessionHasNoErrors())->assertSee($changed)->assertDontSee('yadda saxlanıldı');
        $this->assertSame(['Elşən' => '1', 'Rəşadın dəstəsi' => ''], $this->shown($page));
        $page = $send(['people' => [$crew->performer_id => '6']], fn () => $crew->performer->update(['kind' => 'person']))->assertSee($changed)->assertDontSee('yadda saxlanıldı');
        $this->assertSame(['Elşən' => '1', 'Rəşadın dəstəsi' => '1'], $this->shown($page));
        // Nothing was chosen about whoever is gone: then there is nothing to tell.
        $send(['rows' => [$crew->performer_id => '']], fn () => $crew->delete())->assertSee('28.12.2026 yadda saxlanıldı: 1 nəfər gəlib.');
        $this->assertSame(['Elşən' => '1', 'Rauf' => '0'], $this->marks());
    }

    /** The estimator and finance see who came, and change nothing. In a closed project nobody does. */
    public function test_who_sees_the_day_and_who_marks_it(): void
    {
        $id = $this->works('Elşən')->performer_id;
        $this->works('Rauf');
        $form = fn () => ['form_key' => $this->key(), 'version' => $this->versionOf($this->day()), 'rows' => [$id => '0.5']];
        foreach (['estimator', 'finance'] as $who) {
            $this->assertSame(['Elşən' => 'Qeyd olunmayıb', 'Rauf' => 'Qeyd olunmayıb'], $this->shown($this->switchTo($who)->get($this->day())->assertSee('Bu gün üçün hələ heç kim qeyd olunmayıb.')->assertDontSee('Günü yadda saxla')->assertDontSee('Bəli, çıxıb')->assertDontSee('Siyahıda yoxdur')));
            $this->post($this->day('2026-12-28'), ['form_key' => $this->key(), 'rows' => [$id => '0.5']])->assertForbidden();
        }
        foreach (['buyer', 'storekeeper', 'customer'] as $who) {
            $this->switchTo($who)->get($this->day())->assertForbidden();
            $this->post($this->day('2026-12-28'), ['form_key' => $this->key(), 'rows' => [$id => '0.5']])->assertForbidden();
        }
        $this->assertSame(0, Mark::count());
        foreach (['foreman', 'manager', 'director'] as $at => $who) {
            $day = Carbon::parse('2026-12-28')->subDays($at)->format('Y-m-d');
            $this->save(['Elşən' => '0.5'], day: $day, who: $who)->assertSessionHasNoErrors();
            $this->assertSame('0.5', $this->marks($day)['Elşən']);
        }
        $this->assertSame(['Elşən' => 'Yarım gün', 'Rauf' => 'Gəlib'], $this->shown($this->switchTo('finance')->get($this->day())->assertSee('Yadda saxlanılıb: 2 nəfər gəlib.')));
        // What the day says about somebody who was not marked, whoever looks.
        $this->works('Tural');
        $this->switchTo('foreman')->get($this->day())->assertSee('Hələ qeyd olunmayıb: Tural. Onu da qeyd edin və günü yadda saxlayın.');
        $this->switchTo('finance')->get($this->day())->assertSee('Hələ qeyd olunmayıb: Tural.')->assertDontSee('da qeyd edin');
        // Another project: only his own.
        $bridge = $this->makeProject('Körpü');
        $this->switchTo('foreman')->get($this->day(project: $bridge))->assertNotFound();
        $this->post($this->day('2026-12-28', $bridge), $form())->assertNotFound();
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertSame(['Elşən' => 'Yarım gün', 'Rauf' => 'Gəlib', 'Tural' => 'Qeyd olunmayıb'], $this->shown($this->switchTo('foreman')->get($this->day())->assertDontSee('Günü yadda saxla')->assertDontSee('Hələ qeyd olunmayıb:')));
        $this->post($this->day('2026-12-28'), ['form_key' => $this->key(), 'rows' => [$id => '1']])->assertRedirect(route('projects.show', $this->project->id))->assertSessionHas('warning', Project::CLOSED);
        $this->assertSame('0.5', $this->marks()['Elşən']);
    }

    /** However many people there are, the page and the button ask the database the same number of times. */
    public function test_a_long_list_asks_the_database_a_few_times(): void
    {
        $count = function (callable $work): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $work();

            return count(DB::getQueryLog());
        };
        $asked = [];
        $many = function (int $from, int $to) {
            foreach (range($from, $to) as $at) {
                $deal = $this->deal("Usta {$at}", $at % 2 ? 'month' : 'day', '100', more: ['starts_on' => '2026-12-01', ...$at % 3 ? [] : ['performer_kind' => 'crew', 'nov' => 'gunluk']]);
                $this->mark($deal, '2026-12-26', people: $deal->performer->isPerson() ? null : 4);
            }
        };
        foreach ([[1, 3], [4, 15]] as $at => [$from, $to]) {
            $many($from, $to);
            $day = ['2026-12-28', '2026-12-25'][$at];
            $url = $this->switchTo('foreman')->day($day);
            $version = $this->versionOf($url);
            $rows = DB::table('performers')->where('kind', 'person')->pluck('id')->mapWithKeys(fn (int $id) => [$id => '1'])->all();
            $people = DB::table('performers')->where('kind', 'crew')->pluck('id')->mapWithKeys(fn (int $id) => [$id => '5'])->all();
            $asked[] = [$count(fn () => $this->get($url)->assertOk()), $count(fn () => $this->post($url, ['form_key' => $this->key(), 'version' => $version, 'rows' => $rows, 'people' => $people])->assertSessionHasNoErrors())];
        }
        $this->assertSame($asked[0], $asked[1]);
        $this->assertSame([3, 15], [Mark::where('work_date', Carbon::parse('2026-12-28'))->count(), Mark::where('work_date', Carbon::parse('2026-12-25'))->count()]);
        $this->assertLessThan(20, $asked[0][0]);
    }

    /** Under the daily report the page of the project says how many came today, and leads to the day. */
    public function test_the_page_of_the_project_leads_to_the_day(): void
    {
        $this->works('Elşən');
        $page = fn (string $who) => $this->switchTo($who)->get(route('projects.show', $this->project->id))->assertOk();
        $page('foreman')->assertSeeInOrder(['Gündəlik hesabatlar', 'Kim gəlib?'])->assertSee('href="'.$this->day().'"', false)->assertDontSee('bu gün 1 nəfər');
        $this->save();
        $page('foreman')->assertSee('bu gün 1 nəfər');
        $page('estimator')->assertSee('bu gün 1 nəfər');
        foreach (['buyer', 'storekeeper'] as $who) {
            $page($who)->assertDontSee('Kim gəlib?')->assertDontSee('bu gün 1 nəfər');
        }
        // Yesterday is over.
        $this->travelTo('2026-12-29 08:30');
        $page('foreman')->assertDontSee('bu gün 1 nəfər');
    }

    /** "Neçə nəfər işləyib?" stands there already: those who came, without those whom other reports of the day speak of. */
    public function test_a_report_knows_how_many_came(): void
    {
        $this->works('Elşən');
        $this->crew();
        $box = function (string $url): array {
            $path = $this->pageOf($this->switchTo('foreman')->get($url));
            $input = $path->query('//input[@name="workers"]')->item(0);

            return [$input->getAttribute('value'), trim($path->query('following-sibling::div[@class="hint"]', $input)->item(0)->textContent)];
        };
        $new = route('reports.create', $this->project->id);
        $this->assertSame(['', '28.12.2026 üçün davamiyyət hələ yazılmayıb.'], $box($new));
        // Nothing more is asked than before: a report is written without it.
        $first = $this->report(more: ['workers' => 5]);
        $this->get(route('reports.show', $first->id))->assertSee('hələ yazılmayıb')->assertSee(route('attendance', [$this->project->id, 'gun' => '2026-12-28']));
        $this->save(['Rəşadın dəstəsi' => '8']);
        $this->get(route('reports.show', $first->id))->assertSeeInOrder(['İşçi sayı', '5', 'Davamiyyətdə', '9 nəfər', 'bütün layihə üzrə']);
        $this->assertSame(['4', 'Davamiyyətdə 28.12.2026 üçün: 9 nəfər. Başqa hesabatlarda yazılıb: 5.'], $box($new));
        // What somebody has written himself stays, and the same number needs no explanation.
        $this->assertSame(['5', 'Davamiyyətdə 28.12.2026 üçün: 9 nəfər.'], $box(route('reports.edit', $first->id)));
        $this->press(route('reports.edit', $first->id), 'Yadda saxla', ['workers' => '9'])->assertSessionHasNoErrors();
        $this->get(route('reports.show', $first->id))->assertSee('9 nəfər')->assertDontSee('bütün layihə üzrə');
        // More than came is no less than nobody.
        $this->press(route('reports.edit', $first->id), 'Yadda saxla', ['workers' => '12'])->assertSessionHasNoErrors();
        $this->assertSame(['0', 'Davamiyyətdə 28.12.2026 üçün: 9 nəfər. Başqa hesabatlarda yazılıb: 12.'], $box($new));
        // A correction speaks of the same people. It counts instead of the old report once it is approved.
        $first->refresh()->forceFill(['status' => 'approved', 'workers' => 5])->save();
        $second = DailyReport::create([...$first->only(['project_id', 'site_id', 'user_id', 'weather']), 'work_date' => '2026-12-28', 'workers' => 3, 'corrects_id' => $first->id, 'correction_reason' => 'Səhv', 'form_key' => $this->key()]);
        $this->assertSame('4', $box($new)[0]);
        $second->forceFill(['status' => 'approved'])->save();
        $this->assertSame('6', $box($new)[0]);
        // Yesterday's reports and those of other projects are not of this day.
        DailyReport::create([...$first->only(['project_id', 'site_id', 'user_id', 'weather']), 'work_date' => '2026-12-26', 'workers' => 2, 'form_key' => $this->key()]);
        $this->assertSame('6', $box($new)[0]);
    }

    /** Where nobody works on terms, nobody keeps the attendance either, and the report does not ask for it day after day. */
    public function test_a_report_asks_for_the_attendance_only_where_somebody_works_on_terms(): void
    {
        $report = $this->report(more: ['workers' => 5]);
        $speaks = fn (): array => array_map(fn (string $url) => str_contains($this->get($url)->assertOk()->getContent(), 'avamiyyət'), [route('reports.create', $this->project->id), route('reports.show', $report->id)]);
        $this->works('Tural', project: $this->bridge());
        $this->switchTo('foreman');
        $this->assertSame([false, false], $speaks());
        // Terms that begin tomorrow, and those that ended yesterday, are none of today.
        $deal = $this->works('Elşən', ['starts_on' => '2026-12-29']);
        $this->switchTo('foreman');
        $this->assertSame([false, false], $speaks());
        $deal->update(['starts_on' => '2026-12-28']);
        $this->assertSame([true, true], $speaks());
        $deal->update(['starts_on' => '2026-12-01', 'ends_on' => '2026-12-27']);
        $this->assertSame([false, false], $speaks());
        // Whoever was marked was there, whatever became of his terms.
        $this->mark($deal, '2026-12-28');
        $this->assertSame([true, true], $speaks());
    }

    /** The voice assistant says what the page shows: first of all who did not come. */
    public function test_the_assistant_says_who_came(): void
    {
        $this->allow('manager', 'foreman');
        $page = fn (string $day) => "\n\nSəhifə: ".route('attendance', [$this->project->id, 'gun' => $day]);
        $this->assertSame("L-001 Məktəb, bu gün, 28.12.2026: siyahıda heç kim yoxdur.{$page('2026-12-28')}", $this->asks('foreman', 'attendance'));
        foreach (['Elşən', 'Rauf', 'Tural'] as $name) {
            $this->works($name);
        }
        $this->crew();
        $this->assertSame("L-001 Məktəb, bu gün, 28.12.2026: Hələ heç kim qeyd olunmayıb.\n\nQeyd yoxdur: Elşən; Rauf; Rəşadın dəstəsi; Tural{$page('2026-12-28')}", $this->asks('director', 'attendance'));
        $this->save(['Rauf' => '0', 'Tural' => '0.5', 'Rəşadın dəstəsi' => '6'])->assertSessionHasNoErrors();
        $this->assertSame("L-001 Məktəb, bu gün, 28.12.2026: 8 nəfər gəlib.\n\nGəlməyib: Rauf\nYarım gün: Tural\nGəlib: Elşən; Rəşadın dəstəsi, 6 nəfər{$page('2026-12-28')}", $this->asks('manager', 'attendance', ['project' => 'L-001']));
        $this->assertSame("L-001 Məktəb, 27.12.2026: Bazar günüdür. Hələ heç kim qeyd olunmayıb.\n\nQeyd yoxdur: Elşən; Rauf; Rəşadın dəstəsi; Tural{$page('2026-12-27')}", $this->asks('foreman', 'attendance', ['day' => '2026-12-27']));
        $this->assertSame('Bu tarix hələ gəlməyib.', $this->unclear('foreman', 'attendance', ['day' => '2026-12-29']));
        // Two men may have one name.
        foreach (['Elşən' => '050 111 22 33', 'Rauf' => '050 444 55 66'] as $name => $phone) {
            Performer::firstWhere('name', $name)->forceFill(['name' => 'Elşən', 'phone' => $phone])->save();
        }
        $this->assertStringContainsString("\n\nGəlməyib: Elşən, 050 444 55 66\nYarım gün: Tural\nGəlib: Elşən, 050 111 22 33; Rəşadın dəstəsi, 6 nəfər\n\n", $this->asks('foreman', 'attendance'));
        $this->allow('buyer');
        $this->switchTo('foreman')->get(route('assistant'))->assertOk()->assertSee('«Bu gün kim işə gəlib?»')->assertSee('«Sifarişçidən hansı cavabı gözləyirik?»');
        $this->switchTo('buyer')->get(route('assistant'))->assertOk()->assertDontSee('kim işə gəlib')->assertSee('«Sifarişçidən hansı cavabı gözləyirik?»');
    }

    /** A mark does not hide what the page shows beside it, and nobody seems to be forgotten whom nobody has to mark. */
    public function test_the_assistant_says_what_stands_beside_a_mark(): void
    {
        $this->allow('foreman');
        $bridge = $this->bridge();
        $deals = collect(['Abbas', 'Elşən', 'Rauf', 'Tural', 'Vaqif', 'Vəli', 'Zaur'])->mapWithKeys(fn (string $name) => [$name => $this->works($name)]);
        foreach (['Elşən' => ['illness', '2026-12-30'], 'Tural' => ['leave', '2027-01-08'], 'Vaqif' => ['leave', '2026-12-28']] as $name => [$kind, $last]) {
            DayOff::create(['kind' => $kind, 'starts_on' => '2026-12-28', 'ends_on' => $last, 'performer_id' => $this->performerId($name), 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
        }
        $this->mark($this->works('Rauf', project: $bridge), '2026-12-28', share: '0.5');
        $this->mark($this->works('Zaur', project: $bridge), '2026-12-28');
        $this->mark($this->crew(), '2026-12-28', people: 6);
        foreach (['Elşən' => '0', 'Vaqif' => '1', 'Vəli' => '0.5'] as $name => $share) {
            $this->mark($deals[$name], '2026-12-28', share: $share);
        }
        $says = fn (string $words, array $asked = []) => $this->assertStringContainsString($words, $this->asks('foreman', 'attendance', ['project' => 'L-001', ...$asked]));
        $says("8 nəfər gəlib.\n\nGəlməyib: Elşən (xəstəlik 28.12.2026 – 30.12.2026)\nYarım gün: Vəli\nMəzuniyyət: Tural (28.12.2026 – 08.01.2027)\nBaşqa layihədə: Rauf (yarım gün); Zaur\nQeyd yoxdur: Abbas\nGəlib: Rəşadın dəstəsi, 6 nəfər; Vaqif (məzuniyyət 28.12.2026)\n\n");
        $this->mark($deals['Zaur'], '2026-12-28', share: '0');
        $this->mark($deals['Rauf'], '2026-12-28', share: '0.5');
        $says('; Zaur (başqa layihədə qeyd olunub)'."\nYarım gün: Rauf (başqa layihədə yarım gün qeyd olunub); Vəli\n");
        // A Sunday says so, also when somebody came.
        $this->mark($deals['Rauf'], '2026-12-27');
        $says("27.12.2026: Bazar günüdür. 1 nəfər gəlib.\n\nQeyd yoxdur: Abbas; ", ['day' => '2026-12-27']);
    }

    /** Nobody can mark a day that was paid in another project, so the assistant says why there is no mark. */
    public function test_the_assistant_says_that_a_day_was_paid_in_another_project(): void
    {
        $this->allow('foreman');
        $this->travelTo('2026-12-31 18:00');
        $vaqif = $this->works('Vaqif');
        $this->deal('Vaqif', 'fixed', '900', more: ['starts_on' => '2026-12-01'], project: $bridge = $this->bridge());
        $this->mark($vaqif, '2026-12-01', '2026-12-16');
        $this->mark($vaqif, '2026-12-18', '2026-12-31');
        $this->confirmSalaries('2026-12-01', true);
        $this->mark($this->works('Rauf', project: $bridge), '2026-12-17');
        $this->assertStringContainsString("1 nəfər gəlib.\n\nQeyd yoxdur: Vaqif (bu gün üçün başqa layihədə maaşı təsdiqlənib, qeyd dəyişmir)\nGəlib: Rauf\n", $this->asks('foreman', 'attendance', ['project' => 'Körpü', 'day' => '2026-12-17']));
    }

    private function performerId(string $name): int
    {
        return Performer::firstWhere('name', $name)->id;
    }

    /** A Sunday on which all of them work: one press chooses it for everybody, and nothing is saved by it. */
    public function test_everybody_has_come_on_a_day_off(): void
    {
        [$elshan] = [$this->works('Elşən'), $this->works('Rauf'), $this->works('Tural'), $this->works('Zaur'), $crew = $this->crew()];
        $this->mark($crew, '2026-12-24', people: 6);
        DayOff::create(['kind' => 'illness', 'starts_on' => '2026-12-27', 'ends_on' => '2026-12-27', 'performer_id' => $this->performerId('Tural'), 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
        $this->mark(Performer::firstWhere('name', 'Zaur'), '2026-12-27', project: tap($this->bridge(), fn (Project $bridge) => $this->works('Zaur', project: $bridge)));
        $page = $this->switchTo('foreman')->get($this->day('2026-12-27'))->assertSee('Bazar günüdür. Kim işləyibsə, onu qeyd edin. Hamı işləyibsə, “Hamı gəlib” düyməsini basın.');
        $this->assertSame(['Elşən' => '', 'Rauf' => '', 'Rəşadın dəstəsi' => '', 'Tural' => '', 'Zaur' => ''], $this->shown($page));
        $all = $this->day('2026-12-27').'&hami=1';
        $this->assertSame($all, $this->pageOf($page)->query('//main//a[.="Hamı gəlib"]')->item(0)->getAttribute('href'));
        $page = $this->get($all)->assertOk()->assertDontSee('Hamı gəlib')->assertSee('“Gəlib” seçilib, amma hələ yadda saxlanılmayıb. Gəlməyəni və yarım gün işləyəni dəyişin. “Neçə nəfər gəlib?” xanasındakı sayı yoxlayın, boşdursa, yazın. Sonra aşağıda “Günü yadda saxla” düyməsini basın.');
        // Of somebody who is ill or was somewhere else that day nobody has said that he came here.
        $this->assertSame(['Elşən' => '1', 'Rauf' => '1', 'Rəşadın dəstəsi' => '6', 'Tural' => '', 'Zaur' => ''], $this->shown($page));
        $this->assertSame([], $this->marks('2026-12-27'));
        // Whoever has not come needs no mark on such a day, so the fourth answer is still there.
        $this->press($all, 'Günü yadda saxla', ["rows[{$this->performerId('Rauf')}]" => ''])->assertSessionHasNoErrors()->assertRedirect($this->day('2026-12-27'));
        $this->assertSame(['Elşən' => '1', 'Rəşadın dəstəsi' => '6 nəfər'], $this->marks('2026-12-27'));
        // On a working day everybody is chosen already, whatever the address says, and whoever only reads chooses nobody.
        $this->get($this->day('2026-12-26'))->assertDontSee('Hamı gəlib');
        $this->get($this->day('2026-12-26').'&hami=1')->assertSee('“Gəlib” seçilmiş adamları yoxlayın')->assertDontSee('hələ yadda saxlanılmayıb');
        $this->switchTo('finance')->get($this->day('2026-12-20'))->assertOk()->assertDontSee('Hamı gəlib');
    }

    /** The phone of a crew is that of its head, and he has a card of his own. */
    public function test_a_crew_with_the_phone_of_a_man(): void
    {
        $this->performer('Rəşad', 'person', ['phone' => '050 123 45 67']);
        $crew = ['name' => 'Rəşadın dəstəsi', 'phone' => '0501234567', 'performer_kind' => 'crew', 'came' => '6'];
        $this->save(typed: $crew)->assertSessionHasErrors(['phone' => 'Bu telefon siyahıda bir ustanındır: Rəşad. Briqadanı telefonsuz və ya başqa nömrə ilə yazın. Usta tək gəlibsə, “Kimdir?” xanasında “Usta” seçin.']);
        $this->save(typed: [...$crew, 'performer_kind' => 'company'])->assertSessionHasErrors(['phone' => 'Bu telefon siyahıda bir ustanındır: Rəşad. Podratçını telefonsuz və ya başqa nömrə ilə yazın. Usta tək gəlibsə, “Kimdir?” xanasında “Usta” seçin.']);
        $this->assertSame([1, 0], [Performer::count(), Mark::count()]);
        $this->save(typed: [...$crew, 'phone' => ''])->assertSessionHasNoErrors();
        $this->assertSame(['Rəşadın dəstəsi' => '6 nəfər'], $this->marks());
        // The name is that of a man, and somebody has answered that it is he.
        $man = $this->performer('Zaur');
        $typed = ['name' => 'Zaur', 'performer_kind' => 'crew', 'came' => '3', 'form_key' => $this->key(), 'same' => (string) $man->id, 'version' => $this->versionOf($this->day())];
        $this->from($this->day())->post($this->day('2026-12-28'), $typed)->assertSessionHasErrors(['same' => 'Zaur bir nəfərdir. Briqadadırsa, “Xeyr, başqa adamdır” seçin. Usta tək gəlibsə, “Kimdir?” xanasında “Usta” seçin.']);
        $this->post($this->day('2026-12-28'), [...$typed, 'same' => 'other'])->assertSessionHasNoErrors();
        $this->assertSame('3 nəfər', $this->marks()['Zaur']);
    }

    /** Whoever does what the refusal says gets on. */
    public function test_the_boxes_of_somebody_who_is_on_the_list_are_emptied(): void
    {
        $this->works('Rəşad', ['phone' => '050 123 45 67']);
        $typed = ['name' => 'Rəşad', 'phone' => '050 123 45 67', 'came' => '1'];
        $this->save(typed: $typed)->assertSessionHasErrors(['name' => 'Rəşad bu siyahıda artıq var. Onu yuxarıda qeyd edin, burada isə adını, telefonunu və sayı silin.']);
        $this->save(typed: array_fill_keys(array_keys($typed), ''))->assertSessionHasNoErrors();
        $this->assertSame(['Rəşad' => '1'], $this->marks());
    }

    /** Two men have one name: beside it stands the phone, or what he does if nobody knows his phone. */
    public function test_two_men_of_one_name(): void
    {
        $this->works('Vaqif');
        foreach ([['phone' => '050 111 11 11'], ['speciality' => 'suvaqçı'], ['phone' => '055 222 22 22', 'speciality' => 'elektrik']] as $more) {
            $this->deal($this->performer('Rauf Əliyev', 'person', $more), 'day', '40', more: ['starts_on' => '2026-12-01']);
        }
        $this->switchTo('foreman');
        $this->assertSame(['Rauf Əliyev, 050 111 11 11', 'Rauf Əliyev, usta, suvaqçı', 'Rauf Əliyev, 055 222 22 22', 'Vaqif'], array_keys($this->shown()));
        $page = $this->switchTo('manager')->get(route('days-off'))->assertOk();
        $masters = array_map(fn ($option) => $option->textContent, iterator_to_array($this->pageOf($page)->query('//select[@name="whose"]//option[starts-with(@value, "p")]')));
        $this->assertSame(['Rauf Əliyev, 050 111 11 11', 'Rauf Əliyev, usta, suvaqçı', 'Rauf Əliyev, 055 222 22 22, elektrik', 'Vaqif'], $masters);
        foreach (Performer::where('name', 'Rauf Əliyev')->get() as $performer) {
            $this->mark($performer, '2026-12-28');
        }
        $this->confirmSalaries('2026-12');
        $this->account();
        $first = fn (string $url, string $path): array => array_map(fn ($node) => $node->textContent, iterator_to_array($this->pageOf($this->switchTo('finance')->get($url)->assertOk())->query($path)));
        $names = ['Rauf Əliyev, 050 111 11 11', 'Rauf Əliyev, 055 222 22 22', 'Rauf Əliyev, usta, suvaqçı'];
        foreach ([[route('payments.list', $this->project->id), '//main//table//td[1]//a'], [route('payments.create'), '//main//a[contains(@class, "row")]/strong'], [route('salaries', [$this->project->id, 'ay' => '2026-12']), '//main//table//td[1]//strong/a']] as [$url, $path]) {
            $this->assertSame($names, collect($first($url, $path))->filter(fn (string $name) => str_starts_with($name, 'Rauf'))->sort()->values()->all(), $url);
            $this->assertContains('Vaqif', $first($url, $path));
        }
    }

    /** He stopped coming, and every morning he went along with the others. One refusal names all the days, and a tick takes them back. */
    public function test_marks_after_the_true_last_day(): void
    {
        [$deal, $rauf] = [$this->works('Vüqar', kind: 'day'), $this->works('Rauf', kind: 'day')];
        $this->mark($deal, '2026-12-01', '2026-12-26');
        $this->mark($rauf, '2026-12-01', '2026-12-26');
        $said = 'Vüqar 19 – 26 dekabr günlərində ərazidə qeyd olunub. İşləyibsə, son günü düzəldin. İşləməyibsə, aşağıda işarə qoyun.';
        $left = fn (array $typed, bool $looks = false) => $this->switchTo('foreman')->press($this->day(), 'Bəli, çıxıb', ['left_id' => (string) $deal->performer_id, ...$typed], $looks);
        $page = $left(['left_on' => '2026-12-18'], looks: true)->assertSee($said)->assertSee('Bəli, son gündən sonra işləməyib. Həmin günlərin qeydləri silinsin');
        $seen = $this->pageOf($page)->query('//input[@name="taken"]')->item(0);
        $this->assertFalse($seen->hasAttribute('checked'));
        // The tick is about the days that were named, and not about others.
        $left(['left_on' => '2026-12-12'])->assertSessionHasErrors(['left_on', 'taken']);
        $form = ['form_key' => $this->key(), 'action' => 'left', 'left_id' => (string) $deal->performer_id, 'taken' => $seen->getAttribute('value')];
        $this->from($this->day())->post($this->day('2026-12-28'), [...$form, 'left_on' => '2026-12-12'])->assertSessionHasErrors(['left_on', 'taken']);
        $this->assertSame([46, null], [Mark::count(), $deal->refresh()->ends_on]);
        $this->post($this->day('2026-12-28'), [...$form, 'left_on' => '2026-12-18'])->assertSessionHasNoErrors();
        $this->assertSame(['2026-12-18', 16, 23], [$deal->refresh()->ends_on->format('Y-m-d'), Mark::where('performer_id', $deal->performer_id)->count(), Mark::where('performer_id', $rauf->performer_id)->count()]);
        $this->assertSame('İşdən çıxıb: Vüqar, son gün 18.12.2026. Sonrakı günlərin qeydləri silindi: 19 – 26 dekabr', LogEntry::latest('id')->value('text'));
        // The same on the page of his terms, and what was paid for is not taken back by a tick.
        $url = route('deals.show', $rauf->id);
        $page = $this->press($url, 'Bəli, çıxıb', ['day' => '2026-12-24'], looks: true)->assertSee('Rauf 25, 26 dekabr günlərində ərazidə qeyd olunub.');
        $taken = $this->pageOf($page)->query('//input[@name="taken"]')->item(0)->getAttribute('value');
        $this->confirmSalaries('2026-12');
        $leave = fn () => $this->switchTo('foreman')->from($url)->post(route('deals.leave', $rauf->id), ['day' => '2026-12-24', 'taken' => $taken]);
        $leave()->assertSessionHasErrorsIn('getdi', ['day' => 'Rauf 26.12.2026 tarixində haqqı hesablanıb. Son gün bundan əvvəl ola bilməz.']);
        app(Accruing::class)->cancel(Accrual::where('deal_id', $rauf->id)->sole(), $this->people['director'], 'Səhv');
        $leave()->assertSessionHasNoErrors();
        $this->assertSame(['2026-12-24', 21], [$rauf->refresh()->ends_on->format('Y-m-d'), Mark::where('performer_id', $rauf->performer_id)->count()]);
    }

    /** The bridge has said that he was there, so the salary here has left those days out. Now nobody takes them back there any more: nobody at all would pay him for them. */
    public function test_marks_that_the_salary_of_another_project_counts_on_stay(): void
    {
        $this->travelTo('2026-12-31 18:00');
        [$bridge, $here] = [$this->bridge(), $this->deal('Vaqif', 'month', '2700', more: ['starts_on' => '2026-12-01'])];
        $there = $this->deal($here->performer, 'month', '2700', more: ['starts_on' => '2026-12-28'], project: $bridge);
        $this->mark($here, '2026-12-01', '2026-12-28');
        $this->mark($there, '2026-12-29', '2026-12-30');
        $this->mark($here, '2026-12-31');
        $this->confirmSalaries('2026-12');
        // 27 days of work in December, and two of them were on the bridge.
        $this->assertSame('2500.00', $this->owed($here)[0]);
        $url = route('deals.show', $there->id);
        $leave = fn (string $day, ?string $taken = null) => $this->switchTo('foreman')->from($url)->post(route('deals.leave', $there->id), ['day' => $day, 'taken' => $taken]);
        $cancelled = 'Qeyd səhvdirsə, əvvəlcə orada həmin ayın maaşı ləğv edilməlidir.';
        $leave('2026-12-28')->assertSessionHasErrorsIn('getdi', ['day' => "Vaqif 29, 30 dekabr günlərində burada qeyd olunub, ona görə başqa layihədə bu günlərin maaşı hesablanmayıb. Son gün bundan əvvəl ola bilməz. {$cancelled}"]);
        $leave('2026-12-29')->assertSessionHasErrorsIn('getdi', ['day' => "Vaqif 30.12.2026 tarixində burada qeyd olunub, ona görə başqa layihədə bu günün maaşı hesablanmayıb. Son gün bundan əvvəl ola bilməz. {$cancelled}"]);
        // Neither do they go with the terms, and the page does not offer it.
        $this->switchTo('manager')->get($url)->assertOk()->assertDontSee('Razılaşmanı sil');
        $drop = fn () => $this->from($url)->delete(route('deals.drop', [$bridge->id, $there->id]), ['taken' => Deals::marked($there)->mark, 'version' => Deals::version($there)]);
        $drop()->assertSessionHasErrors(['project' => "Vaqif 29, 30 dekabr günlərində burada qeyd olunub, ona görə başqa layihədə bu günlərin maaşı hesablanmayıb. Razılaşma silinsə, onları heç kim ödəməz. {$cancelled}"]);
        $this->assertSame([2, null], [Mark::where('project_id', $bridge->id)->count(), $there->refresh()->ends_on]);
        // The salary is taken back, and then the marks go with whoever has never worked there.
        app(Accruing::class)->cancel(Accrual::where('deal_id', $here->id)->sole(), $this->people['director'], 'Səhv');
        $leave('2026-12-29')->assertSessionHasErrorsIn('getdi', ['taken']);
        $this->switchTo('manager')->get($url)->assertOk()->assertSee('Razılaşmanı sil');
        $drop()->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([0, 1], [Mark::where('project_id', $bridge->id)->count(), Deal::count()]);
    }

    /** Here he was on leave, and came to the bridge on two of these days: the leave pays only the rest of them. A holiday nobody pays at all, and where he was marked in both places each project has counted its own. */
    public function test_only_marks_that_change_the_salary_elsewhere_have_to_stay(): void
    {
        $this->travelTo('2026-12-31 18:00');
        [$bridge, $here] = [$this->bridge(), $this->deal('Vaqif', 'month', '2700', more: ['starts_on' => '2026-12-01'])];
        $there = $this->deal($here->performer, 'day', '40', more: ['starts_on' => '2026-12-21'], project: $bridge);
        $off = fn (string $kind, string $from, string $to, ?int $whose = null) => DayOff::create(['kind' => $kind, 'starts_on' => $from, 'ends_on' => $to, 'performer_id' => $whose, 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
        $off('leave', '2026-12-22', '2026-12-23', $here->performer_id);
        $off('holiday', '2026-12-31', '2026-12-31');
        $this->mark($here, '2026-12-01', '2026-12-21');
        foreach (['2026-12-24', '2026-12-25', '2026-12-26', '2026-12-28', '2026-12-29', '2026-12-30'] as $day) {
            $this->mark($here, $day, share: '0.5');
            $this->mark($there, $day, share: '0.5');
        }
        // The foreman here did not know of the leave.
        $this->mark($here, '2026-12-22', share: '0');
        $this->mark($there, '2026-12-22', '2026-12-23');
        $this->mark($there, '2026-12-31');
        $this->confirmSalaries('2026-12');
        $days = Deals::marked($there)->days;
        $this->assertCount(9, $days);
        $this->assertSame(['2026-12-22', '2026-12-23'], Salary::reliedOn($bridge->id, $here->performer_id, $days));
        $this->assertSame([], Salary::reliedOn($bridge->id, $here->performer_id, []));
    }
}
