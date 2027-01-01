<?php

namespace Tests\Feature;

use App\Models\Difference;
use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\LogEntry;
use App\Models\Notice;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\ChecksDrawings;
use Tests\TestCase;

/** The estimate against the drawings: every difference has its source, somebody who answers for it and a decision, and the estimate itself does not change. */
class DrawingsTest extends TestCase
{
    use ChecksDrawings, RefreshDatabase;

    /** The example of the requirements: 520 m² in the drawing, 480 m² in the estimate. */
    public function test_the_difference_in_quantity_is_counted_with_the_prices_of_the_estimate(): void
    {
        $this->volume($this->drawing(), $this->plaster, '520', ['place' => 'vərəq 3']);
        $gap = $this->gap($this->plaster);
        $this->assertSame('quantity', $gap->kind);
        // 40 × 22 for the customer, 40 × (12 + 5) for the company.
        $this->assertNumbers(['520', '480', '40', '880', '680'], [$gap->drawn, $gap->planned(), $gap->more(), $gap->sale(), $gap->cost()]);
        $page = $this->gapPage($this->plaster);
        foreach (['Fasad suvağı', 'Həcm fərqlidir', '480 m²', '520 m²', '+40 m²', '+880,00 AZN', '+680,00 AZN', 'AR-12 Dam planı', 'vərəq 3', 'Qərar gözləyir'] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        $list = $this->page('check', $this->project->id);
        foreach (['Açıq sual 1', 'Açıq suallar: 1', 'Smetada 480 m², cizgidə 520 m²', 'AR-12 Dam planı, vərəq 3', '680,00 AZN'] as $text) {
            $this->assertStringContainsString($text, $list);
        }
        // The estimate stays as it is.
        $this->assertSame('480.0000', $this->plaster->fresh()->quantity);
    }

    /** Q03: a drawing with two differences on purpose. Both are found, both have their source and get their decision. */
    public function test_two_differences_have_their_sources_and_decisions(): void
    {
        $drawing = $this->drawing();
        $this->volume($drawing, $this->plaster, '520', ['place' => 'vərəq 3']);
        $film = $this->volume($drawing, 'Hidroizolyasiya', '150', ['place' => 'AR-14']);
        $this->assertSame(['quantity', 'missing'], $this->check()->gaps->pluck('kind')->values()->all());
        $this->decideGap($this->gap($this->plaster), 'included', ['comment' => 'Künclər nəzərə alınıb'])->assertSessionHasNoErrors()->assertSessionHas('success', 'Qərar yazıldı.');
        $this->decideGap($this->gap($film), 'extra', ['cost' => '1 200,50', 'due_on' => '2027-01-15'], 'estimator')->assertSessionHasNoErrors();

        $check = $this->check();
        $this->assertSame([0, 2], [$check->open()->count(), $check->decided()->count()]);
        [$first, $second] = Difference::orderBy('id')->get()->all();
        $this->assertSame(['quantity', 'Fasad suvağı', '520.0000', '480.0000', 'm²', 'AR-12 Dam planı, vərəq 3', 'included', 'Künclər nəzərə alınıb', null], [$first->kind, $first->name, $first->drawn, $first->planned, $first->unit, $first->source, $first->decision, $first->comment, $first->cost]);
        $this->assertSame(['missing', 'Hidroizolyasiya', '150.0000', null, 'AR-12 Dam planı, AR-14', 'extra', '1200.50', '2027-01-15'], [$second->kind, $second->name, $second->drawn, $second->planned, $second->source, $second->decision, $second->cost, $second->due_on->format('Y-m-d')]);
        $page = $this->gapPage($film);
        foreach (['Smetada yoxdur', '150 m²', '1 200,50 AZN', 'Əlavə iş', 'Qərarların tarixçəsi', 'Məsul: Estimator', 'Son tarix: 15.01.2027'] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        $this->assertStringContainsString('Bütün fərqlər üzrə qərar yazılıb.', $this->page('check', $this->project->id));
        $this->assertSame(2, LogEntry::where('text', 'like', 'Cizgi ilə fərq:%')->count());
    }

    /** A pipe is in metres in the estimate and in pieces in the drawing: there is no difference until somebody confirms what a piece makes. */
    public function test_different_units_are_not_compared_until_the_factor_is_confirmed(): void
    {
        $pipe = $this->line('2', '100', more: ['name' => 'PVC boru', 'unit' => 'm']);
        $drawing = $this->drawing();
        $this->volume($drawing, $pipe, '20', ['unit' => 'ədəd']);
        $gap = $this->gap($pipe);
        $this->assertSame(['unit', null, null, null], [$gap->kind, $gap->drawn, $gap->more(), $gap->cost()]);
        $this->assertStringContainsString('Smetada 100 m, cizgidə 20 ədəd', $this->page('check', $this->project->id));
        $this->assertStringContainsString('Neçə m olduğunu təsdiqləyənə qədər həcmlər müqayisə olunmur', $page = $this->gapPage($pipe));
        $this->assertStringNotContainsString('Fərq ', $page);
        // Nobody can say yet that it is included or extra.
        $this->decideGap($gap, 'extra')->assertSessionHasErrors(['decision' => 'Bu fərq üçün belə qərar olmur. Siyahıdan başqasını seçin.']);

        $this->convertGap($gap, '1', '')->assertSessionHasErrors(['lines.0.factor' => 'Neçə m? Rəqəm yazın.']);
        $this->convertGap($gap, '', '6')->assertSessionHasErrors(['lines.0.per' => 'Neçə ədəd? Rəqəm yazın.']);
        $this->convertGap($gap, '1', '0')->assertSessionHasErrors('lines.0.factor');
        $this->convertGap($gap, '1', '6')->assertSessionHasNoErrors();
        $gap = $this->gap($pipe);
        $this->assertSame('quantity', $gap->kind);
        $this->assertNumbers(['120', '20'], [$gap->drawn, $gap->more()]);
        $this->assertStringContainsString('1 ədəd = 6 m', $this->gapPage($pipe));

        // On the next sheet it is not asked again, and the sum stays right.
        $this->volume($drawing, $pipe, '5', ['unit' => 'ədəd', 'place' => 'vərəq 2']);
        $this->assertNumbers(['150', '50'], [$this->gap($pipe)->drawn, $this->gap($pipe)->more()]);
        // The confirmed number was wrong: it is corrected for both.
        $this->convertGap($this->gap($pipe), '1', '4')->assertSessionHasNoErrors();
        $this->assertSame('none', $this->gap($pipe)->kind);
    }

    /** Glue for tiles is a part of the tiling: it is confirmed once and costs nothing more. */
    public function test_a_part_of_a_work_gets_no_second_cost(): void
    {
        $tiles = $this->line('2', '60', more: ['name' => 'Kafel döşənməsi']);
        $glue = $this->volume($this->drawing(), 'Kafel yapışqanı', '300', ['unit' => 'kq']);
        $gap = $this->gap($glue);
        $this->switchTo('estimator');
        $this->assertStringContainsString('Kafel döşənməsi', $this->said($this->get(route('gaps.link', [$this->project->id, $gap->ref, 'q' => 'kafel']))->assertOk()));
        $this->get(route('gaps.link', [$this->project->id, $gap->ref, 'movqe' => $tiles->ref()]))->assertOk()->assertSee('Bu işin tərkibindədir');
        $this->linkGap($gap, $tiles, 'part')->assertSessionHasNoErrors();

        $gap = $this->gap($glue);
        $this->assertSame(['part', false, 'included', 'B01-002'], [$gap->kind, $gap->isOpen(), $gap->last()->decision, $gap->line->code()]);
        $this->assertNumbers(['0'], [$gap->cost()]);
        $this->assertStringContainsString('ikinci dəfə xərc yazılmır', $page = $this->gapPage($glue));
        $this->assertStringContainsString('0,00 AZN', $page);
        // The tiles themselves are not compared with the glue.
        $this->assertNull($this->gap($tiles));
        // It was a mistake after all.
        $this->unlinkVolume($glue)->assertRedirect(route('gaps.show', [$this->project->id, $gap->ref]));
        $this->assertSame(['missing', true], [$this->gap($glue)->kind, $this->gap($glue)->isOpen()]);
    }

    /** What cannot be read stays an open question, whatever else the drawings say about the same line. */
    public function test_a_quantity_that_cannot_be_read_stays_open(): void
    {
        $drawing = $this->drawing();
        $line = $this->volume($drawing, $this->plaster, null, ['place' => 'vərəq 5']);
        $this->volume($drawing, $this->plaster, '480', ['place' => 'vərəq 6']);
        $gap = $this->gap($this->plaster);
        $this->assertSame(['unread', null, true], [$gap->kind, $gap->drawn, $gap->isOpen()]);
        $this->assertStringContainsString('Smetada 480 m², cizgidə həcm oxunmur + 480 m²', $this->page('check', $this->project->id));
        $this->decideGap($gap, 'included')->assertSessionHasErrors('decision');
        // Somebody has to find it out, and by a certain day.
        $this->decideGap($gap, 'clarify')->assertSessionHasErrors(['due_on' => 'Hansı tarixə qədər dəqiqləşdirilməlidir? Yazın.']);
        $this->decideGap($gap, 'clarify', ['due_on' => '2026-12-22'])->assertSessionHasErrors(['due_on' => 'Son tarix bugündən əvvəl ola bilməz.']);
        $this->decideGap($gap, 'clarify', ['due_on' => '2026-12-28'])->assertSessionHasNoErrors();
        $this->assertSame(['clarify', true, false], [$this->gap($this->plaster)->state(), $this->gap($this->plaster)->isOpen(), $this->gap($this->plaster)->isLate()]);
        $this->travelTo('2026-12-29 10:00');
        $this->assertSame('late', $this->gap($this->plaster)->state());
        $this->assertStringContainsString('Vaxtı keçib', $this->page('check', $this->project->id));

        // Now it is known: both sheets together are more than the estimate has.
        $url = route('drawings.line.edit', [$drawing->id, $line->id]);
        $this->switchTo('estimator')->put($url, ['quantity' => '20', 'unit' => 'm²', 'place' => 'vərəq 5', 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $gap = $this->gap($this->plaster);
        $this->assertSame(['quantity', 'changed'], [$gap->kind, $gap->state()]);
        $this->assertNumbers(['20'], [$gap->more()]);
    }

    /** The same name in the same building is recognised by itself; another way of writing it is matched by hand. */
    public function test_names_are_matched_by_themselves_or_by_hand(): void
    {
        $drawing = $this->drawing();
        $same = $this->volume($drawing, ' fasad  SUVAĞI ', '480');
        $this->assertSame([$this->plaster->id, 'none'], [$same->fresh()->estimate_line_id, $this->gap($same)->kind]);

        // Two lines with one name: only the engineer knows which of them it is.
        $first = $this->line('2', '100', more: ['name' => 'Şüşə blok']);
        $this->line('3', '200', more: ['name' => 'Şüşə blok']);
        $block = $this->volume($drawing, 'Şüşə blok', '100');
        $this->assertSame('missing', $this->gap($block)->kind);
        // In another building it is another work.
        $this->line('1', '50', 'B02', ['name' => 'Dəmir qapı']);
        $door = $this->volume($drawing, 'Dəmir qapı', '50');
        $this->assertSame('missing', $this->gap($door)->kind);

        $gap = $this->gap($block);
        $this->assertStringContainsString('Smetada eyni adlı mövqe var: B01-002 Şüşə blok', $page = $this->gapPage($block));
        $this->assertStringContainsString('B01-003 Şüşə blok', $page);
        $this->linkGap($gap, $first)->assertRedirect(route('gaps.show', [$this->project->id, "s{$first->id}"]));
        $this->assertSame('none', $this->gap($first)->kind);
        // An old address of the question still leads to it.
        $this->get(route('gaps.show', [$this->project->id, $gap->ref]))->assertRedirect(route('gaps.show', [$this->project->id, "s{$first->id}"]));
        // It is taken apart again, and is not put back by itself the next time the line is saved.
        $this->unlinkVolume($same);
        $url = route('drawings.line.edit', [$drawing->id, $same->id]);
        $this->put($url, ['name' => 'fasad SUVAĞI', 'site_id' => $same->site_id, 'quantity' => '470', 'unit' => 'm²', 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $this->assertSame('missing', $this->gap($same)->kind);
    }

    /** The same material on two sheets is one question, and in two units it is two. */
    public function test_one_material_on_several_sheets_is_one_question(): void
    {
        $drawing = $this->drawing();
        $first = $this->volume($drawing, 'Hidroizolyasiya', '100', ['place' => '1']);
        $this->volume($this->drawing('AR-15 Kəsik'), 'hidroizolyasiya', '50', ['place' => '2']);
        $this->volume($drawing, 'Hidroizolyasiya', '7', ['unit' => 'rulon']);
        $this->assertCount(2, $this->check()->gaps);
        $this->assertNumbers(['150'], [$this->gap($first)->more()]);
        $this->assertStringContainsString('AR-12 Dam planı, 1; AR-15 Kəsik, 2', $this->page('check', $this->project->id));
    }

    /** A new version begins with what was written down from the former one. What changes is asked again, the rest keeps its decision. */
    public function test_a_new_version_of_a_drawing_sends_only_the_changed_part_back(): void
    {
        $paint = $this->line('2', '480', more: ['name' => 'Fasad boyası']);
        $first = $this->drawing();
        $this->volume($first, $this->plaster, '520', ['place' => 'vərəq 3']);
        $this->volume($first, $paint, '500');
        $film = $this->volume($first, 'Hidroizolyasiya', '150');
        foreach ([$this->plaster, $paint, $film] as $line) {
            $this->decideGap($this->gap($line), 'extra')->assertSessionHasNoErrors();
        }
        $this->post(route('drawings.read', $first->id), ['done' => '1'])->assertSessionHasNoErrors();

        $form = ['files' => [$this->upload('AR-12 rev.2.pdf', self::PDF)], 'note' => 'Sahə dəqiqləşdirilib', 'dated_on' => '2026-12-20', 'form_key' => $this->key()];
        $this->post(route('drawings.renew', $first->id), $form)->assertSessionHasNoErrors();
        $second = Drawing::latest('id')->first();
        $this->assertSame([2, 'AR-12 Dam planı', $first->id, false], [$second->version, $second->name, $second->first_id, $second->isChecked()]);
        // Nothing has changed yet, so nothing is asked.
        $this->assertSame([0, 3], [$this->check()->open()->count(), $this->check()->decided()->count()]);

        $line = $second->lines()->where('estimate_line_id', $this->plaster->id)->sole();
        $url = route('drawings.line.edit', [$second->id, $line->id]);
        $this->put($url, ['quantity' => '540', 'unit' => 'm²', 'place' => 'vərəq 3', 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $this->assertSame(['changed', 'extra', 'extra'], array_map(fn ($line) => $this->gap($line)->state(), [$this->plaster, $paint, $film]));
        $page = $this->gapPage($this->plaster);
        foreach (['Yenidən yoxlanmalıdır', 'Son qərardan sonra cizgi və ya smeta dəyişib', '540 m²', '+60 m²', 'AR-12 Dam planı, versiya 2', 'Smetada: 480 m², cizgidə: 520 m² AR-12 Dam planı, vərəq 3'] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        // The former version is still there with its file and its numbers, and nobody changes it.
        $this->assertStringContainsString('520 m²', $page = $this->page('drawings.show', $first->id));
        $this->assertStringContainsString('Bu, əvvəlki versiyadır', $page);
        $this->assertStringContainsString("Versiyalar: 2 ({$second->created_at->format('d.m.Y')}) , 1 ({$first->created_at->format('d.m.Y')})", $page);
        $old = $first->lines()->first();
        foreach ([['get', 'drawings.edit', $first->id], ['get', 'drawings.renew', $first->id], ['get', 'drawings.line', $first->id], ['get', 'drawings.table', $first->id], ['get', 'drawings.table.excel', $first->id], ['delete', 'drawings.drop', $first->id], ['post', 'drawings.read', $first->id], ['delete', 'drawings.line.edit', [$first->id, $old->id]], ['post', 'drawings.line.part', [$first->id, $old->id]]] as [$way, $route, $to]) {
            $this->{$way}(route($route, $to))->assertRedirect(route('drawings.show', $first->id))->assertSessionHas('warning');
        }
        $this->assertSame('520.0000', $old->fresh()->quantity);
        // The new version was loaded by mistake: the former one counts again, with its decision.
        $this->dropDrawing($second)->assertRedirect(route('drawings.show', $first->id));
        $this->assertSame('extra', $this->gap($this->plaster)->state());
        Storage::disk('local')->assertExists($first->attachments()->sole()->path);
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    /** The other side: a new version of the estimate, or a corrected line of it. */
    public function test_a_change_in_the_estimate_sends_the_question_back(): void
    {
        $film = $this->volume($drawing = $this->drawing(), 'Hidroizolyasiya', '150');
        $this->volume($drawing, $this->plaster, '520');
        $this->decideGap($this->gap($this->plaster), 'included')->assertSessionHasNoErrors();
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $this->plaster->forceFill(['quantity' => '500'])->save();
        $this->assertSame(['changed', 'extra'], [$this->gap($this->plaster)->state(), $this->gap($film)->state()]);
        $this->plaster->forceFill(['quantity' => '520'])->save();
        $this->assertSame('none', $this->gap($this->plaster)->state());
        // The new estimate has no such line any more: now it is missing there, and that is another question.
        $this->plaster->forceFill(['removed_in' => 2])->save();
        $gap = $this->gap($drawing->lines()->where('estimate_line_id', $this->plaster->id)->sole());
        $this->assertSame(['missing', 'changed', 1], [$gap->kind, $gap->state(), $gap->history->count()]);
    }

    /** The page of the check is not open then, and until somebody decides once more, nothing is bought because of the former decision. */
    public function test_whoever_saves_a_new_version_hears_how_many_decisions_must_be_checked_again(): void
    {
        $paint = $this->line('2', '480', more: ['name' => 'Fasad boyası']);
        $drawing = $this->drawing();
        $volumes = [$this->volume($drawing, $this->plaster, '520'), $this->volume($drawing, $paint, '500'), $this->volume($drawing, 'Hidroizolyasiya', '150')];
        $decide = function () use ($volumes, $paint): void {
            foreach ([$this->plaster, $paint, $volumes[2]] as $line) {
                $this->decideGap($this->gap($line), 'extra');
            }
            $this->assertSame(0, $this->check()->open()->count());
        };
        $decide();
        $renewed = function (string $plaster, string $paint, string $door): string {
            $this->renewEstimate([$this->row('1', 'Fasad suvağı', $plaster), $this->row('2', 'Fasad boyası', $paint), $this->row('3', 'Qapı', $door)]);

            return session('success');
        };
        // What nobody has decided about, or what stays as it was, is no news.
        $this->assertSame('Versiya 2 saxlanıldı. Dəyişən: 0, nömrəsi dəyişən: 0, yeni: 1, çıxarılan: 0.', $renewed('480', '480', '5'));
        $this->assertSame('Versiya 3 saxlanıldı. Dəyişən: 3, nömrəsi dəyişən: 0, yeni: 0, çıxarılan: 0. Cizgi ilə yoxlamada 2 qərar yenidən yoxlanmalıdır.', $renewed('450', '460', '6'));

        // A new version of a drawing begins with the former volumes. When they are corrected, it is marked as checked.
        $decide();
        $second = $this->newVersion($drawing);
        $read = fn () => $this->post(route('drawings.read', $second->id), ['done' => '1'])->assertRedirect(route('drawings.show', $second->id));
        $read()->assertSessionHas('success', 'Sənəd yoxlanılmış kimi qeyd edildi.');
        $this->correctVolume($second->lines()->where('estimate_line_id', $paint->id)->sole(), ['quantity' => '530'])->assertSessionHasNoErrors();
        $read()->assertSessionHas('success', 'Sənəd yoxlanılmış kimi qeyd edildi. Cizgi ilə yoxlamada 1 qərar yenidən yoxlanmalıdır.');
    }

    /** Lines of the estimate that no drawing speaks of are listed, and zero says that the drawing does not have it. */
    public function test_what_the_drawings_do_not_mention_is_listed(): void
    {
        $paint = $this->line('2', '480', more: ['name' => 'Fasad boyası']);
        $drawing = $this->drawing();
        $this->volume($drawing, $this->plaster, '480');
        $this->assertStringContainsString('Cizgidə yazılmayıb 1', $this->page('check', $this->project->id));
        $this->assertStringContainsString('B01-002 Fasad boyası', $page = $this->page('check', [$this->project->id, 'hal' => 'qalan']));
        $this->assertStringNotContainsString('Fasad suvağı', $page);
        $this->assertStringContainsString('B01-001 Fasad suvağı', $this->page('check', [$this->project->id, 'hal' => 'uygun']));
        $this->volume($drawing, $paint, '0');
        $gap = $this->gap($paint);
        $this->assertSame('quantity', $gap->kind);
        // It becomes cheaper by all of it: 480 × 22 and 480 × 17. A saving is not set off against the risks.
        $this->assertNumbers(['-480', '-10560', '-8160'], [$gap->more(), $gap->sale(), $gap->cost()]);
        $this->assertNumbers(['0'], [$this->check()->risk()[0]]);
        // What the estimate does not have cannot be zero.
        $this->post(route('drawings.line', $drawing->id), ['name' => 'Lent', 'site_id' => $paint->site_id, 'quantity' => '0', 'unit' => 'm', 'form_key' => $this->key()])->assertSessionHasErrors('quantity');
    }

    public function test_every_role_sees_only_what_it_may(): void
    {
        $drawing = $this->drawing();
        $line = $this->volume($drawing, $this->plaster, '520');
        $gap = $this->gap($this->plaster);
        $pages = [
            route('check', $this->project->id), route('drawings', $this->project->id), route('drawings.show', $drawing->id), route('drawings.edit', $drawing->id), route('drawings.renew', $drawing->id),
            route('drawings.line', $drawing->id), route('drawings.line.edit', [$drawing->id, $line->id]), route('drawings.table', $drawing->id), route('drawings.table.excel', $drawing->id),
            route('gaps.show', [$this->project->id, $gap->ref]), route('files.show', $drawing->attachments()->sole()->id),
        ];
        foreach (['director' => 200, 'manager' => 200, 'estimator' => 200, 'admin' => 403, 'foreman' => 403, 'buyer' => 403, 'storekeeper' => 403, 'finance' => 403, 'customer' => 403, 'pricer' => 403] as $who => $status) {
            foreach ($pages as $url) {
                $answer = $this->switchTo($who)->get($url);
                // A file does not say that it is there.
                $this->assertSame($status === 403 && str_contains($url, '/fayl/') ? 404 : $status, $answer->getStatusCode(), "{$who} {$url}");
            }
            $this->assertSame($status === 200, str_contains($this->get(route('projects.show', $this->project->id))->getContent(), route('check', $this->project->id)), $who);
        }
        // Whoever is not in the project does not know that it has drawings.
        $this->project->members()->detach($this->people['estimator']);
        foreach ($pages as $url) {
            $this->switchTo('estimator')->get($url)->assertNotFound();
        }
        $this->post(route('drawings', $this->project->id))->assertNotFound();
        $this->post(route('gaps.show', [$this->project->id, $gap->ref]), ['decision' => 'extra'])->assertNotFound();
        $this->post(route('drawings.line', $drawing->id))->assertNotFound();
        $this->delete(route('drawings.line.edit', [$drawing->id, $line->id]))->assertNotFound();
        $this->delete(route('drawings.drop', $drawing->id))->assertNotFound();
        $this->assertSame([1, 1, 0], [Drawing::count(), DrawingLine::count(), Difference::count()]);
    }

    /** A number of another project in the address or in a form leads nowhere. */
    public function test_nothing_of_another_project_gets_in(): void
    {
        $other = $this->makeProject('Körpü');
        $other->members()->attach($this->people['manager']);
        $foreign = $this->line('1', '10', more: ['name' => 'Beton'], project: $other);
        $drawing = $this->drawing();
        $theirs = $this->drawing('KM-1', $other);
        $line = $this->volume($drawing, 'Hidroizolyasiya', '150');
        $gap = $this->gap($line);
        $this->switchTo('manager');
        $this->post(route('drawings.line', $drawing->id), ['movqe' => $foreign->ref(), 'quantity' => '1', 'unit' => 'm²', 'form_key' => $this->key()])->assertNotFound();
        $this->post(route('drawings.line', $drawing->id), ['name' => 'Beton', 'site_id' => $foreign->site_id, 'quantity' => '1', 'unit' => 'm²', 'form_key' => $this->key()])->assertSessionHasErrors('site_id');
        $this->get(route('drawings.line.edit', [$theirs->id, $line->id]))->assertNotFound();
        $this->post(route('drawings.line.part', [$theirs->id, $line->id]))->assertSessionHas('warning', 'Bu həcm artıq silinib.');
        $this->post(route('gaps.link', [$this->project->id, $gap->ref]), ['movqe' => $foreign->ref(), 'way' => 'same', 'version' => $gap->mark()])->assertNotFound();
        // The same number of a difference in another project is no difference there.
        $this->get(route('gaps.show', [$other->id, $gap->ref]))->assertRedirect(route('check', $other->id))->assertSessionHas('warning');
        $this->assertNull($line->fresh()->estimate_line_id);
    }

    public function test_purchase_prices_stay_hidden_from_those_who_may_not_see_them(): void
    {
        $drawing = $this->drawing();
        $this->volume($drawing, $this->plaster, '520');
        $film = $this->volume($drawing, 'Hidroizolyasiya', '150');
        $this->decideGap($this->gap($film), 'clarify', ['cost' => '1234,56', 'due_on' => '2026-12-30'], 'estimator')->assertSessionHasNoErrors();
        $this->assertStringContainsString('1 914,56 AZN', $this->page('check', $this->project->id));
        // The manager writes a decision and a cost in it: the cost is not theirs to write, and what stands there stays.
        $this->decideGap($this->gap($film), 'clarify', ['cost' => '1', 'due_on' => '2027-01-10'])->assertSessionHasNoErrors();
        $this->assertSame(['1234.56', '1234.56'], Difference::orderBy('id')->pluck('cost')->all());
        $pages = [route('check', $this->project->id), route('gaps.show', [$this->project->id, $this->gap($film)->ref]), route('gaps.show', [$this->project->id, $this->gap($this->plaster)->ref]), route('drawings.show', $drawing->id), route('projects.show', $this->project->id), route('notices')];
        foreach ($pages as $url) {
            $page = $this->said($this->switchTo('manager')->get($url)->assertOk());
            foreach (['1 234,56', '1 914,56', '680,00', 'Ehtimal olunan xərc', 'ehtimal xərci'] as $secret) {
                $this->assertStringNotContainsString($secret, $page, $url);
            }
        }
        $this->assertSame(0, LogEntry::where('text', 'like', '%234%')->count());
        // When the question is about other numbers, the former cost says nothing any more.
        $film->update(['quantity' => '200']);
        $this->decideGap($this->gap($film), 'extra')->assertSessionHasNoErrors();
        $this->assertNull(Difference::latest('id')->first()->cost);
    }

    /** Whoever answers for a question is told of it, and it is settled by the next decision. */
    public function test_the_responsible_person_is_told(): void
    {
        $this->volume($this->drawing(), $this->plaster, '520');
        $this->decideGap($this->gap($this->plaster), 'clarify', ['due_on' => '2026-12-30'])->assertSessionHasNoErrors();
        $notice = Notice::where('notifiable_id', $this->people['estimator']->id)->where('type', 'difference')->sole();
        $this->assertSame('B01-001 Fasad suvağı. Smetada 480 m², cizgidə 520 m². Son tarix: 30.12.2026', str_replace("\u{00A0}", ' ', $notice->data['text']));
        $this->assertSame(1, Notice::where('type', 'difference')->count());
        $this->switchTo('estimator')->get(route('notices.open', $notice->id))->assertRedirect($url = route('gaps.show', [$this->project->id, 'd'.Difference::sole()->id]));
        $this->get($url)->assertRedirect(route('gaps.show', [$this->project->id, "s{$this->plaster->id}"]));
        $this->decideGap($this->gap($this->plaster), 'clarify', ['due_on' => '2026-12-31'])->assertSessionHasNoErrors();
        $this->assertSame(1, Notice::where('type', 'difference')->whereNull('read_at')->count());
        $this->decideGap($this->gap($this->plaster), 'included', [], 'estimator')->assertSessionHasNoErrors();
        $this->assertSame(0, Notice::where('type', 'difference')->whereNull('read_at')->count());
        // Only somebody who works in the project and may look at drawings can answer for it.
        foreach (['foreman', 'admin'] as $who) {
            $this->decideGap($this->gap($this->plaster), 'extra', ['responsible_id' => $this->people[$who]->id])->assertSessionHasErrors('responsible_id');
        }
    }

    public function test_pressing_twice_changes_nothing(): void
    {
        $key = $this->key();
        foreach ([1, 2] as $time) {
            $files = [$this->upload('AR-1.pdf', self::PDF), $this->upload('AR-2.pdf', self::PDF)];
            $this->switchTo('manager')->post(route('drawings', $this->project->id), ['files' => $files, 'kind' => 'spec', 'form_key' => $key])->assertSessionHasNoErrors();
        }
        $this->assertSame([2, 2], [Drawing::count(), count(Storage::disk('local')->allFiles())]);
        $drawing = Drawing::first();
        $form = ['movqe' => $this->plaster->ref(), 'quantity' => '520', 'unit' => 'm²', 'form_key' => $this->key()];
        $this->post(route('drawings.line', $drawing->id), $form)->assertSessionHas('success');
        $this->post(route('drawings.line', $drawing->id), $form)->assertSessionHas('warning');
        $renew = ['form_key' => $this->key()];
        foreach (['success', 'warning'] as $said) {
            $this->post(route('drawings.renew', $drawing->id), [...$renew, 'files' => [$this->upload('AR-1.pdf', self::PDF)]])->assertSessionHas($said);
        }
        $this->assertSame([3, 2], [Drawing::count(), DrawingLine::count()]);
        $gap = $this->gap($this->plaster);
        $this->decideGap($gap, 'included', ['comment' => 'Bəli'])->assertSessionHas('success');
        $this->decideGap($gap, 'included', ['comment' => 'Bəli'])->assertSessionHasNoErrors()->assertSessionHas('warning');
        $this->assertSame(1, Difference::count());
        $last = Drawing::latest('id')->first();
        $line = $last->lines()->sole();
        $edit = route('drawings.line.edit', [$last->id, $line->id]);
        $seen = $this->versionOf($edit, last: true);
        foreach ([1, 2] as $time) {
            $this->delete($edit, ['version' => $seen])->assertSessionHas('success', 'Həcm silindi.');
        }
        foreach ([1, 2] as $time) {
            $this->dropDrawing($last)->assertSessionHas('success');
        }
    }

    /** Somebody else has changed it while the page was open. */
    public function test_two_people_do_not_overwrite_each_other(): void
    {
        $drawing = $this->drawing();
        $line = $this->volume($drawing, $this->plaster, '520');
        $gap = $this->gap($this->plaster);
        [$one, $card] = [route('drawings.line.edit', [$drawing->id, $line->id]), route('drawings.edit', $drawing->id)];
        [$seen, $described] = [$this->versionOf($one), $this->versionOf($card)];
        $this->put($one, ['quantity' => '530', 'unit' => 'm²', 'version' => $seen])->assertSessionHasNoErrors();
        $this->put($one, ['quantity' => '540', 'unit' => 'm²', 'version' => $seen])->assertSessionHasErrors('project');
        $this->put($card, ['name' => 'AR-12', 'kind' => 'spec', 'version' => $described])->assertSessionHasNoErrors();
        $this->put($card, ['name' => 'AR-13', 'kind' => 'spec', 'version' => $described])->assertSessionHasErrors('project');
        $this->decideGap($gap, 'included')->assertSessionHasErrors(['project' => 'Siz baxarkən rəqəmlər dəyişib və ya başqa əməkdaş qərar yazıb. Səhifə yenilənib: yoxlayın və yenidən saxlayın.']);
        $this->assertSame([0, '530.0000', 'AR-12'], [Difference::count(), $line->fresh()->quantity, $drawing->fresh()->name]);
        // The line is gone altogether.
        $seen = $this->versionOf($one);
        $line->delete();
        $this->put($one, ['quantity' => '540', 'unit' => 'm²', 'version' => $seen])->assertSessionHas('warning', 'Bu həcm siz yazarkən silinib.');
        $this->decideGap($gap, 'included')->assertRedirect(route('check', $this->project->id))->assertSessionHas('warning');
        // A new version comes while a volume is being written into the former one.
        $this->meanwhile(fn () => Drawing::forceCreate(['project_id' => $this->project->id, 'first_id' => $drawing->id, 'version' => 2, 'kind' => 'drawing', 'name' => 'AR-12', 'user_id' => $this->people['estimator']->id, 'form_key' => $this->key()]));
        $this->post(route('drawings.line', $drawing->id), ['movqe' => $this->plaster->ref(), 'quantity' => '1', 'unit' => 'm²', 'form_key' => $this->key()])->assertSessionHasErrors(['project' => 'Bu sənədin daha yeni versiyası var. Dəyişikliyi orada edin.']);
    }

    /** The director sees the open questions before the offer goes out. They warn, but do not stop anybody. */
    public function test_open_questions_stand_on_the_offer(): void
    {
        $tender = $this->tender([], ['name' => 'Fasad suvağı']);
        $offer = $this->draftOffer($tender);
        $this->get(route('offers.show', $offer->id))->assertOk()->assertDontSee('Cizgi ilə yoxlama');
        $drawing = $this->drawing('AR-12 Dam planı', $tender);
        $line = $tender->estimates()->sole()->lines()->sole();
        $this->volume($drawing, $line, '140');
        $film = $this->volume($drawing, 'Hidroizolyasiya', '150');
        $page = $this->page('offers.show', $offer->id, 'director');
        foreach (['Cizgi ilə yoxlamada 2 açıq sual var.', 'Ehtimal olunan xərc: 680,00 AZN, 1 sualın xərci məlum deyil.', 'B01-001 Fasad suvağı: Smetada 100 m², cizgidə 140 m²', 'B01 Hidroizolyasiya: Smetada yoxdur, cizgidə 150 m²', 'Tam yoxlanılmayan sənəd: 1.'] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        $page = $this->page('offers.show', $offer->id, 'manager');
        $this->assertStringContainsString('2 açıq sual var', $page);
        $this->assertStringNotContainsString('Ehtimal olunan xərc', $page);
        $this->assertStringContainsString('2 açıq sual', $this->page('tenders.show', $tender->id));

        $this->decideGap($this->gap($line, $tender), 'extra', project: $tender)->assertSessionHasNoErrors();
        $this->decideGap($this->gap($film, $tender), 'customer', project: $tender)->assertSessionHasNoErrors();
        $this->post(route('drawings.read', $drawing->id), ['done' => '1'])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('Cizgi ilə yoxlama', $this->page('offers.show', $offer->id, 'director'));
        // Neither a decision nor a drawing changes the estimate or the offer.
        $this->assertSame('100.0000', $line->fresh()->quantity);
        $this->assertStringContainsString('Satış dəyəri 2 200,00 AZN', $this->page('offers.show', $offer->id, 'director'));
        // In a tender nothing is ordered yet.
        $this->assertStringNotContainsString('Material sifariş et', $this->said($this->switchTo('manager')->get(route('gaps.show', [$tender->id, "s{$line->id}"]))));
    }

    /** The question is answered, but the money is still to be spent, and no total of the estimate has it. */
    public function test_a_cost_that_the_price_includes_stays_next_to_the_profit(): void
    {
        $tender = $this->tender([], ['name' => 'Dam örtüyü']);
        $offer = $this->draftOffer($tender);
        $drawing = $this->drawing('AR-12 Dam planı', $tender);
        $film = $this->volume($drawing, 'Hidroizolyasiya', '100');
        $tape = $this->volume($drawing, 'Künc lenti', '40', ['unit' => 'm']);
        $sums = 'Plan maya dəyəri 1 700,00 AZN Plan mənfəəti 500,00 AZN';
        $known = 'Mövcud qiymətə daxil edilən, smetada olmayan xərc: 1 200,00 AZN. Maya dəyərinə daxil deyil. Onunla birlikdə plan mənfəəti: -700,00 AZN.';
        $unknown = 'Mövcud qiymətə daxil edilən 1 fərqin xərci məlum deyil';
        $this->decideGap($this->gap($film, $tender), 'included', ['cost' => '1200'], 'estimator', $tender)->assertSessionHasNoErrors();
        $page = $this->page('offers.show', $offer->id, 'director');
        $this->assertStringContainsString($sums, $page);
        $this->assertStringContainsString($known, $page);
        $this->assertStringNotContainsString($unknown, $page);
        // The manager does not see what it costs and cannot write it.
        $this->decideGap($this->gap($tape, $tender), 'included', project: $tender)->assertSessionHasNoErrors();
        $page = $this->page('offers.show', $offer->id, 'director');
        $this->assertStringContainsString($sums, $page);
        $this->assertStringContainsString("{$known} {$unknown}", $page);
        $this->assertStringNotContainsString('Mövcud qiymətə daxil edilən', $this->page('offers.show', $offer->id, 'manager'));
        // The customer pays for it separately: then it is no loss.
        $this->decideGap($this->gap($film, $tender), 'extra', ['cost' => '1200'], 'estimator', $tender)->assertSessionHasNoErrors();
        $page = $this->page('offers.show', $offer->id, 'director');
        $this->assertStringNotContainsString('1 200,00', $page);
        $this->assertStringContainsString($unknown, $page);

        // The same on the page of a project, for everyone who sees the profit there: 40 m² for 12 + 5.
        $this->volume($this->drawing(), $this->plaster, '520');
        $this->decideGap($this->gap($this->plaster), 'included')->assertSessionHasNoErrors();
        $this->people['finance']->forceFill(['can_view_costs' => true])->save();
        $link = '<a href="'.route('check', $this->project->id).'#qerar">';
        foreach (['director' => true, 'estimator' => true, 'finance' => false, 'pricer' => false] as $who => $mayOpen) {
            $page = $this->switchTo($who)->get(route('projects.show', $this->project->id))->assertOk();
            $this->assertStringContainsString('Plan mənfəəti 2 400,00 AZN Mövcud qiymətə daxil edilən, smetada olmayan xərc: 680,00 AZN. Maya dəyərinə daxil deyil. Onunla birlikdə plan mənfəəti: 1 720,00 AZN.', $this->said($page), $who);
            $this->assertSame($mayOpen, str_contains($page->getContent(), $link), $who);
        }
        foreach (['manager', 'buyer', 'foreman', 'storekeeper'] as $who) {
            $this->assertStringNotContainsString('Mövcud qiymətə daxil edilən', $this->page('projects.show', $this->project->id, $who), $who);
        }
    }

    /** What is over is only looked at: a closed project, and a tender that the customer has answered. */
    public function test_a_closed_project_and_a_decided_tender_are_only_read(): void
    {
        $tender = $this->tender();
        $line = $tender->estimates()->sole()->lines()->sole();
        $cases = [[$this->project, $this->plaster], [$tender, $line]];
        $made = [];
        foreach ($cases as [$project, $planned]) {
            $drawing = $this->drawing(project: $project);
            $volume = $this->volume($drawing, $planned, '7');
            $made[] = [$project, $drawing, $volume, $this->gap($planned, $project)];
        }
        $this->post(route('tenders.outcome', $tender->id), ['outcome' => 'lost', 'reason' => 'Qiymət', 'decided_on' => today()->format('Y-m-d')])->assertSessionHasNoErrors();
        $this->project->update(['status' => 'closed']);
        foreach ($made as [$project, $drawing, $volume, $gap]) {
            foreach ([['check', $project->id], ['drawings', $project->id], ['drawings.show', $drawing->id], ['gaps.show', [$project->id, $gap->ref]]] as [$route, $to]) {
                $page = $this->switchTo('manager')->get(route($route, $to))->assertOk()->getContent();
                $main = explode('<main>', $page)[1] ?? $page;
                $this->assertDoesNotMatchRegularExpression('/<form (?!class="filter")|Dəyiş<|əlavə et/', $main, $route);
            }
            $writes = [
                ['get', 'drawings.edit', $drawing->id], ['put', 'drawings.edit', $drawing->id], ['post', 'drawings.read', $drawing->id], ['get', 'drawings.renew', $drawing->id], ['post', 'drawings.renew', $drawing->id],
                ['get', 'drawings.line', $drawing->id], ['post', 'drawings.line', $drawing->id], ['put', 'drawings.line.edit', [$drawing->id, $volume->id]], ['delete', 'drawings.line.edit', [$drawing->id, $volume->id]], ['post', 'drawings.line.part', [$drawing->id, $volume->id]],
                ['get', 'drawings.table', $drawing->id], ['post', 'drawings.table', $drawing->id], ['get', 'drawings.table.excel', $drawing->id], ['delete', 'drawings.drop', $drawing->id], ['post', 'drawings', $project->id],
                ['post', 'gaps.show', [$project->id, $gap->ref]], ['post', 'gaps.convert', [$project->id, $gap->ref]], ['get', 'gaps.link', [$project->id, $gap->ref]], ['post', 'gaps.link', [$project->id, $gap->ref]],
            ];
            foreach ($writes as [$way, $route, $to]) {
                $this->{$way}(route($route, $to))->assertRedirect($project->fresh()->url())->assertSessionHas('warning');
            }
        }
        $this->assertSame([2, 2, 0], [Drawing::count(), DrawingLine::count(), Difference::count()]);
    }

    /** Between the page and the button the project may be closed. */
    public function test_a_project_closed_in_the_meantime_takes_nothing(): void
    {
        $drawing = $this->drawing();
        $this->volume($drawing, $this->plaster, '520');
        $gap = $this->gap($this->plaster);
        foreach ([
            fn () => $this->post(route('drawings.line', $drawing->id), ['movqe' => $this->plaster->ref(), 'quantity' => '1', 'unit' => 'm²', 'form_key' => $this->key()]),
            fn () => $this->decideGap($gap, 'extra'),
            fn () => $this->post(route('drawings', $this->project->id), ['files' => [$this->upload('KM.pdf', self::PDF)], 'kind' => 'drawing', 'form_key' => $this->key()]),
        ] as $work) {
            $this->meanwhile(fn () => Project::whereKey($this->project->id)->update(['status' => 'closed']));
            $work()->assertSessionHasErrors('project');
            $this->project->update(['status' => 'active']);
        }
        $this->assertSame([1, 1, 0, 1], [Drawing::count(), DrawingLine::count(), Difference::count(), count(Storage::disk('local')->allFiles())]);
    }

    /** A document is told by its content, and among several the wrong one is called by its name. */
    public function test_files_are_checked_one_by_one(): void
    {
        $url = route('drawings', $this->project->id);
        $send = fn (array $files, array $more = []) => $this->switchTo('manager')->post($url, ['files' => $files, 'kind' => 'drawing', 'form_key' => $this->key(), ...$more]);
        $send([$this->upload('AR-1.pdf', self::PDF), $this->upload('virus.pdf', '<?php echo 1;')])->assertSessionHasErrors(['files.1' => 'virus.pdf: yalnız PDF, DOCX, XLSX, DWG, JPG və PNG qəbul edilir. Köhnə .doc və .xls faylını Word və ya Excel-də açıb yeni formatda saxlayın.']);
        $this->assertSame([0, []], [Drawing::count(), Storage::disk('local')->allFiles()]);
        $send([])->assertSessionHasErrors(['files' => 'Fayl seçin.']);
        $send(array_map(fn (int $n) => $this->upload("{$n}.pdf", self::PDF), range(1, 11)))->assertSessionHasErrors(['files' => 'Bir dəfəyə ən çox 10 fayl əlavə etmək olar.']);
        $send([UploadedFile::fake()->create('AR-9.pdf', 60 * 1024)])->assertSessionHasErrors('files.0');
        $send([$this->upload('AR-1.pdf', self::PDF)], ['kind' => 'photo'])->assertSessionHasErrors('kind');
        $send([$this->upload('AR-1.pdf', self::PDF)], ['dated_on' => '0026-12-01'])->assertSessionHasErrors('dated_on');

        $send([$this->upload('AR_12_Dam planı.pdf', self::PDF), $this->upload('KM-3.dwg', 'AC1032'.str_repeat("\0", 20)), $this->picture('Plan.jpg')], ['dated_on' => '2026-12-01'])->assertSessionHasNoErrors()->assertRedirect($url)->assertSessionHas('success', '3 sənəd yükləndi. Hər birini açın və oradakı həcmləri yazın.');
        $this->assertSame(['AR 12 Dam planı', 'KM-3', 'Plan'], Drawing::orderBy('id')->pluck('name')->all());
        // The same name again is most likely a new version, and that has its own button.
        $send([$this->upload('ar 12 dam PLANI.pdf', self::PDF)])->assertSessionHasErrors('files');
        $send([$this->upload('Zirzəmi.pdf', self::PDF), $this->upload('zirzəmi.pdf', self::PDF)])->assertSessionHasErrors('files');
        $this->assertSame([3, 3], [Drawing::count(), count(Storage::disk('local')->allFiles())]);
    }

    /** What no form of this site sends must not break anything. */
    public function test_broken_input_is_refused(): void
    {
        $drawing = $this->drawing();
        $line = $this->volume($drawing, 'Boru', '5', ['unit' => 'm']);
        $gap = $this->gap($line);
        $this->switchTo('manager');
        foreach (['9999999999999999999', 'x', '1e9', '-1'] as $ref) {
            $this->get(route('drawings.line', [$drawing->id, 'movqe' => $ref]))->assertNotFound();
            $this->post(route('drawings.line', $drawing->id), ['movqe' => $ref, 'quantity' => '1', 'unit' => 'm', 'form_key' => $this->key()])->assertNotFound();
            $this->get(route('gaps.link', [$this->project->id, $gap->ref, 'movqe' => $ref]))->assertNotFound();
            $this->post(route('gaps.link', [$this->project->id, $gap->ref]), ['movqe' => $ref, 'way' => 'same', 'version' => $gap->mark()])->assertNotFound();
        }
        foreach (['s999999999', 'c999999999', 's999999999999999'] as $ref) {
            $this->get(route('gaps.show', [$this->project->id, $ref]))->assertRedirect(route('check', $this->project->id));
        }
        $this->get("/layihe/{$this->project->id}/ferq/x1")->assertNotFound();
        $this->post(route('drawings.line', $drawing->id), ['name' => 'A', 'site_id' => $line->site_id, 'unit' => 'm', 'quantity' => '99999999999', 'form_key' => $this->key()])->assertSessionHasErrors('quantity');
        $this->post(route('drawings.line', $drawing->id), ['name' => ['A'], 'form_key' => $this->key()])->assertStatus(400);
        foreach (['gaps.convert' => ['lines' => 'x'], 'gaps.link' => ['ticked' => [['1']]]] as $route => $form) {
            $this->post(route($route, [$this->project->id, $gap->ref]), $form)->assertStatus(400);
        }
        // A volume of another question, or no number at all.
        foreach ([['999999999'], ['x'], []] as $ticked) {
            $this->assertNotEmpty($this->linkGap($gap, $this->plaster, more: ['ticked' => $ticked])->baseResponse->getSession()->get('errors'));
        }
        $this->convertGap($gap, '1', '6')->assertSessionHasNoErrors();
        $this->assertSame([null, null], [$line->fresh()->estimate_line_id, $line->fresh()->factor]);
        foreach (['cost' => '-1', 'responsible_id' => '99999999999999999999', 'decision' => 'x', 'due_on' => '31.12.2026', 'comment' => str_repeat('a', 1001)] as $field => $value) {
            $this->decideGap($gap, 'extra', [$field => $value])->assertSessionHasErrors($field);
        }
        $this->get(route('check', [$this->project->id, 'hal' => ['x']]))->assertStatus(400);
        $this->get(route('check', [$this->project->id, 'hal' => 'x', 'aciq' => 'x', 'qerar' => '-5', 'sehife' => '99999999999999999999']))->assertOk();
        $this->assertSame([1, 0], [DrawingLine::count(), Difference::count()]);
    }
}
