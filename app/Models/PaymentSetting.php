<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PaymentSetting extends Model
{
    protected $table = 'payment_settings';

    protected $fillable = [
        'bank_name',
        'account_number',
        'account_name',
        'qris_image',
    ];

    protected $appends = ['qris_image_url'];

    public function getQrisImageUrlAttribute(): ?string
    {
        return $this->qris_image ? asset('storage/' . $this->qris_image) : null;
    }
}
