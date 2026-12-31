<?php

namespace Tests\Feature;

use App\Models\Accrual;
use App\Models\Attendance;
use App\Models\DayOff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsProject;
use Tests\TestCase;

/** What no form of this site sends is turned away before anything else reads it. */
class BrokenInputTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
    }

    public function test_a_list_in_place_of_a_text_is_refused(): void
    {
        $this->post(route('login'), ['username' => ['x'], 'password' => 'x'])->assertStatus(400)->assertSee('Məlumat oxunmadı');
        $this->switchTo('finance')->get(route('invoices', ['q' => ['x']]))->assertStatus(400);
        $draft = $this->invoice([[$this->line('1', '100'), '1', '1']], post: false);
        $line = $draft->lines()->sole()->id;
        foreach ([['action' => ['x']], ['action' => 'post', 'lines' => [$line => ['price' => ['1']]]], ['action' => 'post', 'lines' => [$line => ['price' => '1', 'quantity' => '1']], 'confirm_same' => ['1']]] as $form) {
            $this->post(route('invoices.save', $draft->id), $form)->assertStatus(400);
        }
        $this->post(route('expenses.create'), $this->expenseForm('10', ['payee' => ['x']]))->assertStatus(400);
        $this->assertSame('draft', $draft->refresh()->status);
    }

    public function test_a_text_in_place_of_a_list_is_refused(): void
    {
        $this->switchTo('admin');
        $person = ['full_name' => 'Elvin', 'username' => 'elvin.m', 'roles' => ['foreman']];
        foreach ([['roles' => 'foreman'], ['roles' => ''], ['projects' => 'x'], ['lines' => ['x']], ['lines' => ['1' => '']]] as $broken) {
            $this->post(route('users.store'), [...$person, ...$broken])->assertStatus(400);
        }
        $this->assertDatabaseMissing('users', ['username' => 'elvin.m']);
        $this->post(route('users.store'), $person)->assertOk();
        $this->assertDatabaseHas('users', ['username' => 'elvin.m']);
    }

    /** Who came, the salaries and the days off: forms with a list of people in them. */
    public function test_the_forms_about_masters_take_no_broken_lists(): void
    {
        $man = (string) $this->deal('Elşən', 'day', '35')->performer_id;
        [$day, $month, $off] = [route('attendance', [$this->project->id, 'gun' => today()->format('Y-m-d')]), route('salaries', [$this->project->id, 'ay' => today()->format('Y-m')]), route('days-off')];
        $broken = [
            $day => [['rows' => '1'], ['rows' => [$man => ['1']]], ['people' => '6'], ['name' => ['Rauf']], ['action' => ['left']], ['action' => 'left', 'left_id' => [$man]]],
            $month => [['ticked' => '1'], ['ticked' => [['1']]], ['unmarked' => ['1']], ['version' => ['x']]],
            $off => [['kind' => ['holiday']], ['kind' => 'leave', 'whose' => ["p{$man}"]], ['kind' => 'holiday', 'starts_on' => ['2027-01-01']]],
        ];
        $this->switchTo('manager');
        foreach ($broken as $url => $forms) {
            foreach ($forms as $form) {
                $this->post($url, ['form_key' => $this->key(), ...$form])->assertStatus(400);
            }
        }
        foreach ([route('attendance', [$this->project->id, 'gun' => ['x']]), route('salaries', [$this->project->id, 'ay' => ['x']]), route('days-off', ['sehife' => ['2']])] as $url) {
            $this->get($url)->assertStatus(400);
        }
        $this->assertSame([0, 0, 0], [Attendance::count(), Accrual::count(), DayOff::count()]);
    }

    public function test_text_that_the_database_cannot_keep_is_refused(): void
    {
        $bank = $this->account();
        $this->switchTo('finance');
        foreach (["a\0b", "a\xFFb", "\xC3"] as $broken) {
            $this->get(route('invoices').'?q='.rawurlencode($broken))->assertStatus(400);
            $this->get(route('cash.report').'?bas='.rawurlencode($broken))->assertStatus(400);
            $this->post(route('expenses.create'), $this->expenseForm('10', ['payee' => $broken]))->assertStatus(400);
            $this->post(route('payments.create'), $this->paymentForm($bank, '10', ['rows' => [$broken => '1']]))->assertStatus(400);
        }
        $this->get(route('invoices', ['q' => 'İnşaat ₼ 😀']))->assertOk();
    }

    /** The box counts a line break as one letter, and the browser sends two. */
    public function test_a_text_that_fits_into_its_box_is_not_too_long(): void
    {
        $this->represent('customer');
        $approval = $this->sendToCustomer($this->askCustomer($this->line('14', '100')));
        $url = route('cabinet.approval', [$this->project->id, $approval->id]);
        $this->switchTo('customer')->get($url)->assertSee('maxlength="1000"', false);
        $typed = rtrim(str_repeat(str_repeat('ə', 99)."\n", 10));
        $this->assertSame(999, mb_strlen($typed));
        $this->from($url)->post($url, ['answer' => 'refused', 'comment' => str_replace("\n", "\r\n", $typed)])->assertSessionHasNoErrors();
        $this->assertSame(['refused', $typed], [$approval->refresh()->status, $approval->comment]);
    }

    public function test_a_page_number_out_of_all_bounds_shows_the_beginning_of_the_list(): void
    {
        $this->switchTo('director');
        foreach (['invoices', 'payments', 'expenses', 'purchases', 'days-off', 'journal'] as $list) {
            foreach (['-1', 'x', ''] as $page) {
                $this->get(route($list, ['sehife' => $page]))->assertOk();
            }
            // Behind the end of the list, see LongListsTest.
            foreach ([PHP_INT_MAX, '99999999999999999999', '1e9'] as $page) {
                $this->get(route($list, ['sehife' => $page]))->assertRedirect(route($list));
            }
        }
    }
}
