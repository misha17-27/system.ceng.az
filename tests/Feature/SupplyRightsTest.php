<?php

namespace Tests\Feature;

use App\Models\ExtraMaterial;
use App\Models\LogEntry;
use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\Receipt;
use App\Models\StockMovement;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\BuildsProject;
use Tests\TestCase;

/** Who may do what in step 2, straight from the table in docs/TZ.md. */
class SupplyRightsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private const ROLES = ['director', 'admin', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance', 'customer'];

    /** Prices nobody would meet by chance: sale, purchase and labour in the estimate, and the price of the order. */
    private const PRICES = ['sale' => '29,31', 'purchase' => '17,35', 'labour' => '6,47', 'order' => '13,57'];

    /** @var array<string, string> every page of step 2 */
    private array $pages;

    private Receipt $receipt;

    private PurchaseOrder $order;

    private MaterialRequestLine $asked;

    private MaterialRequestLine $waiting;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
        $item = $this->line('14', '100', more: ['sale_price' => '29.31', 'purchase_price' => '17.35', 'labor_price' => '6.47']);
        $this->order = $this->ordered($item, '100', '13,57', ['photo' => $this->picture()]);
        $this->receipt = $this->receive($this->order, '60');
        $this->asked = MaterialRequestLine::sole();
        $extra = ['name' => 'Bolt', 'unit' => 'ədəd', 'site_id' => $item->site_id, 'extra_reason' => 'x', 'esas' => 'yox', 'quantity' => '5', 'needed_on' => today()->format('Y-m-d'), 'form_key' => $this->key()];
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $extra)->assertSessionHasNoErrors();
        $this->waiting = MaterialRequestLine::latest('id')->first();
        $this->post(route('requests.send', $this->waiting->request_id));
        $id = $this->project->id;
        $this->pages = [
            'suppliers' => route('suppliers'), 'suppliers.show' => route('suppliers.show', $this->supplier->id), 'suppliers.create' => route('suppliers.create'), 'suppliers.edit' => route('suppliers.edit', $this->supplier->id),
            'purchases' => route('purchases'), 'orders.show' => route('orders.show', $this->order->id), 'orders.create' => route('orders.create', $id),
            'requests' => route('requests', $id), 'requests.show' => route('requests.show', $this->asked->request_id), 'requests.create' => route('requests.create', [$id, 'movqe' => $item->ref()]),
            'stock' => route('stock', $id), 'stock.item' => route('stock.item', [$id, $item->ref()]), 'stock.move' => route('stock.move', [$id, $item->ref(), 'ver']),
            'receipts.show' => route('receipts.show', $this->receipt->id), 'receipts.create' => route('receipts.create', $id),
            'files.show' => route('files.show', $this->asked->attachments->sole()->id),
        ];
    }

    public function test_pages_open_only_for_the_roles_in_the_table(): void
    {
        $buys = ['director', 'buyer'];
        $seesOrders = ['director', 'manager', 'buyer', 'storekeeper', 'finance'];
        $asks = ['director', 'manager', 'foreman', 'buyer'];
        $seesRequests = ['director', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper'];
        $seesStock = ['director', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance'];
        $keepsStock = ['estimator', 'storekeeper'];
        $allowed = [
            'suppliers' => $seesOrders, 'suppliers.show' => $seesOrders, 'suppliers.create' => $buys, 'suppliers.edit' => $buys,
            'purchases' => $seesOrders, 'orders.show' => $seesOrders, 'orders.create' => $buys,
            'requests' => $seesRequests, 'requests.show' => $seesRequests, 'requests.create' => $asks,
            'stock' => $seesStock, 'stock.item' => $seesStock, 'stock.move' => $keepsStock,
            'receipts.show' => $seesStock, 'receipts.create' => $keepsStock, 'files.show' => $seesRequests,
        ];
        $this->assertSame(array_keys($this->pages), array_keys($allowed));
        foreach (self::ROLES as $role) {
            $this->switchTo($role);
            foreach ($this->pages as $name => $url) {
                $expected = in_array($role, $allowed[$name], true) ? 200 : ($name === 'files.show' ? 404 : 403);
                $this->assertSame($expected, $this->get($url)->getStatusCode(), "{$name} for {$role}");
            }
        }
    }

    public function test_actions_are_open_only_to_the_roles_in_the_table(): void
    {
        [$buys, $asks, $keeps] = [['director', 'buyer'], ['director', 'manager', 'foreman', 'buyer'], ['estimator', 'storekeeper']];
        $id = $this->project->id;
        [$request, $line, $item] = [$this->asked->request_id, $this->asked->id, $this->asked->ref()];
        $uses = [$this->receipt->id, $this->receipt->lines()->value('id')];
        $actions = [
            ['post', route('suppliers.store'), $buys], ['put', route('suppliers.update', $this->supplier->id), $buys],
            ['post', route('purchases.decide', $line), $buys], ['post', route('orders.store', $id), $buys],
            ['put', route('orders.update', $this->order->id), $buys], ['post', route('orders.cancel', $this->order->id), $buys], ['post', route('orders.expect', $this->order->id), $buys],
            ['post', route('requests.create', $id), $asks], ['post', route('requests.line', $request), $asks], ['delete', route('requests.remove', [$request, $line]), $asks], ['delete', route('requests.drop', [$id, $request]), $asks],
            ['post', route('requests.send', $request), $asks], ['post', route('requests.cancel', $request), $asks],
            ['post', route('stock.move', [$id, $item, 'ver']), $keeps], ['post', route('stock.reverse', StockMovement::first()->id), $keeps],
            ['post', route('receipts.create', $id), $keeps], ['post', route('receipts.save', $this->receipt->id), $keeps], ['post', route('receipts.line', $this->receipt->id), $keeps], ['post', route('receipts.uses', $uses), $keeps],
            ['delete', route('receipts.drop', [$id, $this->receipt->id]), $keeps], ['post', route('receipts.attach', $this->receipt->id), $keeps], ['post', route('receipts.cancel', $this->receipt->id), $keeps],
            ['post', route('extras.approve', ExtraMaterial::first()->id), ['estimator']],
        ];
        foreach (self::ROLES as $role) {
            $this->switchTo($role);
            foreach ($actions as [$method, $url, $allowed]) {
                $this->assertSame(! in_array($role, $allowed, true), $this->{$method}($url)->getStatusCode() === 403, "{$method} {$url} for {$role}");
            }
        }
    }

    public function test_other_project_does_not_exist(): void
    {
        $stranger = $this->person('stranger', array_filter(Role::cases(), fn (Role $role) => $role !== Role::Director));
        $this->switchTo($stranger);
        foreach (array_diff_key($this->pages, array_flip(['suppliers', 'suppliers.show', 'suppliers.create', 'suppliers.edit', 'purchases'])) as $name => $url) {
            $this->assertSame(404, $this->get($url)->getStatusCode(), $name);
        }
        $this->get($this->pages['purchases'])->assertOk()->assertDontSee('B01-014')->assertDontSee('Məktəb');
        [$id, $request, $item] = [$this->project->id, $this->asked->request_id, $this->asked->ref()];
        foreach ([
            ['post', route('purchases.decide', $this->asked->id)], ['post', route('orders.store', $id)], ['put', route('orders.update', $this->order->id)], ['post', route('orders.cancel', $this->order->id)], ['post', route('orders.expect', $this->order->id)],
            ['post', route('requests.create', $id)], ['post', route('requests.send', $request)], ['post', route('requests.cancel', $request)], ['post', route('requests.line', $request)],
            ['post', route('stock.move', [$id, $item, 'ver'])], ['post', route('stock.reverse', StockMovement::first()->id)], ['post', route('receipts.create', $id)], ['post', route('receipts.save', $this->receipt->id)],
            ['get', route('receipts.uses', $uses = [$this->receipt->id, $this->receipt->lines()->value('id')])], ['post', route('receipts.uses', $uses)], ['post', route('receipts.attach', $this->receipt->id)], ['post', route('receipts.cancel', $this->receipt->id)], ['post', route('extras.approve', ExtraMaterial::first()->id)],
            ['delete', route('receipts.drop', [$id, $this->receipt->id])], ['delete', route('receipts.drop', [$id, 999999999])],
            ['delete', route('requests.drop', [$id, $request])], ['delete', route('requests.drop', [$id, 999999999])],
        ] as [$method, $url]) {
            $this->assertSame(404, $this->{$method}($url, ['reason' => 'x'])->getStatusCode(), "{$method} {$url}");
        }
        // A position of someone else's project does not open through one's own.
        $own = $this->makeProject('Bağça');
        $own->members()->attach($stranger);
        $this->get(route('stock.item', [$own->id, $item]))->assertNotFound();
        $this->get(route('stock.item', [$own->id, ExtraMaterial::first()->ref()]))->assertNotFound();
        $this->get(route('requests.create', [$own->id, 'movqe' => $item]))->assertNotFound();
    }

    public function test_guest_sees_nothing(): void
    {
        $this->flushSession();
        auth()->logout();
        // The address for programs asks for a key instead, see McpTest.
        foreach (Route::getRoutes() as $route) {
            if ($route->getName() && ! in_array($route->getName(), ['login', 'setup', 'storage.local', 'storage.local.upload', 'mcp'], true)) {
                $this->assertContains('auth', $route->gatherMiddleware(), $route->getName());
            }
        }
        foreach ($this->pages as $name => $url) {
            $this->assertStringEndsWith('/giris', (string) $this->get($url)->headers->get('Location'), $name);
        }
    }

    public function test_prices_do_not_reach_those_who_may_not_see_them(): void
    {
        $orders = ['orders.show', 'purchases', 'suppliers.show'];
        // Who sees which prices, and where the price of the order is allowed.
        $rules = [
            'manager' => ['sale', []], 'estimator' => ['sale', []], 'foreman' => [null, []], 'storekeeper' => [null, []],
            'buyer' => [null, $orders], 'finance' => ['sale', $orders],
        ];
        $pages = [...$this->pages, 'projects.show' => route('projects.show', $this->project->id), 'estimates.show' => route('estimates.show', $this->project->estimates()->first()->id)];
        foreach ($rules as $role => [$sees, $where]) {
            $this->switchTo($role);
            foreach ($pages as $name => $url) {
                $answer = $this->get($url);
                foreach (self::PRICES as $kind => $price) {
                    if ($kind === $sees || ($kind === 'order' && in_array($name, $where, true)) || $name === 'files.show') {
                        continue;
                    }
                    foreach ([$price, str_replace(',', '.', $price)] as $text) {
                        $answer->assertDontSee($text);
                    }
                }
                if (! in_array($name, $where, true) && $name !== 'files.show') {
                    // 100 × 13,57 and 60 × 13,57
                    $answer->assertDontSee(azn('1357'))->assertDontSee('814,20');
                }
            }
        }
        foreach (['buyer', 'finance', 'director', 'pricer'] as $who) {
            $this->switchTo($who)->get($this->pages['orders.show'])->assertSee('13,57')->assertSee(azn('1357').' AZN');
        }
        foreach (['director', 'pricer'] as $who) {
            $this->switchTo($who)->get($this->pages['stock'])->assertSee('814,20');
        }
        foreach (LogEntry::pluck('text') as $text) {
            $this->assertStringNotContainsString('13,57', $text);
        }
    }

    public function test_right_to_prices_opens_the_store_value(): void
    {
        $this->switchTo('storekeeper')->get($this->pages['stock.item'])->assertOk()->assertDontSee('Orta alış qiyməti');
        $person = $this->people['storekeeper'];
        $person->can_view_costs = true;
        $person->save();
        $this->switchTo($person->fresh())->get($this->pages['stock.item'])->assertSee('Orta alış qiyməti')->assertSee('13,57');
    }

    public function test_closed_project_is_only_read(): void
    {
        $extra = ExtraMaterial::first();
        $draft = $this->startReceipt(null);
        $uses = [$draft->id, $draft->lines()->forceCreate(['site_id' => $extra->site_id, 'estimate_line_id' => $this->asked->estimate_line_id, 'quantity' => '5'])->id];
        $this->ask($this->line('15', '5'), '1', send: false);
        $request = MaterialRequest::latest('id')->first();
        $movements = StockMovement::count();
        Project::whereKey($this->project->id)->update(['status' => 'closed']);
        $home = route('projects.show', $this->project->id);
        $id = $this->project->id;
        foreach (['storekeeper' => ['suppliers', 'purchases', 'orders.show', 'requests', 'requests.show', 'stock', 'stock.item', 'receipts.show', 'files.show'], 'buyer' => ['requests', 'orders.show', 'purchases']] as $role => $names) {
            $this->switchTo($role);
            foreach ($names as $name) {
                $this->get($this->pages[$name])->assertOk()->assertDontSee('Ləğv et')->assertDontSee('Material qəbul et')->assertDontSee('Material sifariş et');
            }
        }
        $refused = [
            'buyer' => [['get', $this->pages['requests.create']], ['get', $this->pages['orders.create']], ['post', route('orders.store', $id)], ['post', route('orders.cancel', $this->order->id)], ['post', route('orders.expect', $this->order->id)], ['post', route('purchases.decide', $this->asked->id)], ['post', route('requests.cancel', $this->asked->request_id)]],
            'foreman' => [['post', route('requests.create', $id)], ['post', route('requests.send', $request->id)], ['post', route('requests.line', $request->id)], ['delete', route('requests.remove', [$request->id, $request->lines()->first()->id])], ['delete', route('requests.drop', [$id, $request->id])]],
            'storekeeper' => [['get', $this->pages['receipts.create']], ['get', $this->pages['stock.move']], ['post', route('stock.move', [$id, $this->asked->ref(), 'ver'])], ['post', route('stock.reverse', StockMovement::first()->id)], ['post', route('receipts.create', $id)], ['post', route('receipts.save', $draft->id)], ['post', route('receipts.line', $draft->id)], ['get', route('receipts.uses', $uses)], ['post', route('receipts.uses', $uses)], ['delete', route('receipts.drop', [$id, $draft->id])], ['post', route('receipts.attach', $this->receipt->id)], ['post', route('receipts.cancel', $this->receipt->id)]],
            'estimator' => [['post', route('extras.approve', $extra->id)]],
        ];
        foreach ($refused as $role => $calls) {
            $this->switchTo($role);
            foreach ($calls as [$method, $url]) {
                $this->{$method}($url, ...($method === 'get' ? [] : [['reason' => 'x']]))->assertRedirect($home)->assertSessionHas('warning', Project::CLOSED);
            }
        }
        $this->assertSame([$movements, null, 'draft'], [StockMovement::count(), $extra->fresh()->approved_at, $request->fresh()->status]);
        $this->assertNull($draft->fresh()->posted_at);
    }

    public function test_menu_shows_only_own_sections(): void
    {
        $works = ['Layihələr', 'Tapşırıqlar'];
        $menu = [
            'director' => ['Panel', ...$works, 'Satınalma', 'Maliyyə', 'İdarəetmə'], 'admin' => ['Layihələr', 'Əməkdaşlar'], 'manager' => [...$works, 'Satınalma', 'Maliyyə', 'Sifarişçilər'],
            'estimator' => [...$works, 'Yekun hesabatlar'], 'foreman' => $works, 'buyer' => [...$works, 'Satınalma', 'Maliyyə'], 'storekeeper' => [...$works, 'Satınalma'], 'finance' => [...$works, 'Satınalma', 'Maliyyə'], 'customer' => ['Layihələr'],
        ];
        $tabs = [
            'panel' => ['Panel', 'Yekun hesabatlar'], 'summary' => ['Panel', 'Yekun hesabatlar'],
            'purchases' => ['Satınalma', 'Təchizatçılar'], 'suppliers' => ['Satınalma', 'Təchizatçılar'], 'customers' => ['Sifarişçilər', 'Əməkdaşlar', 'Jurnal'], 'journal' => ['Sifarişçilər', 'Əməkdaşlar', 'Jurnal'],
            'tasks' => ['Tapşırıqlar', 'Nəzarət'], 'control' => ['Tapşırıqlar', 'Nəzarət'], 'cash' => ['İnvoyslar', 'Ödənişlər', 'Əlavə xərclər', 'Ustalar və podratçılar', 'Texnika', 'Kassa və bank'], 'home' => ['Layihələr', 'Tenderlər'], 'tenders' => ['Layihələr', 'Tenderlər'],
        ];
        $links = function (string $page, string $nav): array {
            preg_match('/<nav [^>]*aria-label="'.$nav.'">(.*?)<\/nav>/su', $page, $found);
            preg_match_all('/>([^<>]+)<\/a>/u', $found[1] ?? '', $names);

            return $names[1];
        };
        foreach (self::ROLES as $role) {
            $this->assertSame($menu[$role], $links($this->switchTo($role)->get(route('home'))->assertOk()->getContent(), 'Bölmələr'), $role);
        }
        $this->switchTo('director');
        foreach ($tabs as $name => $expected) {
            $this->assertSame($expected, $links($this->get(route($name))->assertOk()->getContent(), 'Bölmənin səhifələri'), $name);
        }
        $this->switchTo('admin')->get(route('users'))->assertOk()->assertDontSee('Bölmənin səhifələri');
        $page = fn (string $role) => $this->switchTo($role)->get(route('projects.show', $this->project->id));
        $page('foreman')->assertSee('Material sifariş et')->assertSee('Anbar');
        $page('estimator')->assertSee('Material sifarişləri')->assertDontSee('Material sifariş et');
        $page('finance')->assertDontSee('Material sifarişləri')->assertSee('Anbar');
        $page('customer')->assertDontSee('Material sifarişləri')->assertDontSee('Anbar');
    }

    public function test_every_refusal_is_in_azerbaijani(): void
    {
        $id = $this->project->id;
        $junk = ['quantity' => 'x', 'needed_on' => 'x', 'supplier_id' => 'x', 'received_on' => 'x', 'happened_on' => 'x', 'expected_on' => 'x', 'form_key' => 'x', 'payment_days' => 'x', 'email' => 'x', 'price' => 'x', 'delivery_cost' => 'x', 'lines' => ['x' => ['quantity' => 'x']], 'photo' => 'x', 'site_id' => 'x', 'owner' => 'x', 'place' => 'x', 'source' => 'x', 'stock' => 'x', ...array_fill_keys(['note', 'name', 'esas', 'reason', 'given_by'], str_repeat('x', 301))];
        $calls = [
            'buyer' => [route('suppliers.store'), route('orders.store', $id), route('purchases.decide', $this->waiting->id), route('orders.cancel', $this->order->id), route('requests.create', $id)],
            'storekeeper' => [route('receipts.create', $id), route('receipts.attach', $this->receipt->id), route('receipts.cancel', $this->receipt->id), route('stock.move', [$id, $this->asked->ref(), 'ver']), route('stock.move', [$id, $this->asked->ref(), 'silinme']), route('stock.move', [$id, $this->asked->ref(), 'techizatciya'])],
        ];
        foreach ($calls as $role => $urls) {
            $this->switchTo($role);
            foreach ($urls as $url) {
                foreach ([[], $junk] as $data) {
                    $this->flushSession();
                    $this->actingAs($this->people[$role]);
                    $this->post($url, $data)->assertStatus(302)->assertSessionHas('errors');
                    foreach (session('errors')->getBags() as $bag) {
                        foreach ($bag->all() as $text) {
                            $this->assertDoesNotMatchRegularExpression('/validation\.|\b(The|field|must|is|be|required|selected)\b/', $text, $url);
                        }
                    }
                }
            }
        }
    }

    public function test_error_pages_are_understandable(): void
    {
        $this->switchTo('foreman')->get('/yoxdur')->assertNotFound()->assertSee('Səhifə tapılmadı');
        $this->get('/layihe/99999999999999999999')->assertNotFound()->assertSee('Səhifə tapılmadı');
        $this->get($this->pages['purchases'])->assertForbidden()->assertSee('Layihələrə qayıt');
        $this->call('POST', route('requests.create', $this->project->id), server: ['CONTENT_LENGTH' => 10 ** 12])->assertStatus(413)->assertSee('Fayl çox böyükdür');
    }

    /** Only the estimator may confirm a material outside the estimate. Where the team has none the director is told of it, and the pages have to say what helps. */
    public function test_without_an_estimator_the_pages_say_who_has_to_be_added(): void
    {
        $pages = [route('stock', $this->project->id), route('stock.item', [$this->project->id, ExtraMaterial::first()->ref()])];
        foreach ($pages as $page) {
            $this->switchTo('director')->get($page)->assertOk()->assertDontSee('smeta mühəndisi yoxdur');
        }
        $this->people['estimator']->forceFill(['is_active' => false])->save();
        foreach ($pages as $page) {
            $this->switchTo('director')->get($page)->assertOk()->assertSee('Bu layihədə smeta mühəndisi yoxdur')->assertSee('səhifəsində bu layihəyə smeta mühəndisi əlavə edin');
            $this->switchTo('foreman')->get($page)->assertOk()->assertSee('Şirkət rəhbəri layihəyə smeta mühəndisi əlavə etməlidir')->assertDontSee('səhifəsində bu layihəyə');
        }
    }
}
