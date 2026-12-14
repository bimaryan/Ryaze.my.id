<?php

namespace Tests\Unit;

use App\Services\PddiktiService;
use Tests\TestCase;

class PddiktiFailClosedTest extends TestCase
{
    public function test_missing_detail_is_not_treated_as_active(): void
    {
        $service = new PddiktiService();

        $this->assertFalse($service->detectStatus(null)['active']);
    }

    public function test_detail_without_status_fields_is_not_active(): void
    {
        $service = new PddiktiService();

        $result = $service->detectStatus(['nama' => 'Bima Ryan']);

        $this->assertFalse($result['active']);
    }

    public function test_explicit_active_status_is_active(): void
    {
        $service = new PddiktiService();

        $result = $service->detectStatus(['status_saat_ini' => 'Aktif-2026/2027 Ganjil']);

        $this->assertTrue($result['active']);
    }
}
