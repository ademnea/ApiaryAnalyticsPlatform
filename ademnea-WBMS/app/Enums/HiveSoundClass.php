<?php

namespace App\Enums;

/**
 * The hive conditions the sound classifier reports, keyed by the class names
 * in its output. Pests and queen-absent are also in the model but are not
 * reliable enough to show, so the classifier leaves them out of its results.
 */
enum HiveSoundClass: string
{
    case ActiveColony = 'active_colony';
    case InactiveHive = 'inactive_hive';
    case Swarming = 'swarming';
    case QueenQuacking = 'quacking_queen_bee';

    public function label(): string
    {
        return match ($this) {
            self::ActiveColony => 'Active colony',
            self::InactiveHive => 'Inactive hive',
            self::Swarming => 'Swarming',
            self::QueenQuacking => 'Queen quacking',
        };
    }

    public function badgeClass(): string
    {
        return match ($this) {
            self::ActiveColony => 'badge-active',
            self::InactiveHive => 'badge-offline',
            self::Swarming => 'badge-warning',
            self::QueenQuacking => 'badge-info',
        };
    }

    /** Bootstrap background for this class's percentage bar. */
    public function barClass(): string
    {
        return match ($this) {
            self::ActiveColony => 'bg-success',
            self::InactiveHive => 'bg-danger',
            self::Swarming => 'bg-warning',
            self::QueenQuacking => 'bg-info',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::ActiveColony => 'bi-activity',
            self::InactiveHive => 'bi-dash-circle',
            self::Swarming => 'bi-wind',
            self::QueenQuacking => 'bi-music-note-beamed',
        };
    }

    /** The model's author flags queen quacking as prone to false positives. */
    public function isBeta(): bool
    {
        return $this === self::QueenQuacking;
    }

    /**
     * The condition a recording is shown as: the class flagged in the largest
     * share of its clips. A tie goes to the one a beekeeper should check first.
     * Null when no class was flagged in any clip.
     *
     * @param  array<string, float|int>  $percentages  class value => % of clips
     */
    public static function primaryFrom(array $percentages): ?self
    {
        $best = null;

        foreach ([self::Swarming, self::InactiveHive, self::QueenQuacking, self::ActiveColony] as $class) {
            $share = (float) ($percentages[$class->value] ?? 0);

            if ($share > 0 && ($best === null || $share > $best[1])) {
                $best = [$class, $share];
            }
        }

        return $best[0] ?? null;
    }
}
