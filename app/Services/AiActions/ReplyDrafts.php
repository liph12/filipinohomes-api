<?php

namespace App\Services\AiActions;

use App\Mcp\Support\ClientText;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpOutput;
use App\Mcp\Support\Refusal;
use App\Models\BlockedUser;
use App\Models\Conversation;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\Kinds\InquiryReplyAction;
use App\Services\AiActions\Kinds\MessageReplyAction;
use App\Services\Chat\MessagePoster;
use App\Services\Inquiry\InquiryExpiry;
use App\Services\ListingDrafts\DraftSanitizer;
use App\Services\McpInquiries\InboxReader;
use App\Services\McpInquiries\InboxScope;
use App\Services\McpInquiries\InquiryFacts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The rules of a reply draft (docs/mcp.md, "Changes"): what Claude may write into an agent's reply box for an inquiry,
 * which the agent reads, edits and sends themselves on the website. It only reads: a draft is saved by PendingActions
 * (through the tool), and nothing here sends a message, marks a thread read or reaches a client's contact details.
 *
 *  - The inquiry has to be the person's own as the listing's agent, by the same rule as their inbox (my_inbox), and
 *    one answer for every other case: it is not there, it is someone else's, it is a team member's.
 *  - It has to be open for a reply. The website's own send path turns a closed (or rejected) inquiry away, and the
 *    inbox of an agent holds only accepted and closed ones, so accepted is what a reply can be sent in. Whether the
 *    inquiry already has an answer is not asked: an agent may write again.
 *  - The words are plain text: no markup, no invisible characters, 1 to 1,000 characters, and a link only to
 *    filipinohomes.com over https (a draft that points somewhere else is what a client must never be sent by mistake).
 *  - A person has at most `fhmcp.actions.reply_drafts_per_day` in a rolling day, counted from the rows kept.
 */
final class ReplyDrafts
{
    public const MAX_CHARS = 1000;

    /** How many of the thread's last messages the box in the chat shows next to the reply. */
    public const BOX_MESSAGES = 3;

    /** What is said for every inquiry that is not the person's to reply to: it is not there, or it is not theirs. */
    public const NOT_THERE = 'There is no inquiry with that id.';

    /** The site's own domain: a link is to it, or to one of its subdomains. */
    private const SITE_HOST = 'filipinohomes.com';

    /**
     * The reply as it will be kept, once the inquiry and the words have passed.
     *
     * @return array{chat_id: int, text: string, listing: string|null}
     *
     * @throws Refusal when it cannot be saved (told to the caller as it is)
     */
    public function ready(User $person, int $chatId, string $text): array
    {
        $inquiry = $this->inquiryOf($person, $chatId) ?? throw new Refusal(self::NOT_THERE);
        $this->mustBeOpen($inquiry);

        return ['chat_id' => $chatId, 'text' => $this->clean($text), 'listing' => $inquiry->listing];
    }

    /**
     * Saves the draft: the rules above, then the day's limit counted again under a lock on the person's row (so that several
     * saves at once cannot all slip under it), and the draft kept by PendingActions.
     *
     * @return array{action: McpPendingAction, listing: string|null, characters: int, text: string}
     *
     * @throws Refusal when it cannot be saved
     */
    public function keep(McpActor $actor, int $chatId, string $text): array
    {
        $reply = $this->ready($actor->user, $chatId, $text);

        $action = DB::transaction(function () use ($actor, $reply): McpPendingAction {
            User::query()->whereKey($actor->user->id)->lockForUpdate()->first(['id']);
            $this->withinLimit($actor->user);

            return app(PendingActions::class)->propose($actor->user, $actor->role, InquiryReplyAction::key(), ['chat_id' => $reply['chat_id'], 'text' => $reply['text']], 'chat', $reply['chat_id'], $actor->key, $actor->connection);
        });

        return ['action' => $action, 'listing' => $reply['listing'], 'characters' => mb_strlen($reply['text']), 'text' => $reply['text']];
    }

    /**
     * The inquiry as this person's inbox has it, or null: the newest conversation of the chat that is not deleted, for
     * a listing the person is the agent of (not one they sent themselves), in a status their inbox lists, and not
     * deleted from their own inbox. The same guard as AgentInbox's thread: that is the rule for "yours" in my_inbox.
     * A plain select with its columns named: it takes no message, no contact detail and writes nothing, so asking
     * does not mark a thread read.
     *
     * @return object{status: string, listing: string|null, conversation_id: int, agent_user_id: int, client_user_id: int, expired: bool}|null
     */
    public function inquiryOf(User $person, int $chatId): ?object
    {
        $scope = InboxScope::own($person->id);

        $found = DB::table('conversations as c')
            ->join('chats as ch', 'ch.id', '=', 'c.chat_id')
            ->leftJoin('listings as l', 'l.id', '=', 'ch.type_id')
            ->where('c.chat_id', $chatId)->where('ch.type', 'listing')
            ->whereNull('ch.deleted_at')->whereNull('c.deleted_at')
            ->orderByDesc('c.id')
            ->first(['c.id', 'c.status', 'c.agent_user_id', 'ch.user_id as client_user_id', 'l.name as listing_name']);

        if ($found === null
            || $found->agent_user_id === null
            || ! in_array((int) $found->agent_user_id, $scope->agentUserIds, true)
            || (int) $found->client_user_id === (int) $found->agent_user_id
            || ! in_array((string) $found->status, $scope->statuses(), true)
            || DB::table('conversation_users')->where('conversation_id', $found->id)->where('user_id', $person->id)
                ->where(fn ($deleted) => $deleted->whereNotNull('removed_at')->orWhereNotNull('purged_at'))->exists()) {
            return null;
        }

        return (object) [
            'status' => (string) $found->status,
            'listing' => $this->shorten($found->listing_name === null ? null : (string) $found->listing_name),
            'conversation_id' => (int) $found->id,
            'agent_user_id' => (int) $found->agent_user_id,
            'client_user_id' => (int) $found->client_user_id,
            // The 24-hour lock (InquiryExpiry): an inquiry the assigned agent let sit is no longer theirs to answer, here as on the website.
            'expired' => in_array((int) $found->id, app(InquiryExpiry::class)->expiredAmong($person, [(int) $found->id]), true),
        ];
    }

    /**
     * What the box in the chat shows for a reply: the last messages of the thread (who wrote, when, the words, as plain text: the box
     * draws them with textContent, never as markup), the client's first name, and the version a press of Send has to carry. Reading
     * marks nothing read and writes nothing. `fits` is false when the words hold something a phone number or an email address would
     * look like: an answer to the AI is scrubbed of those, so such a reply could not be shown as it will be sent, and it is opened on
     * the website instead.
     *
     * @return array{listing: string|null, with_id: int, client: string|null, messages: list<array<string, mixed>>, version: string, fits: bool}
     *
     * @throws Refusal when the inquiry is not the person's, or is not open
     */
    public function box(User $person, int $chatId, string $words): array
    {
        $inquiry = $this->inquiryOf($person, $chatId) ?? throw new Refusal(self::NOT_THERE);
        $thread = app(InboxReader::class)->thread($chatId);

        $messages = $this->boxMessages($inquiry->conversation_id, (int) $person->id);

        $client = $thread['client']['name'];
        $client = is_array($client) ? (string) ($client['text'] ?? '') : (string) $client;

        return [
            'listing' => $inquiry->listing,
            'with_id' => $inquiry->client_user_id,
            'client' => $client === '' ? null : (string) (preg_split('/\s+/u', trim($client))[0] ?? null),
            'messages' => $messages,
            'version' => $this->threadVersion($inquiry->conversation_id),
            'fits' => McpOutput::clean($words) === $words,
        ];
    }

    /**
     * The last messages of a thread as the reply box draws them, oldest first: each says which side it is on (`from`: "agent" is the
     * person's own, on the right; "client" is anyone else's, on the left) and WHO wrote it (`by`, the writer's user id, null for the
     * assistant), because a thread can hold more than two people: an admin or a team leader who joined it writes as themselves, with their own
     * name and picture, and must not be drawn as the person the reply is to. The words are plain text (a box draws them with textContent)
     * and a number or an address in them is blanked by the answer's scrubber like everything else. Reading writes nothing.
     *
     * @return list<array{from: string, by: int|null, assistant: bool, at: string|null, text: string|null}>
     */
    public function boxMessages(int $conversationId, int $viewer): array
    {
        return array_map(function (object $message) use ($viewer): array {
            $assistant = (bool) ($message->automated ?? false);

            return [
                'from' => ! $assistant && (int) $message->user_id === $viewer ? 'agent' : 'client',
                'by' => $assistant ? null : (int) $message->user_id,
                'assistant' => $assistant,
                'at' => InquiryFacts::manila((string) $message->created_at),
                'text' => ClientText::fence($message->body === null ? null : (string) $message->body, 1000)['text'] ?? null,
            ];
        }, $this->lastMessageRows($conversationId));
    }

    /**
     * The last BOX_MESSAGES live messages of a conversation, oldest first, with the columns the box needs.
     *
     * @return list<object>
     */
    public function lastMessageRows(int $conversationId): array
    {
        $latest = DB::table('messages')->where('conversation_id', $conversationId)->whereIn('status', ['active', 'updated'])
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::BOX_MESSAGES)->get(['user_id', 'body', 'created_at', 'automated'])->all();

        return array_values(array_reverse($latest));
    }

    /**
     * Changes when the thread does (a message written, edited or unsent, or the inquiry closed): what a press of Send is held to,
     * so that a reply is only ever sent into the thread as the agent saw it.
     */
    public function threadVersion(int $conversationId): string
    {
        $newest = DB::table('messages')->where('conversation_id', $conversationId)->whereIn('status', ['active', 'updated'])
            ->selectRaw('COUNT(*) as total, MAX(id) as last_id, MAX(updated_at) as last_change')->first();
        $status = (string) DB::table('conversations')->where('id', $conversationId)->value('status');

        return hash('sha256', 'reply|'.$conversationId.'|'.$status.'|'.(int) ($newest->total ?? 0).'|'.(int) ($newest->last_id ?? 0).'|'.(string) ($newest->last_change ?? ''));
    }

    /**
     * Sends the reply into the inquiry as the agent, through the same code as the website's Send (MessagePoster), and says what was
     * sent. The words are the ones the box showed, checked again like any reply (plain text, 1 to 1,000 characters, links only to
     * the site). It does what the website's Send does and nothing the website's Send does not: it is inside the transaction
     * PendingActions holds, so a message that is undone notifies nobody.
     *
     * @return array{message_id: int, text: string}
     *
     * @throws Refusal when the inquiry is not the person's or is not open, the words are not allowed, or the agent is blocked here
     */
    public function sendReply(User $person, int $chatId, string $words): array
    {
        $inquiry = $this->inquiryOf($person, $chatId) ?? throw new Refusal(self::NOT_THERE);
        $this->mustBeOpen($inquiry);
        $clean = $this->clean($words);

        if (BlockedUser::isBlocking((int) $person->id, $inquiry->agent_user_id)) {
            throw new Refusal('You have been blocked from this conversation.');
        }

        $conversation = Conversation::query()->with('chat')->findOrFail($inquiry->conversation_id);
        $message = app(MessagePoster::class)->post($conversation, $person, $clean, 'text', [], null, afterCommit: true);

        return ['message_id' => (int) $message->id, 'text' => $clean];
    }

    /** @throws Refusal when no reply can be sent in the inquiry: the 24-hour lock took it away, or it is closed */
    private function mustBeOpen(object $inquiry): void
    {
        if ($inquiry->expired) {
            throw new Refusal(InquiryExpiry::MESSAGE);
        }

        if ($inquiry->status !== 'accepted') {
            throw new Refusal('That inquiry is closed, so a reply cannot be sent in it.');
        }
    }

    /** The name of the listing a chat is about, short enough for a list; null when it has none. Never the client. */
    public function listingTitle(int $chatId): ?string
    {
        $name = DB::table('chats as ch')->join('listings as l', 'l.id', '=', 'ch.type_id')
            ->where('ch.id', $chatId)->where('ch.type', 'listing')->value('l.name');

        return $this->shorten($name === null ? null : (string) $name);
    }

    /**
     * @throws Refusal when the person has saved as many as one person may in a day (a reply to an inquiry and a reply to a direct
     *                 message count together: both are a reply Claude wrote for them)
     */
    public function withinLimit(User $person): void
    {
        $max = (int) config('fhmcp.actions.reply_drafts_per_day', 30);

        // Rows, never the cache (it is per instance in production). A draft that was replaced or used still counts.
        $made = McpPendingAction::query()->where('user_id', $person->id)->whereIn('kind', [InquiryReplyAction::key(), MessageReplyAction::key()])
            ->where('created_at', '>', now()->subDay())->count();

        if ($made >= $max) {
            throw new Refusal("{$made} reply drafts have been saved for this person in the last 24 hours, which is the most for one person. Try again later.");
        }
    }

    /**
     * The words as they will be kept or sent, once the rules have passed them.
     *
     * @throws Refusal
     */
    public function clean(string $text): string
    {
        try {
            // Plain text with its line breaks; markup, control and invisible characters are taken out (as for a listing's text).
            $clean = DraftSanitizer::text('text', $text, true);
        } catch (InvalidArgumentException $e) {
            throw new Refusal($e->getMessage());
        }

        if ($clean === '') {
            throw new Refusal('The reply is empty. Write the reply as plain text.');
        }

        if (mb_strlen($clean) > self::MAX_CHARS) {
            throw new Refusal('The reply is longer than '.self::MAX_CHARS.' characters. Shorten it.');
        }

        if ($this->linksElsewhere($clean)) {
            throw new Refusal('Links in a reply have to be to filipinohomes.com, over https. Take the other link out, or use a page of filipinohomes.com (written https://filipinohomes.com/...), put a space after every full stop, and save it again.');
        }

        return $clean;
    }

    /**
     * Whether the text has a link that is not to the site. It is an allow-list: a link with a scheme has to be https to the
     * site, and then whatever is left of the text may not read as a web address at all unless it is the site's own. So it
     * does not matter which ending an address has, or whether its letters are ones a browser would show as ASCII: a
     * look-alike ("filipinohomes.com.example.in", "example.com/filipinohomes.com", "filipinohomes.com@example.com", a
     * Cyrillic letter in the name) is another site, and a bare word with a dot and letters after it ("unit.Thanks") is
     * taken for an address and asked to be written with a space. An email address is not a link.
     */
    private function linksElsewhere(string $text): bool
    {
        // The schemes that carry no "//" and still open something.
        if (preg_match('#\b(?:javascript|vbscript|data|file|blob|mailto|tel|sms|whatsapp|viber|tg|skype|intent):(?=\S)#iu', $text) === 1) {
            return true;
        }

        // Full stops of other scripts and widths are full stops to a browser's address bar.
        $text = (string) preg_replace('/[\x{3002}\x{FF0E}\x{FF61}\x{2024}\x{FE52}\x{FF65}]/u', '.', $text);

        // With a scheme ("https://..."), or starting with "//" (not the middle of a word, as in "and//or").
        $urls = [];
        preg_match_all('#\b([a-z][a-z0-9+.\-]*)://[^\s<>"\']+#iu', $text, $withScheme, PREG_SET_ORDER);
        preg_match_all('#(?<![\w/:.\-])//(?=[a-z0-9\[])[^\s<>"\']+#iu', $text, $without, PREG_SET_ORDER);

        foreach ($withScheme as $match) {
            $urls[] = [$match[0], $match[1]];
        }

        foreach ($without as $match) {
            $urls[] = [$match[0], ''];
        }

        $rest = $text;

        foreach ($urls as [$whole, $scheme]) {
            if (! $this->isSiteUrl(rtrim($whole, '.,;:!?)]}>'), $scheme)) {
                return true;
            }

            $rest = str_replace($whole, ' ', $rest);
        }

        // "name@host/..." is a way of writing a link to host with a name in front of it: not an email address.
        if (preg_match('~@[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)+[/?#:]~u', $rest) === 1) {
            return true;
        }

        // An email address is not a link.
        $rest = (string) preg_replace('/[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}\-]+(?:\.[\p{L}\p{N}\-]+)+/u', ' ', $rest);

        // Whatever is left may not read as an address (a name, a dot, letters) unless it is one of the site's own.
        preg_match_all('#(?<![@\w])[\p{L}\p{N}][\p{L}\p{N}\-.]*\.\p{L}{2,}(?:[/?\\#:][^\s]*)?#u', $rest, $addresses);

        foreach ($addresses[0] as $address) {
            $host = rtrim(strtolower((string) preg_split('#[/?\\#:]#', $address, 2)[0]), '.');
            $afterHost = substr($address, strlen((string) preg_split('#[/?\\#:]#', $address, 2)[0]));

            if (! $this->isSiteHost($host) || str_contains($afterHost, '://') || str_contains($afterHost, '=//')) {
                return true;
            }
        }

        return false;
    }

    /** A URL that is to the site: https (or none, for one written without it), no user name, and a host of the site. */
    private function isSiteUrl(string $url, string $scheme): bool
    {
        if ($scheme !== '' && strtolower($scheme) !== 'https') {
            return false;
        }

        // A backslash is read as a slash by a browser, which moves where the host ends: it is not worth the doubt.
        if (str_contains($url, '\\')) {
            return false;
        }

        $afterScheme = substr($url, (int) strpos($url, '//') + 2);

        // Another address inside this one ("...?next=https://...") is a way to somewhere else.
        if (str_contains($afterScheme, '://') || str_contains($afterScheme, '=//')) {
            return false;
        }

        // The host ends where the path, the query or the fragment begins.
        $authority = preg_split('#[/?\#]#', $afterScheme, 2)[0];

        return $this->isSiteHost(strtolower(rtrim((string) preg_replace('#:\d+$#', '', $authority), '.')));
    }

    private function isSiteHost(string $host): bool
    {
        return preg_match('/^[a-z0-9.\-]+$/', $host) === 1
            && ($host === self::SITE_HOST || str_ends_with($host, '.'.self::SITE_HOST));
    }

    private function shorten(?string $name): ?string
    {
        $name = $name === null ? '' : trim((string) preg_replace('/\s+/u', ' ', $name));

        return $name === '' ? null : Str::limit($name, 80, '...');
    }
}
