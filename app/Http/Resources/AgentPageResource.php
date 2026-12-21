<?php

namespace App\Http\Resources;

use App\Support\AvatarUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AgentPageResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $this->user;

        return [
            'id' => $this->id,
            // Drives the page-builder sitemap filter (only active agents'
            // pages are indexable) — mirrors the site-wide agent-status gate.
            'status' => $this->status,
            'first_name' => $this->first_name,
            'middle_name' => $this->middle_name,
            'last_name' => $this->last_name,
            'full_name' => collect([$this->first_name, $this->middle_name, $this->last_name])
                ->filter()
                ->join(' ')
                             ?: $user?->name
                             ?: 'Guest User',
            'avatar' => AvatarUrl::clean($this->avatar ?? $user?->avatar),
            'email' => $user?->email,
            // The column is whats_app_no (it was read as whatsapp_no, so this was always null).
            'whats_app_no' => $this->whats_app_no,
            'mobile_no' => $this->mobile_no ?? $user?->mobile_no,
            'socials' => $this->socials,
            // For the AgentPages directory card's line above the title ("Cebu City · 35 listings"): the agent's city,
            // read from their address (null when they gave none), and how many listings the public can see (only
            // where the list counted them: PageBuilderController::index).
            'city' => self::cityOf($this->address),
            'public_listings_count' => $this->when(
                $this->resource !== null && array_key_exists('public_listings_count', $this->resource->getAttributes()),
                fn () => (int) $this->public_listings_count,
            ),
        ];
    }

    /**
     * The city in a free-text address ("V&G Subdivision, Consolacion, 6001 Cebu, Philippines" → "Consolacion";
     * "Pilar, Las Piñas, Metro Manila, Philippines" → "Las Piñas"): the part that says "City" when one does, else the
     * part before the province, else the only part there is. Null when there is no address.
     */
    public static function cityOf(?string $address): ?string
    {
        $parts = array_values(array_filter(array_map(
            // Drop the postal code a part may start or end with ("6001 Cebu").
            fn ($part) => trim((string) preg_replace('/(^\d{4}\s+|\s+\d{4}$)/', '', trim($part))),
            explode(',', (string) $address),
        ), fn ($part) => $part !== '' && ! preg_match('/^(philippines|\d+)$/i', $part)));
        if ($parts === []) {
            return null;
        }
        foreach (array_reverse($parts) as $part) {
            if (preg_match('/\bcity\b/i', $part)) {
                return mb_substr($part, 0, 40);
            }
        }

        return mb_substr(count($parts) >= 2 ? $parts[count($parts) - 2] : $parts[0], 0, 40);
    }
}
