<?php

namespace App\Http\Controllers\Concerns;

use App\Support\Photo;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Photos from a phone: several at once, made small before anything is locked. See Photo::keep(). */
trait TakesPhotos
{
    /**
     * @param  string  $where  "in one report", for the refusal
     * @return list<array{name: string, content: string}> from the field "photos"
     */
    private function small(Request $request, int $limit, string $where): array
    {
        $request->validate(['photos' => "required|array|max:{$limit}", 'photos.*' => 'file|mimes:jpg,png|max:10240'], [
            'photos.required' => 'Əvvəlcə foto seçin.', 'photos.max' => "{$where} ən çox {$limit} foto ola bilər.", 'photos.*.max' => 'Fotolardan biri 10 MB-dan böyükdür.',
            'photos.*.mimes' => 'Yalnız JPG və ya PNG fotosu qəbul edilir.', 'photos.*.uploaded' => 'Fotolardan biri yüklənmədi. Hər fotonun ölçüsü 10 MB-dan çox olmamalıdır.',
        ]);
        $photos = [];
        foreach ($request->file('photos') as $file) {
            // Large photos take a second or two each; this happens before the project is locked.
            set_time_limit(60);
            $name = $file->getClientOriginalName();
            $content = Photo::shrink($file->getRealPath()) ?? throw ValidationException::withMessages(['photos' => "«{$name}» açılmır. Başqa foto seçin."]);
            $photos[] = ['name' => mb_substr(Str::contains($name, '.') ? Str::beforeLast($name, '.') : $name, 0, 190).'.jpg', 'content' => $content];
        }

        return $photos;
    }
}
