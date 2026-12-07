<?php

namespace App\Mcp\Tools\Content;

use App\Mcp\Apps\MagazinesApp;
use App\Mcp\Support\ClientText;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\McpTeams;
use App\Mcp\Support\RecordLinks;
use App\Mcp\Support\Refusal;
use App\Mcp\Tools\FhTool;
use App\Models\User;
use App\Services\Magazines\MagazineLibrary;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * The Filipino Homes magazines: the issues by city, year and words, the pages whose words match (the words inside
 * each PDF, read by MagazineText), one issue's pages with how each begins, and one page's words, each with the link
 * that opens the reader on the website at that page. They are published, so every role is offered the tool, with
 * no switch, through any AI. It only reads (MagazineLibrary). In Claude its answer is also drawn as a box in the chat
 * (MagazinesApp): the covers with their titles, and the pages found, each opening the reader.
 */
#[Name('magazines')]
#[Title('Filipino Homes magazines')]
#[Description('Use this, not a web search, for anything about the Filipino Homes magazines. The Filipino Homes real estate and tourism magazines published on the website: list them (newest first), by city or province and year, or find the ones whose title, description, city or pages mention some words ("Costa Mira", "tuna", "Ayala Land"), with the pages that do, a snippet of each, and the link that opens the reader at that page. magazine_id gives one issue with its pages and how each begins (its contents); with page, that page\'s words, to read or sum up an article. featured: the pages that name the person (an agent; a team leader also their members; an admin any agent, by name with text), to share. listings, with magazine_id or text: the developments those pages name and our live listings in them. health (admins): what needs fixing in the magazines. Every issue and page has its link on filipinohomes.com, to share. Read-only.')]
#[RendersApp(MagazinesApp::class)]
final class Magazines extends FhTool
{
    private const LIMIT = 10;

    /** The pages listed for each featured agent (the rest are counted: pages_total). */
    private const FEATURE_PAGES = 5;

    private const LIMIT_MAX = 50;

    /** The most of one page's words sent back. */
    private const PAGE_MAX = 12000;

    protected function open(User $user, McpRole $role): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'text' => $schema->string()->min(2)->max(120)->description('Words to find in the issues\' titles, descriptions, cities and pages, for example "Costa Mira Panglao" or "Bohol MICE". Every word has to be there.'),
            'city' => $schema->string()->min(2)->max(80)->description('Only the issues about this city or province, for example "Cebu" or "Davao".'),
            'year' => $schema->integer()->min(2000)->max(2100)->description('Only the issues of this year.'),
            'magazine_id' => $schema->integer()->min(1)->description('One issue: its details and its pages with how each begins.'),
            'page' => $schema->integer()->min(1)->max(2000)->description('With magazine_id: the words on this page of the issue (its PDF page).'),
            'featured' => $schema->boolean()->description('The magazine pages that name you (an agent), you and your members (a team leader), or any agent (an admin; give text to look for one by name), each with its link and a snippet, for "Was I in a magazine?". To share, write the person a short post with the page link.'),
            'mine' => $schema->boolean()->description('With featured: only the pages that name you, the person asking (your agent profile, or your account\'s own name). Use it for "Was I featured?", an admin\'s too; without it an admin gets every agent and a team leader their members as well.'),
            'listings' => $schema->boolean()->description('With magazine_id (an issue) or text (the pages that mention it): the developments those pages name, and how many live listings we have in each with the newest few, each with its link.'),
            'health' => $schema->boolean()->description('Admins only: what needs fixing in the magazines (no city, year, cover or PDF; not read; pictures only; one PDF used for two issues).'),
            'limit' => $schema->integer()->min(1)->max(self::LIMIT_MAX)->default(self::LIMIT)->description('How many issues, newest first (default '.self::LIMIT.').'),
        ];
    }

    protected function rules(): array
    {
        return [
            'text' => ['nullable', 'string', 'min:2', 'max:120'],
            'city' => ['nullable', 'string', 'min:2', 'max:80'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'magazine_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'featured' => ['nullable', 'boolean'],
            'mine' => ['nullable', 'boolean'],
            'listings' => ['nullable', 'boolean'],
            'health' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::LIMIT_MAX],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $library = app(MagazineLibrary::class);

        if ((bool) ($input['health'] ?? false)) {
            if ($actor->role !== McpRole::Admin) {
                throw new Refusal('The magazine check is for admins.');
            }

            return $this->health($library);
        }
        if ((bool) ($input['featured'] ?? false)) {
            return $this->featured($library, $actor, $input['text'] ?? null, (int) ($input['limit'] ?? self::LIMIT), (bool) ($input['mine'] ?? false));
        }
        if ((bool) ($input['listings'] ?? false)) {
            if (! isset($input['magazine_id']) && ! isset($input['text'])) {
                throw new InvalidArgumentException('Listings need an issue (magazine_id) or words (text) whose pages name the developments.');
            }
            $answer = isset($input['magazine_id'])
                ? $this->issue($library, (int) $input['magazine_id'], null)
                : $this->answer(['text' => $input['text']] + array_intersect_key($input, ['city' => 1, 'year' => 1, 'limit' => 1]), $actor);
            $projects = $library->projectListings(isset($input['magazine_id']) ? ['magazine_id' => (int) $input['magazine_id']] : ['text' => (string) $input['text']]);

            return $answer + [
                'projects' => array_map(fn (array $p) => self::project($p), $projects),
                'projects_note' => $projects === []
                    ? 'These pages name none of the developments we list.'
                    : 'The developments these pages name, with where each is, how many live listings we have in each and the newest few. A page can name a namesake elsewhere: check that the development\'s place fits the article. A listing\'s title is what its agent wrote.',
            ];
        }

        if (isset($input['magazine_id'])) {
            return $this->issue($library, (int) $input['magazine_id'], isset($input['page']) ? (int) $input['page'] : null);
        }
        if (isset($input['page'])) {
            throw new InvalidArgumentException('A page needs its magazine_id.');
        }

        $found = $library->find([
            'text' => $input['text'] ?? null,
            'city' => $input['city'] ?? null,
            'year' => $input['year'] ?? null,
        ], (int) ($input['limit'] ?? self::LIMIT));
        $status = $library->status();
        $out = [
            'total' => $found['total'],
            'magazines' => array_map(fn (array $m) => self::issueRow($m), $found['magazines']),
        ];
        if ($found['words'] !== []) {
            $out['searched_for'] = $found['words'];
            $out['found_in_pages'] = array_map(fn (array $p) => [
                'magazine_id' => $p['magazine_id'],
                'title' => $p['title'],
                'page' => $p['page'],
                'mentions' => $p['mentions'],
                'snippet' => $p['snippet'],
                'link' => McpLinks::magazine($p['slug'], $p['page']),
            ], $found['pages']);
        }
        $out['notes'] = array_values(array_filter([
            $status['read'] < $status['issues'] ? sprintf('The words of %d of the %d issues are read so far; the rest can be found by title, description and city only until they are.', $status['read'], $status['issues']) : null,
            $found['total'] === 0 ? 'No issue matches. List them without a city, a year or words to see every issue.' : null,
            $found['total'] > count($found['magazines']) ? sprintf('%d of %d issues are listed; ask with a city, a year, words or a higher limit.', count($found['magazines']), $found['total']) : null,
            $found['words'] !== [] ? 'Snippets are the PDF\'s words in reading order, which can run across columns: open the page (magazine_id and page) to read it whole.' : null,
        ]));

        return $out;
    }

    /** @return array<string, mixed> one issue, with its contents or one page */
    private function issue(MagazineLibrary $library, int $id, ?int $page): array
    {
        $issue = $library->issue($id);
        if ($issue === null) {
            throw new InvalidArgumentException("There is no magazine {$id}. List them without magazine_id to see their ids.");
        }
        $m = $issue['magazine'];
        if ($page !== null) {
            $text = $library->page($id, $page);
            if ($text === null) {
                throw new InvalidArgumentException($issue['contents'] === []
                    ? 'The words of this issue are not read yet.'
                    : sprintf('This issue has pages 1 to %d.', max(array_column($issue['contents'], 'page'))));
            }

            return [
                'magazine' => self::issueRow($m),
                'page' => [
                    'page' => $page,
                    'link' => McpLinks::magazine($m['slug'], $page),
                    'words' => mb_strlen($text) > self::PAGE_MAX ? mb_substr($text, 0, self::PAGE_MAX).'…' : $text,
                    'note' => 'The PDF\'s words in reading order: a page laid out in columns can interleave them, and a page that is only a picture has none.',
                ],
            ];
        }

        return [
            'magazine' => self::issueRow($m),
            'contents' => array_map(fn (array $c) => $c + ['link' => McpLinks::magazine($m['slug'], $c['page'])], $issue['contents']),
            'notes' => $issue['contents'] === [] ? ['The words of this issue are not read yet, so its pages cannot be listed.'] : ['Each page with how it begins; ask with page for its words.'],
        ];
    }

    /** @return array<string, mixed> the pages that name the person, or their members, or any agent (an admin) */
    private function featured(MagazineLibrary $library, McpActor $actor, ?string $name, int $limit, bool $mine): array
    {
        // Whose: an admin anyone's; a team leader their own and their members'; an agent their own.
        $ids = null;
        if ($actor->role !== McpRole::Admin) {
            $ids = $actor->agentId !== null ? [$actor->agentId] : [];
            if ($actor->role === McpRole::TeamLeader) {
                foreach ($actor->teamIds as $team) {
                    $ids = [...$ids, ...McpTeams::members($team)];
                }
            }
            $ids = array_values(array_unique($ids));
        }
        // "Was I featured?": the asker alone, by their agent profile or their account's name (an admin's too).
        $found = $mine ? $library->featuresOf($actor->user->id) : $library->features($ids, $actor->role === McpRole::Admin ? $name : null, $limit);

        return [
            'featured' => array_map(fn (array $a) => [
                'agent_id' => $a['agent_id'],
                'name' => $a['name'],
                'yours' => $mine || ($a['agent_id'] !== null && $a['agent_id'] === $actor->agentId),
                'profile' => $a['slug'] !== null ? McpLinks::agent($a['slug']) : null,
                'pages_total' => count($a['features']),
                'pages' => array_map(fn (array $f) => [
                    'magazine_id' => $f['magazine_id'],
                    'title' => $f['issue']['title'] ?? null,
                    'cover' => $f['issue']['cover'] ?? null,
                    'page' => $f['page'],
                    'kind' => $f['kind'],
                    'snippet' => $f['snippet'],
                    'link' => McpLinks::magazine($f['issue']['slug'] ?? (string) $f['magazine_id'], $f['page']),
                ], array_slice($a['features'], 0, self::FEATURE_PAGES)),
            ], $found),
            'notes' => array_values(array_filter([
                $found === [] ? match (true) {
                    $mine => 'You are not named in the magazines yet.',
                    $actor->role === McpRole::Admin => 'No agent is named in the magazines'.($name !== null ? ' by that name' : '').'.',
                    $actor->role === McpRole::TeamLeader => 'Neither you nor your members are named in the magazines yet.',
                    default => 'You are not named in the magazines yet.',
                } : null,
                'kind: "feature" is a page about them (named twice or more, or a Real Estate Superstar page), "mention" their name once, as in a list. Features come first.',
                'Found by name (first name, last name), so a namesake would count too: check the page before sharing.',
                $found !== [] ? 'To share a feature, write a short post for Facebook or Messenger with the page link.' : null,
            ])),
        ];
    }

    /** @return array<string, mixed> what needs fixing in the magazines, each issue with its link and the dashboard's */
    private function health(MagazineLibrary $library): array
    {
        $h = $library->health();
        $rows = $h['rows'];
        $issue = fn (int $id) => ['id' => $id, 'title' => $rows[$id]['title'] ?? (string) $id, 'cover' => $rows[$id]['cover'] ?? null, 'link' => McpLinks::magazine($rows[$id]['slug'] ?? (string) $id)];
        $list = fn (array $ids) => array_map($issue, $ids);

        return [
            'health' => [
                'issues' => $h['issues'],
                'no_city' => $list($h['no_city']),
                'no_year' => $list($h['no_year']),
                'no_cover' => $list($h['no_cover']),
                'no_pdf' => $list($h['no_pdf']),
                'not_read' => $list($h['not_read']),
                'could_not_be_read' => array_map(fn (array $e) => $issue($e['id']) + ['error' => $e['error']], $h['could_not_be_read']),
                'pictures_only' => $list($h['pictures_only']),
                'same_words' => array_map($list, $h['same_words']),
            ],
            'dashboard' => McpLinks::adminPage('/admin/company-ecosystem/magazines'),
            'notes' => [
                'no_city: the website\'s "Filter by city" cannot find them. pictures_only: hardly any words, so searches will not find what is in them. same_words: the same PDF was uploaded for these issues, so one of them probably has the wrong PDF.',
                'Fix them on the dashboard\'s Magazines page; a new PDF is read again by itself.',
            ],
        ];
    }

    /** @return array<string, mixed> a development named in the pages, with our live listings in it */
    private static function project(array $p): array
    {
        return [
            'project' => $p['name'],
            'where' => $p['where'],
            'link' => $p['slug'] ? McpLinks::project((string) $p['slug']) : null,
            'named_on' => $p['pages'],
            'listings_total' => $p['listings_total'],
            'listings' => array_map(fn (array $l) => [
                'id' => $l['id'],
                'title' => ClientText::fence($l['name'], 160, 'an agent'),
                'price' => $l['price'],
                'category' => $l['category'],
                'photo' => $l['photo'],
                // A live listing's public page, unless the last lock would break the address (a number in it).
                'link' => RecordLinks::listingPublicPage($l['slug'], true),
            ], $p['listings']),
        ];
    }

    /** @return array<string, mixed> */
    private static function issueRow(array $m): array
    {
        return [
            'id' => $m['id'],
            'title' => $m['title'],
            'city' => $m['city'],
            'year' => $m['year'],
            'description' => $m['description'],
            'pages' => $m['pages'],
            'words' => $m['text'],
            'link' => McpLinks::magazine($m['slug']),
            'cover' => $m['cover'],
        ];
    }
}
