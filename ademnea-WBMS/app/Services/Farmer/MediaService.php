<?php

namespace App\Services\Farmer;

use App\Models\Farmer;
use App\Models\Hive;
use App\Models\HivePhoto;
use App\Models\HiveAudio;
use App\Models\HiveVideo;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class MediaService
{
    public function __construct(private readonly FarmerHiveAccessService $hiveAccess)
    {
    }
    /**
     * Get photos for a hive
     */
    public function getPhotos(Farmer $farmer, int $hiveId, int $perPage = 8): LengthAwarePaginator
    {
        $this->verifyHiveOwnership($farmer, $hiveId);

        return HivePhoto::where('hive_id', $hiveId)
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);
    }

    /**
     * Get audio recordings for a hive.
     *
     * Paginated like photos and video. This previously returned a plain array
     * capped at 20 rows, ignoring per_page and giving the client no way to
     * reach older recordings. Each recording carries its sound analysis.
     */
    public function getAudio(Farmer $farmer, int $hiveId, int $perPage = 8): LengthAwarePaginator
    {
        $this->verifyHiveOwnership($farmer, $hiveId);

        return HiveAudio::where('hive_id', $hiveId)
            ->with('analysis')
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);
    }

    /**
     * Get videos for a hive
     */
    public function getVideos(Farmer $farmer, int $hiveId, int $perPage = 8): LengthAwarePaginator
    {
        $this->verifyHiveOwnership($farmer, $hiveId);

        return HiveVideo::where('hive_id', $hiveId)
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);
    }

    /**
     * Verify hive ownership
     */
    private function verifyHiveOwnership(Farmer $farmer, int $hiveId): void
    {
        $this->hiveAccess->findOwnedHive($farmer, $hiveId);
    }
}
