<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Client;
use Illuminate\Notifications\DatabaseNotification;

class BookingNumberGenerator
{
    /** "REL" + "02" trucks + "11" month + "2026" year: the number without a uniqueness letter. */
    public static function base(Client $client, int $truckCount, ?\Carbon\Carbon $date = null): string
    {
        $date ??= now();
        $shortCode = $client->short_code ?: strtoupper(substr($client->company_name, 0, 3));
        $trucks = str_pad($truckCount, 2, '0', STR_PAD_LEFT);

        return $shortCode . $trucks . $date->format('m') . $date->format('Y');
    }

    /**
     * $date = the booking date (average truck ETA, UAT 20 Nov); its month and year go into the number.
     * $ignoreId: the booking being renumbered, so its own current number does not count as taken.
     */
    public static function generate(Client $client, int $truckCount, ?\Carbon\Carbon $date = null, ?int $ignoreId = null): string
    {
        $base = self::base($client, $truckCount, $date);
        $taken = fn (string $number) => Booking::where('booking_number', $number)
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->exists();

        // If this exact code already exists (e.g. the Return booking for
        // the same client/truck-count/month as its Go), append the next
        // available letter to keep it unique while staying readable.
        if (!$taken($base)) {
            return $base;
        }

        $suffix = 'B';
        while ($taken($base . $suffix)) {
            $suffix++;
        }

        return $base . $suffix;
    }

    /** True when $number is $base, or $base plus its uniqueness letter (B, C …). */
    public static function matchesBase(string $number, string $base): bool
    {
        return $number === $base || (bool) preg_match('/^' . preg_quote($base, '/') . '[A-Z]{1,2}$/', $number);
    }

    /**
     * UAT 8 Dec: the number follows the booking — trucks added or removed, or the average ETA moving to another
     * month/year, give it a new number. Everything links to the booking by id, so the new number shows everywhere;
     * notifications that quoted the old number are updated too. Returns the old number when it changed, else null.
     */
    public static function renumber(Booking $booking, int $truckCount, \Carbon\Carbon $date): ?string
    {
        if ($truckCount < 1) {
            return null;
        }

        $client = $booking->client()->first();
        if (!$client || self::matchesBase((string) $booking->booking_number, self::base($client, $truckCount, $date))) {
            return null;
        }

        $old = (string) $booking->booking_number;
        $booking->update(['booking_number' => self::generate($client, $truckCount, $date, $booking->id)]);

        DatabaseNotification::where('data', 'like', '%' . $old . '%')->each(function (DatabaseNotification $notification) use ($old, $booking) {
            $json = json_encode($notification->data);
            $updated = preg_replace('/(?<![A-Za-z0-9])' . preg_quote($old, '/') . '(?![A-Za-z0-9])/', $booking->booking_number, $json);
            if ($updated !== $json) {
                $notification->forceFill(['data' => json_decode($updated, true)])->save();
            }
        });

        return $old;
    }
}
