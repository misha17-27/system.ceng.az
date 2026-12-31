<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Attachment;
use App\Models\Deal;
use App\Models\LogEntry;
use App\Models\MoneyOperation;
use App\Models\Project;
use App\Support\Money\Wages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\TestCase;

/** Masters are paid one by one or by a list: what stands in the boxes, how much of it is an advance, and what comes back. */
class PerformerPaymentsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private Account $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-28 10:00');
        $this->buildProject();
        $this->cash = $this->account('Kassa', '10000', 'cash');
    }

    /** Somebody whose work is done, so all of it is owed to him. */
    private function owes(string $whom, string $amount, ?Project $project = null, array $more = []): Deal
    {
        $deal = $this->deal($whom, 'fixed', $amount, more: $more, project: $project);
        $this->accrue($deal, who: 'director');

        return $deal;
    }

    private function bridge(): Project
    {
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach(array_map(fn (string $who) => $this->people[$who]->id, ['manager', 'foreman', 'finance']));

        return $bridge;
    }

    private function form(Deal $deal): string
    {
        return route('payments.create', ['usta' => $deal->performer_id, 'layihe' => $deal->project_id]);
    }

    /** "Ödənişi yaz" on the page of one master. */
    private function pays(Deal $deal, string $amount, array $more = []): TestResponse
    {
        return $this->switchTo('finance')->from($this->form($deal))->post(route('payments.create'), [
            'performer_id' => $deal->performer_id, 'project_id' => $deal->project_id, 'account_id' => $this->cash->id, 'amount' => $amount, 'happened_on' => today()->format('Y-m-d'), 'form_key' => $this->key(), ...$more,
        ]);
    }

    /** What the tick says "yes" to. */
    private static function tick(TestResponse $page): string
    {
        return preg_match('/name="advance" value="(\w+)"/', $page->assertOk()->getContent(), $found) ? $found[1] : '';
    }

    /** @return list<string> the rows of a page as somebody reads them */
    private function rows(TestResponse $page): array
    {
        preg_match_all('/<(a|div) class="row".*?<\/\1>/s', $page->assertOk()->getContent(), $found);

        return array_map($this->said(...), $found[0]);
    }

    /** @return array<int, string> what stands in the boxes of the list, by the number of a master */
    private static function boxes(TestResponse $page): array
    {
        preg_match_all('/name="rows\[(\d+)\]" value="([^"]*)"/', $page->assertOk()->getContent(), $found);

        return array_combine(array_map(intval(...), $found[1]), $found[2]);
    }

    /** Suppliers and masters stand in one list, those who are owed something on top. */
    public function test_whom_to_pay(): void
    {
        $bridge = $this->bridge();
        $here = $this->owes('Elşən', '440');
        $this->deal($here->performer, 'day', '30', project: $bridge);
        $rauf = $this->deal($this->performer('Rauf', more: ['phone' => '050 123 45 67', 'speciality' => 'suvaqçı']), 'day', '35');
        $this->owes('Beton Servis', '900', $bridge, ['performer_kind' => 'company']);
        $line = $this->line('1', '100');
        $this->bring($line, '10', '10');
        $this->invoice([[$line, '10', '10']]);
        $this->supplier->update(['voen' => '1234567890']);

        $page = $this->switchTo('finance')->get(route('payments'))->assertOk()->assertSee('Ödəniş yaz')->assertDontSee('Təchizatçıya ödəniş yaz');
        $page = $this->get(route('payments.create'));
        $everybody = [
            "Beton Servis Podratçı, {$bridge->title()} Borc: 900,00 AZN", "Elşən Usta, {$this->project->title()} Borc: 440,00 AZN", 'Metal MMC Təchizatçı Borc: 100,00 AZN',
            "Elşən Usta, {$bridge->title()}", "Rauf Usta, suvaqçı, {$this->project->title()}",
        ];
        $this->assertSame($everybody, $this->rows($page));
        $page->assertSee($this->form($here))->assertSee(route('payments.create', ['techizatci' => $this->supplier->id]), false);
        // Anybody is found by the name or by the phone, a supplier by his tax number, too.
        $find = fn (string $words) => $this->rows($this->switchTo('finance')->get(route('payments.create', ['q' => $words])));
        $this->assertSame([[$everybody[1], $everybody[3]], [$everybody[4]], [$everybody[4]], [$everybody[2]], []], array_map($find, ['elsen', '+994 50 123-45-67', 'suvaqçı', '1234567890', 'Vaqif']));
        $this->get(route('payments.create', ['q' => 'Vaqif']))->assertSee('Heç kim tapılmadı');

        // He has left, and nothing is owed to him: he is not in the way any more, but whoever looks for him finds him.
        $this->travelTo('2026-12-29 10:00');
        $this->leave($rauf, '2026-12-28')->assertSessionHasNoErrors();
        $this->assertNotContains($everybody[4], $this->rows($this->switchTo('finance')->get(route('payments.create'))));
        $this->assertSame([$everybody[4]], $find('Rauf'));
        // In a closed project there is only the debt to pay.
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertSame([[], [$everybody[1], $everybody[3]]], [$find('Rauf'), $find('Elşən')]);
        // Another person of the office does not see the bridge.
        $bridge->members()->detach($this->people['finance']->id);
        $this->assertSame([$everybody[1], $everybody[2]], $this->rows($this->switchTo('finance')->get(route('payments.create'))));
    }

    /** Nobody is there yet: the page says what to do first. */
    public function test_an_empty_list_says_what_to_do_first(): void
    {
        $this->supplier->delete();
        $this->switchTo('finance')->get(route('payments.create'))->assertOk()->assertSee('Təchizatçı siyahısı boşdur')->assertSee('Usta, podratçı və texnika sahibi layihədə yazılandan sonra burada görünür');
    }

    /** 500 m² at 8, and 180 of them are accepted: 1 440. After 400 and 600 the box says 440, and the work has cost no more than before. */
    public function test_the_debt_stands_in_the_box(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->line('1', '500', more: ['name' => 'Suvaq']), ['quantity' => '500']);
        $this->accepted($deal->line, '180', [$deal->id => '180']);
        $page = $this->switchTo('finance')->get($this->form($deal))->assertOk()->assertSee('name="amount" type="text"  value="1440,00"', false);
        $this->assertStringContainsString("Elşən Usta, {$this->project->title()} Borc 1 440,00 AZN", $this->said($page));
        foreach (['400', '600'] as $amount) {
            $answer = $this->pays($deal, $amount)->assertSessionHasNoErrors()->assertSessionHas('success');
            $answer->assertRedirect(route('payments.show', MoneyOperation::latest('id')->value('id')));
        }
        $this->get($this->form($deal))->assertSee('value="440,00"', false);
        $this->assertSame([['1440.00', '1000.00', '440.00', '0.00'], '1440.00', '9000.00'], [$this->owed($deal), (string) $this->wages()->of($this->project->id)->accrued, $this->balance($this->cash)]);
        // The first one comes back: the money to the account, and the debt to the same man in the same project.
        $first = MoneyOperation::oldest('id')->first();
        $this->reverse($first)->assertSessionHasNoErrors()->assertRedirect(route('payments.show', $first->id));
        $this->assertSame([['1440.00', '600.00', '840.00', '0.00'], '9400.00'], [$this->owed($deal), $this->balance($this->cash)]);
        $this->get($this->form($deal))->assertSee('value="840,00"', false);
    }

    /** The page says how much of it is more than the debt, and the tick is about that sum and no other. */
    public function test_more_than_the_debt_is_asked_about(): void
    {
        $deal = $this->owes('Rauf', '440');
        $this->switchTo('finance')->get($this->form($deal))->assertDontSee('name="advance"', false);
        $this->pays($deal, '600', ['document' => 'Qəbz 5'])->assertSessionHasErrors(['advance' => 'Ona borc '.azn('440').' AZN-dir: '.azn('160').' AZN avans olacaq. Avans verirsinizsə, bunu təsdiqləyin.'])->assertRedirect($this->form($deal));
        $page = $this->get($this->form($deal))->assertSee('Bəli, '.azn('160').' AZN avans verilir')->assertSee('value="600"', false)->assertSee('value="Qəbz 5"', false);
        $tick = self::tick($page);
        // He has said yes to 160, and not to 260.
        $this->pays($deal, '700', ['advance' => $tick])->assertSessionHasErrors('advance');
        $this->get($this->form($deal))->assertSee('Bəli, '.azn('260').' AZN avans verilir')->assertDontSee('checked', false);
        $this->assertSame(0, MoneyOperation::count());
        $this->pays($deal, '600', ['advance' => $tick, 'document' => 'Qəbz 5'])->assertSessionHasNoErrors();
        $payment = MoneyOperation::sole();
        $this->assertSame(['advance', '600.00', 'Qəbz 5', ['440.00', '600.00', '0.00', '160.00']], [$payment->purpose, $payment->amount, $payment->document, $this->owed($deal)]);
        $page = $this->get(route('payments.show', $payment->id))->assertOk()->assertSee('Avans')->assertSee(route('performers.show', $deal->performer_id), false);
        $this->assertStringContainsString("Ödəniş № {$payment->id} Rauf , 28.12.2026", $this->said($page));
        // Somebody else has paid him while the page was open: what is typed is more than the debt now.
        $this->pays($deal, '100')->assertSessionHasErrors(['advance' => 'Ona borc yoxdur: '.azn('100').' AZN avans olacaq. Avans verirsinizsə, bunu təsdiqləyin.']);
        // A page that was open too long: the button is pressed again, and it is one payment.
        $key = ['form_key' => $payment->form_key, 'advance' => $tick];
        $this->pays($deal, '600', $key)->assertRedirect(route('payments.show', $payment->id))->assertSessionHas('warning');
        $this->assertSame(1, MoneyOperation::count());
    }

    /** "Why is it so little?" The page says what is not in the debt yet, on the page of one master and in the list. */
    public function test_what_is_not_in_the_debt_yet(): void
    {
        [$waits, $unknown, $daily, $clear] = [$this->deal('Elşən', 'fixed', '440'), $this->deal('Kamil', 'fixed', who: 'manager'), $this->deal('Rauf', 'day', '35'), $this->owes('Vaqif', '70')];
        $this->accrue($waits);
        $texts = [
            '440,00 AZN hesablanıb, amma hələ təsdiqlənməyib. Təsdiqlənəndə borca əlavə olunacaq.' => [true, false, false, false],
            'İşinin qiyməti hələ yazılmayıb, ona görə borc natamam ola bilər.' => [false, true, false, false],
            'Hələ hesablanmayan günlər borca daxil deyil.' => [false, false, true, false],
        ];
        foreach ([$waits, $unknown, $daily, $clear] as $at => $deal) {
            $page = $this->said($this->switchTo('finance')->get($this->form($deal))->assertOk());
            $this->assertSame(array_column($texts, $at), array_map(fn (string $text) => str_contains($page, $text), array_keys($texts)));
        }
        $list = $this->said($this->get(route('payments.list', $this->project->id)));
        foreach (['Elşən Usta Darvazanın quraşdırılması 0,00 gözləyir: 440,00 0,00', 'Kamil Usta Darvazanın quraşdırılması 0,00 natamam 0,00', 'Rauf Usta Günlük 0,00 0,00', 'Vaqif Usta Darvazanın quraşdırılması 70,00 0,00'] as $row) {
            $this->assertStringContainsString($row, $list);
        }
    }

    /** 300 accrued and 500 paid are an advance of 200. It covers neither the 70 of somebody else nor his own 900 in another project. */
    public function test_every_project_is_paid_for_itself(): void
    {
        $bridge = $this->bridge();
        $here = $this->owes('Rauf', '300');
        $there = $this->owes('Rauf', '900', $bridge);
        $other = $this->owes('Vaqif', '70');
        $this->pays($here, '500');
        $this->pays($here, '500', ['advance' => self::tick($this->get($this->form($here)))])->assertSessionHasNoErrors();
        $said = fn (Deal $deal) => $this->said($this->switchTo('finance')->get($this->form($deal)));
        $this->assertStringContainsString("Rauf Usta, {$this->project->title()} Borc 0,00 AZN Avans 200,00 AZN", $said($here));
        $this->assertStringContainsString("Rauf Usta, {$bridge->title()} Borc 900,00 AZN Nə qədər", $said($there));
        $this->assertStringContainsString("Vaqif Usta, {$this->project->title()} Borc 70,00 AZN Nə qədər", $said($other));
        // He works in two projects, so which of them is asked first.
        $this->get(route('payments.create', ['usta' => $here->performer_id]))->assertRedirect(route('payments.create', ['q' => 'Rauf']));
        $this->get(route('payments.create', ['usta' => $other->performer_id]))->assertRedirect($this->form($other));
    }

    public function test_what_is_not_written(): void
    {
        $deal = $this->owes('Rauf', '440');
        $poor = $this->account('Seyf', '100', 'cash', 5);
        $this->pays($deal, '100.01', ['account_id' => $poor->id])->assertSessionHasErrors(['amount' => '«Seyf» hesabında cəmi '.azn('100').' AZN var. Bundan çox çıxmaq olmaz.']);
        $this->pays($deal, '100', ['account_id' => $poor->id, 'happened_on' => '2026-12-22'])->assertSessionHasErrors('happened_on');
        $this->pays($deal, '100', ['happened_on' => '2026-12-29'])->assertSessionHasErrors('happened_on');
        foreach (['', 'yüz', '0', '-5', '1,234', '1000,123', '9999999999,9999', '10000000000'] as $amount) {
            $this->pays($deal, $amount)->assertSessionHasErrors('amount');
            // The page shows it again with what is wrong, and does not ask about an advance of a sum that is none.
            $this->pays($deal, $amount);
            $this->get($this->form($deal))->assertOk()->assertSee('value="'.$amount.'"', false)->assertDontSee('name="advance"', false);
        }
        $this->pays($deal, '100', ['account_id' => ''])->assertSessionHasErrors('account_id');
        // Somebody of the list who has nothing to do with this project.
        $this->pays($deal, '100', ['performer_id' => $this->performer('Vaqif')->id])->assertSessionHasErrors('project');
        $this->pays($deal, '100', ['performer_id' => 999])->assertNotFound();
        // A project of somebody else.
        $this->pays($deal, '100', ['project_id' => $this->makeProject('Bağça')->id])->assertNotFound();
        $this->get(route('payments.create', ['usta' => $deal->performer_id, 'layihe' => Project::latest('id')->value('id')]))->assertNotFound();
        $this->get(route('payments.create', ['usta' => 999]))->assertNotFound();
        $this->assertSame(0, MoneyOperation::count());
    }

    /** Whatever happens in a closed project, a debt is still paid. There will be no work for an advance. */
    public function test_in_a_closed_project_only_the_debt_is_paid(): void
    {
        [$deal, $free] = [$this->owes('Rauf', '440'), $this->deal('Vaqif', 'day', '35')];
        $this->closeProject()->assertSessionHasNoErrors();
        $this->switchTo('finance')->get($this->form($deal))->assertOk()->assertSee('value="440,00"', false)->assertSee('Layihə bağlanıb: yalnız borcu ödəmək olar.');
        $this->pays($deal, '441')->assertSessionHasErrors(['amount' => 'Layihə bağlanıb: yalnız borcu ödəmək olar, '.azn('440').' AZN.']);
        // There is nothing to say yes to.
        $this->get($this->form($deal))->assertOk()->assertDontSee('name="advance"', false);
        $this->pays($deal, '440')->assertSessionHasNoErrors();
        $this->assertSame('last', MoneyOperation::sole()->purpose);
        foreach ([$deal, $free] as $paid) {
            $this->get($this->form($paid))->assertOk()->assertSee('Layihə bağlanıb və ona borc yoxdur')->assertDontSee('Ödənişi yaz');
        }
    }

    /** The signed receipt may be put beside the payment. It says what somebody earns, so it opens to those who may know. */
    public function test_the_paper_of_a_payment(): void
    {
        $deal = $this->owes('Rauf', '440');
        $text = fn (): UploadedFile => UploadedFile::fake()->create('qebz.txt', 3, 'text/plain');
        $this->pays($deal, '100', ['photo' => $text()])->assertSessionHasErrors('photo');
        $this->pays($deal, '100', ['photo' => $text()]);
        $this->get($this->form($deal))->assertSee('Fayl seçmişdinizsə, onu yenidən seçin')->assertSee('Yalnız JPG, PNG və ya PDF faylı qəbul edilir.')->assertSee('value="100"', false);
        $this->assertSame([0, 0], [MoneyOperation::count(), Attachment::count()]);
        $this->pays($deal, '100', ['photo' => $this->picture('qebz.jpg')])->assertSessionHasNoErrors();
        $file = Attachment::sole();
        // It lies with the project, so whoever looks for it by hand finds it there.
        $this->assertStringStartsWith("attachments/{$this->project->code}/payment/2026-12/", $file->path);
        Storage::disk('local')->assertExists($file->path);
        $this->get(route('payments.show', MoneyOperation::sole()->id))->assertOk()->assertSee('qebz.jpg')->assertSee(route('files.show', $file->id), false);
        $this->get(route('files.show', $file->id))->assertOk();
        $this->switchTo('manager')->get(route('files.show', $file->id))->assertNotFound();
        $this->get(route('payments.show', MoneyOperation::sole()->id))->assertNotFound();
    }

    /** 440, 300 and 200 are owed; 440, 300 and 1 000 are paid: three operations, 1 740 less in the cash box, 800 of it in advance. With 1 739 there is not one. */
    public function test_a_list_is_paid_at_once(): void
    {
        [$elshan, $rauf, $kamil] = [$this->owes('Elşən', '440')->performer_id, $this->owes('Rauf', '300')->performer_id, $this->owes('Kamil', '200')->performer_id];
        [$sums, $poor, $box] = [[$elshan => '440', $rauf => '300', $kamil => '1 000'], $this->account('Seyf', '1739', 'cash'), $this->account('Qutu', '1740', 'cash')];
        $url = route('payments.list', $this->project->id);
        $page = $this->switchTo('finance')->get($url);
        $this->assertSame([$elshan => '', $kamil => '', $rauf => ''], self::boxes($page));
        // More than the debt is asked about here as well.
        $this->payList($box, $sums)->assertRedirect($url)->assertSessionHasErrors(['advance' => 'Cəmi '.azn('1740').' AZN yazılıb. Borcdan çoxdur: Kamil '.azn('800').' AZN. Bu pul avans olacaq. Avans verirsinizsə, bunu təsdiqləyin.']);
        $page = $this->get($url)->assertSee('Bəli, cəmi '.azn('800').' AZN avans verilir');
        $this->assertSame([$elshan => '440', $kamil => '1 000', $rauf => '300'], self::boxes($page), 'what was typed is still there');
        $tick = self::tick($page);
        $this->payList($poor, $sums, ['advance' => $tick])->assertSessionHasErrors(['account_id' => '«Seyf» hesabında cəmi '.azn('1739').' AZN var, siyahıda isə '.azn('1740').' AZN yazılıb. Heç kimə ödəniş yazılmadı.']);
        $this->assertSame([0, '1739.00', '1740.00'], [MoneyOperation::count(), $this->balance($poor), $this->balance($box)]);

        $this->payList($box, $sums, ['advance' => $tick, 'photo' => $this->picture('siyahi.jpg')])->assertSessionHasNoErrors()->assertRedirect(route('deals', $this->project->id))->assertSessionHas('success', '3 nəfərə ödəniş yazıldı, cəmi '.azn('1740').' AZN.');
        $payments = MoneyOperation::orderBy('id')->get();
        $this->assertSame([['part', '440.00'], ['advance', '1000.00'], ['part', '300.00']], $payments->map(fn (MoneyOperation $payment) => [$payment->purpose, $payment->amount])->all());
        $this->assertSame([1, 3, '0.00', ['0.00', '0.00', '0.00'], ['0.00', '800.00', '0.00']], [
            $payments->unique('list_key')->count(), $payments->unique('id')->count(), $this->balance($box), array_map(fn (int $who) => (string) $this->wages()->debt($who, $this->project->id)->debt, [$elshan, $kamil, $rauf]),
            array_map(fn (int $who) => (string) $this->wages()->debt($who, $this->project->id)->advance, [$elshan, $kamil, $rauf]),
        ]);
        $this->assertSame("Siyahı ilə ödəniş yazıldı, 3 nəfər: Elşən (№ {$payments[0]->id}); Kamil (№ {$payments[1]->id}); Rauf (№ {$payments[2]->id})", LogEntry::latest('id')->value('text'));
        // One paper for all of them. Every payment leads to it and to the others of the same list.
        $file = Attachment::sole();
        foreach ($payments as $payment) {
            $page = $this->get(route('payments.show', $payment->id))->assertOk()->assertSee('siyahi.jpg')->assertSee(route('files.show', $file->id), false)->assertSee('Eyni siyahı ilə ödənilib');
            $this->assertSame(['Elşən', 'Kamil', 'Rauf'], array_values(array_filter(['Elşən', 'Kamil', 'Rauf'], fn (string $name) => str_contains($this->said($page), $name))));
        }
        // Each of them is taken back by itself.
        $this->reverse($payments[1])->assertSessionHasNoErrors();
        $this->assertSame(['200.00', '1000.00', '0.00'], [(string) $this->wages()->debt($kamil, $this->project->id)->debt, $this->balance($box), (string) $this->wages()->debt($elshan, $this->project->id)->debt]);
    }

    /** "Borcları yaz" puts the debts into the boxes that are still empty. Nobody is paid by that. */
    public function test_the_debts_are_put_into_the_boxes(): void
    {
        [$elshan, $rauf, $kamil] = [$this->owes('Elşən', '440')->performer_id, $this->owes('Rauf', '300')->performer_id, $this->deal('Kamil', 'day', '35')->performer_id];
        $url = route('payments.list', $this->project->id);
        $this->payList($this->cash, [$elshan => '', $rauf => '120,5', $kamil => ''], ['action' => 'fill', 'account_id' => '', 'happened_on' => '2026-12-27'])->assertSessionHasNoErrors()->assertRedirect($url);
        $page = $this->get($url)->assertSee('value="2026-12-27"', false);
        $this->assertSame([$elshan => '440,00', $rauf => '120,5', $kamil => ''], self::boxes($page));
        $this->assertStringContainsString('2 nəfər üçün cəmi 560,50 AZN yazılıb. Ödəniş hələ yazılmayıb', $this->said($page));
        // Whoever presses Enter in a box only gets the sum.
        $this->payList($this->cash, [$elshan => '40', $rauf => '', $kamil => ''], ['action' => 'count']);
        $page = $this->get($url);
        $this->assertSame([$elshan => '40', $rauf => '', $kamil => ''], self::boxes($page));
        $this->assertStringContainsString('1 nəfər üçün cəmi 40,00 AZN yazılıb. Ödəniş hələ yazılmayıb', $this->said($page));
        // A slip of the pen stays in its box, and the page says what is wrong with it.
        $this->payList($this->cash, [$elshan => 'qırx', $rauf => '', $kamil => ''], ['action' => 'fill'])->assertSessionHasErrors("rows.{$elshan}");
        $this->assertSame([$elshan => 'qırx', $rauf => '', $kamil => ''], self::boxes($this->get($url)));
        $this->assertSame(0, MoneyOperation::count());
    }

    /** Only counting writes nothing, and a browser gives no file away twice: whoever has chosen the photo of the signed list has to choose it again. */
    public function test_a_photo_that_was_chosen_too_early_is_asked_for_again(): void
    {
        $who = $this->owes('Elşən', '440')->performer_id;
        foreach (['fill' => '', 'count' => '40'] as $action => $sum) {
            $this->payList($this->cash, [$who => $sum], ['action' => $action, 'photo' => $this->picture('siyahi.jpg')])->assertSessionHasNoErrors();
            $this->assertStringContainsString('düyməsini basın. Siyahının fotosunu yenidən seçin.', $this->said($this->get(route('payments.list', $this->project->id))));
            $this->payList($this->cash, [$who => $sum], ['action' => $action]);
            $this->get(route('payments.list', $this->project->id))->assertDontSee('yenidən seçin');
        }
    }

    /** The list is signed on paper. A browser prints the box of the day in its own order: 01/04/2027 is the fourth of January to one and the first of April to another. */
    public function test_the_day_on_the_paper_is_written_by_hand(): void
    {
        $this->owes('Elşən', '440');
        $html = $this->switchTo('finance')->get(route('payments.list', $this->project->id))->assertOk()->assertSee('<p class="paper">Tarix: ____', false)->getContent();
        $this->assertMatchesRegularExpression('/<div class="noprint">\s*<div class="field[^"]*">\s*<label for="happened_on"/', $html);
    }

    public function test_what_is_missing_in_the_list_is_said_at_its_box(): void
    {
        $who = $this->owes('Elşən', '440')->performer_id;
        $url = route('payments.list', $this->project->id);
        $this->payList($this->cash, [$who => ''])->assertSessionHasErrors(['rows' => 'Heç kimə məbləğ yazılmayıb. Ödədiyiniz adamın qarşısında məbləği yazın.']);
        $this->payList($this->cash, [$who => '']);
        $this->get($url)->assertSee('Heç kimə məbləğ yazılmayıb');
        $this->payList($this->cash, [$who => '0'])->assertSessionHasErrors('rows');
        $this->payList($this->cash, [$who => 'yüz'], ['account_id' => '', 'happened_on' => '2026-12-29'])->assertSessionHasErrors(["rows.{$who}", 'account_id', 'happened_on']);
        foreach (['1,234', '1000,123', '9999999999,9999', '10000000000'] as $amount) {
            $this->payList($this->cash, [$who => $amount])->assertSessionHasErrors("rows.{$who}")->assertSessionDoesntHaveErrors('rows');
            $this->payList($this->cash, [$who => $amount]);
            $this->get($url)->assertOk()->assertSee('value="'.$amount.'"', false)->assertDontSee('name="advance"', false);
        }
        $this->payList($this->cash, [$who => '100'], ['happened_on' => '2026-11-01'])->assertSessionHasErrors('happened_on');
        $this->payList($this->cash, [$who => '100'], ['photo' => UploadedFile::fake()->create('siyahi.txt', 3, 'text/plain')])->assertSessionHasErrors('photo');
        $this->post($url, ['rows' => 'yüz'])->assertStatus(400);
        $this->assertSame(0, MoneyOperation::count());
    }

    /** The page is slow, and the button is pressed once more. */
    public function test_the_same_list_is_paid_once(): void
    {
        $who = $this->owes('Elşən', '440')->performer_id;
        $key = ['form_key' => $this->key()];
        $this->payList($this->cash, [$who => '100'], $key)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->payList($this->cash, [$who => '100'], $key)->assertSessionHasNoErrors()->assertRedirect(route('deals', $this->project->id))->assertSessionHas('warning', 'Bu siyahı artıq yazılıb, təkrar yazılmadı. Səhv varsa, həmin ödənişi geri alın.');
        $this->assertSame([1, '9900.00'], [MoneyOperation::count(), $this->balance($this->cash)]);
    }

    /** A colleague has paid some of them while the page was open. The second one is told who, sees how it stands now, and presses again. */
    public function test_an_old_list_says_what_has_changed(): void
    {
        [$elshan, $rauf, $vaqif] = [$this->owes('Elşən', '440'), $this->owes('Rauf', '300'), $this->deal('Vaqif', 'day', '35')];
        $url = route('payments.list', $this->project->id);
        $seen = $this->switchTo('finance')->versionOf($url);
        $this->pays($elshan, '400')->assertSessionHasNoErrors();
        // What was paid to somebody else does not stand in the way.
        $this->payList($this->cash, [$elshan->performer_id => '', $rauf->performer_id => '100'], ['version' => $seen])->assertSessionHasNoErrors();
        $sums = [$elshan->performer_id => '440', $rauf->performer_id => '200'];
        $this->payList($this->cash, $sums, ['version' => $seen])->assertSessionHasErrors([
            'project' => 'Siz yazarkən bu siyahı dəyişib. Dəyişən yerlər aşağıda göstərilib. Yazdıqlarınız yerindədir: yoxlayın və düyməni yenidən basın.',
            "rows.{$elshan->performer_id}" => 'Dəyişib. Əvvəl: borc '.azn('440').' AZN. İndi: borc '.azn('40').' AZN.', "rows.{$rauf->performer_id}" => 'Dəyişib. Əvvəl: borc '.azn('300').' AZN. İndi: borc '.azn('200').' AZN.',
        ]);
        $page = $this->get($url);
        $this->assertSame([$elshan->performer_id => '440', $rauf->performer_id => '200', $vaqif->performer_id => ''], self::boxes($page));
        $this->assertSame(2, MoneyOperation::count());
        // The two buttons that write nothing show the debts of now, so they say it as well.
        foreach (['fill', 'count'] as $action) {
            $this->payList($this->cash, $sums, ['version' => $seen, 'action' => $action])->assertSessionHasErrors(['project', "rows.{$elshan->performer_id}", "rows.{$rauf->performer_id}"]);
        }
        // Now they know, and what they press is what they mean.
        $this->payList($this->cash, [$elshan->performer_id => '40', $rauf->performer_id => '200'], ['version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $this->assertSame([4, '9260.00'], [MoneyOperation::count(), $this->balance($this->cash)]);

        // Somebody has gone, and there is no box for him any more. Whatever was typed for him is not lost without a word.
        $seen = $this->versionOf($url);
        $this->travelTo('2026-12-29 10:00');
        $this->leave($vaqif, '2026-12-28')->assertSessionHasNoErrors();
        $this->payList($this->cash, [$vaqif->performer_id => '50'], ['version' => $seen])->assertSessionHasErrors(['project' => 'Siz yazarkən bu siyahı dəyişib. Vaqif artıq siyahıda deyil: işi bitib və ona borc yoxdur. Yoxlayın və düyməni yenidən basın.']);
        // Nobody finds out by trying who works in other projects.
        $this->payList($this->cash, [999 => '50'])->assertSessionHasErrors('project');
        $this->assertSame(4, MoneyOperation::count());
    }

    /** An advance changes the list as well, although nothing is owed before it and after it. */
    public function test_an_advance_that_was_given_meanwhile(): void
    {
        $who = $this->deal('Vaqif', 'day', '35')->performer_id;
        $url = route('payments.list', $this->project->id);
        $seen = $this->switchTo('finance')->versionOf($url);
        $this->payList($this->cash, [$who => '100']);
        $tick = self::tick($this->get($url));
        $this->payList($this->cash, [$who => '100'], ['advance' => $tick])->assertSessionHasNoErrors();
        $this->payList($this->cash, [$who => '100'], ['advance' => $tick, 'version' => $seen])->assertSessionHasErrors(["rows.{$who}" => 'Dəyişib. Əvvəl: borc yoxdur. İndi: avans '.azn('100').' AZN.']);
        $this->assertSame(1, MoneyOperation::count());
    }

    /** Whoever works here today or is owed something. */
    public function test_who_stands_in_the_list(): void
    {
        $url = route('payments.list', $this->project->id);
        $this->switchTo('finance')->get($url)->assertOk()->assertSee('Ödəniləcək heç kim yoxdur')->assertDontSee('<form method="post" action="'.$url, false);
        $elshan = $this->owes('Elşən', '440');
        $rauf = $this->deal('Rauf', 'day', '35');
        $kamil = $this->deal('Kamil', 'day', '35', more: ['starts_on' => '2026-12-30']);
        $vaqif = $this->deal('Vaqif', 'day', '35');
        $this->owes('Beton Servis', '900', $this->bridge(), ['performer_kind' => 'company']);
        $names = fn () => array_keys(self::boxes($this->switchTo('finance')->get($url)));
        $this->assertSame([$elshan->performer_id, $rauf->performer_id, $vaqif->performer_id], $names());
        $this->travelTo('2026-12-30 10:00');
        $this->leave($vaqif, '2026-12-29')->assertSessionHasNoErrors();
        $this->leave($elshan, '2026-12-28')->assertSessionHasNoErrors();
        $this->assertSame([$elshan->performer_id, $kamil->performer_id, $rauf->performer_id], $names());
        $page = $this->get($url)->assertSee('Darvazanın quraşdırılması')->assertSee('Çap et')->assertSee('İmza')->assertSee('Borcları yaz');
        $this->assertSame(1, preg_match_all('/class="btn( wide)?"/', explode('<main>', $page->getContent())[1]), 'one main button');
        // Nobody is given an advance in a closed project.
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertSame([$elshan->performer_id], $names());
        $this->payList($this->cash, [$elshan->performer_id => '441'])->assertSessionHasErrors(["rows.{$elshan->performer_id}" => 'Layihə bağlanıb: yalnız borcu ödəmək olar, '.azn('440').' AZN.']);
        $this->payList($this->cash, [$elshan->performer_id => '440'])->assertSessionHasNoErrors();
        $this->assertSame('last', MoneyOperation::sole()->purpose);
        $this->get($url)->assertSee('Ödəniləcək heç kim yoxdur');
    }

    /** From the list of whom to pay to the list of one project. If there are several, the project is chosen on the way. */
    public function test_the_way_to_the_list(): void
    {
        $here = route('payments.list', $this->project->id);
        $this->switchTo('finance')->get(route('payments.create'))->assertDontSee('Siyahı ilə ödə');
        $this->owes('Elşən', '440');
        $this->switchTo('finance')->get(route('payments.create'))->assertSee('Siyahı ilə ödə')->assertSee($here, false);
        $this->get(route('deals', $this->project->id))->assertSee($here, false);
        $this->owes('Rauf', '900', $bridge = $this->bridge());
        $choice = route('payments.create', ['siyahi' => 1]);
        $this->switchTo('finance')->get(route('payments.create'))->assertSee($choice, false)->assertDontSee($here, false);
        $this->get($choice)->assertOk()->assertSee('Siyahı hansı layihə üçündür?')->assertSee($here, false)->assertSee(route('payments.list', $bridge->id), false);
        // Nobody but those who write payments gets there, and nobody to a project of others.
        $bridge->members()->detach($this->people['finance']->id);
        $this->switchTo('finance')->get(route('payments.list', $bridge->id))->assertNotFound();
        $this->post(route('payments.list', $bridge->id))->assertNotFound();
        foreach (['manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'customer', 'admin'] as $who) {
            $this->switchTo($who)->get($here)->assertForbidden();
            $this->post($here)->assertForbidden();
        }
    }

    /** The account is asked once for the whole sum, and thirty payments take as many questions as three. */
    public function test_many_are_paid_with_as_many_questions_as_few(): void
    {
        $paid = function (int $from, int $many): array {
            $sums = [];
            foreach (range($from, $from + $many - 1) as $number) {
                $sums[$this->owes("Usta {$number}", '100')->performer_id] = '100';
            }
            $asked = $this->asked(fn () => $this->payList($this->cash, $sums)->assertSessionHasNoErrors());

            return [count($asked), count(preg_grep('/ from "money_operations" where "from_account_id" is not null and "from_account_id" = \? and "happened_on" </', $asked))];
        };
        // The first page after somebody has come in reads a little more than all the others.
        [, [$few, $once]] = [$paid(1, 2), $paid(3, 3)];
        $this->assertSame([[$few, 1], 1], [$paid(10, 30), $once]);
        $this->assertSame([35, '6500.00'], [MoneyOperation::count(), $this->balance($this->cash)]);
    }

    /** What was paid in the days that somebody asks about. A payment that was taken back stands there, and does not count. */
    public function test_the_payments_on_the_card(): void
    {
        $bridge = $this->bridge();
        [$here, $there] = [$this->deal('Rauf', 'day', '35', more: ['starts_on' => '2026-11-01']), $this->deal('Rauf', 'day', '35', more: ['starts_on' => '2026-11-01'], project: $bridge)];
        $bank = $this->account(daysAgo: 60);
        [$first, $second, $third, $fourth] = array_map(fn (array $paid) => $this->payPerformer($paid[0], $bank, $paid[2], ['happened_on' => $paid[1]], isConfirmed: true)->id, [
            [$here, '2026-11-20', '110'], [$here, '2026-12-05', '120'], [$there, '2026-12-06', '130'], [$here, '2026-12-07', '7'],
        ]);
        $this->reverse(MoneyOperation::latest('id')->first())->assertSessionHasNoErrors();
        $card = fn (array $days = []) => $this->get(route('performers.show', ['id' => $here->performer_id, ...$days]));
        $payments = fn (TestResponse $page) => explode('id="odenisler"', $page->getContent())[1];
        $this->switchTo('finance');
        $page = $card();
        $this->assertSame([
            "Avans, {$this->project->title()} 07.12.2026, Ödəniş № {$fourth} Geri alınıb", "Avans, {$bridge->title()} 06.12.2026, Ödəniş № {$third} 130,00 AZN", "Avans, {$this->project->title()} 05.12.2026, Ödəniş № {$second} 120,00 AZN",
        ], $this->rows($page));
        $this->assertStringContainsString('Bu dövrdə ödənilib: 250,00 AZN', $this->said($payments($page)));
        $page->assertSee(route('payments.show', $third), false)->assertSee(route('payments.create', ['usta' => $here->performer_id]), false)->assertSee('value="2026-12-01"', false);
        $page = $card(['bas' => '2026-11-01', 'son' => '2026-11-30']);
        $this->assertSame(["Avans, {$this->project->title()} 20.11.2026, Ödəniş № {$first} 110,00 AZN"], $this->rows($page));
        // Nothing was paid in these days, so the page says when it was. The money of the 7th has come back.
        $page = $card(['bas' => '2026-12-20', 'son' => '2026-12-28']);
        $this->assertStringContainsString('Bu dövrdə ona ödəniş yazılmayıb. Son ödəniş: 06.12.2026', $this->said($payments($page)));
        $card(['bas' => '2026-12-20', 'son' => '2026-12-10'])->assertOk()->assertSee('Dövrün sonu əvvəlindən tez ola bilməz.');
        $card(['bas' => 'dünən'])->assertOk()->assertSee('role="alert"', false);
        // Only of one's own projects, and only for those who may know what he earns.
        $bridge->members()->detach($this->people['finance']->id);
        $this->switchTo('finance');
        $this->assertCount(2, $this->rows($card()));
        $this->switchTo('foreman');
        $this->assertStringNotContainsString('id="odenisler"', $card()->getContent());
        // An estimator who sees prices reads the sums, but the page of a payment is not open to him.
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->switchTo('estimator');
        $page = $card();
        $this->assertStringContainsString('120,00 AZN', $this->said($page));
        $page->assertDontSee(route('payments.show', $second), false)->assertDontSee('Ödəniş yaz');
    }

    /** Where the project is closed, only a debt is paid. Without one the next page would say that nobody of this name was found. */
    public function test_there_is_no_button_where_nothing_can_be_paid(): void
    {
        $bridge = $this->bridge();
        $here = $this->owes('Rauf', '440');
        $this->deal('Rauf', 'fixed', '100', project: $bridge);
        $says = 'Yuxarıdakı layihələr bağlanıb və ona borc yoxdur, ona görə ödəniş yazılmır.';
        $card = fn (Deal $deal) => $this->switchTo('finance')->get(route('performers.show', $deal->performer_id))->assertOk();
        $button = '<a class="btn" href="'.route('payments.create', ['usta' => $here->performer_id]).'">';
        $this->switchTo('director')->post(route('projects.close', $this->project->id))->assertSessionHasNoErrors();
        $card($here)->assertSee($button, false)->assertDontSee('ona görə ödəniş yazılmır');
        $this->switchTo('director')->post(route('projects.close', $bridge->id))->assertSessionHasNoErrors();
        // He is still owed 440.
        $card($here)->assertSee($button, false)->assertDontSee('ona görə ödəniş yazılmır');
        $this->payPerformer($here, $this->cash, '440');
        $card($here)->assertDontSee($button, false)->assertSee($says);
        // Whoever pays nobody reads nothing of it.
        $this->switchTo('director')->get(route('performers.show', $here->performer_id))->assertSee($says);
        $this->people['manager']->forceFill(['can_view_costs' => true])->save();
        $this->switchTo('manager')->get(route('performers.show', $here->performer_id))->assertOk()->assertDontSee('ona görə ödəniş yazılmır');
    }

    /** What a master is paid is told apart from all the rest wherever payments stand. */
    public function test_the_payment_stands_in_the_lists(): void
    {
        $deal = $this->owes('Rauf', '440');
        $payment = $this->payPerformer($deal, $this->cash, '100', ['document' => 'Qəbz 5']);
        $this->assertSame(["{$payment->title()}, Rauf 28.12.2026, {$this->project->title()}, Qismən 100,00 AZN"], $this->rows($this->switchTo('finance')->get(route('payments'))));
        $this->assertStringContainsString("Usta və texnika ödənişi Rauf, Qismən, {$this->project->title()}, Qəbz 5", $this->said($this->get(route('cash'))));
        $this->assertStringContainsString('Kassa 10 000,00 0,00 100,00', $this->said($this->get(route('cash.report'))));
        $this->reverse($payment)->assertSessionHasNoErrors();
        $this->assertStringContainsString("Geri alındı: Usta və texnika ödənişi Rauf, Qismən, {$this->project->title()}, Qəbz 5 Səbəb: Səhv yazılıb", $this->said($this->get(route('cash'))));
    }

    public function test_what_people_type_is_shown_as_text(): void
    {
        $evil = '<script>alert(1)</script>';
        $deal = $this->owes("Usta {$evil}", '440', more: ['title' => "Qapı {$evil}"]);
        $deal->performer->update(['speciality' => $evil, 'note' => $evil]);
        $payment = $this->payPerformer($deal, $this->cash, '40', ['document' => $evil]);
        $this->payList($this->cash, [$deal->performer_id => '10']);
        foreach ([route('payments.create'), route('payments.create', ['q' => $evil]), $this->form($deal), route('payments.list', $this->project->id), route('payments'), route('payments.show', $payment->id), route('performers.show', $deal->performer_id), route('cash'), route('expenses.create', ['layihe' => $this->project->id]), route('search', ['q' => 'usta'])] as $url) {
            $page = $this->switchTo('finance')->get($url)->assertOk()->assertDontSee($evil, false);
            $url === route('expenses.create', ['layihe' => $this->project->id]) || $page->assertSee($evil);
        }
        // The refusals name him as well.
        $this->pays($deal, '5000');
        $this->get($this->form($deal))->assertOk()->assertDontSee($evil, false);
        $this->payList($this->cash, [$deal->performer_id => '5000']);
        $this->get(route('payments.list', $this->project->id))->assertOk()->assertSee('Borcdan çoxdur')->assertDontSee($evil, false);
        $this->post(route('expenses.create'), $this->expenseForm('5', ['whom' => $deal->performer_id]));
        $this->get($this->form($deal))->assertOk()->assertSee('razılaşma ilə işləyir')->assertDontSee($evil, false);
    }

    /** Whoever writes down the money of the customer says what it was for. Nobody was asked before. */
    public function test_what_the_money_of_the_customer_is_for(): void
    {
        $form = ['project_id' => $this->project->id, 'to_account_id' => $this->cash->id, 'amount' => '5000', 'happened_on' => '2026-12-28'];
        $url = route('cash.create', 'daxilolma');
        $page = $this->switchTo('finance')->get($url)->assertOk();
        foreach (['Bu nə ödənişidir?', 'Avans', 'Aralıq ödəniş', 'Yekun ödəniş'] as $text) {
            $page->assertSee($text);
        }
        $this->from($url)->post($url, [...$form, 'form_key' => $this->key()])->assertSessionHasErrors(['purpose' => 'Siyahıdan seçin.']);
        $this->from($url)->post($url, [...$form, 'purpose' => 'whole', 'form_key' => $this->key()])->assertSessionHasErrors('purpose');
        $this->from($url)->post($url, [...$form, 'purpose' => 'part', 'photo' => UploadedFile::fake()->create('akt.txt', 3, 'text/plain'), 'form_key' => $this->key()])->assertSessionHasErrors('photo');
        $this->assertSame(0, MoneyOperation::count());
        $this->post($url, [...$form, 'purpose' => 'part', 'photo' => $this->picture('tapsiriq.jpg'), 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $income = MoneyOperation::sole();
        $this->assertSame(['part', 'Aralıq ödəniş', 'tapsiriq.jpg'], [$income->purpose, $income->purposeName(), $income->attachments()->sole()->original_name]);
        $file = route('files.show', Attachment::sole()->id);
        $this->get(route('cash'))->assertSee('Aralıq ödəniş')->assertSee($file, false);
        // It was written before this was asked.
        MoneyOperation::create(['kind' => 'customer_income', 'project_id' => $this->project->id, 'to_account_id' => $this->cash->id, 'amount' => '10', 'happened_on' => '2026-12-01', 'user_id' => $this->people['finance']->id]);
        $this->get(route('cash'))->assertSee('növü yazılmayıb');
        // Somebody of another project reads neither the kind nor the paper.
        $this->project->members()->detach($this->people['finance']->id);
        $this->switchTo('finance')->get(route('cash'))->assertOk()->assertDontSee('Aralıq ödəniş')->assertDontSee('tapsiriq.jpg')->assertDontSee($file, false);
        $this->get($file)->assertNotFound();
    }

    /** Terms and money of every master of every project of the office, read at once. */
    public function test_whom_to_pay_is_asked_with_as_many_questions_for_many(): void
    {
        $asked = fn (): int => count($this->asked(fn () => $this->switchTo('finance')->get(route('payments.create'))->assertOk()));
        [$bridge] = [$this->bridge(), $this->owes('Elşən', '440')];
        $this->owes('Rauf', '900', $bridge);
        // The first page after somebody has come in reads a little more than all the others.
        [, $few] = [$asked(), $asked()];
        foreach (range(1, 12) as $number) {
            $this->owes("Usta {$number}", '100', $number % 2 ? $bridge : null);
        }
        $this->assertSame($few, $asked());
        $this->assertCount(14, (new Wages([$this->project->id, $bridge->id]))->debts);
    }

    /** @return list<string> what the database was asked meanwhile */
    private function asked(callable $work): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        DB::disableQueryLog();

        return array_column(DB::getQueryLog(), 'query');
    }
}
