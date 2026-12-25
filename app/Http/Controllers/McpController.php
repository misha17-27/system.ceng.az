<?php

namespace App\Http\Controllers;

use App\Models\AssistantKey;
use App\Support\Assistant\Assistant;
use App\Support\Assistant\Mcp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/** The one address where programs with artificial intelligence ask the system questions. */
class McpController extends Controller
{
    /** A question is a few words long. */
    private const LIMIT = 65536;

    /** In a minute: questions of one person, and wrong keys from one address. */
    private const QUESTIONS = 120;

    private const WRONG = 30;

    public function answer(Request $request): Response
    {
        try {
            return $this->reply($request);
        } catch (Throwable $error) {
            // Whatever goes wrong before the message is read. Nothing about the system may get out.
            report($error);

            return $this->said(500, Mcp::BROKEN);
        }
    }

    private function reply(Request $request): Response
    {
        if (! $this->isFromProgram($request)) {
            return $this->refusal(403, 'invalid_origin', 'Bu ünvana başqa saytların səhifələrindən müraciət etmək olmaz.');
        }
        if (strlen($request->getContent()) > self::LIMIT) {
            return $this->refusal(413, 'too_long', 'Sual çox uzundur.');
        }
        // Not everybody knows that the word Bearer belongs there, and a phone may begin the key with a capital letter.
        $key = preg_match('/^(?:Bearer +)?(ceng_[0-9a-f]{40})$/i', trim((string) $request->header('Authorization')), $sent) ? AssistantKey::sent(strtolower($sent[1])) : null;
        [$who, $most] = $key ? ["assistant:{$key->user_id}", self::QUESTIONS] : ["assistant-wrong:{$request->ip()}", self::WRONG];
        if (! RateLimiter::attempt($who, $most, fn () => true)) {
            return $this->refusal(429, 'too_many', 'Çox sual verildi. Bir dəqiqə gözləyin.', ['Retry-After' => RateLimiter::availableIn($who)]);
        }
        if (! $key) {
            return $this->refusal(401, 'invalid_token', 'Açar səhvdir, müddəti bitib və ya söndürülüb. Sistemdə “Səsli köməkçi” səhifəsində yeni açar yaradın.', ['WWW-Authenticate' => 'Bearer error="invalid_token"']);
        }
        $key->markUsed();
        Auth::setUser($key->user);
        [$status, $answer] = (new Mcp(new Assistant($key->user)))->answer($request->getContent(), $request->headers);

        return $this->said($status, $answer);
    }

    /** Somebody has opened the address in a browser, or an older program looks for what is not here. */
    public function refuse(): Response
    {
        return response('Bu ünvan səhifə deyil. Onu Claude proqramında yazmaq lazımdır.', 405, ['Allow' => 'POST', 'Content-Type' => 'text/plain; charset=utf-8']);
    }

    /** Programs send no Origin. Pages do, and a page of another site must not talk to the system behind the person's back. */
    private function isFromProgram(Request $request): bool
    {
        return $request->header('Origin') === null || $request->header('Origin') === preg_replace('~^(https?://[^/]+).*$~', '$1', config('app.url'));
    }

    private function refusal(int $status, string $error, string $why, array $headers = []): Response
    {
        return $this->said($status, ['error' => $error, 'error_description' => $why], $headers);
    }

    private function said(int $status, ?array $what, array $headers = []): Response
    {
        $headers += ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];

        return $what === null ? response()->noContent($status, $headers) : response()->json($what, $status, $headers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
