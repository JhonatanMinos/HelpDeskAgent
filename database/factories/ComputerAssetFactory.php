<?php

namespace Database\Factories;

use App\Enums\ComputerAssetStatus;
use App\Enums\ComputerAssetType;
use App\Models\ComputerAsset;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ComputerAsset>
 */
class ComputerAssetFactory extends Factory
{
    protected $model = ComputerAsset::class;

    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'store_id' => null,
            'assigned_employee_id' => null,
            'type' => ComputerAssetType::Laptop,
            'status' => ComputerAssetStatus::Available,
            'brand' => fake()->word(),
            'model' => fake()->words(2, true),
            'serial_number' => fake()->unique()->bothify('SN-####-????'),
            'purchased_at' => null,
            'notes' => null,
        ];
    }
}
