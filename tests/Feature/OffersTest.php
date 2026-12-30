<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\Notice;
use App\Models\Offer;
use App\Models\Project;
use App\Support\Estimate\Totals;
use App\Support\Tender\Offers;
use App\Support\Tender\OfferSheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\BuildsProject;
use Tests\TestCase;

/** Versions of the price offer: made by the estimator, approved by the director, handed over to the customer. */
class OffersTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    /** What stands under the headings on top of the page. @return array<string, string> */
    private function sums(TestResponse $page): array
    {
        preg_match('/<dl class="sums">(.*?)<\/dl>/s', $page->getContent(), $list);
        preg_match_all('/<dt>([^<]+)<\/dt><dd[^>]*>\s*([^<]+?)\s*<\/dd>/', $list[1], $found);

        return array_combine($found[1], str_replace("\u{00A0}", ' ', $found[2]));
    }

    private function page(Offer $offer, string $query = ''): TestResponse
    {
        return $this->get(route('offers.show', $offer->id).$query)->assertOk();
    }

    /** Presses the button that counts prices from the cost. */
    private function countPrices(Offer $offer, string $way, string $more, string $query = ''): TestResponse
    {
        return $this->post(route('offers.save', $offer->id), [...$this->priceForm($offer, query: $query), 'action' => 'count', 'way' => $way, 'more' => $more]);
    }

    /** @return array<string, ?string> prices of the version by the number of the line */
    private function prices(Offer $offer): array
    {
        return Offers::rows($offer->refresh())->get()->mapWithKeys(fn (object $row) => [$row->seq => $row->sale_price === null ? null : (string) decimal($row->sale_price)])->all();
    }

    public function test_the_example_from_the_specification(): void
    {
        // 100 m², purchase 12, labour 5, 5 on top of each: unit cost 17, price 22, cost 1 700, sale 2 200, profit 500, margin 22,73%.
        $tender = $this->tender();
        $offer = $this->draftOffer($tender, null);
        $this->assertSame(['Satış dəyəri' => '0,00 AZN', 'Plan maya dəyəri' => '1 700,00 AZN', 'Plan mənfəəti' => '0,00 AZN', 'Marja (mənfəət ÷ satış)' => '–'], $this->sums($this->page($offer)->assertSee('1 mövqenin satış qiyməti yoxdur')));
        $this->countPrices($offer, 'sum', '5')->assertSessionHas('success', '1 mövqenin qiyməti hesablandı.')->assertSessionMissing('warning');
        $page = $this->page($offer)->assertSee('value="22"', false)->assertSeeInOrder(['17,00', azn('2200'), '500,00']);
        $this->assertSame(['Satış dəyəri' => '2 200,00 AZN', 'Plan maya dəyəri' => '1 700,00 AZN', 'Plan mənfəəti' => '500,00 AZN', 'Marja (mənfəət ÷ satış)' => '22,73%'], $this->sums($page));
        $this->assertStringNotContainsString('yoxdur', $page->getContent());
    }

    public function test_prices_are_counted_from_the_cost_to_the_qepik_and_only_where_it_is_known(): void
    {
        $tender = $this->tender(line: ['purchase_price' => '17.35', 'labor_price' => '6.47']);
        $this->line('2', '10', 'B02', ['name' => 'Beton', 'purchase_price' => '80', 'labor_price' => null, 'sale_price' => null], $tender);
        $this->line('3', '10', 'B02', ['name' => 'Taxta', 'kind' => 'material', 'purchase_price' => '430', 'labor_price' => '0', 'sale_price' => null], $tender);
        $this->line('4', '1', 'B02', ['name' => 'Təmizlik', 'kind' => 'work', 'purchase_price' => null, 'labor_price' => '3', 'sale_price' => null], $tender);
        $offer = $this->draftOffer($tender, null);
        // 23,82 + 7,5% = 25,6065; for a job alone there is nothing to buy.
        $this->countPrices($offer, 'percent', '7,5')->assertSessionHas('success', '3 mövqenin qiyməti hesablandı.')->assertSessionHas('warning', '1 mövqenin alış və ya işçilik qiyməti məlum deyil. Onların satış qiyməti hesablanmadı, əl ilə yazın.');
        $this->assertSame(['1' => '25.6100', '2' => null, '3' => '462.2500', '4' => '3.2300'], $this->prices($offer));

        // Only what the filter has found, and what was typed in another box before the button was pressed is kept.
        $beton = EstimateLine::where('name', 'Beton')->sole();
        $form = $this->priceForm($offer, [$beton->id => '104,125'], '?bina=B02');
        $this->assertCount(3, $form['rows']);
        $this->post(route('offers.save', $offer->id), [...$form, 'action' => 'count', 'way' => 'sum', 'more' => '0'])->assertRedirect(route('offers.show', [$offer->id, 'bina' => 'B02']));
        $this->assertSame(['1' => '25.6100', '2' => '104.1250', '3' => '430.0000', '4' => '3.0000'], $this->prices($offer));
        // The word that was searched for is no sum to add.
        $this->page($offer, '?q=taxta')->assertSee('id="more" name="more" type="text"  value=""', false);
        $this->countPrices($offer, 'sum', '1', '?q=taxta')->assertSessionHas('success', '1 mövqenin qiyməti hesablandı.');
        $this->assertSame(['1' => '25.6100', '2' => '104.1250', '3' => '431.0000', '4' => '3.0000'], $this->prices($offer));
        foreach ([['sum', ''], ['sum', '-1'], ['sum', 'beş'], ['x', '5'], ['percent', '9999999999'], ['', '5']] as [$way, $more]) {
            $this->countPrices($offer, $way, $more)->assertSessionHasErrors();
        }
        $this->assertSame(['1' => '25.6100', '2' => '104.1250', '3' => '431.0000', '4' => '3.0000'], $this->prices($offer));
    }

    public function test_a_version_without_a_price_somewhere_is_not_sent(): void
    {
        $tender = $this->tender();
        $this->line('2', '5', more: ['sale_price' => null], project: $tender);
        $offer = $this->draftOffer($tender, null);
        [$first, $second] = $tender->estimates()->sole()->lines()->pluck('id')->all();
        $send = fn (array $typed) => $this->post(route('offers.save', $offer->id), [...$this->priceForm($offer, $typed), 'action' => 'send']);
        $send([$first => '22'])->assertSessionHasErrors(['project' => '1 mövqenin satış qiyməti yoxdur. Onları yazın, sonra təklifi göndərin.']);
        // What has been typed is not lost.
        $this->assertSame(['1' => '22.0000', '2' => null], $this->prices($offer));
        $this->assertSame('draft', $offer->refresh()->status);
        // What the sums leave out is said, or they would not match for whoever counts them again. Of the profit only those hear who may see it.
        foreach (['manager' => '', 'estimator' => ' və mənfəətə'] as $who => $more) {
            $this->switchTo($who);
            $this->page($offer)->assertSee("1 mövqenin satış qiyməti yoxdur, satış dəyərinə{$more} daxil edilməyib.");
            $this->get(route('estimates.show', $offer->project->estimates()->sole()->id))->assertSee("Onlar satış dəyərinə{$more} daxil edilməyib.");
        }
        $this->page($offer, '?natamam=1')->assertSee('name="rows['.$second.']"', false)->assertDontSee('name="rows['.$first.']"', false);
        foreach (['-1' => 'Rəqəm mənfi ola bilməz.', 'abc' => 'Rəqəm yazın. Məsələn: 12,5', '1,23456' => 'Vergüldən sonra ən çox 4 rəqəm yazın.'] as $wrong => $why) {
            $send([$second => (string) $wrong])->assertSessionHasErrors(["rows.{$second}" => $why]);
        }
        // Zero is a price: this work is a gift.
        $send([$second => '0'])->assertSessionHasNoErrors();
        $this->assertSame(['sent', '2200.00'], [$offer->refresh()->status, (string) Totals::ofRows(Offers::rows($offer)->get())->sale]);
    }

    public function test_only_the_director_approves_and_only_what_is_on_the_page(): void
    {
        $tender = $this->tender();
        $offer = $this->draftOffer($tender);
        $approve = route('offers.approve', $offer->id);
        $this->switchTo('director')->post($approve, ['version' => 'x'])->assertSessionHasErrors('project');
        $this->switchTo('estimator')->post(route('offers.save', $offer->id), [...$this->priceForm($offer), 'action' => 'send'])->assertSessionHasNoErrors();
        $this->page($offer)->assertSee('Rəhbərin təsdiqi gözlənilir')->assertDontSee('name="rows', false)->assertDontSee('Excel yüklə');
        $this->assertSame(['offer'], Notice::where('notifiable_id', $this->people['director']->id)->pluck('type')->all());
        // Sent means that nobody changes the prices behind the director's back.
        $this->post(route('offers.save', $offer->id), ['action' => 'keep', 'rows' => [$tender->estimates()->sole()->lines()->sole()->id => '1'], 'version' => 'x'])->assertSessionHasErrors('project');
        foreach (['estimator', 'manager', 'finance', 'admin', 'foreman'] as $who) {
            $this->switchTo($who)->post($approve, ['version' => 'x'])->assertForbidden();
            $this->post(route('offers.back', $offer->id), ['reason' => 'x'])->assertForbidden();
        }

        $seen = $this->switchTo('director')->versionOf(route('offers.show', $offer->id));
        $this->page($offer)->assertSee('Təklifi təsdiqlə')->assertSee('22,73%');
        // Meanwhile the purchase price has gone up, and the profit is not what the director has seen.
        $line = $tender->estimates()->sole()->lines()->sole();
        $line->forceFill(['purchase_price' => '15'])->save();
        $this->post($approve, ['version' => $seen])->assertSessionHasErrors(['project' => 'Siz baxarkən smeta və ya qiymətlər dəyişib. Yeni rəqəmləri yoxlayın və yenidən təsdiqləyin.']);
        $this->assertSame(['sent', null], [$offer->refresh()->status, $offer->amount]);
        $this->approveOffer($offer)->assertSessionHasNoErrors();
        $this->assertSame(['approved', '2200.00', $this->people['director']->id], [$offer->refresh()->status, $offer->amount, $offer->approved_by]);
        $this->assertSame(['offer_ok'], Notice::where('notifiable_id', $this->people['estimator']->id)->whereNull('read_at')->pluck('type')->all());
        $this->assertSame([], Notice::where('notifiable_id', $this->people['director']->id)->whereNull('read_at')->pluck('type')->all());
        // The second press is no mistake.
        $this->post($approve, ['version' => 'x'])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('offer_lines')->where('offer_id', $offer->id)->count());
    }

    public function test_an_approved_version_never_changes(): void
    {
        $tender = $this->tender();
        $line = $tender->estimates()->sole()->lines()->sole();
        $offer = $this->offer($tender);
        $before = Offers::rows($offer)->get()->all();
        $line->forceFill(['quantity' => '120', 'name' => 'Dam örtüyü, yeni', 'sale_price' => '30', 'purchase_price' => '20'])->save();
        $this->line('2', '5', project: $tender);
        $this->assertEquals($before, Offers::rows($offer)->get()->all());
        $page = $this->switchTo('director')->page($offer);
        $page->assertSee('Bu versiya təsdiqlənəndən sonra smeta dəyişib')->assertDontSee('Dam örtüyü, yeni')->assertSee('100 m²')->assertDontSee('name="rows', false);
        $this->assertSame('2 200,00 AZN', $this->sums($page)['Satış dəyəri']);
        // It cannot be taken as the contract: a new version is needed.
        $this->switchTo('manager')->post(route('tenders.outcome', $tender->id), ['outcome' => 'accepted', 'offer_id' => $offer->id, 'decided_on' => '2026-12-23'])
            ->assertSessionHasErrors(['offer_id' => 'Versiya 1 təsdiqlənəndən sonra smeta dəyişib. Yeni versiya hazırlayın və ya smetanı əvvəlki halına qaytarın.']);
        $second = $this->offer($tender, null);
        // The first line goes on with its price from the last version, the new one has what the estimate says.
        $this->assertSame([2, ['1' => '22.0000', '2' => '22.0000'], '2750.00'], [$second->version, $this->prices($second), $second->amount]);
        $this->assertSame('2200.00', $offer->refresh()->amount);
        $this->switchTo('manager')->post(route('tenders.outcome', $tender->id), ['outcome' => 'accepted', 'offer_id' => $second->id, 'decided_on' => '2026-12-23'])->assertSessionHasNoErrors();
        foreach ([$offer, $second] as $version) {
            $this->switchTo('estimator')->delete(route('offers.drop', $version->id))->assertSessionHasErrors('project');
        }
        $this->assertSame(2, $tender->offers()->count());
    }

    public function test_an_estimate_goes_away_although_a_version_was_approved_with_it(): void
    {
        $tender = $this->tender();
        $first = $this->offer($tender);
        // A second estimate was loaded by mistake, and a version was made and approved with both.
        $wrong = Estimate::create(['project_id' => $tender->id, 'number' => 'T-2', 'vat' => 'ƏDV ilə', 'file' => 'estimates/wrong.xlsx', 'user_id' => $this->people['estimator']->id]);
        $this->line('7', '50', more: ['sale_price' => '10', 'name' => 'Novça'], project: $tender)->forceFill(['estimate_id' => $wrong->id])->save();
        $second = $this->offer($tender, null);
        $this->assertSame('2700.00', $second->amount);
        $accept = ['outcome' => 'accepted', 'offer_id' => $first->id, 'decided_on' => '2026-12-23'];
        $this->switchTo('manager')->post(route('tenders.outcome', $tender->id), $accept)->assertSessionHasErrors('offer_id');
        $this->switchTo('estimator')->get(route('estimates.show', $wrong->id))->assertOk()->assertSee('Smetanı sil')->assertSee('Təsdiqlənmiş təkliflər dəyişmir');
        $this->delete(route('estimates.drop', $wrong->id))->assertSessionHas('success', 'Smeta silindi.');

        // What was approved keeps its own copy, with the number and the tax of the estimate that is gone.
        $this->get(route('offers.show', $second->id))->assertOk()->assertSee('Novça')->assertSee(azn('2700'));
        $this->get(route('offers.print', $second->id))->assertOk()->assertSee('Smeta T-2, ƏDV ilə')->assertSee('Novça')->assertSee('Yekun: '.azn('2700').' AZN');
        $this->get(route('offers.excel', $second->id))->assertOk();
        // The first one is right again, and the customer may take it.
        $this->switchTo('manager')->post(route('tenders.outcome', $tender->id), $accept)->assertSessionHasNoErrors();
        $this->post(route('contracts.create', $tender->id), $this->contractForm())->assertSessionHasNoErrors();
        $this->assertSame(['2200.00', '22.0000'], [$tender->refresh()->contract->amount, $tender->estimates()->sole()->lines()->sole()->sale_price]);
        $this->switchTo('estimator')->get(route('estimates.show', $tender->estimates()->sole()->id))->assertDontSee('Smetanı sil');
    }

    public function test_an_approved_version_says_for_whom_it_was_made(): void
    {
        $tender = $this->tender(['number' => 'DT-7', 'address' => 'Bakı, Nizami 5']);
        $offer = $this->offer($tender);
        $other = Customer::create(['name' => 'Başqa MMC', 'sector' => 'private']);
        $url = route('tenders.edit', $tender->id);
        $this->switchTo('manager')->put($url, [...$this->tenderForm(['name' => 'Başqa obyekt', 'customer_id' => $other->id, 'number' => 'X-1', 'address' => 'Gəncə']), 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $facts = (new OfferSheet($offer->fresh()))->facts();
        $this->assertSame(['Sifarişçi MMC', 'Anbar binası', 'Bakı, Nizami 5', 'DT-7'], [$facts['Sifarişçi'], $facts['Obyekt'], $facts['Ünvan'], $facts['Tender nömrəsi']]);
        $this->get(route('offers.print', $offer->id))->assertSee('Sifarişçi MMC')->assertDontSee('Başqa');
        // The next one is made for the customer in the card.
        $this->get(route('offers.print', $this->offer($tender)->id))->assertSee('Başqa MMC')->assertSee('Başqa obyekt');
    }

    /** What the customer reads above the table of the first building. @return array{string, string} in print and in Excel */
    /** The prices are kept before the percent is read or the offer is sent. The page that comes back knows them: otherwise the next press is refused because of a colleague who was never there. */
    public function test_a_slip_is_put_right_at_once_although_the_prices_were_saved(): void
    {
        $tender = $this->tender();
        $this->line('2', '10', project: $tender);
        $offer = $this->draftOffer($tender, null);
        $form = $this->priceForm($offer);
        [$first, $second] = array_keys($form['rows']);
        $press = fn (string $version, array $typed) => $this->from(route('offers.show', $offer->id))->post(route('offers.save', $offer->id), [...$form, 'version' => $version, ...$typed]);
        $mark = function (TestResponse $page): string {
            preg_match('/name="version" value="(\w+)"/', $page->assertOk()->assertSee('role="alert"', false)->assertDontSee('Siz yazarkən')->getContent(), $found);

            return $found[1];
        };
        $this->followingRedirects();
        $version = $mark($press($form['version'], ['rows' => [$first => '25', $second => ''], 'action' => 'count', 'way' => 'percent', 'more' => 'on']));
        $this->followingRedirects();
        $version = $mark($press($version, ['rows' => [$first => '26', $second => ''], 'action' => 'send']));
        $press($version, ['rows' => [$first => '26', $second => '30'], 'action' => 'send'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(['1' => '26.0000', '2' => '30.0000'], $this->prices($offer));
    }

    private function firstSite(Offer $offer): array
    {
        preg_match('/<h3><span class="code">(\w+)<\/span> ([^<]+)<\/h3>/', $this->get(route('offers.print', $offer->id))->assertOk()->getContent(), $print);
        file_put_contents($path = $this->tempFile(), $this->get(route('offers.excel', $offer->id))->assertOk()->streamedContent());

        return ["{$print[1]} {$print[2]}", collect(IOFactory::load($path)->getActiveSheet()->toArray())->flatten()->first(fn (?string $cell) => str_starts_with((string) $cell, 'B01 '))];
    }

    public function test_an_approved_version_calls_its_buildings_as_it_did(): void
    {
        $offer = $this->mixed();
        $tender = $offer->project;
        $this->renameSite('B01', 'Yataqxana', $tender)->assertSessionHas('success');
        $this->assertSame(['B01 Bina B01', 'B01 Bina B01'], $this->firstSite($offer));
        // Our own page of this version says the same as the paper.
        $this->page($offer, '?q=yoxdur')->assertSee('B01 Bina B01')->assertDontSee('Yataqxana');
        // The next one is made with the name of today.
        $this->assertSame(['B01 Yataqxana', 'B01 Yataqxana'], $this->firstSite($this->offer($tender, null)));
    }

    public function test_versions_approved_before_the_names_could_change_keep_them(): void
    {
        $offer = $this->mixed();
        $draft = $this->draftOffer($this->tender(['name' => 'Körpü']));
        $update = require database_path('migrations/2026_12_25_000003_let_projects_be_closed_and_opened_again.php');
        $update->down();
        $this->assertSame([false, false, false], [Schema::hasColumn('offers', 'site_names'), Schema::hasColumn('projects', 'form_key'), Schema::hasColumn('projects', 'handed_on')]);
        $update->up();
        $this->assertNull($draft->refresh()->site_names);
        $this->renameSite('B01', 'Yataqxana', $offer->project)->assertSessionHas('success');
        $this->assertSame(['B01 Bina B01', 'B01 Bina B01'], $this->firstSite($offer));
    }

    public function test_the_sale_price_of_a_typed_line_is_written_in_one_place(): void
    {
        $tender = $this->tender();
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->switchTo('estimator')->post(route('estimates.blank', $tender->id), ['number' => 'Ə-1', 'vat' => 'ƏDV-siz', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $typed = $tender->estimates()->where('number', 'Ə-1')->sole();
        $form = ['site_id' => $tender->sites()->where('code', 'UM')->value('id'), 'section' => 'Hasar', 'name' => 'Dirək', 'spec' => '', 'kind' => 'both', 'unit' => 'ədəd', 'quantity' => '100', 'sale_price' => '22', 'purchase_price' => '12', 'labor_price' => '5'];
        $add = route('estimates.line', $typed->id);
        $this->get($add)->assertSee('name="sale_price"', false);
        $this->post($add, $form)->assertSessionHasNoErrors();
        $line = $typed->lines()->sole();
        $offer = $this->draftOffer($tender, null);
        $this->assertSame([null, '22.0000'], array_values($this->bySeq($offer)));

        // From now on the price stands in the offer, and whoever opens the line is sent there.
        $edit = route('estimates.line.edit', [$typed->id, $line->id]);
        foreach ([$add, $edit] as $url) {
            $this->get($url)->assertOk()->assertDontSee('name="sale_price"', false)->assertSee(route('offers.show', $offer->id));
        }
        $this->put($edit, [...$form, 'quantity' => '110', 'sale_price' => '30', 'version' => $this->versionOf($edit)])->assertSessionHasNoErrors();
        $this->assertSame(['110.0000', '22.0000'], [$line->refresh()->quantity, $line->sale_price]);
        $this->post($add, [...$form, 'name' => 'Məftil', 'sale_price' => '9'])->assertSessionHasNoErrors();
        $this->assertSame([null, '22.0000', null], array_values($this->bySeq($offer)));
    }

    /** @return array<string, ?string> prices of the version by the code of the line */
    private function bySeq(Offer $offer): array
    {
        return Offers::rows($offer->refresh())->get()->mapWithKeys(fn (object $row) => ["{$row->estimate_id}.{$row->seq}" => $row->sale_price === null ? null : (string) decimal($row->sale_price)])->all();
    }

    public function test_every_word_that_the_customer_will_read_is_what_the_director_saw(): void
    {
        $tender = $this->tender(line: ['spec' => 'Yerli istehsal']);
        $offer = $this->draftOffer($tender);
        $this->post(route('offers.save', $offer->id), [...$this->priceForm($offer), 'action' => 'send'])->assertSessionHasNoErrors();
        $line = $tender->estimates()->sole()->lines()->sole();
        $site = $tender->sites()->create(['code' => 'B02', 'name' => 'Bina 2']);
        foreach (['spec' => 'Reynobond, Almaniya', 'section' => 'Fasad', 'seq' => '9', 'site_id' => $site->id, 'kind' => 'material'] as $field => $value) {
            $seen = $this->switchTo('director')->versionOf(route('offers.show', $offer->id));
            $was = $line->$field;
            $line->forceFill([$field => $value])->save();
            $this->post(route('offers.approve', $offer->id), ['version' => $seen])->assertSessionHasErrors('project');
            $this->assertSame('sent', $offer->refresh()->status, $field);
            $line->forceFill([$field => $was])->save();
        }
        $this->approveOffer($offer)->assertSessionHasNoErrors();
    }

    public function test_the_director_approves_the_names_of_the_buildings_that_were_on_the_page(): void
    {
        $tender = $this->tender();
        $offer = $this->draftOffer($tender);
        $this->post(route('offers.save', $offer->id), [...$this->priceForm($offer), 'action' => 'send'])->assertSessionHasNoErrors();
        $this->switchTo('manager')->post(route('sites.store', $tender->id), ['code' => 'B09', 'name' => 'Bnia 9'])->assertSessionHas('success');
        $see = fn (): string => $this->switchTo('director')->versionOf(route('offers.show', $offer->id));
        $approve = fn (string $seen): TestResponse => $this->switchTo('director')->post(route('offers.approve', $offer->id), ['version' => $seen]);

        $seen = $see();
        $this->renameSite('B01', 'Yataqxana', $tender)->assertSessionHas('success');
        $approve($seen)->assertSessionHasErrors('project');
        $this->assertSame('sent', $offer->refresh()->status);
        // A building without works is not in the offer at all.
        $seen = $see();
        $this->renameSite('B09', 'Bina 9', $tender)->assertSessionHas('success');
        $approve($seen)->assertSessionHas('success');
        $this->assertSame('approved', $offer->refresh()->status);
    }

    /** Lines that say the same, only their numbers go on. */
    private function lengthen(Project $tender, int $count): void
    {
        $first = $tender->estimates()->sole()->lines()->sole();
        foreach (array_chunk(range(1, $count - 1), 200) as $chunk) {
            EstimateLine::insert(array_map(fn (int $n) => [...$first->getAttributes(), 'id' => $first->id + $n, 'position' => $n + 1, 'seq' => (string) ($n + 1)], $chunk));
        }
    }

    public function test_turning_the_page_keeps_what_was_typed(): void
    {
        $tender = $this->tender();
        $this->lengthen($tender, 250);
        $offer = $this->draftOffer($tender, null);
        $save = route('offers.save', $offer->id);
        $page = fn (array $query = []) => route('offers.show', [$offer->id, ...$query]);
        // There is no link on the page that would throw the typed prices away.
        $this->get($page())->assertSee('value="next"', false)->assertDontSee('value="back"', false)->assertDontSee('sehife=2');
        $form = $this->priceForm($offer);
        $this->post($save, [...$form, 'action' => 'next', 'rows' => array_map(fn () => '7', $form['rows'])])->assertRedirect($page(['sehife' => 2]));
        $this->get($page(['sehife' => 2]))->assertSee('value="next"', false)->assertSee('value="back"', false);
        $this->post($save, [...$this->priceForm($offer, query: '?sehife=2'), 'action' => 'back'])->assertRedirect($page());
        $this->post($save, [...$this->priceForm($offer, query: '?sehife=2'), 'action' => 'next'])->assertRedirect($page(['sehife' => 3]));
        $this->assertSame(100, count(array_keys($this->prices($offer), '7.0000', true)));

        // A wrong number stops it, and nothing is lost.
        $first = array_key_first($form['rows']);
        $this->from($page())->post($save, [...$this->priceForm($offer, [$first => 'yeddi']), 'action' => 'next'])->assertRedirect($page())->assertSessionHasErrors("rows.{$first}")->assertSessionHasInput("rows.{$first}", 'yeddi');

        // Lines that have a price leave this list, so what comes next stands on the same page.
        $form = $this->priceForm($offer, query: '?natamam=1');
        $this->assertCount(100, $form['rows']);
        $this->post($save, [...$form, 'action' => 'next', 'rows' => array_map(fn () => '8', $form['rows'])])->assertRedirect($page(['natamam' => 1]));
        $this->assertSame(['201', '250'], (function (array $rows) use ($tender) {
            $seqs = EstimateLine::findMany(array_keys($rows))->sortBy('position')->pluck('seq')->all();

            return [$seqs[0], end($seqs)];
        })($this->priceForm($offer, query: '?natamam=1')['rows']));
    }

    public function test_searching_among_the_prices_keeps_what_was_typed(): void
    {
        $tender = $this->tender();
        $this->line('2', '5', 'B02', ['name' => 'Taxta', 'sale_price' => null], $tender);
        $offer = $this->draftOffer($tender, null);
        [$roof, $wood] = $tender->estimates()->sole()->lines()->pluck('id')->all();
        // The search is a part of the same form, so its button saves the prices first.
        $form = [...$this->priceForm($offer, [$roof => '22']), 'yeni_q' => 'taxta', 'yeni_bina' => '', 'yeni_natamam' => ''];
        $this->post(route('offers.save', $offer->id), $form)->assertRedirect(route('offers.show', [$offer->id, 'q' => 'taxta']));
        $this->assertSame(['1' => '22.0000', '2' => null], $this->prices($offer));
        $this->assertSame([$wood], array_keys($this->priceForm($offer, query: '?q=taxta')['rows']));
        // Prices are counted only for what is shown, even if other words stand in the search box already.
        $this->countPrices($offer, 'sum', '5', '?q=taxta');
        $form = [...$this->priceForm($offer, query: '?q=taxta'), 'yeni_q' => '', 'action' => 'count', 'way' => 'sum', 'more' => '100'];
        $this->post(route('offers.save', $offer->id), $form)->assertRedirect(route('offers.show', [$offer->id, 'q' => 'taxta']));
        $this->assertSame(['1' => '22.0000', '2' => '117.0000'], $this->prices($offer));
        $this->post(route('offers.save', $offer->id), [...$this->priceForm($offer, query: '?q=taxta'), 'yeni_q' => ''])->assertRedirect(route('offers.show', $offer->id));
    }

    public function test_a_sum_that_cannot_be_true_is_refused(): void
    {
        $tender = $this->tender(line: ['quantity' => '1000000', 'purchase_price' => null]);
        $offer = $this->draftOffer($tender, '5000000000');
        $this->post(route('offers.save', $offer->id), [...$this->priceForm($offer), 'action' => 'send'])->assertSessionHasErrors(['project' => 'Təklifin məbləği çox böyük alınır. Miqdarları və qiymətləri yoxlayın.']);
        $offer->refresh()->forceFill(['status' => 'sent'])->save();
        $this->approveOffer($offer)->assertSessionHasErrors('project');
        $this->assertSame('sent', $offer->refresh()->status);
        // The same for a project that gets its contract without a tender.
        $this->line('1', '9000000000', more: ['sale_price' => '1', 'purchase_price' => '9000000000']);
        $this->switchTo('manager')->post(route('contracts.create', $this->project->id), $this->contractForm(['amount' => '9000000000']))->assertSessionHasErrors('project');
    }

    public function test_the_director_hears_of_a_version_that_waits_after_the_tender_is_open_again(): void
    {
        $tender = $this->tender();
        $offer = $this->draftOffer($tender);
        $this->post(route('offers.save', $offer->id), [...$this->priceForm($offer), 'action' => 'send'])->assertSessionHasNoErrors();
        $unread = fn () => Notice::where('notifiable_id', $this->people['director']->id)->whereNull('read_at')->pluck('type')->all();
        $this->assertSame(['offer'], $unread());
        $this->switchTo('manager')->post(route('tenders.outcome', $tender->id), ['outcome' => 'declined', 'decided_on' => '2026-12-23', 'reason' => 'Vaxt yoxdur'])->assertSessionHasNoErrors();
        $this->assertSame([], $unread());
        $this->post(route('tenders.reopen', $tender->id), ['reason' => 'Vaxt tapıldı'])->assertSessionHasNoErrors();
        $this->assertSame(['offer'], $unread());
        $this->approveOffer($offer)->assertSessionHasNoErrors();
        $this->switchTo('manager')->post(route('tenders.outcome', $tender->id), ['outcome' => 'lost', 'decided_on' => '2026-12-23', 'reason' => 'Baha'])->assertSessionHasNoErrors();
        $this->post(route('tenders.reopen', $tender->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertSame([], $unread(), 'What is approved waits for nobody.');
    }

    public function test_whole_quantities_stand_in_excel_without_a_stray_comma(): void
    {
        $offer = $this->mixed();
        (new OfferSheet($offer->fresh()))->table()->save($path = $this->tempFile());
        $sheet = IOFactory::load($path)->getActiveSheet();
        $formats = [];
        foreach (range(9, $sheet->getHighestRow()) as $row) {
            if (($value = $sheet->getCell("E{$row}")->getValue()) !== null) {
                $formats[(string) $value] = $sheet->getStyle("E{$row}")->getNumberFormat()->getFormatCode();
            }
        }
        // "#,##0.####" shows 100 as "100," in Excel, so every number gets as many places as it has.
        $this->assertEquals(['Miqdar' => 'General', '100' => '#,##0', '3.5' => '#,##0.0', '7' => '#,##0'], $formats);
    }

    public function test_an_unfinished_version_follows_the_estimate(): void
    {
        $tender = $this->tender();
        $offer = $this->draftOffer($tender);
        $this->line('2', '5', more: ['sale_price' => null], project: $tender);
        $this->assertSame(['1' => '22.0000', '2' => null], $this->prices($offer));
        $tender->estimates()->sole()->lines()->where('seq', '1')->delete();
        $this->assertSame(['2' => null], $this->prices($offer));
    }

    public function test_versions_follow_one_another_and_the_difference_is_seen(): void
    {
        $tender = $this->tender(line: ['sale_price' => '20']);
        $first = $this->draftOffer($tender, null);
        // The first one starts with what the estimate says. While it is in work there is no second one.
        $this->assertSame(['1' => '20.0000'], $this->prices($first));
        $this->post(route('offers.start', $tender->id), ['form_key' => $this->key()])->assertRedirect(route('offers.show', $first->id));
        $this->offer($tender);
        $second = $this->draftOffer($tender, '21,50');
        $this->assertSame([1, 2], [$first->refresh()->version, $second->version]);
        $page = $this->page($second)->assertSee('Qiymət təklifi, versiya 2')->assertSee('Estimator');
        $this->assertSame(['2 150,00 AZN', '-50,00 AZN'], [$this->sums($page)['Satış dəyəri'], $this->sums($page)['Versiya 1 ilə fərq']]);
        $this->offer($tender, '23');
        $this->switchTo('director')->get(route('tenders.show', $tender->id))->assertSeeInOrder(['Versiya 2', azn('2300').' AZN', '(+100,00)', 'Versiya 1', azn('2200').' AZN']);

        // A draft that nobody needs is dropped, and dropping it twice is no mistake.
        $third = $this->draftOffer($tender, null);
        $this->delete(route('offers.drop', $third->id))->assertRedirect(route('tenders.show', $tender->id));
        $this->delete(route('offers.drop', $third->id))->assertRedirect(route('tenders'))->assertSessionHasNoErrors();
        $this->assertSame([2, 1], $tender->offers()->pluck('version')->all());
    }

    public function test_a_second_press_starts_one_version(): void
    {
        $tender = $this->tender(line: ['sale_price' => '20']);
        $this->draftOffer($tender);
        $this->offer($tender);
        $form = ['form_key' => $this->key()];
        $this->switchTo('estimator')->post(route('offers.start', $tender->id), $form);
        $this->offer($tender);
        // The press that comes late finds the version it has started, not a new one.
        $this->switchTo('estimator')->post(route('offers.start', $tender->id), $form)->assertRedirect(route('offers.show', $tender->offers()->first()->id));
        $this->assertSame(2, $tender->offers()->count());
        $this->post(route('offers.start', $this->project->id), $form)->assertNotFound();
        // The same button on a page that is two versions old opens the last one too.
        $this->offer($tender);
        $this->assertSame(3, $tender->offers()->count());
        $this->switchTo('estimator')->post(route('offers.start', $tender->id), $form)->assertRedirect(route('offers.show', $tender->offers()->first()->id));
        $this->assertSame([3, 'approved'], [$tender->offers()->count(), $tender->offers()->first()->status]);
    }

    public function test_the_director_sends_it_back_with_a_reason(): void
    {
        $tender = $this->tender();
        $offer = $this->draftOffer($tender);
        $this->post(route('offers.save', $offer->id), [...$this->priceForm($offer), 'action' => 'send']);
        $back = route('offers.back', $offer->id);
        $this->switchTo('director')->post($back, ['reason' => ''])->assertSessionHasErrorsIn('geri', ['reason' => 'Səbəbi yazın.']);
        $this->post($back, ['reason' => 'Dam örtüyü ucuzdur'])->assertSessionHasNoErrors();
        $this->post($back, ['reason' => 'Yenə'])->assertSessionHasErrors('project');
        $this->post(route('offers.approve', $offer->id), ['version' => 'x'])->assertSessionHasErrors(['project' => 'Bu versiya geri qaytarılıb. Onu yenidən göndərmək lazımdır.']);
        $this->assertSame(['offer_back', 'L-002 Anbar binası. Qiymət təklifi, versiya 1. Səbəb: Dam örtüyü ucuzdur'], [($notice = Notice::where('notifiable_id', $this->people['estimator']->id)->whereNull('read_at')->sole())->type, $notice->data['text']]);
        $this->switchTo('estimator')->page($offer)->assertSee('Geri qaytarılıb: Dam örtüyü ucuzdur')->assertSee('Təsdiqə göndər');
        $this->offer($tender, '25');
        $this->assertSame(['approved', '2500.00', null, 1], [$offer->refresh()->status, $offer->amount, $offer->return_reason, $offer->version]);
    }

    public function test_the_day_it_was_handed_over_can_be_corrected_and_taken_back(): void
    {
        $offer = $this->offer($this->tender());
        $url = route('offers.submit', $offer->id);
        foreach (['', '2026-12-24', '23.12.2026'] as $wrong) {
            $this->switchTo('manager')->post($url, ['submitted_on' => $wrong])->assertSessionHasErrors('submitted_on');
        }
        $this->post($url, ['submitted_on' => '2026-12-20'])->assertSessionHasNoErrors();
        $this->page($offer)->assertSee('Sifarişçiyə təqdim edilib: 20.12.2026')->assertSee('Nəticəni yaz');
        $this->post(route('offers.takeback', $offer->id), ['reason' => ''])->assertSessionHasErrorsIn('teqdim', ['reason']);
        $this->post(route('offers.takeback', $offer->id), ['reason' => 'Səhv gün'])->assertSessionHasNoErrors();
        $this->assertNull($offer->refresh()->submitted_on);
        $this->switchTo('estimator')->post($url, ['submitted_on' => '2026-12-20'])->assertForbidden();
    }

    /** Two buildings, two sections, a job that is free and a name that looks like a formula. */
    private function mixed(): Offer
    {
        $tender = $this->tender(['number' => 'DT-7', 'address' => 'Bakı, Nizami 5'], ['sale_price' => '29.31', 'purchase_price' => '17.35', 'labor_price' => '6.47']);
        $this->line('2', '3.5', more: ['name' => '=1+1', 'spec' => 'M300', 'section' => 'Beton işləri', 'sale_price' => '104.125', 'purchase_price' => '81.77', 'labor_price' => null], project: $tender);
        $this->line('1', '7', 'B02', ['name' => 'Taxta', 'sale_price' => '0', 'purchase_price' => '433.19', 'labor_price' => '0', 'unit' => 'm³'], $tender);

        return $this->offer($tender, null);
    }

    public function test_the_customers_file_has_all_sums_and_none_of_our_prices(): void
    {
        $offer = $this->mixed();
        $path = $this->tempFile();
        $response = $this->switchTo('manager')->get(route('offers.excel', $offer->id))->assertOk()->assertDownload('Teklif_L-002_v1.xlsx');
        file_put_contents($path, $response->streamedContent());
        $rows = array_map(fn (array $row) => array_values(array_filter($row, fn ($cell) => $cell !== null && $cell !== '')), IOFactory::load($path)->getActiveSheet()->toArray(formatData: false));
        // 100 × 29,31 = 2 931,00; 3,5 × 104,125 = 364,4375 → 364,44; together 3 295,44
        $this->assertEquals([
            ['Qiymət təklifi'], ['Sifarişçi', 'Sifarişçi MMC'], ['Obyekt', 'Anbar binası'], ['Ünvan', 'Bakı, Nizami 5'], ['Tender nömrəsi', 'DT-7'], ['Təklif', 'L-002, versiya 1'], ['Tarix', '23.12.2026'], [],
            ['Kod', 'Ad', 'Marka, xüsusiyyət', 'Vahid', 'Miqdar', 'Qiymət, AZN', 'Məbləğ, AZN'],
            ['Smeta T-1, ƏDV-siz'], ['B01 Bina B01'],
            ['B01-001', 'Dam örtüyü', 'm²', 100, 29.31, 2931], ['Dam işləri, cəmi', 2931],
            ['B01-002', '=1+1', 'M300', 'm²', 3.5, 104.125, 364.44], ['Beton işləri, cəmi', 364.44], ['B01, cəmi', 3295.44],
            ['B02 Bina B02'], ['B02-001', 'Taxta', 'm³', 7, 0, 0], ['Dam işləri, cəmi', 0], ['B02, cəmi', 0],
            ['Smeta T-1, cəmi', 3295.44], ['Yekun, AZN', 3295.44],
        ], $rows);
        $this->assertSame('3295.44', $offer->amount);
        $print = $this->get(route('offers.print', $offer->id))->assertOk()->assertSee('Çap et')->assertSee('=1+1')->assertSee('104,125')->assertSee('364,44')->assertSee('Yekun: '.azn('3295.44').' AZN')->getContent();
        $inside = file_get_contents('zip://'.$path.'#xl/sharedStrings.xml').file_get_contents('zip://'.$path.'#xl/worksheets/sheet1.xml');
        foreach (['17.35', '17,35', '6.47', '6,47', '81.77', '81,77', '433.19', '433,19', '23.82', '23,82', '549', 'maya', 'mənfəət', 'Marja', 'Alış', 'İşçilik', 'Estimator', 'natamam'] as $secret) {
            $this->assertStringNotContainsString($secret, self::withoutMarks($print), "{$secret} in print");
            $this->assertStringNotContainsString($secret, $inside, "{$secret} in Excel");
        }
        // The cost columns are not even read.
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        (new OfferSheet($offer->fresh()))->table();
        $this->assertStringNotContainsString('purchase_price', implode(' ', $queries));
    }

    public function test_nothing_leaves_the_company_before_the_approval(): void
    {
        $tender = $this->tender();
        $offer = $this->draftOffer($tender);
        foreach (['excel', 'print'] as $page) {
            $this->switchTo('director')->get(route("offers.{$page}", $offer->id))->assertNotFound();
        }
        $this->offer($tender);
        foreach (['excel', 'print'] as $page) {
            $this->get(route("offers.{$page}", $offer->id))->assertOk();
        }
    }

    public function test_an_old_page_does_not_undo_a_colleagues_prices(): void
    {
        $tender = $this->tender();
        $offer = $this->draftOffer($tender);
        $line = $tender->estimates()->sole()->lines()->sole()->id;
        $old = $this->priceForm($offer, [$line => '19']);
        $this->switchTo('director')->post(route('offers.save', $offer->id), $this->priceForm($offer, [$line => '30']))->assertSessionHasNoErrors();
        $this->switchTo('estimator')->from(route('offers.show', $offer->id))->followingRedirects()->post(route('offers.save', $offer->id), $old)
            ->assertSee('Siz yazarkən smeta və ya qiymətlər dəyişib.')->assertSee('value="19"', false);
        $this->assertSame(['1' => '30.0000'], $this->prices($offer));
        $this->post(route('offers.save', $offer->id), $this->priceForm($offer, [$line => '19']))->assertSessionHasNoErrors();
        $this->assertSame(['1' => '19.0000'], $this->prices($offer));
    }

    public function test_a_long_offer_is_priced_page_by_page(): void
    {
        $tender = $this->tender(line: ['sale_price' => '1']);
        $first = $tender->estimates()->sole()->lines()->sole();
        EstimateLine::insert(array_map(fn (int $n) => [...$first->getAttributes(), 'id' => $first->id + $n, 'position' => $n + 1, 'seq' => (string) ($n + 1)], range(1, 149)));
        $offer = $this->draftOffer($tender, null);
        $form = $this->priceForm($offer, query: '?sehife=2');
        $this->assertSame([50, '2'], [count($form['rows']), $form['sehife']]);
        $this->post(route('offers.save', $offer->id), [...$form, 'rows' => array_map(fn () => '3', $form['rows'])])->assertRedirect(route('offers.show', [$offer->id, 'sehife' => 2]));
        $prices = $this->prices($offer);
        $this->assertSame([100, 50], [count(array_keys($prices, '1.0000', true)), count(array_keys($prices, '3.0000', true))]);
        $this->assertSame(['101', '150'], [array_search('3.0000', $prices, true).'', array_key_last($prices).'']);
        $this->countPrices($offer, 'sum', '3')->assertSessionHas('success', '150 mövqenin qiyməti hesablandı.');
        $this->assertSame(['20.0000'], array_values(array_unique($this->prices($offer))));
    }

    public function test_an_estimator_without_the_right_to_costs_sees_the_sale_only(): void
    {
        $offer = $this->mixed();
        $this->people['estimator']->forceFill(['can_view_costs' => false])->save();
        $page = $this->switchTo('estimator')->page($offer)->assertSee('29,31')->getContent();
        $tender = $this->get(route('tenders.show', $offer->project_id))->assertOk()->assertSee(azn('3295.44'))->getContent();
        foreach (['17,35', '6,47', '81,77', '433,19', '23,82', 'maya', 'mənfəət', 'Marja', 'natamam', 'Natamam', 'Alış'] as $secret) {
            $this->assertStringNotContainsString($secret, $page, $secret);
            $this->assertStringNotContainsString($secret, $tender, $secret);
        }
        foreach ([['post', 'offers.start', $offer->project_id], ['post', 'offers.save', $offer->id], ['delete', 'offers.drop', $offer->id]] as [$method, $route, $id]) {
            $this->{$method}(route($route, $id))->assertForbidden();
        }
    }

    public function test_a_foreign_offer_does_not_exist(): void
    {
        $offer = $this->offer($this->tender());
        $offer->project->members()->detach($this->people['estimator']);
        $this->switchTo('estimator');
        foreach (['show', 'excel', 'print'] as $page) {
            $this->get(route("offers.{$page}", $offer->id))->assertNotFound();
        }
        $this->post(route('offers.save', $offer->id), ['action' => 'keep'])->assertNotFound();
        $this->delete(route('offers.drop', $offer->id))->assertNotFound();
        $this->assertSame([], Project::whereKey($offer->project_id)->where('status', '!=', 'tender')->pluck('id')->all());
    }
}
