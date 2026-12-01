<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * UAT 2 Dec 2026: the client's "Invoicing address (Consignee)" is entered once on the client and printed on all of
 * its invoices. An invoice keeps its own consignee only when it really differs (an override).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->string('consignee_name')->nullable()->after('phone');
            $table->text('consignee_address')->nullable()->after('consignee_name');
            $table->string('consignee_tin', 50)->nullable()->after('consignee_address');
            $table->string('consignee_vrn', 50)->nullable()->after('consignee_tin');
        });

        // 2026_12_01_090000 and the 1 Dec form copied the client name into each invoice. That copy is not an override:
        // clear it so those invoices print the client's consignee once it is entered (e.g. Politra on invoice 007).
        DB::table('invoices')
            ->join('clients', 'clients.id', '=', 'invoices.client_id')
            ->whereColumn('invoices.consignee_name', 'clients.company_name')
            ->whereNull('invoices.consignee_address')
            ->whereNull('invoices.consignee_tin')
            ->whereNull('invoices.consignee_vrn')
            ->update(['invoices.consignee_name' => null]);
    }

    public function down(): void
    {
        // Put the client name back on invoices without an override, as 2026_12_01_090000 left them.
        DB::table('invoices')
            ->join('clients', 'clients.id', '=', 'invoices.client_id')
            ->whereNull('invoices.consignee_name')
            ->whereNull('invoices.consignee_address')
            ->update(['invoices.consignee_name' => DB::raw('clients.company_name')]);

        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn(['consignee_name', 'consignee_address', 'consignee_tin', 'consignee_vrn']);
        });
    }
};
