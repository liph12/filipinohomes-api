<?php

namespace App\Services\AiActions;

use App\Mcp\Support\McpLinks;
use App\Models\McpPendingAction;
use App\Models\User;
use App\Support\LeftCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What became of the changes Claude prepared for a person, told back to Claude (fh_actions, my_actions): so that after the
 * person has been to the website and says "done", Claude can see whether it was made, cancelled or ran out, instead of
 * taking anyone's word for it. Only reads, and only ever the person's own. It never gives what was asked for (the payload),
 * a reply draft's text or anything the person decided with: the title and the outcome only.
 *
 * A change about someone who has since left Filipino Homes (LeftCompany: their agent profile, their reactivation request
 * or one of their listings) is told without naming them or the listing: a neutral title, and no message.
 */
final class ActionReader
{
    /** The most rows an answer has. */
    public const LIMIT = 20;

    /** What a change about someone who has left Filipino Homes is called, in place of its title. */
    public const ABOUT_FORMER_MEMBER = 'A change about a former member of Filipino Homes';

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
        $shown = $rows->take(self::LIMIT);
        $left = $this->aboutLeft($shown);

        return [
            'rows' => $shown->map(fn (McpPendingAction $action): array => $this->row($action, isset($left[(int) $action->id])))->values()->all(),
            'waiting' => McpPendingAction::query()->where('user_id', $person->id)->waiting()->count(),
            'more' => $rows->count() > self::LIMIT,
        ];
    }

    /** One of the person's own, or null (someone else's looks like one that is not there). */
    public function one(User $person, string $publicId): ?array
    {
        $action = McpPendingAction::query()->where('user_id', $person->id)->where('public_id', $publicId)->first();

        return $action === null ? null : $this->row($action, $this->aboutLeft(new Collection([$action])) !== []);
    }

    /**
     * Which of these actions are about someone who has left Filipino Homes: their agent profile, their reactivation
     * request, or one of their listings. A few reads for the whole list, by record type.
     *
     * @param  Collection<int, McpPendingAction>  $actions
     * @return array<int, true> action id => true
     */
    private function aboutLeft(Collection $actions): array
    {
        $ids = fn (callable $is): array => $actions->filter(fn (McpPendingAction $a): bool => $a->record_id !== null && $is((string) $a->record_type))
            ->pluck('record_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();

        $agents = $ids(fn (string $type): bool => $type === 'agent');
        $requests = $ids(fn (string $type): bool => $type === 'reactivation_request');
        $listings = $ids(fn (string $type): bool => str_starts_with($type, 'listing_'));

        $leftAgents = $agents === [] ? [] : array_flip(LeftCompany::agentIds()->whereIn('lc_a.id', $agents)->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $leftRequests = $requests === [] ? [] : array_flip(DB::table('reactivation_requests')->whereIn('id', $requests)->whereIn('agent_id', LeftCompany::agentIds())->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $leftListings = $listings === [] ? [] : array_flip(DB::table('listings')->whereIn('id', $listings)->whereIn('agent_id', LeftCompany::agentIds())->pluck('id')->map(fn ($id): int => (int) $id)->all());

        $out = [];

        foreach ($actions as $action) {
            $id = (int) $action->record_id;
            $type = (string) $action->record_type;

            if (($type === 'agent' && isset($leftAgents[$id]))
                || ($type === 'reactivation_request' && isset($leftRequests[$id]))
                || (str_starts_with($type, 'listing_') && isset($leftListings[$id]))) {
                $out[(int) $action->id] = true;
            }
        }

        return $out;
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

    /**
     * @param  bool  $aboutLeft  whether it is about someone who has left Filipino Homes: not named, and no message
     * @return array<string, mixed>
     */
    private function row(McpPendingAction $action, bool $aboutLeft = false): array
    {
        $kind = ActionKinds::for($action->kind);
        $label = self::label($action);
        $result = $aboutLeft ? [] : (array) $action->result;

        return array_filter([
            'id' => $action->public_id,
            'what' => $aboutLeft ? self::ABOUT_FORMER_MEMBER : ($kind?->title($action) ?? 'A change Claude prepared'),
            'status' => $label,
            'prepared_at' => $action->created_at?->toIso8601String(),
            'decided_at' => $label === 'waiting' ? null : $action->decided_at?->toIso8601String(),
            'expires_at' => $label === 'waiting' ? $action->expires_at?->toIso8601String() : null,
            'what_was_made' => $label === 'done' && isset($result['message']) ? (string) $result['message'] : null,
            'why_not' => $label === 'failed' && ! $aboutLeft ? $action->error : null,
            'open_this_link' => $label === 'waiting' && $kind !== null
                ? ($kind->confirmable() ? McpLinks::confirmAction($action->public_id) : McpLinks::replyDraft($action->public_id))
                : null,
        ], fn (mixed $value): bool => $value !== null);
    }
}
