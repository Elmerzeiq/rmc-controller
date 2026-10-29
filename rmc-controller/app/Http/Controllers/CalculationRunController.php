<?php
namespace App\Http\Controllers;
use App\Models\CalculationRun;
class CalculationRunController extends Controller {
 public function show(CalculationRun $run) {
  $run->load(['cycle','user']);$items=$run->items()->with(['material','period','supplier','poBeforePeriod'])->orderBy('material_id')->orderBy('planning_period_id')->paginate(50);
  return view('calculation.run',compact('run','items'));
 }
}

