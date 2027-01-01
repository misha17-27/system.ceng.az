<?php

namespace Tests\Feature;

use App\Models\DayOff;
use App\Models\LogEntry;
use App\Models\Performer;
use App\Support\Labour\Deals;
use App\Support\Labour\Performers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsProject;
use Tests\TestCase;

/** The common list of masters, crews and contractors. */
class PerformersTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 10:00');
        $this->buildProject();
    }

    public function test_the_card_comes_with_the_terms(): void
    {
        $this->deal('  Elşən   Məmmədov ', 'day', '35', more: ['phone' => '050 123 45 67']);
        $card = Performer::sole();
        $this->assertSame(['person', 'Elşən Məmmədov', '050 123 45 67', $this->people['director']->id], [$card->kind, $card->name, $card->phone, $card->user_id]);
        $this->deal('Rəşadın dəstəsi', 'day', '30', more: ['performer_kind' => 'crew']);
        $this->deal('Beton Servis', 'fixed', '900', more: ['performer_kind' => 'company']);
        $this->assertSame(['crew', 'company'], Performer::whereKeyNot($card->id)->orderBy('id')->pluck('kind')->all());
        // Only a master has a salary, so nobody asks what he is.
        $this->deal('Vaqif', 'month', '1500', more: ['performer_kind' => 'crew']);
        $this->assertSame('person', Performer::firstWhere('name', 'Vaqif')->kind);
        $this->assertSame(4, LogEntry::where('text', 'like', 'Siyahıya yazıldı:%')->count());
    }

    /** Whoever has a phone in the list already is that one, however the number was written. */
    public function test_the_same_phone_is_the_same_person(): void
    {
        $this->deal('Elşən', 'day', '35', more: ['phone' => '050 123 45 67']);
        $other = $this->makeProject('Körpü');
        $other->members()->attach(array_column($this->people, 'id'));
        $this->switchTo('director');
        foreach (['+994 (50) 123-45-67', '0501234567', '50.123.45.67'] as $at => $phone) {
            $form = $this->dealForm("Elşən usta {$at}", 'volume', '8', $this->line("{$at}", '100', project: $other), ['phone' => $phone]);
            $this->post(route('deals.create', $other->id), $form)->assertSessionHasNoErrors()->assertSessionHas('success', 'Razılaşma yazıldı. Siyahıdakı kart götürüldü: Elşən, usta, 050 123 45 67.');
        }
        $this->assertSame([1, 4], [Performer::count(), Performer::sole()->deals()->count()]);
        // Another operator is another phone.
        $this->deal('Vaqif', 'day', '35', more: ['phone' => '055 123 45 67']);
        $this->assertSame(2, Performer::count());
        // Too short to say whose it is.
        $this->deal('Rauf', 'day', '35', more: ['phone' => '123-45']);
        $this->deal('Tural', 'day', '35', more: ['phone' => '123-45']);
        $this->assertSame(4, Performer::count());
    }

    public function test_the_same_name_is_asked_about(): void
    {
        $elshan = $this->performer('Elşən Məmmədov', more: ['speciality' => 'suvaqçı']);
        $form = [...$this->dealForm('Kimsə', 'day', '35'), 'name' => 'elsen  MEMMEDOV', 'phone' => '0551112233'];
        $create = route('deals.create', [$this->project->id, 'nov' => 'gunluk']);
        $page = $this->switchTo('director')->from($create)->followingRedirects()->post($create, $form)->assertOk()->assertSee('Siyahıda bu adla artıq var.')->assertSee('Bu həmin adamdır?')->assertSee('Bəli: Elşən Məmmədov, usta, suvaqçı')->assertSee('Xeyr, başqa adamdır');
        // What has been typed is still there.
        $page->assertSee('value="elsen  MEMMEDOV"', false)->assertSee('value="0551112233"', false);
        $this->assertSame([1, 0], [Performer::count(), $elshan->deals()->count()]);
        // It is him, and now it is known how to reach him.
        $this->post($create, [...$form, 'same' => (string) $elshan->id])->assertSessionHasNoErrors();
        $this->assertSame([1, 1, '0551112233'], [Performer::count(), $elshan->deals()->count(), $elshan->refresh()->phone]);
        // Another one of the same name.
        $this->post($create, [...$this->dealForm('Kimsə', 'day', '40'), 'name' => 'Elşən Məmmədov', 'same' => 'other'])->assertSessionHasNoErrors();
        $this->assertSame(2, Performer::count());
        // Part of a name is another name, so nobody is asked.
        $this->post($create, [...$this->dealForm('Kimsə', 'day', '40'), 'name' => 'Elşən'])->assertSessionHasNoErrors();
        $this->assertSame(3, Performer::count());
        // A number that is none of them is no answer.
        $this->post($create, [...$this->dealForm('Kimsə', 'day', '40'), 'name' => 'Elşən Məmmədov', 'same' => '999999999'])->assertSessionHasErrors('same');
        $this->post($create, [...$this->dealForm($elshan, 'fixed', '40'), 'name' => 'Rauf', 'nov' => 'goture'])->assertSessionHasErrors(['performer_id' => 'Həm siyahıdan seçmisiniz, həm də ad yazmısınız. Birini saxlayın.']);
        $this->post($create, [...$this->dealForm('Rauf', 'day', '40'), 'name' => ''])->assertSessionHasErrors(['name' => 'Siyahıdan seçin və ya adını yazın.']);
        $this->post($create, [...$this->dealForm('Rauf', 'day', '40'), 'name' => null, 'performer_id' => '999999999'])->assertSessionHasErrors(['performer_id' => 'Siyahıdan seçin.']);
    }

    /** At the gate somebody is written down in another form than that of the terms. Pressed twice he has one card, and whoever has been taken off the list in the meantime is chosen anew. */
    public function test_a_card_is_written_once(): void
    {
        $this->switchTo('foreman');
        $write = fn (array $whom) => app(Performers::class)->take($this->people['foreman'], $whom);
        $new = ['name' => 'Rauf', 'same' => 'other', 'form_key' => $this->key()];
        $this->assertTrue($write($new)->is($write($new)));
        $this->assertSame([1, 1], [Performer::count(), LogEntry::where('text', 'like', 'Siyahıya yazıldı:%')->count()]);
        $this->assertRefused('performer_id', 'Bu adam artıq siyahıda yoxdur. Yenidən seçin.', fn () => $write(['performer_id' => 999999999]));
    }

    public function test_the_list_is_searched_without_prices(): void
    {
        $this->switchTo('finance')->get(route('performers'))->assertOk()->assertSee('Hələ heç kim yoxdur. Razılaşmanı layihə rəhbəri yazır.')->assertDontSee('düyməsini basın');
        $this->switchTo('manager')->get(route('performers'))->assertSee('Hələ heç kim yoxdur. Layihədə “Razılaşma yaz” və ya “Texnika gəldi” düyməsini basın.');
        $this->switchTo('finance');
        $this->deal('Elşən Məmmədov', 'day', '35.55', more: ['phone' => '050 123 45 67']);
        $crew = $this->performer('Rəşadın dəstəsi', 'crew', ['speciality' => 'suvaqçı']);
        $this->performer('Vaqif', more: ['speciality' => 'elektrik', 'crew_id' => $crew->id]);
        $list = fn (string $query) => array_values(array_filter(['Elşən Məmmədov', 'Rəşadın dəstəsi', 'Vaqif'], fn (string $name) => str_contains($this->get(route('performers', ['q' => $query]))->assertOk()->getContent(), "<strong>{$name}<")));
        $this->switchTo('foreman');
        $this->assertSame(['Elşən Məmmədov'], $list('elsen'));
        $this->assertSame(['Elşən Məmmədov'], $list('+994501234567'));
        $this->assertSame(['Elşən Məmmədov'], $list('123 45'));
        $this->assertSame(['Rəşadın dəstəsi'], $list('SUVAQCI'));
        $this->assertSame(['Vaqif'], $list('vaqif elektrik'));
        $this->assertSame(3, count($list('')));
        $this->get(route('performers', ['q' => 'yoxdur']))->assertSee('Heç kim tapılmadı.');
        $this->switchTo('director')->get(route('performers'))->assertDontSee('35,55')->assertSee('Usta, elektrik, briqada: Rəşadın dəstəsi');
    }

    /** The list grows for years, so it comes in pages. */
    public function test_a_long_list_comes_in_pages(): void
    {
        Performer::insert(array_map(fn (int $at) => ['kind' => 'person', 'name' => sprintf('Usta %03d', $at), 'user_id' => $this->people['director']->id, 'created_at' => now(), 'updated_at' => now()], range(1, 51)));
        $this->switchTo('director')->get(route('performers'))->assertSee('Usta 050')->assertDontSee('Usta 051')->assertSee('Növbəti səhifə');
        $this->get(route('performers', ['sehife' => 2]))->assertSee('Usta 051')->assertDontSee('Usta 050');
    }

    /** 300 accrued and 500 paid is an advance of 200. In another project he is owed 900, and the one does not pay for the other. */
    public function test_the_card_has_two_totals_that_are_never_added(): void
    {
        $bank = $this->account();
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach([$this->people['foreman']->id, $this->people['finance']->id]);
        $here = $this->deal('Rauf', 'fixed', '300');
        $there = $this->deal('Rauf', 'fixed', '900', project: $bridge);
        $this->accrue($here, who: 'director');
        $this->accrue($there, who: 'director');
        $this->payPerformer($here, $bank, '500', isConfirmed: true);
        $page = $this->said($this->switchTo('director')->get(route('performers.show', $here->performer_id))->assertOk());
        $this->assertStringContainsString('Ona borc, bütün layihələr üzrə 900,00 AZN Artıq avans, bütün layihələr üzrə 200,00 AZN', $page);
        $this->assertStringContainsString('300,00 300,00 500,00 0,00 200,00', $page);
        $this->assertStringContainsString('900,00 900,00 0,00 900,00 0,00', $page);
        // The manager is not in the other project: he only learns that there is one. And he does not see money.
        $page = $this->switchTo('manager')->get(route('performers.show', $here->performer_id))->assertOk()->assertSee('Onun başqa layihədə də razılaşması var.')->assertDontSee('Körpü');
        foreach (['300,00', '500,00', '900,00', '200,00', 'Borc', 'Avans', 'avans'] as $secret) {
            $page->assertDontSee($secret);
        }
        // Nor may he take away a card that has terms where he does not see them.
        $this->project->members()->detach([$this->people['estimator']->id, $this->people['manager']->id]);
        foreach (['estimator', 'manager'] as $who) {
            $this->switchTo($who)->get(route('performers.show', $here->performer_id))->assertOk()->assertSee('Sizin layihələrdə onunla razılaşma yoxdur, amma başqa layihədə var.')->assertDontSee('Məktəb')->assertDontSee('Körpü')->assertDontSee('Kartı sil');
        }
    }

    public function test_a_card_is_corrected(): void
    {
        $crew = $this->performer('Rəşadın dəstəsi', 'crew');
        $this->performer('Vaqif', more: ['phone' => '0551112233']);
        $man = $this->performer('Elşen');
        $page = route('performers.edit', $man->id);
        $form = fn (array $more = []) => ['kind' => 'person', 'name' => 'Elşən', 'phone' => '0501234567', 'speciality' => 'suvaqçı', 'crew_id' => $crew->id, 'note' => 'Yalnız səhər', 'version' => $this->versionOf($page), ...$more];
        $this->switchTo('foreman')->put($page, $form())->assertRedirect(route('performers.show', $man->id))->assertSessionHas('success', 'Kart saxlanıldı.');
        $this->assertSame(['Elşən', '0501234567', 'suvaqçı', $crew->id, 'Yalnız səhər'], array_values($man->refresh()->only(['name', 'phone', 'speciality', 'crew_id', 'note'])));
        $this->get(route('performers.show', $crew->id))->assertSee('Briqadadakı ustalar')->assertSee('Elşən');
        $this->assertSame('Kart dəyişdirildi: Elşən. Əvvəl: Elşen', LogEntry::latest('id')->value('text'));
        $this->from($page)->put($page, $form(['phone' => '+994551112233']))->assertSessionHasErrors(['phone' => 'Bu telefon siyahıda başqasınındır: Vaqif. Nömrəni yoxlayın.']);
        $this->put($page, $form(['name' => '']))->assertSessionHasErrors(['name' => 'Adını yazın.']);
        $this->put($page, $form(['crew_id' => $man->id]))->assertSessionHasErrors(['crew_id' => 'Briqadanı siyahıdan seçin.']);
        // A crew belongs to no other one.
        $second = $this->performer('Tural', more: ['crew_id' => $crew->id]);
        $this->switchTo('foreman')->put(route('performers.edit', $second->id), ['kind' => 'crew', 'name' => 'Turalın dəstəsi', 'crew_id' => (string) $crew->id, 'version' => $this->versionOf(route('performers.edit', $second->id))])->assertSessionHasNoErrors();
        $this->assertSame(['crew', null], array_values($second->refresh()->only(['kind', 'crew_id'])));
        // Somebody works in it, so it stays a crew. A salary is only for a master.
        $this->put(route('performers.edit', $crew->id), ['kind' => 'company', 'name' => 'Rəşad', 'version' => $this->versionOf(route('performers.edit', $crew->id))])->assertSessionHasErrors('kind');
        $this->deal($man, 'month', '1500');
        $this->switchTo('foreman')->put($page, $form(['kind' => 'crew']))->assertSessionHasErrors(['kind' => 'Onun aylıq maaşı var, aylıq maaş isə yalnız usta üçündür.']);
        $this->put($page, $form(['kind' => 'robot']))->assertSessionHasErrors('kind');
    }

    public function test_a_card_goes_only_while_it_has_no_terms(): void
    {
        $crew = $this->performer('Rəşadın dəstəsi', 'crew');
        $man = $this->performer('Elşən', more: ['crew_id' => $crew->id]);
        $this->deal($man, 'day', '35');
        $this->switchTo('manager')->get(route('performers.show', $man->id))->assertOk()->assertDontSee('Kartı sil');
        $this->delete(route('performers.drop', $man->id))->assertSessionHasErrors(['project' => 'Onunla razılaşma var, ona görə kart silinmir.']);
        // Days off that somebody has written for it are no reason to keep it.
        DayOff::create(['kind' => 'leave', 'starts_on' => '2026-12-21', 'ends_on' => '2026-12-22', 'performer_id' => $crew->id, 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
        $this->get(route('performers.show', $crew->id))->assertSee('Kartı sil');
        $this->delete(route('performers.drop', $crew->id))->assertRedirect(route('performers'))->assertSessionHas('success', 'Kart silindi.');
        // Whoever was in the crew is in none now. A second press asks for the same thing.
        $this->assertSame([[$man->id], null, 0], [Performer::pluck('id')->all(), $man->refresh()->crew_id, DayOff::count()]);
        $this->delete(route('performers.drop', $crew->id))->assertRedirect(route('performers'))->assertSessionHasNoErrors();
        $this->get(route('performers.show', $crew->id))->assertNotFound();
    }

    /** Whoever sends an invoice is a supplier, even if he only works. */
    public function test_a_contractor_is_told_from_a_supplier(): void
    {
        $company = $this->performer('Beton Servis', 'company');
        $this->switchTo('director')->get(route('performers.show', $company->id))->assertSee('Kim invoys göndərirsə, o təchizatçıdır')->assertSee(route('suppliers'));
        $this->get(route('deals.create', [$this->project->id, 'nov' => 'goture']))->assertSee('Kim invoys göndərirsə, o təchizatçıdır')->assertSee(route('suppliers'));
    }

    /** The terms are gone, and a payment that was taken back names him still: the page says why the card stays, and offers no button that is refused. */
    public function test_a_card_that_cannot_go_says_why(): void
    {
        $deal = $this->deal('Elşən', 'day', '35', more: ['starts_on' => '2026-12-01']);
        $this->reverse($this->payPerformer($deal, $this->account(), '50', isConfirmed: true))->assertSessionHasNoErrors();
        $this->switchTo('director')->delete(route('deals.drop', [$this->project->id, $deal->id]), ['version' => Deals::version($deal->refresh())])->assertSessionHasNoErrors();
        $why = 'Ona ödəniş yazılıb. Geri alınsa da, kassada adı qalır, ona görə kart silinmir.';
        $url = route('performers.show', $deal->performer_id);
        $this->get($url)->assertOk()->assertSee($why)->assertDontSee('Kartı sil');
        // An old page still has the button, and its refusal is read.
        $this->followingRedirects()->from($url)->delete(route('performers.drop', $deal->performer_id))->assertOk()->assertSee('<p class="note error" role="alert">'.$why.'</p>', false);
        $this->assertSame(1, Performer::count());
    }
}
