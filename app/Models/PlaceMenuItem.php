<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlaceMenuItem extends Model
{
    protected $fillable = ['place_id', 'name', 'description', 'price_minor', 'sort', 'is_available'];

    protected function casts(): array
    {
        return ['is_available' => 'boolean', 'price_minor' => 'integer', 'sort' => 'integer'];
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'description' => $this->description,
            'price_minor' => $this->price_minor, 'price' => $this->price_minor === null ? null : number_format($this->price_minor / 100, 2, '.', ''),
            'sort' => $this->sort, 'is_available' => $this->is_available,
        ];
    }
}
