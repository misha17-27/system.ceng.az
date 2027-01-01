<?php

namespace App\Support;

use App\Support\Search\Search;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Speech to text by a program on this server. Which program it is, .env says. */
class Voice
{
    /** The page records 16 000 samples a second, 2 bytes each. */
    private const SECOND = 32000;

    private const LIMIT = 10;

    private const HEADER = 44;

    /** How long a person will wait for an answer. */
    private const PATIENCE = 30;

    /** Whisper has learned from films with subtitles. Out of silence and noise it hears their last words: thanks for watching. */
    private const MADE_UP = '/\b(tesekkur|izledi[yg]iniz|m(ez)?elediy|thank you|altyazi)/';

    public static function ready(): bool
    {
        return trim((string) config('services.whisper.command')) !== '';
    }

    /** Only what our own page makes, and no longer than it may be: the file is judged by what is inside it. */
    public static function isRecording(UploadedFile $file): bool
    {
        $head = (string) file_get_contents($file->getRealPath(), length: self::HEADER);
        if (strlen($head) < self::HEADER || $file->getSize() > self::HEADER + self::SECOND * self::LIMIT) {
            return false;
        }

        return substr($head, 0, 4) === 'RIFF' && substr($head, 8, 8) === 'WAVEfmt '
            // One plain channel, 16 000 a second, 16 bits.
            && unpack('vkind/vchannels/Vrate', $head, 20) === ['kind' => 1, 'channels' => 1, 'rate' => 16000] && unpack('v', $head, 34)[1] === 16;
    }

    /** @return ?string null if nothing could be made out. The recording does not outlive this call. */
    public static function text(UploadedFile $file): ?string
    {
        $path = $file->storeAs('ses', Str::uuid().'.wav');
        @unlink($file->getRealPath());
        set_time_limit(self::PATIENCE * 2);
        try {
            // Left behind only if the server was stopped in the middle. Another person's recording may be deleted while we look.
            Storage::delete(array_filter(Storage::files('ses'), fn (string $old) => rescue(fn () => Storage::lastModified($old), PHP_INT_MAX, report: false) < time() - self::PATIENCE * 2));
            $answer = Process::path(base_path())->timeout(self::PATIENCE)->run(self::command(Storage::path($path)));
        } catch (ProcessTimedOutException) {
            logger()->error('Voice search: the program from WHISPER_COMMAND took too long.');

            return null;
        } finally {
            Storage::delete($path);
        }
        if ($answer->failed()) {
            logger()->error('Voice search: the program from WHISPER_COMMAND failed.', ['code' => $answer->exitCode(), 'said' => mb_substr(mb_scrub($answer->errorOutput()), -500)]);

            return null;
        }

        return self::spoken($answer->output());
    }

    /** The program is started directly and not through a shell. */
    private static function command(string $path): array
    {
        $parts = array_values(array_filter(str_getcsv(trim((string) config('services.whisper.command')), ' ', '"', ''), fn (?string $part) => (string) $part !== ''));

        return str_contains(implode(' ', $parts), '{file}') ? str_replace('{file}', $path, $parts) : [...$parts, $path];
    }

    /** Whisper adds the time, notes such as [BLANK_AUDIO] or (music), and a full stop. */
    private static function spoken(string $output): ?string
    {
        $text = Text::clean(preg_replace('/\[[^\]]*\]|\([^)]*\)/u', ' ', mb_scrub($output)));
        $text = preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', mb_substr($text, 0, Search::LENGTH));

        return $text === '' || preg_match(self::MADE_UP, Text::fold($text)) ? null : $text;
    }
}
