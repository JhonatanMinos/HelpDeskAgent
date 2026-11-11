<?php

namespace Database\Factories;

use App\Enums\EmailAccountStatus;
use App\Enums\EmailAccountType;
use App\Models\EmailAccount;
use App\Models\Team;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmailAccount>
 */
class EmailAccountFactory extends Factory
{
    protected $model = EmailAccount::class;

    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'employee_id' => null,
            'address' => fake()->unique()->safeEmail(),
            'type' => EmailAccountType::Corporate,
            'status' => EmailAccountStatus::Active,
            'notes' => null,
        ];
    }
}
