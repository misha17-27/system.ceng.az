<?php

namespace Tests;

use App\Models\MaterialRequest;
use App\Models\MaterialRequestLine;
use App\Support\Drawing\Gap;
use Illuminate\Testing\TestResponse;

/** Material is ordered from the page of a difference between the drawings and the estimate, and bought. */
trait OrdersFromDrawings
{
    /** Where the button on the page of the question leads to, if there is one. */
    private function button(Gap $gap, string $who = 'manager'): ?string
    {
        $page = $this->switchTo($who)->get(route('gaps.show', [$this->project->id, $gap->ref]))->assertOk()->getContent();

        return preg_match('/href="([^"]*ferq=[^"]*)"[^>]*>[^<]*sifariş et</', $page, $found) ? html_entity_decode($found[1]) : null;
    }

    /** Opens the form from the question and sends it as it stands. */
    private function orderFrom(Gap $gap, string $who = 'manager', array $more = []): TestResponse
    {
        $url = $this->button($gap, $who) ?? route('requests.create', [$this->project->id, 'ferq' => $gap->ref, ...$gap->isOutside() ? ['elave' => 1] : ['movqe' => $gap->line->ref()]]);
        $page = $this->get($url.(str_contains($url, 'elave=1') ? '&esas=yox' : ''))->assertOk()->getContent();
        preg_match_all('/<input[^>]*\bname="([a-z_]+)"[^>]*?\bvalue="([^"]*)"/', $page, $boxes);
        $form = array_map(html_entity_decode(...), array_combine($boxes[1], $boxes[2]));

        return $this->post(route('requests.create', $this->project->id), [...array_diff_key($form, ['q' => 0, '_token' => 0]), 'site_id' => $gap->site()->id, 'needed_on' => '2026-12-30', ...$more]);
    }

    /** Sends the only draft of this person. */
    private function send(string $who = 'manager', array $more = []): TestResponse
    {
        $draft = MaterialRequest::where('status', 'draft')->where('user_id', $this->people[$who]->id)->sole();

        return $this->switchTo($who)->post(route('requests.send', $draft->id), $more);
    }

    /** Everything that waits is sent and goes to a supplier. */
    private function buyAll(string $who = 'manager'): void
    {
        $this->send($who)->assertSessionHasNoErrors();
        foreach (MaterialRequestLine::whereNull('stock_quantity')->where('status', '!=', 'cancelled')->get() as $line) {
            $this->decide($line, '0')->assertSessionHasNoErrors();
            $this->buy([[$line->refresh(), box($line->quantity), '10']]);
        }
    }

    /** @return list<string> what was asked for */
    private function asked(): array
    {
        return MaterialRequestLine::orderBy('id')->pluck('quantity')->map(fn (string $quantity) => str_replace("\u{00A0}", ' ', qty($quantity)))->all();
    }
}
