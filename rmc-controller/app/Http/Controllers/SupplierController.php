<?php
namespace App\Http\Controllers;
use App\Http\Requests\{StoreSupplierRequest,UpdateSupplierRequest};
class SupplierController extends MasterController {
 protected string $key='suppliers';
 public function store(StoreSupplierRequest $request) { return $this->persist($request->validated()); }
 public function update(UpdateSupplierRequest $request, $record) { return $this->persist($request->validated(),$record); }
}

