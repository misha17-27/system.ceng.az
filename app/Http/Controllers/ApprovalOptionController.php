<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\TakesFiles;
use App\Models\Approval;
use App\Models\ApprovalOption;
use App\Models\Attachment;
use App\Support\Approval\Approvals;
use App\Support\Photo;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** The products of one question: what the customer may choose instead of the first one, and the photos and papers of each. */
class ApprovalOptionController extends Controller
{
    use TakesFiles;

    public function __construct(private Approvals $approvals) {}

    private function find(Request $request, int $id): Approval
    {
        $approval = Approval::visibleTo($request->user())->with(['project', 'options', 'items.estimateLine', 'items.extraMaterial'])->findOrFail($id);
        $this->mustBeOpen($approval->project);
        if (! $approval->canBeEditedBy($request->user())) {
            throw new HttpResponseException(redirect()->route('approvals.show', $id)->with('warning', 'Sorğunun vəziyyəti: '.Approval::STATUSES[$approval->status].'. Onu indi dəyişmək olmaz.'));
        }

        return $approval;
    }

    public function create(Request $request, int $id)
    {
        return $this->form($this->find($request, $id), new ApprovalOption);
    }

    public function edit(Request $request, int $id, int $line)
    {
        $approval = $this->find($request, $id);

        return $this->form($approval, $approval->options->find($line) ?? abort(404));
    }

    /** What the estimate calls it, for a product that has no name of its own. */
    private static function material(Approval $approval): string
    {
        return $approval->items->first()->item()->name;
    }

    private function form(Approval $approval, ApprovalOption $option)
    {
        return view('approvals.option', ['approval' => $approval, 'project' => $approval->project, 'product' => $option, 'version' => self::version($option)]);
    }

    public function store(Request $request, int $id)
    {
        $approval = $this->find($request, $id);
        [$rules, $texts] = ApprovalController::productRules();
        $data = $request->validate([...$rules, 'form_key' => 'required|uuid'], $texts);
        $option = $this->approvals->saveOption($approval, $request->user(), null, [...ApprovalController::product($data, self::material($approval), $request->user()), 'form_key' => $data['form_key']]);

        return $this->toPart(route('approvals.show', $id), "variant{$option->id}")->with(...$option->wasRecentlyCreated ? ['success', 'Variant əlavə edildi. İndi fotosunu və ya sənədini əlavə edin.'] : ['warning', 'Bu variant artıq əlavə edilib.']);
    }

    public function update(Request $request, int $id, int $line)
    {
        $approval = $this->find($request, $id);
        $option = $approval->options->find($line) ?? abort(404);
        $data = ApprovalController::product($request->validate(...ApprovalController::productRules()), self::material($approval), $request->user());
        $this->approvals->saveOption($approval, $request->user(), $option, $data, fn () => $this->guardVersion($request, $option->refresh(), $data));

        return $this->toPart(route('approvals.show', $id), "variant{$line}")->with('success', 'Saxlanıldı.');
    }

    public function destroy(Request $request, int $id, int $line)
    {
        $approval = $this->find($request, $id);
        // Pressing the button twice is no mistake.
        if ($option = $approval->options->find($line)) {
            $this->approvals->dropOption($approval, $request->user(), $option, fn () => ApprovalController::mustBeSeen($request, $approval, 'Yoxlayın, sonra silin.'));
        }

        return redirect()->route('approvals.show', $id)->with('success', 'Variant silindi.');
    }

    /** Photos and papers in one box: people do not tell them apart. Photos are made small, and lose what the phone has hidden in them. */
    public function attach(Request $request, int $id, int $line)
    {
        $approval = $this->find($request, $id);
        $option = $approval->options->find($line) ?? abort(404);
        $added = $this->inBag($bag = "variant{$line}", function () use ($request, $approval, $option) {
            [$photos, $papers] = collect($request->validate(...$this->fileRules($request, ApprovalOption::FILES, 10))['files'])
                ->partition(fn (UploadedFile $file) => in_array(Attachment::kind($file->getRealPath()), ['jpg', 'png'], true));

            return $this->approvals->attach($approval, $request->user(), $option, $photos->map(fn (UploadedFile $file) => self::photo($file, $option))->values()->all(), $papers->values()->all());
        });

        return $this->toPart(route('approvals.show', $id), $bag)->with(...$added ? ['success', $added === 1 ? 'Fayl əlavə edildi.' : "{$added} fayl əlavə edildi."] : ['warning', 'Bu fayl artıq əlavə edilib.']);
    }

    /**
     * The customer reads the name of the product and not that of the file. A name with a slash in it could not be saved by the browser.
     *
     * @return array{name: string, content: string}
     */
    private static function photo(UploadedFile $file, ApprovalOption $option): array
    {
        // Large photos take a second or two each; this happens before the project is locked.
        set_time_limit(60);
        $content = Photo::shrink($file->getRealPath()) ?? throw ValidationException::withMessages(['files' => "«{$file->getClientOriginalName()}» açılmır. Başqa foto seçin."]);

        return ['name' => mb_substr(strtr($option->label(), '/\\', '--'), 0, 190).'.jpg', 'content' => $content];
    }

    public function detach(Request $request, int $id, int $line)
    {
        $approval = $this->find($request, $id);
        $file = Attachment::where('attachable_type', 'approval_option')->whereIn('attachable_id', $approval->options->modelKeys())->find($line);
        if ($file) {
            $this->approvals->detach($approval, $request->user(), $file);
        }

        return $this->toPart(route('approvals.show', $id), $file ? "variant{$file->attachable_id}" : 'mehsul')->with('success', 'Fayl silindi.');
    }
}
