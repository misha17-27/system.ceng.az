<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\ReceiptLine;
use App\Models\User;
use App\Support\Change\Changes;
use App\Support\Change\Unagreed;
use App\Support\Report\Progress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** Step 21: what is done or bought and stands in no contract. It is a list that nobody writes: it comes by itself, and goes by itself once a request about it is in force. */
class UnagreedTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    /** Approved reports about one line, one a day, the last of them written yesterday. */
    private function done(EstimateLine $line, string ...$quantities): void
    {
        $this->days(...array_map(fn (string $quantity) => [[$line, $quantity]], $quantities));
    }

    /** @param list<array{EstimateLine, string}> ...$days what was done on each of them, the last one was yesterday */
    private function days(array ...$days): void
    {
        foreach ($days as $index => $works) {
            $this->approve($this->reported($works, daysAgo: count($days) - $index))->assertSessionHasNoErrors();
        }
    }

    private function listOf(User|string $who, ?Project $project = null): string
    {
        return $this->said($this->switchTo($who)->get(route('changes', ($project ?? $this->project)->id))->assertOk());
    }

    /** What the block says, and nothing if there is none. */
    private function block(User|string $who = 'manager'): string
    {
        $page = $this->switchTo($who)->get(route('changes', $this->project->id))->assertOk()->getContent();

        return $this->said(preg_match('~<section id="razilasdirilmamis".*?</section>~s', $page, $found) ? $found[0] : '');
    }

    /** @return list<string> "code quantity since sum", as the class counts them */
    private function rows(): array
    {
        return (new Unagreed($this->project->fresh()))->rows->map(fn (object $row) => trim("{$row->title} ".str_replace("\u{00A0}", ' ', qty($row->quantity))." {$row->unit} ".($row->sale === null ? 'unknown' : (string) $row->sale)))->all();
    }

    /** Bought outside the estimate, and it has come. */
    private function extra(string $name, string $quantity, ?string $price = null, array $more = [], string $source = 'company'): ExtraMaterial
    {
        $this->ask(EstimateLine::firstOrFail(), $quantity, ['movqe' => null, 'esas' => 'yox', 'name' => $name, 'unit' => 'ədəd', 'site_id' => $this->project->sites()->where('code', 'B01')->value('id'), 'extra_reason' => 'Sifarişçi istəyib', ...$more]);
        $extra = ExtraMaterial::where('name', $name)->sole();
        $this->bring($extra, $quantity, $price, $source);

        return $extra;
    }

    // ---- work

    /** The example of the task: 100 at 25 in the estimate, 80 and 25 accepted. */
    public function test_what_is_done_beyond_the_volume_stands_on_top_of_the_list(): void
    {
        $line = $this->line('1', '100', more: ['sale_price' => '25']);
        $this->signed(['amount' => '2500']);
        $this->done($line, '80');
        $this->assertSame('', $this->block());
        $this->assertStringNotContainsString('Razılaşdırılmamış', $this->listOf('manager'));

        $this->approve($this->reported([[$line, '25']]))->assertSessionHasNoErrors();
        $block = $this->block();
        foreach (['Razılaşdırılmamış iş', 'B01-001 Dam örtüyü', 'Smeta S-1, Dam işləri', 'smetada 100 m², görülüb 105 m²', '5 m²', '23.12.2026', '125,00', 'Sorğu aç'] as $text) {
            $this->assertStringContainsString($text, $block);
        }
        $this->assertSame(['B01-001 Dam örtüyü 5 m² 125.00'], $this->rows());
        $this->assertSame([azn('125'), azn('125')], [azn((new Progress($this->project))->beyond), azn((new Unagreed($this->project))->sale())]);
        // It is the first thing on the page. On a phone the table of the contract has no head, so its heading says what the sums are.
        $list = $this->listOf('manager');
        $this->assertLessThan(strpos($list, 'Müqavilənin məbləği və müddəti'), strpos($list, 'Razılaşdırılmamış iş'));
        $this->assertStringContainsString('Müqavilənin müddəti', $list = $this->listOf('foreman'));
        $this->assertStringNotContainsString('məbləği', $list);

        // The way to the request, which is known there from then on. Once it is in force, the row goes by itself.
        $source = "line:{$line->id}";
        $this->assertStringContainsString(e(route('changes.create', [$this->project->id, 'menbe' => $source])), $this->switchTo('foreman')->get(route('changes', $this->project->id))->getContent());
        $change = $this->changeAsked(['source' => $source]);
        $block = $this->block();
        $this->assertStringContainsString('Dəyişiklik № 1 Hesablanır', $block);
        $this->assertStringNotContainsString('Sorğu aç', $block);
        if ($change->lines()->doesntExist()) {
            $this->changeRow($change, $line, '5');
        }
        $this->changeApproved($change);
        $this->assertSame(['', []], [$this->block(), $this->rows()]);
    }

    /** Ten went over on Monday and three on Tuesday: it is not agreed to since Monday. */
    public function test_since_which_day(): void
    {
        [$first, $second] = [$this->line('1', '100'), $this->line('2', '50')];
        $this->signed();
        $this->days([[$first, '100'], [$second, '20']], [[$first, '10'], [$second, '30']], [[$first, '3'], [$second, '1']]);
        $since = (new Unagreed($this->project))->explained();
        $this->assertSame(['2026-12-21', '2026-12-22'], $since->map(fn (object $row) => $row->since)->all());
        // The report of that day can be opened from here by whoever may read reports.
        $report = $since[0]->report;
        $this->assertStringContainsString('href="'.route('reports.show', $report).'"', $this->switchTo('foreman')->get(route('changes', $this->project->id))->getContent());
        $this->assertStringNotContainsString(route('reports.show', $report), $this->switchTo('finance')->get(route('changes', $this->project->id))->getContent());
        $this->assertStringContainsString('21.12.2026', $this->block('finance'));

        // A report that was put right counts as it is now, and one that waits for the manager does not count yet.
        $this->reported([[$first, '40']]);
        $this->assertSame(['B01-001 Dam örtüyü 13 m² 286.00', 'B01-002 Dam örtüyü 1 m² 22.00'], $this->rows());
    }

    /** What was taken out of the estimate is all of it beyond, and what has no price is counted and not added up. */
    public function test_a_line_that_is_gone_and_one_without_a_price(): void
    {
        [$gone, $free, $plain] = [$this->line('1', '40', more: ['sale_price' => '10']), $this->line('2', '10', more: ['sale_price' => null]), $this->line('3', '7', more: ['sale_price' => '0.333'])];
        $this->signed();
        $this->days([[$gone, '10']], [[$gone, '20'], [$free, '12'], [$plain, '9,5']]);
        $gone->forceFill(['removed_in' => $gone->estimate_id])->save();
        $this->assertSame(['B01-001 Dam örtüyü 30 m² 300.00', 'B01-002 Dam örtüyü 2 m² unknown', 'B01-003 Dam örtüyü 2,5 m² 0.83'], $this->rows());
        $progress = new Progress($this->project);
        $all = new Unagreed($this->project);
        $this->assertSame(['300.83', 1], [(string) $progress->beyond, $progress->unpriced]);
        $this->assertSame([(string) $progress->beyond, $progress->unpriced], [(string) $all->sale(), $all->unpriced()]);
        $block = $this->block();
        $this->assertStringContainsString('smetadan çıxarılıb görülüb 30 m²', $block);
        $this->assertStringContainsString('məlum deyil', $block);
        $this->assertStringContainsString('Satış qiyməti məlum olmayan işlər bu cəmə daxil deyil: 1.', $block);
        $this->assertStringContainsString('300,83', $block);
    }

    /** 12 m of a fence for which nobody has a price yet: that is not nothing. */
    public function test_work_that_stands_only_in_a_request_has_no_price_and_is_not_worth_nothing(): void
    {
        $line = $this->line('1', '100', more: ['sale_price' => '25']);
        $this->signed();
        $this->changeAsked(['what' => 'Həyətin arxa hasarı uzanıb', 'done_quantity' => '12', 'done_unit' => 'm', 'files' => [$this->picture()]]);
        foreach (['director', 'finance'] as $who) {
            $block = $this->block($who);
            $this->assertStringContainsString('Görülən işin satış qiyməti məlum deyil.', $block, $who);
            $this->assertStringNotContainsString('0,00 AZN', $block, $who);
        }
        $this->done($line, '104');
        $this->assertStringContainsString('Görülən işin cəmi, satış qiyməti ilə: 100,00 AZN . Satış qiyməti məlum olmayan işlər bu cəmə daxil deyil: 1.', $this->block('finance'));
        $this->assertStringNotContainsString('satış qiyməti', $this->block('foreman'));
        // Material alone is no work: it stands in no estimate and has no sale price that anybody waits for.
        $this->assertSame(1, (new Unagreed($this->project))->unpriced());
        $this->extra('Ankraj', '40', '3.5');
        $this->assertSame(1, (new Unagreed($this->project))->unpriced());
    }

    // ---- who sees what

    public function test_the_foreman_reads_volumes_and_no_sums_and_costs_are_for_those_who_see_them(): void
    {
        $line = $this->line('1', '100', more: ['sale_price' => '25', 'purchase_price' => '12', 'labor_price' => '5']);
        $this->signed(['amount' => '2500']);
        $this->done($line, '80', '25');
        $this->extra('Ankraj', '40', '3.5');
        $page = fn (string $who) => $this->switchTo($who)->get(route('changes', $this->project->id))->assertOk()->getContent();
        // 5 × 25 by the sale price, 5 × 17 by the cost, 40 × 3,5 that were paid for the anchors.
        [$sale, $cost, $paid] = [azn('125'), azn('85'), azn('140')];
        foreach (['director' => [true, true], 'manager' => [true, false], 'estimator' => [true, false], 'finance' => [true, false], 'foreman' => [false, false]] as $who => [$sees, $pays]) {
            $this->assertSame([$sees, $pays, $pays], array_map(fn (string $sum) => str_contains($page($who), $sum), [$sale, $cost, $paid]), $who);
            $this->assertStringContainsString('5 m²', $this->block($who), $who);
            $this->assertStringContainsString('Ankraj', $this->block($who), $who);
        }
        $this->assertDoesNotMatchRegularExpression('/AZN|qiymət|dəyər/u', $this->block('foreman'));
        // Whoever only looks at it is not offered to ask.
        $this->assertStringNotContainsString('Sorğu aç', $this->block('finance'));
    }

    // ---- material

    public function test_material_outside_the_estimate_that_was_bought(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $anchor = $this->extra('Ankraj', '40', '3.5');
        // Asked for and not bought yet, brought by the customer, a detail of a material of the estimate, and sent back to the supplier.
        $this->ask($line, '5', ['movqe' => null, 'esas' => 'yox', 'name' => 'Vint', 'unit' => 'ədəd', 'site_id' => $line->site_id, 'extra_reason' => 'Lazımdır']);
        $this->extra('Plitə', '10', source: 'customer');
        $this->extra('Dirsək', '6', more: ['esas' => $line->ref()]);
        $back = $this->extra('Kabel', '7');
        $this->move($back, 'techizatciya', '7', ['receipt_line_id' => ReceiptLine::where('extra_material_id', $back->id)->sole()->id, 'reason' => 'Qüsurlu'])->assertSessionHasNoErrors();
        $this->assertSame(["{$anchor->code()} Ankraj 40 ədəd unknown"], $this->rows());
        $block = $this->block('director');
        foreach (["{$anchor->code()} Ankraj", 'Smetadan kənar material', 'alınıb 40 ədəd', '23.12.2026', '140,00'] as $text) {
            $this->assertStringContainsString($text, $block);
        }
        // What nobody has sold has no sale price either: it is not said to be unknown, and does not make the sum of the work partial.
        $this->assertSame(0, (new Unagreed($this->project))->unpriced());
        $this->assertStringNotContainsString('satış qiyməti məlum deyil', $block);

        // As soon as a request has made a line of it, it is agreed to.
        $change = $this->changeAsked(['source' => "extra:{$anchor->id}"]);
        $this->assertStringContainsString('Dəyişiklik № 1 Hesablanır', $this->block());
        if ($change->lines()->doesntExist()) {
            $this->changeNew($change, 'Ankraj', '40', '6', ['extra_material_id' => $anchor->id, 'unit' => 'ədəd', 'kind' => 'material']);
        } else {
            app(Changes::class)->put($change, $this->people['estimator'], $change->lines()->sole(), ['section' => 'Dam işləri', 'sale_price' => '6'], fn () => null);
        }
        $this->changeApproved($change);
        $this->assertSame([], $this->rows());
    }

    /** The drawings ask for it as well: first somebody decides who pays for it. Whoever may do that is led there, and the others read whose turn it is. */
    public function test_a_material_that_the_drawings_ask_for_waits_for_a_decision(): void
    {
        $this->line('1', '100');
        $this->signed();
        $extra = $this->extra('Boru', '7', '2');
        $volume = $this->volume($this->drawing(), 'Boru', '9', ['unit' => 'ədəd']);
        $gap = $this->gap($volume);
        $item = fn () => $this->said($this->switchTo('manager')->get(route('stock.item', [$this->project->id, $extra->ref()]))->assertOk());
        $leads = fn (string $who) => str_contains($this->switchTo($who)->get(route('changes', $this->project->id))->getContent(), 'href="'.route('gaps.show', [$this->project->id, $gap->ref]).'"');
        foreach (['director' => true, 'manager' => true, 'estimator' => true, 'foreman' => false, 'finance' => false] as $who => $decides) {
            $this->assertStringContainsString($decides ? 'Əvvəlcə cizgi ilə fərq üzrə qərar verin. Fərqə baxın' : 'Əvvəlcə layihə rəhbəri və ya smeta mühəndisi cizgi ilə fərq üzrə qərar verməlidir.', $block = $this->block($who), $who);
            $this->assertStringNotContainsString('Sorğu aç', $block, $who);
            $this->assertSame($decides, $leads($who), $who);
        }
        $this->assertStringNotContainsString('Dəyişiklik sorğusu aç', $item());
        // Additional work: the customer is asked for all nine at once. What is included in the price is nobody's question any more.
        $this->decideGap($gap, 'extra')->assertSessionHasNoErrors();
        $this->assertStringContainsString('Sorğu aç', $this->block('foreman'));
        $this->assertStringContainsString('Dəyişiklik sorğusu aç', $item());
        $form = $this->said($this->get(route('changes.create', [$this->project->id, 'menbe' => "extra:{$extra->id}"]))->assertOk());
        $this->assertStringContainsString('Sorğuya bu özü yazılacaq: yeni mövqe: Boru, 9 ədəd.', $form);
        $this->decideGap($this->gap($volume), 'included')->assertSessionHasNoErrors();
        $this->assertSame('', $this->block());
    }

    // ---- requests

    /** Somebody has said that the work is done already. The report cannot say it, because the estimate has no such line. */
    public function test_an_open_request_whose_work_is_done(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $this->changeAsked(['what' => 'Hələ görülməyib']);
        $done = $this->changeAsked(['what' => 'İkinci qapı qoyuldu', 'done_quantity' => '2', 'done_unit' => 'ədəd', 'files' => [$this->picture()]]);
        $this->assertSame(['İkinci qapı qoyuldu 2 ədəd unknown'], $this->rows());
        $block = $this->block();
        foreach (['İkinci qapı qoyuldu', '2 ədəd', '23.12.2026', 'Dəyişiklik № 2', 'Hesablanır'] as $text) {
            $this->assertStringContainsString($text, $block);
        }
        $this->assertStringNotContainsString('Hələ görülməyib', $block);
        // Until somebody counts it nobody knows what it is worth.
        $this->assertSame(1, (new Unagreed($this->project))->unpriced());

        // The same work stands in the list once: by its line, if the request is about that.
        $this->done($line, '105');
        $this->changeRow($done, $line, '5');
        $this->assertSame(['B01-001 Dam örtüyü 5 m² 110.00'], $this->rows());
        $this->assertStringContainsString('Dəyişiklik № 2 Hesablanır', $this->block());
        $this->changeEnded('withdraw', $done, 'Sökülür')->assertSessionHas('success');
        $this->assertStringContainsString('Sorğu aç', $this->block());
    }

    /** As long as more is done than the line will have, no request about it comes into force: so there is one request, and it has to ask for all. */
    public function test_a_request_that_asks_for_too_little_is_put_right_and_not_joined_by_another(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $this->changeRow($change = $this->changeAsked(), $line, '2');
        $this->assertSame([], $this->rows());
        $this->done($line, '105');
        $row = (new Unagreed($this->project))->rows->sole();
        $this->assertSame(['5', '2', $change->id], [qty($row->quantity), qty($row->asked), $row->change->id]);
        $block = $this->block();
        $this->assertStringContainsString('Sorğuda +2 m² yazılıb, artıq iş isə 5 m². Sorğunu düzəldin.', $block);
        // Neither of these can put it right.
        foreach (['foreman', 'finance'] as $who) {
            $this->assertStringContainsString('artıq iş isə 5 m².', $theirs = $this->block($who));
            $this->assertStringNotContainsString('Sorğunu düzəldin', $theirs, $who);
        }
        $this->assertStringNotContainsString('Sorğu aç', $block);
        $this->changeRow($change, $line, '5');
        $this->assertStringNotContainsString('Sorğunu düzəldin', $this->block());
        // One that makes the line smaller is not about this work.
        $this->changeEnded('withdraw', $change)->assertSessionHas('success');
        $this->changeRow($this->changeAsked(), $other = $this->line('2', '50'), '-20');
        $this->approve($this->reported([[$other, '52']]))->assertSessionHasNoErrors();
        $this->assertSame([null, null], (new Unagreed($this->project))->rows->pluck('change')->all());
    }

    // ---- the page of the project

    /** What stands there under this heading, or nothing. */
    private function part(string $heading, User|string $who = 'manager'): string
    {
        $page = $this->switchTo($who)->get(route('projects.show', $this->project->id))->assertOk()->getContent();

        return $this->said(collect(explode('<section', $page))->first(fn (string $part) => str_contains($part, "<h2>{$heading}</h2>"), ''));
    }

    /** It stands beside what waits, and neither is in the contract or in the percent. Until somebody has signed there is nothing to agree to. */
    public function test_the_page_of_the_project_says_how_much_nobody_has_agreed_to(): void
    {
        [$line, $free] = [$this->line('1', '100', more: ['sale_price' => '25']), $this->line('2', '10', more: ['sale_price' => null])];
        $this->done($line, '80', '25');
        $this->assertStringNotContainsString('Razılaşdırılmamış', $this->part('Müqavilə').$this->part('Gündəlik hesabat', 'foreman'));
        $this->signed(['amount' => '2500']);
        foreach (['director', 'manager', 'estimator', 'finance'] as $who) {
            $this->assertStringContainsString('ya müddət Razılaşdırılmamış iş: 1 mövqe, 125,00 AZN', $this->part('Müqavilə', $who), $who);
        }
        $this->approve($this->reported([[$free, '12']]))->assertSessionHasNoErrors();
        $this->assertStringContainsString('Razılaşdırılmamış iş: 2 mövqe, 125,00 AZN, 1 mövqenin qiyməti məlum deyil', $this->part('Müqavilə'));
        $foreman = $this->part('Gündəlik hesabat', 'foreman');
        $this->assertStringContainsString('Razılaşdırılmamış iş: 2 mövqe', $foreman);
        $this->assertDoesNotMatchRegularExpression('/125|qiyməti məlum/u', $foreman);
        foreach (['buyer', 'storekeeper'] as $who) {
            $this->assertStringNotContainsString('Razılaşdırılmamış', $this->said($this->switchTo($who)->get(route('projects.show', $this->project->id))));
        }
        $this->assertStringContainsString('Görülən iş: 2 500,00 AZN, smetalar üzrə: 2 500,00 AZN', $this->part('İcra faizi'));

        $this->changeInForce($line, '5');
        $page = $this->part('Müqavilə');
        $this->assertStringContainsString('2 625,00 AZN', $page);
        // What has no price is not worth 0,00.
        $this->assertStringContainsString('Razılaşdırılmamış iş: 1 mövqe, 1 mövqenin qiyməti məlum deyil', $page);
        $free->forceFill(['quantity' => '12'])->save();
        $this->assertStringNotContainsString('Razılaşdırılmamış', $this->part('Müqavilə'));
    }

    /** 60 of 100 are done, and then the customer has 40 more: on the same day it is not 60% any more but 42,9%. Whoever reads it is told why, and so is the customer. */
    /** After that nobody can ask the customer any more. */
    public function test_whoever_closes_the_project_reads_of_it(): void
    {
        $line = $this->line('1', '100', more: ['sale_price' => '25']);
        $this->done($line, '105');
        $question = fn () => $this->said($this->switchTo('director')->get(route('projects.show', $this->project->id).'?bagla=1')->assertOk());
        // Without a contract there is nothing that anybody could have agreed to.
        $this->assertStringNotContainsString('Razılaşdırılmamış iş və material', $question());
        $this->signed();
        $this->assertStringContainsString('Razılaşdırılmamış iş və material: 1 mövqe', $question());
        $this->changeInForce($line, '5');
        $this->assertStringNotContainsString('Razılaşdırılmamış iş və material', $question());
    }

    public function test_a_percent_that_has_become_less_says_why(): void
    {
        $line = $this->line('1', '100', more: ['sale_price' => '25']);
        $this->signed(['amount' => '2500']);
        $this->represent('customer');
        $percent = fn (string $who) => preg_match('~<h2>İcra faizi</h2>.*?</section>~s', $this->switchTo($who)->get(route($who === 'customer' ? 'cabinet' : 'projects.show', $who === 'customer' ? [] : $this->project->id))->assertOk()->getContent(), $found) ? $found[0] : '';
        $this->done($line, '60');
        // Other days change nothing of the estimate.
        $this->changeApproved($this->changeDays($this->changeAsked(), 5));
        foreach (['manager', 'customer'] as $who) {
            $this->assertStringContainsString('60%', $this->said($percent($who)));
            $this->assertStringNotContainsString('dəyişib', $percent($who));
        }

        $this->travelTo('2026-12-28 10:00');
        $change = $this->changeInForce($line, '40');
        $this->travelTo('2026-12-30 10:00');
        foreach (['director', 'manager', 'estimator', 'finance', 'foreman'] as $who) {
            $this->assertStringContainsString('42,9%', $page = $this->said($percent($who)));
            $this->assertStringContainsString('Smeta dəyişib: dəyişiklik № 2 , 28.12.2026', $page);
            $this->assertStringContainsString(route('changes.show', $change->id), $percent($who), $who);
        }
        // They have no page of it to open, and the customer has never seen an estimate.
        foreach (['buyer' => 'Smeta', 'storekeeper' => 'Smeta', 'customer' => 'Müqavilə'] as $who => $what) {
            $this->assertStringContainsString("{$what} dəyişib: dəyişiklik № 2, 28.12.2026", $this->said($percent($who)), $who);
            $this->assertStringNotContainsString('<a ', $percent($who), $who);
        }
        $this->assertStringNotContainsString('<a ', preg_replace('~^.*<h2>İcra faizi</h2>(.*?)</section>.*$~s', '$1', $this->switchTo('manager')->get(route('cabinet.show', $this->project->id))->assertOk()->getContent()));

        // The last one that was approved counts, whatever its number is.
        [$third, $fourth] = [$this->changeRow($this->changeAsked(), $line, '10'), $this->changeRow($this->changeAsked(), $line, '20')];
        $this->changeApproved($fourth);
        $this->travel(1)->days();
        $this->changeApproved($third);
        $this->assertStringContainsString('dəyişiklik № 3, 31.12.2026', $this->said($percent('customer')));
    }

    // ---- when there is none

    public function test_without_a_contract_there_is_nothing_to_agree_to_and_a_closed_project_only_shows_it(): void
    {
        $line = $this->line('1', '100');
        $this->done($line, '105');
        $this->assertSame('', $this->block());
        $this->signed();
        $this->assertStringContainsString('Sorğu aç', $this->block());
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertStringContainsString('5 m²', $block = $this->block());
        $this->assertStringNotContainsString('Sorğu aç', $block);
        $this->switchTo('buyer')->get(route('changes', $this->project->id))->assertForbidden();
        $other = $this->makeProject('Başqa');
        $this->switchTo('manager')->get(route('changes', $other->id))->assertNotFound();
    }

    /** Thirty lines have gone over: they come by pages, and all of them are in the sum. The database is not asked more often than for two. */
    public function test_many_of_them_come_by_pages(): void
    {
        $lines = collect(range(1, 30))->map(fn (int $number) => $this->line((string) $number, '10', more: ['sale_price' => '3']));
        $this->signed();
        $report = $this->report();
        foreach ($lines as $line) {
            $report->works()->create(['estimate_line_id' => $line->id, 'quantity' => '11', 'extra_quantity' => '0']);
        }
        $report->forceFill(['status' => 'approved', 'approved_by' => $this->people['manager']->id, 'approved_at' => now()])->save();
        $url = route('changes', $this->project->id);
        $many = $this->queries($url);
        $block = $this->block();
        $this->assertStringContainsString('90,00', $block);
        $this->assertStringContainsString('B01-020', $block);
        $this->assertStringNotContainsString('B01-021', $block);
        $second = $this->said($this->get("{$url}?is=2")->assertOk());
        $this->assertStringContainsString('B01-021', $second);
        $this->assertStringContainsString('90,00', $second);
        $report->works()->whereNotIn('estimate_line_id', $lines->take(2)->pluck('id'))->delete();
        $this->assertSame($this->queries($url), $many);
    }

    /** How many times a page asks the database, when it is opened a second time. */
    private function queries(string $url, string $who = 'manager'): int
    {
        $this->switchTo($who)->get($url)->assertOk();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get($url)->assertOk();

        return count(DB::getQueryLog());
    }

    /** Work with a request and without, work that goes on under another number, material with a question of the drawings and without: twice as much of each is asked for in one go. */
    public function test_the_pages_ask_no_more_often_when_there_is_more_of_it(): void
    {
        $this->people['manager']->forceFill(['can_view_costs' => true])->save();
        $first = $this->line('1', '10');
        $this->signed();
        [$drawing, $counts] = [$this->drawing(), []];
        $add = function (int $number) use ($drawing): void {
            // One person writes one report a day.
            $this->travel(2)->days();
            [$plain, $known, $split] = array_map(fn (int $kind) => $this->line((string) (10 * $number + $kind), '10', more: ['name' => "İş {$number} {$kind}"]), [1, 2, 3]);
            $this->done($split, '4');
            $this->changeInForce($split, null, '9');
            $this->approve($this->reported([[$plain, '12'], [$known, '13'], [$split, '2']]))->assertSessionHasNoErrors();
            $this->changeRow($this->changeAsked(), $known, '3');
            $this->changeAsked(['done_quantity' => '3', 'done_unit' => 'm²', 'files' => [$this->picture()]]);
            $extra = $this->extra("Vint {$number}", '5', '2');
            $this->changeNew($this->changeAsked(), "Vint {$number}", '5', '3', ['unit' => 'ədəd', 'kind' => 'material', 'extra_material_id' => $extra->id]);
            $this->extra("Boru {$number}", '7', '2');
            $this->volume($drawing, "Boru {$number}", '9', ['unit' => 'ədəd']);
        };
        $report = fn () => DailyReport::where('status', 'approved')->latest('id')->firstOrFail();
        $draft = $this->report();
        foreach ([2 => [1, 2], 4 => [3, 4]] as $many => $numbers) {
            foreach ($numbers as $number) {
                $add($number);
            }
            // One report about all of it, and one that is only being written. The 6 that go on under another number have something left.
            $lines = EstimateLine::where('id', '!=', $first->id)->where('quantity', '!=', '6')->pluck('id');
            foreach ([$long = $report(), $draft] as $one) {
                $one->works()->delete();
                foreach ($lines as $id) {
                    $one->works()->create(['estimate_line_id' => $id, 'quantity' => '11', 'extra_quantity' => $one === $draft ? '0' : '1']);
                }
            }
            $counts[$many] = ['list' => $this->queries(route('changes', $this->project->id)), 'report' => $this->queries(route('reports.show', $long->id)), 'draft' => $this->queries(route('reports.show', $draft->id), 'foreman'),
                'project' => $this->queries(route('projects.show', $this->project->id)), 'panel' => $this->queries(route('panel'), 'director')];
        }
        $page = $this->listOf('manager').$this->said($this->get(route('changes', [$this->project->id, 'is' => 2]))->assertOk());
        foreach (['İş 4 1', 'İş 4 2', 'mövqeyinə yazın', 'Vint 4', 'Boru 4', 'Əvvəlcə cizgi ilə fərq'] as $part) {
            $this->assertStringContainsString($part, $page);
        }
        $this->assertSame($counts[2], $counts[4]);
    }
}
