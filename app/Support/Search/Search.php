<?php

namespace App\Support\Search;

use App\Models\User;
use App\Support\Text;
use Illuminate\Support\Collection;

/**
 * What was typed or said in the search field, or asked of the assistant. "borc Metal", "Məktəbin qrafiki" and "dünənki hesabat" name a section of the site and what is looked for in it;
 * anything else is looked for in all that the person may see. What is not found as it was said is looked for once more: without endings, with a mistake put right, by its sound, without the words that nobody knows.
 * Then the person is told what has really been looked for.
 */
class Search
{
    /** So many of one kind are shown. One more is read: it tells that there are more. */
    public const SHOWN = 20;

    /** If there are more than three kinds, the first few of each are enough to see where to go on. */
    private const FEW = [3, 5];

    /** With more words than that nobody is helped by leaving one out. */
    private const APART = 5;

    /** The words of these sections are also parts of names: "Anbar binası", "Yük maşını", "sendviç panel". */
    private const PLAIN = [
        'stock', 'cash', 'performers', 'machines', 'staff', 'tenders', 'projects', 'preparations', 'drawings', 'expenses', 'check', 'extras', 'planfact', 'results', 'summary', 'daysoff', 'guide', 'assistant', 'score',
        'password', 'journal', 'panel',
    ];

    /** @var array<string, Collection<int, array{url: string, title: string, hint: string, value: ?string}>> what was found, by kind: see Kinds */
    public readonly array $groups;

    /** @var list<string> what was looked for instead of what was said */
    public readonly array $notes;

    /** The section was named, so each of what was found is what is meant. */
    public readonly bool $isNamed;

    /** The only page that can be meant. */
    public readonly ?string $page;

    /** Nothing was found because the section that was named is not for this person: then no other word helps. */
    public readonly bool $isClosed;

    /** There is nothing on the day that was named, and the page of the section is offered instead. */
    private bool $isEmptyDay = false;

    private Phrase $phrase;

    private Kinds $kinds;

    private Pages $pages;

    private ?Names $names = null;

    public function __construct(private User $user, private string $text)
    {
        $this->phrase = new Phrase($text);
        $this->kinds = new Kinds($user);
        $this->pages = new Pages($user, $this->kinds->projects);
        [$groups, $isNamed, $notes] = $this->phrase->words === [] ? [[], false, []] : $this->found();
        $notes = $groups && $this->isEmptyDay ? [...$notes, 'Bu tarix üzrə heç nə yoxdur.'] : $notes;
        $this->groups = array_replace(array_intersect_key(['pages' => 0] + Kinds::HEADINGS, $groups), $groups);
        [$this->isNamed, $this->notes] = [$isNamed, $notes];
        $this->page = $isNamed && $notes === [] && collect($groups)->sum->count() === 1 ? collect($groups)->flatten(1)->first()['url'] : null;
        $named = $groups ? [] : $this->phrase->sections[0]['kinds'] ?? [];
        $this->isClosed = $named && ! array_filter($named, fn (string $kind) => $this->pages->isOpen($kind) || $this->kinds->may($kind));
    }

    /** What is left of a material in every project. */
    public static function balances(User $user, string $text): Collection
    {
        [$kinds, $words] = [new Kinds($user), (new Phrase($text))->rest];
        $found = $kinds->find('balances', $words);
        if ($found->isNotEmpty()) {
            return $found;
        }
        $names = new Names($user, $kinds->projects);

        return $kinds->find('balances', array_map(fn (string $word) => preg_match('/\d/', $word) ? $word : $names->form($word) ?? $names->near($word)[0] ?? $names->alike($word)[0] ?? $word, $words));
    }

    public static function heading(string $kind): string
    {
        return $kind === 'pages' ? 'Səhifələr' : Kinds::HEADINGS[$kind];
    }

    /** How many of each kind the page shows. */
    public function shown(): int
    {
        return count($this->groups) > self::FEW[0] ? self::FEW[1] : self::SHOWN;
    }

    /** @return array{array<string, Collection>, bool, list<string>} */
    private function found(): array
    {
        $forms = $this->forms();
        [$groups, $isNamed] = $this->look($forms);
        if ($groups) {
            return [$groups, $isNamed, []];
        }
        $heard = $this->heard();
        if ($heard !== null) {
            $forms = $this->forms();
            [$groups, $isNamed] = $this->look($forms);
            if ($groups) {
                return [$groups, $isNamed, $heard];
            }
        }
        [$guesses, $notes] = $this->guesses();
        [$forms, $notes] = [[...$forms, ...$guesses], [...$heard ?? [], ...$notes]];
        [$groups, $isNamed] = $guesses ? $this->look($forms) : [[], false];
        if ($groups) {
            return [$groups, $isNamed, $notes];
        }
        $groups = $this->apart($forms);
        if ($groups) {
            return [$groups, false, [...$notes, 'Bütün sözlər birlikdə heç yerdə yoxdur. Sözlərdən biri olmadan tapılanlar göstərilir.']];
        }
        // A number that was not found is not there. Otherwise the section that was named may still show what is meant.
        $groups = preg_grep('/\d/', $this->phrase->rest) ? [] : $this->sections();

        return [$groups, $groups !== [], $groups ? ['“'.implode(' ', array_map($this->phrase->typed(...), $this->phrase->rest)).'” üzrə heç nə tapılmadı.'] : []];
    }

    /**
     * @param  array<string, ?string>  $forms  the words that are to be looked for in another form or not at all
     * @return array{array<string, Collection>, bool} what was found, and whether the section was named
     */
    private function look(array $forms): array
    {
        [$words, $rest] = [self::formed($this->phrase->words, $forms), self::formed($this->phrase->rest, $forms)];
        // The word of one section may be a part of the name that is looked for in another one. Only if that leads nowhere all such words are left out.
        foreach ($this->phrase->sections as ['kinds' => $kinds, 'rest' => $others]) {
            $others = self::formed($others, $forms);
            $groups = $others === $rest ? [] : $this->section($kinds, $others, $words);
            if ($groups) {
                return [$groups, true];
            }
        }
        foreach ($this->phrase->sections as ['kinds' => $kinds]) {
            $groups = $this->section($kinds, $rest, $words);
            if ($groups) {
                return [$groups, true];
            }
        }
        $groups = $this->kinds->among(Kinds::all(), $words) ?: ($rest === $words ? [] : $this->kinds->among(Kinds::all(), $rest));

        // With a number alone that very paper is meant, and not the section.
        return [$groups && preg_grep('/^\d+$/', $rest, PREG_GREP_INVERT) ? $this->sections() + $groups : $groups, false];
    }

    /** @return array{pages?: Collection} the pages of the section that was named, unless there is one in too many projects */
    private function sections(): array
    {
        foreach ($this->phrase->sections as ['kinds' => $kinds]) {
            $pages = collect($kinds)->flatMap(fn (string $kind) => $this->pages->of($kind))->unique('url')->values();
            if ($pages->isNotEmpty()) {
                return $pages->count() > self::FEW[0] ? [] : ['pages' => $pages];
            }
        }

        return [];
    }

    /**
     * A section that was named, and what is looked for in it. The name of a project leads to its page, and without any name the section itself is meant.
     *
     * @param  list<string>  $kinds
     * @param  list<string>  $rest  what was said besides
     * @param  list<string>  $words  everything that was said
     * @return array<string, Collection>
     */
    private function section(array $kinds, array $rest, array $words): array
    {
        $names = array_values(array_filter($rest, fn (string $word) => ! Phrase::isDate($word)));
        // "Dəyişiklik 3" is the third one, and has nothing to do with the project "Məktəb 3".
        $projects = preg_grep('/\D/', $names) ? $this->kinds->called($names) : null;
        $isOfProjects = $projects?->isNotEmpty() ?? $names === [];
        [$groups, $pages] = [[], collect()];
        foreach ($kinds as $kind) {
            $isPage = $isOfProjects && ($rest === $names || $kind === 'attendance');
            $open = $isPage ? $this->pages->of($kind, $projects, $this->phrase->day) : collect();
            $rows = $open->isEmpty() && isset(Kinds::HEADINGS[$kind === 'stock' ? 'balances' : $kind]) && ($rest || ! Pages::has($kind)) ? $this->kinds->find($kind === 'stock' ? 'balances' : $kind, $rest, true) : collect();
            // Nothing on that day: the page of the section shows what there is.
            if ($isOfProjects && ! $isPage && $rows->isEmpty()) {
                $open = $this->pages->of($kind, $projects);
                $this->isEmptyDay = $this->isEmptyDay || $open->isNotEmpty();
            }
            [$pages, $groups[$kind === 'stock' ? 'balances' : $kind]] = [$pages->concat($open), $rows];
        }
        $isNothing = $pages->isEmpty() && ! array_filter($groups, fn (Collection $rows) => $rows->isNotEmpty());
        $this->isEmptyDay = $this->isEmptyDay && ! array_filter($groups, fn (Collection $rows) => $rows->isNotEmpty());
        if ($isNothing && $projects !== null && $rest === $names) {
            // People name a building and mean the project it is in.
            $pages = collect($kinds)->flatMap(fn (string $kind) => $this->pages->of($kind, $this->kinds->withBuilding($names)));
        }
        $groups = ['pages' => $pages->unique('url')->values()] + $groups;
        if (array_intersect($kinds, self::PLAIN)) {
            $groups += $this->kinds->among(array_values(array_diff($rest ? Kinds::NAMES : Kinds::all(), $kinds)), $words);
        }

        return array_filter($groups, fn (Collection $rows) => $rows->isNotEmpty());
    }

    /** @return array<string, string> words that stand in a name without their endings: "sementin" is looked for as "sement", which finds both */
    private function forms(): array
    {
        $forms = [];
        foreach (preg_grep('/\d/', $this->phrase->rest, PREG_GREP_INVERT) as $word) {
            $forms[$word] = Phrase::stems($word) ? $this->names()->form($word) : null;
        }

        return array_filter($forms, is_string(...));
    }

    /** @return ?list<string> The words that are in no name and sound like a word of the site are taken for it, and this is what is to be said about that. Nothing if there are none */
    private function heard(): ?array
    {
        [$heard, $notes] = [[], []];
        foreach (preg_grep('/\d/', $this->phrase->rest, PREG_GREP_INVERT) as $word) {
            $meant = $this->names()->form($word) ?? $this->names()->near($word) ? null : Phrase::heard($word);
            if ($meant !== null) {
                $heard[strtolower($word)] = $meant;
                $kind = (new Phrase($meant))->sections[0]['kinds'][0] ?? null;
                $notes = $kind === null ? $notes : [...$notes, "“{$this->phrase->typed($word)}” tapılmadı, “".Pages::called($kind).'” üzrə axtarıldı.'];
            }
        }
        if ($heard === []) {
            return null;
        }
        $this->phrase = new Phrase(implode(' ', array_map(fn (string $word) => $heard[Text::words($word)[0] ?? ''] ?? $word, explode(' ', Text::clean(mb_scrub($this->text))))));

        return $notes;
    }

    /** @return array{array<string, ?string>, list<string>} what may have been meant by the words that are in no name, and what is to be said about that. Numbers and codes are exact: if such a one is not found, there is none */
    private function guesses(): array
    {
        [$guesses, $notes] = [[], []];
        foreach (preg_grep('/\d/', $this->phrase->rest, PREG_GREP_INVERT) as $word) {
            if ($this->names()->form($word) === null) {
                [$guesses[$word], $written] = $this->names()->near($word) ?? $this->names()->alike($word) ?? [null, null];
                $notes[] = "“{$this->phrase->typed($word)}” ".($written === null ? 'üzrə heç nə tapılmadı.' : "tapılmadı, “{$written}” üzrə axtarıldı.");
            }
        }

        return [in_array(null, $guesses, true) ? $guesses + array_fill_keys(Phrase::COMPANY, null) : $guesses, $notes];
    }

    private function names(): Names
    {
        return $this->names ??= new Names($this->user, $this->kinds->projects);
    }

    /** Each of the words is somewhere, but there is no place with all of them: then without one of them. */
    private function apart(array $forms): array
    {
        [$words, $groups] = [self::formed($this->phrase->rest, $forms), []];
        if (count($words) < 2 || count($words) > self::APART) {
            return [];
        }
        foreach (array_keys(preg_grep('/\d/', $words, PREG_GREP_INVERT)) as $index) {
            $others = array_values(array_diff_key($words, [$index => '']));
            $found = [];
            foreach ($this->phrase->sections as ['kinds' => $kinds]) {
                $found = $found ?: $this->section($kinds, $others, $others);
            }
            foreach ($found ?: $this->kinds->among(Kinds::all(), $others) as $kind => $rows) {
                $groups[$kind] = ($groups[$kind] ?? collect())->concat($rows)->unique('url')->take(self::SHOWN + 1)->values();
            }
        }

        return $groups;
    }

    /**
     * @param  list<string>  $words
     * @param  array<string, ?string>  $forms
     * @return list<string>
     */
    private static function formed(array $words, array $forms): array
    {
        return array_values(array_unique(array_filter(array_map(fn (string $word) => array_key_exists($word, $forms) ? $forms[$word] : $word, $words), is_string(...))));
    }
}
