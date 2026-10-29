<?php
namespace App\Services;
use App\Models\{PlanningCycle,SalesOrderQuantity,BomPeriodValue,ForecastMarketing};
class MaterialRequirementService {
 public function calculate(PlanningCycle $cycle,string $source,string $basis='SO'): array {
  $periods=$cycle->periods()->orderBy('month')->get(); $requirements=[];$issues=[];$coverage=[];$fgQuantities=[];$soFg=[];
  $so=SalesOrderQuantity::current()->with(['row.partFg','period'])->whereHas('row',fn($q)=>$q->where('planning_cycle_id',$cycle->id))->get();
  foreach($so as $q) {
   $p=$q->planning_period_id;$fg=$q->row->part_fg_id; $soFg[$p][$fg]=$q->row->erp_no;
   $fgQuantities[$p][$fg]=bcadd($fgQuantities[$p][$fg]??'0',$q->quantity,6);
   $coverage['SO'][$p]=true;
  }
  $marketing=[];
  if($basis==='MARKETING')foreach(ForecastMarketing::current()->where('planning_cycle_id',$cycle->id)->get() as $f) {
   $marketing[$f->planning_period_id][$f->part_fg_id]=bcadd($marketing[$f->planning_period_id][$f->part_fg_id]??'0',$f->quantity,6);
   $coverage['MARKETING'][$f->planning_period_id]=true;
  }
  $bom=BomPeriodValue::current()->with(['item.material','item.partFg','item.supplier','period'])->whereHas('item',fn($q)=>$q->where('planning_cycle_id',$cycle->id)->where('is_active',true))->get();
  $bomFg=[]; $materialIds=[]; $units=[];
  foreach($bom as $b) {
   $item=$b->item; $p=$b->planning_period_id; $fg=$item->part_fg_id;
   $bomFg[$p][$fg]=true; $coverage['BOM'][$p]=true;
   if($item->source!==$source)continue;
   $mat=$item->material_id;$materialIds[$mat]=$item->material;
   $units[$p][$mat][$item->unit_raw??'']=true;
   if(!$item->material->is_active||!$item->partFg->is_active)$issues[]=['severity'=>'error','period'=>$b->period->month->format('Y-m-d'),'message'=>"Master nonaktif: FG $item->part_no_fg_erp / material $item->part_no_erp."];
   if($item->material->unit_raw && $item->unit_raw!==$item->material->unit_raw)$issues[]=['severity'=>'error','period'=>$b->period->month->format('Y-m-d'),'message'=>"UNIT BOM $item->unit_raw berbeda dari UNIT master ".$item->material->unit_raw." pada material $item->part_no_erp. Tetapkan satuan yang sama; konversi otomatis tidak tersedia."];
   $quantity=match($basis){'BOM'=>$b->forecast_fg,'MARKETING'=>$marketing[$p][$fg]??null,default=>$fgQuantities[$p][$fg]??null};
   if($quantity===null) {
    $issues[]=['severity'=>$basis==='MARKETING'?'error':'warning','period'=>$b->period->month->format('Y-m-d'),'message'=>"BOM FG $item->part_no_fg_erp tidak ditemukan di ".($basis==='MARKETING'?'Forecast Marketing':'SO').". Kontribusi tidak tersedia."];
    continue;
   }
   $required=bcmul($quantity,$item->use,6);
   $requirements[$p][$mat]=bcadd($requirements[$p][$mat]??'0',$required,6);
   if(bccomp(bcmul($b->forecast_fg,$item->use,6),$b->material_requirement,6)!==0)$issues[]=['severity'=>'warning','period'=>$b->period->month->format('Y-m-d'),'message'=>"BOM $item->part_no_fg_erp / $item->part_no_erp: kebutuhan Excel berbeda dari forecast × USE."];
  }
  foreach($units as $p=>$materials)foreach($materials as $mat=>$set)if(count($set)>1)$issues[]=['severity'=>'error','period'=>$periods->firstWhere('id',$p)?->month->format('Y-m-d'),'message'=>'Satuan BOM berbeda untuk material '.$materialIds[$mat]->part_no_erp.'. Konversi otomatis tidak diterapkan.'];
  if($basis==='SO')foreach($soFg as $p=>$fgs)foreach($fgs as $fg=>$code)if(!isset($bomFg[$p][$fg]))$issues[]=['severity'=>'error','period'=>$periods->firstWhere('id',$p)?->month->format('Y-m-d'),'message'=>"SO FG $code tidak memiliki BOM aktif untuk bulan ini."];
  foreach($periods as $p) {
   if(!isset($coverage['BOM'][$p->id]))$issues[]=['severity'=>'error','period'=>$p->month->format('Y-m-d'),'message'=>'Data BOM bulan ini belum tersedia.'];
   if($basis!=='BOM'&&!isset($coverage[$basis][$p->id]))$issues[]=['severity'=>'error','period'=>$p->month->format('Y-m-d'),'message'=>"Data $basis bulan ini belum tersedia."];
  }
  return ['requirements'=>$requirements,'issues'=>$issues,'materials'=>collect($materialIds)->sortBy('part_no_erp'),'periods'=>$periods];
 }
}

