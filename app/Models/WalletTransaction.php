<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class WalletTransaction extends Model
{
    use SoftDeletes;
     protected $fillable = [
       'wallet_id',
    'type',
    'category',
    'amount',
    'balance_after',
    'description',
    'reference_type',
    'reference_id',
    ];

    protected function casts(): array
{
    return [
        'amount' => 'decimal:2',
        'balance_after' => 'decimal:2',
    ];
}
 
    
 
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }
 
    /** The ride / topup request / withdrawal request that caused this transaction. */
    public function reference(): MorphTo
    {
        return $this->morphTo();
    }
 
  
}
