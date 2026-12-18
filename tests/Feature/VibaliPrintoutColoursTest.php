<?php

namespace Tests\Feature;

use App\Models\ExpenseOrder;
use Tests\TestCase;

/** UAT 18 Dec: Vibali printouts use the Excel colours per kind and print nothing below the totals. No database needed. */
class VibaliPrintoutColoursTest extends TestCase
{
    private function html(string $view, string $form): string
    {
        $line = ['is_additional' => false, 'description' => 'TOLL', 'is_flat' => false, 'amount_text' => '10', 'count' => 3, 'total' => 30, 'per_truck' => 10, 'trucks' => []];
        $print = [
            'allTrucks' => collect(['T1 AAA']), 'blocks' => collect(['USD' => collect([$line])]), 'bookingNumbers' => 'REL1', 'clients' => 'X',
            'date' => '04/12/2026', 'grandTotal' => 30, 'payeeTotals' => ['driver' => ['USD' => 30], 'agent' => ['USD' => 5]],
            'perTruck' => [], 'subsetLines' => [], 'truckLists' => [], 'tshTotal' => 0, 'usdConverted' => 0, 'usdTotal' => 30, 'zmkConverted' => 0, 'zmkTotal' => 0,
        ];

        return view($view, [
            'expense' => new ExpenseOrder(['reference_no' => '1', 'form' => $form]), 'logoBase64' => '', 'print' => $print, 'showPrice' => true,
        ])->render();
    }

    public function test_congo_forms_are_yellow_blue_and_orange_and_tunduma_forms_blue_and_green(): void
    {
        foreach ([['expenses.vc-go-pdf', 'go'], ['expenses.vc-return-pdf', 'return'], ['expenses.vc-emergency-pdf', 'emergency']] as [$view, $form]) {
            $html = $this->html($view, $form);
            $this->assertStringContainsString('#ffff00', $html, $view);
            $this->assertStringContainsString('#bdd7ee', $html, $view);
            $this->assertStringContainsString('#ffc000', $html, $view);
        }
        foreach ([['expenses.vt-route-pdf', 'route'], ['expenses.vt-general-pdf', 'general']] as [$view, $form]) {
            $html = $this->html($view, $form);
            $this->assertStringContainsString('#8ea9db', $html, $view);
            $this->assertStringContainsString('#a9d08e', $html, $view);
        }
    }

    public function test_nothing_about_the_payee_is_printed_below_the_totals(): void
    {
        foreach (['expenses.vc-go-pdf' => 'go', 'expenses.vt-route-pdf' => 'route'] as $view => $form) {
            $html = $this->html($view, $form);
            $this->assertStringNotContainsString('STAYS WITH AGENT', $html);
            $this->assertStringNotContainsString('TO DRIVER', $html);
        }
    }
}
