<?php

namespace Tests\Support;

use App\Models\McpPendingAction;
use App\Models\User;
use App\Services\AiActions\ActionKind;
use App\Services\AiActions\ActionRefused;
use App\Services\AiActions\Preview;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A kind of change for the framework's tests: the record's "state" is a string the test moves, what is done is a row in
 * fake_effects (so a test can see whether it was kept or undone), and what goes wrong is chosen by the test.
 */
class FakeActionKind implements ActionKind
{
    public static string $state = 'one';

    public static int $runs = 0;

    public static bool $may = true;

    public static ?string $refuse = null;

    public static bool $crash = false;

    /** @var callable|null run while the action is being made (to look at what the claim looks like at that moment) */
    public static $during = null;

    public static function reset(): void
    {
        self::$state = 'one';
        self::$runs = 0;
        self::$may = true;
        self::$refuse = null;
        self::$crash = false;
        self::$during = null;
    }

    public static function key(): string
    {
        return 'fake_note';
    }

    public function confirmable(): bool
    {
        return true;
    }

    public function title(McpPendingAction $action): string
    {
        return 'Write note '.($action->payload['note'] ?? '');
    }

    public function openPath(McpPendingAction $action): string
    {
        return '/connect/action?id='.$action->public_id;
    }

    public function preview(McpPendingAction $action, User $person): Preview
    {
        return new Preview(
            'Write the note "'.($action->payload['note'] ?? '').'"',
            ['type' => 'note', 'label' => 'Note '.$action->record_id, 'link' => null],
            [['label' => 'State', 'before' => self::$state, 'after' => 'written']],
            ['Nobody else is told.'],
            'Write the note',
            self::$state === 'blocked' ? 'This note cannot be written now.' : null,
        );
    }

    public function fingerprint(McpPendingAction $action): string
    {
        return hash('sha256', 'fake|'.$action->record_id.'|'.self::$state);
    }

    public function mayConfirm(McpPendingAction $action, User $person): bool
    {
        return self::$may;
    }

    public function execute(McpPendingAction $action, User $person): array
    {
        self::$runs++;
        DB::table('fake_effects')->insert(['note' => (string) ($action->payload['note'] ?? ''), 'by' => $person->id]);

        if (self::$during !== null) {
            (self::$during)($action);
        }

        if (self::$crash) {
            throw new RuntimeException('SQLSTATE[HY000]: secret statement text');
        }

        if (self::$refuse !== null) {
            throw new ActionRefused(self::$refuse);
        }

        return ['message' => 'The note was written.', 'link' => 'https://filipinohomes.com/notes/'.$action->record_id, 'link_label' => 'Open the note'];
    }
}
