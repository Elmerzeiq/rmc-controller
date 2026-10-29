<?php
// Creates explicitly labelled, non-operational workbooks only; never writes database data.
if(PHP_SAPI!=='cli')exit(1);
require dirname(__DIR__).'/vendor/autoload.php';
use PhpOffice\PhpSpreadsheet\{Spreadsheet,Writer\Xlsx,Cell\DataType};
use App\Services\ExcelHeaderMapper;
$target=dirname(__DIR__).'/docs/samples';if(!is_dir($target))mkdir($target,0775,true);
$months=['Nov-28','Dec-28','Jan-29','Feb-29'];
$write=function(string $filename,array $headers,array $rows)use($target) {
 $book=new Spreadsheet;$sheet=$book->getActiveSheet();$sheet->setTitle('DUMMY - pemeriksaan');
 foreach([$headers,...$rows] as $r=>$row)foreach($row as $c=>$value)$sheet->setCellValueExplicit([$c+1,$r+1],$value??'',is_int($value)||is_float($value)?DataType::TYPE_NUMERIC:DataType::TYPE_STRING);
 $sheet->getStyle('1:1')->getFont()->setBold(true);$sheet->freezePane('A2');
 (new Xlsx($book))->save($target.'/'.$filename);$book->disconnectWorksheets();
};
$soHeaders=[...array_keys(ExcelHeaderMapper::SO),...$months,'CATATAN DUMMY'];
$so=[
 ['DUMMY_C','DUMMY CUSTOMER','DUMMY DEST A','DUMMY MODEL','DUMMY_M','DUMMY_PART_A','DUMMY_FG_A','DUMMY PART A','DUMMY STATUS 1','DUMMY STATUS 2','DUMMY IMPORT',100,120,140,160,'DATA DUMMY — bukan data perusahaan'],
 ['DUMMY_C','DUMMY CUSTOMER','DUMMY DEST B','DUMMY MODEL','DUMMY_M','DUMMY_PART_A','DUMMY_FG_A','DUMMY PART A','DUMMY STATUS 1','DUMMY STATUS 2','DUMMY IMPORT',20,30,40,50,'DATA DUMMY — destination berbeda, FG sama'],
 ['DUMMY_C','DUMMY CUSTOMER','DUMMY DEST B','DUMMY MODEL B','DUMMY_MB','DUMMY_PART_B','DUMMY_FG_B','DUMMY PART B','DUMMY STATUS 1','DUMMY STATUS 2','DUMMY IMPORT',50,60,70,80,'DATA DUMMY — bukan data perusahaan'],
];
$write('DUMMY_SO_Nov2028-Feb2029.xlsx',$soHeaders,$so);
$bomHeaders=[...array_keys(ExcelHeaderMapper::BOM),...array_map(fn($m)=>'FORECAST '.$m,$months),...$months,'CATATAN DUMMY'];
$bom=[
 [1,'DUMMY','DUMMY CUSTOMER','DUMMY MODEL','DUMMY_M','DUMMY_PART_A','DUMMY_FG_A','DUMMY RAW',' local ','DUMMY SUPPLIER LOCAL','DUMMY STATUS','DUMMY CATEGORY','DUMMY_MAT_L','DUMMY_OLD_L',10,2,0.25,'DUMMY_PCS',120,150,180,210,240,300,360,420,'DATA DUMMY — NG tidak dikalikan'],
 [2,'DUMMY','DUMMY CUSTOMER','DUMMY MODEL B','DUMMY_MB','DUMMY_PART_B','DUMMY_FG_B','DUMMY RAW','LOCAL','DUMMY SUPPLIER LOCAL','DUMMY STATUS','DUMMY CATEGORY','DUMMY_MAT_L','DUMMY_OLD_L',10,3,0.25,'DUMMY_PCS',50,60,70,80,150,180,210,240,'DATA DUMMY — agregasi material yang sama'],
 [3,'DUMMY','DUMMY CUSTOMER','DUMMY MODEL','DUMMY_M','DUMMY_PART_A','DUMMY_FG_A','DUMMY RAW','IMPORT','DUMMY SUPPLIER IMPORT','DUMMY STATUS','DUMMY CATEGORY','DUMMY_MAT_I','DUMMY_OLD_I',10,0.5,0.25,'DUMMY_PCS',120,150,180,210,60,75,90,105,'DATA DUMMY — SOURCE terpisah'],
];
$write('DUMMY_BOM_Nov2028-Feb2029.xlsx',$bomHeaders,$bom);
$forecast=[['DUMMY_FG_A',120,150,180,210],['DUMMY_FG_B',50,60,70,80]];
$write('DUMMY_FORECAST_Nov2028-Feb2029.xlsx',['PART NO FG ERP',...$months],$forecast);
$invalid=$bom;$invalid[1][8]='INVALID SOURCE DUMMY';$write('DUMMY_BOM_INVALID_SOURCE.xlsx',$bomHeaders,$invalid);
$missingHeaders=$soHeaders;$missing=$so;array_splice($missingHeaders,13,1);foreach($missing as &$r)array_splice($r,13,1);unset($r);$write('DUMMY_SO_MISSING_Jan2029.xlsx',$missingHeaders,$missing);
$revised=$so;$revised[0][13]=200;$revised[1][13]=40;$revised[2][13]=80;$write('DUMMY_SO_REVISI_Jan2029.xlsx',$soHeaders,$revised);
$book=new Spreadsheet;$s=$book->getActiveSheet();$s->setTitle('DUMMY - formula');
$headers=['DATA DUMMY / skenario','SO PLAN','WH 1','WH 2','PO BEFORE','PO','ADD','TOTAL STOCK END Excel','BALANCE Excel','TOTAL Excel','ESTIMASI STOCK END Excel','USE DAY Excel','LEVEL STOCK DAY Excel','PRESENTASE Excel (%)','Stock PHP','Balance PHP','Total PHP','Estimasi PHP','Use day PHP','Level PHP','Persentase PHP'];
$s->fromArray($headers,null,'A1');
$inputs=[
 ['DUMMY — Nov 2028',390,100,50,300,400,20],
 ['DUMMY — Dec 2028',480,180,10,420,500,10],
 ['DUMMY — Jan 2029',570,220,0,510,600,0],
 ['DUMMY — penyebut nol',0,0,0,0,0,0],
 ['DUMMY — estimasi negatif',100,0,0,50,0,0],
];
$service=new \App\Services\CalculationService(new \App\Services\MaterialRequirementService,new \App\Services\PoBeforeRollForwardService,new \App\Services\AuditLogService);
foreach($inputs as $i=>$input) {
 $r=$i+2;$s->fromArray($input,null,'A'.$r);
 foreach([8=>"=C$r+D$r",9=>"=H$r-B$r",10=>"=F$r+G$r",11=>"=J$r+I$r",12=>"=B$r/21",13=>"=IFERROR(K$r/L$r,0)",14=>"=IFERROR((B$r-E$r)/E$r*100,0)"] as $c=>$formula)$s->setCellValue([$c,$r],$formula);
 $v=$service->formulas(['so_plan'=>(string)$input[1],'wh1'=>(string)$input[2],'wh2'=>(string)$input[3],'po_before'=>(string)$input[4],'po'=>(string)$input[5],'add'=>(string)$input[6]]);
 foreach(['total_stock_end','balance','total','estimasi_stock_end','use_day','level_stock_day','presentase'] as $c=>$field)$s->setCellValue([$c+15,$r],(float)$v[$field]);
}
$s->getStyle('A1:U1')->getFont()->setBold(true);$s->getStyle('B2:U6')->getNumberFormat()->setFormatCode('0.000000000000');$s->freezePane('B2');
foreach(range('A','U') as $col)$s->getColumnDimension($col)->setWidth($col==='A'?32:24);
(new Xlsx($book))->save($target.'/DUMMY_FORMULA_EXCEL_VS_PHP.xlsx');
echo "7 workbook DUMMY dibuat di docs/samples. Tidak ada data yang dimasukkan ke database.\n";

