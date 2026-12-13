<?php

namespace Tests\Unit;

use App\Services\Events\EventCollectionSummary;
use Tests\TestCase;

class EventCollectionSummaryTest extends TestCase
{
    public function test_total_includes_discount_and_travel_and_preserves_cents(): void
    {
        $event = (object) ['price' => '1234.56', 'discount' => '0.10', 'travel_expenses' => '100.25', 'advance' => '200.10', 'packages' => collect()];
        $this->assertSame(['total' => '1211.35', 'advance' => '200.10', 'balance' => '1011.25'], app(EventCollectionSummary::class)->forEvent($event));
    }

    public function test_package_snapshot_and_quantity_are_used_when_no_negotiated_price_exists(): void
    {
        $event = (object) ['price' => '0', 'discount' => '50.00', 'advance' => '100.25', 'packages' => collect([(object) ['price' => '999.00', 'pivot' => (object) ['price' => '300.25', 'quantity' => 3]]])];
        $this->assertSame(['total' => '850.75', 'advance' => '100.25', 'balance' => '750.50'], app(EventCollectionSummary::class)->forEvent($event));
    }

    public function test_paid_event_and_overpayment_have_zero_to_collect_without_changing_advance(): void
    {
        foreach (['100.00', '150.00'] as $advance) {
            $event = (object) ['price' => '100.00', 'advance' => $advance];
            $this->assertSame(['total' => '100.00', 'advance' => $advance, 'balance' => '0.00'], app(EventCollectionSummary::class)->forEvent($event));
        }
    }
}
