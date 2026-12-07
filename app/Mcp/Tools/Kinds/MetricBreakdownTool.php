<?php

namespace App\Mcp\Tools\Kinds;

use App\Mcp\Support\Asks;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\RecordLinks;
use App\Services\FhOne\MetricService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;

/**
 * A number split by something (team, project, province...): the top rows. The
 * splits open to this person are the policy's: an agent cannot split by agent
 * or team, so their numbers never lead to anyone else's. A row that is an
 * agent or a team says where to open it (a `link`).
 */
abstract class MetricBreakdownTool extends MetricTool
{
    /** The splits whose rows are records with a page of their own. A place, a project or a type is a group, and has no `link`. */
    private const RECORDS = ['agent', 'team'];

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'metric' => $schema->string()->max(80)->required()->description('The number\'s id, like "deals.sold". Find it with the catalog tool.'),
            'by' => $schema->string()->enum($this->policy()->dimensions())->required()->description('What to split it by.'),
            'top' => $schema->integer()->min(1)->max(50)->default(10)->description('How many rows, biggest first (default 10).'),
            ...Asks::schema($schema, $this->policy()->filters()),
        ];
    }

    protected function rules(): array
    {
        return [
            'metric' => ['required', 'string', 'max:80'],
            'by' => ['required', Rule::in($this->policy()->dimensions())],
            'top' => ['nullable', 'integer', 'min:1', 'max:50'],
            ...Asks::rules($this->policy()->filters()),
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $by = (string) $input['by'];

        $answer = app(MetricService::class)->breakdown(
            $this->metric((string) $input['metric']),
            $by,
            Asks::range($input),
            Asks::filters($input, $this->policy(), $actor),
            (int) ($input['top'] ?? 10),
        );

        return in_array($by, self::RECORDS, true) ? $this->linked($answer, $by, $actor) : $answer;
    }

    /**
     * A split by agent or by team with a `link` on each row: where that agent or that team opens for the person asking
     * (RecordLinks). The row that gathers what has no agent or no team has nothing to open.
     *
     * @param  array<string, mixed>  $answer
     * @return array<string, mixed>
     */
    private function linked(array $answer, string $by, McpActor $actor): array
    {
        if (! isset($answer['rows']) || ! is_array($answer['rows'])) {
            return $answer;
        }

        $role = $this->policy()->role();

        $answer['rows'] = array_map(function (mixed $row) use ($by, $role, $actor): mixed {
            if (! is_array($row) || ! isset($row['key'])) {
                return $row;
            }

            $id = (int) $row['key'];

            return ['link' => $by === 'team'
                ? RecordLinks::team($role, $id, isset($row['label']) ? (string) $row['label'] : null, in_array($id, $actor->teamIds, true))
                // A split by agent is the admin's, or a team leader's of their own team: a member's page either way.
                : RecordLinks::agent($role, $id, null, false, $role === McpRole::TeamLeader),
            ] + $row;
        }, $answer['rows']);

        return $answer;
    }
}
