<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Client extends Model
{
    use HasFactory;

    protected $fillable = [
        'company_name', 'short_code', 'allows_advance_invoice', 'email', 'phone',
        // "Invoicing address (Consignee)", printed on the client's invoices (UAT 2 Dec).
        'consignee_name', 'consignee_address', 'consignee_tin', 'consignee_vrn',
    ];

    public function bookings()
    {
        return $this->hasMany(Booking::class);
    }
}
