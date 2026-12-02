<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class CarType extends Model
{
    use SoftDeletes;
    
    protected $fillable = [
       'type',
        'icon',
        'base_fare',
        'per_km',
        'per_minute',
        'min_fare',
        'capacity',
    ];

    protected $casts = [
       'base_fare'  => 'decimal:2',
        'per_km'     => 'decimal:2',
        'per_minute' => 'decimal:2',
        'min_fare'   => 'decimal:2',
        'capacity'   => 'integer',
    ];
    

    public function drivers()
    {
        return $this->hasMany(Driver::class);
    }

    public function pricingRules()
{
    return $this->hasMany(CarTypePricingRule::class);
}

public function priceAt(?Carbon $at = null): array
{
    $at   = ($at ?? now())->copy()->timezone(config('app.pricing_timezone'));
    $time = $at->format('H:i:s');

    $rule = $this->pricingRules
        ->where('is_active', true)
        ->first(fn ($r) => $r->covers($time));

    return [
        'base_fare'         =>  ($rule?->base_fare   ?? $this->base_fare   ?? 0),
        'per_km'            =>  ($rule?->per_km      ?? $this->per_km      ?? 0),
        'per_minute'        =>  ($rule?->per_minute  ?? $this->per_minute  ?? 0),
        'min_fare'          =>  ($rule?->min_fare    ?? $this->min_fare    ?? 0),
        'pricing_rule_id'   => $rule?->id,
        'pricing_rule_name' => $rule?->name,
    ];
}
}
