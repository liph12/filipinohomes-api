<?php

namespace App\Mcp\Support;

/**
 * The records behind a number, as the AI is given them: each row says where to open it (a `link`), and carries no
 * picture addresses (an avatar or a listing's photo is for the website's table, not for an answer). The rows come
 * from the report's own code, shared with the website's AI Report, so this is the one place that turns them into
 * what the AI reads.
 *
 * Which page a row opens is RecordLinks' to say, for the person asking: a listing or a deal its public page while it
 * is on the website and a page of their own dashboard otherwise, an inquiry its thread, a lead its thread or its
 * brief, an agent their page, a team where its people are. Every row has a `link`, and it is null when the row has
 * no page for this person (a client, a registration on a form, somebody else's private listing): the people in a
 * row are never linked to a place that would show their contact details. The listing and the agent inside a row
 * keep a `link` of their own.
 */
final class McpRowLinks
{
    /** Keys that hold a picture's address, wherever they sit in a row. */
    private const PICTURES = ['avatar', 'photo', 'avatar_url', 'photo_url', 'image', 'image_url'];

    /**
     * @param  array<string, mixed>  $result  a records answer: its `entity` and its `rows`
     * @param  McpRole  $role  whose answer it is: the admin's, a team leader's about their team, or a person's own (an agent's, and a team leader's about their own work)
     * @param  int|null  $viewerAgentId  the asker's own agent id, which tells their own rows from a member's
     * @return array<string, mixed> the same, with links and without pictures
     */
    public static function decorate(array $result, McpRole $role, ?int $viewerAgentId = null): array
    {
        $entity = (string) ($result['entity'] ?? '');

        if (isset($result['rows']) && is_array($result['rows'])) {
            $result['rows'] = array_map(fn (mixed $row): mixed => is_array($row) ? self::row($row, $entity, $role, $viewerAgentId) : $row, $result['rows']);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function row(array $row, string $entity, McpRole $role, ?int $viewer): array
    {
        $row = self::without($row);

        $agentId = isset($row['agent']) && is_array($row['agent']) && isset($row['agent']['id']) ? (int) $row['agent']['id'] : null;
        // A team's answer holds the leader's own rows and the members'; a person's own answer holds only theirs.
        $own = $viewer !== null && $agentId === $viewer;
        $led = $role === McpRole::TeamLeader && ! $own;

        if (isset($row['listing']) && is_array($row['listing']) && isset($row['listing']['id'])) {
            $row['listing']['link'] = RecordLinks::listing(
                $role,
                (int) $row['listing']['id'],
                isset($row['listing']['slug']) ? (string) $row['listing']['slug'] : null,
                (bool) ($row['listing']['on_the_website'] ?? false),
                $own,
                $led,
            );
        }

        if ($agentId !== null) {
            // The asker is active, or they could not ask; anyone else's profile is only known to be there on a row that says so.
            $public = $own || ($entity === 'agent' && ($row['status'] ?? null) === 'active');

            $row['agent']['link'] = RecordLinks::agent(
                $role,
                $agentId,
                isset($row['agent']['slug']) ? (string) $row['agent']['slug'] : null,
                $public,
                // In a team's answer every row is a member's, the leader's own among them.
                $role === McpRole::TeamLeader,
            );
        }

        // The row's own link: what it is about.
        $link = match ($entity) {
            'listing', 'deal' => $row['listing']['link'] ?? null,
            'inquiry' => self::thread($row),
            'lead' => self::thread($row) ?? self::brief($row, $role, $own),
            'agent' => $row['agent']['link'] ?? null,
            'team' => isset($row['team']['id']) ? RecordLinks::team($role, (int) $row['team']['id'], isset($row['team']['name']) ? (string) $row['team']['name'] : null, $role === McpRole::TeamLeader) : null,
            default => null,
        };

        return ['link' => $link] + $row;
    }

    /**
     * The thread of the row's conversation, when it has one.
     *
     * @param  array<string, mixed>  $row
     */
    private static function thread(array $row): ?string
    {
        if (! isset($row['chat']) || ! is_array($row['chat']) || ! isset($row['chat']['chat_id'])) {
            return null;
        }

        return RecordLinks::thread(isset($row['listing']['slug']) ? (string) $row['listing']['slug'] : null, (int) $row['chat']['chat_id']);
    }

    /**
     * The page of the brief a lead came as. An admin has it for every brief; anyone else only for their own (the page
     * opens nothing for a number that is not one of the person's leads).
     *
     * @param  array<string, mixed>  $row
     */
    private static function brief(array $row, McpRole $role, bool $own): ?string
    {
        if (! isset($row['brief']) || ! is_array($row['brief']) || ! isset($row['brief']['id']) || ($role !== McpRole::Admin && ! $own)) {
            return null;
        }

        return RecordLinks::lead($role, (int) $row['brief']['id'], (string) ($row['brief']['kind'] ?? 'buyer'));
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private static function without(array $value): array
    {
        $kept = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && in_array($key, self::PICTURES, true)) {
                continue;
            }

            $kept[$key] = is_array($item) ? self::without($item) : $item;
        }

        return $kept;
    }
}
