<?php

namespace App\Models;

use App\Support\Labour\Undone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Route;

/** A notification for one person. Written by App\Support\Notices. */
class Notice extends Model
{
    public const TYPES = [
        'request' => 'Material sifarişi', 'order_check' => 'Təchizatçıya sifarişi yoxlayın', 'report' => 'Hesabat təsdiq gözləyir', 'returned' => 'Hesabat geri qaytarılıb', 'report_due' => 'Gündəlik hesabat göndərilməyib',
        'due' => 'Ödəniş vaxtı yaxınlaşır', 'late' => 'Ödəniş vaxtı keçib', 'extra' => 'Material yoxlama gözləyir', 'task' => 'Yeni tapşırıq',
        'tender' => 'Tender üzrə xatırlatma', 'offer' => 'Qiymət təklifi təsdiq gözləyir', 'offer_back' => 'Qiymət təklifi geri qaytarılıb', 'offer_ok' => 'Qiymət təklifi təsdiqlənib', 'contract' => 'Yeni müqavilə',
        'difference' => 'Smeta yoxlaması üzrə sual', 'preparation' => 'Hazırlıq işi',
        'work_start' => 'İşin başlanması yaxınlaşır', 'work_late' => 'İş plandan geri qalır', 'work_material' => 'İşin materialı gecikir', 'purchase' => 'Materialın son alış günü', 'delivery' => 'Materialın çatdırılması', 'surplus' => 'Artıq sifariş',
        'approval_ask' => 'Materialı təsdiqləyin', 'approval_due' => 'Sifarişçinin təsdiqi gözlənilir', 'approval_check' => 'Təsdiq sorğusunu yoxlayın', 'approval_back' => 'Təsdiq sorğusu geri qaytarılıb', 'approval_answer' => 'Təsdiq sorğusunun nəticəsi',
        'approval_rule' => 'Təsdiq qaydasını yoxlayın', 'misfit' => 'Gələn material təsdiqlənmiş deyil',
        'handout' => 'Material sahəyə verilməlidir',
        'transfer_ask' => 'Material köçürməsini təsdiqləyin', 'transfer_answer' => 'Material köçürməsinin nəticəsi',
        'reserve' => 'Rezervi dəyişmək lazımdır',
        'change' => 'Müqavilə dəyişikliyi', 'change_ask' => 'Dəyişikliyə cavab verin', 'change_due' => 'Dəyişikliyə cavab gözlənilir', 'change_result' => 'Dəyişikliyin nəticəsi',
        'change_work' => 'İş qrafiki dəyişib', 'change_stock' => 'Materialın həcmi dəyişib',
        'terms' => Undone::KINDS['terms'], 'wage_price' => Undone::KINDS['wage_price'], 'accrual' => Undone::KINDS['accrual'], 'salary' => Undone::KINDS['salary'], 'package' => Undone::KINDS['package'], 'montage' => Undone::KINDS['montage'], 'wage_over' => Undone::KINDS['wage_over'],
        'accrual_back' => 'Hesablama rədd edilib', 'montage_off' => 'Montajı olan invoys ləğv edilib', 'wages' => 'Maaşlar təsdiqlənib',
        'cost' => 'Xərc smeta planını keçib',
    ];

    /** The right that opens the page it leads to, see User. */
    private const RIGHTS = [
        'request' => 'seesRequests', 'order_check' => 'seesPurchases', 'report' => 'seesReports', 'returned' => 'seesReports', 'report_due' => 'writesReports',
        'due' => 'seesMoney', 'late' => 'seesMoney', 'extra' => 'seesStock', 'task' => 'seesTasks',
        'tender' => 'seesTenders', 'offer' => 'seesTenders', 'offer_back' => 'seesTenders', 'offer_ok' => 'seesTenders', 'contract' => 'seesContracts',
        'difference' => 'checksDrawings', 'preparation' => 'seesPreparations',
        'work_start' => 'seesSchedule', 'work_late' => 'seesSchedule', 'work_material' => 'seesSchedule', 'purchase' => 'seesSchedule', 'delivery' => 'seesPurchases', 'surplus' => 'seesPurchases',
        'approval_ask' => 'isOutsider', 'approval_due' => 'seesApprovals', 'approval_check' => 'editsApprovals', 'approval_back' => 'editsApprovals', 'approval_answer' => 'seesApprovals', 'approval_rule' => 'sendsApprovals', 'misfit' => 'seesStock',
        'handout' => 'seesStock',
        'transfer_ask' => 'decidesTransfers', 'transfer_answer' => 'seesStock',
        'reserve' => 'reservesStock',
        // Whoever is told that a work or a material has changed need not see what the contract is about.
        'change' => 'seesChanges', 'change_ask' => 'isOutsider', 'change_due' => 'seesChanges', 'change_result' => 'seesChanges', 'change_work' => 'seesSchedule', 'change_stock' => 'seesStock',
        'terms' => 'seesWorkers', 'wage_price' => 'seesWorkers', 'accrual' => 'seesWorkers', 'salary' => 'seesWorkers', 'package' => 'seesWorkers', 'montage' => 'seesWorkers', 'wage_over' => 'seesWorkers',
        'accrual_back' => 'seesWorkers', 'montage_off' => 'seesWorkers', 'wages' => 'editsMoney',
        'cost' => 'isDirector',
    ];

    protected $table = 'notifications';

    protected $keyType = 'string';

    public $incrementing = false;

    protected function casts(): array
    {
        return ['data' => 'array', 'read_at' => 'datetime'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** Someone who has left the team does not read about its project any more, and someone who has changed the role about the old work. */
    public function scopeFor(Builder $query, User $user): void
    {
        $query->where('notifiable_type', $user->getMorphClass())->where('notifiable_id', $user->id)
            ->whereIn('project_id', $user->visibleProjects(tenders: true)->select('projects.id'))
            ->whereIn('type', array_keys(array_filter(self::RIGHTS, fn (string $right) => $user->$right())));
    }

    /** The page it is about. That page checks the rights itself. */
    public function url(): string
    {
        [$kind, $id] = explode(':', $this->subject);

        return match ($kind) {
            'request' => route('requests.show', $id),
            'report' => route('reports.show', $id),
            // What was begun is only to be sent. Of one project the form opens on the day that is missing, and of several the person has to choose.
            'reports' => isset($this->data['draft']) ? route('reports.show', $this->data['draft']) : ($this->data['isOnly'] ? route('reports.create', [$this->project_id, 'gun' => $this->data['day'][0]]) : route('home')),
            'invoice' => route('invoices.show', $id),
            'task' => route('tasks.show', $id),
            'extras' => route('stock', $id),
            'handouts' => route('stock', $id).'#verilecek',
            'reserve' => route('stock.reserve', explode('/', $id)),
            'tender' => route('tenders.show', $id),
            'offer' => route('offers.show', $id),
            'contract' => route('contracts.show', $id),
            'difference' => route('gaps.show', explode('/', $id)),
            'preparations' => route('preparations', explode('/', $id)[0]),
            'cost' => route('summary.plan', ['layihe' => $id]),
            // Which request has changed it stands behind the project, see Enactment::tell().
            'schedule' => route('schedule', explode('/', $id)[0]),
            'materials' => route('schedule', [$id, 'gorunus' => 'materiallar']),
            'order' => route('orders.show', $id),
            'approval' => route('approvals.show', $id),
            'approval_rules' => route('approvals.rules', $id),
            'decision' => route('cabinet.approval', explode('/', $id)),
            'receipt' => route('receipts.show', $id),
            'transfer' => route('transfers.show', $id),
            'change' => route('changes.show', $id),
            'agreement' => route('cabinet.change', explode('/', $id)),
            // The project, one material or nothing if there are several of them, and the request that has changed it.
            'stock' => ([$project, $item] = explode('/', $id)) && $item !== '' ? route('stock.item', [$project, $item]) : route('stock', $project),
            'workers' => route('deals', explode('/', $id)[0]).'#ne-etmeli',
            // Not every page of the masters is there yet, and then the nearest one is.
            'salaries' => Route::has('salaries') ? route('salaries', $id) : route('deals', $id),
            'wages' => Route::has('payments.list') ? route('payments.list', $id) : route('deals', $id),
            'accrual' => Route::has('accruals.show') ? route('accruals.show', $id) : route('deals.show', Accrual::findOrFail($id)->deal_id).'#hesablamalar',
        };
    }
}
