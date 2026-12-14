<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/**
 * Operasi DNS Cloudflare — satu implementasi (sebelumnya diduplikasi
 * di DashboardController user/admin dan command terminate).
 */
class CloudflareDnsService
{
    /** Hapus record CNAME untuk $domainName. True bila record ditemukan & dihapus. */
    public function deleteCnameRecord(string $domainName): bool
    {
        $apiToken = config('services.cloudflare.api_token');

        if (! $apiToken) {
            return false;
        }

        $zoneName = explode('.', $domainName, 2)[1] ?? $domainName;
        $zoneId = config('services.cloudflare.zone_id');

        $zoneReq = Http::withToken($apiToken)->timeout(15)
            ->get('https://api.cloudflare.com/client/v4/zones', ['name' => $zoneName]);
        if ($zoneReq->successful() && ! empty($zoneReq->json('result'))) {
            $zoneId = $zoneReq->json('result.0.id');
        }

        if (! $zoneId) {
            return false;
        }

        $response = Http::withToken($apiToken)->timeout(15)
            ->get("https://api.cloudflare.com/client/v4/zones/{$zoneId}/dns_records", [
                'type' => 'CNAME',
                'name' => $domainName,
            ]);

        if ($response->successful() && ! empty($response->json('result'))) {
            $recordId = $response->json('result.0.id');
            Http::withToken($apiToken)->timeout(15)
                ->delete("https://api.cloudflare.com/client/v4/zones/{$zoneId}/dns_records/{$recordId}");

            return true;
        }

        return false;
    }
}
