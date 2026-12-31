<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Approval;
use App\Models\Attachment;
use App\Models\Customer;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\ImportDraft;
use App\Models\MaterialRequestLine;
use App\Models\Offer;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\Tender;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\ChecksChanges;
use Tests\ChecksSchedule;
use Tests\TestCase;
use ZipArchive;

/**
 * The checks by which the customer takes the system over: Q01–Q38 of their own requirements, in their order and with their numbers.
 * Everything is done and read on the pages, by the person whose work it is, the way it is shown to the customer.
 */
class AcceptanceTest extends TestCase
{
    use ChecksChanges, ChecksSchedule, RefreshDatabase;

    /** Those who work on a project. The manager opens it and is in it already, and the director sees every one. */
    protected const TEAM = ['estimator', 'foreman', 'buyer', 'storekeeper', 'finance'];

    /** The manager writes the customer down. */
    protected function customer(string $name = 'Abşeron Evləri MMC', string $sector = 'private'): Customer
    {
        $this->switchTo('manager')->post(route('customers.store'), ['name' => $name, 'sector' => $sector, 'form_key' => $this->key()])->assertSessionHas('success');

        return Customer::where('name', $name)->sole();
    }

    /** The director opens the card of each of them and ticks the project. The estimator also gets the right to see purchase prices: without it no estimate is loaded. */
    protected function joins(Project $project, string ...$who): void
    {
        foreach ($who as $name) {
            $this->ticks($name, fn (array $projects) => [...$projects, $project->id]);
        }
        array_walk($this->people, fn ($person) => $person->refresh()->unsetRelations());
    }

    /** @param callable(array): array $choose the projects on the card of this person, from those that were ticked before */
    protected function ticks(string $name, callable $choose): void
    {
        $person = $this->people[$name];
        preg_match_all('/name="(had|had_ticks)" value="([^"]*)"/', $this->switchTo('director')->get(route('users.edit', $person))->assertOk()->getContent(), $marks);
        $marks = array_combine($marks[1], $marks[2]);
        $this->put(route('users.update', $person), [
            ...$marks, 'full_name' => $person->full_name, 'username' => $person->username, 'roles' => $person->roles()->pluck('role')->all(), 'is_active' => '1',
            'projects' => $choose(array_filter(explode(',', $marks['had']))), ...$name === 'estimator' || $person->seesCosts() ? ['can_view_costs' => '1'] : [],
        ])->assertSessionHasNoErrors()->assertRedirect(route('users'));
    }

    /** A project that the manager opens, with its buildings and its team. */
    protected function opens(string $name = 'Yaşayış binası', array $sites = ['B01' => 'Bina 01'], ?Customer $customer = null, array $more = []): Project
    {
        $form = ['name' => $name, 'customer_id' => ($customer ?? $this->customer())->id, 'status' => 'active', 'form_key' => $this->key(), ...$more];
        $this->switchTo('manager')->post(route('projects.store'), $form)->assertSessionHas('success', 'Layihə yaradıldı.');
        $this->project = Project::where('form_key', $form['form_key'])->sole();
        foreach ($sites as $code => $site) {
            $this->post(route('sites.store', $this->project->id), ['code' => $code, 'name' => $site])->assertSessionHasNoErrors();
        }
        $this->joins($this->project, ...self::TEAM);

        return $this->project = $this->project->fresh();
    }

    /** The estimate in the customer's file, loaded by the estimator. @param list<array> $rows */
    protected function loads(array $rows, string $number = 'S-1', ?Project $project = null): void
    {
        $project ??= $this->project;
        $this->switchTo('estimator')->post(route('estimates.upload', $project->id), ['file' => $this->workbook($rows, $number)])->assertSessionHasNoErrors();
        $draft = ImportDraft::latest('id')->firstOrFail();
        $this->get(route('estimates.preview', $draft->id))->assertOk()->assertSee('Səhv tapılmadı');
        $this->post(route('estimates.store', $draft->id), $draft->data['info'])->assertSessionHasNoErrors();
        $this->assertSame(count($rows), $project->estimates()->where('number', $number)->sole()->lines()->count());
    }

    /** The line with this code, B01-014. */
    protected function at(string $code, ?Project $project = null): EstimateLine
    {
        [$site, $seq] = explode('-', $code);
        $project ??= $this->project;

        return EstimateLine::with(['site', 'estimate'])->whereIn('estimate_id', $project->estimates()->reorder()->select('id'))
            ->where('site_id', $project->sites()->where('code', $site)->sole()->id)->whereIn('seq', [$seq, ltrim($seq, '0')])->sole();
    }

    /** The next version of the offer with this price for one line, sent by the estimator and approved by the director. */
    protected function offers(Project $tender, EstimateLine $line, string $price): Offer
    {
        $offer = $this->draftOffer($tender, null);
        $this->post(route('offers.save', $offer->id), [...$this->priceForm($offer, [$line->id => $price]), 'action' => 'send'])->assertSessionHasNoErrors();
        $this->approveOffer($offer)->assertSessionHasNoErrors();

        return $offer->refresh();
    }

    /** Everything that is written in the cells of an Excel file. */
    protected function cells(TestResponse $file): string
    {
        file_put_contents($path = $this->tempFile(), $file->assertOk()->streamedContent());
        $book = new ZipArchive;
        $this->assertTrue($book->open($path));
        $text = '';
        for ($index = 0; $index < $book->numFiles; $index++) {
            $text .= str_ends_with($name = $book->getNameIndex($index), '.xml') && str_starts_with($name, 'xl/') ? $book->getFromIndex($index) : '';
        }
        $book->close();

        return $this->said($text);
    }

    /** What is closed to a person is not on the page at all, not even between its tags. @param list<string> $texts */
    protected function assertHides(array $texts, TestResponse|string $page): void
    {
        $page = is_string($page) ? $page : preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode(static::withoutMarks($page->assertOk()->getContent()), ENT_QUOTES));
        foreach ($texts as $text) {
            $this->assertStringNotContainsString($text, $page);
        }
    }

    /** The finance officer pays a master from the form of that master. @param string $advance the tick that the form asks for when nothing has been earned yet */
    private function paysMaster(Deal $deal, string $amount, ?Account $account = null, string $advance = ''): TestResponse
    {
        $account ??= Account::first() ?? $this->opensAccount();

        return $this->switchTo('finance')->from(route('payments.create', ['usta' => $deal->performer_id, 'layihe' => $deal->project_id]))->post(route('payments.create'), ['performer_id' => $deal->performer_id, 'project_id' => $deal->project_id, 'amount' => $amount, 'account_id' => $account->id, 'happened_on' => today()->format('Y-m-d'), 'advance' => $advance, 'form_key' => $this->key()]);
    }

    /** Q01. The first estimate of a state tender is loaded and two versions of the offer are made: the file stays as it was, the accepted version goes into the contract, and the offer shows none of our own prices. */
    public function test_q01_the_accepted_version_of_a_state_tender_goes_into_the_contract(): void
    {
        $customer = $this->customer('Təhsil Nazirliyi', 'state');
        $card = $this->tenderForm(['name' => 'Məktəb təmiri', 'customer_id' => $customer->id]);
        $this->switchTo('manager')->post(route('tenders.create'), $card)->assertSessionHasErrors(['number' => 'Dövlət sifarişçisi üçün tender nömrəsini yazın.']);
        $this->post(route('tenders.create'), [...$card, 'number' => 'DT-2027/118'])->assertSessionHasNoErrors();
        $tender = Tender::sole()->project;
        $this->joins($tender, 'estimator');
        // Our own prices are such that they stand nowhere by chance: 12,37 + 5,41 = 17,78.
        $file = $this->workbook([$this->row('14', 'Dam örtüyü', '100', ['sale_price' => null, 'purchase_price' => '12.37', 'labor_price' => '5.41'])], 'S-7');
        $bytes = file_get_contents($file->getRealPath());
        $this->switchTo('estimator')->post(route('estimates.upload', $tender->id), ['file' => $file])->assertSessionHasNoErrors();
        $draft = ImportDraft::sole();
        $this->post(route('estimates.store', $draft->id), $draft->data['info'])->assertSessionHasNoErrors();
        $line = $this->at('B01-014', $tender);

        [$first, $second] = [$this->offers($tender, $line, '24'), $this->offers($tender, $line, '22')];
        $this->assertSays(['Versiya 2 Estimator, 22.02.2027 2 200,00 AZN (-200,00) Təsdiqlənib', 'Versiya 1 Estimator, 22.02.2027 2 400,00 AZN Təsdiqlənib'], $this->page('tenders.show', $tender->id, 'estimator'));
        // The customer takes the first one. It is that version which counts, and not the newest.
        $this->accept($tender, $first);
        $this->assertMatchesRegularExpression('/name="amount"[^>]* value="2400"/', $this->get(route('contracts.create', $tender->id))->assertOk()->getContent());
        $this->post(route('contracts.create', $tender->id), $this->contractForm(['customer_name' => 'Təhsil Nazirliyi', 'amount' => '2400']))->assertSessionHasNoErrors();
        $this->assertSays(['Müqavilə № M-15', 'Məbləğ, ƏDV-siz 2 400,00 AZN', 'Qəbul edilən təklif: versiya 1'], $this->page('contracts.show', $tender->id));
        $this->assertSays(['Versiya 2, müqavilə smetası', 'B01-014 Dam örtüyü Dam işləri 100 m² 24,00'], $this->page('estimates.show', $line->estimate_id));

        // What the customer has given is still there, byte for byte, and without any sale price.
        $this->assertSame($bytes, $this->switchTo('estimator')->get(route('estimates.file', $line->estimate_id))->assertOk()->streamedContent());
        $this->assertSays(['Versiya 1, ilkin smeta', 'B01-014 Dam örtüyü Dam işləri 100 m² yazılmayıb'], $this->page('estimates.version', [$line->estimate_id, 1], 'estimator'));
        // Both papers are for the customer, whoever takes them out. In Excel a price is a number: 12.37.
        $ours = ['12,37', '12.37', '5,41', '5.41', '17,78', '17.78', '1 778,00', '622,00', '422,00', 'maya', 'mənfəət', 'Alış', 'İşçilik'];
        foreach ([[$first, '24', '2 400,00', '2400'], [$second, '22', '2 200,00', '2200']] as [$offer, $price, $sum, $number]) {
            foreach (['estimator', 'director'] as $who) {
                $this->assertSays(['Tender nömrəsi DT-2027/118', "100 m² {$price},00 {$sum}", "Yekun: {$sum} AZN"], $this->page('offers.print', $offer->id, $who));
                $this->assertHides($ours, $this->get(route('offers.print', $offer->id)));
                $this->assertSays(['DT-2027/118', "100 {$price}.0000 {$number}.00"], $cells = $this->cells($this->get(route('offers.excel', $offer->id))));
                $this->assertHides([...$ours, '1778'], $cells);
            }
        }
    }

    /** A private order from its card to the signed contract. The customer has given no estimate, so the estimator types the work in. */
    protected function orders(string $name, Customer $customer, string $contract, string $quantity): Project
    {
        $form = $this->tenderForm(['name' => $name, 'customer_id' => $customer->id]);
        $this->switchTo('manager')->post(route('tenders.create'), $form)->assertSessionHasNoErrors();
        $order = Tender::where('form_key', $form['form_key'])->sole()->project;
        $this->joins($order, ...self::TEAM);
        $this->switchTo('manager')->post(route('sites.store', $order->id), ['code' => 'B01', 'name' => 'Bina 01'])->assertSessionHasNoErrors();
        $this->switchTo('estimator')->post(route('estimates.blank', $order->id), ['number' => '1', 'vat' => 'ƏDV-siz', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->post(route('estimates.line', $order->estimates()->sole()->id), [
            'site_id' => $order->sites()->where('code', 'B01')->sole()->id, 'section' => 'Dam işləri', 'name' => 'Dam örtüyü', 'kind' => 'both', 'unit' => 'm²',
            'quantity' => $quantity, 'purchase_price' => '12', 'labor_price' => '5', 'form_key' => $this->key(),
        ])->assertSessionHasNoErrors();
        $this->accept($order, $offer = $this->offers($order, $this->at('B01-001', $order), '22'));
        $this->post(route('contracts.create', $order->id), $this->contractForm(['number' => $contract, 'amount' => box($offer->amount), 'file' => $this->upload("{$contract}.pdf", self::PDF.$contract)]))->assertSessionHasNoErrors();

        return $order->refresh();
    }

    /** Q02. A private order without a tender number and a second site of the same name: each gets a code of its own, and neither costs nor papers get mixed up. */
    public function test_q02_two_orders_with_one_name_keep_their_costs_and_papers_apart(): void
    {
        $customer = $this->customer();
        [$first, $second] = [$this->orders('Anbar binası', $customer, 'M-1', '100'), $this->orders('Anbar binası', $customer, 'M-2', '40')];
        $this->assertSays(['L-002 Hazırlıq Anbar binası', 'L-003 Hazırlıq Anbar binası'], $this->page('home', []));

        $said = [];
        foreach ([['Usta Əli', '300', '10', $first], ['Usta Vəli', '70', '4', $second]] as [$payee, $amount, $quantity, $this->project]) {
            $this->spend($amount, ['payee' => $payee]);
            $this->invoice([[$this->at('B01-001'), $quantity, '12']], ['number' => "INV-{$quantity}"]);
        }
        foreach ([$first, $second] as $project) {
            foreach (['projects.show' => $project->id, 'contracts.show' => $project->id, 'expenses' => ['q' => $project->code], 'invoices' => ['q' => $project->code]] as $route => $which) {
                $said[$project->code] = ($said[$project->code] ?? '').$this->page($route, $which, 'director').' ';
            }
        }
        // Each page is read with its own sums and papers, and has none of the other one.
        $own = [
            'L-002' => ['M-1.pdf', 'Müqavilə № M-1', '2 200,00 AZN', 'Alınıb, invoyslar üzrə 120,00 AZN', 'Faktiki maya dəyəri 300,00 AZN', 'Təchizatçılar 0,00 120,00', 'Əlavə xərclər 0,00 300,00 Cəmi 0,00 420,00', 'İş haqqı, Usta Əli', '№ INV-10', 'qalıb: 120,00 AZN'],
            'L-003' => ['M-2.pdf', 'Müqavilə № M-2', '880,00 AZN', 'Alınıb, invoyslar üzrə 48,00 AZN', 'Faktiki maya dəyəri 70,00 AZN', 'Təchizatçılar 0,00 48,00', 'Əlavə xərclər 0,00 70,00 Cəmi 0,00 118,00', 'İş haqqı, Usta Vəli', '№ INV-4', 'qalıb: 48,00 AZN'],
        ];
        $this->assertSays($own['L-002'], $said['L-002']);
        $this->assertHides([...$own['L-003'], 'L-003'], $said['L-002']);
        $this->assertSays($own['L-003'], $said['L-003']);
        $this->assertHides([...$own['L-002'], 'L-002'], $said['L-003']);
    }

    /** Q03. The list of the drawing has a material that the estimate does not have, and 40 m² more work: two differences arise, and the engineer gives each of them its source and a decision. */
    public function test_q03_two_differences_with_the_drawing_get_their_source_and_their_decision(): void
    {
        $this->opens();
        $this->loads([$this->row('1', 'Fasad suvağı', '480')]);
        $plaster = $this->at('B01-001');
        $drawing = $this->drawing('AR-12 Fasad', who: 'estimator');
        foreach ([['movqe' => $plaster->ref(), 'quantity' => '520', 'place' => 'vərəq 3'], ['name' => 'Hidroizolyasiya', 'site_id' => $plaster->site_id, 'quantity' => '150', 'place' => 'vərəq 5']] as $row) {
            $this->post(route('drawings.line', $drawing->id), [...$row, 'unit' => 'm²', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        }
        $this->assertSays([
            'Açıq sual 2', 'B01-001 Fasad suvağı Smetada 480 m², cizgidə 520 m² AR-12 Fasad, vərəq 3 Qərar gözləyir', 'B01 Hidroizolyasiya Smetada yoxdur, cizgidə 150 m² AR-12 Fasad, vərəq 5 Qərar gözləyir',
        ], $this->page('check', $this->project->id, 'estimator'));

        [$more, $film] = [$this->gap($plaster), $this->gap($drawing->lines()->where('name', 'Hidroizolyasiya')->sole())];
        $this->assertSays(['Həcm fərqlidir', 'Fərq +40 m²', 'Satış qiyməti ilə +880,00 AZN', 'Ehtimal olunan xərc +680,00 AZN', 'AR-12 Fasad vərəq 3 520 m²'], $this->page('gaps.show', [$this->project->id, $more->ref], 'estimator'));
        $this->decideGap($more, 'included', ['comment' => 'Künclər nəzərə alınıb'], 'estimator')->assertSessionHasNoErrors();
        $this->decideGap($film, 'extra', ['cost' => '1200', 'due_on' => '2027-03-01'], 'estimator')->assertSessionHasNoErrors();
        $this->assertSays(['Açıq sual 0', 'Qərar verilənlər: 2', 'Fasad suvağı Smetada 480 m², cizgidə 520 m² AR-12 Fasad, vərəq 3'], $this->page('check', $this->project->id, 'estimator'));
        $this->assertSays(['Mövcud qiymətə daxildir 22.02.2027 09:00, Estimator', 'AR-12 Fasad, vərəq 3 Künclər nəzərə alınıb Məsul: Estimator'], $this->page('gaps.show', [$this->project->id, $more->ref], 'estimator'));
        $this->assertSays(['Əlavə iş 22.02.2027 09:00, Estimator', 'AR-12 Fasad, vərəq 5 Məsul: Estimator Son tarix: 01.03.2027 Xərc: 1 200,00 AZN'], $this->page('gaps.show', [$this->project->id, $film->ref], 'estimator'));
        // Whatever the engineer decides, the estimate itself stays as it was.
        $this->assertSays(['1 mövqe', 'B01-001 Fasad suvağı Dam işləri 480 m²'], $this->page('estimates.show', $plaster->estimate_id, 'estimator'));
    }

    /** Q04. A task of the visit to the site stays open and the work before another one is late: the page shows who answers for it, what is not ready on the site and which works the delay moves. */
    public function test_q04_an_open_task_of_the_visit_and_a_late_work_show_who_answers_and_what_waits(): void
    {
        $this->opens();
        $this->loads([$this->row('1', 'Suvaq', '300', ['kind' => 'İş']), $this->row('2', 'Rəngləmə', '300', ['kind' => 'İş'])]);
        [$plaster, $paint] = [$this->at('B01-001'), $this->at('B01-002')];
        $visit = $this->visit();
        $this->post(route('drawings.line', $visit->drawing_id), ['name' => 'Köhnə hasarın sökülməsi', 'site_id' => $plaster->site_id, 'quantity' => '15', 'unit' => 'm', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->preparation('foreman', ['planned_on' => '2027-02-26']);
        [$first, $second] = [$this->planned($plaster, '300', '2027-03-01', '2027-03-03'), $this->planned($paint, '300', '2027-03-04', '2027-03-06', ['responsible_id' => $this->people['manager']->id])];
        $this->after($second, $first)->assertSessionHasNoErrors();
        $this->approveSchedule()->assertSessionHasNoErrors();

        // All 300 m² should be ready by now, and only 100 are.
        $this->travelTo('2027-03-04 09:00');
        $this->approve($this->reported([[$plaster, '100']], daysAgo: 1))->assertSessionHasNoErrors();
        $this->assertSays(['Açıq iş 1', 'Sahənin ətrafına hasar çəkmək Məsul: Foreman Plan: 26.02.2027 (6 gün gecikir) Vaxtı keçib', 'Əraziyə baxış 22.02.2027'], $this->page('preparations', $this->project->id));
        $this->assertSays(['Köhnə hasarın sökülməsi 15 m Smetada yoxdur Qərar gözləyir'], $this->page('visits.show', $visit->id));
        $this->assertSays([
            'Suvaq (B01-001) 03.03.2027 tarixində bitməli idi, 200 m² qalıb. Gözlənilən bitmə: 05.03.2027. Bu işi gözləyir: 1 iş Məsul: Foreman Vaxtı keçib',
            'Rəngləmə 04.03.2027 – 06.03.2027, 300 m² gözlənilən bitmə: 09.03.2027 Məsul: Manager',
        ], $this->schedule());
        $this->assertSays(['Bu işi gözləyən işlər Rəngləmə plan: 04.03.2027 – 06.03.2027 yeni tarix: 06.03.2027 – 09.03.2027'], $this->page('schedule.show', $first->id));
        $this->assertSays(['Hazırlıq işləri', '1 vaxtı keçib', 'Plan üzrə son gün: 06.03.2027, gözlənilən: 09.03.2027 1 iş geri qalır'], $this->page('projects.show', $this->project->id, 'director'));
        foreach (['foreman', 'manager'] as $who) {
            $this->assertStringContainsString('Suvaq (B01-001): 03.03.2027 tarixində bitməli idi, 200 m² qalıb. Gözlənilən bitmə: 05.03.2027. Bu işi gözləyir: 1 iş', implode("\n", $this->told($who)));
        }
    }

    /** Q05. 100 bags are bought at 9 AZN, 20 more come from the customer, 60 of ours and 10 of theirs are used up: 50 are left, and the bags of the customer are no purchase of the company. */
    public function test_q05_bags_of_the_customer_are_counted_and_not_bought(): void
    {
        $this->opens();
        $this->loads([$this->row('14', 'Sement M400', '500', ['unit' => 'kisə', 'purchase_price' => '9'])]);
        $bags = $this->at('B01-014');
        $this->receive($this->ordered($bags, '100', '9'), '100');
        $receipt = $this->startReceipt(null, 'customer');
        $this->post(route('receipts.line', $receipt->id), ['movqe' => $bags->ref(), 'quantity' => '20', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->postReceipt($receipt, ['20'])->assertSessionHasNoErrors();
        $this->move($bags, 'ver', '60')->assertSessionHasNoErrors();
        $this->move($bags, 'ver', '10', ['owner' => 'customer'])->assertSessionHasNoErrors();
        $this->approve($this->reported([[$bags, '70']], [[$bags, '60'], [$bags, '10', 'customer']]))->assertSessionHasNoErrors();

        $item = [$this->project->id, $bags->ref()];
        $this->assertSays(['Anbarda 50 kisə', 'Sahədə 0 kisə', 'Sifarişçinin materialı: anbarda 10, sahədə 0 kisə', 'İstifadə olunub 70 kisə', 'Mövcuddur 50 kisə', 'Qəbul Anbar, sifarişçinin materialı Qəbula bax +20 kisə'], $this->page('stock.item', $item, 'storekeeper'));
        $this->assertSays(['Alınıb 900,00 AZN', 'İstifadə olunub 540,00 AZN', 'Qalığın dəyəri 360,00 AZN', 'Sifarişçinin materialı: anbarda 10, sahədə 0 kisə. Dəyərə daxil deyil.'], $this->page('stock.item', $item, 'director'));
        // Whoever counts the bags does not see what they cost.
        $this->assertHides(['900,00', '540,00', '360,00', '9,00 AZN'], $this->switchTo('storekeeper')->get(route('stock.item', $item)));
        // The supplier is owed for the 100 bags and for nothing else.
        $this->invoice([[$bags, '100', '9']]);
        $this->assertSays(['Alınıb, invoyslar üzrə 900,00 AZN', 'Faktiki maya dəyəri 540,00 AZN', 'Təchizatçılar 0,00 900,00'], $page = $this->page('projects.show', $this->project->id, 'director'));
        // And nobody misses a price for the other 20: they are no purchase whose price is not known yet.
        foreach ([$page, $this->page('stock.item', $item, 'director')] as $page) {
            $this->assertHides(['atamam', 'məlum deyil'], $page);
        }
        $this->assertSays(['Qəbul, qaimə № Q-7 Sifarişçi verib', '20 kisə sifarişçinin materialı Anbara alınıb'], $this->page('receipts.show', $receipt->id, 'director'));
    }

    /** Q06. A master lays 180 m² at 8 AZN and is paid 1 000 AZN: they have earned 1 440, 440 are still owed, and the payment does not cost anything once more. */
    public function test_q06_a_master_is_paid_for_what_was_accepted(): void
    {
        $this->opens();
        $this->loads([$this->row('001', 'Kafel döşəmə', '500', ['kind' => 'İş', 'labor_price' => '8', 'sale_price' => '14'])]);
        $tiles = $this->at('B01-001');
        $deal = $this->deal('Elşən', 'volume', '8', $tiles, ['quantity' => '500']);
        $stands = function (string $earned, string $paid, string $owed) use ($deal): void {
            $this->assertSays(["Razılaşılıb 4 000,00 AZN Hesablanıb {$earned} AZN Ödənilib {$paid} AZN Borc {$owed} AZN Artıq avans 0,00 AZN"], $this->page('deals.show', $deal->id, 'director'));
            $this->assertSays(["Faktiki maya dəyəri {$earned} AZN", "Ustalar və texnika {$paid} {$owed} Əlavə xərclər 0,00 0,00 Cəmi {$paid} {$owed}"], $this->page('projects.show', $this->project->id, 'director'));
            $isNothing = $earned === '0,00';
            $this->assertSays([$isNothing ? 'Seçdiyiniz dövrdə heç nə yoxdur.' : "Cəmi, AZN {$earned}"], $this->costs());
            $this->assertSays([$isNothing ? 'Seçdiyiniz dövrdə heç nə yoxdur.' : "Növ: İş haqqı Cəmi, AZN {$earned}"], $this->costs('is'));
        };
        // What the foreman has written earns nothing before the manager has accepted it.
        $report = $this->reported([[$tiles, '180', [$deal->id => '180']]]);
        $stands('0,00', '0,00', '0,00');
        $this->approve($report)->assertSessionHasNoErrors();
        $stands('1 440,00', '0,00', '1 440,00');
        $this->assertSays(['Hesablanan həcm 180 m² İşin qalan hissəsi 320 m²'], $this->page('deals.show', $deal->id, 'director'));

        $this->assertSays(['Elşən', 'Borc 1 440,00 AZN'], $this->page('payments.create', ['usta' => $deal->performer_id, 'layihe' => $this->project->id], 'finance'));
        $this->paysMaster($deal, '1000')->assertSessionHasNoErrors()->assertSessionHas('success');
        $stands('1 440,00', '1 000,00', '440,00');
        $this->assertSays(['Ona borc, bütün layihələr üzrə 440,00 AZN'], $this->page('performers.show', $deal->performer_id, 'finance'));
    }

    /** Q07. A salary of 1 500 AZN for a full month and an advance of 600 AZN: 900 are left to be paid for that month, and what the same master is owed in another project stays as it is. */
    public function test_q07_an_advance_belongs_to_one_month_and_one_project(): void
    {
        $this->travelTo('2027-02-01 09:00');
        $school = $this->opens('Məktəb', customer: $customer = $this->customer());
        $this->opens(customer: $customer);
        $deal = $this->deal('Samir', 'month', '1500', more: ['starts_on' => '2027-02-01']);
        $there = $this->deal($deal->performer, 'fixed', '300', project: $school);
        $this->accrue($there, who: 'director');
        $elsewhere = 'Hesablanıb 300,00 AZN Ödənilib 0,00 AZN Borc 300,00 AZN Artıq avans 0,00 AZN';
        $this->assertSays([$elsewhere], $this->page('deals', $school->id, 'finance'));

        // Nothing has been earned yet, so whoever pays is asked whether they mean an advance.
        $this->travelTo('2027-02-15 12:00');
        $this->paysMaster($deal, '600')->assertSessionHasErrors('advance');
        $asked = $this->followingRedirects()->paysMaster($deal, '600')->assertOk();
        $this->assertSays(['Ona borc yoxdur: 600,00 AZN avans olacaq.', 'Bəli, 600,00 AZN avans verilir'], $this->said($asked));
        $this->assertSame(1, preg_match('/name="advance" value="([^"]+)"/', $asked->getContent(), $tick));
        $this->paysMaster($deal, '600', advance: $tick[1])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSays(['Hesablanıb 0,00 AZN Ödənilib 600,00 AZN Borc 0,00 AZN Artıq avans 600,00 AZN'], $this->page('deals', $this->project->id, 'finance'));
        $this->assertSays([$elsewhere], $this->page('deals', $school->id, 'finance'));

        // The month is over and the manager confirms it as a full one.
        $this->travelTo('2027-03-01 09:00');
        $month = [$this->project->id, 'ay' => '2027-02'];
        $this->assertSays(['Fevral 2027', 'Samir Aylıq maaş', '24 / 24'], $this->page('salaries', $month));
        $form = $this->formOn($this->get(route('salaries', $month)), route('salaries', $month));
        $this->post(route('salaries', $month), [...$form, 'unmarked' => '1'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSays(['Hesablanıb 1 500,00 AZN Ödənilib 600,00 AZN Borc 900,00 AZN Artıq avans 0,00 AZN'], $this->page('deals', $this->project->id, 'finance'));
        $this->assertSays([$elsewhere], $this->page('deals', $school->id, 'finance'));
        $this->assertSays(['L-003 Yaşayış binası Aylıq maaş 01.02.2027 tarixindən yoxdur 1 500,00 600,00 900,00 0,00', 'Ona borc, bütün layihələr üzrə 1 200,00 AZN'], $this->page('performers.show', $deal->performer_id, 'finance'));
        $this->assertSays(['Faktiki maya dəyəri 1 500,00 AZN', 'Ustalar və texnika 600,00 900,00'], $this->page('projects.show', $this->project->id, 'director'));
    }

    /** Q08. A rented excavator works 6 hours at 50 AZN and its owner is paid 100 AZN: the hours are written once, in the report, 300 are accrued, and 200 are still owed. */
    public function test_q08_a_rented_machine_is_paid_for_its_hours(): void
    {
        $this->opens();
        // The foreman writes it down at the gate, where nobody knows the price yet.
        $gate = route('deals.machine', $this->project->id);
        $form = $this->formOn($this->switchTo('foreman')->get($gate), $gate);
        $this->post($gate, [...$form, 'kind' => 'Ekskavator', 'number' => '10-AB-123', 'name' => 'Elçin Quliyev'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $deal = Deal::sole();
        $this->assertSays(['Ekskavator, 10-AB-123', 'Haqqı Saat üzrə', 'Qiymət hələ yazılmayıb'], $this->page('deals.show', $deal->id, 'finance'));
        $this->price($deal, '50', who: 'finance')->assertSessionHasNoErrors();
        $stands = function (string $earned, string $paid, string $owed) use ($deal): void {
            $this->assertSays(["Hesablanıb {$earned} AZN Ödənilib {$paid} AZN Borc {$owed} AZN"], $this->page('deals.show', $deal->id, 'finance'));
            $this->assertSays(["Faktiki maya dəyəri {$earned} AZN", "Ustalar və texnika {$paid} {$owed} Əlavə xərclər 0,00 0,00 Cəmi {$paid} {$owed}"], $this->page('projects.show', $this->project->id, 'director'));
        };

        $report = $this->report();
        $hours = route('reports.machines', $report->id);
        $form = $this->formOn($this->switchTo('foreman')->get($hours), $hours);
        $this->post($hours, [...$form, 'rows' => [$deal->id => '6']])->assertSessionHasNoErrors();
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $stands('0,00', '0,00', '0,00');
        $this->approve($report)->assertSessionHasNoErrors();
        $stands('300,00', '0,00', '300,00');
        $this->paysMaster($deal, '100')->assertSessionHasNoErrors()->assertSessionHas('success');
        $stands('300,00', '100,00', '200,00');
        $this->assertSays(['Ona borc, bütün layihələr üzrə 200,00 AZN'], $this->page('performers.show', $deal->performer_id, 'finance'));
    }

    /** Q09. 40 m² more for 1 000 AZN and 3 days more are asked for. The sum and the last day of the contract change when the director approves it and not before, and what was signed can still be opened. */
    public function test_q09_a_change_counts_only_after_it_is_approved(): void
    {
        $this->opens();
        $this->loads([$this->row('1', 'Kafel döşəmə', '8000', ['purchase_price' => '12', 'labor_price' => '6', 'sale_price' => '25'])]);
        $this->joins($this->project, 'customer');
        $this->signed();
        $rules = route('approvals.rules', $this->project->id);
        $this->switchTo('manager')->post($rules, ['version' => $this->versionOf($rules), 'named' => '1', 'agreed' => [$this->people['customer']->id]])->assertSessionHas('success');
        $isAsSigned = function (): void {
            $this->assertSays(['Məbləğ, ƏDV-siz 200 000,00 AZN', 'Müddət 22.02.2027 – 30.06.2027'], $this->page('contracts.show', $this->project->id, 'director'));
            $this->assertSays(['işin müddəti 22.02.2027 – 30.06.2027 200 000,00 AZN', 'Satış dəyəri 200 000,00 AZN'], $this->page('projects.show', $this->project->id, 'director'));
            $this->assertSays(['Bitmə tarixi 30.06.2027'], $this->page('cabinet.show', $this->project->id, 'customer'));
        };
        $isAsSigned();

        // The foreman writes it down, the estimator counts it, the manager adds the days.
        $change = $this->changeAsked(['what' => 'Sifarişçi ikinci mərtəbədə daha 40 m² kafel istəyir']);
        $row = route('changes.line', [$change->id, 'movqe' => $this->at('B01-001')->id]);
        $this->switchTo('estimator')->post($row, ['way' => 'more', 'quantity' => '40', 'version' => $this->versionOf($row), 'form_key' => $this->key()])->assertSessionHasNoErrors()->assertSessionHas('success');
        $days = route('changes.days', $change->id);
        $this->switchTo('manager')->post($days, ['way' => 'longer', 'days' => '3', 'days_reason' => 'Əlavə 40 m² vaxt aparır', 'version' => $this->versionOf($days)])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->changeForwarded($change);
        $isAsSigned();

        // The customer agrees to the sum and the days, and that is still no change of the contract.
        $send = route('changes.send', $change->id);
        $this->switchTo('director')->post($send, ['version' => $this->versionOf($send), 'answer_by' => '2027-03-01', 'form_key' => $this->key()])->assertSessionHasNoErrors()->assertSessionHas('success');
        $sheet = route('cabinet.change', [$this->project->id, $change->answers()->sole()->id]);
        $this->assertSays(['Məbləğ ƏDV-siz 200 000,00 AZN 201 000,00 AZN +1 000,00 AZN Son gün 30.06.2027 03.07.2027 +3 iş günü'], $page = $this->said($this->switchTo('customer')->get($sheet)));
        $this->assertHides(['144 000', '144 720', '720,00', '12,00'], $page);
        $this->post($sheet, ['answer' => 'yes'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $isAsSigned();
        $this->assertSays(['Gözləyir: +1 000,00 AZN, +3 iş günü, qərar gözləyən sorğu: 1'], $this->page('contracts.show', $this->project->id, 'director'));

        $this->pressApprove($change)->assertSessionHasNoErrors()->assertSessionHas('success', 'Dəyişiklik təsdiqləndi. Müqavilə indi '.azn('201000').' AZN, son gün 03.07.2027.');
        $this->assertSays(['İndiki məbləğ, ƏDV-siz 201 000,00 AZN İlkin məbləğ 200 000,00 AZN', 'Müddət 22.02.2027 – 03.07.2027 İlkin son gün 30.06.2027'], $this->page('contracts.show', $this->project->id, 'director'));
        $this->assertSays(['işin müddəti 22.02.2027 – 03.07.2027 201 000,00 AZN', 'Satış dəyəri 201 000,00 AZN Maya dəyəri 144 720,00 AZN'], $this->page('projects.show', $this->project->id, 'director'));
        $this->assertSays(['Bitmə tarixi 03.07.2027', '+1 000,00 AZN, +3 iş günü Qüvvəyə minib: 22.02.2027 Qüvvədədir'], $this->page('cabinet.show', $this->project->id, 'customer'));

        // The estimate that was signed opens from the present one.
        $estimate = $this->project->estimates()->sole();
        $this->assertSays(['Kafel döşəmə Dam işləri 8 040 m² 25,00'], $this->said($this->switchTo('estimator')->get(route('estimates.show', $estimate->id))->assertSee(route('estimates.version', [$estimate->id, 1]), false)));
        $this->assertSays(['Bu, əvvəlki smetadır: Versiya 1, ilkin smeta.', 'Satış dəyəri 200 000,00 AZN', 'Kafel döşəmə Dam işləri 8 000 m² 25,00'], $this->page('estimates.version', [$estimate->id, 1], 'estimator'));
    }

    /** Q13. The customer tries to open a paper of another project and the list of our own costs, and both are refused. A file that was opened to them opens, and does not open again once it is closed. */
    public function test_q13_the_customer_opens_only_what_was_opened_to_them(): void
    {
        $shares = function (Project $project, string $name): Attachment {
            $this->switchTo('manager')->post(route('cabinet.upload', $project->id), ['file' => $this->upload($name, self::PDF.$name)])->assertSessionHasNoErrors();
            $file = $project->attachments()->sole();
            $this->post(route('cabinet.open', [$project->id, $file->id]), ['open' => '1'])->assertSessionHas('success');

            return $file;
        };
        $foreign = $this->opens('Məktəb təmiri', customer: $this->customer('Təhsil Nazirliyi', 'state'));
        $paper = $shares($foreign, 'Akt.pdf');
        $own = $this->opens();
        $this->loads([$this->row('1', 'Dam örtüyü', '100')]);
        $file = $shares($own, 'Plan.pdf');
        $this->spend('300');
        $this->joins($own, 'customer');

        // Another project does not even exist for them, be it asked for by the address of its file.
        $this->switchTo('customer')->get(route('home'))->assertOk()->assertSee($own->code)->assertDontSee($foreign->code)->assertDontSee('Məktəb təmiri');
        $this->get(route('files.show', $paper->id))->assertNotFound();
        $this->get(route('cabinet.show', $foreign->id))->assertNotFound();
        // What their own project costs us stands on these pages, and none of them opens.
        $costs = ['summary' => [], 'summary.costs' => ['layihe' => $own->id], 'projects.result' => $own->id, 'panel.show' => [$own->id, 'borc'], 'expenses' => [], 'cash.report' => [], 'estimates.show' => $own->estimates()->sole()->id, 'estimates.excel' => $own->estimates()->sole()->id, 'invoices' => [], 'panel' => []];
        foreach ($costs as $route => $which) {
            $this->get(route($route, $which))->assertForbidden();
        }
        $this->assertSays(['Bütün dövr. L-003 Yaşayış binası. Növ: İş haqqı Cəmi, AZN 300,00', 'İş haqqı 22.02.2027 Usta Əli 300,00'], $this->costs('is'));

        $this->assertSays(['L-003 İcrada Yaşayış binası', 'Plan.pdf'], $this->page('cabinet.show', $own->id, 'customer'));
        // Their browser keeps no copy, from which it would open once more.
        $this->assertSame([self::PDF.'Plan.pdf', 'no-store, private'], [($answer = $this->get(route('files.show', $file->id))->assertOk())->streamedContent(), $answer->headers->get('Cache-Control')]);
        $opens = fn (string $open) => $this->switchTo('manager')->post(route('cabinet.open', [$own->id, $file->id]), ['open' => $open])->assertSessionHas('success');
        $opens('0');
        $this->switchTo('customer')->get(route('files.show', $file->id))->assertNotFound();
        $this->assertHides(['Plan.pdf'], $this->get(route('cabinet.show', $own->id)));
        // The other way to take it back: the project itself is taken from their card.
        $opens('1');
        $this->switchTo('customer')->get(route('files.show', $file->id))->assertOk();
        $this->ticks('customer', fn (array $projects) => array_diff($projects, [$own->id]));
        $this->switchTo('customer')->get(route('files.show', $file->id))->assertNotFound();
        $this->get(route('cabinet.show', $own->id))->assertNotFound();
    }

    /** Q14. The daily report is first saved as a draft and approved later: the percent moves only after the approval, and the customer sees only the part that was chosen for them. */
    public function test_q14_the_percent_moves_only_after_the_approval(): void
    {
        $this->opens();
        $this->loads([$this->row('14', 'Dam örtüyü', '100')]);
        $this->joins($this->project, 'customer');
        $this->fill($report = $this->report(more: ['plan_tomorrow' => 'Şrup gözləyirik']), [[$this->at('B01-014'), '25']]);
        $this->post(route('reports.photos', $report->id), ['photos' => [$this->photo(8), $this->photo(9)]])->assertSessionHasNoErrors();
        $stands = function (string $percent, string $worked): void {
            $this->assertSays(["İcra faizi {$percent}% Görülən iş: {$worked} AZN, smetalar üzrə: 2 200,00 AZN."], $this->page('projects.show', $this->project->id));
            $this->assertSays(["İcra faizi {$percent}%", 'Hələ foto yoxdur.'], $this->page('cabinet.show', $this->project->id, 'customer'));
        };
        $stands('0', '0,00');
        $this->switchTo('foreman')->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $stands('0', '0,00');
        $this->approve($report->refresh())->assertSessionHasNoErrors();
        $stands('25', '550,00');

        // Of the approved report the manager opens one photo out of two.
        [$chosen, $kept] = $report->attachments()->orderBy('id')->get()->all();
        $this->switchTo('manager')->post(route('cabinet.photos', $this->project->id), ['shown' => [$chosen->id => '0', $kept->id => '0'], 'ticked' => [$chosen->id]])->assertSessionHas('success');
        $cabinet = $this->switchTo('customer')->get(route('cabinet.show', $this->project->id))->assertOk()->assertSee(route('files.show', $chosen->id))->assertDontSee(route('files.show', $kept->id));
        $this->assertHides(['Şrup gözləyirik', 'Dam örtüyü', '550,00', 'Foreman', 'Hələ foto yoxdur.'], $cabinet);
        $this->get(route('files.show', $chosen->id))->assertOk();
        $this->get(route('files.show', $kept->id))->assertNotFound();
        $this->get(route('reports.show', $report->id))->assertForbidden();
    }

    protected function photo(int $side): UploadedFile
    {
        ob_start();
        imagejpeg(imagecreatetruecolor($side, $side));

        return $this->upload("foto-{$side}.jpg", ob_get_clean());
    }

    /** What the project has cost until today, as the director reads it: all of it, or one kind with what it is made of. */
    private function costs(string $kind = ''): string
    {
        return $this->page('summary.costs', ['layihe' => $this->project->id, 'dovr' => 'butun', 'nov' => $kind], 'director');
    }

    /** Finance opens an account of the company, from which it pays and to which money comes. */
    protected function opensAccount(string $balance = '10000'): Account
    {
        $this->switchTo('finance')->post(route('cash.account'), ['name' => 'Bank', 'kind' => 'bank', 'opening_balance' => $balance, 'opened_on' => '2027-02-01', 'form_key' => $this->key()])->assertSessionHas('success');

        return Account::where('name', 'Bank')->sole();
    }

    /** Q15. A building is handed over while money is still owed: the day of the handover is written down, and the debts go on standing where the money is counted. */
    public function test_q15_a_building_is_handed_over_and_its_debts_stay(): void
    {
        $this->opens();
        $this->loads([$this->row('14', 'Dam örtüyü', '100')]);
        $this->switchTo('manager')->post(route('contracts.create', $this->project->id), $this->contractForm(['customer_name' => 'Abşeron Evləri MMC']))->assertSessionHasNoErrors();
        $roof = $this->at('B01-014');
        $this->receive($this->ordered($roof, '100', '12'), '100');
        $bank = $this->opensAccount();
        $this->invoice([[$roof, '100', '12']], ['number' => 'INV-1']);
        $this->paid($bank, '500');
        $this->income($bank, '1500');

        $this->saveProject(['status' => 'handed', 'handed_on' => '2027-02-22'], 'manager')->assertSessionHas('success');
        $this->assertSays(['L-002 Təhvil verilib Təhvil və bağlanış Yaşayış binası', 'Təhvil verilib: 22.02.2027'], $this->page('projects.show', $this->project->id));
        // 700 of the 1 200 are still owed to the supplier, and 700 of the 2 200 by the customer. The roofing still lies in the store, so of the 2 200 only 1 000 are expected to stay.
        $this->assertSays(['Alınıb, invoyslar üzrə 1 200,00 AZN', 'Təchizatçılar 500,00 700,00'], $this->page('projects.show', $this->project->id, 'director'));
        $this->assertSays(['Yaşayış binası L-002 Təhvil verilib 0% 2 200,00 0,00 1 000,00 1 500,00 qalıb: 700,00 500,00 700,00 0'], $this->page('panel', [], 'director'));
        $this->assertSays(['Borc L-002 Yaşayış binası Cəmi, AZN 700,00 Təchizatçılar, AZN 700,00 Ustalar və texnika, AZN 0,00 Əlavə xərclər, AZN 0,00 İnvoys № INV-1, Metal MMC 22.02.2027 700,00'], $this->page('panel.show', [$this->project->id, 'borc'], 'director'));
        $this->assertSays(['İnvoys № INV-1, Metal MMC 22.02.2027, L-002 Yaşayış binası, məbləğ: 1 200,00 AZN, qalıb: 700,00 AZN Qismən ödənilib'], $this->page('invoices', ['hal' => 'aciq'], 'finance'));
        $this->assertSays(['L-002 Yaşayış binası 1 200,00 0,00 500,00 700,00 0,00'], $this->page('suppliers.show', $this->supplier->id, 'finance'));
        $this->assertSays(['Sifarişçidən gəlib 1 500,00 AZN Müqavilə üzrə qalan məbləğ 700,00 AZN'], $this->page('contracts.show', $this->project->id, 'finance'));
        // The debt of a building that is handed over is paid like any other.
        $this->paid($bank, '700');
        $this->assertSays(['Yaşayış binası L-002 Təhvil verilib 0% 2 200,00 0,00 1 000,00 1 500,00 qalıb: 700,00 1 200,00 0,00 0'], $this->page('panel', [], 'director'));
    }

    /** Q16. The estimate has the roofing and has neither wood nor screws, and all three are received: the roofing finds its line, a main material has to be chosen for the other two, and they are shown as parts that the estimate does not have. */
    public function test_q16_parts_that_the_estimate_does_not_have_belong_to_a_main_material(): void
    {
        $this->opens();
        $this->loads([$this->row('14', 'Dam örtüyü', '500')]);
        $roof = $this->at('B01-014');
        $receipt = $this->startReceipt(null);
        $url = route('receipts.line', $receipt->id);

        // The word finds the line of the estimate, and the page says what it still needs.
        $this->assertSays(['B01-014 Dam örtüyü Smeta S-1, Dam işləri m²'], $this->said($this->get("{$url}?q=dam")));
        $this->assertSays(['Dam örtüyü B01-014 Smeta S-1, Dam işləri Smeta üzrə 500 m²', 'Qalan ehtiyac 500 m²', 'Nə qədər gəlib, m²?'], $this->said($this->get("{$url}?movqe=".$roof->ref())));
        $this->post($url, ['movqe' => $roof->ref(), 'quantity' => '100', 'form_key' => $this->key()])->assertSessionHasNoErrors();

        $this->assertSays(['Uyğun material tapılmadı.', 'Smetada yoxdur, yeni material'], $this->said($this->get("{$url}?q=taxta")));
        $this->assertSays(['Bu əlavə detaldır?', 'Bəli, əsas materialı seçim', 'Xeyr, ayrıca materialdır'], $this->said($this->get("{$url}?elave=1&ad=Taxta")));
        $this->assertSays(['Yeni detal smetadakı hansı materiala aiddir?', 'B01-014 Dam örtüyü Smeta S-1, Dam işləri'], $this->said($this->get("{$url}?elave=1&ad=Taxta&esas=sec")));
        $part = ['name' => 'Taxta', 'unit' => 'm³', 'site_id' => $roof->site_id, 'extra_reason' => 'Dam örtüyünün altlığı', 'quantity' => '8', 'form_key' => $this->key()];
        $this->post($url, $part)->assertSessionHasErrors(['esas' => 'Bu əlavə detaldır? Cavab verin.']);
        $this->post($url, [...$part, 'esas' => 'sec'])->assertNotFound();
        // What the estimate has is not written down as a new material beside it.
        $this->post($url, [...$part, 'name' => 'Dam örtüyü', 'unit' => 'm²', 'esas' => 'yox'])->assertSessionHasErrors('name');
        $this->post($url, [...$part, 'esas' => $roof->ref()])->assertSessionHasNoErrors();
        $this->post($url, [...$part, 'name' => 'Şrup', 'unit' => 'ədəd', 'extra_reason' => 'Bərkitmə', 'quantity' => '2000', 'esas' => $roof->ref(), 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->postReceipt($receipt, ['100', '8', '2000'])->assertSessionHasNoErrors();

        [$wood, $screws] = ExtraMaterial::with('site')->orderBy('id')->get()->map->code()->all();
        $rows = ['B01-014 Dam örtüyü Smeta S-1, Dam işləri', "{$wood} Taxta Smetadan kənar material, əlavə detal yoxlama gözləyir", "{$screws} Şrup Smetadan kənar material, əlavə detal yoxlama gözləyir"];
        $this->assertSays(["{$rows[0]} 100 m² Anbara alınıb", "{$rows[1]} 8 m³ Anbara alınıb", "{$rows[2]} 2 000 ədəd Anbara alınıb"], $this->page('receipts.show', $receipt->id, 'storekeeper'));
        $this->assertSays(["{$rows[0]} 100 m² 0 m² 100 m²", "{$rows[1]} 8 m³ 0 m³ 8 m³", "{$rows[2]} 2 000 ədəd 0 ədəd 2 000 ədəd"], $this->page('stock', $this->project->id, 'storekeeper'));
        $this->assertSays([
            "Yoxlama gözləyən materiallar {$wood} Taxta, m³ Səbəb: Dam örtüyünün altlığı Əsas material: B01-014 Dam örtüyü. Yazdı: Storekeeper Gəlib: 8 m³ Büdcədə yoxdur, qiyməti məlum deyil Məsul: Estimator Təsdiqlə",
            "{$screws} Şrup, ədəd Səbəb: Bərkitmə Əsas material: B01-014 Dam örtüyü. Yazdı: Storekeeper Gəlib: 2 000 ədəd Büdcədə yoxdur, qiyməti məlum deyil Məsul: Estimator Təsdiqlə",
        ], $this->page('stock', $this->project->id, 'estimator'));
    }

    /** Q17. A material that stands neither in the estimate nor in the plan is received, and the engineer confirms what it is: it gets a record of its own, is not handed out before that, and the sum of the contract stays. */
    public function test_q17_a_foreign_material_is_not_handed_out_before_the_engineer_confirms_it(): void
    {
        $this->opens();
        $this->loads([$this->row('14', 'Dam örtüyü', '100')]);
        $this->switchTo('manager')->post(route('contracts.create', $this->project->id), $this->contractForm(['customer_name' => 'Abşeron Evləri MMC']))->assertSessionHasNoErrors();
        $receipt = $this->startReceipt(null);
        $this->post(route('receipts.line', $receipt->id), ['name' => 'Elektrik kabeli', 'unit' => 'm', 'site_id' => $this->at('B01-014')->site_id, 'esas' => 'yox', 'extra_reason' => 'Müvəqqəti işıqlandırma', 'quantity' => '200', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->postReceipt($receipt, ['200'])->assertSessionHasNoErrors();
        $cable = ExtraMaterial::sole();
        $item = [$this->project->id, $cable->ref()];

        $record = "Yoxlama gözləyən materiallar {$cable->code()} Elektrik kabeli, m Səbəb: Müvəqqəti işıqlandırma Ayrıca material. Yazdı: Storekeeper Gəlib: 200 m";
        $this->assertSays(["{$record} Məsul: Estimator Smeta mühəndisi təsdiq edənə qədər sahəyə verilmir."], $this->page('stock', $this->project->id, 'storekeeper'));
        $this->assertSays(['Bu material smetada yoxdur. Smeta mühəndisi təsdiq edənə qədər sahəyə verilmir.', 'Anbarda 200 m Sahədə 0 m'], $waiting = $this->page('stock.item', $item, 'storekeeper'));
        $this->assertHides(['Sahəyə ver', 'Başqa binaya ver'], $waiting);
        $this->move($cable, 'ver', '10')->assertSessionHasErrors(['quantity' => 'Bu material smetada yoxdur. Smeta mühəndisi təsdiq edənə qədər verilmir.']);
        $this->post(route('extras.approve', $cable->id))->assertForbidden();

        $this->assertSays(['Material yoxlama gözləyir Elektrik kabeli L-002 Yaşayış binası'], $this->page('notices', [], 'estimator'));
        $this->assertSays(["{$record} Büdcədə yoxdur, qiyməti məlum deyil Məsul: Estimator Təsdiqlə"], $this->page('stock', $this->project->id, 'estimator'));
        $this->post(route('extras.approve', $cable->id))->assertSessionHas('success');
        $this->assertHides(['Yoxlama gözləyən materiallar', 'yoxlama gözləyir'], $this->page('stock', $this->project->id, 'storekeeper'));
        $this->move($cable, 'ver', '10')->assertSessionHasNoErrors();
        $this->assertSays(["{$cable->code()} Smetadan kənar material", 'Anbarda 190 m Sahədə 10 m'], $this->page('stock.item', $item, 'storekeeper'));

        // Neither the contract nor the estimate has become dearer.
        $this->assertSays(['Müqavilə № M-15', 'Məbləğ, ƏDV-siz 2 200,00 AZN'], $this->page('contracts.show', $this->project->id));
        $this->assertSays(['1 mövqe', '2 200,00'], $sheet = $this->page('estimates.show', $this->at('B01-014')->estimate_id));
        $this->assertHides(['Elektrik kabeli'], $sheet);
    }

    /** Q18. A material is asked for by the day of the work, its delivery takes five days, and the order comes late: the last day to buy is counted, and those who answer for the material and for the work are warned. */
    public function test_q18_the_last_day_to_buy_and_the_warnings_of_a_late_order(): void
    {
        $this->opens();
        $this->loads([$this->row('14', 'Dam örtüyü', '100')]);
        $roof = $this->at('B01-014');
        $task = $this->inForce($roof, '100', '2027-03-15', '2027-03-20', ['delivery_days' => '5']);
        // Monday the 15th less five working days, and Sunday is none.
        $this->assertSays(['B01-014 Dam örtüyü Dam örtüyü 15.03.2027 tarixinə 100 m² 0 m² 0 m² 100 m² 09.03.2027 Alınmalıdır Sifariş et'], $this->schedule('materiallar'));

        // The button opens a request with everything that the schedule knows already.
        preg_match('~href="([^"]+)">Sifariş et~', $this->get(route('schedule', [$this->project->id, 'gorunus' => 'materiallar']))->getContent(), $button);
        preg_match_all('/name="(quantity|needed_on|note)"[^>]*value="([^"]*)"/', $this->get(html_entity_decode($button[1]))->assertOk()->getContent(), $boxes);
        $this->assertSame(['quantity' => '100', 'needed_on' => '2027-03-15', 'note' => 'İş qrafiki: Dam örtüyü, 15.03.2027'], $typed = array_combine($boxes[1], array_map(html_entity_decode(...), $boxes[2])));
        $this->post(route('requests.create', $this->project->id), ['movqe' => $roof->ref(), ...$typed, 'form_key' => $key = $this->key()])->assertSessionHasNoErrors();
        $wanted = MaterialRequestLine::where('form_key', $key)->sole();
        $this->post(route('requests.send', $wanted->request_id))->assertSessionHasNoErrors();
        $this->assertSays(['Qrafik üzrə son alış günü: 09.03.2027 Dam örtüyü, işin başlaması: 15.03.2027'], $this->page('purchases', [], 'buyer'));
        $this->decide($wanted, '0')->assertSessionHasNoErrors();
        $order = $this->buy([[$wanted, '100', '12']], ['expected_on' => '2027-03-12']);

        // The day of the delivery has passed, and nothing has come.
        $this->travelTo('2027-03-13 09:00');
        $late = '12.03.2027 tarixində gəlməli idi. “Dam örtüyü” işi üçün Dam örtüyü 100 m² 15.03.2027 tarixinə qədər lazımdır';
        $starts = 'İşin başlanması yaxınlaşır Dam örtüyü (B01-014): 15.03.2027 tarixində başlamalıdır. Hazır deyil: Dam örtüyü 100 m² sahədə yoxdur';
        $delivery = "Materialın çatdırılması Sifariş № 1, Metal MMC: {$late}";
        $warned = [
            'buyer' => [$delivery], 'storekeeper' => [$delivery], 'manager' => [$delivery, $starts],
            'foreman' => ['İşin materialı gecikir Dam örtüyü (B01-014): 100 m² gecikir, 15.03.2027 tarixinə qədər sahədə olmalıdır. İş: Dam örtüyü, 15.03.2027', $starts], 'finance' => ['Hələ bildiriş yoxdur.'],
        ];
        foreach ($warned as $who => $texts) {
            $this->switchTo($who)->get(route('home'))->assertOk();
            $this->assertSays($texts, $this->page('notices', [], $who));
        }
        $this->assertSays(["Sifariş edilib {$late}."], $this->page('orders.show', $order->id, 'buyer'));
        $this->assertSays(['Dam örtüyü (B01-014) 100 m² gecikir, 15.03.2027 tarixinə qədər sahədə olmalıdır. İş: Dam örtüyü, 15.03.2027 Məsul: Foreman Gec gələcək'], $this->schedule());
        // The work could not begin on its day, and now it is late itself.
        $this->travelTo('2027-03-16 09:00');
        foreach (['foreman', 'manager'] as $who) {
            $this->assertContains('work_late: Dam örtüyü (B01-014): 15.03.2027 tarixində başlamalı idi. Gözlənilən bitmə: 22.03.2027', $this->told($who));
        }
        $this->assertSays(['100 m² 0 m² 100 m² (gecikir) 0 m² 15.03.2027'], $this->page('schedule.show', $task->id));
    }

    /** Q19. Of one shop 2 400 are bought for project A and 1 600 for project B, and 1 000 and 500 of it are paid: 1 400 are owed in A, 1 100 in B and 2 500 altogether, and every invoice and payment behind it opens. */
    public function test_q19_one_supplier_is_owed_in_two_projects(): void
    {
        $this->switchTo('buyer')->post(route('suppliers.store'), ['name' => 'Tikinti Mağazası', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->supplier = Supplier::where('name', 'Tikinti Mağazası')->sole();
        [$customer, $bank] = [$this->customer(), $this->opensAccount()];
        foreach (['A' => ['200', '12', '1000'], 'B' => ['100', '16', '500']] as $letter => [$quantity, $price, $paid]) {
            $projects[$letter] = $this->opens("{$letter} layihəsi", customer: $customer);
            $this->loads([$this->row('14', 'Dam örtüyü', '500')]);
            $this->receive($this->ordered($this->at('B01-014'), $quantity, $price), $quantity);
            $invoices[$letter] = $this->invoice([[$this->at('B01-014'), $quantity, $price]], ['number' => "INV-{$letter}"]);
            $payments[$letter] = $this->paid($bank, $paid, ["{$invoices[$letter]->id}-{$projects[$letter]->id}" => $paid]);
        }

        // On the card of the shop: bought, returned, paid, owed and paid in advance.
        $card = $this->switchTo('finance')->get(route('suppliers.show', $this->supplier->id))->assertOk();
        $this->assertSays(['L-002 A layihəsi 2 400,00 0,00 1 000,00 1 400,00 0,00', 'L-003 B layihəsi 1 600,00 0,00 500,00 1 100,00 0,00', 'Cəmi 4 000,00 0,00 1 500,00 2 500,00 0,00'], $this->said($card));
        $opened = [
            'A' => ['L-002 A layihəsi', 'Məbləğ 2 400,00 AZN Ödənilib 1 000,00 AZN Qalıb 1 400,00 AZN', "{$payments['A']->title()} 22.02.2027, L-002 A layihəsi, 1 000,00 AZN", 'İnvoys № INV-A L-002 A layihəsi 1 000,00 AZN'],
            'B' => ['L-003 B layihəsi', 'Məbləğ 1 600,00 AZN Ödənilib 500,00 AZN Qalıb 1 100,00 AZN', "{$payments['B']->title()} 22.02.2027, L-003 B layihəsi, 500,00 AZN", 'İnvoys № INV-B L-003 B layihəsi 500,00 AZN'],
        ];
        foreach ($opened as $letter => [$title, $sums, $payment, $invoice]) {
            [$invoicePage, $paymentPage] = [route('invoices.show', $invoices[$letter]->id), route('payments.show', $payments[$letter]->id)];
            $card->assertSee("href=\"{$invoicePage}\"", false)->assertSee("href=\"{$paymentPage}\"", false);
            $this->assertSays([$title, $sums, $payment], $this->said($this->switchTo('finance')->get($invoicePage)->assertOk()));
            $this->assertSays(['Tikinti Mağazası', $invoice], $this->said($this->get($paymentPage)->assertOk()));
        }
        // Each project owes only its own part.
        $this->assertSays(['Alınıb, invoyslar üzrə 2 400,00 AZN', 'Təchizatçılar 1 000,00 1 400,00'], $this->page('projects.show', $projects['A']->id, 'director'));
        $this->assertSays(['Alınıb, invoyslar üzrə 1 600,00 AZN', 'Təchizatçılar 500,00 1 100,00'], $this->page('projects.show', $projects['B']->id, 'director'));
        // Whoever only receives the goods sees the shop without any sum, and the site does not see it at all.
        $this->assertHides(['1 400,00', '1 100,00', '2 500,00', 'Hesablaşma', 'Borc'], $this->switchTo('storekeeper')->get(route('suppliers.show', $this->supplier->id)));
        $this->switchTo('foreman')->get(route('suppliers.show', $this->supplier->id))->assertForbidden();
    }

    /** Q20. A material that the customer has to decide about is ordered without a question, and again while the answer is waited for: neither order goes out, and the cabinet shows the photo, the specification and what is given away for the decision. */
    public function test_q20_nothing_is_ordered_before_the_customer_has_decided(): void
    {
        $this->opens();
        $this->loads([$this->row('14', 'Üzlük kafel', '100', ['section' => 'Üzlük işləri'])]);
        $tiles = $this->at('B01-014');
        $this->joins($this->project, 'customer');
        $this->demandApproval('Üzlük işləri');
        $this->represent('customer');
        $wanted = $this->decided($tiles, '100');

        // What was typed stays, as a draft.
        $answer = $this->switchTo('buyer')->followingRedirects()->post(route('orders.store', $this->project->id), $this->orderForm([[$wanted, '100', '12']]));
        $this->assertSays(['Sifariş hələ verilməyib, qaralama kimi saxlanıldı.', 'Sifarişçinin təsdiqi: Sorğu göndərilməyib', 'Bunu almaq üçün əvvəlcə sifarişçinin təsdiqi lazımdır.'], $this->said($answer));
        $draft = PurchaseOrder::sole();
        $again = fn () => $this->put(route('orders.update', $draft->id), $this->orderForm([[$wanted, '100', '12']], ['version' => $this->switchTo('buyer')->versionOf(route('orders.show', $draft->id))]));

        $question = $this->askCustomer($tiles, '100', ['colour' => 'Bej', 'size' => '60 × 60 sm', 'spec' => 'Şaxtaya davamlı', 'effect' => 'Üzlük işləri 08.03.2027 başlaya bilməz', 'decide_by' => '2027-03-01']);
        $this->post(route('approvals.attach', [$question->id, $question->options()->sole()->id]), ['files' => [$this->picture(), $this->upload('Metal MMC 12 AZN.pdf', self::PDF)]])->assertSessionHasNoErrors();
        $this->post(route('approvals.check', $question->id))->assertSessionHasNoErrors();
        $this->sendToCustomer($question);
        $again()->assertSessionHasErrors(["lines.{$wanted->id}.approval" => 'Sifarişçi hələ cavab verməyib.']);
        $this->assertSays(['Sifariş № 1, Metal MMC L-002 Yaşayış binası, 1 200,00 AZN Qaralama'], $this->page('purchases', [], 'buyer'));

        $this->assertSays(['Sizdən cavab gözlənilir Kafel, Marazzi X-200, Bej, 60 × 60 sm B01, 100 m² cavab 01.03.2027 tarixinə qədər lazımdır'], $this->page('cabinet.show', $this->project->id, 'customer'));
        $page = $this->get(route('cabinet.approval', [$this->project->id, $question->id]))->assertOk();
        $this->assertSays([
            'Kafel Marka Marazzi Model X-200 Rəng Bej Ölçü 60 × 60 sm Texniki göstəricilər Şaxtaya davamlı Sənəd 1, PDF', 'B01 Bina 01 B01-014 Üzlük kafel 100 m²',
            'Cavabınız 01.03.2027 tarixinə qədər lazımdır. Gecikərsə: Üzlük işləri 08.03.2027 başlaya bilməz.', 'Təsdiq edirəm Dəyişiklik istəyirəm Rədd edirəm',
        ], $this->said($page));
        [$photo, $passport] = $question->options()->sole()->attachments()->orderBy('id')->get()->all();
        $page->assertSee(route('files.tile', $photo->id), false)->assertSee(route('files.show', $passport->id), false);
        // The staff has called one of the files after the supplier and the price, and the customer gets it without that name.
        foreach ([$photo, $passport] as $file) {
            $this->assertStringNotContainsString('MMC', $this->get(route('files.show', $file->id))->assertOk()->headers->get('Content-Disposition'));
        }
        $this->assertHides(['12,00', '1 200,00', '12 AZN', 'Metal MMC', 'Buyer'], $page);

        // It was the decision that the order had waited for.
        $this->customerSays($question)->assertSessionHasNoErrors();
        $again()->assertSessionHasNoErrors();
        $this->assertSays(['Sifariş № 1, Metal MMC L-002 Yaşayış binası, 1 200,00 AZN Sifariş edilib'], $this->page('purchases', [], 'buyer'));
    }

    /** Q21. The customer has approved a model, and then another one is proposed: the approved one may be bought, the new one waits for an approval of its own, and the former decision stays. */
    public function test_q21_another_model_needs_an_approval_of_its_own(): void
    {
        $this->opens();
        $this->loads([$this->row('14', 'Üzlük kafel', '100', ['section' => 'Üzlük işləri'])]);
        $tiles = $this->at('B01-014');
        $this->joins($this->project, 'customer');
        $this->demandApproval('Üzlük işləri');
        $first = $this->agreed($tiles, '100');
        $order = $this->ordered($tiles, '50', '12');
        $this->assertSays(['Sifariş edilib', 'B01-014 Üzlük kafel Smeta S-1, Üzlük işləri Material sifarişi № 1 Sifarişçi təsdiqləyib: Kafel, Marazzi X-200 50 m²'], $this->page('orders.show', $order->id, 'buyer'));

        $this->travelTo('2027-02-23 10:00');
        $next = $this->sendToCustomer($this->askAgain($first, ['model' => 'X-300']));
        $wanted = $this->decided($tiles, '50');
        $places = fn (string $quantity, array $more = []) => $this->switchTo('buyer')->post(route('orders.store', $this->project->id), array_replace_recursive($this->orderForm([[$wanted, $quantity, '12']]), $more));
        // Which of the two is it? The new one nobody has approved, and what was approved before is not taken for it.
        $places('50')->assertSessionHasErrors(["lines.{$wanted->id}.former" => 'Sifarişçiyə yeni versiya göndərilib, cavab hələ yoxdur. Əvvəl təsdiqlənmiş məhsulu alırsınızsa, bunu qeyd edin.']);
        $draft = PurchaseOrder::latest('id')->first();
        $this->assertSays(['Sifariş № 2, Metal MMC L-002 Yaşayış binası, 600,00 AZN Qaralama'], $this->page('purchases', [], 'buyer'));
        $again = fn (array $more = []) => $this->put(route('orders.update', $draft->id), array_replace_recursive($this->orderForm([[$wanted, '20', '12']], ['version' => $this->switchTo('buyer')->versionOf(route('orders.show', $draft->id))]), $more));
        // Of the approved one 20 more are bought in the meantime.
        $again(['lines' => [$wanted->id => ['former' => '1', 'agreed' => $first->id]]])->assertSessionHasNoErrors();
        $this->assertSays(['Sifariş edilib', 'Sifarişçi təsdiqləyib: Kafel, Marazzi X-200 20 m²'], $this->page('orders.show', $draft->id, 'buyer'));

        $this->travelTo('2027-02-24 11:00');
        $this->customerSays($next)->assertSessionHas('success');
        $places('30')->assertSessionHasNoErrors();
        $this->assertSays(['Sifariş edilib', 'Sifarişçi təsdiqləyib: Kafel, Marazzi X-300 30 m²'], $this->page('orders.show', PurchaseOrder::latest('id')->first()->id, 'buyer'));
        // Both decisions are still there, with their person and their day, for us and for the customer.
        $this->assertSays(['Təsdiqlənib: Kafel, Marazzi X-200 Customer, 22.02.2027 09:00', 'Versiya 2. Kafel, Marazzi X-300 24.02.2027 Təsdiqlənib'], $this->page('approvals.show', $first->id));
        $this->assertSays(['Təsdiqlənib: Kafel, Marazzi X-300 Customer, 24.02.2027 11:00', 'Versiya 1. Kafel, Marazzi X-200 22.02.2027 Təsdiqlənib'], $this->page('approvals.show', $next->id));
        $this->assertSays(['Qərar Təsdiqlənib: Kafel, Marazzi X-200 Customer, 22.02.2027 09:00', 'Bu qərar daha qüvvədə deyil: sonra başqası təsdiqlənib.'], $this->page('cabinet.approval', [$this->project->id, $first->id], 'customer'));
    }

    /** The director gives a person of the customer an account of their own, and at the first login they choose their own password. */
    protected function representative(string $name, string $username, Project ...$projects): User
    {
        $issued = $this->switchTo('director')->post(route('users.store'), ['full_name' => $name, 'username' => $username, 'roles' => ['customer'], 'projects' => array_column($projects, 'id')])->assertOk();
        preg_match('/class="secret">([^<]+)</', $issued->getContent(), $password);
        $this->post(route('logout'));
        $this->post(route('login'), ['username' => $username, 'password' => $password[1]])->assertRedirect(route('home'));
        $this->get(route('home'))->assertRedirect(route('password'));
        $this->post(route('password.save'), ['current_password' => $password[1], 'password' => 'Yeni-parol-2027', 'password_confirmation' => 'Yeni-parol-2027'])->assertRedirect(route('home'));

        return User::where('username', $username)->sole();
    }

    /** Q22. Two projects and two representatives of one customer: the card of the customer shows both projects, and what each of the two may see and may approve is their own. */
    public function test_q22_two_representatives_of_one_customer_have_rights_of_their_own(): void
    {
        $customer = $this->customer();
        foreach (['Bağça', 'Məktəb binası'] as $name) {
            $projects[] = $this->opens($name, customer: $customer);
            $this->loads([$this->row('14', 'Üzlük kafel', '100')]);
        }
        [$garden, $school] = $projects;
        // Leyla sees both of them, and may approve only in the second one.
        [$rashad, $leyla] = [$this->representative('Rəşad Quliyev', 'rashad', $garden), $this->representative('Leyla Əliyeva', 'leyla', $garden, $school)];
        $this->representIn($garden, $rashad);
        $this->representIn($school, $leyla);
        $this->assertSays(['L-003 Məktəb binası Müqavilə yazılmayıb İcrada L-002 Bağça Müqavilə yazılmayıb İcrada', 'Leyla Əliyeva L-002 Bağça, L-003 Məktəb binası (materialları təsdiqləyir) Son giriş: 22.02.2027 09:00 Rəşad Quliyev L-002 Bağça (materialları təsdiqləyir) Son giriş: 22.02.2027 09:00'], $this->page('customers.edit', $customer->id));

        $asks = function (Project $project, string $model): Approval {
            $this->project = $project;

            return $this->sendToCustomer($this->askCustomer($this->at('B01-014'), '100', ['model' => $model]));
        };
        [$first, $second] = [$asks($garden, 'X-200'), $asks($school, 'Z-9')];
        $page = fn (Approval $question) => route('cabinet.approval', [$question->project_id, $question->id]);
        $this->switchTo($rashad)->get(route('home'))->assertOk()->assertSee('Bağça')->assertDontSee('Məktəb binası');
        $this->get($page($first))->assertOk()->assertSee('Təsdiq edirəm');
        $this->get($page($second))->assertNotFound();
        $this->customerSays($second, who: $rashad)->assertNotFound();

        $this->switchTo($leyla)->get(route('home'))->assertOk()->assertSee('Bağça')->assertSee('Məktəb binası');
        $this->get($page($first))->assertOk()->assertSee('Marazzi')->assertSee('Bu layihədə materialları siz təsdiq etmirsiniz.')->assertDontSee('Təsdiq edirəm');
        $this->customerSays($first, who: $leyla)->assertForbidden();
        $this->get($page($second))->assertOk()->assertSee('Təsdiq edirəm');
        $this->customerSays($second, who: $leyla)->assertSessionHas('success');
        $this->assertSays(['Kafel, Marazzi X-200 B01, 100 m² cavab 01.03.2027 tarixinə qədər lazımdır Göndərilib'], $this->page('approvals', $garden->id));
        $this->assertSays(['Təsdiqlənib: Kafel, Marazzi Z-9', 'Leyla Əliyeva'], $this->page('approvals.show', $second->id));
        $this->customerSays($first, who: $rashad)->assertSessionHas('success');
        $this->assertSays(['Təsdiqlənib: Kafel, Marazzi X-200', 'Rəşad Quliyev'], $this->page('approvals.show', $first->id));
    }

    /** Q25. Ten buildings have a material under the same number 014: every line has the code of its own building, and neither what is planned nor what happens in building 01 and in building 02 gets mixed up. */
    public function test_q25_ten_buildings_have_the_same_number_and_codes_of_their_own(): void
    {
        $sites = [];
        foreach (range(1, 10) as $number) {
            $sites[sprintf('B%02d', $number)] = sprintf('Bina %02d', $number);
        }
        $this->opens('Yaşayış kompleksi', $sites);
        $planned = fn (string $code) => ['B01' => '500', 'B02' => '420'][$code] ?? '100';
        $this->loads(array_map(fn (string $code) => $this->row('014', 'Dam örtüyü', $planned($code), ['site' => $code]), array_keys($sites)));
        [$first, $second] = [$this->at('B01-014'), $this->at('B02-014')];
        $this->assertSays(['10 mövqe', ...array_map(fn (string $code) => "{$code}-014 Dam örtüyü Dam işləri {$planned($code)} m²", array_keys($sites))], $this->page('estimates.show', $first->estimate_id));

        $this->receive($this->ordered($first, '100', '12'), '100');
        $this->receive($this->ordered($second, '40', '12'), '40');
        $this->move($first, 'ver', '60')->assertSessionHasNoErrors();
        $this->approve($this->reported([[$first, '50']], [[$first, '50']]))->assertSessionHasNoErrors();
        $rows = ['B01' => 'B01-014 Dam örtüyü Smeta S-1, Dam işləri 40 m² Sifarişlər üçün ayrılıb: 40 Sərbəst: 0 10 m² 50 m²', 'B02' => 'B02-014 Dam örtüyü Smeta S-1, Dam işləri 40 m² Sifarişlər üçün ayrılıb: 40 Sərbəst: 0 0 m² 40 m²'];
        $this->assertSays(array_values($rows), $this->page('stock', $this->project->id, 'storekeeper'));
        foreach (['B01' => 'B02-014', 'B02' => 'B01-014'] as $code => $other) {
            $this->assertSays([$rows[$code]], $page = $this->page('stock', [$this->project->id, 'bina' => $code], 'storekeeper'));
            $this->assertHides([$other], explode('Axtar', $page)[1]);
        }
        $this->assertSays([
            'Smeta üzrə 500 m² İstifadə olunub 50 m² Qalan ehtiyac 450 m² Mövcuddur 50 m² Yoldadır 0 m² Artıq sifarişlərdə 0 m² Alınmalıdır 400 m²',
            'İstifadə olundu Sahə −50 m²', 'Sahəyə verildi Anbar → Sahə 60 m²', 'Qəbul Anbar Qəbula bax +100 m²',
        ], $this->page('stock.item', [$this->project->id, $first->ref()], 'storekeeper'));
        $this->assertSays(['Smeta üzrə 420 m² İstifadə olunub 0 m² Qalan ehtiyac 420 m² Mövcuddur 40 m² Yoldadır 0 m² Artıq sifarişlərdə 0 m² Alınmalıdır 380 m²', 'Qəbul Anbar Qəbula bax +40 m²'], $page = $this->page('stock.item', [$this->project->id, $second->ref()], 'storekeeper'));
        $this->assertHides(['İstifadə olundu', 'Sahəyə verildi', '+100 m²', 'B01'], $page);
        // The work of building 01 is a tenth done, and nothing is done in building 02.
        $this->assertSays(['B01 Bina 01 1 mövqe, icra faizi 10%', 'B02 Bina 02 1 mövqe, icra faizi 0%', 'B10 Bina 10 1 mövqe, icra faizi 0%'], $this->page('projects.show', $this->project->id));
    }

    /** Q26. The manager chooses building 01 and the code B01-014 for a request: the name, the unit, the specification, the line of the estimate, what is planned and what there is of it now appear by themselves. */
    public function test_q26_the_code_of_a_building_brings_everything_that_is_known(): void
    {
        $this->opens(sites: ['B01' => 'Bina 01', 'B02' => 'Bina 02']);
        $this->loads([$this->row('014', 'Dam örtüyü', '500', ['spec' => '0,5 mm, RAL 8017']), $this->row('014', 'Dam örtüyü', '420', ['site' => 'B02', 'spec' => '0,7 mm']), $this->row('015', 'Taxta', '8', ['unit' => 'm³'])]);
        $this->receive($this->ordered($this->at('B01-014'), '100', '12'), '40');

        // The buildings stand in a list, and what is found leads to the form.
        $url = route('requests.create', $this->project->id);
        $picks = function (string $building, string $code) use ($url): TestResponse {
            preg_match('/<option value="([^"]+)"[^>]*>\s*'.$building.'\s*</', $this->switchTo('manager')->get($url)->assertOk()->getContent(), $option);
            $found = $this->get($url.'?'.http_build_query(['bina' => $option[1], 'q' => $code]))->assertOk();
            $this->assertSame(1, preg_match_all('/href="([^"]*movqe=[^"]*)"/', $found->getContent(), $rows));

            return $this->get(html_entity_decode($rows[1][0]))->assertOk();
        };
        $this->assertSays([
            'Dam örtüyü B01-014 Smeta S-1, Dam işləri, 0,5 mm, RAL 8017 Smeta üzrə 500 m² İstifadə olunub 0 m² Qalan ehtiyac 500 m² Mövcuddur 40 m² Yoldadır 60 m² Artıq sifarişlərdə 0 m² Alınmalıdır 400 m²',
            'Anbarda 40 m². Sərbəst: 0. Sifarişlər üçün ayrılıb: 40.', 'Nə qədər lazımdır, m²?',
        ], $this->said($picks('B01 Bina 01', 'B01-014')));
        // The number of the estimate finds the line of the building that was chosen, and the other building has a line of its own.
        $this->assertSays(['Dam örtüyü B01-014'], $this->said($picks('B01 Bina 01', '014')));
        $this->assertSays(['Dam örtüyü B02-014 Smeta S-1, Dam işləri, 0,7 mm Smeta üzrə 420 m² İstifadə olunub 0 m² Qalan ehtiyac 420 m² Mövcuddur 0 m² Yoldadır 0 m² Artıq sifarişlərdə 0 m² Alınmalıdır 420 m²'], $this->said($picks('B02 Bina 02', '014')));
    }

    /** Goods that came without an order, written down by the storekeeper. */
    protected function comes(EstimateLine $item, string $quantity): void
    {
        $receipt = $this->startReceipt(null);
        $this->post(route('receipts.line', $receipt->id), ['movqe' => $item->ref(), 'quantity' => $quantity, 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->postReceipt($receipt, [$quantity])->assertSessionHasNoErrors();
    }

    /** Q27. Of 500 m² in the plan 150 are used up, 50 lie ready in the store and 200 are on their way: 350 are still needed and 100 have to be bought, and what is on its way is counted once. */
    public function test_q27_what_is_on_its_way_is_not_bought_again(): void
    {
        $this->opens();
        $this->loads([$this->row('014', 'Dam örtüyü', '500')]);
        $roof = $this->at('B01-014');
        $this->comes($roof, '200');
        $this->move($roof, 'ver', '150')->assertSessionHasNoErrors();
        $this->approve($this->reported([[$roof, '150']], [[$roof, '150']]))->assertSessionHasNoErrors();
        $this->assertSays(['Anbarda 50 m² Sahədə 0 m²'], $this->page('stock.item', [$this->project->id, $roof->ref()], 'storekeeper'));
        $order = $this->ordered($roof, '200', '12');

        $form = [$this->project->id, 'movqe' => $roof->ref()];
        $plan = 'Smeta üzrə 500 m² İstifadə olunub 150 m² Qalan ehtiyac 350 m²';
        $this->assertSays(["{$plan} Mövcuddur 50 m² Yoldadır 200 m² Artıq sifarişlərdə 0 m² Alınmalıdır 100 m²"], $this->page('requests.create', $form));
        // What has come of the order is here now and not on its way any more. There is nothing more to buy, and nothing less.
        $this->receive($order, '80');
        $this->assertSays(["{$plan} Mövcuddur 130 m² Yoldadır 120 m² Artıq sifarişlərdə 0 m² Alınmalıdır 100 m²"], $this->page('requests.create', $form));
        // What the site asks for besides stands apart.
        $this->ask($roof, '30');
        $this->assertSays(["{$plan} Mövcuddur 130 m² Yoldadır 120 m² Artıq sifarişlərdə 30 m² Alınmalıdır 100 m²", 'Bu material artıq sifarişdə var. Yenə lazımdırsa, səbəbini yazın.'], $this->page('requests.create', $form));
    }

    /** Q28. The site asks for a product that the estimate does not have and says that it is a part of something: it gets a code of its own, belongs to its main material and its building, and the sum of the estimate stays. */
    public function test_q28_an_extra_product_of_a_request_has_a_code_of_its_own(): void
    {
        $this->opens(sites: ['B01' => 'Bina 01', 'B02' => 'Bina 02']);
        $this->loads([$this->row('014', 'Dam örtüyü', '500'), $this->row('014', 'Dam örtüyü', '420', ['site' => 'B02'])]);
        $roof = $this->at('B01-014');
        $sums = ['2 mövqe', 'Satış dəyəri 20 240,00 AZN Maya dəyəri 15 640,00 AZN Plan mənfəəti 4 600,00 AZN'];
        $this->assertSays($sums, $this->page('estimates.show', $roof->estimate_id, 'estimator'));

        $url = route('requests.create', $this->project->id);
        $this->assertSays(['Bu əlavə detaldır?', 'Bəli, əsas materialı seçim', 'Xeyr, ayrıca materialdır'], $this->said($this->switchTo('manager')->get("{$url}?elave=1&ad=Şrup")));
        $this->assertSays(['Yeni detal smetadakı hansı materiala aiddir?', 'B01-014 Dam örtüyü'], $this->said($this->get("{$url}?elave=1&ad=Şrup&esas=sec")));
        $this->assertSays(['Smetada olmayan material Əsas material: B01-014 Dam örtüyü'], $this->said($this->get("{$url}?elave=1&ad=Şrup&esas=".$roof->ref())));
        $form = ['name' => 'Şrup', 'unit' => 'ədəd', 'site_id' => $roof->site_id, 'extra_reason' => 'Dam örtüyünün bərkidilməsi', 'quantity' => '2000', 'needed_on' => '2027-03-01', 'form_key' => $key = $this->key()];
        $this->post($url, $form)->assertSessionHasErrors(['esas' => 'Bu əlavə detaldır? Cavab verin.']);
        $this->post($url, [...$form, 'esas' => $roof->ref()])->assertSessionHasNoErrors();
        $wanted = MaterialRequestLine::where('form_key', $key)->sole();
        $this->post(route('requests.send', $wanted->request_id))->assertSessionHasNoErrors();

        $code = $wanted->item()->code();
        $this->assertStringStartsWith('B01-ƏM', $code);
        $this->assertSays(["{$code} Şrup Smetadan kənar material, əlavə detal yoxlama gözləyir 2 000 ədəd 01.03.2027"], $this->page('requests.show', $wanted->request_id));
        $this->assertSays(["{$code} Şrup 2 000 ədəd , 01.03.2027 tarixinə", 'Səbəb: Dam örtüyünün bərkidilməsi Əsas material: B01-014 Dam örtüyü. Yazdı: Manager'], $this->page('purchases', [], 'buyer'));
        $this->assertSays($sums, $sheet = $this->page('estimates.show', $roof->estimate_id, 'estimator'));
        $this->assertHides(['Şrup'], $sheet);
    }

    /** Q29. 100 m² are ordered for building 01 and 60 of them come, on a waybill that has material for building 02 as well: every line of the purchase and of the receipt belongs to its own building, and 40 of the order of building 01 stay open. */
    public function test_q29_one_waybill_serves_two_buildings(): void
    {
        $this->opens(sites: ['B01' => 'Bina 01', 'B02' => 'Bina 02']);
        $this->loads([$this->row('014', 'Dam örtüyü', '500'), $this->row('014', 'Dam örtüyü', '420', ['site' => 'B02'])]);
        [$one, $two] = [$this->at('B01-014'), $this->at('B02-014')];
        $order = $this->buy([[$this->decided($one, '100'), '100', '12'], [$this->decided($two, '50'), '50', '12']]);
        $receipt = $this->receive($order, '60', '50');

        $names = ['B01-014 Dam örtüyü Smeta S-1, Dam işləri', 'B02-014 Dam örtüyü Smeta S-1, Dam işləri'];
        $this->assertSays(['qaimə № Q-7', "{$names[0]} 60 m² Anbara alınıb", "{$names[1]} 50 m² Anbara alınıb"], $this->page('receipts.show', $receipt->id, 'storekeeper'));
        $this->assertSays(['Qismən qəbul edilib', "{$names[0]} Material sifarişi № 1 100 m² 60 m² 40 m²", "{$names[1]} Material sifarişi № 2 50 m² 50 m² 0 m²"], $this->page('orders.show', $order->id, 'buyer'));
        $this->assertSays(['Sifariş № 2 Foreman, 22.02.2027, 1 material Yerinə yetirilib', 'Sifariş № 1 Foreman, 22.02.2027, 1 material Qismən təmin olunub'], $this->page('requests', $this->project->id));
        $this->assertSays(['Smeta üzrə 500 m² İstifadə olunub 0 m² Qalan ehtiyac 500 m² Mövcuddur 60 m² Yoldadır 40 m²', 'Qəbul Anbar Qəbula bax +60 m²'], $this->page('stock.item', [$this->project->id, $one->ref()], 'storekeeper'));
        $this->assertSays(['Smeta üzrə 420 m² İstifadə olunub 0 m² Qalan ehtiyac 420 m² Mövcuddur 50 m² Yoldadır 0 m²', 'Qəbul Anbar Qəbula bax +50 m²'], $this->page('stock.item', [$this->project->id, $two->ref()], 'storekeeper'));

        // The invoice of the supplier has both buildings too, and each of them has cost its own part.
        $invoice = $this->invoice([[$one, '60', '12'], [$two, '50', '12']], ['number' => 'INV-29']);
        $this->assertSays(['Məbləğ 1 320,00 AZN', "{$names[0]} L-002 Yaşayış binası Bu təchizatçı üzrə: invoyslarda 60 m², gəlib 60 m² Paketi böl 60 m² 12,00 720,00", "{$names[1]} L-002 Yaşayış binası Bu təchizatçı üzrə: invoyslarda 50 m², gəlib 50 m² Paketi böl 50 m² 12,00 600,00"], $this->page('invoices.show', $invoice->id, 'finance'));
        $this->assertSays(['Alınıb 720,00 AZN'], $this->page('stock.item', [$this->project->id, $one->ref()], 'director'));
        $this->assertSays(['Alınıb 600,00 AZN'], $this->page('stock.item', [$this->project->id, $two->ref()], 'director'));
    }

    /** Q30. 100 m³ of concrete are ordered for the whole project at 80 AZN, and the 90 that come are poured at once into two buildings: they have cost 4 800 and 2 400, 7 200 were bought, once, and 10 m³ have not been delivered. */
    public function test_q30_concrete_is_poured_into_two_buildings_and_bought_once(): void
    {
        $this->opens(sites: ['B01' => 'Bina 01', 'B02' => 'Bina 02']);
        $this->loads([$this->row('001', 'Beton', '1000', ['site' => 'UM', 'section' => 'Beton işləri', 'kind' => 'Material', 'unit' => 'm³', 'purchase_price' => '80', 'labor_price' => '0'])]);
        $concrete = $this->at('UM-001');
        $order = $this->ordered($concrete, '100', '80', ['for_site_id' => 'none']);

        // One receipt: what has come, and into which building it went.
        $receipt = $this->startReceipt($order);
        $line = $receipt->lines()->sole();
        $this->assertSays(['Bir hissəsi və ya binalar üzrə'], $this->page('receipts.show', $receipt->id, 'storekeeper'));
        $save = route('receipts.save', $receipt->id);
        $this->assertSays(['Gəlib 90 m³ Bina 01, m³ Bina 02, m³'], $this->said($this->followingRedirects()->post($save, ['action' => "uses-{$line->id}", 'lines' => [$line->id => ['quantity' => '90']]])));
        $sites = $this->project->sites()->pluck('id', 'code');
        $this->assertSays(['Bina 01, 60 m³; Bina 02, 30 m³'], $this->said($this->followingRedirects()->post(route('receipts.uses', [$receipt->id, $line->id]), ['rows' => [$sites['B01'] => '60', $sites['B02'] => '30']])));
        $this->assertSays([
            'Qəbul təsdiqləndi. Material dərhal istifadə olunub, anbara yazılmayıb.', 'UM-001 Beton Smeta S-1, Beton işləri Dərhal istifadə olunub: Bina 01, 60 m³; Bina 02, 30 m³ 90 m³ Dərhal istifadə olunub',
        ], $this->said($this->followingRedirects()->post($save, ['action' => 'post', 'lines' => [$line->id => ['quantity' => '90', 'uses' => $line->refresh()->usesMark()]]])));
        $this->assertSays(['Qismən qəbul edilib', 'Hələ gəlməyib 800,00 AZN', 'UM-001 Beton Smeta S-1, Beton işləri Material sifarişi № 1 100 m³ 90 m³ 10 m³ 800,00 AZN 80,00 8 000,00'], $this->page('orders.show', $order->id, 'buyer'));
        $this->assertSays(['UM-001 Beton Smeta S-1, Beton işləri 0 m³ 0 m³ 0 m³'], $this->page('stock', $this->project->id, 'storekeeper'));

        // The invoice of the supplier comes on top, and nothing is counted a second time.
        $this->invoice([[$concrete, '90', '80']], ['number' => 'INV-30']);
        $this->assertSays(['Növ: Material Cəmi, AZN 7 200,00', 'Binalar üzrə işlədilən material, AZN Bina 01 4 800,00 Bina 02 2 400,00', 'UM-001 Beton 90 m³ 7 200,00'], $this->costs('material'));
        $this->assertSays(['Alınıb, invoyslar üzrə 7 200,00 AZN Faktiki maya dəyəri 7 200,00 AZN', 'Qalan materialın dəyəri 0,00 AZN', 'Təchizatçılar 0,00 7 200,00'], $this->page('projects.show', $this->project->id, 'director'));
        $this->assertSays([
            'Alınıb 7 200,00 AZN İstifadə olunub 7 200,00 AZN', 'Bina 01 0 m³ 0 m³ 60 m³ 4 800,00 AZN Bina 02 0 m³ 0 m³ 30 m³ 2 400,00 AZN', 'İstifadə olunub 90 m³ Qalan ehtiyac 910 m³ Mövcuddur 0 m³ Yoldadır 10 m³',
        ], $this->page('stock.item', [$this->project->id, $concrete->ref()], 'director'));
    }

    /** Q31. 30 bags of the common store are put aside for building 01, and then the same 30 are wanted for building 02: nobody can put them aside, hand them out or take them for a request as if they were free. The reserve has to be corrected first, with a reason. */
    public function test_q31_what_is_kept_for_one_building_is_not_free_for_another(): void
    {
        $this->opens(sites: ['B01' => 'Bina 01', 'B02' => 'Bina 02']);
        $this->loads([$this->row('001', 'Sement M400', '1000', ['site' => 'UM', 'kind' => 'Material', 'unit' => 'kisə', 'purchase_price' => '9', 'labor_price' => '0'])]);
        $cement = $this->at('UM-001');
        $this->comes($cement, '30');
        [$item, $sites] = [[$this->project->id, $cement->ref()], $this->project->sites()->pluck('id', 'code')];
        $keeps = function (string $first, string $second, array $more = []) use ($item, $sites): TestResponse {
            $version = $this->switchTo('manager')->versionOf($page = route('stock.reserve', $item));

            return $this->from($page)->post($page, ['kept' => ['company' => [$sites['B01'] => $first, $sites['B02'] => $second]], 'version' => $version, 'form_key' => $this->key(), ...$more]);
        };
        $keeps('30', '')->assertSessionHasNoErrors();
        $stands = fn (string $first, string $second) => $this->assertSays(['Anbarda 30 kisə Binalara ayrılıb 30 kisə Sərbəst 0 kisə', "Bina 01 {$first} kisə 0 kisə 0 kisə Bina 02 {$second} kisə 0 kisə 0 kisə"], $this->page('stock.item', $item, 'storekeeper'));
        $stands('30', '0');

        $keeps('30', '30')->assertSessionHasErrors();
        $this->move($cement, 'ver', '30', ['for_site_id' => $sites['B02']])->assertSessionHasErrors('quantity');
        $wanted = $this->ask($cement, '30', ['for_site_id' => $sites['B02']]);
        $this->assertSays(['UM-001 Sement M400 30 kisə , 25.02.2027 tarixinə, Bina 02 üçün', 'Anbarda sərbəst material yoxdur.'], $this->page('purchases', [], 'buyer'));
        $this->decide($wanted, '30')->assertSessionHasErrorsIn("line{$wanted->id}", 'stock');
        $stands('30', '0');

        // Less for building 01 is a correction of the reserve, and it says why.
        $keeps('0', '30')->assertSessionHasErrors('reason');
        $stands('30', '0');
        $keeps('0', '30', ['reason' => 'Bina 02 əvvəl başlayır'])->assertSessionHasNoErrors();
        $stands('0', '30');
        $this->move($cement, 'ver', '30', ['for_site_id' => $sites['B02']])->assertSessionHasNoErrors();
        $this->assertSays(['Anbarda 0 kisə', 'Sahəyə verildi Anbar → Sahə, Bina 02 30 kisə'], $this->page('stock.item', $item, 'storekeeper'));
    }

    /** Q32. Building 01 is moved before building 02 in the schedule, and then the days change again: what has to be bought first follows the schedule once it is approved, and the time of the delivery, and an order that is out already shows what is at risk. */
    public function test_q32_what_is_bought_first_follows_the_approved_schedule(): void
    {
        $this->opens(sites: ['B01' => 'Bina 01', 'B02' => 'Bina 02']);
        $this->loads([$this->row('014', 'Dam örtüyü', '100'), $this->row('014', 'Dam örtüyü', '100', ['site' => 'B02'])]);
        [$one, $two] = [$this->at('B01-014'), $this->at('B02-014')];
        [$first, $second] = [$this->planned($one, '100', '2027-04-05', '2027-04-10', ['delivery_days' => '5']), $this->planned($two, '100', '2027-03-15', '2027-03-20', ['delivery_days' => '5'])];
        $this->approveSchedule()->assertSessionHasNoErrors();
        // 40 for building 01 are ordered and come on the 20th of March, long before they are needed. The rest is asked for.
        $order = $this->buy([[$this->decided($one, '40'), '40', '12']], ['expected_on' => '2027-03-20']);
        $this->ask($one, '60', ['excess_reason' => 'Qalan hissə']);
        $this->ask($two, '100');

        // What stands first in the schedule and in the purchases, and the last day to buy it.
        $isFirst = function (string $code, string $day, string $other, string $later): void {
            $this->assertMatchesRegularExpression("/{$code}-014 .* {$day} Alınmalıdır .*{$other}-014 .* {$later} Alınmalıdır/u", $this->schedule('materiallar'));
            $this->assertMatchesRegularExpression("/{$code}-014 .*son alış günü: {$day}.*{$other}-014 .*son alış günü: {$later}/u", $this->page('purchases', [], 'buyer'));
        };
        $isFirst('B02', '09.03.2027', 'B01', '30.03.2027');
        $this->assertHides(['lazımdır.'], $this->page('orders.show', $order->id, 'buyer'));

        $this->change($first, ['starts_on' => '2027-03-08', 'ends_on' => '2027-03-13'])->assertSessionHasNoErrors();
        // Nobody has approved it yet.
        $isFirst('B02', '09.03.2027', 'B01', '30.03.2027');
        $this->assertSays(['Dam örtüyü B01-014 100 m², 05.04.2027 – 10.04.2027 100 m², 08.03.2027 – 13.03.2027'], $this->page('schedule.review', $this->project->id));
        $this->approveSchedule('Bina 01 əvvəl tikilir')->assertSessionHasNoErrors();
        $isFirst('B01', '02.03.2027', 'B02', '09.03.2027');

        // The order is what it was, and now it comes too late.
        $risk = '20.03.2027 tarixində gəlməlidir. “Dam örtüyü” işi üçün Dam örtüyü 40 m² 08.03.2027 tarixinə qədər lazımdır';
        $this->assertSays(["Sifariş edilib {$risk}.", 'B01-014 Dam örtüyü Smeta S-1, Dam işləri Material sifarişi № 1 40 m² 0 m² 40 m²'], $this->page('orders.show', $order->id, 'buyer'));
        $this->assertSays(["Materialın çatdırılması Sifariş № 1, Metal MMC: {$risk}"], $this->page('notices', [], 'buyer'));
        $this->assertSays(['Diqqət tələb edir Dam örtüyü (B01-014) 40 m² gec gələcək, 08.03.2027 tarixinə qədər sahədə olmalıdır. İş: Dam örtüyü, 08.03.2027 Məsul: Foreman Gec gələcək'], $this->schedule());

        // What takes long to deliver is bought first, though its work begins later.
        $this->putMaterial($second, $two, ['delivery_days' => '12'])->assertSessionHasNoErrors();
        $isFirst('B02', '01.03.2027', 'B01', '02.03.2027');
    }

    /** Q33. 100 m² are bought at 12 AZN, their labour costs 5 and 5 more are the profit, and there is no other cost: one m² costs 17 and is sold at 22, all of it costs 1 700 and is sold at 2 200, and 500 are earned. */
    public function test_q33_the_price_is_the_cost_and_five_more(): void
    {
        $form = $this->tenderForm(['name' => 'Dam təmiri', 'customer_id' => $this->customer()->id]);
        $this->switchTo('manager')->post(route('tenders.create'), $form)->assertSessionHasNoErrors();
        $tender = Tender::sole()->project;
        $this->joins($tender, 'estimator');
        $this->loads([$this->row('14', 'Dam örtüyü', '100', ['purchase_price' => '12', 'labor_price' => '5', 'sale_price' => null])], 'S-1', $tender);
        $offer = $this->draftOffer($tender, null);
        $this->post(route('offers.save', $offer->id), [...$this->priceForm($offer), 'action' => 'count', 'way' => 'sum', 'more' => '5'])->assertSessionHasNoErrors();
        $this->post(route('offers.save', $offer->id), [...$this->priceForm($offer), 'action' => 'send'])->assertSessionHasNoErrors();

        $sums = 'Satış dəyəri 2 200,00 AZN Plan maya dəyəri 1 700,00 AZN Plan mənfəəti 500,00 AZN Marja (mənfəət ÷ satış) 22,73%';
        // The director sees it before the price is approved. The manager, who may not see the cost, has only the sale.
        $this->assertSays(['Təsdiq gözləyir', $sums, 'Vahid maya Satış qiyməti Məbləğ Mənfəət B01-014 Dam örtüyü Dam işləri 100 m² 17,00 22,00 2 200,00 500,00'], $this->page('offers.show', $offer->id, 'director'));
        $this->assertSays(['B01-014 Dam örtüyü Dam işləri 100 m² 22,00 2 200,00'], $page = $this->page('offers.show', $offer->id));
        $this->assertHides(['17,00', '1 700,00', '500,00', '22,73', 'maya', 'mənfəət'], $page);
        $this->approveOffer($offer)->assertSessionHasNoErrors();

        // In the project itself the same line says the same.
        $this->accept($tender, $offer);
        $this->post(route('contracts.create', $tender->id), $this->contractForm(['customer_name' => 'Abşeron Evləri MMC']))->assertSessionHasNoErrors();
        $this->assertSays(['Satış dəyəri 2 200,00 AZN Maya dəyəri 1 700,00 AZN Plan mənfəəti 500,00 AZN', 'B01-014 Dam örtüyü Dam işləri 100 m² 22,00 12,00 5,00 2 200,00 500,00'], $this->page('estimates.show', $this->at('B01-014', $tender)->estimate_id, 'estimator'));
    }

    /** Q34. 100 m² are bought at 12 AZN, 60 are used up and installed at 5 AZN, and the master is paid 200: the purchase is 1 200, the store 480, what is used up 720, labour 300, the cost 1 020 and the debt to the master 100. Neither the invoice nor a payment makes the project cost more. */
    public function test_q34_what_is_used_up_costs_once(): void
    {
        $this->opens();
        $this->loads([$this->row('014', 'Dam örtüyü', '100')]);
        $roof = $this->at('B01-014');
        $deal = $this->deal('Elşən', 'volume', '5', $roof);
        $this->receive($this->ordered($roof, '100', '12'), '100');
        $stands = function (string $bought, array $cost, string $left, string $suppliers, string $masters, string $all): void {
            [$whole, $material, $labour] = $cost;
            $this->assertSays([
                "Alınıb, invoyslar üzrə {$bought} AZN Faktiki maya dəyəri {$whole} AZN", "Qalan materialın dəyəri {$left} AZN", "Təchizatçılar {$suppliers} Ustalar və texnika {$masters} Əlavə xərclər 0,00 0,00 Cəmi {$all}",
            ], $this->page('projects.show', $this->project->id, 'director'));
            foreach (['' => $whole, 'material' => $material, 'is' => $labour] as $kind => $sum) {
                $this->assertSays([$sum === '0,00' ? 'Seçdiyiniz dövrdə heç nə yoxdur.' : "Cəmi, AZN {$sum}"], $this->costs($kind));
            }
        };
        // What lies in the store has cost nothing yet, and labour has not cost anything either.
        $stands('0,00', ['0,00', '0,00', '0,00'], '1 200,00', '0,00 0,00', '0,00 0,00', '0,00 0,00');
        $this->move($roof, 'ver', '60')->assertSessionHasNoErrors();
        $this->approve($this->reported([[$roof, '60', [$deal->id => '60']]], [[$roof, '60']]))->assertSessionHasNoErrors();
        $cost = ['1 020,00', '720,00', '300,00'];
        $stands('0,00', $cost, '480,00', '0,00 0,00', '0,00 300,00', '0,00 300,00');
        $this->invoice([[$roof, '100', '12']], ['number' => 'INV-34']);
        $stands('1 200,00', $cost, '480,00', '0,00 1 200,00', '0,00 300,00', '0,00 1 500,00');
        $this->paysMaster($deal, '200', $bank = $this->opensAccount())->assertSessionHasNoErrors()->assertSessionHas('success');
        $stands('1 200,00', $cost, '480,00', '0,00 1 200,00', '200,00 100,00', '200,00 1 300,00');
        $this->paid($bank, '1200');
        $stands('1 200,00', $cost, '480,00', '1 200,00 0,00', '200,00 100,00', '1 400,00 100,00');
        $this->assertSays(['Hesablanıb 300,00 AZN Ödənilib 200,00 AZN Borc 100,00 AZN'], $this->page('deals.show', $deal->id, 'director'));
        $this->assertSays(['Qalığın dəyəri 480,00 AZN Alınıb 1 200,00 AZN İstifadə olunub 720,00 AZN Orta alış qiyməti 12,00 AZN'], $this->page('stock.item', [$this->project->id, $roof->ref()], 'director'));
        $this->assertSays(['Material 720,00 İş haqqı 300,00'], $this->costs());
        $this->assertSays(['B01-014 Dam örtüyü 60 m² 720,00'], $this->costs('material'));
        $this->assertSays(['Elşən', 'B01-014', '300,00'], $this->costs('is'));
    }

    /** Q35. The customer gives 10 pieces of a material and a master puts them in for 4 AZN each: the company has bought nothing, and the confirmed installation costs 40 AZN. */
    public function test_q35_material_of_the_customer_costs_only_its_installation(): void
    {
        $this->opens();
        $this->loads([$this->row('021', 'Qapı', '10', ['unit' => 'ədəd', 'purchase_price' => '60', 'labor_price' => '4', 'sale_price' => '90'])]);
        $door = $this->at('B01-021');
        $receipt = $this->startReceipt(null, 'customer');
        $this->post(route('receipts.line', $receipt->id), ['movqe' => $door->ref(), 'quantity' => '10', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->postReceipt($receipt, ['10'])->assertSessionHasNoErrors();
        $this->move($door, 'ver', '10', ['owner' => 'customer'])->assertSessionHasNoErrors();
        $deal = $this->deal('Elşən', 'volume', '4', $door);
        $report = $this->reported([[$door, '10', [$deal->id => '10']]], [[$door, '10', 'customer']]);
        $says = fn (string $cost) => $this->assertSays([
            "Alınıb, invoyslar üzrə 0,00 AZN Faktiki maya dəyəri {$cost} AZN", 'Qalan materialın dəyəri 0,00 AZN', "Təchizatçılar 0,00 0,00 Ustalar və texnika 0,00 {$cost}",
        ], $this->page('projects.show', $this->project->id, 'director'));
        $says('0,00');
        $this->approve($report)->assertSessionHasNoErrors();
        $says('40,00');
        // The door itself is no row there: nobody has bought it.
        $this->assertSays(['Növ Məbləğ, AZN İş haqqı 40,00'], $this->costs());
        $this->assertSays(['Alınıb 0,00 AZN İstifadə olunub 0,00 AZN', 'İstifadə olunub 10 ədəd', 'Sahə, sifarişçinin materialı'], $this->page('stock.item', [$this->project->id, $door->ref()], 'director'));
        $this->assertSays(['1 ədəd üçün: 4,00 AZN', 'Hesablanıb 40,00 AZN Ödənilib 0,00 AZN Borc 40,00 AZN'], $this->page('deals.show', $deal->id, 'director'));
    }

    /** Q36. A package of 900 AZN is divided into 600 for the material and 300 for its installation, and then the same installation is tied to it from the side of the masters: the cost and the debt to the supplier are 900, and the 300 are not counted a second time. */
    public function test_q36_a_package_with_its_installation_is_counted_once(): void
    {
        $this->opens();
        $this->loads([$this->row('031', 'Pəncərə', '10', ['unit' => 'ədəd', 'purchase_price' => '60', 'labor_price' => '30', 'sale_price' => '120'])]);
        $window = $this->at('B01-031');
        $this->receive($this->ordered($window, '10', '90'), '10');
        $invoice = $this->invoice([[$window, '10', '90']], ['number' => 'INV-36']);
        $this->divide($package = $invoice->lines()->sole(), '300', '10')->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSays(['Məbləğ 900,00 AZN Ödənilib 0,00 AZN Qalıb 900,00 AZN', 'Montaj 300,00 AZN, material 600,00 AZN'], $this->page('invoices.show', $invoice->id, 'finance'));

        // The master of the supplier has put them in, and the report says so. Now the same work stands there twice, and the page says that it may be one.
        $deal = $this->deal('Pəncərə ustası', 'volume', '30', $window);
        $this->move($window, 'ver', '10')->assertSessionHasNoErrors();
        $this->approve($this->reported([[$window, '10', [$deal->id => '10']]], [[$window, '10']]))->assertSessionHasNoErrors();
        $this->assertSays(['Faktiki maya dəyəri 1 200,00 AZN Təkrar ola bilər: 300,00 AZN'], $this->page('projects.show', $this->project->id, 'director'));
        $this->assertSays(['Bu işin montajı təchizatçının invoysunda da var: İnvoys № INV-36', 'Eyni işdir?'], $this->page('deals.show', $deal->id));

        $this->sameWork($deal, $package, 'same')->assertSessionHasNoErrors()->assertSessionHas('success');
        $page = $this->page('projects.show', $this->project->id, 'director');
        $this->assertSays([
            'Alınıb, invoyslar üzrə 900,00 AZN Faktiki maya dəyəri 900,00 AZN', 'Qalan materialın dəyəri 0,00 AZN',
            'Təchizatçılar 0,00 900,00 Ustalar və texnika 0,00 0,00 Əlavə xərclər 0,00 0,00 Cəmi 0,00 900,00',
        ], $page);
        $this->assertHides(['Təkrar ola bilər'], $page);
        $this->assertSays(['Cəmi, AZN 900,00', 'Material 600,00 Montaj (invoysla) 300,00'], $this->costs());
        $this->assertSays(['L-002 Yaşayış binası 900,00 0,00 0,00 900,00 0,00'], $this->page('suppliers.show', $this->supplier->id, 'finance'));
    }

    /** Q37. The labour of one material costs nothing, of the second nobody knows it and of the third it is 5 AZN, and then a purchase price changes: nothing and unknown look different, the cost is said to be incomplete, the former price stays in the history and the price of the contract is what it was. */
    public function test_q37_an_unknown_labour_price_is_not_nothing(): void
    {
        $this->opens();
        $this->loads([
            $this->row('014', 'Dam örtüyü', '100', ['labor_price' => '0']), $this->row('015', 'Taxta', '100', ['labor_price' => null]), $this->row('016', 'Buxar izolyasiyası', '100', ['labor_price' => '5']),
        ]);
        $roof = $this->at('B01-014');
        $this->switchTo('manager')->post(route('contracts.create', $this->project->id), $this->contractForm(['customer_name' => 'Abşeron Evləri MMC', 'amount' => '6600']))->assertSessionHasNoErrors();
        $unknown = 'Natamam hesab: 1 mövqenin alış və ya işçilik qiyməti məlum deyil. Bu mövqelər maya dəyərinə və mənfəətə daxil edilməyib.';
        // Without the 1 200 of the wood, which are only a part of what it costs.
        $this->assertSays([
            "Satış dəyəri 6 600,00 AZN Maya dəyəri 2 900,00 AZN Plan mənfəəti 1 500,00 AZN {$unknown}", 'B01-014 Dam örtüyü Dam işləri 100 m² 22,00 12,00 0,00 2 200,00 1 000,00',
            'B01-015 Taxta Dam işləri 100 m² 22,00 12,00 məlum deyil 2 200,00 natamam', 'B01-016 Buxar izolyasiyası Dam işləri 100 m² 22,00 12,00 5,00 2 200,00 500,00',
        ], $this->page('estimates.show', $roof->estimate_id, 'estimator'));
        $this->assertSays([$unknown], $this->page('projects.show', $this->project->id, 'director'));

        $form = $this->switchTo('estimator')->get($url = route('estimates.prices', $roof->estimate_id))->assertOk()->getContent();
        preg_match_all('/name="lines\[(\d+)\]\[(purchase|labor)\]" value="([^"]*)"/', $form, $boxes, PREG_SET_ORDER);
        $typed = [];
        foreach ($boxes as [, $line, $field, $price]) {
            $typed[$line][$field] = $price;
        }
        $this->assertSame([['purchase' => '12', 'labor' => '0'], ['purchase' => '12', 'labor' => ''], ['purchase' => '12', 'labor' => '5']], array_values($typed));
        $typed[$roof->id]['purchase'] = '14';
        $this->post($url, ['version' => $this->versionOf($url), 'action' => 'keep', 'lines' => $typed])->assertSessionHasNoErrors();
        $this->assertSays([
            '1 mövqenin alış və ya işçilik qiyməti məlum deyil. Plan maya dəyəri və mənfəət natamamdır.', 'Dəyişikliklərin tarixçəsi B01-014 Dam örtüyü Estimator, 22.02.2027 09:00 Alış: 12,00 → 14,00',
        ], $page = $this->page('estimates.prices', $roof->estimate_id, 'estimator'));
        $this->assertHides(['İşçilik: '], $page);
        $this->assertSays([
            "Satış dəyəri 6 600,00 AZN Maya dəyəri 3 100,00 AZN Plan mənfəəti 1 300,00 AZN {$unknown}", 'B01-014 Dam örtüyü Dam işləri 100 m² 22,00 14,00 0,00 2 200,00 800,00', 'B01-015 Taxta Dam işləri 100 m² 22,00 12,00 məlum deyil 2 200,00 natamam',
        ], $this->page('estimates.show', $roof->estimate_id, 'estimator'));
        $this->assertSays(['Müqavilə № M-15', 'Məbləğ, ƏDV-siz 6 600,00 AZN'], $this->page('contracts.show', $this->project->id));
    }

    /** Q38. The customer tries to read in the cabinet what a material costs us, its labour, the cost and the profit: all of it is closed, and the only price they see is the sale price that was shared with them. */
    public function test_q38_the_customer_reads_no_price_of_ours(): void
    {
        $this->opens();
        $this->loads([$this->row('014', 'Üzlük kafel', '100', ['purchase_price' => '12.37', 'labor_price' => '5.41', 'sale_price' => '22.63'])]);
        $tiles = $this->at('B01-014');
        $this->joins($this->project, 'customer');
        $this->represent('customer');
        $question = $this->sendToCustomer($this->askCustomer($tiles, '100', ['agreed_price' => '21.94'], 'manager'));
        // All of it stands in the estimate.
        $this->assertSays(['Satış dəyəri 2 263,00 AZN Maya dəyəri 1 778,00 AZN Plan mənfəəti 485,00 AZN', '22,63 12,37 5,41 2 263,00 485,00'], $this->page('estimates.show', $tiles->estimate_id, 'director'));

        $ours = ['12,37', '12.37', '5,41', '5.41', '17,78', '17.78', '1 778', '1778', '485', '22,63', '22.63', '2 263', 'maya', 'mənfəət', 'Alış', 'İşçilik', 'Metal MMC'];
        $this->switchTo('customer');
        $pages = ['home' => [], 'cabinet' => [], 'cabinet.show' => $this->project->id, 'projects.show' => $this->project->id, 'cabinet.approvals' => $this->project->id, 'cabinet.approval' => [$this->project->id, $question->id], 'notices' => []];
        foreach ($pages as $route => $which) {
            $this->assertHides($ours, $this->followingRedirects()->get(route($route, $which)));
        }
        $this->assertSays(['Kafel Marka Marazzi Model X-200', '21,94 AZN'], $this->said($this->get(route('cabinet.approval', [$this->project->id, $question->id]))->assertOk()));

        $sheet = $tiles->estimate_id;
        $closed = [
            'estimates.show' => $sheet, 'estimates.prices' => $sheet, 'estimates.excel' => $sheet, 'estimates.file' => $sheet, 'stock' => $this->project->id, 'stock.item' => [$this->project->id, $tiles->ref()], 'panel' => [],
            'panel.show' => [$this->project->id, 'borc'], 'summary' => [], 'summary.plan' => [], 'summary.costs' => [], 'projects.result' => $this->project->id, 'purchases' => [], 'suppliers' => [], 'invoices' => [], 'expenses' => [], 'contracts.show' => $this->project->id, 'check' => $this->project->id, 'approvals.show' => $question->id, 'search' => ['q' => 'kafel'],
        ];
        foreach ($closed as $route => $which) {
            $this->get(route($route, $which))->assertForbidden();
        }
    }
}
