<?php

namespace App\Http\Requests;

class ImportCommitRequest extends BaseRequest
{
    public function authorize(): bool
    {
        $permission = $this->routeIs('a3-report.actual-receipt-import.commit', 'a3-report.out-import.commit', 'a3-report.schedule-import.commit', 'a3-report.stock-import.commit')
            ? 'a3.manage'
            : 'import.manage';

        return (bool) $this->user()?->hasPermission($permission);
    }

    public function rules(): array
    {
        return ['confirmed' => ['accepted']];
    }
}
