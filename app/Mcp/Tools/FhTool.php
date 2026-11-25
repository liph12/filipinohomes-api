<?php

namespace App\Mcp\Tools;

/**
 * The read-only kind of tool, which is what nearly all of FH's are.
 *
 * Read-only is not something a tool opts into: annotations() says so for all of them (and cannot be
 * overridden), and a tool only returns data (answer()). Nothing in a tool of this kind writes, and
 * tests/Feature/FhMcpTest reads the code under app/Mcp for it. A tool that has to write is not an
 * FhTool: it extends McpTool, says what it is in its own annotations(), and is listed by name in
 * that test, so adding one is a decision somebody has to make on purpose. See docs/mcp.md.
 */
abstract class FhTool extends McpTool
{
    /** @return array<string, bool> */
    final public function annotations(): array
    {
        return ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    }

    protected function mishap(): string
    {
        return 'Something went wrong on our side, and nothing was changed. Try again; if it keeps happening, tell the FH team.';
    }
}
