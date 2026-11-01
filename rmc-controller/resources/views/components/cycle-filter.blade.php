@props(['cycles', 'cycle' => null])
<div>
    <label for="cycle" class="form-label">Planning cycle</label>
    <select name="cycle" id="cycle" {{ $attributes->class(['form-select']) }}>
        <option value="">Pilih siklus</option>
        @foreach ($cycles as $option)
            <option value="{{ $option->id }}" @selected($cycle?->id === $option->id)>
                {{ $option->name }}{{ !$option->is_active ? ' (nonaktif)' : '' }}
            </option>
        @endforeach
    </select>
</div>
