<?php

namespace App\Http\Resources;

use App\Services\Listing\AgentAwardCertificatesService;
use Illuminate\Http\Resources\Json\JsonResource;

class PageBuilderResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     */
    public function toArray($request)
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'seo_tags' => $this->seo_tags,
            'description' => $this->description,
            'about_me' => $this->about_me,
            'about_photo' => $this->about_photo,
            // Overrides for two About-section credential tiles — null means
            // "use the site default" (see buildWebsiteData in the frontend).
            'brokerage' => $this->brokerage,
            'office' => $this->office,
            'heading' => $this->heading,
            'theme' => $this->theme,
            'banner_settings' => $this->banner_settings,
            'featured_listings' => $this->featured_listings,
            'banner' => $this->banner,
            // An admin hid this banner on the AgentPages listing (a poster or screenshot full of text); the card
            // shows the branded cover. The agent's own website still uses the banner.
            'cover_hidden' => (bool) $this->cover_hidden,
            'gallery' => $this->gallery,
            'flyers' => $this->flyers,
            'certificates' => $this->certificates,
            'awards' => $this->awards,
            // Top 10 certificates the agent earned (months + rank, newest first). Shown first in the
            // Certificates gallery and fixed there — the agent can't reorder or remove them.
            'award_certificates' => $this->agent_id ? app(AgentAwardCertificatesService::class)->forAgent((int) $this->agent_id) : [],
            'video_url' => $this->video_url,
            'clicks' => $this->clicks,
            'impressions' => $this->impressions,
            'created_at' => $this->created_at,
            'agent' => new AgentPageResource($this->agent),
        ];
    }
}
