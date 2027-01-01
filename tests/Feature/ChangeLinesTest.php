<?php

namespace Tests\Feature;

use App\Models\Change;
use App\Models\ChangeLine;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Support\Change\ChangeCheck;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** Step 21, the page where a line of a request is written: found in the estimate, or new, so much more or less of it, and perhaps another price. */
class ChangeLinesTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    /** The page of a line, or the list where it is found. */
    private function page(Change $change, array $query = [], string $who = 'estimator'): TestResponse
    {
        return $this->switchTo($who)->get(route('changes.line', [$change->id, ...$query]))->assertOk();
    }

    /** What a person types on that page, after it was opened. */
    private function write(Change $change, array $query, array $typed, string $who = 'estimator'): TestResponse
    {
        $url = route('changes.line', [$change->id, ...$query]);
        // The form with the boxes is the first one of the page, before the questions about what is hard to take back.
        $form = explode('<details', explode('<main>', $this->switchTo($who)->get($url)->assertOk()->getContent())[1])[0];
        foreach (['version', 'form_key', 'whole'] as $hidden) {
            if (preg_match('~<input type="hidden" name="'.$hidden.'" value="([^"]*)"~', $form, $found)) {
                $typed += [$hidden => $found[1]];
            }
        }
        // An empty box is sent as well.
        preg_match_all('~<(?:input|select)(?![^>]*type="(?:radio|hidden)")[^>]* name="(\w+)"~', $form, $boxes);
        $typed += array_fill_keys($boxes[1], '');

        return $this->from($url)->post($url, $typed);
    }

    /** The same, and the page that the person sees after it. */
    private function answered(Change $change, array $query, array $typed): TestResponse
    {
        $this->write($change, $query, $typed)->assertRedirect(route('changes.line', [$change->id, ...$query]));

        return $this->get(route('changes.line', [$change->id, ...$query]));
    }

    /** The table of the request, row by row, in the words of the page. */
    private function rows(Change $change, string $who = 'estimator'): array
    {
        $page = $this->switchTo($who)->get(route('changes.show', $change->id))->assertOk()->getContent();
        preg_match('~<section id="movqeler">.*?<tbody>(.*?)</tbody>~s', $page, $table);
        preg_match_all('~<tr>(.*?)</tr>~s', $table[1] ?? '', $rows);

        return array_map(fn (string $row) => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['<br>', '</td>', '</strong>'], [' ', ' | ', ' '], $row))))), $rows[1]);
    }

    /** @return list<string> the codes of the lines that the list offers */
    private function offered(TestResponse $page): array
    {
        preg_match_all('~<a class="row"[^>]*><strong><span class="code">([^<]+)</span>~', $page->getContent(), $found);

        return $found[1];
    }

    // ---- the numbers of the task

    public function test_more_of_a_line_at_another_price_is_a_line_of_its_own(): void
    {
        $this->line('1', '100');
        $this->signed(['amount' => '2200', 'difference_reason' => null]);
        $change = $this->changeAsked();

        // The one orange button leads to the list, and from there to the line.
        $this->switchTo('estimator')->get(route('changes.show', $change->id))->assertSee('<a class="btn" href="'.route('changes.line', $change->id).'">Mövqe əlavə et</a>', false);
        $line = EstimateLine::sole();
        $this->page($change)->assertSee('Hansı mövqe dəyişir?')->assertSee(route('changes.line', [$change->id, 'movqe' => $line->id]))->assertSee('100 m²');
        $this->page($change, ['movqe' => $line->id])->assertSeeInOrder(['Müqavilədə', '100 m²', 'İndi smetada', '100 m²', 'Görülüb', '0 m²', 'Satış qiyməti', '22,00 AZN', 'Artır', 'Azalır', 'Dəyişmir']);

        $this->write($change, ['movqe' => $line->id], ['way' => 'more', 'quantity' => '40', 'price' => '25'])
            ->assertRedirect(route('changes.show', $change->id).'#movqeler')->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(['B01, yeni | Dam örtüyü B01-001 mövqeyinin davamı, başqa qiymətlə | yoxdur | yoxdur | 40 m² 25,00 AZN | +40 m² +1 000,00 AZN | Dəyiş |'], $this->rows($change));
        $this->assertStringContainsString('2 200,00 AZN 3 200,00 AZN +1 000,00 AZN', $this->said($this->get(route('changes.show', $change->id))));

        // The form remembers what was said, and to say it again is no mistake.
        $this->page($change, ['movqe' => $line->id])->assertSee('value="more" required checked', false)->assertSee('name="quantity" value="40"', false)->assertSee('value="25"', false);
        $this->write($change, ['movqe' => $line->id], ['way' => 'more', 'quantity' => '40', 'price' => '25'])->assertSessionHas('warning');
        $this->assertSame(1, $change->lines()->count());

        // 40 at the former price instead: the line itself becomes longer.
        $this->write($change, ['movqe' => $line->id], ['way' => 'more', 'quantity' => '40', 'price' => ''])->assertSessionHas('success');
        $this->assertSame(['B01-001 | Dam örtüyü | 100 m² 22,00 AZN | 100 m² 22,00 AZN | 140 m² 22,00 AZN | +40 m² +880,00 AZN | Dəyiş |'], $this->rows($change));
    }

    public function test_what_is_done_keeps_its_price(): void
    {
        $line = $this->line('1', '500', more: ['sale_price' => '25']);
        $this->signed(['amount' => '12500', 'difference_reason' => null]);
        $this->approve($this->reported([[$line, '300']]));
        $change = $this->changeAsked();

        $this->page($change, ['movqe' => $line->id])->assertSeeInOrder(['Görülüb', '300 m²'])->assertSee('yalnız hələ görülməmiş işə');
        $this->write($change, ['movqe' => $line->id], ['way' => 'same', 'price' => '27'])->assertSessionHasNoErrors()->assertSessionHas('success');
        // The line keeps what is done, and its part stands right behind it.
        $this->assertSame([
            'B01-001 | Dam örtüyü | 500 m² 25,00 AZN | 500 m² 25,00 AZN | 300 m² 25,00 AZN | -200 m² -5 000,00 AZN | Dəyiş |',
            'B01, yeni | Dam örtüyü B01-001 mövqeyinin davamı, başqa qiymətlə | yoxdur | yoxdur | 200 m² 27,00 AZN | +200 m² +5 400,00 AZN | Dəyiş |',
        ], $this->rows($change));
        $this->assertStringContainsString('12 500,00 AZN 12 900,00 AZN +400,00 AZN', $this->said($this->get(route('changes.show', $change->id))));
        // The person has said one thing, and reads it as one.
        $this->page($change, ['movqe' => $line->id])->assertSee('value="same" required checked', false)->assertSee('name="quantity" value=""', false)->assertSee('value="27"', false)->assertSee('qiymət 27,00 AZN');
    }

    public function test_less_than_what_is_done_is_refused_at_its_box(): void
    {
        $line = $this->line('1', '500');
        $this->signed();
        $this->approve($this->reported([[$line, '180']], daysAgo: 1));
        $this->reported([[$line, '30']]);
        $change = $this->changeAsked();

        $this->write($change, ['movqe' => $line->id], ['way' => 'less', 'quantity' => '310'])->assertSessionHasErrors(['quantity' => 'Artıq 210 m² görülüb, bundan az ola bilməz.']);
        // What was typed stands there still, and the sentence stands at its box.
        $this->answered($change, ['movqe' => $line->id], ['way' => 'less', 'quantity' => '310'])->assertSee('value="less" required checked', false)->assertSee('name="quantity" value="310"', false)
            ->assertSeeInOrder(['id="quantity"', 'role="alert">Artıq 210 m² görülüb'], false);
        $this->assertSame(0, $change->lines()->count());
        // Exactly as much as is done may be left, and something is done, so the line itself stays.
        $this->write($change, ['movqe' => $line->id], ['way' => 'less', 'quantity' => '290'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertStringContainsString('210 m²', $this->rows($change)[0]);
        $this->page($change, ['movqe' => $line->id])->assertDontSee('Bəli, çıxar')->assertSee('ona görə onu smetadan çıxarmaq olmaz');
        $url = route('changes.line', [$change->id, 'movqe' => $line->id, 'cixar' => 1]);
        $form = route('changes.line', [$change->id, 'movqe' => $line->id]);
        $mark = $this->versionOf($form);
        $this->from($form)->followingRedirects()->post($url, ['version' => $mark])->assertSee(ChangeCheck::WORKED);
        $this->assertSame(['volume'], $change->lines()->pluck('what')->all());
    }

    // ---- what is typed

    public function test_the_form_says_what_is_missing_and_what_does_not_fit(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $change = $this->changeAsked();
        $query = ['movqe' => $line->id];

        $this->write($change, $query, [])->assertSessionHasErrors(['way' => 'Həcm artır, yoxsa azalır? Seçin.', 'quantity' => 'Nə qədər? Fərqi rəqəmlə yazın.']);
        $this->write($change, $query, ['way' => 'more'])->assertSessionHasErrors(['quantity' => 'Nə qədər? Fərqi rəqəmlə yazın.']);
        $this->write($change, $query, ['way' => 'less', 'quantity' => 'on'])->assertSessionHasErrors(['quantity' => 'Rəqəm yazın. Məsələn: 12,5']);
        $this->write($change, $query, ['way' => 'less', 'quantity' => '-5'])->assertSessionHasErrors(['quantity' => 'Rəqəm mənfi ola bilməz.']);
        $this->write($change, $query, ['way' => 'more', 'quantity' => '0'])->assertSessionHasErrors(['quantity' => 'Sıfırdan böyük rəqəm yazın.']);
        // The volume stays as it is, and a difference of it is written all the same: nobody can guess which of the two was meant.
        $this->write($change, $query, ['way' => 'same', 'quantity' => '5', 'price' => '25'])->assertSessionHasErrors(['quantity' => 'Həcm dəyişmirsə, bu xananı boşaldın. Dəyişirsə, “Artır” və ya “Azalır” seçin.']);
        $this->write($change, $query, ['way' => 'same'])->assertSessionHasErrors(['price' => 'Həcm dəyişmirsə, yeni qiyməti yazın.']);
        $this->write($change, $query, ['way' => 'same', 'price' => '22,00'])->assertSessionHasErrors('quantity');
        $this->write($change, $query, ['way' => 'less', 'quantity' => '100'])->assertSessionHasErrors(['quantity' => ChangeCheck::NOTHING]);
        $this->write($change, $query, ['way' => 'up', 'quantity' => '5'])->assertSessionHasErrors('way');
        $this->assertSame(0, $change->lines()->count());

        // As people write numbers here, and 0 is a price as well: the company pays for it.
        $this->write($change, $query, ['way' => 'more', 'quantity' => '1 200,5', 'price' => '0'])->assertSessionHasNoErrors();
        $this->assertSame([['add', '1200.5000', '0.0000']], $change->lines()->get()->map(fn (ChangeLine $row) => [$row->what, $row->quantity, $row->sale_price])->all());
    }

    public function test_a_line_is_taken_out_and_comes_back(): void
    {
        [$roof, $wall] = [$this->line('1', '100'), $this->line('2', '50', more: ['name' => 'Divar', 'sale_price' => '8'])];
        $this->signed();
        $change = $this->changeAsked();

        $this->page($change, ['movqe' => $wall->id])->assertSee('Smetadan çıxar')->assertSee('Təsdiqdən sonra onun bütün həcmi (50 m²) smetadan çıxacaq.');
        $out = route('changes.line', [$change->id, 'movqe' => $wall->id, 'cixar' => 1]);
        $mark = $this->versionOf(route('changes.line', [$change->id, 'movqe' => $wall->id]));
        $this->post($out, ['version' => $mark])->assertRedirect(route('changes.show', $change->id).'#movqeler')->assertSessionHas('success');
        $this->assertSame(['B01-002 | Divar smetadan çıxır | 50 m² 8,00 AZN | 50 m² 8,00 AZN | çıxır | -50 m² -400,00 AZN | Dəyiş |'], $this->rows($change));
        // Pressed twice, it was done once and nobody is blamed.
        $this->post($out, ['version' => $mark])->assertSessionHasNoErrors()->assertSessionHas('warning');
        // It is not offered a second time, and can be thought over again.
        $this->page($change, ['movqe' => $wall->id])->assertDontSee('Bəli, çıxar')->assertSee('Bu sorğuda yazılıb')->assertSee('smetadan çıxır')->assertSee('Sorğudan sil');
        $this->changeApproved($change);

        $this->assertTrue($wall->refresh()->isRemoved());
        $change = $this->changeAsked();
        $page = $this->page($change);
        // What is there stands first.
        $this->assertSame(['B01-001', 'B01-002'], $this->offered($page));
        $page->assertSee('smetadan çıxarılıb')->assertSee('smetada yoxdur');
        $this->page($change, ['movqe' => $wall->id])->assertSeeInOrder(['Müqavilədə', '50 m²', 'İndi smetada', 'yoxdur'])->assertSee('name="quantity" type="text"  value="50"', false)->assertSee('name="price" type="text"  value="8"', false)
            ->assertSee('Smetaya qaytar')->assertDontSee('Bəli, çıxar')->assertDontSee('Artır');
        // "+45" of nothing makes no sense: here the whole volume is written.
        $this->write($change, ['movqe' => $wall->id], ['quantity' => '45', 'price' => '9'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(['B01-002 | Divar smetaya qayıdır | 50 m² 8,00 AZN | yoxdur | 45 m² 9,00 AZN | +45 m² +405,00 AZN | Dəyiş |'], $this->rows($change));
        $this->page($change, ['movqe' => $wall->id])->assertSee('name="quantity" type="text"  value="45"', false)->assertSee('Sorğudan sil');
        $this->changeApproved($change);
        $this->assertSame([false, '45.0000', '9.0000'], [$wall->refresh()->isRemoved(), $wall->quantity, $wall->sale_price]);
        $this->assertSame('100.0000', $roof->refresh()->quantity);
    }

    public function test_a_form_about_a_line_that_has_gone_or_come_back_meanwhile_writes_nothing(): void
    {
        [$roof, $wall] = [$this->line('1', '100'), $this->line('2', '50', more: ['name' => 'Divar'])];
        $this->signed();
        [$change, $other] = [$this->changeAsked(), $this->changeAsked(['what' => 'Divar lazım deyil'])];
        $url = route('changes.line', [$change->id, 'movqe' => $wall->id]);
        $mark = $this->switchTo('estimator')->versionOf($url);
        $this->changeApproved($this->changeRow($other, $wall, isOut: true));

        // 40 more of a line was meant. The same number would now be all that there is of it.
        $this->switchTo('estimator')->post($url, ['way' => 'more', 'quantity' => '40', 'version' => $mark])->assertRedirect($url)->assertSessionHas('warning', 'Bu mövqe artıq smetadan çıxarılıb. Yazdıqlarınız saxlanılmadı: həcmi yenidən yoxlayın.');
        $this->post("{$url}&cixar=1", ['version' => $mark])->assertRedirect($url)->assertSessionHas('warning');
        $this->assertSame(0, $change->lines()->count());

        $mark = $this->versionOf($url);
        $this->changeApproved($this->changeRow($this->changeAsked(['what' => 'Divar lazımdır']), $wall->refresh(), '50', '22'));
        $this->switchTo('estimator')->post($url, ['whole' => '1', 'quantity' => '50', 'price' => '22', 'version' => $mark])->assertRedirect($url)->assertSessionHas('warning', 'Bu mövqe artıq smetaya qaytarılıb. Yazdıqlarınız saxlanılmadı: həcmi yenidən yoxlayın.');
        $this->assertSame(0, $change->lines()->count());
    }

    /** What was written about a line is about the line of that day. The form asks anew and says why. */
    public function test_the_form_says_what_has_changed_about_the_line_since_the_request_was_counted(): void
    {
        $wall = $this->line('2', '50', more: ['name' => 'Divar']);
        $this->line('1', '100');
        $this->signed();
        $change = $this->changeRow($this->changeAsked(), $wall, '10');
        $this->changeApproved($this->changeRow($this->changeAsked(['what' => 'Divar lazım deyil']), $wall, isOut: true));

        // 10 was the difference. As the whole volume it would be wrong, so the former volume is proposed.
        $this->page($change, ['movqe' => $wall->id])->assertSee('Bu sorğuda yazılıb')->assertSee('+10 m²')->assertSee('mövqe smetadan çıxarılıb')->assertSee('name="quantity" type="text"  value="50"', false);
        $this->write($change, ['movqe' => $wall->id], ['quantity' => '60', 'price' => '22'])->assertSessionHas('success');
        $this->assertSame(['add'], $change->lines()->pluck('what')->all());
        $this->assertSame([], (new ChangeCheck($change->fresh()))->touched());
    }

    public function test_the_part_at_another_price_and_other_open_requests_stand_beside_the_line(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $this->changeInForce($line, '40', '25');
        $part = EstimateLine::where('seq', '2')->sole();
        $this->changeRow($other = $this->changeAsked(['what' => 'Dam kiçilir']), $line, '-10');
        $change = $this->changeAsked(['what' => 'Dam böyüyür']);

        // A line and its part are one work: each of them leads to the other.
        $this->page($change, ['movqe' => $line->id])->assertSee('Eyni iş başqa qiymətlə')->assertSee(route('changes.line', [$change->id, 'movqe' => $part->id]))->assertSee('B01-002')->assertSee('40 m²')->assertSee('25,00 AZN')
            ->assertSeeInOrder(['Bu mövqe başqa açıq sorğularda da var', 'Dəyişiklik № 2', '-10 m²', 'Hesablanır'])->assertSee(route('changes.show', $other->id));
        $this->page($change, ['movqe' => $part->id])->assertSee(route('changes.line', [$change->id, 'movqe' => $line->id]))->assertSeeInOrder(['Müqavilədə', 'yoxdur', 'İndi smetada', '40 m²'])->assertDontSee('Bu mövqe başqa açıq sorğularda da var');
        // The request itself is none of the others.
        $this->page($other, ['movqe' => $line->id])->assertDontSee('Bu mövqe başqa açıq sorğularda da var')->assertSee('Bu sorğuda yazılıb');
        $this->changesBy('manager')->withdraw($other, $this->people['manager'], 'Lazım deyil');
        $this->page($change, ['movqe' => $line->id])->assertDontSee('Bu mövqe başqa açıq sorğularda da var');
    }

    // ---- a line that the estimate does not have

    public function test_a_new_line(): void
    {
        $this->line('1', '100');
        $this->line('1', '30', 'B02', ['section' => 'Divar işləri', 'name' => 'Suvaq']);
        $this->signed();
        $change = $this->changeAsked();
        $this->page($change)->assertSee('href="'.route('changes.line', [$change->id, 'yeni' => 1]).'">Yeni mövqe</a>', false);
        // The sections that are there already are offered, so that nobody writes the same one in two ways.
        $page = $this->page($change, ['yeni' => 1])->assertSee('<option value="Dam işləri"></option>', false)->assertSee('<option value="Divar işləri"></option>', false)->assertDontSee('Alış')->assertDontSee('Hansı smetaya?');
        $this->assertSame(1, substr_count($page->getContent(), 'class="btn"'));

        $site = $this->project->sites()->where('code', 'B02')->sole();
        $typed = ['name' => 'Pəncərə  altlığı', 'kind' => 'both', 'site_id' => $site->id, 'section' => 'Pəncərələr', 'unit' => 'm', 'quantity' => '12,5', 'price' => '18', 'form_key' => $this->key()];
        $this->write($change, ['yeni' => 1], $typed)->assertRedirect(route('changes.show', $change->id).'#movqeler')->assertSessionHas('success', '“Pəncərə altlığı” sorğuya yazıldı. Smetaya yalnız təsdiqdən sonra düşəcək.');
        $this->write($change, ['yeni' => 1], $typed)->assertSessionHasNoErrors()->assertSessionHas('warning', '“Pəncərə altlığı” artıq yazılıb, təkrar yazılmadı.');
        $row = $change->lines()->sole();
        $this->assertSame(['add', null, 'Pəncərə altlığı', 'Pəncərələr', 'm', '12.5000', '18.0000', null, null], [$row->what, $row->estimate_line_id, $row->name, $row->section, $row->unit, $row->quantity, $row->sale_price, $row->purchase_price, $row->labor_price]);
        $this->assertSame(['B02, yeni | Pəncərə altlığı yeni mövqe | yoxdur | yoxdur | 12,5 m 18,00 AZN | +12,5 m +225,00 AZN | Dəyiş |'], $this->rows($change));

        // The next one is mostly for the same place.
        $this->page($change, ['yeni' => 1])->assertSee('<option value="'.$site->id.'" selected>', false)->assertSee('value="Pəncərələr"', false);
        // It is put right by itself, and may be dropped. A second press finds nothing, and that is what was asked for.
        $this->assertSame(route('changes.line', [$change->id, 'setir' => $row->id]), ChangeCheck::urlOf($row));
        $this->write($change, ['setir' => $row->id], ['quantity' => '15'] + $typed)->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('15.0000', $row->refresh()->quantity);
        $this->page($change, ['setir' => $row->id])->assertSee('Yeni mövqeni düzəlt')->assertSee('name="quantity" type="text"  value="15"', false);
        $drop = route('changes.line.drop', [$change->id, $row->id]);
        $this->delete($drop)->assertRedirect(route('changes.show', $change->id))->assertSessionHas('success', 'Mövqe sorğudan silindi. Smeta dəyişmir.');
        $this->delete($drop)->assertSessionHas('success');
        $this->assertSame(0, $change->lines()->count());
    }

    public function test_a_new_line_says_what_is_missing(): void
    {
        $this->line('1', '100');
        $this->line('1', '100', 'B02');
        $this->signed();
        $change = $this->changeAsked();
        $this->write($change, ['yeni' => 1], [])->assertSessionHasErrors([
            'name' => 'İşin və ya materialın adını yazın.', 'section' => 'Bölməni yazın.', 'unit' => 'Nə ilə ölçülür? Məsələn: m², m³, ədəd.', 'quantity' => 'Nə qədər lazımdır? Rəqəm yazın.', 'site_id' => 'Binanı seçin.',
            'price' => 'Satış qiymətini yazın. Sifarişçi bunun üçün pul vermirsə, 0 yazın.', 'kind',
        ]);
        $other = $this->makeProject('Bağça');
        $this->line('1', '5', 'B07', project: $other);
        $foreign = $other->sites()->where('code', 'B07')->sole()->id;
        $this->write($change, ['yeni' => 1], ['name' => 'Qapı', 'kind' => 'door', 'site_id' => $foreign, 'section' => 'Qapılar', 'unit' => 'ədəd', 'quantity' => '0', 'price' => 'pulsuz'])->assertSessionHasErrors(['kind', 'site_id', 'quantity', 'price']);
        $this->answered($change, ['yeni' => 1], ['name' => 'Qapı', 'section' => 'Qapılar'])->assertSee('value="Qapı"', false)->assertSee('value="Qapılar"', false);
        $this->assertSame(0, $change->lines()->count());
    }

    /** Whoever does not see the costs has no boxes for them. What such a person sends all the same is not taken, and what a colleague has written there stays. */
    public function test_the_costs_of_a_new_line_are_for_those_who_see_them(): void
    {
        $this->line('1', '100');
        $this->signed();
        $change = $this->changeAsked();
        $typed = ['name' => 'Qapı', 'kind' => 'both', 'site_id' => $this->project->sites()->where('code', 'B01')->sole()->id, 'section' => 'Qapılar', 'unit' => 'ədəd', 'quantity' => '2', 'price' => '300', 'form_key' => $this->key()];
        $costs = ['purchase_price' => '200', 'labor_price' => '30,5', 'note' => 'Endirim var'];
        $this->write($change, ['yeni' => 1], [...$typed, ...$costs])->assertSessionHas('success');
        $row = $change->lines()->sole();
        $this->assertSame([null, null, null], [$row->purchase_price, $row->labor_price, $row->note]);

        $this->page($change, ['setir' => $row->id], 'director')->assertSee('Alış, AZN')->assertSee('İşçilik, AZN')->assertSee('Qeyd');
        $this->write($change, ['setir' => $row->id], [...$typed, ...$costs], 'director')->assertSessionHas('success');
        $this->assertSame(['200.0000', '30.5000', 'Endirim var'], [$row->refresh()->purchase_price, $row->labor_price, $row->note]);

        $page = $this->page($change, ['setir' => $row->id])->assertDontSee('Alış')->assertDontSee('Endirim var');
        $this->assertStringNotContainsString('200', strip_tags($page->getContent()));
        $this->write($change, ['setir' => $row->id], ['quantity' => '3', 'purchase_price' => '1', 'labor_price' => ''] + $typed)->assertSessionHas('success');
        $this->assertSame(['3.0000', '200.0000', '30.5000', 'Endirim var'], [$row->refresh()->quantity, $row->purchase_price, $row->labor_price, $row->note]);
        // The director can also take a price away again: then it is not known any more, and that is no zero.
        $this->write($change, ['setir' => $row->id], ['purchase_price' => '', 'labor_price' => '30,5'] + $typed, 'director')->assertSessionHas('success');
        $this->assertNull($row->refresh()->purchase_price);
    }

    /** Under two numbers one work would be counted and bought twice. */
    public function test_what_is_there_already_is_no_new_line(): void
    {
        $this->line('1', '100', more: ['name' => 'PVC boru', 'spec' => 'Ø20', 'unit' => 'm']);
        $this->line('1', '100', 'B02');
        $this->signed();
        $change = $this->changeAsked();
        [$one, $two] = array_map(fn (string $code) => $this->project->sites()->where('code', $code)->value('id'), ['B01', 'B02']);
        $typed = ['name' => 'pvc  boru', 'spec' => 'ø20', 'kind' => 'both', 'site_id' => $one, 'section' => 'Dam işləri', 'unit' => 'M', 'quantity' => '5', 'price' => '3'];
        $this->write($change, ['yeni' => 1], $typed)->assertSessionHasErrors(['name' => 'Smetada belə mövqe var: B01-001. Onun həcmini və ya qiymətini dəyişmək üçün siyahıdan onu seçin.']);
        // In another building, of another mark, in another section or in another unit it is another thing.
        foreach ([['site_id' => $two], ['spec' => 'Ø25'], ['section' => 'Fasad'], ['unit' => 'kq']] as $more) {
            $this->write($change, ['yeni' => 1], $more + $typed)->assertSessionHasNoErrors()->assertSessionHas('success');
        }
        $this->write($change, ['yeni' => 1], ['spec' => 'Ø25'] + $typed)->assertSessionHasErrors(['name' => 'Bu mövqe bu sorğuda artıq var. Həcmini və qiymətini orada düzəldin.']);
        $this->assertSame(4, $change->lines()->count());
        // To put a line right is not to write it a second time, and it cannot be turned into its neighbour either.
        $row = $change->lines()->where('spec', 'Ø25')->sole();
        $this->write($change, ['setir' => $row->id], ['spec' => 'Ø25', 'quantity' => '6'] + $typed)->assertSessionHasNoErrors();
        $this->write($change, ['setir' => $row->id], ['spec' => 'Ø20', 'section' => 'Fasad'] + $typed)->assertSessionHasErrors('name');
    }

    public function test_a_line_of_one_of_two_estimates(): void
    {
        $this->line('1', '100');
        $second = Estimate::create(['project_id' => $this->project->id, 'number' => 'S-2', 'vat' => 'ƏDV-siz', 'file' => 'y.xlsx', 'user_id' => $this->people['director']->id]);
        $this->signed();
        $change = $this->changeAsked();
        $this->page($change, ['yeni' => 1])->assertSee('Hansı smetaya?')->assertSee('Smeta S-2');
        $typed = ['name' => 'Qapı', 'kind' => 'both', 'site_id' => $this->project->sites()->where('code', 'B01')->sole()->id, 'section' => 'Qapılar', 'unit' => 'ədəd', 'quantity' => '2', 'price' => '300'];
        $this->write($change, ['yeni' => 1], $typed)->assertSessionHasErrors('estimate_id');
        $this->write($change, ['yeni' => 1], [...$typed, 'estimate_id' => $second->id])->assertSessionHasNoErrors();
        $this->assertSame($second->id, $change->lines()->sole()->estimate_id);
    }

    /** A contract can be signed before the first estimate is there. A line has no place to go to then, but the sum and the days can change all the same. */
    public function test_before_the_first_estimate_there_is_no_line_to_write(): void
    {
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach(array_column($this->people, 'id'));
        $bridge->estimates()->delete();
        [$school, $this->project] = [$this->project, $bridge];
        $this->signed();
        $this->ask($this->line('1', '10', project: $school), '5', ['movqe' => null, 'esas' => 'yox', 'name' => 'Boru', 'unit' => 'm', 'site_id' => $bridge->sites()->create(['code' => 'B01', 'name' => 'Körpü'])->id, 'extra_reason' => 'Lazımdır']);
        $extra = ExtraMaterial::sole();
        $change = $this->changeAsked();
        $nothing = 'Layihənin smetası hələ yüklənməyib. Yalnız məbləğ dəyişirsə, bunu sorğunun səhifəsində yazın. Müddəti layihə rəhbəri yazır.';
        $this->page($change)->assertSee($nothing)->assertDontSee('Yeni mövqe')->assertDontSee('Boru');
        $this->page($change, ['q' => 'boru'])->assertSee($nothing);
        $this->page($change, who: 'manager')->assertSee('Layihənin smetası hələ yüklənməyib. Yalnız məbləğ və ya müddət dəyişirsə, bunu sorğunun səhifəsində yazın.');
        $this->page($change, who: 'director')->assertSee('Əvvəlcə layihənin səhifəsində “Smeta yüklə” düyməsini basın.');
        $this->switchTo('estimator');
        // The forms cannot be reached by an old address either.
        $list = route('changes.line', $change->id);
        foreach ([['yeni' => 1], ['movqe' => $extra->ref()]] as $query) {
            $this->get($url = route('changes.line', [$change->id, ...$query]))->assertRedirect($list);
            $this->post($url, ['name' => 'Dam', 'section' => 'Dam', 'unit' => 'm²', 'kind' => 'both', 'quantity' => '5', 'price' => '10', 'site_id' => $bridge->sites()->value('id'), 'form_key' => $this->key()])->assertRedirect($list)->assertSessionHas('warning');
        }
        $this->assertSame(0, ChangeLine::count());
        $this->changesBy('estimator')->setAmount($change, $this->people['estimator'], '500', 'Endirim ləğv olunub', fn () => null);
        $this->changeDays($change, 3);
        $this->switchTo('manager')->get(route('changes.days', $change->id))->assertOk();
        $this->assertStringContainsString('200 500,00', $this->said($this->get(route('changes.show', $change->id))->assertOk()));
        $this->changeApproved($change);
        $this->assertSame(['200500.00', '2027-07-03'], [(string) $bridge->contract->refresh()->sum(), $bridge->contract->endsOn()->format('Y-m-d')]);
    }

    public function test_a_material_from_outside_the_estimate_becomes_a_line(): void
    {
        $parent = $this->line('1', '100');
        $this->signed();
        $this->ask($parent, '100', ['movqe' => null, 'esas' => 'yox', 'name' => 'Mis boru', 'unit' => 'm', 'site_id' => $parent->site_id, 'extra_reason' => 'Sifarişçi istəyib']);
        $extra = ExtraMaterial::sole();
        $this->bring($extra, '100');
        $change = $this->changeAsked();
        $this->assertSame(['B01-001', $extra->code()], $this->offered($this->page($change)));

        // Its building and its unit are those of the orders and of the stock, and as much as is there already is proposed.
        $this->page($change, ['movqe' => $extra->ref()])->assertSee('Bu, smetadan kənar materialdır')->assertSee('value="Mis boru"', false)->assertSee('name="quantity" type="text"  value="100"', false)
            ->assertDontSee('name="unit"', false)->assertDontSee('name="site_id"', false)->assertDontSee('<option value="work"', false);
        $typed = ['name' => 'Mis boru', 'kind' => 'both', 'section' => 'Santexnika', 'quantity' => '130', 'price' => '12', 'unit' => 'kq', 'site_id' => 999999];
        $this->write($change, ['movqe' => $extra->ref()], $typed)->assertSessionHasNoErrors()->assertSessionHas('success');
        $row = $change->lines()->sole();
        $this->assertSame([$extra->id, 'm', $parent->site_id, '130.0000'], [$row->extra_material_id, $row->unit, $row->site_id, $row->quantity]);
        $this->assertStringContainsString('smetadan kənar material, smetaya daxil olur', $this->rows($change)[0]);

        // From the list it leads to what is written already, and once it is in force to the line that it has become.
        $this->page($change)->assertSee('Bu sorğuda: +130 m, qiymət 12,00 AZN');
        $this->get(route('changes.line', [$change->id, 'movqe' => $extra->ref()]))->assertRedirect(route('changes.line', [$change->id, 'setir' => $row->id]));
        $this->page($change, ['setir' => $row->id])->assertSee($extra->code())->assertDontSee('name="unit"', false);
        $this->write($change, ['setir' => $row->id], ['quantity' => '140'] + $typed)->assertSessionHas('success');
        $this->changeApproved($change);
        $line = $extra->refresh()->line;
        $next = $this->changeAsked();
        $this->switchTo('estimator')->get(route('changes.line', [$next->id, 'movqe' => $extra->ref()]))->assertRedirect(route('changes.line', [$next->id, 'movqe' => $line->id]));
        $this->assertSame(['B01-001', $line->code()], $this->offered($this->page($next)));
    }

    // ---- two people, old pages, foreign addresses

    public function test_what_a_colleague_has_written_about_the_line_is_not_written_over_unseen(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $change = $this->changeAsked();
        $url = route('changes.line', [$change->id, 'movqe' => $line->id]);
        $mark = $this->switchTo('estimator')->versionOf($url);
        $this->changeRow($change, $line, '10', who: 'manager');

        $this->followingRedirects()->switchTo('estimator')->from($url)->post($url, ['way' => 'more', 'quantity' => '40', 'version' => $mark])
            ->assertSee('Siz yazarkən başqa əməkdaş bu mövqeni dəyişib. Sizin yazdıqlarınız aşağıda qalıb: yoxlayın və yenidən saxlayın.')->assertSee('name="quantity" value="40"', false)->assertSee('+10 m²');
        $this->assertSame('10.0000', $change->lines()->sole()->quantity);
        // The page has shown it now, so the same press writes it.
        $this->write($change, ['movqe' => $line->id], ['way' => 'more', 'quantity' => '40']);
        $this->assertSame('40.0000', $change->lines()->sole()->quantity);
        // A colleague who has written just the same stands in nobody's way.
        $mark = $this->versionOf($url);
        $this->changeRow($change, $line, '45', who: 'manager');
        $this->switchTo('estimator')->from($url)->post($url, ['way' => 'more', 'quantity' => '45', 'version' => $mark])->assertSessionHasNoErrors()->assertSessionHas('warning', 'B01-001 haqqında bu artıq yazılıb, heç nə dəyişmədi.');
    }

    public function test_a_new_line_that_a_colleague_has_dropped_is_not_lost(): void
    {
        $this->line('1', '100');
        $this->signed();
        $change = $this->changeAsked();
        $row = $this->changeNew($change, 'Qapı', '2', '300');
        $url = route('changes.line', [$change->id, 'setir' => $row->id]);
        $mark = $this->switchTo('estimator')->versionOf($url);
        $this->changesBy('manager')->drop($change, $this->people['manager'], $row);

        $this->switchTo('estimator')->get($url)->assertRedirect(route('changes.show', $change->id))->assertSessionHas('warning', 'Bu mövqe sorğudan artıq silinib.');
        $this->followingRedirects()->post($url, ['name' => 'Dəmir qapı', 'section' => 'Qapılar', 'quantity' => '3', 'version' => $mark])
            ->assertSee('Bu mövqe siz yazarkən sorğudan silinib. Yazdıqlarınız aşağıda qalıb')->assertSee('value="Dəmir qapı"', false)->assertSee('name="form_key"', false)->assertSee('Əlavə et');
        $this->assertSame(0, $change->lines()->count());
    }

    public function test_only_those_who_count_and_only_while_it_is_counted(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $change = $this->changeAsked();
        foreach (['foreman', 'finance', 'buyer', 'storekeeper'] as $who) {
            $this->switchTo($who)->get(route('changes.line', $change->id))->assertForbidden();
            $this->post(route('changes.line', [$change->id, 'movqe' => $line->id]), ['way' => 'more', 'quantity' => '5'])->assertForbidden();
            $this->delete(route('changes.line.drop', [$change->id, 1]))->assertForbidden();
        }
        $row = $this->changeRow($change, $line, '5')->lines()->sole();
        $this->changeForwarded($change);
        // The director reads these numbers now: what was open in another window says so and changes nothing.
        foreach (['estimator', 'manager', 'director'] as $who) {
            $this->switchTo($who)->get(route('changes.line', $change->id))->assertRedirect(route('changes.show', $change->id))->assertSessionHas('warning', 'Bu sorğunun hesabı bitib. Rəqəmləri dəyişmək üçün onu əvvəlcə yenidən hesablamağa qaytarmaq lazımdır.');
            $this->post(route('changes.line', [$change->id, 'movqe' => $line->id]), ['way' => 'more', 'quantity' => '7'])->assertSessionHas('warning');
            $this->delete(route('changes.line.drop', [$change->id, $row->id]))->assertSessionHas('warning');
        }
        $this->changesBy('manager')->withdraw($change->refresh(), $this->people['manager'], 'Lazım deyil');
        $this->switchTo('estimator')->get(route('changes.line', $change->id))->assertSessionHas('warning', 'Sorğunun vəziyyəti: “Geri götürülüb”. Onu indi dəyişmək olmaz.');
        $this->assertSame('5.0000', $row->refresh()->quantity);
    }

    public function test_the_address_leads_nowhere_else(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $change = $this->changeAsked();
        $other = $this->makeProject('Bağça');
        $foreign = $this->line('1', '5', 'B07', project: $other);
        $this->switchTo('estimator');
        foreach (["movqe={$foreign->id}", 'movqe=abc', 'movqe=e999999999', 'movqe=99999999999999999999', 'movqe=-1', 'setir=abc', 'setir=99999999999999999999'] as $query) {
            $this->get(route('changes.line', $change->id)."?{$query}")->assertNotFound();
            $this->post(route('changes.line', $change->id)."?{$query}", ['way' => 'more', 'quantity' => '1'])->assertNotFound();
        }
        $this->get(route('changes.line', $change->id).'?movqe[]=1')->assertBadRequest();
        // The rows about a line of the estimate are written at that line, not by themselves.
        $row = $this->changeRow($change, $line, '5')->lines()->sole();
        $this->switchTo('estimator')->get(route('changes.line', [$change->id, 'setir' => $row->id]))->assertRedirect(route('changes.show', $change->id));

        $stranger = $this->person('kenar', [Role::Estimator]);
        $this->switchTo($stranger)->get(route('changes.line', $change->id))->assertNotFound();
        $this->post(route('changes.line', [$change->id, 'movqe' => $line->id]), ['way' => 'more', 'quantity' => '5'])->assertNotFound();
        $this->delete(route('changes.line.drop', [$change->id, $row->id]))->assertNotFound();
        // A row of another request is not dropped by this address.
        $second = $this->changeAsked(['what' => 'Başqa']);
        $this->switchTo('estimator')->delete(route('changes.line.drop', [$second->id, $row->id]));
        $this->assertTrue($row->exists());
    }

    // ---- long lists

    public function test_the_list_offers_the_first_ones_and_finds_the_others_by_their_name(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            $this->line((string) $i, '10', $i % 2 ? 'B01' : 'B02', ['name' => "İş növü {$i}", 'section' => $i === 60 ? 'Fasad' : 'Dam işləri', 'kind' => $i === 60 ? 'work' : 'both']);
        }
        $this->signed();
        $change = $this->changeRow($this->changeAsked(), EstimateLine::where('seq', '3')->sole(), '-4', '25');
        $page = $this->page($change);
        $this->assertCount(50, $this->offered($page));
        $page->assertSee('60 mövqedən ilk 50-si göstərilir')->assertSee('Bu sorğuda: -4 m², qiymət 25,00 AZN');
        // A work without any material can be changed as well.
        $this->assertSame(['B02-060'], $this->offered($this->page($change, ['q' => 'fasad'])));
        $this->assertCount(30, $this->offered($this->page($change, ['bina' => 'B02'])));
        $this->page($change, ['q' => 'qapı'])->assertSee('Uyğun mövqe tapılmadı')->assertSee('“Yeni mövqe” düyməsini basın');
    }

    public function test_the_list_and_the_form_ask_no_more_of_a_long_estimate(): void
    {
        $add = function (int $from, int $to): void {
            for ($i = $from; $i <= $to; $i++) {
                $this->line((string) $i, '10', $i % 2 ? 'B01' : 'B02', ['name' => "İş növü {$i}"]);
            }
        };
        $add(1, 4);
        $this->signed();
        $change = $this->changeRow($this->changeRow($this->changeAsked(), EstimateLine::where('seq', '1')->sole(), '5'), EstimateLine::where('seq', '2')->sole(), '5', '30');
        $asked = function () use ($change): array {
            $count = 0;
            DB::listen(function () use (&$count): void {
                $count++;
            });
            $counts = [];
            foreach ([[], ['movqe' => EstimateLine::where('seq', '1')->value('id')], ['yeni' => 1]] as $query) {
                $this->switchTo('estimator');
                $count = 0;
                $this->get(route('changes.line', [$change->id, ...$query]))->assertOk();
                $counts[] = $count;
            }

            return $counts;
        };
        $few = $asked();
        $add(5, 30);
        foreach (EstimateLine::where('seq', '>', '4')->orderBy('id')->limit(12)->get()->load(['site', 'estimate']) as $line) {
            $this->changeRow($change, $line, '3', '30');
        }
        $this->assertSame($few, $asked());
    }
}
