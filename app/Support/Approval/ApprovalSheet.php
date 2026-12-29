<?php

namespace App\Support\Approval;

use App\Models\Approval;
use App\Models\ApprovalItem;
use App\Models\ApprovalOption;
use App\Models\Project;
use App\Models\User;
use App\Support\LongTable;
use App\Support\Workbook;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/** Everything that the customer has been asked, and what was said to it: a row for every product of every version. */
class ApprovalSheet
{
    private const COLUMNS = [
        '№' => 6, 'Versiya' => 9, 'Vəziyyət' => 20, 'Material' => 40, 'Bina' => 14, 'Miqdar' => 12, 'Vahid' => 9, 'Məhsul' => 34, 'Marka' => 18, 'Model' => 18, 'Rəng' => 14, 'Ölçü' => 14, 'Texniki göstəricilər' => 40,
        'Razılaşdırılan qiymət, AZN' => 16, 'Seçilib' => 9, 'Göndərib' => 24, 'Göndərilib' => 17, 'Son tarix' => 12, 'Baxılıb' => 17, 'Qərar verib' => 28, 'Qərar vaxtı' => 17, 'Sifarişçinin şərhi' => 40, 'Ləğv səbəbi' => 30,
    ];

    public function __construct(private readonly Project $project, private readonly User $user) {}

    public function filename(): string
    {
        return "{$this->project->code}_sifarisci_tesdiqi.xlsx";
    }

    public function table(): LongTable
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet()->setTitle('Təsdiq');
        $sheet->fromArray(array_keys(self::COLUMNS));
        foreach (array_values(self::COLUMNS) as $index => $width) {
            $sheet->getColumnDimensionByColumn($index + 1)->setWidth($width);
        }
        $sheet->getStyle('A1:W1')->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '011640']], 'alignment' => ['wrapText' => true, 'vertical' => 'center']]);
        // The second row is the pattern of all that follow.
        $sheet->getStyle('A2:W2')->getAlignment()->setVertical('top')->setWrapText(true);
        $sheet->getStyle('F2')->getNumberFormat()->setFormatCode('#,##0.00##');
        $sheet->getStyle('N2')->getNumberFormat()->setFormatCode('#,##0.00##');
        $sheet->getStyle('R2')->getNumberFormat()->setFormatCode('dd.mm.yyyy');
        foreach (['Q2', 'S2', 'U2'] as $place) {
            $sheet->getStyle($place)->getNumberFormat()->setFormatCode('dd.mm.yyyy hh:mm');
        }
        $sheet->freezePane('D2');
        Workbook::forPaper($sheet);
        $table = new LongTable($book);
        $approvals = Approval::visibleTo($this->user)->where('project_id', $this->project->id)->with(['options', 'sender', 'decider', 'items.site', ...array_map(fn (string $name) => "items.{$name}", ApprovalItem::ITEM)])->orderBy('number')->orderBy('version');
        foreach ($approvals->get() as $approval) {
            foreach ($approval->options as $option) {
                $table->add($this->cells($approval, $option), 2);
            }
        }

        return $table;
    }

    /** @return array<string, string|int|float|BigDecimal|null> by column */
    private function cells(Approval $approval, ApprovalOption $option): array
    {
        $price = $this->user->seesAgreedPrices() && $option->price !== null ? decimal($option->price) : null;

        return array_combine(range('A', 'W'), [
            $approval->number, $approval->version, Approval::STATUSES[$approval->status].($approval->status === 'cancelled' && $approval->answer !== null ? ', cavab: '.Approval::STATUSES[$approval->answer] : ''), $approval->items->map(fn (ApprovalItem $row) => "{$row->item()->code()} {$row->item()->name}")->implode("\n"), $approval->places(),
            $approval->quantity(), $approval->unit(), $option->name, $option->brand, $option->model, $option->colour, $option->size, $option->spec, $price, $option->is_chosen ? 'bəli' : null,
            $approval->sender?->full_name, self::moment($approval->sent_at), self::moment($approval->decide_by), self::moment($approval->seen_at),
            $approval->answer === null ? null : ($approval->isOnPaper() ? "{$approval->decided_name} (kağız üzərində)" : $approval->decider->full_name), self::moment($approval->isOnPaper() ? $approval->decided_on : $approval->decided_at),
            $approval->comment, $approval->cancel_reason,
        ]);
    }

    private static function moment(?Carbon $moment): ?float
    {
        return $moment === null ? null : (float) Date::PHPToExcel($moment);
    }
}
