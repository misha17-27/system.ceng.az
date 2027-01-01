<?php

namespace Tests\Feature;

use App\Support\Search\Search;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Exception\ProcessTimedOutException as TookTooLong;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\BuildsProject;
use Tests\TestCase;

/** Step 7: a recording from the page turned into text by a program on the server. */
class VoiceTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
        config(['services.whisper.command' => '"/opt/my whisper/run" -l az -f {file}']);
    }

    /** What the page sends: one channel, 16 000 samples a second, 16 bits. */
    private function sound(float $seconds = 1, int $channels = 1, int $rate = 16000, int $bits = 16): UploadedFile
    {
        $data = str_repeat("\0\1", (int) ($seconds * 16000));

        return $this->upload('ses.wav', 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('VvvVVvv', 16, 1, $channels, $rate, $rate * $channels * intdiv($bits, 8), $channels * intdiv($bits, 8), $bits).'data'.pack('V', strlen($data)).$data);
    }

    private function say(?UploadedFile $sound = null, string $who = 'foreman'): TestResponse
    {
        return $this->switchTo($who)->post(route('search.voice'), ['sound' => $sound ?? $this->sound()], ['Accept' => 'application/json']);
    }

    private function assertNothingIsKept(): void
    {
        $this->assertSame([], Storage::disk('local')->allFiles('ses'));
    }

    public function test_the_recording_becomes_text_and_is_deleted(): void
    {
        $given = null;
        Process::fake(function ($process) use (&$given): ProcessResult {
            $given = [array_slice($process->command, 0, 4), is_file($process->command[4])];

            return Process::result("\n[00:00:00.000 --> 00:00:02.000]   Dam örtüyü.\n");
        });
        $this->say()->assertOk()->assertExactJson(['text' => 'Dam örtüyü']);
        $this->assertSame([['/opt/my whisper/run', '-l', 'az', '-f'], true], $given);
        $this->assertNothingIsKept();
    }

    public function test_two_people_may_speak_at_once(): void
    {
        Process::fake(['*' => Process::result('Dam örtüyü, '.str_repeat('a', 300))]);
        // The recording of the other one is deleted between the list of the folder and the question how old it is.
        $disk = Storage::disk('local');
        Storage::set('local', new class($disk->getDriver(), $disk->getAdapter(), $disk->getConfig()) extends FilesystemAdapter
        {
            public function files($directory = null, $recursive = false): array
            {
                return [...parent::files($directory, $recursive), ...$recursive ? [] : ['ses/getdi.wav']];
            }
        });
        $text = $this->say()->assertOk()->json('text');
        $this->assertSame(Search::LENGTH, mb_strlen($text));
        $this->assertNothingIsKept();
    }

    public function test_the_program_really_runs_and_gets_the_recording(): void
    {
        $program = $this->tempFile();
        file_put_contents($program, '<?php echo filesize($argv[1]) === 32044 && substr(file_get_contents($argv[1]), 8, 4) === "WAVE" ? " qalıq sement (musiqi)\n" : "?";');
        // Without {file} the recording goes last.
        foreach (['', ' {file}'] as $file) {
            config(['services.whisper.command' => '"'.PHP_BINARY.'" "'.$program.'"'.$file]);
            $this->say()->assertOk()->assertExactJson(['text' => 'qalıq sement']);
        }
        $this->assertNothingIsKept();
    }

    public function test_when_nothing_could_be_made_out_the_person_is_told_and_nothing_is_kept(): void
    {
        $answers = [
            fn () => Process::result('[BLANK_AUDIO]'), fn () => Process::result(''), fn () => Process::result('Dam', 'model not found', 1),
            fn () => throw new ProcessTimedOutException(new TookTooLong(new SymfonyProcess(['x']), TookTooLong::TYPE_GENERAL), Process::result('')),
        ];
        foreach ($answers as $answer) {
            Process::fake($answer);
            $this->say()->assertStatus(422)->assertJson(['message' => 'Səs başa düşülmədi.']);
            $this->assertNothingIsKept();
        }
    }

    /** Heard by the real program on silence, a fan, a hammer, a keyboard, an engine and a beep. Nobody has said it, so nobody is led to a search for it. */
    public function test_what_the_program_makes_up_out_of_noise_is_not_looked_for(): void
    {
        foreach (['İzlədiyiniz üçün təşəkkürlər.', 'Mələdiyiniz üçün xoğlar,', 'Məzələdiyiniz üçün təşəkkürlər, bu təşəkkürlər.', 'Mələdiyə', 'Mələdiyətlər.', 'Thank you.', 'Altyazı M.K.'] as $noise) {
            Process::fake(['*' => $noise]);
            $this->say()->assertStatus(422)->assertJson(['message' => 'Səs başa düşülmədi.']);
        }
        // Words that only look like it.
        foreach (['Bələdiyyə binası', 'möhkəmlədiyimiz divar', 'izolyasiya'] as $said) {
            Process::fake(['*' => $said]);
            $this->say()->assertOk()->assertExactJson(['text' => $said]);
        }
    }

    /** The program lies in the folder of the system, and its line in .env stays right wherever this folder is. */
    public function test_the_program_may_be_named_from_the_folder_of_the_system(): void
    {
        $folder = null;
        Process::fake(function ($process) use (&$folder): ProcessResult {
            $folder = $process->path;

            return Process::result('dam');
        });
        config(['services.whisper.command' => 'storage\\app\\whisper\\whisper-cli.exe -m storage\\app\\whisper\\model.bin -f {file}']);
        $this->say()->assertOk();
        $this->assertSame(base_path(), $folder);
    }

    public function test_a_recording_that_was_left_behind_is_deleted_by_the_next_one(): void
    {
        Process::fake(['*' => 'dam']);
        Storage::disk('local')->put('ses/old.wav', 'x');
        touch(Storage::disk('local')->path('ses/old.wav'), time() - 3600);
        $this->say()->assertOk();
        $this->assertNothingIsKept();
    }

    public function test_only_a_recording_of_ten_seconds_at_most_is_taken(): void
    {
        Process::fake(['*' => 'dam']);
        $this->say($this->sound(10))->assertOk();
        Process::assertRanTimes(fn () => true, 1);
        foreach ([$this->sound(10.1), $this->sound(channels: 2), $this->sound(rate: 44100), $this->sound(bits: 8), $this->upload('ses.wav', 'RIFF'), $this->upload('ses.wav', str_repeat('x', 5000)), $this->picture('ses.wav')] as $wrong) {
            $this->say($wrong)->assertStatus(422)->assertJson(['message' => 'Bu səs yazısı oxunmur.']);
        }
        $this->switchTo('foreman')->post(route('search.voice'), [], ['Accept' => 'application/json'])->assertStatus(422)->assertJson(['message' => 'Səs yazısı gəlmədi.']);
        $this->post(route('search.voice'), ['sound' => 'text'], ['Accept' => 'application/json'])->assertStatus(422);
        Process::assertRanTimes(fn () => true, 1);
        $this->assertNothingIsKept();
    }

    public function test_without_the_program_the_page_does_not_offer_to_send_a_recording(): void
    {
        Process::fake();
        $this->switchTo('foreman')->get(route('home'))->assertSee('data-voice="'.route('search.voice').'"', false);
        config(['services.whisper.command' => ' ']);
        $this->get(route('home'))->assertSee('class="find"', false)->assertDontSee('data-voice', false);
        $this->say()->assertStatus(422)->assertJson(['message' => 'Səslə axtarış hələ qurulmayıb.']);
        Process::assertNothingRan();
        $this->assertNothingIsKept();
    }

    /** Tried by hand in Chrome, Edge and Brave. This only keeps the words and the immediate search from getting lost. */
    public function test_the_page_names_a_browser_that_understands_speech_and_looks_at_once_for_what_was_said(): void
    {
        $script = file_get_contents(public_path('js/ses.js'));
        foreach (["'network'", 'Bu brauzer danışığı yazıya çevirə bilmir. Saytı Chrome və ya Edge ilə açın', 'Mikrofona icazə verilməyib.', 'Mikrofon tapılmadı.', 'Səslə axtarış üçün internet lazımdır.', 'form.submit();'] as $text) {
            $this->assertStringContainsString($text, $script);
        }
    }

    public function test_only_those_who_search_may_send_recordings_and_not_too_many(): void
    {
        Process::fake(['*' => 'dam']);
        $this->post(route('search.voice'), ['sound' => $this->sound()], ['Accept' => 'application/json'])->assertUnauthorized();
        foreach (['admin', 'customer'] as $role) {
            $this->say(who: $role)->assertForbidden();
        }
        Process::assertNothingRan();
        foreach (range(1, 20) as $i) {
            $this->say()->assertOk();
        }
        $this->say()->assertStatus(429);
    }
}
