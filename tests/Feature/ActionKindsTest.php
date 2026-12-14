<?php

namespace Tests\Feature;

use App\Mcp\Servers\FilipinoHomesServer;
use App\Mcp\Support\Capability;
use App\Mcp\Tools\Actions\ActionsTool;
use App\Mcp\Tools\Actions\ActionTool;
use App\Mcp\Tools\Actions\MyReplyConfirm;
use App\Services\AiActions\ActionKind;
use App\Services\AiActions\ActionKinds;
use ReflectionClass;
use Tests\TestCase;

/**
 * The pieces of "Changes" that have to agree with each other when a tool or a kind is added (docs/mcp.md, "Adding a kind"):
 * the kinds the registry lists, the tools the server offers and the names the "Changes" switch says it opens.
 */
class ActionKindsTest extends TestCase
{
    public function test_every_kind_has_its_own_name_that_fits_the_column_and_is_a_kind(): void
    {
        $keys = ActionKinds::keys();

        $this->assertNotEmpty($keys);
        $this->assertSame($keys, array_values(array_unique($keys)), 'two kinds share a name');

        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z_]{1,46}$/', $key);
            $this->assertInstanceOf(ActionKind::class, ActionKinds::for($key));
        }
    }

    public function test_the_changes_switch_opens_exactly_the_tools_built_on_it(): void
    {
        $classes = (new ReflectionClass(FilipinoHomesServer::class))->getDefaultProperties()['tools'];
        $built = [];

        foreach ($classes as $class) {
            if (is_subclass_of($class, ActionTool::class) || is_subclass_of($class, ActionsTool::class)) {
                $built[] = app($class)->name();
            }
        }

        sort($built);
        // The reply box's two tools are built on ActionTool too (they need the Changes switch), and have a switch of their own.
        $opens = array_merge(Capability::Actions->tools(), Capability::Replies->tools());
        sort($opens);

        $this->assertSame($built, $opens, 'a tool built on ActionTool or ActionsTool must be named by Capability::Actions->tools() or Capability::Replies->tools(), and the other way round');
        $this->assertSame([], array_diff($opens, FilipinoHomesServer::toolNames()), 'the switch names a tool the server does not have');
    }

    public function test_a_tool_that_prepares_a_change_is_not_read_only_and_one_that_reads_is(): void
    {
        foreach ((new ReflectionClass(FilipinoHomesServer::class))->getDefaultProperties()['tools'] as $class) {
            if (is_subclass_of($class, ActionTool::class)) {
                $this->assertFalse(app($class)->annotations()['readOnlyHint'], $class);
                // The one tool whose call ends in a message going out says so (it cannot be taken back); every other only prepares.
                $this->assertSame($class === MyReplyConfirm::class, app($class)->annotations()['destructiveHint'], $class);
            }

            if (is_subclass_of($class, ActionsTool::class)) {
                $this->assertTrue(app($class)->annotations()['readOnlyHint'], $class);
            }
        }
    }
}
