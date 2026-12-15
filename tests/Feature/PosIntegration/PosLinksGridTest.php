<?php

declare(strict_types=1);

use App\Models\User;
use App\Plugins\CatalogProducts\src\Filament\Resources\ExtraOptions\Pages\CreateExtraOption;
use App\Plugins\CatalogProducts\src\Filament\Resources\ExtraOptions\Pages\EditExtraOption;
use App\Plugins\CatalogProducts\src\Filament\Resources\Products\Pages\CreateProduct;
use App\Plugins\CatalogProducts\src\Filament\Resources\Products\Pages\EditProduct;
use App\Plugins\CatalogProducts\src\Filament\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Plugins\CatalogProducts\src\Models\Category;
use App\Plugins\CatalogProducts\src\Models\ExtraOption;
use App\Plugins\CatalogProducts\src\Models\ExtraOptionItem;
use App\Plugins\CatalogProducts\src\Models\Product;
use App\Plugins\CatalogProducts\src\Models\ProductVariant;
use App\Plugins\ComboPackages\src\Filament\Resources\Packages\Pages\EditPackage;
use App\Plugins\ComboPackages\src\Models\Package;
use App\Plugins\ComboPackages\src\Models\PackageGroup;
use App\Plugins\ComboPackages\src\Models\PackageItem;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\PosIntegration\src\Enums\PosLinkType;
use App\Plugins\PosIntegration\src\Filament\Components\PosLinksGrid;
use App\Plugins\PosIntegration\src\Models\PosLink;
use App\Plugins\PosIntegration\src\Services\PosCatalogOptions;
use App\Plugins\PosIntegration\src\Services\PosLinkRepository;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Cache::flush();
    Storage::fake('public');
    app(PosCatalogOptions::class)->flush();
    $this->actingAs(User::factory()->create(['is_admin' => true]));

    $this->maadi = Branch::factory()->create(['name' => 'المعادي', 'link' => 'https://maadi.example.com', 'pos_api_key' => 'key-maadi', 'is_active' => true]);
    $this->zayed = Branch::factory()->create(['name' => 'زايد', 'link' => 'https://zayed.example.com/', 'pos_api_key' => 'key-zayed', 'is_active' => true]);
    $this->closed = Branch::factory()->create(['name' => 'مغلق', 'link' => 'https://closed.example.com', 'is_active' => false]);

    $this->category = Category::factory()->create();
});

function fakePosCatalogs(): void
{
    $catalog = fn (string $name, string $ref): array => [
        ['id' => 1, 'name' => 'فئة', 'products' => [['id' => 1, 'name' => $name, 'productRef' => $ref, 'type' => 'product']]],
    ];

    Http::fake([
        'https://maadi.example.com/api/all-products-refs-master' => Http::response($catalog('برجر المعادي', 'M-1')),
        'https://zayed.example.com/api/all-products-refs-master' => Http::response($catalog('برجر زايد', 'Z-1')),
        'https://source.example.com/api/all-products-refs-master' => Http::response($catalog('برجر المصدر', 'S-1')),
    ]);
}

function sourceBranch(): Branch
{
    $branch = Branch::factory()->create(['name' => 'المصدر', 'link' => 'https://source.example.com', 'pos_api_key' => 'key-source', 'is_active' => true]);
    app(App\Core\Contracts\SettingsRepository::class)->set(App\Plugins\PosIntegration\src\Settings\PosSettingKey::PRODUCTS_SOURCE_BRANCH_ID, $branch->id);
    app()->forgetInstance(App\Plugins\PosIntegration\src\DTOs\PosIntegrationConfig::class);

    return $branch;
}

function links(PosLinkType $type, int $id): array
{
    return PosLink::query()
        ->where('linkable_type', $type->value)
        ->where('linkable_id', $id)
        ->orderBy('id')
        ->get()
        ->mapWithKeys(fn (PosLink $l): array => [($l->branch_id ?? 'all') => $l->pos_item_id])
        ->all();
}

describe('options per row', function (): void {
    it('reads each branch from its own POS with its own key and the all-branches row from the source branch', function (): void {
        fakePosCatalogs();
        sourceBranch();

        $options = app(PosCatalogOptions::class);

        expect($options->forSource()['options'])->toBe(['S-1' => 'برجر المصدر · S-1'])
            ->and($options->forBranch($this->maadi)['options'])->toBe(['M-1' => 'برجر المعادي · M-1'])
            ->and($options->forBranch($this->zayed)['options'])->toBe(['Z-1' => 'برجر زايد · Z-1']);

        Http::assertSent(fn ($r) => $r->url() === 'https://maadi.example.com/api/all-products-refs-master' && $r->header('X-Api-Key') === ['key-maadi']);
        Http::assertSent(fn ($r) => $r->url() === 'https://zayed.example.com/api/all-products-refs-master' && $r->header('X-Api-Key') === ['key-zayed']);
        Http::assertSent(fn ($r) => $r->url() === 'https://source.example.com/api/all-products-refs-master' && $r->header('X-Api-Key') === ['key-source']);
    });

    it('caches each catalog so repeated reads hit the POS once', function (): void {
        fakePosCatalogs();

        app(PosCatalogOptions::class)->forBranch($this->maadi);
        app(PosCatalogOptions::class)->flush();
        app(PosCatalogOptions::class)->forBranch($this->maadi);

        Http::assertSentCount(1);
    });

    it('marks an unreachable POS and does not throw', function (): void {
        Http::fake(['https://maadi.example.com/*' => Http::response('boom', 500), 'https://zayed.example.com/*' => Http::response(['x'], 200)]);

        $maadi = app(PosCatalogOptions::class)->forBranch($this->maadi);

        expect($maadi)->toBe(['options' => [], 'reachable' => false]);
    });

    it('treats a branch without a link as unreachable', function (): void {
        $branch = Branch::factory()->create(['link' => '', 'is_active' => true]);

        expect(app(PosCatalogOptions::class)->forBranch($branch)['reachable'])->toBeFalse();
    });
});

describe('product form', function (): void {
    it('shows an all-branches row and one row per active branch, not inactive ones', function (): void {
        fakePosCatalogs();
        $product = Product::factory()->create(['category_id' => $this->category->id]);

        livewire(EditProduct::class, ['record' => $product->id])
            ->assertOk()
            ->assertSee('كل الفروع')
            ->assertSee('المعادي')
            ->assertSee('زايد')
            ->assertDontSee('مغلق')
            ->assertSee('اتركه فارغاً لاستخدام ربط كل الفروع');
    });

    it('loads the existing links into their rows', function (): void {
        fakePosCatalogs();
        $product = Product::factory()->create(['category_id' => $this->category->id]);
        $repo = app(PosLinkRepository::class);
        $repo->set(PosLinkType::Product, $product->id, null, 'ALL-REF');
        $repo->set(PosLinkType::Product, $product->id, $this->maadi->id, 'M-1');

        livewire(EditProduct::class, ['record' => $product->id])
            ->assertSchemaStateSet(['pos_links' => [
                'all' => 'ALL-REF',
                'branch_'.$this->maadi->id => 'M-1',
                'branch_'.$this->zayed->id => null,
            ]]);
    });

    it('creates, updates and deletes the right rows on edit', function (): void {
        fakePosCatalogs();
        $product = Product::factory()->create(['category_id' => $this->category->id]);
        $other = Product::factory()->create(['category_id' => $this->category->id]);
        $repo = app(PosLinkRepository::class);
        $repo->set(PosLinkType::Product, $product->id, null, 'OLD-ALL');
        $repo->set(PosLinkType::Product, $product->id, $this->maadi->id, 'OLD-M');
        $repo->set(PosLinkType::Product, $other->id, null, 'UNTOUCHED');
        // A link of an inactive branch is not shown and must survive a save.
        $repo->set(PosLinkType::Product, $product->id, $this->closed->id, 'CLOSED-REF');

        livewire(EditProduct::class, ['record' => $product->id])
            ->fillForm([
                'image' => UploadedFile::fake()->image('p.png'),
                'pos_links' => [
                    'all' => 'NEW-ALL',
                    'branch_'.$this->maadi->id => null,
                    'branch_'.$this->zayed->id => 'Z-1',
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        expect(links(PosLinkType::Product, $product->id))->toBe([
            'all' => 'NEW-ALL',
            $this->closed->id => 'CLOSED-REF',
            $this->zayed->id => 'Z-1',
        ])->and(links(PosLinkType::Product, $other->id))->toBe(['all' => 'UNTOUCHED']);
    });

    it('saves links when the product is created', function (): void {
        fakePosCatalogs();

        livewire(CreateProduct::class)
            ->fillForm([
                'name' => 'منتج جديد',
                'category_id' => $this->category->id,
                'base_price' => 50,
                'image' => UploadedFile::fake()->image('p.png'),
                'pos_links' => ['all' => 'NEW-ALL', 'branch_'.$this->zayed->id => 'Z-1'],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $product = Product::query()->where('name', 'منتج جديد')->firstOrFail();

        expect(links(PosLinkType::Product, $product->id))->toBe(['all' => 'NEW-ALL', $this->zayed->id => 'Z-1']);
    });

    it('does not break when a branch POS is unreachable and offers the typed ref', function (): void {
        Http::fake([
            'https://maadi.example.com/*' => Http::response('down', 503),
            'https://zayed.example.com/*' => Http::response([]),
        ]);
        $product = Product::factory()->create(['category_id' => $this->category->id]);
        app(PosLinkRepository::class)->set(PosLinkType::Product, $product->id, $this->maadi->id, 'SAVED-REF');

        livewire(EditProduct::class, ['record' => $product->id])
            ->assertOk()
            ->assertSee('تعذر الاتصال بنقطة بيع هذا الفرع؛ يمكنك كتابة الرقم يدوياً')
            ->assertSchemaStateSet(['pos_links' => ['all' => null, 'branch_'.$this->maadi->id => 'SAVED-REF', 'branch_'.$this->zayed->id => null]]);

        $grid = PosLinksGrid::forType(PosLinkType::Product);
        $select = collect($grid->rows())->first(fn ($c) => $c->getName() === 'branch_'.$this->maadi->id);

        expect($select->getSearchResults('TYPED-9'))->toBe(['TYPED-9' => 'استخدام الرقم: TYPED-9']);
    });

    it('keeps the saved ref visible when the POS does not list it', function (): void {
        fakePosCatalogs();
        $product = Product::factory()->create(['category_id' => $this->category->id]);
        app(PosLinkRepository::class)->set(PosLinkType::Product, $product->id, $this->maadi->id, 'GONE-REF');

        livewire(EditProduct::class, ['record' => $product->id])
            ->assertOk()
            ->assertSee('GONE-REF');
    });
});

describe('variant modal', function (): void {
    it('creates the variant and its links from the create modal', function (): void {
        fakePosCatalogs();
        $product = Product::factory()->create(['category_id' => $this->category->id]);

        livewire(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
            ->callTableAction('create', data: [
                'name' => 'كبير',
                'is_available' => true,
                'sort_order' => 1,
                'pos_links' => ['all' => 'V-ALL', 'branch_'.$this->maadi->id => 'M-1'],
            ])
            ->assertHasNoTableActionErrors();

        $variant = ProductVariant::query()->where('name', 'كبير')->firstOrFail();

        expect(links(PosLinkType::Variant, $variant->id))->toBe(['all' => 'V-ALL', $this->maadi->id => 'M-1']);
    });

    it('loads and updates the links from the edit modal', function (): void {
        fakePosCatalogs();
        $product = Product::factory()->create(['category_id' => $this->category->id]);
        $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'name' => 'وسط']);
        app(PosLinkRepository::class)->set(PosLinkType::Variant, $variant->id, null, 'V-OLD');

        livewire(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
            ->mountTableAction('edit', $variant)
            ->assertTableActionDataSet(['pos_links' => ['all' => 'V-OLD', 'branch_'.$this->maadi->id => null, 'branch_'.$this->zayed->id => null]])
            ->setTableActionData(['pos_links' => ['all' => null, 'branch_'.$this->zayed->id => 'Z-1']])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        expect(links(PosLinkType::Variant, $variant->id))->toBe([$this->zayed->id => 'Z-1']);
    });
});

describe('add-on items', function (): void {
    it('saves item links on create and edit, only for pos_item type', function (): void {
        fakePosCatalogs();

        $page = livewire(CreateExtraOption::class);
        $defaultKey = array_key_first($page->get('data.items'));

        $page
            ->fillForm([
                'name' => 'إضافات',
                'items' => [$defaultKey => [
                    'name' => 'جبنة',
                    'price' => 5,
                    'pos_mapping_type' => 'pos_item',
                    'pos_links' => ['all' => 'E-ALL', 'branch_'.$this->maadi->id => 'M-1'],
                ], 'note' => [
                    'name' => 'ملاحظة',
                    'price' => 0,
                    'pos_mapping_type' => 'notes',
                    'pos_links' => ['all' => 'IGNORED'],
                ]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $extra = ExtraOption::query()->where('name', 'إضافات')->firstOrFail();
        $cheese = ExtraOptionItem::query()->where('extra_option_id', $extra->id)->where('name', 'جبنة')->firstOrFail();
        $note = ExtraOptionItem::query()->where('extra_option_id', $extra->id)->where('name', 'ملاحظة')->firstOrFail();

        expect(links(PosLinkType::ExtraItem, $cheese->id))->toBe(['all' => 'E-ALL', $this->maadi->id => 'M-1'])
            ->and(links(PosLinkType::ExtraItem, $note->id))->toBe([]);

        $page = livewire(EditExtraOption::class, ['record' => $extra->id]);
        $state = $page->get('data.items');
        $key = collect($state)->search(fn ($item) => $item['name'] === 'جبنة');

        expect($state[$key]['pos_links']['all'])->toBe('E-ALL');

        $page->set('data.items.'.$key.'.pos_links.all', null)
            ->set('data.items.'.$key.'.pos_links.branch_'.$this->zayed->id, 'Z-1')
            ->call('save')
            ->assertHasNoFormErrors();

        expect(links(PosLinkType::ExtraItem, $cheese->id))->toBe([$this->maadi->id => 'M-1', $this->zayed->id => 'Z-1']);
    });
});

describe('package form', function (): void {
    it('loads and saves the package links from the edit page', function (): void {
        fakePosCatalogs();
        $package = Package::factory()->create(['price' => 100.00, 'original_price' => 150.00, 'gradient' => 'from-orange-500/20 via-red-500/10 to-pink-500/20', 'icon' => 'gift']);
        $group = PackageGroup::create(['package_id' => $package->id, 'name' => 'G', 'selection_type' => 'all', 'sort_order' => 0]);
        PackageItem::create([
            'package_group_id' => $group->id,
            'product_id' => Product::factory()->create(['category_id' => $this->category->id])->id,
            'quantity' => 1,
            'sort_order' => 0,
        ]);
        app(PosLinkRepository::class)->set(PosLinkType::Package, $package->id, null, 'PKG-OLD');

        livewire(EditPackage::class, ['record' => $package->getRouteKey()])
            ->assertSchemaStateSet(['pos_links' => ['all' => 'PKG-OLD', 'branch_'.$this->maadi->id => null, 'branch_'.$this->zayed->id => null]])
            ->fillForm(['pos_links' => ['all' => null, 'branch_'.$this->maadi->id => 'M-1']])
            ->call('save')
            ->assertHasNoFormErrors();

        expect(links(PosLinkType::Package, $package->id))->toBe([$this->maadi->id => 'M-1']);
    });
});
