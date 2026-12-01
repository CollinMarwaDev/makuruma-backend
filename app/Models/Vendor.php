<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Vendor extends Model
{
    use HasFactory;

    protected $fillable = ['company_name', 'vendor_type', 'payment_mode', 'phone', 'location'];

    /** UAT 2 Dec: one vendor, many locations (Mabena Kibaha, Mabena Tunduma …). */
    public function locations(): HasMany
    {
        return $this->hasMany(VendorLocation::class)->orderBy('name');
    }

    public function expenseLines(): HasMany
    {
        return $this->hasMany(ExpenseLine::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(VendorPayment::class);
    }
}