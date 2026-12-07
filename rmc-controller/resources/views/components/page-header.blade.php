@props(['title', 'subtitle' => null, 'section' => 'Workspace'])
<nav aria-label="breadcrumb">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">{{ config('app.name') }}</a></li>
        <li class="breadcrumb-item">{{ $section }}</li>
        <li class="breadcrumb-item active" aria-current="page">{{ $title }}</li>
    </ol>
</nav>
<div class="d-flex align-items-start justify-content-between gap-3 mb-4 flex-wrap">
    <div>
        <h1 class="page-title mb-1">{{ $title }}</h1>
        @if ($subtitle)
            <p class="page-subtitle mb-0">{{ $subtitle }}</p>
        @endif
    </div>
    <div class="d-flex gap-2 flex-wrap">{{ $slot }}</div>
</div>
