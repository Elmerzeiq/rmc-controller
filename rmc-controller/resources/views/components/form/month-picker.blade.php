@props(['name', 'label', 'value' => null, 'required' => true])
<x-form.input :name="$name" :label="$label" :value="$value" type="month" :required="$required" {{ $attributes }} />
