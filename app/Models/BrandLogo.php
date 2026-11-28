<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class BrandLogo extends Model
{
    protected $fillable = [
        'name',
        'filter_brand',
        'logo_path',
        'order',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'order' => 'integer',
    ];

    protected $appends = [
        'logo_url',
    ];

    public function getLogoUrlAttribute(): string
    {
        if (str_starts_with($this->logo_path, 'http://') || str_starts_with($this->logo_path, 'https://')) {
            return $this->logo_path;
        }

        return Storage::url($this->logo_path);
    }

    public function catalogFilterBrand(): string
    {
        $brand = trim((string) ($this->filter_brand ?? ''));

        return $brand !== '' ? $brand : $this->name;
    }
}
