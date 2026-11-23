@if ($paginator->onFirstPage())
    <span class="page-btn disabled">‹</span>
@else
    <button type="button" class="page-btn" wire:click="previousPage()" aria-label="Page précédente">‹</button>
@endif

<span class="page-info">
    Page {{ $paginator->currentPage() }} / {{ max(1, $paginator->lastPage()) }}
</span>

@if ($paginator->hasMorePages())
    <button type="button" class="page-btn" wire:click="nextPage()" aria-label="Page suivante">›</button>
@else
    <span class="page-btn disabled">›</span>
@endif
