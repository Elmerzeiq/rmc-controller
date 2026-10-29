<?php
namespace App\Http\Controllers;
use App\Http\Requests\{StoreCustomerRequest,UpdateCustomerRequest};
class CustomerController extends MasterController {
 protected string $key='customers';
 public function store(StoreCustomerRequest $request) { return $this->persist($request->validated()); }
 public function update(UpdateCustomerRequest $request, $record) { return $this->persist($request->validated(),$record); }
}

