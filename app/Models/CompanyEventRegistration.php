<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One sign-up on a company event's public page: who is coming and how to
 * reach them. PII — so no audit trail (which would copy the row into the
 * audits table) and a HARD delete from the admin list: nothing else points
 * at a registration, and a removed one should be gone.
 *
 * `phone` is stored normalised (09XXXXXXXXX) and is unique per event; the
 * controller turns the duplicate into a friendly 422.
 *
 * What the form asks now is a name, an email, a mobile number, who invited the person (`invited_by`), the days they
 * chose (`days`) and the answers to the event's own questions (`answers`, keyed by each question's key). `address` and
 * `notes` are what the form asked before: old rows keep them and a new row stores an empty address (the column is
 * NOT NULL). `days` is always an explicit list on a new sign-up; null is only a row from before the column, which
 * counts for every day of the event.
 */
class CompanyEventRegistration extends Model
{
    protected $table = 'company_event_registrations';

    protected $fillable = [
        'company_event_id',
        'name',
        'phone',
        'email',
        'address',
        'notes',
        'answers',
        'invited_by',
        'days',
        'ip_hash',
    ];

    protected $casts = [
        'answers' => 'array',
        'days' => 'array',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(CompanyEvent::class, 'company_event_id');
    }
}
