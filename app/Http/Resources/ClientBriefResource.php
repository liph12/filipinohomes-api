<?php

namespace App\Http\Resources;

use App\Support\Briefs;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClientBriefResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'name' => $this->name,
            'phone_code' => $this->phone_code,
            'phone' => $this->phone,
            'email' => $this->email,
            'contact_time' => $this->contact_time,
            'budget' => $this->budget,
            'message' => $this->message,
            'profile' => $this->profile ?? (object) [],
            // Sellers: the property photos they sent, in order, as public URLs.
            'photos' => Briefs::photoUrls($this->photos),
            // Sellers: the listing the agent made from this brief, once there is one.
            'listing_id' => $this->listing_id,
            // Whether it came through the signed-in user's own link: an admin can act on those.
            'is_mine' => $request->user() !== null && (int) ($this->user_id ?? $this->agent?->user_id ?? 0) === (int) $request->user()->id,
            // Buyers only: who to call first, from the answers.
            'grade' => $this->kind === 'buyer' ? Briefs::grade($this->budget, $this->profile ?? []) : null,
            'created_at' => $this->created_at,
            // Admin list only: whose link it came through. `id` is the owner's
            // account, the same key for an agent's and an admin's leads.
            'agent' => $this->when($this->relationLoaded('user') || $this->relationLoaded('agent'), fn () => [
                'id' => (int) ($this->user_id ?? $this->agent?->user_id ?? 0),
                'full_name' => Briefs::ownerName($this->agent, $this->user),
                'is_admin' => (bool) $this->user?->isAdmin(),
            ]),
        ];
    }
}
