<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

class MessageResource extends JsonResource
{
    /** One lookup per team per request, however many messages carry it (held on the container, so it ends with the request). */
    private static function teamName(int $teamId): ?string
    {
        $app = app();
        if (! $app->bound('fh.message_team_names')) {
            $app->instance('fh.message_team_names', new \ArrayObject());
        }

        $names = $app->make('fh.message_team_names');

        return $names[$teamId] ??= DB::table('teams')->where('id', $teamId)->value('name');
    }

    public function toArray(Request $request): array
    {
        $reactions = $this->whenLoaded('reactions', function () {
            return $this->reactions->groupBy('emoji')->map(function ($group, $emoji) {
                return [
                    'emoji' => $emoji,
                    'count' => $group->count(),
                    'users' => $group->map(fn ($r) => [
                        'id' => $r->user->id,
                        'name' => $r->user->name,
                    ])->values(),
                ];
            })->values();
        });

        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'user' => new UserResource($this->whenLoaded('user')),
            'type' => $this->type,
            'body' => $this->body,
            'attachments' => $this->attachments ?? [],
            'read_at' => $this->read_at,
            'status' => $this->status,
            // Sent by the Inquiry Filipinohomes Assistant — the chat UI labels it "Automated".
            'automated' => (bool) ($this->automated ?? false),
            // "Contacted client" note (call, whatsapp, sms, email, in_person): shown as a centred note, not a bubble. Null
            // on every normal message, and on a server whose database has not got the column yet.
            'contact_method' => $this->contact_method ?? null,
            // The team a team secretary wrote this for: the chat labels it "Secretary · <team>". Null on every other message,
            // and on a server whose database has not got the column yet.
            'secretary_team' => ($teamId = $this->secretary_team_id ?? null) ? self::teamName((int) $teamId) : null,
            'reply_to' => $this->whenLoaded('replyTo', function () {
                if (!$this->replyTo) return null;
                return [
                    'id' => $this->replyTo->id,
                    'body' => $this->replyTo->body,
                    'attachments' => $this->replyTo->attachments ?? [],
                    'user' => [
                        'id' => $this->replyTo->user->id,
                        'name' => $this->replyTo->user->name,
                    ],
                ];
            }),
            'reactions' => $reactions ?? [],
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
