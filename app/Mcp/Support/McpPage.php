<?php

namespace App\Mcp\Support;

/**
 * Paging for the tools that list records: the same two arguments everywhere (page, per_page), the same bounds, and
 * the same `paging` block in the answer, so Claude learns it once.
 */
final class McpPage
{
    public const DEFAULT_PER_PAGE = 10;

    public const MAX_PER_PAGE = 25;

    public const MAX_PAGE = 200;

    /** Validation rules for the two arguments. @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PAGE],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: int, 1: int} the page, and how many to a page
     */
    public static function of(array $input): array
    {
        return [max(1, (int) ($input['page'] ?? 1)), max(1, min(self::MAX_PER_PAGE, (int) ($input['per_page'] ?? self::DEFAULT_PER_PAGE)))];
    }

    /** @return array{total: int, page: int, per_page: int, last_page: int, more: bool} */
    public static function meta(int $total, int $page, int $perPage): array
    {
        $last = max(1, (int) ceil($total / $perPage));

        return ['total' => $total, 'page' => $page, 'per_page' => $perPage, 'last_page' => $last, 'more' => $page < $last];
    }
}
