<?php

namespace Tests\Unit;

use App\Services\ShipmentGpsTrackingPolicy;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use PHPUnit\Framework\TestCase;

class ShipmentGpsTrackingPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $container = new Container();
        Container::setInstance($container);
        $container->instance('config', new ConfigRepository([
            'delivery_tracking' => [
                'source' => 'shoppro_driver',
                'active_statuses' => ['out_for_delivery'],
                'terminal_statuses' => ['delivered', 'cancelled', 'failed', 'returned'],
                'assignable_statuses' => ['shipped', 'in_transit', 'out_for_delivery'],
                'startable_statuses' => ['shipped', 'in_transit'],
                'freshness_seconds' => 120,
            ],
        ]));
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);

        parent::tearDown();
    }

    public function test_mvp_uses_shoppro_driver_as_the_gps_source(): void
    {
        $this->assertSame(
            'shoppro_driver',
            (new ShipmentGpsTrackingPolicy())->source(),
        );
    }

    public function test_live_map_requires_last_mile_status_and_a_fresh_position(): void
    {
        $policy = new ShipmentGpsTrackingPolicy();
        $freshLocation = now()->subSeconds(30);

        $this->assertTrue($policy->shouldShowLiveMap('out_for_delivery', $freshLocation));
        $this->assertFalse($policy->shouldShowLiveMap('in_transit', $freshLocation));
        $this->assertFalse($policy->shouldShowLiveMap('out_for_delivery', null));
        $this->assertFalse(
            $policy->shouldShowLiveMap('out_for_delivery', now()->subSeconds(121)),
        );
        $this->assertFalse(
            $policy->shouldShowLiveMap('out_for_delivery', now()->addSeconds(1)),
        );
    }

    public function test_terminal_statuses_stop_tracking_and_hide_the_live_map(): void
    {
        $policy = new ShipmentGpsTrackingPolicy();

        foreach (['delivered', 'cancelled', 'failed', 'returned'] as $status) {
            $this->assertTrue($policy->isTerminal($status));
            $this->assertFalse(
                $policy->shouldShowLiveMap($status, now()),
                "A live map must not be shown for {$status} shipments.",
            );
        }

        $this->assertFalse($policy->isCollectionActive('shipped'));
        $this->assertTrue($policy->isCollectionActive('out_for_delivery'));
        $this->assertTrue($policy->isAssignable('shipped'));
        $this->assertFalse($policy->isAssignable('delivered'));
        $this->assertTrue($policy->canStartLastMile('in_transit'));
        $this->assertFalse($policy->canStartLastMile('delivered'));
    }
}