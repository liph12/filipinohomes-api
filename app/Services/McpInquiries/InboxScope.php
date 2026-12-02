<?php

namespace App\Services\McpInquiries;

/**
 * Whose inquiries an inbox answer is about, decided by the server and never by an argument.
 *
 *  - own(): the caller's alone: the inquiries sent to them (conversations whose agent_user_id is their own account),
 *    which is what the website's own inbox shows an agent (ChatController, ConversationPolicy::canModerateForAgent).
 *  - team(): the inquiries sent to the people of a team the caller leads (the tool has held the team, and any
 *    member named, to the teams they lead, and McpTeams has named the members). The caller's own place in the team
 *    is one of the members.
 *
 * The statuses are the ones the person's inbox shows: an agent sees the inquiries that reached them (accepted, and
 * closed once finished); a team leader also sees the members' inquiries that are still waiting to be accepted, which
 * they can moderate.
 */
final class InboxScope
{
    /**
     * @param  list<int>  $agentUserIds  the accounts whose inquiries these are
     * @param  array<int, array{agent_id: int, name: string|null, status: string|null}>  $members  by account id: who they are (a team's only)
     */
    private function __construct(
        public readonly int $viewer,
        public readonly array $agentUserIds,
        public readonly array $members,
        public readonly bool $team,
        public readonly ?int $teamId,
        public readonly ?int $onlyAgent,
    ) {}

    public static function own(int $userId): self
    {
        return new self($userId, [$userId], [], false, null, null);
    }

    /** @param  array<int, array{agent_id: int, name: string|null, status: string|null}>  $members  by account id */
    public static function team(int $viewer, int $teamId, array $members, ?int $onlyAgent = null): self
    {
        return new self($viewer, array_values(array_map('intval', array_keys($members))), $members, true, $teamId, $onlyAgent);
    }

    /** @return list<string> the conversation statuses this person's inbox lists */
    public function statuses(): array
    {
        return $this->team ? ['pending', 'accepted', 'closed'] : ['accepted', 'closed'];
    }
}
