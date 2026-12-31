<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\Change;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequest;
use App\Models\PurchaseOrder;
use App\Support\Change\Aftermath;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** Step 21: "Yoxlayın", what still stands as it was before a request came into force, and where a person goes on with it. */
class ChangeAftermathTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    /** Whoever may open a request. */
    private const READERS = ['director', 'manager', 'estimator', 'foreman', 'finance'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-22 09:00');
        $this->buildProject();
    }

    /** @return array<string, string> "kind | what | what is wrong with it" by the page where it leads */
    private function named(Change $change, string $who = 'manager'): array
    {
        $page = $this->switchTo($who)->get(route('changes.show', $change->id))->assertOk()->getContent();
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8">'.$page);
        [$found, $kind] = [[], null];
        $plain = fn (DOMElement $one) => trim(preg_replace('/[\s\x{00A0}]+/u', ' ', $one->textContent));
        foreach ((new DOMXPath($document))->query('//section[@id="yoxlayin"]//h3 | //section[@id="yoxlayin"]//a[@class="row"]') as $one) {
            if ($one->nodeName === 'h3') {
                $kind = preg_replace('/: \d+$/', '', $plain($one));
            } else {
                [$what, $why] = [$one->getElementsByTagName('strong')->item(0), $one->getElementsByTagName('span')->item(0)];
                $found[str_replace(url('/'), '', $one->getAttribute('href'))] = "{$kind} | {$plain($what)} | {$plain($why)}";
            }
        }

        return $found;
    }

    private function path(string $route, mixed $parameters): string
    {
        return route($route, $parameters, false);
    }

    private function material(string $seq, string $quantity, string $name = 'Kafel', string $site = 'B01', array $more = []): EstimateLine
    {
        return $this->line($seq, $quantity, $site, ['name' => $name, ...$more]);
    }

    // ---- the customer's agreement about the material

    /** The example of the task: the customer has agreed to 100 m², and the change makes them 140. */
    public function test_the_customer_has_agreed_to_less_than_is_needed_now(): void
    {
        $this->signed();
        $line = $this->material('2', '100');
        $this->demandApproval();
        $approval = $this->agreed($line, '100');
        $change = $this->changeInForce($line, '40');
        $said = 'Sifarişçinin təsdiqi | B01-002 Kafel | Sifarişçi cəmi 100 m² təsdiq edib, indi 140 m² lazımdır. ';
        $old = $this->path('approvals.show', $approval->id);
        // Finance does not work with these questions.
        foreach (self::READERS as $who) {
            $this->assertSame($who === 'finance' ? [] : [$old => "{$said}Yeni versiya lazımdır."], $this->named($change, $who), $who);
        }
        // The next version offers 140. Nobody sees a draft but those who prepare it.
        $this->switchTo('manager')->post(route('approvals.renew', $approval->id))->assertSessionHasNoErrors();
        $next = Approval::latest('id')->first();
        $this->assertSame('140.0000', $next->items()->sole()->quantity);
        $new = $this->path('approvals.show', $next->id);
        $this->assertSame([[$new => "{$said}Yeni versiya: sorğu hazırlanır."], [$old => "{$said}Yeni versiya: sorğu hazırlanır."]], [$this->named($change), $this->named($change, 'foreman')]);
        $this->sendToCustomer($next);
        $this->assertSame([$new => "{$said}Yeni versiya: cavab gözlənilir."], $this->named($change, 'foreman'));
        $this->customerSays($next, 'refused', ['comment' => 'Bahadır'])->assertSessionHasNoErrors();
        $this->assertSame([$new => "{$said}Yeni versiya: rədd edilib."], $this->named($change));
        $last = $this->askAgain($next->refresh());
        $this->sendToCustomer($last);
        $this->customerSays($last)->assertSessionHasNoErrors();
        $this->assertSame([], $this->named($change));
    }

    /** One answer was given for the tiles of two buildings together: what one of them has more the other one has less. */
    public function test_one_agreement_for_several_places_is_counted_together(): void
    {
        $this->signed();
        [$here, $there] = [$this->material('2', '100'), $this->material('2', '60', site: 'B02')];
        $approval = $this->agreed($here, '100', ['lines' => [$there->ref() => ['on' => '1', 'quantity' => '60']]]);
        $this->changeInForce($there, '-20');
        $change = $this->changeInForce($here, '20');
        $this->assertSame([], $this->named($change));
        $more = $this->changeInForce($here->refresh(), '15');
        $this->assertSame([$this->path('approvals.show', $approval->id) => 'Sifarişçinin təsdiqi | B01-002 Kafel | Sifarişçi cəmi 160 m² təsdiq edib, indi 175 m² lazımdır. Yeni versiya lazımdır.'], $this->named($more));
        // All of it is here already, and nobody has to be asked any more.
        $this->bring($here, '135', source: 'customer');
        $this->assertSame([], $this->named($more));
    }

    public function test_the_customer_has_not_been_asked_about_a_new_line(): void
    {
        $this->signed();
        $this->demandApproval();
        $change = $this->changeAsked();
        $this->changeNew($change, 'Şüşə dam örtüyü', '180', '240', ['unit' => 'm²']);
        $this->changeNew($change, 'Damın sökülməsi', '1', '500', ['unit' => 'dəst', 'kind' => 'work']);
        $this->changeApproved($change);
        $glass = EstimateLine::with(['site', 'estimate'])->where('name', 'Şüşə dam örtüyü')->sole();
        $said = "Sifarişçinin təsdiqi | {$glass->code()} Şüşə dam örtüyü | Yeni mövqedir, sifarişçi onu hələ təsdiq etməyib. ";
        // Work is not bought. And there is nothing to open yet for those who only read the questions.
        $unasked = [$this->path('approvals.create', [$this->project->id, 'movqe' => $glass->ref()]) => "{$said}Sorğu göndərilməyib."];
        $this->assertSame($unasked, $this->named($change));
        $this->assertSame([], $this->named($change, 'estimator'));
        $this->represent('customer');
        $question = $this->sendToCustomer($this->askCustomer($glass, '100'));
        $page = $this->path('approvals.show', $question->id);
        // It was written for less than there is in the estimate.
        $this->assertSame([$page => "Sifarişçinin təsdiqi | {$glass->code()} Şüşə dam örtüyü | Sorğuda cəmi 100 m² yazılıb, indi 180 m² lazımdır. Cavab gözlənilir."], $this->named($change, 'estimator'));
        $this->switchTo('manager')->post(route('approvals.cancel', $question->id), ['reason' => 'Miqdar səhvdir'])->assertSessionHasNoErrors();
        $this->assertSame($unasked, $this->named($change));
        // Nobody asks the customer about anything: then there is nothing to check.
        $this->project = $this->makeProject('Sakit layihə');
        $this->project->members()->attach(array_column($this->people, 'id'));
        $this->signed();
        $this->changeNew($free = $this->changeAsked(), 'Qapı', '2', '150', ['unit' => 'ədəd']);
        $this->assertSame([], $this->named($this->changeApproved($free)));
    }

    /** The customer is still being asked about something that the estimate does not have any more. */
    public function test_a_question_about_a_line_that_is_gone_is_still_open(): void
    {
        $this->signed();
        $line = $this->material('2', '100');
        $this->represent('customer');
        $question = $this->sendToCustomer($this->askCustomer($line, '100'));
        $change = $this->changeInForce($line, isOut: true);
        $this->assertSame([$this->path('approvals.show', $question->id) => 'Sifarişçinin təsdiqi | B01-002 Kafel | Mövqe smetadan çıxıb, təsdiq sorğusu isə hələ açıqdır. Cavab gözlənilir.'], $this->named($change));
        $this->customerSays($question)->assertSessionHasNoErrors();
        $this->assertSame([], $this->named($change));
    }

    // ---- the schedule

    /** 500 m² at 25,00, 300 are done and the rest goes on at 27,00: the work keeps 300, and the new line of 200 has none. */
    public function test_what_goes_on_at_another_price_has_no_work_in_the_schedule(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $line = $this->material('1', '500', 'Suvaq', more: ['sale_price' => '25']);
        $this->inForce($line, '500', '2027-02-22', '2027-03-20');
        $this->travelTo('2027-03-08 09:00');
        $this->approve($this->reported([[$line, '300']]))->assertSessionHasNoErrors();
        $change = $this->changeInForce($line, price: '27');
        $part = EstimateLine::where('name', 'Suvaq')->where('id', '!=', $line->id)->sole();
        $this->assertSame(['200.0000', '300.0000'], [$part->quantity, $line->refresh()->quantity]);
        $said = [$this->path('schedule.create', [$this->project->id, 'movqe' => $part->ref()]) => "İş qrafiki | {$part->code()} Suvaq | Qrafikdə yoxdur: 200 m². Bu həcm B01-001 mövqeyinin işindən çıxıb."];
        // Only the manager and the director write the schedule.
        foreach (self::READERS as $who) {
            $this->assertSame(in_array($who, ['director', 'manager'], true) ? $said : [], $this->named($change, $who), $who);
        }
        // A part of it is planned now, and then the rest.
        $task = $this->planned($part, '150', '2027-03-09', '2027-03-20');
        $this->assertSame([$this->path('schedule.show', $task->id) => "İş qrafiki | {$part->code()} Suvaq | Qrafikdə 150 m² iş var, smetada isə 200 m²."], $this->named($change, 'foreman'));
        $this->planned($part, '50', '2027-03-22', '2027-03-25');
        $this->assertSame([], $this->named($change));
    }

    public function test_a_new_line_is_not_in_the_schedule(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $new = function (string $name): array {
            $change = $this->changeAsked();
            $this->changeNew($change, $name, '30', '150');
            $this->changeApproved($change);

            return [$change, EstimateLine::where('name', $name)->sole()];
        };
        [$change, $line] = $new('Qapı');
        // Nobody has written a schedule for this project.
        $this->assertSame([], $this->named($change));
        $this->planned($this->material('5', '10', 'Boya'), '10', '2027-03-01', '2027-03-04');
        $this->assertSame([$this->path('schedule.create', [$this->project->id, 'movqe' => $line->ref()]) => "İş qrafiki | {$line->code()} Qapı | Qrafikdə yoxdur: 30 m²."], $this->named($change));
        // What is done already needs no days.
        $this->approve($this->reported([[$line, '30']]))->assertSessionHasNoErrors();
        $this->assertSame([], $this->named($change));
    }

    /** The manager may leave a work as it is although its line grows. Then somebody has to plan the rest. */
    public function test_a_work_that_has_less_than_its_line_now(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        [$line, $paint] = [$this->material('1', '100'), $this->material('2', '60', 'Boya')];
        [$task] = [$this->inForce($line, '100', '2027-03-01', '2027-03-11'), $this->inForce($paint, '40', '2027-03-01', '2027-03-11')];
        $change = $this->changeRow($this->changeRow($this->changeAsked(), $line, '40'), $paint, '-10');
        $this->changeDays($change, 0, [$task->id => ['100', '2027-03-01', '2027-03-11']]);
        $this->changeApproved($change);
        // That the paint was not planned as a whole has nothing to do with the request.
        $this->assertSame([$this->path('schedule.show', $task->id) => 'İş qrafiki | B01-001 Kafel | Qrafikdə 100 m² iş var, smetada isə 140 m².'], $this->named($change));
    }

    /** As long as nobody has approved the schedule, a request leaves it alone. */
    public function test_a_schedule_that_nobody_has_approved_keeps_the_former_volumes(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        [$line, $paint] = [$this->material('1', '100'), $this->material('2', '60', 'Boya')];
        [$less] = [$this->planned($line, '100', '2027-03-01', '2027-03-11'), $this->planned($paint, '60', '2027-03-12', '2027-03-15')];
        $change = $this->changeRow($this->changeRow($this->changeAsked(), $line, '-40'), $paint, isOut: true);
        $this->changeApproved($change);
        // The work of what has left the estimate has gone with it.
        $this->assertSame([$this->path('schedule.show', $less->id) => 'İş qrafiki | B01-001 Kafel | Qrafikdə 100 m² iş var, smetada isə 60 m².'], $this->named($change));
    }

    // ---- material that nobody needs any more

    /** The example of the task: 500 m² at 12,00 and 5,00, 150 are used, 150 lie here and 100 are on their way. With 200 in the estimate 200 are too much, and they have cost 2 400,00. */
    public function test_what_is_left_over_and_who_still_brings_it(): void
    {
        $this->signed();
        $line = $this->material('2', '500', more: ['sale_price' => '25', 'purchase_price' => '12', 'labor_price' => '5']);
        $this->bring($line, '300');
        $this->move($line, 'ver', '150')->assertSessionHasNoErrors();
        $this->useOnSite($line, '150');
        $order = $this->ordered($line, '100');
        $change = $this->changeInForce($line, '-300');
        [$stock, $brings] = [$this->path('stock.item', [$this->project->id, $line->ref()]), $this->path('orders.show', $order->id)];
        $left = 'Artıq qalan material | B01-002 Kafel | 200 m² artıqdır';
        $said = "Təchizatçıya sifarişlər | Təchizatçıya sifariş № {$order->number} | Kafel (B01-002): 100 m² artıqdır, indi cəmi 200 m² lazımdır";
        // The foreman does not see the orders, and only the director knows the prices.
        foreach (['director' => [$stock => "{$left}, alış qiyməti ilə 2 400,00 AZN", $brings => $said], 'manager' => [$stock => $left, $brings => $said], 'finance' => [$stock => $left, $brings => $said], 'estimator' => [$stock => $left], 'foreman' => [$stock => $left]] as $who => $expected) {
            $this->assertSame($expected, $this->named($change, $who), $who);
        }
        $this->switchTo('buyer')->post(route('orders.cancel', $order->id), ['reason' => 'Lazım deyil'])->assertSessionHasNoErrors();
        // The request that it was ordered for is still open, and somebody may order it once more.
        $request = MaterialRequest::latest('id')->first();
        $this->assertSame([
            $stock => 'Artıq qalan material | B01-002 Kafel | 100 m² artıqdır',
            $this->path('requests.show', $request->id) => "Material sifarişləri | Material sifarişi № {$request->number} | Kafel (B01-002): 100 m² artıqdır, indi cəmi 200 m² lazımdır",
        ], $this->named($change));
    }

    /** Of the 100 m² here the customer has brought 40, and the company has bought 60 at 12,00. Nobody knows whose of them will be left over, but it cannot be more of the company's own than it has bought. */
    public function test_the_goods_of_the_customer_have_cost_the_company_nothing(): void
    {
        $this->signed();
        $prices = ['sale_price' => '25', 'purchase_price' => '12', 'labor_price' => '5'];
        [$mixed, $brought] = [$this->material('2', '100', more: $prices), $this->material('3', '100', 'Mərmər', more: $prices)];
        $this->bring($mixed, '60');
        $this->bring($mixed, '40', source: 'customer');
        $this->bring($brought, '100', source: 'customer');
        $change = $this->changeRow($this->changeRow($this->changeAsked(), $mixed, '-70'), $brought, '-20');
        $page = fn (string $who) => $this->said($this->switchTo($who)->get(route('changes.show', $change->id))->assertOk());
        foreach (['Şirkətin payı ən çoxu 60 m². Alış qiyməti ilə 720,00 AZN', 'Hamısını sifarişçi gətirib'] as $text) {
            $this->assertStringContainsString($text, $page('director'));
        }
        foreach (['840,00', '240,00'] as $wrong) {
            $this->assertStringNotContainsString("Alış qiyməti ilə {$wrong}", $page('director'));
        }
        $this->assertStringNotContainsString('Alış qiyməti ilə', $page('manager'));
        $this->changesBy('estimator')->setSurplus($change, $this->people['estimator'], 'Anbarda qalacaq');
        $this->changeApproved($change);
        [$first, $second] = [$this->path('stock.item', [$this->project->id, $mixed->ref()]), $this->path('stock.item', [$this->project->id, $brought->ref()])];
        $said = fn (string $code) => "Artıq qalan material | {$code} m² artıqdır";
        $this->assertSame([$first => $said('B01-002 Kafel | 70').', şirkətin payı ən çoxu 60 m², alış qiyməti ilə 720,00 AZN', $second => $said('B01-003 Mərmər | 20').', hamısını sifarişçi gətirib'], $this->named($change, 'director'));
        $this->assertSame([$first => $said('B01-002 Kafel | 70'), $second => $said('B01-003 Mərmər | 20').', hamısını sifarişçi gətirib'], $this->named($change));
    }

    /** What was asked for last is the easiest to call off. */
    public function test_requests_for_more_than_is_needed_now(): void
    {
        $this->signed();
        [$tiles, $paint] = [$this->material('2', '100'), $this->material('3', '50', 'Boya')];
        [$first, $second] = [$this->ask($tiles, '60'), $this->ask($tiles, '40', ['excess_reason' => 'Yenə lazımdır'])];
        $third = $this->ask($paint, '50');
        $change = $this->changeRow($this->changeRow($this->changeAsked(), $tiles, '-50'), $paint, isOut: true);
        $this->changeApproved($change);
        $row = fn ($line, string $said) => [$this->path('requests.show', $line->request_id) => "Material sifarişləri | {$line->request->title()} | {$said}"];
        $this->assertSame([
            ...$row($third, 'Boya (B01-003): 50 m² artıqdır, bu material daha lazım deyil'),
            ...$row($second, 'Kafel (B01-002): 40 m² artıqdır, indi cəmi 50 m² lazımdır'),
            ...$row($first, 'Kafel (B01-002): 10 m² artıqdır, indi cəmi 50 m² lazımdır'),
        ], $this->named($change, 'foreman'));
        $this->assertSame([], $this->named($change, 'finance'));
        foreach ([$second, $third] as $line) {
            $this->switchTo('foreman')->post(route('requests.cancel', $line->request_id), ['reason' => 'Lazım deyil'])->assertSessionHasNoErrors();
        }
        $this->assertSame($row($first, 'Kafel (B01-002): 10 m² artıqdır, indi cəmi 50 m² lazımdır'), $this->named($change, 'foreman'));
    }

    /** Material outside of the estimate becomes a line of less than was asked for. Nobody needed it for anything else. */
    public function test_a_line_made_of_an_outside_material_is_smaller_than_what_was_asked_for(): void
    {
        $this->signed();
        $line = $this->material('2', '100');
        $asked = $this->ask($line, '80', ['movqe' => null, 'esas' => 'yox', 'name' => 'Membran', 'unit' => 'm²', 'site_id' => $line->site_id, 'extra_reason' => 'Sifarişçi istəyib']);
        $change = $this->changeAsked();
        $this->changeNew($change, 'Membran', '50', '30', ['extra_material_id' => ExtraMaterial::where('name', 'Membran')->sole()->id]);
        $this->changeApproved($change);
        $new = EstimateLine::where('name', 'Membran')->sole();
        $this->assertSame([$this->path('requests.show', $asked->request_id) => "Material sifarişləri | {$asked->request->title()} | Membran ({$new->code()}): 30 m² artıqdır, indi cəmi 50 m² lazımdır"], $this->named($change, 'foreman'));
    }

    // ---- the store

    /** 100 kisə lie here and 80 of them are kept for two buildings. With 60 in the estimate somebody has to say whose they are now. */
    public function test_what_is_kept_in_the_store_for_a_line_that_has_less_now(): void
    {
        $this->signed();
        [$cement] = [$this->material('1', '100', 'Sement', 'UM', ['unit' => 'kisə', 'kind' => 'material']), $this->material('9', '10', 'Hörgü'), $this->material('9', '10', 'Hörgü', 'B02')];
        $this->project = $this->project->fresh();
        $this->bring($cement, '100');
        $url = route('stock.reserve', [$this->project->id, $cement->ref()]);
        $keep = function (string $here, string $there) use ($url): void {
            [$one, $other] = [$this->project->sites()->where('code', 'B01')->sole()->id, $this->project->sites()->where('code', 'B02')->sole()->id];
            $version = $this->switchTo('storekeeper')->versionOf($url);
            $this->post($url, ['kept' => ['company' => [$one => $here, $other => $there]], 'reason' => 'Qrafik', 'version' => $version, 'form_key' => $this->key()])->assertSessionHasNoErrors();
        };
        $keep('50', '30');
        $change = $this->changeInForce($cement, '-40');
        $kept = fn (string $who) => $this->named($change, $who)[$this->path('stock.reserve', [$this->project->id, $cement->ref()])] ?? null;
        $said = 'Anbarda ayrılan material | UM-001 Sement | Anbarda 100 kisə, binalara ayrılıb 80 kisə (Bina B01 üçün 50, Bina B02 üçün 30), sərbəst 20 kisə. İndi cəmi 60 kisə lazımdır.';
        $this->assertSame([$said, $said, $said, null, null], array_map($kept, self::READERS));
        // Somebody has looked at it and has written down what is kept from now on.
        $this->travel(1)->hours();
        $keep('40', '30');
        $this->assertStringContainsString('binalara ayrılıb 70 kisə', $kept('manager'));
        $keep('40', '20');
        $this->assertNull($kept('manager'));
    }

    /** Nobody but a person knows which of the buildings has less now, even if all together do not have too much. */
    public function test_what_was_kept_before_is_looked_at_once(): void
    {
        $this->signed();
        [$cement] = [$this->material('1', '100', 'Sement', 'UM', ['unit' => 'kisə', 'kind' => 'material']), $this->material('9', '10', 'Hörgü'), $this->material('9', '10', 'Hörgü', 'B02')];
        $this->project = $this->project->fresh();
        $this->bring($cement, '30');
        $url = route('stock.reserve', [$this->project->id, $cement->ref()]);
        $keep = function (string $quantity) use ($url): void {
            $version = $this->switchTo('storekeeper')->versionOf($url);
            $this->post($url, ['kept' => ['company' => [$this->project->sites()->where('code', 'B01')->sole()->id => $quantity]], 'reason' => 'Qrafik', 'version' => $version, 'form_key' => $this->key()])->assertSessionHasNoErrors();
        };
        $keep('30');
        $change = $this->changeInForce($cement, '-40');
        $this->assertSame(['Anbarda ayrılan material | UM-001 Sement | Anbarda 30 kisə, binalara ayrılıb 30 kisə (Bina B01 üçün 30), sərbəst 0 kisə. İndi cəmi 60 kisə lazımdır.'], array_values($this->named($change)));
        $this->travel(1)->hours();
        $keep('20');
        $this->assertSame([], $this->named($change));
        // More of it needs no look into the store.
        $this->assertSame([], $this->named($this->changeInForce($cement->refresh(), '10')));
    }

    /** The storekeeper wants to give 40 m² to a building that does not need them any more. */
    public function test_a_transfer_that_waits_for_a_decision(): void
    {
        $this->signed();
        [$here, $there] = [$this->material('2', '100'), $this->material('2', '40', site: 'B02')];
        $this->project = $this->project->fresh();
        $this->bring($here, '60');
        $transfer = $this->give($here, $there, '40', who: 'storekeeper');
        $this->assertTrue($transfer->isWaiting());
        [$less, $gone] = [$this->changeInForce($there, '-10'), $this->changeInForce($there->refresh(), isOut: true)];
        $row = fn (string $why) => [$this->path('transfers.show', $transfer->id) => "Binalar arası köçürmələr | Kafel, 40 m², Bina B01 → Bina B02 | Material köçürməsi № 1 təsdiq gözləyir. {$why}"];
        $this->assertSame([$row('B02-002 smetadan çıxıb.'), $row('B02-002 smetadan çıxıb.')], [$this->named($less), $this->named($gone, 'finance')]);
        $this->switchTo('manager')->post(route('transfers.refuse', $transfer->id), ['reason' => 'Lazım deyil'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->named($gone));
        $other = $this->give($here, $this->material('3', '50', site: 'B02'), '20', who: 'storekeeper');
        $more = $this->changeInForce($here, '30');
        $this->assertSame([$this->path('transfers.show', $other->id) => 'Binalar arası köçürmələr | Kafel, 20 m², Bina B01 → Bina B02 | Material köçürməsi № 2 təsdiq gözləyir. B01-002: indi cəmi 130 m² lazımdır.'], $this->named($more));
    }

    // ---- the drawings and the project

    public function test_the_drawing_still_has_another_volume(): void
    {
        $this->signed();
        [$tiles, $paint] = [$this->material('2', '100'), $this->material('3', '50', 'Boya')];
        $drawing = $this->drawing();
        $this->volume($drawing, $tiles, '100');
        $this->volume($drawing, $paint, '70');
        $change = $this->changeInForce($tiles, '40');
        $said = [$this->path('gaps.show', [$this->project->id, "s{$tiles->id}"]) => 'Cizgilər | B01-002 Kafel | Smetada 140 m², cizgidə 100 m²'];
        // What the drawing says about the paint has nothing to do with the request.
        $this->assertSame([$said, $said, $said, [], []], array_map(fn (string $who) => $this->named($change, $who), self::READERS));
        // The change was made because of the drawing: nothing is left to ask.
        $this->assertSame([], $this->named($this->changeInForce($paint, '20')));
        // A part at another price has no volume in the drawing of its own, both of them together have.
        $part = $this->changeInForce($tiles->refresh(), '10', '30');
        $this->assertSame([$this->path('gaps.show', [$this->project->id, "s{$tiles->id}"]) => 'Cizgilər | B01-002 Kafel | Smetada 150 m², cizgidə 100 m²'], $this->named($part));
        // Somebody has decided about it.
        $this->decideGap($this->gap($tiles->refresh()), 'included')->assertSessionHasNoErrors();
        $this->assertSame([], $this->named($part));
    }

    /** What the drawings had more than the estimate becomes a line. It takes its volume by itself, unless two of them are called the same. */
    public function test_what_was_only_in_the_drawing_becomes_a_line(): void
    {
        $this->signed();
        $this->material('2', '100');
        $drawing = $this->drawing();
        [$glass, , $pipe] = [$this->volume($drawing, 'Şüşə dam örtüyü', '200'), $this->volume($drawing, 'Qapı', '4'), $this->volume($drawing, 'Boru', '70')];
        $change = $this->changeAsked();
        foreach ([['Şüşə dam örtüyü', '180', []], ['Qapı', '4', []], ['Boru', '30', ['spec' => 'DN50']], ['Boru', '40', ['spec' => 'DN100']]] as [$name, $quantity, $more]) {
            $this->changeNew($change, $name, $quantity, '240', $more);
        }
        $this->changeApproved($change);
        $line = $glass->refresh()->estimateLine;
        $this->assertSame([
            $this->path('gaps.show', [$this->project->id, "s{$line->id}"]) => "Cizgilər | B01-00{$line->seq} Şüşə dam örtüyü | Smetada 180 m², cizgidə 200 m²",
            $url = $this->path('gaps.show', [$this->project->id, "c{$pipe->root()}"]) => 'Cizgilər | B01 Boru | Smetaya bu adla yeni mövqe daxil olub. Cizgidəki iş odursa, açılan səhifədə həmin mövqeni seçin.',
        ], $this->named($change, 'estimator'));
        $this->get($url)->assertOk()->assertSee('Smetada eyni adlı mövqe var:');
    }

    /** The project had a last day of its own, so the contract did not move it. */
    public function test_the_project_ends_on_another_day_than_the_contract(): void
    {
        $this->signed();
        $line = $this->material('1', '100');
        $this->project->refresh()->forceFill(['ends_on' => '2027-06-15'])->save();
        $change = $this->changeDays($this->changeRow($this->changeAsked(), $line, '10'), 3);
        // Whoever decides knows it before.
        $stays = 'Layihənin son günü (15.06.2027) bu dəyişikliklə dəyişməyəcək.';
        $this->switchTo('director')->get(route('changes.show', $change->id))->assertSee($stays);
        $this->changeApproved($change);
        $this->get(route('changes.show', $change->id))->assertDontSee($stays);
        $said = [$this->path('projects.edit', $this->project->id) => 'Layihənin müddəti | Layihənin son günü 15.06.2027 | Müqavilə indi 03.07.2027 tarixində bitir, layihənin son günü isə dəyişməyib.'];
        $this->assertSame([$said, $said, [], [], []], array_map(fn (string $who) => $this->named($change, $who), self::READERS));
        $this->project->refresh()->forceFill(['ends_on' => '2027-07-03'])->save();
        $this->assertSame([], $this->named($change));
        // Both of them end on the same day now, so they go on together.
        $next = $this->changeDays($this->changeRow($this->changeAsked(), $line->refresh(), '10'), 2);
        $this->switchTo('director')->get(route('changes.show', $next->id))->assertDontSee('Layihənin son günü');
        $this->changeApproved($next);
        $this->assertSame(['2027-07-06', []], [$this->project->refresh()->ends_on->format('Y-m-d'), $this->named($next)]);
        // A request without days has nothing to do with it.
        $this->project->forceFill(['ends_on' => '2027-06-15'])->save();
        $this->assertSame([], $this->named($this->changeInForce($line->refresh(), '10')));
    }

    // ---- the list itself

    public function test_the_list_stands_only_on_a_request_in_force_and_goes_when_nothing_is_left(): void
    {
        $this->signed();
        $line = $this->material('2', '100');
        $this->bring($line, '100');
        $change = $this->changeRow($this->changeAsked(), $line, '-40');
        $url = route('changes.show', $change->id);
        $this->switchTo('manager')->get($url)->assertDontSee('id="yoxlayin"', false);
        $this->changesBy('estimator')->setSurplus($change, $this->people['estimator'], 'Anbarda qalacaq');
        $this->changeApproved($change);
        // It stands first: nothing else is to be done here.
        $this->switchTo('manager')->get($url)->assertSeeInOrder(['Dəyişiklik qüvvədədir.', 'Yoxlayın', 'Artıq qalan material: 1', 'Nə dəyişir və niyə?']);
        $this->move($line, 'silinme', '40', ['place' => 'stock', 'reason' => 'Sınıb', 'sure' => '1'])->assertSessionHasNoErrors();
        $this->switchTo('manager')->get($url)->assertDontSee('id="yoxlayin"', false);
        $refused = $this->changeRow($this->changeAsked(), $line->refresh(), '-10');
        $this->changesBy('director')->refuse($refused, $this->people['director'], 'Lazım deyil');
        $this->get(route('changes.show', $refused->id))->assertDontSee('id="yoxlayin"', false);
        // In a closed project nobody has to look at anything.
        $this->project->refresh()->forceFill(['status' => 'closed'])->save();
        $this->get($url)->assertOk()->assertDontSee('id="yoxlayin"', false);
    }

    /** Every page that is named opens for whoever reads its name, and many lines cost no more questions than a few. */
    public function test_every_link_opens_and_a_long_list_asks_no_more(): void
    {
        $this->signed(['starts_on' => '2027-02-22']);
        $this->demandApproval();
        $this->represent('customer');
        $lines = [];
        for ($seq = 1; $seq <= 23; $seq++) {
            $lines[] = $this->material((string) $seq, '100', "Kafel {$seq}");
        }
        $this->project = $this->project->fresh();
        $drawing = $this->drawing();
        foreach (array_slice($lines, 0, 2) as $line) {
            $this->agreed($line, '100');
            $this->bring($line, '50', source: 'customer');
            $this->volume($drawing, $line, '100');
        }
        foreach ($lines as $line) {
            $this->ask($line, '100', ['excess_reason' => 'Yenə lazımdır']);
        }
        $this->inForce($lines[0], '100', '2027-03-01', '2027-03-11');
        $long = $this->changeAsked();
        foreach ($lines as $index => $line) {
            $this->changeRow($long, $line, $index % 2 ? '-60' : '40');
        }
        $this->changeNew($long, 'Qapı', '2', '150');
        $this->changeNew($long, 'Pəncərə', '2', '150');
        $this->changesBy('estimator')->setSurplus($long, $this->people['estimator'], 'Anbarda qalacaq');
        $this->changeApproved($long);
        $short = $this->changeRow($this->changeRow($this->changeAsked(), $lines[0]->refresh(), '5'), $lines[1]->refresh(), '-5');
        $this->changeNew($short, 'Seyf', '2', '150');
        $this->changeNew($short, 'Lift', '2', '150');
        $this->changesBy('estimator')->setSurplus($short, $this->people['estimator'], 'Anbarda qalacaq');
        $this->changeApproved($short);

        foreach (self::READERS as $who) {
            foreach (array_keys($named = $this->named($long, $who)) as $path) {
                $this->get(url($path))->assertOk();
            }
            $this->assertNotSame([], $named, $who);
        }
        $asked = function (Change $change): int {
            $this->named($change, 'director');
            $count = 0;
            DB::listen(function () use (&$count): void {
                $count++;
            });
            $this->get(route('changes.show', $change->id))->assertOk();

            return $count;
        };
        [$few, $many] = [$asked($short), $asked($long)];
        // A listener stays, so the second page is counted by both of them.
        $this->assertLessThanOrEqual($few, $many);

        // So many of one kind are shown, and how many there are in all.
        for ($seq = 31; $seq <= 32 + Aftermath::ROWS; $seq++) {
            $this->material((string) $seq, '10', "Boru {$seq}");
        }
        $change = $this->changeAsked();
        foreach (EstimateLine::where('name', 'like', 'Boru%')->with(['site', 'estimate'])->orderBy('id')->get() as $line) {
            $this->ask($line, '10');
            $this->changeRow($change, $line, isOut: true);
        }
        $this->changeApproved($change);
        $this->assertCount(Aftermath::ROWS, $this->named($change, 'foreman'));
        $this->get(route('changes.show', $change->id))->assertSee('Material sifarişləri: '.(Aftermath::ROWS + 2))->assertSee('Cəmi 22, burada ilk 20-si göstərilir. Düzəldikcə qalanları da görünəcək.');
        $this->assertSame(0, PurchaseOrder::whereIn('status', PurchaseOrder::OPEN)->count());
    }

    // ---- the terms of the masters

    public function test_terms_that_speak_of_another_volume_than_the_estimate(): void
    {
        $this->signed();
        [$plaster, $paint, $tiles] = [$this->material('2', '100', 'Suvaq'), $this->material('3', '50', 'Boya'), $this->material('4', '30', 'Kafel')];
        $elshan = $this->deal('Elşən', 'volume', '8', $plaster, ['quantity' => '60']);
        $this->deal('Rauf', 'volume', '9', $plaster, ['quantity' => '40', 'job' => (string) $elshan->job_id]);
        $tural = $this->deal('Tural', 'volume', '5', $paint, ['quantity' => '30']);
        // He is paid for whatever is accepted, and with whom only a part was agreed there is enough left for others.
        $this->deal('Vaqif', 'volume', '11', $tiles);
        $partly = $this->deal('Samir', 'volume', '12', $this->material('5', '80', 'Tavan'), ['quantity' => '20']);
        $change = $this->changeAsked();
        foreach ([[$plaster, '40'], [$paint, '-25'], [$tiles, '10'], [$partly->line, '10']] as [$line, $more]) {
            $this->changeRow($change, $line, $more);
        }
        $this->changesBy('estimator')->setSurplus($change, $this->people['estimator'], 'Təchizatçıya qaytarılacaq');
        $this->changeApproved($change);
        [$first, $second] = [$this->path('deals.show', $elshan->id), $this->path('deals.show', $tural->id)];
        $said = [
            $first => 'Ustalarla razılaşmalar | Elşən, Rauf, Suvaq (B01-002) | Razılaşmalarda cəmi 100 m² yazılıb, smetada isə indi 140 m² var.',
            $second => 'Ustalarla razılaşmalar | Tural, Boya (B01-003) | Razılaşmada 30 m² yazılıb, smetada isə indi 25 m² var.',
        ];
        foreach (self::READERS as $who) {
            $this->assertSame($said, array_filter($this->named($change, $who), fn (string $row) => str_starts_with($row, 'Ustalarla')), $who);
        }
        // More is agreed with one of the two, and the other one has left.
        $form = fn (Deal $deal, string $quantity) => ['quantity' => $quantity, 'job' => (string) $deal->job_id, 'version' => $this->switchTo('director')->versionOf(route('deals.edit', $deal->id))];
        $this->put(route('deals.edit', $elshan->id), $this->dealForm($elshan->performer, 'volume', null, $plaster, $form($elshan, '100')))->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([$second], array_keys(array_filter($this->named($change), fn (string $row) => str_starts_with($row, 'Ustalarla'))));
        $this->leave($tural)->assertSessionHasNoErrors();
        $this->travel(1)->days();
        $this->assertSame([], array_filter($this->named($change), fn (string $row) => str_starts_with($row, 'Ustalarla')));
    }

    public function test_terms_go_on_although_the_line_is_gone_or_has_a_part_under_another_code(): void
    {
        $this->signed();
        [$gone, $split] = [$this->material('2', '100', 'Suvaq', more: ['kind' => 'work']), $this->material('3', '100', 'Boya', more: ['kind' => 'work'])];
        [$elshan, $rauf] = [$this->deal('Elşən', 'fixed', '900', $gone), $this->deal('Rauf', 'volume', '5', $split, ['quantity' => '100', 'starts_on' => today()->subWeek()->format('Y-m-d')])];
        $this->accepted($split, '60', [$rauf->id => '60'], daysAgo: 1);
        $change = $this->changeAsked();
        $this->changeRow($change, $gone, isOut: true);
        $this->changeRow($change, $split, price: '27');
        $this->changeApproved($change);
        $next = EstimateLine::with('site')->where('name', 'Boya')->latest('id')->first();
        $this->assertSame('40.0000', $next->quantity);
        [$first, $second] = [$this->path('deals.show', $elshan->id), $this->path('deals.show', $rauf->id)];
        $of = fn () => array_filter($this->named($change), fn (string $row) => str_starts_with($row, 'Ustalarla'));
        $less = 'Ustalarla razılaşmalar | Rauf, Boya (B01-003) | Razılaşmada 100 m² yazılıb, smetada isə indi 60 m² var.';
        $this->assertSame([
            $first => 'Ustalarla razılaşmalar | Elşən, Darvazanın quraşdırılması (B01-002) | Mövqe smetadan çıxıb, razılaşma isə davam edir.',
            $second => "{$less} İşin qalanı {$next->code()} mövqeyinə keçib, onun üçün razılaşma yazılmayıb.",
        ], $of());
        $this->deal('Rauf', 'volume', '6', $next, ['quantity' => '40']);
        $this->leave($elshan)->assertSessionHasNoErrors();
        $this->travel(1)->days();
        $this->assertSame([$second => $less], $of());
    }

    /** One sum for all of it, or points instead of metres: only people know whether that is still right. */
    public function test_terms_that_cannot_be_compared_are_named_until_somebody_has_thought_of_them(): void
    {
        $this->signed();
        [$gate, $lamps] = [$this->material('2', '10', 'Darvaza'), $this->material('3', '20', 'İşıqlandırma')];
        [$elshan, $rauf] = [$this->deal('Elşən', 'fixed', '900', $gate), $this->deal('Rauf', 'volume', '5', $lamps, ['unit' => 'nöqtə', 'quantity' => '120'])];
        $this->travel(1)->hours();
        $change = $this->changeAsked();
        $this->changeRow($change, $gate, '5');
        $this->changeRow($change, $lamps, '4');
        $this->changeApproved($change);
        $this->travel(1)->hours();
        [$first, $second] = [$this->path('deals.show', $elshan->id), $this->path('deals.show', $rauf->id)];
        $of = fn () => array_filter($this->named($change), fn (string $row) => str_starts_with($row, 'Ustalarla'));
        $this->assertSame([
            $first => 'Ustalarla razılaşmalar | Elşən, Darvazanın quraşdırılması (B01-002) | Smetada həcm dəyişib: 10 m² → 15 m². Razılaşma əvvəlki kimi qalıb.',
            $second => 'Ustalarla razılaşmalar | Rauf, İşıqlandırma (B01-003) | Smetada həcm dəyişib: 20 m² → 24 m². Razılaşma əvvəlki kimi qalıb.',
        ], $of());
        $this->price($elshan, '1300', more: ['reason' => 'Darvaza böyüyüb'])->assertSessionHasNoErrors();
        $this->assertSame([$second], array_keys($of()));
    }
}
