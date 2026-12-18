<?php

require dirname(__DIR__).'/vendor/autoload.php';

use App\Services\A3ReportService;
use Carbon\CarbonImmutable;

$reflection = new ReflectionClass(A3ReportService::class);
$service = $reflection->newInstanceWithoutConstructor();
$allocate = $reflection->getMethod('planAllocation');

$dates = array_map(fn ($day) => CarbonImmutable::parse('2027-01-'.$day), ['04', '05', '06']);
$checks = 0;
foreach (['1341.400000' => '1341', '1341.500000' => '1342', '1341.600000' => '1342', '1.500000' => '2', '0.400000' => '0'] as $input => $expected) {
    $values = $allocate->invoke($service, $input, $dates);
    $total = '0';
    foreach ($values as $value) {
        if (bccomp($value, bcadd($value, '0', 0), 6) !== 0) {
            throw new RuntimeException('Daily Plan Use must be a whole number.');
        }
        $total = bcadd($total, $value, 6);
        $checks++;
    }
    if (bccomp($total, $expected, 6) !== 0) {
        throw new RuntimeException('Daily allocation must preserve the rounded monthly total.');
    }
    $checks++;
}
if ($allocate->invoke($service, null, $dates) !== array_fill_keys(['2027-01-04', '2027-01-05', '2027-01-06'], null)) {
    throw new RuntimeException('Missing forecast must remain null.');
}
$container = new Illuminate\Container\Container;
$translator = new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader, 'en');
$container->instance('validator', new Illuminate\Validation\Factory($translator, $container));
Illuminate\Support\Facades\Facade::setFacadeApplication($container);
$record = $reflection->getMethod('recordTransfer');
foreach (['1111.222220', '0.000000', '-1.000000'] as $quantity) {
    try {
        $record->invoke($service, new App\Models\A3ReportLine, new App\Models\Warehouse,
            new App\Models\Warehouse, CarbonImmutable::parse('2027-01-04'), $quantity, null, null);
        throw new RuntimeException('Invalid transfer quantity was accepted.');
    } catch (Illuminate\Validation\ValidationException $error) {
        if (!isset($error->errors()['quantity'])) {
            throw new RuntimeException('Expected a quantity validation error.');
        }
        $checks++;
    }
}
echo (++$checks)." A3 rounding checks passed.\n";