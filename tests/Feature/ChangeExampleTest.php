<?php

namespace Tests\Feature;

use App\Models\Change;
use App\Models\ScheduleTask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** Step 21, the example of the customer: 200 000 until 30.06.2027, and on the site somebody asks for 40 m² more. One change goes from hand to hand until it is in force, and at every step all pages say the same about the contract. */
class ChangeExampleTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    /** Every number of the example as it was signed, and as it is once the change is in force. */
    private const SIGNED = ['200 000,00', '30.06.2027', '144 000,00', '8 000 m²'];

    private const CHANGED = ['201 000,00', '03.07.2027', '144 720,00', '8 040 m²'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
    }

    /** @return list<string> which of the numbers of the example stand in these words */
    private function numbersOf(string $said): array
    {
        return array_values(array_filter([...self::SIGNED, ...self::CHANGED], fn (string $number) => str_contains($said, $number)));
    }

    /** @return list<string> which of them stand on this page */
    private function numbers(string $who, string $route, mixed $of): array
    {
        return $this->numbersOf($this->said($this->switchTo($who)->get(route($route, $of))->assertOk()));
    }

    /** @return array<string, list<string>> what the pages that speak of the present contract say, each to somebody who may see it */
    private function everywhere(): array
    {
        [$project, $estimate] = [$this->project->id, $this->project->estimates()->sole()->id];

        return [
            'project' => $this->numbers('director', 'projects.show', $project),
            'project, for finance' => $this->numbers('finance', 'projects.show', $project),
            'project, for the foreman' => $this->numbers('foreman', 'projects.show', $project),
            'contract' => $this->numbers('director', 'contracts.show', $project),
            'contract, for the manager' => $this->numbers('manager', 'contracts.show', $project),
            'estimate' => $this->numbers('estimator', 'estimates.show', $estimate),
            'estimate, for the foreman' => $this->numbers('foreman', 'estimates.show', $estimate),
            'schedule' => $this->numbers('manager', 'schedule', $project),
            'panel' => $this->numbers('director', 'panel', []),
            'cabinet' => $this->numbers('customer', 'cabinet.show', $project),
        ];
    }

    /** Follows the link in which these words stand, as a person does who has just opened the page. */
    private function follow(TestResponse $page, string $words): TestResponse
    {
        preg_match_all('~<a\b[^>]*href="([^"]+)"[^>]*>(.*?)</a>~s', $page->assertOk()->getContent(), $links, PREG_SET_ORDER);
        $link = collect($links)->first(fn (array $link) => str_contains($this->said($link[2]), $words));
        $this->assertNotNull($link, "There is no link “{$words}” on the page.");

        return $this->get(html_entity_decode($link[1]))->assertOk();
    }

    /** Presses the only orange button of the page, whose form has these fields besides what it brings itself. */
    private function press(TestResponse $page, string $words, array $typed = []): TestResponse
    {
        $forms = collect(explode('<form', $page->assertOk()->getContent()))->skip(1)->map(fn (string $form) => explode('</form>', $form, 2)[0]);
        $form = $forms->filter(fn (string $form) => preg_match('~<button class="btn(?: wide)?"[^>]*>'.preg_quote($words, '~').'</button>~', $form))->sole();
        preg_match('~action="([^"]+)"~', $form, $action);
        preg_match_all('~<input type="hidden" name="(\w+)" value="([^"]*)"~', $form, $hidden);

        return $this->post(html_entity_decode($action[1] ?? url()->current()), [...array_combine($hidden[1], $hidden[2]), ...$typed]);
    }

    private function home(string $who): TestResponse
    {
        return $this->switchTo($who)->get(route('projects.show', $this->project->id));
    }

    public function test_from_the_words_on_the_site_to_the_new_contract(): void
    {
        $tiles = $this->line('1', '8000', more: ['name' => 'Kafel döşəmə', 'sale_price' => '25', 'purchase_price' => '12', 'labor_price' => '6']);
        $this->signed();
        $this->mayAgree('customer');
        $work = $this->inForce($tiles, '8000', '2027-01-11', '2027-06-30');
        $signed = $this->everywhere();
        [$sum, $day, $cost, $volume] = self::SIGNED;
        $this->assertSame([
            'project' => [$sum, $day, $cost], 'project, for finance' => [$sum, $day], 'project, for the foreman' => [$day], 'contract' => [$sum, $day, $cost], 'contract, for the manager' => [$sum, $day],
            'estimate' => [$sum, $cost, $volume], 'estimate, for the foreman' => [$volume], 'schedule' => [$day, $volume], 'panel' => [$sum], 'cabinet' => [$day],
        ], $signed);

        // The foreman is asked for more on the site and writes it down. There is no word about money or days in this form.
        $form = $this->follow($this->follow($this->home('foreman'), 'Müqavilə dəyişiklikləri'), 'Yeni dəyişiklik');
        $this->press($form, 'Göndər', ['what' => 'Sifarişçi ikinci mərtəbədə daha 40 m² kafel istəyir', 'asked_by' => 'site'])->assertSessionHasNoErrors()->assertRedirect(route('changes.show', $change = Change::sole()));
        $this->assertSame($signed, $this->everywhere());

        // Whoever counts finds it by the way of the project.
        $request = fn (string $who) => $this->follow($this->follow($this->home($who), 'Müqavilə dəyişiklikləri'), '№ 1. Sifarişçi ikinci mərtəbədə');
        $request('estimator');
        $this->changeRow($change, $tiles, '40');
        $this->changeDays($change, 3, [$work->id => ['8040', '2027-01-11', '2027-07-03']]);
        $this->press($request('estimator'), 'Hesab hazırdır')->assertSessionHasNoErrors();
        $this->press($request('manager'), 'Rəhbərə göndər', ['note' => 'Kafel anbarda var'])->assertSessionHasNoErrors();

        // Beside the contract as it is the director sees what will become of it.
        $beside = $this->said($request('director'));
        foreach (['Məbləğ ƏDV-siz 200 000,00 AZN 201 000,00 AZN +1 000,00 AZN', 'Son gün 30.06.2027 03.07.2027 +3 iş günü', 'Plan maya dəyəri 144 000,00 AZN 144 720,00 AZN +720,00 AZN'] as $text) {
            $this->assertStringContainsString($text, $beside);
        }
        $this->assertSame([$signed, 'Gözləyir: +1 000,00 AZN, +3 iş günü, qərar gözləyən sorğu: 1'], [$this->everywhere(), $this->waits('director')]);

        // The customer agrees to these numbers, and still nothing is changed.
        $this->changeAnswered($this->changeSent($change->refresh()));
        $this->assertSame($signed, $this->everywhere());
        $this->press($request('director'), 'Təsdiqlə')->assertSessionHasNoErrors()->assertSessionHas('success', 'Dəyişiklik təsdiqləndi. Müqavilə indi '.azn('201000').' AZN, son gün 03.07.2027.');

        // Now all of them say the new numbers. The first ones stand only in the contract, which has both.
        $now = array_map(fn (array $numbers) => str_replace(self::SIGNED, self::CHANGED, $numbers), $signed);
        foreach (['contract', 'contract, for the manager'] as $page) {
            $now[$page] = [...$signed[$page], ...$now[$page]];
        }
        $this->assertSame($now, $this->everywhere());
        $contract = $this->said($this->follow($this->home('director'), 'Müqavilə № M-15'));
        foreach (['İndiki məbləğ, ƏDV-siz 201 000,00 AZN İlkin məbləğ 200 000,00 AZN', '– 03.07.2027 İlkin son gün 30.06.2027', 'Plan maya dəyəri (müqavilə günü) 144 000,00 AZN Plan maya dəyəri, indi 144 720,00 AZN'] as $text) {
            $this->assertStringContainsString($text, $contract);
        }
        $this->assertSame(['2027-07-03', '8040.0000', null], [ScheduleTask::sole()->ends_on->format('Y-m-d'), ScheduleTask::sole()->quantity, $this->waits('director')]);

        // The estimate of the contract opens with its own numbers, and the present one leads to the change.
        $estimate = $this->follow($this->home('estimator'), 'Smeta S-1');
        $this->assertSame([$sum, $cost, $volume], $this->numbersOf($this->said($this->follow($estimate, 'Versiya 1'))));
        $this->assertStringContainsString('Təsdiqlənib', $this->said($this->follow($estimate, 'Dəyişiklik № 1')));

        // The request itself goes on saying what it has changed, to everybody as much as they may see.
        $said = fn (string $who) => $this->said(explode('</section>', explode('<section id="mebleg"', $request($who)->getContent(), 2)[1], 2)[0]);
        $this->assertStringContainsString('Məbləğ ƏDV-siz +1 000,00 AZN Son gün +3 iş günü Plan maya dəyəri +720,00 AZN', $said('director'));
        $this->assertStringEndsWith('Məbləğ ƏDV-siz +1 000,00 AZN Son gün +3 iş günü Müddət niyə dəyişir: Əlavə iş vaxt aparır', $said('manager'));
        $this->assertStringNotContainsString('AZN', $said('foreman'));
    }

    /** What the page of the project says about the requests that somebody has to decide. */
    private function waits(string $who): ?string
    {
        return preg_match('~Gözləyir: [^<]+~u', $this->home($who)->getContent(), $found) ? $this->said($found[0]) : null;
    }
}
