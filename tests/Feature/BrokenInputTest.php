<?php

namespace Tests\Feature;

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

    public function test_a_page_number_out_of_all_bounds_is_an_empty_page(): void
    {
        $this->switchTo('director');
        foreach (['invoices', 'payments', 'expenses', 'purchases', 'journal'] as $list) {
            foreach ([PHP_INT_MAX, '99999999999999999999', '-1', 'x', '1e9'] as $page) {
                $this->get(route($list, ['sehife' => $page]))->assertOk();
            }
        }
    }
}
