<div class="gls-pagination">
    <p class="gls-pagination-summary">
        {{ __('Showing') }}
        <strong>{{ $paginator->firstItem() ?? 0 }}</strong>
        {{ __('to') }}
        <strong>{{ $paginator->lastItem() ?? 0 }}</strong>
        {{ __('of') }}
        <strong>{{ $paginator->total() }}</strong>
        {{ $resultLabel ?? __('results') }}
    </p>

    @if ($paginator->hasPages() || ($alwaysShowNavigation ?? false))
        <nav aria-label="{{ __('Pagination Navigation') }}">
            <ul class="gls-pagination-controls">
                <li>
                    @if ($paginator->onFirstPage())
                        <span class="gls-pagination-link" role="link" aria-disabled="true" aria-label="{{ __('Previous page') }}">
                    @else
                        <a class="gls-pagination-link" href="{{ $paginator->previousPageUrl() }}" rel="prev" aria-label="{{ __('Previous page') }}">
                    @endif
                        <svg width="16" height="16" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true" focusable="false">
                            <path fill-rule="evenodd" d="M12.707 5.293a1 1 0 010 1.414L9.414 10l3.293 3.293a1 1 0 01-1.414 1.414l-4-4a1 1 0 010-1.414l4-4a1 1 0 011.414 0z" clip-rule="evenodd" />
                        </svg>
                    @if ($paginator->onFirstPage())
                        </span>
                    @else
                        </a>
                    @endif
                </li>

                <li class="gls-pagination-position">
                    {{ __('Page :current of :last', ['current' => $paginator->currentPage(), 'last' => $paginator->lastPage()]) }}
                </li>

                @foreach ($elements as $element)
                    @if (is_string($element))
                        <li class="gls-pagination-page">
                            <span class="gls-pagination-ellipsis">{{ $element }}</span>
                        </li>
                    @endif

                    @if (is_array($element))
                        @foreach ($element as $page => $url)
                            <li class="gls-pagination-page">
                                @if ($page == $paginator->currentPage())
                                    <span class="gls-pagination-link" aria-current="page" aria-label="{{ __('Page :page', ['page' => $page]) }}">{{ $page }}</span>
                                @else
                                    <a class="gls-pagination-link" href="{{ $url }}" aria-label="{{ __('Go to page :page', ['page' => $page]) }}">{{ $page }}</a>
                                @endif
                            </li>
                        @endforeach
                    @endif
                @endforeach

                <li>
                    @if ($paginator->hasMorePages())
                        <a class="gls-pagination-link" href="{{ $paginator->nextPageUrl() }}" rel="next" aria-label="{{ __('Next page') }}">
                    @else
                        <span class="gls-pagination-link" role="link" aria-disabled="true" aria-label="{{ __('Next page') }}">
                    @endif
                        <svg width="16" height="16" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true" focusable="false">
                            <path fill-rule="evenodd" d="M7.293 14.707a1 1 0 010-1.414L10.586 10 7.293 6.707a1 1 0 011.414-1.414l4 4a1 1 0 010 1.414l-4 4a1 1 0 01-1.414 0z" clip-rule="evenodd" />
                        </svg>
                    @if ($paginator->hasMorePages())
                        </a>
                    @else
                        </span>
                    @endif
                </li>
            </ul>
        </nav>
    @endif
</div>
