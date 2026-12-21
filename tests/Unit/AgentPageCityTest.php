<?php

namespace Tests\Unit;

use App\Http\Resources\AgentPageResource;
use PHPUnit\Framework\TestCase;

/** The AgentPages card's "Cebu City · 35 listings": the city is read from the agent's free-text address. */
class AgentPageCityTest extends TestCase
{
    public function test_the_city_is_read_from_the_agents_address(): void
    {
        // The part that says "City" when one does.
        $this->assertSame('Davao City', AgentPageResource::cityOf('118 Elpidio Quirino Ave, Poblacion District, Davao City, Davao del Sur, Philippines'));
        $this->assertSame('Cebu City', AgentPageResource::cityOf('Lahug, Cebu City, Cebu, 6000, Philippines'));
        $this->assertSame('Mandaue City', AgentPageResource::cityOf('Mandaue City, 6014 Cebu, Philippines'));
        // Else the part before the province, the postal code and the country left out.
        $this->assertSame('Consolacion', AgentPageResource::cityOf('V&G Subdivision, Consolacion, 6001 Cebu, Philippines'));
        $this->assertSame('Las Piñas', AgentPageResource::cityOf('Pilar, Las Piñas, Metro Manila, Philippines'));
        // One part only: that part. No address: nothing.
        $this->assertSame('Cebu', AgentPageResource::cityOf('Cebu'));
        $this->assertNull(AgentPageResource::cityOf(''));
        $this->assertNull(AgentPageResource::cityOf(null));
        $this->assertNull(AgentPageResource::cityOf('Philippines'));
    }
}
