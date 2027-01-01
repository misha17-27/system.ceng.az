<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Models\ExtraMaterial;
use App\Models\LogEntry;
use App\Models\ScheduleMaterial;
use App\Models\ScheduleTask;
use App\Models\ScheduleVersion;
use App\Support\Role;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\Warning;
use App\Support\Schedule\Warnings;
use App\Support\Schedule\Workdays;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\ChecksSchedule;
use Tests\TestCase;

/** The works with their days: what is behind the plan, what waits for it, and what has to be bought by which day. */
class ScheduleTest extends TestCase
{
    use ChecksSchedule, RefreshDatabase;

    // ---- the checks of the plan

    /** By now 300 m² should be done and 240 are approved: 60 m² less than planned, and 80% of the plan. */
    public function test_approved_volume_is_compared_with_the_plan(): void
    {
        $task = $this->inForce($this->work('5', '1000'), '1000', '2027-03-01', '2027-03-11');
        $this->travelTo('2027-03-04 08:00');
        $this->approve($report = $this->reported([[$task->line, '240']], daysAgo: 1))->assertSessionHasNoErrors();
        $work = $this->going($task);
        $this->assertNumbers(['300', '240', '60', '80', '24'], [$work->planned(), $work->done, $work->lag(), $work->percent(), $work->progress()]);
        $this->assertSays(['Geri qalır', '03.03.2027 tarixinə qədər plan 300 m²', 'Təsdiqlənmiş iş 240 m²', 'Geriləmə −60 m²', 'Planın icrası 80%', 'Faktiki 240 m² 03.03.2027 bitməyib'], $this->page('schedule.show', $task->id));
        $this->assertSays(['Dam örtüyü 01.03.2027 – 11.03.2027, 1 000 m², görülüb: 240 m² (24%)', 'Geri qalır', 'Plandan geri qalan iş 1'], $this->schedule());
        // Today is not over: nothing is expected of it before tomorrow.
        $this->travelTo('2027-03-04 23:50');
        $this->assertNumbers(['300'], [$this->going($task)->planned()]);
        $this->travelTo('2027-03-05 00:10');
        $this->assertNumbers(['400'], [$this->going($task)->planned()]);
        // A report that was turned back counts no more than one that was never written.
        $this->assertSame('approved', $report->refresh()->status);
    }

    /** A work of one day has one date, on the page of all works and on its own. */
    public function test_a_work_of_one_day_says_its_day_once(): void
    {
        $task = $this->inForce($this->work('5', '100'), '100', '2027-03-10', '2027-03-10');
        $this->assertSays(['Dam örtüyü 10.03.2027, 100 m²'], $this->schedule());
        $this->assertStringNotContainsString('10.03.2027 – 10.03.2027', $this->schedule().$this->page('schedule.show', $task->id));
    }

    /** The first work ends later: whatever waits for it is seen with its new days, and the manager approves them. */
    public function test_a_late_work_moves_everything_that_waits_for_it(): void
    {
        [$roof, $walls, $paint, $fence] = [$this->work('1', '600'), $this->work('2', '300', more: ['name' => 'Suvaq']), $this->work('3', '300', more: ['name' => 'Rəngləmə']), $this->work('4', '100', more: ['name' => 'Hasar'])];
        $first = $this->planned($roof, '600', '2027-03-01', '2027-03-06');
        $second = $this->planned($walls, '300', '2027-03-08', '2027-03-10');
        $third = $this->planned($paint, '300', '2027-03-15', '2027-03-17');
        $apart = $this->planned($fence, '100', '2027-03-15', '2027-03-20');
        $this->after($second, $first)->assertSessionHasNoErrors();
        $this->after($third, $second)->assertSessionHasNoErrors();
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-11 09:00');
        $this->approve($this->reported([[$roof, '300']], daysAgo: 6))->assertSessionHasNoErrors();
        // Half of it is left, and that takes three days: Thursday, Friday and Saturday.
        $this->assertSame(['late', '13.03.2027', 6], [$this->going($first)->state(), $this->going($first)->endsOn()->format('d.m.Y'), $this->going($first)->delay()]);
        $this->assertSame(['15.03.2027', '17.03.2027'], [$this->going($second)->beginsOn()->format('d.m.Y'), $this->going($second)->endsOn()->format('d.m.Y')]);
        $this->assertSame(['18.03.2027', '20.03.2027'], [$this->going($third)->beginsOn()->format('d.m.Y'), $this->going($third)->endsOn()->format('d.m.Y')]);
        $this->assertSame(0, $this->going($apart)->delay());
        $this->assertSays(['Bu işi gözləyən işlər Suvaq plan: 08.03.2027 – 10.03.2027 yeni tarix: 15.03.2027 – 17.03.2027'], $this->page('schedule.show', $first->id));
        $this->assertSays(['Rəngləmə 15.03.2027 – 17.03.2027, 300 m² gözlənilən bitmə: 20.03.2027'], $this->schedule());
        // Nothing has changed so far. The new days are written down, and then approved.
        $this->assertSame([['08.03', '10.03'], [null, null]], [$this->days($second), $this->days($second, 'new_')]);
        $this->switchTo('manager')->followingRedirects()->post(route('schedule.prepare', $this->project->id))->assertSee('3 işin yeni tarixi hazırlandı')->assertSee('08.03.2027 – 10.03.2027')->assertSee('15.03.2027 – 17.03.2027');
        $this->assertSame([['01.03', '06.03'], ['08.03', '10.03'], ['15.03', '17.03'], ['15.03', '20.03']], array_map($this->days(...), [$first, $second, $third, $apart]));
        $this->approveSchedule('Yağış yağırdı')->assertSessionHasNoErrors();
        $this->assertSame([['01.03', '13.03'], ['15.03', '17.03'], ['18.03', '20.03'], ['15.03', '20.03']], array_map($this->days(...), [$first, $second, $third, $apart]));
        // What was planned at first is still known.
        $this->assertSame([['01.03', '06.03'], ['08.03', '10.03'], ['15.03', '17.03']], array_map(fn (ScheduleTask $task) => $this->days($task, 'first_'), [$first, $second, $third]));
        $this->assertSays(['İlkin plan 300 m² 08.03.2027 10.03.2027', 'Qüvvədə olan plan 300 m² 15.03.2027 17.03.2027', 'Versiya 2, 11.03.2027 300 m², 08.03.2027 – 10.03.2027 → 300 m², 15.03.2027 – 17.03.2027 Manager. Səbəb: Yağış yağırdı'], $this->page('schedule.show', $second->id));
        $this->assertSame([0, 'working'], [(new Schedule($this->project))->delay(), $this->going($first)->state()]);
    }

    /** An order may hold many things. Whoever calls the supplier has to know what the work waits for, and how much of it. */
    public function test_a_delivery_names_what_the_work_waits_for(): void
    {
        $task = $this->inForce($this->work('5', '100'), '100', '2027-03-08', '2027-03-13');
        [$nails, $wood] = [$this->line('6', '5', more: ['kind' => 'material', 'name' => 'Mismar', 'unit' => 'kq']), $this->line('7', '10', more: ['kind' => 'material', 'name' => 'Taxta', 'unit' => 'm³'])];
        $this->putMaterial($task, $wood, ['quantity' => '8', 'delivery_days' => '3'])->assertSessionHasNoErrors();
        $order = $this->buy([[$this->decided($nails, '5'), '5', '1'], [$this->decided($wood, '10'), '10', '100']], ['expected_on' => '']);
        $says = fn (string $risk) => $this->assertContains("delivery: Sifariş № {$order->number}, Metal MMC: {$risk} 08.03.2027 tarixinə qədər lazımdır", $this->told('storekeeper'));
        // Nobody has said when it comes, so nobody knows how much of it will be late.
        $this->travelTo('2027-03-02 09:00');
        $says('çatdırılma tarixi yazılmayıb. “Dam örtüyü” işi üçün Taxta');
        $order->forceFill(['expected_on' => '2027-03-10'])->save();
        $this->travelTo('2027-03-03 09:00');
        $says('10.03.2027 tarixində gəlməlidir. “Dam örtüyü” işi üçün Taxta 8 m³');
    }

    /** A supplier who has not come is a matter for the buyer, the storekeeper and the one who answers for the work. */
    public function test_an_order_that_is_late_warns_everyone_whom_it_concerns(): void
    {
        $task = $this->inForce($line = $this->line('5', '100'), '100', '2027-03-08', '2027-03-13', ['delivery_days' => '3']);
        $order = $this->buy([[$this->decided($line, '100'), '100', '10']], ['expected_on' => '2027-03-02']);
        $this->travelTo('2027-03-02 09:00');
        $this->assertSame(["delivery: Sifariş № {$order->number}, Metal MMC: bu gün gəlməlidir"], $this->told('buyer'));
        $this->assertSame(["delivery: Sifariş № {$order->number}, Metal MMC: bu gün gəlməlidir"], $this->told('storekeeper'));
        $this->assertSame([], array_filter($this->told('foreman'), fn (string $text) => str_contains($text, 'gecikir')));
        $this->travelTo('2027-03-03 09:00');
        $late = "Sifariş № {$order->number}, Metal MMC: 02.03.2027 tarixində gəlməli idi. “Dam örtüyü” işi üçün Dam örtüyü 100 m² 08.03.2027 tarixinə qədər lazımdır";
        foreach (['buyer', 'storekeeper', 'manager'] as $who) {
            $this->assertContains("delivery: {$late}", $this->told($who));
        }
        $this->assertContains('work_material: Dam örtüyü (B01-005): 100 m² gecikir, 08.03.2027 tarixinə qədər sahədə olmalıdır. İş: Dam örtüyü, 08.03.2027', $this->told('foreman'));
        $this->switchTo('storekeeper')->get(route('orders.show', $order->id))->assertSee('02.03.2027 tarixində gəlməli idi. “Dam örtüyü” işi üçün Dam örtüyü 100 m² 08.03.2027 tarixinə qədər lazımdır.');
        $this->assertContains("delivery (oxunub): {$late}", $this->told('storekeeper'));
        // Tomorrow it is still not here, and everyone hears of it once more.
        $this->travelTo('2027-03-04 09:00');
        $this->assertContains("delivery: {$late}", $this->told('storekeeper'));
        $this->receive($order, '100');
        foreach (['buyer', 'storekeeper', 'manager', 'foreman'] as $who) {
            $this->assertSame([], array_filter($this->told($who), fn (string $text) => ! str_starts_with($text, 'work_start')));
        }
        $this->assertNumbers(['0', '100'], [($need = (new Schedule($this->project))->materials()->sole())->missing, $need->here]);
        $this->assertSame('new', $this->going($task)->state());
    }

    /** The second building goes first: its material has to be bought first now, and what is ordered stays ordered. */
    public function test_purchases_follow_the_schedule_and_orders_stay(): void
    {
        [$a, $b] = [$this->line('1', '100'), $this->line('1', '100', 'B02', ['name' => 'Beton'])];
        $first = $this->planned($a, '100', '2027-03-15', '2027-03-20', ['delivery_days' => '5']);
        $second = $this->planned($b, '100', '2027-04-05', '2027-04-10', ['delivery_days' => '5']);
        $this->approveSchedule()->assertSessionHasNoErrors();
        // The site has asked for the second one earlier: that does not matter.
        [$wanted, $other] = [$this->ask($b, '60', ['needed_on' => '2027-02-25']), $this->ask($a, '60', ['needed_on' => '2027-03-14'])];
        $order = $this->ordered($a, '40', more: ['excess_reason' => 'Hissə-hissə']);
        $purchases = fn () => $this->page('purchases', [], 'buyer');
        $this->assertMatchesRegularExpression('/B01-001 Dam örtüyü 60 m².*son alış günü: 09\.03\.2027.*B02-001 Beton 60 m².*son alış günü: 30\.03\.2027/u', $purchases());
        $this->assertMatchesRegularExpression('/B01-001 Dam örtüyü.*B02-001 Beton/u', $this->schedule('materiallar'));
        $this->switchTo('manager')->put(route('schedule.edit', $second->id), [...$this->scheduleForm($b, '100', '2027-03-08', '2027-03-13'), 'version' => $this->versionOf(route('schedule.edit', $second->id))])->assertSessionHasNoErrors();
        $this->put(route('schedule.edit', $first->id), [...$this->scheduleForm($a, '100', '2027-04-05', '2027-04-10'), 'version' => $this->versionOf(route('schedule.edit', $first->id))])->assertSessionHasNoErrors();
        // Until it is approved, the former plan is in force.
        $this->assertMatchesRegularExpression('/B01-001 Dam örtüyü 60 m².*B02-001 Beton 60 m²/u', $purchases());
        $this->approveSchedule('B02 əvvəl tikilir')->assertSessionHasNoErrors();
        $this->assertMatchesRegularExpression('/B02-001 Beton 60 m².*son alış günü: 02\.03\.2027.*B01-001 Dam örtüyü 60 m².*son alış günü: 30\.03\.2027/u', $purchases());
        $this->assertMatchesRegularExpression('/B02-001 Beton.*B01-001 Dam örtüyü/u', $this->schedule('materiallar'));
        // The same order for what is decided and not ordered yet.
        $this->decide($wanted, '0');
        $this->decide($other, '0');
        $this->assertMatchesRegularExpression('/Satın alınmalıdır.*B02-001 Beton.*B01-001 Dam örtüyü/u', $purchases());
        $this->assertSame(['ordered', '40.0000'], [$order->refresh()->status, $order->lines()->sole()->quantity]);
        $this->assertNumbers(['60', '40'], [($need = $this->need($a))->requested, $need->onWay]);
    }

    // ---- the plan and the reports

    /** The evening report of today belongs to the plan of today, or the work would seem to be a day ahead every evening. */
    public function test_today_counts_as_soon_as_its_report_is_approved(): void
    {
        $task = $this->inForce($this->work('5', '1000'), '1000', '2027-03-01', '2027-03-11');
        $this->travelTo('2027-03-04 19:00');
        $this->approve($this->reported([[$task->line, '300']], daysAgo: 1))->assertSessionHasNoErrors();
        $today = $this->reported([[$task->line, '40']]);
        $work = $this->going($task);
        $this->assertNumbers(['300', '300', '40', '0'], [$work->planned(), $work->done, $work->waiting, $work->lag()]);
        $this->approve($today)->assertSessionHasNoErrors();
        $work = $this->going($task);
        $this->assertNumbers(['400', '340', '0', '60', '85'], [$work->planned(), $work->done, $work->waiting, $work->lag(), $work->percent()]);
        // Another brigade may still report today. Tomorrow morning it is behind.
        $this->assertSame(['working', 0, '04.03.2027'], [$work->state(), $work->delay(), $work->countedTo()->format('d.m.Y')]);
        $this->assertSame([], $this->told('foreman'));
        $this->travelTo('2027-03-05 07:00');
        $this->assertSame(['behind', 1], [($work = $this->going($task))->state(), $work->delay()]);
        $this->assertStringStartsWith('work_late: Dam örtüyü (B01-005): 60 m² geri qalır, planın 85%-i görülüb', $this->told('foreman')[0]);
        // What was missing this morning already is not forgiven by a small report in the evening.
        $this->travelTo('2027-03-05 18:00');
        $this->approve($this->reported([[$task->line, '40']]));
        $this->assertNumbers(['500', '380', '120'], [($work = $this->going($task))->planned(), $work->done, $work->lag()]);
        $this->assertSame(['behind', 1], [$work->state(), $work->delay()]);
        $this->travelTo('2027-03-06 07:00');
        $this->assertSame(['behind', 2], [$this->going($task)->state(), $this->going($task)->delay()]);
    }

    /** No work goes exactly by the plan. It is behind when a tenth of the plan is missing, or the volume of a day. */
    public function test_a_small_lag_is_shown_but_alarms_nobody(): void
    {
        $task = $this->inForce($line = $this->work('5', '1000'), '1000', '2027-03-01', '2027-03-11');
        $this->assertSame('new', $this->going($task)->state());
        $this->travelTo('2027-03-01 23:00');
        $this->assertSame('new', $this->going($task)->state());
        $this->travelTo('2027-03-02 07:00');
        $this->assertSame(['unbegun', '12.03.2027'], [$this->going($task)->state(), $this->going($task)->endsOn()->format('d.m.Y')]);
        $this->travelTo('2027-03-06 07:00');
        $this->approve($this->reported([[$line, '450']], daysAgo: 1));
        // 500 are planned. 50 are missing: exactly a tenth, and half of a day.
        $this->assertNumbers(['50', '90'], [($work = $this->going($task))->lag(), $work->percent()]);
        $this->assertSame(['working', 0], [$work->state(), $work->delay()]);
        $this->travelTo('2027-03-06 08:00');
        $this->inForce($other = $this->work('6', '1000'), '1000', '2027-03-06', '2027-03-17');
        $this->approve($this->reported([[$line, '39.9']], daysAgo: 0));
        $this->assertNumbers(['600', '489.9', '110.1'], [($work = $this->going($task))->planned(), $work->done, $work->lag()]);
        $this->assertSame(['working', 0], [$work->state(), $work->delay()]);
        $this->travelTo('2027-03-08 07:00');
        // More than a day: the second one is lost too, although not all of it.
        $this->assertSame(['behind', 2], [($work = $this->going($task))->state(), $work->delay()]);
        // A report that waits for the manager is no reason to call anyone.
        $this->travelTo('2027-03-08 07:00');
        $this->assertSame('behind', $this->going($task)->state());
        $this->travelTo('2027-03-08 20:00');
        $this->reported([[$line, '150']], who: 'manager');
        $this->assertSame(['working', '489.9000'], [$this->going($task)->state(), (string) $this->going($task)->done]);
        $this->travelTo('2027-03-12 07:00');
        $this->assertSame('late', $this->going($task)->state());
        $this->approve($this->reported([[$line, '360.1']], daysAgo: 1));
        $this->approve(DailyReport::where('status', 'sent')->sole(), 'director');
        $this->assertSame(['done', 0, '11.03.2027'], [($work = $this->going($task))->state(), $work->delay(), date('d.m.Y', strtotime($work->finishedOn()))]);
        $this->assertSame('unbegun', $this->going(ScheduleTask::where('estimate_line_id', $other->id)->sole())->state());
    }

    /** The reports know the line and not the floor. What is done fills the works in the order of the plan, and nothing counts twice. */
    public function test_the_volume_of_a_divided_line_counts_once(): void
    {
        $line = $this->work('5', '300');
        $first = $this->planned($line, '150', '2027-03-01', '2027-03-03', ['title' => '1-ci mərtəbə']);
        $second = $this->planned($line, '150', '2027-03-04', '2027-03-06', ['title' => '2-ci mərtəbə']);
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-05 07:00');
        $this->approve($this->reported([[$line, '100']], daysAgo: 3));
        $this->approve($this->reported([[$line, '60']], daysAgo: 1));
        $this->assertNumbers(['150', '10', '50'], [$this->going($first)->done, $this->going($second)->done, $this->going($second)->planned()]);
        $this->assertSame(['done', 'behind'], [$this->going($first)->state(), $this->going($second)->state()]);
        $this->assertSame(['2027-03-02', '2027-03-04', '2027-03-04', null], [$this->going($first)->begunOn(), $this->going($first)->finishedOn(), $this->going($second)->begunOn(), $this->going($second)->finishedOn()]);
        // Both at the same time: each gets first what it should have by that day.
        $both = $this->work('6', '300');
        [$left, $right] = [$this->planned($both, '150', '2027-03-05', '2027-03-08', ['title' => 'Sol qanad']), $this->planned($both, '150', '2027-03-05', '2027-03-08', ['title' => 'Sağ qanad'])];
        $this->approveSchedule('Yeni işlər')->assertSessionHasNoErrors();
        $this->travelTo('2027-03-06 07:00');
        $this->approve($this->reported([[$both, '80']], daysAgo: 1));
        $this->assertNumbers(['50', '30'], [$this->going($left)->done, $this->going($right)->done]);
    }

    /** Whoever approves new days for a work that goes on starts from what is done. */
    public function test_new_days_count_from_what_is_done(): void
    {
        $task = $this->inForce($line = $this->work('5', '1000'), '1000', '2027-03-01', '2027-03-11');
        $this->travelTo('2027-03-04 08:00');
        $this->approve($this->reported([[$line, '200']], daysAgo: 1));
        $this->assertSame(['behind', '12.03.2027'], [$this->going($task)->state(), $this->going($task)->endsOn()->format('d.m.Y')]);
        $this->change($task, ['ends_on' => '2027-03-13'])->assertSessionHasNoErrors();
        $this->approveSchedule('Usta azdır')->assertSessionHasNoErrors();
        // 800 are left for nine days, today among them.
        $work = $this->going($task->refresh());
        $this->assertNumbers(['200', '0', '88.8889'], [$work->planned(), $work->lag(), $work->on(Workdays::number('2027-03-04'))]);
        $this->assertSame(['working', 0], [$work->state(), $work->delay()]);
        $this->travelTo('2027-03-05 08:00');
        $this->assertNumbers(['288.8889'], [$this->going($task)->planned()]);
    }

    // ---- planning

    public function test_a_line_is_divided_and_never_exceeds_the_estimate(): void
    {
        $line = $this->work('5', '100');
        $pick = fn () => $this->page('schedule.create', $this->project->id);
        $this->assertStringContainsString('qalıb: 100 m²', $pick());
        $first = $this->planned($line, '60', '2027-03-01', '2027-03-03', ['title' => '1-ci mərtəbə']);
        $this->assertStringContainsString('qalıb: 40 m²', $pick());
        $this->assertStringContainsString('Smetada: 100 m². Hələ qrafikə yazılmayıb: 40 m².', $this->page('schedule.create', [$this->project->id, 'movqe' => $line->ref()]));
        $create = fn (string $quantity) => $this->switchTo('manager')->post(route('schedule.create', $this->project->id), $this->scheduleForm($line, $quantity, '2027-03-04', '2027-03-06', ['title' => '2-ci mərtəbə']));
        $create('40,0001')->assertSessionHasErrors(['quantity' => 'Smetada 100 m² var, başqa işlərə 60 m² yazılıb. Bu işə ən çox 40 m² yazmaq olar.']);
        $create('40')->assertSessionHasNoErrors();
        $this->assertStringContainsString('hamısı qrafikdədir', $pick());
        $this->change($first, ['quantity' => '61'])->assertSessionHasErrors('quantity');
        $this->change($first, ['quantity' => '50'])->assertSessionHasNoErrors();
        // Two people give away the same rest at the same moment.
        $other = $this->scheduleForm($line, '10', '2027-03-08', '2027-03-09', ['title' => '3-cü mərtəbə']);
        $this->meanwhile(fn () => ScheduleTask::where('id', $first->id)->update(['new_quantity' => '55']));
        $this->post(route('schedule.create', $this->project->id), $other)->assertSessionHasErrors('quantity');
        $this->assertSame(2, ScheduleTask::count());
    }

    public function test_the_same_form_sent_twice_changes_nothing(): void
    {
        $form = $this->scheduleForm($line = $this->line('5', '100'), '60', '2027-03-01', '2027-03-03');
        $url = route('schedule.create', $this->project->id);
        $this->switchTo('manager')->post($url, $form)->assertSessionHas('success');
        $this->post($url, $form)->assertSessionHas('warning', 'Bu iş artıq yazılıb, təkrar yazılmadı.');
        $this->assertSame([1, 1], [ScheduleTask::count(), ScheduleMaterial::count()]);
        $review = route('schedule.review', $this->project->id);
        $approval = ['version' => $this->versionOf($review), 'form_key' => $this->key()];
        $this->post($review, $approval)->assertSessionHas('success', 'Qrafik təsdiqləndi (versiya 1). Yeni tarixlər indi qüvvədədir.');
        $this->post($review, $approval)->assertSessionHas('warning', 'Bu dəyişikliklər artıq təsdiqlənib.');
        $this->post($review, ['version' => 'x', 'form_key' => $this->key(), 'reason' => 'Yenə'])->assertSessionHasErrors('project');
        $this->assertSame(1, ScheduleVersion::count());
        $this->switchTo('manager')->get($review)->assertRedirect(route('schedule', $this->project->id));
        $this->assertSame(['Qrafikə iş yazıldı: Dam örtüyü (B01-005), 60 m², 01.03.2027 – 03.03.2027', 'İş qrafiki təsdiqləndi: versiya 1, 1 iş'], LogEntry::where('text', 'like', '%rafik%')->orderBy('id')->pluck('text')->map(fn (string $text) => str_replace("\u{00A0}", ' ', $text))->all());
    }

    /** "Back" in the browser, another floor in the same form, "Əlavə et": that is another work, and sent once more it is the same one. */
    public function test_a_form_that_is_used_again_writes_another_work(): void
    {
        $form = $this->scheduleForm($line = $this->work('5', '300'), '150', '2027-03-01', '2027-03-06', ['title' => '1-ci mərtəbə']);
        $url = route('schedule.create', $this->project->id);
        $this->switchTo('manager')->post($url, $form)->assertSessionHas('success');
        $second = [...$form, 'title' => '2-ci mərtəbə', 'starts_on' => '2027-03-08', 'ends_on' => '2027-03-13'];
        $this->post($url, $second)->assertSessionHas('success', 'Qrafikə yazıldı. Tarixlər qrafik təsdiqlənəndə qüvvəyə minəcək.');
        foreach ([$form, $second] as $again) {
            $this->post($url, $again)->assertSessionHas('warning', 'Bu iş artıq yazılıb, təkrar yazılmadı.');
        }
        $this->assertSame(['1-ci mərtəbə', '2-ci mərtəbə'], ScheduleTask::orderBy('id')->pluck('title')->all());
        // A colleague has renamed the first one since then: it is still the work of that form.
        $this->change(ScheduleTask::where('title', '1-ci mərtəbə')->sole(), ['title' => 'Birinci mərtəbə'])->assertSessionHasNoErrors();
        $this->post($url, $form)->assertSessionHas('warning', 'Bu iş artıq yazılıb, təkrar yazılmadı.');
        $this->assertSame(2, $line->fresh()->getConnection()->table('schedule_tasks')->count());
    }

    /** While somebody writes a work, a new version of the estimate leaves its line out. */
    public function test_a_line_that_has_left_the_estimate_meanwhile(): void
    {
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        [$line, $other] = [$this->work('5', '300'), $this->work('6', '100', more: ['name' => 'Boya'])];
        $form = $this->scheduleForm($line, '300', '2027-03-15', '2027-03-20');
        $this->renewEstimate([$this->row('6', 'Boya', '100')]);
        $url = route('schedule.create', $this->project->id);
        foreach ([$this->switchTo('manager')->post($url, $form), $this->get("{$url}?movqe={$line->ref()}")] as $answer) {
            $answer->assertRedirect($url)->assertSessionHas('warning', 'Bu mövqe smetanın yeni versiyasında yoxdur: Dam örtüyü. Başqa mövqe seçin.');
        }
        $this->assertSays(['Bu mövqe smetanın yeni versiyasında yoxdur: Dam örtüyü.', 'B01-006 Boya'], $this->said($this->get($url)->assertOk()));
        // Of a line that never was in this project nobody learns more than before.
        $strange = $this->line('9', '10', project: tap($this->makeProject('Başqa'), fn ($project) => $project->members()->attach($this->people['estimator'])));
        foreach ([$strange->ref(), '999999999', '0', 'e1', '1e3', str_repeat('9', 30), ''] as $ref) {
            $this->switchTo('manager')->post($url, [...$form, 'movqe' => $ref])->assertNotFound();
        }
        $this->assertSame(0, ScheduleTask::count());
    }

    public function test_what_is_wrong_is_said_at_the_field(): void
    {
        $line = $this->work('5', '100');
        $url = route('schedule.create', $this->project->id);
        $this->switchTo('manager')->post($url, ['movqe' => $line->ref(), 'form_key' => $this->key()])->assertSessionHasErrors([
            'title' => 'İşin adını yazın.', 'quantity', 'starts_on' => 'İş nə vaxt başlayır? Yazın.', 'ends_on' => 'İş nə vaxt bitir? Yazın.', 'responsible_id' => 'Kim cavab verəcək? Əməkdaşı seçin.',
        ]);
        $refused = fn (array $more, array $errors) => $this->post($url, $this->scheduleForm($line, '10', '2027-03-01', '2027-03-03', $more))->assertSessionHasErrors($errors);
        $refused(['starts_on' => '2027-03-07'], ['starts_on' => 'Bazar günü iş günü deyil. Başqa gün seçin.']);
        $refused(['ends_on' => '2027-03-07'], ['ends_on' => 'Bazar günü iş günü deyil. Başqa gün seçin.']);
        $refused(['ends_on' => '2027-02-27'], ['ends_on' => 'İş başlamazdan əvvəl bitə bilməz.']);
        foreach (['0027-03-01', '2101-03-01', 'sabah', '2027-02-30'] as $day) {
            $refused(['starts_on' => $day, 'ends_on' => $day], ['starts_on', 'ends_on']);
        }
        foreach (['0', '-5', 'on'] as $quantity) {
            $refused(['quantity' => $quantity], ['quantity']);
        }
        $refused(['delivery_days' => '1.5'], ['delivery_days' => 'Gün sayını tam rəqəmlə yazın.']);
        $refused(['delivery_days' => '301'], ['delivery_days' => 'Ən çox 300 gün yazmaq olar.']);
        foreach ([$this->people['customer'], $this->people['admin'], $this->person('kenar', [Role::Foreman])] as $stranger) {
            $refused(['responsible_id' => $stranger->id], ['responsible_id' => 'Bu əməkdaş layihədə deyil. Siyahıdan başqasını seçin.']);
        }
        $this->assertSame(0, ScheduleTask::count());
        $page = $this->from($url.'?movqe='.$line->ref())->followingRedirects()->post($url, $this->scheduleForm($line, '101', '2027-03-01', '2027-03-03', ['title' => 'Birinci mərtəbə', 'executor' => 'Briqada 1']));
        $page->assertSee('value="101"', false)->assertSee('value="Birinci mərtəbə"', false)->assertSee('value="Briqada 1"', false)->assertSee('Smetada 100');
    }

    /** What has to end first really does: links move the works that wait, and never go round in a circle. */
    public function test_a_work_begins_after_the_one_before_it(): void
    {
        [$a, $b, $c] = array_map(fn (int $number) => $this->planned($this->work((string) $number, '100', more: ['name' => "İş {$number}"]), '100', '2027-03-01', '2027-03-03'), [1, 2, 3]);
        $this->after($b, $a)->assertSessionHas('success', 'Yazıldı: bu iş “İş 1” bitəndən sonra başlayır. Tarixi dəyişən işlər: “İş 2”.');
        $this->after($c, $b)->assertSessionHas('success', 'Yazıldı: bu iş “İş 2” bitəndən sonra başlayır. Tarixi dəyişən işlər: “İş 3”.');
        $this->assertSame([['01.03', '03.03'], ['04.03', '06.03'], ['08.03', '10.03']], array_map(fn (ScheduleTask $task) => $this->days($task, 'new_'), [$a, $b, $c]));
        $this->after($a, $c)->assertSessionHasErrors(['project' => '“İş 3” özü bu işdən asılıdır. Əks asılılıq yazmaq olmaz.']);
        $this->after($a, $a)->assertSessionHasErrors(['project' => 'İş özündən asılı ola bilməz.']);
        $this->after($b, $a)->assertSessionHasNoErrors();
        // Only what can be chosen is offered.
        $this->assertStringContainsString('Seçmək üçün başqa iş yoxdur', $this->page('schedule.previous', $a->id));
        $this->assertStringContainsString('B01-001 İş 1', $this->page('schedule.previous', $c->id));
        $this->assertStringNotContainsString('B01-002 İş 2', $this->page('schedule.previous', $c->id));
        // The first one gets longer, and the others go with it.
        $this->change($a, ['ends_on' => '2027-03-05'])->assertSessionHas('success', 'Saxlanıldı. Tarixi dəyişən işlər: “İş 2”, “İş 3”.');
        $this->assertSame([['06.03', '09.03'], ['10.03', '12.03']], array_map(fn (ScheduleTask $task) => $this->days($task, 'new_'), [$b, $c]));
        $this->change($b, ['starts_on' => '2027-03-05', 'ends_on' => '2027-03-09'])->assertSessionHasErrors(['starts_on' => 'Əvvəlki iş 05.03.2027 tarixində bitir: “İş 1”. Bu iş 06.03.2027 və ya daha sonra başlaya bilər.']);
        // If it gets shorter again, nobody moves the others back: that is for the manager to say.
        $this->change($a, ['ends_on' => '2027-03-03'])->assertSessionHasNoErrors();
        $this->assertSame(['06.03', '09.03'], $this->days($b, 'new_'));
        $this->switchTo('manager')->delete(route('schedule.unlink', [$b->id, $a->id]))->assertSessionHas('success', 'Asılılıq silindi.');
        $this->change($b, ['starts_on' => '2027-03-01', 'ends_on' => '2027-03-03'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Bu iş başqa işin bitməsini gözləmir.', $this->page('schedule.show', $b->id));
    }

    public function test_only_what_was_seen_can_be_approved(): void
    {
        $task = $this->planned($this->work('5', '100'), '100', '2027-03-01', '2027-03-03');
        $version = $this->switchTo('manager')->versionOf($url = route('schedule.review', $this->project->id));
        $this->change($task, ['ends_on' => '2027-03-05']);
        $this->post($url, ['version' => $version, 'form_key' => $this->key()])->assertSessionHasErrors(['project' => 'Siz baxarkən qrafik dəyişib. Yeni halına baxın və düyməni yenidən basın.']);
        $this->delete($url, ['version' => $version])->assertSessionHasErrors('project');
        $this->assertFalse($task->refresh()->isInForce());
        // The first approval needs no reason. Every other one does.
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->change($task, ['ends_on' => '2027-03-06'])->assertSessionHas('success', 'Saxlanıldı. Yeni həcm və tarixlər qrafik təsdiqlənəndə qüvvəyə minəcək.');
        $this->approveSchedule()->assertSessionHasErrors(['reason' => 'Qrafik niyə dəyişir? Yazın.']);
        // Two people edit the same work.
        $form = [...$this->scheduleForm($task->line, '100', '2027-03-01', '2027-03-09'), 'version' => $this->versionOf(route('schedule.edit', $task->id))];
        $this->change($task, ['ends_on' => '2027-03-08'])->assertSessionHasNoErrors();
        $this->put(route('schedule.edit', $task->id), $form)->assertSessionHasErrors('project');
        $this->assertSame('08.03', $this->days($task, 'new_')[1]);
        // Back to what is in force: nothing waits any more.
        $this->change($task, ['ends_on' => '2027-03-05'])->assertSessionHas('success', 'Saxlanıldı.');
        $this->assertFalse($task->refresh()->isChanged());
    }

    /** What is thrown away, what leaves and what stays after all. */
    public function test_works_leave_the_schedule_with_the_next_approval(): void
    {
        [$first, $second] = [$this->work('1', '100'), $this->work('2', '100', more: ['name' => 'Suvaq'])];
        $roof = $this->inForce($first, '100', '2027-03-01', '2027-03-03');
        $new = $this->planned($second, '100', '2027-03-04', '2027-03-06');
        $this->after($new, $roof);
        $this->leave($new)->assertRedirect(route('schedule', $this->project->id));
        $this->assertNull($new->fresh());
        $this->leave($roof)->assertSessionHas('success', 'İş qrafik təsdiqlənəndə çıxarılacaq.');
        $this->assertStringContainsString('Qrafik təsdiqlənəndə bu iş ondan çıxarılacaq.', $this->page('schedule.show', $roof->id));
        // Its volume is free for other works at once. If they have taken it, there is no way back.
        $other = $this->planned($first, '40', '2027-03-08', '2027-03-10', ['title' => 'Qalan dam']);
        $this->post(route('schedule.stay', $roof->id))->assertSessionHasErrorsIn('qalsin', ['quantity']);
        $this->leave($other);
        $this->post(route('schedule.stay', $roof->id))->assertSessionHasNoErrors();
        $this->assertFalse($roof->refresh()->isChanged());
        $this->leave($roof);
        $this->approveSchedule('Dam lazım deyil')->assertSessionHasNoErrors();
        $this->assertSame(2, $roof->refresh()->removed_in);
        $this->assertSays(['Bu iş qrafikdən çıxarılıb (versiya 2).', 'Çıxarılıb: 100 m², 01.03.2027 – 03.03.2027'], $this->page('schedule.show', $roof->id));
        $this->assertStringContainsString('Hələ iş qrafiki yoxdur.', $this->schedule());
        $this->switchTo('manager')->get(route('schedule.edit', $roof->id))->assertRedirect(route('schedule', $this->project->id));
        // The changes that nobody has approved can be thrown away together.
        $kept = $this->inForce($first, '50', '2027-03-08', '2027-03-10');
        $this->change($kept, ['quantity' => '70']);
        $draft = $this->planned($second, '100', '2027-03-04', '2027-03-06');
        $this->switchTo('manager')->delete($url = route('schedule.review', $this->project->id), ['version' => $this->versionOf($url)])->assertSessionHas('success');
        $this->assertSame([false, null], [$kept->refresh()->isChanged(), $draft->fresh()]);
        $this->assertNumbers(['50'], [BigDecimal::of($kept->quantity)]);
        $this->assertSays(['Versiya 3', 'Versiya 2', 'Çıxarılıb: 100 m²', 'Versiya 1'], $this->page('schedule.versions', $this->project->id));
    }

    /** "Bəli, çıxar" pressed twice: what was wanted has happened. */
    public function test_a_work_thrown_away_twice_is_no_error(): void
    {
        $task = $this->planned($this->work('5', '300'), '300', '2027-03-15', '2027-03-20');
        $page = $this->switchTo('manager')->get(route('schedule.show', $task->id))->assertSee('name="layihe" value="'.$this->project->id.'"', false)->getContent();
        preg_match('/id="cixar".*?name="version" value="(\w+)"/s', $page, $found);
        $leave = fn (array $more = []) => $this->post(route('schedule.leave', $task->id), ['version' => $found[1], 'layihe' => $this->project->id, ...$more]);
        foreach (['Qrafikdən çıxarıldı: Dam örtüyü.', 'İş qrafikdən çıxarıldı.', 'İş qrafikdən çıxarıldı.'] as $said) {
            $leave()->assertRedirect(route('schedule', $this->project->id))->assertSessionHas('success', $said);
        }
        $this->assertSame([0, 1], [ScheduleTask::count(), LogEntry::where('text', 'like', '%çıxarıl%')->count()]);
        // Nobody else learns which works there were.
        foreach (['', 'x', '999999999', $this->makeProject('Başqa')->id] as $project) {
            $leave(['layihe' => $project])->assertNotFound();
        }
        $this->switchTo('foreman')->post(route('schedule.leave', $task->id), ['version' => $found[1], 'layihe' => $this->project->id])->assertStatus(403);
    }

    /** 300 letters is the most that the form takes, and none of them gets lost. */
    public function test_a_long_reason_is_kept_whole(): void
    {
        $task = $this->inForce($line = $this->work('5', '100'), '100', '2027-03-01', '2027-03-04');
        $this->change($task, ['ends_on' => '2027-03-05'])->assertSessionHasNoErrors();
        $this->approveSchedule($reason = str_repeat('ə', 300))->assertSessionHasNoErrors();
        $this->travelTo('2027-03-05 08:00');
        $this->approve($this->reported([[$line, '80']], daysAgo: 1));
        $this->closeWork($task, $reason.'ə')->assertSessionHasErrorsIn('bitib', ['reason']);
        $this->closeWork($task, $reason)->assertSessionHasNoErrors();
        $this->assertSame([$reason, "İş bitib. {$reason}"], ScheduleVersion::orderBy('number')->pluck('reason')->slice(-2)->values()->all());
    }

    /** Less was done than planned, and no more will be: the rest can go to another work. */
    public function test_a_work_can_end_with_less_than_was_planned(): void
    {
        $task = $this->inForce($line = $this->work('5', '100'), '100', '2027-03-01', '2027-03-04');
        $finish = function (array $more = []) use ($task): TestResponse {
            $mark = $this->markOf($task, 'bitib');

            return $this->post(route('schedule.finish', $task->id), ['reason' => 'Lahiyə dəyişib', 'form_key' => $this->key(), 'version' => $mark, ...$more]);
        };
        // Nothing has been done yet: there is no such button, and nobody can press it.
        $this->assertNull($this->markOf($task, 'bitib'));
        $finish()->assertSessionHasErrorsIn('bitib', ['reason']);
        $this->travelTo('2027-03-05 08:00');
        $this->approve($this->reported([[$line, '80']], daysAgo: 2));
        $waiting = $this->reported([[$line, '5']], daysAgo: 1);
        $finish()->assertSessionHasErrorsIn('bitib', ['reason' => 'Bu iş üzrə təsdiq gözləyən hesabat var. Əvvəlcə hesabatı təsdiqləyin.']);
        $this->approve($waiting);
        $finish(['reason' => ''])->assertSessionHasErrorsIn('bitib', ['reason' => 'Səbəbi yazın.']);
        $key = $this->key();
        $finish(['form_key' => $key])->assertSessionHas('success');
        $finish(['form_key' => $key])->assertSessionHasNoErrors();
        $this->assertSame(['done', '85.0000', 2], [$this->going($task)->state(), $task->refresh()->quantity, ScheduleVersion::count()]);
        $this->assertSays(['100 m², 01.03.2027 – 04.03.2027 → 85 m², 01.03.2027 – 04.03.2027', 'Səbəb: İş bitib. Lahiyə dəyişib'], $this->page('schedule.show', $task->id));
        $this->planned($line, '15', '2027-03-08', '2027-03-09', ['title' => 'Qalan hissə']);
        $this->assertSame([], $this->told('foreman'));
    }

    /** A button says yes to what the page showed. If a colleague has changed the work since then, nothing happens. */
    public function test_a_button_on_a_page_that_is_out_of_date(): void
    {
        $task = $this->planned($line = $this->line('1', '300'), '300', '2027-03-01', '2027-03-06');
        $row = ScheduleMaterial::sole();
        $refused = ['project' => 'Siz baxarkən bu iş dəyişib. Heç nə edilmədi: baxın və lazımdırsa, düyməni yenidən basın.'];
        $mark = $this->markOf($task, 'cixar');
        $this->change($task, ['title' => 'Damın hamısı'], 'director')->assertSessionHasNoErrors();
        $this->switchTo('manager')->post(route('schedule.leave', $task->id), ['version' => $mark])->assertSessionHasErrors($refused);
        $this->post(route('schedule.leave', $task->id))->assertSessionHasErrors($refused);
        $mark = $this->markOf($task, "material{$row->id}");
        $this->putMaterial($task, $line, ['delivery_days' => '7'], 'director')->assertSessionHasNoErrors();
        $this->switchTo('manager')->delete(route('schedule.material.drop', [$task->id, $row->id]), ['version' => $mark])->assertSessionHasErrors($refused);
        $this->assertSame(['Damın hamısı', 7], [$task->refresh()->title, $row->refresh()->delivery_days]);
        // Two presses at the same moment: the second one finds nothing left to do, and the journal has nothing to say about it.
        $mark = $this->markOf($task, "material{$row->id}");
        $this->meanwhile(fn () => ScheduleMaterial::whereKey($row->id)->delete());
        $this->delete(route('schedule.material.drop', [$task->id, $row->id]), ['version' => $mark])->assertSessionHasNoErrors();
        $this->assertSame([0, 0], [ScheduleMaterial::count(), LogEntry::where('text', 'like', 'Qrafikdə işin materialı silindi%')->count()]);

        // The button says how much is done, and that is what the plan becomes.
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-04 08:00');
        $this->approve($this->reported([[$line, '100']], daysAgo: 2));
        $mark = $this->markOf($task, 'bitib');
        $this->approve($this->reported([[$line, '50']], daysAgo: 1));
        $finish = fn () => $this->switchTo('manager')->from(route('schedule.show', $task->id))->followingRedirects()->post(route('schedule.finish', $task->id), ['reason' => 'Material çatmır', 'form_key' => $this->key(), 'version' => $mark])->assertOk();
        $page = $finish()->assertSee('value="Material çatmır"', false);
        $this->assertSays($text = ['Siz yazarkən bu işin planı və ya görülən həcmi dəyişib.', 'Görülən iş: 150 m², plan: 300 m²'], $this->said($page));
        // By now everything is done, and the page has no such button any more. It says why nothing has happened all the same.
        $this->approve($this->reported([[$line, '150']]));
        $this->assertSays([$text[0]], $this->said($finish()));
        $this->assertSame(['300.0000', 1], [$task->refresh()->quantity, ScheduleVersion::count()]);
    }

    // ---- what else it has to do with

    /** The estimate has become less, and one of its lines is gone: the schedule says what does not fit, and expects nothing of what is no longer there. */
    public function test_a_new_version_of_the_estimate_has_to_be_followed(): void
    {
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        [$roof, $plaster, $mix] = [$this->line('1', '100'), $this->line('2', '200', more: ['name' => 'Suvaq']), $this->line('3', '50', more: ['name' => 'Kərpic'])];
        $first = $this->planned($roof, '100', '2027-03-01', '2027-03-06');
        $second = $this->planned($plaster, '200', '2027-03-08', '2027-03-13');
        $third = $this->planned($mix, '50', '2027-03-08', '2027-03-13');
        $this->after($second, $first);
        $this->after($third, $second);
        $this->approveSchedule()->assertSessionHasNoErrors();
        // Whoever loads the new version sees that the line has something in the schedule.
        $rows = [$this->row('1', 'Dam örtüyü', '80'), $this->row('3', 'Kərpic', '50', ['kind' => 'İş', 'purchase_price' => null])];
        $estimate = $this->project->estimates()->sole();
        $this->switchTo('estimator')->post(route('estimates.renew', $estimate->id), ['file' => $this->workbook($rows, $estimate->number)])->assertSessionHasNoErrors();
        $this->assertStringContainsString('qrafik', $this->page('estimates.compare', $estimate->id, 'estimator'));
        $this->renewEstimate($rows);
        $this->travelTo('2027-03-10 08:00');
        $this->assertSame(['late', 'gone', 'new'], [$this->going($first)->state(), $this->going($second)->state(), $this->going($third)->state()]);
        // The plaster has not begun, and what was to follow it does not wait for it any more.
        $this->assertSame(['15.03', 0], [$this->days($third)[0], $this->going($third)->delay()]);
        $this->assertStringNotContainsString('Suvaq', implode(' ', $this->told('foreman')));
        $problems = ['Smeta dəyişib, qrafiki ona uyğunlaşdırın:', '“Suvaq”: B01-002 smetadan çıxarılıb. İşi qrafikdən çıxarın.', 'B01-001 Dam örtüyü: smetada 80 m², qrafikdə 100 m². İşlərin həcmini azaldın.'];
        $this->assertSays($problems, $this->schedule());
        // Each of them leads to the place where it is put right.
        $this->get(route('schedule', $this->project->id))->assertSee(['href="'.route('schedule.show', $second->id).'">“Suvaq”', 'href="'.route('schedule', [$this->project->id, 'q' => 'B01-001']).'">B01-001'], false);
        $this->assertStringNotContainsString('Smeta dəyişib', $this->schedule(who: 'foreman'));
        $this->assertSays(['Bu mövqe smetanın yeni versiyasında yoxdur. Sistem bu iş üzrə xəbərdarlıq etmir. İşi qrafikdən çıxarın.'], $this->page('schedule.show', $second->id));
        $this->assertSays(['Smetanın yeni versiyasında bu mövqe materialsızdır. Sistem onu hesablamır.'], $this->page('schedule.show', $third->id));
        $this->assertSame([$first->id], (new Schedule($this->project))->materials()->map(fn ($need) => $need->work->task->id)->all());
        // Nothing can be approved until the schedule fits.
        $this->change($third, ['ends_on' => '2027-03-23'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Təsdiqləmək olmaz:', $this->page('schedule.review', $this->project->id));
        $this->post(route('schedule.review', $this->project->id), ['version' => (new Schedule($this->project))->mark(), 'reason' => 'Yeni smeta', 'form_key' => $this->key()])->assertSessionHasErrors('project');
        $this->change($second, ['quantity' => '10'])->assertSessionHasErrors(['quantity' => 'Bu mövqe smetadan çıxarılıb. Qrafikə yalnız smetada olan işi yazmaq olar.']);
        $this->leave($second)->assertSessionHasNoErrors();
        $this->change($first, ['quantity' => '80'])->assertSessionHasNoErrors();
        $this->approveSchedule('Yeni smeta')->assertSessionHasNoErrors();
        $this->assertSame(['80.0000', 2], [$first->refresh()->quantity, $second->refresh()->removed_in]);
        $this->assertStringNotContainsString('Smeta dəyişib', $this->schedule());
    }

    /** The calendar shows a month day by day, and the diagram every work on one line of time. */
    public function test_the_calendar_and_the_diagram(): void
    {
        foreach (range(1, 6) as $number) {
            $this->planned($this->work((string) $number, '120', more: ['name' => "İş {$number}"]), '120', '2027-03-01', '2027-03-06');
        }
        $this->assertStringContainsString('Təqvim qrafik təsdiqlənəndən sonra dolacaq.', $this->schedule('teqvim'));
        $this->assertStringContainsString('Diaqram qrafik təsdiqlənəndən sonra görünəcək.', $this->schedule('diaqram'));
        $this->approveSchedule()->assertSessionHasNoErrors();
        // Today is in February, where no work is planned: the calendar opens on the first month that has some.
        $this->assertSays(['Mart 2027', '01 .03, bazar ertəsi İş 1 İş 2 İş 3 İş 4 və daha 2 iş', '07 .03, bazar 08 .03'], $this->schedule('teqvim'));
        $this->assertSays(['Fevral 2027', 'Bu ay plan üzrə iş yoxdur.'], $this->schedule('teqvim', more: ['ay' => '2027-02']));
        $this->assertSays(['03.03.2027 B01-001 İş 1 Bu günün planı: 20 m² Məsul: Foreman', 'B01-006 İş 6'], $this->schedule('teqvim', more: ['ay' => '2027-03', 'gun' => '2027-03-03']));
        $this->assertSays(['Bazar günü iş günü deyil.'], $this->schedule('teqvim', more: ['ay' => '2027-03', 'gun' => '2027-03-07']));
        foreach (['ay' => '2027-13', 'gun' => 'x', 'gorunus' => 'yox', 'sehife' => '999'] as $field => $wrong) {
            $this->switchTo('foreman')->get(route('schedule', [$this->project->id, 'gorunus' => 'teqvim', $field => $wrong]))->assertOk();
        }
        // February and March have 59 days: the 1st of March is the 29th of them.
        $chart = $this->switchTo('foreman')->get(route('schedule', [$this->project->id, 'gorunus' => 'diaqram']))->assertOk();
        $chart->assertSee('left:'.number_format(28 * 100 / 59, 3, '.', '').'%;width:'.number_format(6 * 100 / 59, 3, '.', '').'%', false)->assertSee('02.2027')->assertSee('03.2027');
        $this->travelTo('2027-03-08 08:00');
        $this->assertSays(['İş 1 01.03.2027 – 06.03.2027, vaxtı keçib , gözlənilən bitmə: 13.03.2027'], $this->schedule('diaqram'));
        // The list can be searched by the name of the one who answers for the work.
        $this->change(ScheduleTask::where('title', 'İş 5')->sole(), ['responsible_id' => $this->people['estimator']->id, 'executor' => 'Əliyevin briqadası']);
        foreach (['estimator', 'eliyev', 'İş 5', 'b01-005'] as $words) {
            $list = $this->schedule(more: ['q' => $words]);
            $this->assertSays(['İş 5 01.03.2027'], $list);
            $this->assertStringNotContainsString('İş 4 01.03.2027', $list);
        }
        $this->assertStringContainsString('Uyğun iş tapılmadı.', $this->schedule(more: ['q' => 'yoxdur']));
    }

    /** Every building has its foundation, and the concrete is one for all of them. */
    public function test_the_same_work_of_several_buildings_is_told_apart(): void
    {
        $concrete = $this->line('1', '1000', 'UM', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        [$base, $walls] = [[], []];
        foreach (['B01', 'B02'] as $site) {
            $base[$site] = $this->planned($this->line('2', '100', $site, ['name' => 'Bünövrə']), '100', '2027-03-01', '2027-03-06', ['delivery_days' => '3']);
            $walls[$site] = $this->planned($this->work('3', '100', $site, ['name' => 'Divar']), '100', '2027-03-08', '2027-03-13');
            $this->after($walls[$site], $base[$site])->assertSessionHasNoErrors();
        }
        // Somebody has made the walls of the first building wait for the other one as well.
        $this->after($walls['B01'], $base['B02'])->assertSessionHasNoErrors();
        $this->approveSchedule()->assertSessionHasNoErrors();
        foreach (['B01' => '60', 'B02' => '40'] as $site => $volume) {
            $this->putMaterial($base[$site], $concrete, ['quantity' => $volume, 'delivery_days' => '3'])->assertSessionHasNoErrors();
        }

        $this->assertSays(['01 .03, bazar ertəsi B01 Bünövrə B02 Bünövrə', '08 .03, bazar ertəsi B01 Divar B02 Divar'], $this->schedule('teqvim'));
        // Beside a material of its own building the name is enough: the code of the material names the building.
        $this->assertSays(['UM-001 Beton Bünövrə (B01-002) 01.03.2027 tarixinə', 'UM-001 Beton Bünövrə (B02-002) 01.03.2027 tarixinə', 'B01-002 Bünövrə Bünövrə 01.03.2027 tarixinə'], $this->schedule('materiallar'));
        $this->assertSays(['Əvvəlki iş əlavə et Bünövrə bitməlidir: 06.03.2027', 'Bünövrə (B02-002) bitməlidir: 06.03.2027'], $this->page('schedule.show', $walls['B01']->id));
        $this->assertSays(['Bu işi gözləyən işlər Divar (B01-003) plan: 08.03.2027 – 13.03.2027', 'Divar plan: 08.03.2027 – 13.03.2027'], $this->page('schedule.show', $base['B02']->id));

        $this->travelTo('2027-02-25 09:00');
        $this->assertSame([
            'Bünövrə (B01-002): 100 m² alınmalıdır, son alış günü bu gün. İş: Bünövrə, 01.03.2027', 'Bünövrə (B02-002): 100 m² alınmalıdır, son alış günü bu gün. İş: Bünövrə, 01.03.2027',
            'Beton (UM-001): 60 m³ alınmalıdır, son alış günü bu gün. İş: Bünövrə (B01-002), 01.03.2027', 'Beton (UM-001): 40 m³ alınmalıdır, son alış günü bu gün. İş: Bünövrə (B02-002), 01.03.2027',
        ], Warnings::of($this->project)->purchases()->map(fn (Warning $warning) => str_replace("\u{00A0}", ' ', "{$warning->title}: {$warning->risk}"))->all());
        $this->switchTo('foreman')->get(route('requests.create', [$this->project->id, 'qrafik' => ScheduleMaterial::where('task_id', $base['B02']->id)->max('id'), 'movqe' => $concrete->ref()]))->assertOk()->assertSee('İş qrafiki: Bünövrə (B02-002), 01.03.2027');
        // The buyer sees the work of the building that has asked.
        $asked = $this->ask($concrete, '100', ['needed_on' => '2027-03-01', 'for_site_id' => $base['B02']->line()->sole()->site_id]);
        $this->assertSays(['Bünövrə (B02-002), işin başlaması: 01.03.2027'], $this->page('purchases', [], 'buyer'));
        $this->decide($asked, '0')->assertSessionHasNoErrors();
        $this->assertSays(['Bünövrə (B02-002), son alış günü: 25.02.2027'], $this->page('purchases', [], 'buyer'));

        $this->travelTo('2027-03-08 09:00');
        $told = implode("\n", $this->told('foreman'));
        $this->assertSays(['Divar (B01-003): bu gün başlamalıdır. Hazır deyil: “Bünövrə” bitməyib; “Bünövrə (B02-002)” bitməyib', 'Divar (B02-003): bu gün başlamalıdır. Hazır deyil: “Bünövrə” bitməyib'], $told);
    }

    /** The same work stands in every building, and one waits for the other. */
    public function test_messages_about_linked_works_tell_the_buildings_apart(): void
    {
        $dig = fn (string $site, string $from, string $to): ScheduleTask => $this->planned($this->work('1', '10', $site, ['name' => 'Torpaq işləri']), '10', $from, $to);
        [$first, $second, $third] = [$dig('B01', '2027-03-01', '2027-03-05'), $dig('B02', '2027-03-08', '2027-03-12'), $dig('B03', '2027-03-15', '2027-03-19')];
        $this->after($second, $first)->assertSessionHas('success', 'Yazıldı: bu iş “Torpaq işləri (B01-001)” bitəndən sonra başlayır.');
        $this->after($third, $second)->assertSessionHas('success', 'Yazıldı: bu iş “Torpaq işləri (B02-001)” bitəndən sonra başlayır.');
        $this->assertStringContainsString('Torpaq işləri (B01-001)', $this->page('schedule.show', $second->id));
        $this->after($first, $third)->assertSessionHasErrors(['project' => '“Torpaq işləri (B03-001)” özü bu işdən asılıdır. Əks asılılıq yazmaq olmaz.']);
        $this->change($second, ['starts_on' => '2027-03-03'])->assertSessionHasErrors(['starts_on' => 'Əvvəlki iş 05.03.2027 tarixində bitir: “Torpaq işləri (B01-001)”. Bu iş 06.03.2027 və ya daha sonra başlaya bilər.']);
        $this->change($first, ['ends_on' => '2027-03-13'])->assertSessionHas('success', 'Saxlanıldı. Tarixi dəyişən işlər: “Torpaq işləri (B02-001)”, “Torpaq işləri (B03-001)”.');
        $this->delete(route('schedule.unlink', [$second->id, $first->id]))->assertSessionHasNoErrors();
        $this->assertSame([
            'Qrafikdə asılılıq silindi: “Torpaq işləri” artıq “Torpaq işləri (B01-001)” işini gözləmir', 'Qrafikdə asılılıq yazıldı: “Torpaq işləri” yalnız “Torpaq işləri (B02-001)” bitəndən sonra başlayır',
            'Qrafikdə asılılıq yazıldı: “Torpaq işləri” yalnız “Torpaq işləri (B01-001)” bitəndən sonra başlayır',
        ], LogEntry::where('text', 'like', '%asılılıq%')->latest('id')->pluck('text')->all());
    }

    /** What is about one building is not looked for among all of them. */
    public function test_the_calendar_and_the_materials_of_one_building(): void
    {
        [$one, $two] = [$this->line('14', '500'), $this->line('15', '420', 'B02')];
        $this->planned($one, '500', '2027-03-01', '2027-03-06', ['delivery_days' => '5']);
        $this->approveSchedule()->assertSessionHasNoErrors();
        // Where only one building has a plan there is nothing to choose, and its code would only be repeated.
        $choice = fn (string $view) => str_contains($this->switchTo('manager')->get(route('schedule', [$this->project->id, 'gorunus' => $view]))->assertOk()->getContent(), 'name="bina"');
        $this->assertSame([false, false], [$choice('teqvim'), $choice('materiallar')]);
        $this->assertSays(['01 .03, bazar ertəsi Dam örtüyü 02'], $this->schedule('teqvim'));

        $this->inForce($two, '420', '2027-04-05', '2027-04-10', ['delivery_days' => '5']);
        $this->putMaterial(ScheduleTask::where('estimate_line_id', $two->id)->sole(), $this->line('1', '9', 'UM', ['kind' => 'material', 'name' => 'Vida']), ['quantity' => '9'])->assertSessionHasNoErrors();
        $this->assertSame([true, true], [$choice('teqvim'), $choice('materiallar')]);
        $this->assertSays(['B01-014', 'B02-015', 'UM-001 Vida'], $this->schedule('materiallar'));
        $page = $this->schedule('materiallar', more: ['bina' => 'B02']);
        $this->assertSays(['B02-015', 'UM-001 Vida'], $page);
        $this->assertStringNotContainsString('B01-014', $page);

        // The calendar opens where this building has something, and stays with it from month to month and from day to day.
        $this->assertSays(['Mart 2027'], $this->schedule('teqvim'));
        $page = $this->switchTo('manager')->get(route('schedule', [$this->project->id, 'gorunus' => 'teqvim', 'bina' => 'B02']))->assertOk();
        $this->assertSays(['Aprel 2027', '05 .04, bazar ertəsi Dam örtüyü 06', '05.04.2027, 1 iş'], $this->said($page));
        $page->assertSee('ay=2027-03&amp;bina=B02', false)->assertSee('ay=2027-05&amp;bina=B02', false)->assertSee('<input type="hidden" name="bina" value="B02">', false);
        // The choice of a building carries a month along only if somebody has gone to that month.
        $months = fn (array $more) => substr_count($this->get(route('schedule', [$this->project->id, 'gorunus' => 'teqvim', ...$more]))->assertOk()->getContent(), '<input type="hidden" name="ay"');
        $this->assertSame([1, 2], [$months([]), $months(['ay' => '2027-03'])]);
        $this->assertSays(['Bu ay plan üzrə iş yoxdur.'], $this->schedule('teqvim', more: ['bina' => 'B02', 'ay' => '2027-03']));
        $day = $this->schedule('teqvim', more: ['bina' => 'B01', 'ay' => '2027-03', 'gun' => '2027-03-01']);
        $this->assertStringContainsString('01.03.2027 B01-014 Dam örtüyü Bu günün planı', $day);
        // One that has nothing in the plan is no choice.
        $this->assertSays(['B01-014', 'B02-015'], $this->schedule('materiallar', more: ['bina' => 'B77']));
    }

    /** Others see how the works go: the director on the panel, whoever gives out tasks in the control, and everyone on the page of the project. */
    public function test_late_works_are_seen_where_people_look_first(): void
    {
        $this->assertStringContainsString('İş qrafiki İşlərin qrafiki Hansı iş nə vaxt başlayır', $this->page('projects.show', $this->project->id, 'finance'));
        $task = $this->inForce($this->work('5', '100'), '100', '2027-03-01', '2027-03-06');
        $this->travelTo('2027-03-03 08:00');
        $this->assertSays(['Plan üzrə son gün: 06.03.2027, gözlənilən: 09.03.2027', '1 iş geri qalır'], $this->page('projects.show', $this->project->id, 'foreman'));
        $this->assertSays(['Plandan geri qalan işlər', 'L-001 Məktəb'], $this->page('control', [], 'manager'));
        $this->assertStringContainsString('İş: Dam örtüyü (B01-005), Foreman', $this->said($this->switchTo('director')->get(route('panel.show', [$this->project->id, 'gecikme']))->assertOk()));
        $this->assertSays(['Dam örtüyü 01.03.2027 – 06.03.2027'], $this->schedule(more: ['natamam' => 1]));
        // The page of the works with its button is still open while the report is approved.
        $this->approve($this->reported([[$task->line, '40']], daysAgo: 1));
        $this->assertStringNotContainsString('Plandan geri qalan işlər', $this->page('control', [], 'manager'));
        $this->assertSays(['Plandan geri qalan iş yoxdur.'], $page = $this->schedule(more: ['natamam' => 1]));
        $this->assertStringNotContainsString('Uyğun iş tapılmadı', $page);
        $this->post(route('schedule.prepare', $this->project->id))->assertRedirect(route('schedule', $this->project->id))->assertSessionHas('warning', 'Plandan geri qalan iş yoxdur: yeni tarix lazım deyil.');
        $this->assertStringContainsString('Uyğun iş tapılmadı.', $this->schedule(more: ['natamam' => 1, 'q' => 'boya']));
    }

    /** The code of a building is a word and not a number. */
    public function test_the_calendar_of_building_1_10_does_not_show_building_1_1(): void
    {
        $this->inForce($this->work('1', '10', '1.1', ['name' => 'Birinci bina işi']), '10', '2027-03-01', '2027-03-05');
        $this->inForce($this->work('1', '10', '1.10', ['name' => 'Onuncu bina işi']), '10', '2027-03-01', '2027-03-05');
        $page = $this->schedule('teqvim', more: ['bina' => '1.10', 'ay' => '2027-03']);
        $this->assertStringContainsString('Onuncu bina işi', $page);
        $this->assertStringNotContainsString('Birinci bina işi', $page);
    }

    public function test_the_works_offered_for_building_1_10_are_not_those_of_building_1_1(): void
    {
        $this->work('1', '10', '1.1', ['name' => 'Birinci bina işi']);
        $this->work('1', '10', '1.10', ['name' => 'Onuncu bina işi']);
        $this->switchTo('manager')->get(route('schedule.create', [$this->project->id, 'bina' => '1.10']))->assertOk()->assertSee('Onuncu bina işi')->assertDontSee('Birinci bina işi');
    }

    /** The manager does not find it in the list and describes it. Under two codes it would be bought twice. */
    public function test_a_material_that_stands_in_the_estimate_is_not_described_as_a_new_one(): void
    {
        $board = $this->line('6', '400', more: ['kind' => 'material', 'name' => 'Alçipan']);
        $task = $this->inForce($this->work('5', '200'), '200', '2027-03-15', '2027-03-20');
        $page = route('schedule.material', [$task->id, 'elave' => 1, 'esas' => 'yox']);
        $version = $this->switchTo('manager')->versionOf($page);
        $this->from($page)->post(route('schedule.material', $task->id), [
            'esas' => 'yox', 'name' => 'alçipan', 'unit' => 'm²', 'site_id' => $board->site_id, 'extra_reason' => 'Lazımdır', 'quantity' => '400', 'version' => $version,
        ])->assertSessionHasErrors('name');
        $this->assertSame([0, 0], [ExtraMaterial::count(), ScheduleMaterial::count()]);
    }
}
