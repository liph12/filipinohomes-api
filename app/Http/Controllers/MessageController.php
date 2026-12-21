<?php

namespace App\Http\Controllers;

use App\Http\Resources\MessageResource;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\Chat\MessagePoster;
use App\Services\Inquiry\InquiryAiReplyService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class MessageController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'conversation_id' => 'required|exists:conversations,id',
        ]);

        // A deleted inquiry's thread stays readable for an admin (the inbox's Deleted tab); for anyone else a deleted
        // conversation is not found, as before.
        $conversation = Conversation::withTrashed()->findOrFail($validated['conversation_id']);
        abort_if($conversation->trashed() && Auth::user()?->role?->name !== 'admin', 404);

        // Use ConversationPolicy::view which already covers:
        //   - admin bypass (via the policy's before())
        //   - anyone in the conversation_users pivot
        //   - the assigned agent + any team leader of that agent, even
        //     before they're attached (lets a TL read a Pending Review
        //     inquiry so they can decide whether to accept it)
        // The previous inline check only honored admin + pivot
        // membership, which 403'd team-leader moderators on pending
        // inquiries since the assigned agent / TL isn't attached until
        // the inquiry is accepted.
        $this->authorize('view', $conversation);

        $messages = Message::where('conversation_id', $validated['conversation_id'])
            ->with(['user', 'replyTo.user', 'reactions.user'])
            ->orderBy('created_at', 'desc')
            ->paginate(50);

        return MessageResource::collection($messages);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'conversation_id' => 'required|exists:conversations,id',
            'body'            => 'nullable|string|max:5000',
            'type'            => 'sometimes|in:text,file,image,emoji',
            'reply_to_id'     => 'sometimes|nullable|exists:messages,id',
            'attachments'     => 'sometimes|array|max:10',
            'attachments.*'   => 'string|url|max:2048',
        ]);

        $body = isset($validated['body']) ? trim($validated['body']) : null;
        if ($body === '') {
            $body = null;
        }
        $attachments = $validated['attachments'] ?? [];

        // Require at least one of: body text or attachments. Empty bubbles
        // would render as nothing in the thread.
        if ($body === null && empty($attachments)) {
            abort(422, 'A message must include text or at least one attachment.');
        }

        // Default the type to "image" when attachments are present and no type
        // was explicitly sent. Keep "text" otherwise.
        $type = $validated['type'] ?? (!empty($attachments) ? 'image' : 'text');

        $conversation = Conversation::findOrFail($validated['conversation_id']);

        // Authorize sending the same way we authorize viewing (matches the
        // index() method above): admin, anyone in the conversation_users pivot,
        // the assigned agent, and any team leader of that agent. This lets a
        // TL/admin INTERVENE in a thread they moderate without first being
        // attached to the pivot. Previously a TL relied on markRead
        // auto-attaching them on open — which we removed so the pivot stops
        // bloating with every observer — so the old pivot-only check here would
        // now 403 them. They're attached below once they actually post; the
        // status + block checks further down still gate the send.
        $this->authorize('view', $conversation);

        // A team secretary writes only in direct messages with the agents of their own team (the stale inquiry queue has
        // its own reply endpoint). Checked on every send, so an agent who left the team can no longer be written to.
        if (Auth::user()->isTeamSecretary()) {
            $conversation->loadMissing('chat');
            $chat = $conversation->chat;
            $team = Auth::user()->teamSecretaryScope();
            $other = $chat === null ? 0 : ((int) $chat->user_id === (int) Auth::id() ? (int) $chat->type_id : (int) $chat->user_id);
            abort_unless($chat?->type === 'agent' && $team !== null && $team->hasAgentUser($other), 403, 'You can message the agents of your team.');
        }

        // Closed or rejected, or blocked from the agent on the other side: the same check the reply an agent sends from
        // Claude goes through (MessagePoster::refusal), so the two answer alike.
        if (($refusal = app(MessagePoster::class)->refusal($conversation, Auth::user())) !== null) {
            abort(403, $refusal);
        }

        if (!empty($validated['reply_to_id'])) {
            $replyMsg = Message::find($validated['reply_to_id']);
            if (!$replyMsg || $replyMsg->conversation_id !== $conversation->id) {
                abort(422, 'Reply message must belong to the same conversation.');
            }
        }

        // The message and what goes with it (the chat's order, the read mark, archived threads coming back, the
        // notification) is the same for everyone who sends: the reply an agent sends from Claude goes through it too.
        $message = app(MessagePoster::class)->post(
            $conversation,
            Auth::user(),
            $body,
            $type,
            $attachments,
            $validated['reply_to_id'] ?? null,
        );

        // Inquiry Filipinohomes Assistant: thank the client once if they answered its
        // first reply before the agent did (no-op otherwise; after response).
        app(InquiryAiReplyService::class)->clientReplied($message, $conversation);

        $message->load(['user', 'replyTo.user', 'reactions.user']);

        return new MessageResource($message);
    }

    public function update(Request $request, Message $message)
    {
        $this->authorize('update', $message);

        $isAdmin = Auth::user()->role?->name === 'admin';

        // A "Contacted client" note is a fixed sentence that counts as a reply: whoever left it cannot rewrite it.
        if ($message->contact_method && !$isAdmin) {
            abort(403, 'A contact note cannot be edited.');
        }

        if (!$isAdmin && $message->created_at->addMinutes(15)->isPast()) {
            abort(403, 'Messages can only be edited within 15 minutes of sending.');
        }

        $validated = $request->validate([
            'body' => 'required|string|max:5000',
        ]);

        $message->update([
            'body' => $validated['body'],
            'status' => 'updated',
        ]);

        $message->load(['user', 'replyTo.user', 'reactions.user']);

        return new MessageResource($message);
    }

    public function destroy(Message $message)
    {
        $this->authorize('delete', $message);

        // The same note cannot be unsent: it would be pressed, unsent, and still counted as a reply (a reply is counted
        // whatever its status) with nothing left for the client to see. An admin can still remove one, as any message.
        if ($message->contact_method && Auth::user()->role?->name !== 'admin') {
            abort(403, 'A contact note cannot be unsent.');
        }

        $isOwner = $message->user_id === Auth::id();
        $status = $isOwner ? 'unsent' : 'deleted';

        $message->update(['status' => $status, 'body' => '']);

        return response()->json(['message' => $isOwner ? 'Message unsent.' : 'Message deleted.']);
    }
}
