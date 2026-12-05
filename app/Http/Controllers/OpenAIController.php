<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Services\OpenAI\CommandService;
use App\Services\OpenAI\CacheService;
use App\Services\OpenAI\DataLayerService;
use App\Services\OpenAI\ListingCommandService;
use App\Services\OpenAI\PriceCommandService;
use App\Services\OpenAI\DealCommandService;
use App\Services\OpenAI\AreaCommandService;
use App\Services\OpenAI\CountCommandService;
use App\Services\OpenAI\CompareCommandService;
use App\Services\OpenAI\ProjectCommandService;
use App\Services\OpenAI\LeadService;
use App\Services\OpenAI\AffordCommandService;
use App\Services\OpenAI\WorthCommandService;
use App\Services\OpenAI\CostCommandService;
use App\Services\OpenAI\RentBuyCommandService;
use App\Services\OpenAI\InvestCommandService;
use App\Services\OpenAI\MapCommandService;
use App\Services\OpenAI\MoreListingsCommandService;
use App\Services\OpenAI\NearbyCommandService;
use App\Services\OpenAI\ZonalCommandService;
use App\Services\OpenAI\AsaQuestionLog;
use App\Models\Barangay;
use Illuminate\Support\Facades\Http;
use App\Models\AiSearchLog;
use Illuminate\Support\Facades\Auth;

class OpenAIController extends Controller
{
    private $sqService;
    private $cacheService;
    private $dataService;
    private $listingService;
    private $priceService;
    private $dealService;
    private $areaService;
    private $countService;
    private $compareService;
    private $projectService;
    private $leadService;
    private $affordService;
    private $worthService;
    private $costService;
    private $rentBuyService;
    private $investService;
    private $mapService;
    private $moreService;
    private $nearbyService;
    private $zonalService;

    public function __construct(CommandService $s, CacheService $c, DataLayerService $d, ListingCommandService $l, PriceCommandService $p, DealCommandService $deal, AreaCommandService $area, CountCommandService $count, CompareCommandService $compare, ProjectCommandService $project, LeadService $lead, AffordCommandService $afford, WorthCommandService $worth, CostCommandService $cost, RentBuyCommandService $rentBuy, InvestCommandService $invest, MapCommandService $map, MoreListingsCommandService $more, NearbyCommandService $nearby, ZonalCommandService $zonal)
    {
        $this->zonalService = $zonal;
        $this->moreService = $more;
        $this->nearbyService = $nearby;
        $this->affordService = $afford;
        $this->worthService = $worth;
        $this->costService = $cost;
        $this->rentBuyService = $rentBuy;
        $this->investService = $invest;
        $this->mapService = $map;
        $this->sqService = $s;
        $this->cacheService = $c;
        $this->dataService = $d;
        $this->listingService = $l;
        $this->priceService = $p;
        $this->dealService = $deal;
        $this->areaService = $area;
        $this->countService = $count;
        $this->compareService = $compare;
        $this->projectService = $project;
        $this->leadService = $lead;
    }

    /**
     * "Ask the agent" / "Book a viewing" from a card: a lead for the listing's agent with the
     * conversation attached. Guest-token route; the device id scopes the thread like the chat.
     */
    public function lead(Request $request)
    {
        $data = $request->validate([
            'listing_id' => 'nullable|integer|required_unless:kind,sell',
            'agent_id' => 'nullable|integer|required_if:kind,sell',
            'name' => 'required|string|max:120',
            'email' => 'nullable|email|max:255',
            'mobile' => 'nullable|string|max:40',
            'kind' => 'required|string|in:viewing,question,sell',
            'preferred_at' => 'nullable|string|max:120',
            'note' => 'nullable|string|max:1000',
            'device_id' => 'nullable|string|max:120',
        ]);
        if (empty($data['email']) && empty($data['mobile'])) {
            return response()->json(['message' => 'Leave a mobile number or an email so the agent can reach you.'], 422);
        }
        $data += ['listing_id' => null, 'agent_id' => null, 'email' => null, 'mobile' => null, 'preferred_at' => null, 'note' => null];
        if ($data['kind'] === 'sell') {
            return response()->json($this->leadService->createSellerLead($request, $data), 201);
        }

        return response()->json($this->leadService->create($request, $data), 201);
    }

    public function getDailyLimit(Request $request)
    {
        $data = $this->cacheService->dailyLimit($request);

        return response()->json($data);
    }

    public function getDailyLimitCreate(Request $request)
    {
        $data = $this->cacheService->dailyLimit($request, 'create');

        return response()->json($data);
    }

    public function getDailyLimitCreateText(Request $request)
    {
        $data = $this->cacheService->dailyLimit($request, 'create_text');

        return response()->json($data);
    }

    public function getCachedMessages(Request $request)
    {
        $cachedMessages = $this->cacheService->getDailyMessages($request);

        return response()->json($cachedMessages);
    }

    /** "Forget my preferences" — the remembered buyer profile only; the chat stays. */
    public function clearProfile(Request $request)
    {
        $this->cacheService->clearProfile($request);

        return response()->json(['message' => 'Preferences forgotten.']);
    }

    public function clearCachedMessages(Request $request)
    {
        $this->cacheService->clearProfile($request);
        $this->cacheService->clearMessages($request);

        return response()->json(['message' => 'Messaged cleared!']);
    }

    public function streamChat(Request $request)
    {
        $thread = $request->messages;
        $newMessages = $request->input('messages', []);
        $limitResponse = $this->cacheService->updateDailyLimit($request);

        if ($limitResponse->getStatusCode() !== 200) {
            return $limitResponse;
        }

        $this->cacheService->appendMessages($request, $newMessages);

        // Card buttons speak in listing ids and are routed on them — no classifier, no model:
        // "Compare listing #12 and listing #34" (two or more ids) or "Is this a good deal? listing #123".
        $last = collect($thread)->where('role', 'user')->last();
        $question = is_array($last) ? (string) ($last['content'] ?? '') : '';
        if (is_array($last) && preg_match_all('/\blisting\s*#\s*(\d+)/i', $question, $mm) && $mm[1] !== []) {
            $ids = array_values(array_unique(array_map('intval', $mm[1])));
            if (count($ids) >= 2) {
                AsaQuestionLog::start($request, $question, 'compare');

                return $this->compareService->replyStream($ids, $thread, $request);
            }
            // "What is the BIR zonal value of listing #123?" — its own street, class, size and price.
            if (preg_match(ZonalCommandService::PATTERN, $question)) {
                AsaQuestionLog::start($request, $question, 'zonal');

                return $this->zonalService->replyStreamForListing($ids[0], $request);
            }
            // "What's nearby? listing #123" / "Any schools near listing #123?" — the places around it, no model.
            if (preg_match('/\b(near ?by|nearby|around (?:it|this|that|there|here)|what(?:\'| i)?s around|close ?by|malapit|schools?|hospitals?|clinics?|pharmac|malls?|parks?|church|transport|terminal|station|police|fire station|supermarket|grocer)/iu', $question)) {
                AsaQuestionLog::start($request, $question, 'nearby');

                return $this->nearbyService->replyStream($thread, $request, $ids);
            }
            // "Where is this? listing #123" / "How far is listing #123 from Ayala?" — the map, no model.
            if (preg_match('/\b(where|map|direction|how far|get there|located|location|route)/i', $question)) {
                AsaQuestionLog::start($request, $question, 'locate');

                return $this->mapService->replyStream($thread, $request);
            }
            // "Is this a good investment? listing #123" — yield and cash flow, not the price verdict.
            if (preg_match('/\b(invest|investment|yield|cash ?flow|rental income|roi|return on)/i', $question)) {
                AsaQuestionLog::start($request, $question, 'invest');

                return $this->investService->replyStreamForListing($ids[0], $thread, $request);
            }
            // "What will it really cost to buy listing #123?" — the cost breakdown, not the verdict.
            if (preg_match('/\b(cost|fees?|taxes?|closing|up ?front|upfront|all[- ]in|amortiz|monthly|installment)/i', $question)) {
                AsaQuestionLog::start($request, $question, 'cost');

                return $this->costService->replyStreamForListing($ids[0], $thread, $request);
            }
            AsaQuestionLog::start($request, $question, 'deal');

            return $this->dealService->replyStream($ids[0], $thread, $request);
        }

        // "Show more" after a search: the next page of the same ranked matches — no model, no new search.
        if ($question !== '' && preg_match(MoreListingsCommandService::PATTERN, $question)) {
            $page = $this->moreService->nextPage($request);
            if ($page !== null) {
                AsaQuestionLog::start($request, $question, 'listing');

                return $this->moreService->replyStream($page, $request);
            }
        }

        // "Any schools near it?" / "what's nearby" about a listing already on screen — no model, no search.
        if ($question !== '' && preg_match(NearbyCommandService::PATTERN, $question) && NearbyCommandService::aboutShownListing($question)) {
            $recent = $this->nearbyService->recentIds($request);
            if ($recent !== []) {
                AsaQuestionLog::start($request, $question, 'nearby');

                return $this->nearbyService->replyStream($thread, $request, $recent);
            }
        }

        // "What is the zonal value in Cebu City?" — BIR zonal values from zonalvalue.ph; the word is
        // unambiguous, so no classifier (which would file it under price or small talk). So are the
        // taxes on land passing on: estate and donor's tax, who pays in a sale, a title transfer.
        if ($question !== '' && (preg_match(ZonalCommandService::PATTERN, $question) || preg_match(ZonalCommandService::TAX_PATTERN, $question))) {
            AsaQuestionLog::start($request, $question, 'zonal');

            return $this->zonalService->replyStream($thread, $request);
        }

        $classification = $this->sqService->classifyMessage($thread);

        // "What house can I afford with a 5M budget in Lahug" is a listing search under ₱5M, not the
        // monthly-payment calculator: the calculator needs a monthly amount or a salary, and a rent
        // question with a monthly figure is a listing search too.
        if ($classification === 'afford') {
            $monthlyCue = preg_match('/\b(a month|per month|monthly|\/mo\b|salary|income|sahod|kita|amortiz)/iu', $question);
            $rentCue = preg_match('/\b(rent|rental|renting|upa)\b/iu', $question);
            if (! $monthlyCue || $rentCue) {
                $classification = 'listing';
            }
        }
        AsaQuestionLog::start($request, $question, $classification);
        $isNormal = $classification === "normal";
    
        if (!$isNormal) {
            if ($classification === 'listing') {
                return $this->sqService->replySearchingStream($thread, $request);
            }
    
            if ($classification === 'agent') {
                return $this->sqService->replySearchingAgentStream($thread, $request);
            }

            // "How much is a studio in Lahug?" — the Price Guide, in chat (numbers from our listings, never the model).
            if ($classification === 'price') {
                return $this->priceService->replyStream($thread, $request);
            }

            // "How many condos are for sale in Lahug?" — the numbers first, counted from our listings.
            if ($classification === 'count') {
                return $this->countService->replyStream($thread, $request);
            }

            // "Tell me about Lahug" — the area at a glance, from our listings.
            if ($classification === 'area') {
                return $this->areaService->replyStream($thread, $request);
            }

            // "Tell me about Avida Towers Riala" / "Riala vs 38 Park Avenue" — a development, from its listings.
            if ($classification === 'project') {
                return $this->projectService->replyStream($thread, $request);
            }

            // "What can I afford at 25k a month?" — a budget turned into a price ceiling, by arithmetic.
            if ($classification === 'afford') {
                return $this->affordService->replyStream($thread, $request);
            }

            // "What is my condo in Lahug worth?" — a seller's estimate from comparable live listings.
            if ($classification === 'worth') {
                return $this->worthService->replyStream($thread, $request);
            }

            // "What are the fees when buying a 5M condo?" — cash up front, fees, taxes, monthly.
            if ($classification === 'cost') {
                return $this->costService->replyStream($thread, $request);
            }

            // "Should I rent or buy in Lahug?" — the area's rent and sale prices through a break-even model.
            if ($classification === 'rentbuy') {
                return $this->rentBuyService->replyStream($thread, $request);
            }

            // "Is a 1BR in Lahug a good investment?" — yield, cash flow and break-even, from the area's rents.
            if ($classification === 'invest') {
                return $this->investService->replyStream($thread, $request);
            }

            // "How much does the BIR value land in Lahug?" — zonal values, from zonalvalue.ph.
            if ($classification === 'zonal') {
                return $this->zonalService->replyStream($thread, $request);
            }

            // "Where is that?" — the listings just shown, on a map, with the way there.
            if ($classification === 'locate') {
                return $this->mapService->replyStream($thread, $request);
            }
        }
    
        return $this->sqService->replyNormal($thread, $request);
    }

    public function streamMessageRequest(Request $request)
    {
        $message = $request->message;

        return $this->sqService->streamMessage($message);
    }

    public function searchAgents(Request $request)
    {
        $thread = $request->messages;
        $params = $this->sqService->parseAgentQuery($thread);
        $args = $params['arguments'];
        $inquiredAgents = $this->dataService->getAgentsByArguments($args);
        $place = trim((string) ($args['listing_address'] ?? '')) ?: trim((string) ($args['agent_address'] ?? ''));

        if ($inquiredAgents === []) {
            AsaQuestionLog::outcomeLatest($request, 'agent', 'no_results', $place);
            $where = $place !== '' ? " in **{$place}**" : '';

            return response()->json([
                'message' => "I couldn't find an agent{$where} with live listings yet. Try the nearest city, or tell me the kind of property and I'll look wider.",
                'suggested' => null,
                'others' => [],
                'follow_up' => null,
            ]);
        }

        // The cards and the write-up come straight from the ranked facts — no second model call, so
        // the answer lands in a second or two instead of ten. The ranking already decided the order.
        $suggested = $inquiredAgents[0];
        $others = array_slice($inquiredAgents, 1, 4);
        $areaLabel = $suggested['area_label'] ?? $place;
        $facts = array_filter([
            ($suggested['area_listings'] ?? 0) > 0 ? sprintf('**%d live %s in %s**', $suggested['area_listings'], $suggested['area_listings'] === 1 ? 'listing' : 'listings', $areaLabel) : sprintf('**%d live listings**', $suggested['listings_count']),
            isset($suggested['response']['median_minutes']) && $suggested['response']['median_minutes'] !== null ? ($suggested['response']['median_minutes'] < 60 ? sprintf('replies in about %d minutes', $suggested['response']['median_minutes']) : sprintf('replies in about %d hours', (int) round($suggested['response']['median_minutes'] / 60))) : null,
            ! empty($suggested['rating']) ? sprintf('%s★ from %d %s', number_format($suggested['rating']['avg'], 1), $suggested['rating']['count'], $suggested['rating']['count'] === 1 ? 'review' : 'reviews') : null,
            ! empty($suggested['natcon']) ? sprintf('NATCON %s awardee', implode(' · ', array_unique(array_map(fn ($n) => (string) $n['year'], $suggested['natcon'])))) : null,
            ! empty($suggested['years_active']) ? sprintf('%d years with Filipino Homes', $suggested['years_active']) : null,
        ]);
        $message = sprintf('**%s** is the strongest match%s: %s.', $suggested['name'], $areaLabel ? " for {$areaLabel}" : '', implode(', ', $facts));
        if ($others !== []) {
            $message .= ' Also worth a look: '.implode(', ', array_map(fn ($a) => sprintf('**%s** (%d%s)', $a['name'], ($a['area_listings'] ?? 0) > 0 ? $a['area_listings'] : $a['listings_count'], ($a['area_listings'] ?? 0) > 0 ? ' there' : ' listings'), $others)).'.';
        }
        $followUp = sprintf('Tap **Ask the agent** on a card, or say "show me %s listings" to see what they have.', $suggested['name']);

        $this->cacheService->appendMessages($request, [
            ['id' => (string) \Illuminate\Support\Str::uuid(), 'role' => 'assistant', 'content' => $message],
            ['id' => (string) \Illuminate\Support\Str::uuid(), 'role' => 'assistant', 'content' => null, 'metaData' => ['agent' => ['suggested' => $suggested, 'others' => $others]]],
            ['id' => (string) \Illuminate\Support\Str::uuid(), 'role' => 'assistant', 'content' => $followUp],
        ]);
        AsaQuestionLog::outcomeLatest($request, 'agent', 'answered', $place);

        return response()->json([
            'message' => $message,
            'suggested' => $suggested,
            'others' => $others,
            'follow_up' => $followUp,
        ]);
    }

    public function searchListings(Request $request)
    {
        $thread = $request->messages;
        $params = $this->sqService->parsePropertyQuery($thread);
        // What this search left unsaid comes from the buyer's remembered preferences; what it said
        // is remembered for next time. The reply carries the profile so the page can show it.
        $applied = $this->cacheService->applyProfile($request, $params['arguments']);
        $args = $applied['args'];
        $profile = $applied['profile'];
        $inquiredListings = $this->dataService->getListingsByArguments($args);
        $total = $this->dataService->matchTotal;
        $moreRows = $this->dataService->moreRows;
        $rankedBy = $this->dataService->rankedBy;

        // Results from the wider city: the reply opens with that fact, and the picker is told so it
        // describes them as such instead of repeating or contradicting it.
        $searchNote = $this->dataService->searchNote;
        $scope = $this->dataService->scopeLabel;
        if ($searchNote !== null) {
            $thread[] = ['role' => 'system', 'content' => "The reply already opens with this sentence, so do not repeat it: \"{$searchNote}\" ".($scope !== null
                ? "Every listing provided is a unit in {$scope} itself: describe them by unit size, floor area and price, not by their address."
                : 'Describe the listings by their own location.')];
        }
        // "Near a mall", "a school for the kids": the pool was ordered by closeness to those kinds of
        // place and each card names the nearest one; the picker is told so it speaks to that.
        $wanted = $this->dataService->wantedFacilities;
        if ($wanted !== [] && $inquiredListings !== []) {
            $kinds = implode(' and ', array_map(fn ($k) => 'a '.\App\Services\Listing\FacilityIndex::SINGULAR[$k], $wanted));
            $thread[] = ['role' => 'system', 'content' => "The buyer wants to be close to {$kinds}. The listings are ordered by that: each one's `nearby` field names the nearest such place and its distance in metres (a listing without it has none within 3 km). Say which place the suggested listing is near and how far, in plain words."];
        }
        $situation = trim((string) ($args['situation'] ?? ''));
        if ($situation !== '') {
            $thread[] = ['role' => 'system', 'content' => "The buyer's situation, in their words: {$situation}. Open with one short, warm, professional sentence that acknowledges it, then the facts."];
        }
        $unverifiable = array_values(array_filter(array_map('strval', (array) ($args['unverifiable'] ?? []))));
        if ($unverifiable !== []) {
            $thread[] = ['role' => 'system', 'content' => 'The buyer also wants: '.implode(', ', $unverifiable).'. None of these can be checked from the listing data; say so in one clause, without apologising, and that the agent can confirm them. Do not reject listings over them.'];
        }
        // More matched than fit on one page: the picker says so, and the page offers the rest.
        if ($total > count($inquiredListings)) {
            $thread[] = ['role' => 'system', 'content' => sprintf('%d listings matched in all; the %d provided are the best fit (complete details, priced well for their area, newest). Say in one short clause that %d matched and these are the top picks. The page offers the rest with a "Show more" button, so do not list more and do not say there are no more.', $total, count($inquiredListings), $total)];
        }

        $suggestedListings = $this->sqService->suggestedListings($thread, $inquiredListings, $request, ['total' => $total, 'more' => $moreRows, 'ranked' => $rankedBy]);
        if ($searchNote !== null && isset($suggestedListings['message'])) {
            $suggestedListings['message'] = "**{$searchNote}**\n\n".$suggestedListings['message'];
        }

        if(isset($suggestedListings['suggested']) && !empty($suggestedListings['suggested']))
        {
            $suggested = null;
            $others = [];

            foreach($inquiredListings as $l)
            {
                if((string) $l['id'] === (string) $suggestedListings['suggested'])
                {
                    $suggested = $l;
                }
            }

            if(isset($suggestedListings['others']))
            {
                foreach($suggestedListings['others'] as $key)
                {
                    foreach($inquiredListings as $l)
                    {
                        if((string) $l['id'] === (string) $key)
                        {
                            $others[] = $l;
                        }
                    }
                }
            }
    
            AsaQuestionLog::outcomeLatest($request, 'listing', 'answered', $scope ?? (string) ($args['address'] ?? ''));

            return response()->json([
                'profile' => $profile,
                'message' => $suggestedListings['message'],
                'suggested' => $suggested,
                'others' => $others,
                'total' => $total,
                'shown' => $suggestedListings['shown'] ?? (count($others) + ($suggested !== null ? 1 : 0)),
                'more' => $suggestedListings['more'] ?? $moreRows,
                'ranked' => $rankedBy,
                'follow_up' => $suggestedListings['follow_up'],
            ]);
        }

        AsaQuestionLog::outcomeLatest($request, 'listing', 'no_results', $scope ?? (string) ($args['address'] ?? ''));

        return response()->json(['profile' => $profile] + $suggestedListings);
    }

    public function parseListingQuery(Request $request)
    {
        $limitResponse = $this->cacheService->updateDailyLimit($request);

        if ($limitResponse->getStatusCode() !== 200) {
            return $limitResponse;
        }

        $userId = Auth::user()->id;
        $userLog = AiSearchLog::where('user_id', $userId)->first();
        $mon = date('Y-m');

        if($userLog)
        {
            if($mon === $userLog->month)
            {
                $searches = $userLog->searches;
                $searches[] = $request->q;
                $userLog->searches = $searches;
                $userLog->save();
            }
        }else{
            $log = [
                'user_id' => Auth::user()->id,
                'searches' => [$request->q],
                'month' => $mon,
            ];
            AiSearchLog::create($log);
        }

        $data = $this->listingService->parseListingQuery($request->q ?? "");

        return response()->json($data);
    }

    /**
     * Unified "Improve Title" endpoint. Replaces the separate analyze-title
     * and suggest-titles endpoints — the frontend calls this with an optional
     * `title` and the service picks the right mode based on word count.
     *
     * Response shape (always):
     *   { suggestions: string[], mode: 'analyze'|'generate', score?: number, feedback?: string }
     */
    public function improveListingTitle(Request $request)
    {
        $limitResponse = $this->cacheService->updateDailyLimit($request, 'create_text');
        if ($limitResponse->getStatusCode() !== 200) {
            return $limitResponse;
        }

        try {
            $title = $request->input('title', '');
            $context = $request->only([
                'category', 'property_type', 'property_subtype',
                'project_name', 'project_location',
                'bedrooms', 'bathrooms', 'parking',
                'floor_area', 'lot_area',
                'price', 'furnishing',
                'amenities',
                'address', 'address_id', 'barangay', 'city', 'province',
                'nearby_facilities',
                'photo_keywords',
                'description',
                'preferred_intent',
                'preferred_keywords',
            ]);

            // Resolve structured location from address_id (the barangay FK)
            // when the frontend can't supply names directly. The wizard's
            // formData stores only the barangay ID, so without this fallback
            // the title scorer would only get the raw address string and the
            // location_strength axis would underscore by ~22 points.
            $addressId = $request->input('address_id');
            if ($addressId && (empty($context['barangay']) || empty($context['city']) || empty($context['province']))) {
                $barangay = Barangay::with('city.province')->find($addressId);
                if ($barangay) {
                    if (empty($context['barangay']) && $barangay->name) $context['barangay'] = $barangay->name;
                    if (empty($context['city']) && $barangay->city?->name) $context['city'] = $barangay->city->name;
                    if (empty($context['province']) && $barangay->city?->province?->name) $context['province'] = $barangay->city->province->name;
                }
            }

            $result = $this->listingService->improveTitle($title, $context);

            if (!$result || empty($result['suggestions'])) {
                return response()->json(['message' => 'Failed to generate title suggestions.'], 502);
            }

            return response()->json($result);
        } catch (\Anthropic\Core\Exceptions\RateLimitException|\Anthropic\Core\Exceptions\OverloadedException $e) {
            return response()->json([
                'message' => 'AI service is temporarily busy. Please try again in a moment.',
            ], 429);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to improve title. Please try again.',
            ], 500);
        }
    }

    public function classifyListingPhotos(Request $request)
    {
        $photos = $request->input('photos', []);

        $limitResponse = $this->cacheService->updateDailyLimit($request, 'create');
        if ($limitResponse->getStatusCode() !== 200) {
            return $limitResponse;
        }

        try {
            $classifications = $this->listingService->classifyImages($photos);
            return response()->json($classifications);
        } catch (\Anthropic\Core\Exceptions\RateLimitException|\Anthropic\Core\Exceptions\OverloadedException $e) {
            return response()->json([
                'message' => 'AI service is temporarily busy. Please try again in a moment.',
            ], 429);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Failed to classify photos. Please try again.',
            ], 500);
        }
    }
}
