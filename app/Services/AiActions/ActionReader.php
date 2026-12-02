<?php

namespace App\Services\AiActions;

use App\Mcp\Support\McpLinks;
use App\Models\McpPendingAction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * What became of the changes Claude prepared for a person, told back to Claude (fh_actions, my_actions): so that after the
 * person has been to the website and says "done", Claude can see whether it was made, cancelled or ran out, instead of
 * taking anyone's word for it. Only reads, and only ever the person's own. It never gives what was asked for (the payload),
 * a reply draft's text or anything the person decided with: the title and the outcome only.
 */
final class ActionReader
{
    /** The most rows an answer has. */
    public const LIMIT = 20;

    /** What a status is called to Claude. */
    public const STATUSES = ['waiting', 'done', 'cancelled', 'expired', 'failed', 'replaced'];

    /**
     * @return array{rows: list<array<string, mixed>>, waiting: int, more: bool}
     */
    public function recent(User $person, ?string $status, int $days): array
    {
        $query = McpPendingAction::query()->where('user_id', $person->id)
            ->where(fn (Builder $when) => $when->where('created_at', '>=', now()->subDays($days))->orWhere(fn (Builder $open) => $open->where('status', McpPendingAction::PENDING)->where('expires_at', '>', now())));

        $this->narrow($query, $status);

        $rows = $query->orderByDesc('id')->limit(self::LIMIT + 1)->get();

        return [
            'rows' => $rows->take(self::LIMIT)->map(fn (McpPendingAction $action): array => $this->row($action))->values()->all(),
            'waiting' => McpPendingAction::query()->where('user_id', $person->id)->waiting()->count(),
            'more' => $rows->count() > self::LIMIT,
        ];
    }

    /** One of the person's own, or null (someone else's looks like one that is not there). */
    public function one(User $person, string $publicId): ?array
    {
        $action = McpPendingAction::query()->where('user_id', $person->id)->where('public_id', $publicId)->first();

        return $action === null ? null : $this->row($action);
    }

    /** What Claude calls an action's state: a waiting one past its end is expired, though nothing has marked it yet. */
    public static function label(McpPendingAction $action): string
    {
        return match (true) {
            $action->status === McpPendingAction::PENDING && ! $action->isWaiting() => 'expired',
            in_array($action->status, [McpPendingAction::PENDING, McpPendingAction::EXECUTING], true) => 'waiting',
            $action->status === McpPendingAction::DECLINED => 'cancelled',
            $action->status === McpPendingAction::SUPERSEDED => 'replaced',
            default => $action->status,
        };
    }

    /**
     * @param  Builder<McpPendingAction>  $query
     */
    private function narrow(Builder $query, ?string $status): void
    {
        match ($status) {
            'waiting' => $query->where(fn (Builder $waiting) => $waiting->where('status', McpPendingAction::EXECUTING)->orWhere(fn (Builder $open) => $open->where('status', McpPendingAction::PENDING)->where('expires_at', '>', now()))),
            'done' => $query->where('status', McpPendingAction::DONE),
            'cancelled' => $query->where('status', McpPendingAction::DECLINED),
            'failed' => $query->where('status', McpPendingAction::FAILED),
            'replaced' => $query->where('status', McpPendingAction::SUPERSEDED),
            'expired' => $query->where(fn (Builder $over) => $over->where('status', McpPendingAction::EXPIRED)->orWhere(fn (Builder $late) => $late->where('status', McpPendingAction::PENDING)->where('expires_at', '<=', now()))),
            default => null,
        };
    }

    /** @return array<string, mixed> */
    private function row(McpPendingAction $action): array
    {
        $kind = ActionKinds::for($action->kind);
        $label = self::label($action);
        $result = (array) $action->result;

        return array_filter([
            'id' => $action->public_id,
            'what' => $kind?->title($action) ?? 'A change Claude prepared',
            'status' => $label,
            'prepared_at' => $action->created_at?->toIso8601String(),
            'decided_at' => $label === 'waiting' ? null : $action->decided_at?->toIso8601String(),
            'expires_at' => $label === 'waiting' ? $action->expires_at?->toIso8601String() : null,
            'what_was_made' => $label === 'done' && isset($result['message']) ? (string) $result['message'] : null,
            'why_not' => $label === 'failed' ? $action->error : null,
            'open_this_link' => $label === 'waiting' && $kind !== null
                ? ($kind->confirmable() ? McpLinks::confirmAction($action->public_id) : McpLinks::replyDraft($action->public_id))
                : null,
        ], fn (mixed $value): bool => $value !== null);
    }
}
