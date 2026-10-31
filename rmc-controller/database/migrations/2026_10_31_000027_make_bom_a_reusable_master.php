<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
 public function up(): void {
  Schema::create('bom_master_state', function (Blueprint $table) {
   $table->unsignedInteger('id')->primary();
   $table->unsignedBigInteger('revision')->default(0);
  });
  DB::table('bom_master_state')->insert(['id'=>1,'revision'=>0]);
  Schema::table('bom_items', function (Blueprint $table) {
   $table->boolean('is_current')->default(false)->index();
   $table->unsignedBigInteger('planning_cycle_id')->nullable()->change();
  });
  Schema::table('import_batches', function (Blueprint $table) {
   $table->date('base_month')->nullable()->change();
   $table->date('end_month')->nullable()->change();
   $table->unsignedBigInteger('bom_revision')->nullable();
  });

  // Promote one complete latest monthly dataset; never combine historical versions.
  $period=DB::table('bom_period_values as v')
   ->join('bom_items as b','b.id','=','v.bom_item_id')
   ->join('planning_periods as p','p.id','=','v.planning_period_id')
   ->whereNull('v.superseded_at')->orderByDesc('p.month')->orderByDesc('p.planning_cycle_id')
   ->value('p.id');
  if($period) {
   $items=DB::table('bom_items as b')->join('bom_period_values as v','b.id','=','v.bom_item_id')
    ->where('v.planning_period_id',$period)->whereNull('v.superseded_at')->orderByDesc('b.id')->select('b.*')->get();
   $seen=[];
   foreach($items as $item) {
    $key=json_encode([$item->part_fg_id,$item->material_id,$item->source,$item->supplier_id]);
    if(isset($seen[$key]))continue;
    $seen[$key]=true;
    DB::table('bom_items')->where('id',$item->id)->update(['is_current'=>true]);
   }
  }
  DB::table('planning_cycles')->increment('revision');
 }

 public function down(): void {
  // Legacy nullable links remain nullable: new global records have no cycle/month.
  Schema::table('bom_items',fn(Blueprint $table)=>$table->dropColumn('is_current'));
  Schema::table('import_batches',fn(Blueprint $table)=>$table->dropColumn('bom_revision'));
  Schema::dropIfExists('bom_master_state');
 }
};
