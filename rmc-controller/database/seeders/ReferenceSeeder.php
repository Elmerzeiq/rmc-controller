<?php
namespace Database\Seeders;
use Illuminate\Database\Seeder;
use App\Models\Warehouse;
class ReferenceSeeder extends Seeder {
 public function run(): void { foreach(['WH1'=>'Warehouse 1','WH2'=>'Warehouse 2'] as $code=>$name)Warehouse::firstOrCreate(['warehouse_code'=>$code],['warehouse_name'=>$name,'is_active'=>true]); }
}

