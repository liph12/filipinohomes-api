<?php

namespace App\Services\Magazines;

use App\Models\Magazine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The magazines as something to ask about (the MCP server's magazines tool): the issues by city, year and words
 * in their title, description or city, the pages whose words match (MagazineText read them), an issue's pages
 * with how each begins, and one page's words. It only reads.
 */
final class MagazineLibrary
{
    /** Words that say nothing about what is wanted ("which issue talks about the …"). */
    private const STOP = ['the', 'and', 'for', 'with', 'about', 'from', 'that', 'this', 'magazine', 'magazines', 'issue', 'issues', 'page', 'pages', 'what', 'which', 'does', 'talk', 'talks', 'sa', 'ng', 'ang', 'mga', 'na', 'of', 'in', 'on', 'to', 'an', 'is', 'are', 'do'];

    private const MAX_WORDS = 6;

    /** Characters on each side of a match in a snippet. */
    private const AROUND = 90;

    /**
     * Issues, newest first: those of a city (or its province) and a year, and with words those whose title,
     * description or city has every word or whose pages do; and the pages that matched, best first.
     *
     * @param  array{text?: ?string, city?: ?string, year?: ?int}  $filters
     * @return array{magazines: list<array<string, mixed>>, total: int, pages: list<array<string, mixed>>, words: list<string>}
     */
    public function find(array $filters, int $limit = 10, int $pageLimit = 15): array
    {
        $base = Magazine::query()->with('city.province');
        $city = trim((string) ($filters['city'] ?? ''));
        if ($city !== '') {
            $base->whereHas('city', fn (Builder $c) => $c->where('name', 'like', self::like($city))->orWhereHas('province', fn (Builder $p) => $p->where('name', 'like', self::like($city))));
        }
        if (($filters['year'] ?? null) !== null) {
            $base->where('publish_year', (int) $filters['year']);
        }

        $words = self::words((string) ($filters['text'] ?? ''));
        $pages = [];
        if ($words !== []) {
            $pages = $this->pagesWith($words, (clone $base)->pluck('id')->all(), $pageLimit);
            $inPages = array_values(array_unique(array_column($pages, 'magazine_id')));
            $base->where(function (Builder $q) use ($words, $inPages) {
                $q->where(function (Builder $all) use ($words) {
                    foreach ($words as $w) {
                        $all->where(fn (Builder $one) => $one->where('title', 'like', self::like($w))
                            ->orWhere('description', 'like', self::like($w))
                            ->orWhereHas('city', fn (Builder $c) => $c->where('name', 'like', self::like($w))));
                    }
                })->orWhereIn('id', $inPages);
            });
        }

        $total = (clone $base)->count();
        $magazines = $base->orderByDesc('publish_year')->orderByDesc('id')->limit($limit)->get();
        $texts = $this->texts($magazines->pluck('id')->all());
        $named = Magazine::query()->whereIn('id', array_column($pages, 'magazine_id'))->get(['id', 'title', 'slug'])->keyBy('id');

        return [
            'magazines' => $magazines->map(fn (Magazine $m) => self::row($m, $texts[$m->id] ?? null))->all(),
            'total' => $total,
            'pages' => array_map(fn (array $p) => $p + ['title' => (string) ($named[$p['magazine_id']]->title ?? ''), 'slug' => (string) ($named[$p['magazine_id']]->slug ?? $p['magazine_id'])], $pages),
            'words' => $words,
        ];
    }

    /**
     * One issue: its row, and each page with how it begins (its contents), or null when there is no such issue.
     *
     * @return array{magazine: array<string, mixed>, contents: list<array{page: int, begins: string}>}|null
     */
    public function issue(int $id): ?array
    {
        $m = Magazine::query()->with('city.province')->find($id);
        if ($m === null) {
            return null;
        }
        $contents = [];
        if (MagazineText::ready()) {
            foreach (DB::table('magazine_pages')->where('magazine_id', $id)->orderBy('page')->get(['page', 'text']) as $p) {
                $contents[] = ['page' => (int) $p->page, 'begins' => mb_strimwidth((string) $p->text, 0, 110, '…')];
            }
        }

        return ['magazine' => self::row($m, $this->texts([$id])[$id] ?? null), 'contents' => $contents];
    }

    /** One page's words, or null when the issue has no such page (or its text is not read yet). */
    public function page(int $id, int $page): ?string
    {
        if (! MagazineText::ready()) {
            return null;
        }
        $text = DB::table('magazine_pages')->where('magazine_id', $id)->where('page', $page)->value('text');

        return $text === null ? null : (string) $text;
    }

    /** @return array{issues: int, read: int} how many issues have a PDF, and how many of them have their words read */
    public function status(): array
    {
        $issues = Magazine::query()->whereNotNull('pdf_file')->count();

        return ['issues' => $issues, 'read' => MagazineText::ready() ? DB::table('magazine_texts')->whereNull('error')->count() : 0];
    }

    /**
     * The pages that have every word, those with the whole phrase and the most mentions first, each with a
     * snippet around its first match.
     *
     * @param  list<string>  $words
     * @param  list<int>  $ids  the issues to look in
     * @return list<array{magazine_id: int, page: int, mentions: int, snippet: string}>
     */
    private function pagesWith(array $words, array $ids, int $limit): array
    {
        if (! MagazineText::ready() || $ids === []) {
            return [];
        }
        $q = DB::table('magazine_pages')->whereIn('magazine_id', $ids);
        foreach ($words as $w) {
            $q->where('text', 'like', self::like($w));
        }
        // The database finds the words anywhere; a page counts only where each one starts a word ("tuna" and "tunas",
        // not "Fortunately").
        $starts = fn (string $w): string => '/(?<![\p{L}\p{N}])'.preg_quote($w, '/').'/iu';
        $phrase = $starts(implode(' ', $words));
        $hits = [];
        foreach ($q->limit(500)->get(['magazine_id', 'page', 'text']) as $row) {
            $text = (string) $row->text;
            $counts = array_map(fn (string $w) => preg_match_all($starts($w), $text), $words);
            if (in_array(0, $counts, true)) {
                continue;
            }
            $whole = count($words) > 1 && preg_match($phrase, $text, $m, PREG_OFFSET_CAPTURE) === 1;
            if (! $whole) {
                preg_match($starts($words[0]), $text, $m, PREG_OFFSET_CAPTURE);
            }
            $hits[] = [
                'magazine_id' => (int) $row->magazine_id,
                'page' => (int) $row->page,
                'mentions' => array_sum($counts),
                'phrase' => $whole,
                'snippet' => self::snippet($text, isset($m[0][1]) ? mb_strlen(substr($text, 0, $m[0][1])) : 0),
            ];
        }
        usort($hits, fn (array $a, array $b) => [$b['phrase'], $b['mentions'], $a['magazine_id'], $a['page']] <=> [$a['phrase'], $a['mentions'], $b['magazine_id'], $b['page']]);

        return array_map(fn (array $h) => array_diff_key($h, ['phrase' => 1]), array_slice($hits, 0, $limit));
    }

    /** @return array<int, object> magazine_texts rows by magazine id */
    private function texts(array $ids): array
    {
        if (! MagazineText::ready() || $ids === []) {
            return [];
        }

        return DB::table('magazine_texts')->whereIn('magazine_id', $ids)->get()->keyBy('magazine_id')->all();
    }

    /** @return array<string, mixed> */
    private static function row(Magazine $m, ?object $text): array
    {
        $city = $m->city;

        return [
            'id' => (int) $m->id,
            'title' => (string) $m->title,
            'slug' => (string) $m->slug,
            'city' => $city !== null ? trim($city->name.($city->province !== null ? ', '.$city->province->name : '')) : null,
            'year' => $m->publish_year,
            'description' => $m->description !== null ? mb_strimwidth(trim((string) $m->description), 0, 400, '…') : null,
            'cover' => is_array($m->cover_photo) ? ($m->cover_photo[0] ?? null) : null,
            'pages' => $text !== null && $text->error === null ? (int) $text->pages : null,
            'text' => match (true) {
                $text === null => 'not read yet',
                $text->error !== null => 'could not be read',
                default => 'read',
            },
        ];
    }

    /** @return list<string> the words worth looking for, lower case */
    private static function words(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = array_values(array_unique(array_filter($words, fn (string $w) => mb_strlen($w) >= 2 && ! in_array($w, self::STOP, true))));

        return array_slice($words, 0, self::MAX_WORDS);
    }

    private static function like(string $word): string
    {
        return '%'.addcslashes($word, '%_\\').'%';
    }

    private static function snippet(string $text, int $at): string
    {
        $start = max(0, $at - self::AROUND);
        $piece = mb_substr($text, $start, self::AROUND * 2 + 40);

        return ($start > 0 ? '…' : '').trim($piece).($start + mb_strlen($piece) < mb_strlen($text) ? '…' : '');
    }
}
