<?php
namespace App\Services;
use PhpOffice\PhpSpreadsheet\{Spreadsheet,Writer\Xlsx,Cell\DataType,Cell\Coordinate,Style\Fill};
class ReportExportService {
 public function download(string $name,array $headers,iterable $rows,array $numericColumns=[]) {
  return response()->streamDownload(function ()use($headers,$rows,$numericColumns) {
   $book=new Spreadsheet();$sheet=$book->getActiveSheet();$sheet->setTitle('RMC Control');
   foreach($headers as $i=>$header)$sheet->setCellValueExplicit([$i+1,1],(string)$header,DataType::TYPE_STRING);
   $r=2;foreach($rows as $row) {
    foreach(array_values($row) as $i=>$value) {
     if(is_array($value))$value=$value['formula']??json_encode($value,JSON_UNESCAPED_UNICODE);
     // Explicit cell typing prevents Excel formula injection, including = + - @ prefixes.
     $numeric=in_array($i,$numericColumns,true)&&is_numeric($value);
     $sheet->setCellValueExplicit([$i+1,$r],$value===null?'':($numeric?(float)$value:(string)$value),$numeric?DataType::TYPE_NUMERIC:DataType::TYPE_STRING);
     if($numeric)$sheet->getStyle([$i+1,$r])->getNumberFormat()->setFormatCode('#,##0.000000;[Red]-#,##0.000000');
    } $r++;
   }
   $last=Coordinate::stringFromColumnIndex(max(1,count($headers)));
   $sheet->getStyle('A1:'.$last.'1')->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
   $sheet->getStyle('A1:'.$last.'1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF142D4E');
   $sheet->freezePane('C2');$sheet->setAutoFilter('A1:'.$last.max(1,$r-1));
   for($i=1;$i<=count($headers);$i++)$sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setWidth(23);
   (new Xlsx($book))->save('php://output');$book->disconnectWorksheets();
  },preg_replace('/[^a-zA-Z0-9_-]/','_',$name).'-'.now()->format('Ymd-His').'.xlsx',['Content-Type'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
 }
 public function batch(\App\Models\ImportBatch $batch) {
  return $this->download('import-'.$batch->type.'-'.$batch->id,$batch->headers,$batch->rows()->orderBy('line_number')->get()->map(fn($r)=>$r->raw_values));
 }
 public function calculation(array $result,?int $periodId=null,?int $supplierId=null,?string $term=null) {
  $headers=['PART NO ERP','SOURCE','Bulan','Supplier','Basis demand','SO PLAN','WH 1','WH 2','TOTAL STOCK END','PO BEFORE','Asal PO BEFORE','Periode sumber','PO','ADD','TOTAL','BALANCE','ESTIMASI STOCK END','USE/DAY','LEVEL STOCK DAY','PRESENTASE (%)','Status'];
  $rows=[];
  foreach($result['rows'] as $periodRows)foreach($periodRows as $r) {
   if($periodId&&$r['period']->id!==$periodId)continue;
   if($supplierId&&(int)($r['input']['supplier_id']??0)!==$supplierId)continue;
   if($term&&!str_contains(mb_strtolower($r['material']->part_no_erp),mb_strtolower($term)))continue;
   $v=$r['values']; $rows[]=[$r['material']->part_no_erp,$result['source'],$r['period']->month->format('Y-m'),$r['supplier']?->supplier_name,$result['basis'],$r['so_plan'],$v['wh1']??null,$v['wh2']??null,$v['total_stock_end']??null,$r['po_before'],$r['origin'],$r['origin_period_id']?$result['periods']->firstWhere('id',$r['origin_period_id'])?->month->format('Y-m'):null,$v['po']??($r['input']['po']??null),$v['add']??($r['input']['add']??null),$v['total']??null,$v['balance']??null,$v['estimasi_stock_end']??null,$v['use_day']??null,$v['level_stock_day']??null,$v['presentase']??null,$r['errors']?implode(' ',$r['errors']):'Lengkap'];
  }
  return $this->download('calculation-'.$result['source'],$headers,$rows,[5,6,7,8,9,12,13,14,15,16,17,18,19]);
 }
}

