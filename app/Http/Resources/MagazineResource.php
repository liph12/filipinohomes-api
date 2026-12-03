<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MagazineResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $city = $this->city_id ? $this->city : null;

        return [
            'id' => $this->id,
            'title' => $this->title,
            'slug' => $this->slug,
            'description' => $this->description,
            'city_id' => $city?->id,
            // The same shape the city dropdown reads (GET /cities), so the form shows it as picked.
            'city' => $city?->pickerRow(),
            'cover_photo' => $this->cover_photo,
            'pdf_file' => $this->pdf_file,
            // The year the issue came out (2026). It was a full date, publish_date, until December 2026.
            'publish_year' => $this->publish_year,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
