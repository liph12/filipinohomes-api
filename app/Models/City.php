<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class City extends Model
{
    protected $fillable = ['name', 'province_id', 'type', 'postalcode', 'totalsearch'];

    /**
     * The city as a picker reads it: its id, its name, its province and "Davao City, Davao del Sur" as the
     * label (two cities can share a name). Load the province first when listing many.
     *
     * @return array{id: int, name: string, province: ?string, label: string}
     */
    public function pickerRow(): array
    {
        $name = trim((string) $this->name);
        $province = $this->province?->name;

        return [
            'id' => $this->id,
            'name' => $name,
            'province' => $province,
            'label' => $province ? "{$name}, {$province}" : $name,
        ];
    }

    public function province()
    {
        return $this->belongsTo(Province::class, 'province_id');
    }

    public function barangays()
    {
        return $this->hasMany(Barangay::class, 'city_id');
    }

    public function projects()
    {
        return $this->hasMany(Project::class, 'city_id');
    }
}
