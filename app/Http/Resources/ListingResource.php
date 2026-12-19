<?php
namespace App\Http\Resources;

use App\Services\Listing\AssumeComputation;
use App\Services\Listing\ListingFeedSwitch;
use App\Services\Listing\ListingPriceRules;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use App\Http\Resources\AgentResource;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\PropertyResource;
use App\Support\VariantUrl;
class ListingResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = auth('sanctum')->user();
        $isAdmin = $user && optional($user->role)->name === 'admin';
        $isOwner = $user && $this->agent_id === optional($user->agent)->id;
        $canSeeAudit = $isAdmin || $isOwner;

        return [
            'id'             => $this->id,
            'code'           => $this->code,
            'visibility'     => $this->visibility,
            'name'           => $this->name,
            'slug'           => $this->slug,
            'price'          => $this->price,
            // The verdict on the price ("ok" | "suspect"): present only while the price guard is on and the
            // relations it reads are loaded. A suspect price is shown as "Price on request" until its agent
            // confirms or corrects it; the number itself is never changed. The reason and the suggested
            // figure are for the listing's own agent and admins only.
            ...$this->priceVerdict($canSeeAudit),
            'featured_photo' => $this->featured_photo,
            // Agent-promoted flyer capture used as the primary og:image
            // (null → the frontend's generated /og/listing card).
            'share_thumbnail_url' => $this->share_thumbnail_url,
            // Per-listing customization of the default card (photo/theme/flip/
            // hide[]/agent) — applied to live data by generateListingMetadata.
            'og_card_options' => $this->og_card_options,
            // Auto-generated YouTube slideshow (youtube:process-uploads).
            // The detail page embeds the player + emits VideoObject schema
            // (uploadDate comes from youtube_video_uploaded_at). Only once the
            // uploads are watchable (services.youtube.show_on_site): until the
            // channel passes YouTube's audit every upload is locked private, and
            // the page would show "Video unavailable".
            'youtube_video_id' => config('services.youtube.show_on_site') && $this->youtube_video_status === 'uploaded'
                ? $this->youtube_video_id
                : null,
            // The agent's own video link (null until migration 2026_12_15_000001 has run).
            'video_url' => $this->video_url ?? null,
            'youtube_video_uploaded_at' => $this->youtube_video_uploaded_at,
            // Responsive srcset per photo (index-aligned with featured_photo),
            // computed by convention — emitted ONLY when this record's variants
            // exist on S3. null → frontend falls back to the single original.
            'featured_photo_srcset' => $this->photos_variants_generated_at
                ? collect($this->featured_photo ?? [])
                    ->map(fn ($u) => is_string($u) ? VariantUrl::srcset($u) : null)
                    ->all()
                : null,
            'is_featured'    => $this->is_featured,
            'featured_until' => $this->featured_until,
            // Boosted right now: featured, its end date not come, and (where the property is loaded) still
            // available with an approved Authority to Sell — the listings that lead the result pages (ListingFeed).
            'is_boosted'     => \App\Services\Listing\ListingFeaturing::isBoostedNow($this->resource),
            // Only where the list asked for it (`promotion`): whether this listing is on its agent's Promotion Wishlist.
            'promotion_wished' => $this->whenHas('promotion_wished', fn ($wished) => (bool) $wished),
            'clicks'         => $this->clicks,
            'inquiries_count' => $this->inquiries_count ?? 0,
            'seo_tags'       => $this->seo_tags,
            'created_at'          => $this->updated_at->diffForHumans(),
            'date_added'          => $this->created_at->toDateString(),
            'is_new'              => $this->created_at?->gte(now()->subDays(14)) ?? false,
            'verification_status'  => $this->verification_status,
            'audit_notes'          => $this->when($canSeeAudit, $this->audit_notes),
            'audit_checklist'      => $this->when($canSeeAudit, $this->audit_checklist),
            'audited_at'           => $this->when($canSeeAudit, $this->audited_at?->toDateTimeString()),
            'agent_edited_fields'  => $this->when($canSeeAudit, $this->agent_edited_fields),
            'audit_edited_fields'  => $this->when($canSeeAudit, $this->audit_edited_fields),
            're_submitted_at'      => $this->when($canSeeAudit, $this->re_submitted_at?->toDateTimeString()),
            // Leuterio Realty website activity — admins only (the "Used in LR" badges).
            'lr_used_at'           => $this->when($isAdmin, $this->lr_used_at?->toDateTimeString()),
            'lr_status_changed_at' => $this->when($isAdmin, $this->lr_status_changed_at?->toDateTimeString()),
            'property'            => new PropertyResource($this->property),
            'category'            => new CategoryResource($this->category),
            'agent'               => new AgentResource($this->agent),
            // Its agent is inactive and a buyer's inquiry goes to a Designated Agent, so the listing page's contact
            // card and the listing's cards show Filipinohomes instead. Set on the listing page (ListingController) and
            // on pages of cards (ListingResourceCollection); absent anywhere else.
            'contact_filipinohomes' => $this->whenHas('contact_filipinohomes', fn ($v) => (bool) $v),
            // "For Assume" money. Raw fields plus every derived figure, so the
            // listing page, the cards and the /pasalo hub all read one source
            // and can never quote different monthlies for the same unit.
            // Absent unless the relation was eager-loaded.
            'assume'              => $this->whenLoaded('assumeDetail', function () {
                if (! $this->assumeDetail) {
                    return null;
                }

                $floorArea = $this->property?->propertyAttribute?->floor_area;

                return array_merge(
                    $this->assumeDetail->only([
                        'stage', 'total_contract_price', 'amount_paid_to_date',
                        'remaining_equity_monthly', 'remaining_equity_months', 'loan_balance',
                        'existing_monthly_amortization', 'transfer_fee', 'reservation_fee',
                        'other_fees', 'lender_type', 'lender_name', 'loan_status',
                        'arrears_status', 'arrears_amount', 'developer_allows_transfer',
                        'developer_name', 'turnover_status',
                    ]),
                    ['turnover_date' => $this->assumeDetail->turnover_date?->toDateString()],
                    ['computed' => app(AssumeComputation::class)->compute(
                        $this->assumeDetail,
                        $floorArea !== null ? (float) $floorArea : null
                    )]
                );
            }),
        ];
    }

    /**
     * `price_status` (and, for the owner / an admin, `price_reason`, `price_suggested` and
     * `price_confirmable`). Nothing is added while the guard is off, or when the relations the verdict
     * reads are not loaded (it never lazy-loads: a page of twelve would cost forty queries).
     *
     * @return array<string, mixed>
     */
    private function priceVerdict(bool $forOwner): array
    {
        if (! ListingFeedSwitch::priceGuard() || ! $this->relationLoaded('category')) {
            return [];
        }

        $attributes = $this->relationLoaded('property') && $this->property?->relationLoaded('propertyAttribute')
            ? $this->property->propertyAttribute
            : null;
        $subtype = $attributes?->relationLoaded('subtype') ? $attributes->subtype : null;
        $type = $subtype?->relationLoaded('type') ? $subtype->type?->name : null;

        $approved = ListingFeedSwitch::approvedPrices();
        $confirmed = isset($approved[$this->id]) && abs($approved[$this->id] - (float) $this->price) < 0.005;
        $verdict = ListingPriceRules::classify($this->price, $this->category?->name, $type, $attributes?->lot_area, $confirmed);

        $out = ['price_status' => $verdict['status']];
        if ($forOwner && $verdict['status'] === 'suspect') {
            $out += [
                'price_reason' => $verdict['reason'],
                'price_suggested' => $verdict['suggested'],
                'price_confirmable' => $verdict['confirmable'],
            ];
        }

        return $out;
    }
}
