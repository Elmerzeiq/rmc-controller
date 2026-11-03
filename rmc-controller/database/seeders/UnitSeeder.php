<?php

namespace Database\Seeders;

use App\Models\Unit;
use Illuminate\Database\Seeder;

class UnitSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['PCS' => 'Pieces', 'KG' => 'Kilogram', 'M' => 'Meter', 'L' => 'Liter', 'SET' => 'Set'] as $code => $name) {
            Unit::firstOrCreate(['code' => $code], ['name' => $name, 'is_active' => true]);
        }
    }
}
