<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A version of the price offer. Until it is approved it follows the estimates, then it does not change any more. */
class Offer extends Model
{
    public const STATUSES = [
        'draft' => 'Qaralama', 'sent' => 'Təsdiq gözləyir', 'returned' => 'Geri qaytarılıb', 'approved' => 'Təsdiqlənib',
        // Approved and handed over to the customer. Seen from the date and never stored.
        'submitted' => 'Təqdim edilib',
    ];

    protected $fillable = ['project_id', 'version', 'user_id', 'form_key'];

    protected $attributes = ['status' => 'draft'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'amount' => 'decimal:2', 'sent_at' => 'datetime', 'approved_at' => 'datetime', 'submitted_on' => 'date', 'site_names' => 'array'];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function title(): string
    {
        return "Qiymət təklifi, versiya {$this->version}";
    }

    /** Its prices can be changed. */
    public function isOpen(): bool
    {
        return in_array($this->status, ['draft', 'returned'], true);
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    public function state(): string
    {
        return $this->isApproved() && $this->submitted_on ? 'submitted' : $this->status;
    }
}
