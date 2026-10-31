<?php
namespace App\Services;
use App\Models\{PlanningCycle,SalesOrderQuantity,BomItem,ForecastMarketing};
use Illuminate\Validation\ValidationException;
class MaterialRequirementService {
 public function calculate(PlanningCycle $cycle,string $source,string $basis='SO'): array {
  if(!in_array($basis,['SO','MARKETING'],true))throw ValidationException::withMessages(['basis'=>'Pilih SO atau Forecast Marketing sebagai demand. BOM adalah master komposisi material.']);
  $periods=$cycle->periods()->orderBy('month')->get();$requirements=[];$issues=[];$quantities=[];$coverage=[];$fgCodes=[];
  $demand=$basis==='SO'
   ?SalesOrderQuantity::current()->with('row.partFg')->whereHas('row',fn($q)=>$q->where('planning_cycle_id',$cycle->id))->get()
   :ForecastMarketing::current()->with('partFg')->where('planning_cycle_id',$cycle->id)->get();
  foreach($demand as $value) {
   $fg=$basis==='SO'?$value->row->part_fg_id:$value->part_fg_id;$p=$value->planning_period_id;
   $fgCodes[$fg]=$basis==='SO'?$value->row->erp_no:$value->partFg->part_no_fg_erp;
   $quantities[$p][$fg]=bcadd($quantities[$p][$fg]??'0',$value->quantity,6);$coverage[$p]=true;
  }
  $bom=BomItem::currentMaster()->with(['material','partFg','supplier'])->get();
  $byFg=$bom->groupBy('part_fg_id');$materials=[];
  foreach($bom->where('source',$source) as $item)if(isset($fgCodes[$item->part_fg_id]))$materials[$item->material_id]=$item->material;
  if($bom->isEmpty())$issues[]=['severity'=>'error','period'=>null,'message'=>'Master BOM aktif belum tersedia. Import BOM terlebih dahulu.'];
  foreach($periods as $period) {
   $p=$period->id;$month=$period->month->format('Y-m-d');$units=[];
   if(!isset($coverage[$p])) {
    $issues[]=['severity'=>'error','period'=>$month,'message'=>"Data $basis bulan ini belum tersedia."];
    continue;
   }
   foreach($materials as $id=>$material)$requirements[$p][$id]='0.000000';
   foreach($quantities[$p]??[] as $fg=>$quantity) {
    $items=$byFg->get($fg,collect());
    if($items->isEmpty()) {
     $issues[]=['severity'=>'error','period'=>$month,'message'=>"$basis FG {$fgCodes[$fg]} tidak memiliki master BOM aktif."];
     continue;
    }
    foreach($items->where('source',$source) as $item) {
     if(!$item->material->is_active||!$item->partFg->is_active)$issues[]=['severity'=>'error','period'=>$month,'message'=>"Master nonaktif: FG $item->part_no_fg_erp / material $item->part_no_erp."];
     if($item->material->unit_raw!==null && $item->unit_raw!==$item->material->unit_raw)$issues[]=['severity'=>'error','period'=>$month,'message'=>"UNIT BOM $item->unit_raw berbeda dari UNIT master {$item->material->unit_raw} pada material $item->part_no_erp."];
     $units[$item->material_id][$item->unit_raw??'']=true;
     $requirements[$p][$item->material_id]=bcadd($requirements[$p][$item->material_id]??'0',bcmul($quantity,$item->use,6),6);
    }
   }
   foreach($units as $id=>$set)if(count($set)>1)$issues[]=['severity'=>'error','period'=>$month,'message'=>'Satuan BOM berbeda untuk material '.$materials[$id]->part_no_erp.'. Konversi otomatis tidak diterapkan.'];
  }
  return ['requirements'=>$requirements,'issues'=>$issues,'materials'=>collect($materials)->sortBy('part_no_erp'),'periods'=>$periods];
 }
}
