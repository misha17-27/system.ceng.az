<?php

namespace App\Support\Search;

use App\Support\Text;
use Illuminate\Support\Carbon;

/**
 * What somebody has typed or said, taken apart. "Metal Servisə nə qədər borcumuz var" asks for a debt and names "Metal Servis".
 * People speak in sentences, so the words that only ask are told from those that name something, days from names, and endings from words.
 */
class Phrase
{
    /** What may follow a word: people also say "borcu", "qalığından", "dəyişiklikləri" and "smetaları", but "Borçalı" is a name. */
    private const ENDINGS = '(l[ae]r)?([iu]|s[iu]|[iu]?[mn]|[iu]?[mn][iu]z)?(n?[iuae]|y[iuae]|l[ae]|[ny]?[iu]n|n?d[ae](n|k[iu])?)?(d[iu]r)?(m[iu])?';

    /** What is one thing in two words. An ending may follow. */
    private const PAIRS = [
        'bu gun(ku)?(?= )' => 'bugun', 'bu ay(ki|in|da)?(?= )' => 'ay0', 'kecen ay(ki|in|da)?(?= )' => 'ay1', '(emek|is) haqq[iu]?' => 'maas', 'hesab faktura' => 'faktura',
        'ne [gk][ea][dt][aei]r(d[iu]r)?(?= )' => 'ne', 'geri qal(ir|an|ib)(?= )' => 'gecikir', '(sifarisci|musteri)(n?in|ler|lerin)? borc[a-z]*' => 'musteriborcu', 'smetadan kenar' => 'kenar', 'plan( ve)? fakt' => 'fakt', 'yekun hesabat' => 'yekunhesabat',
        // The pages that the site itself calls by several words.
        'butun xerc' => 'butunxerc', 'elave xerc' => 'xerc', 'gundelik hesabat' => 'hesabat', 'binalar ?arasi kocurme' => 'kocurme', 'ustalar ve texnika' => 'razilasma', 'cizgiler(le| ile) yoxlama' => 'yoxlama', 'sesli komekci' => 'komekci',
        'eraziye baxis' => 'baxis', '(sifarisci|musteri)[a-z]* hesablasma' => 'musteriborcu', 'hesablasma cixaris' => 'hesablasma', 'material sifaris(?!c)' => 'materialsifaris', 'muqavile[a-z]* ([^ ]+ )?deyis(di|ib|ir)' => 'deyisiklik', 'techizatci[a-z]* sifaris(?!c)' => 'satinalma',
        // Goods come and people come. Without any of these words it may be either.
        '((kim|usta|isci|fehle|adam|podratci|briqada|nefer)(l[ae]r)? ([^ ]+ )*?|ise )gel(ib|en|di|meyib|meyen|medi)' => '$1davamiyyet', '(ne|mal|material|yuk)(l[ae]r)? gel(ib|di|meyib|medi)' => 'qebul', 'gelen (?=mal|material|yuk)' => 'qebul ',
    ];

    /** What people call each other, and how the site calls them. */
    private const SAME = ['prorab' => 'icraci', 'muhasib' => 'maliyye', 'direktor' => 'rehber', 'mudir' => 'rehber'];

    /** What kind of company it is says nothing without its name. */
    public const COMPANY = ['mmc', 'asc', 'qsc', 'llc', 'ltd', 'ooo'];

    /**
     * The words that name a section of the site, the strongest first: "Metal Servis təchizatçısının borcu" is about the debt, and some name two.
     * What something is says more than what has become of it, and that more than who or where: "Jurnalda kim nə dəyişib" asks for the journal, "Ustalara nə qədər qalıb" for the balance.
     */
    private const KINDS = [
        'musteriborcu' => ['settlements'], 'yekunhesabat' => ['summary'], 'butunxerc' => ['costs'], 'materialsifaris' => ['requests'],

        'borc|dolq' => ['debts'], 'kassa|bank|pul|hesab' => ['cash'], 'qali[qg]|ehtiyat' => ['balances'], 'deyisikli[kgy]' => ['changes'], 'smeta' => ['estimates'],
        'invoys|faktura|hesab-faktura' => ['invoices'], 'odenis|odeme|avans' => ['payments'], 'xerc' => ['expenses'], 'sifaris|teleb|zayavka' => ['requests', 'orders'], 'satinalma|alis' => ['orders'],
        'qebul|qaime|nakladnoy' => ['receipts'], 'kocurme' => ['transfers'], 'hesabat' => ['reports'], 'qrafi[kgy]' => ['works'], 'tapsiri[qg]' => ['tasks'], 'hazirli[qg]' => ['preparations'],
        'cizgi|certyoj' => ['drawings'], 'muqavile' => ['contracts'], 'teklif' => ['offers'], 'baxis' => ['visits'], 'davamiyyet' => ['attendance'], 'maas|zarplata' => ['salaries'],
        'razilasma' => ['deals'], 'gozle(?:yir|yen)' => ['waiting'], 'tesdi[qg]' => ['approvals'], 'nezaret' => ['control'], '(?:plan-)?fakt' => ['planfact'], 'hesablasma' => ['statement'], 'netice|menfeet|qazanc' => ['results'],
        'yoxlama|ferq' => ['check'], 'kenar' => ['extras'], 'tender' => ['tenders'], 'texnika|masin' => ['machines'], 'istirahet|bayram|mezuniyyet|xesteli[kgy]' => ['daysoff'], 'bildiris' => ['notices'],
        'telimat' => ['guide'], 'komekci' => ['assistant'], 'bal' => ['score'], 'parol|sifre' => ['password'], 'jurnal' => ['journal'], 'panel' => ['panel'],

        'yekun' => ['summary'], 'qal(?:ir|di|an|ib|mayib|madi|mir)|azal(?:ib|ir)|tuken(?:ib|ir|di)' => ['balances'], 'deyis(?:di|ib|ir)|razilasdirilmamis' => ['changes'],
        'gelecek|gelir|gelmeli|yolda|catismir|catmir|catismayan|alma(?:q|li|liyam|liyiq)|alin(?:acaq|mali|ib|mayib)' => ['orders', 'balances'], 'gorul(?:ub|en|ur|mus)' => ['reports'],
        'bitir|bitecek|baslayir|baslayacaq|baslayib|qurtarir|qurtaracaq' => ['works'], 'bit(?:ib|di)|qurtar(?:ib|di)' => ['balances', 'works'], 'gel(?:ib|en|di|meyib|meyen|medi)' => ['receipts', 'attendance'],
        'gecik(?:ir|en|ib|me)' => ['control'],

        'techizatci' => ['suppliers'], 'sifarisci|musteri' => ['customers'], 'usta|briqada|briqadir|podratci|isci|fehle' => ['performers'], 'emekdas|komanda' => ['staff'], 'layihe|obyekt' => ['projects'], 'anbar|sklad' => ['stock'],
    ];

    /** What is known by its number. Only there "beş" is 5: elsewhere "İki mərtəbəli" is a name. */
    private const NUMBERED = ['changes', 'invoices', 'payments', 'expenses', 'requests', 'orders', 'receipts', 'transfers', 'approvals'];

    /** Questions, requests and small words. They say nothing about what is looked for. */
    private const ASKING = 'ne|nece|neceye|neceyedir|qeder|qederdir|hansi|hansidir|hansilar|hara|haraya|harada|haradadir|hardadir|hardadi|haradan|hardan|kim|kime|kimin|kimde|kimdir|kimdedir|kimler|nedir|niye|hacan|'
        .'var|varmi|vardir|varimi|yox|yoxdur|yoxsa|goster|gosterin|gostersin|tap|tapin|tapmaq|ac|acin|acmaq|axtar|axtarin|axtarmaq|de|deyin|deyersen|soyle|soyleyin|bax|baxaq|baxmaq|ver|verin|getir|getirin|'
        .'isteyirem|isteyirik|lazimdir|lazim|olar|olarmi|zehmet|olmasa|xahis|edirem|et|ele|elemek|etmek|olan|olub|edilen|edilib|yazilan|menim|mene|mende|bize|bizim|bizde|onun|ve|ile|ucun|uzre|haqqinda|haqda|barede|aid|nomreli|sayli|'
        .'bu|hemin|indi|hele|en|son|sonuncu|axirinci|yeni|butun|hami|hamisi|hamisini|her|daha|cari|hefte|hefteki|getdi|oldu|deyis|deyismek|dusub|qeyd|boyuk|kicik|cox|az|isleyir|isleyen|edir|edib|etmeli|etmeliyem|gorum|gore|bilmek|bilerem';

    /** The same, but with endings: "telefonu", "nömrəsi", "işləri". An ending has the sound of its word: "İsa" is not "işə", and "Adilə" has nothing to do with "ad". */
    private const BESIDES = '(?:telefon|unvan|ad|mal|material|mehsul|miqdar|melumat|siyahi|vaxt|ay)(?![a-z]*e)|(?:nomre|is|qiymet|mebleg|sened|sehife|bolme|movqe|gun|tarix|veziyyet|il|eded)(?![a-z]*a)';

    /** Those of ASKING that are also parts of names. Beside the rest of such a name they are kept, and so are those of BESIDES: "Yeni Yasamal", "Kiçik zal", "Xəzər Material". */
    private const SMALL = 'yeni|boyuk|kicik|son|az|et|bizim';

    private const DAYS = ['sragagun' => -2, 'dunen' => -1, 'bugun' => 0, 'sabah' => 1];

    private const MONTHS = ['yanvar', 'fevral', 'mart', 'aprel', 'may', 'iyun', 'iyul', 'avqust', 'sentyabr', 'oktyabr', 'noyabr', 'dekabr'];

    private const NUMERALS = [
        'sifir' => 0, 'bir' => 1, 'iki' => 2, 'uc' => 3, 'dord' => 4, 'bes' => 5, 'alti' => 6, 'yeddi' => 7, 'sekkiz' => 8, 'doqquz' => 9, 'on' => 10, 'iyirmi' => 20, 'otuz' => 30, 'qirx' => 40,
        'elli' => 50, 'altmis' => 60, 'yetmis' => 70, 'seksen' => 80, 'doxsan' => 90, 'yuz' => 100, 'min' => 1000,
    ];

    /** @var list<string> all but the words that only ask */
    public readonly array $words;

    /** @var list<string> the same without those that name a section */
    public readonly array $rest;

    /** @var list<array{kinds: list<string>, rest: list<string>}> the sections that are named, the strongest first, and the other words of each */
    public readonly array $sections;

    /** @var list<string> small words before a name that is not called so: "Yeni Beton" where there is only "Bakı Beton" */
    public readonly array $missed;

    /** The day that was named. */
    public readonly ?Carbon $day;

    /** The first day of the month that was named, or of the one that the day is in. */
    public readonly ?Carbon $month;

    /** @var array<string, string> a word as it was typed */
    private array $typed = [];

    /** @param ?Kinds $kinds  knows the names that the person may see */
    public function __construct(string $text, ?Kinds $kinds = null)
    {
        foreach (explode(' ', Text::clean(mb_scrub($text))) as $word) {
            $this->typed[Text::words($word)[0] ?? ''] ??= preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $word);
        }
        $said = ' '.implode(' ', Text::words($text)).' ';
        foreach (self::PAIRS as $pair => $one) {
            $said = preg_replace("/(?<= ){$pair}/", $one, $said);
        }
        $said = preg_replace_callback('/(?<= )('.implode('|', array_keys(self::SAME)).')'.self::ENDINGS.'(?= )/', fn (array $word) => self::SAME[$word[1]], $said);
        $said = self::dates(array_values(array_filter(explode(' ', $said), fn (string $word) => $word !== '')));
        $is = fn (string $words, string $word) => preg_match("/^(?:{$words}|(?:".self::BESIDES.')'.self::ENDINGS.')$/', $word) === 1;
        // No name has a question mark.
        $isOfName = fn (string $word, int $place) => $kinds && $is(self::SMALL, $word) && ($kinds->isName($said[$place - 1] ?? '?', $word) || $kinds->isName($word, $said[$place + 1] ?? '?'));
        $tells = array_values(array_filter($said, fn (string $word, int $place) => ! $is(self::ASKING, $word) || $isOfName($word, $place), ARRAY_FILTER_USE_BOTH));
        // One word alone is what is looked for, whatever it is. Of several that only ask nothing is left: "nə var, nə yox".
        $words = $tells !== [] || count($said) === 1 ? ($tells ?: $said) : array_values(preg_grep('/^(?:'.self::ASKING.')$/', $said, PREG_GREP_INVERT));
        $without = fn (string $names, array $words) => array_values(preg_grep("/^(?:{$names})".self::ENDINGS.'$/', $words, PREG_GREP_INVERT));
        $named = array_filter(self::KINDS, fn (string $name) => $without($name, $words) !== $words, ARRAY_FILTER_USE_KEY);
        if (array_intersect(array_merge(...array_values($named)), self::NUMBERED)) {
            $words = self::figures($words);
        }
        $this->words = array_map(self::soft(...), $words);
        $this->rest = array_map(self::soft(...), $names = $without(implode('|', array_keys(self::KINDS)), $words));
        $isCalled = fn (string $word) => in_array($word, $names, true) && preg_match('/^\D+$/', $word);
        $this->missed = array_values(array_filter($said, fn (string $word, int $place) => preg_match('/^(?:yeni|boyuk|kicik)$/', $word) && ! $isCalled($word) && $isCalled($said[$place + 1] ?? ''), ARRAY_FILTER_USE_BOTH));
        $about = array_values(array_filter($this->rest, fn (string $word) => ! self::isDate($word)));
        // "Kərpic gəlib" is about goods, "Elşən gəlib" about a master.
        $named = array_map(fn (array $of) => $of === ['receipts', 'attendance'] && $about && $kinds ? [$kinds->isMaster($about) ? 'attendance' : 'receipts'] : $of, $named);
        $this->sections = array_map(fn (string $name, array $of) => ['kinds' => $of, 'rest' => array_map(self::soft(...), $without($name, $words))], array_keys($named), $named);
        $date = array_values(array_filter($this->rest, self::isDate(...)))[0] ?? '.';
        $first = self::firstOf($date);
        [$this->day, $this->month] = [$date[0] === '.' ? null : $first, $first?->copy()->startOfMonth()];
    }

    /** As it was typed, with its own letters. */
    public function typed(string $word): string
    {
        return $this->typed[strtolower($word)] ?? strtolower($word);
    }

    /** "25.12.2026", and also "25.12.", ".12." and ".2026": a day without its year, a whole month and a whole year. */
    public static function isDate(string $word): bool
    {
        return preg_match('/^(\d{1,2})?\.\d{2}\.(\d{4})?$|^\.20\d{2}$/', $word) === 1;
    }

    /** @return list<string> what the word may be without its endings, the longest first: "sementin" is "sementi" or "sement" */
    public static function stems(string $word): array
    {
        [$word, $stems] = [strtolower($word), []];
        for ($length = mb_strlen($word) - 1; $length >= 3; $length--) {
            if (preg_match('/^'.self::ENDINGS.'$/', mb_substr($word, $length))) {
                $stems[] = self::soft(mb_substr($word, 0, $length));
            }
        }

        return $stems;
    }

    /** How a word sounds: whoever hears mixes up voiced and voiceless sounds and writes vowels as he likes. "Simənd" and "cement" are "sement". */
    public static function sound(string $word): string
    {
        $sound = strtr(strtolower($word), ['p' => 'b', 't' => 'd', 'q' => 'k', 'g' => 'k', 'x' => 'h', 'z' => 's', 'c' => 's', 'j' => 's', 'f' => 'v', 'w' => 'v']);

        return preg_replace(['/^[aeiouy]+/', '/(?<=.)[aeiouy]+/', '/(.)\1+/'], ['a', '', '$1'], $sound);
    }

    /** @return ?string the name of a section that sounds like this word: "grafiki" is "qrafik". Words that only ask are not guessed: "Qədir" is a name and not "qədər" */
    public static function heard(string $word): ?string
    {
        static $sounds;
        $sounds ??= array_map(self::sound(...), array_combine($named = self::named(), $named));
        [$best, $least] = [null, PHP_INT_MAX];
        foreach ([strtolower($word), ...array_map(strtolower(...), self::stems($word))] as $form) {
            $sound = self::sound($form);
            // Many short words sound the same.
            foreach (strlen($form) > 4 || preg_match('/[b-z]{3}/', $sound) ? array_keys($sounds, $sound, true) : [] as $name) {
                $far = levenshtein($form, $name);
                if ($far < $least && $far <= (strlen($form) < 7 ? 1 : 2)) {
                    [$best, $least] = [$name, $far];
                }
            }
        }

        return $best;
    }

    /** @return list<string> the names of the sections as plain words: "qali[qgb]" is "qaliq", "qalig" and "qalib", and "qal(?:ir|di)" is "qalir" and "qaldi" */
    private static function named(): array
    {
        preg_match_all('/(?:[^|(\[]|\([^)]*\)|\[[^\]]*\])+/', implode('|', array_keys(self::KINDS)), $names);
        $words = [];
        foreach ($names[0] as $name) {
            preg_match('/^([^(\[]*)(?:\[(.*)\]|\(\?:(.*)\)(.*))?$/', $name, $parts);
            $ends = ($parts[2] ?? '') !== '' ? str_split($parts[2]) : explode('|', $parts[3] ?? '');
            array_push($words, ...array_map(fn (string $end) => $parts[1].$end.ltrim($parts[4] ?? '', '?'), $ends));
        }

        return $words;
    }

    /** The last letter of a word changes before an ending: "torpaq" and "torpağı", "dirək" and "dirəyi". See Words. */
    private static function soft(string $word): string
    {
        return preg_match('/^[a-z]{3,}[qgky]$/', $word) ? substr($word, 0, -1).(in_array($word[-1], ['q', 'g'], true) ? 'Q' : 'K') : $word;
    }

    /**
     * Days as they stand in documents: "dünənki" is 31.12.2026, "25 dekabr" is 25.12., "dekabrın 25-i" too.
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function dates(array $words): array
    {
        $dates = [];
        for ($i = 0; $i < count($words); $i++) {
            $word = $words[$i];
            if (preg_match('/^('.implode('|', array_keys(self::DAYS)).')(k[iu])?'.self::ENDINGS.'$/', $word, $day)) {
                $dates[] = today()->addDays(self::DAYS[$day[1]])->format('d.m.Y');
            } elseif (preg_match('/^ay([01])$/', $word, $ago)) {
                $dates[] = today()->startOfMonth()->subMonths((int) $ago[1])->format('.m.Y');
            } elseif (preg_match('/^('.implode('|', self::MONTHS).')([iu]n|[iu]|d[ae](k[iu])?)?$/', $word, $month)) {
                $before = self::figures($dates);
                $day = $before !== [] && self::isDay(end($before)) ? array_pop($before) : null;
                $dates = $day === null ? $dates : $before;
                if ($day === null && self::isDay(self::figures(array_slice($words, $i + 1))[0] ?? '')) {
                    $after = self::figures(array_slice($words, $i + 1));
                    [$day, $words, $i] = [$after[0], $after, 0];
                }
                $year = preg_match('/^(20\d\d)(-?[a-z]{1,4})?$/', $words[$i + 1] ?? '', $year) ? $year[1] : '';
                $i += $year === '' ? 0 : 1;
                $dates[] = ($day === null ? '' : sprintf('%02d', $day)).sprintf('.%02d.', array_search($month[1], self::MONTHS, true) + 1).$year;
            } elseif (preg_match('/^(20\d\d)(-?c[iu])?$/', $word, $year) && preg_match('/^il'.self::ENDINGS.'$/', $words[$i + 1] ?? '')) {
                $dates[] = '.'.$year[1];
            } else {
                $dates[] = self::written($word) ?? $word;
            }
        }

        return $dates;
    }

    /** A day in figures as it stands in documents: "2.12.2026", "28/12/26", "2026-12-28", "28.12" and "28.12.2026-cı" are written in many ways. Anything else may be a size or a code. */
    private static function written(string $word): ?string
    {
        $word = preg_replace('/(?<=\d)-?[a-z]{1,4}$/', '', $word);
        $isDay = preg_match('~^(?<day>\d\d?)[./-](?<month>\d\d?)[./-](?<year>20\d\d)$|^(?<day>\d\d?)[./-](?<month>\d\d)[./-](?<year>[23]\d)$|^(?<year>20\d\d)[./-](?<month>\d\d?)[./-](?<day>\d\d?)$'
            .'|^(?<day>\d\d?)\.(?<month>\d\d)$|^(?<month>\d\d?)\.(?<year>20\d\d)$~J', $word, $found);
        [$day, $month, $year] = [$found['day'] ?? '', $found['month'] ?? '', $found['year'] ?? ''];
        if (! $isDay || $month < 1 || $month > 12 || $day !== '' && ! self::isDay($day)) {
            return null;
        }

        return ($day === '' ? '' : sprintf('%02d', $day)).sprintf('.%02d.', $month).(strlen($year) === 2 ? "20{$year}" : $year);
    }

    private static function isDay(string $word): bool
    {
        return preg_match('/^\d{1,2}$/', $word) === 1 && $word >= 1 && $word <= 31;
    }

    /** The last such day that has been, or the first day of the last such month. */
    private static function firstOf(string $date): ?Carbon
    {
        [$day, $month, $year] = [...explode('.', $date), '', ''];
        if (! checkdate((int) $month, (int) ($day ?: 1), (int) ($year ?: 2024))) {
            return null;
        }
        $found = Carbon::createFromDate((int) ($year ?: today()->year), (int) $month, (int) ($day ?: 1))->startOfDay();

        return $year === '' && $found->isFuture() ? $found->subYear() : $found;
    }

    /**
     * Numbers that were said in words, and "25-ci": a program that hears writes them as it likes.
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function figures(array $words): array
    {
        [$figures, $sum, $part] = [[], null, 0];
        foreach ([...$words, null] as $word) {
            // "Onuncu" is ten, "ikinci" two.
            $number = $word === null ? null : self::NUMERALS[preg_replace('/(?<=.)[iu]nc[iu]$/', '', $word)] ?? self::NUMERALS[preg_replace('/(?<=.)nc[iu]$/', '', $word)] ?? null;
            if ($number !== null) {
                [$sum, $part] = match ($number) {
                    1000 => [($sum ?? 0) + max(1, $part) * 1000, 0],
                    100 => [$sum ?? 0, max(1, $part) * 100],
                    default => [$sum ?? 0, $part + $number],
                };

                continue;
            }
            if ($sum !== null) {
                [$figures[], $sum, $part] = [(string) ($sum + $part), null, 0];
            }
            if ($word !== null) {
                $figures[] = preg_replace('/^(\d{1,9})-?(?:[iu]?nc[iu]|c[iu])?'.self::ENDINGS.'$/', '$1', $word);
            }
        }

        return $figures;
    }
}
