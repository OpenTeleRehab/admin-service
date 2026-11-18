<?php

namespace App\Jobs;

use App\Models\Clinic;
use App\Models\Forwarder;
use App\Models\PhcService;
use App\Models\Province;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Push the current region/province of a province, clinic (rehab service) or
 * PHC service to the users stored in the therapist and patient services.
 *
 * Only the entity id is stored; the region/province is read when the job runs, so a
 * retried or delayed job always sends the latest data.
 */
class SyncUserRegionProvince implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    const ENTITY_PROVINCE = 'province';
    const ENTITY_REHAB_SERVICE = 'rehab_service';
    const ENTITY_PHC_SERVICE = 'phc_service';

    /**
     * @var int
     */
    public $tries = 3;

    /**
     * Seconds to wait before each retry.
     *
     * @var array
     */
    public $backoff = [60, 300];

    /**
     * @param string $entityName
     * @param int $entityId
     */
    public function __construct(public string $entityName, public int $entityId)
    {
    }

    /**
     * @return void
     */
    public function handle(): void
    {
        $regionProvince = $this->resolveRegionProvince();

        if (!$regionProvince) {
            Log::info("SyncUserRegionProvince: {$this->entityName} {$this->entityId} not found, nothing to sync.");
            return;
        }

        [$payload, $countryIsoCode] = $regionProvince;

        Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->withHeaders(['Accept' => 'application/json'])
            ->post(env('THERAPIST_SERVICE_URL') . '/data-clean-up/users/update', $payload)
            ->throw();

        if (!$countryIsoCode) {
            Log::warning(
                "SyncUserRegionProvince: no country iso code for {$this->entityName} {$this->entityId}, "
                . 'patient service skipped.'
            );
            return;
        }

        Http::withToken(Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $countryIsoCode))
            ->withHeaders([
                'Accept' => 'application/json',
                'country' => $countryIsoCode,
            ])
            ->post(env('PATIENT_SERVICE_URL') . '/data-clean-up/users/update', $payload)
            ->throw();
    }

    /**
     * @param \Throwable $e
     *
     * @return void
     */
    public function failed(\Throwable $e): void
    {
        Log::error("SyncUserRegionProvince failed for {$this->entityName} {$this->entityId}: " . $e->getMessage());
    }

    /**
     * Read the current region/province of the entity.
     *
     * @return array|null [payload, country iso code]
     */
    private function resolveRegionProvince(): ?array
    {
        $payload = [
            'entity_name' => $this->entityName,
            'entity_id' => $this->entityId,
        ];

        switch ($this->entityName) {
            case self::ENTITY_PROVINCE:
                $province = Province::find($this->entityId);
                if (!$province || !$province->region_id) {
                    return null;
                }

                $payload['region_id'] = $province->region_id;

                return [$payload, $province->region?->country?->iso_code];

            case self::ENTITY_REHAB_SERVICE:
                $clinic = Clinic::find($this->entityId);
                if (!$clinic || !$clinic->region_id) {
                    return null;
                }

                $payload['region_id'] = $clinic->region_id;
                $payload['province_id'] = $clinic->province_id;

                return [$payload, $clinic->country?->iso_code];

            case self::ENTITY_PHC_SERVICE:
                $phcService = PhcService::find($this->entityId);
                $province = $phcService?->province;
                if (!$province || !$province->region_id) {
                    return null;
                }

                $payload['region_id'] = $province->region_id;
                $payload['province_id'] = $province->id;

                return [$payload, $province->region?->country?->iso_code];
        }

        return null;
    }
}
