<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Attachment;
use App\Support\Photo;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/** Documents that customers and designers send: several at once, told apart by their content. Among several files the wrong one is called by its name. */
trait TakesFiles
{
    /** One more paper of something that is written already: a receipt, an act, a signed page. */
    private function paper(Request $request): UploadedFile
    {
        return $request->validate(['file' => ['required', ...array_slice(Attachment::RULES, 1)]], [
            'file.required' => 'Fayl seçin.', 'file.max' => 'Fayl 10 MB-dan böyükdür.', 'file.uploaded' => 'Fayl yüklənmədi. Ölçüsü 10 MB-dan çox olmamalıdır.',
        ])['file'];
    }

    /** @return array{array<string, mixed>, array<string, string>} rules and texts for the field "files" */
    private function fileRules(Request $request, int $most, int $megabytes): array
    {
        $known = function (string $field, UploadedFile $file, Closure $fail): void {
            if (Attachment::kind($file->getRealPath()) === null) {
                $fail("{$file->getClientOriginalName()}: yalnız PDF, DOCX, XLSX, DWG, JPG və PNG qəbul edilir. Köhnə .doc və .xls faylını Word və ya Excel-də açıb yeni formatda saxlayın.");
            }
        };
        $named = collect(Arr::wrap($request->file('files')))->whereInstanceOf(UploadedFile::class)->flatMap(fn (UploadedFile $file, int|string $at) => [
            "files.{$at}.max" => "{$file->getClientOriginalName()}: {$megabytes} MB-dan böyükdür.", "files.{$at}.uploaded" => "{$file->getClientOriginalName()}: yüklənmədi. Ölçüsü {$megabytes} MB-dan çox olmamalıdır.",
        ]);

        return [['files' => "required|array|max:{$most}", 'files.*' => ['bail', 'required', 'file', 'max:'.$megabytes * 1024, $known]], [
            'files.required' => 'Fayl seçin.', 'files.array' => 'Fayl seçin.', 'files.max' => $most === 1 ? 'Bir fayl seçin.' : "Bir dəfəyə ən çox {$most} fayl əlavə etmək olar.", ...$named,
        ]];
    }

    /**
     * Photos and papers come in one box: people do not tell them apart. Photos are made small, and lose what the phone has hidden in them.
     *
     * @param  array<UploadedFile>  $files  checked by fileRules()
     * @param  ?string  $name  of the photos, where their own names are not for everybody
     * @return array{list<array{name: string, content: string}>, list<UploadedFile>} see Attachment::keepAll()
     */
    private function photosAndPapers(array $files, ?string $name = null): array
    {
        $photos = $papers = [];
        foreach ($files as $file) {
            if (! in_array(Attachment::kind($file->getRealPath()), ['jpg', 'png'], true)) {
                $papers[] = $file;

                continue;
            }
            // Large photos take a second or two each; this happens before the project is locked.
            set_time_limit(60);
            $own = $file->getClientOriginalName();
            $content = Photo::shrink($file->getRealPath()) ?? throw ValidationException::withMessages(['files' => "«{$own}» açılmır. Başqa foto seçin."]);
            // A name with a slash in it could not be saved by the browser.
            $photos[] = ['name' => mb_substr(strtr($name ?? preg_replace('/\.[^.]*$/', '', $own), '/\\', '--'), 0, 190).'.jpg', 'content' => $content];
        }

        return [$photos, $papers];
    }
}
