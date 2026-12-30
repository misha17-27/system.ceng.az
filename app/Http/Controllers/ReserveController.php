<?php

namespace App\Http\Controllers;

use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequestLine;
use App\Models\Project;
use App\Models\StockMovement;
use App\Rules\Amount;
use App\Support\Notices;
use App\Support\Schedule\Warnings;
use App\Support\Supply\Items;
use App\Support\Supply\Kept;
use App\Support\Supply\Reserves;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Which building the general material in the store is for. */
class ReserveController extends Controller
{
    public function __construct(private Reserves $reserves) {}

    private function item(Request $request, Project $project, string $ref): EstimateLine|ExtraMaterial
    {
        $item = Items::find($project, $ref, $request->user());
        abort_unless($project->shares($item), 404);

        return $item;
    }

    /** What the person sees and is about to change. A building that was added in the meantime has nothing, and nobody has changed anything by that. */
    private static function mark(Project $project, Kept $kept): string
    {
        $parts = [];
        foreach ($project->sites as $site) {
            foreach (array_keys(StockMovement::OWNERS) as $owner) {
                $parts["{$site->id} {$owner}"] = $kept->aside($site->id, $owner);
            }
        }

        return seen(array_map(strval(...), array_filter($parts, fn (BigDecimal $quantity) => $quantity->isPositive())));
    }

    public function form(Request $request, int $id, string $item)
    {
        $project = $this->openProject($request, $id);
        $found = $this->item($request, $project, $item);
        Notices::seen($request->user(), "reserve:{$id}/{$found->ref()}");
        $kept = Kept::ofItem($found, $id);
        // The page of an unchecked material says itself why it cannot be put aside. Somebody else may be here because the last of it has gone while the form was open.
        if (! $found->isApproved() || ! $kept->stock->at('stock')->isPositive()) {
            return redirect()->route('stock.item', [$id, $item])->with($found->isApproved() ? ['warning' => 'Anbarda bu material qalmayıb, ayırmağa heç nə yoxdur.'] : []);
        }
        $rows = Reserves::queue($project, $found, $kept);
        $filled = $request->query('qrafik') !== null;

        return view('stock.reserve', [
            'project' => $project, 'item' => $found, 'kept' => $kept, 'rows' => $rows, 'version' => self::mark($project, $kept),
            'warning' => Warnings::ofReserve($project, $found->ref(), $rows->flatMap(fn (object $row) => $row->needs)),
            'wanted' => $filled ? Reserves::bySchedule($rows, $kept) : null, 'fills' => ! $filled && $kept->free()->isPositive() && $rows->contains(fn (object $row) => $row->lacks->isPositive()),
            'owners' => array_filter(StockMovement::OWNERS, fn (string $owner) => $kept->stock->at('stock', $owner)->isPositive(), ARRAY_FILTER_USE_KEY),
        ]);
    }

    public function store(Request $request, int $id, string $item)
    {
        $project = $this->openProject($request, $id);
        $found = $this->item($request, $project, $item);
        $data = $request->validate(['kept' => 'required|array', 'reason' => 'nullable|string|max:300', 'form_key' => 'required|uuid']);
        $isChanged = $this->reserves->setAside($project, $found, $this->wanted($project, $data['kept']), $data['reason'] ?? null, $data['form_key'], function (Kept $kept) use ($request, $project) {
            if ($request->input('version') !== self::mark($project, $kept)) {
                throw ValidationException::withMessages(['project' => 'Siz yazarkən rezerv dəyişib. Yeni rəqəmlər cədvəldədir, sizin yazdıqlarınız xanalarda qalıb: yoxlayın və yenidən saxlayın.']);
            }
        });

        return redirect()->route('stock.item', [$id, $item])->with(...$isChanged ? ['success', 'Rezerv saxlanıldı.'] : ['warning', 'Heç nə dəyişməyib.']);
    }

    /** @return array<string, array<int, BigDecimal>> by owner and building. An empty box means that nothing is put aside */
    private function wanted(Project $project, array $input): array
    {
        [$wanted, $problems] = [[], []];
        foreach (array_intersect_key($input, StockMovement::OWNERS) as $owner => $sites) {
            foreach ($project->sites as $site) {
                if (! array_key_exists($site->id, is_array($sites) ? $sites : [])) {
                    continue;
                }
                $typed = trim((string) $sites[$site->id]);
                $problems["kept.{$owner}.{$site->id}"] = $typed === '' ? null : (new Amount(allowZero: true))->problem($typed);
                $wanted[$owner][$site->id] = $typed === '' ? BigDecimal::zero() : Amount::parse($typed);
            }
        }
        if ($problems = array_filter($problems)) {
            throw ValidationException::withMessages($problems);
        }

        return $wanted;
    }

    /** Something still lies in the store for a request, and nobody needs it there any more. */
    public function release(Request $request, int $line)
    {
        $found = MaterialRequestLine::with(['request.project', ...MaterialRequestLine::ITEM])
            ->whereHas('request', fn (Builder $query) => $query->where('status', '!=', 'draft')->whereIn('project_id', $request->user()->visibleProjects()->select('projects.id')))->findOrFail($line);
        $project = $this->mustBeOpen($found->request->project);
        // A second press, or a colleague was first: the page does not have this question any more, so the answer cannot stand beside it.
        if (! Kept::ofLines([$line]) || ! $kept = $this->reserves->letGo($found, $this->reason($request, "free{$line}"))) {
            return redirect()->route('stock.item', [$project->id, $found->ref()])->with('warning', "{$found->request->title()} üçün anbarda artıq heç nə ayrılmayıb.");
        }

        // What was put aside for the building before goes back there, and so not all of it is free now.
        return redirect()->route('stock.item', [$project->id, $found->ref()])->with('success', "{$found->request->title()} üçün ayrılmış material sərbəst buraxıldı. {$kept->told($project, isShared: $project->shares($found->item()))}");
    }
}
