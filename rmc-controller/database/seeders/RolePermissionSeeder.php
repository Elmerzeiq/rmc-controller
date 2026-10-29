<?php
namespace Database\Seeders;
use Illuminate\Database\Seeder;
use App\Models\{Role,Permission};
class RolePermissionSeeder extends Seeder {
 public function run(): void {
  $labels=['dashboard.view'=>'Lihat dashboard','master.view'=>'Lihat master','master.manage'=>'Kelola master','import.view'=>'Lihat data & riwayat impor','import.manage'=>'Preview, revisi & commit impor','planning.view'=>'Lihat siklus','planning.manage'=>'Kelola siklus','calculation.view'=>'Lihat kalkulasi','calculation.manage'=>'Input & jalankan kalkulasi','forecast.view'=>'Lihat forecast','forecast.manage'=>'Kelola forecast','report.view'=>'Lihat & ekspor laporan','audit.view'=>'Lihat audit log'];
  foreach($labels as $key=>$label)Permission::firstOrCreate(['name'=>$key],['label'=>$label]);
  $view=array_keys(array_filter($labels,fn($v,$k)=>str_ends_with($k,'.view')&&$k!=='audit.view',ARRAY_FILTER_USE_BOTH));
  foreach(['Admin'=>array_keys($labels),'Staff RMC'=>array_keys(array_filter($labels,fn($v,$k)=>$k!=='audit.view',ARRAY_FILTER_USE_BOTH)),'Viewer'=>$view] as $name=>$permissions) {
   $role=Role::firstOrCreate(['name'=>$name],['is_system'=>true]);
   // Preserve deliberate permission edits after the initial seed.
   if(!$role->permissions()->exists())$role->permissions()->sync(Permission::whereIn('name',$permissions)->pluck('id'));
  }
 }
}

