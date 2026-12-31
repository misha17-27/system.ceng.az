<?php

namespace App\Models;

use App\Support\Files;
use App\Support\Photo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/** A file on the private disk. It is only ever served by a controller that has checked the rights. */
class Attachment extends Model
{
    /** The type is judged by the content of the file, not by its name. */
    public const RULES = ['nullable', 'file', 'mimes:jpg,png,pdf', 'max:10240'];

    /** What the field "photo" says about them on the forms of money. */
    public const TEXTS = ['photo.max' => 'Fayl 10 MB-dan böyükdür.', 'photo.uploaded' => 'Fayl yüklənmədi. Ölçüsü 10 MB-dan çox olmamalıdır.'];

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
        static::deleted(fn (Attachment $file) => Files::remove([$file->path, $file->tilePath()]));
    }

    /** What a customer may be shown of a project: its own documents ("project") or the photos of its approved reports ("report"). Papers with prices never, and nothing of a report that a correction has replaced. */
    public function scopeForCabinet(Builder $query, Project $project, string $type): void
    {
        $query->where('attachable_type', $type)->whereIn('attachable_id', match ($type) {
            'project' => [$project->id],
            'report' => DailyReport::current()->where('project_id', $project->id)->where('status', 'approved')->select('id'),
        });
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
    public static function keepPhoto(string $content, string $name, DailyReport|SiteVisit|ApprovalOption|Change $owner, User $user): void
    {
        $owner->attachments()->create(['path' => Files::keep($content, self::folder($owner), 'jpg'), 'original_name' => $name, 'mime' => 'image/jpeg', 'size' => strlen($content), 'user_id' => $user->id]);
    }

    /**
     * attachments/L-001/report/2026-12: the project, what the file belongs to, and the month. So a project can be found, copied or put into an archive by hand.
     * An invoice may be about several projects and lies under "umumi". Every row knows where its file is, so what was laid down before stays there.
     */
    private static function folder(Model $owner): string
    {
        $project = match (true) {
            $owner instanceof Project => $owner,
            $owner instanceof MaterialRequestLine => $owner->request->project,
            $owner instanceof ApprovalOption => $owner->approval->project,
            $owner instanceof ChangeAnswer => $owner->change->project,
            $owner instanceof Invoice => null,
            default => $owner->project,
        };

        return implode('/', ['attachments', $project->code ?? 'umumi', $owner->getMorphClass(), now()->format('Y-m')]);
    }

    /** The same file for the next version of its document. Each has its own: one may be deleted while the other stays. */
    public function copyTo(ApprovalOption $owner): void
    {
        // Not every backup that somebody has brought back has the files in it.
        if (Storage::disk('local')->exists($this->path)) {
            $path = self::folder($owner).'/'.Str::random(40).'.'.pathinfo($this->path, PATHINFO_EXTENSION);
            $owner->attachments()->create([...$this->only(['original_name', 'mime', 'size', 'user_id']), 'path' => Files::copy($this->path, $path)]);
        }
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

    /**
     * Where the small copy of a photo lies. It is made when somebody opens the album for the first time, so the whole folder may be deleted at any moment.
     * If it cannot be written, the photo itself has to do.
     *
     * @return ?string null if this is not a photo that can be opened
     */
    public function tile(): ?string
    {
        [$disk, $path] = [Storage::disk('local'), $this->tilePath()];
        if ($disk->exists($path)) {
            return $path;
        }
        $tile = $this->mime === 'image/jpeg' && $disk->exists($this->path) ? Photo::tile($disk->get($this->path)) : null;
        if ($tile === null) {
            return null;
        }
        // It gets its name when it is written to the end: somebody else may be opening the same album.
        $part = $path.'.'.Str::random(8);
        if (! rescue(fn () => $disk->put($part, $tile) && $disk->move($part, $path), false)) {
            $disk->delete($part);

            return $this->path;
        }
        // Somebody may have deleted the photo meanwhile, and nobody would ever delete this copy of it.
        if (self::whereKey($this->id)->doesntExist()) {
            $disk->delete($path);

            return null;
        }

        return $path;
    }

    private function tilePath(): string
    {
        return 'tiles/'.Str::after($this->path, 'attachments/');
    }

    public function isShownInBrowser(): bool
    {
        return isset(self::TYPES[$this->mime]);
    }

    /** "pdf", whatever its name says. */
    public function ending(): string
    {
        return self::TYPES[$this->mime] ?? array_search($this->mime, self::OFFICE, true);
    }

    /** For the customer: "foto-12.jpg", "sened-12.pdf" */
    public function plainName(): string
    {
        return ($this->mime === 'image/jpeg' ? 'foto' : 'sened')."-{$this->id}.{$this->ending()}";
    }

    /** What the customer reads instead of its name: "Sənəd 1, PDF" */
    public function plainTitle(int $at): string
    {
        return "Sənəd {$at}, ".strtoupper($this->ending());
    }

    /** The name it was given, with the ending that its content calls for. */
    public function safeName(): string
    {
        $ending = $this->ending();

        return str_ends_with(strtolower($this->original_name), ".{$ending}") ? $this->original_name : "{$this->original_name}.{$ending}";
    }

    /** @return bool false if there is nothing to keep, or the same file is here already: the button was pressed twice */
    public static function keep(?UploadedFile $file, Receipt|MaterialRequestLine|Invoice|Expense|MoneyOperation|Project|Tender|Contract|Drawing|Preparation|Approval|ApprovalOption|Change|ChangeAnswer $owner, User $user): bool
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
            // The manager may open it to the customer, and a phone writes into every picture where it was taken.
            'path' => Files::keep($kind === 'jpg' ? Photo::withoutPlace($file->getContent()) : $file, self::folder($owner), $kind),
        ]);

        return true;
    }

    /**
     * Photos and papers of one thing, several at once. What is here already takes no second place: the button was pressed twice.
     *
     * @param  list<array{name: string, content: string}>  $photos  made small already, see App\Support\Photo
     * @param  list<UploadedFile>  $papers
     * @param  int  $most  so many files there may be altogether
     * @param  string  $where  "in one product", for the refusal
     * @return int how many were new
     */
    public static function keepAll(array $photos, array $papers, ApprovalOption|Change $owner, User $user, int $most, string $where): int
    {
        $known = $owner->attachments()->get();
        $isNew = fn (string $name, int $size) => ! $known->contains(fn (Attachment $file) => $file->original_name === $name && (int) $file->size === $size);
        $photos = collect($photos)->unique('content')->filter(fn (array $photo) => $isNew($photo['name'], strlen($photo['content'])));
        $papers = collect($papers)->filter(fn (UploadedFile $paper) => $isNew(mb_substr($paper->getClientOriginalName(), 0, 200), $paper->getSize()));
        if ($known->count() + $photos->count() + $papers->count() > $most) {
            throw ValidationException::withMessages(['files' => "{$where} ən çox {$most} fayl ola bilər. İndi {$known->count()} fayl var."]);
        }
        $photos->each(fn (array $photo) => self::keepPhoto($photo['content'], $photo['name'], $owner, $user));

        return $photos->count() + $papers->filter(fn (UploadedFile $paper) => self::keep($paper, $owner, $user))->count();
    }
}
