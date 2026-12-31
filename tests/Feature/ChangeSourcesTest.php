<?php

namespace Tests\Feature;

use App\Models\Change;
use App\Models\ChangeLine;
use App\Models\DailyReport;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Notice;
use App\Models\User;
use App\Support\Change\Changes;
use App\Support\Change\ChangeSums;
use App\Support\Change\Source;
use App\Support\Change\Unagreed;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\OrdersFromDrawings;
use Tests\TestCase;

/** Step 21: a request is opened where its reason is seen, with all that is known there. Nobody writes down again what the system has counted, and nobody asks for the same thing twice. */
class ChangeSourcesTest extends TestCase
{
    use BuildsProject, ChecksChanges, OrdersFromDrawings, RefreshDatabase;

    private const BUTTON = 'Dəyişiklik sorğusu aç';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    private function form(string $source): string
    {
        return route('changes.create', [$this->project->id, 'menbe' => $source]);
    }

    /** What stands in the fields of the form when somebody comes from there, without what is empty. @return array<string, string> */
    private function filledIn(string $source, User|string $who = 'foreman'): array
    {
        $page = $this->switchTo($who)->get($this->form($source))->assertOk()->getContent();
        preg_match_all('~<input[^>]*name="(source|done_quantity|done_unit)"[^>]*value="([^"]*)"~', $page, $inputs, PREG_SET_ORDER);
        preg_match_all('~<select[^>]*name="(site_id|asked_by)"[^>]*>.*?</select>~s', $page, $selects, PREG_SET_ORDER);
        preg_match('~<textarea[^>]*name="what"[^>]*>(.*?)</textarea>~s', $page, $what);
        $fields = ['what' => html_entity_decode($what[1] ?? '', ENT_QUOTES)] + array_column($inputs, 2, 1);
        foreach ($selects as [$select, $name]) {
            $fields[$name] = preg_match('~<option value="([^"]*)" selected~', $select, $chosen) ? $chosen[1] : '';
        }

        return array_map(fn (string $value) => str_replace("\u{00A0}", ' ', $value), array_filter($fields, fn (string $value) => $value !== ''));
    }

    /** Comes from there, adds what only a person knows, and sends it. */
    private function openedFrom(string $source, User|string $who = 'foreman', array $more = []): Change
    {
        $fields = $this->filledIn($source, $who);

        return $this->changeAsked([...['asked_by' => 'site'], ...$fields, ...isset($fields['done_quantity']) ? ['files' => [$this->picture()]] : [], ...$more], $who);
    }

    /** @return list<string> "what quantity price", as the request keeps it */
    private function rowsOf(Change $change): array
    {
        return $change->lines()->get()->map(fn (ChangeLine $row) => trim("{$row->what} ".str_replace("\u{00A0}", ' ', qty($row->quantity)).' '.($row->sale_price === null ? 'unknown' : qty($row->sale_price))))->all();
    }

    private function page(string $url, User|string $who = 'foreman'): string
    {
        return $this->said($this->switchTo($who)->get($url)->assertOk());
    }

    /** Bought outside the estimate: asked for, ordered, and as much of it has come as is said. */
    private function extra(string $name, string $quantity, ?string $price = '3.5', ?string $came = null, array $more = []): ExtraMaterial
    {
        $order = $this->ordered(EstimateLine::firstOrFail(), $quantity, $price, ['movqe' => null, 'esas' => 'yox', 'name' => $name, 'unit' => 'ədəd', 'site_id' => $this->project->sites()->where('code', 'B01')->value('id'), 'extra_reason' => 'Qiymətə baxılsın', ...$more]);
        if ($came !== null) {
            $this->receive($order, $came);
        }

        return ExtraMaterial::where('name', $name)->sole();
    }

    // ---- the daily report

    /** The example of the task: 100 at 25 in the estimate, 80 and 25 accepted. The report says that 5 m² are too many, and the request that is opened from there has them already. */
    public function test_from_the_report_that_went_over_the_estimate(): void
    {
        $line = $this->line('1', '100', more: ['sale_price' => '25']);
        $this->signed(['amount' => '2500']);
        $this->approve($this->reported([[$line, '80']], daysAgo: 1));
        $report = $this->reported([[$line, '25']]);
        $url = route('reports.show', $report->id);
        // Until the manager has approved it, nobody asks the customer about it.
        $this->assertStringNotContainsString(self::BUTTON, $this->page($url));
        $this->approve($report)->assertSessionHasNoErrors();
        $page = $this->page($url);
        $this->assertStringContainsString('Smetadan artıq: 5 m² Artıq hissə ayrıca saxlanır, icra faizinə daxil olmur. '.self::BUTTON, $page);

        $source = "line:{$line->id}";
        $this->assertSame([
            'what' => 'B01-001 Dam örtüyü: smetada 100 m² var, amma daha çoxu lazımdır. Müqaviləyə 5 m² əlavə olunmalıdır.',
            'source' => $source, 'done_quantity' => '5', 'done_unit' => 'm²',
        ], $this->filledIn($source));
        $form = $this->switchTo('foreman')->get($this->form($source))->getContent();
        $this->assertStringContainsString('Sorğuya bu özü yazılacaq: B01-001 Dam örtüyü: +5 m².', $this->said($form));
        $this->assertDoesNotMatchRegularExpression('/125|\b25\b|AZN/u', preg_replace('~.*<main~s', '<main', $form));

        // Work that was done without consent has to be seen by whoever decides on it.
        $this->post(route('changes.create', $this->project->id), $this->changeForm(['source' => $source, 'done_quantity' => '5', 'done_unit' => 'm²']))->assertSessionHasErrors(['files' => 'Görülən işin fotosunu və ya ölçü sənədini əlavə edin.']);
        $change = $this->openedFrom($source);
        $this->assertSame(['volume 5 25'], $this->rowsOf($change));
        $this->assertSame('125.00', (string) (new ChangeSums($change))->amount());
        // From then on its number stands there, for the foreman and for everybody else.
        foreach (['foreman', 'manager', 'estimator', 'director'] as $who) {
            $page = $this->page($url, $who);
            $this->assertStringContainsString('Dəyişiklik № 1 Hesablanır', $page, $who);
            $this->assertStringNotContainsString(self::BUTTON, $page, $who);
        }
        $this->switchTo('manager')->get($this->form($source))->assertRedirect(route('changes.show', $change->id))->assertSessionHas('warning', 'Bu barədə dəyişiklik sorğusu artıq açılıb.');

        // Once it is in force, the estimate has these 5 m², and the page of the report does not say any more that they do not count.
        $this->changeApproved($change);
        $this->assertTrue((new Unagreed($this->project))->rows->isEmpty());
        $page = $this->page($url);
        $this->assertStringContainsString('Smetadan artıq: 5 m² Bu hissə indi smetanın həcminə sığır və icra faizinə daxildir.', $page);
        $this->assertStringNotContainsString('Dəyişiklik № 1', $page);
        $this->switchTo('foreman')->get($this->form($source))->assertRedirect(route('changes', $this->project->id))->assertSessionHas('warning', Source::GONE);
    }

    /** Between opening the form and sending it somebody has put a report right: the request has what is true then. */
    public function test_the_volume_is_counted_when_the_form_is_sent(): void
    {
        $line = $this->line('1', '100', more: ['sale_price' => '25']);
        $this->signed();
        $this->approve($this->reported([[$line, '105']], daysAgo: 1));
        $fields = $this->filledIn("line:{$line->id}");
        $this->approve($this->reported([[$line, '3,5']]))->assertSessionHasNoErrors();
        $change = $this->changeAsked([...$fields, 'asked_by' => 'site', 'files' => [$this->picture()]]);
        $this->assertSame(['volume 8,5 25'], $this->rowsOf($change));
        // What the person has written stays what the person has written.
        $this->assertSame('5.0000', $change->done_quantity);
        $this->changeEnded('withdraw', $change, 'Səhv')->assertSessionHas('success');

        // Nothing is beyond the estimate any more: what somebody has typed is not lost, and the estimator will see that there is nothing to count.
        $line->forceFill(['quantity' => '200'])->save();
        $change = $this->changeAsked([...$fields, 'asked_by' => 'site', 'files' => [$this->picture()]]);
        $this->assertSame([[], "line:{$line->id}"], [$this->rowsOf($change), $change->source]);
    }

    /** What was taken out of the estimate comes back whole, with the price that it had. */
    public function test_a_line_that_is_gone_comes_back(): void
    {
        [$gone, $free] = [$this->line('1', '40', more: ['sale_price' => '10']), $this->line('2', '10', more: ['sale_price' => null])];
        $this->signed();
        $this->approve($this->reported([[$gone, '30'], [$free, '12']], daysAgo: 1));
        $gone->forceFill(['removed_in' => $gone->estimate_id])->save();
        $this->assertSame('B01-001 Dam örtüyü smetadan çıxarılıb, amma bu iş lazımdır: müqaviləyə 30 m² qaytarılmalıdır.', $this->filledIn("line:{$gone->id}")['what']);
        $change = $this->openedFrom("line:{$gone->id}");
        $this->assertSame(['add 30 10'], $this->rowsOf($change));
        $this->assertSame($gone->id, $change->lines()->sole()->estimate_line_id);
        // A price that nobody knows is not made up: whoever counts it writes it.
        $this->assertSame(['volume 2 unknown'], $this->rowsOf($this->openedFrom("line:{$free->id}")));
    }

    /** 60 of 100 were done at 25, and the other 40 cost 27 now: they are a line of their own. Whoever has written 70 under the first one puts the report right and asks nobody. */
    public function test_what_belongs_to_the_line_that_goes_on_with_it(): void
    {
        $line = $this->line('1', '100', more: ['sale_price' => '25']);
        $this->signed();
        $this->approve($this->reported([[$line, '60']], daysAgo: 2));
        $this->changeInForce($line, null, '27');
        $part = EstimateLine::where('id', '>', $line->id)->sole();
        $this->assertSame(['60', '40'], [qty($line->refresh()->quantity), qty($part->quantity)]);
        $code = $part->load('site')->code();

        // The foreman chooses the line that he knows, and is told where to go on.
        $report = $this->report(more: ['work_date' => today()->subDay()->format('Y-m-d')]);
        $choice = $this->get(route('reports.work', [$report->id, 'movqe' => $line->id]))->assertOk();
        $this->assertStringContainsString("Bu mövqenin həcmi bitib, davamı {$code} . Görülən işi oraya yazın.", $this->said($choice));
        $choice->assertSee(route('reports.work', [$report->id, 'movqe' => $part->id]), false);
        $this->assertStringNotContainsString('həcmi bitib', $this->said($this->get(route('reports.work', [$report->id, 'movqe' => $part->id]))));
        $this->fill($report, [[$line, '10']]);
        $url = route('reports.show', $report->id);
        $page = $this->page($url);
        $this->assertStringContainsString("Bu mövqenin həcmi bitib, davamı {$code} . Artıq hissəni oraya yazın.", $page);
        $this->assertStringNotContainsString(self::BUTTON, $page);

        $this->post(route('reports.send', $report->id));
        $this->approve($report)->assertSessionHasNoErrors();
        foreach ([$url, route('changes', $this->project->id)] as $address) {
            $page = $this->page($address);
            $this->assertMatchesRegularExpression("/Hesabatı düzəldin ?: artıq hissəni {$code} mövqeyinə yazın\\./u", $page);
            $this->assertStringNotContainsString(self::BUTTON, $page);
            $this->assertStringNotContainsString('Sorğu aç', $page);
        }
        // From the list it is one press to that report, for whoever may read reports.
        $link = '<a href="'.$url.'">Hesabatı düzəldin</a>';
        foreach (['foreman' => 1, 'finance' => 0] as $who => $links) {
            $this->assertSame($links, substr_count($this->switchTo($who)->get(route('changes', $this->project->id))->getContent(), $link), $who);
        }
        // Whoever writes no reports reads what is wrong, and is not told to put it right.
        foreach (['finance' => [route('changes', $this->project->id)], 'estimator' => [route('changes', $this->project->id), $url]] as $who => $addresses) {
            foreach ($addresses as $address) {
                $page = $this->page($address, $who);
                $this->assertMatchesRegularExpression("/Hesabat düzəldilməlidir ?: artıq hissə {$code} mövqeyinə yazılmalıdır\\./u", $page, $who);
                $this->assertStringNotContainsString('Hesabatı düzəldin', $page, $who);
            }
        }
        $this->switchTo('foreman')->get($this->form("line:{$line->id}"))->assertRedirect(route('changes', $this->project->id))->assertSessionHas('warning', Source::GONE);

        // As soon as the other line is full as well, the customer has to be asked.
        $this->approve($this->reported([[$part, '40']]))->assertSessionHasNoErrors();
        $this->assertStringContainsString(self::BUTTON, $this->page($url));
        $this->assertSame(['volume 10 25'], $this->rowsOf($this->openedFrom("line:{$line->id}")));
    }

    /** A draft that puts a report right counts instead of it, and not beside it. */
    public function test_a_correction_is_told_where_the_rest_belongs(): void
    {
        $line = $this->line('1', '100', more: ['sale_price' => '25']);
        $this->signed();
        $this->approve($this->reported([[$line, '60']], daysAgo: 2));
        $this->changeInForce($line, null, '27');
        $part = EstimateLine::where('id', '>', $line->id)->sole();
        $wrong = $this->reported([[$line, '10'], [$part, '30']], daysAgo: 1);
        $this->approve($wrong)->assertSessionHasNoErrors();
        $this->switchTo('foreman')->post(route('reports.correct', $wrong->id), ['reason' => 'Mövqe səhvdir'])->assertSessionHasNoErrors();
        $new = $wrong->corrections()->sole();
        $this->assertStringContainsString("davamı {$part->load('site')->code()}", $this->page(route('reports.show', $new->id)));
        // With 40 it is full, and then nothing more belongs there.
        $this->fill($new, [[$part, '40']]);
        $this->assertStringNotContainsString('davamı', $this->page(route('reports.show', $new->id)));
    }

    /** Until it stands in a report nobody is paid for it. But whoever has read that 5 m² are too many has them there, and must not write them once more. */
    public function test_the_foreman_is_told_to_write_down_only_what_no_report_has(): void
    {
        [$line, $other] = [$this->line('1', '100'), $this->line('2', '50')];
        $this->signed();
        $this->approve($this->reported([[$line, '105'], [$other, '50']], daysAgo: 1))->assertSessionHasNoErrors();
        $told = fn (Change $change) => str_replace("\u{00A0}", ' ', Notice::where('type', 'change_result')->where('subject', $change->subject())->where('notifiable_id', $this->people['foreman']->id)->sole()->data['text']);
        $this->changeApproved($change = $this->openedFrom("line:{$line->id}"));
        $this->assertSame('Dəyişiklik № 1: Təsdiqlənib', $told($change));

        // Of 8 that are done here 3 are in a report that waits for the manager, and the other 5 in none.
        $this->reported([[$other, '3']]);
        $change = $this->changeRow($this->changeAsked(['done_quantity' => '8', 'done_unit' => 'm2', 'files' => [$this->picture()]]), $other, '20');
        $this->changeApproved($change);
        $this->assertSame('Dəyişiklik № 2: Təsdiqlənib. Artıq görülən iş (5 m2) gündəlik hesabatda hələ yoxdursa, yazılmalıdır', $told($change));

        // Two doors are not square metres.
        $change = $this->changeAsked(['done_quantity' => '2', 'done_unit' => 'ədəd', 'files' => [$this->picture()]]);
        $this->changeRow($change, $line, '10');
        $this->changeNew($change, 'Qapı', '2', '150', ['unit' => 'ədəd']);
        $this->changeApproved($change);
        $this->assertStringContainsString('(2 ədəd)', $told($change));
    }

    // ---- material outside the estimate

    public function test_from_a_material_that_the_estimate_does_not_have(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $extra = $this->extra('Ankraj', '40', '3.5', '30');
        $page = route('stock.item', [$this->project->id, $extra->ref()]);
        $this->assertStringContainsString('Bu material müqavilədə yoxdur', $this->page($page));
        // 30 have come and 10 are on their way.
        $this->assertSame(['what' => 'Smetada olmayan material lazımdır: Ankraj, 40 ədəd.', 'source' => "extra:{$extra->id}"], $this->filledIn("extra:{$extra->id}"));
        $form = $this->switchTo('foreman')->get($this->form("extra:{$extra->id}"))->getContent();
        $this->assertStringContainsString('Sorğuya bu özü yazılacaq: yeni mövqe: Ankraj, 40 ədəd.', $this->said($form));
        // What the site has written about it is for the company.
        $this->assertStringNotContainsString('Qiymətə baxılsın', $form);
        $this->assertStringNotContainsString('3,5', $form);

        // As much of it as is used up is work that was done.
        $this->switchTo('estimator')->post(route('extras.approve', $extra->id));
        $this->useOnSite($extra, '12');
        $this->assertSame(['12', 'ədəd'], array_values(array_intersect_key($this->filledIn("extra:{$extra->id}"), ['done_quantity' => 0, 'done_unit' => 0])));
        $change = $this->openedFrom("extra:{$extra->id}");
        $row = $change->lines()->sole();
        $this->assertSame(['add', 'Ankraj', '40.0000', 'ədəd', 'material', $extra->id, $line->site_id, $line->estimate_id, null, null, '3.5000', null],
            array_values($row->only(['what', 'name', 'quantity', 'unit', 'kind', 'extra_material_id', 'site_id', 'estimate_id', 'section', 'sale_price', 'purchase_price', 'labor_price'])));
        $this->assertStringContainsString('Dəyişiklik № 1 Hesablanır', $this->page($page));
        $this->assertStringNotContainsString('Dəyişiklik № 1', $this->page($page, 'storekeeper'));
        $this->assertStringNotContainsString(self::BUTTON, $this->page($page, 'storekeeper'));

        // In force it is a line of the estimate, and there is nothing to ask any more.
        app(Changes::class)->put($change, $this->people['estimator'], $row, ['section' => 'Dam işləri', 'sale_price' => '6'], fn () => null);
        $this->changeApproved($change);
        $this->assertStringNotContainsString('Müqavilə dəyişikliyi', $this->page($page));
        $this->get($this->form("extra:{$extra->id}"))->assertSessionHas('warning', Source::GONE);
    }

    /** Nothing has come yet, or it is not even ordered: then it is what somebody wants to have. A detail of a material of the estimate is paid for with that one. */
    public function test_a_material_that_has_not_come_yet(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $ordered = $this->extra('Kabel', '7', '2');
        $this->assertSame(['2.0000', '7.0000'], array_values($this->openedFrom("extra:{$ordered->id}")->lines()->sole()->only(['purchase_price', 'quantity'])));
        $words = ['movqe' => null, 'unit' => 'ədəd', 'site_id' => $line->site_id, 'extra_reason' => 'Lazımdır'];
        $this->ask($line, '5', [...$words, 'esas' => 'yox', 'name' => 'Vint']);
        $this->assertSame('Smetada olmayan material lazımdır: Vint, 5 ədəd.', $this->filledIn('extra:'.ExtraMaterial::where('name', 'Vint')->value('id'))['what']);
        $this->ask($line, '6', [...$words, 'esas' => $line->ref(), 'name' => 'Dirsək']);
        $detail = ExtraMaterial::where('name', 'Dirsək')->sole();
        $this->get($this->form("extra:{$detail->id}"))->assertSessionHas('warning', Source::GONE);
        $this->assertStringNotContainsString('Müqavilə dəyişikliyi', $this->page(route('stock.item', [$this->project->id, $detail->ref()])));
        // Nobody is told what somebody else has only begun to write down.
        $this->ask($line, '8', [...$words, 'esas' => 'yox', 'name' => 'Sirr'], send: false);
        $this->switchTo('manager')->get($this->form('extra:'.ExtraMaterial::where('name', 'Sirr')->value('id')))->assertSessionHas('warning', Source::GONE);
    }

    // ---- drawings and visits

    public function test_from_a_difference_with_the_drawings(): void
    {
        $line = $this->line('1', '100', more: ['sale_price' => '25']);
        $this->signed();
        $drawing = $this->drawing();
        $this->volume($drawing, $line, '140');
        $page = route('gaps.show', [$this->project->id, "s{$line->id}"]);
        // Until somebody has decided who pays for it, there is nothing to ask the customer.
        $this->assertStringNotContainsString(self::BUTTON, $this->page($page, 'estimator'));
        $this->decideGap($this->gap($line), 'included');
        $this->assertStringNotContainsString(self::BUTTON, $this->page($page, 'estimator'));
        $this->decideGap($this->gap($line), 'extra', ['comment' => 'Alış qiyməti 12'])->assertSessionHasNoErrors();
        $this->assertStringContainsString(self::BUTTON, $this->page($page, 'estimator'));
        $fields = $this->filledIn("gap:s{$line->id}", 'estimator');
        $this->assertStringStartsWith('B01-001 Dam örtüyü. Smetada 100 m², cizgidə 140 m². AR-12 Dam planı', $fields['what']);
        $this->assertStringNotContainsString('Alış', $fields['what']);
        $this->assertSame(['designer', "gap:s{$line->id}"], [$fields['asked_by'], $fields['source']]);
        $change = $this->openedFrom("gap:s{$line->id}", 'estimator');
        $this->assertSame(['volume 40 25'], $this->rowsOf($change));
        $this->assertStringContainsString('Dəyişiklik № 1 Hesablanır', $this->page($page, 'estimator'));

        // In force: 140 stand in the estimate, and there is no difference any more. The page still says how it was agreed to.
        $this->changeApproved($change);
        $this->assertStringContainsString('Dəyişiklik № 1 Təsdiqlənib', $this->page($page, 'estimator'));
        // A new sheet with 150 is another question, and once that is decided another request.
        $this->volume($drawing, $line, '10');
        $this->decideGap($this->gap($line), 'extra')->assertSessionHasNoErrors();
        $this->travel(1)->minutes();
        $this->decideGap($this->gap($line), 'extra', ['comment' => 'Yeni vərəq'])->assertSessionHasNoErrors();
        $this->assertStringContainsString(self::BUTTON, $this->page($page, 'estimator'));
        $this->assertSame(['volume 10 25'], $this->rowsOf($this->openedFrom("gap:s{$line->id}", 'estimator')));
    }

    /** What the drawings have and the estimate has not is a new line, made of the material that was ordered for it. */
    public function test_from_something_that_only_the_drawings_have(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $volume = $this->volume($this->drawing(), 'Membran', '80');
        $this->decideGap($gap = $this->gap($volume), 'extra')->assertSessionHasNoErrors();
        $this->orderFrom($gap)->assertSessionHasNoErrors();
        $this->buyAll();
        $extra = ExtraMaterial::sole();
        // Asked from the page of the material it is the same request.
        $this->assertSame("gap:{$gap->ref}", $this->filledIn("extra:{$extra->id}")['source']);
        $change = $this->openedFrom("gap:{$gap->ref}", 'manager');
        $row = $change->lines()->sole();
        // The order says what it costs.
        $this->assertSame(['add', 'Membran', '80.0000', 'm²', 'both', $extra->id, null, '10.0000'], array_values($row->only(['what', 'name', 'quantity', 'unit', 'kind', 'extra_material_id', 'sale_price', 'purchase_price'])));
        foreach ([route('gaps.show', [$this->project->id, $gap->ref]), route('stock.item', [$this->project->id, $extra->ref()])] as $page) {
            $this->assertStringContainsString('Dəyişiklik № 1 Hesablanır', $this->page($page, 'manager'));
        }
        app(Changes::class)->put($change, $this->people['estimator'], $row, ['section' => 'Dam işləri', 'sale_price' => '30'], fn () => null);
        $this->changeApproved($change);
        $this->assertSame('none', $this->gap($volume)->kind);
        $this->assertSame([], (new Unagreed($this->project))->rows->all());
    }

    public function test_from_work_that_was_found_on_the_site(): void
    {
        $this->line('1', '100');
        $this->signed();
        $found = $this->volume($this->visit()->drawing, 'Köhnə hasarın sökülməsi', '30', ['place' => 'Həyət']);
        $this->decideGap($gap = $this->gap($found), 'extra')->assertSessionHasNoErrors();
        $fields = $this->filledIn($source = "gap:{$gap->ref}", 'manager');
        $this->assertStringStartsWith('B01 Köhnə hasarın sökülməsi. Smetada yoxdur, baxışda 30 m².', $fields['what']);
        $this->assertSame('own', $fields['asked_by']);
        $change = $this->openedFrom($source, 'manager');
        $row = $change->lines()->sole();
        $this->assertSame(['work', null, '30.0000'], array_values($row->only(['kind', 'extra_material_id', 'quantity'])));
        app(Changes::class)->put($change, $this->people['estimator'], $row, ['section' => 'Hazırlıq', 'sale_price' => '4'], fn () => null);
        $this->changeApproved($change);
        // The work on the site is not called like the line that has come of it. The request that is in force has answered the question all the same.
        $page = $this->page(route('gaps.show', [$this->project->id, $gap->ref]), 'manager');
        $this->assertStringContainsString('Dəyişiklik № 1 Təsdiqlənib', $page);
        $this->assertStringNotContainsString(self::BUTTON, $page);
        $this->get($this->form($source))->assertRedirect(route('changes.show', $change->id));
    }

    // ---- what the customer has chosen, and the days

    public function test_from_what_the_customer_has_chosen(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $this->represent('customer');
        $approval = $this->sendToCustomer($this->askCustomer($line, '100'));
        $page = route('approvals.show', $approval->id);
        $this->assertStringNotContainsString(self::BUTTON, $this->page($page, 'manager'));
        $this->customerSays($approval)->assertSessionHasNoErrors();
        $this->assertStringContainsString(self::BUTTON, $this->page($page, 'manager'));
        $fields = $this->filledIn("approval:{$approval->id}", 'manager');
        $this->assertStringContainsString('Kafel', $fields['what']);
        $this->assertStringContainsString("({$approval->title()})", $fields['what']);
        $this->assertStringContainsString('Mövqe: B01-001 Dam örtüyü', $fields['what']);
        $this->assertSame('letter', $fields['asked_by']);
        // Which price is another one, and how much it is, nobody has said yet.
        $change = $this->openedFrom("approval:{$approval->id}", 'manager');
        $this->assertSame([], $this->rowsOf($change));
        $this->assertStringContainsString('Dəyişiklik № 1 Hesablanır', $this->page($page, 'manager'));
        $this->assertStringNotContainsString('Dəyişiklik № 1', $this->page($page, 'buyer'));

        // Somebody who wants something else says so in his own words. Whoever refuses it changes nothing.
        $second = $this->sendToCustomer($this->askCustomer($other = $this->line('2', '50'), '50'));
        $this->customerSays($second, 'changes', ['comment' => 'Mərmər istəyirik'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Mərmər istəyirik', $this->filledIn("approval:{$second->id}", 'manager')['what']);
        $third = $this->sendToCustomer($this->askCustomer($this->line('3', '50'), '50'));
        $this->customerSays($third, 'refused', ['comment' => 'Lazım deyil'])->assertSessionHasNoErrors();
        $this->switchTo('manager')->get($this->form("approval:{$third->id}"))->assertSessionHas('warning', Source::GONE);

        // One answer about two positions: the form names both.
        [$fourth, $fifth] = [$this->line('4', '50'), $this->line('5', '20')];
        $both = $this->sendToCustomer($this->askCustomer($fourth, '50', ['lines' => [$fifth->ref() => ['on' => '1', 'quantity' => '20']]]));
        $this->customerSays($both)->assertSessionHasNoErrors();
        $this->assertStringContainsString('Mövqe: B01-004 Dam örtüyü, B01-005 Dam örtüyü', $this->filledIn("approval:{$both->id}", 'manager')['what']);
    }

    /** The contract ends on 30.06.2027, a Wednesday, and the works on 12.07.2027, a Monday: ten working days later. */
    public function test_from_a_schedule_that_ends_after_the_contract(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $this->planned($line, '100', '2027-06-01', '2027-06-30');
        $page = route('schedule.review', $this->project->id);
        $this->assertStringNotContainsString(self::BUTTON, $this->page($page, 'manager'));
        $this->switchTo('manager')->get($this->form('schedule'))->assertSessionHas('warning', Source::GONE);
        $this->approveSchedule()->assertSessionHasNoErrors();
        $this->planned($this->line('2', '100'), '100', '2027-07-01', '2027-07-12');
        $this->assertStringContainsString('ayrıca razılaşdırın. '.self::BUTTON, $this->page($page, 'manager'));
        $this->assertSame(['what' => 'İşlər müqavilənin müddətindən gec bitir: müqavilə üzrə son gün 30.06.2027, iş qrafiki üzrə 12.07.2027.', 'source' => 'schedule', 'asked_by' => 'own'], $this->filledIn('schedule', 'manager'));
        $this->assertStringContainsString('Sorğuya bu özü yazılacaq: müqavilənin müddəti: +10 iş günü.', $this->said($this->get($this->form('schedule'))));
        // Whoever plans no days cannot ask for them from here.
        $this->switchTo('foreman')->get($this->form('schedule'))->assertSessionHas('warning', Source::GONE);
        $change = $this->openedFrom('schedule', 'manager');
        $this->assertSame([10, 'İş qrafiki üzrə işlər 12.07.2027 tarixində bitir'], [$change->days, $change->days_reason]);
        $this->assertStringContainsString('Dəyişiklik № 1 Hesablanır', $this->page($page, 'manager'));
        $this->changeApproved($change);
        $this->assertSame('12.07.2027', $this->project->refresh()->contract->endsOn()->format('d.m.Y'));
        $this->assertStringNotContainsString(self::BUTTON, $this->page($page, 'manager'));
    }

    // ---- known already, and nothing to ask

    /** Somebody has opened it with the button on the list and written the line into it: from the other pages it is the same request. */
    public function test_a_request_is_known_by_what_it_says(): void
    {
        [$line, $other] = [$this->line('1', '100'), $this->line('2', '50')];
        $this->signed();
        $report = $this->reported([[$line, '105'], [$other, '51']]);
        $this->approve($report)->assertSessionHasNoErrors();
        $this->volume($this->drawing(), $line, '103');
        $this->decideGap($this->gap($line), 'extra')->assertSessionHasNoErrors();
        $this->changeRow($change = $this->changeAsked(), $line, '5');
        $page = $this->page(route('reports.show', $report->id));
        // The other line is nobody's business yet.
        $this->assertSame([1, 1], [substr_count($page, 'Dəyişiklik № 1 Hesablanır'), substr_count($page, self::BUTTON)]);
        $this->assertStringContainsString('Dəyişiklik № 1 Hesablanır', $this->page(route('gaps.show', [$this->project->id, "s{$line->id}"]), 'manager'));
        $this->get($this->form("line:{$line->id}"))->assertRedirect(route('changes.show', $change->id));
        // Somebody has had the form open since before that.
        $late = fn (array $more = []) => $this->post(route('changes.create', $this->project->id), $this->changeForm(['source' => "line:{$line->id}", 'what' => 'Sütun 5 m² artıqdır', ...$more]))->assertRedirect(route('changes.show', $change->id));
        // What they wrote stands in the answer, and what can be done with it: not everybody may write into the request of another one.
        $late()->assertSessionHas('warning', 'Bu barədə sorğunu başqa əməkdaş artıq açıb. Yazdığınız saxlanılmadı: “Sütun 5 m² artıqdır”. Lazımdırsa, onu burada əlavə edin.');
        $late(['files' => [$this->picture()]])->assertSessionHas('warning', 'Bu barədə sorğunu başqa əməkdaş artıq açıb. Yazdığınız saxlanılmadı: “Sütun 5 m² artıqdır”. Lazımdırsa, onu və seçdiyiniz faylları burada əlavə edin.');
        $this->people['second'] = $this->person('second', [Role::Foreman]);
        $this->people['second']->memberProjects()->attach($this->project);
        $this->switchTo('second');
        $late()->assertSessionHas('warning', "Bu barədə sorğunu başqa əməkdaş artıq açıb. Yazdığınız saxlanılmadı: “Sütun 5 m² artıqdır”. Lazımdırsa, bunu {$this->people['foreman']->full_name} adlı əməkdaşa deyin.");
        $this->switchTo('foreman');
        $late()->assertSessionHas('warning', 'Bu barədə sorğunu siz artıq açmısınız. Yazdığınız saxlanılmadı: “Sütun 5 m² artıqdır”. Lazımdırsa, onu burada əlavə edin.');
        // Handed on, it is the manager's: not even the foreman who has opened it can change its words now.
        $this->changeCounted($change);
        $this->changeForwarded($change);
        foreach (['second' => 'başqa əməkdaş artıq açıb', 'foreman' => 'siz artıq açmısınız'] as $who => $opened) {
            $this->switchTo($who);
            $late()->assertSessionHas('warning', "Bu barədə sorğunu {$opened}. Yazdığınız saxlanılmadı: “Sütun 5 m² artıqdır”. Lazımdırsa, bunu layihə rəhbərinə deyin.");
        }
        $this->changeSent($change);
        $this->switchTo('manager');
        $late()->assertSessionHas('warning', 'Bu barədə sorğunu başqa əməkdaş artıq açıb. Yazdığınız saxlanılmadı: “Sütun 5 m² artıqdır”. Lazımdırsa, “Yenidən hesabla” düyməsini basın və orada əlavə edin.');
        $this->assertStringContainsString('Yenidən hesabla', $this->said($this->get(route('changes.show', $change->id))->assertOk()));
        $this->assertSame([1, 0], [Change::count(), $change->attachments()->count()]);
        // Taken back, it stands in nobody's way.
        $this->changeEnded('withdraw', $change)->assertSessionHas('success');
        $this->assertSame(2, substr_count($this->page(route('reports.show', $report->id)), self::BUTTON));
    }

    public function test_the_same_form_sent_twice_is_one_request(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $this->approve($this->reported([[$line, '105']]))->assertSessionHasNoErrors();
        $form = $this->changeForm(['source' => "line:{$line->id}"]);
        $this->switchTo('foreman')->post($url = route('changes.create', $this->project->id), $form)->assertSessionHas('success');
        $this->post($url, $form)->assertRedirect(route('changes.show', Change::sole()->id))->assertSessionHas('warning', 'Bu sorğu artıq göndərilib, təkrar yazılmadı.');
        $this->assertSame(['volume 5 22'], $this->rowsOf(Change::sole()));
    }

    /** An old page, a line of another project, or something that is no reason at all. */
    public function test_there_is_nothing_to_ask_about(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $other = $this->makeProject('Başqa');
        $foreign = $this->line('1', '10', project: $other);
        $this->approve($this->reported([[$line, '90']]))->assertSessionHasNoErrors();
        $theirs = DailyReport::create(['project_id' => $other->id, 'site_id' => $foreign->site_id, 'user_id' => $this->people['foreman']->id, 'work_date' => today(), 'weather' => 'clear', 'workers' => 1, 'form_key' => $this->key()]);
        $theirs->works()->create(['estimate_line_id' => $foreign->id, 'quantity' => '10', 'extra_quantity' => '5']);
        $theirs->forceFill(['status' => 'approved'])->save();
        foreach (["line:{$line->id}", "line:{$foreign->id}", 'line:999999', 'line:', 'line:c5', 'line:12345678901234567890', 'extra:1', 'extra:x', 'gap:c1', 'gap:s1', 'gap:', 'gap:7', 'approval:1', 'schedule', 'file', 'nəsə', ':', "line:1'"] as $source) {
            $this->switchTo('manager')->get($this->form($source))->assertRedirect(route('changes', $this->project->id))->assertSessionHas('warning', Source::GONE);
        }
        $this->get(route('changes.create', [$this->project->id, 'menbe' => ['line:1']]));
        $this->get(route('changes.create', $this->project->id))->assertOk();
    }

    /** Whoever may not ask reads no button, and there is none without a contract or in a project that is closed. */
    public function test_who_is_offered_to_ask(): void
    {
        $line = $this->line('1', '100');
        $report = $this->reported([[$line, '105']]);
        $this->approve($report)->assertSessionHasNoErrors();
        $extra = $this->extra('Ankraj', '40', '3.5', '40');
        $this->volume($this->drawing(), $line, '140');
        $this->decideGap($this->gap($line), 'extra')->assertSessionHasNoErrors();
        $pages = ['report' => route('reports.show', $report->id), 'stock' => route('stock.item', [$this->project->id, $extra->ref()]), 'gap' => route('gaps.show', [$this->project->id, "s{$line->id}"])];
        foreach ($pages as $page) {
            $this->assertStringNotContainsString(self::BUTTON, $this->page($page, 'director'));
        }
        $this->switchTo('manager')->get($this->form("line:{$line->id}"))->assertRedirect(route('changes', $this->project->id));
        $this->signed();
        foreach (['director' => ['report', 'stock', 'gap'], 'manager' => ['report', 'stock', 'gap'], 'estimator' => ['report', 'stock', 'gap'], 'foreman' => ['report', 'stock'], 'buyer' => [], 'storekeeper' => [], 'finance' => []] as $who => $seen) {
            foreach ($pages as $name => $page) {
                $answer = $this->switchTo($who)->get($page);
                $this->assertSame(in_array($name, $seen, true), $answer->isOk() && str_contains($this->said($answer), self::BUTTON), "{$who}: {$name}");
            }
        }
        $this->switchTo('finance')->get($this->form("line:{$line->id}"))->assertForbidden();
        $this->closeProject()->assertSessionHasNoErrors();
        foreach ($pages as $page) {
            $this->assertStringNotContainsString(self::BUTTON, $this->page($page, 'director'));
        }
    }
}
