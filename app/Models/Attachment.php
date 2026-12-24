<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/** A file on the private disk. It is only ever served by a controller that has checked the rights. */
class Attachment extends Model
{
    /** The type is judged by the content of the file, not by its name. */
    public const RULES = ['nullable', 'file', 'mimes:jpg,png,pdf', 'max:10240'];

    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];

    /** What a customer sends with a tender. The browser does not show these, it saves them. */
    private const OFFICE = [
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'dwg' => 'image/vnd.dwg',
    ];

    protected $fillable = ['path', 'original_name', 'mime', 'size', 'user_id'];

    protected function casts(): array
    {
        return ['visible_to_customer' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::deleted(fn (Attachment $file) => Storage::disk('local')->delete($file->path));
    }

    /** What a customer may be shown of a project: its own documents and the photos of approved reports. Papers with prices never. */
    public function scopeForCabinet(Builder $query, Project $project): void
    {
        $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->where('attachable_type', 'project')->where('attachable_id', $project->id))
            ->orWhere(fn (Builder $query) => $query->where('attachable_type', 'report')->whereIn('attachable_id', DailyReport::where('project_id', $project->id)->where('status', 'approved')->select('id'))));
    }

    /** Whoever added it. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }

    /** A photo that has already been made small, see App\Support\Photo. */
    public static function keepPhoto(string $content, string $name, DailyReport|SiteVisit $owner, User $user): void
    {
        $path = 'attachments/'.now()->format('Y-m').'/'.Str::random(40).'.jpg';
        Storage::disk('local')->put($path, $content);
        $owner->attachments()->create(['path' => $path, 'original_name' => $name, 'mime' => 'image/jpeg', 'size' => strlen($content), 'user_id' => $user->id]);
    }

    /** What the content says the file is, whatever its name. Null for everything that is not kept here, documents with macros among them. */
    public static function kind(string $path): ?string
    {
        if ($type = self::TYPES[mime_content_type($path)] ?? null) {
            return $type;
        }
        if (str_starts_with((string) file_get_contents($path, length: 6), 'AC10')) {
            return 'dwg';
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }
        $names = $zip->numFiles ? array_map($zip->getNameIndex(...), range(0, $zip->numFiles - 1)) : [];
        $zip->close();

        return match (true) {
            collect($names)->contains(fn (string $name) => str_ends_with(strtolower($name), 'vbaproject.bin')) => null,
            in_array('word/document.xml', $names, true) => 'docx',
            in_array('xl/workbook.xml', $names, true) => 'xlsx',
            default => null,
        };
    }

    public function isShownInBrowser(): bool
    {
        return isset(self::TYPES[$this->mime]);
    }

    /** The name it was given, with the ending that its content calls for. */
    public function safeName(): string
    {
        $ending = self::TYPES[$this->mime] ?? array_search($this->mime, self::OFFICE, true);

        return str_ends_with(strtolower($this->original_name), ".{$ending}") ? $this->original_name : "{$this->original_name}.{$ending}";
    }

    /** @return bool false if there is nothing to keep, or the same file is here already: the button was pressed twice */
    public static function keep(?UploadedFile $file, Receipt|MaterialRequestLine|Invoice|Expense|Project|Tender|Contract|Drawing|Preparation $owner, User $user): bool
    {
        if ($file === null) {
            return false;
        }
        $about = ['original_name' => mb_substr($file->getClientOriginalName(), 0, 200), 'size' => $file->getSize()];
        if ($owner->attachments()->where($about)->exists()) {
            return false;
        }
        $kind = self::kind($file->getRealPath());
        $owner->attachments()->create([
            ...$about, 'mime' => self::OFFICE[$kind] ?? array_search($kind, self::TYPES, true), 'user_id' => $user->id,
            'path' => $file->storeAs('attachments/'.now()->format('Y-m'), Str::random(40).".{$kind}", 'local'),
        ]);

        return true;
    }
}
