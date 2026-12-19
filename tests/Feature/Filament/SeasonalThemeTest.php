<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Core\Contracts\SettingsRepository;
use App\Enums\SettingKey;
use App\Models\User;
use App\Plugins\OrderManagement\src\Settings\OrderSettingKey;
use App\Plugins\PaymentProcessing\src\Settings\PaymentSettingKey;
use App\Plugins\StoreSettings\src\Filament\Pages\Settings;
use App\Plugins\StoreSettings\src\Theme\SeasonalTheme;
use Carbon\CarbonImmutable;
use Livewire\Livewire;
use Tests\TestCase;

final class SeasonalThemeTest extends TestCase
{
    public function test_resolver_returns_null_when_off_unknown_or_empty(): void
    {
        $resolver = new SeasonalTheme;

        $this->assertNull($resolver->resolve([]));
        $this->assertNull($resolver->resolve(['season' => 'none']));
        $this->assertNull($resolver->resolve(['season' => 'halloween']));
        $this->assertNull($resolver->resolve(['season' => ['christmas']]));
    }

    public function test_resolver_returns_christmas_with_defaults(): void
    {
        $this->assertSame(
            ['season' => 'christmas', 'snow' => true, 'greeting' => true],
            (new SeasonalTheme)->resolve(['season' => 'christmas']),
        );

        $this->assertSame(
            ['season' => 'christmas', 'snow' => false, 'greeting' => true],
            (new SeasonalTheme)->resolve(['season' => 'christmas', 'snow' => false, 'greeting' => true]),
        );
    }

    public function test_resolver_turns_off_after_the_end_date_in_store_timezone(): void
    {
        config(['app.timezone' => 'Africa/Cairo']);
        $resolver = new SeasonalTheme;
        $config = ['season' => 'christmas', 'ends_on' => '2027-01-07'];

        // 23:30 Cairo on the end day is still on.
        $this->assertNotNull($resolver->resolve($config, CarbonImmutable::parse('2027-01-07 21:30:00', 'UTC')));
        // 00:30 Cairo the next day is off, although it is still Jan 7 in UTC.
        $this->assertNull($resolver->resolve($config, CarbonImmutable::parse('2027-01-07 22:30:00', 'UTC')));
        // A broken date is ignored instead of hiding the theme.
        $this->assertNotNull($resolver->resolve(['season' => 'christmas', 'ends_on' => 'not-a-date']));
    }

    public function test_bootstrap_exposes_the_active_season_and_null_when_off(): void
    {
        $this->getJson('/api/tenant/bootstrap')
            ->assertOk()
            ->assertJsonPath('settings.seasonal_theme', null);

        app(SettingsRepository::class)->set(SettingKey::SEASONAL_THEME, [
            'season' => 'christmas',
            'ends_on' => null,
            'snow' => false,
            'greeting' => true,
        ]);

        $this->getJson('/api/tenant/bootstrap')
            ->assertOk()
            ->assertJsonPath('settings.seasonal_theme.season', 'christmas')
            ->assertJsonPath('settings.seasonal_theme.snow', false)
            ->assertJsonPath('settings.seasonal_theme.greeting', true);
    }

    public function test_bootstrap_hides_an_expired_season(): void
    {
        app(SettingsRepository::class)->set(SettingKey::SEASONAL_THEME, [
            'season' => 'christmas',
            'ends_on' => now()->subDays(2)->toDateString(),
        ]);

        $this->getJson('/api/tenant/bootstrap')
            ->assertOk()
            ->assertJsonPath('settings.seasonal_theme', null);
    }

    public function test_admin_can_turn_christmas_on_from_the_settings_page(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        // Other tabs have required fields; fill them so only our section is under test.
        app(SettingsRepository::class)->setMultiple([
            PaymentSettingKey::PAYMOB_BASE_URL->value => 'https://accept.paymob.com',
            PaymentSettingKey::PAYMOB_PUBLIC_KEY->value => 'pk_test_123',
            PaymentSettingKey::PAYMOB_SECRET_KEY->value => 'sk_test_123',
            PaymentSettingKey::PAYMOB_INTEGRATION_IDS->value => '12345',
            PaymentSettingKey::PAYMOB_HMAC_SECRET->value => 'hmac_123',
            PaymentSettingKey::PAYMOB_CURRENCY->value => 'EGP',
            PaymentSettingKey::PAYMOB_MODE->value => 'test',
            SettingKey::MAIL_FROM_ADDRESS->value => 'test@example.com',
            SettingKey::MAIL_FROM_NAME->value => 'Restaurant',
            OrderSettingKey::ALLOW_MANUAL_ORDER_STATUS_UPDATE->value => 'false',
        ]);

        Livewire::test(Settings::class)
            ->assertSee('الثيم الموسمي')
            ->set('data.seasonal_theme.season', 'christmas')
            ->set('data.seasonal_theme.ends_on', '2027-01-07')
            ->set('data.seasonal_theme.snow', true)
            ->set('data.seasonal_theme.greeting', false)
            ->call('save')
            ->assertHasNoErrors();

        $saved = app(SettingsRepository::class)->get(SettingKey::SEASONAL_THEME);
        $this->assertIsArray($saved);
        $this->assertSame('christmas', $saved['season']);
        $this->assertSame('2027-01-07', $saved['ends_on']);
        $this->assertTrue($saved['snow']);
        $this->assertFalse($saved['greeting']);
    }
}
