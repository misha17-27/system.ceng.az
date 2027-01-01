<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\Guide;
use App\Support\Role;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class GuideController extends Controller
{
    public function show(Request $request, ?string $name = null): View
    {
        $user = $request->user();
        $own = Guide::own($user);
        $role = $name === null ? $own->first() ?? abort(404) : $this->role($user, $name);
        $isOwn = $own->contains($role);

        return view('guide', [
            'role' => $role, 'guide' => Guide::read($role), 'own' => $own, 'isOwn' => $isOwn,
            'helpers' => $isOwn ? Guide::helpers($user) : collect(), 'others' => $isOwn ? Guide::others($user) : collect(),
        ]);
    }

    public function pdf(Request $request, string $name): BinaryFileResponse
    {
        $role = $this->role($request->user(), $name);

        return $this->send(Guide::pdf($role), 'application/pdf', 'no-cache')->setContentDisposition('inline', "{$role->guide()}.pdf");
    }

    /** The address says which version of the picture it is, so the browser need not ask for it again. */
    public function picture(Request $request, string $name, int $number): BinaryFileResponse
    {
        return $this->send(Guide::picture($this->role($request->user(), $name), $number), 'image/png', 'max-age=2592000');
    }

    /** The instruction of somebody else's role does not exist for this person. */
    private function role(User $user, string $name): Role
    {
        return Guide::own($user)->concat(Guide::others($user))->first(fn (Role $role) => $role->guide() === $name) ?? abort(404);
    }

    private function send(string $file, string $type, string $keep): BinaryFileResponse
    {
        abort_unless(is_file($file), 404);

        return response()->file($file, ['Content-Type' => $type, 'Cache-Control' => $keep, 'X-Content-Type-Options' => 'nosniff'])->setPrivate();
    }
}
