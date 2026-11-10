<?php

namespace App\Models;

class A3Holiday extends DomainModel
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d'];
    }
}
