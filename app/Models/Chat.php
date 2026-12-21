<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Chat extends Model
{
    use SoftDeletes;

    // origin_* = the inquirer's geo frozen at send time (browser ipinfo, with a
    // user_info fallback) — read by the Inquiry Analytics origin views.
    protected $fillable = ['type', 'user_id', 'type_id', 'source', 'origin_country', 'origin_region', 'origin_city'];

    // lead_* = where the inquiring client came from (App\Support\LeadChannel). Deliberately NOT fillable: they are
    // written in a separate guarded step after the chat exists, so a host whose migration has not run never fails an inquiry.
    protected $casts = ['lead_detail' => 'array'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function listing()
    {
        return $this->belongsTo(Listing::class, 'type_id');
    }

    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }

    public function activeConversation()
    {
        // Constrain the status INSIDE the one-of-many aggregate (closure form of
        // ofMany) rather than chaining whereIn(...)->latestOfMany(). The chained
        // form pushes the status filter onto the outer join, producing an
        // ambiguous `chat_id` self-join (SQLSTATE 1052) when eager-loaded across
        // many chats (e.g. GET /chats). This form keeps the same semantics —
        // the latest conversation among those statuses — with valid SQL.
        return $this->hasOne(Conversation::class)->ofMany(
            ['id' => 'max'],
            function ($query) {
                $query->whereIn('status', ['pending', 'accepted', 'rejected', 'closed']);
            },
        );
    }

    /**
     * activeConversation() for a chat that was deleted: its newest conversation whether or not it was deleted with the
     * chat (the clean-up of old unanswered inquiries deletes both). Only the Deleted Inquiries views read it.
     * withTrashed() comes before ofMany() so the aggregate inside drops the soft-delete scope too.
     */
    public function latestConversationWithTrashed()
    {
        return $this->hasOne(Conversation::class)->withTrashed()->ofMany(
            ['id' => 'max'],
            function ($query) {
                $query->whereIn('status', ['pending', 'accepted', 'rejected', 'closed']);
            },
        );
    }
}
