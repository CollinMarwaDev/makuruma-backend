<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * UAT 2 Dec 2026:
 * - One vendor, many locations (e.g. Mabena: Kibaha, Tunduma); a fuel line says which location filled the truck.
 * - Fuel orders: optional cash withdrawal / transaction fee ("pesa ya kutolea"), added to the order total.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->timestamps();
            $table->unique(['vendor_id', 'name']);
        });

        // The old single "location" text becomes the vendor's first location.
        DB::table('vendors')->whereNotNull('location')->where('location', '!=', '')->orderBy('id')->each(function ($vendor) {
            DB::table('vendor_locations')->insert([
                'vendor_id' => $vendor->id,
                'name' => trim($vendor->location),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        Schema::table('expense_lines', function (Blueprint $table) {
            $table->foreignId('vendor_location_id')->nullable()->after('vendor_id')->constrained('vendor_locations')->nullOnDelete();
        });

        // Lines of a vendor with exactly one location get that location.
        DB::statement('UPDATE expense_lines el JOIN (SELECT vendor_id, MIN(id) AS id FROM vendor_locations GROUP BY vendor_id HAVING COUNT(*) = 1) vl
            ON vl.vendor_id = el.vendor_id SET el.vendor_location_id = vl.id WHERE el.vendor_location_id IS NULL');

        Schema::table('expense_orders', function (Blueprint $table) {
            $table->decimal('transaction_fee', 14, 2)->nullable()->after('zmk_rate');
        });
    }

    public function down(): void
    {
        Schema::table('expense_orders', function (Blueprint $table) {
            $table->dropColumn('transaction_fee');
        });

        Schema::table('expense_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vendor_location_id');
        });

        Schema::dropIfExists('vendor_locations');
    }
};
