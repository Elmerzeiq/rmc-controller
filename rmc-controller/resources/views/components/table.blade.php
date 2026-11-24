@props(['columns' => [], 'sortable' => null, 'defaultSort' => 'name'])
<div {{ $attributes->class(['table-responsive']) }}>
    <table class="table">
        @if ($columns)
            <thead>
                <tr>
                    @foreach ($columns as $field => $label)
                        @php
                            $skip = in_array($field, ['_number', '_actions'], true);
                            $canSort = ! $skip && in_array($field, $sortable ?? array_keys($columns), true);
                            $isSorted = request('sort', $defaultSort) === $field;
                            $direction = request('direction', 'asc');
                            $nextDirection = $isSorted && $direction === 'asc' ? 'desc' : 'asc';
                        @endphp
                        <th
                            scope="col"
                            data-column-filter-field="{{ $field }}"
                            @if ($skip) data-column-filter-skip @endif
                            @if ($canSort) aria-sort="{{ $isSorted ? ($direction === 'asc' ? 'ascending' : 'descending') : 'none' }}" @endif
                            @class([
                                'numeric' => in_array($field, ['price', 'snp', 'use', 'rasio_ng', 'ukuran_material', 'bom_rows_count'], true),
                                'table-row-number' => $field === '_number',
                            ])
                        >
                            @if ($canSort)
                                <a
                                    class="table-sort"
                                    href="{{ request()->fullUrlWithQuery(['sort' => $field, 'direction' => $nextDirection, 'page' => null]) }}"
                                    aria-label="Urutkan {{ $label }} {{ $nextDirection === 'asc' ? 'menaik' : 'menurun' }}"
                                >
                                    {{ $label }}
                                    <i class="bi {{ $isSorted ? ($direction === 'asc' ? 'bi-arrow-up' : 'bi-arrow-down') : 'bi-arrow-down-up' }}" aria-hidden="true"></i>
                                </a>
                            @else
                                {{ $label }}
                            @endif
                        </th>
                    @endforeach
                </tr>
            </thead>
        @endif
        {{ $slot }}
    </table>
</div>
