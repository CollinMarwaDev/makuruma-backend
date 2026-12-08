<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Services\BookingNumberGenerator;
use App\Services\BookingTruckService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * UAT 8 Dec: booking numbers follow the booking (truck count, average-ETA month and year). New changes renumber
 * automatically; this brings existing bookings in line. Without --apply it only lists what would change.
 */
class RenumberBookings extends Command
{
    protected $signature = 'bookings:renumber {--apply : Save the new numbers (otherwise only list them)}';

    protected $description = 'Give bookings whose number no longer matches their trucks / ETA month a matching number';

    public function handle(): int
    {
        $changes = 0;

        Booking::with('client')->orderBy('id')->each(function (Booking $booking) use (&$changes) {
            $trucks = $booking->bookingTrucks()->whereNull('removed_at')->get(['eta']);
            if ($trucks->isEmpty() || !$booking->client) {
                return;
            }
            $date = BookingTruckService::averageDate($trucks->pluck('eta'), $booking->created_at);
            $base = BookingNumberGenerator::base($booking->client, $trucks->count(), $date);
            if (BookingNumberGenerator::matchesBase((string) $booking->booking_number, $base)) {
                return;
            }

            $changes++;
            if (!$this->option('apply')) {
                $this->line("{$booking->booking_number} → {$base}… ({$trucks->count()} truck(s), {$date->format('m/Y')})");

                return;
            }

            DB::transaction(function () use ($booking, $trucks, $date) {
                $old = BookingNumberGenerator::renumber($booking, $trucks->count(), $date);
                $this->line("{$old} → {$booking->booking_number}");
            });
        });

        $this->info($this->option('apply') ? "Renumbered {$changes} booking(s)." : "{$changes} booking(s) would change. Run with --apply to save.");

        return self::SUCCESS;
    }
}
