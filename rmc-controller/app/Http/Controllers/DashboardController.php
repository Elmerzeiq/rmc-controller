<?php
namespace App\Http\Controllers;
use App\Models\{Material,PartFg,Customer,BomItem,PlanningCycle,ImportBatch,CalculationInput};
use App\Services\MaterialRequirementService;
use Illuminate\Http\Request;
class DashboardController extends Controller {
 public function __invoke(Request $request,MaterialRequirementService $service) {
  $request->validate(['cycle'=>'nullable|integer|exists:planning_cycles,id']);$cycles=PlanningCycle::latest()->get();
  $cycle=$request->filled('cycle')?$cycles->firstWhere('id',$request->integer('cycle')):$cycles->firstWhere('is_active',true);
  $counts=['materials'=>Material::active()->count(),'fgs'=>PartFg::active()->count(),'customers'=>Customer::active()->count()];
  $bom=BomItem::where('planning_cycle_id',$cycle?->id??0)->where('is_active',true)->whereHas('periodValues',fn($q)=>$q->current())->get();
  $counts['local']=$bom->where('source','LOCAL')->pluck('material_id')->unique()->count();$counts['import']=$bom->where('source','IMPORT')->pluck('material_id')->unique()->count();
  $issues=$cycle?$service->calculate($cycle,'LOCAL')['issues']:[];
  $batches=ImportBatch::with(['cycle','user'])->when($cycle,fn($q)=>$q->where('planning_cycle_id',$cycle->id))->latest()->limit(6)->get();
  $periods=$cycle?$cycle->periods()->orderBy('month')->get():collect();
  $inputCount=$cycle?CalculationInput::where('planning_cycle_id',$cycle->id)->count():0;
  return view('dashboard.index',compact('counts','cycles','cycle','batches','issues','periods','inputCount'));
 }
}

