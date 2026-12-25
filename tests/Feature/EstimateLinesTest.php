<?php

namespace Tests\Feature;

use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ImportDraft;
use App\Models\LogEntry;
use App\Models\PriceChange;
use App\Models\Project;
use App\Support\Estimate\Totals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\MakesWorkbook;
use Tests\TestCase;

/** An estimate after it is here: lines typed by hand in a tender, purchase and labour prices with their history. */
class EstimateLinesTest extends TestCase
{
    use BuildsProject, MakesWorkbook, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
    }

    /** An estimate typed in by hand, in a tender that had none. */
    private function handmade(): Estimate
    {
        $tender = $this->tender();
        $this->switchTo('estimator')->post(route('estimates.blank', $tender->id), ['number' => 'Ə-1', 'dated_on' => '2026-12-23', 'vat' => 'ƏDV ilə', 'form_key' => $this->key()])->assertSessionHasNoErrors();

        return $tender->estimates()->where('number', 'Ə-1')->sole();
    }

    private function lineForm(Estimate $estimate, array $more = []): array
    {
        return ['site_id' => $estimate->project->sites()->where('code', 'UM')->value('id'), 'section' => 'Hasar', 'name' => 'Beton dirək', 'spec' => '', 'kind' => 'both', 'unit' => 'ədəd', 'quantity' => '40', 'sale_price' => '', 'purchase_price' => '25,5', 'labor_price' => '', ...$more];
    }

    public function test_work_is_typed_in_line_by_line(): void
    {
        $estimate = $this->handmade();
        $page = route('estimates.show', $estimate->id);
        $this->get($page)->assertOk()->assertSee('Hələ mövqe yoxdur')->assertSee('Mövqe əlavə et')->assertDontSee('Excel faylı')->assertSee('Yazdı: Estimator');
        $this->get(route('estimates.file', $estimate->id))->assertNotFound();
        $url = route('estimates.line', $estimate->id);
        $this->get($url)->assertOk();
        $this->post($url, $form = $this->lineForm($estimate))->assertRedirect($page)->assertSessionHas('success', 'UM-001 əlavə edildi.');
        $this->post($url, $form)->assertSessionHas('warning', 'UM-001 artıq əlavə edilib, təkrar yazılmadı.');
        $this->post($url, [...$form, 'name' => 'Məftil', 'unit' => 'm'])->assertSessionHas('success', 'UM-002 əlavə edildi.');
        $b01 = $estimate->project->sites()->where('code', 'B01')->value('id');
        $this->post($url, [...$form, 'site_id' => $b01, 'sale_price' => '0'])->assertSessionHas('success', 'B01-001 əlavə edildi.');
        $this->assertSame([['UM-001', '40.0000', null, '25.5000', null], ['UM-002', '40.0000', null, '25.5000', null], ['B01-001', '40.0000', '0.0000', '25.5000', null]],
            $estimate->lines()->with('site')->get()->map(fn (EstimateLine $line) => [$line->code(), $line->quantity, $line->sale_price, $line->purchase_price, $line->labor_price])->all());
        // The next line starts with the building and the section of the last one.
        $this->get($url)->assertSee('<option value="'.$b01.'" selected>', false)->assertSee('value="Hasar"', false);
        $foreign = $this->project->sites()->where('code', 'UM')->value('id');
        foreach (['name' => '', 'section' => '', 'unit' => '', 'quantity' => '0', 'kind' => 'x', 'site_id' => (string) $foreign, 'sale_price' => '-1', 'labor_price' => 'beş'] as $field => $wrong) {
            $this->post($url, [...$form, $field => $wrong])->assertSessionHasErrors($field);
        }
        $this->assertSame(3, $estimate->lines()->count());
    }

    public function test_a_second_press_makes_one_estimate(): void
    {
        $tender = $this->tender();
        $url = route('estimates.blank', $tender->id);
        $form = ['number' => 'Ə-1', 'dated_on' => '2026-12-23', 'vat' => 'ƏDV ilə', 'form_key' => $this->key()];
        $this->switchTo('estimator')->post($url, $form)->assertSessionHasNoErrors();
        $typed = $tender->estimates()->where('number', 'Ə-1')->sole();
        $this->post($url, $form)->assertRedirect(route('estimates.show', $typed->id))->assertSessionHasNoErrors();
        // Two presses on their way at once, and a colleague who takes the same number at the same moment.
        $form = [...$form, 'number' => 'Ə-2', 'form_key' => $this->key()];
        $this->meanwhile(fn () => Estimate::forceCreate([...$form, 'project_id' => $tender->id, 'file' => '', 'user_id' => $this->people['estimator']->id]));
        $this->post($url, $form)->assertRedirect(route('estimates.show', $tender->estimates()->where('number', 'Ə-2')->sole()->id))->assertSessionHasNoErrors();
        $this->meanwhile(fn () => Estimate::forceCreate([...$form, 'number' => 'Ə-3', 'form_key' => $this->key(), 'project_id' => $tender->id, 'file' => '', 'user_id' => $this->people['director']->id]));
        $this->post($url, [...$form, 'number' => 'Ə-3', 'form_key' => $this->key()])->assertSessionHasErrors(['number' => 'Bu layihədə belə nömrəli smeta artıq var.']);
        $this->post($url, [...$form, 'form_key' => 'x'])->assertSessionHasErrors('form_key');
    }

    public function test_a_second_press_saves_an_uploaded_estimate_once(): void
    {
        $upload = function (string $number): ImportDraft {
            $file = $this->workbook([[1, 'B01', 'Fasad', 'Fasad paneli', null, 'Material', 'm²', 10, 20, 12, 0]], $number);
            $this->switchTo('estimator')->post(route('estimates.upload', $this->project->id), ['file' => $file])->assertSessionHasNoErrors();

            return ImportDraft::sole();
        };
        $url = route('estimates.store', $upload('S-7')->id);
        $this->assertSame(1, preg_match('/name="form_key" value="([0-9a-f-]{36})"/', $this->get(route('estimates.preview', ImportDraft::sole()->id))->assertOk()->getContent(), $found));
        $form = ['number' => 'S-7', 'vat' => 'ƏDV-siz', 'form_key' => $found[1]];
        $this->post($url, $form)->assertSessionHas('success', 'Smeta saxlanıldı.');
        $saved = $this->project->estimates()->where('number', 'S-7')->sole();
        // The second press finds no draft any more, but the person sees the estimate and not an empty page.
        $this->post($url, $form)->assertRedirect(route('estimates.show', $saved->id))->assertSessionHasNoErrors()->assertSessionHas('warning', 'Bu smeta artıq saxlanılıb, təkrar yazılmadı.');
        $this->switchTo('director')->post($url, $form)->assertNotFound();
        // Both presses are on their way at once.
        $draft = $upload('S-8');
        $file = "estimates/{$this->project->code}/".basename($draft->file);
        $this->meanwhile(fn () => Estimate::forceCreate(['number' => 'S-8', 'vat' => 'ƏDV-siz', 'project_id' => $this->project->id, 'file' => $file, 'user_id' => $this->people['estimator']->id]));
        $this->post(route('estimates.store', $draft->id), [...$form, 'number' => 'S-8', 'form_key' => $this->key()])->assertSessionHasNoErrors()
            ->assertRedirect(route('estimates.show', $this->project->estimates()->where('number', 'S-8')->sole()->id));
        // Or a colleague takes the number at that very moment: nothing breaks, and the file is still there to be saved under another one.
        $draft = $upload('S-9');
        $this->meanwhile(fn () => Estimate::forceCreate(['number' => 'S-9', 'vat' => 'ƏDV-siz', 'project_id' => $this->project->id, 'file' => 'x.xlsx', 'user_id' => $this->people['director']->id]));
        $this->post(route('estimates.store', $draft->id), [...$form, 'number' => 'S-9', 'form_key' => $this->key()])->assertSessionHasErrors(['number' => 'Bu layihədə belə nömrəli smeta artıq var.']);
        $this->post(route('estimates.store', $draft->id), [...$form, 'number' => 'S-10', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->project->estimates()->where('number', 'S-10')->sole()->lines()->count());
    }

    public function test_a_number_that_is_free_is_offered_and_the_day_makes_sense(): void
    {
        $tender = $this->tender();
        $url = route('estimates.blank', $tender->id);
        $offered = fn () => preg_match('/name="number"[^>]* value="([^"]*)"/', $this->get($url)->assertOk()->getContent(), $found) ? $found[1] : null;
        $this->switchTo('estimator');
        $this->assertSame('2', $offered());
        Estimate::forceCreate(['project_id' => $tender->id, 'number' => '3', 'vat' => 'ƏDV-siz', 'file' => '', 'user_id' => $this->people['estimator']->id]);
        $this->assertSame('4', $offered());
        // "23.12.26" typed into the date box of a browser.
        $this->post($url, ['number' => '4', 'dated_on' => '0026-12-23', 'vat' => 'ƏDV-siz', 'form_key' => $this->key()])->assertSessionHasErrors('dated_on');
    }

    public function test_the_heading_of_a_typed_estimate_can_be_corrected(): void
    {
        $estimate = $this->handmade();
        $url = route('estimates.edit', $estimate->id);
        $this->get(route('estimates.show', $estimate->id))->assertSee($url);
        $this->get($url)->assertOk()->assertSee('value="Ə-1"', false)->assertSee('value="2026-12-23"', false);
        $old = $this->versionOf($url);
        // Its own number is not taken, that of another estimate is.
        $this->put($url, ['number' => 'T-1', 'dated_on' => '', 'vat' => 'ƏDV-siz', 'version' => $old])->assertSessionHasErrors(['number' => 'Bu layihədə belə nömrəli smeta artıq var.']);
        $this->put($url, ['number' => 'Ə-1', 'dated_on' => '', 'vat' => 'ƏDV-siz', 'version' => $old])->assertRedirect(route('estimates.show', $estimate->id))->assertSessionHasNoErrors();
        $this->assertSame(['Ə-1', null, 'ƏDV-siz'], array_values($estimate->refresh()->only(['number', 'dated_on', 'vat'])));
        $this->put($url, ['number' => 'Ə-7', 'dated_on' => '', 'vat' => 'ƏDV-siz', 'version' => $old])->assertSessionHasErrors('project');
        // What stands in a file is not corrected here, and who may not load estimates does not get here at all.
        $this->get(route('estimates.edit', $estimate->project->estimates()->where('number', 'T-1')->value('id')))->assertNotFound();
        $this->switchTo('manager')->get($url)->assertForbidden();
        $this->put($url, ['number' => 'x', 'vat' => 'ƏDV-siz'])->assertForbidden();
    }

    public function test_a_line_that_a_colleague_has_deleted_is_not_lost_for_whoever_was_typing(): void
    {
        $estimate = $this->handmade();
        $add = route('estimates.line', $estimate->id);
        $this->post($add, $form = $this->lineForm($estimate));
        $url = route('estimates.line.edit', [$estimate->id, $estimate->lines()->sole()->id]);
        $version = $this->versionOf($url);
        $this->delete($url);
        $this->put($url, [...$form, 'name' => 'Beton dirək, 3 m', 'version' => $version])->assertRedirect($add)->assertSessionHas('warning')->assertSessionHasInput('name', 'Beton dirək, 3 m');
        $this->followingRedirects()->put($url, [...$form, 'name' => 'Beton dirək, 3 m', 'version' => $version])->assertSee('Bu sətir siz yazarkən silinib')->assertSee('value="Beton dirək, 3 m"', false);
        // A line that has never been in this estimate is not there.
        $foreign = $this->line('1', '5');
        $this->put(route('estimates.line.edit', [$estimate->id, $foreign->id]), $form)->assertNotFound();
        $this->get($url)->assertNotFound();
    }

    public function test_numbers_go_on_in_every_building_on_its_own(): void
    {
        $estimate = $this->handmade();
        $url = route('estimates.line', $estimate->id);
        $b01 = $estimate->project->sites()->where('code', 'B01')->value('id');
        foreach (range(1, 12) as $n) {
            $this->post($url, $this->lineForm($estimate, ['name' => "İş {$n}"]))->assertSessionHas('success', sprintf('UM-%03d əlavə edildi.', $n));
        }
        foreach (range(1, 3) as $n) {
            $this->post($url, $this->lineForm($estimate, ['name' => "Dam {$n}", 'site_id' => $b01]))->assertSessionHas('success', sprintf('B01-%03d əlavə edildi.', $n));
        }
        // A line that moves to another building gets the next number there, and nobody takes its old one twice.
        $edit = route('estimates.line.edit', [$estimate->id, $estimate->lines()->where('name', 'İş 5')->value('id')]);
        $this->put($edit, [...$this->lineForm($estimate, ['name' => 'İş 5', 'site_id' => $b01]), 'version' => $this->versionOf($edit)])->assertSessionHasNoErrors();
        $this->post($url, $this->lineForm($estimate, ['name' => 'İş 13']))->assertSessionHas('success', 'UM-013 əlavə edildi.');
        $this->assertSame(['1', '2', '3', '4'], $estimate->lines()->where('site_id', $b01)->pluck('seq')->sort()->values()->all());
        $this->assertSame('4', $estimate->lines()->where('name', 'İş 5')->value('seq'));
    }

    public function test_a_typed_line_can_be_changed_and_taken_away(): void
    {
        $estimate = $this->handmade();
        $this->post(route('estimates.line', $estimate->id), $form = $this->lineForm($estimate));
        $line = $estimate->lines()->sole();
        $url = route('estimates.line.edit', [$estimate->id, $line->id]);
        $old = $this->versionOf($url);
        $b01 = $estimate->project->sites()->where('code', 'B01')->value('id');
        $this->put($url, [...$form, 'quantity' => '45', 'purchase_price' => '27', 'site_id' => $b01, 'version' => $old])->assertSessionHasNoErrors();
        $this->assertSame(['B01-001', '45.0000', '27.0000'], [$line->refresh()->load('site')->code(), $line->quantity, $line->purchase_price]);
        $this->assertSame([['purchase_price', '25.5000', '27.0000']], PriceChange::all()->map(fn (PriceChange $change) => [$change->field, $change->old_price, $change->new_price])->all());
        $this->from($url)->put($url, [...$form, 'quantity' => '99', 'version' => $old])->assertRedirect($url)->assertSessionHasErrors('project');
        $this->assertSame('45.0000', $line->refresh()->quantity);

        // Somebody saves the line while this press waits for its turn.
        $version = $this->versionOf($url);
        $this->meanwhile(fn () => EstimateLine::whereKey($line->id)->update(['quantity' => '50']));
        $this->put($url, [...$form, 'quantity' => '99', 'version' => $version])->assertSessionHasErrors('project');
        $this->assertNotSame('99.0000', $line->refresh()->quantity);

        foreach ([1, 2] as $press) {
            $this->delete($url)->assertRedirect(route('estimates.show', $estimate->id))->assertSessionHas('success', 'Sətir silindi.');
        }
        $this->assertSame(0, $estimate->lines()->count());
    }

    public function test_a_note_is_typed_with_the_line_and_says_who_reads_it(): void
    {
        $estimate = $this->handmade();
        [$add, $page] = [route('estimates.line', $estimate->id), route('estimates.show', $estimate->id)];
        $this->get($add)->assertOk()->assertSee('Qeyd')->assertSee('Bu qeydi yalnız alış qiymətlərini görən əməkdaşlar oxuyur.');
        $this->post($add, $form = $this->lineForm($estimate, ['note' => ' Yalnız gecə  işləmək olar ']))->assertRedirect($page)->assertSessionHas('success', 'UM-001 əlavə edildi.');
        $this->post($add, [...$form, 'name' => 'Məftil', 'note' => ''])->assertSessionHas('success', 'UM-002 əlavə edildi.');
        $this->assertSame(['Yalnız gecə işləmək olar', null], $estimate->lines()->pluck('note')->all());
        $this->assertSame(1, substr_count($this->get($page)->assertOk()->assertSee('Qeyd: Yalnız gecə işləmək olar')->getContent(), 'Qeyd: '));
        $edit = route('estimates.line.edit', [$estimate->id, $estimate->lines()->first()->id]);
        $version = $this->versionOf($edit);
        $this->get($edit)->assertSee('value="Yalnız gecə işləmək olar"', false);
        // What is too long stays in its box.
        $this->from($edit)->followingRedirects()->put($edit, [...$form, 'note' => $long = str_repeat('ə', 301), 'version' => $version])->assertOk()->assertSee('Ən çox 300 simvol ola bilər.')->assertSee($long);
        $this->put($edit, [...$form, 'note' => 'Gündüz də olar', 'version' => $version])->assertSessionHasNoErrors()->assertRedirect($page);
        $this->get($page)->assertSee('Qeyd: Gündüz də olar')->assertDontSee('Yalnız gecə');
    }

    /** What was written into the file for oneself may speak of purchase prices. */
    public function test_only_those_who_see_purchase_prices_read_the_notes_of_an_estimate(): void
    {
        $this->renewEstimate([$this->row('14', 'Dam örtüyü', '500', ['note' => 'Bizə 9 manata verirlər']), $this->row('15', 'Novça', '40')]);
        $page = route('estimates.show', $this->project->estimates()->sole()->id);
        foreach (['director' => true, 'estimator' => true, 'pricer' => true, 'manager' => false, 'foreman' => false, 'buyer' => false, 'storekeeper' => false, 'finance' => false] as $who => $reads) {
            $seen = $this->switchTo($who)->get($page)->assertOk()->assertSee('Dam örtüyü')->getContent();
            $this->assertSame($reads, str_contains($seen, 'Qeyd: Bizə 9 manata verirlər'), $who);
            $this->assertSame($reads, str_contains($seen, 'manata'), $who);
        }
    }

    public function test_a_loaded_file_never_changes_and_a_project_takes_no_typed_lines(): void
    {
        $tender = $this->tender();
        $loaded = $tender->estimates()->sole();
        $line = $loaded->lines()->sole();
        $this->switchTo('estimator')->get(route('estimates.show', $loaded->id))->assertOk()->assertDontSee('Mövqe əlavə et')->assertDontSee('Dəyiş');
        foreach ([['get', route('estimates.line', $loaded->id)], ['post', route('estimates.line', $loaded->id)], ['get', route('estimates.line.edit', [$loaded->id, $line->id])], ['put', route('estimates.line.edit', [$loaded->id, $line->id])], ['delete', route('estimates.line.edit', [$loaded->id, $line->id])]] as [$method, $url]) {
            $this->{$method}($url)->assertNotFound();
        }
        $this->get(route('estimates.blank', $this->project->id))->assertNotFound();
        $this->post(route('estimates.blank', $this->project->id), ['number' => '1', 'vat' => 'ƏDV-siz'])->assertNotFound();
        // After the contract nobody types into the estimate either.
        $typed = $this->handmade();
        $this->post(route('estimates.line', $typed->id), $this->lineForm($typed, ['sale_price' => '30']));
        $this->offer($typed->project);
        $this->contract($typed->project, ['amount' => '3080']);
        $url = route('estimates.line', $typed->id);
        $this->switchTo('estimator')->get(route('estimates.show', $typed->id))->assertDontSee('Mövqe əlavə et');
        $this->get($url)->assertRedirect(route('tenders.show', $typed->project_id))->assertSessionHas('warning', 'Müqavilə yazılıb. Tender artıq dəyişmir.');
        $this->post($url, $this->lineForm($typed))->assertRedirect(route('tenders.show', $typed->project_id));
        $this->assertSame(1, $typed->lines()->count());
    }

    private function prices(Estimate $estimate, array $typed, string $query = '', array $more = []): TestResponse
    {
        $url = route('estimates.prices', $estimate->id);
        $page = $this->get($url.$query)->assertOk()->getContent();
        preg_match_all('/name="lines\[(\d+)\]\[(purchase|labor)\]" value="([^"]*)"/', $page, $boxes, PREG_SET_ORDER);
        preg_match_all('/<input type="hidden" name="(version|sehife|q|bina|natamam)" value="([^"]*)">/', $page, $hidden);
        $form = [...array_combine($hidden[1], $hidden[2]), ...$more];
        foreach ($boxes as [, $line, $box, $value]) {
            $form['lines'][$line][$box] = $typed[$line][$box] ?? $value;
        }

        return $this->post($url, $form);
    }

    public function test_zero_unknown_and_known_labour_are_three_different_things(): void
    {
        [$zero, $unknown, $known] = [$this->line('1', '100', more: ['labor_price' => '0']), $this->line('2', '100', more: ['labor_price' => null]), $this->line('3', '100')];
        $estimate = $this->project->estimates()->sole();
        $page = $this->switchTo('estimator')->get(route('estimates.show', $estimate->id))->assertOk()->assertSee('Natamam hesab: 1 mövqenin')->getContent();
        $cells = fn (string $label) => preg_match_all('/data-l="'.$label.'">(.*?)<\/td>/s', $page, $found) ? array_map(fn (string $cell) => trim(strip_tags($cell)), $found[1]) : [];
        $this->assertSame([['0,00', 'məlum deyil', '5,00'], [str_replace(' ', "\u{00A0}", '1 000,00'), 'natamam', '500,00']], [$cells('İşçilik'), $cells('Mənfəət')]);
        // 100 × 12 and 100 × 17; the second line is in neither of the sums.
        $total = Totals::of($this->project);
        $this->assertSame(['2900.00', '1500.00', '6600.00', 1], [(string) $total->cost, (string) $total->profit, (string) $total->sale, $total->incomplete]);
        $this->assertSame([[$zero->id, $unknown->id, $known->id], [$unknown->id]], [$this->boxes($estimate), $this->boxes($estimate, '?natamam=1')]);
    }

    /** @return array<int> lines that the page with prices shows */
    private function boxes(Estimate $estimate, string $query = ''): array
    {
        preg_match_all('/name="lines\[(\d+)\]\[labor\]"/', $this->get(route('estimates.prices', $estimate->id).$query)->assertOk()->getContent(), $found);

        return array_map(intval(...), $found[1]);
    }

    public function test_prices_change_with_a_history_and_the_sale_price_does_not(): void
    {
        [$roof, $job] = [$this->line('1', '100'), $this->line('2', '10', more: ['kind' => 'work', 'purchase_price' => null, 'labor_price' => null, 'name' => 'Təmizlik'])];
        $estimate = $this->project->estimates()->sole();
        $this->switchTo('estimator');
        $this->prices($estimate, [])->assertSessionHas('success', 'Heç bir qiymət dəyişmədi.');
        $this->prices($estimate, [$roof->id => ['purchase' => '14', 'labor' => ''], $job->id => ['labor' => '0']])->assertSessionHas('success', '2 mövqenin qiyməti dəyişdi.');
        $this->assertSame(['14.0000', null, '22.0000'], [$roof->refresh()->purchase_price, $roof->labor_price, $roof->sale_price]);
        $this->travelTo('2026-12-24 09:30');
        $this->switchTo('director')->prices($estimate, [$roof->id => ['labor' => '5,25']])->assertSessionHasNoErrors();
        $seen = $this->get(route('estimates.prices', $estimate->id))->assertOk();
        $seen->assertSeeInOrder(['Director, 24.12.2026 09:30', 'İşçilik: məlum deyil → 5,25', 'Estimator, 23.12.2026 10:00', 'İşçilik: məlum deyil → 0,00', 'İşçilik: 5,00 → məlum deyil', 'Alış: 12,00 → 14,00']);
        // A job has nothing to buy, so there is no box for it.
        $seen->assertDontSee("lines[{$job->id}][purchase]", false);
        $this->assertSame([4, 2], [PriceChange::count(), PriceChange::distinct()->count('user_id')]);
        // The journal says that prices were changed, and names none.
        $this->assertSame(['Smeta S-1: 1 mövqenin alış və ya işçilik qiyməti dəyişdirildi', 'Smeta S-1: 2 mövqenin alış və ya işçilik qiyməti dəyişdirildi'], LogEntry::where('text', 'like', 'Smeta S-1%')->latest('id')->pluck('text')->all());
    }

    public function test_a_price_with_more_than_two_places_is_shown_whole(): void
    {
        $line = $this->line('1', '10000', more: ['purchase_price' => '12.121', 'labor_price' => '0.0375', 'sale_price' => '22.005']);
        $estimate = $this->project->estimates()->sole();
        $this->switchTo('estimator')->prices($estimate, [$line->id => ['purchase' => '12,124']])->assertSessionHasNoErrors();
        $this->get(route('estimates.prices', $estimate->id))->assertSee('Alış: 12,121 → 12,124');
        $this->get(route('estimates.show', $estimate->id))->assertSee('data-l="Satış">22,005', false)->assertSee('data-l="Alış">12,124', false)->assertSee('data-l="İşçilik">0,0375', false);
        $this->project->update(['status' => 'closed']);
        $this->get(route('estimates.prices', $estimate->id))->assertSee('data-l="Alış">12,124', false)->assertSee('data-l="İşçilik">0,0375', false);
    }

    public function test_turning_the_page_of_costs_keeps_what_was_typed(): void
    {
        $first = $this->line('1', '1', more: ['purchase_price' => null, 'labor_price' => null]);
        $estimate = $this->project->estimates()->sole();
        EstimateLine::insert(array_map(fn (int $n) => [...$first->getAttributes(), 'id' => $first->id + $n, 'position' => $n + 1, 'seq' => (string) ($n + 1)], range(1, 219)));
        $url = route('estimates.prices', $estimate->id);
        $this->switchTo('estimator')->get($url)->assertSee('value="next"', false)->assertDontSee('sehife=2');
        $typed = array_fill_keys(range($first->id, $first->id + 99), ['purchase' => '3', 'labor' => '1']);
        $this->prices($estimate, $typed, more: ['action' => 'next'])->assertRedirect(route('estimates.prices', [$estimate->id, 'sehife' => 2]));
        $this->assertSame(100, $estimate->lines()->where('purchase_price', '3')->count());
        // Without a price there are 120 left. The next hundred is typed, and the last twenty come on the same page.
        $typed = array_fill_keys(range($first->id + 100, $first->id + 199), ['purchase' => '4', 'labor' => '1']);
        $this->prices($estimate, $typed, '?natamam=1', ['action' => 'next'])->assertRedirect(route('estimates.prices', [$estimate->id, 'natamam' => 1]));
        $this->assertSame([$first->id + 200, 20], [$this->boxes($estimate, '?natamam=1')[0], count($this->boxes($estimate, '?natamam=1'))]);
        // The search box belongs to the same form.
        $this->prices($estimate, [$first->id + 200 => ['purchase' => '5']], '?natamam=1', ['yeni_q' => 'B01-001', 'yeni_natamam' => ''])->assertRedirect(route('estimates.prices', [$estimate->id, 'q' => 'B01-001']));
        $this->assertSame('5.0000', $estimate->lines()->find($first->id + 200)->purchase_price);
    }

    public function test_a_wrong_price_is_named_at_its_box_and_nothing_is_saved(): void
    {
        [$first, $second] = [$this->line('1', '100'), $this->line('2', '10')];
        $estimate = $this->project->estimates()->sole();
        $url = route('estimates.prices', $estimate->id);
        $this->switchTo('estimator')->from($url)->prices($estimate, [$first->id => ['purchase' => '13'], $second->id => ['labor' => '-2']])->assertSessionHasErrors(["lines.{$second->id}.labor" => 'Rəqəm mənfi ola bilməz.']);
        $this->assertSame(['12.0000', 0], [$first->refresh()->purchase_price, PriceChange::count()]);
        // An old page does not undo what a colleague has written.
        $form = ['version' => $this->versionOf($url), 'lines' => [$first->id => ['purchase' => '13', 'labor' => '5'], $second->id => ['purchase' => '12', 'labor' => '5']]];
        $this->switchTo('director')->prices($estimate, [$second->id => ['labor' => '8']]);
        $this->switchTo('estimator')->post($url, $form)->assertSessionHasErrors('project');
        $this->assertSame(['12.0000', '8.0000'], [$first->refresh()->purchase_price, $second->refresh()->labor_price]);
        // A line of another estimate slipped into the form is left alone.
        $foreign = $this->line('1', '5', project: $this->makeProject('Bağça'));
        $this->post($url, ['version' => 'x', 'lines' => [$foreign->id => ['purchase' => '1', 'labor' => '1']]]);
        $this->assertSame('12.0000', $foreign->refresh()->purchase_price);
    }

    public function test_only_those_who_load_estimates_change_prices(): void
    {
        $line = $this->line('1', '100');
        $estimate = $this->project->estimates()->sole();
        $url = route('estimates.prices', $estimate->id);
        foreach (['manager', 'foreman', 'buyer', 'storekeeper', 'pricer', 'finance', 'admin', 'customer'] as $who) {
            $this->switchTo($who)->get($url)->assertForbidden();
            $this->post($url, ['lines' => [$line->id => ['purchase' => '1', 'labor' => '1']]])->assertForbidden();
        }
        $this->project->members()->detach($this->people['estimator']);
        $this->switchTo('estimator')->get($url)->assertNotFound();
        $this->post($url, ['lines' => [$line->id => ['purchase' => '1', 'labor' => '1']]])->assertNotFound();
        $this->assertSame('12.0000', $line->refresh()->purchase_price);
        $this->project->update(['status' => 'closed']);
        $this->switchTo('director')->get($url)->assertOk()->assertDontSee('Yadda saxla');
        $this->post($url, ['lines' => [$line->id => ['purchase' => '1', 'labor' => '1']]])->assertRedirect(route('projects.show', $this->project->id));
        $this->assertSame('12.0000', $line->refresh()->purchase_price);
    }

    public function test_a_lost_tender_keeps_its_prices(): void
    {
        $tender = $this->tender();
        $estimate = $tender->estimates()->sole();
        $line = $estimate->lines()->sole();
        $url = route('estimates.prices', $estimate->id);
        $version = $this->switchTo('estimator')->versionOf($url);
        $this->switchTo('manager')->post(route('tenders.outcome', $tender->id), ['outcome' => 'lost', 'decided_on' => '2026-12-23', 'reason' => 'Baha'])->assertSessionHasNoErrors();
        $this->switchTo('estimator')->post($url, ['version' => $version, 'lines' => [$line->id => ['purchase' => '1', 'labor' => '1']]])->assertSessionHasErrors('project');
        $this->get($url)->assertOk()->assertDontSee('Yadda saxla');
        $this->assertSame('12.0000', $line->refresh()->purchase_price);
    }

    public function test_an_estimate_loaded_by_mistake_is_removed_with_its_file(): void
    {
        $tender = $this->tender();
        $wrong = Estimate::create(['project_id' => $tender->id, 'number' => 'T-2', 'vat' => 'ƏDV-siz', 'file' => 'estimates/wrong.xlsx', 'user_id' => $this->people['estimator']->id]);
        Storage::put('estimates/wrong.xlsx', 'x');
        $line = $this->line('9', '5', project: $tender);
        $line->forceFill(['estimate_id' => $wrong->id])->save();
        // A version in work does not hold it: it follows the estimates.
        $this->draftOffer($tender);
        $this->get(route('estimates.show', $wrong->id))->assertSee('Smetanı sil');
        foreach ([route('tenders.show', $tender->id), route('tenders')] as $answer) {
            $this->delete(route('estimates.drop', $wrong->id))->assertRedirect($answer)->assertSessionHas('success', 'Smeta silindi.');
        }
        $this->assertSame([['T-1'], 0], [$tender->estimates()->pluck('number')->all(), EstimateLine::where('estimate_id', $wrong->id)->count()]);
        Storage::assertMissing('estimates/wrong.xlsx');

        // Once the customer has answered, it stays.
        $this->offer($tender);
        $this->accept($tender);
        $left = $tender->estimates()->sole();
        $this->switchTo('estimator')->get(route('estimates.show', $left->id))->assertDontSee('Smetanı sil');
        $this->delete(route('estimates.drop', $left->id))->assertSessionHasErrors('project');
        $mine = $this->project->estimates()->sole();
        $this->get(route('estimates.show', $mine->id))->assertDontSee('Smetanı sil');
        $this->delete(route('estimates.drop', $mine->id));
        $this->switchTo('manager')->delete(route('estimates.drop', $left->id))->assertForbidden();
        $this->assertSame(2, Estimate::count());
    }

    public function test_an_estimate_of_an_ordinary_project_cannot_be_removed(): void
    {
        $mine = $this->project->estimates()->sole();
        $this->switchTo('director')->delete(route('estimates.drop', $mine->id));
        $this->assertSame([1, 0], [Estimate::count(), Project::where('status', 'tender')->count()]);
    }
}
