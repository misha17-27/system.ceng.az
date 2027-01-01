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

    /** What is said in several words or by a verb, and the one word that stands for it here. An ending may follow. */
    private const PAIRS = [
        'bu gun(ku)?(?= )|seqodnya(?= )' => 'bugun', '(vcera|dun)(?= )' => 'dunen', 'zavtra(?= )' => 'sabah', 'bu ay(ki|in|da)?(?= )' => 'ay0', 'kecen ay(ki|in|da)?(?= )' => 'ay-1', 'gelen ay(ki|in|da)?(?= )' => 'ay1', 'gelen hefte(ki|nin|de)?(?= )' => 'heftelik', '(emek|is) haqq[iu]?' => 'maas', 'hesab faktura' => 'faktura',
        'ne [gk][ea][dt][aei]r(d[iu]r)?(?= )' => 'ne', 'geri qal(ir|an|ib)(?= )' => 'gecikir', 'smetadan kenar' => 'kenar', 'plan( ve)? fakt' => 'fakt', 'yekun hesabat' => 'yekunhesabat',
        // The pages that the site itself calls by several words.
        'butun xerc' => 'butunxerc', 'elave xerc' => 'xerc', 'gundelik hesabat' => 'hesabat', 'binalar ?arasi kocurme' => 'kocurme', 'ustalar ve texnika' => 'razilasma', 'cizgiler(le| ile) yoxlama' => 'yoxlama', 'sesli komekci' => 'komekci',
        'eraziye baxis' => 'baxis', '(sifarisci|musteri)[a-z]* hesablasma' => 'musteriborcu', 'hesablasma cixaris' => 'hesablasma', 'material sifaris' => 'materialsifaris', 'techizatci[a-z]* sifaris' => 'satinalma',
        'muqavile[a-z]* ([^ ]+ )?deyis(di|ib|ir)' => 'deyisiklik',
        // Who has brought it, what was moved, who has not reported, and the work of this week and the next.
        'getir(il)?(ib|di|en|mis|meyib)[a-z]*(?= )' => 'qebul', 'kocur(?!me)[a-z]*(?= )' => 'kocurme', 'hesabat[a-z]* (kim )?(gonder(il)?|ver(il)?|yaz(il)?)mey(ib|en)[a-z]*(?= )' => 'nezaret',
        '(bu|novbeti) hefte(ki|nin|de)?(?= )' => 'heftelik',
        // Money that is spent, paid, earned and owed. "Borclu" alone is a name.
        'xercle[a-z]*(?= )' => 'xerc', 'qazan(d[iu]|mis|ir|ib)[a-z]*(?= )|gelir (ve )?xerc[a-z]*(?= )' => 'netice', 'ode(d[iu]|mis|y|nd|nib|nil[iu]b|nilmis|mek)[a-z]*(?= )' => 'odenis', 'oden(il)?me(yib|yen|mis)[a-z]*(?= )' => 'odenilmeyib',
        'odemeli[a-z]*(?= )|borclu(d[iu]r|lar|yam|yuq)[a-z]*(?= )' => 'borc', 'borclu(?= (techizatci|usta|podratci|sifarisci|musteri))' => 'borc', '(vaxti kec(ib|en|mis)|gecikmis)[a-z]*(?= )' => 'gecikir',
        // Who owes us, and what the customer has paid.
        'bize (([^ ]+ )*?)borc[a-z]*(?= )' => '$1musteriborcu', 'borc[a-z]* (olan )?(sifarisci|musteri)[a-z]*(?= )' => 'musteriborcu',
        '(sifarisci|musteri)[a-z]* (((?!techizatci|usta|podratci)[^ ]+ )*?)(borc|odenis|odeme|avans)[a-z]*(?= )' => '$2musteriborcu',
        // Goods come and people come. Without any of these words it may be either.
        'qebul (olun|edil)[a-z]*(?= )' => 'gelib', '((kim|usta|isci|fehle|adam|podratci|briqada|nefer)(l[ae]r)? ([^ ]+ )*?|ise )gel(ib|en|di|meyib|meyen|medi)' => '$1davamiyyet',
        '(ne|mal|material|yuk)(l[ae]r)? gel(ib|di|meyib|medi)' => 'qebul', 'gelen(?= (mal|material|malzeme|yuk))' => 'qebul', '(ne|mal|material|yuk)(l[ae]r)? gel(ir|ecek|meli)' => 'yolda',
    ];

    /** What people call each other, and how the site calls them. */
    private const SAME = ['prorab' => 'icraci', 'muhasib' => 'maliyye', 'direktor' => 'rehber', 'mudir' => 'rehber'];

    /** What kind of company it is says nothing without its name. */
    public const COMPANY = ['mmc', 'asc', 'qsc', 'llc', 'ltd', 'ooo'];

    /** The words that name a section of the site, the strongest first: "Metal Servis təchizatçısının borcu" is about the debt. Some name two. */
    private const KINDS = [
        'musteriborcu' => ['settlements'], 'yekunhesabat' => ['summary'], 'butunxerc' => ['costs'], 'materialsifaris' => ['requests'],
        'borc|dolq' => ['debts'], 'kassa|bank|pul|hesab' => ['cash'], 'qali[qg]|ehtiyat|ostatok|ostatk' => ['balances'], 'deyisikli[kgy]' => ['changes'], 'smeta' => ['estimates'],
        'invoys|faktura|fatura|hesab-faktura' => ['invoices'], 'odenis|odeme|avans|oplat' => ['payments'], 'xerc|rasxod' => ['expenses'], 'sifaris|siparis|teleb|telebname|zayavk|zakaz' => ['requests', 'orders'], 'satinalma|alis' => ['orders'],
        'qebul|qaime|nakladnoy|nakladna' => ['receipts'], 'kocurme|transfer' => ['transfers'], 'hesabat|rapor|otcet|otcot' => ['reports'], 'qrafi[kgy]' => ['works'], 'tapsiri[qg]|zadac' => ['tasks'], 'hazirli[qg]' => ['preparations'],
        'cizgi|certyoj|certej' => ['drawings'], 'muqavile|sozlesme|dogovor|doqovor' => ['contracts'], 'teklif' => ['offers'], 'baxis' => ['visits'], 'davamiyyet|tabel' => ['attendance'], 'maas|zarplat' => ['salaries'],
        'razilasma' => ['deals'], 'gozle(?:yir|yen)' => ['waiting'], 'tesdi[qg]' => ['approvals'], 'nezaret' => ['control'], '(?:plan-)?fakt|budce' => ['planfact'], 'hesablasma' => ['statement'],
        'netice|menfeet|qazanc|zerer|rentabelli[kgy]|gelir(?:i|in|imiz|ler)' => ['results'], 'yoxlama|ferq' => ['check'], 'kenar' => ['extras'], 'tender' => ['tenders'], 'texnika|masin' => ['machines'],
        'istirahet|bayram|mezuniyyet|xesteli[kgy]' => ['daysoff'], 'bildiris' => ['notices'], 'telimat' => ['guide'], 'komekci' => ['assistant'], 'bal' => ['score'], 'parol|sifre' => ['password'], 'jurnal' => ['journal'], 'panel' => ['panel'],
    ];

    /** What has become of something. It names a section only if nothing of KINDS does: "Jurnalda kim nə dəyişib" is about the journal. */
    private const VERBS = [
        'yekun' => ['summary'], 'heftelik' => ['works'], 'nefer' => ['attendance'], 'qal(?:ir|di|an|ib|mayib|madi|mir)|azal(?:ib|ir)|tuken(?:ib|ir|di)|ostalos' => ['balances'], 'deyis(?:di|ib|ir)|razilasdirilmamis' => ['changes'],
        'gelir' => ['results', 'orders', 'balances'], 'gelecek|gelmeli|yolda|catismir|catmir|catismayan|alma(?:q|liyam|liyiq)|alin(?:acaq|mali|ib|mayib)' => ['orders', 'balances'], 'gorul(?:ub|en|ur|mus)' => ['reports'],
        'bitir|bitecek|bitme|baslayir|baslayacaq|baslayib|baslama|qurtarir|qurtaracaq' => ['works'], 'bit(?:ib|di)|qurtar(?:ib|di)' => ['balances', 'works'], 'gel(?:ib|en|di|meyib|meyen|medi)' => ['receipts', 'attendance'],
        'odenilmeyib' => ['unpaid'], 'gecik(?:ir|en|ib|me)' => ['control'],
    ];

    /** Who and where. Anything else says more: "Ustalara nə qədər qalıb" is about the balance. */
    private const PLACES = [
        'tec(?:hizatci|izatci)|tedarikci|tedarukcu|postavsik' => ['suppliers'], 'sifarisci|musteri|zakazcik' => ['customers'], 'usta|briqada|briqadir|podratci|isci|fehle|raboci' => ['performers'], 'emekdas|komanda|istifadeci' => ['staff'], 'layihe|obyekt|proekt' => ['projects'], 'anbar|ambar|sklad|depo' => ['stock'],
    ];

    private const SECTIONS = self::KINDS + self::VERBS + self::PLACES;

    /** As people write Russian words in Latin letters. */
    private const CYRILLIC = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'q', 'д' => 'd', 'е' => 'e', 'ё' => 'o', 'ж' => 'j', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r',
        'с' => 's', 'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'x', 'ц' => 's', 'ч' => 'c', 'ш' => 's', 'щ' => 's', 'ъ' => '', 'ы' => 'i', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
    ];

    /** What is known by its number. Only there "beş" is 5: elsewhere "İki mərtəbəli" is a name. */
    private const NUMBERED = ['changes', 'invoices', 'payments', 'expenses', 'requests', 'orders', 'receipts', 'transfers', 'approvals'];

    /** Questions, requests and small words. They say nothing about what is looked for. */
    private const ASKING = 'ne|nece|neceye|neceyedir|qeder|qederdir|hansi|hansidir|hansilar|hara|haraya|harada|haradadir|hardadir|hardadi|haradan|hardan|kim|kime|kimin|kimde|kimdir|kimdedir|kimler|nedir|niye|hacan|'
        .'var|varmi|vardir|varimi|yox|yoxdur|yoxsa|goster|gosterin|gostersin|tap|tapin|tapmaq|ac|acin|acmaq|axtar|axtarin|axtarmaq|de|deyin|deyersen|soyle|soyleyin|bax|baxaq|baxmaq|ver|verin|getir|getirin|'
        .'yaz|yazin|yazmaq|isteyirem|isteyirik|lazimdir|lazim|olar|olarmi|zehmet|olmasa|xahis|edirem|et|ele|elemek|etmek|olan|olanlar|olub|olunub|olunan|vermisik|verdik|verilib|edilen|edilib|yazilan|menim|mene|mende|bize|bizim|bizde|onun|ve|ile|ucun|uzre|haqqinda|haqda|barede|aid|nomreli|sayli|na|za|po|skolko|gde|'
        .'bu|hemin|indi|hele|en|son|sonuncu|axirinci|yeni|butun|hami|hamisi|hamisini|her|daha|cari|hefte|hefteki|getdi|oldu|deyis|deyismek|dusub|qeyd|boyuk|kicik|cox|az|isleyir|isleyen|edir|edib|etmeli|etmeliyem|gorum|gore|bilmek|bilerem';

    /** The same, but with endings: "telefonu", "nömrəsi", "işləri". An ending has the sound of its word: "İsa" is not "işə", and "Adilə" has nothing to do with "ad". */
    private const BESIDES = '(?:telefon|unvan|ad|mal(?!a$)|material|mehsul|miqdar|melumat|siyahi|vaxt|ay)(?![a-z]*e)|(?:nomre|is|qiymet|mebleg|sened|sehife|bolme|movqe|malzeme|gun|tarix|veziyyet|il|eded)(?![a-z]*a)';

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

    /**
     * @param  ?Kinds  $kinds  knows the names that the person may see
     * @param  array<string, string>  $read  words that are to be read in another way: see read() and heard()
     */
    public function __construct(string $text, ?Kinds $kinds = null, array $read = [])
    {
        $said = ' ';
        foreach (explode(' ', Text::clean(mb_scrub($text))) as $word) {
            $one = Text::words($word)[0] ?? '';
            $said .= ltrim(($read[$one] ?? $one).' ');
            foreach (explode(' ', $read[$one] ?? $one) as $part) {
                $typed = preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $word);
                $this->typed[$part] ??= $typed;
                $this->typed[strtolower(self::soft($part))] ??= $typed;
            }
        }
        foreach (self::PAIRS as $pair => $one) {
            $said = preg_replace("/(?<= )(?:{$pair})(?=".self::ENDINGS.' )/', $one, $said);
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
        $named = array_filter(self::SECTIONS, fn (string $name) => $without($name, $words) !== $words, ARRAY_FILTER_USE_KEY);
        if (array_intersect(array_merge(...array_values($named)), self::NUMBERED)) {
            $words = self::figures($words);
        }
        $this->words = array_map(self::soft(...), $words);
        $this->rest = array_map(self::soft(...), $names = $without(implode('|', array_keys(self::SECTIONS)), $words));
        $isCalled = fn (string $word) => in_array($word, $names, true) && preg_match('/^\D+$/', $word);
        $this->missed = array_values(array_filter($said, fn (string $word, int $place) => preg_match('/^(?:yeni|boyuk|kicik)$/', $word) && ! $isCalled($word) && $isCalled($said[$place + 1] ?? ''), ARRAY_FILTER_USE_BOTH));
        $about = array_values(array_filter($this->rest, fn (string $word) => ! self::isDate($word)));
        $verbs = array_merge([], ...array_values(array_intersect_key($named, self::VERBS)));
        $named = array_map(fn (array $of) => self::meant($of, $verbs, $about, $kinds), array_intersect_key($named, self::KINDS) ? array_diff_key($named, self::VERBS) : $named);
        $this->sections = array_map(fn (string $name, array $of) => ['kinds' => $of, 'rest' => array_map(self::soft(...), $without($name, $words))], array_keys($named), $named);
        $date = array_values(array_filter($this->rest, self::isDate(...)))[0] ?? '.';
        $first = self::firstOf($date);
        [$this->day, $this->month] = [$date[0] === '.' ? null : $first, $first?->copy()->startOfMonth()];
    }

    /**
     * What a word names depends on what else was said.
     *
     * @param  list<string>  $kinds
     * @param  list<string>  $verbs  what the verbs name
     * @param  list<string>  $about  names
     * @return list<string>
     */
    private static function meant(array $kinds, array $verbs, array $about, ?Kinds $known): array
    {
        return match ($kinds) {
            // "Kərpic gəlib" is about goods, "Elşən gəlib" about a master.
            ['receipts', 'attendance'] => $about && $known ? [$known->isMaster($about) ? 'attendance' : 'receipts'] : $kinds,
            // "Sement gəlir" is on its way, "gəlir nə qədərdir" asks for the income.
            ['results', 'orders', 'balances'] => $about ? ['orders', 'balances'] : ['results'],
            // Whoever is named may be a supplier, a master or a customer.
            ['debts'], ['settlements'], ['statement'] => $about ? ['debts', 'settlements'] : $kinds,
            // What is paid too late or not at all is an invoice.
            ['invoices'], ['payments'] => match (true) {
                in_array('unpaid', $verbs, true) => ['unpaid'],
                in_array('control', $verbs, true) => ['overdue'],
                default => $about && $kinds === ['payments'] ? ['payments', 'settlements'] : $kinds,
            },
            default => $kinds,
        };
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

    /** Voiced and voiceless sounds are mixed up by whoever hears. */
    private const CONFUSED = ['p' => 'b', 't' => 'd', 'q' => 'k', 'g' => 'k', 'x' => 'h', 'z' => 's', 'c' => 's', 'j' => 's', 'f' => 'v', 'w' => 'v'];

    /** How a word sounds: whoever hears writes vowels as he likes. "Simənd" and "cement" are "sement". */
    public static function sound(string $word): string
    {
        return preg_replace(['/^[aeiouy]+/', '/(?<=.)[aeiouy]+/', '/(.)\1+/'], ['a', '', '$1'], strtr(strtolower($word), self::CONFUSED));
    }

    /** How many letters are different to the ear: "barj" is one letter away from "borc". */
    public static function far(string $one, string $other): int
    {
        return levenshtein(strtr(strtolower($one), self::CONFUSED), strtr(strtolower($other), self::CONFUSED));
    }

    /** The same in the letters of the site: "смета" is "smeta", "sifarish" is "sifariş" and "iş-qrafiki" is two words. Only for a word that is in no name: "İshaq" and "Əl-Xan" are names. */
    public static function read(string $word): string
    {
        // An ending follows an apostrophe: "Metal'ın".
        $word = preg_replace('/[\'`’‘ʼ]/u', '', strtr($word, self::CYRILLIC));

        return strtr(preg_replace('/(?<=\p{L})[^\p{L}\p{N} ]+(?=\p{L})/u', ' ', $word), ['sh' => 's', 'ch' => 'c']);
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
                $far = self::far($form, $name);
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
        preg_match_all('/(?:[^|(\[]|\([^)]*\)|\[[^\]]*\])+/', implode('|', array_keys(self::SECTIONS)), $names);
        $words = [];
        foreach ($names[0] as $name) {
            preg_match('/^([^(\[]*)(?:\[(.*)\]|\(\?:(.*)\)(.*))?$/', $name, $parts);
            $ends = ($parts[2] ?? '') !== '' ? str_split($parts[2]) : explode('|', $parts[3] ?? '');
            array_push($words, ...array_map(fn (string $end) => $parts[1].$end.ltrim($parts[4] ?? '', '?'), $ends));
        }

        return $words;
    }

    /** The last letter of a word changes before an ending: "torpaq" and "torpağı", "dirək" and "dirəyi". See Words. */
    public static function soft(string $word): string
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
            } elseif (preg_match('/^ay(-?[01])$/', $word, $month)) {
                $dates[] = today()->startOfMonth()->addMonths((int) $month[1])->format('.m.Y');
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
