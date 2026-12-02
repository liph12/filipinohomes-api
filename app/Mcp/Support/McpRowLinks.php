<?php

namespace App\Mcp\Support;

/**
 * The records behind a number, as the AI is given them: each row says where to open it (a `link`), and carries no
 * picture addresses (an avatar or a listing's photo is for the website's table, not for an answer). The rows come
 * from the report's own code, shared with the website's AI Report, so this is the one place that turns them into
 * what the AI reads.
 *
 * The link is the row's own page: a listing's public page, an inquiry's thread, an agent's page (the admin's, or a
 * team leader's for the members of their team; an agent has the public profile). A row that has no page of its own
 * (a client, a lead) has no link, and the people in it are never linked to a place that would show their contact
 * details.
 */
final class McpRowLinks
{
    /** Keys that hold a picture's address, wherever they sit in a row. */
    private const PICTURES = ['avatar', 'photo', 'avatar_url', 'photo_url', 'image', 'image_url'];

    /**
     * @param  array<string, mixed>  $result  a records answer: its `entity` and its `rows`
     * @return array<string, mixed> the same, with links and without pictures
     */
    public static function decorate(array $result, McpRole $role): array
    {
        $entity = (string) ($result['entity'] ?? '');

        if (isset($result['rows']) && is_array($result['rows'])) {
            $result['rows'] = array_map(fn (mixed $row): mixed => is_array($row) ? self::row($row, $entity, $role) : $row, $result['rows']);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function row(array $row, string $entity, McpRole $role): array
    {
        $row = self::without($row);

        if (isset($row['listing']) && is_array($row['listing']) && ($row['listing']['slug'] ?? '') !== '') {
            $row['listing']['link'] = McpLinks::listing((string) $row['listing']['slug']);
        }

        if (isset($row['agent']) && is_array($row['agent']) && isset($row['agent']['id'])) {
            $row['agent']['link'] = $role === McpRole::Agent && ($row['agent']['slug'] ?? '') !== ''
                ? McpLinks::agent((string) $row['agent']['slug'])
                : McpLinks::agentPage($role, (int) $row['agent']['id']);
        }

        // The row's own link: what it is about.
        $link = match ($entity) {
            'listing', 'deal' => $row['listing']['link'] ?? null,
            'inquiry' => isset($row['chat']['chat_id']) ? McpLinks::thread($row['listing']['slug'] ?? null, (int) $row['chat']['chat_id']) : null,
            'agent' => $row['agent']['link'] ?? null,
            default => null,
        };

        return $link === null ? $row : ['link' => $link] + $row;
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
