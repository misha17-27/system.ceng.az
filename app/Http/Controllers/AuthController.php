<?php

namespace App\Http\Controllers;

use App\Models\LogEntry;
use App\Models\User;
use App\Support\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;

class AuthController extends Controller
{
    private const ATTEMPTS = 5;

    private const LOCK_SECONDS = 15 * 60;

    /** First run on a local machine: the person at the keyboard becomes the director. */
    private function setupOpen(Request $request): bool
    {
        return app()->environment('local', 'testing') && in_array($request->ip(), ['127.0.0.1', '::1'], true) && User::query()->doesntExist();
    }

    public function setup(Request $request)
    {
        abort_unless($this->setupOpen($request), 404);

        return view('setup');
    }

    public function finishSetup(Request $request)
    {
        abort_unless($this->setupOpen($request), 404);
        $data = $request->validate([
            'full_name' => 'required|string|max:150',
            'username' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/'],
            'password' => ['required', Password::defaults()],
        ]);
        $user = DB::transaction(function () use ($data) {
            $user = new User(['full_name' => $data['full_name'], 'username' => mb_strtolower($data['username'])]);
            $user->password = $data['password'];
            $user->save();
            $user->setRoles([Role::Director->value]);

            return $user;
        });
        Auth::login($user);
        $request->session()->regenerate();
        journal('Sistem quraşdırıldı');

        return redirect()->route('home');
    }

    public function form(Request $request)
    {
        return $this->setupOpen($request) ? redirect()->route('setup') : view('login');
    }

    public function login(Request $request)
    {
        $data = $request->validate(['username' => 'required|string|max:100', 'password' => 'required|string|max:200']);
        $username = mb_strtolower(trim($data['username']));
        $key = User::attempts($username);
        $error = 'İstifadəçi adı və ya parol yanlışdır.';
        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS)) {
            $error = 'Çox sayda səhv cəhd oldu. 15 dəqiqə sonra yenidən yoxlayın.';
        } elseif (Auth::attempt(['username' => $username, 'password' => $data['password'], 'is_active' => true])) {
            RateLimiter::clear($key);
            $request->session()->regenerate();
            // For the card of the customer. The staff is not watched like that.
            if ($request->user()->hasRole(Role::Customer)) {
                journal(LogEntry::SIGNED_IN);
            }

            return redirect()->intended(route('home'));
        } else {
            RateLimiter::hit($key, self::LOCK_SECONDS);
            // Every wrong name leaves two lines, and they would go only when the same name is tried again.
            DB::table('cache')->where('expiration', '<=', now()->getTimestamp())->delete();
        }

        return back()->withInput(['username' => $username])->withErrors(['username' => $error]);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function password()
    {
        return view('password');
    }

    public function savePassword(Request $request)
    {
        $data = $request->validate([
            'current_password' => 'required|current_password',
            'password' => ['required', 'confirmed', 'different:current_password', Password::defaults()],
        ]);
        $user = $request->user();
        $isNew = $user->must_change_password;
        $user->password = $data['password'];
        $user->must_change_password = false;
        $user->save();
        $dropped = $user->dropAssistantKeys();
        $request->session()->regenerate();

        return redirect()->route('home')->with('success', 'Parol dəyişdirildi.'.($isNew ? ' Nəyi necə etmək «Təlimat» səhifəsində yazılıb.' : '').($dropped ? ' Səsli köməkçinin açarları söndürüldü: onun üçün yeni açar yaradın.' : ''));
    }
}
