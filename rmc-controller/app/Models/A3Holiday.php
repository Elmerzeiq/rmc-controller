<?php

namespace App\Models;

class A3Holiday extends DomainModel
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        $guard = function (self $holiday) {
            foreach (array_filter([$holiday->date, $holiday->getOriginal('date')]) as $date) {
                app(\App\Services\MaterialMonthClosingGuard::class)->assertCalendarWritable(
                    \Carbon\CarbonImmutable::parse($date)->startOfMonth()->format('Y-m-d'),
                );
            }
        };
        static::saving($guard);
        static::deleting($guard);
    }

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d'];
    }
}
