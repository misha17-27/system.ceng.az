<?php

namespace Tests\Feature;

use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsProject;
use Tests\TestCase;

/** Saves the pages of my part so that they can be looked at. */
class ZzUsesLookTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private function save(string $name, string $url): void
    {
        $answer = $this->followingRedirects()->get($url)->assertOk();
        file_put_contents(getenv('LOOK_TO')."/{$name}.html", '<!-- '.str_replace(url('/'), '', $url)." -->\n".$answer->getContent());
    }

    public function test_pages(): void
    {
        $this->travelTo('2027-01-11 09:00');
        $this->buildProject();
        $this->project->update(['name' => 'Xırdalan şəhərində 24 nömrəli orta məktəb']);
        foreach (['director' => 'Kənan Rzayev', 'manager' => 'Elvin Məmmədov', 'buyer' => 'Samir Quliyev', 'foreman' => 'Kamran Hüseynov', 'storekeeper' => 'Şahin Ağayev', 'pricer' => 'Şahin Ağayev', 'estimator' => 'Günay Əhmədova'] as $who => $name) {
            $this->people[$who]->update(['full_name' => $name]);
        }
        $beton = $this->line('1', '500', 'UM', ['section' => 'Beton işləri', 'name' => 'Beton', 'spec' => 'B25 W6 F150', 'unit' => 'm³']);
        $suvaq = $this->line('24', '1200', 'B01', ['section' => 'Suvaq işləri', 'name' => 'Hazır suvaq qarışığı', 'spec' => 'Sement əsaslı, 25 kq kisə', 'unit' => 'kisə']);
        $kafel = $this->line('14', '100', 'B02', ['section' => 'Döşəmə işləri', 'name' => 'Döşəmə kafeli', 'spec' => '60 × 60, sürüşməyən']);
        $this->line('3', '40', 'B03', ['section' => 'Döşəmə işləri', 'name' => 'Döşəmə kafeli']);
        foreach (['B01' => 'Əsas tədris binası', 'B02' => 'İdman zalı', 'B03' => 'Yeməkxana'] as $code => $name) {
            Site::where('code', $code)->where('project_id', $this->project->id)->update(['name' => $name]);
        }
        $site = fn (string $code) => Site::where('code', $code)->where('project_id', $this->project->id)->value('id');
        $order = $this->buy([[$this->decided($beton, '100', ['for_site_id' => 'none']), '100', '80']]);
        $receipt = $this->startReceipt($order, who: 'pricer');
        foreach ([[$suvaq, '120', '6,50'], [$kafel, '40', '12,50']] as [$item, $quantity, $price]) {
            $this->post(route('receipts.line', $receipt->id), ['movqe' => $item->ref(), 'quantity' => $quantity, 'price' => $price, 'form_key' => $this->key()])->assertSessionHasNoErrors();
        }
        $lines = $receipt->lines()->get();
        $lines[0]->update(['quantity' => '90']);
        $page = route('receipts.show', $receipt->id);
        $uses = route('receipts.uses', [$receipt->id, $lines[0]->id]);
        $this->save('01-draft-empty', $page);
        $this->save('02-uses-empty', $uses);
        $answer = $this->from($uses)->followingRedirects()->post($uses, ['rows' => [$site('B01') => '60', $site('B02') => '35']])->assertOk();
        file_put_contents(getenv('LOOK_TO').'/03-uses-wrong.html', '<!-- '.str_replace(url('/'), '', $uses)." -->\n".$answer->getContent());
        $this->post($uses, ['rows' => [$site('B01') => '60', $site('B02') => '30']])->assertSessionHasNoErrors();
        $lines[1]->update(['used_up' => true]);
        $this->save('04-draft', $page);
        $this->switchTo('pricer');
        $mark = $lines[0]->refresh()->load('uses')->usesMark();
        $form = fn (string $quantity) => ['action' => 'post', 'lines' => [$lines[0]->id => ['quantity' => $quantity, 'uses' => $mark], $lines[1]->id => ['quantity' => '120', 'price' => '6,50', 'used_up' => '1'], $lines[2]->id => ['quantity' => '40', 'price' => '12,50', 'used_up' => '0']]];
        $answer = $this->from($page)->followingRedirects()->post(route('receipts.save', $receipt->id), $form('80'))->assertOk();
        file_put_contents(getenv('LOOK_TO').'/05-draft-wrong.html', '<!-- '.str_replace(url('/'), '', $page)." -->\n".$answer->getContent());
        $this->post(route('receipts.save', $receipt->id), $form('90'))->assertSessionHasNoErrors();
        $this->save('06-posted', $page);
        $this->switchTo('storekeeper');
        $this->save('07-material-general', route('stock.item', [$this->project->id, $beton->ref()]));
        $this->save('08-material-own', route('stock.item', [$this->project->id, $suvaq->ref()]));
        $report = $this->report();
        $this->save('09-report-empty', route('reports.show', $report->id));
        $this->save('10-choose', route('reports.material', $report->id));
        $this->save('11-choose-form', route('reports.material', [$report->id, 'movqe' => $beton->ref()]));
        $this->fill($report, [[$suvaq, '300']], [[$beton, '60'], [$suvaq, '10']]);
        $this->save('12-report-filled', route('reports.show', $report->id));
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $url = route('reports.show', $report->id);
        $this->switchTo('manager')->get($url);
        preg_match('/name="version" value="([^"]+)"/', $this->get($url)->getContent(), $found);
        $answer = $this->from($url)->followingRedirects()->post(route('reports.approve', $report->id), ['version' => $found[1]])->assertOk();
        file_put_contents(getenv('LOOK_TO').'/13-report-refused.html', '<!-- '.str_replace(url('/'), '', $url)." -->\n".$answer->getContent());
        $this->switchTo('storekeeper')->post(route('receipts.cancel', $receipt->id), ['reason' => 'Qaimədə miqdar səhvdir'])->assertSessionHasNoErrors();
        $this->save('14-cancelled', $page);
        $this->save('15-material-cancelled', route('stock.item', [$this->project->id, $beton->ref()]));
        $this->assertTrue(true);
    }
}
