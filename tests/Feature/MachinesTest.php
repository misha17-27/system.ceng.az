<?php

namespace Tests\Feature;

use App\Models\Deal;
use App\Models\LogEntry;
use App\Models\Machine;
use App\Models\Performer;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\TestCase;

/** "Texnika gəldi" and "Getdi": which machine stands where, whose it is, and what the card of it says. What its time costs is in MachineTimeTest. */
class MachinesTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // A Monday.
        $this->travelTo('2026-12-14 08:40');
        $this->buildProject();
        $this->line('002', '100');
        $this->line('003', '100', 'B02');
    }

    /** The foreman has never heard of the second one. */
    private function bridge(bool $isKnown = false): Project
    {
        $project = Project::firstWhere('name', 'Körpü') ?? $this->makeProject('Körpü');
        $project->members()->syncWithoutDetaching([$this->people['manager']->id, ...$isKnown ? [$this->people['foreman']->id] : []]);

        return $project;
    }

    /** What the form of an unknown machine sends, without going on when something is wrong. */
    private function press(Machine|string $what = 'Ekskavator', Performer|string|null $owner = 'Elçin Quliyev', array $more = [], ?Project $project = null, string $who = 'foreman'): TestResponse
    {
        $url = route('deals.machine', [$project->id ?? $this->project->id, ...$what instanceof Machine ? ['texnika' => $what->id] : []]);

        return $this->switchTo($who)->from($url)->post($url, $this->machineForm($what, $owner, $more));
    }

    public function test_the_foreman_writes_a_machine_at_the_gate(): void
    {
        $url = route('deals.machine', $this->project->id);
        $page = $this->switchTo('foreman')->get($url)->assertOk()->assertSee(['Texnika gəldi', 'Nə gəlib?', 'Bizimdir', 'Yanacaq'])->assertDontSee(['Siyahıda varsa', 'Hələ texnika']);
        // The time stands there already, and he answers for it himself.
        $form = $this->formOn($page, $url);
        $this->assertSame(['2026-12-14', '08:40', (string) $this->people['foreman']->id, ''], [$form['came_on'], $form['came_at'], $form['responsible_id'], $form['site_id']]);
        $answer = $this->post($url, [...$form, 'kind' => ' Ekskavator ', 'number' => '10-AB-123', 'name' => 'Elçin Quliyev', 'phone' => '050 111 22 33', 'operator' => 'Samir', 'ticked' => ['fuel', 'operator']])->assertSessionHasNoErrors();
        $deal = Deal::sole();
        $answer->assertRedirect(route('deals.show', $deal->id));
        $this->assertSame(['hour', 'saat', '2026-12-14', '08:40', null, null, 'Samir', true, true, false], [$deal->kind, $deal->unit, $deal->starts_on->format('Y-m-d'), $deal->came_time, $deal->ends_on, $deal->gone_time, $deal->operator, $deal->with_fuel, $deal->with_operator, $deal->with_transport]);
        $this->assertSame(['Ekskavator', '10-AB-123', false], [$deal->machine->kind, $deal->machine->number, $deal->machine->is_own]);
        $this->assertSame(['Elçin Quliyev', 'company', 'texnika sahibi', '050 111 22 33'], [$deal->performer->name, $deal->performer->kind, $deal->performer->speciality, $deal->performer->phone]);
        $said = $this->said($this->followRedirects($answer)->assertOk());
        foreach (['Yazıldı: Ekskavator, 10-AB-123, 14.12.2026 08:40 gəlib.', 'Ərazidədir', 'Kimindir? Elçin Quliyev', 'Haqqı Saat üzrə', 'Bina Bütün layihə', 'Gedib hələ getməyib', 'İşləyib hələ yazılmayıb', 'Operator Samir', 'Qiymətə daxildir Yanacaq, Operator'] as $text) {
            $this->assertStringContainsString($text, $said);
        }
        // He sees no prices, and nobody asks him for one.
        $this->assertStringNotContainsString('Qiyməti yaz', $said);
        $this->assertSame(['Siyahıya yazıldı: Elçin Quliyev, podratçı, texnika sahibi, 050 111 22 33', 'Texnika siyahıya yazıldı: Ekskavator, 10-AB-123', 'Texnika gəldi: Elçin Quliyev, Ekskavator, 10-AB-123, 14.12.2026 08:40'], LogEntry::orderByDesc('id')->limit(3)->pluck('text')->reverse()->values()->all());
    }

    public function test_pressing_twice_writes_one_machine(): void
    {
        $form = $this->machineForm();
        $url = route('deals.machine', $this->project->id);
        $this->switchTo('foreman')->post($url, $form)->assertSessionHas('success');
        $this->post($url, $form)->assertRedirect(route('deals.show', Deal::sole()->id))->assertSessionHas('warning', 'Bu texnika artıq yazılıb, təkrar yazılmadı.');
        $this->assertSame([1, 1, 1], [Deal::count(), Machine::count(), Performer::count()]);
    }

    /** The price is written later, by whoever sees prices. */
    public function test_finance_writes_the_price_and_the_manager_how_it_is_paid(): void
    {
        $deal = $this->came();
        $url = route('deals.show', $deal->id);
        $this->switchTo('finance')->get($url)->assertOk()->assertSee(['Bir saatın qiyməti, AZN', 'Qiymət hələ yazılmayıb', 'layihə rəhbəri onu dəyişməlidir']);
        // Without costs the manager sees no price, but he says how it is paid.
        $this->switchTo('manager')->get($url)->assertOk()->assertDontSee('Qiyməti yaz')->assertSee('Düzəliş et');
        $this->get(route('deals.edit', $deal->id))->assertOk()->assertSee('Bizim texnikada yalnız vaxt yazılır.')->assertDontSee('köhnə qiymət silinir');
        $this->rewriteMachine($deal, ['way' => 'trip'])->assertSessionHasNoErrors()->assertRedirect($url);
        $this->assertSame(['trip', 'reys'], [$deal->refresh()->kind, $deal->unit]);
        $this->price($deal, '40', who: 'finance')->assertSessionHasNoErrors();
        $this->get($url)->assertSee(['1 reys üçün', '40,00 AZN']);
        // Another way of paying has another price, and nobody has written that one yet. The form says so beforehand.
        $this->switchTo('manager')->get(route('deals.edit', $deal->id))->assertOk()->assertSee('Başqa cür seçsəniz, köhnə qiymət silinir: yenisini maliyyə əməkdaşı və ya şirkət rəhbəri yazacaq. Bizim texnikada yalnız vaxt yazılır.');
        $this->rewriteMachine($deal, ['way' => 'shift'])->assertSessionHasNoErrors();
        $this->assertSame([0, 1], [$deal->rates()->count(), $deal->history()->count()]);
        // The same way keeps it.
        $this->price($deal, '200', who: 'finance')->assertSessionHasNoErrors();
        $this->rewriteMachine($deal, ['operator' => 'Samir'])->assertSessionHasNoErrors();
        $this->assertSame(['200.0000'], $deal->rates()->pluck('price')->all());
    }

    /** One list for the whole company: whoever types the number of a known machine gets its card, however he writes the number. */
    public function test_the_same_number_is_the_same_card(): void
    {
        $deal = $this->came(owner: 'Elçin Quliyev');
        $this->left($deal, time: '08:45')->assertSessionHasNoErrors();
        $this->travel(1)->hours();
        $again = $this->press('Traktor', 'Murad Əliyev', ['number' => ' 10 ab 123 ', 'came_at' => '09:00'])->assertSessionHasNoErrors()->assertSessionHas('success', fn (string $text) => str_contains($text, 'Bu nömrə siyahıda var idi, ona görə onun kartı götürüldü.') && str_contains($text, 'Ekskavator, 10-AB-123'));
        $this->assertSame([1, 2], [Machine::count(), Deal::count()]);
        $this->assertSame('Ekskavator', Machine::sole()->kind);
        // Whose it is belongs to the time at which it stands here, not to the machine.
        $this->assertSame(['Elçin Quliyev', 'Murad Əliyev'], Deal::with('performer')->orderBy('id')->get()->pluck('performer.name')->all());
        // Without a number nobody knows whether it is the same one.
        $this->press('Ekskavator', 'Elçin Quliyev', ['number' => ''])->assertSessionHasNoErrors();
        $this->press('Ekskavator', 'Elçin Quliyev', ['number' => ' '])->assertSessionHasNoErrors();
        $this->assertSame(3, Machine::count());
    }

    /** Out of the list nobody has to say again what it is and whose. */
    public function test_a_known_machine_is_chosen_out_of_the_list(): void
    {
        $this->performer('Zaur Bağırov', 'company');
        $owner = $this->performer('Elçin Quliyev', 'company');
        [$crane, $ours] = [$this->machine('Kran', '99-KK-001'), $this->machine('Betonqarışdıran', null, isOwn: true)];
        $deal = $this->came($crane, $owner, ['came_on' => '2026-12-10', 'came_at' => '08:00']);
        $url = route('deals.machine', $this->project->id);
        // What stands here cannot come.
        $this->switchTo('foreman')->get($url)->assertOk()->assertSee(['Siyahıda varsa', 'Betonqarışdıran', 'Bizimdir'])->assertDontSee('99-KK-001');
        $this->left($deal, '2026-12-12')->assertSessionHasNoErrors();
        $page = $this->get($url)->assertOk()->assertSeeInOrder(['Kran, 99-KK-001', 'Elçin Quliyev', 'Betonqarışdıran', 'Bizimdir']);
        $this->assertStringContainsString("texnika={$crane->id}", $page->getContent());
        // The last owner stands there already, and nobody asks for the number.
        $chosen = route('deals.machine', [$this->project->id, 'texnika' => $crane->id]);
        $form = $this->formOn($this->get($chosen)->assertOk()->assertSee('Kran, 99-KK-001')->assertDontSee('Bizimdir'), $chosen);
        $this->assertSame((string) $owner->id, $form['whose']);
        $this->assertArrayNotHasKey('number', $form);
        $this->post($chosen, $form)->assertSessionHasNoErrors();
        $this->assertSame([$crane->id, $owner->id, 2], [Deal::latest('id')->first()->machine_id, Deal::latest('id')->first()->performer_id, Machine::count()]);
        // Of our own there is nothing to ask about.
        $own = route('deals.machine', [$this->project->id, 'texnika' => $ours->id]);
        $form = $this->formOn($this->get($own)->assertOk()->assertSee('Bizimdir')->assertDontSee(['Sahibi siyahıda yoxdur', 'qiymətinə nə daxildir']), $own);
        $this->assertArrayNotHasKey('whose', $form);
        $this->post($own, $form)->assertSessionHasNoErrors();
        $this->assertNull(Deal::latest('id')->first()->performer_id);
        $this->get(route('deals.machine', [$this->project->id, 'texnika' => 999999999]))->assertNotFound();
    }

    public function test_our_own_machine_has_neither_an_owner_nor_a_price(): void
    {
        $deal = $this->came(owner: null);
        $this->assertSame([null, true, true], [$deal->performer_id, $deal->isOwn(), $deal->machine->is_own]);
        $this->assertSame(0, Performer::count());
        $url = route('deals.show', $deal->id);
        $said = $this->said($this->switchTo('director')->get($url)->assertOk());
        $this->assertStringContainsString('Kimindir? Bizimdir', $said);
        $this->assertStringContainsString('Vaxtı Saat üzrə yazılır', $said);
        foreach (['Qiymət', 'Məbləğ', 'Borc', 'Hesabla', 'natamam', 'məlum deyil'] as $text) {
            $this->assertStringNotContainsString($text, $said);
        }
        // Past the page as well.
        $this->from($url)->post(route('deals.price', $deal->id), ['price' => '50', 'version' => $this->versionOf(route('deals.edit', $deal->id))])->assertSessionHasErrors(['project' => 'Bu, öz texnikamızdır: onun üçün haqq hesablanmır.']);
        $this->get(route('accruals.create', $deal->id))->assertRedirect($url)->assertSessionHas('warning', 'Bu, öz texnikamızdır: haqqı hesablanmır. Vaxtı gündəlik hesabatda yazılır.');
        $this->from($url)->post(route('accruals.create', $deal->id), ['quantity' => '5', 'day' => '2026-12-14', 'form_key' => $this->key()])->assertSessionHasErrors(['project' => 'Bu, öz texnikamızdır: haqqı hesablanmır. Vaxtı gündəlik hesabatda yazılır.']);
        // Nobody pays us for the whole work.
        $this->rewriteMachine($deal, ['way' => 'fixed'])->assertSessionHasErrors(['way' => 'Öz texnikamıza haqq hesablanmır: “Saat”, “Gün” və ya “Reys” seçin.']);
        $this->rewriteMachine($deal, ['way' => 'shift'])->assertSessionHasNoErrors();
        $this->assertSame('gün', $deal->refresh()->unit);
    }

    /** At the gate it is easy to say the wrong thing. As long as no time is written it is put right on the page of the machine, and the card follows. */
    public function test_whose_it_is_can_be_put_right_until_its_time_is_written(): void
    {
        $deal = $this->came(owner: null);
        $this->rewriteMachine($deal, ['whose' => '', 'name' => 'Elçin Quliyev'])->assertSessionHasNoErrors();
        $this->assertSame(['Elçin Quliyev', false], [$deal->refresh()->performer->name, $deal->machine()->first()->is_own]);
        $this->price($deal, '50')->assertSessionHasNoErrors();
        // Ours costs nothing.
        $this->rewriteMachine($deal, ['whose' => 'own'])->assertSessionHasNoErrors();
        $this->assertSame([null, true, 0], [$deal->refresh()->performer_id, $deal->machine()->first()->is_own, $deal->rates()->count()]);
        $this->rewriteMachine($deal, ['whose' => (string) Performer::sole()->id])->assertSessionHasNoErrors();
        $this->machineTime($this->report(), [$deal->id => '6'])->assertSessionHasNoErrors();
        $page = $this->switchTo('manager')->get(route('deals.edit', $deal->id))->assertOk()->assertSee('İşlədiyi vaxt artıq yazılıb')->assertDontSee(['Kimindir?', 'Haqqı necə hesablanır?']);
        $form = $this->formOn($page, route('deals.edit', $deal->id));
        // Whoever sends the old boxes all the same changes nothing with them.
        $this->put(route('deals.edit', $deal->id), [...$form, 'whose' => 'own', 'way' => 'trip', 'operator' => 'Samir'])->assertSessionHasNoErrors();
        $this->assertSame(['hour', Performer::sole()->id, 'Samir'], [$deal->refresh()->kind, $deal->performer_id, $deal->operator]);
    }

    /** The card says whose a machine is. The gate cannot say something else about a machine that everybody knows. */
    public function test_the_gate_and_the_card_say_the_same_about_whose_it_is(): void
    {
        $ours = $this->machine('Kran', '99-KK-001', isOwn: true);
        $this->press('Kran', 'Elçin Quliyev', ['number' => '99-kk-001'])->assertSessionHasErrors(['whose' => 'Kran, 99-KK-001 siyahıda bizim texnika kimi yazılıb: “Bizimdir” seçin. İndi başqasınındırsa, əvvəlcə onun kartını düzəldin.']);
        $this->machine();
        $this->press('Ekskavator', null)->assertSessionHasErrors(['whose' => 'Ekskavator, 10-AB-123 siyahıda başqasının texnikası kimi yazılıb: sahibini seçin. İndi bizimdirsə, əvvəlcə onun kartını düzəldin.']);
        $this->assertSame([0, 0, 2], [Deal::count(), Performer::count(), Machine::count()]);
        $deal = $this->came($ours);
        // While it stands somewhere, whose it is is said there.
        $card = route('machines.edit', $ours->id);
        $form = $this->formOn($this->switchTo('foreman')->get($card), $card);
        $this->put($card, [...$form, 'is_own' => '0'])->assertSessionHasErrors(['is_own' => 'Texnika indi layihədədir. Kimin olduğunu oradakı səhifəsində, “Düzəliş et” ilə dəyişin.']);
        $this->left($deal, time: '08:50')->assertSessionHasNoErrors();
        $this->put($card, [...$form, 'is_own' => '0', 'owner' => 'Bakı Texnika'])->assertSessionHasNoErrors()->assertRedirect(route('machines.show', $ours->id));
        $this->assertSame([false, 'Bakı Texnika'], [$ours->refresh()->is_own, $ours->owner]);
        // What was before that stays ours.
        $this->assertTrue($deal->refresh()->isOwn());
    }

    /** Whoever rents out a machine stands in the common list of masters, and the same two people are not one. */
    public function test_an_owner_who_may_be_known_already_is_asked_about(): void
    {
        $known = $this->performer('Elçin Quliyev', 'person', ['phone' => '050 111 22 33']);
        $form = ['kind' => 'Ekskavator', 'number' => '', 'name' => 'elçin quliyev', 'came_on' => '2026-12-14', 'came_at' => '08:00', 'responsible_id' => $this->people['foreman']->id, 'form_key' => $this->key()];
        $url = route('deals.machine', $this->project->id);
        $this->switchTo('foreman')->from($url)->post($url, $form)->assertSessionHasErrors('same');
        $this->followingRedirects()->post($url, $form)->assertSee(['Bu həmin adamdır?', 'Bəli: Elçin Quliyev', 'Xeyr, başqa adamdır'])->assertSee('value="elçin quliyev"', false);
        $this->post($url, [...$form, 'same' => (string) $known->id])->assertSessionHasNoErrors()->assertSessionHas('success', fn (string $text) => str_contains($text, 'Sahibinin siyahıdakı kartı götürüldü: Elçin Quliyev'));
        $this->assertSame([$known->id], Deal::pluck('performer_id')->all());
        $this->post($url, [...$form, 'same' => 'other', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->assertSame(2, Performer::count());
    }

    public function test_what_is_missing_is_said_at_its_box(): void
    {
        $url = route('deals.machine', $this->project->id);
        $this->switchTo('foreman')->from($url)->post($url, ['form_key' => $this->key()])->assertSessionHasErrors([
            'kind' => 'Nə gəlib? Yazın. Məsələn: Ekskavator', 'whose' => 'Kimindir? “Bizimdir” və ya sahibini seçin.', 'came_on' => 'Hansı gün gəlib? Yazın.', 'came_at' => 'Saat neçədə gəlib? Yazın. Məsələn: 08:30', 'responsible_id' => 'Kim cavab verəcək? Əməkdaşı seçin.',
        ]);
        $this->press(more: ['came_on' => '2026-12-15'])->assertSessionHasErrors(['came_on' => 'Bu gün hələ gəlməyib. Texnikanın gəldiyi günü yazın.']);
        $this->press(more: ['came_at' => '25:00'])->assertSessionHasErrors('came_at');
        $this->press(more: ['whose' => 'own'])->assertSessionHasErrors(['whose' => 'Həm siyahıdan seçmisiniz, həm də ad yazmısınız. Birini saxlayın.']);
        $this->press(more: ['name' => '', 'whose' => '77'])->assertSessionHasErrors(['whose' => 'Siyahıdan seçin.']);
        $this->press(more: ['name' => '', 'phone' => '050 1'])->assertSessionHasErrors(['name' => 'Sahibinin adını yazın.']);
        $this->press(more: ['site_id' => $this->makeProject('Körpü')->sites()->create(['code' => 'K1', 'name' => 'Dayaq'])->id])->assertSessionHasErrors(['site_id' => 'Binanı siyahıdan seçin.']);
        $this->press(more: ['responsible_id' => $this->people['storekeeper']->id])->assertSessionHasErrors(['responsible_id' => 'Bu əməkdaş layihədə deyil. Siyahıdan başqasını seçin.']);
        $this->press(more: ['ticked' => ['price']])->assertSessionHasErrors('ticked.0');
        $this->assertSame([0, 0, 0], [Deal::count(), Machine::count(), Performer::count()]);
    }

    public function test_leaving_is_written_with_the_time(): void
    {
        $deal = $this->came(more: ['came_at' => '08:00']);
        $url = route('deals.show', $deal->id);
        // The day and the minute stand there already.
        $form = $this->formOn($this->switchTo('foreman')->get($url), route('deals.leave', $deal->id));
        $this->assertSame(['2026-12-14', '08:40'], [$form['gone_on'], $form['gone_at']]);
        $bag = "getdi{$deal->id}";
        $this->left($deal, time: '07:30')->assertSessionHasErrors(['gone_on' => 'Texnika 14.12.2026 08:00 gəlib. Getdiyi vaxt bundan əvvəl ola bilməz.'], null, $bag);
        $page = $this->from($url)->followingRedirects()->post(route('deals.leave', $deal->id), ['gone_on' => '2026-12-14', 'gone_at' => '07:30'])->assertOk()->assertSee('Getdiyi vaxt bundan əvvəl ola bilməz');
        $this->assertSame('07:30', $this->formOn($page, route('deals.leave', $deal->id))['gone_at']);
        $this->left($deal, '2026-12-15')->assertSessionHasErrors(['gone_on' => 'Bu gün hələ gəlməyib. Texnikanın getdiyi günü yazın.'], null, $bag);
        $this->left($deal, time: '')->assertSessionHasErrors(['gone_at' => 'Saat neçədə gedib? Yazın. Məsələn: 18:00'], null, $bag);
        $this->assertNull($deal->refresh()->ends_on);
        $this->left($deal, time: '08:30')->assertRedirect($url)->assertSessionHas('success', 'Getdi: Ekskavator, 10-AB-123, 14.12.2026 08:30. Qayıtsa, “Texnika gəldi” düyməsini basın.');
        $this->assertSame(['2026-12-14', '08:30'], [$deal->refresh()->ends_on->format('Y-m-d'), $deal->gone_time]);
        $this->get($url)->assertSee(['Gedib', '14.12.2026 08:30'])->assertDontSee(['Ərazidədir', 'bu layihədən gedib?']);
        $this->left($deal, time: '08:35')->assertSessionHas('warning', 'Ekskavator, 10-AB-123 artıq gedib.');
        $this->assertSame('08:30', $deal->refresh()->gone_time);
        $this->assertSame(1, LogEntry::where('text', 'Texnika getdi: Elçin Quliyev, Ekskavator, 10-AB-123, 14.12.2026 08:30')->count());
    }

    /** The day of leaving can be put right, too, but not before the day of coming. */
    public function test_the_days_are_put_right_on_the_page_of_the_machine(): void
    {
        $deal = $this->came(more: ['came_on' => '2026-12-10']);
        $this->rewriteMachine($deal, ['gone_on' => '2026-12-09', 'gone_at' => '18:00'])->assertSessionHasErrors(['gone_on' => 'Texnika 10.12.2026 08:00 gəlib. Getdiyi vaxt bundan əvvəl ola bilməz.']);
        $this->rewriteMachine($deal, ['gone_on' => '2026-12-12'])->assertSessionHasErrors(['gone_at' => 'Saat neçədə gedib? Yazın. Məsələn: 18:00']);
        $this->rewriteMachine($deal, ['gone_at' => '18:00'])->assertSessionHasErrors(['gone_on' => 'Hansı gün gedib? Yazın.']);
        $this->rewriteMachine($deal, ['gone_on' => '2026-12-12', 'gone_at' => '18:00', 'site_id' => $this->project->sites()->where('code', 'B02')->value('id')])->assertSessionHasNoErrors();
        $this->assertSame(['12.12.2026 18:00', 'B02'], [$deal->refresh()->gone(), $deal->site->code]);
        // It has not left after all.
        $this->rewriteMachine($deal, ['gone_on' => '', 'gone_at' => ''])->assertSessionHasNoErrors();
        $this->assertNull($deal->refresh()->gone());
        $this->assertSame(2, LogEntry::where('text', 'Texnikanın şərtləri dəyişdirildi: Elçin Quliyev, Ekskavator, 10-AB-123')->count());
        // Nothing new is no change.
        $this->rewriteMachine($deal, [])->assertSessionHasNoErrors();
        $this->assertSame(2, LogEntry::where('text', 'like', 'Texnikanın şərtləri dəyişdirildi%')->count());
    }

    public function test_one_machine_in_two_projects_at_once_has_to_be_confirmed(): void
    {
        $bridge = $this->bridge();
        $deal = $this->came(more: ['came_on' => '2026-12-10'], project: $bridge, who: 'manager');
        // The foreman does not know that project, so he only hears that it is another one.
        $this->press('Ekskavator', 'Elçin Quliyev')->assertSessionHasErrors(['elsewhere' => 'Bu texnika həmin vaxt başqa layihədə yazılıb. Oradan gedibsə, orada “Getdi” yazılmalıdır. Texnika həqiqətən buradadırsa, bunu təsdiqləyin.']);
        $url = route('deals.machine', $this->project->id);
        $form = $this->machineForm('Ekskavator', 'Elçin Quliyev');
        $page = $this->from($url)->followingRedirects()->post($url, $form)->assertOk()->assertSee('Bəli, texnika həmin vaxt burada olub')->assertDontSee(['Körpü', '10.12.2026']);
        preg_match('/name="elsewhere" value="(\w+)"/', $page->getContent(), $mark);
        // An invented answer is none.
        $this->from($url)->post($url, [...$form, 'elsewhere' => '1'])->assertSessionHasErrors('elsewhere');
        $this->assertSame(1, Deal::count());
        $this->post($url, [...$form, 'elsewhere' => $mark[1]])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([2, 1], [Deal::count(), Machine::count()]);
        // The manager sees both of them, so he reads where it is.
        $here = Deal::where('project_id', $this->project->id)->sole();
        $this->rewriteMachine($here, ['came_at' => '07:00'])->assertSessionHasErrors(['elsewhere' => 'Bu texnika həmin vaxt “L-002 Körpü” layihəsində (gəlib 10.12.2026 08:00, hələ getməyib) yazılıb. Oradan gedibsə, orada “Getdi” yazılmalıdır. Texnika həqiqətən buradadırsa, bunu təsdiqləyin.']);
        // Whoever only writes the operator is not asked again.
        $this->rewriteMachine($here, ['operator' => 'Samir'])->assertSessionHasNoErrors();
    }

    public function test_leaving_and_coming_in_the_same_minute_is_not_at_once(): void
    {
        $bridge = $this->bridge();
        $this->travelTo('2026-12-14 14:00');
        $deal = $this->came(project: $bridge, who: 'manager');
        $this->left($deal, time: '12:00', who: 'manager')->assertSessionHasNoErrors();
        $this->press(more: ['came_at' => '11:59'])->assertSessionHasErrors('elsewhere');
        $this->press(more: ['came_at' => '12:00'])->assertSessionHasNoErrors();
        // Nor is what was before it came to the other one.
        $here = Deal::where('project_id', $this->project->id)->sole();
        $this->rewriteMachine($here, ['came_on' => '2026-12-13', 'came_at' => '10:00', 'gone_on' => '2026-12-14', 'gone_at' => '08:00'])->assertSessionHasNoErrors();
        $this->rewriteMachine($here, ['gone_at' => '08:01'])->assertSessionHasErrors('elsewhere');
    }

    /** Twice in one project is a mistake, and nobody can say that he means it. */
    public function test_in_one_project_it_stands_only_once(): void
    {
        $deal = $this->came();
        $said = 'Ekskavator, 10-AB-123 bu vaxt artıq bu layihədədir: gəlib 14.12.2026 08:00, hələ getməyib.';
        $this->press(more: ['came_at' => '08:30'])->assertSessionHasErrors(['number' => $said]);
        $this->press($deal->machine, 'Elçin Quliyev')->assertSessionHasErrors(['project' => $said]);
        $this->left($deal, time: '08:20')->assertSessionHasNoErrors();
        $this->press(more: ['came_at' => '08:10'])->assertSessionHasErrors(['number' => 'Ekskavator, 10-AB-123 bu vaxt artıq bu layihədədir: gəlib 14.12.2026 08:00, gedib 14.12.2026 08:20.']);
        $this->press(more: ['came_at' => '08:20'])->assertSessionHasNoErrors();
        $this->rewriteMachine($deal, ['gone_on' => '', 'gone_at' => ''])->assertSessionHasErrors(['came_on' => 'Ekskavator, 10-AB-123 bu vaxt artıq bu layihədədir: gəlib 14.12.2026 08:20, hələ getməyib.']);
    }

    public function test_the_list_says_where_a_machine_stands_and_names_no_project_of_others(): void
    {
        // Whoever has no such button reads who has it.
        $unused = $this->machine('Buldozer', 'BD-1');
        foreach (['foreman' => 'Layihədə “Texnika gəldi” düyməsini basın.', 'finance' => 'Texnika gələndə onu iş icraçısı yazır.'] as $who => $begin) {
            $this->switchTo($who)->get(route('machines.show', $unused->id))->assertOk()->assertSee("Hələ heç bir layihədə yazılmayıb. {$begin}");
        }
        $unused->delete();
        foreach (['foreman' => 'Layihədə “Texnika gəldi” düyməsini basın.', 'finance' => 'Texnika gələndə onu iş icraçısı yazır.'] as $who => $begin) {
            $this->switchTo($who)->get(route('machines'))->assertOk()->assertSee("Hələ texnika yoxdur. {$begin}");
        }
        $bridge = $this->bridge();
        $crane = $this->came($this->machine('Kran', '99-KK-001'), 'Elçin Quliyev', project: $bridge, who: 'manager');
        $here = $this->came(more: ['site_id' => $this->project->sites()->where('code', 'B02')->value('id')]);
        $this->machine('Traktor', null, isOwn: true);
        $rows = fn (string $who, string $query = ''): string => $this->said($this->switchTo($who)->get(route('machines', ['q' => $query]))->assertOk());
        $said = $rows('director');
        foreach (['Ekskavator, 10-AB-123 Elçin Quliyev L-001 Məktəb, B02', 'Kran, 99-KK-001 Elçin Quliyev L-002 Körpü', 'Traktor Bizimdir İndi heç yerdə deyil'] as $row) {
            $this->assertStringContainsString($row, $said);
        }
        $said = $rows('finance');
        $this->assertStringContainsString('Kran, 99-KK-001 Elçin Quliyev Başqa layihədədir', $said);
        $this->assertStringNotContainsString('Körpü', $said);
        // It is found by what it is, by any part of the number and by whoever rents it out.
        $this->assertStringContainsString('Kran', $rows('finance', 'KRAN'));
        $this->assertStringNotContainsString('Ekskavator', $rows('finance', 'kran'));
        $this->assertStringContainsString('Ekskavator', $rows('finance', '10ab'));
        $this->assertStringContainsString('Heç nə tapılmadı', $rows('finance', 'buldozer'));
        // The card: only what happened in his own projects.
        $card = $this->said($this->get(route('machines.show', $crane->machine_id))->assertOk());
        $this->assertStringContainsString('İndi başqa layihədədir.', $card);
        $this->assertStringContainsString('Sizin layihələrdə olmayıb, amma başqa layihədə olub.', $card);
        $this->assertStringNotContainsString('Körpü', $card);
        $this->assertStringContainsString('Körpü', $this->said($this->switchTo('manager')->get(route('machines.show', $crane->machine_id))));
        $this->assertStringContainsString('L-001 Məktəb Elçin Quliyev B02 14.12.2026 08:00 hələ getməyib 0 saat', $this->said($this->switchTo('finance')->get(route('machines.show', $here->machine_id))));
    }

    public function test_a_card_is_put_right_and_no_two_have_one_number(): void
    {
        [$machine, $other] = [$this->machine(), $this->machine('Kran', '99-KK-001')];
        $url = route('machines.edit', $machine->id);
        $form = $this->formOn($this->switchTo('manager')->get($url)->assertOk(), $url);
        $this->put($url, [...$form, 'number' => '99 KK 001'])->assertSessionHasErrors(['number' => 'Bu nömrə ilə siyahıda başqa texnika var: Kran, 99-KK-001. Nömrəni yoxlayın.']);
        $this->put($url, [...$form, 'kind' => ''])->assertSessionHasErrors(['kind' => 'Nə texnikadır? Yazın. Məsələn: Ekskavator']);
        $this->put($url, [...$form, 'number' => '10-AB-124', 'note' => 'Çənlə'])->assertSessionHasNoErrors()->assertRedirect(route('machines.show', $machine->id));
        $this->assertSame(['10-AB-124', 'Çənlə'], [$machine->refresh()->number, $machine->note]);
        $this->assertSame(1, LogEntry::where('text', 'Texnikanın kartı dəyişdirildi: Ekskavator, 10-AB-124. Əvvəl: Ekskavator, 10-AB-123')->count());
        // Whoever has an old page does not wipe out what a colleague has written.
        $this->put($url, [...$form, 'note' => 'Başqa qeyd'])->assertSessionHasErrors('project');
        $this->assertSame('Çənlə', $machine->refresh()->note);
        // A card that was written by mistake goes away, one that was somewhere does not.
        $this->get(route('machines.show', $other->id))->assertSee('Kartı sil');
        $this->delete(route('machines.drop', $other->id))->assertRedirect(route('machines'))->assertSessionHas('success', 'Kart silindi.');
        $this->delete(route('machines.drop', $other->id))->assertRedirect(route('machines'));
        $this->came($machine, 'Elçin Quliyev');
        $this->get(route('machines.show', $machine->id))->assertDontSee('Kartı sil');
        $this->from(route('machines.show', $machine->id))->delete(route('machines.drop', $machine->id))->assertSessionHasErrors(['project' => 'Bu texnika layihədə yazılıb, ona görə kart silinmir.']);
        $this->assertSame([$machine->id], Machine::pluck('id')->all());
    }

    /** A machine that was written in the wrong project goes away as long as nothing is written about its work. */
    public function test_a_machine_that_was_written_by_mistake_is_taken_away(): void
    {
        $deal = $this->came();
        $url = route('deals.drop', [$this->project->id, $deal->id]);
        $this->switchTo('foreman')->get(route('deals.show', $deal->id))->assertDontSee('Səhvən yazılıb?');
        $version = $this->switchTo('manager')->versionOf(route('deals.show', $deal->id));
        $this->delete($url, ['version' => $version])->assertRedirect(route('deals', $this->project->id))->assertSessionHas('success', 'Silindi: Ekskavator, 10-AB-123.');
        $this->assertSame([0, 1], [Deal::count(), Machine::count()]);
        $this->assertSame(1, LogEntry::where('text', 'Texnikanın bu layihəyə gəlişi silindi: Elçin Quliyev, Ekskavator, 10-AB-123')->count());
        $deal = $this->came(Machine::sole());
        $this->machineTime($this->report(), [$deal->id => '6'])->assertSessionHasNoErrors();
        $version = $this->switchTo('manager')->versionOf(route('deals.edit', $deal->id));
        $this->from(route('deals.show', $deal->id))->delete(route('deals.drop', [$this->project->id, $deal->id]), ['version' => $version])->assertSessionHasErrors('project');
        $this->assertSame(1, Deal::count());
    }

    /** The machines of the project stand together on the page of the masters, with the button beside each. */
    public function test_the_project_shows_its_machines(): void
    {
        $url = route('deals', $this->project->id);
        $this->switchTo('foreman')->get($url)->assertOk()->assertSee(['Texnika gəldi', 'İndi ərazidə texnika yoxdur.']);
        [$rented, $ours] = [$this->came(), $this->came('Kran', null, ['number' => '99-KK-001', 'operator' => 'Samir'])];
        $page = $this->get($url)->assertOk();
        $section = $this->said(explode('</section>', explode('<section id="texnika"', $page->getContent(), 2)[1])[0]);
        $this->assertStringContainsString('Ekskavator, 10-AB-123 Elçin Quliyev Bütün layihə 14.12.2026 08:00', $section);
        $this->assertStringContainsString('Kran, 99-KK-001 operator: Samir Bizimdir Bütün layihə 14.12.2026 08:00', $section);
        $this->assertSame(2, substr_count($page->getContent(), 'bu layihədən gedib?'));
        // Pressed here, he stays here.
        $this->from($url)->post(route('deals.leave', $ours->id), ['gone_on' => '2026-12-14', 'gone_at' => '08:30'])->assertRedirect($url)->assertSessionHas('success');
        $page = $this->get($url)->assertSee('Gedən texnika');
        $this->assertSame(1, substr_count($page->getContent(), 'bu layihədən gedib?'));
        // Whoever does not mark the people sees them all the same.
        $this->switchTo('finance')->get($url)->assertSee('Ekskavator, 10-AB-123')->assertDontSee(['Texnika gəldi', 'bu layihədən gedib?']);
        $this->assertSame($rented->id, Deal::whereNull('ends_on')->sole()->id);
    }
}
