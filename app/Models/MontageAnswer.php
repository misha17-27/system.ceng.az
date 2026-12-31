<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Is the installation in an invoice the very work that a master is paid for? Of one pair the last row counts, and the same answer again writes nothing. */
class MontageAnswer extends Model
{
    public const QUESTION = 'Eyni işdir?';

    public const ANSWERS = ['same' => 'Bəli, eyni işdir', 'shared' => 'Xeyr, işi bölüşüblər', 'other' => 'Xeyr, başqa işdir'];

    /** What follows from every answer, as it is explained beside it. */
    public const MEANINGS = [
        'same' => 'İnvoysdakı montaj ustanın haqqından çıxılır, iki dəfə sayılmır.', 'shared' => 'Bir hissəsini təchizatçı görüb, qalanını usta. Təchizatçının həcmi ustaya hesablanmır.', 'other' => 'İkisi də tam sayılır.',
    ];

    protected $fillable = ['deal_id', 'invoice_line_id', 'answer', 'user_id'];

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function invoiceLine(): BelongsTo
    {
        return $this->belongsTo(InvoiceLine::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
