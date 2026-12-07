<?php

namespace Tests\Concerns;

use App\Mcp\Support\McpLinks;
use App\Mcp\Support\McpOutput;
use Illuminate\Support\Facades\DB;

/**
 * What every list of records an MCP tool gives is held to (RecordLinks): each row says where it opens with a `link`,
 * which is null when the record has no page for the person asking, and otherwise an address on the website's own site
 * that the last lock on the door (McpOutput) leaves exactly as it was built.
 *
 * Each tool's own tests call it with that tool's rows, for each role the tool has, so a list that forgets its links
 * fails where the list is tested, with the fixture that list needs. They call it twice: as the data stands, and again
 * after breakEveryListingAddress() has made every listing's page address one the lock would blank a number in, which
 * is the case a link built from a title has to survive.
 */
trait AssertsRecordLinks
{
    /**
     * @param  mixed  $rows  the rows of one list in an answer
     * @param  string  $what  the tool and the list, for the failure message
     * @param  bool  $someLinked  whether at least one row has to have a page (false for a list where none may)
     */
    private function assertEveryRowIsLinked(mixed $rows, string $what, bool $someLinked = true): void
    {
        $this->assertIsArray($rows, "{$what}: not a list");
        $this->assertNotEmpty($rows, "{$what}: there is nothing to check");

        $site = McpLinks::site();
        $linked = 0;

        foreach ($rows as $i => $row) {
            $this->assertIsArray($row, "{$what}: row {$i}");
            $this->assertArrayHasKey('link', $row, "{$what}: row {$i} does not say where it opens");

            $link = $row['link'];

            // No page for this person: said with a null, never by leaving the key out.
            if ($link === null) {
                continue;
            }

            $linked++;
            $this->assertIsString($link, "{$what}: row {$i}");
            $this->assertStringStartsWith($site.'/', $link, "{$what}: row {$i} links somewhere that is not the website");
            $this->assertSame($link, McpOutput::text($link), "{$what}: row {$i} has a link the output lock alters");
            $this->assertStringNotContainsString('removed]', $link, "{$what}: row {$i} has a link the output lock altered");
            $this->assertDoesNotMatchRegularExpression('/[#\s]|(?:token|key|password|login|signin|otp|secret)=/i', $link, "{$what}: row {$i}");
        }

        if ($someLinked) {
            $this->assertGreaterThan(0, $linked, "{$what}: no row has a link");
        }
    }

    /**
     * Every listing's page address made into one the output lock would break: a title with a mobile number in it. A
     * link built from it would arrive with the number blanked, so no answer may carry one.
     */
    private function breakEveryListingAddress(): void
    {
        foreach (DB::table('listings')->pluck('id') as $id) {
            DB::table('listings')->where('id', $id)->update(['slug' => 'for-sale-call-0917-123-4567-now-'.$id]);
        }
    }
}
