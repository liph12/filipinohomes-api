<?php

namespace Tests\Unit;

use App\Models\Agent;
use App\Services\McpListingQuality\ListingQualityReader;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

/**
 * Which agents' public listings stay on the website is said once, Agent::LISTING_STATUSES. The few places that have to
 * spell the statuses out in a SQL string (a constant cannot call a method) are held to it here.
 */
class AgentListingStatusesTest extends TestCase
{
    public function test_active_and_deactivated_agents_keep_their_public_listings_up(): void
    {
        $this->assertSame(['active', 'deactivated'], Agent::LISTING_STATUSES);
        $this->assertSame("a.status IN ('active','deactivated')", Agent::listingStatusSql('a.status'));
    }

    public function test_the_listing_quality_reader_spells_out_the_same_statuses(): void
    {
        $live = (new ReflectionClassConstant(ListingQualityReader::class, 'LIVE'))->getValue();
        $reason = (new ReflectionClassConstant(ListingQualityReader::class, 'NOT_INDEXABLE_REASON'))->getValue();

        $this->assertStringContainsString(Agent::listingStatusSql('a.status'), $live);
        $this->assertStringContainsString("a.status NOT IN ('".implode("','", Agent::LISTING_STATUSES)."')", $reason);
    }
}
