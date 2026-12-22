<?php

namespace App\Mcp\Tools\Kinds;

use App\Mcp\Support\AgentKnowledge;
use App\Mcp\Support\Capability;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\McpRole;
use App\Mcp\Support\Refusal;
use App\Mcp\Tools\ReportTool;
use App\Services\FhOne\BreakdownService;
use App\Services\McpCapabilities\CapabilitySwitch;
use App\Services\McpGuide\OwnBriefLink;
use App\Services\Reports\Executive\MetricRegistry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * "What can I ask?": everything this person can ask the connector, by topic, with what each topic
 * covers and example questions, for Claude to show in full. The numbers each topic covers come from
 * the catalog through the person's own policy, so the guide never offers something their tools would
 * refuse and stays right as numbers are added; only the topics' titles and example questions are
 * written here. An admin's guide also has the tools that are not catalog numbers (traffic, AI
 * visibility, the client journey), and everyone's has the BIR zonal values.
 *
 * An agent's and a team leader's guide also takes an optional topic (AgentKnowledge): how the agent side of the
 * website works, as reference text with the pages and their links. Without one, the answer is what it always was plus
 * the list of topics (site_topics) to pick from. The topics open with the "More answers" switch like the admin's
 * (System Settings > AI access): while it is closed for the person, the answer is what it always was, a topic is
 * turned away plainly, and the list is not there. The admin's own guide (fh_guide) has no topic.
 */
abstract class GuideTool extends ReportTool
{
    /**
     * The catalog's numbers by topic, in the order shown: [title, id prefixes, examples per audience].
     * Example questions are written for an admin ("company"), a team leader ("team") and an agent ("own").
     */
    private const TOPICS = [
        'inquiries' => ['Inquiries', ['inquiries.'], [
            'company' => ['Unanswered inquiries by team this month', 'How many inquiries did we get this month vs last month?', 'Which inquiries are still waiting for approval?'],
            'team' => ['Unanswered inquiries by member this month', 'What is my team\'s median first-reply time?', 'Which of my team\'s inquiries have no reply after a day?'],
            'own' => ['How many inquiries did I get this month?', 'Which of my inquiries have no reply yet?', 'What is my median first-reply time?'],
        ]],
        'leads' => ['Leads & direct messages', ['leads.', 'direct.', 'briefs.', 'open_house.'], [
            'company' => ['All leads this month by source', 'Which agents have the most leads nobody answered?', 'How many leads went to agents who were not active on FH?'],
            'team' => ['My team\'s leads this month', 'Which members have leads nobody answered?', 'Direct messages to my team that are still waiting'],
            'own' => ['How many leads did I get this month?', 'Direct messages I have not answered yet', 'How many Buyer & Seller Link briefs did I get?'],
        ]],
        'listings' => ['Listings & prices', ['listings.'], [
            'company' => ['Listings added in Cebu by property type this month', 'Live listings by office region', 'Median price per sqm for sale in Davao'],
            'team' => ['Listings my team added this month, by member', 'My team\'s live listings by city', 'Median price per sqm of my team\'s listings for sale'],
            'own' => ['How many listings did I add this month?', 'My live listings by city', 'Median price per sqm of my listings for sale'],
        ]],
        'deals' => ['Deals', ['deals.'], [
            'company' => ['Deals by team last quarter', 'How many listings were marked sold this month vs last month?'],
            'team' => ['My team\'s deals this quarter, by member', 'Sold vs rented for my team this year'],
            'own' => ['My deals this year', 'How many of my listings were marked sold this month?'],
        ]],
        'claims' => ['Said "sold" but still listed', ['claims.'], [
            'company' => ['Listings agents said were sold but never marked sold', 'How many leads came in after an agent said "sold"?'],
            'team' => ['My team\'s listings said to be sold but still listed'],
            'own' => ['Which of my listings did I say were sold but never marked?'],
        ]],
        'audit' => ['Audit & Authority to Sell', ['audit.', 'ats.'], [
            'company' => ['Which listings have an ATS expiring this month?', 'Flagged listings by team', 'How many listings are still not audited?'],
            'team' => ['My team\'s ATS expiring in the next 30 days', 'Which of my team\'s listings are flagged?'],
            'own' => ['Which of my listings have an ATS expiring soon?', 'Are any of my listings flagged or waiting for re-review?'],
        ]],
        'clients' => ['Clients & users', ['usage.'], [
            'company' => ['New clients this month vs last month', 'How many clients were active in the last 30 days?', 'Unfinished sign-ups this week'],
            'team' => [],
            'own' => [],
        ]],
        'agents' => ['Agents', ['agents.'], [
            'company' => ['Which agents went quiet this month?', 'Agents who have not opened FH in 30 days, by team', 'How many agents posted a listing this week?'],
            'team' => ['Which of my members went quiet this month?', 'Members who have not opened FH in 30 days'],
            'own' => [],
        ]],
        'teams' => ['Teams', ['teams.'], [
            'company' => ['Teams with no activity in the last 30 days', 'Teams without a leader'],
            'team' => [],
            'own' => [],
        ]],
    ];

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        $role = $this->policy()->role();

        if ($role === McpRole::Admin) {
            return [];
        }

        return [
            'topic' => $schema->string()->enum(AgentKnowledge::keys($role))->description('One topic about how the website works for you, for its steps and facts, its pages with links and example questions. Leave out for the guide to your numbers, which then lists the topics.'),
        ];
    }

    protected function rules(): array
    {
        $role = $this->policy()->role();

        return $role === McpRole::Admin ? [] : ['topic' => ['nullable', 'string', Rule::in(AgentKnowledge::keys($role))]];
    }

    /** What the caller is told for a topic that is not one: the topics, and nothing of what was sent. */
    protected function invalid(ValidationException $e): string
    {
        return 'That is not one of the topics. They are: '.implode(', ', AgentKnowledge::keys($this->policy()->role())).'. Leave the topic out to list them.';
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $role = $this->policy()->role();
        $topic = (string) ($input['topic'] ?? '');
        $site = $role !== McpRole::Admin && CapabilitySwitch::allows(Capability::More, $role);

        if ($topic !== '') {
            if (! $site) {
                throw new Refusal('The guide to how the website works is not open to your account.');
            }

            return AgentKnowledge::topic($topic, $role, $topic === 'links' ? OwnBriefLink::of($actor->user) : null);
        }

        $answer = $this->numbers($role);

        if ($site) {
            $answer['site_topics'] = AgentKnowledge::index($role);
        }

        return $answer;
    }

    /**
     * The guide to what the person can ask of the numbers (and their events): what the guide always answered.
     *
     * @return array<string, mixed>
     */
    private function numbers(McpRole $role): array
    {
        $policy = $this->policy();
        $audience = match ($role) {
            McpRole::Admin => 'company',
            McpRole::TeamLeader => 'team',
            McpRole::Agent => 'own',
        };
        $prefix = match ($role) {
            McpRole::Admin => 'fh',
            McpRole::TeamLeader => 'team',
            McpRole::Agent => 'my',
        };

        $sections = $role === McpRole::Admin ? $this->companyOnlySections() : [];
        if ($role === McpRole::TeamLeader) {
            $sections[] = [
                'title' => 'Your team',
                'tools' => ['team_roster'],
                'covers' => ['the teams you lead and who is in each', 'whether the team\'s numbers count each member'],
                'examples' => ['Who is in my team?', 'Which of my members are counted in the team\'s numbers?'],
            ];
        }

        if ($role !== McpRole::Admin) {
            // An agent's (and a team leader's) own company events.
            $changes = CapabilitySwitch::allows(Capability::Actions, $role);
            $sections[] = [
                'title' => 'Your events',
                'tools' => $changes ? ['my_events', 'my_event_prepare'] : ['my_events'],
                'covers' => array_merge(
                    ['the company events you created: when and where, how many days, shown on the public site or not, accepting registrations, seats, how many signed up (not who); one event opened in full with its seats day by day and its sign-up questions'],
                    $changes ? ['creating a new event, not visible to the public yet and not taking sign-ups yet: Claude asks for what is missing (date, time, venue, days, seats, description, a video link, extra sign-up questions), repeats it back and saves it once to your own page, which you need to have (you add its photo and make it public on the website)', 'preparing a change to one of your events, which you confirm on the website after seeing it before and after (not deleting them; sign-ups are in your dashboard\'s Events page)'] : [],
                ),
                'examples' => $changes
                    ? ['What events do I have coming up?', 'Create an event: Open House at Mandaue, Dec 13 2026, 9am', 'Prepare closing registrations for my Open House']
                    : ['What events do I have coming up?', 'How many people signed up for my next event?'],
            ];
        }

        foreach (self::TOPICS as [$title, $prefixes, $examples]) {
            $covers = [];
            foreach (MetricRegistry::keys() as $key) {
                if ($policy->allowsMetric($key) && $this->startsWithAny($key, $prefixes)) {
                    $covers[] = MetricRegistry::get($key)['ai'];
                }
            }
            if ($covers === []) {
                continue;
            }
            $sections[] = [
                'title' => $title,
                'tools' => ["{$prefix}_metric", "{$prefix}_metric_breakdown", "{$prefix}_metric_records"],
                'covers' => $covers,
                'examples' => $examples[$audience],
            ];
        }

        // Everyone's, and not a catalog number: the BIR zonal values (zonal_value).
        $sections[] = [
            'title' => 'BIR zonal values',
            'tools' => ['zonal_value'],
            'covers' => ['the BIR zonal value per sqm of a city (every barangay), a barangay (every street, subdivision and condominium record, by land class), or a street or building', 'what a lot or unit of a given size is worth at it, and the sale taxes on a price', 'a listing\'s own zonal value', 'what listings for sale ask against the zonal value'],
            'examples' => ['What is the zonal value in Lahug, Cebu City?', 'Zonal value of a 300 sqm lot on Gorordo Avenue, Cebu City, selling for 12 million', 'Zonal value at this pin: 10.3304, 123.9066', 'Zonal value of Avida Towers Riala', 'Zonal values vs asking prices in Banilad, Cebu City'],
        ];

        // Everyone's: our live listings by what is wanted (find_listings).
        $sections[] = [
            'title' => 'Listings for sale or rent',
            'tools' => ['find_listings'],
            'covers' => ['our live listings (public, active agent, not sold or rented) by place, type, sale or rent, price range, bedrooms and development, newest first, each with its link to forward'],
            'examples' => ['House and lot for sale in Cebu City, 6M up', '2-bedroom condos for rent in Lahug under 40k a month', 'Lots for sale in Talamban'],
        ];

        // Everyone's: the developments we have units in (find_projects).
        $sections[] = [
            'title' => 'Developments',
            'tools' => ['find_projects'],
            'covers' => ['the developments (condominiums, subdivisions) we have live units in, by name, place, sale or rent, type, price and bedrooms, most units first, each with its price ranges, unit kinds, photo and page'],
            'examples' => ['Condos for sale in Cebu City under 5M', 'What developments do we have in Lapu-Lapu?', 'Tell me about Mivesa Garden Residences'],
        ];

        // Everyone's: what our live listings in a place ask (market_prices).
        $sections[] = [
            'title' => 'Market prices',
            'tools' => ['market_prices'],
            'covers' => ['what our live listings in a province, city or barangay ask, for one type or all, for sale, for rent or foreclosed: the median, average, range and middle half, in total and per square metre'],
            'examples' => ['Average price per sqm of condos for sale in Cebu City', 'Is 38M high for a house in Busay, Cebu City?', 'How much is rent for a condo in Makati?'],
        ];

        // Everyone's: our offices, nearest first (find_offices).
        $sections[] = [
            'title' => 'Offices',
            'tools' => ['find_offices'],
            'covers' => ['our offices by name, or nearest to a province, city, barangay or a point, each with its address, contact person, distance, page and directions'],
            'examples' => ['Where is the nearest Filipino Homes office to Lahug, Cebu City?', 'Do we have an office in Bohol?', 'List all our offices'],
        ];

        // Everyone's: a home loan worked out (loan_calculator).
        $sections[] = [
            'title' => 'Monthly payments',
            'tools' => ['loan_calculator'],
            'covers' => ['the monthly payment of a price or one of our listings, with the down payment, fees and taxes, cash up front and the income needed, over 10 to 30 years at Pag-IBIG and bank rates', 'the price a monthly budget or income can afford'],
            'examples' => ['Monthly payment for a 4.5M condo with 10% down over 25 years', 'How much house can I afford with a 60k monthly income?', 'Monthly amortization of listing 16309'],
        ];

        // Everyone's too: the published magazines and what is in them (magazines).
        $sections[] = [
            'title' => 'Magazines',
            'tools' => ['magazines'],
            'covers' => array_merge(
                ['the Filipino Homes magazines: by city, year or words, newest first, each with its link', 'which issue and page mentions a project, a developer or a place', 'an issue\'s pages with how each begins, and the words of a page to read or sum up'],
                [match ($role) {
                    McpRole::Admin => 'the pages that feature an agent, any agent or by name, to share',
                    McpRole::TeamLeader => 'the pages that feature you or your members, to share',
                    McpRole::Agent => 'the pages that feature you, to share',
                }, 'our live listings in the developments an issue names'],
                $role === McpRole::Admin ? ['what needs fixing in the magazines: no city, pictures only, one PDF in two issues'] : [],
            ),
            'examples' => array_merge(
                ['Was I featured in a magazine?', 'Which issue talks about Costa Mira?', 'Show our listings in the developments the September issue names', 'Send me the link to the September 2026 issue'],
                $role === McpRole::Admin ? ['Check the magazines for problems'] : [],
            ),
        ];

        $splits = array_map(fn (string $dim): string => BreakdownService::DIMENSIONS[$dim]['label'] ?? $dim, $policy->dimensions());

        return [
            'for' => match ($role) {
                McpRole::Admin => 'an admin: the whole company',
                McpRole::TeamLeader => 'a team leader: the teams you lead and their members, and your own numbers as an agent (ask for "my" numbers)',
                McpRole::Agent => 'an agent: your own listings, leads and deals only',
            },
            'present_it' => 'Show the person every section below, each with a short line on what it covers and its example questions. Do not shorten it to a few bullets or leave sections out. Then mention the "for any number" options and what cannot be done, and ask what they want to start with.',
            'dates' => 'Any days they name, up to a year at a time; the last 30 days when they do not say.',
            'splits' => $splits,
            'sections' => array_values(array_filter($sections, fn (array $s): bool => $s['examples'] !== [] || $s['covers'] !== [])),
            'for_any_number' => [
                'compare it with the period just before ("vs last month") when it is counted over the days; a number that is "as of now" (live listings, hanging inquiries, audit counts) cannot be set beside an earlier span, so ask for it again with the earlier dates',
                'split it by '.implode(', ', array_map('strtolower', $splits)),
                'list the records behind it (which listings, inquiries or agents)',
            ],
            'cannot' => 'Change, create, delete or send anything; show anyone\'s email or phone number'.match ($role) {
                McpRole::Admin => '.',
                McpRole::TeamLeader => '; or show another team\'s numbers.',
                McpRole::Agent => '; or show other agents\' numbers.',
            },
        ];
    }

    /** The admin's tools that are not catalog numbers. @return list<array<string, mixed>> */
    private function companyOnlySections(): array
    {
        $changes = CapabilitySwitch::allows(Capability::Actions, McpRole::Admin);

        return [
            [
                'title' => 'Company events',
                'tools' => $changes ? ['fh_events', 'fh_event_prepare'] : ['fh_events'],
                'covers' => array_merge(
                    ['the company events: when and where, how many days, shown on the public site or not, accepting registrations, seats, how many signed up (not who); one event opened in full with its seats day by day and its sign-up questions'],
                    $changes ? ['creating a new event, not visible to the public yet and not taking sign-ups yet: Claude asks for what is missing (date, time, venue, days, seats, description, a video link, extra sign-up questions), repeats it back and saves it once (its photo is added and it is made public on the website)', 'preparing a change to an event, which the person confirms on the website after seeing it before and after (not deleting it)'] : [],
                ),
                'examples' => $changes
                    ? ['What events are coming up?', 'Create an event: Year-end party, Dec 19 2026 6pm, Radisson Blu Cebu', 'Prepare moving the Year-end party to 7pm and closing registrations']
                    : ['What events are coming up?', 'How many people signed up for our next event?'],
            ],
            [
                'title' => 'Website traffic',
                'tools' => ['fh_traffic'],
                'covers' => ['visits and unique visitors per source (google, facebook, direct, chatgpt, referral...)', 'which source brought each visitor first', 'new and returning clients each source brought', 'the sites behind "referral"', 'visitors by country, region and city', 'a day-by-day trend'],
                'examples' => ['Traffic by source last week', 'Which source brought the most first-time visitors this month?', 'Daily visitors for the last 14 days'],
            ],
            [
                'title' => 'AI visibility',
                'tools' => ['fh_ai_visibility'],
                'covers' => ['how often ChatGPT, Perplexity and Claude opened our pages to answer someone', 'AI search crawls', 'people who clicked through from an AI assistant', 'the pages and listings AI looks at most', 'a day-by-day trend'],
                'examples' => ['How many people came from ChatGPT this month?', 'Which listings do AI assistants look at most?', 'AI views per day for the last 2 weeks'],
            ],
            [
                'title' => 'Sitemaps',
                'tools' => ['fh_sitemap_status'],
                'covers' => ['whether the sitemap index and each sitemap load, and how fast', 'URLs per group (listings, projects, news, agents, blogs, locations...) and the change since the last check', 'malformed URLs and URLs listed twice', 'news articles left out because they have no slug', 'a sample of listed pages: noindex, redirects, not found, another canonical', 'the trend over earlier checks'],
                'examples' => ['Are our sitemaps OK?', 'How many listing URLs are in the sitemaps, and did that change?', 'Any listed pages that Google would not index?'],
            ],
            [
                'title' => 'Client journey',
                'tools' => ['fh_clients'],
                'covers' => ['the journey: anonymous visitors, signed up, saved a listing, inquired, inquired again (30 days, 90 days, 12 months, all time)', 'how many clients inquired and how many never did', 'clients who inquired more than once, and inquiries per client', 'what a missed reply costs: whether clients whose first inquiry went unanswered inquired again or came back'],
                'examples' => ['What does a missed reply cost us?', 'Show the client journey for the last 90 days', 'How many clients inquired more than once?'],
            ],
        ];
    }

    /** @param  list<string>  $prefixes */
    private function startsWithAny(string $key, array $prefixes): bool
    {
        foreach ($prefixes as $p) {
            if (str_starts_with($key, $p)) {
                return true;
            }
        }

        return false;
    }
}
