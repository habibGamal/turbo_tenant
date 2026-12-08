<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Plugins\PosIntegration\src\Enums\PosLinkType;
use App\Plugins\PosIntegration\src\Models\PosLink;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PosLink>
 */
final class PosLinkFactory extends Factory
{
    protected $model = PosLink::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'linkable_type' => PosLinkType::Product->value,
            'linkable_id' => fake()->unique()->numberBetween(1, 1_000_000),
            'branch_id' => null,
            'pos_item_id' => fake()->uuid(),
        ];
    }

    public function forTarget(PosLinkType|string $type, int $id): static
    {
        return $this->state(fn (): array => [
            'linkable_type' => $type instanceof PosLinkType ? $type->value : $type,
            'linkable_id' => $id,
        ]);
    }

    public function forBranch(?int $branchId): static
    {
        return $this->state(fn (): array => ['branch_id' => $branchId]);
    }
}
