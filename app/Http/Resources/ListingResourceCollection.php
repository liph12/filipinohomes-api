<?php

namespace App\Http\Resources;

use App\Services\Inquiry\DesignatedAgent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;

class ListingResourceCollection extends ResourceCollection
{
    public $collects = ListingResource::class;

    /**
     * Transform the resource collection into an array.
     *
     * @return array<int|string, mixed>
     */
    public function toArray(Request $request): array
    {
        // A page of listing cards: the ones whose agent is inactive and whose buyers go to a Designated Agent say
        // Filipinohomes for the agent (`contact_filipinohomes`), worked out for the whole page at once.
        app(DesignatedAgent::class)->flagCards($this->collection->map(fn ($item) => $item instanceof ListingResource ? $item->resource : $item));

        return parent::toArray($request);
    }
}
