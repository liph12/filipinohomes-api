<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Message extends Model
{

    protected $fillable = ['conversation_id', 'user_id', 'reply_to_id', 'type', 'body', 'attachments', 'read_at', 'status', 'automated', 'contact_method', 'secretary_team_id'];

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
            'attachments' => 'array',
            // Posted by the Inquiry Filipinohomes Assistant (App\Services\Inquiry\InquiryAiReplyService).
            'automated' => 'boolean',
        ];
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function replyTo()
    {
        return $this->belongsTo(Message::class, 'reply_to_id');
    }

    public function reactions()
    {
        return $this->hasMany(MessageReaction::class);
    }
}
