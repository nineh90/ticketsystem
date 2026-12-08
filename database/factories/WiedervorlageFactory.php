<?php

namespace Database\Factories;

use App\Models\Customer;
use App\Models\Wiedervorlage;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Wiedervorlage> */
class WiedervorlageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'datum' => today()->addDays(fake()->numberBetween(1, 30)),
            'notiz' => fake()->sentence(4),
        ];
    }
}
