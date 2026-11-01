@props([
    'title' => 'Belum ada data',
    'message' => 'Data akan muncul setelah Anda menambahkan atau mengimpor sumber.',
    'icon' => 'inbox'
])
<div class="empty-state">
    <i class="bi bi-{{ $icon }}"></i>
    <h3>{{ $title }}</h3>
    <p>{{ $message }}</p>
    {{ $slot }}
</div>
