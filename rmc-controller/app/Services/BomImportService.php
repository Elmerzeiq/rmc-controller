<?php
namespace App\Services;
class BomImportService {
 public function __construct(private ImportService $imports) {}
 public function preview(array $data,\Illuminate\Http\UploadedFile $file) { return $this->imports->preview('BOM',$data,$file); }
}

