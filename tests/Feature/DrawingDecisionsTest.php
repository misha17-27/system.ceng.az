<?php

namespace Tests\Feature;

use App\Models\Difference;
use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\EstimateLine;
use App\Models\LogEntry;
use App\Models\Notice;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\ChecksDrawings;
use Tests\TestCase;

/** Both sides go on changing: volumes are corrected, estimates renewed. A question and what was decided about it must stay with the thing that they are about. */
class DrawingDecisionsTest extends TestCase
{
    use ChecksDrawings, RefreshDatabase;

    /** The estimator does what the difference asks for: puts the missing material into the estimate. */
    public function test_what_the_estimate_gets_later_is_not_missing_any_more(): void
    {
        $film = $this->volume($this->drawing(), 'Hidroizolyasiya', '150');
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'hidroizolyasiya', '150')]);
        $this->assertSame(['none', 1], [$this->gap($film)->kind, $this->gap($film)->history->count()]);
        $this->assertSame(1, LogEntry::where('text', 'Cizgilərdəki 1 həcm smetada eyni adlı mövqe ilə tutuşduruldu')->count());
        // The address of the question leads to where it is now, with everything that was decided.
        $page = $this->said($this->switchTo('manager')->followingRedirects()->get(route('gaps.show', [$this->project->id, "c{$film->id}"]))->assertOk());
        $this->assertStringContainsString('B01-002 hidroizolyasiya', $page);
        $this->assertStringContainsString('Əlavə iş', $page);
        $this->assertStringNotContainsString('Smetada yoxdur,', $page);
        // Less of it than the drawing has: that is asked again.
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'Hidroizolyasiya', '100')]);
        $this->assertSame(['quantity', 'changed'], [$this->gap($film)->kind, $this->gap($film)->state()]);
    }

    /** In a tender the drawings are there first, and the estimate is made from them. */
    public function test_the_drawings_may_come_before_the_estimate(): void
    {
        $tender = $this->tender();
        $this->switchTo('estimator')->delete(route('estimates.drop', $tender->estimates()->sole()->id))->assertSessionHasNoErrors();
        $drawing = $this->drawing('AR-1', $tender);
        foreach (['Fasad suvağı' => '480', 'Dam örtüyü' => '520', 'Lent' => '7'] as $name => $quantity) {
            $this->volume($drawing, $name, $quantity);
        }
        $this->loadEstimate($tender, [$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'Dam örtüyü', '500'), $this->row('3', 'Şüşə blok', '40')], 'T-7');
        $this->assertSame(['Dam örtüyü: quantity undecided', 'Lent: missing undecided', 'Fasad suvağı: none none'], $this->questions($tender));
        $this->assertSame(['Şüşə blok'], $this->check($tender)->silent()->pluck('name')->all());
    }

    /** In a tender a wrong estimate is deleted and the right one loaded, and a line that was typed in by hand can be deleted as well. */
    public function test_a_decision_outlives_the_estimate(): void
    {
        $tender = $this->tender([], ['name' => 'Fasad suvağı', 'quantity' => '480']);
        $old = $tender->estimates()->sole();
        $drawing = $this->drawing('AR-1', $tender);
        $volume = $this->volume($drawing, $old->lines()->sole(), '520');
        $this->decideGap($this->gap($volume, $tender), 'customer', ['comment' => 'Məktub 12.12'], project: $tender)->assertSessionHasNoErrors();
        $this->assertStringContainsString('Cizgilərdən yazılan həcmlər və qərarlar qalır, yeni smeta ilə yenidən müqayisə olunacaq.', $this->page('estimates.show', $old->id));
        $this->delete(route('estimates.drop', $old->id))->assertSessionHasNoErrors();
        // Without the estimate it is another question, and what was said stands under it.
        $this->assertSame(['missing', 'changed', 'Məktub 12.12'], [($gap = $this->gap($volume, $tender))->kind, $gap->state(), $gap->last()->comment]);
        $new = $this->loadEstimate($tender, [$this->row('1', 'Fasad suvağı', '480')], 'T-7');
        $this->assertSame(['Fasad suvağı: quantity customer'], $this->questions($tender));

        // The same with one line.
        $new->forceFill(['file' => ''])->save();
        $this->switchTo('estimator')->delete(route('estimates.line.edit', [$new->id, $new->lines()->sole()->id]))->assertSessionHasNoErrors();
        $this->assertSame(['Fasad suvağı: missing changed'], $this->questions($tender));
        $this->assertSame([1, 1, null], [Difference::count(), $this->gap($volume, $tender)->history->count(), $volume->fresh()->estimate_line_id]);
        // It is typed in again, first with a mistake in its name.
        $form = ['site_id' => $volume->site_id, 'section' => 'Fasad', 'name' => 'Fasad suvağ', 'kind' => 'both', 'unit' => 'm²', 'quantity' => '480', 'form_key' => $this->key()];
        $this->post(route('estimates.line', $new->id), $form)->assertSessionHasNoErrors();
        $this->assertSame(['Fasad suvağı: missing changed'], $this->questions($tender));
        $url = route('estimates.line.edit', [$new->id, $new->lines()->sole()->id]);
        $this->put($url, [...$form, 'name' => 'Fasad suvağı', 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $this->assertSame(['Fasad suvağı: quantity customer'], $this->questions($tender));
    }

    /** One of two pipes with one name is deleted: nobody has said that the drawing means the other one. */
    public function test_another_line_with_the_same_name_does_not_take_the_place_of_a_deleted_one(): void
    {
        $thin = $this->line('2', '100', more: ['name' => 'PVC boru', 'spec' => 'Ø20', 'unit' => 'm']);
        $this->line('3', '200', more: ['name' => 'PVC boru', 'spec' => 'Ø32', 'unit' => 'm']);
        $pipe = $this->volume($this->drawing(), $thin, '100');
        $this->assertSame('none', $this->gap($pipe)->kind);
        $rest = [$this->row('1', 'Fasad suvağı', '480'), $this->row('3', 'PVC boru', '200', ['spec' => 'Ø32', 'unit' => 'm'])];
        $this->renewEstimate($rest);
        $this->assertSame('missing', $this->gap($pipe)->kind);
        $this->assertStringContainsString('Smetada eyni adlı mövqe var: B01-003 PVC boru', $this->gapPage($pipe, 'manager'));
        // It comes back under another number, and is recognised by its mark.
        $this->renewEstimate([...$rest, $this->row('7', 'PVC boru', '100', ['spec' => 'Ø20', 'unit' => 'm'])]);
        $this->assertSame(['none', 'B01-007'], [$this->gap($pipe)->kind, $this->gap($pipe)->code()]);

        // Here the line is deleted for good.
        $tender = $this->tender([], ['name' => 'PVC boru', 'spec' => 'Ø20', 'unit' => 'm']);
        $estimate = $tender->estimates()->sole();
        $estimate->forceFill(['file' => ''])->save();
        $this->line('2', '100', more: ['name' => 'PVC boru', 'spec' => 'Ø32', 'unit' => 'm'], project: $tender);
        $pipe = $this->volume($this->drawing('AR-1', $tender), $first = $estimate->lines()->orderBy('id')->first(), '100');
        $this->switchTo('estimator')->delete(route('estimates.line.edit', [$estimate->id, $first->id]))->assertSessionHasNoErrors();
        $this->assertSame('missing', $this->gap($pipe, $tender)->kind);
    }

    /** Nobody has said that the drawing means Ø32, so what is known of a pipe that the estimate has lost is not forgotten. */
    public function test_a_lost_pipe_keeps_its_mark(): void
    {
        $pipe = fn (string $seq, string $spec, string $quantity) => $this->row($seq, 'PVC boru', $quantity, ['spec' => $spec, 'unit' => 'm']);
        $this->line('2', '100', more: ['name' => 'PVC boru', 'spec' => 'Ø20', 'unit' => 'm']);
        $this->line('3', '200', more: ['name' => 'PVC boru', 'spec' => 'Ø32', 'unit' => 'm']);
        $drawing = $this->drawing();
        foreach (EstimateLine::where('name', 'PVC boru')->orderBy('id')->get() as $line) {
            $this->volume($drawing, $line, $line->quantity);
        }
        // Both are gone, and that is not one question about 300 m of some pipe.
        $plaster = $this->row('1', 'Fasad suvağı', '480');
        $this->renewEstimate([$plaster]);
        $this->assertSame(['PVC boru Ø20: missing undecided', 'PVC boru Ø32: missing undecided'], $this->questions());
        $this->renewEstimate([$plaster, $pipe('8', 'Ø32', '200')]);
        $this->assertSame(['PVC boru Ø20: missing undecided', 'PVC boru: none none'], $this->questions());

        // In a tender the estimate is deleted altogether, and the next one has only the other pipe.
        $tender = $this->tender([], ['name' => 'PVC boru', 'spec' => 'Ø20', 'unit' => 'm']);
        $old = $tender->estimates()->sole();
        $volume = $this->volume($this->drawing('AR-1', $tender), $old->lines()->sole(), '100');
        $this->switchTo('estimator')->delete(route('estimates.drop', $old->id))->assertSessionHasNoErrors();
        $wrong = $this->loadEstimate($tender, [$pipe('2', 'Ø32', '200')], 'T-7');
        $this->assertSame(['PVC boru Ø20: missing undecided'], $this->questions($tender));
        $this->assertStringContainsString('Smetada eyni adlı mövqe var: B01-002 PVC boru', $this->gapPage($volume, project: $tender));
        // With its mark it is found again, wherever the mark stands.
        $this->switchTo('estimator')->delete(route('estimates.drop', $wrong->id))->assertSessionHasNoErrors();
        $next = $this->loadEstimate($tender, [$pipe('2', 'Ø32', '200'), $pipe('3', 'Ø20', '100')], 'T-8');
        $this->assertSame(['none', 'B01-003'], [$this->gap($volume, $tender)->kind, $this->gap($volume, $tender)->code()]);
        $this->switchTo('estimator')->delete(route('estimates.drop', $next->id))->assertSessionHasNoErrors();
        $this->loadEstimate($tender, [$pipe('2', 'Ø32', '200'), $this->row('3', 'PVC boru ø20', '100', ['unit' => 'm'])], 'T-9');
        $this->assertSame(['none', 'B01-003'], [$this->gap($volume, $tender)->kind, $this->gap($volume, $tender)->code()]);
    }

    /** What the system has found by its name is only a guess: the estimate goes on being typed, and the guess has to go along with it. */
    public function test_a_name_is_looked_up_again_until_somebody_has_said_what_it_is(): void
    {
        $tender = $this->tender();
        $this->switchTo('estimator')->delete(route('estimates.drop', $tender->estimates()->sole()->id))->assertSessionHasNoErrors();
        $drawing = $this->drawing('AR-1', $tender);
        $pipe = $this->volume($drawing, 'PVC boru', '200', ['unit' => 'm']);
        $door = $this->volume($drawing, 'Qapı', '4', ['unit' => 'ədəd']);
        $this->switchTo('estimator')->post(route('estimates.blank', $tender->id), ['number' => 'T-9', 'vat' => 'ƏDV-siz', 'dated_on' => '2026-12-22', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $estimate = $tender->estimates()->sole();
        $form = fn (string $name, string $quantity, string $unit, array $more = []) => ['site_id' => $pipe->site_id, 'section' => 'Su', 'name' => $name, 'kind' => 'both', 'unit' => $unit, 'quantity' => $quantity, 'form_key' => $this->key(), ...$more];
        $type = function (array $form) use ($estimate): EstimateLine {
            $this->switchTo('estimator')->post(route('estimates.line', $estimate->id), $form)->assertSessionHasNoErrors();

            return EstimateLine::latest('id')->first();
        };
        $change = function (EstimateLine $line, array $form) use ($estimate): void {
            $url = route('estimates.line.edit', [$estimate->id, $line->id]);
            $this->switchTo('estimator')->put($url, [...$form, 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        };
        $thin = $type($form('PVC boru', '100', 'm', ['spec' => 'Ø20']));
        $this->assertSame($thin->id, $pipe->fresh()->estimate_line_id);
        // A second pipe with this name: now the engineer has to say which of them it is.
        $thick = $type($form('PVC boru', '200', 'm', ['spec' => 'Ø32']));
        $this->assertSame(['missing', null], [$this->gap($pipe, $tender)->kind, $pipe->fresh()->estimate_line_id]);
        $this->assertSame(1, LogEntry::where('text', 'Cizgilərdəki 1 həcmin smetadakı mövqeyi artıq dəqiq deyil: yenidən göstərilməlidir')->count());
        $gap = $this->gap($pipe, $tender);
        $this->switchTo('manager')->post(route('gaps.link', [$tender->id, $gap->ref]), ['movqe' => $thick->ref(), 'way' => 'same', 'ticked' => [$pipe->id], 'version' => $gap->mark()])->assertSessionHasNoErrors();
        // What somebody has said stays, whatever else is typed.
        $type($form('PVC boru', '50', 'm', ['spec' => 'Ø40']));
        $this->assertSame([$thick->id, 'none'], [$pipe->fresh()->estimate_line_id, $this->gap($pipe, $tender)->kind]);

        // The door was typed into the wrong building. Then a corrected name: it is still that line.
        $there = $tender->sites()->firstOrCreate(['code' => 'B02'], ['name' => 'Bina 2'])->id;
        $line = $type($form('Qapı', '4', 'ədəd'));
        $this->assertSame('none', $this->gap($door, $tender)->kind);
        $change($line, $form('Qapı', '4', 'ədəd', ['site_id' => $there]));
        $this->assertSame('missing', $this->gap($door, $tender)->kind);
        $change($line, $form('Qapı', '4', 'ədəd'));
        $this->assertSame('none', $this->gap($door, $tender)->kind);
        $change($line, $form('Qapı, dəmir', '4', 'ədəd'));
        $this->assertSame([$line->id, 'none'], [$door->fresh()->estimate_line_id, $this->gap($door, $tender)->kind]);
        // Until there is one that is really called so.
        $other = $type($form('Qapı', '3', 'ədəd'));
        $this->assertSame([$other->id, 'quantity'], [$door->fresh()->estimate_line_id, $this->gap($door, $tender)->kind]);
    }

    /** The same name and mark twice, once by area and once by rolls: then it is the unit that tells which one it is. */
    public function test_the_unit_tells_two_lines_with_one_name_apart(): void
    {
        $area = $this->line('2', '150', more: ['name' => 'Hidroizolyasiya']);
        $rolls = $this->line('3', '7', more: ['name' => 'Hidroizolyasiya', 'unit' => 'rulon']);
        $drawing = $this->drawing();
        $lines = array_map(fn (string $unit) => $this->volume($drawing, 'Hidroizolyasiya', '7', ['unit' => $unit])->estimate_line_id, ['m²', 'rulon', 'kq']);
        $this->assertSame([$area->id, $rolls->id, null], $lines);
        // With different marks the unit says nothing: the drawing may count pieces where the estimate counts metres.
        $this->line('4', '100', more: ['name' => 'PVC boru', 'spec' => 'Ø20', 'unit' => 'm']);
        $this->line('5', '20', more: ['name' => 'PVC boru', 'spec' => 'Ø32', 'unit' => 'ədəd']);
        $this->assertNull($this->volume($drawing, 'PVC boru', '20', ['unit' => 'ədəd'])->estimate_line_id);
    }

    /** The estimate loses a line by mistake and has it back in its next version. */
    public function test_a_line_that_comes_back_takes_its_decision_back(): void
    {
        $paint = $this->row('2', 'Fasad boyası', '100');
        $this->line('2', '100', more: ['name' => 'Fasad boyası']);
        $this->volume($this->drawing(), $this->plaster, '520');
        $this->decideGap($this->gap($this->plaster), 'customer')->assertSessionHasNoErrors();
        $this->renewEstimate([$paint]);
        $this->assertSame(['Fasad suvağı: missing changed'], $this->questions());
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $paint]);
        $this->assertSame(['Fasad suvağı: quantity customer'], $this->questions());
    }

    /** One material on two sheets, decided about once. Then one of the two volumes goes away, or turns out to be something else. */
    public function test_a_decision_stays_with_the_material_that_it_was_about(): void
    {
        $two = function (string $name): array {
            $drawing = $this->drawing("{$name} planı");
            $lines = [$this->volume($drawing, $name, '100', ['place' => '1']), $this->volume($drawing, $name, '50', ['place' => '2'])];
            $this->decideGap($this->gap($lines[0]), 'customer', ['comment' => 'Məktub 12.12'])->assertSessionHasNoErrors();

            return $lines;
        };
        foreach ([0, 1] as $gone) {
            $lines = $two("Lent {$gone}");
            $this->eraseVolume($lines[$gone]);
            $this->assertSame(['changed', 'Məktub 12.12'], [($gap = $this->gap($lines[1 - $gone]))->state(), $gap->last()->comment], "line {$gone} deleted");
        }
        foreach ([0, 1] as $other) {
            $lines = $two("Film {$other}");
            $this->correctVolume($lines[$other], ['name' => "Buxar izolyasiyası {$other}"])->assertSessionHasNoErrors();
            $this->assertSame([0, 1], [$this->gap($lines[$other])->history->count(), $this->gap($lines[1 - $other])->history->count()], "line {$other} renamed");
        }
        // Both are called otherwise: it was a typing error, and the decision goes along.
        $lines = $two('Hidroizalyasiya');
        foreach ($lines as $line) {
            $this->correctVolume($line, ['name' => 'Hidroizolyasiya'])->assertSessionHasNoErrors();
        }
        $this->assertSame(['changed', 1], [$this->gap($lines[0])->state(), $this->gap($lines[0])->history->count()]);
        // The only volume is deleted and written down anew.
        $line = $this->volume($drawing = $this->drawing('Zirzəmi'), 'Mismar', '5', ['unit' => 'kq']);
        $this->decideGap($this->gap($line), 'customer')->assertSessionHasNoErrors();
        $this->eraseVolume($line);
        $this->assertNull($this->gap($line));
        $this->assertSame('customer', $this->gap($this->volume($drawing, 'mismar', '5', ['unit' => 'KQ']))->state());
    }

    /** Its only volume is deleted, and this time it is written down as a line of the estimate. If two lines are called so, nobody can tell which of them it is, even though there is nothing to ask about the other one. */
    public function test_a_decision_goes_to_a_line_of_the_estimate_only_if_no_other_is_called_so(): void
    {
        $drawing = $this->drawing();
        foreach (['Boru' => ['changed', ['100' => '120']], 'Kabel' => ['undecided', ['50' => '60', '80' => '80']]] as $name => [$state, $volumes]) {
            $was = $this->volume($drawing, $name, '5', ['unit' => 'm']);
            $this->decideGap($this->gap($was), 'customer')->assertSessionHasNoErrors();
            $this->eraseVolume($was);
            $lines = [];
            foreach ($volumes as $planned => $drawn) {
                $lines[] = $line = $this->line("{$name} {$planned}", (string) $planned, more: ['name' => $name, 'unit' => 'm']);
                $this->volume($drawing, $line, $drawn);
            }
            $this->assertSame([$state, count($lines) - 1], [$this->gap($lines[0])->state(), $this->check()->settled()]);
        }
    }

    /** Two questions with one name, each with a decision of its own. When the volume of one goes away, nothing changes for the other. */
    public function test_a_question_keeps_its_own_decision_when_its_namesake_goes(): void
    {
        $drawing = $this->drawing();
        $this->volume($drawing, $this->plaster, '520', ['place' => '1']);
        $apart = function (string $place) use ($drawing): DrawingLine {
            $line = $this->volume($drawing, 'Fasad suvağı', '30', ['place' => $place]);
            if ($line->estimate_line_id) {
                $this->unlinkVolume($line);
            }

            return $line->fresh();
        };
        $other = $apart('2');
        $this->decideGap($this->gap($this->plaster), 'extra')->assertSessionHasNoErrors();
        $this->decideGap($this->gap($other), 'customer', ['comment' => 'Məktub 12.12'])->assertSessionHasNoErrors();
        // It gets its right name, and what was said about it goes along.
        $this->correctVolume($other, ['name' => 'Fasad boyası'])->assertSessionHasNoErrors();
        $this->assertSame(['extra', 'changed', 'Məktub 12.12'], [$this->gap($this->plaster)->state(), $this->gap($other)->state(), $this->gap($other)->last()->comment]);
        $this->correctVolume($other, ['name' => 'Fasad suvağı'])->assertSessionHasNoErrors();
        $this->unlinkVolume($other);
        $this->assertSame('customer', $this->gap($other)->state());
        $this->eraseVolume($other);
        $this->assertSame(['extra', 1], [$this->gap($this->plaster)->state(), $this->gap($this->plaster)->history->count()]);
        $this->assertNumbers(['520'], [$this->need($this->plaster)->toBuy()]);
        // Written down anew it is the same question, with the same answer.
        $this->assertSame('customer', $this->gap($apart('3'))->state());

        // Glue is a part of the tiling on one sheet, and the customer brings it for another.
        $tiles = $this->line('2', '60', more: ['name' => 'Kafel döşənməsi']);
        $part = $this->volume($drawing, 'Kafel yapışqanı', '300', ['unit' => 'kq', 'place' => '1']);
        $this->linkGap($this->gap($part), $tiles, 'part')->assertSessionHasNoErrors();
        $other = $this->volume($drawing, 'Kafel yapışqanı', '50', ['unit' => 'kq', 'place' => '2']);
        $this->decideGap($this->gap($other), 'customer')->assertSessionHasNoErrors();
        $this->eraseVolume($other);
        $this->assertSame('included', $this->gap($part)->state());
    }

    /** Glue is a part of the tiling on two sheets, and was confirmed once. */
    public function test_a_confirmed_part_stays_confirmed(): void
    {
        $tiles = $this->line('2', '60', more: ['name' => 'Kafel döşənməsi']);
        $drawing = $this->drawing();
        $lines = array_map(fn (string $place) => $this->volume($drawing, 'Kafel yapışqanı', '100', ['unit' => 'kq', 'place' => $place]), ['1', '2']);
        $this->linkGap($this->gap($lines[0]), $tiles, 'part')->assertSessionHasNoErrors();
        $this->assertSame(['part', 'included'], [$this->gap($lines[1])->kind, $this->gap($lines[1])->state()]);
        $this->eraseVolume($lines[0]);
        $this->assertSame(['part', 1], [$this->gap($lines[1])->kind, $this->gap($lines[1])->history->count()]);
        // The next one with this name is not taken for a part by itself, nor for a line of the estimate that has its name.
        $this->line('3', '10', more: ['name' => 'Kafel yapışqanı', 'unit' => 'kq']);
        $this->assertSame('missing', $this->gap($this->volume($drawing, 'Kafel yapışqanı', '5', ['unit' => 'kq', 'place' => '3']))->kind);
    }

    /** The last version of a document is deleted with all its volumes and loaded again. */
    public function test_a_decision_outlives_the_version_that_it_was_made_from(): void
    {
        $first = $this->drawing();
        $second = $this->newVersion($first);
        $film = $this->volume($second, 'Hidroizolyasiya', '150');
        $this->decideGap($this->gap($film), 'customer', ['comment' => 'Məktub 12.12'])->assertSessionHasNoErrors();
        $this->dropDrawing($second)->assertRedirect(route('drawings.show', $first->id));
        $this->assertSame([0, 1], [DrawingLine::count(), Difference::count()]);
        $this->assertSame('customer', $this->gap($this->volume($this->newVersion($first), 'Hidroizolyasiya', '150'))->state());
    }

    /** The building is corrected: what the customer promised was about another door. */
    public function test_a_decision_knows_its_building(): void
    {
        $this->line('1', '50', 'B02', ['name' => 'Beton']);
        $drawing = $this->drawing();
        $door = $this->volume($drawing, 'Dəmir qapı', '3', ['unit' => 'ədəd']);
        $this->decideGap($this->gap($door), 'customer')->assertSessionHasNoErrors();
        $there = $this->project->sites()->where('code', 'B02')->value('id');
        $this->correctVolume($door, ['site_id' => $there])->assertSessionHasNoErrors();
        $this->assertSame(['B02 Dəmir qapı', 'changed', true], [$this->gap($door)->title(), $this->gap($door)->state(), $this->gap($door)->isOpen()]);

        // Matched by mistake with the line of another building, and taken apart again: it is where it was.
        $gate = $this->line('2', '5', 'B02', ['name' => 'Darvaza', 'unit' => 'ədəd']);
        $door = $this->volume($drawing, 'Qapı', '5', ['unit' => 'ədəd']);
        $this->linkGap($this->gap($door), $gate)->assertSessionHasNoErrors();
        $this->assertSame(['none', 'B02-002 Darvaza'], [$this->gap($door)->kind, $this->gap($door)->title()]);
        $this->unlinkVolume($door);
        $this->assertSame(['missing', 'B01 Qapı'], [$this->gap($door)->kind, $this->gap($door)->title()]);
    }

    /** Ø20 and Ø32 have one name, and both stand in the drawing: every volume is given to its own line. */
    public function test_two_volumes_with_one_name_are_matched_one_by_one(): void
    {
        $thin = $this->line('2', '100', more: ['name' => 'PVC boru', 'spec' => 'Ø20', 'unit' => 'm']);
        $thick = $this->line('3', '200', more: ['name' => 'PVC boru', 'spec' => 'Ø32', 'unit' => 'm']);
        $drawing = $this->drawing();
        $one = $this->volume($drawing, 'PVC boru', '100', ['unit' => 'm', 'place' => 'Ø20']);
        $two = $this->volume($drawing, 'PVC boru', '200', ['unit' => 'm', 'place' => 'Ø32']);
        $gap = $this->gap($one);
        $this->assertNumbers(['300'], [$gap->drawn]);
        $page = $this->get(route('gaps.link', [$this->project->id, $gap->ref, 'movqe' => $thin->ref()]))->assertOk()->assertSee('Hansı həcmlər?')->getContent();
        $this->assertSame(2, preg_match_all('/name="ticked\[\]" value="\d+"\s+checked/', $page));

        $this->linkGap($gap, $thin, more: ['ticked' => []])->assertSessionHasErrors(['ticked' => 'Ən azı bir həcmi seçin.']);
        $this->linkGap($gap, $thin, more: ['ticked' => [$one->id]])->assertSessionHasNoErrors();
        $this->assertSame(['none', 'missing'], [$this->gap($thin)->kind, $this->gap($two)->kind]);
        $this->linkGap($this->gap($two), $thick)->assertSessionHasNoErrors();
        $this->assertSame(['PVC boru: none none', 'PVC boru: none none'], $this->questions());
    }

    /** 1000 pipes in the estimate, 6000 m in the drawing: one sixth is no round number, and still both are the same. */
    public function test_so_many_metres_are_one_pipe(): void
    {
        $pipe = $this->line('2', '1000', more: ['name' => 'PVC boru', 'unit' => 'ədəd']);
        $this->volume($drawing = $this->drawing(), $pipe, '2500', ['unit' => 'm', 'place' => '1']);
        $this->volume($drawing, $pipe, '3500', ['unit' => 'M', 'place' => '2']);
        $this->convertGap($this->gap($pipe), '6', '1')->assertSessionHasNoErrors();
        $this->assertSame('none', $this->gap($pipe)->kind);
        $this->assertNumbers(['1000'], [$this->gap($pipe)->drawn]);
        $page = $this->switchTo('estimator')->get(route('gaps.show', [$this->project->id, "s{$pipe->id}"]))->assertOk();
        $this->assertStringContainsString('Təsdiqlənib: 6 m = 1 ədəd.', $this->said($page));
        // The boxes show what was confirmed.
        $this->assertMatchesRegularExpression('/name="lines\[0\]\[per\]"[^>]*value="6"/', $page->getContent());
        $this->volume($drawing, $pipe, '9', ['unit' => 'm', 'place' => '3']);
        $this->assertNumbers(['1001.5', '1.5'], [$this->gap($pipe)->drawn, $this->gap($pipe)->more()]);
        $this->assertSame(1, LogEntry::where('text', 'B01-002 PVC boru: 6 m = 1 ədəd təsdiqləndi')->count());
    }

    /** 1 piece is 6 m, then 4 m: whatever happens to the documents, all volumes are counted with one number, and it is the one that stands on the page. */
    public function test_one_unit_never_has_two_factors(): void
    {
        $pipe = $this->line('2', '60', more: ['name' => 'PVC boru', 'unit' => 'm']);
        $first = $this->drawing('AR-1');
        $this->volume($first, $pipe, '10', ['unit' => 'ədəd']);
        $this->volume($this->drawing('AR-2'), $pipe, '5', ['unit' => 'ədəd']);
        $this->convertGap($this->gap($pipe), '1', '6')->assertSessionHasNoErrors();
        $this->assertNumbers(['90'], [$this->gap($pipe)->drawn]);
        $second = $this->newVersion($first);
        $this->convertGap($this->gap($pipe), '1', '4')->assertSessionHasNoErrors();
        // The former version comes back with the number that it had then.
        $this->dropDrawing($second)->assertSessionHasNoErrors();
        $this->assertNumbers(['60', '4'], [$this->gap($pipe)->drawn, BigDecimal::of($this->gap($pipe)->units()[0][2])]);
        $this->convertGap($this->gap($pipe), '1', '6')->assertSessionHasNoErrors();
        $this->assertNumbers(['90'], [$this->gap($pipe)->drawn]);

        // In a tender the wrong estimate is deleted and loaded again: what was confirmed for the pipe is still true.
        $tender = $this->tender([], ['name' => 'PVC boru', 'unit' => 'ədəd', 'quantity' => '1000']);
        $old = $tender->estimates()->sole();
        $volume = $this->volume($this->drawing('KM-1', $tender), 'PVC boru', '6600', ['unit' => 'm']);
        $gap = $this->gap($volume, $tender);
        $this->switchTo('manager')->post(route('gaps.convert', [$tender->id, $gap->ref]), ['lines' => [['per' => '6', 'factor' => '1']], 'version' => $gap->mark()])->assertSessionHasNoErrors();
        $this->decideGap($this->gap($volume, $tender), 'customer', project: $tender)->assertSessionHasNoErrors();
        $this->switchTo('estimator')->delete(route('estimates.drop', $old->id))->assertSessionHasNoErrors();
        $this->loadEstimate($tender, [$this->row('1', 'PVC boru', '1000', ['unit' => 'ədəd'])], 'T-7');
        $this->assertSame(['PVC boru: quantity customer'], $this->questions($tender));
        $this->assertNumbers(['1100'], [$this->gap($volume, $tender)->drawn]);
        // For another line of the estimate it was never confirmed.
        $other = $this->line('9', '10', more: ['name' => 'Polad boru', 'unit' => 'ədəd'], project: $tender);
        $this->unlinkVolume($volume);
        $gap = $this->gap($volume, $tender);
        $this->switchTo('manager')->post(route('gaps.link', [$tender->id, $gap->ref]), ['movqe' => $other->ref(), 'way' => 'same', 'ticked' => [$volume->id], 'version' => $gap->mark()])->assertSessionHasNoErrors();
        $this->assertSame('unit', $this->gap($volume, $tender)->kind);
    }

    /** The page asks what one piece makes, and meanwhile a colleague writes down rolls. */
    public function test_a_unit_is_confirmed_only_as_it_was_seen(): void
    {
        $pipe = $this->line('2', '100', more: ['name' => 'PVC boru', 'unit' => 'm']);
        $drawing = $this->drawing();
        $line = $this->volume($drawing, $pipe, '20', ['unit' => 'ədəd']);
        $gap = $this->gap($pipe);
        $this->correctVolume($line, ['quantity' => '2', 'unit' => 'bağlama'], 'estimator')->assertSessionHasNoErrors();
        $this->convertGap($gap, '1', '6')->assertSessionHasErrors('project');
        $this->assertNull($line->fresh()->factor);

        $gap = $this->gap($pipe);
        $this->meanwhile(fn () => $line->replicate()->forceFill(['unit' => 'rulon', 'form_key' => $this->key(), 'position' => 2])->save());
        $this->convertGap($gap, '1', '6')->assertSessionHasErrors('project');
        $this->assertSame([1, null], [DrawingLine::count(), $line->fresh()->factor]);
        // One click too many changes nothing, although the page is not the same any more.
        $this->convertGap($gap, '1', '6')->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->convertGap($gap, '1', '6')->assertSessionHasNoErrors()->assertSessionHas('warning', 'Bu vahid artıq təsdiqlənib, təkrar yazılmadı.');
        $this->convertGap($gap, '1', '7')->assertSessionHasErrors('project');
        // What was confirmed was about bundles, and says nothing about rolls.
        $this->correctVolume($line, ['unit' => 'rulon'])->assertSessionHasNoErrors();
        $this->assertSame(['unit', null], [$this->gap($pipe)->kind, $line->fresh()->factor]);
    }

    /** Until a volume is known there is one decision: somebody finds it out. That is so for what the estimate does not have as well. */
    public function test_what_cannot_be_read_is_only_clarified(): void
    {
        $tender = $this->tender();
        $drawing = $this->drawing('AR-1', $tender);
        $film = $this->volume($drawing, 'Hidroizolyasiya', '100', ['place' => '1']);
        $second = $this->volume($drawing, 'Hidroizolyasiya', null, ['place' => '2']);
        foreach (['extra', 'included', 'customer'] as $decision) {
            $this->decideGap($this->gap($film, $tender), $decision, project: $tender)->assertSessionHasErrors(['decision' => 'Bu fərq üçün belə qərar olmur. Siyahıdan başqasını seçin.']);
        }
        $this->assertStringContainsString('Həcm məlum olana qədər yekun qərar yazılmır', $this->gapPage($film, project: $tender));
        $offer = $this->draftOffer($tender);
        $this->decideGap($this->gap($film, $tender), 'clarify', ['due_on' => '2026-12-30'], project: $tender)->assertSessionHasNoErrors();
        $this->assertStringContainsString('Cizgi ilə yoxlamada 1 açıq sual var', $this->page('offers.show', $offer->id, 'director'));
        $this->correctVolume($second, ['quantity' => '50'])->assertSessionHasNoErrors();
        $this->decideGap($this->gap($film, $tender), 'extra', project: $tender)->assertSessionHasNoErrors();
        $this->assertFalse($this->gap($film, $tender)->isOpen());
    }

    /** The estimate has it and the drawing does not, so zero was written down. Then the estimator takes it out: both say the same. */
    public function test_zero_agrees_with_what_the_estimate_does_not_have(): void
    {
        $paint = $this->line('2', '480', more: ['name' => 'Fasad boyası']);
        $line = $this->volume($drawing = $this->drawing(), $paint, '0');
        $this->assertSame(['Fasad boyası: quantity undecided'], $this->questions());
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480')]);
        $this->assertSame(['Fasad boyası: none none'], $this->questions());
        // The volume can still be opened and saved.
        $this->correctVolume($line, ['place' => 'vərəq 2'])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('Bu, smetanın mövqeyidir', $this->page('drawings.line.edit', [$drawing->id, $line->id]));
        $this->correctVolume($line, ['quantity' => '7'])->assertSessionHasNoErrors();
        $this->assertSame(['Fasad boyası: missing undecided'], $this->questions());
    }

    /** Somebody waits for an answer. The question gets another name, other numbers, or is over without a decision. */
    public function test_a_notice_follows_its_question(): void
    {
        $unread = fn () => Notice::where('type', 'difference')->whereNull('read_at')->get()->map(fn (Notice $notice) => str_replace("\u{00A0}", ' ', $notice->data['text']))->all();
        $this->line('2', '100', more: ['name' => 'Fasad boyası']);
        $line = $this->volume($this->drawing(), $this->plaster, '520');
        $this->decideGap($this->gap($this->plaster), 'clarify', ['due_on' => '2026-12-30'])->assertSessionHasNoErrors();
        $this->assertSame(['B01-001 Fasad suvağı. Smetada 480 m², cizgidə 520 m². Son tarix: 30.12.2026'], $unread());
        // The estimate has lost the line, and somebody still has to find out what is right.
        $this->renewEstimate([$this->row('2', 'Fasad boyası', '100')]);
        $this->assertSame(['B01 Fasad suvağı. Smetada yoxdur, cizgidə 520 m². Son tarix: 30.12.2026'], $unread());
        $page = $this->said($this->switchTo('estimator')->followingRedirects()->get(route('notices.open', Notice::where('type', 'difference')->sole()->id))->assertOk());
        $this->assertStringContainsString('B01 Fasad suvağı Smetada yoxdur', $page);
        $this->assertSame([], $unread());

        // Told anew, and answered by a corrected volume: nobody waits any more.
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'Fasad boyası', '100')]);
        $this->decideGap($this->gap($this->plaster), 'clarify', ['due_on' => '2026-12-31'])->assertSessionHasNoErrors();
        $this->assertCount(1, $unread());
        $this->correctVolume($line, ['quantity' => '480'])->assertSessionHasNoErrors();
        $this->assertSame(['none', []], [$this->gap($this->plaster)->kind, $unread()]);
        // The document goes away with the question.
        $film = $this->volume($line->drawing, 'Hidroizolyasiya', '150');
        $this->decideGap($this->gap($film), 'clarify', ['due_on' => '2026-12-31'])->assertSessionHasNoErrors();
        $this->assertCount(1, $unread());
        $this->dropDrawing($line->drawing)->assertSessionHas('success');
        $this->assertSame([], $unread());
    }

    /** What stands in the drawing is often repeated in the specification, and both would be added up. */
    public function test_a_volume_that_another_document_has_already_is_shown(): void
    {
        $this->volume($this->drawing('AR-12 Dam planı'), $this->plaster, '480', ['place' => 'vərəq 3']);
        $spec = $this->drawing('Spesifikasiya');
        $page = $this->page('drawings.line', [$spec->id, 'movqe' => $this->plaster->ref()], 'manager');
        $this->assertStringContainsString('Bu mövqe artıq yazılıb. Yazdığınız həcm onun üzərinə əlavə olunacaq. AR-12 Dam planı, vərəq 3: 480 m²', $page);
    }

    public function test_two_documents_cannot_be_called_the_same(): void
    {
        $this->drawing('AR-1');
        $two = $this->drawing('AR-2');
        $url = route('drawings.edit', $two->id);
        $this->put($url, ['name' => ' ar-1 ', 'kind' => 'drawing', 'version' => $this->versionOf($url)])->assertSessionHasErrors(['name' => '“ar-1” adlı başqa sənəd artıq var. Başqa ad yazın.']);
        $this->put($url, ['name' => 'AR-2 Dam', 'kind' => 'spec', 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $this->assertSame(['AR-1', 'AR-2 Dam'], Drawing::orderBy('id')->pluck('name')->all());
    }

    /** A colleague writes a volume into a document that somebody else is about to delete. */
    public function test_a_document_is_not_deleted_with_what_nobody_has_seen(): void
    {
        $drawing = $this->drawing();
        $seen = $this->versionOf(route('drawings.show', $drawing->id));
        $line = $this->volume($drawing, $this->plaster, '520');
        foreach ([$seen, null] as $version) {
            $this->switchTo('director')->delete(route('drawings.drop', $drawing->id), ['version' => $version])->assertSessionHasErrors(['project' => 'Siz baxarkən bu sənəddə həcm yazılıb və ya dəyişib. Heç nə silinmədi: həcmlərə baxın və yenidən silin.']);
        }
        $this->assertSame([1, 1], [Drawing::count(), DrawingLine::count()]);
        // While the button is pressed.
        $seen = $this->versionOf(route('drawings.show', $drawing->id));
        $this->meanwhile(fn () => $line->update(['quantity' => '530']));
        $this->delete(route('drawings.drop', $drawing->id), ['version' => $seen])->assertSessionHasErrors('project');
        $this->dropDrawing($drawing)->assertSessionHas('success');
        $this->assertSame([0, 0], [Drawing::count(), DrawingLine::count()]);
    }

    /** A wrong file of the estimate and then the right one: what was decided about the first floor is still known. */
    public function test_a_decision_outlives_a_wrong_file_of_the_estimate(): void
    {
        $first = $this->line('2', '100', more: ['name' => 'Kafel döşənməsi', 'section' => 'Mərtəbə 1']);
        $second = $this->line('3', '50', more: ['name' => 'Kafel döşənməsi', 'section' => 'Mərtəbə 2']);
        $drawing = $this->drawing();
        $volume = $this->volume($drawing, $first, '120');
        $this->volume($drawing, $second, '50');
        $this->decideGap($this->gap($first), 'customer', ['comment' => 'Məktub 12.12'])->assertSessionHasNoErrors();
        $plaster = $this->row('1', 'Fasad suvağı', '480');
        [$ground, $upper] = [$this->row('2', 'Kafel döşənməsi', '100', ['section' => 'Mərtəbə 1']), $this->row('3', 'Kafel döşənməsi', '50', ['section' => 'Mərtəbə 2'])];
        $this->renewEstimate([$plaster, $upper]);
        $this->assertSame(['missing', 'Məktub 12.12'], [$this->gap($volume)->kind, $this->gap($volume)->last()?->comment]);
        $this->renewEstimate([$plaster, $ground, $upper]);
        $this->assertSame(['quantity', 'Məktub 12.12', 'customer'], [$this->gap($volume)->kind, $this->gap($volume)->last()?->comment, $this->gap($volume)->state()]);
        $this->assertSame('none', $this->gap($second)->kind);
    }

    /** The name was changed, somebody decided anew, and the name is changed back: the older decision does not overrule the newer one without a word. */
    public function test_an_older_decision_does_not_overrule_a_newer_one(): void
    {
        $door = $this->volume($this->drawing(), 'Qapı', '4', ['unit' => 'ədəd']);
        $this->decideGap($this->gap($door), 'customer')->assertSessionHasNoErrors();
        $this->correctVolume($door, ['name' => 'Dəmir qapı'])->assertSessionHasNoErrors();
        $this->decideGap($this->gap($door), 'extra')->assertSessionHasNoErrors();
        $this->correctVolume($door, ['name' => 'Qapı'])->assertSessionHasNoErrors();
        $this->assertSame(['changed', 'extra', 'customer'], [$this->gap($door)->state(), ...$this->gap($door)->history->pluck('decision')->all()]);
    }

    /** The document is replaced and its pipe written down anew. In the meantime the estimate has got that pipe, with its mark in the column of its own. */
    public function test_a_decision_about_a_marked_pipe_outlives_its_document(): void
    {
        $drawing = $this->drawing('AR-1');
        $pipe = $this->volume($drawing, 'PVC boru Ø20', '100', ['unit' => 'm']);
        $this->decideGap($this->gap($pipe), 'customer', ['comment' => 'Məktub 12.12'])->assertSessionHasNoErrors();
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'PVC boru', '90', ['spec' => 'Ø20', 'unit' => 'm'])]);
        $this->assertSame('Məktub 12.12', $this->gap($pipe)->last()?->comment);
        $this->dropDrawing($drawing)->assertSessionHasNoErrors();
        $again = $this->volume($this->drawing('AR-2'), 'PVC boru Ø20', '100', ['unit' => 'm']);
        $this->assertNotNull($again->estimate_line_id);
        $this->assertSame('Məktub 12.12', $this->gap($again)->last()?->comment);
    }

    /** The line has been one pipe and is another one now: what the customer has promised was the first one. */
    public function test_a_decision_is_asked_for_again_when_the_line_is_another_pipe(): void
    {
        $line = $this->line('2', '100', more: ['name' => 'PVC boru', 'spec' => 'Ø20', 'unit' => 'm']);
        $this->volume($this->drawing(), $line, '120');
        $this->decideGap($this->gap($line), 'customer')->assertSessionHasNoErrors();
        $this->assertSame('customer', $this->gap($line)->state());
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'PVC boru', '100', ['spec' => 'Ø110', 'unit' => 'm'])]);
        $this->assertSame(['Ø110', 'changed'], [$line->fresh()->spec, $this->gap($line)->state()]);
    }

    /** It was decided that the estimate does not have it, and then it gets two lines with that name. Somebody has to say which of them it is. */
    public function test_a_decision_is_asked_for_again_when_the_estimate_gets_two_of_it(): void
    {
        $plaster = $this->row('1', 'Fasad suvağı', '480');
        $film = $this->volume($this->drawing(), 'Hidroizolyasiya', '150');
        $this->decideGap($this->gap($film), 'customer')->assertSessionHasNoErrors();
        $this->renewEstimate([$plaster, $this->row('2', 'Lent', '5')]);
        $this->assertSame('customer', $this->gap($film)->state());
        $two = [$this->row('2', 'Lent', '5'), $this->row('3', 'Hidroizolyasiya', '80', ['section' => 'Mərtəbə 1']), $this->row('4', 'Hidroizolyasiya', '70', ['section' => 'Mərtəbə 2'])];
        $old = $this->versionOf(route('gaps.show', [$this->project->id, $this->gap($film)->ref]));
        $this->renewEstimate([$plaster, ...$two]);
        $this->assertSame(['missing', 'changed'], [$this->gap($film)->kind, $this->gap($film)->state()]);
        $this->assertStringContainsString('Smetada eyni adlı mövqe var: B01-003', $this->gapPage($film));
        // Whoever has opened the page before that does not decide without having seen them.
        $form = ['decision' => 'extra', 'responsible_id' => $this->people['estimator']->id, 'version' => $old];
        $this->post(route('gaps.show', [$this->project->id, $this->gap($film)->ref]), $form)->assertSessionHasErrors('project');
        // It is neither of them.
        $this->decideGap($this->gap($film), 'customer')->assertSessionHasNoErrors();
        $this->assertSame('customer', $this->gap($film)->state());
        $this->renewEstimate([$plaster, ...$two, $this->row('5', 'Kabel', '10', ['unit' => 'm'])]);
        $this->assertSame('customer', $this->gap($film)->state());
    }

    /** Somebody has said that it is not the line with this name. It is not asked again because the line has got another number. */
    public function test_a_line_that_was_refused_opens_no_question(): void
    {
        $plaster = $this->row('1', 'Fasad suvağı', '480');
        $this->renewEstimate([$plaster, $this->row('2', 'Hidroizolyasiya', '80')]);
        $film = $this->volume($this->drawing(), 'Hidroizolyasiya', '150');
        $this->assertNotNull($film->estimate_line_id);
        $this->unlinkVolume($film);
        $this->decideGap($this->gap($film), 'customer')->assertSessionHasNoErrors();
        $this->renewEstimate([$plaster, $this->row('9', 'Hidroizolyasiya', '80', ['section' => 'Dam'])]);
        $this->assertSame(['missing', 'customer'], [$this->gap($film)->kind, $this->gap($film)->state()]);
    }

    /** The volume is corrected by mistake, so there is no question for a minute. Whoever has not read the notification yet is told again, and whoever has read it is not. */
    public function test_a_question_that_opens_again_is_told_again(): void
    {
        $volume = $this->volume($this->drawing(), $this->plaster, '520');
        $director = $this->people['director'];
        $this->decideGap($this->gap($volume), 'clarify', ['responsible_id' => $director->id, 'due_on' => '2026-12-30'])->assertSessionHasNoErrors();
        $told = fn () => Notice::where('type', 'difference')->where('notifiable_id', $director->id)->whereNull('read_at')->get()->map(fn (Notice $notice) => str_replace("\u{00A0}", ' ', $notice->data['text']))->all();
        $text = fn (string $drawn) => "B01-001 Fasad suvağı. Smetada 480 m², cizgidə {$drawn} m². Son tarix: 30.12.2026";
        $this->assertSame([$text('520')], $told());
        $this->correctVolume($volume, ['quantity' => '480'])->assertSessionHasNoErrors();
        $this->assertSame(['none', []], [$this->gap($volume)->state(), $told()]);
        // Something else happens in the meantime.
        $this->correctVolume($volume, ['place' => 'vərəq 2'])->assertSessionHasNoErrors();
        $this->correctVolume($volume, ['quantity' => '520'])->assertSessionHasNoErrors();
        $this->assertSame(['clarify', [$text('520')], 1], [$this->gap($volume)->state(), $told(), Notice::where('type', 'difference')->count()]);
        // Now it has been read.
        $this->gapPage($volume, 'director');
        $this->correctVolume($volume, ['quantity' => '480'])->assertSessionHasNoErrors();
        $this->correctVolume($volume, ['quantity' => '520'])->assertSessionHasNoErrors();
        $this->assertSame([], $told());
    }

    /** The drawing has less than the estimate, and what a unit costs is not known. Nothing has to be given for the same price. */
    public function test_less_than_the_estimate_has_costs_nothing_beside_the_price(): void
    {
        $this->plaster->forceFill(['purchase_price' => null])->save();
        $this->volume($this->drawing(), $this->plaster, '450');
        $this->decideGap($this->gap($this->plaster), 'included')->assertSessionHasNoErrors();
        $page = $this->said($this->switchTo('director')->get(route('projects.show', $this->project->id))->assertOk());
        $this->assertStringNotContainsString('fərqin xərci məlum deyil', $page);
    }
}
