<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PicksItems;
use App\Http\Controllers\Concerns\TakesFiles;
use App\Models\Approval;
use App\Models\ApprovalItem;
use App\Models\ApprovalOption;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\User;
use App\Rules\Amount;
use App\Support\Approval\ApprovalRules;
use App\Support\Approval\Approvals;
use App\Support\Approval\ApprovalSheet;
use App\Support\Approval\Clearance;
use App\Support\Change\Source;
use App\Support\Notices;
use App\Support\Supply\Items;
use App\Support\Supply\Supply;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** What the customer is asked about materials, on the side of the company. The customer answers in CabinetApprovalController. */
class ApprovalController extends Controller
{
    use PicksItems, TakesFiles;

    /** Pages of a signed paper. */
    private const PAPERS = 5;

    /** So much of what still has to be asked about stands above the questions at a time. */
    private const LACKING = 20;

    public function __construct(private Approvals $approvals) {}

    public function index(Request $request, int $id)
    {
        $project = $this->project($request, $id);
        $edits = $request->user()->editsApprovals();

        return view('approvals.index', [
            'project' => $project, 'edits' => $edits && ! $project->isClosed(), 'sets' => $request->user()->sendsApprovals(),
            'lacking' => $this->paged($edits && ! $project->isClosed() ? Clearance::lacking($project) : collect(), 'sorgusuz', self::LACKING)->fragment('sorgusuz'),
            'approvals' => Approval::visibleTo($request->user())->where('project_id', $id)->newest(sent: ! $edits)->with(['options', 'items.site', ...self::items()])->inOrder()->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString()->fragment('sorgular'),
            'isRuled' => $project->approvalRules()->exists(), 'lost' => $project->isClosed() ? collect() : ApprovalRules::lost($project), 'people' => $project->representatives(),
        ]);
    }

    /** @return list<string> */
    private static function items(): array
    {
        return array_map(fn (string $name) => "items.{$name}", ApprovalItem::ITEM);
    }

    private function find(Request $request, int $id): Approval
    {
        return Approval::visibleTo($request->user())->with(['project', 'user', 'sender', 'viewer', 'decider', 'attachments', 'options.attachments', 'items.site', ...self::items()])->findOrFail($id);
    }

    /** Several people prepare it: what one of them has seen, texts, quantities and files, is what is saved or sent. */
    private static function mark(Approval $approval): string
    {
        return self::version(Approval::with(['options.attachments', 'items'])->findOrFail($approval->id));
    }

    public function show(Request $request, int $id)
    {
        $approval = $this->find($request, $id);
        [$user, $project] = [$request->user(), $approval->project];
        Notices::seen($user, "approval:{$id}");
        $isOpen = ! $project->isClosed();
        $isGoingOn = $isOpen && ($approval->isInside() || $approval->isWaiting());
        $need = $isGoingOn ? Approvals::needOf($project, $approval->items->map(fn (ApprovalItem $row) => $row->item())->toBase()) : null;
        $versions = Approval::visibleTo($user)->where('project_id', $project->id)->where('number', $approval->number)->with(['options', 'decider'])->orderByDesc('version')->get();

        return view('approvals.show', [
            'approval' => $approval, 'project' => $project, 'versions' => $versions, 'isLast' => $versions->first()->is($approval),
            'edits' => $isOpen && $approval->canBeEditedBy($user), 'sends' => $isOpen && $user->sendsApprovals(), 'renews' => $isOpen && $user->editsApprovals(),
            'way' => Source::on($project, $user, fn () => Source::approval($approval)),
            'prices' => $user->seesAgreedPrices(), 'people' => $project->representatives(), 'papers' => self::PAPERS,
            'use' => $approval->status === 'approved' ? Clearance::usage($project, collect([$approval]))[$id] : null, 'already' => $isGoingOn ? Clearance::already($approval) : null,
            // An answer on the last day would come too late for the work.
            'need' => $need && $approval->decide_by->isAfter($need->decideBy()) ? $need : null,
            'version' => $approval->isInside() ? self::mark($approval) : null,
        ]);
    }

    /** First what it is about. If that has been asked already, it goes on there. */
    public function create(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        $page = ['title' => 'Yeni təsdiq sorğusu', 'back' => route('approvals', $id), 'backText' => 'Sifarişçinin təsdiqi', 'fields' => 'approvals.fields', 'button' => 'Davam et', 'approval' => new Approval(['decide_by' => Approvals::deadline(null)]), 'product' => new ApprovalOption];
        $item = ($ref = $this->word($request, 'movqe')) === '' ? null : Items::find($project, $ref, $request->user());
        if (! $item) {
            return $this->pick($request, $project, [...$page, 'quantity' => null, 'rows' => collect()]);
        }
        if ($taken = Approvals::taken($project, [$item])[$item->ref()] ?? null) {
            return redirect()->route('approvals.show', $taken->id)->with('warning', $taken->status === 'draft' || $taken->status === 'check' || $taken->isWaiting()
                ? 'Bu material üzrə sorğu artıq var.' : 'Bu material üzrə sorğu artıq var. Başqa məhsul və ya miqdar lazımdırsa, yeni versiya hazırlayın.');
        }
        $rows = $this->offered($request, $project, $item);
        $need = Approvals::needOf($project, collect([$item])->concat($rows->where('on', true)->pluck('item')));

        return $this->pick($request, $project, [
            ...$page, 'quantity' => self::wanted($project, collect([$item]))[$item->ref()], 'rows' => $rows,
            'approval' => new Approval(['decide_by' => Approvals::deadline($need), 'effect' => $need ? '“'.Str::limit($need->work->task->titleBeside($need->item()->site_id), 200)."” işi: material {$need->neededOn()->format('d.m.Y')} tarixinə sahədə olmalıdır" : null]),
            'product' => new ApprovalOption(['name' => $item->name, 'spec' => $item instanceof EstimateLine ? $item->spec : null]),
        ]);
    }

    /**
     * The same material of the other buildings: one answer is enough for all of them. Whatever is described in other words is not ticked by itself.
     *
     * @return Collection<int, object{item: EstimateLine|ExtraMaterial, on: bool, quantity: string}>
     */
    private function offered(Request $request, Project $project, EstimateLine|ExtraMaterial $item, ?int $exceptNumber = null): Collection
    {
        $others = Items::alike($project, $item, $request->user());
        $taken = Approvals::taken($project, $others, $exceptNumber);
        $others = $others->reject(fn (EstimateLine|ExtraMaterial $other) => isset($taken[$other->ref()]));
        $quantities = self::wanted($project, $others);
        $spec = fn (EstimateLine|ExtraMaterial $one) => $one instanceof EstimateLine ? Text::plain($one->spec) : '';

        return $others->map(fn (EstimateLine|ExtraMaterial $other) => (object) ['item' => $other, 'on' => $spec($other) === $spec($item), 'quantity' => $quantities[$other->ref()]])->values();
    }

    /**
     * How much there will be altogether: what the estimate has, and outside of it what has been asked for.
     *
     * @param  Collection<int, EstimateLine|ExtraMaterial>  $items
     * @return array<string, string> by position
     */
    private static function wanted(Project $project, Collection $items): array
    {
        $needs = $items->isEmpty() ? [] : Supply::needs($project, $items);

        return $items->mapWithKeys(function (EstimateLine|ExtraMaterial $item) use ($needs) {
            $need = $needs[$item->ref()];
            $all = BigDecimal::max($need->total() ?? 0, $need->provided()->plus($need->asked()));

            return [$item->ref() => $all->isPositive() ? box($all) : ''];
        })->all();
    }

    /** @return array{array<string, mixed>, array<string, string>} rules and texts of the product itself */
    public static function productRules(): array
    {
        return [[
            'product' => 'nullable|string|max:300', 'brand' => 'nullable|string|max:150', 'model' => 'nullable|string|max:150', 'spec' => 'nullable|string|max:1000',
            'colour' => 'nullable|string|max:100', 'size' => 'nullable|string|max:100', 'agreed_price' => ['nullable', new Amount],
        ], []];
    }

    /**
     * @param  array<string, mixed>  $data  checked by productRules()
     * @param  string  $material  its name, for a product that has none of its own
     * @param  User  $user  whoever does not see the agreed price does not wipe it out either
     */
    public static function product(array $data, string $material, User $user): array
    {
        return [
            'name' => $data['product'] ?? $material, ...array_map(fn (string $name) => $data[$name] ?? null, array_combine($names = ['brand', 'model', 'spec', 'colour', 'size'], $names)),
            ...$user->seesAgreedPrices() ? ['price' => isset($data['agreed_price']) ? (string) Amount::parse($data['agreed_price']) : null] : [],
        ];
    }

    /** @return array{array<string, mixed>, array<string, string>} */
    private static function rules(): array
    {
        [$rules, $texts] = self::productRules();

        return [
            [...$rules, 'quantity' => ['required', new Amount], 'lines' => 'array', 'decide_by' => 'required|'.self::DAY.'|after_or_equal:today', 'effect' => 'nullable|string|max:300', 'note' => 'nullable|string|max:1000'],
            [...$texts, 'quantity.required' => 'Bu mövqe üçün cəmi nə qədər lazımdır? Yazın.', 'decide_by.required' => 'Qərar hansı günə qədər lazımdır? Yazın.', 'decide_by.after_or_equal' => 'Bu tarix keçib. Bugünkü və ya sonrakı tarixi seçin, sifarişçiyə vaxt qalsın.'],
        ];
    }

    /**
     * The other buildings that are ticked, each with its quantity.
     *
     * @return list<array{EstimateLine|ExtraMaterial, string}>
     */
    private function ticked(Request $request, Project $project): array
    {
        $positions = $problems = [];
        foreach ($request->input('lines', []) as $ref => $line) {
            if (! is_array($line) || empty($line['on'])) {
                continue;
            }
            $problems["lines.{$ref}.quantity"] = (new Amount)->problem($line['quantity'] ?? null);
            $positions[] = [Items::find($project, (string) $ref, $request->user()), (string) Amount::parse($line['quantity'] ?? null)];
        }
        if ($problems = array_filter($problems)) {
            throw ValidationException::withMessages($problems);
        }

        return $positions;
    }

    public function store(Request $request, int $id)
    {
        $project = $this->openProject($request, $id);
        [$rules, $texts] = self::rules();
        [$item, $data] = $this->chosen($request, $project, [...$rules, 'form_key' => 'required|uuid'], $texts);
        $approval = $this->approvals->ask($project, $request->user(), [...self::about($data), 'form_key' => $data['form_key']], [[$item, (string) Amount::parse($data['quantity'])], ...$this->ticked($request, $project)], self::product($data, is_array($item) ? $item['name'] : $item->name, $request->user()));

        return redirect()->route('approvals.show', $approval->id)->with(...$approval->wasRecentlyCreated
            ? ['success', 'Yazıldı. İndi məhsulun fotosunu və ya sənədini əlavə edin, sonra göndərin.'] : ['warning', 'Bu sorğu artıq yazılıb, təkrar yazılmadı.']);
    }

    private static function about(array $data): array
    {
        return ['decide_by' => $data['decide_by'], 'effect' => $data['effect'] ?? null, 'note' => $data['note'] ?? null];
    }

    private function editable(Request $request, int $id): Approval
    {
        $approval = $this->find($request, $id);
        $this->mustBeOpen($approval->project);
        if (! $approval->canBeEditedBy($request->user())) {
            throw new HttpResponseException(redirect()->route('approvals.show', $id)->with('warning', 'Sorğunun vəziyyəti: '.Approval::STATUSES[$approval->status].'. Onu indi dəyişmək olmaz.'));
        }

        return $approval;
    }

    public function edit(Request $request, int $id)
    {
        $approval = $this->editable($request, $id);
        $rows = $approval->items->map(fn (ApprovalItem $row) => (object) ['item' => $row->item(), 'on' => true, 'quantity' => box($row->quantity)]);
        $first = $rows->shift();
        $mine = $rows->map(fn (object $row) => $row->item->ref())->all();
        $others = $this->offered($request, $approval->project, $first->item, $approval->number)->reject(fn (object $row) => in_array($row->item->ref(), $mine, true))->each(fn (object $row) => $row->on = false);

        return view('approvals.edit', [
            'approval' => $approval, 'project' => $approval->project, 'item' => $first->item, 'product' => $approval->options->first(), 'quantity' => $first->quantity,
            'rows' => $rows->concat($others)->values(), 'version' => self::mark($approval),
        ]);
    }

    public function update(Request $request, int $id)
    {
        $approval = $this->editable($request, $id);
        $data = $request->validate(...self::rules());
        $positions = [[$approval->items->first()->item(), (string) Amount::parse($data['quantity'])], ...$this->ticked($request, $approval->project)];
        $this->approvals->change($approval, $request->user(), self::about($data), $positions, self::product($data, $positions[0][0]->name, $request->user()), fn () => self::mustBeSeen($request, $approval, 'Sizin yazdıqlarınız aşağıda qalıb: yoxlayın və yenidən saxlayın.'));

        return redirect()->route('approvals.show', $id)->with('success', 'Saxlanıldı.');
    }

    public static function mustBeSeen(Request $request, Approval $approval, string $then): void
    {
        if ($request->input('version') !== self::mark($approval)) {
            throw ValidationException::withMessages(['project' => "Bu arada başqa əməkdaş sorğunu dəyişib. {$then}"]);
        }
    }

    public function destroy(Request $request, int $id, int $line)
    {
        $this->openProject($request, $id);
        // Pressing the button twice is no mistake.
        if ($approval = Approval::visibleTo($request->user())->with('project')->where('project_id', $id)->find($line)) {
            $this->approvals->drop($approval, $request->user(), fn () => self::mustBeSeen($request, $approval, 'Yoxlayın, sonra silin.'));
        }

        return redirect()->route('approvals', $id)->with('success', 'Qaralama silindi.');
    }

    public function handIn(Request $request, int $id)
    {
        $this->approvals->handIn($this->editable($request, $id), $request->user());

        return redirect()->route('approvals.show', $id)->with('success', 'Layihə rəhbərinə verildi. O, yoxlayıb sifarişçiyə göndərəcək.');
    }

    public function giveBack(Request $request, int $id)
    {
        $approval = $this->editable($request, $id);
        $this->approvals->giveBack($approval, $this->reason($request, 'geri'));

        return redirect()->route('approvals.show', $id)->with('success', 'Düzəlişə qaytarıldı.');
    }

    public function send(Request $request, int $id)
    {
        $approval = $this->find($request, $id);
        $this->mustBeOpen($approval->project);
        $this->approvals->send($approval, $request->user(), fn () => self::mustBeSeen($request, $approval, 'Yoxlayın və yenidən göndərin.'));

        return redirect()->route('approvals.show', $id)->with('success', 'Sifarişçiyə göndərildi. Cavab gələndə sizə bildiriş gələcək.');
    }

    /** Some customers sign on paper. Whoever writes it down here adds the paper. */
    public function paper(Request $request, int $id)
    {
        $approval = $this->find($request, $id);
        $this->mustBeOpen($approval->project);
        $done = $this->inBag('kagiz', function () use ($request, $approval) {
            [$rules, $texts] = $this->fileRules($request, self::PAPERS, 10);
            $data = $request->validate([
                ...$rules, 'answer' => ['required', Rule::in(array_keys(Approval::ANSWERS))], 'option' => 'nullable|integer', 'decided_name' => 'required|string|max:150',
                'decided_on' => 'required|'.self::DAY.'|before_or_equal:today', 'comment' => 'nullable|string|max:1000|required_unless:answer,approved',
            ], [
                ...$texts, 'files.required' => 'Sifarişçinin imzaladığı sənədi əlavə edin.', 'answer.required' => 'Sifarişçinin qərarını seçin.', 'decided_name.required' => 'Sənədi kim imzalayıb? Yazın.',
                'decided_on.required' => 'Nə vaxt imzalanıb? Tarixi yazın.', 'decided_on.before_or_equal' => 'Bu tarix hələ gəlməyib.', 'comment.required_unless' => 'Sifarişçi nəyi istəmir və ya nəyi dəyişmək istəyir? Yazın.',
            ]);
            $option = $approval->options->count() === 1 ? $approval->options->first()->id : (int) ($data['option'] ?? 0);

            return $this->approvals->answer($approval, $request->user(), $data['answer'], $option, $data['comment'] ?? null, ['decided_name' => $data['decided_name'], 'decided_on' => $data['decided_on']], $data['files']);
        });

        return redirect()->route('approvals.show', $id)->with(...$done ? ['success', 'Sifarişçinin qərarı yazıldı.'] : ['warning', 'Bu qərar artıq yazılıb, təkrar yazılmadı.']);
    }

    public function cancel(Request $request, int $id)
    {
        $approval = $this->find($request, $id);
        $this->mustBeOpen($approval->project);
        $reason = $this->reason($request, 'legv');
        $this->inBag('legv', fn () => $this->approvals->cancel($approval, $reason, $request->input('version')));

        return redirect()->route('approvals.show', $id)->with('success', 'Sorğu ləğv edildi. O, tarixçədə qalır.');
    }

    public function renew(Request $request, int $id)
    {
        $approval = $this->find($request, $id);
        $this->mustBeOpen($approval->project);
        $next = $this->approvals->renew($approval, $request->user());

        return redirect()->route($next->canBeEditedBy($request->user()) ? 'approvals.edit' : 'approvals.show', $next->id)->with(...$next->wasRecentlyCreated
            ? ['success', "Versiya {$next->version} hazırdır. Dəyişiklikləri yazın və saxlayın."] : ['warning', "Versiya {$next->version} artıq hazırlanır. Burada davam edin."]);
    }

    public function excel(Request $request, int $id)
    {
        $sheet = new ApprovalSheet($this->project($request, $id), $request->user());
        $table = $sheet->table();

        return response()->streamDownload(fn () => $table->save('php://output'), $sheet->filename(), ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** For a customer who wants a paper, and for a PDF. */
    public function print(Request $request, int $id)
    {
        return view('approvals.print', ['approval' => $approval = $this->find($request, $id), 'project' => $approval->project->load(['customer', 'contract']), 'prices' => $request->user()->seesAgreedPrices(), 'isReplaced' => Clearance::isReplaced($approval), 'already' => $approval->isInside() || $approval->isWaiting() ? Clearance::already($approval) : null]);
    }
}
