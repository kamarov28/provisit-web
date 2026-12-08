<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Customer extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'is_active' => 'boolean',
        'lead_since' => 'date:Y-m-d',
    ];

    public function pics(): HasMany
    {
        return $this->hasMany(CustomerPic::class);
    }
}
