<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Estimate;
use App\Models\Offer;
use App\Models\Project;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsProject;
use Tests\TestCase;

/** Who may do what in step 9, straight from the table in docs/TZ.md. */
class TenderRightsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private const ROLES = ['director', 'admin', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance', 'customer'];

    private const SEES = ['director', 'manager', 'estimator'];

    private const RUNS = ['director', 'manager'];

    /** Those who load estimates: the director, and an estimator or a manager with the right to costs. */
    private const PRICES = ['director', 'estimator'];

    private const CONTRACTS = ['director', 'manager', 'estimator', 'finance'];

    private const ESTIMATES = ['director', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance'];

    /** Cost 17,35 + 6,47 = 23,82, sale 29,31; 100 m² make 2 382, 2 931 and a profit of 549. */
    private const LINE = ['purchase_price' => '17.35', 'labor_price' => '6.47', 'sale_price' => '29.31'];

    private const COST = ['17,35', '17.35', '6,47', '6.47', '23,82', '2 382', '549,00', '18,73%', 'maya', 'mənfəət', 'Mənfəət', 'Marja'];

    private const SALE = ['29,31', '29.31', '2 931'];

    private Project $tender;

    private Offer $offer;

    private Estimate $typed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        // An open tender with an approved version, one more in work and an estimate typed by hand.
        $this->tender = $this->tender(['name' => 'Anbar binası', 'representative' => 'Rauf Əliyev'], self::LINE);
        $this->offer = $this->offer($this->tender, null);
        $this->switchTo('estimator')->post(route('estimates.blank', $this->tender->id), ['number' => 'Ə-1', 'vat' => 'ƏDV-siz', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->typed = $this->tender->estimates()->where('number', 'Ə-1')->sole();
        $this->line('7', '1', project: $this->tender)->forceFill(['estimate_id' => $this->typed->id])->save();
        // And a project with a contract, from the same kind of tender.
        $this->project = $this->tender(['name' => 'Məktəb təmiri'], self::LINE);
        $this->offer($this->project, null);
        $this->contract($this->project, ['amount' => '2931']);
        $this->project->members()->syncWithoutDetaching(collect($this->people)->pluck('id')->all());
        $this->tender->members()->syncWithoutDetaching(collect($this->people)->pluck('id')->all());
    }

    public function test_pages_open_only_for_the_roles_in_the_table(): void
    {
        [$tender, $project, $typed] = [$this->tender->id, $this->project->id, $this->typed];
        $loaded = $this->project->estimates()->sole()->id;
        $plain = $this->makeProject('Müqaviləsiz');
        $plain->members()->attach(collect($this->people)->pluck('id')->all());
        $pages = [
            [route('tenders'), self::SEES], [route('tenders.show', $tender), self::SEES], [route('offers.show', $this->offer->id), self::SEES], [route('offers.excel', $this->offer->id), self::SEES], [route('offers.print', $this->offer->id), self::SEES],
            [route('tenders.create'), self::RUNS], [route('tenders.edit', $tender), self::RUNS], [route('tenders.outcome', $tender), self::RUNS], [route('contracts.create', $plain->id), self::RUNS], [route('contracts.edit', $project), self::RUNS],
            [route('contracts.show', $project), self::CONTRACTS],
            [route('estimates.blank', $tender), self::PRICES], [route('estimates.edit', $typed->id), self::PRICES], [route('estimates.line', $typed->id), self::PRICES], [route('estimates.line.edit', [$typed->id, $typed->lines()->value('id')]), self::PRICES], [route('estimates.prices', $loaded), self::PRICES],
            [route('estimates.show', $loaded), self::ESTIMATES], [route('estimates.version', [$loaded, 1]), self::ESTIMATES],
        ];
        foreach (self::ROLES as $role) {
            $this->switchTo($role);
            foreach ($pages as [$url, $allowed]) {
                $this->assertSame(in_array($role, $allowed, true) ? 200 : 403, $this->get($url)->getStatusCode(), "{$url} for {$role}");
            }
            // Those who see estimates but no tenders do not learn that this one exists.
            $estimate = $this->get(route('estimates.show', $typed->id))->getStatusCode();
            $this->assertSame(match (true) {
                in_array($role, self::SEES, true) => 200, in_array($role, self::ESTIMATES, true) => 404, default => 403,
            }, $estimate, "estimate of a tender for {$role}");
        }
    }

    public function test_actions_are_open_only_to_the_roles_in_the_table(): void
    {
        [$tender, $project, $offer, $typed] = [$this->tender->id, $this->project->id, $this->offer->id, $this->typed];
        $line = $typed->lines()->value('id');
        $actions = [
            ['post', route('tenders.create'), self::RUNS], ['put', route('tenders.edit', $tender), self::RUNS], ['post', route('tenders.outcome', $tender), self::RUNS], ['post', route('tenders.reopen', $tender), self::RUNS],
            ['post', route('offers.submit', $offer), self::RUNS], ['post', route('offers.takeback', $offer), self::RUNS],
            ['post', route('contracts.create', $project), self::RUNS], ['put', route('contracts.edit', $project), self::RUNS], ['post', route('contracts.attach', $project), self::RUNS],
            ['post', route('tenders.attach', $tender), self::SEES], ['delete', route('tenders.detach', [$tender, 1]), self::SEES],
            ['post', route('offers.start', $tender), self::PRICES], ['post', route('offers.save', $offer), self::PRICES], ['delete', route('offers.drop', $offer), self::PRICES],
            ['post', route('estimates.blank', $tender), self::PRICES], ['put', route('estimates.edit', $typed->id), self::PRICES], ['delete', route('estimates.drop', $this->project->estimates()->sole()->id), self::PRICES], ['post', route('estimates.line', $typed->id), self::PRICES],
            ['put', route('estimates.line.edit', [$typed->id, $line]), self::PRICES], ['delete', route('estimates.line.edit', [$typed->id, $line + 1000]), self::PRICES], ['post', route('estimates.prices', $typed->id), self::PRICES],
            ['post', route('offers.approve', $offer), ['director']], ['post', route('offers.back', $offer), ['director']],
        ];
        foreach (self::ROLES as $role) {
            $this->switchTo($role);
            foreach ($actions as [$method, $url, $allowed]) {
                $this->assertSame(! in_array($role, $allowed, true), $this->{$method}($url)->getStatusCode() === 403, "{$method} {$url} for {$role}");
            }
        }
        // Without the right to costs the estimator prepares no prices; with it a manager does.
        foreach (['estimator' => false, 'manager' => true] as $role => $sees) {
            $this->people[$role]->forceFill(['can_view_costs' => $sees])->save();
            $this->switchTo($role);
            foreach ($actions as [$method, $url, $allowed]) {
                if ($allowed === self::PRICES) {
                    $this->assertSame(! $sees, $this->{$method}($url)->getStatusCode() === 403, "{$method} {$url} for {$role} with another right");
                }
            }
        }
        $this->assertSame([1, 1, 'approved', 1], [Offer::where('project_id', $tender)->count(), Contract::count(), $this->offer->refresh()->status, $typed->lines()->count()]);
    }

    public function test_other_teams_tenders_and_contracts_do_not_exist(): void
    {
        $stranger = $this->person('stranger', array_filter(Role::cases(), fn (Role $role) => ! in_array($role, [Role::Director, Role::Customer], true)));
        $stranger->forceFill(['can_view_costs' => true])->save();
        [$tender, $project, $offer, $typed] = [$this->tender->id, $this->project->id, $this->offer->id, $this->typed->id];
        $line = $this->typed->lines()->value('id');
        $this->switchTo($stranger->fresh());
        foreach ([
            ['get', route('tenders.show', $tender)], ['post', route('tenders.attach', $tender)], ['delete', route('tenders.detach', [$tender, 1])], ['get', route('tenders.edit', $tender)], ['put', route('tenders.edit', $tender)],
            ['get', route('tenders.outcome', $tender)], ['post', route('tenders.outcome', $tender)], ['post', route('tenders.reopen', $tender)], ['post', route('offers.start', $tender)],
            ['get', route('offers.show', $offer)], ['get', route('offers.excel', $offer)], ['get', route('offers.print', $offer)], ['post', route('offers.save', $offer)], ['delete', route('offers.drop', $offer)], ['post', route('offers.submit', $offer)], ['post', route('offers.takeback', $offer)],
            ['get', route('contracts.show', $project)], ['get', route('contracts.create', $project)], ['post', route('contracts.create', $project)], ['get', route('contracts.edit', $project)], ['put', route('contracts.edit', $project)], ['post', route('contracts.attach', $project)],
            ['get', route('estimates.blank', $tender)], ['post', route('estimates.blank', $tender)], ['get', route('estimates.edit', $typed)], ['put', route('estimates.edit', $typed)], ['delete', route('estimates.drop', $typed)], ['get', route('estimates.line', $typed)], ['post', route('estimates.line', $typed)],
            ['get', route('estimates.line.edit', [$typed, $line])], ['put', route('estimates.line.edit', [$typed, $line])], ['delete', route('estimates.line.edit', [$typed, $line])], ['get', route('estimates.prices', $typed)], ['post', route('estimates.prices', $typed)],
            ['get', route('estimates.show', $typed)], ['get', route('estimates.version', [$this->project->estimates()->sole()->id, 1])],
        ] as [$method, $url]) {
            $this->assertSame(404, $this->{$method}($url)->getStatusCode(), "{$method} {$url}");
        }
        foreach ([route('tenders'), route('tenders', ['hal' => 'arxiv']), route('home'), route('search', ['q' => 'Anbar bina']), route('search', ['q' => 'Rauf'])] as $url) {
            $this->get($url)->assertOk()->assertDontSee('Anbar binası')->assertDontSee('Məktəb təmiri');
        }
        $this->assertSame([1, 1, 'open'], [$this->typed->lines()->count(), Contract::count(), $this->tender->tender->fresh()->outcome ?? 'open']);
    }

    /** @return array<string, string> pages about the tender and the contract, whoever opens them */
    private function pages(): array
    {
        [$tender, $project] = [$this->tender->id, $this->project->id];
        $contracted = $this->project->estimates()->sole()->id;

        return [
            'tenders' => route('tenders'), 'archive' => route('tenders', ['hal' => 'arxiv']), 'tender' => route('tenders.show', $tender), 'past tender' => route('tenders.show', $project), 'offer' => route('offers.show', $this->offer->id), 'print' => route('offers.print', $this->offer->id),
            'contract' => route('contracts.show', $project), 'contract form' => route('contracts.edit', $project), 'outcome' => route('tenders.outcome', $tender), 'project' => route('projects.show', $project), 'home' => route('home'),
            'estimate' => route('estimates.show', $contracted), 'earlier estimate' => route('estimates.version', [$contracted, 1]), 'estimate of the tender' => route('estimates.show', $this->tender->estimates()->first()->id),
            'search' => route('search', ['q' => 'Dam']), 'customers' => route('customers'), 'journal' => route('journal'), 'notices' => route('notices'), 'cabinet' => route('cabinet.show', $project), 'control' => route('control'),
        ];
    }

    public function test_cost_and_profit_do_not_reach_those_who_may_not_see_them(): void
    {
        $this->people['estimator']->forceFill(['can_view_costs' => false])->save();
        $opened = [];
        foreach (self::ROLES as $role) {
            $this->switchTo($role);
            foreach ($this->pages() as $name => $url) {
                $answer = $this->get($url);
                if ($answer->getStatusCode() !== 200) {
                    continue;
                }
                $opened[$role][] = $name;
                $html = str_replace("\u{00A0}", ' ', $answer->getContent());
                foreach ([...($role === 'director' ? [] : self::COST), ...(in_array($role, self::CONTRACTS, true) ? [] : self::SALE)] as $secret) {
                    $this->assertStringNotContainsString($secret, $html, "{$secret} on {$name} for {$role}");
                }
            }
        }
        // The check means something: the pages were there, and the director has seen it all.
        $this->assertSame([20, 19, 14], [count($opened['director']), count($opened['manager']), count($opened['estimator'])]);
        $this->switchTo('director');
        foreach (['offer' => ['23,82', '2 382', '549,00', '18,73%', '29,31', '2 931'], 'estimate' => ['17,35', '6,47', '549,00', '29,31'], 'contract' => ['2 931', '2 382']] as $name => $figures) {
            $html = str_replace("\u{00A0}", ' ', $this->get($this->pages()[$name])->getContent());
            foreach ($figures as $seen) {
                $this->assertStringContainsString($seen, $html, "{$seen} on {$name}");
            }
        }
    }

    public function test_the_customer_sees_neither_the_offer_nor_the_contract(): void
    {
        $page = $this->switchTo('customer')->get(route('cabinet.show', $this->project->id))->assertOk();
        foreach (['M-15', 'Versiya', 'Smeta', 'Tender', 'AZN', 'Estimator'] as $secret) {
            $page->assertDontSee($secret);
        }
        // A tender is not among the customer's projects, even if they are in its team.
        $this->get(route('cabinet'))->assertOk()->assertSee('Məktəb təmiri')->assertDontSee('Anbar binası');
        $this->get(route('cabinet.show', $this->tender->id))->assertNotFound();
    }

    public function test_what_people_type_is_shown_as_text(): void
    {
        $evil = '<script>alert(1)</script>';
        $tender = $this->tender(['name' => "Bax {$evil}", 'representative' => $evil, 'address' => $evil, 'note' => $evil, 'number' => $evil], ['name' => $evil, 'spec' => $evil, 'section' => $evil]);
        $offer = $this->draftOffer($tender);
        $this->post(route('offers.save', $offer->id), [...$this->priceForm($offer), 'action' => 'send']);
        $this->switchTo('director')->post(route('offers.back', $offer->id), ['reason' => $evil])->assertSessionHasNoErrors();
        $pages = [route('tenders'), route('tenders.show', $tender->id), route('offers.show', $offer->id), route('estimates.show', $tender->estimates()->sole()->id), route('estimates.prices', $tender->estimates()->sole()->id)];
        foreach ($pages as $url) {
            $this->get($url)->assertOk()->assertDontSee($evil, false)->assertSee($evil);
        }
        $this->offer($tender);
        $this->contract($tender, ['amount' => '2000', 'difference_reason' => $evil, 'customer_name' => $evil, 'payment_terms' => $evil, 'number' => $evil]);
        foreach ([route('offers.print', $offer->id), route('contracts.show', $tender->id), route('projects.show', $tender->id), route('estimates.version', [$tender->estimates()->sole()->id, 1]), route('tenders', ['hal' => 'arxiv'])] as $url) {
            $this->get($url)->assertOk()->assertDontSee($evil, false)->assertSee($evil);
        }
    }
}
