<?php

declare(strict_types=1);

use App\Core\Contracts\SettingsRepository;
use App\Models\User;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\PosIntegration\src\DTOs\PosIntegrationConfig;
use App\Plugins\PosIntegration\src\Services\POS\Contracts\PosMasterClient;
use App\Plugins\PosIntegration\src\Settings\PosSettingKey;
use App\Plugins\StoreSettings\src\Filament\Pages\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

function setSetting(PosSettingKey $key, mixed $value): void
{
    app(SettingsRepository::class)->set($key, $value);
    app()->forgetInstance(PosIntegrationConfig::class);
}

function runSourceBranchMigration(): void
{
    $migration = require app_path('Plugins/PosIntegration/database/migrations/tenant/2026_12_08_000004_select_products_source_branch.php');
    $migration->up();
}

function storedSourceBranch(): ?string
{
    $value = DB::table('settings')->where('key', 'products_source_branch_id')->value('value');

    return $value === null ? null : (string) $value;
}

describe('master client with a products source branch', function (): void {
    it('uses the chosen branch link and POS key', function (): void {
        $branch = Branch::factory()->create(['link' => 'https://source.example.com/', 'pos_api_key' => 'branch-key']);
        setSetting(PosSettingKey::PRODUCTS_REPO_LINK, 'https://legacy.example.com');
        setSetting(PosSettingKey::PRODUCTS_REPO_API_KEY, 'legacy-key');
        setSetting(PosSettingKey::PRODUCTS_SOURCE_BRANCH_ID, $branch->id);
        Http::fake(['*' => Http::response([])]);

        app(PosMasterClient::class)->getAllProductReferences();

        Http::assertSent(fn ($r) => $r->url() === 'https://source.example.com/api/all-products-refs-master'
            && $r->header('X-Api-Key') === ['branch-key']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'legacy.example.com'));
        expect(app(PosIntegrationConfig::class)->sourceBranchId)->toBe($branch->id);
    });

    it('falls back to the legacy link and key when no branch is chosen', function (): void {
        setSetting(PosSettingKey::PRODUCTS_REPO_LINK, 'https://legacy.example.com');
        setSetting(PosSettingKey::PRODUCTS_REPO_API_KEY, 'legacy-key');
        Http::fake(['*' => Http::response([])]);

        app(PosMasterClient::class)->getAllProductPrices();

        Http::assertSent(fn ($r) => $r->url() === 'https://legacy.example.com/api/all-products-prices-master'
            && $r->header('X-Api-Key') === ['legacy-key']);
        expect(app(PosIntegrationConfig::class)->sourceBranchId)->toBeNull();
    });

    it('falls back to the legacy setting when the chosen branch has no link', function (): void {
        $branch = Branch::factory()->create(['link' => '', 'pos_api_key' => null]);
        setSetting(PosSettingKey::PRODUCTS_REPO_LINK, 'https://legacy.example.com');
        setSetting(PosSettingKey::PRODUCTS_SOURCE_BRANCH_ID, $branch->id);

        expect(app(PosIntegrationConfig::class)->masterRepoUrl)->toBe('https://legacy.example.com')
            ->and(app(PosIntegrationConfig::class)->sourceBranchId)->toBeNull();
    });
});

describe('settings section', function (): void {
    beforeEach(function (): void {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    });

    it('shows the branch select and the legacy fields only while no branch is chosen', function (): void {
        $branch = Branch::factory()->create(['name' => 'فرع المصدر']);

        livewire(Settings::class)
            ->assertSee('فرع مصدر المنتجات')
            ->assertSee('إعداد قديم: اختر فرع مصدر المنتجات بدلاً منه')
            ->assertFormFieldExists(PosSettingKey::PRODUCTS_REPO_LINK->value)
            ->set('data.'.PosSettingKey::PRODUCTS_SOURCE_BRANCH_ID->value, $branch->id)
            ->assertFormFieldIsHidden(PosSettingKey::PRODUCTS_REPO_LINK->value)
            ->assertFormFieldIsHidden(PosSettingKey::PRODUCTS_REPO_API_KEY->value);
    });

    it('saves the chosen source branch', function (): void {
        $branch = Branch::factory()->create();

        livewire(Settings::class)
            ->fillForm([
                PosSettingKey::PRODUCTS_SOURCE_BRANCH_ID->value => $branch->id,
                // Required by other sections of the same form.
                'paymob_public_key' => 'pk',
                'paymob_secret_key' => 'sk',
                'paymob_integration_ids' => '1',
                'paymob_hmac_secret' => 'hm',
                'mail_from_address' => 'shop@example.com',
                'mail_from_name' => 'Shop',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        expect(storedSourceBranch())->toBe((string) $branch->id);
    });
});

describe('source branch migration', function (): void {
    it('selects the one branch whose link equals the legacy link', function (): void {
        $match = Branch::factory()->create(['link' => 'https://POS.Example.com/']);
        Branch::factory()->create(['link' => 'https://other.example.com']);
        setSetting(PosSettingKey::PRODUCTS_REPO_LINK, ' https://pos.example.com ');

        runSourceBranchMigration();

        expect(storedSourceBranch())->toBe((string) $match->id)
            ->and(app(SettingsRepository::class)->get(PosSettingKey::PRODUCTS_REPO_LINK))->toBe(' https://pos.example.com ');
    });

    it('does nothing when no branch matches', function (): void {
        Branch::factory()->create(['link' => 'https://other.example.com']);
        setSetting(PosSettingKey::PRODUCTS_REPO_LINK, 'https://pos.example.com');

        runSourceBranchMigration();

        expect(storedSourceBranch())->toBeNull();
    });

    it('does nothing when two branches match', function (): void {
        Branch::factory()->create(['link' => 'https://pos.example.com']);
        Branch::factory()->create(['link' => 'https://pos.example.com/']);
        setSetting(PosSettingKey::PRODUCTS_REPO_LINK, 'https://pos.example.com');

        runSourceBranchMigration();

        expect(storedSourceBranch())->toBeNull();
    });

    it('does nothing without a legacy link', function (): void {
        Branch::factory()->create(['link' => 'https://pos.example.com']);

        runSourceBranchMigration();

        expect(storedSourceBranch())->toBeNull();
    });

    it('keeps a source branch that is already chosen', function (): void {
        $chosen = Branch::factory()->create(['link' => 'https://chosen.example.com']);
        Branch::factory()->create(['link' => 'https://pos.example.com']);
        setSetting(PosSettingKey::PRODUCTS_REPO_LINK, 'https://pos.example.com');
        setSetting(PosSettingKey::PRODUCTS_SOURCE_BRANCH_ID, $chosen->id);

        runSourceBranchMigration();

        expect(storedSourceBranch())->toBe((string) $chosen->id);
    });
});
