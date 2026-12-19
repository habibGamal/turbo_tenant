<?php

declare(strict_types=1);

namespace App\Plugins\StoreSettings\src\Theme;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Seasonal storefront decorations (e.g. Christmas) that a store admin can switch on.
 *
 * Stored under the `seasonal_theme` setting as:
 *   ['season' => 'none'|'christmas', 'ends_on' => 'Y-m-d'|null, 'snow' => bool, 'greeting' => bool]
 */
final class SeasonalTheme
{
    public const NONE = 'none';

    public const CHRISTMAS = 'christmas';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::NONE => 'بدون (إيقاف)',
            self::CHRISTMAS => 'عيد الميلاد ورأس السنة 🎄',
        ];
    }

    /**
     * Resolve what the storefront should show right now, or null when nothing is active.
     *
     * @param  array<string, mixed>  $config
     * @return array{season: string, snow: bool, greeting: bool}|null
     */
    public function resolve(array $config, ?CarbonInterface $now = null): ?array
    {
        $season = $config['season'] ?? self::NONE;

        if (! is_string($season) || $season === self::NONE || ! array_key_exists($season, self::options())) {
            return null;
        }

        $endsOn = $this->parseDate($config['ends_on'] ?? null);
        $today = ($now ?? CarbonImmutable::now())->setTimezone($this->timezone())->toDateString();

        if ($endsOn !== null && $today > $endsOn) {
            return null;
        }

        return [
            'season' => $season,
            'snow' => (bool) ($config['snow'] ?? true),
            'greeting' => (bool) ($config['greeting'] ?? true),
        ];
    }

    private function parseDate(mixed $value): ?string
    {
        if (! is_string($value) || mb_trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value, $this->timezone())->toDateString();
        } catch (Throwable) {
            return null;
        }
    }

    private function timezone(): string
    {
        $timezone = config('app.timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'Africa/Cairo';
    }
}
