<?php

namespace App\Support\Assistant;

use App\Models\User;
use App\Support\Text;
use Illuminate\Support\Str;

/** What the assistant may be asked in the name of a person: the list that programs read, and the checks of what they send. The answers themselves are in Answers. */
class Assistant
{
    /** What a question may say, by name: the names are those of the parameters in Answers. */
    private const WORDS = [
        'project' => 'Code or part of the name of the project, for example "L-001".',
        'material' => 'Part of the name, the brand or the code of a material, for example "sement" or "B01-005".',
        'text' => 'One or a few words, for example the name or the code of a work.',
        'supplier' => 'Part of the name of the supplier or of what it sells.',
        'performer' => 'Part of the name of the master, crew, contractor or owner of a machine, or of what they do, for example "Rauf" or "suvaqçı".',
        'person' => 'Name of the employee, or a part of it.',
        'day' => 'The day as YYYY-MM-DD. Left out, it is today for attendance, and the last day that has reports for reports.',
        'late' => 'true: only what is overdue.',
    ];

    /** Words that need a right of their own. Whoever does not have it is not told that one may ask so. */
    private const CLOSED = ['performer' => 'seesWages'];

    private const LONGEST = 200;

    /**
     * By name: the right that opens the page with the same figures (see User), the title for the person, what it is about for the program,
     * and the words that it may have. A word with a star has to be there.
     */
    private const QUESTIONS = [
        'projects' => ['searches', 'Layihələr', 'All projects (layihələr) that the person sees: status, customer, dates and percent of completion. Use it first when it is not clear which project is meant.', []],
        'project' => ['searches', 'Layihənin vəziyyəti', 'How one project is doing: percent of completion, estimates, money (goods bought by invoices, what the company has paid, debts to suppliers and masters, what the customer has paid), what is late (works of the schedule, tasks, invoices, deliveries, preparations), reports waiting for approval, changes of the contract that wait and work that nobody has agreed to, the machines (texnika) that stand there, buildings and the team.', ['project']],
        'stock' => ['seesStock', 'Anbar və qalıq', 'How much of a material is left (qalıq) in the store (anbar) and on the site (sahə), what of the store is kept for buildings (binalara ayrılıb) or for requests (sifarişlər üçün ayrılıb) and what is free (sərbəst), and how much is planned, used, on the way and still to be bought. Without a material: everything in the store of one project. Without a project: the balance of the material in all projects.', ['project', 'material']],
        'estimate' => ['seesEstimates', 'Smeta', 'Lines of the estimates (smeta) of one project: planned volume, volume done and left, sale price, cost of one unit and of all. Without a text: the list of estimates and buildings with their sums.', ['project', 'text']],
        'changes' => ['seesChanges', 'Müqavilə dəyişiklikləri', 'Changes of the contract (müqavilə dəyişiklikləri): the sum and the last day of the contract at first and now, what waits to be agreed to (gözləyən dəyişikliklər) and whose turn it is, what was approved last, and work that is done or material that is bought although nobody has agreed to pay for it (razılaşdırılmamış iş). Without a project: all projects where something waits.', ['project']],
        'requests' => ['seesRequests', 'Material sifarişləri', 'Material requests from the site (material sifarişləri): who asked for what, for which building, by which day, and what has become of it: how much is taken from the store, ordered from a supplier, has arrived and is still kept in the store for it. Those still open come first.', ['project']],
        'approvals' => ['seesApprovals', 'Sifarişçinin təsdiqi', 'Materials that the customer (sifarişçi) is asked to agree to before they are bought (təsdiq sorğusu): first those that wait for an answer, with the day until which it is needed, then what was refused, has to be changed or is agreed to, and what the customer wrote. For one project also materials that the site has asked for while nobody has asked the customer yet.', ['project']],
        'purchases' => ['seesPurchases', 'Satınalma', 'Purchases (satınalma): materials that wait for a decision of the buyer, with notes, what the store has and how much of it the request may get, what is to be bought, and orders to suppliers that have not arrived in full, with the day they are expected.', ['project']],
        'suppliers' => ['seesPurchases', 'Təchizatçılar', 'Suppliers (təchizatçılar) with phone, contact person, address and terms of payment.', ['supplier']],
        'debts' => ['seesCash', 'Borclar', 'Debts (borc) and advances (avans) by project: to suppliers, with unpaid invoices, first those that are overdue or due within a week; to masters, crews, contractors and whoever rents out machines (ustalar, briqadalar, podratçılar, texnika) with what waits for approval, but only if the person may know what they are paid; and unpaid expenses such as rent and transport (əlavə xərclər).', ['project', 'supplier', 'performer']],
        'cash' => ['seesCash', 'Kassa və bank', 'Money in the cash boxes (kassa) and bank accounts now, and the last operations: payments to suppliers, to masters and for machines (without a name if the person may not know what they are paid: ustalar və texnika) and for expenses, and what customers have paid.', []],
        'tasks' => ['seesTasks', 'Tapşırıqlar', 'Open tasks (tapşırıqlar) and preparations (hazırlıq işləri): those of the person who asks first, with reports and requests that the person has not finished, then those of others.', ['project', 'person', 'late']],
        'schedule' => ['seesSchedule', 'İş qrafiki', 'Schedule of works (iş qrafiki) of one project: the last day by the plan and the expected one, works that are behind, that go on and that come next, with their days, volumes and who is responsible, and materials for them with the last day to buy (son alış günü). With a text: only the works and materials with these words in the name, the code, the building or the name of the person.', ['project', 'text', 'late']],
        'reports' => ['seesReports', 'Gündəlik hesabatlar', 'Daily reports from the site (gündəlik hesabat): whether approved, works done and what of them exceeds the estimate, how long the machines (texnika) worked, materials used, number of workers, weather, stoppages, the plan for the next day.', ['project', 'day']],
        'attendance' => ['seesWorkers', 'Kim gəlib?', 'Who has come to work (işə gələnlər, davamiyyət) in one project on one day: how many people, who did not come, who worked half a day, who is on leave (məzuniyyət) or ill (xəstəlik), and who has not been marked yet.', ['project', 'day']],
        'control' => ['editsTasks', 'Nəzarət', 'What needs attention (nəzarət) in all projects: who has not handed in the daily report, works behind the schedule, overdue tasks and preparations, requests that wait too long, reports sent back, late deliveries, invoices to be paid.', []],
        'tenders' => ['seesTenders', 'Tenderlər', 'Tenders in work (tenderlər): last day to hand in the offer, stage and who is responsible.', []],
        'notifications' => ['seesTasks', 'Bildirişlər', 'What the system has told the person and has not been read yet (bildirişlər). It stays unread.', []],
        'search' => ['searches', 'Axtarış', 'Looks through everything that the person sees on the site: projects, buildings, tenders, contracts, lines of estimates, materials and how much of them is left, suppliers, masters and contractors with their phones, machines (texnika) and where each of them stands now, employees, works of the schedule, tasks, preparations, daily reports, invoices, payments, expenses, requests, orders, deliveries, transfers, changes of the contract, approvals, drawings and visits. Understands whole phrases in Azerbaijani with endings and small mistakes: a section with a name ("Məktəbin qrafiki", "Metal invoysları"), a number ("sifariş 12"), a day or a month ("dünənki hesabat", "dekabr ödənişləri"). Use it when no other question fits, or to find the page. Gives links to the pages and no sums of money.', ['text*']],
    ];

    public function __construct(private User $user) {}

    /** @return list<array> as the protocol wants them, always in the same order */
    public function tools(): array
    {
        $tools = [];
        foreach (array_filter(array_keys(self::QUESTIONS), $this->knows(...)) as $name) {
            [[, $title, $about], $words] = [self::QUESTIONS[$name], $this->words($name)];
            $known = self::names($words);
            $tools[] = [
                'name' => $name, 'title' => $title, 'description' => $about,
                'inputSchema' => array_filter([
                    'type' => 'object',
                    'properties' => array_combine($known, array_map(fn (string $word) => ['type' => $word === 'late' ? 'boolean' : 'string', 'description' => self::WORDS[$word]], $known)),
                    'required' => self::needed($words),
                ]) + ['additionalProperties' => false],
                'annotations' => ['title' => $title, 'readOnlyHint' => true, 'openWorldHint' => false],
            ];
        }

        return $tools;
    }

    /** Whoever may not ask it does not learn that there is such a question. */
    public function knows(string $name): bool
    {
        return isset(self::QUESTIONS[$name]) && $this->user->{self::QUESTIONS[$name][0]}();
    }

    /**
     * @param  array<string, mixed>  $said
     * @return array{string, bool} the answer, and whether the question has to be put in another way
     */
    public function answer(string $name, array $said): array
    {
        try {
            return [(new Answers($this->user))->{$name}(...$this->checked($this->words($name), $said)), false];
        } catch (UnclearQuestion $question) {
            return [Text::visible($question->getMessage()), true];
        }
    }

    /** @return list<string> that this person may use with the question */
    private function words(string $name): array
    {
        return array_values(array_filter(self::QUESTIONS[$name][3], fn (string $word) => ! isset(self::CLOSED[$word]) || $this->user->{self::CLOSED[$word]}()));
    }

    /** @return list<string> without the stars */
    private static function names(array $words): array
    {
        return array_values(array_map(fn (string $word) => rtrim($word, '*'), $words));
    }

    /** @return list<string> those that had one */
    private static function needed(array $words): array
    {
        return self::names(array_filter($words, fn (string $word) => str_ends_with($word, '*')));
    }

    /** @return array<string, string|bool> only what the question knows; programs also send null, or a number for a code */
    private function checked(array $words, array $said): array
    {
        $known = self::names($words);
        if ($unknown = array_diff(array_map(strval(...), array_keys($said)), $known)) {
            throw new UnclearQuestion('Bu sualda belə söz yoxdur: '.Str::limit(Text::clean(implode(', ', $unknown)), 100).'. '.($known ? 'Ola bilər: '.implode(', ', $known).'.' : 'Sual əlavə söz qəbul etmir.'));
        }
        $right = [];
        foreach ($said as $word => $value) {
            $value = $this->value($word, $value);
            if ($value !== '') {
                $right[$word] = $value;
            }
        }
        if ($missing = array_diff(self::needed($words), array_keys($right))) {
            throw new UnclearQuestion('Bu söz boş qalmamalıdır: '.implode(', ', $missing).'.');
        }

        return $right;
    }

    private function value(string $word, mixed $value): string|bool
    {
        if ($word === 'late') {
            return match (true) {
                is_bool($value) => $value,
                in_array($value, ['true', 'false'], true) => $value === 'true',
                $value === null => '',
                default => throw new UnclearQuestion('late yalnız true və ya false ola bilər.'),
            };
        }
        if ($value !== null && ! is_string($value) && ! is_int($value) && ! is_float($value)) {
            throw new UnclearQuestion("{$word} mətn olmalıdır.");
        }
        $text = Text::visible((string) $value);
        if (mb_strlen($text) > self::LONGEST) {
            throw new UnclearQuestion("{$word} çox uzundur. Bir-iki söz yazın.");
        }
        if ($word === 'day' && $text !== '' && ! (preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $text, $day) && $day[1] >= 2000 && checkdate((int) $day[2], (int) $day[3], (int) $day[1]))) {
            throw new UnclearQuestion('Tarixi belə yazın: '.today()->format('Y-m-d').'.');
        }

        return $text;
    }
}
