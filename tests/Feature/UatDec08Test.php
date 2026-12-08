<?php

namespace Tests\Feature;

use App\Models\BookingTruck;
use App\Models\Client;
use App\Models\Truck;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\FleetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * UAT 8 Dec 2026: the booking number follows the trucks and the average-ETA month/year; a Return leg starts at the
 * truck's tracked location. MySQL only:  DB_CONNECTION=mysql DB_DATABASE=makuruma_test php artisan test --filter=UatDec08Test
 */
class UatDec08Test extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        if ((getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? null)) !== 'mysql') {
            $this->markTestSkipped('Needs MySQL (see class docblock).');
        }

        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->seed(FleetSeeder::class);
        Sanctum::actingAs(User::where('email', 'admin@makuruma.local')->firstOrFail());
        $this->client = Client::create(['company_name' => 'Reliance', 'short_code' => 'REL']);
    }

    public function test_the_booking_number_follows_trucks_added_removed_and_the_eta_month(): void
    {
        $trucks = Truck::orderBy('reg_no')->get();
        $booking = $this->postJson('/api/bookings', [
            'client_id' => $this->client->id,
            'direction' => 'go',
            'trucks' => [['truck_id' => $trucks[0]->id, 'eta' => '2026-11-20'], ['truck_id' => $trucks[1]->id, 'eta' => '2026-11-22']],
        ])->assertCreated()->json();
        $this->assertSame('REL02112026', $booking['booking_number']);

        // A notification that quoted the number is kept in step.
        DatabaseNotification::create([
            'id' => (string) Str::uuid(), 'type' => 'App\\Notifications\\TrackingAlert', 'notifiable_type' => User::class,
            'notifiable_id' => User::first()->id, 'data' => ['booking_number' => 'REL02112026', 'message' => 'POD overdue on REL02112026'],
        ]);

        // Add a third truck → 03.
        $this->postJson("/api/bookings/{$booking['id']}/trucks", ['truck_id' => $trucks[2]->id, 'eta' => '2026-11-21'])
            ->assertCreated()->assertJsonPath('booking_number', 'REL03112026');

        // Remove one → back to 02.
        $legId = BookingTruck::where('booking_id', $booking['id'])->where('truck_id', $trucks[2]->id)->value('id');
        $this->deleteJson("/api/bookings/{$booking['id']}/trucks/{$legId}")->assertSuccessful();
        $this->assertSame('REL02112026', $this->getJson("/api/bookings/{$booking['id']}")->json('booking_number'));

        // ETAs move to January: month and year follow.
        $current = $this->getJson("/api/bookings/{$booking['id']}")->json('booking_trucks');
        $this->putJson("/api/bookings/{$booking['id']}", [
            'trucks' => collect($current)->map(fn ($bt) => ['booking_truck_id' => $bt['id'], 'eta' => '2027-01-05'])->all(),
        ])->assertOk()->assertJsonPath('booking_number', 'REL02012027');

        $data = DatabaseNotification::first()->data;
        $this->assertSame('REL02012027', $data['booking_number']);
        $this->assertSame('POD overdue on REL02012027', $data['message']);

        // A clash with another booking gets the next letter.
        $other = $this->postJson('/api/bookings', [
            'client_id' => $this->client->id, 'direction' => 'go',
            'trucks' => [['truck_id' => $trucks[2]->id, 'eta' => '2027-01-10']],
        ])->assertCreated()->json();
        $this->assertSame('REL01012027', $other['booking_number']);
        $firstLeg = $this->getJson("/api/bookings/{$booking['id']}")->json('booking_trucks.0.id');
        $this->deleteJson("/api/bookings/{$booking['id']}/trucks/{$firstLeg}")->assertSuccessful();
        $this->assertSame('REL01012027B', $this->getJson("/api/bookings/{$booking['id']}")->json('booking_number'));

        // An unchanged booking keeps its number (and its letter) when edited.
        $this->putJson("/api/bookings/{$other['id']}", [
            'trucks' => collect($other['booking_trucks'])->map(fn ($bt) => ['booking_truck_id' => $bt['id'], 'eta' => '2027-01-12'])->all(),
        ])->assertOk()->assertJsonPath('booking_number', 'REL01012027');

        // Existing bookings: the command lists, then applies.
        \App\Models\Booking::whereKey($other['id'])->update(['booking_number' => 'REL05122026']);
        $this->artisan('bookings:renumber')->expectsOutputToContain('REL05122026')->assertSuccessful();
        $this->assertSame('REL05122026', \App\Models\Booking::find($other['id'])->booking_number);
        $this->artisan('bookings:renumber', ['--apply' => true])->assertSuccessful();
        $this->assertSame('REL01012027', \App\Models\Booking::find($other['id'])->booking_number);
    }

    public function test_a_return_leg_starts_at_the_tracked_location_of_its_go_leg(): void
    {
        $truck = Truck::orderBy('reg_no')->first();
        $go = $this->postJson('/api/bookings', [
            'client_id' => $this->client->id, 'direction' => 'go',
            'trucks' => [['truck_id' => $truck->id, 'loading_point' => 'Dar', 'offloading_point' => 'Kolwezi']],
        ])->assertCreated()->json();
        $goLeg = $go['booking_trucks'][0]['id'];

        // Tracking moved the truck on to Likasi (not the booked offloading point).
        $this->putJson("/api/tracking/{$goLeg}/status", ['current_status' => 'offloaded', 'current_location' => 'Likasi'])->assertOk();

        $return = $this->postJson('/api/bookings', [
            'client_id' => $this->client->id, 'direction' => 'return', 'source_booking_id' => $go['id'],
            'trucks' => [['truck_id' => $truck->id, 'loading_point' => 'Likasi', 'offloading_point' => 'Dar']],
        ])->assertCreated()->json();

        $this->assertSame('Likasi', BookingTruck::find($return['booking_trucks'][0]['id'])->current_location);
        // The booking list carries each leg's tracked location, which the Return form copies as the loading point.
        $listed = collect($this->getJson('/api/bookings')->json())->firstWhere('id', $go['id']);
        $this->assertSame('Likasi', $listed['booking_trucks'][0]['current_location']);
    }
}
