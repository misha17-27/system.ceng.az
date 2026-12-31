<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Deal;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Machine;
use App\Models\MoneyOperation;
use App\Models\Notice;
use App\Models\Performer;
use App\Support\Labour\Undone;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\AsksAssistant;
use Tests\BuildsProject;
use Tests\PressesButtons;
use Tests\TestCase;

/** Whoever rents out a machine is paid like a master, and wherever money and debts are named he stands beside them. At the gate and on the list of salaries nobody knows him: his terms are about the machine. */
class MachineMoneyTest extends TestCase
{
    use AsksAssistant, BuildsProject, PressesButtons, RefreshDatabase;

    private const LABEL = 'Ekskavator, 10-AB-123';

    private Account $cash;

    protected function setUp(): void
    {
        parent::setUp();
        // A Monday.
        $this->travelTo('2026-12-21 18:00');
        $this->buildProject();
        $this->line('002', '100');
        $this->cash = $this->account('Kassa', '10000', 'cash');
    }

    /** It has worked six hours at 50, and nobody has paid for it yet. */
    private function earned(string $hours = '6'): Deal
    {
        $deal = $this->came(more: ['came_on' => '2026-12-14']);
        $this->price($deal, '50', '2026-12-14')->assertSessionHasNoErrors();
        $this->worked([$deal->id => $hours]);

        return $deal->refresh();
    }

    private function form(Deal $deal): string
    {
        return route('payments.create', ['usta' => $deal->performer_id, 'layihe' => $deal->project_id]);
    }

    private function seen(string $url, string $who = 'finance'): string
    {
        return $this->said($this->switchTo($who)->get($url)->assertOk());
    }

    /** What somebody still has to read about prices. @return list<string> */
    private function notified(): array
    {
        $names = array_flip(array_map(fn ($user) => $user->id, $this->people));

        return Notice::whereNull('read_at')->where('type', 'wage_price')->get()->map(fn (Notice $notice) => "{$names[$notice->notifiable_id]}: {$notice->data['text']}")->sort()->values()->all();
    }

    /** "Nə etmək lazımdır" as this person reads it. Null if there is none. */
    private function toDo(string $who): ?string
    {
        $parts = explode('<section id="ne-etmeli"', $this->switchTo($who)->get(route('deals', $this->project->id))->assertOk()->getContent(), 2);

        return isset($parts[1]) ? $this->said('<section'.explode('</section>', $parts[1], 2)[0]) : null;
    }

    /** The foreman has written it at the gate. The manager hears that it is there, and those who know what it costs are asked for the price. */
    public function test_a_machine_without_a_price_is_said_once_to_everybody(): void
    {
        $deal = $this->came();
        $text = 'Elçin Quliyev, '.self::LABEL.': 21.12.2026 tarixindən';
        $this->assertSame(["director: {$text}", "finance: {$text}", "manager: {$text}"], $this->notified());
        // The next thing that happens in the project tells nobody a second time.
        $this->rewriteMachine($deal, ['operator' => 'Samir'])->assertSessionHasNoErrors();
        $this->assertCount(3, $this->notified());
        $row = self::LABEL.' 21.12.2026 tarixindən';
        $this->assertSame("Nə etmək lazımdır Qiymət yazılmayıb: 1 Haqqı saatla hesablanmırsa, bunu texnikanın səhifəsində dəyişin. Qiyməti maliyyə əməkdaşı və ya şirkət rəhbəri yazır. Elçin Quliyev, {$row}", $this->toDo('manager'));
        foreach (['finance', 'director'] as $who) {
            $this->assertSame("Nə etmək lazımdır Qiymət yazılmayıb: 1 Razılaşdığınız qiyməti yazın. O vaxta qədər məbləğ məlum deyil. Elçin Quliyev, {$row}", $this->toDo($who));
            $this->get(route('deals', $this->project->id))->assertSee(route('deals.show', $deal->id).'#qiymet');
        }
        $this->assertSame([null, null], array_map($this->toDo(...), ['foreman', 'estimator']));
        // Our own machine has no price that anybody could write.
        $this->came('Kran', null, ['number' => 'KK-1']);
        $this->assertCount(1, Undone::of($this->project->fresh()));
        $this->price($deal, '50', '2026-12-21', who: 'finance')->assertSessionHasNoErrors();
        $this->assertSame([[], 0, null], [$this->notified(), Notice::where('type', 'wage_price')->count(), $this->toDo('director')]);
    }

    /** 300 are earned. 100 are paid, and later 250: 50 of them are ahead. */
    public function test_the_owner_is_paid_like_a_master(): void
    {
        $deal = $this->earned();
        $this->assertStringContainsString("Elçin Quliyev Podratçı, texnika sahibi, {$this->project->title()} Borc: 300,00 AZN", $this->seen(route('payments.create')));
        $page = $this->get($this->form($deal))->assertOk()->assertSee(['Sahibinin invoysu və ya qəbzi', 'Onu ayrıca invoys kimi yazmayın: xərc iki dəfə sayılar.']);
        $form = $this->formOn($page, route('payments.create'));
        $this->assertSame('300,00', $form['amount']);
        $answer = $this->post(route('payments.create'), [...$form, 'amount' => '100', 'account_id' => $this->cash->id, 'photo' => $this->picture('invoys.jpg')])->assertSessionHasNoErrors();
        $this->assertSame(['300.00', '100.00', '200.00', '0.00'], $this->owed($deal));
        $payment = MoneyOperation::latest('id')->firstOrFail();
        $answer->assertRedirect(route('payments.show', $payment->id));
        $this->assertSame(1, $payment->attachments()->count());
        foreach (['Usta və texnika ödənişi', 'Elçin Quliyev'] as $text) {
            $this->assertStringContainsString($text, $this->seen(route('cash')));
        }
        // In the list he stands among the masters.
        $this->payList($this->cash, [$deal->performer_id => '200'])->assertSessionHasNoErrors();
        $this->assertSame(['300.00', '300.00', '0.00', '0.00'], $this->owed($deal));
        $this->payPerformer($deal, $this->cash, '50', isConfirmed: true);
        $this->assertSame(['300.00', '350.00', '0.00', '50.00'], $this->owed($deal));
        // The advance is worked off by the next hours.
        $this->worked([$deal->id => '1'], 1);
        $this->assertSame(['350.00', '350.00', '0.00', '0.00'], $this->owed($deal));
        $card = $this->seen(route('performers.show', $deal->performer_id));
        foreach (['Texnikasını icarəyə verir.', self::LABEL, '350,00'] as $text) {
            $this->assertStringContainsString($text, $card);
        }
        // Whoever sends invoices is a supplier. This one does not.
        $this->assertStringNotContainsString('o təchizatçıdır', $card);
    }

    /** What was paid was paid to him. From then on nobody can say that the machine is somebody else's, or ours. */
    public function test_whose_it_is_stays_once_he_was_paid(): void
    {
        $deal = $this->came(more: ['came_on' => '2026-12-14']);
        $this->payPerformer($deal, $this->cash, '100', isConfirmed: true);
        $url = route('deals.edit', $deal->id);
        $page = $this->switchTo('manager')->get($url)->assertOk()->assertSee(['Bu layihədə Elçin Quliyev üçün ödəniş yazılıb, ona görə texnikanın kimin olduğu dəyişmir.', 'Haqqı necə hesablanır?'])->assertDontSee('Kimindir?');
        // How it is paid is still open: nobody has written its time.
        $form = $this->formOn($page, $url);
        $this->put($url, [...$form, 'whose' => 'own', 'way' => 'trip'])->assertSessionHasNoErrors();
        $this->assertSame(['trip', 'Elçin Quliyev', false], [$deal->refresh()->kind, $deal->performer->name, $deal->machine->is_own]);
        // Nor does the whole thing disappear.
        $version = $this->versionOf($url);
        $this->from($url)->delete(route('deals.drop', [$this->project->id, $deal->id]), ['version' => $version])->assertSessionHasErrors(['project' => 'Bu texnikanın işlədiyi vaxt, hesablama və ya sahibinə ödəniş yazılıb, ona görə silinmir. Gedibsə, “Getdi” düyməsini basın.']);
    }

    /** "Xərci yaz" as finance presses it, with the answer to the question if there was one. */
    private function spends(string $category, string $amount, string $day, array $more = []): TestResponse
    {
        $url = route('expenses.create', ['layihe' => $this->project->id]);

        return $this->switchTo('finance')->from($url)->post(route('expenses.create'), [...array_diff_key($this->expenseForm($amount), ['whom' => 0]), 'category_id' => ExpenseCategory::firstWhere('name', $category)->id, 'spent_on' => $day, 'payee' => 'AZPETROL', ...$more]);
    }

    /** The price of the excavator holds the fuel. 80 for fuel on a day on which it is there are asked about, before it came they are not. */
    public function test_fuel_that_is_in_the_price_already_is_asked_about(): void
    {
        $deal = $this->came(more: ['came_on' => '2026-12-14', 'ticked' => ['fuel']]);
        $question = 'Yanacaq bu texnikanın qiymətinə daxildir: '.self::LABEL.'. Xərc bunun üçündürsə, onu yazmayın: pul iki dəfə sayılar. Başqa şey üçündürsə, bunu təsdiqləyin.';
        $this->spends('Yanacaq', '80', '2026-12-13')->assertSessionHasNoErrors();
        $this->spends('Yanacaq', '80', '2026-12-14')->assertSessionHasErrors(['included' => $question]);
        $this->assertSame(1, Expense::count());
        // Everything that was typed stands there, and beside the question what to do about it.
        $sent = ['form_key' => $this->key()];
        $this->spends('Yanacaq', '80', '2026-12-14', $sent);
        $page = $this->get($url = route('expenses.create', ['layihe' => $this->project->id]))->assertOk()->assertSee(['Yanacaq bu texnikanın qiymətinə daxildir', 'Bəli, bu başqa xərcdir', 'AZPETROL']);
        preg_match('/name="included" value="(\w+)"/', $page->getContent(), $mark);
        // An invented answer is none, and neither is one about another day.
        $this->spends('Yanacaq', '80', '2026-12-14', [...$sent, 'included' => '1'])->assertSessionHasErrors('included');
        $this->spends('Yanacaq', '80', '2026-12-15', [...$sent, 'included' => $mark[1]])->assertSessionHasErrors('included');
        $this->spends('Yanacaq', '80', '2026-12-14', [...$sent, 'included' => $mark[1]])->assertSessionHasNoErrors()->assertSessionHas('success', 'Xərc yazıldı.');
        $this->assertSame(2, Expense::count());
        // The operator and the transport are not in the price.
        $this->spends('Operator', '40', '2026-12-14')->assertSessionHasNoErrors();
        $this->spends('Nəqliyyat', '60', '2026-12-14')->assertSessionHasNoErrors();
        // From the day after it has left nobody asks any more.
        $this->left($deal, '2026-12-18')->assertSessionHasNoErrors();
        $this->spends('Yanacaq', '80', '2026-12-18')->assertSessionHasErrors('included');
        $this->spends('Yanacaq', '80', '2026-12-19')->assertSessionHasNoErrors();
        $this->assertStringEndsWith('?layihe='.$this->project->id, $url);
    }

    public function test_the_operator_and_the_transport_are_asked_about_in_the_same_way(): void
    {
        $this->came(more: ['ticked' => ['operator', 'transport']]);
        $this->came('Kran', 'Elçin Quliyev', ['number' => 'KK-1', 'ticked' => ['operator']]);
        $this->spends('Operator', '40', '2026-12-21')->assertSessionHasErrors(['included' => 'Operator bu texnikaların qiymətinə daxildir: '.self::LABEL.'; Kran, KK-1. Xərc bunun üçündürsə, onu yazmayın: pul iki dəfə sayılar. Başqa şey üçündürsə, bunu təsdiqləyin.']);
        $this->spends('Nəqliyyat', '40', '2026-12-21')->assertSessionHasErrors(['included' => 'Nəqliyyat bu texnikanın qiymətinə daxildir: '.self::LABEL.'. Xərc bunun üçündürsə, onu yazmayın: pul iki dəfə sayılar. Başqa şey üçündürsə, bunu təsdiqləyin.']);
        $this->spends('Yanacaq', '40', '2026-12-21')->assertSessionHasNoErrors();
        // In another project it does not matter.
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach($this->people['finance']);
        $this->spends('Operator', '40', '2026-12-21', ['project_id' => $bridge->id])->assertSessionHasNoErrors();
        // For his own categories the director says what they are about.
        $this->switchTo('director')->from(route('expenses'))->get(route('expenses'))->assertSeeInOrder(['Nəyə aiddir?', 'Usta, briqada və ya podratçı', 'Yanacaq', 'Operator', 'Nəqliyyat']);
        $this->post(route('expenses.category'), ['name' => 'Yükdaşıma', 'covers' => 'transport'])->assertSessionHasNoErrors();
        $this->spends('Yükdaşıma', '40', '2026-12-21')->assertSessionHasErrors('included');
    }

    /** Money for him that somebody writes as an expense becomes his payment, like that of a master. */
    public function test_rent_that_is_written_as_an_expense_becomes_his_payment(): void
    {
        $deal = $this->earned();
        $this->spends('Texnika', '300', '2026-12-21')->assertSessionHasErrors(['whom' => 'Bu layihədə ustalarla və ya texnika sahibləri ilə razılaşma var. Pul onlardan birinindirsə, onu seçin: onun ödənişi açılacaq. Siyahıda yoxdursa, sonuncu sətri seçin.']);
        $this->spends('Texnika', '300', '2026-12-21', ['whom' => $deal->performer_id])->assertRedirect($this->form($deal))->assertSessionHas('warning', fn (string $text) => str_starts_with($text, 'Elçin Quliyev bu layihədə texnikasını icarəyə verir: ona borc razılaşması üzrə hesablanır'));
        $this->assertSame(0, Expense::count());
    }

    /** He is neither at the gate nor on the list of salaries, nor does anybody write a day off for him. Whoever works there himself as well is there for his own work. */
    public function test_nobody_looks_for_him_at_the_gate(): void
    {
        $this->travelTo('2026-12-22 18:00');
        $deal = $this->came(more: ['came_on' => '2026-12-01']);
        $rauf = $this->deal('Rauf', 'day', '35', more: ['starts_on' => '2026-12-01']);
        $day = route('attendance', [$this->project->id, 'gun' => '2026-12-22']);
        $this->switchTo('foreman')->get($day)->assertOk()->assertSee(['Rauf', 'Texnika gəldi'])->assertDontSee('Elçin Quliyev');
        $this->press($day, 'Günü yadda saxla')->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('attendances', ['performer_id' => $deal->performer_id]);
        $this->assertStringNotContainsString('Elçin Quliyev', $this->seen(route('salaries', [$this->project->id, 'ay' => '2026-12']), 'director'));
        $this->switchTo('manager')->get(route('days-off'))->assertOk()->assertSee('Rauf')->assertDontSee('Elçin Quliyev');
        // He brings his machine and works by the day, too.
        $own = $this->deal($deal->performer, 'day', '40', more: ['starts_on' => '2026-12-22']);
        $this->switchTo('foreman')->get($day)->assertOk()->assertSee('Elçin Quliyev');
        $this->mark($own, '2026-12-22');
        $said = $this->seen(route('salaries', [$this->project->id, 'ay' => '2026-12']), 'director');
        $this->assertSame(1, substr_count($said, 'Elçin Quliyev'));
        $this->assertStringNotContainsString(self::LABEL, $said);
        // His own work is over, and the machine stays.
        $this->leave($own, '2026-12-22')->assertSessionHasNoErrors();
        $this->assertSame(['2026-12-22', null], [$own->refresh()->ends_on->format('Y-m-d'), $deal->refresh()->ends_on]);
        $this->assertNull($rauf->refresh()->ends_on);
    }

    /** What nobody has written off yet is named before the project is closed, and it has left with that. */
    public function test_a_closed_project_has_no_machines(): void
    {
        $deal = $this->earned();
        $ours = $this->came('Kran', null, ['number' => 'KK-1', 'came_at' => '17:30']);
        $said = $this->seen(route('projects.show', [$this->project->id, 'bagla' => 1]), 'director');
        $this->assertStringContainsString('Texnika hələ ərazidədir: '.self::LABEL.'; Kran, KK-1. Gedibsə, əvvəlcə “Getdi” düyməsini basın.', $said);
        $this->assertStringContainsString('ustalar və texnika üzrə', $said);
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertSame(['21.12.2026 18:00', '21.12.2026 18:00'], [$deal->refresh()->gone(), $ours->refresh()->gone()]);
        // Nobody writes anything there any more, but everything can still be read.
        $url = route('deals.show', $deal->id);
        $this->switchTo('manager')->get($url)->assertOk()->assertSee('Gedib')->assertDontSee(['Düzəliş et', 'Yaddan çıxan vaxtı yaz']);
        $this->get(route('deals', $this->project->id))->assertOk()->assertDontSee('Texnika gəldi');
        $this->get(route('deals.machine', $this->project->id))->assertRedirect();
        // What is owed is paid all the same, and the machine may stand somewhere else at once.
        $this->payPerformer($deal, $this->cash, '300');
        $this->assertSame(['300.00', '300.00', '0.00', '0.00'], $this->owed($deal));
        $this->travel(1)->minutes();
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach($this->people['foreman']);
        $this->came($deal->machine, 'Elçin Quliyev', ['came_at' => '18:01'], $bridge);
        $this->assertSame(3, Deal::count());
    }

    /** One field for everything: what it is, any part of its number, or whoever rents it out. Beside it stands where it is. */
    /** Whoever closes a project reads that "Getdi" is written with this very minute, and whoever opens it again which machines that was and how it is taken back. */
    public function test_closing_and_opening_say_what_becomes_of_the_machines(): void
    {
        $gone = $this->came('Buldozer', 'Elçin Quliyev', ['number' => 'BB-7', 'came_on' => '2026-12-14']);
        $this->left($gone, '2026-12-18')->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
        $deal = $this->earned();
        // Somebody has written that it comes in a quarter of an hour.
        $crane = $this->came('Kran', null, ['number' => 'KK-1', 'came_at' => '18:16']);
        $ask = fn (): string => $this->seen(route('projects.show', [$this->project->id, 'bagla' => 1]), 'director');
        [$machines, $people] = ['Ərazidə qalan texnikaya “Getdi” kimi bu gün və indiki saat yazılacaq. Layihə yenidən açılsa və texnika hələ ərazidədirsə, bu günü və saatı onun səhifəsində özünüz silməli olacaqsınız.', 'Davam edən razılaşmalara son gün kimi bu gün yazılacaq.'];
        // No master works here, so nothing is said about anybody's terms.
        $this->assertSame([true, false], array_map(fn (string $text) => str_contains($ask(), $text), [$machines, $people]));
        $this->get(route('projects.show', [$this->project->id, 'bagla' => 1]))->assertSee('<a href="'.route('deals', $this->project->id).'#texnika">Texnika hələ ərazidədir', false);
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertSame(['18.12.2026 18:00', '21.12.2026 18:01', '21.12.2026 18:16'], array_map(fn (Deal $one) => $one->refresh()->gone(), [$gone, $deal, $crane]));
        $said = fn (string $names): string => "Layihə bağlananda bu texnikaya “Getdi” yazılıb: {$names}. Hələ ərazidədirsə, “Ustalar və texnika” bölməsində, “Gedən texnika” siyahısında onu açın, “Düzəliş et” düyməsini basın, getdiyi günü və saatı silin.";
        $this->travel(3)->days();
        $this->reopenProject()->assertSessionHas('success', 'Layihə yenidən açıldı. '.$said(self::LABEL.'; Kran, KK-1'));
        // Just that is done, and it goes on working.
        $this->get(route('deals', $this->project->id))->assertSeeInOrder(['İndi ərazidə texnika yoxdur.', 'Gedən texnika', self::LABEL]);
        $this->rewriteMachine($deal, ['gone_on' => '', 'gone_at' => ''])->assertSessionHasNoErrors();
        $this->assertNull($deal->refresh()->gone());
        $this->worked([$deal->id => '2']);
        $this->assertSame(['400.00', '0.00', '400.00', '0.00'], $this->owed($deal));
        // With a master at work both are said, and nothing about what had left before.
        $this->deal('Rauf', 'day', '35');
        $this->assertSame([true, true], array_map(fn (string $text) => str_contains($ask(), $text), [$machines, $people]));
        $this->closeProject()->assertSessionHasNoErrors();
        $this->reopenProject()->assertSessionHas('success', 'Layihə yenidən açıldı. Layihə bağlananda bütün razılaşmalar bitib: kim hələ işləyirsə, onun razılaşmasını açın, “Düzəliş et” düyməsini basın və son günü silin. '.$said(self::LABEL));
        // Everybody has gone by now.
        $this->assertSame([false, false], array_map(fn (string $text) => str_contains($ask(), $text), [$machines, $people]));
        $this->travel(1)->minutes();
        $this->closeProject()->assertSessionHasNoErrors();
        $this->reopenProject()->assertSessionHas('success', fn (string $text) => ! str_contains($text, 'texnikaya'));
        $this->reopenProject()->assertSessionHas('warning', 'Bu layihə onsuz da açıqdır.');
    }

    /** Whoever may not see prices reads on the page of the machine that there is none yet and who writes it, and the question before the project is closed leads him there. */
    public function test_the_page_of_a_machine_says_that_nobody_has_written_its_price(): void
    {
        [$deal, $ours] = [$this->came(more: ['came_on' => '2026-12-14']), $this->came('Kran', null, ['number' => 'KK-1'])];
        [$url, $missing] = [route('deals.show', $deal->id), 'Qiymət hələ yazılmayıb. Qiyməti maliyyə əməkdaşı və ya şirkət rəhbəri yazır.'];
        $asked = function (string $who): array {
            preg_match('/<a href="([^"]+)">(Qiymət yazılmayıb.*?)<\/a>/', $this->switchTo($who)->get(route('projects.show', [$this->project->id, 'bagla' => 1]))->assertOk()->getContent(), $found);

            return array_slice($found, 1);
        };
        // He says how it is paid, but not what it costs.
        $label = 'Qiymət yazılmayıb: Elçin Quliyev, '.self::LABEL;
        $this->assertSame(["{$url}#qiymet", "{$label}. Qiyməti maliyyə əməkdaşı və ya şirkət rəhbəri yazır."], $asked('manager'));
        $this->assertSame([route('deals', $this->project->id).'#ne-etmeli', $label], $asked('director'));
        foreach (['manager', 'foreman', 'estimator'] as $who) {
            $this->switchTo($who)->get($url)->assertOk()->assertSee('<p class="note warning" id="qiymet">', false);
            $this->assertStringContainsString($missing, $this->seen($url, $who));
        }
        // Whoever writes it has the box for it instead, and ours costs nothing.
        foreach (['finance', 'director'] as $who) {
            $this->assertStringNotContainsString($missing, $page = $this->seen($url, $who));
            $this->assertStringContainsString('Qiyməti yaz', $page);
        }
        $this->assertStringNotContainsString('Qiymət', $this->seen(route('deals.show', $ours->id), 'manager'));
        // Hours are written all the same.
        $this->worked([$deal->id => '2']);
        $this->assertStringContainsString($missing, $this->seen($url, 'manager'));
        $this->price($deal, '50', '2026-12-14')->assertSessionHasNoErrors();
        $page = $this->seen($url, 'manager');
        $this->assertSame([false, false], [str_contains($page, 'yazılmayıb. Qiyməti'), str_contains($page, '50,00')]);
        // In a closed project nobody can write one any more, so nobody is told who does.
        $other = $this->came('Buldozer', more: ['number' => 'BB-7']);
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('Qiyməti maliyyə', $this->seen(route('deals.show', $other->id), 'manager'));
    }

    public function test_the_search_says_where_a_machine_is(): void
    {
        $bridge = $this->makeProject('Körpü');
        $deal = $this->came(more: ['site_id' => $this->project->sites()->where('code', 'B01')->value('id')]);
        $this->came($this->machine('Kran', 'KK-1'), 'Murad Əliyev', project: $bridge, who: 'director');
        $this->machine('Traktor', null, isOwn: true);
        $find = fn (string $text, string $who = 'foreman'): string => $this->seen(route('search', ['q' => $text]), $who);
        foreach (['ekskavator', '10ab123', 'EKSKAVATOR 10'] as $text) {
            $this->assertStringContainsString('Texnika '.self::LABEL." Elçin Quliyev {$this->project->title()}, B01", $find($text), $text);
        }
        $this->switchTo('foreman')->get(route('search', ['q' => 'ekskavator']))->assertSee(route('machines.show', $deal->machine_id));
        // His own card and his machine.
        $said = $find('quliyev');
        $this->assertStringContainsString('Ustalar və podratçılar Elçin Quliyev', $said);
        $this->assertStringContainsString(self::LABEL, $said);
        $this->assertStringContainsString('Kran, KK-1 Murad Əliyev Başqa layihədədir', $find('kran'));
        $this->assertStringNotContainsString('Körpü', $find('kran'));
        $this->assertStringContainsString("Kran, KK-1 Murad Əliyev {$bridge->title()}", $find('kran', 'director'));
        $this->assertStringContainsString('Traktor Bizimdir İndi heç yerdə deyil', $find('traktor'));
        // Whoever does not see the people does not see the machines either.
        foreach (['buyer', 'storekeeper'] as $who) {
            $this->assertStringContainsString('heç nə tapılmadı', $find('ekskavator', $who));
        }
        // "borc" and his name open his card.
        $this->switchTo('finance')->get(route('search', ['q' => 'borc quliyev']))->assertRedirect(route('performers.show', $deal->performer_id));
    }

    /** Whoever asks aloud hears the same as on the pages. */
    public function test_the_assistant_knows_the_machines(): void
    {
        $this->allow('director', 'foreman', 'finance');
        $deal = $this->earned();
        $this->came('Kran', null, ['number' => 'KK-1']);
        $this->assertStringContainsString('Texnika ərazidə: '.self::LABEL.'; Kran, KK-1', $this->asks('foreman', 'project', ['project' => 'Məktəb']));
        $this->assertStringContainsString('texnika işləyib: '.self::LABEL.', 6 saat', $this->asks('foreman', 'reports'));
        $said = $this->asks('finance', 'debts');
        $this->assertStringContainsString('Ustalar və texnika üzrə borc: bütün layihələr, cəmi 300,00 AZN', $said);
        $this->assertStringContainsString('Elçin Quliyev, texnika sahibi: borc 300,00 AZN', $said);
        $this->assertStringContainsString('300,00 AZN', $this->asks('finance', 'debts', ['performer' => 'Quliyev']));
        $this->assertStringContainsString(self::LABEL, $this->asks('foreman', 'search', ['text' => 'ekskavator']));
        $this->payPerformer($deal, $this->cash, '100');
        $this->assertStringContainsString('Usta və texnika ödənişi', $this->asks('finance', 'cash'));
    }

    /** The manager of another project is no manager here: he is told nothing about its machines. */
    public function test_nobody_is_told_about_a_project_of_others(): void
    {
        $other = $this->person('stranger', [Role::Manager]);
        $this->people['stranger'] = $other;
        $deal = $this->came();
        $this->assertSame(['director', 'finance', 'manager'], array_map(fn (string $line) => explode(':', $line)[0], $this->notified()));
        $this->switchTo($other)->get(route('deals.show', $deal->id))->assertNotFound();
        $this->get(route('machines.show', $deal->machine_id))->assertOk()->assertSee('Sizin layihələrdə olmayıb, amma başqa layihədə olub.')->assertDontSee($this->project->title());
        $this->get(route('performers.show', $deal->performer_id))->assertOk()->assertDontSee([$this->project->title(), self::LABEL]);
        $this->assertSame([1, 1], [Machine::count(), Performer::count()]);
    }
}
