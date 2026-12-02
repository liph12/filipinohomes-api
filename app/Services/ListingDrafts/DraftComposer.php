<?php

namespace App\Services\ListingDrafts;

use App\Mcp\Support\Refusal;
use App\Models\McpConnection;
use App\Models\McpKey;
use App\Models\User;
use App\Services\DraftLeads\LeadAccess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * What a "save a prepared listing" asks for, turned into a prepared listing: names into FH's ids, the new
 * values laid over what was saved before, what is still missing worked out, and the whole of it handed to
 * DraftWriter, which is the only thing that writes.
 *
 * Lenient about what is left out (a prepared listing starts as little as a title) and strict about what is
 * sent: a value that is not one FH has is refused, every such mistake told at once, and nothing is saved. What
 * cannot be turned into an FH row (an amenity FH does not list, a place it does not have) is not refused: it
 * is told as ignored, or offered as choices, and everything else is kept.
 *
 * With lead_id it starts from one of the person's seller leads: BriefDraftBuilder makes the start from the lead's
 * answers, photos and pin on the server, the rest of what was sent in the same call is laid over it, and what is told
 * back names what was copied and never what it was.
 */
final class DraftComposer
{
    /** Each thing that can be cleared, and the stored values that go with it. */
    public const CLEARABLE = [
        'category' => ['category_id'],
        'property_type' => ['property_type_id', 'property_subtype_id'],
        'property_subtype' => ['property_subtype_id'],
        'furnishing' => ['furnishing_id'],
        'project' => ['project_id', 'project_name'],
        'title' => ['name'],
        'description' => ['description'],
        'price' => ['price'],
        'bedroom_count' => ['bedroom_count'],
        'bathroom_count' => ['bathroom_count'],
        'garage_count' => ['garage_count'],
        'lot_area' => ['lot_area'],
        'floor_area' => ['floor_area'],
        'turnover_status' => ['turnover_status'],
        'amenities' => ['amenities'],
        'barangay' => ['barangay_id'],
        'city' => ['city_id', 'barangay_id'],
        'province' => ['province_id', 'city_id', 'barangay_id'],
        'street' => ['street'],
        'ats_expiration_date' => ['ats_expiration_date'],
        'assume' => ['assume'],
        'notes' => [],
    ];

    /** The numbers that are stored as they are given. */
    private const NUMBERS = ['price', 'bedroom_count', 'bathroom_count', 'garage_count', 'lot_area', 'floor_area'];

    /**
     * @param  array<string, mixed>  $input  validated by the tool's rules
     * @return array<string, mixed> what Claude is told
     *
     * @throws InvalidArgumentException when the caller cannot keep one, or what was asked is not allowed
     * @throws ValidationException when what was sent is not usable (all of it, told at once)
     */
    public static function save(User $user, array $input, ?McpKey $key, ?McpConnection $connection): array
    {
        $agent = DraftOwner::agent($user);

        if ($agent === null) {
            throw new Refusal('Prepared listings are kept under an agent profile, and this account has no active one.');
        }

        $existing = null;
        $given = (string) ($input['draft_id'] ?? '');

        if ($given !== '' && isset($input['lead_id'])) {
            throw new Refusal('lead_id starts a new prepared listing, so it cannot be sent with draft_id. To change one that exists, send its draft_id alone.');
        }

        if ($given !== '') {
            $existing = DraftReader::open($user, $given);

            if ($existing === null) {
                throw new Refusal('That prepared listing is not open any more: it was finished, dropped or has expired. Save again without draft_id to start a new one.');
            }
        }

        $payload = $existing === null ? [] : (array) $existing->payload;
        $notes = $existing?->notes;
        $problems = [];
        $ignored = [];
        $check = [];
        $choices = [];

        // From a seller lead: the start is made from it on the server, and what else was sent goes over it.
        $leadId = isset($input['lead_id']) ? (int) $input['lead_id'] : null;
        $fromLead = null;

        if ($leadId !== null) {
            if (! LeadAccess::available()) {
                throw new Refusal('Starting a prepared listing from a lead is not available yet.');
            }

            $lead = LeadAccess::find($user, $leadId, $agent->id);
            $fromLead = BriefDraftBuilder::build($lead['profile'], $lead['photos']);
            $payload = $fromLead['payload'];
            $check = $fromLead['check'];
        }

        foreach ((array) ($input['clear'] ?? []) as $field) {
            foreach (self::CLEARABLE[$field] ?? [] as $stored) {
                unset($payload[$stored]);
            }

            if ($field === 'notes') {
                $notes = null;
            }
        }

        // Words that need no lookup: text, numbers, dates.
        foreach (['title' => 'name', 'street' => 'street'] as $field => $stored) {
            if (isset($input[$field])) {
                self::text($payload, $problems, $field, $stored, (string) $input[$field], false, $field === 'title' ? 10 : 1);
            }
        }

        if (isset($input['description'])) {
            self::text($payload, $problems, 'description', 'description', (string) $input['description'], true, 1);
        }

        if (isset($input['notes'])) {
            try {
                $text = DraftSanitizer::text('notes', (string) $input['notes'], true);
                $notes = $text === '' ? null : $text;
            } catch (InvalidArgumentException $e) {
                $problems[] = $e->getMessage();
            }
        }

        foreach (self::NUMBERS as $field) {
            if (isset($input[$field])) {
                $payload[$field] = $field === 'price' || str_ends_with($field, '_area') ? round((float) $input[$field], 2) : (int) $input[$field];
            }
        }

        if (isset($input['turnover_status'])) {
            $payload['turnover_status'] = (string) $input['turnover_status'];
        }

        if (isset($input['ats_expiration_date'])) {
            $date = Carbon::createFromFormat('!Y-m-d', (string) $input['ats_expiration_date']);

            if ($date === false || $date->format('Y-m-d') !== $input['ats_expiration_date']) {
                $problems[] = 'ats_expiration_date is not a date (write it as YYYY-MM-DD).';
            } elseif ($date->lt(today())) {
                $problems[] = 'ats_expiration_date '.$input['ats_expiration_date'].' is in the past. Ask the agent for the date the ATS expires now, or leave it out.';
            } else {
                $payload['ats_expiration_date'] = $input['ats_expiration_date'];
            }
        }

        // Words that FH has its own names for.
        if (isset($input['category'])) {
            $id = DraftCatalog::categoryId((string) $input['category']);

            if ($id === null) {
                $problems[] = 'category "'.$input['category'].'" is not one of: '.implode(', ', DraftCatalog::categoryNames()).'.';
            } else {
                $payload['category_id'] = $id;
            }
        }

        $typeId = null;

        if (isset($input['property_type'])) {
            $typeId = DraftCatalog::typeId((string) $input['property_type']);

            if ($typeId === null) {
                $problems[] = 'property_type "'.$input['property_type'].'" is not one of: '.implode(', ', DraftCatalog::typeNames()).'.';
            } else {
                $payload['property_type_id'] = $typeId;
            }
        }

        if (isset($input['furnishing'])) {
            $id = DraftCatalog::furnishingId((string) $input['furnishing']);

            if ($id === null) {
                $problems[] = 'furnishing "'.$input['furnishing'].'" is not one of: '.implode(', ', DraftCatalog::furnishingNames()).'.';
            } else {
                $payload['furnishing_id'] = $id;
            }
        }

        if ($problems !== []) {
            throw self::refusal($problems);
        }

        if (isset($input['property_subtype'])) {
            $found = DraftCatalog::subtype($typeId ?? self::int($payload['property_type_id'] ?? null), (string) $input['property_subtype']);

            if ($found['id'] !== null) {
                $payload['property_subtype_id'] = $found['id'];
                $payload['property_type_id'] = $found['type_id'];
            } else {
                $ignored[] = 'property_subtype "'.$input['property_subtype'].'" was not saved: '.($found['choices'] === [] ? 'FH has no subtype like it.' : 'it could be more than one of FH\'s subtypes.');

                if ($found['choices'] !== []) {
                    $choices['property_subtype'] = $found['choices'];
                }
            }
        }

        // A subtype belongs to one type: changing the type leaves the old subtype behind.
        $subtypeId = self::int($payload['property_subtype_id'] ?? null);

        if ($subtypeId !== null && DraftCatalog::subtypeTypeId($subtypeId) !== self::int($payload['property_type_id'] ?? null)) {
            if (isset($payload['property_type_id'])) {
                $check[] = 'The subtype "'.DraftCatalog::subtypeName($subtypeId).'" was dropped: it is not a '.DraftCatalog::typeName(self::int($payload['property_type_id'])).' subtype.';
                unset($payload['property_subtype_id']);
            } else {
                $payload['property_type_id'] = DraftCatalog::subtypeTypeId($subtypeId);
            }
        }

        if (isset($input['amenities'])) {
            $amenities = DraftCatalog::amenities(array_map('strval', (array) $input['amenities']));
            $payload['amenities'] = $amenities['matched'];

            foreach ($amenities['unknown'] as $name) {
                $ignored[] = 'amenities: "'.$name.'" is not one FH lists.';
            }
        }

        // Where it is, then the development, which may say where it is when nothing else does.
        $places = array_filter(['province' => $input['province'] ?? null, 'city' => $input['city'] ?? null, 'barangay' => $input['barangay'] ?? null, 'barangay_id' => $input['barangay_id'] ?? null], fn (mixed $v): bool => $v !== null && $v !== '');

        if ($places !== []) {
            $found = PlaceFinder::place($places);
            $payload = self::locate($payload, $found);
            array_push($ignored, ...$found['notes']);
            $choices += $found['choices'];
        }

        if (isset($input['project_id']) || isset($input['project'])) {
            $project = PlaceFinder::project(isset($input['project']) ? (string) $input['project'] : null, isset($input['project_id']) ? (int) $input['project_id'] : null, self::int($payload['city_id'] ?? null));

            if ($project['id'] !== null) {
                $payload['project_id'] = $project['id'];
                unset($payload['project_name']);

                if (! isset($payload['barangay_id'])) {
                    $place = $project['location'] ?? ['province_id' => null, 'city_id' => null, 'barangay_id' => null];

                    if ($place['province_id'] !== null || $place['city_id'] !== null || $place['barangay_id'] !== null) {
                        $payload = self::locate($payload, $place);
                        $check[] = 'The place was taken from the project "'.$project['name'].'": confirm it.';
                    } elseif ($project['address'] !== null) {
                        // Many projects have an address and no place ids: it is offered to ask about, never saved as the place.
                        $check[] = 'FH lists the project "'.$project['name'].'" at: '.$project['address'].'. Confirm the place with the agent.';
                    }
                }
            } else {
                unset($payload['project_id']);
                $payload['project_name'] = isset($input['project']) ? DraftSanitizer::text('project', (string) $input['project']) : ($payload['project_name'] ?? null);

                if ($project['choices'] !== []) {
                    $choices['project'] = $project['choices'];
                    $ignored[] = 'project "'.$input['project'].'" could be more than one of FH\'s projects: send project_id from the choices.';
                } elseif (isset($input['project'])) {
                    $ignored[] = 'project "'.$input['project'].'" is not a project FH has. It was kept as written; the agent picks the right one, or adds it, on the website.';
                }
            }
        }

        // The pasalo terms: only on an Assume Balance listing, and never a block half-understood.
        if (isset($input['assume'])) {
            $categoryId = self::int($payload['category_id'] ?? null);

            if ($categoryId !== null && ! DraftCatalog::isAssume($categoryId)) {
                $ignored[] = 'assume was not saved: this is a '.DraftCatalog::categoryName($categoryId).' listing, not an Assume Balance one.';
            } else {
                $terms = array_filter((array) $input['assume'], fn (mixed $v): bool => $v !== null && $v !== '');

                foreach ($terms as $name => $value) {
                    if (is_string($value)) {
                        try {
                            $terms[$name] = DraftSanitizer::text('assume.'.$name, $value);
                        } catch (InvalidArgumentException $e) {
                            $problems[] = $e->getMessage();
                        }
                    }
                }

                $payload['assume'] = [...(array) ($payload['assume'] ?? []), ...$terms];
            }
        }

        if ($problems !== []) {
            throw self::refusal($problems);
        }

        if ($existing === null && $leadId === null && $payload === [] && $notes === null) {
            throw self::refusal(['There is nothing to save yet: send at least one detail read from the photo (even just the title).']);
        }

        $categoryId = self::int($payload['category_id'] ?? null);

        if (isset($payload['assume']) && $categoryId !== null && ! DraftCatalog::isAssume($categoryId)) {
            unset($payload['assume']);
            $check[] = 'The pasalo terms were dropped: this is not an Assume Balance listing.';
        }

        $payload = self::tidy($payload);
        $missing = DraftRequirements::missing($payload);
        $missing['check'] = $check;

        $saved = $existing === null
            ? DraftWriter::create($user, $agent, $payload, $notes, $missing, $key, $connection, $leadId)
            : DraftWriter::revise($existing, $existing->revisions, $payload, $notes, $missing);

        $draft = $saved['draft'];

        return array_filter([
            'draft_id' => $draft->public_id,
            'saved' => $saved['outcome'],
            'link' => DraftPresenter::link($draft),
            'expires_on' => $draft->expires_at->toDateString(),
            'summary' => DraftPresenter::summary($draft),
            'from_lead' => $fromLead === null ? [] : self::fromLead($fromLead, $input),
            'choices' => $choices,
            'ignored' => $ignored,
            'missing' => $missing,
        ], fn (mixed $value): bool => $value !== []);
    }

    /**
     * What the answer says of a start made from a lead: which fields were copied, by name, and how many photos, and that
     * their values are not shown. A field the same call then set (or cleared) is the AI's own and is not listed.
     *
     * @param  array{copied: list<string>, photos: int}  $lead
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function fromLead(array $lead, array $input): array
    {
        $replaced = [...array_keys($input), ...array_map('strval', (array) ($input['clear'] ?? []))];

        foreach (['barangay_id' => 'barangay', 'project_id' => 'project'] as $id => $name) {
            if (isset($input[$id])) {
                $replaced[] = $name;
            }
        }

        return [
            'copied' => array_values(array_diff($lead['copied'], $replaced)),
            'photos' => $lead['photos'],
            'note' => 'Copied on our side from the agent\'s lead. The values are not shown to you, and the client\'s contact details were not copied. The agent checks all of it on the website.',
        ];
    }

    /**
     * Where the found rows put it: every level that was found is set, and the levels below one that changed are
     * kept only if they still belong under it (a barangay stays when the city is the same one it is in).
     *
     * @param  array<string, mixed>  $payload
     * @param  array{province_id: int|null, city_id: int|null, barangay_id: int|null}  $found
     * @return array<string, mixed>
     */
    private static function locate(array $payload, array $found): array
    {
        if ($found['barangay_id'] !== null) {
            return [...$payload, 'province_id' => $found['province_id'], 'city_id' => $found['city_id'], 'barangay_id' => $found['barangay_id']];
        }

        if ($found['city_id'] !== null) {
            $payload['city_id'] = $found['city_id'];
            $payload['province_id'] = $found['province_id'];

            if (isset($payload['barangay_id']) && ! DB::table('barangays')->where('id', $payload['barangay_id'])->where('city_id', $found['city_id'])->exists()) {
                unset($payload['barangay_id']);
            }

            return $payload;
        }

        if ($found['province_id'] !== null) {
            $payload['province_id'] = $found['province_id'];

            if (isset($payload['city_id']) && ! DB::table('cities')->where('id', $payload['city_id'])->where('province_id', $found['province_id'])->exists()) {
                unset($payload['city_id'], $payload['barangay_id']);
            }
        }

        return $payload;
    }

    /**
     * A text field: cleaned, and kept when it is long enough to be anything.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $problems
     */
    private static function text(array &$payload, array &$problems, string $field, string $stored, string $value, bool $multiline, int $least): void
    {
        try {
            $clean = DraftSanitizer::text($field, $value, $multiline);
        } catch (InvalidArgumentException $e) {
            $problems[] = $e->getMessage();

            return;
        }

        if (mb_strlen($clean) < $least) {
            $problems[] = $field.' is too short'.($least > 1 ? " (at least {$least} characters)" : '').'.';

            return;
        }

        $payload[$stored] = $clean;
    }

    /**
     * Without the empty values a clear leaves behind and the assume terms of nothing, so that "unchanged" means it.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function tidy(array $payload): array
    {
        if (($payload['assume'] ?? []) === []) {
            unset($payload['assume']);
        }

        return array_filter($payload, fn (mixed $value): bool => $value !== null);
    }

    /** @param  list<string>  $problems */
    private static function refusal(array $problems): ValidationException
    {
        return ValidationException::withMessages(['draft' => $problems]);
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
