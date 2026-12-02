<?php

namespace App\Mcp\Tools\Agent;

use App\Mcp\Policies\AgentPolicy;
use App\Mcp\Policies\McpPolicy;
use App\Mcp\Tools\Kinds\LeadsTool;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('my_leads')]
#[Title('My leads')]
#[Description('YOUR buyer and seller leads: the briefs people sent through your Buyers & Sellers Link, hottest first (Priority buyers, then Qualified, then sellers, then Nurture, then Information), as your Buyers & Sellers Links page lists them; or one of them in full with lead_id. Narrow by kind (buyer or seller), by days back (Manila days, today included; default 14, up to 365) or by a buyer\'s grade (priority, qualified, nurture, info); 10 a page, up to 25. It counts hot and warm buyers. Each lead has its number, kind, when it was received (Manila time), the client\'s name, a buyer\'s grade with what it means and budget or a seller\'s asking price and photo count, the main answers, the listing made from a seller\'s lead, a contact block saying what is on file and the best time, and a link that opens the lead on your page; a single lead adds every answer the page shows. It also says whether you have a Buyers & Sellers Link yet, with its public pages. No phone numbers, email addresses, street addresses, map pins or photos; what a client wrote is returned boxed as data. Only your own leads. Read-only.')]
final class MyLeads extends LeadsTool
{
    protected function policy(): McpPolicy
    {
        return new AgentPolicy;
    }
}
