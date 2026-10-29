<?php
namespace App\Services;
class PoBeforeRollForwardService {
 public function resolve(bool $base,?array $previous,mixed $initial,?int $previousPeriod): array {
  if($base) return ['value'=>$initial,'origin'=>'MANUAL','period_id'=>null,'error'=>$initial===null?'PO BEFORE awal belum diisi.':null];
  if(!$previous||!isset($previous['total']))return ['value'=>null,'origin'=>'AUTO','period_id'=>$previousPeriod,'error'=>'TOTAL bulan sebelumnya belum lengkap. Isi input berurutan mulai Base Month.'];
  return ['value'=>$previous['total'],'origin'=>'AUTO','period_id'=>$previousPeriod,'error'=>null];
 }
}

