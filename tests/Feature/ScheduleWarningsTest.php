<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\InvoiceLine;
use App\Models\LogEntry;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\Notice;
use App\Models\PreparationTemplate;
use App\Models\PurchaseOrder;
use App\Models\Receipt;
use App\Models\ScheduleMaterial;
use App\Models\ScheduleTask;
use App\Models\User;
use App\Support\Notices;
use App\Support\Role;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\WorkMaterial;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\ChecksSchedule;
use Tests\OrdersFromDrawings;
use Tests\TestCase;

/** What the works need by which day, and who is told about it when. */
class ScheduleWarningsTest extends TestCase
{
    use ChecksSchedule, OrdersFromDrawings, RefreshDatabase;

    /** What this work needs of this material, as it is counted today. */
    private function needs(ScheduleTask $task, EstimateLine|ExtraMaterial|null $item = null): WorkMaterial
    {
        return (new Schedule($this->project->fresh()))->materials()->sole(fn (WorkMaterial $need) => $need->work->task->id === $task->id && (! $item || $need->row->ref() === $item->ref()));
    }

    /** @return array{0: string, 1: list<string>} its state; what is here, comes in time, comes too late and is missing */
    private function supplied(WorkMaterial $need): array
    {
        return [$need->state(), array_map(fn ($number) => (string) $number->strippedOfTrailingZeros()->toScale(0), [$need->here, $need->coming, $need->delayed, $need->missing])];
    }

    // ---- the last day to buy

    /** On the site on the 15th, less two days for the approval, one for the acceptance, five for the delivery and one in reserve, and no Sunday counts. */
    public function test_the_last_day_to_buy_is_counted_in_working_days(): void
    {
        $task = $this->inForce($line = $this->line('5', '100'), '100', '2027-03-15', '2027-03-20', ['delivery_days' => '5']);
        $this->assertSame('09.03.2027', $this->needs($task)->buyBy()->format('d.m.Y'));
        $this->putMaterial($task, $line, ['delivery_days' => '5', 'acceptance_days' => '1', 'approval_days' => '2', 'reserve_days' => '1'])->assertSessionHasNoErrors();
        $need = $this->needs($task);
        $this->assertSame(['15.03.2027', '13.03.2027', '04.03.2027'], array_map(fn ($day) => $day->format('d.m.Y'), [$need->neededOn(), $need->arriveBy(), $need->buyBy()]));
        $this->putMaterial($task, $line, ['delivery_days' => '5', 'acceptance_days' => '1', 'approval_days' => '2', 'reserve_days' => '1', 'days_before' => '3']);
        $this->assertSame(['11.03.2027', '01.03.2027'], [$this->needs($task)->neededOn()->format('d.m.Y'), $this->needs($task)->buyBy()->format('d.m.Y')]);
        $this->assertSays(['Bütün işə: işin həcmi qədər. Çatdırılma: 5 iş günü, qəbul: 1 iş günü, sifarişçinin təsdiqi: 2 iş günü, ehtiyat: 1 iş günü, işdən 3 iş günü əvvəl sahədə olmalıdır.', '11.03.2027 01.03.2027 Alınmalıdır'], $this->page('schedule.show', $task->id));
        // The terms stand in the form as they were written, and an empty box for the delivery means that nobody knows it.
        $form = $this->switchTo('manager')->get(route('schedule.material', [$task->id, 'movqe' => $line->ref()]))->assertOk()->getContent();
        foreach (['delivery_days' => '5', 'acceptance_days' => '1', 'approval_days' => '2', 'reserve_days' => '1', 'days_before' => '3'] as $field => $days) {
            $this->assertMatchesRegularExpression("/name=\"{$field}\"[^>]*value=\"{$days}\"/", $form);
        }
        $this->putMaterial($task, $line, [])->assertSessionHasNoErrors();
        $this->assertSame([null, 0, 0], [($row = ScheduleMaterial::sole())->delivery_days, $row->acceptance_days, $row->days_before]);
        $this->assertSays(['Çatdırılma müddəti yazılmayıb'], $this->page('schedule.show', $task->id));
        $this->assertSays(['çatdırılma müddəti yazılmayıb'], $this->schedule('materiallar'));
        // The delivery takes a month: it should have been bought long ago.
        $this->putMaterial($task, $line, ['delivery_days' => '25']);
        $this->assertSame(['missed', '13.02.2027'], [$this->needs($task)->state(), $this->needs($task)->buyBy()->format('d.m.Y')]);
        $this->assertSays(['Alış vaxtı keçib'], $this->schedule('materiallar'));
        $this->assertSays(['Dam örtüyü (B01-005) 100 m² alınmalıdır, son alış günü 13.02.2027 keçib. İş: Dam örtüyü, 15.03.2027'], $this->schedule());
    }

    /** What is in the store and what is ordered goes to the work that begins first. */
    public function test_the_first_work_is_served_first(): void
    {
        $line = $this->line('5', '100');
        $late = $this->planned($line, '40', '2027-04-05', '2027-04-10', ['title' => '2-ci mərtəbə', 'delivery_days' => '5']);
        $early = $this->planned($line, '60', '2027-03-15', '2027-03-20', ['title' => '1-ci mərtəbə', 'delivery_days' => '5']);
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->assertSame([['short', ['0', '0', '0', '60']], ['short', ['0', '0', '0', '40']]], [$this->supplied($this->needs($early)), $this->supplied($this->needs($late))]);
        $this->bring($line, '20', '12');
        $order = $this->buy([[$this->decided($line, '50'), '50', '10']], ['expected_on' => '2027-03-10']);
        $this->assertSame([['coming', ['20', '40', '0', '0']], ['short', ['0', '10', '0', '30']]], [$this->supplied($this->needs($early)), $this->supplied($this->needs($late))]);
        $this->assertSame([$order->id => '2027-03-10'], $this->needs($early)->orders);
        // Asked for and not decided yet: it still has to be bought, but nobody has to ask again.
        $this->ask($line, '25');
        $this->assertNumbers(['25', '5'], [$this->needs($late)->asked, $this->needs($late)->toAsk()]);
        $this->assertSays(['25 m² üçün sifariş yazılıb, hələ təchizatçıya verilməyib', 'Sifariş et'], $this->page('schedule.show', $late->id));
        $this->receive($order, '50');
        $this->assertSame([['ready', ['60', '0', '0', '0']], ['short', ['10', '0', '0', '30']]], [$this->supplied($this->needs($early)), $this->supplied($this->needs($late))]);
        $this->assertSays(['1-ci mərtəbə 15.03.2027 tarixinə 60 m² 60 m² 0 m² 0 m² 09.03.2027 Yerindədir', '2-ci mərtəbə 05.04.2027 tarixinə 40 m² 10 m² 0 m² 30 m² 30.03.2027 Alınmalıdır Sifariş et'], $this->schedule('materiallar'));
        // Half of the first work is done with half of the material: the other half is still here for it.
        $this->travelTo('2027-03-17 18:00');
        $this->move($line, 'ver', '60')->assertSessionHasNoErrors();
        $this->approve($this->reported([[$line, '30']], [[$line, '30']]));
        $this->assertNumbers(['30', '30'], [($need = $this->needs($early))->needed, $need->here]);
    }

    /** An order that will come too late does not count as one that comes in time, and one without a day does. */
    public function test_an_order_counts_only_if_it_comes_in_time(): void
    {
        $task = $this->inForce($line = $this->line('5', '100'), '100', '2027-03-15', '2027-03-20', ['delivery_days' => '5']);
        $this->putMaterial($task, $line, ['delivery_days' => '5', 'acceptance_days' => '2']);
        $order = $this->buy([[$this->decided($line, '100'), '100', '10']]);
        $this->assertSame(['coming', ['0', '100', '0', '0']], $this->supplied($this->needs($task)));
        $order->forceFill(['expected_on' => '2027-03-12'])->save();
        $this->assertSame('coming', $this->needs($task)->state());
        $order->forceFill(['expected_on' => '2027-03-13'])->save();
        $this->assertSame(['delayed', ['0', '0', '100', '0']], $this->supplied($this->needs($task)));
        $this->assertFalse($this->needs($task)->isOverdue());
        $this->assertSays(['15.03.2027 tarixinə 100 m² 0 m² 100 m² (gec gələcək) 0 m² 06.03.2027 Gec gələcək'], $this->schedule('materiallar'));
        $order->forceFill(['expected_on' => '2027-02-20'])->save();
        $this->assertTrue($this->needs($task)->isOverdue());
        $this->assertSays(['(gecikir)'], $this->schedule('materiallar'));
    }

    /** Another material than the line of the work itself: as much of it as was said, and less when a part of the work is done. */
    public function test_a_work_needs_other_materials_as_well(): void
    {
        $task = $this->inForce($plaster = $this->work('5', '200'), '200', '2027-03-15', '2027-03-20');
        $mix = $this->line('6', '3000', more: ['kind' => 'material', 'name' => 'Quru qarışıq', 'unit' => 'kq']);
        $this->assertStringContainsString('Material yazılmayıb.', $this->page('schedule.show', $task->id));
        $this->putMaterial($task, $mix)->assertSessionHasErrors('quantity');
        $this->putMaterial($task, $mix, ['quantity' => '1000', 'delivery_days' => '-1'])->assertSessionHasErrors(['delivery_days' => 'Gün sayı mənfi ola bilməz.']);
        // Plastering itself is no material.
        $this->putMaterial($task, $plaster, ['quantity' => '1000'])->assertNotFound();
        $this->assertSaidIn('materiallar', 'Yazıldı: Quru qarışıq.', $this->putMaterial($task, $mix, ['quantity' => '1000', 'delivery_days' => '3']));
        $this->putMaterial($task, $mix, ['quantity' => '900', 'delivery_days' => '4'])->assertSessionHasNoErrors();
        $this->assertSame([1, '900.0000', 4], [ScheduleMaterial::count(), ($row = ScheduleMaterial::sole())->quantity, $row->delivery_days]);
        $this->travelTo('2027-03-16 18:00');
        $this->approve($this->reported([[$plaster, '50']]));
        $this->assertNumbers(['675'], [$this->needs($task)->needed]);
        // Whoever asks from here has everything in the form already.
        $page = $this->switchTo('foreman')->get($this->needs($task)->askUrl($this->project))->assertOk();
        $page->assertSee('value="675"', false)->assertSee('value="2027-03-16"', false)->assertSee('İş qrafiki: Dam örtüyü, 15.03.2027');
        foreach (['abc', '0', '99999999999999999999', (string) ($row->id + 100000)] as $wrong) {
            $this->assertMatchesRegularExpression('/<input[^>]*name="quantity"[^>]*value=""/', $this->get(route('requests.create', [$this->project->id, 'qrafik' => $wrong, 'movqe' => $mix->ref()]))->assertOk()->getContent());
        }
        $this->dropMaterial($task, $row)->assertSessionHas('success', 'Material bu işdən çıxarıldı.');
        $this->delete(route('schedule.material.drop', [$task->id, $row->id]))->assertSessionHasNoErrors();
        $this->assertSame(0, ScheduleMaterial::count());
    }

    /** Opens the form of a material that stands in no list and sends it. */
    private function describe(ScheduleTask $task, string $name, array $more = [], string $who = 'manager'): TestResponse
    {
        $page = route('schedule.material', [$task->id, 'elave' => 1, 'esas' => $more['esas'] ?? 'yox']);
        $version = $this->switchTo($who)->versionOf($page);

        return $this->from($page)->post(route('schedule.material', $task->id), [
            'esas' => 'yox', 'name' => $name, 'unit' => 'ədəd', 'site_id' => $task->line()->sole()->site_id, 'extra_reason' => 'Smetada yoxdur', 'quantity' => '4000', 'version' => $version, ...$more,
        ]);
    }

    /** Screws and tape stand in no estimate, and nobody has asked for them yet. Whoever plans the work knows of them first. */
    public function test_a_material_that_the_estimate_does_not_have_can_be_described_for_a_work(): void
    {
        $board = $this->line('6', '400', 'B02', ['kind' => 'material', 'name' => 'Alçipan']);
        $task = $this->inForce($this->work('5', '200', 'B02'), '200', '2027-03-15', '2027-03-20');
        $list = route('schedule.material', $task->id);
        $this->switchTo('manager')->get(route('schedule.material', [$task->id, 'q' => 'şrup']))->assertOk()->assertSee('Uyğun material tapılmadı')->assertSee("{$list}?elave=1");
        $this->get("{$list}?elave=1")->assertOk()->assertSee('Bu əlavə detaldır?');
        $this->get("{$list}?elave=1&esas=sec")->assertOk()->assertSee('Əsas materialı seçin')->assertSee(e("{$list}?elave=1&esas={$board->ref()}"), false);
        // The material of a work is nearly always for the building of that work.
        $form = $this->get("{$list}?elave=1&esas={$board->ref()}")->assertOk()->assertSee('Əsas material: B02-006 Alçipan')->assertSee('Bütün işə nə qədər lazımdır?');
        $form->assertSee("<option value=\"{$board->site_id}\" selected>", false);

        $this->describe($task, '', ['unit' => '', 'extra_reason' => '', 'quantity' => ''])->assertSessionHasErrors(['name', 'unit', 'extra_reason', 'quantity']);
        $this->describe($task, 'Şrup 3,5x25', ['delivery_days' => '-1'])->assertSessionHasErrors(['delivery_days']);
        $this->assertSame([0, 0], [ExtraMaterial::count(), ScheduleMaterial::count()]);
        $this->assertSaidIn('materiallar', 'Yazıldı: Şrup 3,5x25.', $this->describe($task, 'Şrup 3,5x25', ['esas' => $board->ref(), 'delivery_days' => '3']));
        $this->describe($task, 'Lent', ['unit' => 'm', 'quantity' => '300'], 'director')->assertSessionHasNoErrors()->assertSessionHas('success', 'Yazıldı: Lent.');
        [$screws, $tape] = ExtraMaterial::orderBy('id')->get()->all();
        $this->assertSame(['ədəd', 'Smetada yoxdur', $board->id, $board->site_id, $this->people['manager']->id], array_values($screws->only(['unit', 'reason', 'parent_line_id', 'site_id', 'user_id'])));
        $this->assertSame(['m', null, $this->people['director']->id], array_values($tape->only(['unit', 'parent_line_id', 'user_id'])));

        // From now on they are like any other material of the work.
        $this->assertSays(["B02-ƏM{$screws->id} Şrup 3,5x25", 'Bütün işə: 4 000 ədəd. Çatdırılma: 3 iş günü.', "B02-ƏM{$tape->id} Lent", 'Bütün işə: 300 m.'], $this->page('schedule.show', $task->id));
        $this->assertSays(['Şrup 3,5x25', 'Lent'], $this->schedule('materiallar'));
        $this->assertSame(['11.03.2027', 'short'], [$this->needs($task, $screws)->buyBy()->format('d.m.Y'), $this->needs($task, $screws)->state()]);
        $this->switchTo('foreman')->get($this->needs($task, $screws)->askUrl($this->project))->assertOk()->assertSee('value="4000"', false);
        // The estimator has to look at it as soon as somebody asks for it.
        $isTold = fn () => Notice::where('type', 'extra')->where('notifiable_id', $this->people['estimator']->id)->exists();
        $this->assertFalse($isTold());
        $this->buy([[$this->decided($screws, '4000'), '4000', '0.05']], ['expected_on' => '2027-03-10']);
        $this->assertTrue($isTold());
        $this->assertSame(['coming', ['0', '4000', '0', '0']], $this->supplied($this->needs($task, $screws)));
        // What nobody has asked for goes with the work that needed it.
        $this->dropMaterial($task, $task->materials()->where('extra_material_id', $tape->id)->sole())->assertSessionHasNoErrors();
        $this->assertSame([$screws->id], ExtraMaterial::pluck('id')->all());
    }

    /** The second work needs the same screws, and a button may be pressed twice. One material must not get two codes: it would be bought for each of them. */
    public function test_a_material_that_is_described_again_stays_one(): void
    {
        [$walls, $ceiling] = [$this->planned($this->work('1', '100'), '100', '2027-03-15', '2027-03-20'), $this->planned($this->work('2', '50'), '50', '2027-03-22', '2027-03-25')];
        $this->describe($walls, 'Şrup 3,5x25')->assertSessionHasNoErrors();
        $counts = fn () => [ExtraMaterial::count(), ScheduleMaterial::count()];
        $entries = LogEntry::count();
        $this->describe($walls, 'Şrup 3,5x25')->assertSessionHasNoErrors()->assertSessionHas('success', 'Yazıldı: Şrup 3,5x25.');
        $this->assertSame([[1, 1], $entries], [$counts(), LogEntry::count()]);
        // Whoever types it once more with something else has not seen that it stands there.
        $this->describe($walls, ' şrup  3,5x25.', ['quantity' => '5000'])->assertSessionHasErrors(['name' => 'Bu material bu işə artıq yazılıb. Miqdarını və ya müddətlərini dəyişmək üçün işin səhifəsində onun “Müddətləri dəyiş” düyməsini basın.']);
        $this->describe($ceiling, 'ŞRUP 3,5x25', ['quantity' => '2000'])->assertSessionHasNoErrors();
        $this->assertSame([1, 2], $counts());
        // Another unit or another building is another material.
        $this->describe($ceiling, 'Şrup 3,5x25', ['unit' => 'kq'])->assertSessionHasNoErrors();
        $this->describe($ceiling, 'Şrup 3,5x25', ['site_id' => $this->line('3', '1', 'B02')->site_id])->assertSessionHasNoErrors();
        $this->assertSame([3, 4], $counts());
        // The amount is meant for a volume. If that has become another one meanwhile, nothing is written, not even the name.
        $seen = $this->switchTo('manager')->versionOf(route('schedule.material', [$walls->id, 'elave' => 1, 'esas' => 'yox']));
        $this->change($walls, ['quantity' => '80'], 'director')->assertSessionHasNoErrors();
        $this->describe($walls, 'Lent', ['version' => $seen])->assertSessionHasErrors('project');
        $this->assertSame([3, 4], $counts());
        // The foreman has it in a request that he has not sent yet. Once he sends it, the work knows that its screws are asked for.
        $form = ['esas' => 'yox', 'name' => 'Lent', 'unit' => 'm', 'site_id' => $walls->line()->sole()->site_id, 'extra_reason' => 'Lazımdır', 'quantity' => '300', 'needed_on' => '2027-03-01', 'form_key' => $this->key()];
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors();
        $this->describe($walls, 'Lent', ['unit' => 'm', 'quantity' => '300'])->assertSessionHasNoErrors();
        $this->assertSame([4, 5], $counts());
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->switchTo('foreman')->post(route('requests.send', MaterialRequestLine::where('form_key', $form['form_key'])->sole()->request_id))->assertSessionHasNoErrors();
        $this->assertNumbers(['300'], [$this->needs($walls, ExtraMaterial::where('name', 'Lent')->sole())->asked]);
    }

    /** What somebody has written is meant for the volume that the work had then: 300 kq for 100 m² are 900 kq for 300 m². */
    public function test_a_material_grows_and_shrinks_with_its_work(): void
    {
        $task = $this->inForce($this->work('5', '400'), '100', '2027-03-15', '2027-03-20');
        $glue = $this->line('6', '3000', more: ['kind' => 'material', 'name' => 'Yapışqan', 'unit' => 'kq']);
        $this->putMaterial($task, $glue, ['quantity' => '300', 'delivery_days' => '3'])->assertSessionHasNoErrors();
        $this->receive($this->ordered($glue, '300'), '300');
        $this->assertSame(['ready', ['300', '0', '0', '0']], $this->supplied($this->needs($task)));
        $this->change($task, ['quantity' => '300'])->assertSessionHasNoErrors();
        // Nobody has approved the new volume yet, but whoever writes about the material thinks of it already.
        $this->assertNumbers(['300'], [$this->needs($task)->needed]);
        $this->switchTo('manager')->get(route('schedule.material', [$task->id, 'movqe' => $glue->ref()]))->assertSee('value="900"', false)->assertSee('İşin həcmi: 300 m².');
        $this->approveSchedule('Həcm artdı')->assertSessionHasNoErrors();
        $this->assertSame(['short', ['300', '0', '0', '600']], $this->supplied($this->needs($task)));
        // Whoever changes only the days has said nothing about the amount.
        $kept = fn () => array_values(ScheduleMaterial::sole()->only(['quantity', 'work_quantity', 'delivery_days']));
        $this->putMaterial($task, $glue, ['quantity' => '900', 'delivery_days' => '5'])->assertSessionHasNoErrors();
        $this->assertSame(['300.0000', '100.0000', 5], $kept());
        $this->change($task, ['quantity' => '50'])->assertSessionHasNoErrors();
        $this->approveSchedule('Bölündü')->assertSessionHasNoErrors();
        $this->assertSame(['ready', ['150', '0', '0', '0']], $this->supplied($this->needs($task)));
        // Another amount is meant for the volume of this day.
        $this->putMaterial($task, $glue, ['quantity' => '200'])->assertSessionHasNoErrors();
        $this->assertSame(['200.0000', '50.0000', null], $kept());
        $this->change($task, ['quantity' => '100'])->assertSessionHasNoErrors();
        $this->approveSchedule('Yenə artdı')->assertSessionHasNoErrors();
        $this->assertNumbers(['400'], [$this->needs($task)->needed]);
        $this->assertSays(['Bütün işə: 400 kq. Çatdırılma müddəti yazılmayıb.'], $this->page('schedule.show', $task->id));
    }

    /** Two people write about one material at a time. The second one has to see what the first one has written, and nothing that was typed is lost. */
    public function test_the_terms_of_a_colleague_are_not_overwritten(): void
    {
        $task = $this->planned($line = $this->line('5', '100'), '100', '2027-03-15', '2027-03-20');
        $form = route('schedule.material', [$task->id, 'movqe' => $line->ref()]);
        $kept = fn () => array_values(ScheduleMaterial::sole()->only(['delivery_days', 'approval_days', 'reserve_days']));
        $send = fn (?string $version) => $this->switchTo('manager')->from($form)->post(route('schedule.material', $task->id), ['movqe' => $line->ref(), 'version' => $version, 'delivery_days' => '3', 'approval_days' => '1']);
        $seen = $this->switchTo('manager')->versionOf($form);
        $this->putMaterial($task, $line, ['delivery_days' => '10', 'reserve_days' => '2'], 'director')->assertSessionHasNoErrors();
        $refusal = ['project' => 'Siz yazarkən bu işin həcmi və ya materialı dəyişib. Sizin yazdıqlarınız aşağıda qalıb: yoxlayın və yenidən saxlayın.'];
        $send($seen)->assertRedirect($form)->assertSessionHasErrors($refusal);
        $page = $this->get($form)->assertOk()->getContent();
        foreach (['delivery_days' => '3', 'approval_days' => '1'] as $field => $typed) {
            $this->assertMatchesRegularExpression("/name=\"{$field}\"[^>]*value=\"{$typed}\"/", $page);
        }
        $this->assertSame([10, 0, 2], $kept());
        // Now both are known. Pressed twice it is said once.
        $send($now = $this->versionOf($form))->assertSessionHasNoErrors();
        $entries = LogEntry::count();
        $send($now)->assertSessionHasNoErrors();
        $this->assertSame([[3, 1, 0], $entries], [$kept(), LogEntry::count()]);
        // An amount is meant for a volume: if that has become another one meanwhile, it has to be looked at again.
        $glue = $this->line('6', '3000', more: ['kind' => 'material', 'name' => 'Yapışqan', 'unit' => 'kq']);
        $seen = $this->switchTo('manager')->versionOf(route('schedule.material', [$task->id, 'movqe' => $glue->ref()]));
        $this->change($task, ['quantity' => '50'], 'director')->assertSessionHasNoErrors();
        $this->switchTo('manager')->post(route('schedule.material', $task->id), ['movqe' => $glue->ref(), 'version' => $seen, 'quantity' => '300'])->assertSessionHasErrors($refusal);
        $this->assertSame(1, ScheduleMaterial::count());
    }

    /** Asked for because of a drawing, and written into the estimate later: it has two codes now. Whether it is asked for, on its way or here, the work does not need it once more. */
    public function test_what_was_bought_under_another_code_counts(): void
    {
        $this->line('1', '10');
        $drawn = $this->volume($this->drawing(), 'Hidroizolyasiya', '150');
        $this->decideGap($this->gap($drawn), 'extra')->assertSessionHasNoErrors();
        $form = ['ferq' => "c{$drawn->id}", 'esas' => 'yox', 'name' => 'Hidroizolyasiya', 'unit' => 'm²', 'site_id' => $drawn->site_id, 'extra_reason' => 'Cizgi', 'quantity' => '150', 'needed_on' => '2027-03-10', 'form_key' => $this->key()];
        $this->switchTo('manager')->post(route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors();
        $asked = MaterialRequestLine::where('form_key', $form['form_key'])->sole();
        $this->post(route('requests.send', $asked->request_id))->assertSessionHasNoErrors();
        $task = $this->inForce($this->line('15', '170', more: ['name' => 'Hidroizolyasiya']), '170', '2027-03-15', '2027-03-20', ['delivery_days' => '5']);
        $this->assertSame(['short', ['0', '0', '0', '170']], $this->supplied($this->needs($task)));
        $this->assertNumbers(['150', '20'], [$this->needs($task)->asked, $this->needs($task)->toAsk()]);
        $this->decide($asked->refresh(), '0')->assertSessionHasNoErrors();
        $order = $this->buy([[$asked->refresh(), '150', '10']], ['expected_on' => '2027-03-10']);
        $this->assertSame(['short', ['0', '150', '0', '20']], $this->supplied($this->needs($task)));
        $this->travelTo('2027-03-02 08:00');
        $this->assertSame(['purchase: Hidroizolyasiya (B01-015): 20 m² alınmalıdır, son alış günü 09.03.2027. İş: Hidroizolyasiya, 15.03.2027'], $this->told('buyer'));
        $this->receive($order, '150');
        $this->assertSame(['short', ['150', '0', '0', '20']], $this->supplied($this->needs($task)));
    }

    /** A material that stood only in somebody's draft and in a work goes with the last of the two. */
    public function test_a_material_that_nobody_needs_any_more_does_not_stay_behind(): void
    {
        foreach (['material', 'work', 'changes'] as $number => $what) {
            $form = ['esas' => 'yox', 'name' => 'Lent', 'unit' => 'm', 'site_id' => $this->project->sites()->value('id'), 'extra_reason' => 'Lazımdır', 'quantity' => '30', 'needed_on' => '2027-03-01', 'form_key' => $this->key()];
            $this->switchTo('manager')->post(route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors();
            $asked = MaterialRequestLine::where('form_key', $form['form_key'])->sole();
            $task = $this->planned($this->work((string) ($number + 1), '100'), '100', '2027-03-15', '2027-03-20');
            $this->putMaterial($task, $asked->item(), ['quantity' => '30'])->assertSessionHasNoErrors();
            // Nobody asks for it any more, but the work still needs it.
            $this->delete(route('requests.remove', [$asked->request_id, $asked->id]))->assertSessionHasNoErrors();
            $this->assertSame(1, ExtraMaterial::count());
            match ($what) {
                'material' => $this->dropMaterial($task, $task->materials()->sole()),
                'work' => $this->leave($task),
                'changes' => $this->delete(route('schedule.review', $this->project->id), ['version' => (new Schedule($this->project))->mark()]),
            };
            $this->assertSame([0, 0], [ScheduleMaterial::count(), ExtraMaterial::count()], $what);
        }
    }

    // ---- who is told, and when

    /** 7, 3 and 1 day before, on the day, and then every day until it has begun. */
    public function test_the_beginning_of_a_work_is_reminded_of(): void
    {
        $this->inForce($line = $this->work('5', '100'), '100', '2027-03-09', '2027-03-13');
        $this->assertSame([], $this->told('foreman'));
        $new = 0;
        foreach (['2027-03-01', '2027-03-02', '2027-03-05', '2027-03-06', '2027-03-08', '2027-03-09'] as $day) {
            $this->travelTo("{$day} 08:00");
            $told = $this->told('foreman');
            $isNew = in_array($day, ['2027-03-02', '2027-03-06', '2027-03-08', '2027-03-09'], true);
            $this->assertSame($day === '2027-03-01' ? 0 : 1, count($told), $day);
            $this->assertSame($isNew, isset($told[0]) && ! str_contains($told[0], '(oxunub)'), $day);
            $new += $isNew;
            $this->reads('foreman');
        }
        $this->assertSame(4, $new);
        $this->assertSame(['work_start (oxunub): Dam örtüyü (B01-005): bu gün başlamalıdır'], $this->told('foreman'));
        // Nothing is wrong so far, so the manager hears nothing. The day after, both are told, and again on every next day.
        $this->assertSame([], $this->told('manager'));
        foreach (['10', '11'] as $day) {
            $this->travelTo("2027-03-{$day} 08:00");
            $end = ['10' => '15', '11' => '16'][$day];
            foreach (['foreman', 'manager'] as $who) {
                $this->assertSame(["work_late: Dam örtüyü (B01-005): 09.03.2027 tarixində başlamalı idi. Gözlənilən bitmə: {$end}.03.2027"], $this->told($who));
                $this->reads($who);
            }
        }
        // It has begun, and goes by the plan: nobody has to be told anything.
        $this->approve($this->reported([[$line, '60']]));
        $this->assertSame([[], []], [$this->told('foreman'), $this->told('manager')]);
    }

    public function test_other_days_change_the_reminder_and_the_end_of_the_matter_closes_it(): void
    {
        $task = $this->inForce($line = $this->line('5', '100'), '100', '2027-03-08', '2027-03-13', ['delivery_days' => '5']);
        $this->travelTo('2027-03-01 08:00');
        $this->assertSame(['purchase: Dam örtüyü (B01-005): 100 m² alınmalıdır, son alış günü sabah. İş: Dam örtüyü, 08.03.2027'], $this->told('buyer'));
        $this->assertSame(['purchase: Dam örtüyü (B01-005): 100 m² alınmalıdır, son alış günü sabah. İş: Dam örtüyü, 08.03.2027', 'work_start: Dam örtüyü (B01-005): 08.03.2027 tarixində başlamalıdır. Hazır deyil: Dam örtüyü 100 m² sahədə yoxdur'], $this->told('manager'));
        $this->assertSame([], $this->told('storekeeper'));
        $this->reads('buyer');
        // The work begins a week later now: so does the last day, and it is new because its days have changed.
        $this->change($task, ['starts_on' => '2027-03-15', 'ends_on' => '2027-03-20']);
        $this->assertStringStartsWith('purchase (oxunub)', $this->told('buyer')[0]);
        $this->approveSchedule('Usta sonra gəlir');
        $this->assertSame([], $this->told('manager'));
        $this->assertSame([], $this->told('buyer'));
        $this->travelTo('2027-03-02 08:00');
        $this->assertSame(['purchase: Dam örtüyü (B01-005): 100 m² alınmalıdır, son alış günü 09.03.2027. İş: Dam örtüyü, 15.03.2027'], $this->told('buyer'));
        // A part of it is ordered: the words change, and whoever has read of it is not called again.
        $this->reads('buyer');
        $this->ordered($line, '30');
        $this->assertSame(['purchase (oxunub): Dam örtüyü (B01-005): 70 m² alınmalıdır, son alış günü 09.03.2027. İş: Dam örtüyü, 15.03.2027'], $this->told('buyer'));
        $this->ordered($line, '70');
        $this->assertSame([], $this->told('buyer'));
        // The last day has passed for another work: the one who answers for it is told too.
        $other = $this->inForce($this->line('6', '10', more: ['name' => 'Kərpic']), '10', '2027-03-08', '2027-03-09', ['delivery_days' => '10', 'responsible_id' => $this->people['estimator']->id]);
        $late = 'Kərpic (B01-006): 10 m² alınmalıdır, son alış günü 24.02.2027 keçib. İş: Kərpic, 08.03.2027';
        $this->assertSame(["purchase: {$late}"], $this->told('buyer'));
        $this->assertSame(["work_material: {$late}", 'work_start: Kərpic (B01-006): 08.03.2027 tarixində başlamalıdır. Hazır deyil: Kərpic 10 m² sahədə yoxdur'], $this->told('estimator'));
        $this->leave($other);
        $this->assertCount(1, $this->told('buyer'));
        $this->approveSchedule('Kərpic lazım deyil');
        $this->assertSame([[], []], [$this->told('buyer'), $this->told('estimator')]);
    }

    /** Many works at a time are one notification for each person, and only what is new makes it new. */
    public function test_a_person_has_one_notification_for_all_the_works(): void
    {
        foreach (range(1, 4) as $number) {
            $this->planned($this->work((string) $number, '100', more: ['name' => "İş {$number}"]), '100', "2027-03-0{$number}", '2027-03-13');
        }
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->assertSame(['work_start: İş 1 (B01-001): 01.03.2027 tarixində başlamalıdır'], $this->told('foreman'));
        $this->reads('foreman');
        $this->travelTo('2027-02-23 08:00');
        $this->assertSame(['work_start: Cəmi 2. İş 1 (B01-001): 01.03.2027 tarixində başlamalıdır; İş 2 (B01-002): 02.03.2027 tarixində başlamalıdır'], $this->told('foreman'));
        $this->reads('foreman');
        $this->assertStringStartsWith('work_start (oxunub): Cəmi 2.', $this->told('foreman')[0]);
        $this->travelTo('2027-03-15 08:00');
        $told = $this->told('foreman');
        $this->assertCount(1, $told);
        $this->assertStringStartsWith('work_late: Cəmi 4. İş 1 (B01-001): 13.03.2027 tarixində bitməli idi, 100 m² qalıb. Gözlənilən bitmə: 27.03.2027; İş 2', $told[0]);
        $this->assertLessThanOrEqual(253, mb_strlen(Notice::where('notifiable_id', $this->people['foreman']->id)->sole()->data['text']));
        // The page of the schedule says all of it, and whoever has opened it has read it.
        $this->assertSays(['Diqqət tələb edir', 'İş 4 (B01-004) 13.03.2027 tarixində bitməli idi'], $this->schedule(who: 'foreman'));
        $this->assertStringStartsWith('work_late (oxunub)', $this->told('foreman')[0]);
    }

    /** What has to end first is not over, and the work should begin in three days. */
    public function test_what_is_not_ready_for_a_work_is_named(): void
    {
        [$first, $second] = [$this->planned($this->work('1', '100', more: ['name' => 'Hörgü']), '100', '2027-03-01', '2027-03-06'), $this->planned($this->work('2', '100', more: ['name' => 'Suvaq']), '100', '2027-03-08', '2027-03-10', ['responsible_id' => $this->people['storekeeper']->id])];
        $this->after($second, $first);
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-05 08:00');
        $this->assertSame(['work_start: Suvaq (B01-002): 08.03.2027 tarixində başlamalıdır. Hazır deyil: “Hörgü” bitməyib'], $this->told('storekeeper'));
        $this->assertContains('work_start: Suvaq (B01-002): 08.03.2027 tarixində başlamalıdır. Hazır deyil: “Hörgü” bitməyib', $this->told('manager'));
        $this->approve($this->reported([[$first->line, '100']]));
        $this->assertSame(['work_start: Suvaq (B01-002): 08.03.2027 tarixində başlamalıdır'], $this->told('storekeeper'));
        $this->assertSame([], $this->told('manager'));
    }

    /** No other work holds back the first one, but the site may. What is late there is named, and on the day itself all that should be ready by then. */
    public function test_a_work_that_nothing_goes_before_waits_for_the_site(): void
    {
        $power = $this->preparation('storekeeper', ['title' => 'Müvəqqəti elektrik və su', 'area' => 'utilities', 'planned_on' => '2027-02-24']);
        $this->preparation('buyer', ['title' => 'Hasar', 'planned_on' => '2027-03-01']);
        $this->preparation('buyer', ['title' => 'Kamera', 'planned_on' => '2027-03-02']);
        [$first, $second] = [$this->planned($this->work('1', '300', more: ['name' => 'Hörgü']), '300', '2027-03-01', '2027-03-06'), $this->planned($this->work('2', '300', more: ['name' => 'Suvaq']), '300', '2027-03-08', '2027-03-13')];
        $this->after($second, $first)->assertSessionHasNoErrors();
        $this->approveSchedule()->assertSessionHasNoErrors();
        $begins = fn (string $lacks) => "work_start: Hörgü (B01-001): 01.03.2027 tarixində başlamalıdır. Hazır deyil: hazırlıq işləri bitməyib: {$lacks}";
        $asPlanned = [['work_start: Hörgü (B01-001): 01.03.2027 tarixində başlamalıdır'], []];
        $told = fn () => [$this->told('foreman'), $this->told('manager')];

        // On its last day the preparation still goes by its plan.
        $this->travelTo('2027-02-24 09:00');
        $this->assertSame($asPlanned, $told());
        $this->travelTo('2027-02-27 09:00');
        $this->assertSame([[$begins('Müvəqqəti elektrik və su (Storekeeper)')], [$begins('Müvəqqəti elektrik və su (Storekeeper)')]], $told());

        // Whatever is said about the preparation changes it at once, and not only on the next day.
        $this->finish($power)->assertSessionHasNoErrors();
        $this->assertSame($asPlanned, $told());
        $send = fn (string $route, array $data) => $this->switchTo('manager')->post(route($route, $power->id), ['version' => $this->versionOf(route('preparations.show', $power->id)), ...$data])->assertSessionHasNoErrors();
        $send('preparations.reopen', ['reason' => 'Su yoxdur']);
        $this->assertSame([[$begins('Müvəqqəti elektrik və su (Storekeeper)')], [$begins('Müvəqqəti elektrik və su (Storekeeper)')]], $told());
        $save = fn (string $who, string $day) => $this->put($url = route('preparations.edit', $power->id), [...$this->preparationForm($who, ['title' => 'Su xətti', 'area' => 'utilities', 'planned_on' => $day]), 'version' => $this->switchTo('manager')->versionOf($url)])->assertSessionHasNoErrors();
        $save('storekeeper', '2027-02-24');
        $this->assertSame([$begins('Su xətti (Storekeeper)')], $this->told('foreman'));
        $send('preparations.skip', ['reason' => 'Sifarişçi verir']);
        $this->assertSame($asPlanned, $told());
        // Whoever takes it over gets a new day with it, so it goes by its plan again.
        $send('preparations.reopen', ['reason' => 'Sifarişçi vermir']);
        $this->assertSame([$begins('Su xətti (Storekeeper)')], $this->told('foreman'));
        $save('buyer', '2027-02-27');
        $this->assertSame($asPlanned, $told());
        $this->finish($power->refresh())->assertSessionHasNoErrors();

        // The next work waits for this one, and not for the site.
        $this->travelTo('2027-03-01 08:00');
        $this->assertSame(['work_start: Cəmi 2. Hörgü (B01-001): bu gün başlamalıdır. Hazır deyil: hazırlıq işləri bitməyib: Hasar (Buyer); Suvaq (B01-002): 08.03.2027 tarixində başlamalıdır'], $this->told('foreman'));
        // A long list would hide everything else, so those that wait longest stand for it.
        foreach (['Yol' => '2027-02-26', 'Anbar yeri' => '2027-02-25', 'Növbə otağı' => '2027-02-27'] as $title => $day) {
            $this->preparation('buyer', ['title' => $title, 'planned_on' => $day]);
        }
        $this->assertStringContainsString('hazırlıq işləri bitməyib: Anbar yeri (Buyer), Yol (Buyer), Növbə otağı (Buyer) və daha 1 iş; Suvaq', $this->told('foreman')[0]);
        $taken = ['siyahi' => PreparationTemplate::sole()->id, 'form_key' => $this->key(), 'ticked' => ['0'], 'lines' => ['site' => ['responsible_id' => $this->people['buyer']->id, 'planned_on' => '2027-03-01']]];
        $this->post(route('preparations.pick', $this->project->id), [...$this->marksOf(PreparationTemplate::sole()), ...$taken])->assertSessionHas('success');
        $this->assertStringContainsString('və daha 2 iş', $this->told('foreman')[0]);
    }

    /** Whoever answers for a work and is not in the project any more cannot see to it. */
    public function test_where_nobody_answers_for_a_work_the_manager_is_told(): void
    {
        $task = $this->inForce($this->work('5', '100'), '100', '2027-02-24', '2027-02-27');
        $this->assertSame([], $this->told('manager'));
        $this->project->members()->detach($this->people['foreman']);
        $this->travelTo('2027-02-23 08:00');
        $this->assertSame(['work_start: Dam örtüyü (B01-005): sabah başlamalıdır'], $this->told('manager'));
        $this->assertSame([], $this->told('foreman'));
        $this->assertSame(1, Notice::whereIn('type', ['work_start'])->count());
        $this->change($task, ['responsible_id' => $this->people['foreman']->id])->assertSessionHasErrors('responsible_id');
    }

    /** What goes by the plan is not named beforehand: the work before it ends in time, and so come the goods. On the day itself everything that is not there is named. */
    public function test_what_will_be_ready_in_time_is_not_named_beforehand(): void
    {
        $first = $this->planned($this->work('1', '100', more: ['name' => 'Hörgü']), '100', '2027-03-01', '2027-03-06');
        $second = $this->planned($this->work('2', '100', more: ['name' => 'Suvaq']), '100', '2027-03-08', '2027-03-10', ['responsible_id' => $this->people['estimator']->id]);
        $mix = $this->line('3', '30', more: ['kind' => 'material', 'name' => 'Quru qarışıq', 'unit' => 'kq']);
        $this->after($second, $first)->assertSessionHasNoErrors();
        $this->putMaterial($second, $mix, ['quantity' => '30', 'delivery_days' => '3'])->assertSessionHasNoErrors();
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->buy([[$this->decided($mix, '30'), '30', '1']], ['expected_on' => '2027-03-08']);
        $this->travelTo('2027-03-01 08:00');
        $this->assertSame(['work_start: Suvaq (B01-002): 08.03.2027 tarixində başlamalıdır'], $this->told('estimator'));
        $this->assertSame([], array_filter($this->told('manager'), fn (string $text) => str_contains($text, 'Suvaq')));
        // The lorry comes today: that morning it is not there yet.
        $this->travelTo('2027-03-08 08:00');
        $lacks = 'work_start: Suvaq (B01-002): bu gün başlamalıdır. Hazır deyil: “Hörgü” bitməyib; Quru qarışıq 30 kq sahədə yoxdur';
        $this->assertContains($lacks, $this->told('estimator'));
        $this->assertContains($lacks, $this->told('manager'));
    }

    /** Nobody has said how long the delivery takes. So the last day to buy is not certain, and whoever buys learns that wherever this day stands. */
    public function test_the_buyer_learns_that_the_delivery_time_is_unknown(): void
    {
        $task = $this->inForce($line = $this->line('5', '100'), '100', '2027-03-01', '2027-03-06');
        $this->assertSame(['purchase: Dam örtüyü (B01-005): 100 m² alınmalıdır, son alış günü 01.03.2027 (çatdırılma müddəti yazılmayıb). İş: Dam örtüyü, 01.03.2027'], $this->told('buyer'));
        $asked = $this->ask($line, '100');
        $said = ['Qrafik üzrə son alış günü: 01.03.2027 çatdırılma müddəti yazılmayıb Dam örtüyü, işin başlaması: 01.03.2027', 'Dam örtüyü, son alış günü: 01.03.2027 (çatdırılma müddəti yazılmayıb)'];
        $this->assertSays([$said[0]], $this->page('purchases', [], 'buyer'));
        $this->decide($asked, '0')->assertSessionHasNoErrors();
        $this->assertSays([$said[1]], $this->page('purchases', [], 'buyer'));
        // It is there at once: that is known, too.
        $this->putMaterial($task, $line, ['delivery_days' => '0'])->assertSessionHasNoErrors();
        $this->assertSays(['Dam örtüyü, son alış günü: 01.03.2027'], $page = $this->page('purchases', [], 'buyer'));
        $this->assertStringNotContainsString('çatdırılma müddəti', $page.implode(' ', $this->told('buyer')).$this->schedule('materiallar'));
    }

    /** The supplier brings the second half on a day that was agreed, twelve days after the work has begun. That is known, and only another day is news. */
    public function test_an_agreed_day_is_no_news_every_day(): void
    {
        $glue = $this->line('6', '300', more: ['kind' => 'material', 'name' => 'Yapışqan', 'unit' => 'kq']);
        $task = $this->inForce($this->work('5', '300'), '300', '2027-03-01', '2027-03-27');
        $this->putMaterial($task, $glue, ['quantity' => '300', 'delivery_days' => '3'])->assertSessionHasNoErrors();
        $order = $this->buy([[$this->decided($glue, '150'), '150', '10']], ['expected_on' => '2027-03-15']);
        $this->receive($this->ordered($glue, '150'), '150');
        $news = [];
        $look = function (string $day) use (&$news) {
            $this->travelTo("2027-{$day} 08:00");
            foreach (['buyer', 'foreman', 'storekeeper'] as $who) {
                foreach ($this->told($who) as $text) {
                    if (preg_match('/^(delivery|work_material): (.*)/u', $text, $found)) {
                        $news[$who][$day] = $found[2];
                    }
                }
                $this->reads($who);
            }
        };
        array_map($look, ['02-23', '02-24', '02-26', '02-27', '03-01', '03-02', '03-03', '03-05', '03-06', '03-08', '03-09', '03-10', '03-12', '03-13', '03-15']);
        // It has to be there on the 1st, and it comes on the 15th. Whoever answers for the work hears of the first day, and who takes it in of both.
        $days = [...$known = ['02-23', '02-26', '03-01'], '03-08', '03-12', '03-15'];
        $this->assertSame(['buyer' => $days, 'foreman' => $known, 'storekeeper' => $days], array_map(array_keys(...), $news));
        $this->assertSame('Yapışqan (B01-006): 150 kq gec gələcək, 01.03.2027 tarixinə qədər sahədə olmalıdır. İş: Dam örtüyü, 01.03.2027', $news['foreman']['03-01']);
        // The day has passed and nothing has come: from now on it is said every day.
        $news = [];
        array_map($look, ['03-16', '03-17']);
        $this->assertSame(array_fill_keys(['buyer', 'foreman', 'storekeeper'], ['03-16', '03-17']), array_map(array_keys(...), $news));
        $this->assertStringContainsString('150 kq gecikir', $news['foreman']['03-17']);
        // The supplier names another day: that is said once.
        $order->forceFill(['expected_on' => '2027-03-26'])->save();
        $news = [];
        array_map($look, ['03-18', '03-18']);
        $this->assertStringContainsString('150 kq gec gələcək', $news['foreman']['03-18'] ?? '');
        $news = [];
        array_map($look, ['03-18']);
        $this->assertSame([], $news);
        // And once more when that day changes, too.
        $order->forceFill(['expected_on' => '2027-03-29'])->save();
        array_map($look, ['03-19', '03-20']);
        $this->assertSame(['03-19'], array_keys($news['foreman'] ?? []));
    }

    /** A reminder that nobody can answer is soon read by nobody. */
    public function test_the_new_day_of_a_supplier_answers_the_reminder(): void
    {
        $task = $this->inForce($line = $this->line('5', '100'), '100', '2027-03-15', '2027-03-20', ['delivery_days' => '5']);
        $order = $this->buy([[$this->decided($line, '100'), '100', '10']], ['expected_on' => '2027-03-02']);
        $this->travelTo('2027-03-04 08:00');
        $late = ['delivery: Sifariş № 1, Metal MMC: 02.03.2027 tarixində gəlməli idi. “Dam örtüyü” işi üçün Dam örtüyü 100 m² 15.03.2027 tarixinə qədər lazımdır'];
        $this->assertSame([$late, $late], [$this->told('buyer'), $this->told('storekeeper')]);
        $this->assertSame('delayed', $this->needs($task)->state());
        $url = route('orders.show', $order->id);
        $this->switchTo('buyer')->post(route('orders.expect', $order->id), ['expected_on' => '2027-03-12', 'version' => $this->versionOf($url)])->assertSessionHas('success');
        $this->assertSame([[], []], [$this->told('buyer'), $this->told('storekeeper')]);
        $this->assertSame('coming', $this->needs($task)->state());
        // The next reminder is about the new day.
        $this->travelTo('2027-03-11 08:00');
        $this->assertSame(['delivery: Sifariş № 1, Metal MMC: sabah gəlməlidir'], $this->told('storekeeper'));
    }

    /** What nobody expects any more warns nobody: a project that is closed or handed over, and one that is still a tender. */
    public function test_a_project_that_is_over_is_quiet(): void
    {
        $task = $this->inForce($line = $this->line('5', '100'), '100', '2027-03-01', '2027-03-06');
        $order = $this->buy([[$this->decided($line, '50'), '50', '10']], ['expected_on' => '2027-03-01']);
        $this->travelTo('2027-03-08 08:00');
        $this->assertNotSame([], $this->told('foreman'));
        $this->handOver('2027-03-08')->assertSessionHas('success');
        $this->assertSays(['Tamamlanmayıb'], $page = $this->schedule());
        $this->assertStringNotContainsString('gözlənilən bitmə', $page);
        $this->assertStringNotContainsString('plan üzrə', $this->page('projects.show', $this->project->id));
        // The supplier still owes the goods, but no work waits for them.
        $this->assertSame([[], ["delivery: Sifariş № {$order->number}, Metal MMC: 01.03.2027 tarixində gəlməli idi"]], [$this->told('foreman'), $this->told('storekeeper')]);
        $this->assertStringNotContainsString('Diqqət tələb edir', $this->schedule());
        $this->assertSame([0, 0], [(new Schedule($this->project->fresh()))->delay(), (new Schedule($this->project->fresh()))->late()->count()]);
        $this->takeHandoverBack()->assertSessionHas('success');
        $this->assertNotSame([], $this->told('foreman'));
        MaterialRequestLine::query()->update(['status' => 'cancelled']);
        $this->project->forceFill(['status' => 'closed'])->save();
        $this->travelTo('2027-03-09 08:00');
        $this->project->refresh();
        Notices::warnings($this->project);
        $this->assertSame(0, Notice::whereIn('type', ['work_start', 'work_late', 'work_material', 'purchase', 'delivery'])->count());
        $this->assertSame(['left', 0], [$this->going($task)->state(), $this->going($task)->delay()]);
    }

    /** The first page that anybody opens on a day brings the warnings of all projects up to date, and the next ones cost nothing. */
    public function test_warnings_are_counted_once_a_day_for_everybody(): void
    {
        $this->inForce($this->work('5', '100'), '100', '2027-03-08', '2027-03-13');
        $this->travelTo('2027-03-01 08:00');
        $this->switchTo('storekeeper')->get(route('home'))->assertOk();
        $this->assertSame(1, Notice::where('type', 'work_start')->count());
        $this->assertSame('2027-03-01', substr($this->project->fresh()->reminded_on, 0, 10));
        $count = 0;
        DB::listen(function (QueryExecuted $query) use (&$count) {
            $count += str_contains($query->sql, 'schedule_tasks') ? 1 : 0;
        });
        $this->switchTo('manager')->get(route('stock', $this->project->id))->assertOk();
        $this->assertSame(0, $count);
    }

    /** A warning that could not be written does not undo what has been done, and whatever is done next makes up for it. */
    public function test_a_recount_that_failed_is_made_up_for(): void
    {
        $line = $this->line('1', '100');
        $this->inForce($line, '100', '2027-03-01', '2027-03-12', ['delivery_days' => '3']);
        $isTold = fn () => Notice::where('type', 'purchase')->exists();
        $this->assertTrue($isTold());
        $fails = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$fails) {
            if ($fails && preg_match('/^(delete from|update) "notifications"(?!.*"read_at" = )/', $sql)) {
                $fails = false;
                throw new RuntimeException('Not now.');
            }
        });
        $this->bring($line, '100', '3');
        $this->assertSame([false, true], [$fails, $isTold()]);
        Exceptions::assertReported(RuntimeException::class);
        Exceptions::fake();
        // No warning follows from a draft, and all the same.
        $this->ask($this->line('2', '100'), '5', send: false);
        $this->assertFalse($isTold());
    }

    /** To count the warnings of twenty projects takes seconds, so nobody waits for those that have nothing to say to them. */
    public function test_a_new_day_is_counted_only_for_the_projects_that_can_warn_the_person(): void
    {
        $task = $this->inForce($this->work('5', '100'), '100', '2027-03-08', '2027-03-13');
        $this->travelTo('2027-03-01 08:00');
        $isCounted = function (string $who): bool {
            DB::table('projects')->update(['reminded_on' => '2027-02-28']);
            $this->switchTo($who)->get(route('home'))->assertOk();

            return substr($this->project->fresh()->reminded_on, 0, 10) === '2027-03-01';
        };
        $this->assertSame(['foreman', 'manager', 'buyer', 'storekeeper'], array_values(array_filter(['director', 'estimator', 'foreman', 'manager', 'buyer', 'storekeeper', 'finance'], $isCounted)));
        // Whoever answers for a work is warned of it, and where nobody buys the directors answer for that.
        $task->forceFill(['responsible_id' => $this->people['director']->id])->save();
        $this->assertSame([true, false], [$isCounted('director'), $isCounted('foreman')]);
        $task->forceFill(['responsible_id' => $this->people['foreman']->id])->save();
        $this->project->members()->detach($this->people['buyer']);
        $this->assertSame([true, false], [$isCounted('director'), $isCounted('buyer')]);
    }

    public function test_whoever_joins_the_team_is_told_what_waits_there(): void
    {
        $this->inForce($this->work('5', '100'), '100', '2027-03-08', '2027-03-13');
        $this->travelTo('2027-03-10 08:00');
        $this->assertCount(1, $this->told('manager'));
        $card = ['full_name' => 'Orxan Əliyev', 'username' => 'orxan', 'roles' => ['manager'], 'projects' => [$this->project->id]];
        $this->switchTo('admin')->post(route('users.store'), $card)->assertOk();
        $orxan = $this->people['orxan'] = User::firstWhere('username', 'orxan');
        $orxan->forceFill(['must_change_password' => false])->save();
        $this->assertSame($this->told('manager'), $this->told('orxan'));
        // Whoever has seen a page today already is told at once as well, and another role takes it away again.
        $save = fn (array $more) => $this->switchTo('admin')->put(route('users.update', $orxan->id), [...$card, 'is_active' => '1', ...$more])->assertSessionHasNoErrors();
        $has = fn (): int => Notice::where('notifiable_id', $orxan->id)->count();
        $save(['had' => (string) $this->project->id, 'projects' => []]);
        $this->assertSame(0, $has());
        $save(['had' => '']);
        $this->assertSame(1, $has());
        $save(['had' => (string) $this->project->id, 'roles' => ['storekeeper']]);
        $this->assertSame(0, $has());
        $save(['had' => (string) $this->project->id]);
        $this->assertSame(1, $has());
    }

    /** To count the warnings of twenty projects takes seconds, so a card brings only those up to date that it has changed something for. */
    public function test_a_changed_card_counts_only_the_projects_that_it_concerns(): void
    {
        $this->inForce($this->work('5', '100'), '100', '2027-03-08', '2027-03-13');
        $this->travelTo('2027-03-10 08:00');
        $other = $this->makeProject('Bağça');
        $card = ['full_name' => 'manager', 'username' => 'manager', 'roles' => ['manager'], 'projects' => [$this->project->id], 'had' => (string) $this->project->id, 'is_active' => '1'];
        // Which of the two projects are counted with the card, and which are left for what happens there next.
        $save = function (array $more) use ($card): array {
            DB::table('projects')->update(['reminded_on' => '2027-03-10']);
            Notice::where('type', 'like', 'work%')->delete();
            $this->switchTo('admin')->put(route('users.update', $this->people['manager']->id), [...$card, ...$more])->assertSessionHasNoErrors();

            return [Notice::where('type', 'like', 'work%')->exists(), DB::table('projects')->whereNull('reminded_on')->pluck('name')->all()];
        };
        $this->assertSame([false, []], $save(['phone' => '+994 50 123 45 67']));
        $this->assertSame([false, []], $save(['projects' => [$this->project->id, $other->id]]));
        $this->assertSame([false, ['Bağça']], $save(['projects' => [$this->project->id], 'had' => "{$this->project->id},{$other->id}"]));
        // Another role concerns all of them: a new director is asked wherever nobody else is.
        $this->assertSame([true, ['Bağça']], $save(['roles' => ['manager', 'foreman']]));
        $this->assertSame([true, ['Bağça']], $save([]));
        $this->assertSame([false, []], $save([]));
    }

    /** Nobody buys for the project any more, and there is a second director since today. */
    public function test_another_team_is_told_with_the_next_thing_that_happens(): void
    {
        $this->inForce($this->line('1', '100'), '100', '2027-03-01', '2027-03-12', ['delivery_days' => '3']);
        $asked = fn () => User::whereIn('id', Notice::where('type', 'purchase')->select('notifiable_id'))->orderBy('username')->pluck('username')->all();
        $this->assertSame(['buyer', 'manager'], $asked());
        $this->people['rena'] = $this->person('rena', [Role::Manager]);
        $save = fn (string $name, Role $role, array $had) => $this->switchTo('director')->put(route('users.update', $this->people[$name]->id), [
            'full_name' => $name, 'username' => $name, 'roles' => [$role->value], 'projects' => [], 'had' => implode(',', $had), 'is_active' => '1',
        ])->assertSessionHasNoErrors();
        $save('buyer', Role::Buyer, [$this->project->id]);
        $this->task();
        $this->assertSame(['director', 'manager'], $asked());
        // Nobody was put into the project or taken out of it, but a director is in all of them.
        $save('rena', Role::Director, []);
        $this->task();
        $this->assertSame(['director', 'manager', 'rena'], $asked());
    }

    /** Whoever was a buyer and is a foreman now has nothing to buy any more. Nobody else has to open a page before they are rid of it. */
    public function test_another_role_leaves_no_reminder_of_the_former_one(): void
    {
        $this->inForce($this->line('1', '100'), '100', '2027-03-01', '2027-03-12', ['delivery_days' => '3']);
        $this->assertCount(1, $this->told('buyer'));
        $this->switchTo('director')->put(route('users.update', $this->people['buyer']->id), [
            'full_name' => 'buyer', 'username' => 'buyer', 'roles' => ['foreman'], 'projects' => [$this->project->id], 'had' => (string) $this->project->id, 'is_active' => '1',
        ])->assertSessionHasNoErrors();
        $this->travelTo('2027-02-23 08:00');
        $this->assertSame([], $this->told('buyer'));
    }

    /**
     * Two works need glue. It was ordered for each of them under the name that the drawing had then, and now both volumes are called the same. The first order has brought enough for both,
     * and that is known as soon as somebody writes this name by hand, even into a draft. Without this draft the glue of the second work is missing as before.
     *
     * @param  callable(array): TestResponse  $write
     * @param  callable(): TestResponse  $drop
     */
    private function glueWrittenByHand(callable $write, callable $drop): void
    {
        [$works, $drawing] = [[$this->work('1', '100'), $this->work('2', '100')], $this->drawing()];
        $volumes = array_map(fn (string $name) => $this->volume($drawing, $name, '10', ['unit' => 'kq']), ['Yapışqan A', 'Yapışqan B']);
        foreach ($volumes as $i => $volume) {
            $gap = $this->gap($volume);
            $this->switchTo('manager')->post(route('gaps.link', [$this->project->id, $gap->ref]), ['movqe' => $works[$i]->ref(), 'way' => 'part', 'ticked' => [$volume->id], 'version' => $gap->mark()])->assertSessionHasNoErrors();
            $this->orderFrom($this->gap($volume), more: ['needed_on' => '2027-03-01'])->assertSessionHasNoErrors();
            $this->send()->assertSessionHasNoErrors();
            $this->switchTo('estimator')->post(route('extras.approve', ExtraMaterial::max('id')))->assertSessionHasNoErrors();
        }
        [$first, $second] = ExtraMaterial::orderBy('id')->get()->all();
        foreach ($volumes as $volume) {
            $url = route('drawings.line.edit', [$drawing->id, $volume->id]);
            $this->switchTo('manager')->put($url, ['site_id' => $volume->site_id, 'unit' => 'kq', 'name' => 'Yapışqan', 'quantity' => '10', 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        }
        foreach ([[$works[0], $first], [$works[1], $second]] as [$work, $glue]) {
            $this->putMaterial($this->planned($work, '100', '2027-03-01', '2027-03-05'), $glue, ['quantity' => '10', 'delivery_days' => '3'])->assertSessionHasNoErrors();
        }
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->bring($first, '20');
        $missing = fn () => array_values(preg_grep('/Yapışqan B .*10 kq alınmalıdır/u', $this->told('buyer')));
        $this->assertCount(1, $missing());
        $write(['esas' => 'yox', 'name' => 'Yapışqan', 'unit' => 'kq', 'extra_reason' => 'Lazımdır', 'quantity' => '1', 'site_id' => $works[0]->site_id, 'needed_on' => '2027-03-01', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->assertSame([3, []], [ExtraMaterial::count(), $missing()]);
        $drop()->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([2, 1], [ExtraMaterial::count(), count($missing())]);
    }

    public function test_a_new_material_in_a_request_counts_at_once(): void
    {
        $this->glueWrittenByHand(fn (array $form) => $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $form), function () {
            $line = MaterialRequest::where('status', 'draft')->sole()->lines()->sole();

            return $this->switchTo('foreman')->delete(route('requests.remove', [$line->request_id, $line->id]));
        });
    }

    public function test_a_new_material_in_a_receipt_counts_at_once(): void
    {
        $this->glueWrittenByHand(
            fn (array $form) => $this->post(route('receipts.line', $this->startReceipt(null)->id), $form),
            fn () => $this->switchTo('storekeeper')->delete(route('receipts.drop', [$this->project->id, Receipt::max('id')])),
        );
    }

    /** Not even the work has to be in force. */
    public function test_a_new_material_of_a_work_counts_at_once(): void
    {
        $task = $this->planned($this->work('3', '100'), '100', '2027-03-08', '2027-03-12');
        $this->glueWrittenByHand(fn (array $form) => $this->describe($task, $form['name'], $form), fn () => $this->dropMaterial($task, $task->materials()->sole()));
    }

    /** The draft of an invoice locks the money and not the project. */
    public function test_a_new_material_in_an_invoice_counts_with_whatever_happens_next(): void
    {
        $this->glueWrittenByHand(
            fn (array $form) => $this->post(route('invoices.line', [$this->invoice([], ['total' => '5'], post: false)->id, $this->project->id]), ['price' => '5'] + $form),
            function () {
                $line = InvoiceLine::sole();

                return $this->switchTo('finance')->post(route('invoices.save', $line->invoice_id), ['action' => "remove-{$line->id}", 'lines' => [$line->id => ['quantity' => $line->quantity, 'price' => $line->price]]]);
            },
        );
    }

    public function test_a_supplier_is_named_as_it_is_called_now(): void
    {
        $this->buy([[$this->decided($this->line('1', '100'), '100'), '100', '10']], ['expected_on' => '2027-03-02']);
        $this->travelTo('2027-03-10 08:00');
        $this->assertStringContainsString('Metal MMC', implode($this->told('buyer')));
        $this->put(route('suppliers.update', $this->supplier->id), ['name' => 'Metal və oğulları', 'version' => $this->versionOf(route('suppliers.edit', $this->supplier->id))])->assertSessionHasNoErrors();
        $this->task();
        $told = Notice::where('type', 'delivery')->get()->map(fn (Notice $notice) => $notice->data['text']);
        $this->assertNotEmpty($told->all());
        $this->assertSame([], $told->reject(fn (string $text) => str_contains($text, 'Metal və oğulları'))->all());
    }

    public function test_another_status_changes_the_warnings_and_another_name_does_not(): void
    {
        $this->inForce($this->work('5', '100'), '100', '2027-03-08', '2027-03-13');
        $this->travelTo('2027-03-01 08:00');
        $this->assertCount(1, $this->told('foreman'));
        $counted = 0;
        DB::listen(function (QueryExecuted $query) use (&$counted) {
            $counted += (int) str_contains($query->sql, 'from "schedule_links"');
        });
        $this->saveProject(['name' => 'Yeni məktəb'])->assertSessionHas('success');
        $this->assertSame(0, $counted);
        $this->closeProject()->assertSessionHas('success');
        $this->assertSame([], $this->told('foreman'));
        $this->reopenProject()->assertSessionHas('success');
        $this->assertCount(1, $this->told('foreman'));
    }

    /** An order without a day holds nothing back, and what another order is late with is no news about this one. */
    public function test_a_reminder_of_an_order_does_not_name_the_quantity_of_another_order(): void
    {
        $line = $this->line('1', '100');
        $this->inForce($line, '100', '2027-03-01', '2027-03-06');
        $undated = $this->buy([[$this->decided($line, '60'), '60', '10']]);
        $late = $this->buy([[$this->decided($line, '40'), '40', '10']], ['expected_on' => '2027-03-05']);
        $told = $this->told('buyer');
        $say = fn (PurchaseOrder $order): string => collect($told)->sole(fn (string $text) => str_contains($text, "№ {$order->number},"));
        $this->assertStringContainsString('Dam örtüyü 40 m²', $say($late));
        $this->assertStringNotContainsString('40 m²', $say($undated));
    }

    /** Three buildings begin on one day. What is not ready on the site is the same for all of them. */
    public function test_what_is_not_ready_on_the_site_is_said_once_and_hides_no_work(): void
    {
        foreach (['B01', 'B02', 'B03'] as $site) {
            $this->inForce($this->work('1', '10', $site, ['name' => 'Torpaq işləri']), '10', '2027-03-01', '2027-03-05');
        }
        foreach (['Müvəqqəti hasarın quraşdırılması', 'Elektrik xəttinin çəkilməsi', 'Su xəttinin çəkilməsi'] as $title) {
            $this->preparation(more: ['title' => $title, 'planned_on' => '2027-02-26']);
        }
        $this->travelTo('2027-03-01 09:00');
        $text = implode(' ', $this->told('foreman'));
        $this->assertSame(1, substr_count($text, 'Müvəqqəti hasarın quraşdırılması'), $text);
        $this->assertSays(['B01-001', 'B02-001', 'B03-001'], $text);
    }

    /** Two buildings begin a day later and lack less than the first one. What they share is the beginning of what the first one lacks: nothing may be left hanging of it. */
    public function test_a_reminder_of_several_works_leaves_no_scrap_of_what_they_share(): void
    {
        foreach (['B01' => 1, 'B02' => 2, 'B03' => 2] as $site => $day) {
            $this->inForce($this->work('1', '10', $site, ['name' => 'Torpaq işləri']), '10', "2027-03-0{$day}", '2027-03-06');
        }
        foreach (['Hasar' => '2027-02-26', 'Su xətti' => '2027-03-01'] as $title => $day) {
            $this->preparation(more: ['title' => $title, 'planned_on' => $day]);
        }
        $this->travelTo('2027-03-01 09:00');
        $text = implode(' ', $this->told('foreman'));
        $this->assertStringNotContainsString('başlamalıdır, Su', $text);
        $this->assertMatchesRegularExpression('/bitməyib: [^.;]*Su xətti/u', $text);

        // With more of them the list ends with how many there are besides.
        foreach (['İşıq' => '2027-02-26', 'Yol' => '2027-02-26'] as $title => $day) {
            $this->preparation(more: ['title' => $title, 'planned_on' => $day]);
        }
        $this->assertStringNotContainsString('başlamalıdır və daha', implode(' ', $this->told('foreman')));
    }

    /** A reminder has room for 250 letters. That the site is not ready stands behind the works and must not be cut off with them. */
    public function test_with_many_works_it_is_still_said_that_the_site_is_not_ready(): void
    {
        foreach (['B01', 'B02', 'B03'] as $site) {
            foreach (['Torpaq işləri', 'Bünövrənin qazılması'] as $at => $name) {
                $this->inForce($this->work((string) ($at + 1), '10', $site, ['name' => $name]), '10', '2027-03-01', '2027-03-05');
            }
        }
        $this->preparation(more: ['title' => 'Müvəqqəti hasarın quraşdırılması', 'planned_on' => '2027-02-26']);
        $this->travelTo('2027-03-01 09:00');
        $this->assertSays(['Cəmi 6. Torpaq işləri (B01-001)', 'Müvəqqəti hasarın quraşdırılması'], implode(' ', $this->told('foreman')));
    }

    /** Whoever is called otherwise now is called so in the reminders too. */
    public function test_a_reminder_names_the_person_as_they_are_called_now(): void
    {
        $this->inForce($this->work('1', '10'), '10', '2027-03-01', '2027-03-05');
        $this->preparation('buyer', ['title' => 'Hasar', 'planned_on' => today()->format('Y-m-d')]);
        $this->travelTo('2027-02-24 09:00');
        $this->assertStringContainsString('Hasar (Buyer)', implode(' ', $this->told('foreman')));
        $buyer = $this->people['buyer'];
        $page = $this->switchTo('director')->get($url = route('users.edit', $buyer->id))->getContent();
        preg_match_all('/name="(had|had_ticks|version)" value="([^"]*)"/', $page, $marks);
        $this->put(route('users.update', $buyer->id), ['full_name' => 'Rəşad Əliyev', 'username' => 'buyer', 'roles' => ['buyer'], 'is_active' => 1, 'projects' => [$this->project->id], ...array_combine($marks[1], $marks[2])])->assertSessionHasNoErrors();
        $this->assertSame('Rəşad Əliyev', $buyer->refresh()->full_name);
        $this->assertStringContainsString('Hasar (Rəşad Əliyev)', implode(' ', $this->told('foreman')));
    }
}
