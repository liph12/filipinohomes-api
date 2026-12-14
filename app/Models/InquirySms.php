<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One "you have a new inquiry" text handed to the SMS gateway for an agent. See the migration. */
class InquirySms extends Model
{
    /** Claimed, and being handed to the gateway now. */
    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    protected $table = 'inquiry_sms';

    protected $fillable = [
        'chat_id', 'conversation_id', 'agent_user_id', 'listing_id', 'msisdn', 'sent_to', 'body', 'send_mode',
        'status', 'credits', 'provider_message_id', 'provider_status', 'network', 'error',
    ];
}
