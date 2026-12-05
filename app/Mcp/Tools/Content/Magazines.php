<?php

namespace App\Mcp\Tools\Content;

use App\Mcp\Apps\MagazinesApp;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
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
#[Description('The Filipino Homes real estate and tourism magazines published on the website: list them (newest first), by city or province and year, or find the ones whose title, description, city or pages mention some words ("Costa Mira", "tuna", "Ayala Land"), with the pages that do, a snippet of each, and the link that opens the reader at that page. magazine_id gives one issue with its pages and how each begins (its contents); with page, that page\'s words, to read or sum up an article. Every issue and page has its link on filipinohomes.com, to share. Read-only.')]
#[RendersApp(MagazinesApp::class)]
final class Magazines extends FhTool
{
    private const LIMIT = 10;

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
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::LIMIT_MAX],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $library = app(MagazineLibrary::class);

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
