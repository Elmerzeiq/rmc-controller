@props(['records'])
@if ($records->hasPages())
    <div class="pagination-footer">{{ $records->links() }}</div>
@elseif ($records->total())
    <div class="pagination-footer small text-secondary">{{ $records->total() }} data</div>
@endif
