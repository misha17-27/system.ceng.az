<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\AsksAssistant;
use Tests\ChecksSchedule;
use Tests\TestCase;

/** Step 13: what the assistant says about the schedule. The days, the volumes and the rights are those of its pages. */
class AssistantScheduleTest extends TestCase
{
    use AsksAssistant, ChecksSchedule, RefreshDatabase {
        AsksAssistant::told insteadof ChecksSchedule;
        ChecksSchedule::setUp as prepareSchedule;
    }

    private EstimateLine $plaster;

    protected function setUp(): void
    {
        $this->prepareSchedule();
        $this->allow('manager', 'foreman', 'buyer', 'finance');
        $this->plaster = $this->work('1', '300', more: ['name' => 'Suvaq']);
    }

    public function test_it_says_how_the_works_go_and_what_comes_next(): void
    {
        $this->assertSame("L-001 Məktəb: hələ iş qrafiki yoxdur.\n\nSəhifə: ".route('schedule', $this->project->id), $this->asks('foreman', 'schedule'));
        $this->assertStringNotContainsString('İş qrafiki', $this->asks('foreman', 'project'));

        // Ten days of 30 m² each. Until the manager approves it, it is only a wish.
        $plaster = $this->planned($this->plaster, '300', '2027-03-01', '2027-03-11');
        $this->assertSame("İş qrafiki, L-001 Məktəb: hələ təsdiqlənməyib\n1 işin yeni həcmi və ya tarixi təsdiq gözləyir.\n\nHələ təsdiqlənməmiş işlər:\n- Suvaq (B01-001): təsdiq gözləyir, 01.03.2027 – 11.03.2027, 300 m², məsul Foreman\n\nSəhifə: ".route('schedule', $this->project->id), $this->asks('foreman', 'schedule'));
        $this->approveSchedule()->assertSessionHasNoErrors();
        $paint = $this->inForce($this->work('2', '100', more: ['name' => 'Rəngləmə']), '100', '2027-03-12', '2027-03-16', ['executor' => 'Boya MMC']);
        $this->after($paint, $plaster)->assertSessionHasNoErrors();
        $answer = $this->asks('foreman', 'schedule');
        $this->assertSays([
            "İş qrafiki, L-001 Məktəb: plan üzrə son gün 16.03.2027, bitmiş iş 0 / 2\n\nPlandan geri qalan iş yoxdur.\n\nNövbəti işlər:\n",
            '- Suvaq (B01-001): başlanmayıb, 01.03.2027 – 11.03.2027, 300 m², məsul Foreman, 01.03.2027 tarixində başlamalıdır',
            "- Rəngləmə (B01-002): başlanmayıb, 12.03.2027 – 16.03.2027, 100 m², məsul Foreman, icraçı Boya MMC\n",
        ], $answer);

        // Of 240 m² that should be done by now 180 are. Two days are lost, and the painting waits for the plaster.
        $this->travelTo('2027-03-09 18:00');
        $this->approve($this->reported([[$this->plaster, '180']], daysAgo: 1));
        $this->travelTo('2027-03-10 09:00');
        $answer = $this->asks('foreman', 'schedule');
        $this->assertSays([
            'plan üzrə son gün 16.03.2027, gözlənilən son gün 18.03.2027, 2 iş günü gec, bitmiş iş 0 / 2, 1 iş plandan geri qalır',
            "Plandan geri qalan işlər:\n- Suvaq (B01-001): geri qalır, 01.03.2027 – 11.03.2027, 300 m², görülüb 180 m² (60%), məsul Foreman, 60 m² geri qalır, planın 75%-i görülüb. Gözlənilən bitmə: 13.03.2027. Bu işi gözləyir: 1 iş\n",
            "Növbəti işlər:\n- Rəngləmə (B01-002): başlanmayıb, 12.03.2027 – 16.03.2027, 100 m², məsul Foreman, icraçı Boya MMC, gözlənilən bitmə 18.03.2027, 12.03.2027 tarixində başlamalıdır. Hazır deyil: “Suvaq” bitməyib\n",
        ], $answer);
        // The same figures as on the pages.
        $this->assertSays(['16.03.2027', '18.03.2027 2 iş günü gec', '60 m² geri qalır, planın 75%-i görülüb'], $this->schedule(who: 'foreman'));
        $this->assertStringContainsString("İş qrafiki: plan üzrə son gün 16.03.2027, gözlənilən son gün 18.03.2027, 2 iş günü gec, bitmiş iş 0 / 2, 1 iş plandan geri qalır\n", $this->asks('foreman', 'project'));
        $this->assertStringContainsString("Plandan geri qalan işlər:\n- L-001 Məktəb: plan üzrə son gün 16.03.2027, gözlənilən son gün 18.03.2027, 2 iş günü gec, bitmiş iş 0 / 2, 1 iş plandan geri qalır, məsul Foreman\n", $this->asks('manager', 'control'));

        // Only what is late, or only what the words fit.
        $late = $this->asks('foreman', 'schedule', ['late' => true]);
        $this->assertStringContainsString('Suvaq', $late);
        $this->assertStringNotContainsString('Rəngləmə', $late);
        foreach (['boya', 'B01-002', 'rəng'] as $said) {
            $answer = $this->asks('foreman', 'schedule', ['text' => $said]);
            $this->assertStringContainsString("İşlər:\n- Rəngləmə (B01-002)", $answer);
            $this->assertStringNotContainsString('- Suvaq', $answer);
        }
        $this->assertStringContainsString("Plandan geri qalan iş yoxdur.\n", $this->asks('foreman', 'schedule', ['text' => 'rəng', 'late' => true]));
        $this->assertSame('“dam” L-001 Məktəb qrafikində tapılmadı. Daha qısa söz və ya işin kodunu yazın.', $this->unclear('foreman', 'schedule', ['text' => 'dam']));

        // New days are nobody's plan before they are approved.
        $this->change($paint, ['quantity' => '80', 'starts_on' => '2027-03-15', 'ends_on' => '2027-03-18'])->assertSessionHasNoErrors();
        $answer = $this->asks('foreman', 'schedule', ['text' => 'rəng']);
        $this->assertStringContainsString('1 işin yeni həcmi və ya tarixi təsdiq gözləyir.', $answer);
        $this->assertStringContainsString('12.03.2027 – 16.03.2027, 100 m²', $answer);
        $this->assertStringNotContainsString('15.03.2027', $answer);

        // Once the building is handed over, nothing is late.
        $this->project->update(['status' => 'handed']);
        $answer = $this->asks('foreman', 'schedule');
        $this->assertStringNotContainsString('gec', $answer);
        $this->assertSays(['Plandan geri qalan iş yoxdur.', "Tamamlanmayan işlər:\n- Suvaq (B01-001): tamamlanmayıb, 01.03.2027 – 11.03.2027, 300 m², görülüb 180 m² (60%), məsul Foreman\n- Rəngləmə (B01-002): tamamlanmayıb, 12.03.2027 – 16.03.2027, 100 m², məsul Foreman\n"], $answer);
        $this->project->update(['status' => 'closed']);
        $this->assertStringNotContainsString('İş qrafiki:', $this->asks('foreman', 'project'));
        $this->assertStringNotContainsString('Plandan geri qalan işlər', $this->asks('manager', 'control'));
    }

    public function test_it_says_what_has_to_be_bought_and_by_which_day(): void
    {
        $plaster = $this->inForce($this->plaster, '300', '2027-03-15', '2027-03-25');
        $cement = $this->line('103', '60', more: ['name' => 'Sement', 'spec' => 'M400', 'kind' => 'material', 'unit' => 'kisə']);
        $this->putMaterial($plaster, $cement, ['quantity' => '60', 'days_before' => '1', 'delivery_days' => '3', 'acceptance_days' => '1', 'approval_days' => '0', 'reserve_days' => '1'])->assertSessionHasNoErrors();
        $line = '- Sement (B01-103): 60 kisə alınmalıdır, son alış günü 08.03.2027, iş: Suvaq, 13.03.2027 tarixinə sahədə olmalıdır';
        $this->assertStringContainsString("Alınmalı və ya gecikən materiallar:\n{$line}\n", $this->asks('buyer', 'schedule'));
        // By the name of the material, and by that of the work.
        foreach (['sement', 'M400', 'suvaq'] as $said) {
            $this->assertStringContainsString("Materiallar:\n{$line}\n", $this->asks('buyer', 'schedule', ['text' => $said]));
        }
        $this->assertStringNotContainsString('Sement', $this->asks('buyer', 'schedule', ['late' => true]));
        $request = $this->ask($cement, '60');
        $this->assertStringContainsString('60 kisə alınmalıdır, son alış günü 08.03.2027, sifariş yazılıb, hələ təchizatçıya verilməyib, iş: Suvaq', $this->asks('buyer', 'schedule', ['text' => 'sement']));
        $this->switchTo('foreman')->post(route('requests.cancel', $request->request_id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();

        // 20 bags are in the store and 30 will come after the work has begun. Nobody has bought the last 10, and their day has passed.
        $this->bring($cement, '20');
        $order = $this->ordered($cement, '30', '8');
        $order->forceFill(['expected_on' => '2027-03-05'])->save();
        $this->assertStringContainsString('10 kisə alınmalıdır, son alış günü 08.03.2027, 30 kisə yoldadır, 20 kisə yerindədir, iş: Suvaq', $this->asks('buyer', 'schedule', ['text' => 'sement']));
        $this->travelTo('2027-03-10 09:00');
        $this->assertStringContainsString('30 kisə gecikir, 20 kisə yerindədir', $this->asks('buyer', 'schedule', ['late' => true]));
        $order->forceFill(['expected_on' => '2027-03-20'])->save();
        $answer = $this->asks('buyer', 'schedule', ['late' => true]);
        $this->assertStringContainsString('- Sement (B01-103): 10 kisə alınmalıdır, son alış günü 08.03.2027 keçib, 30 kisə gec gələcək, 20 kisə yerindədir, iş: Suvaq, 13.03.2027 tarixinə sahədə olmalıdır', $answer);
        $this->assertSays(['08.03.2027', 'Alış vaxtı keçib', '13.03.2027 tarixinə'], $this->schedule('materiallar', 'buyer'));

        // Nobody has said how long the delivery of the tape takes, so its last day is not certain.
        $this->putMaterial($plaster, $this->line('104', '10', more: ['name' => 'Lent', 'kind' => 'material', 'unit' => 'm']), ['quantity' => '10'])->assertSessionHasNoErrors();
        $this->assertStringContainsString("\n- Lent (B01-104): 10 m alınmalıdır, son alış günü 15.03.2027, çatdırılma müddəti yazılmayıb, iş: Suvaq, 15.03.2027 tarixinə sahədə olmalıdır\n", $this->asks('buyer', 'schedule'));
    }

    public function test_only_those_who_see_the_schedule_hear_of_it(): void
    {
        $this->inForce($this->plaster, '300', '2027-03-01', '2027-03-11');
        $this->travelTo('2027-03-15 09:00');
        foreach (['foreman', 'buyer', 'finance'] as $who) {
            $this->assertContains('schedule', $this->mayAsk($who));
            $this->assertStringContainsString('1 iş plandan geri qalır', $this->asks($who, 'schedule'));
        }
        // A project of others has no schedule for them either.
        $other = $this->makeProject('Anbar binası');
        $late = $this->work('1', '10', project: $other)->estimate->project_id;
        $this->assertSame($other->id, $late);
        $this->assertStringContainsString("“{$other->code}” adlı layihə tapılmadı", $this->unclear('foreman', 'schedule', ['project' => $other->code]));
    }

    /** The pages say which of the equal works it is, and so has the assistant to. */
    public function test_the_assistant_says_for_which_of_the_equal_works_a_material_is(): void
    {
        $concrete = $this->line('1', '1000', 'UM', ['kind' => 'material', 'name' => 'Beton', 'unit' => 'm³']);
        foreach (['B01' => ['2027-03-15', '2027-03-20'], 'B02' => ['2027-03-08', '2027-03-13']] as $site => $days) {
            $this->putMaterial($this->inForce($this->work('2', '100', $site, ['name' => 'Bünövrə']), '100', ...$days), $concrete, ['quantity' => '40', 'delivery_days' => '3'])->assertSessionHasNoErrors();
        }
        $answer = $this->asks('foreman', 'schedule');
        $this->assertStringContainsString('iş: Bünövrə (B01-002)', $answer);
        $this->assertStringContainsString('iş: Bünövrə (B02-002)', $answer);
    }
}
