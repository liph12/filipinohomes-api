<?php

namespace App\Mcp\Tools\Actions;

use App\Mcp\Support\Capability;
use App\Mcp\Support\ClientText;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\Refusal;
use App\Models\User;
use App\Services\AiActions\InquiryModerationReader;
use App\Services\AiActions\Kinds\InquiryModerationAction;
use App\Services\McpCapabilities\CapabilitySwitch;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Preparing the acceptance or the rejection of inquiries that wait for approval, for an admin to confirm (docs/mcp.md,
 * "Changes"). It changes nothing: it checks that every id is an inquiry in the queue fh_inquiries lists as
 * pending_approval, saves the decision as a waiting change (ActionTool::prepare) and answers with the link where the admin
 * reads what will happen, from live data, and presses the button. The decision itself is InquiryModerationAction's, which
 * runs what the Listing Inquiries page's own Accept and Reject run.
 *
 * The reading (which ids wait, the inquiries as they are now, what follows) is InquiryModerationReader's: queries do not
 * belong under app/Mcp. Up to ten inquiries a call; a call never replaces another.
 */
#[Name('fh_inquiry_moderation_prepare')]
#[Title('Filipino Homes: prepare accepting or rejecting inquiries (confirmed on the website)')]
#[Description('Prepares accepting or rejecting inquiries that wait for approval, for an admin to confirm on the Filipino Homes website. It only prepares: nothing is accepted or rejected until the admin opens the link, reads what will happen as the website shows it (each inquiry and its listing, who it is for, and that an accepted inquiry reaches its agent and a rejected one does not) and presses the button there. Give the decision (accept or reject) and the chat_ids of one to ten inquiries from fh_inquiries (queue pending_approval): all of them get the same decision, and it is all or nothing. It is refused for an id that is not waiting for approval. Returns the link to give the admin, what the page will show for each inquiry, and when it expires. Only when the admin asks for it.')]
final class FhInquiryModerationPrepare extends ActionTool
{
    /** Offered where the lists its ids come from are (fh_inquiries, fh_agents): the Leads and inquiries switch as well. */
    protected function open(User $user, McpRole $role): bool
    {
        return parent::open($user, $role) && CapabilitySwitch::allows(Capability::Records, $role);
    }

    protected function audience(): McpRole
    {
        return McpRole::Admin;
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'decision' => $schema->string()->enum(InquiryModerationAction::DECISIONS)->required()->description('accept (the inquiry reaches its agent) or reject (it does not).'),
            'chat_ids' => $schema->array()->items($schema->integer()->min(1))->min(1)->max(InquiryModerationReader::MAX)->required()->description('The chat_id of each inquiry, one to '.InquiryModerationReader::MAX.', from fh_inquiries (queue pending_approval). No repeats.'),
        ];
    }

    protected function rules(): array
    {
        // The count and the repeats are refused in answer(), in words, as a rule that said no; this only keeps a huge list out.
        return [
            'decision' => ['required', 'string', Rule::in(InquiryModerationAction::DECISIONS)],
            'chat_ids' => ['required', 'array', 'min:1', 'max:100'],
            'chat_ids.*' => ['required', 'integer', 'min:1'],
        ];
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $reader = app(InquiryModerationReader::class);
        $decision = (string) $input['decision'];
        $chatIds = array_map('intval', array_values($input['chat_ids']));
        $max = InquiryModerationReader::MAX;

        if (count($chatIds) > $max) {
            throw new Refusal('At most '.$max.' inquiries can be prepared at once; this has '.count($chatIds).'. Nothing was prepared.');
        }

        $repeated = array_keys(array_filter(array_count_values($chatIds), fn (int $times): bool => $times > 1));

        if ($repeated !== []) {
            throw new Refusal($this->inquiries($repeated).(count($repeated) > 1 ? ' are' : ' is').' named more than once. Each inquiry is named once. Nothing was prepared.');
        }

        $waiting = $reader->inQueue($chatIds);
        $notWaiting = array_values(array_diff($chatIds, $waiting));

        // Only what fh_inquiries lists as waiting for approval can be prepared; anything else is told by number alone.
        if ($notWaiting !== []) {
            throw new Refusal($this->inquiries($notWaiting).(count($notWaiting) > 1 ? ' are' : ' is').' not waiting for approval (decided already, or not one that fh_inquiries lists as pending_approval). Nothing was prepared.');
        }

        // The answer is worked out first and the change saved last: a failure in the reading leaves nothing waiting.
        $facts = $reader->facts($chatIds);
        $consequences = $reader->consequences($decision, $facts);
        $action = $this->prepare($actor, InquiryModerationAction::KEY, ['decision' => $decision, 'chat_ids' => $chatIds]);
        $count = count($chatIds);
        $title = ($decision === 'reject' ? 'Reject ' : 'Accept ').$count.' '.($count === 1 ? 'inquiry' : 'inquiries');

        return $this->waiting($action, $title, [
            'decision' => ['now' => 'waiting for approval', 'after_confirm' => $decision === 'reject' ? 'rejected' : 'accepted'],
            'inquiries' => array_map(fn (int $chatId): array => [
                'chat_id' => $chatId,
                // A listing's name is what an agent typed; it comes boxed like the other words people wrote.
                'listing' => ClientText::fence($facts[$chatId]->listingName ?? null, 160, 'an agent'),
                'for_agent' => $facts[$chatId]->agent ?? null,
                'thread' => McpLinks::thread($facts[$chatId]->listingSlug ?? null, $chatId),
            ], $chatIds),
            'the_page_will_say' => $consequences,
        ]);
    }

    /** @param  list<int>  $ids "Inquiry #5" or "Inquiries #5, #7" */
    private function inquiries(array $ids): string
    {
        return (count($ids) > 1 ? 'Inquiries ' : 'Inquiry ').implode(', ', array_map(fn (int $id): string => '#'.$id, $ids));
    }
}
