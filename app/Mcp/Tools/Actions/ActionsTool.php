<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Tools\FhTool;
use App\Models\User;
use App\Services\AiActions\ActionReader;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * What became of the changes this person asked Claude to prepare: waiting for them on the website, made, cancelled, ran out
 * or could not be made. It only reads (ActionReader), and only the person's own. It is how Claude knows, after the person
 * has been to the website and says it is done, whether it was: the tool says what happened, and Claude says no more than that.
 */
abstract class ActionsTool extends FhTool
{
    /** The role it is made for: an admin's, or an agent's (and a team leader's). */
    abstract protected function audience(): McpRole;

    protected function open(User $user, McpRole $role): bool
    {
        return $role->covers($this->audience()) && CapabilitySwitch::allows(Capability::Actions, $role);
    }

    protected function listedBeforeSignIn(): bool
    {
        return false;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'action_id' => $schema->string()->min(32)->max(32)->description('One change, by the id the tool that prepared it gave. Leave out to list the recent ones.'),
            'status' => $schema->string()->enum(ActionReader::STATUSES)->description('Only the ones in this state. Leave out for all of them.'),
            'days' => $schema->integer()->min(1)->max(30)->description('How many days back to list (7 if left out). Changes still waiting are always listed.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'action_id' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{32}$/'],
            'status' => ['nullable', Rule::in(ActionReader::STATUSES)],
            'days' => ['nullable', 'integer', 'min:1', 'max:30'],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $reader = new ActionReader;

        if (($input['action_id'] ?? '') !== '') {
            $one = $reader->one($actor->user, (string) $input['action_id']);

            if ($one === null) {
                throw new InvalidArgumentException('There is no change with that id for this person.');
            }

            return ['change' => $one];
        }

        $recent = $reader->recent($actor->user, $input['status'] ?? null, (int) ($input['days'] ?? 7));

        return [
            'waiting_for_the_person' => $recent['waiting'],
            'count' => count($recent['rows']),
            'changes' => $recent['rows'],
            'more' => $recent['more'] ? 'There are more than '.ActionReader::LIMIT.'; narrow it with status or days.' : null,
            'note' => 'A change is made only when its status is "done". "waiting" means the person has not pressed the button on the website yet.',
        ];
    }
}
