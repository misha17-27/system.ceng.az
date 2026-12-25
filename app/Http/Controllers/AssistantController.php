<?php

namespace App\Http\Controllers;

use App\Models\AssistantKey;
use App\Support\Assistant\AssistantProgram;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The page where a person connects Claude to the system: with a key of their own, which is shown once. */
class AssistantController extends Controller
{
    /** Keys that do not work any more are shown too, the newest of them. There are always fewer that do, see AssistantKey::MOST. */
    private const SHOWN = 20;

    public function index(Request $request)
    {
        // First those that work: each of them must have its button.
        $keys = $request->user()->assistantKeys()->orderByRaw('case when revoked_at is null and expires_at > ? then 0 else 1 end', [now()])->orderByDesc('id')->limit(self::SHOWN)->get();

        return view('assistant.index', compact('keys'));
    }

    public function store(Request $request)
    {
        $data = $request->validate(
            ['name' => 'required|string|max:60', 'months' => ['required', Rule::in(array_keys(AssistantKey::TERMS))], 'form_key' => 'required|uuid'],
            ['name.required' => 'Açarı harada işlədəcəyinizi yazın, məsələn: iş kompüteri.'],
        );
        $key = AssistantKey::issue($request->user(), $data);
        if (! $key->isWorking()) {
            return redirect()->route('assistant')->with('warning', 'Bu açar artıq söndürülüb. Lazımdırsa, yenisini yaradın.');
        }

        return response()->view('assistant.issued', ['key' => $key, 'text' => AssistantKey::text($request->user(), $data)])->header('Cache-Control', 'no-store');
    }

    public function drop(Request $request, int $id)
    {
        $key = $request->user()->assistantKeys()->findOrFail($id);
        if ($request->user()->assistantKeys()->working()->whereKey($id)->update(['revoked_at' => now()])) {
            journal("Səsli köməkçinin açarı söndürüldü: {$key->name}");
        }

        return $this->toPart(route('assistant'), 'acarlar')->with('success', "Açar söndürüldü: {$key->name}.");
    }

    /** What Claude on a computer needs to reach this system. */
    public function program()
    {
        return response(AssistantProgram::pack(url('/')), 200, ['Content-Type' => 'application/zip', 'Content-Disposition' => 'attachment; filename="'.AssistantProgram::FILE.'"', 'X-Content-Type-Options' => 'nosniff']);
    }
}
