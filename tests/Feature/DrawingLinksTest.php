<?php

namespace Tests\Feature;

use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\ChecksDrawings;
use Tests\TestCase;

/** Which line of the estimate a volume speaks of: what somebody has said about it is kept, whatever happens to the estimate afterwards. */
class DrawingLinksTest extends TestCase
{
    use ChecksDrawings, RefreshDatabase;

    /** @return list<string> */
    private function links(?Project $project = null): array
    {
        return DrawingLine::with(['estimateLine.site'])->whereIn('drawing_id', Drawing::present($project ?? $this->project)->modelKeys())->orderBy('id')->get()
            ->map(fn (DrawingLine $line) => "{$line->name} ".box((string) $line->quantity).' → '.($line->planned() ? "{$line->planned()->code()} ({$line->planned()->section})" : '-'))->all();
    }

    /** The same work on two floors. A wrong file of the estimate, and then the right one again. */
    public function test_a_wrong_file_of_the_estimate_does_not_move_a_volume_to_another_floor(): void
    {
        $first = $this->line('2', '100', more: ['name' => 'Kafel döşənməsi', 'section' => 'Mərtəbə 1']);
        $second = $this->line('3', '50', more: ['name' => 'Kafel döşənməsi', 'section' => 'Mərtəbə 2']);
        $drawing = $this->drawing();
        $one = $this->volume($drawing, 'Kafel döşənməsi', '100', ['place' => 'vərəq 1']);
        $two = $this->volume($drawing, 'Kafel döşənməsi', '50', ['place' => 'vərəq 2']);
        $gap = $this->gap($one);
        $this->linkGap($gap, $first, more: ['ticked' => [$one->id]])->assertSessionHasNoErrors();
        $this->linkGap($this->gap($two->fresh()), $second, more: ['ticked' => [$two->id]])->assertSessionHasNoErrors();
        $this->assertSame(['none', 'none'], [$this->gap($first)->kind, $this->gap($second)->kind]);
        $plaster = $this->row('1', 'Fasad suvağı', '480');
        [$ground, $upper] = [$this->row('2', 'Kafel döşənməsi', '100', ['section' => 'Mərtəbə 1']), $this->row('3', 'Kafel döşənməsi', '50', ['section' => 'Mərtəbə 2'])];
        // Somebody has loaded a file without the first floor, and then the right one.
        $this->renewEstimate([$plaster, $upper]);
        $this->renewEstimate([$plaster, $ground, $upper]);
        $this->assertFalse($first->fresh()->isRemoved(), 'the line is itself again');
        $this->assertSame(['Kafel döşənməsi 100 → B01-002 (Mərtəbə 1)', 'Kafel döşənməsi 50 → B01-003 (Mərtəbə 2)'], $this->links());
    }

    /** The other floor does not get the volume of the floor that the estimate has lost. */
    public function test_a_line_that_stood_there_all_the_time_is_not_the_lost_one(): void
    {
        $first = $this->line('2', '100', more: ['name' => 'Kafel döşənməsi', 'section' => 'Mərtəbə 1']);
        $second = $this->line('3', '50', more: ['name' => 'Kafel döşənməsi', 'section' => 'Mərtəbə 2']);
        $drawing = $this->drawing();
        $one = $this->volume($drawing, 'Kafel döşənməsi', '100', ['place' => 'vərəq 1']);
        $two = $this->volume($drawing, 'Kafel döşənməsi', '50', ['place' => 'vərəq 2']);
        $this->linkGap($this->gap($one), $first, more: ['ticked' => [$one->id]])->assertSessionHasNoErrors();
        $this->linkGap($this->gap($two->fresh()), $second, more: ['ticked' => [$two->id]])->assertSessionHasNoErrors();
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('3', 'Kafel döşənməsi', '50', ['section' => 'Mərtəbə 2'])]);
        $this->assertSame(['Kafel döşənməsi 100 → -', 'Kafel döşənməsi 50 → B01-003 (Mərtəbə 2)'], $this->links());
    }

    /** The same in an estimate that is typed in: a line is deleted on its page. */
    public function test_deleting_a_line_by_hand_does_not_move_its_volume_to_another_floor(): void
    {
        $tender = $this->tender();
        $estimate = $tender->estimates()->first();
        $estimate->forceFill(['file' => ''])->save();
        $first = $this->line('2', '100', more: ['name' => 'Kafel döşənməsi', 'section' => 'Mərtəbə 1'], project: $tender);
        $second = $this->line('3', '50', more: ['name' => 'Kafel döşənməsi', 'section' => 'Mərtəbə 2'], project: $tender);
        $drawing = $this->drawing('AR-9', $tender);
        $one = $this->volume($drawing, 'Kafel döşənməsi', '100', ['place' => 'vərəq 1']);
        $two = $this->volume($drawing, 'Kafel döşənməsi', '50', ['place' => 'vərəq 2']);
        foreach ([[$one, $first], [$two, $second]] as [$volume, $line]) {
            $gap = $this->gap($volume->fresh(), $tender);
            $this->switchTo('manager')->post(route('gaps.link', [$tender->id, $gap->ref]), ['movqe' => $line->ref(), 'way' => 'same', 'ticked' => [$volume->id], 'version' => $gap->mark()])->assertSessionHasNoErrors();
        }
        $this->assertSame(['Kafel döşənməsi 100 → B01-002 (Mərtəbə 1)', 'Kafel döşənməsi 50 → B01-003 (Mərtəbə 2)'], $this->links($tender));
        $this->switchTo('estimator')->delete(route('estimates.line.edit', [$estimate->id, $first->id]))->assertSessionHasNoErrors();
        $this->assertNull($first->fresh());
        $this->assertSame(['Kafel döşənməsi 100 → -', 'Kafel döşənməsi 50 → B01-003 (Mərtəbə 2)'], $this->links($tender));
    }

    /** Another unit is another material: what was said of the paint in kilograms says nothing of the painted area. */
    public function test_what_was_unlinked_in_one_unit_does_not_hold_back_another(): void
    {
        $kilos = $this->line('2', '40', more: ['name' => 'Boya', 'unit' => 'kq']);
        $area = $this->line('3', '200', more: ['name' => 'Boya', 'unit' => 'm²']);
        $drawing = $this->drawing();
        $one = $this->volume($drawing, 'Boya', '40', ['unit' => 'kq']);
        $this->assertSame($kilos->id, $one->fresh()->estimate_line_id);
        $this->unlinkVolume($one);
        $two = $this->volume($drawing, 'Boya', '200', ['unit' => 'm²']);
        $this->assertSame($area->id, $two->fresh()->estimate_line_id);
    }

    /** The usual way: the engineer picks each floor from the list of the estimate, and the wrong and the right file follow. The shortage would be bought although the estimate has it. */
    public function test_a_wrong_file_does_not_make_up_a_difference(): void
    {
        $first = $this->line('2', '100', more: ['name' => 'Kafel döşənməsi', 'section' => 'Mərtəbə 1']);
        $second = $this->line('3', '50', more: ['name' => 'Kafel döşənməsi', 'section' => 'Mərtəbə 2']);
        $drawing = $this->drawing();
        $this->volume($drawing, $first, '100');
        $this->volume($drawing, $second, '50');
        $this->assertSame(['Kafel döşənməsi: none none', 'Kafel döşənməsi: none none'], $this->questions());
        $plaster = $this->row('1', 'Fasad suvağı', '480');
        [$ground, $upper] = [$this->row('2', 'Kafel döşənməsi', '100', ['section' => 'Mərtəbə 1']), $this->row('3', 'Kafel döşənməsi', '50', ['section' => 'Mərtəbə 2'])];
        $this->renewEstimate([$plaster, $upper]);
        $this->renewEstimate([$plaster, $ground, $upper]);
        $this->assertSame(['Kafel döşənməsi: none none', 'Kafel döşənməsi: none none'], $this->questions(), implode("\n", $this->links()));
    }

    /** The drawing only says "Boya". The one paint of the estimate was a guess by its name, and now there are two, neither of them that line. */
    public function test_a_guess_is_looked_up_anew_when_its_line_is_gone(): void
    {
        $white = $this->line('2', '40', more: ['name' => 'Boya', 'spec' => 'RAL 9010', 'unit' => 'kq']);
        $paint = $this->volume($this->drawing(), 'Boya', '40', ['unit' => 'kq']);
        $this->assertSame([$white->id, true], [$paint->fresh()->estimate_line_id, $paint->fresh()->is_found]);
        // The white one is planned by area now, and there is a grey one.
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '480'), $this->row('2', 'Boya', '200', ['spec' => 'RAL 9010', 'unit' => 'm²']), $this->row('3', 'Boya', '40', ['spec' => 'RAL 7035', 'unit' => 'kq'])]);
        $this->assertTrue($white->fresh()->isRemoved());
        $this->assertNull($paint->fresh()->estimate_line_id, 'Nobody has said that it is the white one: '.implode(', ', $this->links()));
    }

    /** The engineer has said that it is not that door. Another one was tried and turned out to be wrong as well. */
    public function test_what_was_unlinked_is_not_linked_again_after_another_try(): void
    {
        $door = $this->line('2', '4', more: ['name' => 'Qapı', 'unit' => 'ədəd']);
        $iron = $this->line('3', '6', more: ['name' => 'Dəmir qapı', 'unit' => 'ədəd']);
        $volume = $this->volume($this->drawing(), 'Qapı', '2', ['unit' => 'ədəd']);
        $this->assertSame($door->id, $volume->fresh()->estimate_line_id);
        $this->unlinkVolume($volume);
        $this->linkGap($this->gap($volume), $iron)->assertSessionHasNoErrors();
        $this->unlinkVolume($volume);
        $this->assertNull($volume->fresh()->estimate_line_id);
        // Only the quantity is corrected.
        $this->correctVolume($volume, ['quantity' => '3'])->assertSessionHasNoErrors();
        $this->assertNull($volume->fresh()->estimate_line_id, 'It is that door again, although somebody has said that it is not');
    }

    /** The same with a new version of the estimate. */
    public function test_what_was_unlinked_is_not_linked_again_by_the_next_estimate(): void
    {
        $door = $this->line('2', '4', more: ['name' => 'Qapı', 'unit' => 'ədəd']);
        $iron = $this->line('3', '6', more: ['name' => 'Dəmir qapı', 'unit' => 'ədəd']);
        $volume = $this->volume($this->drawing(), 'Qapı', '2', ['unit' => 'ədəd']);
        $this->unlinkVolume($volume);
        $this->linkGap($this->gap($volume), $iron)->assertSessionHasNoErrors();
        $this->unlinkVolume($volume);
        $this->renewEstimate([$this->row('1', 'Fasad suvağı', '500'), $this->row('2', 'Qapı', '4', ['unit' => 'ədəd']), $this->row('3', 'Dəmir qapı', '6', ['unit' => 'ədəd'])]);
        $this->assertNull($volume->fresh()->estimate_line_id, 'It is that door again, although somebody has said that it is not');
    }

    /** Renamed by mistake and renamed back. */
    public function test_what_was_unlinked_is_not_linked_again_after_a_typing_error(): void
    {
        $this->line('2', '4', more: ['name' => 'Qapı', 'unit' => 'ədəd']);
        $volume = $this->volume($this->drawing(), 'Qapı', '2', ['unit' => 'ədəd']);
        $this->unlinkVolume($volume);
        $this->correctVolume($volume, ['name' => 'Qapıı'])->assertSessionHasNoErrors();
        $this->correctVolume($volume, ['name' => 'Qapı'])->assertSessionHasNoErrors();
        $this->assertNull($volume->fresh()->estimate_line_id);
    }

    /** Two people see the same mistake. One of them corrects it, and the other one presses the button on the old page: "it is not B01-002". */
    public function test_an_old_page_takes_nothing_off_another_line(): void
    {
        $door = $this->line('2', '4', more: ['name' => 'Qapı', 'unit' => 'ədəd']);
        $iron = $this->line('3', '2', more: ['name' => 'Dəmir qapı', 'unit' => 'ədəd']);
        $volume = $this->volume($this->drawing(), 'Qapı', '2', ['unit' => 'ədəd']);
        $url = route('drawings.line.edit', [$volume->drawing_id, $volume->id]);
        $old = $this->switchTo('estimator')->get($url)->assertOk()->getContent();
        $this->assertStringContainsString('B01-002', $old);
        preg_match('/<form method="post" action="([^"]*ayir)">(.*?)<\/form>/s', $old, $form);
        preg_match_all('/name="([a-z_]+)" value="([^"]*)"/', $form[2], $boxes);
        $this->unlinkVolume($volume);
        $this->linkGap($this->gap($volume), $iron)->assertSessionHasNoErrors();
        $this->assertSame('none', $this->gap($iron)->kind);
        // The estimator sends what stands on the page.
        $this->switchTo('estimator')->post($form[1], array_diff_key(array_combine($boxes[1], $boxes[2]), ['_token' => 0]));
        $this->assertSame($iron->id, $volume->fresh()->estimate_line_id);
    }

    /** The form comes back with a mistake of the person's own and says nothing of the colleague yet. The buttons under it must not touch what nobody has told them of. */
    public function test_a_page_that_came_back_with_a_mistake_takes_nothing_from_a_colleague(): void
    {
        $door = $this->line('2', '4', more: ['name' => 'Qapı', 'unit' => 'ədəd']);
        $volume = $this->volume($this->drawing(), $door, '2', ['unit' => 'ədəd']);
        $url = route('drawings.line.edit', [$volume->drawing_id, $volume->id]);
        $old = $this->switchTo('estimator')->versionOf($url);
        $this->correctVolume($volume, ['quantity' => '3'])->assertSessionHasNoErrors();
        $page = $this->switchTo('estimator')->followingRedirects()->from($url)->put($url, ['quantity' => 'beş', 'unit' => 'ədəd', 'version' => $old])->assertDontSee('dəyişib')->getContent();
        foreach (['~action="([^"]*ayir)".*?name="version" value="(\w+)"~s', '~id="sil".*?action="([^"]*)".*?name="version" value="(\w+)"~s'] as $at => $button) {
            $this->assertSame(1, preg_match($button, $page, $form));
            $this->from($url)->{$at ? 'delete' : 'post'}($form[1], ['version' => $form[2]])->assertSessionHas('warning');
        }
        $this->assertSame([$door->id, '3'], [$volume->fresh()->estimate_line_id, box($volume->fresh()->quantity)]);
    }
}
