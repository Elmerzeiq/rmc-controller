<?php
namespace App\Http\Controllers;
use App\Models\PlanningCycle;
use App\Services\{MaterialRequirementService,ReportExportService,CalculationService};
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
class ReportController extends Controller {
 public function index(Request $request,MaterialRequirementService $requirements,CalculationService $calculation,ReportExportService $exports) {
  $request->validate(['cycle'=>'nullable|integer|exists:planning_cycles,id','source'=>'nullable|in:LOCAL,IMPORT','basis'=>'nullable|in:SO,BOM,MARKETING','type'=>'nullable|in:requirements,mismatch,stock','q'=>'nullable|string|max:255']);
  $cycles=PlanningCycle::latest()->get();$cycle=$request->filled('cycle')?$cycles->firstWhere('id',$request->integer('cycle')):$cycles->firstWhere('is_active',true);
  $source=$request->source??'LOCAL';$basis=$request->basis??'SO';$type=$request->type??'requirements';$result=$cycle?$requirements->calculate($cycle,$source,$basis):null;$stock=null;
  if($cycle&&$type==='stock')$stock=$calculation->build($cycle,$source,$basis);
  $materials=($result['materials']??collect())->filter(fn($m)=>!$request->filled('q')||str_contains(mb_strtolower($m->part_no_erp),mb_strtolower($request->q)));
  if($request->boolean('export')&&$result) {
   if($type==='stock')return $exports->calculation($stock,null,null,$request->q);
   if($type==='mismatch')return $exports->download('so-bom-validation',['Level','Bulan','Masalah'],array_map(fn($i)=>[$i['severity'],$i['period'],$i['message']],$result['issues']));
   $headers=['PART NO ERP','SOURCE',...$result['periods']->map(fn($p)=>$p->month->format('M-y'))->all()];$rows=[];
   foreach($materials as $m){$r=[$m->part_no_erp,$source];foreach($result['periods'] as $p)$r[]=$result['requirements'][$p->id][$m->id]??null;$rows[]=$r;}
   return $exports->download('material-requirements',$headers,$rows,range(2,count($headers)-1));
  }
  $page=max(1,$request->integer('page',1));$rows=new LengthAwarePaginator($materials->slice(($page-1)*20,20),$materials->count(),20,$page,['path'=>$request->url(),'query'=>$request->query()]);
  $issueRows=new LengthAwarePaginator(array_slice($result['issues']??[],($page-1)*30,30),count($result['issues']??[]),30,$page,['path'=>$request->url(),'query'=>$request->query()]);
  return view('reports.index',compact('cycles','cycle','source','basis','type','result','stock','rows','issueRows'));
 }
}

