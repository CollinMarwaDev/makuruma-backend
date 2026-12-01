<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * UAT 1 Dec 2026: each invoice keeps its own consignee, remarks and per-line loading date,
 * so later changes to the client, booking or another invoice do not change what it prints.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('consignee_name')->nullable()->after('client_id');
            $table->text('consignee_address')->nullable()->after('consignee_name');
            $table->string('consignee_tin', 50)->nullable()->after('consignee_address');
            $table->string('consignee_vrn', 50)->nullable()->after('consignee_tin');
            $table->text('remarks')->nullable()->after('terms_of_delivery');
        });

        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->date('loading_date')->nullable()->after('description');
        });

        // Old invoices print as before: consignee = client name; loading date from the truck's tracking.
        DB::table('invoices')->whereNull('consignee_name')->orderBy('id')->each(function ($invoice) {
            DB::table('invoices')->where('id', $invoice->id)->update([
                'consignee_name' => DB::table('clients')->where('id', $invoice->client_id)->value('company_name'),
            ]);
        });

        DB::table('invoice_lines')->whereNull('loading_date')->orderBy('id')->each(function ($line) {
            $date = DB::table('booking_trucks')->where('id', $line->booking_truck_id)->value('loading_date');
            if ($date) {
                DB::table('invoice_lines')->where('id', $line->id)->update(['loading_date' => $date]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->dropColumn('loading_date');
        });

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['consignee_name', 'consignee_address', 'consignee_tin', 'consignee_vrn', 'remarks']);
        });
    }
};
