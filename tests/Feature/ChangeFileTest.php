<?php

namespace Tests\Feature;

use App\Models\Change;
use App\Models\ChangeLine;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ImportDraft;
use App\Models\LogEntry;
use App\Models\Notice;
use App\Support\Change\Changes;
use App\Support\Estimate\Estimates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\MakesWorkbook;
use Tests\TestCase;

/** Step 21: after the contract a corrected estimate file changes no volume, no line and no sale price by itself. It opens a request, and the approval of that changes them. */
class ChangeFileTest extends TestCase
{
    use BuildsProject, ChecksChanges, MakesWorkbook, RefreshDatabase;

    private const GUTTER = ['unit' => 'm', 'sale_price' => '8', 'purchase_price' => '4', 'labor_price' => '1'];

    private const ABOUT = ['what' => 'Sifarişçi yeni smeta göndərib', 'asked_by' => 'letter'];

    private Estimate $estimate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->estimate = $this->project->estimates()->sole();
    }

    private function url(?Estimate $estimate = null): string
    {
        return route('estimates.compare', ($estimate ?? $this->estimate)->id);
    }

    /** Loads the file and returns what the comparison says. @param list<array> $rows */
    private function compared(array $rows, ?Estimate $estimate = null): string
    {
        $estimate ??= $this->estimate;
        $this->switchTo('estimator')->post(route('estimates.renew', $estimate->id), ['file' => $this->workbook($rows, $estimate->number)])->assertSessionHasNoErrors()->assertRedirect($this->url($estimate));

        return $this->said($this->get($this->url($estimate))->assertOk());
    }

    /** One list of the comparison: deyisen, qiymet, nomre, yeni, qayidan, cixan or qalan. */
    private function listed(string $list): string
    {
        return $this->said(explode('</section>', explode("<section id=\"{$list}\"", $this->get($this->url())->assertOk()->getContent(), 2)[1] ?? '', 2)[0]);
    }

    /** One of the buttons under the comparison, as it is shown now. */
    private function press(string $action, array $more = []): TestResponse
    {
        return $this->from($this->url())->post($this->url(), ['action' => $action, 'version' => $this->versionOf($this->url()), 'form_key' => $this->key(), ...$action === 'change' ? self::ABOUT : [], ...$more]);
    }

    /** From the file to the request. @param list<array> $rows */
    private function asked(array $rows): Change
    {
        $this->compared($rows);
        $answer = $this->press('change')->assertSessionHasNoErrors()->assertSessionHas('success');
        $change = Change::latest('id')->firstOrFail();
        $answer->assertRedirect(route('changes.show', $change->id));

        return $change;
    }

    /** @return list<string> "volume Dam örtüyü 20 at 22", in the order in which they were written */
    private function rows(Change $change): array
    {
        return $change->lines()->with(['estimateLine', 'site'])->get()->map(fn (ChangeLine $row) => "{$row->what} {$row->about()->name} ".qty($row->quantity).' at '.($row->sale_price === null ? 'unknown' : qty($row->sale_price)))->all();
    }

    /** @return array<string, string> code => "quantity at price" of the lines that are in the estimate now */
    private function present(): array
    {
        return $this->estimate->lines()->with('site')->get()->mapWithKeys(fn (EstimateLine $line) => [$line->code() => qty($line->quantity).' at '.qty($line->sale_price)])->all();
    }

    /** 120 m² instead of 100 by 22, and a new line: 10 m by 8. */
    public function test_other_volumes_and_a_new_line_ask_for_a_change_and_make_no_version(): void
    {
        $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $rows = [$this->row('1', 'Dam örtüyü', '120'), $this->row('2', 'Novça', '10', self::GUTTER)];

        $page = $this->compared($rows);
        $this->assertStringContainsString('Müqavilə var: həcmlər, mövqelər və satış qiymətləri yalnız təsdiqlənmiş dəyişikliklə dəyişir.', $page);
        $this->assertStringContainsString('Müqavilənin məbləği, indi 2 200,00 AZN Dəyişiklik təsdiqlənsə 2 720,00 AZN Fərq +520,00 AZN', $page);
        $this->assertStringContainsString('Dəyişiklik sorğusu aç', $page);
        $this->assertStringNotContainsString('kimi saxla', $page);
        $this->assertSame(1, substr_count($this->get($this->url())->getContent(), 'class="btn"'), 'There is one thing to do.');

        // Not even with the button of an old page.
        $this->press('save')->assertRedirect($this->url())->assertSessionHasErrors(['project' => Estimate::AGREED.' “Dəyişiklik sorğusu aç” düyməsini basın.']);
        $this->assertSame([1, ['B01-001' => '100 at 22'], 0], [$this->estimate->refresh()->version, $this->present(), Change::count()]);

        $key = $this->key();
        $mark = $this->versionOf($this->url());
        $this->press('change', ['form_key' => $key])->assertSessionHas('success', 'Dəyişiklik sorğusu açıldı: fayldan 2 mövqe götürülüb. İndi onu yoxlayın.');
        $change = Change::sole();
        $this->assertSame([['volume Dam örtüyü 20 at 22', 'add Novça 10 at 8'], 'counting', 'letter', "file:{$this->estimate->id}"], [$this->rows($change), $change->status, $change->asked_by, $change->source]);
        // What a new line costs came with the file, and whoever loads it may see that.
        $this->assertSame(['Dam işləri', 'm', 'both', '4.0000', '1.0000'], array_values($change->lines()->where('what', 'add')->sole()->only(['section', 'unit', 'kind', 'purchase_price', 'labor_price'])));
        // Nothing has happened to the estimate, and the file has gone.
        $this->assertSame([1, ['B01-001' => '100 at 22'], 0, []], [$this->estimate->refresh()->version, $this->present(), ImportDraft::count(), Storage::allFiles('drafts')]);
        $this->assertStringContainsString('2 200,00 AZN 2 720,00 AZN +520,00 AZN', $this->said($this->get(route('changes.show', $change->id))->assertOk()));
        $this->assertSame([$this->people['manager']->id], Notice::where('type', 'change')->pluck('notifiable_id')->all());
        // No prices in the journal: those who may not see them read it too.
        $this->assertSame(['Dəyişiklik № 1 yazıldı: Sifarişçi yeni smeta göndərib', 'Dəyişiklik № 1: smeta S-1 faylından 2 mövqe götürüldü'], LogEntry::latest('id')->take(2)->pluck('text')->reverse()->values()->all());

        // The second press comes back to the same request.
        $this->post($this->url(), ['action' => 'change', 'version' => $mark, 'form_key' => $key, ...self::ABOUT])->assertRedirect(route('changes.show', $change->id))->assertSessionHas('warning', 'Bu sorğu artıq açılıb, təkrar yazılmadı.');
        $this->assertSame(1, Change::count());

        $this->changeApproved($change);
        $this->assertSame([['B01-001' => '120 at 22', 'B01-002' => '10 at 8'], '2720.00', 2], [$this->present(), (string) $this->project->refresh()->contract->sum(), $this->estimate->refresh()->version]);
        $this->assertStringContainsString('Bu fayl smetada heç nəyi dəyişmir', $this->compared($rows));
    }

    /** The reason why the contract differs belongs to the estimates of its own day. Their present sum stands beside it and is another one. */
    public function test_the_contract_tells_the_estimates_of_its_day_from_the_present_ones(): void
    {
        $this->line('1', '100');
        $this->signed(['amount' => '2300', 'difference_reason' => 'Nəqliyyat']);
        $this->changeApproved($this->changeFromFile([$this->row('1', 'Dam örtüyü', '120'), $this->row('2', 'Novça', '10', self::GUTTER)]));
        $says = fn (string $route) => $this->said($this->switchTo('director')->get(route($route, $this->project->id))->assertOk());
        $page = $says('contracts.show');
        $this->assertStringContainsString('Smetaların cəmi, indi 2 720,00 AZN', $page);
        $this->assertStringContainsString('Smetaların cəmi (müqavilə günü): 2 200,00 AZN. Fərq: +100,00 AZN. Səbəb: Nəqliyyat', $page);
        $this->assertStringContainsString('Layihənin smetaları (müqavilə günü): 2 200,00 AZN', $says('contracts.edit'));
    }

    /** Names, numbers, purchase and labour are for the company alone. */
    public function test_what_does_not_concern_the_contract_is_a_version_as_before(): void
    {
        [$roof, $gutter] = [$this->line('1', '100'), $this->line('2', '50', more: ['name' => 'Novça', 'unit' => 'm'])];
        $this->signed(['amount' => '3300']);
        $page = $this->compared([$this->row('1', 'Dam örtüyü', '100', ['sale_price' => '30', 'purchase_price' => '13']), $this->row('2', 'Novça', '50', ['unit' => 'm'])]);
        $this->assertStringContainsString('Versiya 2 kimi saxla', $page);
        $this->assertStringNotContainsString('Dəyişiklik sorğusu aç', $page);
        $this->press('save')->assertSessionHasNoErrors()->assertRedirect(route('estimates.show', $this->estimate->id));
        $this->assertSame([2, '22.0000', '13.0000'], [$this->estimate->refresh()->version, ...array_values($roof->refresh()->only(['sale_price', 'purchase_price']))]);

        // Another number, another mark, another section and another price of the work.
        $this->compared([$this->row('7', 'Dam örtüyü', '100', ['labor_price' => '6']), $this->row('2', 'Novça', '50', ['unit' => 'm', 'section' => 'Fasad', 'spec' => 'RAL 7024'])]);
        $this->press('save')->assertSessionHasNoErrors();
        $this->assertSame([3, '7', '6.0000', 'Fasad', 'RAL 7024'], [$this->estimate->refresh()->version, ...array_values($roof->refresh()->only(['seq', 'labor_price'])), ...array_values($gutter->refresh()->only(['section', 'spec']))]);
        // Another name is a line that is gone and a new one, until somebody says that it is the same.
        $rows = [$this->row('7', 'Metal dam örtüyü', '100'), $this->row('2', 'Novça', '50', ['unit' => 'm', 'section' => 'Fasad', 'spec' => 'RAL 7024'])];
        $this->assertStringContainsString('Dəyişiklik sorğusu aç', $this->compared($rows));
        $this->press('link', ['links' => [0 => $roof->id]])->assertSessionHas('success');
        $this->assertStringContainsString('Versiya 4 kimi saxla', $this->said($this->get($this->url())));
        $this->press('save')->assertSessionHasNoErrors();
        $this->assertSame(['Metal dam örtüyü', 4, 0], [$roof->refresh()->name, $this->estimate->refresh()->version, Change::count()]);
        $this->assertSame('3300.00', (string) $this->project->refresh()->contract->sum());
    }

    /** The rest of the file is said to be left out, and the same file brings it once the request is in force. */
    public function test_only_what_concerns_the_contract_is_taken_from_the_file(): void
    {
        $roof = $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $rows = [$this->row('5', 'Dam örtüyü', '120', ['sale_price' => '30', 'purchase_price' => '13', 'note' => 'Yeni rəng'])];
        $rest = 'Fayldakı başqa adlar, nömrələr, alış və işçilik qiymətləri sorğuya düşmür. Dəyişiklik təsdiqlənəndən sonra həmin faylı yenidən yükləyin: onda onlar yeni versiya kimi saxlanılacaq.';
        $this->assertStringContainsString($rest, $this->compared($rows));
        $this->press('change')->assertSessionHasNoErrors();
        $change = Change::sole();
        $this->assertSame(['volume Dam örtüyü 20 at 22'], $this->rows($change));
        $this->changeApproved($change);
        $this->assertSame(['1', '120.0000', '22.0000', '12.0000', null], array_values($roof->refresh()->only(['seq', 'quantity', 'sale_price', 'purchase_price', 'note'])));

        $this->assertStringContainsString('Versiya 3 kimi saxla', $this->compared($rows));
        $this->press('save')->assertSessionHasNoErrors();
        $this->assertSame(['5', '120.0000', '22.0000', '13.0000', 'Yeni rəng'], array_values($roof->refresh()->only(['seq', 'quantity', 'sale_price', 'purchase_price', 'note'])));

        // Where nothing else differs, nothing is said about it.
        $this->assertStringNotContainsString('sorğuya düşmür', $this->compared([$this->row('5', 'Dam örtüyü', '130', ['purchase_price' => '13', 'note' => 'Yeni rəng'])]));
    }

    /** A line that the file does not have leaves the estimate, unless something is done on it: then it goes down to that. */
    public function test_a_line_that_is_missing_goes_as_far_as_the_work_allows(): void
    {
        $more = fn (string $name) => ['name' => $name];
        [$roof, $free, $begun, $done, $used] = [$this->line('1', '100'), $this->line('2', '100', more: $more('Suvaq')), $this->line('3', '100', more: $more('Boya')), $this->line('4', '100', more: $more('Kafel')), $this->line('5', '100', more: $more('Laminat'))];
        $this->signed(['amount' => '11000']);
        $this->approve($this->reported([[$begun, '40'], [$done, '100']]))->assertSessionHasNoErrors();
        $this->reported([[$begun, '20']], daysAgo: 1);
        $this->useOnSite($used, '30');

        $page = $this->compared([$this->row('1', 'Dam örtüyü', '100')]);
        // 100 × 22, 40 × 22 and 70 × 22 less
        $this->assertStringContainsString('Müqavilənin məbləği, indi 11 000,00 AZN Dəyişiklik təsdiqlənsə 6 380,00 AZN Fərq -4 620,00 AZN', $page);
        $list = $this->listed('cixan');
        foreach (['B01-002 Suvaq Dam işləri 100 m² yoxdur Smetadan çıxır', 'B01-003 Boya Dam işləri 100 m² görülən iş Azalır: 100 → 60 m². Bu qədər iş görülüb və ya material işlədilib', 'Azalır: 100 → 30 m²'] as $text) {
            $this->assertStringContainsString($text, $list);
        }
        $this->assertStringNotContainsString('Kafel', $list);
        $this->assertStringContainsString('hamısı görülüb və ya materialı işlədilib, ona görə smetada olduğu kimi qalır. Kod Ad Miqdar Əməliyyatlar B01-004 Kafel Dam işləri 100 m² görülən iş', $this->listed('qalan'));
        $this->press('change')->assertSessionHasNoErrors();
        $change = Change::sole();
        $this->assertSame(['remove Suvaq -100 at 22', 'volume Boya -40 at 22', 'volume Laminat -70 at 22'], $this->rows($change));
        $this->changeApproved($change);
        $this->assertSame(['B01-001' => '100 at 22', 'B01-003' => '60 at 22', 'B01-004' => '100 at 22', 'B01-005' => '30 at 22'], $this->present());

        // Now nothing of these lines can go, so the file says nothing new.
        $page = $this->compared([$this->row('1', 'Dam örtüyü', '100')]);
        $this->assertStringContainsString('Bu fayl smetada heç nəyi dəyişmir', $page);
        $this->assertStringContainsString('Smetada qalan mövqelər: 3', $page);
        $this->assertStringNotContainsString('Dəyişiklik sorğusu aç', $page);
        $this->press('change')->assertSessionHasErrors('project');
        $this->assertSame(1, Change::count());
    }

    /** The file of the customer knows nothing of what is done. Nobody has to write that into it: the next version keeps it. */
    public function test_a_version_keeps_what_is_done_although_the_file_does_not_have_it(): void
    {
        $more = fn (string $name) => ['name' => $name];
        [$roof, $done, $used, $none, $tiles] = [$this->line('1', '100'), $this->line('2', '60', more: $more('Boya')), $this->line('3', '30', more: $more('Laminat')), $this->line('4', '5', more: $more('Qapı')), $this->line('5', '100', more: $more('Kafel'))];
        $this->signed(['amount' => '6490']);
        $this->approve($this->reported([[$done, '60'], [$none, '5']]))->assertSessionHasNoErrors();
        $this->useOnSite($used, '30');
        // The tiles have got the number of the paint, the laminate is missing, and of the door 0 are wanted.
        $rows = [$this->row('1', 'Dam örtüyü', '100', ['labor_price' => '6']), $this->row('2', 'Kafel', '100'), $this->row('4', 'Qapı', '0')];

        $page = $this->compared($rows);
        $this->assertStringContainsString('Dəyişən 1 Yeni nömrə 1 Yeni 0 Çıxarılan 0 Qalan 3 Dəyişmir 1 Satış dəyəri, indi 6 490,00 AZN Yeni versiyada 6 490,00 AZN Fərq 0,00 AZN', $page);
        $list = $this->listed('qalan');
        // Nobody has had the number 6 yet.
        $this->assertStringContainsString('B01-002 → B01-006 Boya Dam işləri 60 m² görülən iş B01-003 Laminat Dam işləri 30 m²', $list);
        $this->assertStringContainsString('B01-004 Qapı Dam işləri 5 m²', $list);

        // Whoever has looked at the page has seen what stays. More of it may be done since.
        $mark = $this->versionOf($this->url());
        $this->reported([[$tiles, '10']], daysAgo: 1);
        $this->switchTo('estimator');
        $this->assertSame($mark, $this->versionOf($this->url()));
        $this->press('save')->assertSessionHasNoErrors()->assertSessionHas('success', 'Versiya 2 saxlanıldı. Dəyişən: 1, nömrəsi dəyişən: 1, yeni: 0, çıxarılan: 0.');
        $this->assertSame(['B01-001' => '100 at 22', 'B01-002' => '100 at 22', 'B01-004' => '5 at 22', 'B01-006' => '60 at 22', 'B01-003' => '30 at 22'], $this->present());
        $this->assertSame([[$roof->id, $tiles->id, $none->id, $done->id, $used->id], '6.0000', '5.0000'], [$this->project->estimates()->sole()->lines()->pluck('id')->all(), $roof->refresh()->labor_price, $done->refresh()->labor_price]);
        $this->assertSame([0, '6490.00'], [Change::count(), (string) $this->project->refresh()->contract->sum()]);
        // The former version still says under which number the work was written down.
        $this->assertStringContainsString('B01-002 Boya', $this->said($this->get(route('estimates.version', [$this->project->estimates()->sole()->id, 1]))));

        // Of what is only begun the rest can go, so that is a change of the contract, and it grows less while the page is open.
        $this->compared([$this->row('1', 'Dam örtüyü', '100')]);
        $this->assertStringContainsString('Azalır: 100 → 10 m²', $this->listed('cixan'));
        $mark = $this->versionOf($this->url());
        $this->reported([[$tiles, '5']], daysAgo: 2);
        $this->switchTo('estimator')->from($this->url())->post($this->url(), ['action' => 'change', 'version' => $mark, 'form_key' => $this->key(), ...self::ABOUT])->assertSessionHasErrors('project');
        $this->assertSame(0, Change::count());
        $this->press('change')->assertSessionHasNoErrors();
        $this->assertSame(['volume Kafel -85 at 22'], $this->rows(Change::sole()));
    }

    /** Whoever writes 0 m² means that it is not needed. */
    public function test_a_volume_of_zero_takes_the_line_out(): void
    {
        [$roof, $begun] = [$this->line('1', '100'), $this->line('2', '100', more: ['name' => 'Boya'])];
        $this->line('3', '100', more: ['name' => 'Kafel']);
        $this->signed(['amount' => '6600']);
        $this->reported([[$begun, '25']]);
        $rows = [$this->row('1', 'Dam örtüyü', '0'), $this->row('2', 'Boya', '0'), $this->row('3', 'Kafel', '100')];
        $change = $this->asked($rows);
        $this->assertSame(['remove Dam örtüyü -100 at 22', 'volume Boya -75 at 22'], $this->rows($change));
        $this->assertSame([], $this->problemsOf($change));
        // Once that is in force the file has nothing more to ask for: the roof is gone, and the rest of the paint is done.
        $this->changeApproved($change);
        $this->assertSame(['B01-002' => '25 at 22', 'B01-003' => '100 at 22'], $this->present());
        $page = $this->compared($rows);
        $this->assertStringContainsString('Bu fayl smetada heç nəyi dəyişmir', $page);
        $this->assertStringContainsString('Miqdarı 0 olan 1 sətir götürülmür: smetada belə mövqe yoxdur.', $page);
        $this->assertStringNotContainsString('Dəyişiklik sorğusu aç', $page);
    }

    /** Files are full of rows that nobody has filled in. What the estimate does not have and the file wants nothing of is no new line, neither in a request nor in a version. */
    public function test_a_row_of_zero_about_what_the_estimate_does_not_have_is_left_out(): void
    {
        $roof = $this->line('1', '100');
        $paint = $this->line('2', '0', more: ['name' => 'Boya']);
        // The first of them would need a sale price, and the second a building.
        $rows = fn (string $much, string $labor) => [$this->row('3', 'Kafel', '0', ['sale_price' => null]), $this->row('1', 'Dam örtüyü', $much, ['labor_price' => $labor]), $this->row('1', 'Hasar', '0', ['site' => 'B02']), $this->row('2', 'Boya', '0', ['spec' => 'Ağ'])];
        $said = 'Miqdarı 0 olan 2 sətir götürülmür: smetada belə mövqe yoxdur.';
        // Before the contract the volume may still come.
        $page = $this->compared($rows('100', '5'));
        $this->assertStringContainsString('Yeni 2', $page);
        $this->assertStringNotContainsString($said, $page);
        $this->signed(['amount' => '2200']);

        $page = $this->compared($rows('120', '6'));
        $this->assertStringContainsString('2 mövqe', $page);
        $this->assertStringContainsString($said, $page);
        $this->assertStringContainsString('Dəyişən 2 Yeni nömrə 0 Yeni 0 Çıxarılan 0 Dəyişmir 0', $page);
        // Of the paint the estimate has 0 m² already: the file does not take it out.
        foreach (['Yeni binalar', 'Smetadan çıxır', 'yazılmayıb'] as $wrong) {
            $this->assertStringNotContainsString($wrong, $page);
        }
        $change = $this->asked($rows('120', '6'));
        $this->assertSame(['volume Dam örtüyü 20 at 22'], $this->rows($change));
        $this->changeApproved($change);

        $this->assertStringContainsString('Versiya 3 kimi saxla', $this->compared($rows('120', '6')));
        $this->press('save')->assertSessionHasNoErrors()->assertSessionHas('success', 'Versiya 3 saxlanıldı. Dəyişən: 2, nömrəsi dəyişən: 0, yeni: 0, çıxarılan: 0.');
        $this->assertSame([['B01-001' => '120 at 22', 'B01-002' => '0 at 22'], '6.0000', 'Ağ', 0], [$this->present(), $roof->refresh()->labor_price, $paint->refresh()->spec, $this->project->sites()->where('code', 'B02')->count()]);

        // Without it the line of 0 m² goes, and that is a change like any other.
        $change = $this->asked([$this->row('1', 'Dam örtüyü', '120', ['labor_price' => '6'])]);
        $this->assertSame([['remove Boya 0 at 22'], []], [$this->rows($change), $this->problemsOf($change)]);
        $this->changeApproved($change);
        $this->assertSame([['B01-001' => '120 at 22'], '2640.00'], [$this->present(), (string) $this->project->refresh()->contract->sum()]);
    }

    /** What was taken out before the contract has never been agreed on, and what went with a change has. */
    public function test_a_line_that_comes_back_has_the_price_that_was_agreed_on(): void
    {
        $rows = fn (string $gutter, string $door) => [$this->row('1', 'Dam örtüyü', '100'), $this->row('2', 'Novça', '50', ['unit' => 'm', 'sale_price' => $gutter]), $this->row('3', 'Qapı', '5', ['unit' => 'dəst', 'sale_price' => $door])];
        $this->line('1', '100');
        [$gutter, $door] = [$this->line('2', '50', more: ['name' => 'Novça', 'unit' => 'm', 'sale_price' => '7']), $this->line('3', '4', more: ['name' => 'Qapı', 'unit' => 'dəst', 'sale_price' => '450'])];
        $this->renewEstimate([$this->row('1', 'Dam örtüyü', '100'), $this->row('3', 'Qapı', '4', ['unit' => 'dəst', 'sale_price' => '450'])]);
        $this->signed(['amount' => '4000']);
        $this->changeInForce($door, isOut: true);

        $this->compared($rows('30', '500'));
        $list = $this->listed('qayidan');
        $this->assertStringContainsString('Satış: 7,00 → 30,00', $list);
        $this->assertStringContainsString('Faylda satış qiyməti 500,00. Müqavilə qiyməti qalır: 450,00.', $list);
        $change = $this->asked($rows('30', '500'));
        $this->assertSame(['add Novça 50 at 30', 'add Qapı 5 at 450'], $this->rows($change));
        $this->assertSame([$gutter->id, $door->id], $change->lines()->pluck('estimate_line_id')->all());
        $this->changeApproved($change);
        $this->assertSame(['B01-001' => '100 at 22', 'B01-002' => '50 at 30', 'B01-003' => '5 at 450'], $this->present());
    }

    public function test_a_new_building_comes_with_the_request(): void
    {
        $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $this->assertStringContainsString('Yeni binalar yaradılacaq: B02 Bina 2', $this->compared([$this->row('1', 'Dam örtüyü', '100'), $this->row('1', 'Hasar', '30', ['site' => 'B02'])]));
        $this->assertSame(0, $this->project->sites()->where('code', 'B02')->count());
        $this->press('change')->assertSessionHasNoErrors();
        $site = $this->project->sites()->where('code', 'B02')->sole();
        $change = Change::sole();
        $this->assertSame([$site->id, $site->id, 'B02 Bina 2'], [$change->lines()->sole()->site_id, $change->site_id, $change->place()]);
        $this->assertStringContainsString('B02, yeni Hasar', $this->said($this->get(route('changes.show', $change->id))));
        $this->assertWarningsAreTrue();
        $this->changeApproved($change);
        $this->assertSame(['B01-001' => '100 at 22', 'B02-001' => '30 at 22'], $this->present());
    }

    /** What the request still needs is said there, at its row. A file for other prices cannot be taken at all. */
    public function test_a_missing_price_does_not_stop_the_file_and_other_vat_does(): void
    {
        $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $rows = [$this->row('1', 'Dam örtüyü', '110'), $this->row('2', 'Novça', '10', ['sale_price' => null] + self::GUTTER)];
        $page = $this->compared($rows);
        $this->assertStringContainsString('Müqavilənin məbləği, indi 2 200,00 AZN Dəyişiklik təsdiqlənsə məlum deyil Fərq natamam', $page);
        $this->assertStringContainsString('1 mövqenin satış qiyməti yazılmayıb. Onu sorğuda yazacaqsınız.', $page);
        $this->press('change')->assertSessionHasNoErrors();
        $change = Change::sole();
        $this->assertSame(['volume Dam örtüyü 10 at 22', 'add Novça 10 at unknown'], $this->rows($change));
        $this->assertSame(['B01, yeni: Novça. Satış qiymətini yazın.'], $this->problemsOf($change));

        $this->changesBy('manager')->withdraw($change, $this->people['manager'], 'Səhv fayl');
        $this->estimate->forceFill(['vat' => 'ƏDV ilə'])->save();
        $page = $this->compared($rows);
        $this->assertStringContainsString('Bu smetanın qiymətləri “ƏDV ilə”, faylda isə “ƏDV-siz” yazılıb.', $page);
        $this->assertStringNotContainsString('Dəyişiklik sorğusu aç', $page);
        $this->press('change')->assertSessionHasErrors('project');
        $this->assertSame(1, Change::count());
    }

    /** Both would ask for the same metres. */
    public function test_one_request_from_the_file_of_an_estimate_at_a_time(): void
    {
        $roof = $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $first = $this->asked([$this->row('1', 'Dam örtüyü', '120')]);
        $page = $this->compared([$this->row('1', 'Dam örtüyü', '130')]);
        $this->assertStringContainsString('Bu smetanın faylından açılan sorğu hələ həll olunmayıb: Dəyişiklik № 1.', $page);
        $this->assertStringNotContainsString('Dəyişiklik sorğusu aç', $page);
        $this->press('change')->assertSessionHasErrors(['project' => 'Bu smetanın faylından açılan sorğu hələ həll olunmayıb: Dəyişiklik № 1. Fərqləri orada düzəldin və ya əvvəlcə onu geri götürün.']);
        $this->assertSame([1, 1], [Change::count(), ImportDraft::count()]);

        $this->changesBy('manager')->withdraw($first, $this->people['manager'], 'Yeni fayl gəlib');
        $this->switchTo('estimator');
        $this->press('change')->assertSessionHasNoErrors();
        $second = Change::latest('id')->first();
        $this->assertSame(['volume Dam örtüyü 30 at 22'], $this->rows($second));

        // Somebody has asked for more of the same line in another way: both add up, and that is said.
        $this->changesBy('manager')->withdraw($second, $this->people['manager'], 'Yeni fayl gəlib');
        $this->changeRow($this->changeAsked(), $roof, '20');
        $page = $this->compared([$this->row('1', 'Dam örtüyü', '120')]);
        foreach (['Bu mövqelər üzrə açıq sorğu var: Dəyişiklik № 3', 'Hər sorğu öz fərqini əlavə edir: eyni həcmi iki dəfə yazmayın.', 'Dəyişiklik sorğusu aç'] as $text) {
            $this->assertStringContainsString($text, $page);
        }
    }

    public function test_the_form_says_what_is_missing_and_keeps_what_was_typed(): void
    {
        $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $this->compared([$this->row('1', 'Dam örtüyü', '120')]);
        $this->press('change', ['what' => '', 'asked_by' => 'letter'])->assertSessionHasErrors(['what' => 'Nə dəyişir? Bir neçə sözlə yazın.']);
        $page = $this->from($this->url())->followingRedirects()->post($this->url(), ['action' => 'change', 'version' => 'x', 'form_key' => $this->key(), 'what' => 'Dam böyüyüb', 'asked_by' => ''])->assertOk();
        $page->assertSee('Bunu kim istəyib? Seçin.')->assertSee('>Dam böyüyüb</textarea>', false);
        $this->assertSame([0, 1], [Change::count(), ImportDraft::count()]);
        // The estimate has changed under the page.
        $mark = $this->versionOf($this->url());
        EstimateLine::query()->update(['purchase_price' => '14']);
        $this->press('change', ['version' => $mark])->assertSessionHasErrors(['project' => 'Siz baxarkən smeta və ya fayl dəyişib. Müqayisə yenilənib: yoxlayın və yenidən basın.']);
        $this->press('change')->assertSessionHasNoErrors();
        // The file is gone, and there is nothing to open once more.
        $this->post($this->url(), ['action' => 'change', 'version' => $mark, 'form_key' => $this->key(), ...self::ABOUT])->assertRedirect(route('estimates.show', $this->estimate->id))->assertSessionHas('warning');
        $this->assertSame(1, Change::count());
    }

    /** Somebody was looking at the comparison while the contract was written. */
    public function test_a_comparison_from_before_the_contract_saves_nothing(): void
    {
        $this->line('1', '100');
        $this->assertStringContainsString('Versiya 2 kimi saxla', $this->compared([$this->row('1', 'Dam örtüyü', '120')]));
        $mark = $this->versionOf($this->url());
        $this->signed(['amount' => '2200']);
        $this->switchTo('estimator')->post($this->url(), ['action' => 'save', 'version' => $mark])->assertSessionHasErrors('project');
        $this->assertSame([1, ['B01-001' => '100 at 22']], [$this->estimate->refresh()->version, $this->present()]);
        $this->assertStringContainsString('Dəyişiklik sorğusu aç', $this->said($this->get($this->url())));

        // The class itself refuses, whatever page asks it.
        try {
            app(Estimates::class)->renew($this->estimate, ImportDraft::sole(), $this->people['estimator'], ['dated_on' => null, 'note' => null], fn () => null);
            $this->fail('The volumes of the contract were changed by a file.');
        } catch (ValidationException $refusal) {
            $this->assertStringStartsWith(Estimate::AGREED, $refusal->errors()['project'][0]);
        }
        $this->assertSame([1, 1], [$this->estimate->refresh()->version, ImportDraft::count()]);
    }

    /** Whoever opens the estimate reads what changes it now, and which request has made the version that he is looking at. */
    public function test_the_estimate_says_what_changes_it_after_the_contract(): void
    {
        $line = $this->line('1', '100');
        $page = fn (string $who, ?int $version = null) => $this->switchTo($who)->get($version === null ? route('estimates.show', $this->estimate->id) : route('estimates.version', [$this->estimate->id, $version]))->assertOk()->getContent();
        $link = '<a href="'.route('changes', $this->project->id).'">Müqavilə dəyişiklikləri</a>';
        $this->assertStringNotContainsString('Müqavilə var', $page('estimator'));
        $this->signed(['amount' => '2200']);
        foreach (['director', 'manager', 'estimator', 'foreman', 'finance', 'buyer'] as $who) {
            $this->assertStringContainsString(Estimate::AGREED, $page($who), $who);
            // Only those who may open the list are led to it.
            $this->assertSame($who !== 'buyer', str_contains($page($who), $link), $who);
        }

        $change = $this->changeInForce($line, '20');
        $request = '<a href="'.route('changes.show', $change->id).'">'.e($change->title()).'</a>';
        [$now, $before] = [$page('director'), $page('director', 1)];
        $this->assertStringContainsString("Nə dəyişib:</strong> {$request}", $now);
        $this->assertStringContainsString('Dəyişikliyi təsdiqlədi: Director', $this->said($now));
        // The last file has other volumes: it belongs to the version before.
        $this->assertStringNotContainsString('Excel faylı', $now);
        $this->assertStringContainsString('Excel faylı', $before);
        // Of a former estimate nothing is changed any more.
        $this->assertStringNotContainsString('Müqavilə var', $before);
        $this->assertStringContainsString("<strong>Nə dəyişib:</strong> {$change->title()}", $page('buyer'));

        // Then a file with another number: the version that the change has made is a former one, and still leads to it.
        $this->compared([$this->row('5', 'Dam örtüyü', '120')]);
        $this->press('save')->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertStringNotContainsString($request, $page('director'));
        $this->assertStringContainsString($request, $page('director', 2));
        // Once the project is closed nothing changes it at all.
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('Müqavilə var', $page('director'));
    }

    public function test_after_the_contract_no_further_estimate_is_taken(): void
    {
        $this->line('1', '100');
        $file = fn () => ['file' => $this->workbook([$this->row('1', 'Hasar', '10')], 'S-2')];
        [$form, $home] = [route('estimates.create', $this->project->id), route('projects.show', $this->project->id)];
        $this->switchTo('estimator')->post($form, $file())->assertSessionHasNoErrors();
        $draft = ImportDraft::sole();
        $this->assertStringContainsString('Smeta yüklə', $this->said($this->get($home)));
        $this->signed(['amount' => '2200']);

        $text = 'Müqavilədən sonra yeni smeta əlavə olunmur. Yeni işləri hazırkı smetanın faylına yazın.';
        $this->switchTo('estimator');
        foreach ([fn () => $this->get($form), fn () => $this->post($form, $file()), fn () => $this->get(route('estimates.preview', $draft->id))] as $open) {
            $open()->assertRedirect($home)->assertSessionHas('warning', $text);
        }
        // Whoever was looking at the file has pressed the button.
        $this->post(route('estimates.store', $draft->id), ['number' => 'S-2', 'vat' => 'ƏDV-siz', 'dated_on' => null, 'form_key' => $this->key()])->assertSessionHasErrors(['project' => $text]);
        $this->assertSame([1, 1], [$this->project->estimates()->count(), ImportDraft::count()]);
        $page = $this->said($this->get($home)->assertOk());
        $this->assertStringNotContainsString('Smeta yüklə', $page);
        $this->assertStringContainsString("{$text} Smetanı açın və “Yeni versiya” düyməsini basın.", $page);
        // Whoever loads no estimates is not told how.
        $this->assertStringNotContainsString($text, $this->said($this->switchTo('foreman')->get($home)));
    }

    /** The contract was signed first, and the estimates came later: nobody has agreed on any line of them yet. */
    public function test_a_contract_from_before_the_first_estimate_takes_files_until_a_change_of_a_line_is_approved(): void
    {
        $this->estimate->delete();
        $this->signed(['difference_reason' => null]);
        // Three days more say nothing about lines that are not here yet. If they closed the estimates, the first one could never come.
        $this->changeApproved($this->changeDays($this->changeAsked(), 3));
        $upload = fn (string $number, string $name) => $this->switchTo('estimator')->post(route('estimates.create', $this->project->id), ['file' => $this->workbook([$this->row('1', $name, '100')], $number)]);
        foreach (['S-1' => 'Dam örtüyü', 'S-2' => 'Hasar'] as $number => $name) {
            $upload($number, $name)->assertSessionHasNoErrors();
            $this->post(route('estimates.store', ImportDraft::sole()->id), ['number' => $number, 'vat' => 'ƏDV-siz', 'dated_on' => null, 'form_key' => $this->key()])->assertSessionHasNoErrors()->assertSessionHas('success');
        }
        $this->estimate = $this->project->estimates()->firstWhere('number', 'S-1');
        $rows = fn (string $quantity) => [$this->row('1', 'Dam örtüyü', $quantity, ['sale_price' => '30']), $this->row('2', 'Novça', '10', self::GUTTER)];
        $this->assertStringContainsString('Versiya 2 kimi saxla', $this->compared($rows('120')));
        $this->press('save')->assertSessionHasNoErrors();
        // The sale price of a line that is here stays, as it always has after a contract.
        $this->assertSame(['B01-001' => '120 at 22', 'B01-002' => '10 at 8'], $this->present());
        $this->assertStringContainsString('Smeta yüklə', $this->said($this->get(route('projects.show', $this->project->id))));

        $this->changeInForce($this->estimate->lines()->first(), '10');
        $this->assertStringContainsString('Dəyişiklik sorğusu aç', $this->compared($rows('140')));
        $this->press('save')->assertSessionHasErrors('project');
        $upload('S-3', 'Qapı')->assertRedirect(route('projects.show', $this->project->id));
        $this->assertSame(['B01-001' => '130 at 22', 'B01-002' => '10 at 8'], $this->present());
    }

    public function test_only_those_who_load_estimates_open_a_request_from_a_file(): void
    {
        $this->line('1', '100');
        $this->signed(['amount' => '2200']);
        $this->compared([$this->row('1', 'Dam örtüyü', '120')]);
        $form = ['action' => 'change', 'version' => 'x', 'form_key' => $this->key(), ...self::ABOUT];
        foreach (['manager', 'foreman', 'buyer', 'storekeeper', 'finance', 'customer', 'admin'] as $who) {
            $this->switchTo($who)->post($this->url(), $form)->assertForbidden();
        }
        // A colleague has no file of his own here, and a stranger no such project.
        $this->switchTo('director')->post($this->url(), $form)->assertRedirect(route('estimates.show', $this->estimate->id));
        $this->project->members()->detach($this->people['estimator']);
        $this->switchTo('estimator')->post($this->url(), $form)->assertNotFound();
        $this->project->members()->attach($this->people['estimator']);
        $this->closeProject()->assertSessionHasNoErrors();
        $this->switchTo('estimator')->post($this->url(), $form)->assertRedirect(route('projects.show', $this->project->id));
        $this->assertSame(0, Change::count());
        // The class holds on to it as well.
        $this->expectException(ValidationException::class);
        app(Changes::class)->fromFile($this->estimate, ImportDraft::sole(), $this->people['estimator'], [...self::ABOUT, 'form_key' => $this->key()], fn () => null);
    }
}
