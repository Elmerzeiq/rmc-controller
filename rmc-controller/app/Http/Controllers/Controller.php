<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

abstract class Controller
{
    protected function tablePageSize(Request $request): int
    {
        $request->validate([
            'per_page' => ['nullable', 'integer', Rule::in([10, 25, 50, 100])],
        ]);

        return (int) ($request->input('per_page') ?? 10);
    }

    protected function masterTableOptions(Request $request, array $columns, string $defaultSort = 'name'): array
    {
        $request->validate([
            'sort' => ['nullable', 'string', Rule::in($columns)],
            'direction' => ['nullable', 'in:asc,desc'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return [
            'perPage' => $this->tablePageSize($request),
            'sort' => $request->input('sort') ?? $defaultSort,
            'direction' => $request->input('direction') ?? 'asc',
        ];
    }

    protected function filterTableColumns(
        Request $request,
        iterable $rows,
        array $columns,
        callable $key,
        array $allowedFields = [],
    ): array {
        $request->validate(['filters' => 'nullable|json|max:60000']);
        $filters = json_decode($request->input('filters') ?? '{}', true);
        validator(['columns' => $filters], [
            'columns' => 'array:'.implode(',', [...array_keys($columns), ...$allowedFields]),
            'columns.*' => 'array|list|max:1000',
            'columns.*.*' => 'string|max:1000',
        ])->validate();
        // A month hidden by the forecast selector no longer filters the table.
        $columnFilters = array_intersect_key($filters, $columns);
        $filterSets = array_map(fn ($values) => array_fill_keys($values, true), $columnFilters);
        $options = array_fill_keys(array_keys($columns), []);
        $matchingKeys = [];
        foreach ($rows as $index => $row) {
            $matches = true;
            foreach ($columns as $field => $valueFor) {
                $values = $valueFor($row);
                $values = is_array($values) ? $values : [$values];
                $values = $values === [] ? [''] : $values;
                $fieldMatches = false;
                foreach ($values as $value) {
                    $value = (string) ($value ?? '');
                    $options[$field][$value] = ['value' => $value, 'label' => $value === '' ? '(Kosong)' : $value];
                    if (isset($filterSets[$field][$value])) {
                        $fieldMatches = true;
                    }
                }
                if (array_key_exists($field, $filterSets) && ! $fieldMatches) {
                    $matches = false;
                }
            }
            if ($matches) {
                $matchingKeys[] = $key($row, $index);
            }
        }
        $columnOptions = [];
        foreach ($options as $field => $values) {
            $columnOptions[] = ['field' => $field, 'options' => array_values($values)];
        }

        return compact('columnFilters', 'columnOptions', 'matchingKeys');
    }
}
