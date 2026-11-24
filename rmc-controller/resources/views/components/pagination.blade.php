@props(['records', 'controls' => false, 'detailed' => false])
@if ($controls)
    <div>
        <label class="form-label" for="per_page">Baris per halaman</label>
        <select class="form-select" name="per_page" id="per_page" data-page-size>
            @foreach ([10, 25, 50, 100] as $size)
                <option value="{{ $size }}" @selected($records->perPage() === $size)>{{ $size }}</option>
            @endforeach
        </select>
    </div>
    @foreach (['sort', 'direction'] as $parameter)
        @if (request()->filled($parameter))
            <input type="hidden" name="{{ $parameter }}" value="{{ request($parameter) }}" />
        @endif
    @endforeach
@elseif ($records->hasPages())
    <div class="pagination-footer">{{ $records->links() }}</div>
@elseif ($records->total())
    <div class="pagination-footer small text-secondary">
        @if ($detailed)
            Menampilkan {{ $records->firstItem() }}–{{ $records->lastItem() }} dari {{ $records->total() }} data
        @else
            {{ $records->total() }} data
        @endif
    </div>
@endif
