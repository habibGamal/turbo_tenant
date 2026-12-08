<?php

declare(strict_types=1);

use App\Core\Plugins\Contracts\FormComponentContributor;
use App\Core\Plugins\Services\PluginContributions;
use App\Models\User;
use App\Plugins\ComboPackages\src\Models\Package;
use App\Plugins\LocationsDelivery\src\Models\Branch;
use App\Plugins\PosIntegration\src\Enums\PosLinkType;
use App\Plugins\PosIntegration\src\Filament\Components\PosLinksGrid;
use App\Plugins\PosIntegration\src\Filament\Contributors\PosPackageMappingFormContributor;
use App\Plugins\PosIntegration\src\Models\PosLink;
use App\Plugins\PosIntegration\src\Services\PosCatalogOptions;
use App\Plugins\PosIntegration\src\Services\PosLinkRepository;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Component;

beforeEach(function () {
    Cache::flush();
    app(PosCatalogOptions::class)->flush();
    Http::fake(['*' => Http::response([])]);
    $this->actingAs(User::factory()->create(['is_admin' => true]));
});

function packageGrid(Package $record): PosLinksGrid
{
    $livewire = new class extends Component implements HasSchemas
    {
        use InteractsWithSchemas;

        public ?array $data = [];
    };

    $schema = Schema::make($livewire)->statePath('data');
    $schema->record($record);

    $section = (new PosPackageMappingFormContributor())->components()[0];
    $section->container($schema);

    /** @var PosLinksGrid $grid */
    $grid = $section->getChildComponents()[0];

    return $grid;
}

describe('PosPackageMappingFormContributor', function () {
    it('implements FormComponentContributor and is tagged in service provider', function () {
        $contributor = app(PosPackageMappingFormContributor::class);
        expect($contributor)->toBeInstanceOf(FormComponentContributor::class)
            ->and($contributor->pluginId())->toBe('pos-integration');

        $active = app(PluginContributions::class)->active('admin.form.combo-packages.package');
        $classes = array_map(fn ($c) => get_class($c), $active);
        expect($classes)->toContain(PosPackageMappingFormContributor::class);
    });

    it('renders the branch grid, not dehydrated', function () {
        $grid = packageGrid(Package::factory()->create());

        expect($grid)->toBeInstanceOf(PosLinksGrid::class)
            ->and($grid->getStatePath(false))->toBe('pos_links')
            ->and($grid->isDehydrated())->toBeFalse();
    });

    it('hydrates the existing package links into their rows', function () {
        $package = Package::factory()->create();
        $branch = Branch::factory()->create(['is_active' => true]);
        $repo = app(PosLinkRepository::class);
        $repo->set(PosLinkType::Package, $package->id, $branch->id, 'POS-HYDRATE-1');
        $repo->set(PosLinkType::Package, $package->id, null, 'POS-HYDRATE-ALL');

        $grid = packageGrid($package);
        $grid->callAfterStateHydrated();

        expect($grid->getRawState())->toBe([
            'all' => 'POS-HYDRATE-ALL',
            'branch_'.$branch->id => 'POS-HYDRATE-1',
        ]);
    });

    it('saves the rows: creates, updates and deletes the package links only', function () {
        $package = Package::factory()->create();
        $other = Package::factory()->create();
        $branch1 = Branch::factory()->create(['is_active' => true]);
        $branch2 = Branch::factory()->create(['is_active' => true]);
        $repo = app(PosLinkRepository::class);
        $repo->set(PosLinkType::Package, $package->id, $branch1->id, 'POS-OLD');
        $repo->set(PosLinkType::Package, $package->id, null, 'POS-OLD-ALL');
        $repo->set(PosLinkType::Package, $other->id, null, 'UNTOUCHED');

        $grid = packageGrid($package);
        $grid->state([
            'all' => 'POS-NEW-GLOBAL',
            'branch_'.$branch1->id => null,
            'branch_'.$branch2->id => 'POS-NEW-2',
        ]);
        $grid->saveRelationships();

        $rows = PosLink::where('linkable_type', 'package')->where('linkable_id', $package->id)->get();

        expect($rows->mapWithKeys(fn (PosLink $l): array => [($l->branch_id ?? 'all') => $l->pos_item_id])->all())
            ->toBe(['all' => 'POS-NEW-GLOBAL', $branch2->id => 'POS-NEW-2'])
            ->and($repo->resolveRef(PosLinkType::Package, $other->id, null))->toBe('UNTOUCHED');
    });
});
