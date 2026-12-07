<?php

namespace App\Services\Magazines;

use App\Models\Magazine;
use App\Services\McpListingSearch\PublicListings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

    /**
     * The agents named in the magazines and the pages they are on: some agents (an agent, a team) or, with null, every
     * active one, optionally only those whose name has every word of $name. A name is the first word of the first name,
     * up to three words (a middle name, an initial), then the last word of the last name, anywhere on a page; it is tried
     * only on the pages that have both words. Matched by name, so a namesake counts too.
     *
     * @param  list<int>|null  $agentIds
     * @return list<array{agent_id: int, name: string, slug: string, features: list<array<string, mixed>>}>
     */
    public function features(?array $agentIds, ?string $name = null, int $limit = 50): array
    {
        if (! MagazineText::ready() || ($agentIds !== null && $agentIds === [])) {
            return [];
        }
        $agents = DB::table('agents')->whereNull('deleted_at')->where('status', 'active')
            ->when($agentIds !== null, fn ($q) => $q->whereIn('id', $agentIds))
            ->get(['id', 'first_name', 'middle_name', 'last_name'])->all();

        return $this->featuring($agents, $name !== null ? self::words($name) : [], $limit);
    }

    /**
     * The pages that name one account's person, for "was I featured?" from anyone, an admin included: their agent
     * profile (whatever its status: a founder's may be inactive), or, with none, the account's own name.
     *
     * @return list<array{agent_id: ?int, name: string, slug: ?string, features: list<array<string, mixed>>}>
     */
    public function featuresOf(int $userId): array
    {
        if (! MagazineText::ready()) {
            return [];
        }
        $agents = DB::table('agents')->whereNull('deleted_at')->where('user_id', $userId)->get(['id', 'first_name', 'middle_name', 'last_name'])->all();
        if ($agents === []) {
            $words = preg_split('/\s+/u', trim((string) DB::table('users')->where('id', $userId)->value('name'))) ?: [];
            if (count($words) < 2) {
                return [];
            }
            $agents = [(object) ['id' => null, 'first_name' => implode(' ', array_slice($words, 0, -1)), 'middle_name' => null, 'last_name' => end($words)]];
        }

        return $this->featuring($agents, [], 5);
    }

    /**
     * The pages that name each of $people (agents rows, or one person with no agent id), features first.
     *
     * @param  list<object>  $people  id, first_name, middle_name, last_name
     * @param  list<string>  $wanted  words every name has to have (an admin's "by name")
     * @return list<array<string, mixed>>
     */
    private function featuring(array $people, array $wanted, int $limit): array
    {
        if ($people === []) {
            return [];
        }
        $pages = DB::table('magazine_pages')->orderBy('magazine_id')->orderBy('page')->get(['magazine_id', 'page', 'text'])->all();
        $on = self::pagesOfWords($pages);

        $found = [];
        foreach ($people as $a) {
            $full = trim(preg_replace('/\s+/u', ' ', $a->first_name.' '.$a->last_name) ?? '');
            $first = self::tokens((string) $a->first_name)[0] ?? '';
            $lasts = self::tokens((string) $a->last_name);
            $last = $lasts === [] ? '' : $lasts[count($lasts) - 1];
            if (mb_strlen($first) < 2 || mb_strlen($last) < 2 || ($wanted !== [] && array_diff($wanted, self::tokens($full)) !== [])) {
                continue;
            }
            $candidates = array_intersect($on[$first] ?? [], $on[$last] ?? []);
            // Between the first and the last name only their own other names ("Neil" of Jay Neil, the middle name, "Dela"
            // of Dela Cruz) or an initial ("V."): "Jay Kent Roiles" is not Jay Neil Roiles.
            $own = array_values(array_unique([...array_slice(self::tokens((string) $a->first_name), 1), ...self::tokens((string) ($a->middle_name ?? '')), ...array_slice($lasts, 0, -1)]));
            // A person known only by their account's name (no agent profile, so no middle name on file): any middle name
            // or two, since it is the asker themselves ("Anthony Gerard O. Leuterio" for Anthony Leuterio).
            $between = $a->id === null
                ? '[\p{L}\'’-]+'
                : implode('|', [...array_map(fn (string $t) => preg_quote($t, '/'), $own), '\p{L}(?![\p{L}\p{N}])']);
            $pattern = '/(?<![\p{L}\p{N}])'.preg_quote($first, '/').'(?:[\s.]+(?:'.$between.')){0,4}?\.?[\s.]+'.preg_quote($last, '/').'(?![\p{L}\p{N}])/iu';
            foreach ($candidates as $i) {
                $text = (string) $pages[$i]->text;
                if (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE) !== 1) {
                    continue;
                }
                $key = $a->id === null ? 0 : (int) $a->id;
                $found[$key] ??= ['agent_id' => $a->id === null ? null : (int) $a->id, 'name' => $full, 'slug' => $a->id === null ? null : (Str::slug($full) !== '' ? Str::slug($full).'-' : '').$a->id, 'features' => []];
                // A page about them (named twice or more, or a "Real Estate Superstar" page), or their name once in a list.
                $kind = preg_match_all($pattern, $text) >= 2 || preg_match('/\bsuperstars?\b/i', $text) === 1 ? 'feature' : 'mention';
                $found[$key]['features'][] = ['magazine_id' => (int) $pages[$i]->magazine_id, 'page' => (int) $pages[$i]->page, 'kind' => $kind, 'snippet' => self::snippet($text, mb_strlen(substr($text, 0, $m[0][1])))];
            }
        }
        foreach ($found as &$f) {
            usort($f['features'], fn (array $x, array $y) => [$x['kind'] !== 'feature', $y['magazine_id'], $x['page']] <=> [$y['kind'] !== 'feature', $x['magazine_id'], $y['page']]);
        }
        unset($f);
        $issues = $this->issueRows(array_merge(...array_map(fn (array $f) => array_column($f['features'], 'magazine_id'), array_values($found)) ?: [[]]));
        foreach ($found as &$f) {
            $f['features'] = array_map(fn (array $hit) => $hit + ['issue' => $issues[$hit['magazine_id']] ?? null], $f['features']);
        }
        unset($f);
        $features = fn (array $a) => count(array_filter($a['features'], fn (array $h) => $h['kind'] === 'feature'));
        usort($found, fn (array $a, array $b) => [$features($b), count($b['features']), $a['name']] <=> [$features($a), count($a['features']), $b['name']]);

        return array_slice(array_values($found), 0, $limit);
    }

    /**
     * The developments named on an issue's pages (or on the pages a search found) and our live listings in each: how
     * many, and the newest few. A development's whole name has to be on a page, word for word; a name shorter than six
     * letters is left out (it would be found in ordinary words).
     *
     * @param  array{magazine_id?: int, text?: string}  $where
     * @return list<array<string, mixed>>
     */
    public function projectListings(array $where, int $perProject = 4): array
    {
        if (! MagazineText::ready()) {
            return [];
        }
        $q = DB::table('magazine_pages')->orderBy('magazine_id')->orderBy('page');
        if (isset($where['magazine_id'])) {
            $q->where('magazine_id', (int) $where['magazine_id']);
        } else {
            $words = self::words((string) ($where['text'] ?? ''));
            if ($words === []) {
                return [];
            }
            $found = $this->pagesWith($words, Magazine::query()->pluck('id')->all(), 50);
            if ($found === []) {
                return [];
            }
            $q->where(function ($any) use ($found) {
                foreach ($found as $p) {
                    $any->orWhere(fn ($one) => $one->where('magazine_id', $p['magazine_id'])->where('page', $p['page']));
                }
            });
        }
        $pages = $q->get(['magazine_id', 'page', 'text'])->all();
        $on = self::pagesOfWords($pages);

        $named = [];
        // Where each development is, said with it: a page can name a namesake elsewhere ("Grand Residences").
        $projects = DB::table('projects')->leftJoin('cities', 'cities.id', '=', 'projects.city_id')->leftJoin('provinces', 'provinces.id', '=', 'projects.prov_id')
            ->whereNull('projects.deleted_at')->get(['projects.id', 'projects.name', 'projects.slug', 'cities.name as city', 'provinces.name as province']);
        foreach ($projects as $project) {
            $tokens = self::tokens((string) $project->name);
            if ($tokens === [] || mb_strlen(implode('', $tokens)) < 6) {
                continue;
            }
            $candidates = array_values(array_intersect(...array_map(fn (string $t) => $on[$t] ?? [], $tokens)));
            $pattern = '/(?<![\p{L}\p{N}])'.implode('[^\p{L}\p{N}]+', array_map(fn (string $t) => preg_quote($t, '/'), $tokens)).'(?![\p{L}\p{N}])/iu';
            foreach ($candidates as $i) {
                if (preg_match($pattern, (string) $pages[$i]->text) === 1) {
                    $named[(int) $project->id] ??= ['project_id' => (int) $project->id, 'name' => trim((string) $project->name), 'slug' => $project->slug, 'where' => implode(', ', array_filter([$project->city, $project->province])) ?: null, 'pages' => []];
                    $named[(int) $project->id]['pages'][] = ['magazine_id' => (int) $pages[$i]->magazine_id, 'page' => (int) $pages[$i]->page];
                }
            }
        }
        if ($named === []) {
            return [];
        }

        $counts = PublicListings::query()->whereIn('properties.project_id', array_keys($named))
            ->groupBy('properties.project_id')->select(PublicListings::select(['properties.project_id', DB::raw('COUNT(*) as listings')]))
            ->pluck('listings', 'project_id');
        $out = [];
        foreach ($named as $id => $project) {
            $total = (int) ($counts[$id] ?? 0);
            $listings = $total === 0 ? [] : PublicListings::query()->where('properties.project_id', $id)
                ->orderByDesc('listings.id')->limit($perProject)
                ->get(PublicListings::select(['listings.id', 'listings.name', 'listings.slug', 'listings.price', 'listings.featured_photo', 'categories.name as category']))
                ->map(fn (object $l) => [
                    'id' => (int) $l->id,
                    'name' => (string) $l->name,
                    'slug' => (string) $l->slug,
                    'price' => PublicListings::money($l->price),
                    'category' => (string) $l->category,
                    'photo' => self::firstUrl($l->featured_photo),
                ])->all();
            $out[] = $project + ['listings_total' => $total, 'listings' => $listings];
        }
        usort($out, fn (array $a, array $b) => [$b['listings_total'], $a['name']] <=> [$a['listings_total'], $b['name']]);

        return $out;
    }

    /**
     * What needs fixing in the magazine library: issues with no city, year, cover or PDF; PDFs not read or that failed;
     * issues that are pictures only (hardly any words to search); and issues whose PDFs read the same, word for word
     * (one PDF uploaded for two issues).
     *
     * @return array<string, mixed>
     */
    public function health(): array
    {
        $magazines = Magazine::query()->with('city.province')->orderByDesc('publish_year')->orderByDesc('id')->get();
        $texts = $this->texts($magazines->pluck('id')->all());
        $rows = $magazines->mapWithKeys(fn (Magazine $m) => [$m->id => self::row($m, $texts[$m->id] ?? null)])->all();
        $ids = fn (callable $test) => array_values(array_keys(array_filter($rows, $test, ARRAY_FILTER_USE_BOTH)));

        $same = [];
        if (MagazineText::ready()) {
            $prints = [];
            foreach (DB::table('magazine_pages')->orderBy('magazine_id')->orderBy('page')->get(['magazine_id', 'text']) as $p) {
                $prints[(int) $p->magazine_id] = ($prints[(int) $p->magazine_id] ?? '').md5((string) $p->text);
            }
            $groups = [];
            foreach ($prints as $id => $print) {
                $groups[md5($print)][] = $id;
            }
            $same = array_values(array_filter($groups, fn (array $g) => count($g) > 1));
        }

        return [
            'issues' => count($rows),
            'no_city' => $ids(fn (array $r) => $r['city'] === null),
            'no_year' => $ids(fn (array $r) => $r['year'] === null),
            'no_cover' => $ids(fn (array $r) => $r['cover'] === null),
            'no_pdf' => $ids(fn (array $r, int $id) => empty($magazines->firstWhere('id', $id)?->pdf_file)),
            'not_read' => $ids(fn (array $r) => $r['text'] === 'not read yet'),
            'could_not_be_read' => array_map(fn (int $id) => ['id' => $id, 'error' => (string) $texts[$id]->error], $ids(fn (array $r) => $r['text'] === 'could not be read')),
            'pictures_only' => $ids(fn (array $r, int $id) => isset($texts[$id]) && $texts[$id]->error === null && (int) $texts[$id]->pages > 0 && (int) $texts[$id]->chars / (int) $texts[$id]->pages < 300),
            'same_words' => $same,
            'rows' => $rows,
        ];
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

    /** @return array<int, array{id: int, title: string, slug: string, cover: ?string}> the issues by id, for a page's title and cover */
    private function issueRows(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Magazine::query()->whereIn('id', array_unique($ids))->get(['id', 'title', 'slug', 'cover_photo'])
            ->mapWithKeys(fn (Magazine $m) => [$m->id => ['id' => (int) $m->id, 'title' => (string) $m->title, 'slug' => (string) $m->slug, 'cover' => is_array($m->cover_photo) ? ($m->cover_photo[0] ?? null) : null]])
            ->all();
    }

    /**
     * Which of $pages each word is on (their index), so a name is tried only on the pages that have its words.
     *
     * @param  list<object>  $pages
     * @return array<string, list<int>>
     */
    private static function pagesOfWords(array $pages): array
    {
        $on = [];
        foreach ($pages as $i => $p) {
            foreach (array_unique(self::tokens((string) $p->text)) as $w) {
                $on[$w][] = $i;
            }
        }

        return $on;
    }

    /** @return list<string> every word, lower case */
    private static function tokens(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** The first address of a photo column (a JSON list or one address). */
    private static function firstUrl(mixed $value): ?string
    {
        if (is_string($value) && str_starts_with(ltrim($value), '[')) {
            $value = json_decode($value, true);
        }
        $url = is_array($value) ? ($value[0] ?? null) : $value;

        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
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
